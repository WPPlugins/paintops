<?php
/**
 * ---------------------------------------------------------------------
 * DUPLICATE RECEIPT CHECK, AT SAVE TIME
 * ---------------------------------------------------------------------
 *
 * WHAT IT DOES. Before an expense is written, this looks for one that is
 * probably the same purchase. If it finds one, the save stops ONCE and
 * the person sees what it matched, as links they can open. Ticking "Not a
 * duplicate, save it anyway" and saving again goes straight through.
 *
 * WARN, DO NOT FORBID. Two real purchases from the same vendor for the
 * same amount on the same day happen, especially on a day when someone
 * makes two trips to the same store for two jobs. The person standing
 * there with the receipt knows which it is and the query never will.
 *
 * THIS IS THE FUEL GUARD'S PATTERN, NOT A NEW ONE. PaintClarity already
 * bounces a save once and re-renders the form with a confirm checkbox
 * when a receipt looks like fuel (see paintops_expense_looks_like_fuel()
 * in job-financials-addon.php). That shape is already proven here and
 * already familiar to anyone filing receipts, so this reuses it rather
 * than importing a second idiom that does the same job differently.
 *
 * ---------------------------------------------------------------------
 * THE MATCHING RULES, AND WHY THEY ARE THESE
 * ---------------------------------------------------------------------
 *
 * A candidate is a duplicate when either:
 *
 *   1. Same date AND same amount, whatever the vendor says, or
 *   2. Same vendor AND same amount, with the dates within 3 days.
 *
 * VENDOR IS DELIBERATELY NOT PART OF RULE 1. The AI receipt scan spells
 * vendors differently run to run: "The Home Depot" one time, "Home Depot"
 * the next, "HOME DEPOT #6304" the time after. Requiring the vendor to
 * match would miss precisely the duplicates worth catching, because the
 * second copy of a receipt is exactly where the spelling drifts.
 *
 * RULE 2 COVERS THE OTHER HALF of the same problem: the scan reading the
 * transaction date slightly differently on a second copy, which a strict
 * same-day rule would then miss.
 *
 * A row never matches itself, amounts of zero or less never match (a
 * freshly uploaded receipt sits at 0 until something reads it), and the
 * whole thing caps at 5.
 *
 * ---------------------------------------------------------------------
 * IT LOOKS ACROSS ALL THREE SURFACES, NOT JUST THE ONE BEING SAVED
 * ---------------------------------------------------------------------
 *
 * A job receipt is checked against overhead and the vehicle log too, and
 * the other way round. That is deliberate. The most expensive version of
 * this mistake is not filing the same receipt twice on one job, it is
 * filing it once on a job AND once as overhead, because the money is then
 * counted twice in two different reports that never meet. The Pro Find
 * Duplicates tool exists on the Business page precisely because Mike
 * worried about that case after the fact. This catches it before it
 * happens, and the Pro report keeps its job of finding whatever slipped
 * past.
 *
 * FREE, on both counts: catching a bad row at the moment of capture is
 * capture, and capture has always been free in PaintClarity.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** How many days apart two same-vendor, same-amount purchases can be. */
if (!defined('PAINTOPS_DUPE_DAY_WINDOW')) {
    define('PAINTOPS_DUPE_DAY_WINDOW', 3);
}

/** Never show more than this many matches. */
if (!defined('PAINTOPS_DUPE_MAX')) {
    define('PAINTOPS_DUPE_MAX', 5);
}

/**
 * Expenses that look like the same purchase as the one being saved.
 *
 * $scope is the surface the new row belongs to and $self_id is its own id
 * when editing (0 when creating). $amount is always in DOLLARS whatever
 * the target table stores, because every caller has the dollars in hand
 * and only this function should have to know that two of the three tables
 * keep cents.
 *
 * @return array<int, array<string,mixed>> newest first, capped
 */
function paintops_find_duplicate_expenses(string $scope, int $self_id, ?string $date, $amount, ?string $vendor): array {
    global $wpdb;

    // THIS FUNCTION ANSWERS AS THE CURRENT VIEWER. What it searches
    // depends on who is asking (see paintops_expense_scope_reach below),
    // so it belongs inside a form handler with a signed-in user and
    // nowhere else. Called with no current user, from cron or WP-CLI, it
    // correctly reads as "no financial visibility" and finds nothing.

    $date = is_string($date) ? trim($date) : '';
    if ($date === '' || $amount === null || (float) $amount <= 0) {
        return [];
    }
    $dollars = round((float) $amount, 2);
    $cents   = (int) round($dollars * 100);
    $vendor  = is_string($vendor) ? trim($vendor) : '';

    $out = [];

    foreach (paintops_expense_scopes() as $key => $cfg) {
        $table = paintops_table($cfg['table']);
        if ($table === '') {
            continue;
        }

        // WHAT THIS VIEWER MAY BE TOLD ABOUT, BEFORE ANYTHING IS ASKED.
        //
        // Without this the guard was an oracle. A painter on one job
        // could sit on Add Expense, type an amount and a date, submit,
        // and read back whatever matched: the office's overhead ledger
        // with vendor names and notes, another driver's fuel entries,
        // receipts from jobs they are not on. Nothing was written, so
        // they could do it all afternoon, and the answer came back on
        // the very screen that hides dollar amounts from them.
        //
        // The fix is not to weaken the matching. It is to search only
        // what this person is allowed to see, so the warning can never
        // describe a row they could not have opened themselves.
        $reach = paintops_expense_scope_reach($key);
        if ($reach === 'none') {
            continue;
        }

        $amount_value = $cfg['amount_in_cents'] ? $cents : $dollars;
        $amount_fmt   = $cfg['amount_in_cents'] ? '%d' : '%f';

        // THE PARENTHESES AROUND THE TWO RULES ARE LOAD-BEARING. AND binds
        // tighter than OR, so without them the self-exclusion on the front
        // would apply to rule 1 only and rule 2 would happily match a row
        // against itself.
        //
        // The self-exclusion passes this row's own id when the candidate
        // surface IS the surface being saved, and 0 otherwise. No row has
        // id 0, so on the other two surfaces the clause is simply true.
        $self = ($key === $scope) ? $self_id : 0;

        $where  = '%i <> %d AND ((%i = %s AND %i = ' . $amount_fmt . ')';
        $args   = [$table, 'id', $self, $cfg['date_col'], $date, $cfg['amount_col'], $amount_value];

        // 'own' narrows every rule below to this user's own rows. It is
        // appended AFTER the two rules are closed, so it applies to both
        // of them rather than to whichever one it happens to sit beside.
        $own_col = ($reach === 'own') ? (string) $cfg['owner_col'] : '';

        // Rule 2 only exists where there is a vendor column to match on.
        // The vehicle log has none, so it keeps rule 1 alone rather than
        // pretending its category or its notes are a vendor name.
        if ($cfg['vendor_col'] !== null && $vendor !== '') {
            $where .= ' OR (%i = %s AND %i = ' . $amount_fmt . ' AND ABS(DATEDIFF(%i, %s)) <= %d)';
            array_push(
                $args,
                $cfg['vendor_col'], $vendor,
                $cfg['amount_col'], $amount_value,
                $cfg['date_col'], $date,
                PAINTOPS_DUPE_DAY_WINDOW
            );
        }
        $where .= ')';

        if ($own_col !== '') {
            $where .= ' AND %i = %d';
            array_push($args, $own_col, get_current_user_id());
        }

        $sql = "SELECT id FROM %i WHERE {$where} ORDER BY %i DESC LIMIT %d";
        array_push($args, $cfg['date_col'], PAINTOPS_DUPE_MAX);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the only interpolation is an amount format specifier chosen from two literals above; every identifier and value goes through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args));

        foreach ((array) $rows as $row) {
            $out[] = paintops_dupe_describe($key, (int) $row->id);
        }
    }

    $out = array_values(array_filter($out));

    // Newest first across the merged surfaces, then capped once.
    usort($out, static function ($a, $b) {
        return strcmp((string) $b['date'], (string) $a['date']);
    });

    return array_slice($out, 0, PAINTOPS_DUPE_MAX);
}

/**
 * One match, described well enough for a person to judge it without
 * opening anything: which surface, when, how much, who from, what for,
 * and which job if any. A warning that just says "possible duplicate"
 * with a bare id makes the reader do the work the software should have
 * done.
 */
function paintops_dupe_describe(string $scope, int $id): ?array {
    global $wpdb;
    $cfg = paintops_expense_scope($scope);
    if ($cfg === null || $id <= 0) {
        return null;
    }
    $table = paintops_table($cfg['table']);
    if ($table === '') {
        return null;
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $table, $id), ARRAY_A);
    if (!$row) {
        return null;
    }

    $amount = $cfg['amount_in_cents']
        ? ((float) ($row[$cfg['amount_col']] ?? 0) / 100)
        : (float) ($row[$cfg['amount_col']] ?? 0);

    $vendor = ($cfg['vendor_col'] !== null) ? trim((string) ($row[$cfg['vendor_col']] ?? '')) : '';
    $desc   = trim((string) ($row[$cfg['desc_col']] ?? ''));
    $job_id = (int) ($row['job_id'] ?? 0);

    // Where the reader goes to look at it. Each surface has its own home
    // screen, and a link into the wrong one is worse than no link.
    $link = '';
    if ($scope === 'job' && $job_id > 0) {
        $link = paintops_admin_url(['jobFinancials' => $job_id]);
    } elseif ($scope === 'business') {
        $link = paintops_admin_url(['business' => 1]);
    } elseif ($scope === 'vehicle') {
        $link = paintops_admin_url(['vehicle' => 1]);
    }

    return [
        'scope'       => $scope,
        'scope_label' => (string) $cfg['label'],
        'id'          => $id,
        'date'        => (string) ($row[$cfg['date_col']] ?? ''),
        'amount'      => $amount,
        'vendor'      => $vendor,
        'description' => $desc,
        'job_id'      => $job_id,
        'link'        => $link,
    ];
}

/**
 * The warning box.
 *
 * $blocked says whether the save was actually stopped. The same matches
 * are shown either way, but the footer changes: a stopped save has to
 * tell the person what to do next, while the early warning after an AI
 * read is only asking them to look before they go on.
 */
function paintops_dupe_warning_html(array $matches, bool $blocked): string {
    if (empty($matches)) {
        return '';
    }
    // File a Receipt is where this fires most often and it renders no
    // documents panel, which used to be the only thing that enqueued
    // this stylesheet. The warning arrived unstyled on the one screen
    // that needed it most.
    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('receipt-evidence');
    }
    $money = static function (float $v): string {
        return (function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$') . number_format($v, 2);
    };

    $html  = '<div class="paintops-notice is-warning po-dupe">';
    $html .= '<p class="po-dupe-head"><strong>' . esc_html__('This may be a duplicate.', 'paintops') . '</strong> ' . esc_html__('Already logged with the same date and amount (or close to it):', 'paintops') . '</p>';
    $html .= '<ul class="po-dupe-list">';

    foreach ($matches as $m) {
        // strtotime() returns false on a legacy '0000-00-00', and
        // date_i18n(..., false) means "now", so an unreadable stored date
        // used to print as today and read as a match from this morning.
        $stamp = ($m['date'] !== '') ? strtotime((string) $m['date']) : false;
        $when  = ($stamp !== false) ? paintops_fmt_date($stamp) : __('no date', 'paintops');
        $bits = [];
        if ($m['vendor'] !== '') {
            $bits[] = $m['vendor'];
        }
        if ($m['description'] !== '') {
            $bits[] = mb_substr($m['description'], 0, 60);
        }
        $detail = implode(' · ', $bits);

        $html .= '<li>';
        $html .= '<span class="po-dupe-amt">' . esc_html($money((float) $m['amount'])) . '</span> ';
        $html .= '<span class="po-dupe-when">' . esc_html($when) . '</span> ';
        $html .= '<span class="po-dupe-where">' . esc_html(paintops_dupe_scope_label_i18n((string) $m['scope_label'])) . '</span>';
        if ($detail !== '') {
            $html .= ' <span class="po-dupe-detail">' . esc_html($detail) . '</span>';
        }
        if ((string) $m['link'] !== '') {
            $html .= ' <a href="' . esc_url((string) $m['link']) . '">' . esc_html__('Open it', 'paintops') . '</a>';
        }
        $html .= '</li>';
    }

    $html .= '</ul>';

    if ($blocked) {
        // THE RE-ATTACH SENTENCE BELONGS HERE, not in a second box below.
        // Each of the three callers used to append its own red notice
        // saying the same "nothing was saved" over again, so a bounced
        // save stacked two boxes that repeated each other. A browser
        // genuinely cannot refill a file input, so this is the one piece
        // of the instruction the person cannot work out for themselves.
        $html .= '<p class="po-dupe-foot">' . esc_html__('Nothing was saved yet, and your typed details are still below. Compare the receipt with the one above. If this really is a separate purchase, tick “Not a duplicate” next to the save button, re-attach the receipt photo, and save again. If it is the same one, open the link and keep that copy instead.', 'paintops') . '</p>';
    } else {
        $html .= '<p class="po-dupe-foot">' . esc_html__('Compare before saving. If it is the same purchase, this one does not need to be logged again.', 'paintops') . '</p>';
    }

    $html .= '</div>';
    return $html;
}

/**
 * A scope label ("job receipt") in the current language. The scopes keep
 * their English labels (they are keys elsewhere); the warning translates
 * at the point of display.
 */
function paintops_dupe_scope_label_i18n(string $label): string {
    switch ($label) {
        case 'job receipt':
            return __('job receipt', 'paintops');
        case 'overhead expense':
            return __('overhead expense', 'paintops');
        case 'vehicle entry':
            return __('vehicle entry', 'paintops');
        default:
            return $label;
    }
}

/**
 * The confirm checkbox, shown next to a save button only while a warning
 * is live. $form is the id of the form it belongs to, for the surfaces
 * where the control cannot sit inside the form element itself.
 */
function paintops_dupe_confirm_checkbox(string $form = ''): string {
    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('receipt-evidence');
    }
    $attr = ($form !== '') ? ' form="' . esc_attr($form) . '"' : '';
    return '<label class="po-dupe-confirm"><input type="checkbox" name="confirm_duplicate" value="1"' . $attr . '> ' . esc_html__('Not a duplicate, save it anyway', 'paintops') . '</label>';
}

/**
 * WHICH SURFACE bounced a save on this request, if any.
 *
 * The save handler and the form renderer are separate functions with no
 * shared state, and the form has to know whether to keep the typed values
 * and show the confirm box. Re-running the query in the renderer would
 * answer the same question at the cost of a second round trip and could
 * disagree with the handler if anything changed in between. The handler
 * records the bounce once; the renderer reads it.
 *
 * IT RECORDS THE SCOPE, NOT A YES OR NO. File a Receipt draws all three
 * forms on one page, and a plain yes/no put a confirm box on the vehicle
 * form when the overhead form was the one that had bounced.
 *
 * Returns the scope that bounced, or '' when nothing did.
 */
function paintops_dupe_bounced_scope(?string $set = null): string {
    static $scope = '';
    if ($set !== null) {
        $scope = $set;
    }
    return $scope;
}

/**
 * Did a save bounce on this request? With a scope, did THAT surface bounce?
 *
 * Forms pass their own scope. An empty scope asks about any of them, which
 * is what a page-wide decision (a notice, a script flag) wants.
 */
function paintops_dupe_bounced(string $scope = ''): bool {
    $bounced = paintops_dupe_bounced_scope();
    if ($bounced === '') {
        return false;
    }
    return ($scope === '') ? true : ($scope === $bounced);
}

/**
 * The value to put back in a form field after a bounced save.
 *
 * A bounce writes nothing, so the person is left looking at the form they
 * had just filled in. If it comes back blank they have to type the whole
 * receipt again, which is a worse afternoon than the duplicate the guard
 * was protecting them from. Every gated form calls this for its fields.
 *
 * On any other request it hands back the fallback untouched, so a normal
 * page load still gets today's date and an empty amount.
 *
 * A file input is the one field this cannot help with: no browser lets a
 * page put a chosen file back, which is why the notice asks for the photo
 * to be re-attached.
 */
function paintops_dupe_sticky(string $field, string $fallback = '', string $scope = ''): string {
    if (!paintops_dupe_bounced($scope) || !isset($_POST[$field])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only read after the handler verified its own nonce and bounced
        return $fallback;
    }
    return sanitize_text_field(wp_unslash($_POST[$field])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above
}

/** Did this submit carry the confirm tick? */
function paintops_dupe_confirmed(): bool {
    return !empty($_POST['confirm_duplicate']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only as a boolean by callers that have already verified their own nonce
}

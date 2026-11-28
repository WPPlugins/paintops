<?php
/**
 * PaintClarity request importer: the screens.
 *
 * Settings > Import Jobs and Quotes, beside Import Customers. Three steps,
 * the same shape as the customer importer because a painter who has just done
 * one should recognize the other: choose a file, match the columns, see
 * exactly what will happen, then import.
 *
 * NOT ADMIN > BUSINESS. Lines 65 to 998 of includes/business.php sit inside an
 * is__premium_only() block, so that whole page does not exist in the free
 * build, and this is free.
 *
 * FREE, so no paintops_is_pro() gate and no premium block anywhere in here.
 *
 * SEPARATE FILE, SEPARATE GLOBALS, ON PURPOSE. The two flows share every RULE
 * through the engine files and share the upload stash, the CSV reader, the
 * header normalizer and the name splitter. What they do not share is their
 * state: both sections render on the same Settings page, so if they read the
 * same $GLOBALS keys, uploading a job file would knock the customer section
 * onto its mapping screen at the same time. Layout duplicated here is cheap;
 * a rule duplicated would not be, and none is.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * THE EXAMPLE FILE
 * ===================================================================== */

/**
 * The example CSV.
 *
 * THREE ROWS, AND EVERY ONE OF THEM IS MISSING SOMETHING DIFFERENT. The second
 * has no date, the third has no money. That teaches the rule better than a
 * paragraph about optional columns: a painter sees rows with gaps import fine
 * and stops worrying about the gaps in their own file.
 */
function paintops_import_req_example_csv(): string {
    $lines = [
        'customer_name,email,phone,title,description,address,city,state,zip,date,total,tax,line_items',
        '"Dana Whitcomb",dana@example.com,941-555-0134,"Exterior repaint","Two coats, south and west elevations","18 Palm Court",Venice,FL,34285,03/14/2026,4250,255,"Pressure wash; Prep and caulk; Two coats Sherwin A-100"',
        '"Ray Okafor",ray@example.com,941-555-0177,"Kitchen cabinets","Spray finish, doors off","4120 Beneva Road",Sarasota,FL,34232,,3100,186,"Degrease and sand; Tint primer; Two finish coats"',
        '"Mary Jo Smith",,941-555-0192,"Interior touch up","Hallway and stairwell","77 Gulf Road",Nokomis,FL,34275,04/02/2026,,,',
    ];

    return implode("\n", $lines) . "\n";
}

/**
 * Serve the example file and the skipped-rows file.
 *
 * On admin_init, because a download has to happen before any HTML.
 */
function paintops_import_req_handle_download(): void {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the example file is public information with no state; the skipped file checks its nonce below
    $want = isset($_GET['paintops_import_req_dl']) ? sanitize_key(wp_unslash($_GET['paintops_import_req_dl'])) : '';
    if ($want === '') {
        return;
    }
    if (!paintops_user_can_manage()) {
        return;
    }

    if ($want === 'example') {
        paintops_import_req_send_csv('paintclarity-jobs-example.csv', paintops_import_req_example_csv());
        return;
    }

    if ($want === 'skipped') {
        check_admin_referer('paintops_import_req_skipped');
        $rows = get_transient('paintops_import_req_skipped_' . get_current_user_id());
        if (!is_array($rows) || empty($rows)) {
            return;
        }
        paintops_import_req_send_csv('paintclarity-jobs-skipped.csv', paintops_import_req_skipped_csv($rows));
    }
}
add_action('admin_init', 'paintops_import_req_handle_download');

/**
 * The skipped rows, with the reason on each one, so the painter can fix the
 * file rather than guess at what went wrong.
 */
function paintops_import_req_skipped_csv(array $rows): string {
    $out = "customer,title,address,why_it_was_skipped\n";

    foreach ($rows as $row) {
        $mapped = (array) ($row['row'] ?? []);
        $cells  = [
            trim((string) ($mapped['customer_first'] ?? '') . ' ' . (string) ($mapped['customer_last'] ?? '')),
            (string) ($mapped['title'] ?? ''),
            (string) ($mapped['address'] ?? ''),
            (string) ($row['why'] ?? ''),
        ];
        $out .= '"' . implode('","', array_map(static function ($c) {
            return str_replace('"', '""', (string) $c);
        }, $cells)) . "\"\n";
    }

    return $out;
}

/**
 * Send a CSV as a download and stop.
 */
function paintops_import_req_send_csv(string $filename, string $body): void {
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($body));
    echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV body, quoted above, never HTML
    exit;
}

/* =====================================================================
 * THE SECTION
 * ===================================================================== */

/**
 * The whole thing, as one accordion on the Settings page.
 */
function paintops_render_import_requests_section(): void {
    if (!paintops_user_can_manage()) {
        return;
    }

    $step = paintops_import_req_current_step();

    $open = ($step !== 'start')
        || !empty($GLOBALS['paintops_import_req_error'])
        || !empty($GLOBALS['paintops_import_req_notice']);

    $meta = function_exists('paintops_settings_summary_right')
        ? paintops_settings_summary_right(esc_html(paintops_import_req_summary_state()))
        : '';

    echo '<details class="paintops-settings-section"' . ($open ? ' open' : '') . '>';
    echo wp_kses('<summary>Import Jobs and Quotes' . $meta . '</summary>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<div class="paintops-settings-body">';

    // Shared with the customer importer, printed once whichever section draws
    // first. Both use .paintops-import-table, so the rules must not belong to
    // one section's markup.
    if (function_exists('paintops_import_table_styles')) {
        paintops_import_table_styles();
    }

    if (!empty($GLOBALS['paintops_import_req_error'])) {
        echo '<div class="notice notice-error" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;">'
            . esc_html((string) $GLOBALS['paintops_import_req_error']) . '</p></div>';
    }
    if (!empty($GLOBALS['paintops_import_req_notice'])) {
        echo '<div class="notice notice-success" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;">'
            . esc_html((string) $GLOBALS['paintops_import_req_notice']) . '</p></div>';
    }

    switch ($step) {
        case 'map':
            paintops_import_req_render_map();
            break;
        case 'preview':
            paintops_import_req_render_preview();
            break;
        case 'done':
            paintops_import_req_render_done();
            break;
        default:
            paintops_import_req_render_start();
            break;
    }

    paintops_import_req_render_history();

    echo '</div></details>';
}

/**
 * Which screen we are on.
 */
function paintops_import_req_current_step(): string {
    if (!empty($GLOBALS['paintops_import_req_result'])) {
        return 'done';
    }
    if (!empty($GLOBALS['paintops_import_req_preview'])) {
        return 'preview';
    }
    if (!empty($GLOBALS['paintops_import_req_map'])) {
        return 'map';
    }

    return 'start';
}

/**
 * The line beside the section title when it is closed.
 */
function paintops_import_req_summary_state(): string {
    $history = paintops_import_history(1, 'requests');
    if (empty($history)) {
        return 'Not yet imported';
    }

    $row = $history[0];
    if (paintops_import_is_undone($row)) {
        return 'Last import was undone';
    }

    return number_format_i18n((int) $row->rows_added) . ' imported '
        . esc_html(paintops_fmt_date(strtotime((string) $row->created_at)));
}

/**
 * One count line on the preview, pluralized.
 *
 * "1 new customers will be created" and "1 have no date we could read" are the
 * kind of thing that makes a screen feel unfinished, and a painter reading
 * "1 requests will be added" has every right to wonder what else was not
 * checked. The number is always formatted; only the words around it change.
 */
function paintops_import_req_count_line(int $n, string $one, string $many): string {
    return '<li style="margin:0 0 4px;"><strong style="display:inline-block;min-width:3.5em;">'
        . esc_html(number_format_i18n($n)) . '</strong> '
        . esc_html($n === 1 ? $one : $many) . '</li>';
}

/* ---- Screen 1 ------------------------------------------------------- */

function paintops_import_req_render_start(): void {
    $example = add_query_arg(['paintops_import_req_dl' => 'example'], admin_url('admin.php?page=paintops-settings'));

    echo '<p>Bring your past jobs, quotes, estimates and bids in from a spreadsheet. Each row becomes a request attached to the right customer. Your file does not have to look like ours, you match up the columns on the next screen.</p>';

    // THE ORDER MATTERS AND IT IS ONE LINE. Customers first means the jobs
    // find them; jobs first means this importer creates a customer for every
    // row and the painter ends up with two of everybody.
    echo '<div class="paintops-notice" style="margin:0 0 14px;"><p style="margin:0;"><strong>Import your customers first.</strong> Then these jobs will attach to the customers you already have, instead of creating a second copy of everybody.</p></div>';

    echo '<p><a class="button" href="' . esc_url($example) . '"><span class="dashicons dashicons-download" style="vertical-align:text-bottom;"></span> Download an example file</a></p>';

    echo '<form method="post" enctype="multipart/form-data" style="margin-top:14px;">';
    echo paintops_nonce_field('paintops_import_req_upload', 'paintops_import_req_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<p><input type="file" name="paintops_import_req_file" accept=".csv,text/csv" required> ';
    echo '<button type="submit" class="button button-primary" name="paintops_import_req_step" value="upload">Continue</button></p>';
    echo '</form>';

    echo '<p class="description">CSV files only, up to ' . esc_html(number_format_i18n(PAINTOPS_IMPORT_MAX_ROWS)) . ' rows at a time. Nothing is saved until you have seen exactly what will happen.</p>';
}

/* ---- Screen 2 ------------------------------------------------------- */

function paintops_import_req_render_map(): void {
    $state = $GLOBALS['paintops_import_req_map'];

    $headers = (array) $state['headers'];
    $guess   = (array) $state['guess'];
    $samples = (array) $state['samples'];
    $token   = (string) $state['token'];
    $name    = (string) $state['name'];

    echo '<p><strong>' . esc_html($name) . '</strong> read. ' . esc_html(number_format_i18n((int) $state['rows'])) . ' rows, ' . esc_html(number_format_i18n(count($headers))) . ' columns.</p>';
    echo '<p>Tell us which of your columns is which. We have filled in the ones we recognized.</p>';

    echo '<form method="post">';
    echo paintops_nonce_field('paintops_import_req_map', 'paintops_import_req_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<input type="hidden" name="paintops_import_req_token" value="' . esc_attr($token) . '">';

    echo '<table class="form-table" role="presentation"><tbody>';

    foreach (paintops_import_request_fields() as $field => $label) {
        $chosen = array_search($field, $guess, true);
        $chosen = ($chosen === false) ? -1 : (int) $chosen;

        echo '<tr><th scope="row"><label for="paintops_import_req_f_' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td>';
        echo '<select id="paintops_import_req_f_' . esc_attr($field) . '" name="paintops_import_req_map[' . esc_attr($field) . ']">';
        echo '<option value="-1">Not in my file</option>';
        foreach ($headers as $i => $header) {
            $header = trim((string) $header);
            if ($header === '') {
                continue;
            }
            echo '<option value="' . (int) $i . '"' . selected($chosen, (int) $i, false) . '>' . esc_html($header) . '</option>';
        }
        echo '</select>';

        if ($chosen >= 0 && !empty($samples[$chosen])) {
            $shown = array_slice((array) $samples[$chosen], 0, 3);
            $shown = array_filter(array_map('trim', array_map('strval', $shown)));
            if (!empty($shown)) {
                echo '<p class="description" style="margin:4px 0 0;">Your values: ' . esc_html(implode(', ', $shown)) . '</p>';
            }
        }

        // The three fields where the storage has a shape the painter cannot
        // see, said here rather than in a legend nobody reads.
        if ($field === 'customer_name') {
            echo '<p class="description" style="margin:4px 0 0;">Use this if your file has one name column instead of two. We split on the last space, so "Mary Jo Smith" becomes Mary Jo and Smith.</p>';
        }
        if ($field === 'date') {
            echo '<p class="description" style="margin:4px 0 0;">Read as month/day/year, so 3/4/2026 is March 4th. A date we cannot read for certain is left off the schedule rather than guessed at.</p>';
        }
        if ($field === 'total') {
            echo '<p class="description" style="margin:4px 0 0;">Cents are kept. A tax figure is matched to one of your rates under Business &gt; Pricing Rules when one fits, so a two-tax quote is filed under both names.</p>';
        }
        if ($field === 'line_items') {
            echo '<p class="description" style="margin:4px 0 0;">Whatever your old system exported goes straight onto the quote, however it is formatted.</p>';
        }

        echo '</td></tr>';
    }

    echo '</tbody></table>';

    echo '<p><label><input type="checkbox" name="paintops_import_req_keep_extra" value="1" checked> Keep the columns I did not match, in each job\'s notes</label></p>';
    echo '<p class="description" style="margin-top:0;">A salesperson, a tag, a source: PaintClarity has nowhere to put those on a job, so this keeps them with the job instead of throwing them away.</p>';

    echo '<p style="margin-top:16px;"><button type="submit" class="button button-primary" name="paintops_import_req_step" value="preview">See what will happen</button> ';
    echo '<button type="submit" class="button" name="paintops_import_req_step" value="cancel">Start over</button></p>';
    echo '</form>';
}

/* ---- Screen 3 ------------------------------------------------------- */

/**
 * What will happen, in their numbers.
 *
 * The matched-by-name count is the one that has to be prominent, because it is
 * the only place this importer makes a judgement the painter might disagree
 * with, and here it is still reversible.
 */
function paintops_import_req_render_preview(): void {
    $state = $GLOBALS['paintops_import_req_preview'];

    $plan  = (array) $state['plan'];
    $token = (string) $state['token'];
    $name  = (string) $state['name'];

    $added   = (int) $plan['added'];
    $skipped = (int) $plan['skipped'];
    $total   = $added + $skipped;

    echo '<p>' . esc_html(number_format_i18n($total)) . ' rows read from <strong>' . esc_html($name) . '</strong></p>';

    echo '<ul class="paintops-import-counts" style="margin:0 0 14px;list-style:none;padding:0;">';
    echo paintops_import_req_count_line($added, 'request will be added', 'requests will be added'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes both the number and the words
    if ((int) $plan['quotes'] > 0) {
        echo paintops_import_req_count_line((int) $plan['quotes'], 'of them comes with a quote', 'of them come with a quote'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ((int) $plan['new_customers'] > 0) {
        echo paintops_import_req_count_line((int) $plan['new_customers'], 'new customer will be created', 'new customers will be created'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ((int) $plan['by_name'] > 0) {
        echo paintops_import_req_count_line((int) $plan['by_name'], 'attaches to a customer by NAME only, with no email or phone to confirm it', 'attach to a customer by NAME only, with no email or phone to confirm it'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ((int) $plan['unscheduled'] > 0) {
        echo paintops_import_req_count_line((int) $plan['unscheduled'], 'has no date we could read, and will have no date set', 'have no date we could read, and will have no date set'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ((int) $plan['bad_money'] > 0) {
        echo paintops_import_req_count_line((int) $plan['bad_money'], 'has a total we could not read as a number, and will have no total', 'have a total we could not read as a number, and will have no total'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ($skipped > 0) {
        echo paintops_import_req_count_line($skipped, 'will be skipped', 'will be skipped'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper
    }
    if ((int) $plan['ambiguous'] > 0) {
        $amb = (int) $plan['ambiguous'];
        echo '<li style="margin:0 0 4px;" class="description">' . esc_html(number_format_i18n($amb))
            . esc_html($amb === 1
                ? ' of the skipped rows names a customer you have more than one of, so we did not guess which'
                : ' of the skipped rows name a customer you have more than one of, so we did not guess which')
            . '</li>';
    }
    echo '</ul>';

    if (!empty($plan['samples'])) {
        echo '<p style="margin-bottom:4px;"><strong>The first few, as they will be saved:</strong></p>';
        echo '<div style="overflow-x:auto;margin-bottom:14px;">';
        echo '<table class="widefat striped paintops-import-table" style="min-width:560px;max-width:780px;"><thead><tr>';
        echo '<th>Customer</th><th>Matched by</th><th>Job</th><th>Date</th><th>Total</th>';
        echo '</tr></thead><tbody>';
        foreach ($plan['samples'] as $s) {
            $how = [
                'email'     => 'email',
                'phone'     => 'phone',
                'name'      => 'name only',
                'none'      => 'new customer',
            ];
            echo '<tr>';
            echo '<td>' . esc_html((string) $s['customer']) . '</td>';
            echo '<td>' . esc_html($how[(string) $s['how']] ?? (string) $s['how']) . '</td>';
            echo '<td>' . esc_html((string) $s['title']) . '</td>';
            echo '<td>' . esc_html($s['date'] !== '' ? (string) $s['date'] : 'none') . '</td>';
            echo '<td>' . ($s['total'] === null ? 'none' : esc_html('$' . number_format_i18n((float) $s['total'], 2))) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    // The matched-by-name list, downloadable, because a count is not something
    // a painter can check and a list is.
    if (!empty($plan['name_matches'])) {
        echo '<p style="margin-bottom:4px;"><strong>Attached by name only:</strong></p>';
        echo '<div style="overflow-x:auto;margin-bottom:8px;">';
        echo '<table class="widefat striped paintops-import-table" style="min-width:420px;max-width:620px;"><tbody>';
        foreach (array_slice((array) $plan['name_matches'], 0, 5) as $m) {
            echo '<tr><td>' . esc_html((string) $m['name']) . '</td><td class="description">' . esc_html((string) $m['title']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if (count((array) $plan['name_matches']) > 5) {
            echo '<p class="description" style="margin-top:0;">And ' . esc_html(number_format_i18n(count((array) $plan['name_matches']) - 5)) . ' more.</p>';
        }
    }

    if ($skipped > 0 && !empty($plan['skips'])) {
        echo '<p style="margin-bottom:4px;"><strong>Some of the rows that will be skipped:</strong></p>';
        echo '<div style="overflow-x:auto;margin-bottom:8px;">';
        echo '<table class="widefat striped paintops-import-table" style="min-width:460px;max-width:640px;"><tbody>';
        foreach (array_slice((array) $plan['skips'], 0, 3) as $row) {
            $mapped = (array) ($row['row'] ?? []);
            $who    = trim((string) ($mapped['customer_first'] ?? '') . ' ' . (string) ($mapped['customer_last'] ?? ''));
            echo '<tr><td>' . esc_html($who !== '' ? $who : '(no customer)') . '</td>';
            echo '<td class="description">' . esc_html((string) ($row['why'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>';

        $dl = wp_nonce_url(
            add_query_arg(['paintops_import_req_dl' => 'skipped'], admin_url('admin.php?page=paintops-settings')),
            'paintops_import_req_skipped'
        );
        echo '<p><a class="button" href="' . esc_url($dl) . '">Download the ' . esc_html(number_format_i18n($skipped)) . ' skipped rows</a></p>';
        echo '<p class="description" style="margin-top:2px;">Fix them in your spreadsheet and import that file afterwards. Nothing is lost by importing the rest now.</p>';
    }

    echo '<form method="post" style="margin-top:16px;">';
    echo paintops_nonce_field('paintops_import_req_run', 'paintops_import_req_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<input type="hidden" name="paintops_import_req_token" value="' . esc_attr($token) . '">';
    // INDEX => FIELD is the engine's shape. Written out as field => index
    // because that is the FORM's shape, and read back inverted again. Getting
    // this backwards in the customer importer posted map[0]=0 for every column
    // and silently lost every choice the painter had just made, while the
    // preview still showed the right numbers.
    foreach ((array) $state['map'] as $index => $field) {
        echo '<input type="hidden" name="paintops_import_req_map[' . esc_attr($field) . ']" value="' . (int) $index . '">';
    }
    echo '<input type="hidden" name="paintops_import_req_keep_extra" value="' . (!empty($state['keep_extra']) ? '1' : '0') . '">';

    // THE ONE QUESTION, and the default is the safe one. See
    // paintops_import_request_modes() for why this exists at all: without it,
    // importing a year of history craters the quote acceptance rate and fills
    // "Needs Your Attention" with hundreds of quiet quotes.
    echo '<p style="margin-bottom:4px;"><strong>What are these?</strong></p>';
    foreach (paintops_import_request_modes() as $mode => $label) {
        echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="paintops_import_req_mode" value="' . esc_attr($mode) . '"' . checked($mode, 'history', false) . '> ' . esc_html($label) . '</label>';
    }
    echo '<p class="description" style="margin:2px 0 12px;">Past work stays out of your quote acceptance rate and out of Needs Your Attention, so importing your history does not make those numbers wrong. Open quotes count in both, and you will get follow-up reminders on them.</p>';

    // is-info, not is-warning. Two amber boxes in a row read as two problems and
    // only the second one is, but the base class alone has no styling and the
    // text just floats, which is what the note on .paintops-notice.is-warning
    // in paintops-app.css warned about. Hence the neutral variant.
    echo '<div class="paintops-notice is-info" style="margin:16px 0;"><p><strong>Everything comes in as a request, never as a won job.</strong> Mark the ones you won afterwards, in one click each. Nothing here is counted as revenue until you do.</p></div>';

    if ((int) $plan['by_name'] > 0) {
        $bn = (int) $plan['by_name'];
        echo '<div class="paintops-notice is-warning" style="margin:16px 0;"><p><strong>'
            . esc_html(number_format_i18n($bn))
            . esc_html($bn === 1 ? ' of these is matched on a name alone.' : ' of these are matched on a name alone.')
            . '</strong> If two of your customers share a name we skip the row rather than guess, but a single match is still only a name. Check the list above, and if one is wrong, Undo removes the whole import.</p></div>';
    }

    if ($added > 0) {
        echo '<p><button type="submit" class="button button-primary" name="paintops_import_req_step" value="run">Import ' . esc_html(number_format_i18n($added)) . ' requests</button> ';
    } else {
        echo '<p><em>Nothing in this file would be added.</em> ';
    }
    echo '<button type="submit" class="button" name="paintops_import_req_step" value="cancel">Start over</button></p>';
    echo '</form>';
}

/* ---- After ---------------------------------------------------------- */

function paintops_import_req_render_done(): void {
    $r = (array) $GLOBALS['paintops_import_req_result'];

    // Same pluralization care as the preview. A painter who imports one row
    // should not be told "1 requests imported."
    $say = static function (int $n, string $one, string $many): string {
        return number_format_i18n($n) . ' ' . ($n === 1 ? $one : $many);
    };

    $added = (int) ($r['added'] ?? 0);
    echo '<div class="notice notice-success" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;"><strong>'
        . esc_html($say($added, 'request imported.', 'requests imported.')) . '</strong></p></div>';

    $lines = [];
    if ((int) ($r['quotes'] ?? 0) > 0) {
        $lines[] = $say((int) $r['quotes'], 'came with a quote.', 'came with a quote.');
    }
    if ((int) ($r['new_customers'] ?? 0) > 0) {
        $lines[] = $say((int) $r['new_customers'], 'new customer was created.', 'new customers were created.');
    }
    if ((int) ($r['by_name'] ?? 0) > 0) {
        $lines[] = $say((int) $r['by_name'], 'attached to a customer by name only.', 'attached to a customer by name only.');
    }
    if ((int) ($r['unscheduled'] ?? 0) > 0) {
        $lines[] = $say((int) $r['unscheduled'], 'has no date set.', 'have no date set.');
    }
    if ((int) ($r['skipped'] ?? 0) > 0) {
        $lines[] = $say((int) $r['skipped'], 'row was skipped.', 'rows were skipped.');
    }
    foreach ($lines as $line) {
        echo '<p class="description" style="margin:2px 0;">' . esc_html($line) . '</p>';
    }

    echo '<p style="margin-top:12px;"><a class="button" href="' . esc_url(paintops_app_url(['jobSearch' => 1])) . '">Go to Jobs</a></p>';
}

/* ---- Past imports --------------------------------------------------- */

function paintops_import_req_render_history(): void {
    // 'requests' only. A customer import listed here would offer an Undo that
    // calls the wrong undo function and reports that it removed nothing.
    $rows = paintops_import_history(10, 'requests');
    if (empty($rows)) {
        return;
    }

    echo '<h3 style="margin:22px 0 6px;">Job imports so far</h3>';
    echo '<div style="overflow-x:auto;">';
    echo '<table class="widefat striped paintops-import-table" style="min-width:520px;max-width:820px;"><thead><tr>';
    echo '<th>File</th><th>When</th><th>Added</th><th></th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $undone = paintops_import_is_undone($row);
        echo '<tr>';
        echo '<td>' . esc_html($row->filename !== '' ? $row->filename : 'Untitled') . '</td>';
        echo '<td>' . esc_html(paintops_fmt_date(strtotime((string) $row->created_at))) . '</td>';
        echo '<td>' . esc_html(number_format_i18n((int) $row->rows_added)) . '</td>';
        echo '<td>';
        if ($undone) {
            $note = number_format_i18n((int) $row->undone_count) . ' removed';
            if ((int) $row->undone_kept > 0) {
                $note .= ', ' . number_format_i18n((int) $row->undone_kept) . ' kept';
            }
            echo '<span class="description">Undone. ' . esc_html($note) . '</span>';
        } elseif ((int) $row->rows_added > 0) {
            echo '<form method="post" style="margin:0;" onsubmit="return confirm(' . esc_attr(wp_json_encode('Remove the ' . number_format_i18n((int) $row->rows_added) . ' requests this import added? Any that now have hours, expenses, photos or a quote of their own will be kept.')) . ');">';
            echo paintops_nonce_field('paintops_import_req_undo', 'paintops_import_req_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
            echo '<input type="hidden" name="paintops_import_req_id" value="' . (int) $row->id . '">';
            echo '<button type="submit" class="button button-small" name="paintops_import_req_step" value="undo">Undo</button>';
            echo '</form>';
        }
        echo '</td></tr>';
    }

    echo '</tbody></table></div>';
}

/* =====================================================================
 * THE HANDLER
 * ===================================================================== */

/**
 * Read the POST and set up whichever screen comes next.
 *
 * Every branch checks its own nonce and the capability before it touches a
 * file or the database. Its own field name too, so a customer-import POST and
 * a request-import POST can never be confused for one another.
 */
function paintops_import_req_handle_post(): void {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- every branch below checks its own nonce as its first act
    if (!isset($_POST['paintops_import_req_step'])) {
        return;
    }
    if (!paintops_user_can_manage()) {
        return;
    }

    $step = sanitize_key(wp_unslash($_POST['paintops_import_req_step']));
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    switch ($step) {
        case 'upload':
            paintops_import_req_do_upload();
            break;
        case 'preview':
            paintops_import_req_do_preview();
            break;
        case 'run':
            paintops_import_req_do_run();
            break;
        case 'undo':
            paintops_import_req_do_undo();
            break;
        case 'cancel':
            paintops_import_req_do_cancel();
            break;
    }
}
add_action('admin_init', 'paintops_import_req_handle_post', 20);

function paintops_import_req_do_upload(): void {
    check_admin_referer('paintops_import_req_upload', 'paintops_import_req_nonce');

    if (empty($_FILES['paintops_import_req_file']) || !is_array($_FILES['paintops_import_req_file'])) {
        paintops_import_req_error('No file arrived. Please choose a CSV file and try again.');
        return;
    }

    $file = $_FILES['paintops_import_req_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the individual members are validated below and the path is never echoed

    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        paintops_import_req_error('That file did not finish uploading. Please try again.');
        return;
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        paintops_import_req_error('That upload could not be read.');
        return;
    }

    $name  = (string) ($file['name'] ?? 'import.csv');
    $check = wp_check_filetype($name, ['csv' => 'text/csv', 'txt' => 'text/plain']);
    if (empty($check['ext'])) {
        paintops_import_req_error('That is not a CSV file. Most spreadsheet programs can save one with File, then Save As, then CSV.');
        return;
    }

    $read = paintops_import_read_csv((string) $file['tmp_name']);
    if (is_wp_error($read)) {
        paintops_import_req_error($read->get_error_message());
        return;
    }
    if (empty($read['rows'])) {
        paintops_import_req_error('That file has column headings but no rows under them.');
        return;
    }

    // The same private, deny-listed directory the customer importer uses, and
    // the same per-upload random token, so the two flows cannot collide and
    // neither file is ever reachable by URL.
    $token = paintops_import_stash((string) $file['tmp_name'], $name);
    if ($token === '') {
        paintops_import_req_error('That file could not be stored while you match the columns. Check that the plugin can write to its uploads folder.');
        return;
    }

    $samples = [];
    foreach ($read['headers'] as $i => $unused) {
        $vals = [];
        foreach (array_slice($read['rows'], 0, 8) as $row) {
            $v = isset($row[$i]) ? trim((string) $row[$i]) : '';
            if ($v !== '' && !in_array($v, $vals, true)) {
                $vals[] = $v;
            }
            if (count($vals) >= 3) {
                break;
            }
        }
        $samples[(int) $i] = $vals;
    }

    $GLOBALS['paintops_import_req_map'] = [
        'token'   => $token,
        'name'    => $name,
        'headers' => $read['headers'],
        'rows'    => count($read['rows']),
        'guess'   => paintops_import_guess_map($read['headers'], paintops_import_request_synonyms()),
        'samples' => $samples,
    ];
}

function paintops_import_req_do_preview(): void {
    check_admin_referer('paintops_import_req_map', 'paintops_import_req_nonce');

    $reload = paintops_import_req_reload();
    if ($reload === null) {
        return;
    }

    $map = paintops_import_req_read_map_post();
    if (empty($map)) {
        paintops_import_req_error('No columns were matched, so there is nothing to import. Pick at least a customer column and one of a title, a description, an address or a total.');
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
    $keep_extra = !empty($_POST['paintops_import_req_keep_extra']);

    $plan = paintops_import_request_plan($reload['rows'], $map, $reload['headers'], $keep_extra);

    // The skipped rows, for the download, held only as long as the transient.
    if (!empty($plan['skips'])) {
        set_transient('paintops_import_req_skipped_' . get_current_user_id(), $plan['skips'], HOUR_IN_SECONDS);
    } else {
        delete_transient('paintops_import_req_skipped_' . get_current_user_id());
    }

    $GLOBALS['paintops_import_req_preview'] = [
        'token'      => $reload['token'],
        'name'       => $reload['name'],
        'map'        => $map,
        'keep_extra' => $keep_extra,
        'plan'       => $plan,
    ];
}

function paintops_import_req_do_run(): void {
    check_admin_referer('paintops_import_req_run', 'paintops_import_req_nonce');

    $reload = paintops_import_req_reload();
    if ($reload === null) {
        return;
    }

    $map = paintops_import_req_read_map_post();
    if (empty($map)) {
        paintops_import_req_error('The column matching did not come through. Please start over.');
        return;
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
    $keep_extra = !empty($_POST['paintops_import_req_keep_extra']);
    $mode       = isset($_POST['paintops_import_req_mode'])
        ? sanitize_key(wp_unslash($_POST['paintops_import_req_mode']))
        : 'history';
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    $result = paintops_import_request_run($reload['rows'], $map, $reload['headers'], $keep_extra, $mode, $reload['name']);

    paintops_import_stash_clear($reload['token']);
    delete_transient('paintops_import_req_skipped_' . get_current_user_id());

    $GLOBALS['paintops_import_req_result'] = $result;
}

function paintops_import_req_do_undo(): void {
    check_admin_referer('paintops_import_req_undo', 'paintops_import_req_nonce');

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
    $id = isset($_POST['paintops_import_req_id']) ? (int) $_POST['paintops_import_req_id'] : 0;
    if ($id <= 0) {
        return;
    }

    $out = paintops_import_requests_undo($id);

    $removed = (int) $out['removed'];
    $kept    = (int) $out['kept'];

    $message = number_format_i18n($removed)
        . ($removed === 1 ? ' imported request removed.' : ' imported requests removed.');
    if ($kept > 0) {
        $message .= ' ' . number_format_i18n($kept)
            . ($kept === 1 ? ' was kept, because it has' : ' were kept, because they have')
            . ' hours, expenses, photos, a payment or a quote of their own on them now.';
    }

    $GLOBALS['paintops_import_req_notice'] = $message;
}

function paintops_import_req_do_cancel(): void {
    // Cancel throws away an upload, so it gets a nonce like everything else.
    // Either the map screen's or the preview's, because both offer the button.
    $nonce = paintops_import_req_posted_nonce();
    if (!wp_verify_nonce($nonce, 'paintops_import_req_map')
        && !wp_verify_nonce($nonce, 'paintops_import_req_run')) {
        return;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above
    $token = isset($_POST['paintops_import_req_token'])
        ? sanitize_text_field(wp_unslash($_POST['paintops_import_req_token']))
        : '';
    if ($token !== '') {
        paintops_import_stash_clear($token);
    }
    delete_transient('paintops_import_req_skipped_' . get_current_user_id());

    unset($GLOBALS['paintops_import_req_map'], $GLOBALS['paintops_import_req_preview'], $GLOBALS['paintops_import_req_result']);
}

/* =====================================================================
 * SMALL HELPERS
 * ===================================================================== */

function paintops_import_req_posted_nonce(): string {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this IS the nonce reader
    return isset($_POST['paintops_import_req_nonce'])
        ? sanitize_text_field(wp_unslash($_POST['paintops_import_req_nonce']))
        : '';
}

/**
 * Read the stashed file again for this step.
 *
 * The file is read fresh at every step rather than held in the session, so the
 * preview and the import are looking at the same bytes and neither is working
 * from a copy that could have drifted.
 */
function paintops_import_req_reload(): ?array {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce
    $token = isset($_POST['paintops_import_req_token'])
        ? sanitize_text_field(wp_unslash($_POST['paintops_import_req_token']))
        : '';

    $stash = paintops_import_stash_get($token);
    if ($stash === null) {
        paintops_import_req_error('That upload has expired. Please choose your file again.');
        return null;
    }

    $read = paintops_import_read_csv((string) $stash['path']);
    if (is_wp_error($read)) {
        paintops_import_req_error($read->get_error_message());
        return null;
    }

    return [
        'token'   => $stash['token'],
        'name'    => (string) $stash['name'],
        'headers' => $read['headers'],
        'rows'    => $read['rows'],
    ];
}

/**
 * The posted mapping as column index => field.
 *
 * INVERTED ON PURPOSE, same as the customer importer. The form posts
 * field => column because that is the shape of the screen; the engine wants
 * column => field because it walks the row. Inverting here is also what stops
 * two fields claiming the same column, which is the one thing a painter could
 * do on that screen that would quietly write the same value twice.
 */
function paintops_import_req_read_map_post(): array {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce
    $raw = isset($_POST['paintops_import_req_map']) && is_array($_POST['paintops_import_req_map'])
        ? wp_unslash($_POST['paintops_import_req_map'])
        : [];

    $fields = paintops_import_request_fields();
    $map    = [];

    foreach ($raw as $field => $index) {
        $field = sanitize_key($field);
        $index = (int) $index;
        if ($index < 0 || !isset($fields[$field])) {
            continue;
        }
        // First field wins a contested column, so the choice nearer the top of
        // the screen, which they made first, is the one that survives.
        if (isset($map[$index])) {
            continue;
        }
        $map[$index] = $field;
    }

    return $map;
}

function paintops_import_req_error(string $message): void {
    $GLOBALS['paintops_import_req_error'] = $message;
}

<?php
// Plugin Check / PHPCS: category-level exclusions with reasons (the same as the other record files).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing (which page of the list, which record to confirm); both state-changing handlers verify a per-record nonce before writing.
/**
 * Old records saved as Quote (backlog 5b, next release after 1.2.092).
 *
 * THE PROBLEM. Before 1.2.091 the edit form reset the document type when
 * the office saved a record with Current Status = Job: it wrote isBid = 0
 * and quote_label = 'quote'. That is fixed, but records damaged before the
 * fix still say Quote where the office meant Estimate or Bid.
 *
 * WHAT THIS FILE DOES (Mike 2026-11-11: "Add the read-only list and the
 * one-at-a-time change back button").
 *  1. A read-only list under Settings (hidden admin page, administrators
 *     only) of records that say Quote but were probably an Estimate or a
 *     Bid, with how sure we are, the clues in plain words, the customer,
 *     the date and a link to the record.
 *  2. A "Change back" button on SURE rows only. One record per click:
 *     a confirm page names the record and the new type, the POST carries a
 *     nonce bound to that one record id, the server checks the record still
 *     qualifies at click time, changes only that row's isBid or quote_label,
 *     and keeps a log (who, when, old and new) so the change can be undone
 *     with a one-record Undo. There is NO bulk action, NO select-all and NO
 *     endpoint that loops over records, on purpose: a change the office made
 *     on purpose can look exactly like the old damage in a small share of
 *     cases, so a person looks at each one.
 *
 *  3. "Leave as Quote" on any row (1.2.094, Mike 2026-11-27: "yes on all
 *     Product / Engineering follow-ups"). The office has checked the
 *     record and it really is a Quote: the row is hidden from the list.
 *     Nothing on the record changes. Reversible from the Hidden view or
 *     with Undo, and logged per record like a change back.
 *  4. A notice on the app's Jobs dashboard (1.2.094), administrators only,
 *     when at least one Sure record is waiting and not hidden. "Hide this"
 *     puts it away for that person. The answer is cached for 12 hours and
 *     cleared on every change, undo, hide and show, so a normal dashboard
 *     load does no scanning.
 *
 * NEVER TOUCHED: estimate revisions, prices, totals, payments, the
 * communications log and anything sent to customers. Nothing is emailed.
 *
 * FREE IN EVERY BUILD. Quote, Estimate and Bid are all free document types
 * (the edit form's Current Status choice is not gated), so the repair for
 * them is free too. No is__premium_only() block, not in @fs_premium_only.
 *
 * WHERE THE LOG LIVES. Jobs are rows in a custom table with no meta table,
 * so the per-record log is a non-autoloaded option,
 * paintops_doc_type_fix_{job id}, deleted with the job
 * (paintops_delete_job_deep). It is deliberately NOT a communications log
 * row: any comm_log row clears the dashboard's follow-up reminder for that
 * record, and this is not a contact with the customer.
 *
 * HOW SURE. The rules are the ones tested in
 * next-release/backlog-5-old-quote-records.md (98 labelled synthetic records
 * x 3 seeds: Sure was right 120 of 120, realistically 95 to 99%). Weak-only
 * clues (a word in the title) are never listed.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Rows shown per page, ids looked at per window, and the work cap per page load. */
const PAINTOPS_ODT_PER_PAGE   = 20;
const PAINTOPS_ODT_WINDOW     = 2000;
const PAINTOPS_ODT_BATCH      = 50;
const PAINTOPS_ODT_MAX_CHECK  = 300;
const PAINTOPS_ODT_MAX_WINDOWS = 10;

/** The admin page slug. Hidden from the menu; reached from Settings. */
function paintops_odt_page_url(array $args = []): string {
    return add_query_arg($args, admin_url('admin.php?page=paintops-old-quotes'));
}

/** Words the software itself wrote that name a document type, as LIKE prefixes. */
function paintops_odt_like_prefixes(): array {
    return [
        'Your signed Estimate #', 'Your signed Bid #',
        'Deposit received, Estimate #', 'Deposit received, Bid #',
        'First opened the estimate link', 'First opened the bid link',
        'Estimate For ', 'Bid For ',
    ];
}

/**
 * One window of records that say Quote and carry at least one Estimate or
 * Bid clue the software wrote (a Bid revision, or a log line naming
 * Estimate or Bid). Bounded twice: by an id range and by LIMIT.
 */
function paintops_odt_candidates(int $lo, int $below, int $limit): array {
    global $wpdb;
    $likes = [];
    $args  = [paintops_table('jobs'), $lo, $below, paintops_table('estimates'), paintops_table('comm_log')];
    foreach (paintops_odt_like_prefixes() as $p) {
        $likes[] = 'c.subject LIKE %s';
        $args[]  = $wpdb->esc_like($p) . '%';
    }
    $args[] = $limit;
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the LIKE list is a fixed set of %s placeholders; every value travels through prepare()
    $sql = $wpdb->prepare("SELECT j.id, j.custFirst, j.custLast, j.jobTitle, j.jobType, j.created_on, j.isBid, j.quote_label FROM %i j"
        . " WHERE j.id >= %d AND j.id < %d AND j.isBid = 0 AND j.quote_label = 'quote'"
        . ' AND (EXISTS (SELECT 1 FROM %i e WHERE e.jobID = j.id AND e.isBid = 1)'
        . ' OR EXISTS (SELECT 1 FROM %i c WHERE c.job_id = j.id AND (' . implode(' OR ', $likes) . ')))'
        . ' ORDER BY j.id DESC LIMIT %d', $args);
    return $wpdb->get_results($sql) ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above
}

/**
 * How sure we are that one record saved as Quote was really an Estimate or
 * a Bid. Returns null when it is not a Quote any more or has no clue.
 * The same rules as the tested detector (tools/b5-detect.php):
 *  - high: a Bid revision that is still the newest, or a signed copy,
 *    deposit receipt or opened-link line naming Estimate or Bid, with no
 *    later line the software wrote calling it a Quote;
 *  - medium: a quote email subject naming Estimate or Bid (the office can
 *    edit it), an older Bid revision, or a high clue with a later Quote;
 *  - low: title words only, or clues that disagree. Never listed.
 */
function paintops_odt_assess(int $job_id): ?array {
    global $wpdb;
    $j = $wpdb->get_row($wpdb->prepare("SELECT id, custFirst, custLast, jobTitle, jobType, created_on, isBid, quote_label FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
    if (!$j || (int) $j->isBid !== 0 || (string) $j->quote_label !== 'quote') {
        return null;
    }
    $ev = [];
    $revs = $wpdb->get_results($wpdb->prepare("SELECT estID, isBid, quoteTitle FROM %i WHERE jobID = %d ORDER BY estID DESC LIMIT 200", paintops_table('estimates'), $job_id)) ?: [];
    $revs = array_reverse($revs);
    $bid_revs = 0;
    foreach ($revs as $r) {
        $bid_revs += ((int) $r->isBid === 1) ? 1 : 0;
    }
    if ($bid_revs > 0) {
        $latest_bid = (int) end($revs)->isBid === 1;
        $ev[] = ['kind' => 'bid_revision', 'type' => 'Bid', 'strength' => $latest_bid ? 'strong' : 'medium', 'count' => $bid_revs, 'of' => count($revs)];
    }
    $logs = $wpdb->get_results($wpdb->prepare(
        "SELECT comm_type, subject, sent_at FROM %i WHERE job_id = %d"
            . " AND (comm_type = 'quote_email' OR subject LIKE %s OR subject LIKE %s OR subject LIKE %s)"
            . ' ORDER BY sent_at DESC, id DESC LIMIT 200',
        paintops_table('comm_log'), $job_id,
        $wpdb->esc_like('Your signed ') . '%', $wpdb->esc_like('Deposit received, ') . '%', $wpdb->esc_like('First opened the ') . '%')) ?: [];
    $logs = array_reverse($logs);
    $last_word = null;
    $last_at   = '';
    foreach ($logs as $l) {
        $s = (string) $l->subject;
        $w = null;
        $strength = null;
        $kind = '';
        if (preg_match('/^Your signed (Quote|Estimate|Bid) #\d+/', $s, $m)) {
            $w = $m[1]; $strength = 'strong'; $kind = 'signed';
        } elseif (preg_match('/^Deposit received, (Quote|Estimate|Bid) #\d+/', $s, $m)) {
            $w = $m[1]; $strength = 'strong'; $kind = 'deposit';
        } elseif (preg_match('/^First opened the (estimate|bid) link$/', $s, $m)) {
            // "First opened the quote link" was written for every type before
            // this release, so only the Estimate and Bid forms are clues.
            $w = ucfirst($m[1]); $strength = 'strong'; $kind = 'opened';
        } elseif ($l->comm_type === 'quote_email' && preg_match('/^(Quote|Estimate|Bid) For /', $s, $m)) {
            $w = $m[1]; $strength = 'medium'; $kind = 'emailed';
        }
        if ($w !== null) {
            $ev[] = ['kind' => $kind, 'type' => $w, 'strength' => $strength, 'subject' => $s, 'at' => (string) $l->sent_at];
            $last_word = $w;
            $last_at   = (string) $l->sent_at;
        }
    }
    $txt = strtolower($j->jobTitle . ' ' . implode(' ', array_map(static function ($r) { return (string) $r->quoteTitle; }, $revs)));
    if (preg_match('/\bbid\b/', $txt)) {
        $ev[] = ['kind' => 'title', 'type' => 'Bid', 'strength' => 'weak', 'word' => 'bid'];
    } elseif (preg_match('/\bestimate\b/', $txt)) {
        $ev[] = ['kind' => 'title', 'type' => 'Estimate', 'strength' => 'weak', 'word' => 'estimate'];
    }
    $rank = ['strong' => 3, 'medium' => 2, 'weak' => 1];
    $non_quote = array_values(array_filter($ev, static function ($e) { return $e['type'] !== 'Quote'; }));
    if (!$non_quote) {
        return null;
    }
    usort($non_quote, static function ($a, $b) use ($rank) { return $rank[$b['strength']] <=> $rank[$a['strength']]; });
    $best  = $non_quote[0];
    $types = array_values(array_unique(array_map(static function ($e) { return $e['type']; }, $non_quote)));
    $later_quote = ($last_word === 'Quote');
    $conf = $best['strength'] === 'strong' ? 'high' : ($best['strength'] === 'medium' ? 'medium' : 'low');
    if ($later_quote || count($types) > 1) {
        $conf = $conf === 'high' ? 'medium' : 'low';
    }
    $suggest = (in_array('Bid', $types, true) && $best['type'] !== 'Bid' && $best['strength'] !== 'strong') ? 'Bid' : $best['type'];
    $log = paintops_odt_log($job_id);
    $undone = false;
    foreach ($log as $entry) {
        if (($entry['action'] ?? '') === 'undo') {
            $undone = true;
        }
    }
    // The office already put this one back to Quote with Undo: that is a
    // decision, so it is never offered as Sure again.
    if ($undone && $conf === 'high') {
        $conf = 'medium';
    }
    return [
        'job'         => $j,
        'suggest'     => $suggest,
        'confidence'  => $conf,
        'later_quote' => $later_quote ? $last_at : '',
        'undone'      => $undone,
        'evidence'    => $ev,
    ];
}

/** "Jun 3, 2025" from a stored date, or '' when there is none. */
function paintops_odt_date(string $mysql): string {
    $ts = $mysql !== '' ? strtotime($mysql) : false;
    return $ts ? date_i18n('M j, Y', $ts) : '';
}

/** "an Estimate" / "a Bid" / "a Quote". */
function paintops_odt_a(string $word): string {
    return ($word === 'Estimate' ? 'an ' : 'a ') . $word;
}

/** The clues, one plain sentence each, strongest first. */
function paintops_odt_evidence_lines(array $a): array {
    $lines = [];
    $order = ['strong' => 0, 'medium' => 1, 'weak' => 2];
    $ev = $a['evidence'];
    usort($ev, static function ($x, $y) use ($order) { return $order[$x['strength']] <=> $order[$y['strength']]; });
    foreach ($ev as $e) {
        $on = isset($e['at']) && paintops_odt_date((string) $e['at']) !== '' ? ' on ' . paintops_odt_date((string) $e['at']) : '';
        switch ($e['kind']) {
            case 'bid_revision':
                $lines[] = $e['strength'] === 'strong'
                    ? sprintf('The price sheet was last saved as a Bid (%d of %d saved versions).', $e['count'], $e['of'])
                    : sprintf('Some earlier saved versions were a Bid (%d of %d), but the newest one is not.', $e['count'], $e['of']);
                break;
            case 'signed':
                $lines[] = 'The signed copy emailed' . $on . ' called it ' . paintops_odt_a($e['type']) . '.';
                break;
            case 'deposit':
                $lines[] = 'The deposit receipt' . $on . ' called it ' . paintops_odt_a($e['type']) . '.';
                break;
            case 'opened':
                $lines[] = 'The customer opened the ' . strtolower($e['type']) . ' link' . $on . '.';
                break;
            case 'emailed':
                $lines[] = 'It was emailed' . $on . ' with the subject "' . $e['subject'] . '". The subject can be typed over, so this is a weaker clue.';
                break;
            case 'title':
                $lines[] = 'The title has the word "' . $e['word'] . '" in it.';
                break;
        }
    }
    if ($a['later_quote'] !== '') {
        $lines[] = 'A later message' . (paintops_odt_date($a['later_quote']) !== '' ? ' on ' . paintops_odt_date($a['later_quote']) : '') . ' called it a Quote, so the office may have changed it on purpose.';
    }
    if (!empty($a['undone'])) {
        $lines[] = 'Someone already changed this one back and then undid it.';
    }
    return $lines;
}

/** The change log for one record, oldest first. */
function paintops_odt_log(int $job_id): array {
    $log = get_option('paintops_doc_type_fix_' . $job_id, []);
    return is_array($log) ? array_values($log) : [];
}

function paintops_odt_log_add(int $job_id, array $entry): void {
    $log   = paintops_odt_log($job_id);
    $log[] = $entry;
    $log   = array_slice($log, -20);
    $key   = 'paintops_doc_type_fix_' . $job_id;
    if (get_option($key, null) === null) {
        add_option($key, $log, '', 'no');
    } else {
        update_option($key, $log, false);
    }
    // A short index so the screen can show recent changes without searching options.
    $recent = get_option('paintops_doc_type_fix_recent', []);
    $recent = is_array($recent) ? array_values(array_diff(array_map('intval', $recent), [$job_id])) : [];
    array_unshift($recent, $job_id);
    update_option('paintops_doc_type_fix_recent', array_slice($recent, 0, 30), false);
}

/** Column values for each type, relative to Quote (isBid = 0, quote_label = 'quote'). */
function paintops_odt_fields(string $type): ?array {
    if ($type === 'Estimate') {
        return ['isBid' => 0, 'quote_label' => 'estimate'];
    }
    if ($type === 'Bid') {
        return ['isBid' => 1, 'quote_label' => 'quote'];
    }
    if ($type === 'Quote') {
        return ['isBid' => 0, 'quote_label' => 'quote'];
    }
    return null;
}

/**
 * Change ONE record from Quote back to $to ('Estimate' or 'Bid'). The
 * record must still say Quote and still be a Sure match for exactly $to,
 * checked here at click time. Only isBid or quote_label (and updated_on,
 * so an edit form someone has open sees the change) are written, with a
 * compare-and-set so a record changed in the meantime is left alone.
 * Returns ['ok' => bool, 'code' => string].
 */
function paintops_odt_change_one(int $job_id, string $to): array {
    global $wpdb;
    $new = paintops_odt_fields($to);
    if ($job_id <= 0 || $new === null || $to === 'Quote') {
        return ['ok' => false, 'code' => 'bad_request'];
    }
    $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE id = %d", paintops_table('jobs'), $job_id));
    if ($exists === 0) {
        return ['ok' => false, 'code' => 'not_found'];
    }
    $a = paintops_odt_assess($job_id);
    if (!$a || $a['confidence'] !== 'high' || $a['suggest'] !== $to) {
        return ['ok' => false, 'code' => 'no_longer'];
    }
    $done = $wpdb->query($wpdb->prepare(
        "UPDATE %i SET isBid = %d, quote_label = %s, updated_on = %s WHERE id = %d AND isBid = 0 AND quote_label = 'quote'",
        paintops_table('jobs'), $new['isBid'], $new['quote_label'], paintops_db_now(), $job_id));
    if ((int) $done !== 1) {
        return ['ok' => false, 'code' => 'no_longer'];
    }
    $why = paintops_odt_evidence_lines($a);
    paintops_odt_log_add($job_id, [
        'action' => 'change',
        'by'     => get_current_user_id(),
        'at'     => current_time('mysql'),
        'old'    => paintops_odt_fields('Quote') + ['type' => 'Quote'],
        'new'    => $new + ['type' => $to],
        'why'    => (string) ($why[0] ?? ''),
    ]);
    paintops_odt_forget_has_sure();
    return ['ok' => true, 'code' => 'changed'];
}

/**
 * Undo the last change on ONE record. Only when the last log entry is a
 * change that has not been undone and the record still has exactly the
 * values that change wrote; anything else means someone changed it again
 * since, and that newer choice is kept.
 */
function paintops_odt_undo_one(int $job_id): array {
    global $wpdb;
    if ($job_id <= 0) {
        return ['ok' => false, 'code' => 'bad_request'];
    }
    $log  = paintops_odt_log($job_id);
    $last = $log ? end($log) : null;
    if (!$last || ($last['action'] ?? '') !== 'change') {
        return ['ok' => false, 'code' => 'undo_not_possible'];
    }
    $new = (array) ($last['new'] ?? []);
    $old = (array) ($last['old'] ?? []);
    if (!isset($new['isBid'], $new['quote_label'], $old['isBid'], $old['quote_label'])) {
        return ['ok' => false, 'code' => 'undo_not_possible'];
    }
    $done = $wpdb->query($wpdb->prepare(
        "UPDATE %i SET isBid = %d, quote_label = %s, updated_on = %s WHERE id = %d AND isBid = %d AND quote_label = %s",
        paintops_table('jobs'), (int) $old['isBid'], (string) $old['quote_label'], paintops_db_now(), $job_id, (int) $new['isBid'], (string) $new['quote_label']));
    if ((int) $done !== 1) {
        return ['ok' => false, 'code' => 'undo_not_possible'];
    }
    paintops_odt_log_add($job_id, [
        'action' => 'undo',
        'by'     => get_current_user_id(),
        'at'     => current_time('mysql'),
        'old'    => $new,
        'new'    => $old,
    ]);
    paintops_odt_forget_has_sure();
    return ['ok' => true, 'code' => 'undone'];
}

/** Record ids the office chose to leave as Quote, newest first. */
function paintops_odt_hidden_ids(): array {
    $ids = get_option('paintops_doc_type_fix_hidden', []);
    return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
}

function paintops_odt_is_hidden(int $job_id): bool {
    return in_array($job_id, paintops_odt_hidden_ids(), true);
}

function paintops_odt_save_hidden(array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (get_option('paintops_doc_type_fix_hidden', null) === null) {
        add_option('paintops_doc_type_fix_hidden', $ids, '', 'no');
    } else {
        update_option('paintops_doc_type_fix_hidden', $ids, false);
    }
}

/**
 * "Leave as Quote" for ONE record: hide it from the list. The record itself
 * is not touched (no column, no "last changed" time), nothing is sent. The
 * server checks the record is still on the list (still says Quote, still a
 * Sure or Maybe match) and not hidden already.
 */
function paintops_odt_leave_one(int $job_id): array {
    global $wpdb;
    if ($job_id <= 0) {
        return ['ok' => false, 'code' => 'bad_request'];
    }
    $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE id = %d", paintops_table('jobs'), $job_id));
    if ($exists === 0) {
        return ['ok' => false, 'code' => 'not_found'];
    }
    if (paintops_odt_is_hidden($job_id)) {
        return ['ok' => false, 'code' => 'already_hidden'];
    }
    $a = paintops_odt_assess($job_id);
    if (!$a || !in_array($a['confidence'], ['high', 'medium'], true)) {
        return ['ok' => false, 'code' => 'not_listed'];
    }
    $ids = paintops_odt_hidden_ids();
    array_unshift($ids, $job_id);
    paintops_odt_save_hidden($ids);
    paintops_odt_log_add($job_id, [
        'action'  => 'leave',
        'by'      => get_current_user_id(),
        'at'      => current_time('mysql'),
        'type'    => 'Quote',
        'was'     => $a['confidence'] === 'high' ? 'Sure' : 'Maybe',
        'suggest' => (string) $a['suggest'],
    ]);
    paintops_odt_forget_has_sure();
    return ['ok' => true, 'code' => 'left'];
}

/** Put ONE hidden record back on the list (the Undo for Leave as Quote). */
function paintops_odt_show_one(int $job_id): array {
    if ($job_id <= 0) {
        return ['ok' => false, 'code' => 'bad_request'];
    }
    $ids = paintops_odt_hidden_ids();
    if (!in_array($job_id, $ids, true)) {
        return ['ok' => false, 'code' => 'not_hidden'];
    }
    paintops_odt_save_hidden(array_diff($ids, [$job_id]));
    paintops_odt_log_add($job_id, [
        'action' => 'show',
        'by'     => get_current_user_id(),
        'at'     => current_time('mysql'),
    ]);
    paintops_odt_forget_has_sure();
    return ['ok' => true, 'code' => 'shown'];
}

/** Forget the cached "is a Sure record waiting" answer for the dashboard notice. */
function paintops_odt_forget_has_sure(): void {
    delete_transient('paintops_odt_has_sure');
}

/**
 * Whether at least one Sure record is waiting and not hidden. Bounded: at
 * most 5 list pages of work, then cached for 12 hours ('1' or '0').
 */
function paintops_odt_has_sure(): bool {
    $cached = get_transient('paintops_odt_has_sure');
    if ($cached === '1' || $cached === '0') {
        return $cached === '1';
    }
    $found = false;
    $below = 0;
    for ($i = 0; $i < 5; $i++) {
        $page = paintops_odt_page($below, true);
        if ($page['rows']) {
            $found = true;
            break;
        }
        if ($page['next'] <= 0) {
            break;
        }
        $below = (int) $page['next'];
    }
    set_transient('paintops_odt_has_sure', $found ? '1' : '0', 12 * HOUR_IN_SECONDS);
    return $found;
}

/**
 * The Jobs dashboard notice (free, administrators only). Renders nothing
 * when no Sure record is waiting, when the person hid it, or for anyone
 * who cannot open the Old records page.
 */
function paintops_odt_render_dashboard_notice(): void {
    if (!current_user_can('manage_options') || !paintops_user_can_manage()) {
        return;
    }
    if (isset($_GET['dismissOldQuotes'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'paintops_dismiss_old_quotes')) {
        update_user_meta(get_current_user_id(), 'paintops_odt_notice_dismissed', '1');
        return;
    }
    if (get_user_meta(get_current_user_id(), 'paintops_odt_notice_dismissed', true) === '1') {
        return;
    }
    if (!paintops_odt_has_sure()) {
        return;
    }
    $hide_url = wp_nonce_url(add_query_arg('dismissOldQuotes', '1'), 'paintops_dismiss_old_quotes');
    echo '<div class="po-start-here po-odt-dash-notice" role="region" aria-label="Old records saved as Quote">';
    echo '<div class="po-start-head"><h3>Some old records may have the wrong label</h3><a class="po-start-hide" href="' . esc_url($hide_url) . '" title="Hide this notice">Hide this</a></div>';
    echo '<p class="po-start-intro">An older version of PaintClarity relabeled some Estimates and Bids as Quotes by mistake. Check them and change them back, one at a time. Nothing is sent to your customers.</p>';
    echo '<p style="margin:0;"><a class="paintops-btn paintops-btn-primary" href="' . esc_url(paintops_odt_page_url(['show' => 'sure'])) . '">Check old records</a></p>';
    echo '</div>';
}

/**
 * The record id from a POST, or 0. A list (job_id[]) is refused outright:
 * these handlers take exactly one record.
 */
function paintops_odt_posted_job_id(): int {
    $raw = $_POST['job_id'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read only to pick the per-record nonce action; cast to an int below; the caller verifies the nonce before writing
    if (!is_scalar($raw) || !preg_match('/^\d{1,10}$/', (string) $raw)) {
        return 0;
    }
    return (int) $raw;
}

function paintops_odt_handle_change(): void {
    if (!paintops_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to change records.', 'paintops'), '', ['response' => 403]);
    }
    $job_id = paintops_odt_posted_job_id();
    if ($job_id <= 0) {
        wp_die(esc_html__('Pick one record to change.', 'paintops'), '', ['response' => 400]);
    }
    check_admin_referer('paintops_odt_change_' . $job_id);
    $to = sanitize_text_field(wp_unslash($_POST['to'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above
    $r  = paintops_odt_change_one($job_id, $to);
    wp_safe_redirect(paintops_odt_page_url(['odt_done' => $r['code'], 'odt_job' => $job_id]));
    exit;
}
add_action('admin_post_paintops_odt_change', 'paintops_odt_handle_change');

function paintops_odt_handle_undo(): void {
    if (!paintops_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to change records.', 'paintops'), '', ['response' => 403]);
    }
    $job_id = paintops_odt_posted_job_id();
    if ($job_id <= 0) {
        wp_die(esc_html__('Pick one record to change.', 'paintops'), '', ['response' => 400]);
    }
    check_admin_referer('paintops_odt_undo_' . $job_id);
    $r = paintops_odt_undo_one($job_id);
    wp_safe_redirect(paintops_odt_page_url(['odt_done' => $r['code'], 'odt_job' => $job_id]));
    exit;
}
add_action('admin_post_paintops_odt_undo', 'paintops_odt_handle_undo');

function paintops_odt_handle_leave(): void {
    if (!paintops_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to change records.', 'paintops'), '', ['response' => 403]);
    }
    $job_id = paintops_odt_posted_job_id();
    if ($job_id <= 0) {
        wp_die(esc_html__('Pick one record to change.', 'paintops'), '', ['response' => 400]);
    }
    check_admin_referer('paintops_odt_leave_' . $job_id);
    $r = paintops_odt_leave_one($job_id);
    wp_safe_redirect(paintops_odt_page_url(['odt_done' => $r['code'], 'odt_job' => $job_id]));
    exit;
}
add_action('admin_post_paintops_odt_leave', 'paintops_odt_handle_leave');

function paintops_odt_handle_show(): void {
    if (!paintops_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to change records.', 'paintops'), '', ['response' => 403]);
    }
    $job_id = paintops_odt_posted_job_id();
    if ($job_id <= 0) {
        wp_die(esc_html__('Pick one record to change.', 'paintops'), '', ['response' => 400]);
    }
    check_admin_referer('paintops_odt_show_' . $job_id);
    $r = paintops_odt_show_one($job_id);
    $back = ['odt_done' => $r['code'], 'odt_job' => $job_id];
    if (isset($_POST['from']) && sanitize_key(wp_unslash($_POST['from'])) === 'hidden') { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above
        $back['show'] = 'hidden';
    }
    wp_safe_redirect(paintops_odt_page_url($back));
    exit;
}
add_action('admin_post_paintops_odt_show', 'paintops_odt_handle_show');

/** Hidden admin page (no menu item), the way the Welcome page is registered. */
function paintops_odt_register_page(): void {
    $hook = add_submenu_page('', 'Old records saved as Quote', 'Old records saved as Quote', 'manage_options', 'paintops-old-quotes', 'paintops_odt_render_page');
    if ($hook) {
        add_action('load-' . $hook, 'paintops_odt_page_title');
    }
}
add_action('admin_menu', 'paintops_odt_register_page');

function paintops_odt_page_title(): void {
    global $title;
    // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads $title for the admin <title>; a hidden page must supply it
    $title = 'Old records saved as Quote';
    add_action('admin_head', 'paintops_odt_no_page_fade');
}

/**
 * No cross-page fade on this screen. WordPress 7 turns on the browser's
 * page-to-page fade for every wp-admin screen (@view-transition
 * {navigation: auto}, wp-admin/css/view-transitions.css). Going from the
 * list to the confirm page, the old list then fades out OVER the confirm
 * box for a moment, so its rows and buttons show through the question the
 * office is answering. Only this screen opts out; printed in admin_head,
 * after core's rule, so it is the one the browser uses.
 */
function paintops_odt_no_page_fade(): void {
    echo '<style id="paintops-odt-no-page-fade">@view-transition{navigation:none}</style>' . "\n";
}

/**
 * One page of the list. Walks record ids downward from $below in windows,
 * so every page load does a bounded amount of work however big the site is.
 * Returns ['rows' => [...], 'next' => int (0 = nothing older), 'checked' => int].
 */
function paintops_odt_page(int $below, bool $sure_only): array {
    global $wpdb;
    $J = paintops_table('jobs');
    $min = (int) $wpdb->get_var($wpdb->prepare('SELECT MIN(id) FROM %i', $J));
    if ($below <= 0) {
        $below = (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', $J)) + 1;
    }
    $rows = [];
    $checked = 0;
    $windows = 0;
    $hidden = array_flip(paintops_odt_hidden_ids()); // left as Quote by the office
    $cursor = $below;
    while ($cursor > $min && count($rows) < PAINTOPS_ODT_PER_PAGE && $checked < PAINTOPS_ODT_MAX_CHECK && $windows < PAINTOPS_ODT_MAX_WINDOWS) {
        $lo = max($min, $cursor - PAINTOPS_ODT_WINDOW);
        $batch = paintops_odt_candidates($lo, $cursor, PAINTOPS_ODT_BATCH);
        $stopped_early = false;
        foreach ($batch as $c) {
            $cursor = (int) $c->id;
            $checked++;
            $a = isset($hidden[(int) $c->id]) ? null : paintops_odt_assess((int) $c->id);
            if ($a && ($a['confidence'] === 'high' || (!$sure_only && $a['confidence'] === 'medium'))) {
                $rows[] = $a;
            }
            if (count($rows) >= PAINTOPS_ODT_PER_PAGE || $checked >= PAINTOPS_ODT_MAX_CHECK) {
                $stopped_early = true;
                break;
            }
        }
        if (!$stopped_early && count($batch) < PAINTOPS_ODT_BATCH) {
            $cursor = $lo; // this whole window is done
            $windows++;
        }
    }
    return ['rows' => $rows, 'next' => $cursor > $min ? $cursor : 0, 'checked' => $checked];
}

/** The plain words for a result code after a change or an undo. */
function paintops_odt_notice(string $code, int $job_id): array {
    $ref = '#' . $job_id;
    switch ($code) {
        case 'changed':
            return ['success', sprintf('Done. %s now says %s. Nothing was sent to the customer.', $ref, paintops_doc_type_label_for_job($job_id))];
        case 'undone':
            return ['success', sprintf('Undone. %s says Quote again.', $ref)];
        case 'no_longer':
            return ['warning', sprintf('Nothing was changed. %s no longer qualifies for a change back: someone may have changed it already, or the clues changed. Open the record to set the type by hand if needed.', $ref)];
        case 'not_found':
            return ['warning', sprintf('Nothing was changed. %s was not found.', $ref)];
        case 'undo_not_possible':
            return ['warning', sprintf('Nothing was changed. %s was changed again after that, so Undo is not available. Open the record to set the type by hand.', $ref)];
        case 'left':
            return ['success', sprintf('Done. %s stays a Quote and is hidden from this list. Nothing on the record changed.', $ref)];
        case 'shown':
            return ['success', sprintf('%s is back on the list.', $ref)];
        case 'already_hidden':
            return ['warning', sprintf('Nothing was changed. %s is already hidden.', $ref)];
        case 'not_hidden':
            return ['warning', sprintf('Nothing was changed. %s is not hidden.', $ref)];
        case 'not_listed':
            return ['warning', sprintf('Nothing was changed. %s is not on this list any more.', $ref)];
    }
    return ['warning', 'Nothing was changed.'];
}

/** The few columns the screen shows for one record, or null. */
function paintops_odt_job_row(int $job_id): ?object {
    global $wpdb;
    $j = $wpdb->get_row($wpdb->prepare('SELECT id, custFirst, custLast, jobTitle FROM %i WHERE id = %d LIMIT 1', paintops_table('jobs'), $job_id));
    return $j ?: null;
}

function paintops_odt_record_name(object $j): string {
    $title = trim((string) $j->jobTitle);
    return '#' . (int) $j->id . ($title !== '' ? ', ' . $title : '');
}

function paintops_odt_customer(object $j): string {
    return trim((string) $j->custFirst . ' ' . (string) $j->custLast);
}

/** A one-record POST button. */
function paintops_odt_button(string $action, int $job_id, string $label, array $extra = [], string $class = 'button'): string {
    $h  = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="paintops-odt-inline">';
    $h .= '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    $h .= '<input type="hidden" name="job_id" value="' . esc_attr((string) $job_id) . '">';
    foreach ($extra as $k => $v) {
        $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
    }
    $h .= wp_nonce_field($action . '_' . $job_id, '_wpnonce', true, false);
    $h .= '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
    return $h;
}

function paintops_odt_render_page(): void {
    if (!paintops_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to view this page.', 'paintops'), '', ['response' => 403]);
    }
    // settings-accordion carries the scoped full-outline rule for core notices
    // inside .paintops-admin-wrap (no thick left stripe).
    paintops_enqueue_style('settings-accordion');
    paintops_enqueue_style('old-doc-types');
    echo '<div class="wrap paintops-admin-wrap paintops-odt">';
    echo '<h1>Old records saved as Quote</h1>';
    $done = isset($_GET['odt_done']) ? sanitize_key(wp_unslash($_GET['odt_done'])) : '';
    $done_job = isset($_GET['odt_job']) ? absint($_GET['odt_job']) : 0;
    if ($done !== '' && $done_job > 0) {
        [$kind, $msg] = paintops_odt_notice($done, $done_job);
        echo '<div class="notice notice-' . esc_attr($kind) . ' paintops-odt-notice"><p>' . esc_html($msg) . '</p>';
        if ($done === 'changed') {
            echo wp_kses(paintops_odt_button('paintops_odt_undo', $done_job, 'Undo'), paintops_odt_kses());
        } elseif ($done === 'left') {
            echo wp_kses(paintops_odt_button('paintops_odt_show', $done_job, 'Undo'), paintops_odt_kses());
        }
        echo '</div>';
    }

    $confirm = isset($_GET['confirm']) ? absint($_GET['confirm']) : 0;
    if ($confirm > 0) {
        paintops_odt_render_confirm($confirm, isset($_GET['to']) ? sanitize_text_field(wp_unslash($_GET['to'])) : '');
        echo '</div>';
        return;
    }

    echo '<p class="paintops-odt-intro">' . esc_html(paintops_odt_intro_text()) . ' Looking at this list changes nothing.</p>';
    echo '<ul class="paintops-odt-key">';
    echo '<li><span class="paintops-odt-badge is-sure">Sure</span> The software wrote down at the time that it was an Estimate or a Bid, for example on the signed copy. You can change these back, one record at a time.</li>';
    echo '<li><span class="paintops-odt-badge is-maybe">Maybe</span> There is a clue, but the office may have picked Quote on purpose. Open the record and change the type yourself if it is wrong.</li>';
    echo '<li><strong>Leave as Quote</strong> If you checked a record and it really is a Quote, click Leave as Quote. It is hidden from this list and nothing on it changes. You can bring it back from Hidden.</li>';
    echo '</ul>';
    echo '<p class="paintops-odt-intro">Changing a record back never sends anything to the customer and never changes prices, payments or totals.</p>';

    $show = isset($_GET['show']) ? sanitize_key(wp_unslash($_GET['show'])) : '';
    $sure_only = $show === 'sure';
    $hidden_count = count(paintops_odt_hidden_ids());
    $below = isset($_GET['before']) ? absint($_GET['before']) : 0;
    $pageno = isset($_GET['pg']) ? max(1, absint($_GET['pg'])) : 1;
    $base = $sure_only ? ['show' => 'sure'] : [];
    echo '<p class="paintops-odt-filter">Show: ';
    $views = ['' => 'All', 'sure' => 'Sure only'];
    if ($hidden_count > 0 || $show === 'hidden') {
        $views['hidden'] = sprintf('Hidden (%d)', $hidden_count);
    }
    $links = [];
    foreach ($views as $key => $label) {
        $links[] = ($show === $key || ($key === '' && !isset($views[$show])))
            ? '<strong>' . esc_html($label) . '</strong>'
            : '<a href="' . esc_url(paintops_odt_page_url($key !== '' ? ['show' => $key] : [])) . '">' . esc_html($label) . '</a>';
    }
    echo implode(' | ', $links); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each part escaped just above
    echo '</p>';

    if ($show === 'hidden') {
        paintops_odt_render_hidden($pageno);
        paintops_odt_render_recent();
        echo '</div>';
        return;
    }

    $page = paintops_odt_page($below, $sure_only);
    if (!$page['rows']) {
        echo '<p class="paintops-odt-empty">' . esc_html($pageno > 1 ? 'No more records to show.' : 'No old records need a look. Every record that says Quote either is a Quote or has no clue saying otherwise.') . '</p>';
    } else {
        echo '<table class="widefat striped paintops-odt-table"><thead><tr>';
        echo '<th scope="col">Record</th><th scope="col">Customer</th><th scope="col">Date</th><th scope="col">Was probably</th><th scope="col">How sure</th><th scope="col">Why we think so</th><th scope="col"><span class="screen-reader-text">Action</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($page['rows'] as $a) {
            $j = $a['job'];
            $id = (int) $j->id;
            $sure = $a['confidence'] === 'high';
            echo '<tr>';
            echo '<td data-label="Record"><a href="' . esc_url(paintops_app_url(['viewEid' => $id])) . '">' . esc_html(paintops_odt_record_name($j)) . '</a>';
            echo ' <span class="paintops-odt-now">Says Quote now' . ((int) $j->jobType === 2 ? ', status Job' : '') . '</span></td>';
            echo '<td data-label="Customer">' . esc_html(paintops_odt_customer($j)) . '</td>';
            echo '<td data-label="Date">' . esc_html(paintops_odt_date((string) $j->created_on)) . '</td>';
            echo '<td data-label="Was probably"><strong>' . esc_html($a['suggest']) . '</strong></td>';
            echo '<td data-label="How sure"><span class="paintops-odt-badge ' . ($sure ? 'is-sure">Sure' : 'is-maybe">Maybe') . '</span></td>';
            echo '<td data-label="Why we think so"><ul class="paintops-odt-why">';
            foreach (paintops_odt_evidence_lines($a) as $line) {
                echo '<li>' . esc_html($line) . '</li>';
            }
            echo '</ul></td><td class="paintops-odt-action">';
            if ($sure) {
                echo '<a class="button button-primary" href="' . esc_url(paintops_odt_page_url(['confirm' => $id, 'to' => $a['suggest']])) . '">' . esc_html('Change back to ' . $a['suggest']) . '</a>';
            } else {
                echo '<a class="button" href="' . esc_url(paintops_app_url(['viewEid' => $id])) . '">Open the record</a>';
            }
            echo wp_kses(paintops_odt_button('paintops_odt_leave', $id, 'Leave as Quote', [], 'button paintops-odt-leave'), paintops_odt_kses());
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<p class="paintops-odt-pages">';
    if ($pageno > 1) {
        echo '<a class="button" href="' . esc_url(paintops_odt_page_url($base)) . '">First page</a> ';
    }
    if ($page['next'] > 0) {
        // A full page means there may be more right behind it. A short page
        // means this load hit its work limit before the oldest record.
        $label = count($page['rows']) >= PAINTOPS_ODT_PER_PAGE ? 'Next page' : 'Keep looking in older records';
        echo '<a class="button" href="' . esc_url(paintops_odt_page_url($base + ['before' => $page['next'], 'pg' => $pageno + 1])) . '">' . esc_html($label) . '</a>';
    }
    echo '</p>';

    paintops_odt_render_recent();
    echo '</div>';
}

/** The one plain explanation, used on the list and in Settings (1.2.094 wording). */
function paintops_odt_intro_text(): string {
    return 'Older versions of PaintClarity had a mistake: setting an Estimate or a Bid to Job could relabel it as a Quote. That is fixed. These old records say Quote now, but they were probably an Estimate or a Bid.';
}

/** The Hidden view: records left as Quote, newest first, 20 per page, each with Show it again. */
function paintops_odt_render_hidden(int $pageno): void {
    $ids = paintops_odt_hidden_ids();
    $total = count($ids);
    $ids = array_slice($ids, ($pageno - 1) * PAINTOPS_ODT_PER_PAGE, PAINTOPS_ODT_PER_PAGE);
    if (!$ids) {
        echo '<p class="paintops-odt-empty">Nothing is hidden. Records you leave as Quote show up here.</p>';
        return;
    }
    echo '<p class="paintops-odt-intro">You checked these and left them as Quote. They stay off the list. Click Show it again to put one back.</p>';
    echo '<table class="widefat striped paintops-odt-table paintops-odt-hidden"><thead><tr><th scope="col">Record</th><th scope="col">Customer</th><th scope="col">The list thought</th><th scope="col">Hidden by</th><th scope="col">When</th><th scope="col"><span class="screen-reader-text">Action</span></th></tr></thead><tbody>';
    foreach ($ids as $job_id) {
        $j = paintops_odt_job_row($job_id);
        $leave = null;
        foreach (array_reverse(paintops_odt_log($job_id)) as $entry) {
            if (($entry['action'] ?? '') === 'leave') {
                $leave = $entry;
                break;
            }
        }
        $user = $leave ? get_userdata((int) ($leave['by'] ?? 0)) : false;
        $at = $leave ? strtotime((string) ($leave['at'] ?? '')) : false;
        $thought = $leave && !empty($leave['suggest']) ? $leave['suggest'] . ' (' . ($leave['was'] ?? 'Maybe') . ')' : '';
        echo '<tr><td data-label="Record">' . ($j ? '<a href="' . esc_url(paintops_app_url(['viewEid' => $job_id])) . '">' . esc_html(paintops_odt_record_name($j)) . '</a>' : esc_html('#' . $job_id)) . '</td>';
        echo '<td data-label="Customer">' . esc_html($j ? paintops_odt_customer($j) : '') . '</td>';
        echo '<td data-label="The list thought">' . esc_html($thought) . '</td>';
        echo '<td data-label="Hidden by">' . esc_html($user ? $user->display_name : 'Someone') . '</td>';
        echo '<td data-label="When">' . esc_html($at ? date_i18n('M j, Y g:i a', $at) : '') . '</td><td class="paintops-odt-action">';
        echo wp_kses(paintops_odt_button('paintops_odt_show', $job_id, 'Show it again', ['from' => 'hidden']), paintops_odt_kses());
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    echo '<p class="paintops-odt-pages">';
    if ($pageno > 1) {
        echo '<a class="button" href="' . esc_url(paintops_odt_page_url(['show' => 'hidden'])) . '">First page</a> ';
    }
    if ($total > $pageno * PAINTOPS_ODT_PER_PAGE) {
        echo '<a class="button" href="' . esc_url(paintops_odt_page_url(['show' => 'hidden', 'pg' => $pageno + 1])) . '">Next page</a>';
    }
    echo '</p>';
}

function paintops_odt_kses(): array {
    return [
        'form'   => ['method' => true, 'action' => true, 'class' => true],
        'input'  => ['type' => true, 'name' => true, 'value' => true, 'id' => true],
        'button' => ['type' => true, 'class' => true],
    ];
}

function paintops_odt_render_confirm(int $job_id, string $to): void {
    $back = '<p><a class="button" href="' . esc_url(paintops_odt_page_url()) . '">Back to the list</a></p>';
    $a = paintops_odt_assess($job_id);
    if (!$a || $a['confidence'] !== 'high' || $a['suggest'] !== $to) {
        echo '<div class="notice notice-warning"><p>' . esc_html(sprintf('#%d no longer qualifies for a change back, so there is nothing to confirm. Open the record to set the type by hand if needed.', $job_id)) . '</p></div>';
        echo wp_kses_post($back);
        return;
    }
    $j = $a['job'];
    $why = paintops_odt_evidence_lines($a);
    echo '<div class="paintops-odt-confirm">';
    echo '<h2>' . esc_html(sprintf('Change #%d back to %s?', $job_id, paintops_odt_a($to))) . '</h2>';
    echo '<p><strong>Record:</strong> <a href="' . esc_url(paintops_app_url(['viewEid' => $job_id])) . '">' . esc_html(paintops_odt_record_name($j)) . '</a></p>';
    echo '<p><strong>Customer:</strong> ' . esc_html(paintops_odt_customer($j)) . '</p>';
    echo '<p><strong>Now says:</strong> Quote. <strong>Will say:</strong> ' . esc_html($to) . '.</p>';
    echo '<p><strong>Why we think it was ' . esc_html(paintops_odt_a($to)) . ':</strong> ' . esc_html(implode(' ', $why)) . '</p>';
    echo '<ul class="paintops-odt-promise">';
    echo '<li>' . esc_html(sprintf('Only this one record changes. From now on its customer page, emails and PDF say %s.', $to)) . '</li>';
    echo '<li>Nothing is sent to the customer.</li>';
    echo '<li>Prices, payments and totals stay exactly the same.</li>';
    echo '<li>You can undo it from this screen.</li>';
    echo '</ul><div class="paintops-odt-confirm-actions">';
    echo wp_kses(paintops_odt_button('paintops_odt_change', $job_id, sprintf('Yes, change #%d to %s', $job_id, $to), ['to' => $to], 'button button-primary'), paintops_odt_kses());
    echo ' <a class="button" href="' . esc_url(paintops_odt_page_url()) . '">No, go back</a>';
    echo '</div></div>';
}

function paintops_odt_render_recent(): void {
    $recent = get_option('paintops_doc_type_fix_recent', []);
    $recent = is_array($recent) ? array_slice(array_map('intval', $recent), 0, 10) : [];
    $items = [];
    foreach ($recent as $job_id) {
        $log = paintops_odt_log($job_id);
        $last = $log ? end($log) : null;
        if (!$last) {
            continue;
        }
        $items[] = [$job_id, $last, paintops_odt_job_row($job_id)];
    }
    if (!$items) {
        return;
    }
    echo '<h2 class="paintops-odt-recent-title">Recent changes</h2><table class="widefat striped paintops-odt-table paintops-odt-recent"><thead><tr><th scope="col">Record</th><th scope="col">What changed</th><th scope="col">Who</th><th scope="col">When</th><th scope="col"><span class="screen-reader-text">Action</span></th></tr></thead><tbody>';
    foreach ($items as [$job_id, $last, $j]) {
        $user = get_userdata((int) ($last['by'] ?? 0));
        $who  = $user ? $user->display_name : 'Someone';
        if ($last['action'] === 'undo') {
            $what = 'Undo: back to ' . ($last['new']['type'] ?? '');
        } elseif ($last['action'] === 'leave') {
            $what = 'Left as Quote, hidden from the list';
        } elseif ($last['action'] === 'show') {
            $what = 'Put back on the list';
        } else {
            $what = 'Changed from ' . ($last['old']['type'] ?? '') . ' to ' . ($last['new']['type'] ?? '');
        }
        $name = $j ? paintops_odt_record_name($j) . ' (' . paintops_odt_customer($j) . ')' : '#' . $job_id;
        echo '<tr><td data-label="Record"><a href="' . esc_url(paintops_app_url(['viewEid' => $job_id])) . '">' . esc_html($name) . '</a></td>';
        echo '<td data-label="What changed">' . esc_html($what) . '</td><td data-label="Who">' . esc_html($who) . '</td>';
        $at = strtotime((string) ($last['at'] ?? ''));
        echo '<td data-label="When">' . esc_html($at ? date_i18n('M j, Y g:i a', $at) : '') . '</td><td class="paintops-odt-action">';
        if ($last['action'] === 'change' && paintops_doc_type_label_for_job($job_id) === ($last['new']['type'] ?? '')) {
            echo wp_kses(paintops_odt_button('paintops_odt_undo', $job_id, 'Undo'), paintops_odt_kses());
        } elseif ($last['action'] === 'leave' && paintops_odt_is_hidden($job_id)) {
            echo wp_kses(paintops_odt_button('paintops_odt_show', $job_id, 'Undo'), paintops_odt_kses());
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}

/** The Settings page entry that leads here (free, administrators only). */
function paintops_render_old_doc_types_settings_section(): void {
    if (!paintops_user_can_manage()) {
        return;
    }
    echo '<details class="paintops-settings-section">';
    echo wp_kses('<summary>Old Records Saved as Quote' . (function_exists('paintops_settings_summary_right') ? paintops_settings_summary_right('') : '') . '</summary>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<div class="paintops-settings-body">';
    echo '<p>' . esc_html(paintops_odt_intro_text()) . ' Check which old records were probably an Estimate or a Bid, and change them back one at a time.</p>';
    echo '<p><a class="button" href="' . esc_url(paintops_odt_page_url()) . '">Check old records</a></p>';
    echo '</div></details>';
}

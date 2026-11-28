<?php
/**
 * PaintClarity - Offline Time Clock (offline write support, tier 3, slice 1)
 *
 * Tiers 1 and 2 let a painter READ the app and their jobs with no signal.
 * This is the first WRITE: punching the Time Clock (Check In / Check Out)
 * off-signal, then syncing when the phone is back online.
 *
 * How it works
 * ------------
 * When the Time Clock form is submitted with no connectivity, the page
 * intercepts the submit (instead of letting it fail), records the action
 * in an on-device outbox (IndexedDB) stamped with the moment it was
 * tapped, and updates the button/notice locally. Whenever the app is
 * online (on load and on the browser's "online" event) it drains the
 * outbox to an idempotent endpoint that applies each entry using that
 * tap-time, not the sync-time, so an 8am check-in logs 8am even if it
 * syncs at 5pm.
 *
 * Safety
 * ------
 * The endpoint is idempotent (see paintops_checkin_apply_in/out in
 * job-checkin.php): a retried entry cannot double-log. Each sync request
 * carries a fresh page nonce and re-checks paintops_user_can_checkin(),
 * so an entry can only ever apply what that user could have done live.
 * When online, submits are NOT intercepted at all, the existing live
 * form flow is untouched.
 *
 * Scope: Time Clock only for now. Expenses, notes, and photos are later
 * slices that will reuse this same outbox-and-sync pattern.
 */

if (!defined('ABSPATH')) exit;

/**
 * Idempotent endpoint that applies one queued Time Clock action for the
 * current user. Logged-in only; the action is user-specific and re-gated
 * per job. Returns JSON {ok:true,result:...} on success. Terminal client
 * errors use 4xx so the queue drops the entry instead of retrying it
 * forever; transient/server errors use 5xx so it retries later.
 */
/**
 * The site's UTC offset AT THE PUNCH, in seconds. A tap queued Saturday
 * night and synced after the clocks changed on Sunday used to take
 * Sunday's offset and land an hour off (DST audit 2026-10-26).
 */
function paintops_timeclock_site_offset(int $ts): int {
    try {
        return wp_timezone()->getOffset(new DateTimeImmutable('@' . $ts));
    } catch (Exception $e) {
        return current_time('timestamp') - time();
    }
}

/**
 * The client punch ID ledger (backlog 2, after 1.2.092). Every punch the
 * phone sends carries its own ID (op_id, made when the painter tapped).
 * The first time an ID is applied, its result is kept here; a retry of
 * the same ID (the reply was lost, the phone timed out, the page was
 * reloaded) gets that same result back and changes nothing, so hours can
 * never be counted twice. Kept per user, 30 days, newest 300.
 */
function paintops_timeclock_clean_op_id(string $raw): string {
    $id = preg_replace('/[^A-Za-z0-9\-]/', '', $raw);
    return substr((string) $id, 0, 64);
}
function paintops_timeclock_ledger_get(int $user_id, string $op_id): ?array {
    if ($op_id === '') {
        return null;
    }
    $all = get_user_meta($user_id, 'paintops_tc_applied', true);
    return (is_array($all) && isset($all[$op_id]) && is_array($all[$op_id])) ? $all[$op_id] : null;
}
function paintops_timeclock_ledger_put(int $user_id, string $op_id, array $response): void {
    if ($op_id === '') {
        return;
    }
    $all = get_user_meta($user_id, 'paintops_tc_applied', true);
    $all = is_array($all) ? $all : [];
    $response['t'] = time();
    $all[$op_id] = $response;
    $cut = time() - 30 * DAY_IN_SECONDS;
    $all = array_filter($all, static function ($r) use ($cut) { return is_array($r) && (int) ($r['t'] ?? 0) >= $cut; });
    if (count($all) > 300) {
        uasort($all, static function ($a, $b) { return (int) $a['t'] <=> (int) $b['t']; });
        $all = array_slice($all, -300, null, true);
    }
    update_user_meta($user_id, 'paintops_tc_applied', $all);
}
/**
 * One punch ID at a time: a retry that arrives while the first try is
 * still being written waits its turn (409, the phone tries again) instead
 * of racing it. add_option() is an atomic insert, so only one request
 * holds the lock; a lock older than a minute is treated as abandoned.
 */
function paintops_timeclock_lock(string $op_id): bool {
    if ($op_id === '') {
        return true;
    }
    $key = 'paintops_tc_lock_' . md5($op_id);
    if (add_option($key, time(), '', 'no')) {
        return true;
    }
    $at = (int) get_option($key, 0);
    if ($at > 0 && $at < time() - 60) {
        delete_option($key);
        return add_option($key, time(), '', 'no');
    }
    return false;
}
function paintops_timeclock_unlock(string $op_id): void {
    if ($op_id !== '') {
        delete_option('paintops_tc_lock_' . md5($op_id));
    }
}
/** Send a punch result, remembering it under its punch ID first when it is final. */
function paintops_timeclock_finish(int $user_id, string $op_id, array $response, int $status = 200): void {
    if ($status === 200) {
        paintops_timeclock_ledger_put($user_id, $op_id, $response);
    }
    paintops_timeclock_unlock($op_id);
    wp_send_json($response, $status);
}

function paintops_timeclock_sync_endpoint(): void {
    if (!is_user_logged_in()) {
        wp_send_json(['ok' => false, 'error' => 'auth'], 401);
    }

    $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'paintops_timeclock_sync')) {
        wp_send_json(['ok' => false, 'error' => 'nonce'], 403);
    }

    $job_id    = isset($_POST['job_id']) ? (int) $_POST['job_id'] : 0;
    $op        = isset($_POST['op']) ? sanitize_text_field(wp_unslash($_POST['op'])) : '';
    $client_ts = isset($_POST['client_ts']) ? (int) $_POST['client_ts'] : 0;
    // The punch's own ID (see the ledger above) and whether it was tapped
    // with signal (live) or queued off-signal.
    $op_id     = paintops_timeclock_clean_op_id(isset($_POST['op_id']) ? (string) wp_unslash($_POST['op_id']) : '');
    $live      = !empty($_POST['live']);
    // The painter who made the tap (security audit, held release). On a
    // shared phone, a tap saved by one painter must never be applied under
    // whoever is signed in when signal comes back. 403 keeps it on the
    // phone for its own painter. Old taps saved before this carry no ID.
    $tap_uid   = isset($_POST['uid']) ? absint($_POST['uid']) : 0;
    if ($tap_uid > 0 && $tap_uid !== (int) get_current_user_id()) {
        wp_send_json(['ok' => false, 'error' => 'other_user'], 403);
    }

    if ($job_id <= 0 || !in_array($op, ['in', 'out', 'complete'], true) || $client_ts <= 0) {
        wp_send_json(['ok' => false, 'error' => 'bad_request'], 400);
    }

    // A tap time more than a day in the future is nonsense (bad device
    // clock); fall back to server now rather than logging a future entry.
    if ($client_ts > time() + DAY_IN_SECONDS) {
        $client_ts = time();
    }

    // Mark Job Complete queued off-signal (backlog 3) has its own gate.
    if ($op === 'complete') {
        paintops_timeclock_sync_complete($job_id, $client_ts, $op_id);
    }

    if (!function_exists('paintops_user_can_checkin') || !paintops_user_can_checkin($job_id)) {
        // 422, not 403: the painter is no longer on this job, which is about
        // the PUNCH, not the session. The phone drops the entry and says so;
        // a 403 kept it and wedged every later punch behind it (bad-day
        // audit 2026-10-26).
        wp_send_json(['ok' => false, 'error' => 'perm'], 422);
    }

    // A PUNCH OLDER THAN A WEEK IS NOT APPLIED (1.2.080, audit 2026-10-13,
    // Mike's decision 20): a phone that sat in a drawer and then synced a
    // tap from last month would write hours the office had already
    // reconciled by hand. An administrator's own punch is still taken
    // (they are correcting the books, not reporting a shift). 410 is
    // terminal for the queue: the client drops the entry and tells the
    // painter to give the office the times.
    if ($client_ts < time() - 7 * DAY_IN_SECONDS && !current_user_can('manage_options')) {
        wp_send_json(['ok' => false, 'error' => 'stale'], 410);
    }

    $user_id = (int) get_current_user_id();

    // Already applied: hand back the first answer, change nothing.
    $seen = paintops_timeclock_ledger_get($user_id, $op_id);
    if ($seen !== null) {
        unset($seen['t']);
        $seen['replay'] = true;
        wp_send_json($seen);
    }
    if (!paintops_timeclock_lock($op_id)) {
        wp_send_json(['ok' => false, 'error' => 'busy'], 409);
    }
    $seen = paintops_timeclock_ledger_get($user_id, $op_id);
    if ($seen !== null) {
        paintops_timeclock_unlock($op_id);
        unset($seen['t']);
        $seen['replay'] = true;
        wp_send_json($seen);
    }

    if ($op === 'in') {
        // Convert the device's REAL epoch to the local pseudo-epoch the
        // checkin module now expects (timezone refactor, 2026-07-21); the
        // future-timestamp clamp above stays real-vs-real on purpose.
        // false = do not re-test the job's state (2026-09-16). A queued
        // punch was made while the job was still open, possibly hours ago
        // with no signal, and the client silently drops anything this
        // endpoint refuses, so enforcing the completed-job rule here would
        // quietly lose a real session. The live button enforces it; see
        // paintops_job_accepts_checkin().
        // A LIVE tap (made with signal, backlog 2) keeps the live button's
        // rule: a job marked complete takes no new check-in. A queued
        // off-signal punch still skips it (see above).
        // Buffered: a database error notice is HTML, and HTML in front of
        // the JSON made the phone misread the answer (backlog 2).
        ob_start();
        $r = paintops_checkin_apply_in($job_id, $user_id, $client_ts + paintops_timeclock_site_offset($client_ts), $live);
        ob_end_clean();
        if ($r['status'] === 'error') {
            paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'db'], 500);
        }
        if ($r['status'] === 'job_closed') {
            paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'job_closed', 'message' => __('This job is marked complete, so there is nothing left to check in to. If that is wrong, ask the office to reopen it.', 'paintops')], 422);
        }
        // opened / already_open / duplicate are all "the intent is now
        // recorded", so the queue can drop the entry.
        paintops_timeclock_finish($user_id, $op_id, ['ok' => true, 'result' => $r['status'], 'message' => $r['status'] === 'already_open'
            ? __('You were already checked in to this job.', 'paintops')
            : __('Check-in saved.', 'paintops')]);
    }

    ob_start();
    $r = paintops_checkin_apply_out($job_id, $user_id, $client_ts + paintops_timeclock_site_offset($client_ts));
    ob_end_clean();
    if ($r['status'] === 'error') {
        paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'db'], 500);
    }
    // none / closed / closed_no_hours are all terminal for the queue.
    $hours = isset($r['logged_hours']) ? (float) $r['logged_hours'] : null;
    if ($r['status'] === 'closed') {
        /* translators: %s: hours, e.g. 3.50 */
        $msg = __('Hours saved.', 'paintops') . ' ' . sprintf(__('Logged %s hours.', 'paintops'), number_format((float) $hours, 2));
    } elseif ($r['status'] === 'closed_no_hours') {
        /* translators: %s: hours, e.g. 3.50 */
        $msg = sprintf(__('Checked out, but the hours could not be saved. Please give the office %s hours so they can add them.', 'paintops'), number_format((float) $hours, 2));
    } else {
        $msg = __('You were not checked in to this job, so there was nothing to check out of.', 'paintops');
    }
    paintops_timeclock_finish($user_id, $op_id, [
        'ok'      => true,
        'result'  => $r['status'],
        'hours'   => $hours,
        'message' => $msg,
    ]);
}
add_action('wp_ajax_paintops_timeclock_sync', 'paintops_timeclock_sync_endpoint');

/**
 * A Mark Job Complete tapped with no signal (backlog 3, after 1.2.092).
 * Same outbox, same punch ID ledger and lock as the Time Clock, so a retry
 * cannot complete twice or email the office twice. Applied only when it is
 * still exactly what the painter saw: the job is still an active Job and
 * nobody has changed it since the page was loaded (data-po-seen). If the
 * office changed it in the meantime, nothing is applied and the painter is
 * told to look again, because completing a job the office just reopened
 * would undo their decision. Same one-week limit as queued punches.
 */
function paintops_timeclock_sync_complete(int $job_id, int $client_ts, string $op_id): void {
    global $wpdb;
    if (!function_exists('paintops_user_can_view_job') || !paintops_user_can_view_job($job_id)
        || !function_exists('paintops_worker_mark_job_complete')) {
        wp_send_json(['ok' => false, 'error' => 'perm', 'message' => __('You are no longer on this job, so it could not be marked complete. Please tell the office.', 'paintops')], 422);
    }
    if ($client_ts < time() - 7 * DAY_IN_SECONDS && !current_user_can('manage_options')) {
        wp_send_json(['ok' => false, 'error' => 'stale', 'message' => __('A Mark Job Complete saved on this phone was more than a week old, so it was not sent. Please tell the office the job is finished.', 'paintops')], 410);
    }
    $user_id = (int) get_current_user_id();
    $seen = paintops_timeclock_ledger_get($user_id, $op_id);
    if ($seen !== null) {
        unset($seen['t']);
        $seen['replay'] = true;
        wp_send_json($seen);
    }
    if (!paintops_timeclock_lock($op_id)) {
        wp_send_json(['ok' => false, 'error' => 'busy'], 409);
    }
    $job = $wpdb->get_row($wpdb->prepare("SELECT id, jobType, completed, updated_on FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
    if (!$job) {
        paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'missing', 'message' => __('This job no longer exists, so it could not be marked complete.', 'paintops')], 422);
    }
    if ((int) $job->completed === 1) {
        paintops_timeclock_finish($user_id, $op_id, ['ok' => true, 'result' => 'already', 'message' => __('This job was already marked complete.', 'paintops')]);
    }
    $page_saw = isset($_POST['seen']) ? sanitize_text_field(wp_unslash($_POST['seen'])) : '';
    if ((int) $job->jobType !== 2 || ($page_saw !== '' && $page_saw !== (string) $job->updated_on)) {
        paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'changed', 'message' => __('The office changed this job while you were offline, so it was not marked complete. Look at the job again and tap Mark Job Complete if it is finished.', 'paintops')], 422);
    }
    ob_start();
    $r = paintops_worker_mark_job_complete($job_id);
    ob_end_clean();
    if ($r['status'] === 'error') {
        paintops_timeclock_finish($user_id, $op_id, ['ok' => false, 'error' => 'db'], 500);
    }
    $msg = $r['status'] === 'completed'
        ? ($r['mail'] ? __('Job marked complete. The office has been told.', 'paintops') : __('Job marked complete, but the office email could not be sent. Please tell the office directly.', 'paintops'))
        : (string) $r['message'];
    $resp = ['ok' => true, 'result' => $r['status'], 'message' => $msg];
    if ($r['status'] === 'completed' && !$r['mail']) {
        $resp['notice'] = 'warn'; // shown in the warning colour, not "saved" green
    }
    paintops_timeclock_finish($user_id, $op_id, $resp);
}

/**
 * A fresh nonce for the outbox drain (2026-09-29 audit, P1). The job page
 * is served from the service worker's cache, so its PAINTOPS_TC.nonce can
 * be older than WordPress's 24-hour nonce life. The old drain sent that
 * stale nonce, got a 403, and DELETED the queued punch: a painter's whole
 * day, gone with no message. Now the drain asks here first, and a 401/403
 * keeps the entry for the next attempt instead of dropping it.
 */
function paintops_timeclock_nonce_endpoint(): void {
    if (!is_user_logged_in()) {
        wp_send_json(['ok' => false, 'error' => 'auth'], 401);
    }
    wp_send_json(['ok' => true, 'nonce' => wp_create_nonce('paintops_timeclock_sync'), 'uid' => (int) get_current_user_id()]);
}
add_action('wp_ajax_paintops_timeclock_nonce', 'paintops_timeclock_nonce_endpoint');

/**
 * Whether to print the offline Time Clock client on this request. Only
 * on the front-end app page (same detection the rest of the PWA uses).
 */
function paintops_timeclock_is_app_page(): bool {
    if (function_exists('paintops_pwa_is_app_page')) {
        return paintops_pwa_is_app_page();
    }
    if (is_admin() || !is_singular()) {
        return false;
    }
    $post = get_post();
    return $post && has_shortcode((string) $post->post_content, 'paintops_app');
}

/**
 * Enqueue the offline Time Clock client on app pages. Config (ajax URL +
 * a fresh nonce) rides along as an inline before-fragment so the static
 * script file (assets/js/pwa-timeclock.js) needs no PHP interpolation.
 *
 * Formerly printed from wp_footer at priority 21, which is too late to
 * enqueue (footer scripts print at priority 20); both gates used there
 * (app-page detection + logged-in) are already decidable at
 * wp_enqueue_scripts time, so the whole thing enqueues from here and the
 * script still executes in the footer as before.
 */
function paintops_timeclock_enqueue_assets(): void {
    if (!paintops_timeclock_is_app_page() || !is_user_logged_in()) {
        return;
    }
    $config = [
        'ajax'  => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('paintops_timeclock_sync'),
        // Who is signed in, so a shared phone sends each painter's own taps only.
        'uid'   => (int) get_current_user_id(),
        // The script's own wording, in the painter's language (1.2.083);
        // the script falls back to English when a key is missing.
        'i18n'  => [
            'checkIn'       => __('Check In', 'paintops'),
            'checkOut'      => __('Check Out', 'paintops'),
            'savedOffline'  => __('Saved offline', 'paintops'),
            'inSaved'       => __('Checked in and saved on your phone. It will sync automatically when you are back online.', 'paintops'),
            'outSaved'      => __('Check-out saved on your phone. It will sync automatically when you are back online.', 'paintops'),
            'saveFailed'    => __('Could not save offline on this device. Please try again when you have signal.', 'paintops'),
            'inWaiting'     => __('A check-in is saved on your phone, waiting to sync.', 'paintops'),
            'outWaiting'    => __('A check-out is saved on your phone, waiting to sync.', 'paintops'),
            'stalled'       => __('Your saved check-ins have not reached the office yet. Open this page again once you are online and signed in; they will send automatically.', 'paintops'),
            'staleOne'      => __('A check-in or check-out saved on this phone was more than a week old and could not be sent. Please give the office the times so they can be entered by hand.', 'paintops'),
            /* translators: %d: number of saved check-ins or check-outs */
            'staleMany'     => __('%d check-ins or check-outs saved on this phone were more than a week old and could not be sent. Please give the office the times so they can be entered by hand.', 'paintops'),
            'notOnJob'      => __('A check-in or check-out saved on this phone was for a job you are no longer on, so it could not be sent. Please give the office the times.', 'paintops'),
            // Live taps that could not reach the office yet (backlog 2).
            'saving'        => __('Saving...', 'paintops'),
            'notSaved'      => __('Your hours aren\'t saved yet. We\'ll keep trying. Don\'t close this page.', 'paintops'),
            'notSavedLogin' => __('Your hours aren\'t saved yet because you are signed out. Sign in again on this phone and they will send. Don\'t close this page.', 'paintops'),
            'hoursSaved'    => __('Hours saved.', 'paintops'),
            'inSavedLive'   => __('Check-in saved.', 'paintops'),
            'completeQueued'  => __('You\'re offline. We\'ll mark this job complete when you\'re back online.', 'paintops'),
            'completeWaiting' => __('Mark Job Complete is saved on your phone. We\'ll send it when you\'re back online.', 'paintops'),
            'completeSending' => __('Marking this job complete...', 'paintops'),
            'completeNoStore' => __('You\'re offline and this phone cannot save it. Tap Mark Job Complete again when you\'re back online.', 'paintops'),
            'leaveWarn'     => __('Your hours are not saved yet. Stay on this page so we can keep trying.', 'paintops'),
        ],
    ];
    paintops_enqueue_style('pwa-timeclock');
    paintops_enqueue_script('pwa-timeclock', 'window.PAINTOPS_TC = ' . wp_json_encode($config) . ';');
}
add_action('wp_enqueue_scripts', 'paintops_timeclock_enqueue_assets');

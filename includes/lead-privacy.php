<?php
/** Shared retained request data, privacy and cleanup. No intake or paid feature UI. */
if (!defined('ABSPATH')) { exit; }
const PAINTOPS_QUARANTINE_RETENTION_DAYS = 30;

function paintops_lead_statuses(): array {
    return [
        'new'       => 'New',
        'converted' => 'Converted',
        'dismissed' => 'Dismissed',
        'spam'      => 'Spam',
    ];
}

function paintops_lead_spam_reasons(): array {
    return [
        'honeypot'  => 'Filled in a field that is hidden from people',
        'timing'    => 'Form filled out faster than the time you set',
        'ip_cap'    => 'Too many requests from the same internet address',
        'email_cap' => 'Too many requests from the same email address',
        'turnstile' => 'Did not pass the Cloudflare check',
        'pattern'   => 'Looked automated: the name, the script of the message and links in it',
        'manual'    => 'You marked it as spam',
    ];
}

function paintops_lead_spam_reason_label(string $reason): string {
    $all = paintops_lead_spam_reasons();
    return (string) ($all[$reason] ?? '');
}

function paintops_leads_table_ready(): bool {
    // Memoized. Three nav renderers ask on every page of the app, and each
    // of them asked twice (once here, once through
    // paintops_leads_can_manage()), so an uncached answer was six identical
    // SHOW TABLES per page load. Same pattern as
    // paintops_evidence_table_ready() in receipt-evidence.php.
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('paintops_table_exists')) {
        // Not cached: the helper's file may simply not have loaded yet.
        return false;
    }

    $t     = paintops_table('leads');
    $ready = ($t !== '' && paintops_table_exists($t));

    return $ready;
}

function paintops_lead_custom_answers($lead): array {
    $raw = is_object($lead) ? ($lead->custom_fields ?? '') : (string) $lead;
    $raw = trim((string) $raw);
    if ($raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    $out = [];
    foreach ($decoded as $label => $value) {
        if (is_array($value) || is_object($value)) {
            continue;
        }
        $label = trim((string) $label);
        if ($label === '') {
            continue;
        }
        $out[$label] = (string) $value;
    }

    return $out;
}

function paintops_lead_retention_run(): void {
    global $wpdb;

    if (!paintops_leads_table_ready()) {
        return;
    }

    $table = paintops_table('leads');

    $saved = get_option('paintops_lead_settings', []);
    $days = max(0, min(3650, (int) (is_array($saved) ? ($saved['spam_days'] ?? 30) : 30)));
    if ($days > 0) {
        $cutoff = paintops_window_start('-' . $days . ' days');

        $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE status = %s AND created_at < %s",
            $table, 'spam', $cutoff));
    }

    // The internet address a request came from, cleared on the owner's
    // own schedule. The number is the Privacy section's one IP control,
    // shared with quote signing rather than duplicated here, so a shop
    // sets it once. Off by default like its neighbors there.
    //
    // The flood cap is untouched by this: it only ever asks about the
    // last hour, and the shortest window this setting allows is a month.
    if (function_exists('paintops_privacy_settings')) {
        $ip_months = (int) (paintops_privacy_settings()['accept_ip_months'] ?? 0);
        if ($ip_months > 0) {
            $ip_cutoff = paintops_window_start('-' . $ip_months . ' months');

            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET submitted_ip = '' WHERE submitted_ip <> '' AND created_at < %s",
                $table, $ip_cutoff));
        }
    }
}

function paintops_quarantine_cutoff(): int {
    return time() - PAINTOPS_QUARANTINE_RETENTION_DAYS * DAY_IN_SECONDS;
}

function paintops_quarantine_table(): string {
    return paintops_table('leads') . '_quarantine';
}

function paintops_quarantine_ready(): bool {
    return paintops_table_exists(paintops_quarantine_table());
}

function paintops_quarantine_purge(bool $force = false): void {
    if (!$force && (int) get_option('paintops_quarantine_last_purge', 0) > time() - HOUR_IN_SECONDS) { return; }
    global $wpdb;
    if (paintops_quarantine_ready()) {
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %d', paintops_quarantine_table(), paintops_quarantine_cutoff())) === false) { return; }
    }
    if ($wpdb->last_error !== '') { return; }
    $like = $wpdb->esc_like('paintops_quarantine_lock_') . '%';
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS SIGNED) < %d', $wpdb->options, $like, time() - 300));
    $budget = get_option('paintops_quarantine_budget', []);
    if (is_array($budget) && !empty($budget['day']) && $budget['day'] < gmdate('Ymd', time() - 2 * DAY_IN_SECONDS)) {
        delete_option('paintops_quarantine_budget');
    }
    update_option('paintops_quarantine_last_purge', time(), false);
}

function paintops_quarantine_reason_text(string $reason): string {
    $labels = [
        'turnstile_notoken' => 'The spam check did not finish.',
        'turnstile_unavailable' => 'The spam check service could not be reached.',
        'turnstile_fail' => 'The request did not pass the spam check.',
        'turnstile_hostname' => 'The spam check setup needs attention.',
        'turnstile_action' => 'The spam check setup needs attention.',
    ];
    return $labels[$reason] ?? 'The spam check could not approve this request.';
}

function paintops_quarantine_privacy_ids(string $email, ?bool &$failed = null): array {
    global $wpdb;
    $failed = false;
    if (!is_email($email)) { return []; }
    if (!paintops_quarantine_ready()) { $failed = $wpdb->last_error !== ''; return []; }
    $phones = [];
    $customers = paintops_privacy_customer_ids($email);
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    foreach ($customers as $id) {
        $phone = $wpdb->get_var($wpdb->prepare('SELECT phone FROM %i WHERE id = %d', paintops_table('customers'), $id));
        if ($wpdb->last_error !== '') { $failed = true; return []; }
        $digits = paintops_phone_digits((string) $phone);
        if ($digits !== '') { $phones[] = $digits; }
    }
    $sql = 'SELECT id FROM %i WHERE email = %s'; $args = [paintops_quarantine_table(), $email];
    if ($phones) { $sql .= ' OR phone_digits IN (' . implode(',', array_fill(0, count($phones), '%s')) . ')'; $args = array_merge($args, $phones); }
    $ids = $wpdb->get_col($wpdb->prepare($sql, $args));
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    return array_map('intval', $ids);
}

function paintops_quarantine_erase(string $email) {
    global $wpdb;
    $removed = false;
    $ids = paintops_quarantine_privacy_ids($email, $failed);
    if ($failed) { return new WP_Error('paintops_quarantine_erasure', 'Unverified request details could not be checked. Other customer data was not changed. Repair the database and run erasure again.'); }
    foreach ($ids as $id) {
        $deleted = $wpdb->delete(paintops_quarantine_table(), ['id'=>$id], ['%d']);
        if ($deleted === false) { return new WP_Error('paintops_quarantine_erasure', 'Some unverified request details could not be deleted. Other customer data was not changed. Repair the database and run erasure again.', ['items_removed'=>$removed]); }
        $removed = $deleted > 0 || $removed;
    }
    return $removed;
}

function paintops_quarantine_export(string $email, int $page = 1) {
    $items = [];
    if ($page === 1) {
        global $wpdb;
        $ids = paintops_quarantine_privacy_ids($email, $failed);
        if ($failed) { return new WP_Error('paintops_quarantine_export', 'Unverified request details could not be exported. Repair the database and run the export again.'); }
        foreach ($ids as $id) {
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND created_at >= %d', paintops_quarantine_table(), $id, paintops_quarantine_cutoff()));
            if ($wpdb->last_error !== '') { return new WP_Error('paintops_quarantine_export', 'Unverified request details could not be exported. Repair the database and run the export again.'); }
            if (!$row) { continue; }
            $items[] = ['group_id'=>'paintops-unverified','group_label'=>'Unverified quote requests','item_id'=>'paintops-unverified-' . $id,'data'=>[['name'=>'Submitted details','value'=>$row->payload],['name'=>'Spam check result','value'=>paintops_quarantine_reason_text((string) $row->reason)],['name'=>'Received','value'=>wp_date('c', (int) $row->created_at)]]];
        }
    }
    return ['data'=>$items,'done'=>true];
}

add_action('paintops_privacy_retention', 'paintops_lead_retention_run');
add_action('init', 'paintops_quarantine_purge', 16);
add_action('paintops_privacy_retention', static function () { paintops_quarantine_purge(true); });
add_filter('wp_privacy_personal_data_exporters', static function ($exporters) {
    $exporters['paintops-unverified'] = ['exporter_friendly_name'=>'PaintClarity unverified quote requests','callback'=>'paintops_quarantine_export'];
    return $exporters;
});
add_action('admin_init', static function () {
    if (function_exists('wp_add_privacy_policy_content')) {
        wp_add_privacy_policy_content('PaintClarity', '<p>Requests that could not pass the spam check are saved separately in Unverified requests for office review. They are set to be deleted 30 days after they arrive. Deletion can be delayed if PaintClarity is turned off or WordPress scheduled tasks are not working. Saved details include the contact information and project notes supplied on the form, custom answers, the form page address, the spam check result and the time received. To help limit spam, the site also keeps a protected code made from the sender\'s internet address, not the address itself. No automatic reply is sent to the customer. Office alert emails link to the private review list without including the customer\'s details. Requests you add to Leads then follow the normal rules for keeping lead records. Website backups may still hold older copies.</p>');
    }
});

/**
 * The old wp-admin Unverified requests screen (admin.php?page=paintops-
 * unverified) is retired in 1.2.094. The list is the Unverified tab on the
 * app's Quote Requests screen now (Mike 2026-11-27). Old links, bookmarks
 * and alert emails forward there, keeping the page number. Lives in this
 * file because it loads in every build, so a Free site with an old link
 * lands on the Quote Requests screen instead of a WordPress error. The tab
 * itself does all the permission checks; this only forwards.
 */
function paintops_unverified_legacy_target(): string {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect
    $args = ['leads' => 1, 'show' => 'unverified'];
    $qpage = absint($_GET['qpage'] ?? 0);
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ($qpage > 1) { $args['qpage'] = min(10000, $qpage); }
    return function_exists('paintops_app_url') ? paintops_app_url($args) : add_query_arg($args, home_url('/'));
}

function paintops_unverified_legacy_redirect(): void {
    global $pagenow;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page !== 'paintops-unverified' || ($pagenow ?? '') !== 'admin.php' || wp_doing_ajax() || is_network_admin()) { return; }
    wp_safe_redirect(paintops_unverified_legacy_target(), 302);
    exit;
}
// WordPress refuses an unregistered admin page before admin_init runs,
// so forward on the refusal too. Whichever comes first wins.
add_action('admin_page_access_denied', 'paintops_unverified_legacy_redirect', 0);
add_action('admin_init', 'paintops_unverified_legacy_redirect', 0);

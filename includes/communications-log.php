<?php
// Plugin Check / PHPCS: category-level exclusions with reasons (the same four as paintops.php, where this code lived until the 1.2.083 slimming pass).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing and filter parameters (which screen/record to show); every state-changing handler verifies a nonce before writing.
/**
 * Included File: Communications Log helpers
 *
 * The write side of the communications log (paintops_log_communication()
 * and the manual Record-a-contact save/update/delete), the read side
 * (paintops_get_job_communications(), paintops_get_communication()), the
 * type / confidence / channel labels, and the two AJAX loggers the quote
 * screen and the contact pills call (wp_ajax_paintops_log_quote_text,
 * wp_ajax_paintops_log_contact).
 *
 * Moved verbatim out of paintops.php in the 1.2.083 second slimming pass
 * (2026-10-20). Loaded from the main file right after includes/schema.php,
 * so every function here exists at the same moment it always did. The
 * painter-facing Communication History screen is includes/job-communications.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Append one row to the communications log. Fire-and-forget: a logging
 * failure must never break the send that just succeeded, so no return
 * value and no error surfacing. Call AFTER wp_mail() reports success.
 */
function paintops_log_communication(array $args): void {
    global $wpdb;
    $wpdb->insert(paintops_table('comm_log'), [
        'job_id'      => (int) ($args['job_id'] ?? 0),
        'estimate_id' => (int) ($args['estimate_id'] ?? 0),
        'invoice_id'  => (int) ($args['invoice_id'] ?? 0),
        'comm_type'   => sanitize_key($args['comm_type'] ?? ''),
        'recipient'   => sanitize_text_field((string) ($args['recipient'] ?? '')),
        'subject'     => mb_substr(sanitize_text_field((string) ($args['subject'] ?? '')), 0, 255),
        'sent_by'     => get_current_user_id(),
        'sent_at'     => current_time('mysql'),
    ], ['%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s']);
}

/**
 * Newest-first communications for one job.
 *
 * Ordered by WHEN THE CONTACT HAPPENED, not when the row was written,
 * which is why occurred_at falls back to sent_at: a call remembered on
 * Friday belongs on Tuesday where it happened, while every row logged
 * before occurred_at existed is NULL and keeps its old position exactly.
 *
 * $limit 0 means no cap. The job view's drawer keeps the historic 50;
 * the Communications page passes 0 because a log you cannot see all of
 * is not a log.
 */
function paintops_get_job_communications(int $job_id, int $limit = 50): array {
    global $wpdb;
    if ($job_id <= 0) {
        return [];
    }
    $table = paintops_table('comm_log');
    if ($limit > 0) {
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE job_id = %d ORDER BY COALESCE(occurred_at, sent_at) DESC, id DESC LIMIT %d",
            $table, $job_id, $limit)) ?: [];
    }
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE job_id = %d ORDER BY COALESCE(occurred_at, sent_at) DESC, id DESC",
        $table, $job_id)) ?: [];
}

/**
 * One log row, or null. Used by the edit and delete paths, which must
 * confirm the row belongs to the job in the URL before touching it.
 */
function paintops_get_communication(int $id): ?object {
    global $wpdb;
    if ($id <= 0) {
        return null;
    }
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM %i WHERE id = %d", paintops_table('comm_log'), $id));
    return $row ?: null;
}

/**
 * Correct a hand-written entry.
 *
 * Refuses anything the platform wrote. That refusal is the integrity of
 * the whole log: if a confirmed send could be rewritten afterwards, no
 * row in the table would mean anything, and "confirmed" would be a
 * label rather than a fact. The correction stamps edited_at/edited_by
 * so the page can show that a row was changed rather than presenting
 * the new version as if it were the original.
 */
function paintops_update_manual_communication(int $id, array $args): bool {
    global $wpdb;
    $row = paintops_get_communication($id);
    if (!$row || (string) ($row->entry_source ?? 'system') !== 'manual') {
        return false;
    }
    $type = sanitize_key((string) ($args['comm_type'] ?? ''));
    if (!array_key_exists($type, paintops_comm_manual_types())) {
        return false;
    }
    $occurred = trim((string) ($args['occurred_at'] ?? ''));
    $ts       = $occurred !== '' ? strtotime($occurred) : false;
    $now_ts   = (int) current_time('timestamp');
    if ($ts === false || $ts > $now_ts) {
        $ts = strtotime((string) ($row->occurred_at ?: $row->sent_at)) ?: $now_ts;
    }
    return (bool) $wpdb->update(paintops_table('comm_log'), [
        'comm_type'   => $type,
        'direction'   => ((string) ($args['direction'] ?? 'out') === 'in') ? 'in' : 'out',
        'recipient'   => mb_substr(sanitize_text_field((string) ($args['recipient'] ?? '')), 0, 191),
        'subject'     => mb_substr(sanitize_text_field((string) ($args['subject'] ?? '')), 0, 255),
        'note'        => sanitize_textarea_field((string) ($args['note'] ?? '')),
        'occurred_at' => gmdate('Y-m-d H:i:s', $ts),
        'edited_at'   => current_time('mysql'),
        'edited_by'   => get_current_user_id(),
    ], ['id' => $id], ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d'], ['%d']);
}

/** Remove a hand-written entry. Platform rows are refused, as above. */
function paintops_delete_manual_communication(int $id): bool {
    global $wpdb;
    $row = paintops_get_communication($id);
    if (!$row || (string) ($row->entry_source ?? 'system') !== 'manual') {
        return false;
    }
    return (bool) $wpdb->delete(paintops_table('comm_log'), ['id' => $id], ['%d']);
}

/** Human label for a comm_type slug. */
function paintops_comm_type_label(string $type): string {
    $labels = [
        'quote_email'    => 'Quote emailed',
        'followup_email' => 'Follow-up emailed',
        'invoice_email'  => 'Invoice emailed',
        'reminder_email' => 'Payment reminder emailed',
        'review_request' => 'Review request emailed',
        'quote_text'     => 'Texted',
        'call_click'     => 'Called',
        'text_click'     => 'Texted',
        'email_click'    => 'Emailed',
        'office_call_click'  => 'Called the office',
        'office_text_click'  => 'Texted the office',
        'office_email_click' => 'Emailed the office',
        'manual_call'    => 'Phone call',
        'manual_sms'     => 'Text message',
        'manual_email'   => 'Email',
        'manual_person'  => 'In person',
        'manual_other'   => 'Other contact',
        // Customer actions on the public quote page (2026-09-29 audit):
        // the log promised "everything about this job in one place" and
        // said "None yet" after a customer had viewed, signed and declined.
        'quote_viewed'   => 'Quote opened by customer',
        'quote_accepted' => 'Quote accepted and signed by customer',
        'quote_declined' => 'Quote declined by customer',
        'quote_deposit'  => 'Deposit paid online',
        'invoice_paid'   => 'Invoice paid online',
        // The customer's own confirmations (1.2.080, decision 5a).
        'accept_confirm_email'  => 'Acceptance confirmation emailed to customer',
        'deposit_receipt_email' => 'Deposit receipt emailed to customer',
        'invoice_receipt_email' => 'Paid-invoice receipt emailed',
    ];
    return $labels[$type] ?? ucwords(str_replace('_', ' ', $type));
}

/**
 * The kinds of contact someone can record by hand.
 *
 * These are the ways a painting business actually talks to a customer
 * that the platform has no way to witness: a call from a personal
 * phone, a text thread, an email pasted into Gmail, a conversation in
 * the driveway. Recording them is the whole point of the log; the value
 * is in HAVING the history, and the page is careful never to present a
 * hand-written row as though the platform had confirmed it.
 */
function paintops_comm_manual_types(): array {
    return [
        'manual_call'   => __('Phone call', 'paintops'),
        'manual_sms'    => __('Text message', 'paintops'),
        'manual_email'  => __('Email', 'paintops'),
        'manual_person' => __('In person', 'paintops'),
        'manual_other'  => __('Other', 'paintops'),
    ];
}

/**
 * How much a log row is actually worth as evidence.
 *
 * This is the distinction Mike drew and the reason the page exists:
 * "There are confirmed system messages... There are also unconfirmed
 * ways of communicating... All are good ways to communicate, but no way
 * to verify." Before this, a review request the platform genuinely sent
 * and a tel: link somebody tapped rendered as identical rows.
 *
 * Three levels, derived rather than stored, because for every existing
 * row the comm_type already determines the answer and a stored column
 * would just be a second copy that could disagree:
 *
 *   confirmed  the platform composed it and handed it to wp_mail
 *   opened     a link was tapped; what happened after is unknowable
 *   recorded   a person says it happened
 *
 * Note "confirmed" means SENT, not delivered and certainly not read.
 * Nothing in this plugin can know either, and the page says so.
 */
function paintops_comm_confidence($row): array {
    $type   = (string) ($row->comm_type ?? '');
    $source = (string) ($row->entry_source ?? 'system');

    if ($source === 'manual') {
        return ['key' => 'recorded', 'label' => 'Recorded by hand', 'confirmed' => false];
    }
    if (in_array($type, ['call_click', 'text_click', 'email_click', 'quote_text', 'quote_viewed'], true)) {
        return ['key' => 'opened', 'label' => 'Link opened', 'confirmed' => false];
    }
    return ['key' => 'confirmed', 'label' => 'Sent by PaintClarity', 'confirmed' => true];
}

/**
 * Which channel a row travelled on, for grouping and for the icon.
 * Derived from comm_type so legacy rows classify without a backfill.
 */
function paintops_comm_channel(string $type): string {
    if (in_array($type, ['manual_call', 'call_click'], true))                       { return 'phone'; }
    if (in_array($type, ['manual_sms', 'text_click', 'quote_text'], true))          { return 'sms'; }
    if (in_array($type, ['manual_person'], true))                                   { return 'person'; }
    if (in_array($type, ['manual_other'], true))                                    { return 'other'; }
    return 'email';
}

/**
 * Record a contact that happened outside the platform.
 *
 * Deliberately separate from paintops_log_communication(): that one is
 * called by code that just did something and knows it, this one is
 * called on behalf of a person who is telling us what they did. They
 * write different rows and they must never be confused, so the
 * entry_source stamp is set here and nowhere else.
 *
 * $args: job_id, comm_type (one of paintops_comm_manual_types()),
 * direction ('in'|'out'), recipient, subject, note, occurred_at.
 * Returns the new row id, or 0 when the input was not usable.
 */
function paintops_log_manual_communication(array $args): int {
    global $wpdb;

    $job_id = (int) ($args['job_id'] ?? 0);
    $type   = sanitize_key((string) ($args['comm_type'] ?? ''));
    if ($job_id <= 0 || !array_key_exists($type, paintops_comm_manual_types())) {
        return 0;
    }

    $direction = ((string) ($args['direction'] ?? 'out') === 'in') ? 'in' : 'out';

    // A remembered call is dated by the caller, so the date is theirs to
    // set. It is clamped to "not in the future" because a log entry for
    // next Tuesday is a typo every time, and left at now when blank.
    $occurred = trim((string) ($args['occurred_at'] ?? ''));
    $ts       = $occurred !== '' ? strtotime($occurred) : false;
    $now_ts   = (int) current_time('timestamp');
    if ($ts === false || $ts > $now_ts) {
        $ts = $now_ts;
    }

    $ok = $wpdb->insert(paintops_table('comm_log'), [
        'job_id'       => $job_id,
        'comm_type'    => $type,
        'direction'    => $direction,
        'recipient'    => mb_substr(sanitize_text_field((string) ($args['recipient'] ?? '')), 0, 191),
        'subject'      => mb_substr(sanitize_text_field((string) ($args['subject'] ?? '')), 0, 255),
        'note'         => sanitize_textarea_field((string) ($args['note'] ?? '')),
        'occurred_at'  => gmdate('Y-m-d H:i:s', $ts),
        'entry_source' => 'manual',
        'sent_by'      => get_current_user_id(),
        'sent_at'      => current_time('mysql'),
    ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);

    return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Logs a "Text Quote/Estimate/Bid" tap (Mike 2026-07-23: "is there a
 * way to show if a quote has been emailed or texted?"). The Text link
 * is an sms: deep link into the staff phone's own Messages app, so
 * delivery can never be confirmed; recording that the compose window
 * was opened is the best available signal, and the log subject says so.
 * Fired by navigator.sendBeacon from the Text link in estimates.php
 * (best-effort, never delays the sms: navigation). Surfaces on the
 * request card's "Texted <date>" line, the job view's Communications
 * drawer, and the Not Won drawer's History.
 */
function paintops_ajax_log_quote_text(): void {
    if (!check_ajax_referer('paintops_log_quote_text', 'nonce', false)) {
        wp_send_json_error([], 403);
    }
    $can = (function_exists('paintops_user_can_manage') && paintops_user_can_manage())
        || (function_exists('paintops_user_can_create_quote') && paintops_user_can_create_quote());
    if (!$can) {
        wp_send_json_error([], 403);
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    $lqt_job = (int) ($_POST['job_id'] ?? 0);
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    $lqt_est = (int) ($_POST['estimate_id'] ?? 0);
    if ($lqt_job <= 0) {
        wp_send_json_error([], 400);
    }
    $lqt_doc = sanitize_key(wp_unslash($_POST['doc'] ?? 'quote'));
    if (!in_array($lqt_doc, ['quote', 'estimate', 'bid'], true)) {
        $lqt_doc = 'quote';
    }
    paintops_log_communication([
        'job_id'      => $lqt_job,
        'estimate_id' => $lqt_est,
        'comm_type'   => 'quote_text',
        'recipient'   => sanitize_text_field(wp_unslash($_POST['recipient'] ?? '')),
        'subject'     => ucfirst($lqt_doc) . ' #' . $lqt_est . ' text link tapped (compose opened; delivery is not trackable)',
    ]);
    wp_send_json_success();
}
add_action('wp_ajax_paintops_log_quote_text', 'paintops_ajax_log_quote_text');

/**
 * Generic customer-contact tap logger (Mike 2026-07-23: every Call /
 * Text / Email link that reaches a CUSTOMER should land in the
 * communications log, not just the quote email send). Fired by the
 * app-wide delegated listener in manage-jobs.php's nav script for any
 * element carrying data-po-comm/data-po-job (Not Won drawer links, the
 * job page's customer Call/Text reveal, the job actions menu's Call
 * Customer / Text Customer, the Follow-Up nudge text). tel:/sms:/
 * mailto: links only OPEN the phone or mail app, so what gets logged
 * is the tap, and each subject says exactly that. Team-member Call/
 * Text chips are deliberately NOT tagged, coworker contact is not
 * customer-communication history.
 */
function paintops_ajax_log_contact(): void {
    if (!check_ajax_referer('paintops_log_contact', 'nonce', false)) {
        wp_send_json_error([], 403);
    }
    $lc_user = wp_get_current_user();
    $lc_ok = (function_exists('paintops_user_can_manage') && paintops_user_can_manage())
        || (function_exists('paintops_worker_role_slug') && in_array(paintops_worker_role_slug(), (array) $lc_user->roles, true));
    if (!$lc_ok) {
        wp_send_json_error([], 403);
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    $lc_job = (int) ($_POST['job_id'] ?? 0);
    if ($lc_job <= 0) {
        wp_send_json_error([], 400);
    }
    $lc_type = sanitize_key(wp_unslash($_POST['contact_type'] ?? ''));
    $lc_map = ['call' => 'call_click', 'text' => 'text_click', 'email' => 'email_click'];
    if (!isset($lc_map[$lc_type])) {
        wp_send_json_error([], 400);
    }
    $lc_src = sanitize_text_field(wp_unslash($_POST['src'] ?? ''));
    $lc_caveats = [
        'call'  => 'link tapped (the call itself is not tracked)',
        'text'  => 'link tapped (compose opened; delivery is not trackable)',
        'email' => 'link tapped (opens their mail app; the send itself is not tracked)',
    ];
    // A painter reaching the office (job-communications.php,
    // paintops_office_contact_links) logs as its own type so the history
    // reads "Called the office", not "Called" as if the customer were rung.
    $lc_to_office = sanitize_key(wp_unslash($_POST['to'] ?? '')) === 'office';
    paintops_log_communication([
        'job_id'    => $lc_job,
        'comm_type' => ($lc_to_office ? 'office_' : '') . $lc_map[$lc_type],
        'recipient' => sanitize_text_field(wp_unslash($_POST['recipient'] ?? '')),
        'subject'   => ucfirst($lc_type) . ' ' . $lc_caveats[$lc_type] . ($lc_src !== '' ? ', from the ' . $lc_src : ''),
    ]);
    wp_send_json_success();
}
add_action('wp_ajax_paintops_log_contact', 'paintops_ajax_log_contact');

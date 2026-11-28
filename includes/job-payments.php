<?php
/**
 * Job Payments, the FREE payment log (Mike 2026-09-30, audit question 13:
 * "Yes, that would make basic collection functional").
 *
 * Route: ?jobPayments=<job id>, for anyone who may see money
 * (paintops_user_can_view_financials). Free never had a way to record that
 * a customer paid: invoices could be raised and viewed, but the only route
 * to "paid" was Stripe, which Free does not have. So a Free site could
 * never mark anything collected. This page records payments and refunds
 * against a job and shows the balance, and that is all it does: no profit,
 * no labor, no expenses. Those are Financials, which is Pro.
 *
 * Same table as Financials (job_payments), one row per record with its own
 * Remove, never delete-and-reinsert, so a Free site's payments survive an
 * upgrade to Pro untouched and a Pro site has one editor: on Pro with
 * financial access the job's Payments action opens the Financials payments
 * drawer, on Free it opens this page. After every change the invoice
 * reconcile helper runs, the same as the Financials save, so an invoice
 * flips to paid when the payments since it was raised cover it. A refund
 * never reopens an invoice (audit 2026-10-13, decision 10).
 */

if (!defined('ABSPATH')) exit;

/**
 * The POST handler: add one row, or remove one. Runs on template_redirect
 * priority 1 (the render has already sent output, see job-hours.php for the
 * headers-already-sent lesson) and redirects back so a refresh cannot
 * double-post.
 */
function paintops_handle_job_payments_post(): void {
    if (is_admin() || !function_exists('paintops_is_app_page_request') || !paintops_is_app_page_request()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- route id only; every write below checks its nonce
    $job_id = isset($_GET['jobPayments']) ? (int) $_GET['jobPayments'] : 0;
    if ($job_id <= 0 || !function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        return;
    }
    // Per-job scope as well (2026-09-30 audit): a painter opted into
    // financials may only touch the jobs they are assigned to, the same
    // promise the Financials route keeps. Staff pass this for every job.
    if (function_exists('paintops_user_can_view_job') && !paintops_user_can_view_job($job_id)) {
        return;
    }
    global $wpdb;
    $table = paintops_table('job_payments');
    $back  = function (string $notice) use ($job_id) {
        wp_safe_redirect(paintops_admin_url(['jobPayments' => $job_id, 'payNotice' => $notice]));
        exit;
    };
    $after = function () use ($job_id) {
        if (function_exists('paintops_reconcile_paid_invoices_for_job')) {
            paintops_reconcile_paid_invoices_for_job($job_id);
        }
        if (function_exists('paintops_reopen_invoices_for_job')) {
            paintops_reopen_invoices_for_job($job_id);
        }
    };

    if (!empty($_POST['paintops_add_payment'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_payments_nonce'] ?? ''))), 'paintops_job_payments_' . $job_id)) {
            return;
        }
        // One render, one row (audit 2026-10-26 P3, decision 12a): a double
        // tap or a resent form used to record the payment twice.
        if (function_exists('paintops_once_check') && !paintops_once_check()) {
            $back('again');
        }
        $date   = sanitize_text_field(wp_unslash((string) ($_POST['payment_date'] ?? '')));
        $amount = (float) str_replace([',', '$'], '', sanitize_text_field(wp_unslash((string) ($_POST['payment_amount'] ?? '0'))));
        $method = sanitize_text_field(wp_unslash((string) ($_POST['payment_method'] ?? '')));
        $note   = sanitize_text_field(wp_unslash((string) ($_POST['payment_note'] ?? '')));
        $refund = !empty($_POST['payment_refund']);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = current_time('Y-m-d');
        }
        if ($amount <= 0) {
            $back('badamount');
        }
        $methods = function_exists('paintops_payment_methods') ? paintops_payment_methods() : ['Cash', 'Check', 'Other'];
        if (function_exists('paintops_normalize_payment_method')) {
            $method = paintops_normalize_payment_method($method);
        }
        if (!in_array($method, $methods, true)) {
            $method = 'Other';
        }
        // A refund is a negative payment, the way Financials stores it, so
        // paintops_job_amount_paid() nets it out with no special case.
        $signed = round($refund ? -$amount : $amount, 2);
        $ok = $wpdb->insert($table, [
            'job_id'       => $job_id,
            'payment_date' => $date,
            'amount'       => $signed,
            'method'       => $method,
            'note'         => mb_substr($note, 0, 190),
            'created_by'   => get_current_user_id(),
            // Site time (1.2.080, audit 2026-10-13 P2-6): Communication
            // History prints this as the time of day and sorts by it; left
            // to the column default it was the database clock, hours off.
            'created_at'   => current_time('mysql'),
        ], ['%d', '%s', '%f', '%s', '%s', '%d', '%s']);
        if ($ok) {
            $after();
        }
        $back($ok ? ($refund ? 'refunded' : 'added') : 'addfail');
    }

    $remove_id = (int) ($_POST['paintops_remove_payment'] ?? 0);
    if ($remove_id > 0) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_payments_nonce'] ?? ''))), 'paintops_job_payments_' . $job_id)) {
            return;
        }
        // A Stripe-recorded payment is the processor's record; it is not
        // removed by hand here (Financials has the same rule).
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, stripe_checkout_session_id FROM %i WHERE id = %d AND job_id = %d", $table, $remove_id, $job_id));
        if ($row && trim((string) ($row->stripe_checkout_session_id ?? '')) !== '') {
            $back('stripe');
        }
        $wpdb->delete($table, ['id' => $remove_id, 'job_id' => $job_id], ['%d', '%d']);
        $after();
        $back('removed');
    }
}
add_action('template_redirect', 'paintops_handle_job_payments_post', 1);

/**
 * The page.
 */
function paintops_render_job_payments_page(int $job_id): void {
    global $wpdb;
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        echo wp_kses(function_exists('paintops_permission_denied_box') ? paintops_permission_denied_box(__('this job\'s payments', 'paintops')) : '<p>You do not have access to this page.</p>', paintops_kses_allowed_html(), paintops_kses_protocols());
        return;
    }
    if (function_exists('paintops_user_can_view_job') && !paintops_user_can_view_job($job_id)) {
        echo wp_kses(function_exists('paintops_permission_denied_box') ? paintops_permission_denied_box(__('this job\'s payments', 'paintops')) : '<p>You do not have access to this page.</p>', paintops_kses_allowed_html(), paintops_kses_protocols());
        return;
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
    if (!$row) {
        echo '<p>Job not found.</p>';
        return;
    }

    // The card first, then the title (decision 16a).
    if (function_exists('paintops_render_job_actions_bar')) {
        echo wp_kses(paintops_render_job_actions_bar($row, 'payments'), paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    echo wp_kses(paintops_screen_title('Payments'), paintops_kses_allowed_html(), paintops_kses_protocols());

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a one-word notice key from our own redirect
    $notice  = isset($_GET['payNotice']) ? sanitize_key(wp_unslash($_GET['payNotice'])) : '';
    $notices = [
        'added'     => ['ok', 'Payment recorded.'],
        'refunded'  => ['ok', 'Refund recorded.'],
        'again'     => ['ok', 'That payment was already recorded once, so nothing was added. It is in the list below.'],
        'removed'   => ['ok', 'Row removed.'],
        'badamount' => ['err', 'Enter an amount greater than zero.'],
        'stripe'    => ['err', 'That payment was taken by card online, so it is not removed by hand.'],
        // No database error text on the screen (audit 2026-10-13): it names
        // tables and columns and belongs in the server log, where $wpdb
        // already writes it when WP_DEBUG_LOG is on.
        'addfail'   => ['err', 'The row could not be saved. Please try again; if it keeps failing, run Setup Health from Settings.'],
    ];
    if ($notice !== '' && isset($notices[$notice])) {
        echo '<div class="paintops-notice is-' . ($notices[$notice][0] === 'ok' ? 'success' : 'error') . '">' . esc_html($notices[$notice][1]) . '</div>';
    }

    $sym     = function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$';
    $money   = function ($n) use ($sym) { return function_exists('paintops_money_tidy') ? paintops_money_tidy((float) $n, $sym) : $sym . number_format((float) $n, 2); };
    $summary = function_exists('paintops_job_financial_summary') ? paintops_job_financial_summary($job_id) : [];
    $gross   = (float) ($summary['gross'] ?? 0);
    $paid    = function_exists('paintops_job_amount_paid') ? paintops_job_amount_paid($job_id) : (float) ($summary['amount_paid'] ?? 0);
    $owed    = function_exists('paintops_job_balance_owed') ? paintops_job_balance_owed($job_id, $row) : max(0, $gross - $paid);

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, payment_date, amount, method, note, stripe_checkout_session_id FROM %i WHERE job_id = %d ORDER BY payment_date DESC, id DESC",
        paintops_table('job_payments'), $job_id)) ?: [];
    $methods = function_exists('paintops_payment_methods') ? paintops_payment_methods() : ['Cash', 'Check', 'Other'];
    ?>
    <div class="cs-financial-box">
        <div class="cs-fin-summary-grid">
            <div class="cs-fin-stat"><span>Billed</span><strong translate="no" class="notranslate"><?php echo esc_html($money($gross)); ?></strong></div>
            <div class="cs-fin-stat"><span>Paid</span><strong translate="no" class="notranslate"><?php echo esc_html($money($paid)); ?></strong></div>
            <div class="cs-fin-stat"><span>Still owed</span><strong translate="no" class="notranslate <?php echo $owed > 0.005 ? 'cs-fin-negative' : 'cs-fin-positive'; ?>"><?php echo esc_html($money($owed)); ?></strong></div>
        </div>
        <?php if ($gross <= 0) : ?>
            <p class="description" style="margin:8px 0 0;">Billed is the quote total once a quote exists on this job.</p>
        <?php elseif ($paid - $gross > 0.005) : ?>
            <?php // Held money is said out loud (audit 2026-10-13): "Still owed $0" in green hid a $100 overpayment. ?>
            <p class="description" style="margin:8px 0 0;">Paid is <strong translate="no" class="notranslate"><?php echo esc_html($money($paid - $gross)); ?></strong> more than Billed. Either the customer overpaid and a refund is owed, or the work grew and Billable should be raised on Financials.</p>
        <?php endif; ?>
    </div>

    <div class="cs-financial-box">
        <h3 style="margin:0 0 4px;">Record a payment</h3>
        <p class="description" style="margin:0 0 10px;">Cash, check, card taken in person, anything the customer paid you. Tick Refund for money you gave back. A refund lowers what the job has collected; it does not reopen a paid invoice. If the scope of the work changed, lower the job's Billable on Financials.</p>
        <form method="post" class="po-comm-form">
            <?php paintops_nonce_field('paintops_job_payments_' . $job_id, 'paintops_payments_nonce'); ?>
            <?php echo wp_kses(function_exists('paintops_once_field') ? paintops_once_field() : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
            <div class="po-comm-grid">
                <label class="po-comm-field"><span>Date</span><input type="date" name="payment_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>"></label>
                <label class="po-comm-field"><span>Amount</span><input type="text" name="payment_amount" inputmode="decimal" placeholder="0.00" style="max-width:120px;"></label>
                <label class="po-comm-field"><span>Method</span><select name="payment_method">
                    <?php foreach ($methods as $m) : if (strcasecmp($m, 'Stripe') === 0) { continue; } ?>
                        <option value="<?php echo esc_attr($m); ?>"><?php echo esc_html($m); ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label class="po-comm-field po-comm-field--wide"><span>Note (optional)</span><input type="text" name="payment_note" placeholder="e.g. deposit, check #1042"></label>
                <label class="po-comm-field"><span>&nbsp;</span><span><input type="checkbox" name="payment_refund" value="1"> Refund</span></label>
            </div>
            <div class="po-comm-actions"><button type="submit" name="paintops_add_payment" value="1" class="paintops-btn paintops-btn-primary">Record</button></div>
        </form>
    </div>

    <div class="cs-financial-box">
        <h3 style="margin:0 0 4px;">Payments on this job</h3>
        <?php if (!$rows) : ?>
            <p class="description" style="margin:6px 0 0;">Nothing recorded yet.</p>
        <?php else : ?>
            <table class="cs-fin-table">
                <thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Note</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r) : $amt = (float) $r->amount; $is_stripe = trim((string) ($r->stripe_checkout_session_id ?? '')) !== ''; ?>
                    <tr>
                        <td><?php echo esc_html(paintops_fmt_date((int) strtotime((string) $r->payment_date))); ?></td>
                        <td><?php echo esc_html(($amt < 0 ? 'Refund ' : '') . $sym . number_format(abs($amt), 2)); ?></td>
                        <td><?php echo esc_html((string) $r->method . ($is_stripe ? ' (online)' : '')); ?></td>
                        <td><?php echo esc_html((string) ($r->note ?? '')); ?></td>
                        <td>
                            <?php if (!$is_stripe) : ?>
                            <form method="post" style="display:inline;" onsubmit="return confirm('Remove this row?');">
                                <?php paintops_nonce_field('paintops_job_payments_' . $job_id, 'paintops_payments_nonce'); ?>
                                <button type="submit" name="paintops_remove_payment" value="<?php echo (int) $r->id; ?>" class="paintops-btn">Remove</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

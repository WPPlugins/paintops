<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing and filter parameters (which screen/record to show); every state-changing handler verifies a nonce before writing.
/**
 * PaintClarity - Job Invoices (Pro)
 *
 * A stored, numbered invoice for a job's remaining balance, created from the
 * Manage Financials page. Pass 1 (this file's current scope): create/list
 * invoices, choose which job photos + notes to include, and a printable /
 * PDF-able invoice document (?jobInvoice=<id>). Pass 2 adds the no-login
 * customer pay page (public_token), the Stripe "pay balance" button, the
 * webhook that records the payment, and emailing the invoice link.
 *
 * Numbering: "{CustomerName}-{jobID}-INV-{n}", a per-job sequence, so a job's
 * invoices run INV-1, INV-2, ... (Mike's requested format).
 *
 * Balance comes from paintops_job_financial_summary() (job-financials-addon.php) at
 * issue time and is snapshotted onto the row, so later payments/edits don't
 * silently change what a already-issued invoice says.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Who can create/manage invoices: same gate as Job Financials (owner/admin),
 * since an invoice exposes the job's money figures.
 */
function paintops_user_can_manage_invoices() : bool {
    return function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
}

/**
 * The word a stored status is SHOWN as.
 *
 * 'draft' is the database word and it used to print raw. A brand new
 * invoice therefore read "Draft", which says unfinished, when what it
 * actually means is "this invoice is complete and nobody has sent it
 * yet" (Mike 2026-09-15). Display only: the stored values do not change,
 * so every query, the receivables alert and the Stripe webhook are
 * untouched.
 */
function paintops_invoice_status_label(  string $status  ) : string {
    switch ( $status ) {
        case 'draft':
            return 'Not sent';
        case 'sent':
            return 'Sent';
        case 'paid':
            return 'Paid';
        case 'void':
            return 'Voided';
    }
    return ucwords( str_replace( '_', ' ', $status ) );
}

/**
 * Invoice numbers that appear on more than one invoice.
 *
 * Reports, never repairs. Renumbering an invoice that has already been sent
 * is the same mistake as editing one: the customer is holding a document with
 * the old number on it. The owner is told which ones clash so they can void
 * and reissue the one that should not have existed.
 *
 * @return array<string, int[]> invoice_number => the ids carrying it
 */
function paintops_invoice_number_collisions() : array {
    global $wpdb;
    $table = paintops_table( 'job_invoices' );
    if ( $table === '' || !paintops_table_exists( $table ) ) {
        return [];
    }
    $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, invoice_number FROM %i WHERE invoice_number != '' ORDER BY id ASC", $table ) );
    $seen = [];
    foreach ( $rows as $row ) {
        $seen[(string) $row->invoice_number][] = (int) $row->id;
    }
    return array_filter( $seen, static function ( $ids ) {
        return count( $ids ) > 1;
    } );
}

/**
 * Void an invoice: keep the row, stop it counting as money owed, and record
 * who did it, when, and why.
 *
 * A PAID INVOICE IS NEVER VOIDED. Money actually changed hands against that
 * document; erasing it from the receivables picture would make the books
 * disagree with the bank. Refund the payment instead, which re-opens the
 * balance through the existing reconcile path.
 *
 * Every receivables scan filters status = 'sent', so nothing else has to
 * learn about this state for the money totals to come out right.
 *
 * @return true|WP_Error
 */
function paintops_void_invoice(  int $invoice_id, string $reason = ''  ) {
    global $wpdb;
    $invoice = paintops_get_invoice( $invoice_id );
    if ( !$invoice ) {
        return new WP_Error('paintops_invoice_missing', 'That invoice could not be found.');
    }
    if ( (string) $invoice->status === 'paid' ) {
        return new WP_Error('paintops_invoice_paid', 'This invoice has been paid, so it can\'t be voided. Record a refund on the job instead, which re-opens the balance and keeps the payment history straight.');
    }
    if ( (string) $invoice->status === 'void' ) {
        return new WP_Error('paintops_invoice_void', 'That invoice is already voided.');
    }
    $ok = $wpdb->update(
        paintops_table( 'job_invoices' ),
        [
            'status'      => 'void',
            'voided_at'   => current_time( 'mysql' ),
            'voided_by'   => get_current_user_id(),
            'void_reason' => paintops_strcut( $reason, 190 ),
        ],
        [
            'id' => (int) $invoice->id,
        ],
        [
            '%s',
            '%s',
            '%d',
            '%s'
        ],
        ['%d']
    );
    if ( $ok === false ) {
        return new WP_Error('paintops_invoice_void_failed', 'That invoice could not be voided.');
    }
    return true;
}

/**
 * A job's invoices that are sent and still owed: not drafts, not paid, not
 * voided. FREE, because the Financials page that asks is Pro but the answer
 * is also wanted by anything on the free side that has to reason about what
 * a customer is holding.
 */
function paintops_unpaid_invoices_for_job(  int $job_id  ) : array {
    global $wpdb;
    $table = paintops_table( 'job_invoices' );
    if ( $job_id <= 0 || $table === '' || !paintops_table_exists( $table ) ) {
        return [];
    }
    return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %d AND status = 'sent' ORDER BY id ASC", $table, $job_id ) );
}

/** All invoices for a job, newest first. */
function paintops_get_job_invoices(  int $job_id  ) : array {
    global $wpdb;
    if ( $job_id <= 0 ) {
        return [];
    }
    return ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %d ORDER BY id DESC", paintops_table( 'job_invoices' ), $job_id ) ) ?: [] );
}

// end paintops_fs()->is__premium_only()
/** One invoice by id (or null). */
function paintops_get_invoice(  int $id  ) {
    global $wpdb;
    if ( $id <= 0 ) {
        return null;
    }
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'job_invoices' ), $id ) );
}

// end paintops_fs()->is__premium_only()
/**
 * The invoice document itself, business header, bill-to, job reference, the
 * totals (gross / paid / balance due), the optional message, and the chosen
 * photos + notes. Shared by the contractor print view (?jobInvoice=) and, in
 * pass 2, the public customer pay page. $public toggles the customer framing
 * (no internal actions), currently only the contractor view calls it.
 */
function paintops_render_invoice_document(  object $invoice, bool $public = false  ) : string {
    global $wpdb;
    $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $invoice->job_id ) );
    $company = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [] );
    $currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
    // The invoice's own amount stays the frozen face value (what was
    // billed), but Balance Due is what is still owed after everything in
    // the job's Payments log, allocated across the job's sent invoices.
    // A paid invoice is settled and shows zero. See
    // paintops_invoice_balance_due() for why the face value alone was
    // wrong (2026-09-16 audit).
    $invoice_amount = (int) $invoice->amount_cents / 100;
    $is_paid = (string) $invoice->status === 'paid';
    $balance_due = ( $is_paid ? 0.0 : paintops_invoice_balance_due( $invoice ) );
    // Selected photos/notes.
    $photo_ids = array_filter( array_map( 'intval', explode( ',', (string) $invoice->photo_ids ) ) );
    $note_ids = array_filter( array_map( 'intval', explode( ',', (string) $invoice->note_ids ) ) );
    $sel_ids = array_values( array_unique( array_merge( $photo_ids, $note_ids ) ) );
    $rows_by_id = [];
    if ( $sel_ids && function_exists( 'paintops_get_job_feed' ) ) {
        foreach ( paintops_get_job_feed( (int) $invoice->job_id ) as $item ) {
            if ( in_array( (int) $item['id'], $sel_ids, true ) ) {
                $rows_by_id[(int) $item['id']] = $item;
            }
        }
    }
    $sel_photos = [];
    $sel_notes = [];
    foreach ( $photo_ids as $pid ) {
        if ( isset( $rows_by_id[$pid] ) && ($rows_by_id[$pid]['url'] ?? '') !== '' ) {
            $item = $rows_by_id[$pid];
            // A photo in private storage opens only for a signed-in viewer
            // on the job. The customer reading this invoice is signed out
            // and holds the invoice token, so the public document carries
            // links that name the invoice; the photo route lets a photo
            // this invoice lists through on that token (1.2.081,
            // includes/photo-storage.php).
            if ( $public && !empty( $item['private'] ) && function_exists( 'paintops_photo_public_url' ) ) {
                $item['url'] = paintops_photo_public_url( $pid, $invoice, 'thumb' );
                $item['full_url'] = paintops_photo_public_url( $pid, $invoice, 'full' );
            }
            $sel_photos[] = $item;
        }
    }
    foreach ( $note_ids as $nid ) {
        if ( isset( $rows_by_id[$nid] ) && trim( (string) ($rows_by_id[$nid]['notes'] ?? '') ) !== '' ) {
            $sel_notes[] = $rows_by_id[$nid];
        }
    }
    $biz_name = ( trim( (string) ($company['name'] ?? '') ) !== '' ? (string) $company['name'] : get_bloginfo( 'name' ) );
    $addr = trim( trim( (string) ($company['address1'] ?? '') ) . "\n" . trim( (string) ($company['address2'] ?? '') ) );
    $cust_name = (string) $invoice->customer_name;
    $cust_addr = ( $job ? trim( ($job->custServiceAddress ?? '') . ', ' . ($job->custServiceCity ?? '') . ' ' . ($job->custServiceState ?? '') . ' ' . ($job->custServiceZip ?? '') ) : '' );
    $cust_addr = preg_replace( '/\\s+/', ' ', trim( $cust_addr, ', ' ) );
    ob_start();
    paintops_enqueue_style( 'invoice-doc' );
    ?>

    <div class="po-invoice" id="po-invoice-print">
        <?php 
    if ( !$public ) {
        $pub_url = paintops_invoice_public_url( $invoice );
        ?>
        <?php 
        // Action bar tidy-up (Mike 2026-07-27, "a lot going on"): the three
        // everyday actions stay visible; the occasional ones (copy link,
        // AI reminder) live behind the same More Actions toggle the job
        // and quote views use, and the customer pay link moved in with
        // them instead of dangling under the bar.
        $reminder_ai_ok = (string) $invoice->status !== 'paid' && function_exists( 'paintops_ai_ready' ) && paintops_ai_ready();
        $inv_more_id = 'po-inv-more-' . (int) $invoice->id;
        paintops_enqueue_script( 'po-toggles' );
        paintops_enqueue_script( 'po-copy' );
        // Copy customer link and the reminder's Copy buttons (1.2.079)
        ?>
        <div class="po-inv-noprint po-inv-print-btn" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            <button type="button" onclick="window.print();" class="paintops-btn paintops-btn-primary">Print / Save as PDF</button>
            <form method="post" style="margin:0;" onsubmit="return confirm(<?php 
        echo ( (string) $invoice->status === 'paid' ? "'Email a receipt for this paid invoice to the customer now? It sends immediately.'" : "'Email this invoice to the customer now? It sends immediately, using the standard invoice email with their secure pay link.'" );
        ?>);">
                <?php 
        paintops_nonce_field( 'paintops_invoice_action_' . (int) $invoice->id, 'paintops_invoice_action_nonce' );
        ?>
                <button type="submit" name="paintops_send_invoice" value="1" class="paintops-btn paintops-btn-secondary"><?php 
        echo ( (string) $invoice->status === 'paid' ? 'Email receipt to customer' : 'Email to customer' );
        ?></button>
            </form>
            <?php 
        if ( (string) $invoice->status !== 'paid' ) {
            ?>
            <form method="post" style="margin:0;" onsubmit="return confirm('Mark this invoice paid and log a Check / Cash payment for the full amount?');">
                <?php 
            paintops_nonce_field( 'paintops_invoice_action_' . (int) $invoice->id, 'paintops_invoice_action_nonce' );
            ?>
                <button type="submit" name="paintops_mark_invoice_paid_manual" value="1" class="paintops-btn paintops-btn-secondary">Mark as Paid (check / cash)</button>
            </form>
            <?php 
        }
        ?>
            <?php 
        if ( $pub_url !== '' || $reminder_ai_ok ) {
            ?>
            <button type="button" class="pv-more-toggle" data-po-toggle="<?php 
            echo esc_attr( $inv_more_id );
            ?>" data-open-label="More Actions" data-closed-label="More Actions" aria-expanded="false" aria-controls="<?php 
            echo esc_attr( $inv_more_id );
            ?>"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><span class="po-toggle-label">More Actions</span> <span class="pv-more-chevron">&#9662;</span></button>
            <?php 
        }
        ?>
        </div>
        <?php 
        if ( $pub_url !== '' || $reminder_ai_ok ) {
            ?>
        <?php 
            // Menu ROWS, not loose pill buttons (Mike 2026-09-15). Every
            // other More Actions panel in the app (job view, job rows,
            // quote view) is a column of icon + label rows, and this one
            // was three pills and a wrapped raw URL crammed into the same
            // tinted box with no padding of its own. Two of these actions
            // run a script rather than going somewhere, so they are
            // <button>s carrying .pv-more-item, which is what gives them
            // the row treatment the panel's <a> rows already had.
            //
            // The raw pay URL is gone from here: it took four wrapped
            // lines inside a 300px menu to say what "Copy customer link"
            // already does, so it is a row that OPENS the page instead.
            ?>
        <div id="<?php 
            echo esc_attr( $inv_more_id );
            ?>" class="hidden-box pv-more-actions po-inv-noprint" style="margin:8px 0 0;">
            <?php 
            if ( $pub_url !== '' ) {
                ?>
            <?php 
                // Copy goes through po-copy.js (1.2.079): the clipboard API
                // exists only on https, so on a plain-http site this button
                // used to say "Link copied" over an empty clipboard. The
                // helper falls back to execCommand and, failing that, shows
                // the link in a field to copy by hand.
                ?>
            <button type="button" class="pv-more-item" data-po-copy="<?php 
                echo esc_attr( $pub_url );
                ?>" data-po-copied="Link copied" data-po-copy-fail="Could not copy. Select the link below:"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span>Copy customer link</button>
            <?php 
                // .po-act-link is what every other panel's rows carry, and it
                // is load-bearing here, not decoration: the app's generic
                // "bare link" rule is written as a:not([class]), so an
                // unclassed anchor in this menu picked up link blue and a
                // hover underline instead of the row treatment.
                ?>
            <a class="po-act-link" href="<?php 
                echo esc_url( $pub_url );
                ?>" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-external" aria-hidden="true"></span>Open the customer pay page</a>
            <?php 
            }
            ?>
            <?php 
            if ( $reminder_ai_ok ) {
                ?>
            <button type="button" class="pv-more-item" id="po-inv-reminder-btn"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>Draft a reminder with AI</button>
            <?php 
            }
            ?>
        </div>
        <?php 
            if ( $reminder_ai_ok ) {
                ?>
        <?php 
                // Outside the panel on purpose: it is empty until the script
                // fills it, and an empty last row inside the menu left a
                // divider hanging under the final action.
                ?>
        <span id="po-inv-reminder-status" class="pv-more-note po-inv-noprint"></span>
        <?php 
            }
            ?>
        <?php 
        }
        ?>
        <?php 
        if ( !empty( $reminder_ai_ok ) ) {
            ?>
        <div id="po-inv-reminder-panel" class="po-inv-noprint" style="display:none;margin:0 0 16px;padding:12px 14px;border:1px solid var(--po-card-border,#ddd);border-radius:8px;background:var(--po-tile-bg,#f9fafb);">
            <p style="margin:0 0 8px;font-weight:600;">Draft reminder <span style="font-weight:400;color:var(--po-text-muted,#777);font-size:13px;">(review and edit, then hit Send Email, or use your own email/text app; nothing is sent until you do)</span></p>
            <label style="display:block;font-size:12px;font-weight:600;margin:6px 0 2px;">Email subject</label>
            <input type="text" id="po-inv-rem-subject" style="width:100%;box-sizing:border-box;padding:6px;border:1px solid var(--po-input-border,#ccc);border-radius:5px;">
            <label style="display:block;font-size:12px;font-weight:600;margin:8px 0 2px;">Email body</label>
            <textarea id="po-inv-rem-email" rows="7" style="width:100%;box-sizing:border-box;padding:6px;border:1px solid var(--po-input-border,#ccc);border-radius:5px;"></textarea>
            <label style="display:block;font-size:12px;font-weight:600;margin:8px 0 2px;">Text message (SMS)</label>
            <textarea id="po-inv-rem-sms" rows="3" style="width:100%;box-sizing:border-box;padding:6px;border:1px solid var(--po-input-border,#ccc);border-radius:5px;"></textarea>
            <p style="margin:10px 0 0;display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                <button type="button" class="paintops-btn paintops-btn-primary" id="po-inv-rem-send">Send Email</button>
                <?php 
            // The plugin's own secondary class, not WordPress's bare
            // .button (Mike 2026-09-15: "hovering over buttons makes
            // the text unreadable"). A wp .button takes its hover
            // text color from whatever the active THEME says about
            // button:hover, because the plugin's .button:hover rule
            // only ever set a background, so a theme that paints
            // hovered button text white put white text on this
            // button's near-white hover fill. .paintops-btn-secondary
            // pins its own color with !important and cannot be
            // repainted by a theme. The .button family is hardened
            // the same way in paintops-app.css for the rest of the
            // app.
            ?>
                <a href="#" id="po-inv-rem-mailto" class="paintops-btn paintops-btn-secondary" target="_blank" rel="noopener noreferrer">Open in email app</a>
                <button type="button" class="paintops-btn paintops-btn-secondary" id="po-inv-rem-copy-email">Copy email</button>
                <button type="button" class="paintops-btn paintops-btn-secondary" id="po-inv-rem-copy-sms">Copy SMS</button>
                <span id="po-inv-rem-copy-status" style="font-size:12px;color:#1a7a43;"></span>
            </p>
        </div>
        <?php 
            // Admin/contractor view only ($public is false on this branch), so the
            // enqueue API is available; config rides along as an inline fragment.
            paintops_enqueue_script( 'job-invoice-reminder', 'var paintopsInvReminderCfg = ' . wp_json_encode( [
                'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
                'nonce'     => wp_create_nonce( 'paintops_ai_invoice_reminder' ),
                'sendNonce' => wp_create_nonce( 'paintops_send_invoice_reminder' ),
                'invoiceId' => (int) $invoice->id,
            ] ) . ';' );
            ?>
        <?php 
        }
        ?>
        <?php 
    }
    ?>

        <div class="po-inv-head">
            <div class="po-inv-biz notranslate" translate="no"><?php 
    if ( !empty( $company['logo'] ) ) {
        echo wp_kses( '<img src="' . esc_url( (string) $company['logo'] ) . '" alt="" style="max-height:60px;margin-bottom:8px;display:block;">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    echo wp_kses( '<div class="n">' . esc_html( $biz_name ) . '</div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
    if ( $addr !== '' ) {
        echo esc_html( $addr ) . "\n";
    }
    if ( !empty( $company['phone'] ) ) {
        echo esc_html( (string) $company['phone'] ) . "\n";
    }
    if ( !empty( $company['email'] ) ) {
        echo esc_html( (string) $company['email'] );
    }
    ?></div>
            <div class="po-inv-meta">
                <div class="po-inv-title">INVOICE</div>
                <div><strong translate="no" class="notranslate"><?php 
    echo esc_html( (string) $invoice->invoice_number );
    ?></strong></div>
                <div>Date: <?php 
    echo esc_html( ( !empty( $invoice->created_on ) ? paintops_fmt_date( strtotime( (string) $invoice->created_on ) ) : paintops_fmt_date( current_time( 'timestamp' ) ) ) );
    ?></div>
                <div>Status: <span><?php 
    echo esc_html( paintops_invoice_status_label( (string) $invoice->status ) );
    ?></span></div>
            </div>
        </div>

        <div class="po-inv-parties">
            <div>
                <h4>Bill To</h4>
                <span translate="no" class="notranslate"><?php 
    echo esc_html( ( $cust_name !== '' ? $cust_name : 'Customer' ) );
    echo wp_kses( ( $cust_addr !== '' ? '<br>' . esc_html( $cust_addr ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
                <?php 
    if ( $job && !empty( $job->custPhone ) ) {
        ?><br><?php 
        echo esc_html( (string) $job->custPhone );
    }
    ?>
                <?php 
    if ( $job && !empty( $job->custEmail ) ) {
        ?><br><?php 
        echo esc_html( (string) $job->custEmail );
    }
    ?></span>
            </div>
            <div style="text-align:right;">
                <h4>Job</h4>
                #<?php 
    echo (int) $invoice->job_id;
    echo wp_kses( ( $job && trim( (string) $job->jobTitle ) !== '' ? '<br>' . esc_html( (string) $job->jobTitle ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
            </div>
        </div>

        <table class="po-inv-table">
            <thead>
                <tr><th>Description</th><th class="amt">Amount</th></tr>
            </thead>
            <tbody>
                <?php 
    // THE BALANCE INVOICE CARRIES THE WHOLE JOB (audit 2026-10-13,
    // P2-11, decision 3a). An invoice raised after a deposit (or
    // earlier progress payments) for exactly what is left prints
    // the job's full amount, the money received before it as its
    // own deduction, and the tax on the WHOLE job, so one document
    // in the customer's hands carries the tax figure a property
    // manager or a GST registrant needs; it used to show only its
    // own share and the deposit receipt said nothing about tax. A
    // first invoice, or a progress invoice for part of what is
    // left, is unchanged.
    $po_inv_before = max( 0.0, (float) (int) ($invoice->paid_before_cents ?? 0) / 100 );
    $po_inv_job_gross = 0.0;
    if ( $po_inv_before > 0.005 && function_exists( 'paintops_job_financial_summary' ) ) {
        $po_inv_job_gross = round( (float) (paintops_job_financial_summary( (int) $invoice->job_id )['gross'] ?? 0), 2 );
    }
    $po_inv_whole = $po_inv_job_gross > 0.005 && abs( $po_inv_job_gross - $po_inv_before - $invoice_amount ) < 0.011;
    $po_inv_shown = ( $po_inv_whole ? $po_inv_job_gross : $invoice_amount );
    $po_inv_before_label = ( $job && strpos( (string) ($job->payment_plan ?? ''), 'deposit' ) === 0 ? 'Deposit received, applied to the balance' : 'Received before this invoice, applied to the balance' );
    // ONE LINE PER THING RECEIVED (audit 2026-10-26 P2-12, decision
    // 7a). The deduction used to be one line named after the
    // payment plan ("Deposit received"), covering a deposit AND a
    // progress invoice the customer had paid; and the balance
    // invoice stated the whole job's tax while that progress
    // invoice had already stated its share, so the customer held
    // two documents adding to more tax than the job carries. Now
    // each earlier paid invoice, the online deposit and any other
    // money received before this invoice is its own line (they
    // add to the same deduction), and the tax line says how much
    // of the whole-job figure was already shown on which invoice.
    $po_inv_prior = [];
    $po_inv_prior_tax = 0.0;
    $po_inv_prior_nums = [];
    if ( $po_inv_whole ) {
        $po_inv_rate_for_prior = ( function_exists( 'paintops_job_tax_rate' ) ? (float) paintops_job_tax_rate( (int) $invoice->job_id ) : 0.0 );
        $po_inv_attr = 0.0;
        $po_inv_this_ts = ( !empty( $invoice->created_on ) ? strtotime( (string) $invoice->created_on ) : 0 );
        $po_inv_sessions = [];
        foreach ( paintops_get_job_invoices( (int) $invoice->job_id ) as $po_inv_o ) {
            if ( (int) $po_inv_o->id === (int) $invoice->id ) {
                continue;
            }
            $po_inv_o_ts = ( !empty( $po_inv_o->created_on ) ? strtotime( (string) $po_inv_o->created_on ) : 0 );
            if ( $po_inv_this_ts > 0 && $po_inv_o_ts >= $po_inv_this_ts ) {
                continue;
            }
            // raised after this one
            if ( !in_array( (string) $po_inv_o->status, ['sent', 'paid'], true ) ) {
                continue;
            }
            $po_inv_o_face = (int) $po_inv_o->amount_cents / 100;
            if ( !empty( $po_inv_o->stripe_checkout_session_id ) ) {
                $po_inv_sessions[] = (string) $po_inv_o->stripe_checkout_session_id;
            }
            if ( (string) $po_inv_o->status === 'paid' && $po_inv_o_face > 0.005 && $po_inv_attr + $po_inv_o_face <= $po_inv_before + 0.005 ) {
                $po_inv_prior[] = [
                    'label'  => 'Invoice ' . (string) $po_inv_o->invoice_number . ' paid' . (( !empty( $po_inv_o->paid_at ) ? ' on ' . paintops_fmt_date( strtotime( (string) $po_inv_o->paid_at ) ) : '' )),
                    'amount' => $po_inv_o_face,
                ];
                $po_inv_attr += $po_inv_o_face;
            }
            if ( $po_inv_rate_for_prior > 0 && function_exists( 'paintops_tax_from_inclusive' ) ) {
                $po_inv_prior_tax += (float) paintops_tax_from_inclusive( $po_inv_o_face, $po_inv_rate_for_prior );
                $po_inv_prior_nums[] = (string) $po_inv_o->invoice_number;
            }
        }
        // The online deposit: Stripe rows that are not an invoice's own payment.
        $po_inv_dep = 0.0;
        $po_inv_dep_date = '';
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT amount, payment_date, stripe_checkout_session_id FROM %i WHERE job_id = %d AND method = 'Stripe' AND amount > 0 ORDER BY payment_date ASC, id ASC", paintops_table( 'job_payments' ), (int) $invoice->job_id ) ) as $po_inv_pr ) {
            if ( in_array( (string) $po_inv_pr->stripe_checkout_session_id, $po_inv_sessions, true ) ) {
                continue;
            }
            $po_inv_dep += (float) $po_inv_pr->amount;
            if ( $po_inv_dep_date === '' ) {
                $po_inv_dep_date = (string) $po_inv_pr->payment_date;
            }
        }
        if ( $po_inv_dep > 0.005 && $po_inv_attr + $po_inv_dep <= $po_inv_before + 0.005 ) {
            // First in the list: the deposit came before any invoice.
            array_unshift( $po_inv_prior, [
                'label'  => 'Deposit received' . (( $po_inv_dep_date !== '' ? ' on ' . paintops_fmt_date( strtotime( $po_inv_dep_date ) ) : '' )),
                'amount' => round( $po_inv_dep, 2 ),
            ] );
            $po_inv_attr += $po_inv_dep;
        }
        $po_inv_rest = round( $po_inv_before - $po_inv_attr, 2 );
        if ( $po_inv_rest > 0.005 ) {
            $po_inv_prior[] = [
                'label'  => ( $po_inv_prior ? 'Other payments received before this invoice' : $po_inv_before_label ),
                'amount' => $po_inv_rest,
            ];
        }
        if ( !$po_inv_prior ) {
            $po_inv_prior[] = [
                'label'  => $po_inv_before_label,
                'amount' => $po_inv_before,
            ];
        }
    }
    ?>
                <tr>
                    <td><?php 
    echo esc_html( ( $job && trim( (string) $job->jobTitle ) !== '' ? (string) $job->jobTitle : 'Painting services' ) );
    ?> (Job #<?php 
    echo (int) $invoice->job_id;
    ?>)</td>
                    <td class="amt notranslate" translate="no"><?php 
    echo esc_html( $currency . number_format( $po_inv_shown, 2 ) );
    ?></td>
                </tr>
                <?php 
    if ( $po_inv_whole ) {
        foreach ( $po_inv_prior as $po_inv_pl ) {
            ?>
                <tr>
                    <td><?php 
            echo esc_html( (string) $po_inv_pl['label'] );
            ?></td>
                    <td class="amt notranslate" translate="no">&minus;<?php 
            echo esc_html( $currency . number_format( (float) $po_inv_pl['amount'], 2 ) );
            ?></td>
                </tr>
                <?php 
        }
    }
    ?>
                <?php 
    // The deduction row used to appear only when the whole
    // invoice was settled, so a part-paid invoice printed a
    // line item, no deduction, and a smaller Balance Due with
    // nothing to explain the gap. It is a money document
    // handed to a customer; it has to add up (2026-09-16
    // audit). Any amount already received against this
    // invoice now shows as its own line.
    $po_inv_received = round( $invoice_amount - $balance_due, 2 );
    ?>
                <?php 
    if ( $po_inv_received > 0.005 ) {
        ?>
                <tr>
                    <td><?php 
        echo esc_html( ( $is_paid ? 'Paid' . (( !empty( $invoice->paid_at ) ? ' on ' . paintops_fmt_date( strtotime( (string) $invoice->paid_at ) ) : '' )) : 'Payments received' ) );
        ?></td>
                    <td class="amt notranslate" translate="no">&minus;<?php 
        echo esc_html( $currency . number_format( $po_inv_received, 2 ) );
        ?></td>
                </tr>
                <?php 
    }
    ?>
                <?php 
    // TAX, STATED (2026-09-29 audit, P2). The quote says "Includes
    // Sales Tax of $X" and the invoice said nothing, so the two
    // documents did not match and a VAT/GST customer had no tax
    // figure at all. The stamp is the job's own; the portion is
    // backed out of the tax-inclusive face the same way the quote
    // and Financials do, so all three agree to the cent.
    $po_inv_tax_rate = ( function_exists( 'paintops_job_tax_rate' ) ? (float) paintops_job_tax_rate( (int) $invoice->job_id ) : 0.0 );
    $po_inv_tax_label = ( function_exists( 'paintops_job_tax_label' ) ? (string) paintops_job_tax_label( (int) $invoice->job_id ) : 'Tax' );
    // On the balance invoice the tax is the whole job's (see above).
    $po_inv_tax_amt = ( $po_inv_tax_rate > 0 && function_exists( 'paintops_tax_from_inclusive' ) ? (float) paintops_tax_from_inclusive( $po_inv_shown, $po_inv_tax_rate ) : 0.0 );
    ?>
                <?php 
    if ( $po_inv_tax_amt > 0.005 ) {
        // One "Includes" line per tax line: a GST + PST job prints
        // two (1.2.079), split by rate, adding up to the tax inside
        // the face amount. The before-tax figure follows the last.
        $po_inv_lines = ( function_exists( 'paintops_job_tax_lines' ) ? paintops_job_tax_lines( (int) $invoice->job_id, $po_inv_tax_amt ) : [] );
        if ( count( $po_inv_lines ) < 2 ) {
            $po_inv_lines = [[
                'label'  => ( $po_inv_tax_label !== '' ? $po_inv_tax_label : 'Tax' ),
                'rate'   => $po_inv_tax_rate,
                'amount' => $po_inv_tax_amt,
            ]];
        }
        $po_inv_last = count( $po_inv_lines ) - 1;
        foreach ( $po_inv_lines as $po_inv_i => $po_inv_line ) {
            ?>
                <tr>
                    <td style="color:#666;font-size:12px;">Includes <?php 
            echo esc_html( (string) $po_inv_line['label'] );
            ?> (<?php 
            echo esc_html( ( function_exists( 'paintops_format_tax_percent' ) ? paintops_format_tax_percent( (float) $po_inv_line['rate'] ) : (string) $po_inv_line['rate'] ) );
            ?>%) of <?php 
            echo esc_html( $currency . number_format( (float) $po_inv_line['amount'], 2 ) );
            if ( $po_inv_i === $po_inv_last ) {
                ?>; amount before tax <?php 
                echo esc_html( $currency . number_format( $po_inv_shown - $po_inv_tax_amt, 2 ) );
                if ( $po_inv_whole && $po_inv_prior_tax > 0.005 ) {
                    ?>. This is the tax on the whole job; <?php 
                    echo esc_html( $currency . number_format( round( $po_inv_prior_tax, 2 ), 2 ) );
                    ?> of it was already shown on <?php 
                    echo esc_html( implode( ', ', $po_inv_prior_nums ) );
                    ?>, so the two are not added together<?php 
                }
            }
            ?></td>
                    <td class="amt"></td>
                </tr>
                <?php 
        }
    }
    ?>
                <tr>
                    <td class="po-inv-balance">Balance Due</td>
                    <td class="amt po-inv-balance"><?php 
    echo esc_html( $currency . number_format( $balance_due, 2 ) );
    ?></td>
                </tr>
            </tbody>
        </table>

        <?php 
    if ( trim( (string) $invoice->message ) !== '' ) {
        ?>
        <div class="po-inv-msg"><?php 
        echo esc_html( (string) $invoice->message );
        ?></div>
        <?php 
    }
    ?>

        <?php 
    if ( $sel_photos ) {
        ?>
        <h4 style="margin:20px 0 0;font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:#777;">Photos</h4>
        <div class="po-inv-photos">
            <?php 
        foreach ( $sel_photos as $p ) {
            ?>
                <img src="<?php 
            echo esc_url( ( $p['full_url'] ?: $p['url'] ) );
            ?>" alt="Job photo">
            <?php 
        }
        ?>
        </div>
        <?php 
    }
    ?>

        <?php 
    if ( $sel_notes ) {
        ?>
        <h4 style="margin:20px 0 0;font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:#777;">Notes</h4>
        <ul class="po-inv-notes">
            <?php 
        foreach ( $sel_notes as $n ) {
            ?>
                <li><?php 
            echo esc_html( (string) $n['notes'] );
            ?> <span style="color:#999;">(<?php 
            echo esc_html( $n['uploaded_at_display'] );
            ?>)</span></li>
            <?php 
        }
        ?>
        </ul>
        <?php 
    }
    ?>
        <?php 
    if ( function_exists( 'paintops_powered_by_footer_html' ) ) {
        echo wp_kses( paintops_powered_by_footer_html(), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>
    </div>
    <?php 
    return ob_get_clean();
}

/* ============================================================
 * Pass 2: shareable pay link, Stripe payment, email delivery
 * ============================================================ */
/** Public, no-login URL for an invoice's customer pay page. */
function paintops_invoice_public_url(  object $invoice  ) : string {
    if ( empty( $invoice->public_token ) ) {
        return '';
    }
    return add_query_arg( [
        paintops_public_param_key( 'invoice' ) => (int) $invoice->id,
        'token'                                => (string) $invoice->public_token,
    ], home_url( '/' ) );
}

/**
 * Reconcile a job's sent invoices against real payments (Mike 2026-09-10).
 * Payments logged in the job's Payments log (or a deposit, etc.) reduce what
 * the job actually owes but don't touch invoice status on their own, so a
 * fully-paid job could still show its invoice as "sent". When the job is paid
 * in full (a real contract with nothing left owing), flip its remaining
 * 'sent' invoices to 'paid' so the invoice itself agrees with the dashboard
 * receivable and the job balance. Conservative on purpose: only fires when
 * the whole job balance is cleared, never on a partial payment, and never
 * when there's no contract amount (gross 0) to avoid marking a stray invoice
 * paid. Does NOT log a duplicate payment (the payment that triggered this is
 * already in the log); it only updates status + paid_at. Idempotent.
 */
function paintops_reconcile_paid_invoices_for_job(  int $job_id  ) : void {
    if ( $job_id <= 0 || !function_exists( 'paintops_job_financial_summary' ) ) {
        return;
    }
    global $wpdb;
    $fin = paintops_job_financial_summary( $job_id );
    $gross = (float) ($fin['gross'] ?? 0);
    $remaining = round( (float) ($fin['remaining_balance'] ?? 0), 2 );
    if ( $gross <= 0 ) {
        return;
        // no contract: leave invoices as they are
    }
    // EACH INVOICE ON ITS OWN (audit 2026-10-13, P1-1). An invoice flips to
    // paid as soon as the payments recorded since it was raised cover its
    // face, oldest first, the way payments retire invoices; the whole job
    // being settled is just the case where every one of them is covered.
    // It used to flip only when the job's balance hit zero, so a paid $600
    // progress invoice sat at "Sent, Balance Due $0.00" until the final
    // invoice was paid too, and blocked that final invoice meanwhile.
    $sent = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %d AND status = 'sent' ORDER BY id ASC", paintops_table( 'job_invoices' ), $job_id ) );
    foreach ( (array) $sent as $inv ) {
        if ( $remaining > 0.005 && paintops_invoice_balance_due( $inv ) > 0.005 ) {
            continue;
        }
        $wpdb->update(
            paintops_table( 'job_invoices' ),
            [
                'status'  => 'paid',
                'paid_at' => current_time( 'mysql' ),
            ],
            [
                'id' => (int) $inv->id,
            ],
            ['%s', '%s'],
            ['%d']
        );
    }
}

/**
 * The other half of the reconciliation above, added with refunds
 * (2026-09-16). That function only ever moved an invoice FORWARD, sent to
 * paid, which was fine while money only ever came in. A refund re-opens
 * the job's balance, so an invoice sitting at "paid" would then contradict
 * a job that is owed money again, on the invoice itself, in the customer's
 * emailed copy, and on the receivables list.
 *
 * Only invoices this plugin marked paid by reconciliation are moved back,
 * and only while the job genuinely owes money again. paid_at is cleared so
 * nothing downstream reads a payment date on an unpaid invoice.
 */
function paintops_reopen_invoices_for_job(  int $job_id  ) : void {
    // RETIRED (audit 2026-10-13, Mike's decision 10). A refund no longer
    // reopens a paid invoice: a refund on a settled job put the invoice back
    // to "Sent, Balance Due $500" with a live pay link in the customer's
    // emailed copy, as though they owed the money again. A refund is a
    // refund; when the scope actually shrank, the office lowers Billable
    // on Financials, and the Payments page says so. Kept as a no-op so the
    // callers in job-payments.php and job-financials-addon.php need no
    // guard.
    unset($job_id);
}

/**
 * What is actually still owed on ONE invoice, in whole currency units.
 *
 * The public invoice used to print, and charge, its frozen face value
 * (`amount_cents`), which is right only when nothing else has been
 * collected on the job. A customer who paid a deposit and then opened
 * the emailed invoice was shown the full amount and, if they paid it, was
 * charged for the deposit a second time (2026-09-16 audit).
 *
 * The model matches the receivables list on the dashboard: what is owed
 * on invoices is the total face value of the job's SENT invoices minus
 * everything in its Payments log, floored at zero, assigned to the newest
 * invoices first, because payments retire the oldest ones first. A job
 * with one invoice and no other payments therefore still returns the full
 * face value, which is the common case and is unchanged.
 */
function paintops_invoice_balance_due(  $invoice  ) : float {
    global $wpdb;
    if ( !$invoice ) {
        return 0.0;
    }
    if ( (string) $invoice->status === 'paid' ) {
        return 0.0;
    }
    $face = (int) $invoice->amount_cents / 100;
    $job_id = (int) $invoice->job_id;
    if ( $job_id <= 0 || !function_exists( 'paintops_job_amount_paid' ) ) {
        return $face;
    }
    // THE RULE (2026-09-29 audit, P1, found by three personas on three jobs).
    //
    // An invoice is raised for what is left to collect, so the job's
    // payments at that moment are already inside its face. Only money that
    // arrived AFTER it was raised can reduce it. The old version summed the
    // job's sent invoices and subtracted EVERY payment the job had ever
    // seen, so a $1,000 deposit logged before a $2,493 invoice made the
    // public page say "Balance Due $1,493.00" and the Stripe button charged
    // that; and once a first invoice was marked paid, its payment was
    // subtracted from the second one too ("Balance Due $200.00" on a $3,200
    // invoice).
    //
    // paid_before_cents is stamped at creation. -1 means the invoice predates
    // the column; for those, payments dated on or before the creation date
    // count as prior (same day counts as prior, so a legacy invoice can
    // never be under-billed; the worst case is that a same-day payment
    // shows on the job before it shows on the invoice, and the job-level
    // reconcile still marks it paid when the job is settled).
    $snapshot = (int) ($invoice->paid_before_cents ?? -1);
    if ( $snapshot < 0 ) {
        $created = substr( (string) $invoice->created_on, 0, 10 );
        $snapshot = (int) round( (float) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE job_id = %d AND payment_date <= %s",
            paintops_table( 'job_payments' ),
            $job_id,
            $created
        ) ) * 100 );
    }
    // Payments that settled OTHER invoices raised alongside this one are
    // spoken for: an invoice marked paid after this one was created consumed
    // its own face out of the money that arrived since.
    $consumed = (float) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(SUM(amount_cents), 0) FROM %i\n          WHERE job_id = %d AND id <> %d AND status = 'paid' AND paid_at IS NOT NULL AND paid_at > %s",
        paintops_table( 'job_invoices' ),
        $job_id,
        (int) $invoice->id,
        (string) $invoice->created_on
    ) ) / 100;
    $paid_now = (float) paintops_job_amount_paid( $job_id );
    $since = max( 0.0, $paid_now - $snapshot / 100 - $consumed );
    return round( max( 0.0, $face - $since ), 2 );
}

/**
 * Mark an invoice paid and log the payment into the job's Payments log so
 * Total Paid / Remaining Balance reflect it. Idempotent (Stripe retries the
 * webhook), guarded both by the status check and the session-id dedupe.
 */
function paintops_mark_invoice_paid(
    int $invoice_id,
    string $session_id,
    string $method = 'Stripe',
    ?float $charged = null
) : void {
    global $wpdb;
    $inv = paintops_get_invoice( $invoice_id );
    if ( !$inv ) {
        return;
    }
    // An already-paid invoice used to return here unconditionally. That is
    // right for a webhook RETRY of the same session, and wrong for a
    // genuinely different session: every hit of the public pay link
    // creates a NEW Checkout session, so a customer who opened the link
    // on two devices and paid on both had the second real payment
    // silently discarded, money in the bank that the books never saw
    // (2026-09-16 audit). Idempotency belongs on the payment's identity,
    // which is the session id, so a paid invoice now falls through to the
    // session-keyed dedupe below and only a manual re-click (no session
    // id) short-circuits here.
    if ( (string) $inv->status === 'paid' && $session_id === '' ) {
        return;
    }
    // What THIS invoice still has owing before the flip, for the manual
    // path below (the balance helper reads 0 once the status is paid).
    $po_own_due = paintops_invoice_balance_due( $inv );
    // Two callers since 2026-07-19 (pre-launch audit P0 #3): the Stripe
    // webhook (with a checkout session id) and the owner's manual
    // "Mark as Paid" button (empty session id, method 'Check / Cash').
    // Both flip the status AND log a row in the Job Financials Payments
    // log so Total Paid / Remaining Balance agree with the invoice, the
    // manual path used to not exist at all, leaving check-paid invoices
    // "sent" forever. Double-submit safety: the status flip above the
    // insert plus the early-return on already-paid means a second POST
    // can never double-log; the session-id dedupe below additionally
    // guards Stripe webhook replays.
    $update = [
        'status'  => 'paid',
        'paid_at' => current_time( 'mysql' ),
    ];
    $update_formats = ['%s', '%s'];
    if ( $session_id !== '' ) {
        $update['stripe_checkout_session_id'] = $session_id;
        $update_formats[] = '%s';
    }
    $wpdb->update(
        paintops_table( 'job_invoices' ),
        $update,
        [
            'id' => $invoice_id,
        ],
        $update_formats,
        ['%d']
    );
    $payments_table = paintops_table( 'job_payments' );
    $already = null;
    if ( $session_id !== '' ) {
        $already = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE stripe_checkout_session_id = %s LIMIT 1", $payments_table, $session_id ) );
    }
    if ( !$already ) {
        $po_face = (int) $inv->amount_cents / 100;
        // What Stripe actually captured, when the webhook could tell us.
        // The pay link charges the live balance, which can be less than
        // the invoice's frozen face value, so logging the face value would
        // over-record the payment.
        $po_amount = ( $charged !== null && $charged > 0 ? round( (float) $charged, 2 ) : $po_face );
        // MANUAL "Mark as Paid" logs what is actually still owed on the
        // job, not the invoice's frozen face value. An invoice raised for
        // the full job and then partly settled by a deposit logged
        // elsewhere would otherwise insert the whole face value on top of
        // that deposit, pushing amount_paid past gross and the balance
        // negative (2026-09-16 audit). The dashboard's own Mark as Paid
        // has always logged the remaining balance; this is the same rule.
        //
        // The Stripe path keeps the face value, because that is the amount
        // the customer was actually charged.
        if ( $session_id === '' && function_exists( 'paintops_job_financial_summary' ) ) {
            $po_fin = paintops_job_financial_summary( (int) $inv->job_id );
            // Clamp UNCONDITIONALLY, not only when a balance remains. The
            // first version of this guard skipped the clamp when the
            // balance was already zero, which is the one case where the
            // face value is guaranteed wrong: a job cleared from the
            // dashboard and then Marked as Paid again on its own invoice
            // logged the whole face value a second time and drove the
            // balance to minus the job. Only clamp where there is a gross
            // to clamp against; a job with no Payout and no quote has no
            // meaningful balance, so the face value stands.
            if ( (float) ($po_fin['gross'] ?? 0) > 0 ) {
                $po_amount = min( $po_face, max( 0.0, round( (float) ($po_fin['remaining_balance'] ?? 0), 2 ) ) );
            }
            // And never more than the invoice's OWN balance (audit
            // 2026-10-13, P1-1): a progress invoice the customer already
            // paid, pressed Mark as Paid to clear it, used to log its face
            // a second time (Paid $1,200 on a $600 invoice). Covered
            // already: the status flips above and nothing is logged.
            $po_amount = min( $po_amount, max( 0.0, $po_own_due ) );
        }
        if ( $po_amount > 0.005 ) {
            // Site time and the person, like every other payment row
            // (audit 2026-10-26 P2-11, decision 10): this path used to leave
            // both to the database, so the history showed the same money
            // at 11:02 pm and 4:02 pm. The webhook has no user; NULL then.
            $po_by = get_current_user_id();
            $wpdb->insert( $payments_table, [
                'job_id'                     => (int) $inv->job_id,
                'payment_date'               => current_time( 'Y-m-d' ),
                'amount'                     => $po_amount,
                'method'                     => $method,
                'stripe_checkout_session_id' => $session_id,
                'created_at'                 => current_time( 'mysql' ),
                'created_by'                 => ( $po_by > 0 ? $po_by : null ),
            ], [
                '%d',
                '%s',
                '%f',
                '%s',
                '%s',
                '%s',
                '%d'
            ] );
        }
        // PAID ONLINE: TELL PEOPLE (audit 2026-10-26 P2-14, decision 10).
        // The deposit path emails the office and the customer and writes a
        // history line; this one flipped the invoice and said nothing.
        // Same three things now, on the Stripe path only (a manual Mark as
        // Paid is the office's own doing and already answers on screen).
        if ( $session_id !== '' ) {
            $po_inv_now = ( paintops_get_invoice( $invoice_id ) ?: $inv );
            $po_job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $inv->job_id ) );
            $po_sym = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
            $po_amt_txt = $po_sym . number_format( (float) $po_amount, 2 );
            if ( $po_job ) {
                $po_profile = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [
                    'email' => '',
                ] );
                $po_to = ( !empty( $po_profile['email'] ) ? $po_profile['email'] : get_option( 'admin_email' ) );
                $po_subject = "Invoice paid online: {$po_job->custFirst} {$po_job->custLast} (Job #{$po_job->id})";
                $po_message = "Good news, an invoice was just paid online.\n\n" . "Customer: {$po_job->custFirst} {$po_job->custLast}\n" . "Address: {$po_job->custServiceAddress}\n" . "Invoice: {$inv->invoice_number}\n" . "Paid: {$po_amt_txt} by card\n\n" . 'Open the job: ' . paintops_admin_url( [
                    'jobFinancials' => (int) $inv->job_id,
                    'fin'           => 'invoices',
                ] );
                wp_mail(
                    $po_to,
                    $po_subject,
                    $po_message,
                    ( function_exists( 'paintops_mail_headers' ) ? paintops_mail_headers() : [] )
                );
                // The customer's receipt from the business (the same email
                // the Email button sends on a paid invoice).
                paintops_send_invoice_email( $po_inv_now );
            }
            if ( function_exists( 'paintops_log_communication' ) ) {
                paintops_log_communication( [
                    'job_id'     => (int) $inv->job_id,
                    'invoice_id' => (int) $invoice_id,
                    'comm_type'  => 'invoice_paid',
                    'recipient'  => (string) ($po_job->custEmail ?? ''),
                    'subject'    => 'Invoice ' . $inv->invoice_number . ' paid online, ' . $po_amt_txt . ' (Stripe)',
                ] );
            }
        }
    }
}

// end paintops_fs()->is__premium_only()
/** Email the invoice's pay link to the customer. Returns true on success. */
function paintops_send_invoice_email(  object $invoice  ) : bool {
    global $wpdb;
    $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $invoice->job_id ) );
    if ( !$job || empty( $job->custEmail ) || !is_email( $job->custEmail ) ) {
        return false;
    }
    $company = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [] );
    $biz = ( trim( (string) ($company['name'] ?? '') ) !== '' ? (string) $company['name'] : get_bloginfo( 'name' ) );
    $currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
    $url = paintops_invoice_public_url( $invoice );
    // What is still OWED, not the frozen face value: a customer who had
    // already paid a deposit was emailed the full amount and then shown a
    // smaller Balance Due when they followed the link (2026-09-16 audit).
    $amount = $currency . number_format( paintops_invoice_balance_due( $invoice ), 2 );
    $cust = trim( (string) ($job->custFirst ?? '') );
    $subject = 'Invoice ' . $invoice->invoice_number . ' from ' . $biz;
    if ( (string) $invoice->status === 'paid' ) {
        // A RECEIPT, not a bill (audit 2026-10-13, decision 6a). The Email
        // button on a paid invoice used to send "your invoice for $0.00.
        // You can view it and pay online here".
        $po_paid_on = ( !empty( $invoice->paid_at ) ? paintops_fmt_date( strtotime( (string) $invoice->paid_at ) ) : '' );
        $po_face_txt = $currency . number_format( (int) $invoice->amount_cents / 100, 2 );
        $subject = 'Receipt for invoice ' . $invoice->invoice_number . ' from ' . $biz;
        $body = 'Hi ' . (( $cust !== '' ? $cust : 'there' )) . ",\n\n" . "Invoice {$invoice->invoice_number} from {$biz} is paid in full" . (( $po_paid_on !== '' ? " as of {$po_paid_on}" : '' )) . ". We received {$po_face_txt}. Thank you!\n\n" . "You can view the paid invoice here:\n{$url}\n\n" . (( trim( (string) $invoice->message ) !== '' ? $invoice->message . "\n\n" : '' )) . "{$biz}";
    } else {
        $body = 'Hi ' . (( $cust !== '' ? $cust : 'there' )) . ",\n\n" . "Here's your invoice from {$biz} for {$amount}.\n\n" . (( function_exists( 'paintops_online_payments_ready' ) && paintops_online_payments_ready() ? "You can view it and pay online here:\n{$url}\n\n" : "You can view it here:\n{$url}\n\n" )) . (( trim( (string) $invoice->message ) !== '' ? $invoice->message . "\n\n" : '' )) . "Thank you!\n{$biz}";
    }
    // Opt-in credit at the very bottom (plain text; shown only when the
    // admin enabled it, see paintops_show_powered_by()).
    if ( function_exists( 'paintops_powered_by_footer_text' ) ) {
        $paintops_pb = paintops_powered_by_footer_text();
        if ( $paintops_pb !== '' ) {
            $body .= "\n\n" . $paintops_pb;
        }
    }
    // Same From/Reply-To as the quote email (2026-09-29 audit): this used to
    // go out as "WordPress <wordpress@...>", which looks like spam next to
    // the quote that came from the company.
    $headers = ( function_exists( 'paintops_mail_headers' ) ? paintops_mail_headers() : [] );
    if ( empty( $headers ) && !empty( $company['email'] ) && is_email( $company['email'] ) ) {
        $headers[] = 'Reply-To: ' . $company['email'];
    }
    $sent = wp_mail(
        $job->custEmail,
        $subject,
        $body,
        $headers
    );
    if ( $sent ) {
        // Communications log (2026-07-21): "Invoice emailed on <date>".
        if ( function_exists( 'paintops_log_communication' ) ) {
            paintops_log_communication( [
                'job_id'     => (int) $invoice->job_id,
                'invoice_id' => (int) $invoice->id,
                'comm_type'  => ( (string) $invoice->status === 'paid' ? 'invoice_receipt_email' : 'invoice_email' ),
                'recipient'  => (string) $job->custEmail,
                'subject'    => $subject,
            ] );
        }
        // sent_at is WHEN THE CUSTOMER WAS FIRST BILLED, not when we last
        // touched the invoice: it is the age the dashboard prints ("sent
        // 46 days ago", overdue past 14) and the ordering key the
        // receivables allocation uses. Overwriting it on a reminder
        // re-send reset a 46-day-old receivable to 0 days and moved it to
        // the front of the allocation, so every per-invoice figure landed
        // on the wrong invoice. A re-send is already recorded in
        // comm_log, which is the right home for "last touched"
        // (2026-09-16 audit).
        $po_send_update = [
            'status' => ( (string) $invoice->status === 'paid' ? 'paid' : 'sent' ),
        ];
        $po_send_fmt = ['%s'];
        if ( empty( $invoice->sent_at ) || (string) $invoice->sent_at === '0000-00-00 00:00:00' ) {
            $po_send_update['sent_at'] = current_time( 'mysql' );
            $po_send_fmt[] = '%s';
        }
        $wpdb->update(
            paintops_table( 'job_invoices' ),
            $po_send_update,
            [
                'id' => (int) $invoice->id,
            ],
            $po_send_fmt,
            ['%d']
        );
    }
    return (bool) $sent;
}

/**
 * Owner action handler for the ?jobInvoice= page (email the invoice). Returns
 * a notice HTML string. Called before the document renders so the status
 * reflects the action.
 */
function paintops_process_invoice_owner_action(  object $invoice  ) : string {
    global $wpdb;
    if ( !paintops_user_can_manage_invoices() ) {
        return '';
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- presence check only, compared against fixed values, the raw value is never output or stored
    if ( isset( $_POST['paintops_send_invoice'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_invoice_action_nonce'] ?? '' ) ), 'paintops_invoice_action_' . (int) $invoice->id ) ) {
        if ( paintops_send_invoice_email( $invoice ) ) {
            return '<div class="paintops-notice is-success">' . (( (string) $invoice->status === 'paid' ? 'Receipt emailed to the customer.' : 'Invoice emailed to the customer.' )) . '</div>';
        }
        return '<div class="paintops-notice is-error">Could not email the invoice. Check that the customer has a valid email address on the job.</div>';
    }
    // Manual "Mark as Paid" for check/cash payments (2026-07-19, audit
    // P0 #3). Logs the payment too, so the job's balance and Paid pill
    // agree without a separate Financials entry.
    if ( isset( $_POST['paintops_mark_invoice_paid_manual'] ) && (string) $invoice->status !== 'paid' && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_invoice_action_nonce'] ?? '' ) ), 'paintops_invoice_action_' . (int) $invoice->id ) ) {
        $po_before_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d", paintops_table( 'job_payments' ), (int) $invoice->job_id ) );
        paintops_mark_invoice_paid( (int) $invoice->id, '', 'Check / Cash' );
        $po_after_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d", paintops_table( 'job_payments' ), (int) $invoice->job_id ) );
        return '<div class="paintops-notice is-success">' . (( $po_after_rows > $po_before_rows ? 'Invoice marked paid and the payment was logged to Job Financials.' : 'Invoice marked paid. The payments already recorded on this job cover it, so nothing new was logged.' )) . '</div>';
    }
    return '';
}

/**
 * In-app send for the AI-drafted payment reminder (Mike 2026-07-27):
 * same prepare-review-submit shape as sending a quote, so the admin
 * edits the draft on screen and one click emails it, instead of hopping
 * out to a mail app. The recipient is always re-derived server-side from
 * the invoice's job record; the client only supplies subject and body.
 */
function paintops_ajax_send_invoice_reminder() : void {
    // Nonce first, standalone, before ANY other request value is read.
    // check_ajax_referer() dies on failure, nothing below runs without it.
    check_ajax_referer( 'paintops_send_invoice_reminder', 'nonce' );
    if ( !function_exists( 'paintops_user_can_manage_invoices' ) || !paintops_user_can_manage_invoices() ) {
        wp_send_json_error( [
            'message' => 'You do not have permission to send invoice reminders.',
        ] );
    }
    $invoice_id = ( isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0 );
    if ( $invoice_id <= 0 ) {
        wp_send_json_error( [
            'message' => 'Invoice not found.',
        ] );
    }
    $invoice = paintops_get_invoice( $invoice_id );
    if ( !$invoice ) {
        wp_send_json_error( [
            'message' => 'Invoice not found.',
        ] );
    }
    global $wpdb;
    $rem_job = $wpdb->get_row( $wpdb->prepare( "SELECT custEmail, custFirst, custLast FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $invoice->job_id ) );
    $to = ( $rem_job ? sanitize_email( (string) $rem_job->custEmail ) : '' );
    if ( $to === '' || !is_email( $to ) ) {
        wp_send_json_error( [
            'message' => 'No valid customer email on this job. Add one on the job form first.',
        ] );
    }
    $subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
    $body = sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) );
    if ( $subject === '' || trim( $body ) === '' ) {
        wp_send_json_error( [
            'message' => 'Add a subject and a message before sending.',
        ] );
    }
    $sent = wp_mail(
        $to,
        $subject,
        $body,
        ( function_exists( 'paintops_mail_headers' ) ? paintops_mail_headers() : [] )
    );
    if ( !$sent ) {
        wp_send_json_error( [
            'message' => 'The email could not be sent. Your host\'s mail function refused it, try Open in email app instead.',
        ] );
    }
    if ( function_exists( 'paintops_log_communication' ) ) {
        paintops_log_communication( [
            'job_id'     => (int) $invoice->job_id,
            'invoice_id' => (int) $invoice->id,
            'comm_type'  => 'reminder_email',
            'recipient'  => $to,
            'subject'    => $subject,
        ] );
    }
    wp_send_json_success( [
        'message' => 'Reminder passed to your email service for ' . $to . '. We cannot confirm it arrived.',
    ] );
}

add_action( 'wp_ajax_paintops_send_invoice_reminder', 'paintops_ajax_send_invoice_reminder' );
/**
 * Public customer invoice page (no login, token-gated), and the Stripe
 * "pay online" redirect. Hooked on init like the public quote page so it
 * renders a bare standalone page and exits before the theme loads.
 */
function paintops_handle_public_invoice_request() : void {
    // New name first, old name second, so an invoice emailed weeks ago and
    // paid today still opens.
    $po_invoice_param = paintops_public_param( 'invoice' );
    if ( $po_invoice_param === null ) {
        return;
    }
    // Before any output: an invoice names the customer and the amount owed.
    paintops_noindex_header();
    $inv_id = (int) $po_invoice_param;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $token = ( isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '' );
    $invoice = paintops_get_invoice( $inv_id );
    $valid = $invoice && !empty( $invoice->public_token ) && $token !== '' && hash_equals( (string) $invoice->public_token, $token );
    if ( !$valid ) {
        paintops_render_invoice_shell( '<h1>Link not found</h1><p>This invoice link isn&#39;t valid. Please contact us and we&#39;ll send you a fresh one.</p>' );
        exit;
    }
    // Optional privacy window (Settings > Privacy, off by default). An
    // invoice link names the customer and what they owe, and lives in an
    // inbox indefinitely; this lets the owner give it a shelf life.
    if ( function_exists( 'paintops_public_link_is_expired' ) && paintops_public_link_is_expired( ( function_exists( 'paintops_public_link_anchor' ) ? paintops_public_link_anchor( (string) ($invoice->created_on ?? ''), 'invoice', (int) $invoice->id ) : $invoice->created_on ?? '' ) ) ) {
        paintops_render_invoice_shell( paintops_public_link_expired_html() );
        exit;
    }
    // A VOIDED INVOICE'S LINK KEEPS WORKING AND SAYS WHAT HAPPENED.
    //
    // The customer is holding this number. They may have forwarded it to
    // their own bookkeeper or entered it in their own system, and the one
    // thing they need to know is whether they still owe it. Before this,
    // cancelling an invoice meant DELETING it, so the link they had turned
    // into "Link not found" and left them guessing (2026-09-28).
    //
    // Where a replacement was raised, the new invoice is offered by name and
    // by link, so the old number leads somewhere instead of dead-ending.
    if ( (string) $invoice->status === 'void' ) {
        $vo_when = trim( (string) ($invoice->voided_at ?? '') );
        $vo_date = ( $vo_when !== '' ? date_i18n( get_option( 'date_format' ), strtotime( $vo_when ) ) : '' );
        $vo_why = trim( (string) ($invoice->void_reason ?? '') );
        $vo = '<h1>This invoice was cancelled</h1>';
        $vo .= '<p>Invoice ' . esc_html( (string) $invoice->invoice_number ) . (( $vo_date !== '' ? ' was cancelled on ' . esc_html( $vo_date ) : ' has been cancelled' )) . '. You do not owe anything on it.</p>';
        if ( $vo_why !== '' ) {
            $vo .= '<p><strong>Reason:</strong> ' . esc_html( $vo_why ) . '</p>';
        }
        $vo_new = (int) ($invoice->replaced_by_id ?? 0);
        if ( $vo_new > 0 ) {
            $vo_repl = paintops_get_invoice( $vo_new );
            if ( $vo_repl && !empty( $vo_repl->public_token ) ) {
                $vo .= '<p>It was replaced by invoice ' . esc_html( (string) $vo_repl->invoice_number ) . '. <a href="' . esc_url( paintops_invoice_public_url( $vo_repl ) ) . '">Open the current invoice</a>.</p>';
            } elseif ( $vo_repl ) {
                $vo .= '<p>It was replaced by invoice ' . esc_html( (string) $vo_repl->invoice_number ) . '.</p>';
            }
        }
        $vo .= '<p>If you have any questions, please contact us.</p>';
        paintops_render_invoice_shell( $vo );
        exit;
    }
    // (2026-07-19, audit polish) An invoice shared via "Copy customer
    // link" (never emailed) used to sit in 'draft' forever, invisible to
    // the Unpaid Invoices receivables alert. The customer opening the
    // link IS the send: promote draft -> sent on first open, stamping
    // sent_at so the alert's age is when they first saw it.
    //
    // (2026-09-15) NOT WHEN THE OWNER IS THE ONE LOOKING. Mike opened his
    // own copied link to check it and the invoice came back "Sent", which
    // was simply untrue: nobody had sent anything. A logged-in user who
    // can manage invoices is PREVIEWING, not receiving, so the promotion
    // is skipped for them. A paying customer is never logged in on this
    // page, so the receivables alert still gets its "sent" the moment a
    // real recipient opens the link.
    $po_inv_preview = is_user_logged_in() && paintops_user_can_manage_invoices();
    if ( !$po_inv_preview && (string) $invoice->status === 'draft' ) {
        global $wpdb;
        $wpdb->update(
            paintops_table( 'job_invoices' ),
            [
                'status'  => 'sent',
                'sent_at' => current_time( 'mysql' ),
            ],
            [
                'id' => (int) $invoice->id,
            ],
            ['%s', '%s'],
            ['%d']
        );
        $invoice = paintops_get_invoice( $inv_id );
    }
    // Pay action -> Stripe Checkout for what is still OWED on this
    // invoice, not its frozen face value, so a customer who already paid a
    // deposit is not charged for it twice (2026-09-16 audit).
    if ( isset( $_GET['pay'] ) && (string) $invoice->status !== 'paid' ) {
        $po_pay_due = paintops_invoice_balance_due( $invoice );
        $po_pay_cents = (int) round( $po_pay_due * 100 );
        $can_pay = function_exists( 'paintops_online_payments_ready' ) && paintops_online_payments_ready() && function_exists( 'paintops_create_stripe_checkout_session' ) && $po_pay_cents > 0;
        if ( $can_pay ) {
            global $wpdb;
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $invoice->job_id ) );
            $company = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [] );
            $biz = ( trim( (string) ($company['name'] ?? '') ) !== '' ? (string) $company['name'] : get_bloginfo( 'name' ) );
            $url = paintops_invoice_public_url( $invoice );
            $session = paintops_create_stripe_checkout_session( [
                'estimate_id'    => 0,
                'invoice_id'     => (int) $invoice->id,
                'job_id'         => (int) $invoice->job_id,
                'amount_cents'   => $po_pay_cents,
                'fee_cents'      => ( function_exists( 'paintops_card_fee_on' ) ? (int) round( paintops_card_fee_on( $po_pay_due ) * 100 ) : 0 ),
                'description'    => 'Invoice ' . $invoice->invoice_number . ': ' . $biz,
                'customer_email' => ( $job ? (string) $job->custEmail : '' ),
                'success_url'    => add_query_arg( 'paid', '1', $url ),
                'cancel_url'     => add_query_arg( 'cancelled', '1', $url ),
            ] );
            if ( !is_wp_error( $session ) ) {
                $wpdb->update(
                    paintops_table( 'job_invoices' ),
                    [
                        'stripe_checkout_session_id' => $session['id'],
                    ],
                    [
                        'id' => (int) $invoice->id,
                    ],
                    ['%s'],
                    ['%d']
                );
                // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- destination is the Stripe-hosted checkout URL just returned by Stripe's API; wp_safe_redirect() would refuse the external host.
                wp_redirect( esc_url_raw( $session['url'] ) );
                exit;
            }
            paintops_render_invoice_shell( '<h1>Payment could not start</h1><p>' . esc_html( $session->get_error_message() ) . '</p><p>Please contact us and we\'ll help arrange payment.</p>' );
            exit;
        }
    }
    // (2026-07-19, audit P1) "Paid" is claimed ONLY from the webhook-set
    // status, never from the spoofable ?paid=1 return flag. Returning from
    // Stripe before the webhook lands shows a neutral "finalizing" state
    // instead: no paid claim, no pay button (double-payment guard), and a
    // 5s auto-reload (capped) until the status flips for real.
    $really_paid = (string) $invoice->status === 'paid';
    $processing = !$really_paid && isset( $_GET['paid'] );
    $paid = $really_paid || $processing;
    // suppresses the pay button below
    $doc = paintops_render_invoice_document( $invoice, true );
    $banner = '';
    if ( $really_paid ) {
        $banner = '<div style="margin:0 0 18px;padding:14px;background:#dff0d8;color:#3c763d;border-radius:8px;font-weight:600;text-align:center;">This invoice has been paid. Thank you!</div>';
    } elseif ( $processing ) {
        // data-po-poll drives assets/js/customer-poll.js (printed by the
        // shell through the enqueue API): reload up to 12 times, 5s
        // apart, until the webhook-set paid state lands.
        $banner = '<div data-po-poll="po_inv_poll" style="margin:0 0 18px;padding:14px;background:#f3f9fd;color:#31708f;border-radius:8px;font-weight:600;text-align:center;">Finishing up your payment&hellip; this page will update by itself in a few seconds. If it doesn\'t, don\'t pay again, just contact us and we\'ll confirm it went through.</div>';
    } elseif ( isset( $_GET['cancelled'] ) ) {
        $banner = '<div style="margin:0 0 18px;padding:12px;background:#fcf3d2;color:#8a6d3b;border-radius:8px;text-align:center;">Payment was cancelled. You can try again below whenever you\'re ready.</div>';
    }
    // (poll counters are cleared automatically by customer-poll.js when
    // no data-po-poll element is on the page)
    $pay_html = '';
    if ( !$paid ) {
        // Both the gate and the label read what is actually owed. The
        // button used to advertise the frozen face value while the click
        // charged the live balance, so a customer with a deposit on file
        // saw "Pay $10,000.00 online" directly above a "Balance Due
        // $7,000.00" line; and once a job was settled by check the button
        // still rendered, and clicking it just re-rendered the same page
        // forever (2026-09-16 audit).
        $po_btn_due = paintops_invoice_balance_due( $invoice );
        $can_pay = function_exists( 'paintops_online_payments_ready' ) && paintops_online_payments_ready() && $po_btn_due > 0.005;
        if ( $can_pay ) {
            $currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
            $amount = $currency . number_format( $po_btn_due, 2 );
            $pay_url = esc_url( add_query_arg( 'pay', '1', paintops_invoice_public_url( $invoice ) ) );
            // Disclose the card fee ON the button, not only on the Stripe
            // page, so the customer is never surprised by a total larger
            // than the balance the button advertises (2026-09-16). Absent
            // whenever the fee is switched off in Pricing Rules.
            $po_btn_fee = ( function_exists( 'paintops_card_fee_on' ) ? paintops_card_fee_on( $po_btn_due ) : 0.0 );
            $po_btn_note = ( $po_btn_fee > 0.005 ? 'A ' . esc_html( rtrim( rtrim( number_format( paintops_card_fee_percent(), 2 ), '0' ), '.' ) ) . '% card processing fee of ' . esc_html( $currency . number_format( $po_btn_fee, 2 ) ) . ' is added at checkout. Secure payment powered by Stripe.' : 'Secure payment powered by Stripe.' );
            $pay_html = '<div style="text-align:center;margin:22px 0;"><a href="' . $pay_url . '" style="display:inline-block;background:#2f8f4e;color:#fff;font-weight:700;font-size:17px;padding:14px 30px;border-radius:8px;text-decoration:none;">Pay ' . esc_html( $amount ) . ' online</a><p style="font-size:12px;color:#777;margin:8px 0 0;">' . $po_btn_note . '</p></div>';
        }
    }
    paintops_render_invoice_shell( $banner . $pay_html . $doc, true );
    exit;
}

add_action( 'init', 'paintops_handle_public_invoice_request' );
/** Bare standalone HTML wrapper for the public invoice page. */
function paintops_render_invoice_shell(  string $body_html, bool $wide = false  ) : void {
    ?>
<!DOCTYPE html>
<html lang="<?php 
    echo esc_attr( get_bloginfo( 'language' ) );
    ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php 
    paintops_noindex_meta();
    ?>
<title>Invoice</title>
<?php 
    // Both stylesheets through the enqueue API: register, then print the
    // link tags right here in this standalone document's head.
    paintops_customer_doc_styles();
    wp_register_style(
        'paintops-invoice-doc',
        plugins_url( ( function_exists( 'paintops_css_path' ) ? paintops_css_path( 'invoice-doc' ) : 'assets/css/invoice-doc.css' ), PAINTOPS_PLUGIN_FILE ),
        [],
        PAINTOPS_VERSION
    );
    wp_print_styles( ['paintops-invoice-doc'] );
    ?>
</head>
<body class="po-doc po-inv-shell-body">
<div class="paintops-invoice-shell<?php 
    echo esc_attr( ( $wide ? ' po-inv-wide' : '' ) );
    ?>"><?php 
    echo wp_kses( $body_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></div>
<?php 
    paintops_customer_doc_scripts();
    ?>
</body>
</html>
    <?php 
}

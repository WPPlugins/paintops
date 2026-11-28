<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
/**
 * Included File: Dashboard Alerts
 *
 * Two "needs attention" nudges combined into one dashboard card,
 * deliberately invisible when there's nothing to flag, matching the
 * rest of the dashboard's "don't show it unless there's something to
 * act on" approach.
 *
 *   1. Quotes that have gone quiet: jobType 1, not completed/closed,
 *      with no edit in PAINTOPS_QUOTE_STALE_DAYS days. Contractors lose
 *      real business just by forgetting to circle back on a quote.
 *      Missing contact info gets a small inline note right on this row
 *      (instead of its own separate alerts section, which was overkill
 *      for something as small as a missing email) since a stale quote
 *      with no email/phone is exactly the case where Send Follow-Up
 *      Email/Text Follow-Up would otherwise fail with nothing to work
 *      with.
 *
 *   2. Completed jobs with no material expenses logged. Reuses
 *      paintops_job_financial_summary(), the same already-fixed function
 *      the Profits page and job reports use, so a job flagged here
 *      is judged by the exact same numbers that feed the profit-per-
 *      hour figures, not a separate one-off calculation.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/** Days with no activity before an open quote gets flagged. */
define( 'PAINTOPS_QUOTE_STALE_DAYS', 7 );
/** How far back to check completed jobs for missing expenses. */
define( 'PAINTOPS_EXPENSE_CHECK_DAYS', 60 );
/**
 * Open quotes nobody has touched in a while.
 */
function paintops_get_stale_quotes() : array {
    global $wpdb;
    $jobs_table = paintops_table( 'jobs' );
    $comm_table = paintops_table( 'comm_log' );
    // exclude_from_reports IS HONORED HERE. The flag means "keep this row out
    // of my numbers", and a quote the owner flagged has no business in the
    // panel whose whole job is to surface the three things they forgot.
    //
    // It is also what keeps the request importer from making this panel
    // useless. Every imported request matches jobType 1, not completed, not
    // lost, nothing logged, so importing a year of history would fill "Needs
    // Your Attention" with hundreds of quiet quotes, which is the same as
    // switching it off. The importer sets this column on past work.
    //
    // A plain != 1 rather than COALESCE, unlike the quote-stats card: this
    // query selects from the jobs table itself with no join, so the column is
    // never NULL here.
    // A follow-up counts as activity (Mike 2026-07-29): sending the
    // follow-up email logs comm_type followup_email, and tapping Text
    // Follow-Up logs text_click through the app-wide data-po-comm
    // listener, but neither touches jobs.updated_on, so the quote used
    // to stay flagged right after the owner followed up. Any comm_log
    // entry for the job inside the stale window now clears it; if the
    // customer still goes quiet, the quote resurfaces once that
    // follow-up itself is older than the window.
    return ( $wpdb->get_results( $wpdb->prepare(
        "SELECT j.* FROM %i j\n         WHERE j.jobType = 1 AND j.completed != 1 AND j.not_won != 1\n           AND j.exclude_from_reports != 1\n           AND j.updated_on <= DATE_SUB(NOW(), INTERVAL %d DAY)\n           AND NOT EXISTS (\n               SELECT 1 FROM %i c\n               WHERE c.job_id = j.id\n                 AND c.sent_at > DATE_SUB(NOW(), INTERVAL %d DAY)\n           )\n         ORDER BY j.updated_on ASC\n         LIMIT 10",
        $jobs_table,
        PAINTOPS_QUOTE_STALE_DAYS,
        $comm_table,
        PAINTOPS_QUOTE_STALE_DAYS
    ) ) ?: [] );
}

/**
 * Recently completed jobs with nothing logged in job_expenses, a
 * sign the profit numbers for that job are probably overstated.
 */
function paintops_get_jobs_missing_expenses() : array {
    // Follow-up visits (callback/punch_list/addon) are EXEMPT from this
    // warning (Mike 2026-07-23): punch lists and callbacks typically burn
    // leftover materials already on site, so "no materials logged" on
    // them is normal, not a gap, and by that stage the user knows how to
    // add a receipt when one actually exists. Jobs flagged
    // no_materials_needed (job form checkbox, same day: the customer
    // supplied everything) are exempt for the same reason.
    global $wpdb;
    if ( !function_exists( 'paintops_job_financial_summary' ) ) {
        return [];
    }
    $jobs_table = paintops_table( 'jobs' );
    $candidates = ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i\n         WHERE jobType = 2 AND completed = 1\n           AND COALESCE(visit_type, 'original') = 'original'\n           AND no_materials_needed != 1\n           AND updated_on >= DATE_SUB(NOW(), INTERVAL %d DAY)\n         ORDER BY updated_on DESC\n         LIMIT 50", $jobs_table, PAINTOPS_EXPENSE_CHECK_DAYS ) ) ?: [] );
    $flagged = [];
    foreach ( $candidates as $job ) {
        $summary = paintops_job_financial_summary( (int) $job->id );
        if ( (float) ($summary['material_expenses'] ?? 0) <= 0 ) {
            $flagged[] = $job;
        }
    }
    return $flagged;
}

/**
 * Sent-but-unpaid invoices (2026-07-19, the receivables gap from the
 * pre-launch audit): every invoice that went to a customer and hasn't
 * been paid yet, oldest first, joined to its job for the name. "Sent"
 * is the meaningful state, drafts the owner hasn't sent yet aren't
 * receivables. Age is measured from sent_at (falling back to created_on
 * for rows sent before sent_at existed). Financials-gated by the caller,
 * same as the missing-expenses check.
 */
function paintops_get_unpaid_invoices() : array {
    global $wpdb;
    // ALL sent invoices, not a capped slice. The netting below removes
    // covered ones, so a LIMIT applied first meant the 15 oldest were
    // fetched, most of them already settled, and newer live receivables
    // were never seen at all, while the section heading still printed a
    // figure that read as the whole book (2026-09-16 audit). The display
    // cap now lives with the display, after the filter.
    $rows = ( $wpdb->get_results( $wpdb->prepare( "SELECT i.id, i.invoice_number, i.amount_cents, i.job_id,\n                COALESCE(i.sent_at, i.created_on) AS owed_since,\n                j.custFirst, j.custLast\n         FROM %i i\n         LEFT JOIN %i j ON j.id = i.job_id\n         WHERE i.status = 'sent'\n         ORDER BY owed_since ASC", paintops_table( 'job_invoices' ), paintops_table( 'jobs' ) ) ) ?: [] );
    if ( empty( $rows ) ) {
        return [];
    }
    // Reconcile against real payments (Mike 2026-09-10): an invoice's status
    // only flips to 'paid' when it's cleared from the invoice screen, but
    // payments logged in the job's Payments log (or a deposit, Stripe, etc.)
    // reduce what's actually owed.
    //
    // REWRITTEN 2026-09-16 after an audit found two defects in how that was
    // done:
    //
    // 1. It allocated the job's REMAINING balance oldest-invoice-first.
    //    That is backwards. Money paid retires the oldest invoices first,
    //    so what is still unpaid belongs to the NEWEST ones. The old order
    //    attached every per-invoice figure, and its age, to the wrong
    //    invoice: a settled first invoice showed as 107 days overdue while
    //    the genuinely unpaid second one vanished.
    //
    // 2. It measured against the job's gross rather than against what has
    //    been invoiced. A job with no Payout and no quote has gross 0, so a
    //    real $9,500 sent invoice netted to zero and disappeared from the
    //    list and from the total.
    //
    // The model now: for each job, what is owed on invoices is the total
    // sent-invoice face value minus everything paid on that job, floored at
    // zero, and that residue is assigned to the newest invoices first.
    $by_job = [];
    foreach ( $rows as $r ) {
        $by_job[(int) $r->job_id][] = $r;
    }
    $keep = [];
    foreach ( $by_job as $jid => $job_rows ) {
        $invoiced = 0.0;
        foreach ( $job_rows as $r ) {
            $invoiced += (int) $r->amount_cents / 100;
        }
        $paid = ( function_exists( 'paintops_job_amount_paid' ) ? (float) paintops_job_amount_paid( (int) $jid ) : 0.0 );
        $owed = round( max( 0.0, $invoiced - $paid ), 2 );
        // Newest first, so the residue lands on the invoices the payments
        // have not reached yet.
        $newest_first = array_reverse( $job_rows );
        foreach ( $newest_first as $r ) {
            $face = (int) $r->amount_cents / 100;
            $alloc = min( $face, $owed );
            if ( $alloc <= 0.005 ) {
                continue;
                // covered by recorded payments, not a live receivable
            }
            $owed = round( $owed - $alloc, 2 );
            $r->outstanding_cents = (int) round( $alloc * 100 );
            $keep[] = $r;
        }
    }
    // Oldest still-owed first, which is the order the section reads in,
    // then cap for display.
    usort( $keep, static function ( $a, $b ) {
        return strcmp( (string) $a->owed_since, (string) $b->owed_since );
    } );
    // NOT sliced here. The caller prints a total in the section heading,
    // and slicing before that total is computed made "Unpaid Invoices,
    // $15,000 outstanding" the sum of the fifteen rows that fit rather
    // than the receivables book (2026-09-16 audit). The display cap is
    // applied where the rows are rendered.
    return $keep;
}

/**
 * THE RECEIVABLES PICTURE, DE-DUPLICATED, IN ONE PLACE.
 *
 * Returns the unpaid invoices and the unpaid completed jobs with the overlap
 * between them already removed, plus a count and a total across both. Every
 * surface that wants to say "you are waiting on N payments worth $X" reads
 * this, so none of them can quietly mean something different by it.
 *
 * WHY IT IS A FUNCTION NOW. The netting used to live inline in the alerts
 * card renderer. The Wrapping Up section in the rows view ran the same two
 * scans WITHOUT it and showed one $9,500 receivable twice, reading as
 * $19,000 with two competing "clear this" buttons; that is part of why
 * Wrapping Up was deleted on 2026-09-19 rather than fixed. Anything that
 * wants the figure again has to be able to get it right by default.
 *
 * The job-level list exists because the free build has no invoices and would
 * otherwise show a balance forever with no way to clear it. Whether a debt
 * already appears as an invoice is a property of the DATA, not of the
 * licence, so there is no tier gate here: the overlap is removed per job.
 *
 * Invoice amounts are stored in CENTS and job balances in dollars. The
 * conversion happens here, once, rather than at each call site, because
 * getting it wrong is a hundredfold error in a figure about money.
 *
 * @return array{invoices:array,jobs:array,count:int,total:float}
 */
function paintops_receivables_snapshot() : array {
    $out = [
        'invoices' => [],
        'jobs'     => [],
        'count'    => 0,
        'total'    => 0.0,
    ];
    if ( !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
        return $out;
    }
    $invoices = paintops_get_unpaid_invoices();
    $jobs = paintops_get_unpaid_completed_jobs();
    if ( $jobs && $invoices ) {
        $invoiced = [];
        foreach ( $invoices as $ui ) {
            $invoiced[(int) $ui->job_id] = true;
        }
        $jobs = array_values( array_filter( $jobs, static function ( $uj ) use($invoiced) {
            return empty( $invoiced[(int) $uj->id] );
        } ) );
    }
    $total = 0.0;
    foreach ( $invoices as $inv ) {
        $total += (float) (int) ($inv->outstanding_cents ?? $inv->amount_cents) / 100;
    }
    foreach ( $jobs as $j ) {
        $total += (float) ($j->po_balance ?? 0);
    }
    $out['invoices'] = $invoices;
    $out['jobs'] = $jobs;
    $out['count'] = count( $invoices ) + count( $jobs );
    $out['total'] = $total;
    return $out;
}

/**
 * Completed Jobs (jobType 2, completed) that still have money outstanding,
 * per the same canonical summary the board cards and the job-view balance
 * badge use. Free tier's home for collecting: each row renders with a
 * one-click "Mark as Paid" (Pro collects via invoices + the Payments log,
 * and has the Unpaid Invoices section above instead). Newest-first,
 * bounded: only the 40 most recent completed jobs are checked (the
 * summary is a per-job computation) and at most 15 render.
 */
function paintops_get_unpaid_completed_jobs() : array {
    global $wpdb;
    if ( !function_exists( 'paintops_job_financial_summary' ) ) {
        return [];
    }
    // The balance test used to run in PHP AFTER a SQL `LIMIT 40`, so the
    // scan covered "the 40 newest completed jobs" rather than "jobs with
    // money owed": a shop whose 40 newest were all settled was told
    // everything was collected while older jobs still owed thousands
    // (2026-09-16 audit). The filter is now in SQL, using the same gross
    // fallback and payments roll-up as paintops_job_financial_summary(),
    // so the cap applies to jobs that actually owe. exclude_from_reports
    // is honored here too, matching every other scan on the page.
    $jobs_t = paintops_table( 'jobs' );
    $fin_t = paintops_table( 'job_financials' );
    $pay_t = paintops_table( 'job_payments' );
    $est_t = paintops_table( 'estimates' );
    $rows = ( $wpdb->get_results( $wpdb->prepare(
        "SELECT j.id, j.jobTitle, j.jobCat, j.custFirst, j.custLast,\n                COALESCE(f.gross_amount, 0) AS gross_raw,\n                COALESCE((SELECT e.estTotal FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1), 0) AS quote_total,\n                COALESCE(p.paid, 0) AS paid\n           FROM %i j\n           LEFT JOIN %i f ON f.job_id = j.id\n           LEFT JOIN ( SELECT job_id, SUM(amount) AS paid FROM %i GROUP BY job_id ) p ON p.job_id = j.id\n          WHERE j.jobType = 2\n            AND j.completed = 1\n            AND COALESCE(j.exclude_from_reports, 0) = 0\n       ORDER BY j.id DESC",
        $est_t,
        $jobs_t,
        $fin_t,
        $pay_t
    ) ) ?: [] );
    $out = [];
    foreach ( $rows as $j ) {
        $gross = ( (float) $j->gross_raw > 0 ? (float) $j->gross_raw : (float) $j->quote_total );
        if ( $gross <= 0 ) {
            continue;
        }
        $balance = $gross - (float) $j->paid;
        if ( $balance <= 0.005 ) {
            continue;
        }
        $j->po_balance = round( $balance, 2 );
        $out[] = $j;
        if ( count( $out ) >= 15 ) {
            break;
        }
    }
    return $out;
}

function paintops_render_dashboard_alerts() : string {
    global $wpdb;
    // "Mark as Paid" POST from the unpaid-jobs section below (free tier;
    // moved here from the job view, Mike 2026-07-22, it sat randomly
    // there). Handled BEFORE the lists are fetched so the job drops out
    // of the section on the same page load. Writes the same job_payments
    // row the Pro Financials form would, so cards/Profits/an eventual
    // upgrade all see a normal payment.
    // "Archive" POST from the stale-quotes section (Mike 2026-07-29): the
    // owner knows a quote is dead (customer said no, went elsewhere) and
    // following up would be pointless. Semantically identical to the
    // board's "Mark as Not Won" (same not_won flag, same estimate
    // win-stamp clearing), so the quote leaves this list AND the board's
    // open Quotes column together, lands in Not Won, and stays counted
    // in win-rate stats. Reversible from the board's Not Won drawer.
    $archive_notice = '';
    if ( isset( $_POST['paintops_archive_quote'] ) && function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() ) {
        $aq_id = (int) ($_POST['job_id'] ?? 0);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        if ( $aq_id > 0 && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_archive_quote_nonce'] ?? '' ) ), 'paintops_archive_quote_' . $aq_id ) ) {
            $wpdb->update(
                paintops_table( 'jobs' ),
                [
                    'not_won'    => 1,
                    'updated_on' => paintops_db_now(),
                ],
                [
                    'id'      => $aq_id,
                    'jobType' => 1,
                ],
                ['%d', '%s'],
                ['%d', '%d']
            );
            if ( function_exists( 'paintops_clear_estimate_win_stamp' ) ) {
                paintops_clear_estimate_win_stamp( $aq_id );
            }
            $archive_notice = paintops_doc_type_label_for_job( $aq_id ) . ' archived as Not Won. Find it again in the job board\'s Not Won column.';
        }
    }
    $paid_notice = '';
    if ( isset( $_POST['paintops_mark_job_paid'] ) && function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() && function_exists( 'paintops_job_financial_summary' ) ) {
        $mp_id = (int) ($_POST['job_id'] ?? 0);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        if ( $mp_id > 0 && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_mark_paid_nonce'] ?? '' ) ), 'paintops_mark_paid_' . $mp_id ) ) {
            $mp_fin = paintops_job_financial_summary( $mp_id );
            $mp_remaining = round( (float) ($mp_fin['remaining_balance'] ?? 0), 2 );
            if ( $mp_remaining > 0.005 ) {
                $wpdb->insert( paintops_table( 'job_payments' ), [
                    'job_id'       => $mp_id,
                    'payment_date' => current_time( 'Y-m-d' ),
                    'amount'       => $mp_remaining,
                    'method'       => 'Marked as paid',
                    'created_by'   => get_current_user_id(),
                    'created_at'   => current_time( 'mysql' ),
                ], [
                    '%d',
                    '%s',
                    '%f',
                    '%s',
                    '%d',
                    '%s'
                ] );
                if ( function_exists( 'paintops_reconcile_paid_invoices_for_job' ) ) {
                    paintops_reconcile_paid_invoices_for_job( $mp_id );
                }
                $mp_cur = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
                $paid_notice = 'Marked as paid: ' . $mp_cur . number_format( $mp_remaining, 2 ) . ' logged as received today.';
            }
        }
    }
    $stale_quotes = paintops_get_stale_quotes();
    // Missing-expenses is a financial-completeness check (see
    // paintops_get_jobs_missing_expenses() docblock), Administrator-only,
    // same as Profits and a job's own Financials box.
    $can_view_financials = function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
    $missing_expenses = ( $can_view_financials ? paintops_get_jobs_missing_expenses() : [] );
    // The job-level list exists because free has no invoices and would
    // otherwise show a balance forever with no way to clear it. Whether a
    // debt already appears above is a property of the DATA, not of the
    // licence: a site that raised invoices under Pro and then lapsed had
    // both lists running and showed one $9,500 receivable twice, reading
    // as $19,000 with two competing "clear this" buttons (2026-09-16
    // audit). So the tier gate is gone and the overlap is removed per
    // job instead.
    // (An unused $is_free licence check stood here; removed in backlog 4.)
    // Both lists, already netted against each other, from the one function
    // that knows how. The netting used to be written out here; it moved into
    // paintops_receivables_snapshot() so the rows view can show the same
    // figure without a second copy of the rule drifting away from this one.
    $po_recv = paintops_receivables_snapshot();
    $unpaid_invoices = $po_recv['invoices'];
    $unpaid_jobs = $po_recv['jobs'];
    // Still on the clock (2026-10-26): a session open past the long-shift
    // line is almost always a forgotten check-out; the office sees it here
    // and fixes the hours on the job's Hours page.
    $long_clock = ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() && function_exists( 'paintops_get_long_open_checkins' ) ? paintops_get_long_open_checkins() : [] );
    if ( empty( $stale_quotes ) && empty( $missing_expenses ) && empty( $unpaid_invoices ) && empty( $unpaid_jobs ) && empty( $long_clock ) && $paid_notice === '' && $archive_notice === '' ) {
        return '';
    }
    // Card CSS through the styles API (wp.org review 2026-07); was a
    // literal <style> block in the captured template below
    // (assets/css/dashboard-alerts.css).
    paintops_enqueue_style( 'dashboard-alerts' );
    // Optimistic dismissal (Mike 2026-07-29): the server-side comm_log
    // exclusion above only takes effect on the NEXT page load, so fade
    // the row out immediately when a follow-up link in this card is
    // tapped. Email follow-up navigates away (compose screen), Text
    // stays on the page, so this mainly covers the sms: link.
    paintops_add_inline_script( "document.addEventListener('click', function (e) {" . "var a = e.target && e.target.closest ? e.target.closest('.paintops-alerts-card [data-po-comm]') : null;" . "if (!a) { return; }" . "var row = a.closest('.paintops-alert-row');" . "if (!row) { return; }" . "row.style.transition = 'opacity .6s ease';" . "setTimeout(function () { row.style.opacity = '0.35'; }, 150);" . "});" );
    // ACCORDION (Mike 2026-09-19). This card used to sit above the job
    // lists and open on every load. Active and Upcoming come first now, and
    // this folds under them, summarizing itself in the summary line so the
    // count is readable without opening it.
    //
    // It starts OPEN when anything here is genuinely overdue or a notice
    // just fired, and closed otherwise. An accordion that hides a problem
    // by default is worse than the old always-open card; one that stays
    // open forever is the thing being fixed. The test is whether a person
    // needs to act, not whether the list is non-empty.
    $po_att_counts = [];
    if ( !empty( $long_clock ) ) {
        $po_att_counts[] = count( $long_clock ) . ' still on the clock';
    }
    if ( !empty( $unpaid_jobs ) ) {
        $po_att_counts[] = count( $unpaid_jobs ) . ' unpaid';
    }
    if ( !empty( $unpaid_invoices ) ) {
        $po_att_counts[] = count( $unpaid_invoices ) . ' ' . (( count( $unpaid_invoices ) === 1 ? 'invoice' : 'invoices' ));
    }
    if ( !empty( $stale_quotes ) ) {
        $po_att_counts[] = count( $stale_quotes ) . ' quiet ' . (( count( $stale_quotes ) === 1 ? 'quote' : 'quotes' ));
    }
    if ( !empty( $missing_expenses ) ) {
        $po_att_counts[] = count( $missing_expenses ) . ' missing receipts';
    }
    $po_att_total = count( $unpaid_jobs ) + count( $unpaid_invoices ) + count( $stale_quotes ) + count( $missing_expenses ) + count( $long_clock );
    // CLOSED unless an action just fired (Mike 2026-09-20, asked twice).
    // The old test also opened it for any unpaid job or invoice, which on a
    // working business is nearly always true, so it was open every load and
    // never read as an accordion. The count pill and the "3 unpaid, 2
    // invoices" line in the summary are what carry the urgency now; opening
    // the list is the person deciding to deal with it.
    //
    // A NOTICE still forces it open, because a notice is the confirmation of
    // something the person just did on this card, and hiding that behind a
    // closed summary would read as the action having failed.
    // A painter still on the clock opens it too: hours are being written to
    // a job right now, and that wants a person today, not when they get to it.
    $po_att_open = $paid_notice !== '' || $archive_notice !== '' || !empty( $long_clock );
    ob_start();
    ?>
    <details class="paintops-alerts-acc"<?php 
    echo ( $po_att_open ? ' open' : '' );
    ?>>
    <summary class="paintops-alerts-summary">
        <span class="paintops-alerts-sum-title">Needs Your Attention</span>
        <span class="paintops-alerts-sum-count"><?php 
    echo (int) $po_att_total;
    ?></span>
        <span class="paintops-alerts-sum-meta"><?php 
    echo esc_html( implode( ', ', $po_att_counts ) );
    ?></span>
    </summary>
    <div class="paintops-alerts-card">

        <?php 
    if ( $paid_notice !== '' ) {
        ?>
            <div class="paintops-notice is-success" style="margin:0 0 10px;"><?php 
        echo esc_html( $paid_notice );
        ?></div>
        <?php 
    }
    ?>

        <?php 
    if ( $archive_notice !== '' ) {
        ?>
            <div class="paintops-notice is-success" style="margin:0 0 10px;"><?php 
        echo esc_html( $archive_notice );
        ?></div>
        <?php 
    }
    ?>

        <?php 
    if ( !empty( $long_clock ) ) {
        ?>
            <div class="paintops-alerts-section po-long-clock">
                <h4><?php 
        esc_html_e( 'Still on the Clock', 'paintops' );
        ?></h4>
                <p class="description" style="margin:0 0 6px;"><?php 
        esc_html_e( 'Checked in more than a long shift ago and never checked out. The next check-in closes it at 12 logged hours; fix the hours on the job if the real time was different.', 'paintops' );
        ?></p>
                <?php 
        foreach ( $long_clock as $lc ) {
            $lc_user = get_userdata( (int) $lc->user_id );
            $lc_name = ( $lc_user ? $lc_user->display_name : __( 'Former team member', 'paintops' ) );
            $lc_category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $lc->jobCat, 0 ) : '' );
            $lc_title = ( function_exists( 'paintops_job_display_title' ) ? paintops_job_display_title( $lc_category, (string) ($lc->jobTitle ?? '') ) : (string) ($lc->jobTitle ?? '') );
            ?>
                    <div class="paintops-alert-row" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <span>
                            <strong><?php 
            echo esc_html( $lc_name );
            ?></strong>
                            &middot; <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'viewEid' => (int) $lc->job_id,
            ] ) );
            ?>">#<?php 
            echo (int) $lc->job_id;
            ?> <?php 
            echo esc_html( $lc_title );
            ?></a>
                            &middot; <?php 
            echo esc_html( sprintf( 
                /* translators: 1: the check-in day and time, 2: hours open so far */
                __( 'since %1$s (%2$s h so far)', 'paintops' ),
                gmdate( 'D g:i a', (int) $lc->in_unix ),
                number_format( (float) $lc->open_hours, 1 )
             ) );
            ?>
                        </span>
                        <a class="paintops-btn paintops-btn-secondary" style="padding:2px 10px;font-size:12px;" href="<?php 
            echo esc_url( paintops_admin_url( [
                'jobHours' => (int) $lc->job_id,
            ] ) );
            ?>"><?php 
            esc_html_e( 'Hours on this job', 'paintops' );
            ?></a>
                    </div>
                <?php 
        }
        ?>
            </div>
        <?php 
    }
    ?>

        <?php 
    if ( !empty( $unpaid_jobs ) ) {
        $uj_currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
        $uj_can_manage = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
        ?>
            <div class="paintops-alerts-section">
                <h4>Completed Jobs With a Balance Due</h4>
                <?php 
        foreach ( $unpaid_jobs as $uj ) {
            $uj_category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $uj->jobCat, 0 ) : '' );
            $uj_name = trim( (string) $uj->custFirst . ' ' . (string) $uj->custLast );
            ?>
                    <div class="paintops-alert-row" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <span>
                            <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'viewEid' => (int) $uj->id,
            ] ) );
            ?>"><?php 
            echo esc_html( paintops_job_display_title( $uj_category, $uj->jobTitle ) );
            ?></a>
                            <?php 
            if ( $uj_name !== '' ) {
                ?> &middot; <?php 
                echo esc_html( $uj_name );
            }
            ?>
                            &middot; <strong class="paintops-alert-flag notranslate" translate="no"><?php 
            echo esc_html( $uj_currency . number_format( (float) $uj->po_balance, 2 ) );
            ?> due</strong>
                        </span>
                        <?php 
            if ( $uj_can_manage ) {
                ?>
                        <form method="post" style="margin:0;" onsubmit="return confirm('Mark this job as paid? <?php 
                echo esc_js( $uj_currency . number_format( (float) $uj->po_balance, 2 ) );
                ?> will be logged as received today.');">
                            <?php 
                paintops_nonce_field( 'paintops_mark_paid_' . (int) $uj->id, 'paintops_mark_paid_nonce' );
                ?>
                            <input type="hidden" name="job_id" value="<?php 
                echo (int) $uj->id;
                ?>">
                            <button type="submit" name="paintops_mark_job_paid" value="1" class="paintops-btn paintops-btn-secondary" style="padding:2px 10px;font-size:12px;">Mark as Paid</button>
                        </form>
                        <?php 
            }
            ?>
                        <?php 
            // COLLECT and ACTIONS, inherited from the Wrapping Up
            // section deleted on 2026-09-19 (see the note in
            // job-rows.php). These were the only two things that
            // list had which this one did not, so they moved here
            // rather than being lost with it.
            //
            // Collect's target branches on the tier on purpose: on
            // free, the Pro Financials payments anchor is an
            // upgrade teaser, which reads as a paywall on a money
            // button (2026-08-31), so free goes to the job view
            // where the free Mark as Paid lives.
            $uj_collect = paintops_admin_url( [
                'viewEid' => (int) $uj->id,
            ] );
            ?>
                        <a href="<?php 
            echo esc_url( $uj_collect );
            ?>">Collect</a>
                        <?php 
            // The row Actions menu is the ONLY way to reach Reopen
            // as Job from this screen.
            if ( $uj_can_manage && function_exists( 'paintops_render_jobs_row_actions' ) ) {
                $uj_acts = paintops_render_jobs_row_actions( $uj, 'completed' );
                echo wp_kses( $uj_acts['toggle'], paintops_kses_allowed_html(), paintops_kses_protocols() );
                echo wp_kses( $uj_acts['panel'], paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            ?>
                    </div>
                <?php 
        }
        ?>
            </div>
        <?php 
    }
    ?>

        <?php 
    if ( !empty( $unpaid_invoices ) ) {
        $currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
        // The heading totals EVERY live receivable; only the rows are
        // capped, and the cap is announced. Totalling the capped list
        // reported a fraction of the book as if it were the book.
        $owed_total = 0;
        foreach ( $unpaid_invoices as $ui ) {
            $owed_total += (int) ($ui->outstanding_cents ?? $ui->amount_cents);
        }
        $po_inv_shown = array_slice( $unpaid_invoices, 0, 15 );
        $po_inv_hidden = count( $unpaid_invoices ) - count( $po_inv_shown );
        ?>
            <div class="paintops-alerts-section">
                <h4>Unpaid Invoices: <?php 
        echo esc_html( ( function_exists( 'paintops_money_tidy' ) ? paintops_money_tidy( $owed_total / 100, $currency ) : $currency . number_format( $owed_total / 100, 2 ) ) );
        ?> outstanding</h4>
                <?php 
        foreach ( $po_inv_shown as $ui ) {
            $days = max( 0, (int) floor( (current_time( 'timestamp' ) - strtotime( (string) $ui->owed_since )) / DAY_IN_SECONDS ) );
            $who = trim( (string) $ui->custFirst . ' ' . (string) $ui->custLast );
            ?>
                    <div class="paintops-alert-row">
                        <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'jobInvoice' => (int) $ui->id,
            ] ) );
            ?>"><?php 
            echo esc_html( $ui->invoice_number );
            ?></a>
                        &middot; <?php 
            echo esc_html( ( $who !== '' ? $who : 'Customer' ) );
            ?>
                        &middot; <strong translate="no" class="notranslate"><?php 
            echo esc_html( $currency . number_format( (int) ($ui->outstanding_cents ?? $ui->amount_cents) / 100, 2 ) );
            ?></strong>
                        <span class="<?php 
            echo esc_attr( ( $days >= 14 ? 'paintops-alert-flag' : '' ) );
            ?>">&middot; sent <?php 
            echo (int) $days;
            ?> day<?php 
            echo esc_attr( ( $days === 1 ? '' : 's' ) );
            ?> ago</span>
                        <?php 
            // Free has no Financials page (the whole box is
            // stripped), so this link used to land the one
            // actionable control on a receivable squarely on a
            // paywall. Same treatment job-rows.php already
            // gives its money links (2026-09-16 audit).
            $po_can_record = false;
            ?>
                        <?php 
            if ( $po_can_record ) {
                ?>
                        &middot; <a href="<?php 
                echo esc_url( paintops_admin_url( [
                    'jobFinancials' => (int) $ui->job_id,
                ] ) . '#paintops-payments' );
                ?>">Record Payment</a>
                        <?php 
            }
            ?>
                    </div>
                <?php 
        }
        ?>
                <?php 
        if ( $po_inv_hidden > 0 ) {
            ?>
                    <div class="paintops-alert-row"><?php 
            echo esc_html( 'and ' . (int) $po_inv_hidden . ' more' );
            ?></div>
                <?php 
        }
        ?>
            </div>
        <?php 
    }
    ?>

        <?php 
    if ( !empty( $stale_quotes ) ) {
        ?>
            <div class="paintops-alerts-section">
                <h4>Quotes With No Follow-Up</h4>
                <?php 
        foreach ( $stale_quotes as $job ) {
            $category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $job->jobCat, 0 ) : '' );
            $custName = trim( $job->custFirst . ' ' . $job->custLast );
            // updated_on is on the database clock; compare it in site time (1.2.079).
            $upd_ts = ( function_exists( 'paintops_db_stamp_to_site_ts' ) ? paintops_db_stamp_to_site_ts( (string) $job->updated_on ) : (int) strtotime( (string) $job->updated_on ) );
            $days = max( 0, (int) floor( (current_time( 'timestamp' ) - $upd_ts) / DAY_IN_SECONDS ) );
            // Follow-Up actions, same editable template and sms:
            // deep-link pattern used on the quote view page
            // (estimates.php). Only shown once there's an actual
            // quote to follow up on. Text Follow-Up additionally
            // requires the quote be at least a day old and not yet
            // accepted (matches the gating on the quote view page),
            // in practice a stale quote here is already 7+ days old,
            // but the not-accepted check still matters since this
            // list doesn't otherwise exclude accepted-but-incomplete
            // quotes.
            $alert_estimate = ( function_exists( 'paintops_get_latest_estimate_for_job' ) ? paintops_get_latest_estimate_for_job( (int) $job->id ) : null );
            $alert_followup_nonce = wp_create_nonce( 'paintops_send_followup_' . (int) $job->id );
            $alert_followup_eligible = $alert_estimate && empty( $alert_estimate->accepted ) && !empty( $alert_estimate->createdOn ) && strtotime( $alert_estimate->createdOn ) <= strtotime( '-1 day', current_time( 'timestamp' ) );
            ?>
                    <div class="paintops-alert-row">
                        <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'viewEid' => (int) $job->id,
            ] ) );
            ?>">
                            <?php 
            echo esc_html( paintops_job_display_title( $category, $job->jobTitle ) );
            ?>
                        </a>
                        <?php 
            if ( $custName !== '' ) {
                ?> &middot; <?php 
                echo esc_html( $custName );
            }
            ?>
                        <span class="paintops-alert-flag">(<?php 
            echo esc_html( (string) $days );
            ?> days, no update)</span>
                        <?php 
            if ( $alert_estimate && !empty( $job->custEmail ) && $alert_followup_eligible ) {
                ?>
                            &middot; <a href="<?php 
                echo paintops_href( [
                    'followupCompose' => (int) $job->id,
                ] );
                ?>">Send Follow-Up Email</a>
                            <?php 
                if ( !empty( $job->custPhone ) && function_exists( 'paintops_followup_template' ) && function_exists( 'paintops_render_followup_placeholders' ) ) {
                    $alert_template = paintops_followup_template();
                    $alert_sms_text = paintops_render_followup_placeholders( $alert_template['sms_body'], $job, $alert_estimate );
                    $alert_sms_phone = preg_replace( '/[^0-9+]/', '', $job->custPhone );
                    $alert_sms_href = 'sms:' . $alert_sms_phone . '?&body=' . rawurlencode( $alert_sms_text );
                    ?>
                                | <a href="<?php 
                    echo esc_attr( $alert_sms_href );
                    ?>" data-po-comm="text" data-po-job="<?php 
                    echo (int) $job->id;
                    ?>" data-po-recipient="<?php 
                    echo esc_attr( $alert_sms_phone );
                    ?>" data-po-src="Needs Your Attention">Text Follow-Up</a>
                            <?php 
                }
                ?>
                        <?php 
            } elseif ( $alert_estimate ) {
                ?>
                            &middot; <span class="paintops-alert-flag">no email on file</span> &middot; <a href="<?php 
                echo esc_url( paintops_admin_url( [
                    'editEid' => (int) $job->id,
                ] ) );
                ?>">Add contact info</a>
                        <?php 
            }
            ?>
                        <?php 
            if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() ) {
                ?>
                            &middot; <form method="post" style="display:inline;margin:0;" onsubmit="return confirm('Archive this <?php 
                echo esc_js( paintops_doc_type_label( $job, null, 'lower' ) );
                ?> as Not Won? It leaves this list and moves to the job board\'s Not Won column (reversible there).');">
                                <?php 
                paintops_nonce_field( 'paintops_archive_quote_' . (int) $job->id, 'paintops_archive_quote_nonce' );
                ?>
                                <input type="hidden" name="job_id" value="<?php 
                echo (int) $job->id;
                ?>">
                                <button type="submit" name="paintops_archive_quote" value="1" style="background:none;border:none;padding:0;margin:0;font:inherit;cursor:pointer;text-decoration:underline;color:var(--po-text-muted,#667581);" title="For a quote you know is dead: hides it here and marks it Not Won on the board.">Archive</button>
                            </form>
                        <?php 
            }
            ?>
                    </div>
                <?php 
        }
        ?>
            </div>
        <?php 
    }
    ?>

        <?php 
    if ( !empty( $missing_expenses ) ) {
        ?>
            <div class="paintops-alerts-section">
                <h4>Completed Jobs Missing Expenses</h4>
                <?php 
        foreach ( $missing_expenses as $job ) {
            $category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $job->jobCat, 0 ) : '' );
            $custName = trim( $job->custFirst . ' ' . $job->custLast );
            ?>
                    <div class="paintops-alert-row">
                        <?php 
            echo esc_html( paintops_job_display_title( $category, $job->jobTitle ) );
            ?>
                        <?php 
            if ( $custName !== '' ) {
                ?> &middot; <?php 
                echo esc_html( $custName );
            }
            ?>
                        <span class="paintops-alert-flag">(no materials logged)</span>
                        <?php 
            // Routes to the Add Expense page (free feature),
            // not the Pro Financials page, so free users can
            // log expenses on old jobs while evaluating and
            // have the data waiting when they upgrade
            // (Mike 2026-07-22).
            ?>
                        &middot; <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'jobAddReceipt' => (int) $job->id,
            ] ) );
            ?>">Add Expenses</a>
                        <?php 
            // Same inheritance as the balance-due rows above: the
            // deleted Wrapping Up section carried an Actions menu
            // on its "No receipts" rows, and it is the only route
            // to Reopen as Job from here.
            if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() && function_exists( 'paintops_render_jobs_row_actions' ) ) {
                $me_acts = paintops_render_jobs_row_actions( $job, 'completed' );
                echo wp_kses( $me_acts['toggle'], paintops_kses_allowed_html(), paintops_kses_protocols() );
                echo wp_kses( $me_acts['panel'], paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            ?>
                    </div>
                <?php 
        }
        ?>
            </div>
        <?php 
    }
    ?>
    </div>
    </details>
    <?php 
    return ob_get_clean();
}

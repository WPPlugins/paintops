<?php

/**
 * File a Receipt: the one front door for every receipt.
 *
 * Routed at ?newReceipt=1 (see paintops_fetch_csjobs() dispatch in
 * manage-jobs.php).
 *
 * WHY THIS EXISTS IN THIS SHAPE (Mike, 2026-09-14). A receipt can end up in
 * three different tables, and before this page could route to all of them a
 * painter had to already know which. His framing: you are buying gas in 110
 * degree weather in South Florida or 20 degree weather outside Chicago, and a
 * medium job carries two receipts while a bad one carried ten. If logging a
 * receipt is not "tap, photograph, done", it stops happening and turns into an
 * accounting problem weeks later.
 *
 *   Vehicle / Gas ....... cs_vehicle_log       Pro, and only on the actual
 *                                              expense method (see below)
 *   Job Cost ............ cs_job_expenses      Free and Pro
 *   Business Overhead ... cs_business_expenses Pro, office only
 *
 * ALL THREE FORMS ARE ON THIS PAGE NOW (Mike 2026-09-20). It used to be a
 * chooser of three cards that sent you to three different screens, which made
 * it a signpost rather than a front door. The three forms are accordions, one
 * open at a time, and the page lands with all of them shut so the first thing
 * you answer is still "which kind of receipt is this".
 *
 * NONE OF THE THREE FORMS IS A COPY.
 *   Business: the form and its handler live here, moved off the Expenses
 *             page on 2026-09-20.
 *   Vehicle:  includes/vehicle-entry-form.php, shared with the Vehicle Log.
 *   Job:      paintops_render_worker_add_receipt_box(), the same renderer
 *             ?jobAddReceipt= has always used.
 * A second copy of a money-writing form is a second thing to keep in step.
 *
 * DIRECT ENTRY SKIPS THE QUESTION. ?jobAddReceipt=<job> is untouched and still
 * its own screen, reached from a job. ?newReceipt=1&type=<vehicle|business|job>
 * opens that accordion, and ?job=<id> with it picks the job.
 *
 * EVERY OPTION IS COMPUTED FROM THE SAME CAPABILITY THE DESTINATION ITSELF
 * ENFORCES, never from a role name guessed here, so this page can never offer
 * a door that the next screen slams. The destinations do their own checking
 * regardless; this only decides what to draw.
 *
 * TWO DELIBERATE BEHAVIORS:
 *
 *   1. ONE OPTION MEANS NO CHOOSER. A painter whose only destination is a job
 *      receipt should not have to answer a question with one possible answer.
 *      They go straight to the capture screen. That is the 110-degree case.
 *
 *   2. THE JOB LIST IS SCOPED TO THE VIEWER. This page used to be staff only
 *      and listed all 60 recent jobs. Now that painters reach it, the list is
 *      filtered through paintops_user_can_add_job_receipt(), so a worker sees
 *      only their own jobs. Removing the staff-only gate without this would
 *      have turned a convenience page into a customer-list leak.
 *
 * @package PaintClarity
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
global $wpdb;
if ( !is_user_logged_in() ) {
    echo '<div class="cs-financial-box"><p>' . esc_html__( 'Please log in to file a receipt.', 'paintops' ) . '</p></div>';
    return;
}
$fr_is_manager = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
// Same helper the template_redirect shortcut uses, so the page and the skip
// can never disagree about what is available.
$fr_dest = ( function_exists( 'paintops_receipt_destinations' ) ? paintops_receipt_destinations() : [] );
$fr_can_vehicle = isset( $fr_dest['vehicle'] );
$fr_can_business = isset( $fr_dest['business'] );
$fr_jobs = $fr_dest['jobs'] ?? [];
$fr_can_job = !empty( $fr_jobs );
$fr_count = count( $fr_dest );
// Under the standard mileage rate fuel is already inside the cents-per-mile
// figure, so there is no receipt to file and offering "Vehicle / Gas" would
// invite a double-claim. The card stays, relabeled: the driver standing at
// the pump still has a trip worth logging.
$fr_veh_method = ( function_exists( 'paintops_vehicle_deduction_method' ) ? paintops_vehicle_deduction_method() : '' );
$fr_vehicle_is_expense = $fr_veh_method === 'expense';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which accordion to open
$fr_type = ( isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '' );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which job the job form is for
$fr_job = ( isset( $_GET['job'] ) ? (int) $_GET['job'] : 0 );
/* ---------------------------------------------------------------------
 * Nothing available
 * ------------------------------------------------------------------ */
if ( $fr_count === 0 ) {
    echo '<div class="cs-financial-box">';
    echo '<h3 style="margin-top:0;font-size:15px;">' . esc_html__( 'Nothing to file a receipt against yet', 'paintops' ) . '</h3>';
    if ( !$fr_is_manager ) {
        echo '<p style="color:var(--po-text-muted,#6b7480);">' . esc_html__( 'Receipts attach to a job you are assigned to. Once the office puts you on a job it will show up here.', 'paintops' ) . '</p>';
    } else {
        echo '<p style="color:var(--po-text-muted,#6b7480);">' . esc_html__( 'Create a job first and you can file receipts against it.', 'paintops' ) . '</p>';
    }
    echo '</div>';
    return;
}
// NOTE: the single-destination shortcut does NOT live here. It runs on
// template_redirect (paintops_maybe_skip_receipt_chooser() in paintops.php),
// because by the time this file renders the theme has already sent headers
// and a redirect from here would silently fail, exit() truncating the page.
/* ---------------------------------------------------------------------
 * POSTS, ALL BEFORE ANY OUTPUT
 *
 * Each form posts back to this same URL, so all three handlers run here and
 * the accordion that posted is the one that reopens with its notice on it.
 * ------------------------------------------------------------------ */
$fr_notice = '';
$fr_posted = '';
// end paintops_fs()->is__premium_only()
// ---- job cost ----
if ( $fr_can_job && isset( $_POST['paintops_save_worker_receipt'] ) ) {
    require_once __DIR__ . '/job-financials-addon.php';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the saver verifies its own per-job nonce
    $fr_post_job = (int) ($_POST['fr_job_id'] ?? $fr_job);
    if ( $fr_post_job > 0 && function_exists( 'paintops_save_worker_expense_receipt' ) ) {
        foreach ( (array) paintops_save_worker_expense_receipt( $fr_post_job ) as $fr_n ) {
            $fr_notice .= (string) $fr_n;
        }
        $fr_posted = 'job';
        $fr_job = $fr_post_job;
    }
}
// ---- business overhead ----
// The handler and the form both live on this page (moved off the Expenses
// page 2026-09-20). No redirect after save: by the time this file renders the
// theme has already sent headers, which is the same reason the
// single-destination shortcut lives on template_redirect in paintops.php.
// Double submits are caught by paintops_once_check(), as they were before.
if ( $fr_can_business && isset( $_POST['paintops_add_business_expense'] ) && $fr_is_manager && wp_verify_nonce( $_POST['paintops_bizexp_nonce'] ?? '', 'paintops_bizexp_add' ) && (!function_exists( 'paintops_once_check' ) || paintops_once_check()) ) {
    $bx_date = sanitize_text_field( wp_unslash( $_POST['bx_date'] ?? '' ) );
    if ( !preg_match( '/^\\d{4}-\\d{2}-\\d{2}$/', $bx_date ) || !strtotime( $bx_date ) ) {
        $bx_date = gmdate( 'Y-m-d', current_time( 'timestamp' ) );
    }
    $bx_cat = sanitize_text_field( wp_unslash( $_POST['bx_category'] ?? 'Other' ) );
    $bx_vendor = sanitize_text_field( wp_unslash( $_POST['bx_vendor'] ?? '' ) );
    if ( $bx_vendor === '__new__' ) {
        $bx_vendor = sanitize_text_field( wp_unslash( $_POST['bx_vendor_other'] ?? '' ) );
        // Same rule as the job receipt form: an exact identity match is stored
        // under the spelling already on the books. See
        // paintops_vendor_resolve_typed().
        if ( function_exists( 'paintops_vendor_resolve_typed' ) ) {
            $bx_vendor = paintops_vendor_resolve_typed( $bx_vendor );
        }
    }
    $bx_cents = (int) round( (float) ($_POST['bx_amount'] ?? 0) * 100 );
    $bx_notes = sanitize_textarea_field( wp_unslash( $_POST['bx_notes'] ?? '' ) );
    $bx_asset = ( !empty( $_POST['bx_is_asset'] ) ? 1 : 0 );
    $fr_receipt_err = '';
    // DUPLICATE GUARD. Bounces once with nothing written; the form keeps
    // what was typed and grows a confirm box. Overhead keeps CENTS, and
    // paintops_find_duplicate_expenses() always takes DOLLARS, so this
    // hands it the dollars it already had rather than the cents it just
    // computed.
    $bx_dupes = [];
    if ( $bx_cents > 0 && !paintops_dupe_confirmed() && function_exists( 'paintops_find_duplicate_expenses' ) ) {
        $bx_dupes = paintops_find_duplicate_expenses(
            'business',
            0,
            $bx_date,
            $bx_cents / 100,
            $bx_vendor
        );
    }
    if ( !empty( $bx_dupes ) ) {
        paintops_dupe_bounced_scope( 'business' );
        $fr_notice = paintops_dupe_warning_html( $bx_dupes, true );
    } elseif ( $bx_cents > 0 ) {
        // PRIVATE STORAGE, NOT THE MEDIA LIBRARY (2026-09-24). An
        // overhead receipt is a bank or card record as often as it is a
        // paint-store slip, and the media library puts every file at a
        // public URL. See includes/receipt-storage.php.
        $att_id = null;
        $bx_file = null;
        if ( !empty( $_FILES['bx_receipt']['name'] ) && function_exists( 'paintops_receipt_store' ) ) {
            $stored = paintops_receipt_store( paintops_sanitize_upload( $_FILES['bx_receipt'] ) );
            if ( is_wp_error( $stored ) ) {
                $fr_receipt_err = $stored->get_error_message();
            } elseif ( is_array( $stored ) ) {
                $bx_file = $stored['file'];
            }
        }
        $bx_ok = $wpdb->insert( paintops_table( 'business_expenses' ), [
            'expense_date'          => $bx_date,
            'category'              => ( $bx_cat !== '' ? $bx_cat : 'Other' ),
            'vendor'                => $bx_vendor,
            'amount_cents'          => $bx_cents,
            'is_asset'              => $bx_asset,
            'notes'                 => $bx_notes,
            'receipt_attachment_id' => $att_id,
            'receipt_file'          => $bx_file,
            'created_by'            => get_current_user_id(),
            'created_on'            => current_time( 'mysql' ),
        ], [
            '%s',
            '%s',
            '%s',
            '%d',
            '%d',
            '%s',
            '%d',
            '%s',
            '%d',
            '%s'
        ] );
        // A failed insert used to print success anyway (2026-09-29 audit):
        // the table was missing on fresh installs and every entry vanished
        // behind a green notice. Say so, with the database's own reason.
        if ( !$bx_ok ) {
            $fr_notice = '<div class="paintops-notice is-error">That expense could not be saved: ' . esc_html( ( $wpdb->last_error ?: 'unknown database error' ) ) . '. If this keeps happening, deactivate and reactivate PaintClarity to rebuild its tables.</div>';
        } else {
            $fr_notice = '<div class="paintops-notice is-success">Business expense saved.' . (( !empty( $fr_receipt_err ) ? ' <span style="color:#b00;">Receipt not attached: ' . esc_html( $fr_receipt_err ) . '</span>' : '' )) . '</div>';
        }
    } else {
        $fr_notice = '<div class="paintops-notice is-error">' . esc_html__( 'Enter an amount greater than 0.', 'paintops' ) . '</div>';
    }
    $fr_posted = 'business';
}
// Redirect after a save that worked (2026-10-26): back to this page by GET
// with the notice and the same door open, so Back and refresh never offer
// to send the receipt again. A failed save stays inline with its values.
if ( $fr_posted !== '' && strpos( $fr_notice, 'is-success' ) !== false && function_exists( 'paintops_save_and_go' ) ) {
    paintops_save_and_go( [
        'newReceipt' => 1,
        'type'       => $fr_posted,
    ], wp_kses( $fr_notice, paintops_kses_allowed_html(), paintops_kses_protocols() ) );
}
/* ---------------------------------------------------------------------
 * WHICH ONE IS OPEN
 *
 * All shut on landing, on purpose: the question this page asks is "which kind
 * of receipt is this", and opening one for you answers it on your behalf.
 * A form that just posted wins over a ?type=, so the notice is never behind a
 * closed summary.
 * ------------------------------------------------------------------ */
$fr_open = '';
if ( in_array( $fr_type, ['vehicle', 'business', 'job'], true ) ) {
    $fr_open = $fr_type;
}
if ( $fr_job > 0 ) {
    $fr_open = 'job';
}
if ( $fr_posted !== '' ) {
    $fr_open = $fr_posted;
}
// Never open a door this viewer does not have.
if ( $fr_open === 'vehicle' && !$fr_can_vehicle || $fr_open === 'business' && !$fr_can_business || $fr_open === 'job' && !$fr_can_job ) {
    $fr_open = '';
}
$fr_blurb = 'margin:0 0 12px;color:var(--po-text-muted,#6b7480);font-size:12.5px;';
?>
<div class="cs-financial-box">
    <p class="banner-info" style="background:#eef4fb;border:1px solid #d6e4f3;border-radius:10px;padding:12px 14px;color:#2b4a68;font-size:13.5px;margin:0 0 16px;">
        <?php 
esc_html_e( 'Where does this receipt go? Open the one it belongs to.', 'paintops' );
?>
    </p>

    <?php 
if ( $fr_notice !== '' ) {
    ?>
        <?php 
    echo wp_kses( $fr_notice, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
    <?php 
}
?>

    <?php 
// The three doors. <details name="poreceipt"> makes modern browsers
// enforce one-open-at-a-time on their own; receipt-accordion.js does
// the same for the ones that ignore the name attribute, the same
// pairing the Business page uses.
?>

    <?php 
/* ---- VEHICLE ------------------------------------------------ */
?>
    <?php 
if ( $fr_can_vehicle ) {
    ?>
    <?php 
    // paintops_fs()->is__premium_only()
    ?>
    <?php 
}
?>

    <?php 
/* ---- BUSINESS OVERHEAD ------------------------------------- */
?>
    <?php 
if ( $fr_can_business ) {
    ?>
    <?php 
    // paintops_fs()->is__premium_only()
    ?>
    <?php 
}
?>

    <?php 
/* ---- JOB COST ----------------------------------------------- */
?>
    <?php 
if ( $fr_can_job ) {
    // Free and Pro both: logging a receipt against a job is a free feature.
    require_once __DIR__ . '/job-financials-addon.php';
    // A job is picked when ?job= names one THIS viewer may file against.
    // The permission re-test matters: the id arrives in a URL, and the
    // list above it is already scoped, so an unchecked id would be the
    // one way round that scoping.
    $fr_job_ok = $fr_job > 0 && function_exists( 'paintops_user_can_add_job_receipt' ) && paintops_user_can_add_job_receipt( $fr_job );
    $fr_job_row = ( $fr_job_ok ? $wpdb->get_row( $wpdb->prepare( "SELECT id, jobTitle, custFirst, custLast FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $fr_job ) ) : null );
    if ( !$fr_job_row ) {
        $fr_job_ok = false;
    }
    ?>
    <details class="po-receipt-acc" name="poreceipt"<?php 
    echo ( $fr_open === 'job' ? ' open' : '' );
    ?>>
        <summary class="po-receipt-sum">
            <span class="po-receipt-icon"><span class="dashicons dashicons-hammer" aria-hidden="true"></span></span>
            <span class="po-receipt-head">
                <strong><?php 
    esc_html_e( 'Job Cost', 'paintops' );
    ?></strong>
                <span class="po-receipt-note"><?php 
    esc_html_e( 'Paint, sundries, a rental, a sub. Charged to one job, so it lands in that job\'s costs and profit.', 'paintops' );
    ?></span>
            </span>
        </summary>
        <div class="po-receipt-body">
            <?php 
    if ( $fr_job_ok ) {
        ?>
                <?php 
        $fr_who = trim( (string) $fr_job_row->custFirst . ' ' . (string) $fr_job_row->custLast );
        $fr_title = trim( (string) $fr_job_row->jobTitle );
        ?>
                <p style="margin:0 0 10px;display:flex;gap:10px;flex-wrap:wrap;align-items:baseline;">
                    <strong><?php 
        echo esc_html( sprintf( 
            /* translators: %d: job number */
            __( 'Job #%d', 'paintops' ),
            (int) $fr_job_row->id
         ) );
        echo ( $fr_title !== '' ? ' &middot; ' . esc_html( $fr_title ) : '' );
        ?></strong>
                    <?php 
        if ( $fr_who !== '' ) {
            ?><span class="description"><?php 
            echo esc_html( $fr_who );
            ?></span><?php 
        }
        ?>
                    <a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
            'type'       => 'job',
        ] ) );
        ?>" style="margin-left:auto;"><?php 
        esc_html_e( 'Pick a different job', 'paintops' );
        ?></a>
                </p>
                <?php 
        // The same renderer ?jobAddReceipt= uses. Its form posts back
        // here, and the handler at the top of this file saves it; the
        // hidden fr_job_id below is what tells that handler which job,
        // since this URL carries it in a GET the POST would not keep.
        ob_start();
        paintops_render_worker_add_receipt_box( (int) $fr_job_row->id );
        $fr_box = (string) ob_get_clean();
        $fr_box = str_replace( '<form method="post" enctype="multipart/form-data" id="workerAddReceiptForm">', '<form method="post" enctype="multipart/form-data" id="workerAddReceiptForm"><input type="hidden" name="fr_job_id" value="' . (int) $fr_job_row->id . '">', $fr_box );
        echo wp_kses( $fr_box, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
            <?php 
    } else {
        ?>
                <p class="description" style="margin:0 0 10px;"><?php 
        esc_html_e( 'Which job is this receipt for?', 'paintops' );
        ?></p>
                <?php 
        if ( count( $fr_jobs ) > 6 ) {
            ?>
                <p style="margin:0 0 10px;">
                    <input type="text" id="frJobSearch" placeholder="<?php 
            esc_attr_e( 'Search by customer or title...', 'paintops' );
            ?>" aria-label="<?php 
            esc_attr_e( 'Search jobs by customer or title', 'paintops' );
            ?>" style="width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid var(--po-line,#e3e6ea);border-radius:8px;">
                </p>
                <?php 
        }
        ?>
                <div id="frJobList" style="border:1px solid var(--po-line,#e3e6ea);border-radius:10px;overflow:hidden;max-height:360px;overflow-y:auto;">
                    <?php 
        foreach ( $fr_jobs as $j ) {
            $name = trim( (string) ($j->custFirst ?? '') . ' ' . (string) ($j->custLast ?? '') );
            if ( $name === '' ) {
                $name = __( 'Customer', 'paintops' );
            }
            $title = trim( (string) ($j->jobTitle ?? '') );
            ?>
                        <a class="fr-job-row" href="<?php 
            echo esc_url( paintops_admin_url( [
                'newReceipt' => 1,
                'type'       => 'job',
                'job'        => (int) $j->id,
            ] ) );
            ?>" style="display:flex;align-items:center;gap:10px;padding:13px;border-bottom:1px solid var(--po-line,#eef0f2);text-decoration:none;color:inherit;">
                            <span style="min-width:0;">
                                <span style="font-weight:600;display:block;" translate="no" class="notranslate"><?php 
            echo esc_html( $name );
            ?></span>
                                <span style="color:var(--po-text-muted,#8a929c);font-size:12px;"><?php 
            esc_html_e( 'Job', 'paintops' );
            ?> <span translate="no" class="notranslate">#<?php 
            echo (int) $j->id;
            echo ( $title !== '' ? ' &middot; ' . esc_html( $title ) : '' );
            ?></span></span>
                            </span>
                            <span style="margin-left:auto;color:var(--po-accent,#4682B4);font-weight:700;font-size:12px;white-space:nowrap;"><?php 
            esc_html_e( 'Open', 'paintops' );
            ?> &rarr;</span>
                        </a>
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
}
?>

</div>

<?php 
paintops_enqueue_script( 'receipt-accordion' );
if ( $fr_can_job && !$fr_job ) {
    paintops_enqueue_script( 'receipt-job-filter' );
}
// paintops_fs()->is__premium_only()
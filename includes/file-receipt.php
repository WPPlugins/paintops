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

if (!defined('ABSPATH')) { exit; }

global $wpdb;

if (!is_user_logged_in()) {
    echo '<div class="cs-financial-box"><p>Please log in to file a receipt.</p></div>';
    return;
}

$fr_is_manager = function_exists('paintops_user_can_manage') && paintops_user_can_manage();

// Same helper the template_redirect shortcut uses, so the page and the skip
// can never disagree about what is available.
$fr_dest  = function_exists('paintops_receipt_destinations') ? paintops_receipt_destinations() : [];
$fr_can_vehicle  = isset($fr_dest['vehicle']);
$fr_can_business = isset($fr_dest['business']);
$fr_jobs         = $fr_dest['jobs'] ?? [];
$fr_can_job      = !empty($fr_jobs);
$fr_count        = count($fr_dest);

// Under the standard mileage rate fuel is already inside the cents-per-mile
// figure, so there is no receipt to file and offering "Vehicle / Gas" would
// invite a double-claim. The card stays, relabeled: the driver standing at
// the pump still has a trip worth logging.
$fr_veh_method = function_exists('paintops_vehicle_deduction_method') ? paintops_vehicle_deduction_method() : '';
$fr_vehicle_is_expense = ($fr_veh_method === 'expense');

/* ---------------------------------------------------------------------
 * Nothing available
 * ------------------------------------------------------------------ */

if ($fr_count === 0) {
    echo '<div class="cs-financial-box">';
    echo '<h3 style="margin-top:0;font-size:15px;">Nothing to file a receipt against yet</h3>';
    if (!$fr_is_manager) {
        echo '<p style="color:var(--po-text-muted,#6b7480);">Receipts attach to a job you are assigned to. Once the office puts you on a job it will show up here.</p>';
    } else {
        echo '<p style="color:var(--po-text-muted,#6b7480);">Create a job first and you can file receipts against it.</p>';
    }
    echo '</div>';
    return;
}

// NOTE: the single-destination shortcut does NOT live here. It runs on
// template_redirect (paintops_maybe_skip_receipt_chooser() in paintops.php),
// because by the time this file renders the theme has already sent headers
// and a redirect from here would silently fail, exit() truncating the page.

/* ---------------------------------------------------------------------
 * The chooser
 * ------------------------------------------------------------------ */

$fr_card  = 'padding:16px;';
$fr_icon  = 'width:38px;height:38px;border-radius:10px;background:#eaf1f8;color:var(--po-accent,#20374f);display:grid;place-items:center;margin-bottom:10px;';
$fr_blurb = 'margin:0 0 12px;color:var(--po-text-muted,#6b7480);font-size:12.5px;';
?>
<div class="cs-financial-box">
    <p class="banner-info" style="background:#eef4fb;border:1px solid #d6e4f3;border-radius:10px;padding:12px 14px;color:#2b4a68;font-size:13.5px;margin-top:0;">
        Where does this receipt go? Pick one and the camera opens on the next screen.
    </p>

    <div class="po-receipt-choice" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;margin-top:16px;align-items:start;">

        <?php if ($fr_can_vehicle) : ?>
        <div class="cs-fin-section" style="<?php echo esc_attr($fr_card); ?>">
            <?php // The platform's own van, not a dashicon car: this is the same
                  // mark the Vehicle item uses in every nav, so the card and the
                  // menu item a painter taps next are visibly the same thing. ?>
            <div style="<?php echo esc_attr($fr_icon); ?>"><?php echo wp_kses(paintops_van_icon(20), paintops_kses_allowed_html(), paintops_kses_protocols()); ?></div>
            <?php if ($fr_vehicle_is_expense) : ?>
                <h3 style="margin:0 0 4px;font-size:15px;">Vehicle / Gas</h3>
                <p style="<?php echo esc_attr($fr_blurb); ?>">Fuel, maintenance, repairs, insurance, tolls. Goes on the vehicle tax deduction, not on any one job.</p>
                <a href="<?php echo esc_url(paintops_admin_url(['vehicle' => 1])); ?>" class="paintops-btn paintops-btn-primary">Log a vehicle expense</a>
            <?php else : ?>
                <h3 style="margin:0 0 4px;font-size:15px;">Vehicle / Mileage</h3>
                <p style="<?php echo esc_attr($fr_blurb); ?>">This business claims the standard mileage rate, so a gas receipt is not filed anywhere: fuel is already inside the per-mile figure. Log the drive instead and keep the receipt with your records.</p>
                <a href="<?php echo esc_url(paintops_admin_url(['vehicle' => 1])); ?>" class="paintops-btn paintops-btn-primary">Log a trip</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($fr_can_business) : ?>
        <div class="cs-fin-section" style="<?php echo esc_attr($fr_card); ?>">
            <div style="<?php echo esc_attr($fr_icon); ?>"><span class="dashicons dashicons-building" aria-hidden="true"></span></div>
            <h3 style="margin:0 0 4px;font-size:15px;">Business Related</h3>
            <p style="<?php echo esc_attr($fr_blurb); ?>">Overhead that is not one job and not the truck: marketing, software, office supplies, tools, meals. Feeds your Business totals at tax time.</p>
            <a href="<?php echo esc_url(paintops_admin_url(['expenses' => 1])); ?>" class="paintops-btn paintops-btn-primary">Log an overhead expense</a>
        </div>
        <?php endif; ?>

        <?php if ($fr_can_job) : ?>
        <div class="cs-fin-section" style="<?php echo esc_attr($fr_card); ?><?php echo $fr_count === 1 ? 'grid-column:1 / -1;' : ''; ?>">
            <div style="<?php echo esc_attr($fr_icon); ?>"><span class="dashicons dashicons-hammer" aria-hidden="true"></span></div>
            <h3 style="margin:0 0 4px;font-size:15px;">Job Cost</h3>
            <p style="<?php echo esc_attr($fr_blurb); ?>">Paint, sundries, a rental, a sub. Charged to one job, so it lands in that job's costs and profit. Pick the job:</p>
            <?php if (count($fr_jobs) > 6) : ?>
                <p style="margin:0 0 8px;">
                    <input type="text" id="frJobSearch" placeholder="Search by customer or title..." aria-label="Search jobs by customer or title" style="width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid var(--po-line,#e3e6ea);border-radius:8px;">
                </p>
            <?php endif; ?>
            <div id="frJobList" style="border:1px solid var(--po-line,#e3e6ea);border-radius:10px;overflow:hidden;max-height:360px;overflow-y:auto;">
                <?php foreach ($fr_jobs as $j) :
                    $name = trim((string) ($j->custFirst ?? '') . ' ' . (string) ($j->custLast ?? ''));
                    if ($name === '') { $name = 'Customer'; }
                    $title = trim((string) ($j->jobTitle ?? ''));
                ?>
                    <a class="fr-job-row" href="<?php echo esc_url(paintops_admin_url(['jobAddReceipt' => (int) $j->id])); ?>" style="display:flex;align-items:center;gap:10px;padding:13px;border-bottom:1px solid var(--po-line,#eef0f2);text-decoration:none;color:inherit;">
                        <span style="min-width:0;">
                            <span style="font-weight:600;display:block;"><?php echo esc_html($name); ?></span>
                            <span style="color:var(--po-text-muted,#8a929c);font-size:12px;">Job #<?php echo (int) $j->id; ?><?php echo $title !== '' ? ' &middot; ' . esc_html($title) : ''; ?></span>
                        </span>
                        <span style="margin-left:auto;color:var(--po-accent,#4682B4);font-weight:700;font-size:12px;white-space:nowrap;">Open &rarr;</span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<style>
    @media (max-width: 700px){ .po-receipt-choice{ grid-template-columns:1fr !important; } }
    .fr-job-row:last-child{ border-bottom:0 !important; }
    .fr-job-row:hover{ background:#f3f7fb; }
</style>
<?php if (count($fr_jobs) > 6) : ?>
<script>
(function(){
    var box = document.getElementById('frJobSearch');
    if (!box) { return; }
    box.addEventListener('input', function(){
        var q = this.value.toLowerCase();
        var rows = document.querySelectorAll('#frJobList .fr-job-row');
        for (var i = 0; i < rows.length; i++) {
            rows[i].style.display = rows[i].textContent.toLowerCase().indexOf(q) > -1 ? '' : 'none';
        }
    });
})();
</script>
<?php endif; ?>

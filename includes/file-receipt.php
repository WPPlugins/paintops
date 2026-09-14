<?php
/**
 * File a Receipt (2026-09-10, Mike): the landing page reached from the
 * "+ New" chooser. One place to start a receipt, then say where it goes:
 * "Not Tied to a Job" (business / overhead, Pro), the default, or "Attach
 * to a Job", which opens that job's Add Expense.
 *
 * Routed at ?newReceipt=1 (see paintops_fetch_csjobs() dispatch in
 * manage-jobs.php). Staff/owner only.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) { exit; }

global $wpdb;

$fr_can = function_exists('paintops_user_can_manage') && paintops_user_can_manage();
if (!$fr_can) {
    echo '<div class="cs-financial-box"><p>You do not have permission to file receipts here.</p></div>';
    return;
}

$fr_is_pro = function_exists('paintops_is_pro') && paintops_is_pro();

// Recent jobs for the "Attach to a Job" picker. Newest first; the client
// filter below narrows by customer or title as you type.
$fr_jobs = $wpdb->get_results($wpdb->prepare(
    "SELECT id, custFirst, custLast, jobTitle FROM %i ORDER BY id DESC LIMIT %d",
    paintops_table('jobs'), 60));
$fr_jobs = is_array($fr_jobs) ? $fr_jobs : [];

$fr_expenses_url = paintops_admin_url(['expenses' => 1]);
?>
<div class="cs-financial-box">
    <p class="banner-info" style="background:#eef4fb;border:1px solid #d6e4f3;border-radius:10px;padding:12px 14px;color:#2b4a68;font-size:13.5px;margin-top:0;">
        Snap or upload the receipt once, then tell PaintClarity where it belongs. AI reads photos and PDFs and fills in the details.
    </p>

    <h3 style="margin:18px 0 12px;font-size:15px;">Where does this receipt go?</h3>

    <div class="po-receipt-choice" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
        <?php if ($fr_is_pro) : ?>
        <div class="cs-fin-section" style="padding:16px;">
            <div style="width:38px;height:38px;border-radius:10px;background:#eaf1f8;color:var(--po-accent,#20374f);display:grid;place-items:center;margin-bottom:10px;">
                <span class="dashicons dashicons-building" aria-hidden="true"></span>
            </div>
            <h3 style="margin:0 0 4px;font-size:15px;">Not Tied to a Job <span style="font-size:10px;font-weight:800;color:#3a7d3a;background:#e9f4e9;border-radius:999px;padding:1px 8px;">Default</span></h3>
            <p style="margin:0 0 12px;color:var(--po-text-muted,#6b7480);font-size:12.5px;">Business / Overhead: marketing, software, supplies, tools, meals. Feeds your Business Overhead and tax totals.</p>
            <a href="<?php echo esc_url($fr_expenses_url); ?>" class="paintops-btn paintops-btn-primary">Add overhead receipt</a>
        </div>
        <?php endif; ?>

        <div class="cs-fin-section" style="padding:16px;<?php echo $fr_is_pro ? '' : 'grid-column:1 / -1;'; ?>">
            <div style="width:38px;height:38px;border-radius:10px;background:#eaf1f8;color:var(--po-accent,#20374f);display:grid;place-items:center;margin-bottom:10px;">
                <span class="dashicons dashicons-hammer" aria-hidden="true"></span>
            </div>
            <h3 style="margin:0 0 4px;font-size:15px;">Attach to a Job</h3>
            <p style="margin:0 0 12px;color:var(--po-text-muted,#6b7480);font-size:12.5px;">Paint, sundries, subcontractor, or rental for a specific job. Pick the job and it opens that job's Add Expense.</p>
            <?php if (empty($fr_jobs)) : ?>
                <p style="color:var(--po-text-muted,#777);margin:0;">No jobs yet. Create one from <strong>New Request</strong> first.</p>
            <?php else : ?>
                <p style="margin:0 0 8px;">
                    <input type="text" id="frJobSearch" placeholder="Search jobs by customer or title..." aria-label="Search jobs by customer or title" style="width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid var(--po-line,#e3e6ea);border-radius:8px;">
                </p>
                <div id="frJobList" style="border:1px solid var(--po-line,#e3e6ea);border-radius:10px;overflow:hidden;max-height:360px;overflow-y:auto;">
                    <?php foreach ($fr_jobs as $j) :
                        $name = trim((string) ($j->custFirst ?? '') . ' ' . (string) ($j->custLast ?? ''));
                        if ($name === '') { $name = 'Customer'; }
                        $title = trim((string) ($j->jobTitle ?? ''));
                        $go = paintops_admin_url(['jobAddReceipt' => (int) $j->id]);
                    ?>
                        <a class="fr-job-row" href="<?php echo esc_url($go); ?>" style="display:flex;align-items:center;gap:10px;padding:11px 13px;border-bottom:1px solid var(--po-line,#eef0f2);text-decoration:none;color:inherit;">
                            <span style="min-width:0;">
                                <span style="font-weight:600;display:block;"><?php echo esc_html($name); ?></span>
                                <span style="color:var(--po-text-muted,#8a929c);font-size:12px;">Job #<?php echo (int) $j->id; ?><?php echo $title !== '' ? ' &middot; ' . esc_html($title) : ''; ?></span>
                            </span>
                            <span style="margin-left:auto;color:var(--po-accent,#4682B4);font-weight:700;font-size:12px;white-space:nowrap;">Open &rarr;</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($fr_is_pro) : ?>
    <p style="margin-top:16px;padding:12px 14px;border-left:3px solid var(--po-accent,#4682B4);background:#f7fafd;border-radius:0 8px 8px 0;color:#3a4653;font-size:12.5px;">
        Not Tied to a Job is the default, so filing an overhead receipt is one step and attaching to a job is a clear opt-in.
    </p>
    <?php endif; ?>
</div>

<style>
    @media (max-width: 700px){ .po-receipt-choice{ grid-template-columns:1fr !important; } }
    .fr-job-row:last-child{ border-bottom:0 !important; }
    .fr-job-row:hover{ background:#f3f7fb; }
</style>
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

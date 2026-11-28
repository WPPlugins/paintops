<?php
/**
 * Job Hours, the FREE hours log (Mike 2026-09-29: "allow hour logging on
 * both free and pro since this is business operations ... keep financials
 * on pro only").
 *
 * Route: ?jobHours=<job id>, staff only. One row per person per day:
 * date, painter, hours, a note. Each row is its own record with its own
 * Remove button; nothing here deletes-and-reinserts the way the Financials
 * form does, so a Free site's hours survive an upgrade to Pro untouched
 * and a Pro site never has two editors fighting over the same rows: on
 * Pro the job's Hours action still opens the Financials hours section, on
 * Free it opens this page. Same table (job_worker_hours), same rate stamp
 * at save (paintops_get_worker_hourly_rate, the way the Time Clock stamps
 * a checkout), so the moment Pro is activated every hour already logged
 * feeds Profit per Hour, production rates and the labor lines.
 *
 * Money is deliberately absent from this page: hours and who worked them
 * are operations; what they cost is Financials.
 */

if (!defined('ABSPATH')) exit;

/**
 * The POST handler: add one row, or remove one. Runs on template_redirect
 * priority 1, the same pattern as paintops_handle_communication_post: the
 * canvas has already sent output by the time the page renders, so a
 * redirect from inside the render is a "headers already sent" warning.
 * Redirects back so a refresh cannot double-post.
 */
function paintops_handle_job_hours_post(): void {
    if (is_admin() || !function_exists('paintops_is_app_page_request') || !paintops_is_app_page_request()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- route id only; every write below checks its nonce
    $job_id = isset($_GET['jobHours']) ? (int) $_GET['jobHours'] : 0;
    if ($job_id <= 0 || !function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return;
    }
    global $wpdb;
    $table = paintops_table('job_worker_hours');
    $back  = function (string $notice) use ($job_id) {
        wp_safe_redirect(paintops_admin_url(['jobHours' => $job_id, 'hoursNotice' => $notice]));
        exit;
    };

    if (!empty($_POST['paintops_add_hours'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_hours_nonce'] ?? ''))), 'paintops_job_hours_' . $job_id)) {
            return;
        }
        // One render, one row (audit 2026-10-26 P3, decision 12a).
        if (function_exists('paintops_once_check') && !paintops_once_check()) {
            $back('again');
        }
        $user_id = (int) ($_POST['hours_user_id'] ?? 0);
        $date    = sanitize_text_field(wp_unslash((string) ($_POST['hours_date'] ?? '')));
        $hours   = (float) str_replace(',', '.', sanitize_text_field(wp_unslash((string) ($_POST['hours_hours'] ?? '0'))));
        $notes   = sanitize_text_field(wp_unslash((string) ($_POST['hours_notes'] ?? '')));
        if ($user_id <= 0 || !get_userdata($user_id)) {
            $back('nouser');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = current_time('Y-m-d');
        }
        if ($hours <= 0 || $hours > 24) {
            $back('badhours');
        }
        $ok = $wpdb->insert($table, [
            'job_id'      => $job_id,
            'user_id'     => $user_id,
            'work_date'   => $date,
            'hours'       => round($hours, 2),
            'hourly_rate' => function_exists('paintops_get_worker_hourly_rate') ? paintops_get_worker_hourly_rate($user_id) : 0.0,
            'notes'       => $notes !== '' ? $notes : null,
            'created_by'  => get_current_user_id(),
        ], ['%d', '%d', '%s', '%f', '%f', '%s', '%d']);
        $back($ok ? 'added' : 'addfail');
    }

    $remove_id = (int) ($_POST['paintops_remove_hours'] ?? 0);
    if ($remove_id > 0) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_hours_nonce'] ?? ''))), 'paintops_job_hours_' . $job_id)) {
            return;
        }
        $wpdb->delete($table, ['id' => $remove_id, 'job_id' => $job_id], ['%d', '%d']);
        $back('removed');
    }
}
add_action('template_redirect', 'paintops_handle_job_hours_post', 1);

/**
 * The page.
 */
function paintops_render_job_hours_page(int $job_id): void {
    global $wpdb;
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        echo wp_kses(function_exists('paintops_permission_denied_box') ? paintops_permission_denied_box(__('this job\'s hours', 'paintops')) : '<p>You do not have access to this page.</p>', paintops_kses_allowed_html(), paintops_kses_protocols());
        return;
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
    if (!$row) {
        echo '<p>Job not found.</p>';
        return;
    }
    // The card first, then the title (decision 16a).
    if (function_exists('paintops_render_job_actions_bar')) {
        echo wp_kses(paintops_render_job_actions_bar($row, 'hours'), paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    echo wp_kses(paintops_screen_title('Hours'), paintops_kses_allowed_html(), paintops_kses_protocols());

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a one-word notice key from our own redirect
    $notice = isset($_GET['hoursNotice']) ? sanitize_key(wp_unslash($_GET['hoursNotice'])) : '';
    $notices = [
        'added'    => ['ok', 'Hours added.'],
        'again'    => ['ok', 'Those hours were already added once, so nothing was added. They are in the list below.'],
        'removed'  => ['ok', 'Row removed.'],
        'nouser'   => ['err', 'Pick who did the work.'],
        'badhours' => ['err', 'Hours must be more than 0 and no more than 24 for one day.'],
        'addfail'  => ['err', 'The row could not be saved: ' . (string) $wpdb->last_error],
    ];
    if ($notice !== '' && isset($notices[$notice])) {
        echo '<div class="paintops-notice is-' . ($notices[$notice][0] === 'ok' ? 'success' : 'error') . '">' . esc_html($notices[$notice][1]) . '</div>';
    }

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, user_id, work_date, hours, notes FROM %i WHERE job_id = %d ORDER BY work_date DESC, id DESC",
        paintops_table('job_worker_hours'), $job_id)) ?: [];
    $total = 0.0;
    // Per person per date, every row counted, so a second entry on the same
    // day is caught even when each row is under the 24-hour cap (2026-10-01).
    $po_day_tot = [];
    foreach ($rows as $po_r) { $po_k = $po_r->user_id . '|' . $po_r->work_date; $po_day_tot[$po_k] = ($po_day_tot[$po_k] ?? 0) + (float) $po_r->hours; }
    foreach ($rows as $r) {
        $total += (float) $r->hours;
    }

    // Everyone who can be on a job: the painters, plus staff who pick up a
    // brush. The current user is preselected because the office owner
    // logging their own day is the common Free case.
    $people = [];
    foreach (get_users(['role__in' => [function_exists('paintops_worker_role_slug') ? paintops_worker_role_slug() : 'paintops_worker', 'administrator'], 'orderby' => 'display_name']) as $u) {
        $people[(int) $u->ID] = function_exists('paintops_worker_display_label') ? paintops_worker_display_label((int) $u->ID) : (string) $u->display_name;
    }
    $name_of = function (int $uid) use ($people): string {
        if (isset($people[$uid])) {
            return $people[$uid];
        }
        $u = get_userdata($uid);
        return $u ? (string) $u->display_name : 'Former team member #' . $uid;
    };
    ?>
    <div class="cs-financial-box">
        <h3 style="margin:0 0 4px;">Log hours</h3>
        <p class="description" style="margin:0 0 10px;">One row per person per day. Hours logged here feed the job's labor figures the moment Pro is on; on the Free plan they are the crew's timesheet for this job.</p>
        <form method="post" class="po-comm-form">
            <?php paintops_nonce_field('paintops_job_hours_' . $job_id, 'paintops_hours_nonce'); ?>
            <?php echo wp_kses(function_exists('paintops_once_field') ? paintops_once_field() : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
            <div class="po-comm-grid">
                <label class="po-comm-field"><span>Date</span><input type="date" name="hours_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>"></label>
                <label class="po-comm-field"><span>Who</span><select name="hours_user_id">
                    <?php foreach ($people as $uid => $label) : ?>
                        <option value="<?php echo (int) $uid; ?>"<?php selected($uid, get_current_user_id()); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label class="po-comm-field"><span>Hours</span><input type="text" name="hours_hours" inputmode="decimal" placeholder="8" style="max-width:90px;"></label>
                <label class="po-comm-field po-comm-field--wide"><span>Note (optional)</span><input type="text" name="hours_notes" placeholder="e.g. prep and first coat, south side"></label>
            </div>
            <div class="po-comm-actions"><button type="submit" name="paintops_add_hours" value="1" class="paintops-btn paintops-btn-primary">Add hours</button></div>
        </form>
    </div>

    <div class="cs-financial-box">
        <h3 style="margin:0 0 4px;">Hours on this job <span style="font-weight:400;color:var(--po-text-muted,#667581);font-size:14px;">(<?php echo esc_html(number_format($total, 2)); ?> total)</span></h3>
        <?php if (!$rows) : ?>
            <p class="description" style="margin:6px 0 0;">Nothing logged yet.</p>
        <?php else : ?>
            <table class="cs-fin-table">
                <thead><tr><th>Date</th><th>Who</th><th>Hours</th><th>Note</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r) : ?>
                    <tr>
                        <td><?php echo esc_html(paintops_fmt_date((int) strtotime((string) $r->work_date))); ?></td>
                        <td><?php echo esc_html($name_of((int) $r->user_id)); ?></td>
                        <td><?php echo esc_html(number_format((float) $r->hours, 2)); ?><?php if (isset($po_day_tot[$r->user_id . '|' . $r->work_date]) && $po_day_tot[$r->user_id . '|' . $r->work_date] > 16) : ?> <span class="job-badge" style="background:#fff4d6;color:#8a5a00;" title="More than 16 hours for one person on one date, counting every row for that day">check</span><?php endif; ?></td>
                        <td><?php echo esc_html((string) ($r->notes ?? '')); ?></td>
                        <td>
                            <form method="post" style="display:inline;" onsubmit="return confirm('Remove this row?');">
                                <?php paintops_nonce_field('paintops_job_hours_' . $job_id, 'paintops_hours_nonce'); ?>
                                <button type="submit" name="paintops_remove_hours" value="<?php echo (int) $r->id; ?>" class="paintops-btn">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

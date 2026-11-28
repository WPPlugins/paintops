<?php
// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
/**
 * Included File: Job Pipeline
 *
 * Lightweight lead/job pipeline (Kanban-style) view.
 *
 * The jobs table has record_stage/job_status/quote_type/awarded_date
 * columns from earlier settings-infrastructure work, but nothing in the
 * plugin ever reads or writes them, every row just sits at its default
 * value forever. The fields the rest of the plugin actually uses to
 * track a record's lifecycle are jobType (1 = Quote, 2 = Job, set on
 * every insert/edit in manage-jobs.php) and completed (0/1, also set on
 * every insert/edit). This pipeline is built on those two real fields
 * instead, so it can never drift out of sync with the existing "Manage
 * Jobs" list or job edit form, moving a card just flips the same
 * columns those already read.
 *
 * Three columns:
 *   - Quotes:      jobType = 1, completed = 0
 *   - Active Jobs: jobType = 2, completed = 0
 *   - Completed:   completed = 1 (regardless of jobType)
 */

if (!defined('ABSPATH')) exit;

/**
 * The one-line confirmation a stage move leaves behind (Mike 2026-09-20:
 * "Mark as job, not won. There is no confirmation.").
 *
 * A static rather than a transient on purpose: the handler and the board
 * that reports it run in the SAME request, one immediately after the other,
 * so nothing has to survive a redirect and nothing has to be written to the
 * database to say "that worked".
 *
 * Call with text to set it, with nothing to read and clear it.
 */
function paintops_pipeline_notice(string $set = ''): string {
    static $notice = '';
    if ($set !== '') {
        $notice = $set;
        return '';
    }
    $out = $notice;
    $notice = '';
    return $out;
}

/**
 * HTML that rides under the move notice (Mike and Codex, 2026-10-03): a
 * "Paintable area is missing" line with a show/hide holding one field and
 * a Save button, set by the completed move below when the job has no
 * area, so the owner can type it right there instead of opening Edit Job.
 * Same set-then-read shape as paintops_pipeline_notice().
 */
function paintops_pipeline_notice_extra(string $set = ''): string {
    static $extra = '';
    if ($set !== '') {
        $extra = $set;
        return '';
    }
    $out = $extra;
    $extra = '';
    return $out;
}

/**
 * The one-field form under a completion notice. Rendered by the handler
 * below (board and rows both print the notice), posted back to the same
 * page, saved by paintops_handle_area_quick_save().
 */
function paintops_area_quick_form(int $job_id): string {
    $id   = 'po-area-quick-' . $job_id;
    $out  = '<div class="po-area-quick">';
    $out .= '<span class="po-area-quick-msg">Paintable area is missing. Add it to include this job in Production Rates.</span> ';
    $out .= paintops_area_quick_toggle($id);
    $out .= paintops_area_quick_panel($job_id, $id);
    $out .= '</div>';
    return $out;
}

/**
 * The two halves of that form, separately, because the Production Rates
 * rows (Mike 2026-10-03) put the "Add area" toggle in the row's Area cell
 * and the field itself under the whole row: a 96px column cannot hold a
 * number field and a Save button. po-toggles.js finds the panel by id,
 * so the two need not be adjacent.
 */
function paintops_area_quick_toggle(string $id): string {
    return '<button type="button" class="po-area-quick-toggle" data-po-toggle="' . esc_attr($id) . '" data-open-label="Hide" data-closed-label="Add area" aria-expanded="false" aria-controls="' . esc_attr($id) . '"><span class="po-toggle-label">Add area</span></button>';
}

function paintops_area_quick_panel(int $job_id, string $id, string $extra_class = ''): string {
    $unit = function_exists('paintops_area_unit_label') ? paintops_area_unit_label() : 'sq ft';
    $out  = '<div id="' . esc_attr($id) . '" class="hidden-box po-area-quick-panel' . ($extra_class !== '' ? ' ' . esc_attr($extra_class) : '') . '">';
    $out .= '<form method="post" class="po-area-quick-form">';
    // No referer field, and no id on the nonce input: a Production Rates page
    // prints one of these per incomplete job, and ids must be unique.
    $out .= str_replace(' id="paintops_area_quick_nonce"', '', wp_nonce_field('paintops_area_quick_' . $job_id, 'paintops_area_quick_nonce', false, false));
    $out .= '<input type="hidden" name="paintops_area_quick" value="' . (int) $job_id . '">';
    $out .= '<label for="' . esc_attr($id . '-field') . '">Paintable area (' . esc_html($unit) . ')</label> ';
    $out .= '<input type="number" step="any" min="0" inputmode="decimal" id="' . esc_attr($id . '-field') . '" name="paintops_area_value" placeholder="e.g. 1500" required> ';
    $out .= '<button type="submit" class="paintops-btn paintops-btn-primary">Save</button>';
    $out .= '</form></div>';
    return $out;
}

/**
 * Save the area typed into the completion notice, or into a Production
 * Rates row. Runs wherever paintops_handle_pipeline_action() runs (board
 * and rows) and at the top of the Production Rates page, before any HTML,
 * so the job shows its area on this same load. Returns '' when there was
 * nothing to do, 'saved', or 'error' (the message is in
 * paintops_pipeline_notice() either way).
 */
function paintops_handle_area_quick_save(): string {
    if (!isset($_POST['paintops_area_quick']) || !paintops_user_can_manage()) {
        return '';
    }
    $job_id = (int) $_POST['paintops_area_quick']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- cast to a number
    if ($job_id <= 0 || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['paintops_area_quick_nonce'] ?? '')), 'paintops_area_quick_' . $job_id)) {
        return '';
    }
    $raw  = str_replace(',', '', sanitize_text_field(wp_unslash($_POST['paintops_area_value'] ?? '')));
    $area = (float) $raw;
    if ($area <= 0) {
        paintops_pipeline_notice('Enter the paintable area as a number greater than zero.');
        paintops_pipeline_notice_extra(paintops_area_quick_form($job_id));
        return 'error';
    }
    global $wpdb;
    $stored = function_exists('paintops_area_to_storage') ? round(paintops_area_to_storage($area), 2) : round($area, 2);
    $wpdb->update(paintops_table('jobs'), ['paintable_sqft' => $stored, 'updated_on' => paintops_db_now()], ['id' => $job_id], ['%f', '%s'], ['%d']);
    $unit = function_exists('paintops_area_unit_label') ? paintops_area_unit_label() : 'sq ft';
    paintops_pipeline_notice('Paintable area saved for job #' . $job_id . ': ' . number_format($area, ($area == floor($area)) ? 0 : 2) . ' ' . $unit . '. It will count in Production Rates.');
    return 'saved';
}

/**
 * Handle a pipeline "move" action (change jobType and/or completed on a
 * single job). Runs before any HTML is echoed so the board that renders
 * right after always reflects the change.
 */
function paintops_handle_pipeline_action(): void {
    paintops_handle_area_quick_save();
    if (!isset($_POST['paintops_pipeline_move']) || !paintops_user_can_manage()) {
        return;
    }

    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['paintops_pipeline_nonce'] ?? '')), 'paintops_pipeline_move_action')) {
        return;
    }

    global $wpdb;

    $job_id = (int) ($_POST['job_id'] ?? 0); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    $target = sanitize_key(wp_unslash($_POST['target_stage'] ?? ''));

    if ($job_id <= 0) {
        return;
    }

    switch ($target) {
        case 'quote':
            // Moving back to Quote also clears a prior "Not Won" flag, so a
            // reconsidered lead returns to the open Quotes column.
            $updates = ['jobType' => 1, 'completed' => 0, 'not_won' => 0];
            $update_formats = ['%d', '%d', '%d'];
            break;
        case 'active':
            // Winning/starting a job clears any "Not Won" flag too.
            $updates = ['jobType' => 2, 'completed' => 0, 'not_won' => 0];
            $update_formats = ['%d', '%d', '%d'];
            break;
        case 'completed':
            $updates = ['completed' => 1];
            $update_formats = ['%d'];
            break;
        case 'not_won':
            // Lost quote: flag it so it drops off the board (still kept in the
            // main job list and win-rate stats).
            $updates = ['not_won' => 1];
            $update_formats = ['%d'];
            break;
        default:
            return;
    }

    $updates['updated_on'] = paintops_db_now();
    $update_formats[]      = '%s';
    $wpdb->update(paintops_table('jobs'), $updates, ['id' => $job_id], $update_formats, ['%d']);

    // Completion date follows the column the card was dropped into
    // (2026-09-16). Only the three moves that actually set `completed`
    // touch it; 'not_won' leaves it alone because a lost quote was never
    // completed in the first place.
    if (function_exists('paintops_set_job_completion_date') && isset($updates['completed'])) {
        paintops_set_job_completion_date($job_id, (int) $updates['completed'] === 1);
    }

    // Winning a request (moved to Active Jobs) also stamps its estimate
    // accepted, see paintops_mark_estimate_accepted_on_win(); demoting it
    // (Back to Request) or losing it (Not Won) removes a manual-win stamp
    // again (real e-signature acceptances are never cleared), see
    // paintops_clear_estimate_win_stamp(). Together the two keep Request
    // Performance in step with the record's actual state in BOTH
    // directions.
    if ($target === 'active' && function_exists('paintops_mark_estimate_accepted_on_win')) {
        paintops_mark_estimate_accepted_on_win($job_id);
    } elseif (($target === 'quote' || $target === 'not_won') && function_exists('paintops_clear_estimate_win_stamp')) {
        paintops_clear_estimate_win_stamp($job_id);
    }

    // Say what happened. Every one of these moves rewrites the record's state
    // and then the card simply disappears from the column it was in, which
    // looks the same as a click that did nothing.
    //
    // The row is read back AFTER the update so the title is the stored one
    // and the sentence cannot describe a record that is not there. A missing
    // row means the write went somewhere unexpected, and in that case it is
    // better to say nothing than to confirm something that did not happen.
    $moved = $wpdb->get_row($wpdb->prepare(
        "SELECT id, jobTitle, custFirst, custLast, paintable_sqft FROM %i WHERE id = %d LIMIT 1",
        paintops_table('jobs'), $job_id));
    if ($moved) {
        $said = [
            'quote'     => 'is a request again',
            'active'    => 'is an active job now',
            'completed' => 'is marked completed',
            'not_won'   => 'is marked Not Won',
        ];
        $who   = trim((string) $moved->custFirst . ' ' . (string) $moved->custLast);
        $title = trim((string) $moved->jobTitle) !== '' ? (string) $moved->jobTitle : 'Job';
        paintops_pipeline_notice(
            '#' . (int) $moved->id . ' ' . $title
            . ($who !== '' ? ', ' . $who : '') . ' '
            . ($said[$target] ?? 'was moved') . '.'
        );
        // A completed job with no paintable area never reaches Production
        // Rates (Codex 2026-10-03). Completion stays one tap; the notice
        // just carries the field so the number can be added right here.
        if ($target === 'completed' && (float) ($moved->paintable_sqft ?? 0) <= 0) {
            paintops_pipeline_notice_extra(paintops_area_quick_form((int) $moved->id));
        }
    }
}

/**
 * The move notice plus its optional area form, as one block, for the
 * board and the rows view to print. Empty string when there is nothing
 * to say. The toggle inside uses po-toggles.js, enqueued here.
 */
function paintops_render_pipeline_notice_block(): string {
    $text  = paintops_pipeline_notice();
    $extra = paintops_pipeline_notice_extra();
    if ($text === '' && $extra === '') {
        return '';
    }
    if ($extra !== '') {
        paintops_enqueue_script('po-toggles');
    }
    return '<div class="paintops-notice is-success" style="margin:0 0 14px;">' . esc_html($text) . $extra . '</div>';
}

/**
 * Which "move to" buttons should show on a card, depending on which
 * column it's currently sitting in.
 */
function paintops_pipeline_move_targets(string $current_stage): array {
    switch ($current_stage) {
        case 'quote':
            return ['active' => 'Mark as Job', 'not_won' => 'Mark as Not Won'];
        case 'active':
            return ['quote' => 'Back to Request', 'completed' => 'Mark Completed'];
        case 'completed':
            return ['active' => 'Reopen as Job'];
    }
    return [];
}

/**
 * Which pipeline stage a stored row is actually sitting in.
 *
 * The board never has to ask, because each column renders its own cards
 * and passes its own stage down. Anywhere that shows ONE record (the edit
 * form) has to work it out from the row itself.
 */
function paintops_job_current_stage($row): string {
    if ((int) ($row->not_won ?? 0) === 1) {
        return 'not_won';
    }
    if ((int) ($row->completed ?? 0) === 1) {
        return 'completed';
    }

    return ((int) ($row->jobType ?? 1) === 2) ? 'active' : 'quote';
}

/**
 * The stage-move buttons as a labeled strip, for a screen showing one
 * record rather than a board column (Mike 2026-09-20: "no way to change
 * the status of the job... when editing a job, which should be available
 * there as well").
 *
 * WHY THIS POSTS TO THE SAME HANDLER INSTEAD OF WRITING THE COLUMNS
 * ITSELF: a stage move is never just an UPDATE. Completing or reopening
 * sets the completion date, winning a request stamps its estimate
 * accepted, demoting or losing one clears that stamp, and each move
 * leaves a notice saying what happened. All of that lives in
 * paintops_handle_pipeline_action(). A second copy on the edit form would
 * drift from it the first time one of those rules changed.
 *
 * ANY CALLER MUST RUN paintops_handle_pipeline_action() BEFORE IT READS
 * THE ROW IT PASSES IN HERE, or the screen renders the state the record
 * was in before the button was pressed.
 *
 * Each button is its own <form>, so this must be echoed OUTSIDE any form
 * the page already has open; nested forms do not work.
 */
function paintops_render_stage_move_strip($row): string {
    if (!$row || !function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }

    $job_id = (int) ($row->id ?? 0);
    if ($job_id <= 0) {
        return '';
    }

    $stage = paintops_job_current_stage($row);

    // A Not Won record has no column on the board at all, so it has no
    // move buttons there either and the only way back was to know that
    // "Back to Request" clears the flag. On this screen it is the whole
    // point: both routes out of Not Won are offered by name.
    $targets = ($stage === 'not_won')
        ? ['quote' => 'Reopen as Request', 'active' => 'Mark as Job']
        : paintops_pipeline_move_targets($stage);

    if (empty($targets)) {
        return '';
    }

    $where = [
        'quote'     => 'This is an open request.',
        'active'    => 'This is an active job.',
        'completed' => 'This job is marked completed.',
        'not_won'   => 'This request is marked Not Won.',
    ];

    $out  = '<div class="po-stage-strip">';
    $out .= '<span class="po-stage-strip-now">' . esc_html($where[$stage] ?? '') . '</span>';
    $out .= '<span class="po-stage-strip-btns">';
    foreach ($targets as $target => $label) {
        $out .= '<form method="post" class="po-stage-strip-form">'
            . paintops_nonce_field('paintops_pipeline_move_action', 'paintops_pipeline_nonce', true, false)
            . '<input type="hidden" name="job_id" value="' . $job_id . '">'
            . '<input type="hidden" name="target_stage" value="' . esc_attr($target) . '">'
            . '<button type="submit" name="paintops_pipeline_move" value="1" class="paintops-btn paintops-btn-secondary">' . esc_html($label) . '</button>'
            . '</form>';
    }
    $out .= '</span></div>';

    return $out;
}

/**
 * The "View Job" icon: a soft-filled accent circle with a bold north-east
 * arrow. More substantial than a bare arrow glyph, and drawn in currentColor
 * so it inherits the link's accent color. Inline SVG (no external asset).
 */
function paintops_pipeline_view_icon(): string {
    return '<svg class="paintops-pipeline-view-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">'
        . '<circle cx="12" cy="12" r="11" fill="currentColor" opacity="0.15"></circle>'
        . '<path d="M9.25 14.75 L14.75 9.25 M14.75 9.25 H10.4 M14.75 9.25 V13.6" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"></path>'
        . '</svg>';
}

/**
 * The Not Won drawer: lost leads, newest first, with the decline reason
 * where one was captured and the two moves that revive a lead.
 *
 * PULLED OUT OF paintops_render_job_pipeline() 2026-09-20 (Mike: "Not Won
 * (x): lost requests, click to review is not shown when viewing row view").
 * It had been written inline at the foot of the board, so switching to the
 * rows view made every lost lead unreachable: a Not Won record appears in
 * no board column and no row section, and this drawer is the only route
 * back to one. Both views render it now, from one copy.
 *
 * Returns markup; the caller echoes it through wp_kses().
 */
function paintops_render_not_won_drawer(): string {
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }

    global $wpdb;
    $jobs_table = paintops_table('jobs');

    // THE STYLESHEET HAS TO COME WITH THE FUNCTION (Mike 2026-09-21, the
    // crammed Call/Text/Email row). When this drawer was inline at the foot
    // of the board it inherited the enqueue in paintops_render_job_pipeline()
    // below. Extracting it in 1.2.050 so the rows view could render it left
    // that enqueue behind, so in the rows view .po-contact-seg had no rules
    // at all: the segmented control collapsed to three plain links with no
    // border, no padding and nothing between them. It looked right on the
    // board and wrong on rows, from the same markup.
    //
    // EXTRACTING A RENDERER MEANS MOVING ITS ASSET DEPENDENCIES WITH IT.
    // paintops_enqueue_style() is idempotent, so the board enqueueing it
    // twice costs nothing.
    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('job-pipeline-board');
    }

    ob_start();
    ?>
        <?php
        // Not Won review (2026-07-19, audit polish): lost leads dropped
        // off the board with no way to see or revive them in-app. A
        // collapsed drawer below the columns lists them newest-first with
        // the customer's decline reason where one was captured, and a
        // "Back to Quote" move (the existing pipeline action, which
        // clears not_won) revives a lead worth re-working.
        $not_won_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT j.*, e.declined_reason FROM %i j
             LEFT JOIN %i e ON e.estID = j.estimateID
             WHERE j.not_won = 1 ORDER BY j.created_on DESC, j.id DESC LIMIT 50", $jobs_table, paintops_table('estimates')) );
        if ($not_won_rows) : ?>
        <details style="margin-top:16px;border:1px solid var(--po-card-border,#ddd);border-radius:var(--po-radius,8px);padding:10px 14px;background:var(--po-tile-bg,#fafbfc);">
            <summary style="cursor:pointer;font-weight:600;color:var(--po-text-muted,#667581);">Not Won (<?php echo (int) count($not_won_rows); ?>): lost requests, click to review</summary>
            <div style="margin-top:10px;">
                <?php foreach ($not_won_rows as $nw) :
                    $nw_name = trim((string) $nw->custFirst . ' ' . (string) $nw->custLast);
                    $nw_reason = trim((string) ($nw->declined_reason ?? ''));
                ?>
                <div style="padding:8px 0;border-top:1px solid var(--po-line,#eee);font-size:14px;">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;">
                    <span>
                        <a href="<?php echo esc_url(paintops_admin_url(['viewEid' => (int) $nw->id])); ?>" style="font-weight:600;">#<?php echo (int) $nw->id; ?> <?php echo esc_html((string) $nw->jobTitle); ?></a>
                        <?php echo wp_kses($nw_name !== '' ? '&middot; ' . esc_html($nw_name) : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                        <?php if ($nw_reason !== '') : ?>
                            <span style="display:block;font-size:12px;color:var(--po-text-muted,#667581);">Their reason: <?php echo esc_html($nw_reason); ?></span>
                        <?php endif; ?>
                    </span>
                    <span style="display:inline-flex;gap:8px;">
                    <form method="post" style="margin:0;">
                        <?php paintops_nonce_field('paintops_pipeline_move_action', 'paintops_pipeline_nonce'); ?>
                        <input type="hidden" name="job_id" value="<?php echo (int) $nw->id; ?>">
                        <input type="hidden" name="target_stage" value="quote">
                        <button type="submit" name="paintops_pipeline_move" value="1" class="paintops-btn paintops-btn-secondary" style="padding:4px 12px;font-size:13px;">Back to Request</button>
                    </form>
                    <?php // Direct win from the drawer (Mike 2026-07-22: "toggling
                          // from not awarded back to a job" had no one-click path,
                          // Back to Request only revives it as a request). Same
                          // 'active' pipeline move the board uses: jobType=2,
                          // clears not_won, and stamps the estimate accepted so
                          // Request Performance counts it. ?>
                    <form method="post" style="margin:0;">
                        <?php paintops_nonce_field('paintops_pipeline_move_action', 'paintops_pipeline_nonce'); ?>
                        <input type="hidden" name="job_id" value="<?php echo (int) $nw->id; ?>">
                        <input type="hidden" name="target_stage" value="active">
                        <button type="submit" name="paintops_pipeline_move" value="1" class="paintops-btn paintops-btn-primary" style="padding:4px 12px;font-size:13px;">Mark as Job</button>
                    </form>
                    </span>
                </div>
                <?php
                // Second row line (Mike 2026-07-23): reviving a lost lead
                // usually starts with a call or a look at what was already
                // sent, so the contact links and the communications
                // History live right here instead of a trip to the job
                // page. History renders even when empty on purpose (his
                // older imported quotes have no log yet), so the button
                // is always where you expect it.
                $nw_phone_digits = preg_replace('/[^0-9+]/', '', (string) ($nw->custPhone ?? ''));
                $nw_email_addr   = trim((string) ($nw->custEmail ?? ''));
                $nw_comms        = function_exists('paintops_get_job_communications') ? paintops_get_job_communications((int) $nw->id) : [];
                ?>
                <div class="po-notwon-contact" style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;font-size:13px;">
                    <?php // Each tap logs to the communications log via the
                          // app-wide data-po-comm listener (Mike 2026-07-23),
                          // so working a lost lead builds its History below. ?>
                    <?php if ($nw_phone_digits !== '' || $nw_email_addr !== '') : ?>
                    <span class="po-contact-seg">
                    <?php if ($nw_phone_digits !== '') : ?>
                        <a href="tel:<?php echo esc_attr($nw_phone_digits); ?>" data-po-comm="call" data-po-job="<?php echo (int) $nw->id; ?>" data-po-recipient="<?php echo esc_attr($nw_phone_digits); ?>" data-po-src="Not Won drawer"><span class="dashicons dashicons-phone" aria-hidden="true"></span>Call</a>
                        <a href="sms:<?php echo esc_attr($nw_phone_digits); ?>" data-po-comm="text" data-po-job="<?php echo (int) $nw->id; ?>" data-po-recipient="<?php echo esc_attr($nw_phone_digits); ?>" data-po-src="Not Won drawer"><span class="dashicons dashicons-format-chat" aria-hidden="true"></span>Text</a>
                    <?php endif; ?>
                    <?php if ($nw_email_addr !== '') : ?>
                        <a href="mailto:<?php echo esc_attr($nw_email_addr); ?>" data-po-comm="email" data-po-job="<?php echo (int) $nw->id; ?>" data-po-recipient="<?php echo esc_attr($nw_email_addr); ?>" data-po-src="Not Won drawer"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>Email</a>
                    <?php endif; ?>
                    </span>
                    <?php endif; ?>
                    <details style="flex:1 1 auto;min-width:200px;">
                        <summary style="cursor:pointer;font-weight:500;font-size:13px;color:var(--po-text-muted,#667581);display:inline;">History (<?php echo (int) count($nw_comms); ?>)</summary>
                        <div style="margin-top:6px;">
                            <?php if (empty($nw_comms)) : ?>
                                <p style="margin:0;color:var(--po-text-muted,#667581);font-size:12px;">No communications logged for this record yet. Quote emails and Text-link taps land here automatically.</p>
                            <?php else : ?>
                                <?php foreach ($nw_comms as $nw_cm) : ?>
                                    <p style="margin:0 0 4px;color:var(--po-text-muted,#667581);font-size:12px;">
                                        <?php echo esc_html(paintops_fmt_datetime(strtotime((string) $nw_cm->sent_at))); ?> -
                                        <strong><?php echo esc_html(function_exists('paintops_comm_type_label') ? paintops_comm_type_label((string) $nw_cm->comm_type) : (string) $nw_cm->comm_type); ?></strong>
                                        to <?php echo esc_html((string) $nw_cm->recipient); ?>
                                    </p>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    <?php
    return (string) ob_get_clean();
}

/**
 * Render one pipeline card for a job/quote row.
 */
function paintops_render_pipeline_card($row, string $current_stage): string {
    global $wpdb;

    $categories = paintops_job_categories();
    $cat_name = $categories[(int) $row->jobCat]['name'] ?? 'Uncategorized';

    $name = trim($row->custFirst . ' ' . $row->custLast);
    $address = trim($row->custServiceAddress);

    $has_start = ((int) $row->startYear) > 0;
    $start_text = '';
    $completed_text = '';
    if ($has_start) {
        $start_text = paintops_fmt_date(mktime(0, 0, 0, (int) $row->startMonth, (int) $row->startDay, (int) $row->startYear));

        // A job's finish date is its start date plus its # of days minus
        // one (a 1-day job starts and finishes the same day). reqDays is
        // optional, so anything less than 1 is treated as a single day.
        // The recorded completed_date wins when the job has one
        // (paintops_job_finish_ts), the schedule is the fallback.
        $completed_text = paintops_fmt_date(paintops_job_finish_ts($row));
    }

    $view_url = esc_url(paintops_admin_url(['viewEid' => (int) $row->id]));

    // Day difference between the start date and today (naive local-date
    // math, round() guards DST boundaries), shared by the Request cards'
    // relative "Scheduled ..." line, the Active/Upcoming card stripe,
    // and the Starts/Started wording below.
    $start_day_diff = null;
    if ($has_start) {
        $pipe_today = current_time('Y-m-d');
        $pipe_parts = array_map('intval', explode('-', $pipe_today));
        $pipe_today_ts = mktime(0, 0, 0, $pipe_parts[1], $pipe_parts[2], $pipe_parts[0]);
        $pipe_start_ts = mktime(0, 0, 0, (int) $row->startMonth, (int) $row->startDay, (int) $row->startYear);
        $start_day_diff = (int) round(($pipe_start_ts - $pipe_today_ts) / DAY_IN_SECONDS);
    }

    // ONE stripe across the top of EVERY card (Mike 2026-07-23, round 2:
    // the date folded INTO the stripe, e.g. "Upcoming: Starts Tomorrow
    // Jul 24th", and the separate "Starts ..." meta line dropped). The
    // year only shows when it isn't this year; the full date stays as a
    // hover title. Colors: green = crew is (or should be) on it, blue =
    // ahead (upcoming job / scheduled visit), amber = a visit date that
    // slipped past, gray = completed / not scheduled.
    $pipe_short_date = '';
    if ($has_start) {
        $pipe_year_now = (int) date('Y', $pipe_today_ts);
        $pipe_short_date = date('M jS' . (((int) $row->startYear !== $pipe_year_now) ? ', Y' : ''), $pipe_start_ts);
    }

    $stripe_text  = '';
    $stripe_class = 'po-stripe-muted';
    $stripe_title = $start_text;
    $is_upcoming  = ($current_stage === 'active' && $start_day_diff !== null && $start_day_diff > 0);
    if ($current_stage === 'active') {
        if ($is_upcoming) {
            $stripe_text  = 'Upcoming: ' . ($start_day_diff === 1 ? 'Starts Tomorrow' : 'Starts in ' . $start_day_diff . ' Days') . ' ' . $pipe_short_date;
            $stripe_class = 'po-stripe-upcoming';
        } else {
            if ($start_day_diff === null) {
                $stripe_text = 'Active';
            } elseif ($start_day_diff === 0) {
                $stripe_text = 'Active: Started Today';
            } elseif ($start_day_diff === -1) {
                $stripe_text = 'Active: Started Yesterday ' . $pipe_short_date;
            } else {
                $stripe_text = 'Active: Started ' . abs($start_day_diff) . ' Days Ago ' . $pipe_short_date;
            }
            $stripe_class = 'po-stripe-active';
        }
    } elseif ($current_stage === 'quote') {
        if ($start_day_diff === null) {
            $stripe_text = 'Not Scheduled Yet';
        } elseif ($start_day_diff === 0) {
            $stripe_text  = 'Scheduled Today';
            $stripe_class = 'po-stripe-upcoming';
        } elseif ($start_day_diff === 1) {
            $stripe_text  = 'Scheduled Tomorrow ' . $pipe_short_date;
            $stripe_class = 'po-stripe-upcoming';
        } elseif ($start_day_diff > 1) {
            $stripe_text  = 'Scheduled in ' . $start_day_diff . ' Days ' . $pipe_short_date;
            $stripe_class = 'po-stripe-upcoming';
        } elseif ($start_day_diff === -1) {
            $stripe_text  = 'Scheduled Yesterday ' . $pipe_short_date;
            $stripe_class = 'po-stripe-overdue';
        } else {
            $stripe_text  = 'Scheduled ' . abs($start_day_diff) . ' Days Ago ' . $pipe_short_date;
            $stripe_class = 'po-stripe-overdue';
        }
    } else {
        // Completed column: the finish date (start + reqDays - 1, same
        // math as $completed_text above) in short form.
        if ($completed_text !== '') {
            $pipe_completed_ts = paintops_job_finish_ts($row);
            $stripe_text  = 'Completed ' . date('M jS' . (((int) date('Y', $pipe_completed_ts) !== (int) date('Y', $pipe_today_ts)) ? ', Y' : ''), $pipe_completed_ts);
            $stripe_title = $completed_text;
        } else {
            $stripe_text = 'Completed';
        }
    }
    $stripe_html = '<div class="paintops-pipeline-stripe ' . $stripe_class . '"' . ($stripe_title !== '' ? ' title="' . esc_attr($stripe_title) . '"' : '') . '>' . esc_html($stripe_text) . '</div>';

    // The record's own document word for the status pills (Mike
    // 2026-07-23: his pending BIDS read "Quote Created"), Quote /
    // Estimate / Bid via the same precedence the rest of the app uses.
    $card_doc_word = function_exists('paintops_quote_doc_word')
        ? ucfirst(paintops_quote_doc_word((int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote')))
        : 'Quote';

    // "Emailed Jul 20th &middot; Texted Jul 21st" glance line on request
    // cards (Mike 2026-07-23): latest quote_email / quote_text entries
    // from the communications log (emails logged on send since 1.0.1xx,
    // text-link taps logged as of this version, see
    // paintops_ajax_log_quote_text in paintops.php).
    $card_sent_line = '';
    if ($current_stage === 'quote') {
        $card_sends = $wpdb->get_results($wpdb->prepare(
            "SELECT comm_type, MAX(sent_at) AS last_at FROM %i
             WHERE job_id = %d AND comm_type IN ('quote_email', 'quote_text')
             GROUP BY comm_type", paintops_table('comm_log'), (int) $row->id));
        $card_send_parts = [];
        foreach ((array) $card_sends as $card_cs) {
            $card_cs_ts = strtotime((string) $card_cs->last_at);
            if ($card_cs_ts <= 0) {
                continue;
            }
            $card_send_parts[($card_cs->comm_type === 'quote_text') ? 1 : 0] =
                ((string) $card_cs->comm_type === 'quote_text' ? 'Texted ' : 'Emailed ') . date('M jS', $card_cs_ts);
        }
        ksort($card_send_parts);
        $card_sent_line = implode(' &middot; ', $card_send_parts);
    }

    ob_start();
    ?>
    <div class="paintops-pipeline-card">
        <?php // The whole upper card is ONE link to the job view (Mike
              // 2026-07-23): stripe, name, address, and category all
              // click through, replacing the old name link and the
              // footer "View Job" link. Actions menu, move buttons, and
              // the status pill stay OUTSIDE the link (nested
              // interactive elements are invalid HTML anyway). The
              // separate date meta line is gone, the stripe carries it. ?>
        <a class="paintops-pipeline-cardlink" href="<?php echo esc_url($view_url); ?>">
            <?php echo wp_kses($stripe_html, paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
            <div class="paintops-pipeline-card-title">
                <span translate="no" class="notranslate"><?php echo esc_html($name !== '' ? $name : 'Job #' . $row->id); ?></span><?php
                // Callback/Punch List/Add-On pill on board cards too (Mike
                // 2026-07-23), same badge as the job view header.
                echo wp_kses(function_exists('paintops_visit_type_badge_html') ? paintops_visit_type_badge_html((string) ($row->visit_type ?? 'original')) : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
            </div>
            <?php if ($address !== '') : ?>
                <div class="paintops-pipeline-card-meta notranslate" translate="no"><?php echo esc_html($address); ?></div>
            <?php endif; ?>
            <div class="paintops-pipeline-card-meta"><?php echo esc_html($cat_name); ?></div>
            <?php if ($card_sent_line !== '') : ?>
                <div class="paintops-pipeline-card-meta" style="color:#1a7a43;"><?php echo wp_kses($card_sent_line, paintops_kses_allowed_html(), paintops_kses_protocols()); ?></div>
            <?php endif; ?>
        </a>
        <div class="paintops-pipeline-card-body">
            <?php echo wp_kses(function_exists('paintops_render_job_actions_menu') ? paintops_render_job_actions_menu($row, 'pipeline-actions-' . (int) $row->id) : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>

            <div class="paintops-pipeline-card-actions">
                <?php foreach (paintops_pipeline_move_targets($current_stage) as $target => $label) : ?>
                    <form method="post" style="display:inline;">
                        <?php paintops_nonce_field('paintops_pipeline_move_action', 'paintops_pipeline_nonce'); ?>
                        <input type="hidden" name="job_id" value="<?php echo esc_attr((string) $row->id); ?>">
                        <input type="hidden" name="target_stage" value="<?php echo esc_attr($target); ?>">
                        <button type="submit" name="paintops_pipeline_move" value="1" class="paintops-btn paintops-btn-secondary"><?php echo esc_html($label); ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>

        <?php
        // Card footer: an optional status pill on the left and a subtle "View
        // Job" link on the right. Keeping the pill here rather than in the body
        // means every card body holds the same lines, so the footers (and the
        // View Job link) line up across the three columns instead of one card
        // sitting a row higher than another.
        $tag_html = '';
        if ($current_stage === 'quote') {
            // Quote workflow status pill. A quote should never sit on the board
            // with no status, so it always resolves to one of:
            //   Quote already sent (latest estimate exists):
            //     - accepted            -> green "Quote Accepted"
            //     - sent <= 3 days ago  -> green "Quote Created"
            //     - sent  > 3 days ago  -> red   "Quote Pending" (needs a nudge)
            //   No quote sent yet, keyed off the scheduled visit date:
            //     - visit today/future  -> green "Pending Visit"
            //     - visit already past  -> red "Write a Quote" link (create page)
            //     - no scheduled visit  -> no pill
            // Everyone who can see the Board can create quotes, so the Write a
            // Quote link needs no extra gate; the create page checks again.
            $est = $wpdb->get_row($wpdb->prepare(
                "SELECT accepted, createdOn FROM %i WHERE jobID = %d ORDER BY estID DESC LIMIT 1", paintops_table('estimates'), (int) $row->id));
            if ($est) {
                if ((int) $est->accepted === 1) {
                    $tag_html = '<span class="paintops-pipeline-tag po-tag-pending">' . esc_html($card_doc_word) . ' Accepted</span>';
                } else {
                    $now        = function_exists('current_time') ? current_time('timestamp') : time();
                    $created_ts = !empty($est->createdOn) ? strtotime((string) $est->createdOn) : 0;
                    $is_fresh   = $created_ts > 0 && $created_ts >= ($now - 3 * DAY_IN_SECONDS);
                    if ($is_fresh) {
                        $tag_html = '<span class="paintops-pipeline-tag po-tag-pending">' . esc_html($card_doc_word) . ' Created</span>';
                    } else {
                        $tag_html = '<span class="paintops-pipeline-tag po-tag-due">' . esc_html($card_doc_word) . ' Pending</span>';
                    }
                }
            } elseif ($has_start) {
                $visit_date = sprintf('%04d-%02d-%02d', (int) $row->startYear, (int) $row->startMonth, (int) $row->startDay);
                $today = current_time('Y-m-d');
                if ($visit_date >= $today) {
                    $tag_html = '<span class="paintops-pipeline-tag po-tag-pending">Pending Visit</span>';
                } else {
                    $write_url = esc_url(paintops_admin_url(['estimates' => 1, 'csaction' => 'create', 'jobID' => (int) $row->id]));
                    $tag_html = '<a class="paintops-pipeline-tag po-tag-due paintops-pipeline-tag-link" href="' . $write_url . '">Write a ' . esc_html($card_doc_word) . '</a>';
                }
            }
        } elseif (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()
            && function_exists('paintops_job_financial_summary')) {
            // Balance/paid tag: active or completed jobs only (a quote has no
            // balance yet), and only for users who can view financials (it
            // exposes a dollar amount). Uses the canonical remaining_balance.
            $card_fin     = paintops_job_financial_summary((int) $row->id);
            $card_gross   = (float) ($card_fin['gross'] ?? 0);
            $card_balance = (float) ($card_fin['remaining_balance'] ?? 0);
            $card_cur     = function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$';
            if ($card_gross > 0) {
                if ($card_balance > 0.005) {
                    // An UPCOMING job's balance isn't due yet (Mike
                    // 2026-07-23: the red pill on a not-yet-started job
                    // with no deposit required read like an invoice or
                    // payment reminder needed to go out). The stripe
                    // already says Upcoming; the pill stays quiet until
                    // work actually starts. Paid-in-full still shows,
                    // money in hand is good news at any stage.
                    if (!$is_upcoming) {
                        $tag_html = '<span class="paintops-pipeline-tag po-tag-due">' . paintops_nt(esc_html($card_cur . number_format($card_balance, 2))) . ' Balance Due</span>';
                    }
                } elseif (!empty($card_fin['overpaid'])) {
                    // Checked before the paid pill, which would otherwise
                    // claim this job is settled while the owner is holding
                    // money that is not theirs.
                    $tag_html = '<span class="paintops-pipeline-tag po-tag-due">Overpaid ' . paintops_nt(esc_html($card_cur . number_format((float) $card_fin['overpaid_amount'], 2))) . '</span>';
                } else {
                    $tag_html = '<span class="paintops-pipeline-tag po-tag-paid">Paid in full</span>';
                }
            }
        }
        ?>
        <?php if ($tag_html !== '') : ?>
        <div class="paintops-pipeline-foot">
            <span class="paintops-pipeline-foot-tag"><?php echo wp_kses($tag_html, paintops_kses_allowed_html(), paintops_kses_protocols()); ?></span>
        </div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Render the full pipeline board.
 */
function paintops_render_job_pipeline(): string {
    if (!paintops_user_can_manage()) {
        return '<p>You do not have permission to view the pipeline.</p>';
    }

    paintops_handle_pipeline_action();
    $po_pipe_notice = paintops_render_pipeline_notice_block();

    global $wpdb;
    $jobs_table = paintops_table('jobs');

    // WHERE/ORDER fragments below are fixed literals defined in this file,
    // never derived from request input, so building the query strings this
    // way (rather than through $wpdb->prepare(), which can't parameterize
    // column/clause fragments anyway) is safe.
    // A "Not Won" quote (not_won = 1) is a lost lead: it drops off every column
    // of the board (the record stays in the main job list and win-rate stats).
    // Ordering is by REAL dates, not row ids (Mike 2026-07-23: importing
    // old quotes/jobs gave them the newest ids, which scrambled the board).
    // Requests: newest lead first (created_on). Active: next-up first, the
    // soonest scheduled start at the top, undated jobs sink to the bottom
    // (the CASE guard, zero/garbage start parts would otherwise sort first
    // ascending). Completed: most recently WORKED first, by the scheduled
    // date rather than updated_on, an old job imported today is still an
    // old job, not the latest completion.
    $columns = [
        'quote' => [
            'label' => 'Requests',
            'where' => 'jobType = 1 AND completed != 1 AND not_won != 1',
            'order' => 'created_on DESC, id DESC',
        ],
        'active' => [
            'label' => 'Active Jobs',
            'where' => 'jobType = 2 AND completed != 1 AND not_won != 1',
            'order' => 'CASE WHEN startYear > 2000 THEN 0 ELSE 1 END ASC, startYear ASC, startMonth ASC, startDay ASC, id ASC',
        ],
        'completed' => [
            'label' => 'Completed',
            'where' => 'completed = 1 AND not_won != 1',
            'order' => 'CASE WHEN startYear > 2000 THEN 0 ELSE 1 END ASC, startYear DESC, startMonth DESC, startDay DESC, id DESC',
        ],
    ];

    // 50 (was 25, Mike 2026-07-23): with the per-column show-more
    // drawers below, a busy shop's overflow now collapses instead of
    // silently falling off; past 50 the search note still applies.
    $per_column_limit = 50;

    ob_start();
    ?>
    <?php paintops_enqueue_style('job-pipeline-board'); ?>
    <?php if ($po_pipe_notice !== '') : ?>
        <?php echo wp_kses($po_pipe_notice, paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
    <?php endif; ?>
    <?php
    /*
     * The board's own search box was REMOVED 2026-09-14. It duplicated the
     * main job search bar, which now renders on every layout (see
     * paintops_render_app_nav() for the classic row and
     * paintops_render_shell_topbar() for the sidebar one). Nothing replaces
     * it here on purpose: two search boxes on one screen was the complaint.
     */
    ?>
    <?php // NO OUTER CARD AROUND THE BOARD (Mike 2026-09-20: "remove the
          // main white job board background/container? This adds too many
          // layers.").
          //
          // It used to sit in a .cs-financial-box, which made the screen three
          // surfaces deep: a white card, holding three tinted columns, each
          // holding white job cards. The columns already read as a group
          // because they are a row of equal panels; the card around them was
          // adding a boundary that carried no information. The rows view has
          // never had one, and its sections sit straight on the page.
          //
          // The "Job Board" label stays and now renders as the plain
          // .job-form-section label, the same treatment "ACTIVE JOBS" and
          // "UPCOMING" get in the rows view, so the two views name their
          // sections the same way. DO NOT PUT A CARD BACK AROUND THIS. ?>
        <div class="job-form-section" style="margin-bottom:12px;">
            <span>Job Board</span>
        </div>
        <div class="paintops-pipeline-board">
            <?php
            $board_today = function_exists('current_time') ? current_time('Y-m-d') : date('Y-m-d');
            $board_now = function_exists('current_time') ? current_time('timestamp') : time();
            $board_can_fin = function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()
                && function_exists('paintops_job_financial_summary');
            $board_cur = function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$';
            foreach ($columns as $stage => $config) :
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- where/order fragments are fixed literals from the $columns config above, never request input
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE {$config['where']} ORDER BY {$config['order']} LIMIT %d", $jobs_table, $per_column_limit));
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- where fragment is a fixed literal from the $columns config above, never request input
                $total = (int) $wpdb->get_var( $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$config['where']}", $jobs_table) );

                // Column glance line (Mike 2026-07-23: read the whole board
                // before scrolling a card) + needs-attention ordering for
                // Requests. Dollar figures only for financial viewers.
                $col_meta_parts = [];
                if ($stage === 'quote' && $rows) {
                    // ONE query for every request's latest estimate (the
                    // same state the card pills read row-by-row), so the
                    // urgency sort and the glance counts don't add a
                    // per-row query here.
                    $rq_ids = array_map(static function ($r) { return (int) $r->id; }, $rows);
                    $rq_in  = implode(',', array_map('intval', $rq_ids));
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list is intval-cast ids imploded in this function, never raw input
                    $rq_est_rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT e.jobID, e.accepted, e.createdOn
                         FROM %i e
                         INNER JOIN (SELECT jobID, MAX(estID) AS mx FROM %i GROUP BY jobID) m ON m.mx = e.estID
                         WHERE e.jobID IN ({$rq_in})", paintops_table('estimates'), paintops_table('estimates')) );
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $rq_latest = [];
                    foreach ((array) $rq_est_rows as $rq_e) {
                        $rq_latest[(int) $rq_e->jobID] = $rq_e;
                    }
                    // Urgency tiers (Mike 2026-07-23: an overdue visit was
                    // buried under fresh leads): 0 = visit date slipped
                    // with no quote written yet, 1 = quote sent > 3 days
                    // ago and still unaccepted (the red Quote Pending
                    // pill), 2 = everything else. Newest-first preserved
                    // WITHIN each tier via the original index.
                    $rq_overdue = 0;
                    $rq_pending = 0;
                    foreach ($rows as $rq_i => $rq_row) {
                        $rq_dated = ((int) $rq_row->startYear) > 2000;
                        $rq_start = $rq_dated ? sprintf('%04d-%02d-%02d', (int) $rq_row->startYear, (int) $rq_row->startMonth, (int) $rq_row->startDay) : '';
                        $rq_est   = $rq_latest[(int) $rq_row->id] ?? null;
                        $rq_tier  = 2;
                        if ($rq_est) {
                            $rq_created = !empty($rq_est->createdOn) ? strtotime((string) $rq_est->createdOn) : 0;
                            if ((int) $rq_est->accepted !== 1 && $rq_created > 0 && $rq_created < ($board_now - 3 * DAY_IN_SECONDS)) {
                                $rq_tier = 1;
                                $rq_pending++;
                            }
                        } elseif ($rq_dated && $rq_start < $board_today) {
                            $rq_tier = 0;
                            $rq_overdue++;
                        }
                        $rq_row->paintops_rq_tier = $rq_tier;
                        $rq_row->paintops_rq_idx  = $rq_i;
                    }
                    usort($rows, static function ($a, $b) {
                        return ($a->paintops_rq_tier <=> $b->paintops_rq_tier) ?: ($a->paintops_rq_idx <=> $b->paintops_rq_idx);
                    });
                    if ($rq_overdue > 0) {
                        $col_meta_parts[] = $rq_overdue . ' overdue visit' . ($rq_overdue === 1 ? '' : 's');
                    }
                    if ($rq_pending > 0) {
                        $col_meta_parts[] = $rq_pending . ' quote' . ($rq_pending === 1 ? '' : 's') . ' pending';
                    }
                } elseif ($stage === 'active' && $rows) {
                    $ac_upcoming = 0;
                    $ac_outstanding = 0.0;
                    foreach ($rows as $ac_row) {
                        $ac_dated = ((int) $ac_row->startYear) > 2000;
                        $ac_start = $ac_dated ? sprintf('%04d-%02d-%02d', (int) $ac_row->startYear, (int) $ac_row->startMonth, (int) $ac_row->startDay) : '';
                        if ($ac_dated && $ac_start > $board_today) {
                            $ac_upcoming++;
                        } elseif ($board_can_fin) {
                            // Outstanding = started jobs only, matching the
                            // card pill's "nothing is due before work
                            // starts" rule from 1.0.197.
                            //
                            // Through paintops_job_balance_owed(), which is the
                            // one rule the Outstanding Balances panel and the
                            // Needs Your Attention scan follow as well. This
                            // loop used to ask the summary directly and so
                            // counted rows those two skip; see that function
                            // for the two kinds and why they do not belong in
                            // a total.
                            $ac_outstanding += paintops_job_balance_owed((int) $ac_row->id, $ac_row);
                        }
                    }
                    if ($ac_upcoming > 0) {
                        $col_meta_parts[] = $ac_upcoming . ' upcoming';
                    }
                    if ($ac_outstanding > 0.005) {
                        $col_meta_parts[] = esc_html($board_cur . number_format($ac_outstanding, 2)) . ' outstanding';
                    }
                } elseif ($stage === 'completed' && $rows && $board_can_fin) {
                    // Chasing money is this column's main action; counts
                    // cover the fetched rows (up to the column limit).
                    $cp_unpaid = 0;
                    $cp_outstanding = 0.0;
                    foreach ($rows as $cp_row) {
                        // Same one rule as the money panels. This column's
                        // WHERE is `completed = 1 AND not_won != 1`, with no
                        // jobType and no exclude_from_reports filter, so
                        // asking the summary directly counted a request that
                        // had been marked completed and a job flagged out of
                        // reports, neither of which the panels count. That is
                        // how the board could say "1 unpaid, $400.00
                        // outstanding" while Outstanding Balances said nobody
                        // owed anything.
                        $cp_owed = paintops_job_balance_owed((int) $cp_row->id, $cp_row);
                        if ($cp_owed > 0) {
                            $cp_unpaid++;
                            $cp_outstanding += $cp_owed;
                        }
                    }
                    if ($cp_unpaid > 0) {
                        $col_meta_parts[] = $cp_unpaid . ' unpaid &middot; ' . esc_html(function_exists('paintops_money_tidy') ? paintops_money_tidy((float) $cp_outstanding, $board_cur) : $board_cur . number_format($cp_outstanding, 2)) . ' outstanding';
                    }
                }
                $col_meta = implode(' &middot; ', $col_meta_parts);
            ?>
                <details class="paintops-pipeline-column paintops-pipeline-column-<?php echo esc_attr($stage); ?>" open>
                    <summary>
                        <h3><?php echo esc_html($config['label']); ?> <span class="paintops-pipeline-count"><?php echo esc_html((string) $total); ?></span></h3>
                        <?php // Always rendered, empty or not (Mike 2026-07-23:
                              // "3 upcoming" pushed one column's cards down);
                              // the fixed-height slot keeps the three columns'
                              // first cards on the same line. ?>
                        <span class="paintops-pipeline-colmeta"><?php echo wp_kses($col_meta !== '' ? $col_meta : '&nbsp;', paintops_kses_allowed_html(), paintops_kses_protocols()); ?></span>
                    </summary>
                    <?php if (empty($rows)) : ?>
                        <?php // Teaching empty states (Mike 2026-07-23), not "Nothing here". ?>
                        <?php // The "+ New Request" button that used to sit here
                              // is gone (Mike 2026-09-20). 1.2.038 put a "New
                              // Job" button at the top of this same page,
                              // pointing at the same newJob=1 screen, so this
                              // was the identical action offered twice within
                              // one scroll. It was also the UNGATED copy: the
                              // top button checks paintops_user_can_manage() /
                              // paintops_user_can_create_job(), this one checked
                              // nothing, so a crew member who cannot create a
                              // job was shown a button to create one. Removing
                              // it fixes both. The row view never had it, which
                              // is why only the board looked wrong.
                              // Keep the teaching sentence: all three columns
                              // say what lands in them (Mike 2026-07-23). ?>
                        <?php if ($stage === 'quote') : ?>
                            <p style="color:#777;">No open requests. New requests and quotes start here, and move on once one is won.</p>
                        <?php elseif ($stage === 'active') : ?>
                            <p style="color:#777;">No active jobs yet. Mark a request as Job (or win a quote) and it lands here.</p>
                        <?php else : ?>
                            <p style="color:#777;">Completed jobs will show up here.</p>
                        <?php endif; ?>
                    <?php else : ?>
                        <?php
                        // Every column collapses its tail behind a drawer of
                        // the SAME cards (Completed since 2026-07-22; Requests
                        // and Active since 2026-07-23, replacing the silent
                        // fetch-limit cutoff): the working set stays visible,
                        // the long tail is one tap away.
                        $stage_visible_cap = ['quote' => 8, 'active' => 8, 'completed' => 3][$stage];
                        $stage_drawer_label = [
                            'quote' => 'Show more requests',
                            'active' => 'Show more scheduled jobs',
                            'completed' => 'Show older completed jobs',
                        ][$stage];
                        $visible_rows = $rows;
                        $older_rows = [];
                        if (count($rows) > $stage_visible_cap) {
                            $visible_rows = array_slice($rows, 0, $stage_visible_cap);
                            $older_rows = array_slice($rows, $stage_visible_cap);
                        }
                        ?>
                        <?php foreach ($visible_rows as $row) : ?>
                            <?php echo wp_kses(paintops_render_pipeline_card($row, $stage), paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                        <?php endforeach; ?>
                        <?php if (!empty($older_rows)) : ?>
                            <details class="paintops-pipeline-older">
                                <summary><?php echo esc_html($stage_drawer_label); ?> (<?php echo esc_html((string) max(0, $total - count($visible_rows))); ?>)</summary>
                                <div style="margin-top:10px;">
                                    <?php foreach ($older_rows as $row) : ?>
                                        <?php echo wp_kses(paintops_render_pipeline_card($row, $stage), paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                                    <?php endforeach; ?>
                                    <?php if ($total > $per_column_limit) : ?>
                                        <p style="color:#777;font-size:12px;">+ <?php echo esc_html((string) ($total - $per_column_limit)); ?> more still not shown here, use Search above to find any job.</p>
                                    <?php endif; ?>
                                </div>
                            </details>
                        <?php elseif ($total > $per_column_limit) : ?>
                            <p style="color:#777;font-size:12px;">+ <?php echo esc_html((string) ($total - $per_column_limit)); ?> more not shown, use Search above to find any job.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </div>
        <?php paintops_enqueue_script('job-pipeline-board'); ?>

        <?php // Calendar hand-off (Mike 2026-07-23): the board answers
              // "what state is everything in", the calendar answers
              // "when", so a one-line pointer under the columns closes
              // the loop when coordinating dates. ?>
        <p style="margin:14px 2px 0;font-size:13px;color:var(--po-text-muted,#667581);">
            Coordinating dates? <a href="<?php echo esc_url(paintops_admin_url(['calendar' => 1])); ?>" style="font-weight:600;">Open the Calendar</a> to see these jobs laid out on real days.
        </p>

        <?php // The Not Won drawer moved into its own function so the rows
              // view can render it too (2026-09-20). Same markup, one copy.
              echo wp_kses(paintops_render_not_won_drawer(), paintops_kses_allowed_html(), paintops_kses_protocols()); ?>

    <?php
    return ob_get_clean();
}

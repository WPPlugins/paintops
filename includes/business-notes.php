<?php
/**
 * Business Notes (2026-09-10, Mike): a simple business notebook for
 * reminders, vendor account numbers, insurance renewal dates, anything
 * worth keeping. New note, edit in place, delete. Ships on Free and Pro.
 *
 * Routed at ?notes=1 (see paintops_fetch_csjobs() dispatch in
 * manage-jobs.php). Staff/owner only (paintops_user_can_manage()); it is
 * not a worker-facing screen.
 *
 * Also carries "Add a Note to a Job" (Mike 2026-10-02): an accordion above
 * the notebook that writes a text entry onto a chosen job's Notes & Photos
 * log, because a note jotted in a hurry is usually about a job.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) { exit; }

global $wpdb;

$po_notes_can = function_exists('paintops_user_can_manage') && paintops_user_can_manage();
if (!$po_notes_can) {
    echo '<div class="cs-financial-box"><p>You do not have permission to view business notes.</p></div>';
    return;
}

$po_notes_table = paintops_table('business_notes');
$po_notes_notice = '';

// ---- Handle: add a note ----------------------------------------------------
if (isset($_POST['paintops_add_note'])
    && wp_verify_nonce($_POST['paintops_note_nonce'] ?? '', 'paintops_note_add')
    && (!function_exists('paintops_once_check') || paintops_once_check())) {
    $n_title = sanitize_text_field(wp_unslash($_POST['note_title'] ?? ''));
    $n_body  = sanitize_textarea_field(wp_unslash($_POST['note_body'] ?? ''));
    if ($n_title === '' && $n_body === '') {
        $po_notes_notice = '<div class="paintops-notice is-error">Add a title or some text before saving.</div>';
    } else {
        $wpdb->insert($po_notes_table, [
            'title'      => $n_title !== '' ? $n_title : 'Untitled note',
            'body'       => $n_body,
            'created_by' => get_current_user_id(),
            'created_on' => current_time('mysql'),
            'updated_on' => current_time('mysql'),
        ], ['%s', '%s', '%d', '%s', '%s']);
        $po_notes_notice = '<div class="paintops-notice is-success">Note saved.</div>';
    }
}

// ---- Handle: add a note to a JOB's log (Mike 2026-10-02) ------------------
// Business Notes is a main menu item and the place a busy owner opens to jot
// something down, and in a hurry the something is usually about a job. This
// writes a text entry onto that job's Notes & Photos log (the same row the
// job's own composer writes, via paintops_add_job_text_note()), so the note
// lands where the crew and the job page will see it, not in the business
// notebook where it would need moving later.
$po_jobnote_notice = '';
$po_jobnote_open   = false;
$po_jobnote_job    = 0;
$po_jobnote_text   = '';
if (isset($_POST['paintops_add_job_note_here'])
    && wp_verify_nonce($_POST['paintops_jobnote_nonce'] ?? '', 'paintops_jobnote_add')
    && (!function_exists('paintops_once_check') || paintops_once_check())) {
    $po_jobnote_open = true;
    $po_jobnote_job  = (int) ($_POST['jobnote_job_id'] ?? 0);
    $po_jobnote_text = sanitize_textarea_field(wp_unslash($_POST['jobnote_text'] ?? ''));
    $po_jobnote_row  = $po_jobnote_job > 0
        ? $wpdb->get_row($wpdb->prepare("SELECT id, custFirst, custLast, jobTitle FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $po_jobnote_job))
        : null;
    if (!$po_jobnote_row) {
        $po_jobnote_notice = '<div class="paintops-notice is-error">Pick the job this note belongs to.</div>';
    } elseif (trim($po_jobnote_text) === '') {
        $po_jobnote_notice = '<div class="paintops-notice is-error">Write the note before saving.</div>';
    } elseif (!function_exists('paintops_add_job_text_note')) {
        $po_jobnote_notice = '<div class="paintops-notice is-error">Job notes are not available on this install.</div>';
    } else {
        $po_jobnote_res = paintops_add_job_text_note($po_jobnote_job, $po_jobnote_text);
        if (is_wp_error($po_jobnote_res)) {
            $po_jobnote_notice = '<div class="paintops-notice is-error">' . esc_html($po_jobnote_res->get_error_message()) . '</div>';
        } else {
            $po_jobnote_who  = trim((string) $po_jobnote_row->custFirst . ' ' . (string) $po_jobnote_row->custLast);
            $po_jobnote_link = paintops_href(['jobPhotos' => $po_jobnote_job]);
            $po_jobnote_notice = '<div class="paintops-notice is-success">Note added to job #' . (int) $po_jobnote_job . ($po_jobnote_who !== '' ? ', ' . esc_html($po_jobnote_who) : '') . '. <a href="' . esc_url($po_jobnote_link) . '">Open its Notes &amp; Photos</a></div>';
            $po_jobnote_text = '';
            // Keep the job selected: a second note in a row is usually about
            // the same job.
        }
    }
}

// Open requests and jobs for the picker: newest first, completed and not-won
// left out (a note on a finished job belongs on the job page itself), the
// label shaped like the Jobs page so it reads at a glance.
$po_jobnote_choices = $wpdb->get_results($wpdb->prepare(
    "SELECT id, custFirst, custLast, jobTitle, jobType FROM %i WHERE not_won != 1 AND completed != 1 ORDER BY id DESC LIMIT 150",
    paintops_table('jobs')));
$po_jobnote_choices = is_array($po_jobnote_choices) ? $po_jobnote_choices : [];

// ---- Handle: update (edit) a note ------------------------------------------
if (isset($_POST['paintops_update_note'])) {
    $n_id = (int) $_POST['paintops_update_note'];
    if ($n_id > 0 && wp_verify_nonce($_POST['paintops_note_edit_nonce'] ?? '', 'paintops_note_edit_' . $n_id)) {
        $n_title = sanitize_text_field(wp_unslash($_POST['note_title'] ?? ''));
        $n_body  = sanitize_textarea_field(wp_unslash($_POST['note_body'] ?? ''));
        if ($n_title === '' && $n_body === '') {
            $po_notes_notice = '<div class="paintops-notice is-error">Add a title or some text before saving.</div>';
        } else {
            $wpdb->update($po_notes_table, [
                'title'      => $n_title !== '' ? $n_title : 'Untitled note',
                'body'       => $n_body,
                'updated_on' => current_time('mysql'),
            ], ['id' => $n_id], ['%s', '%s', '%s'], ['%d']);
            $po_notes_notice = '<div class="paintops-notice is-success">Note updated.</div>';
        }
    }
}

// ---- Handle: delete a note -------------------------------------------------
// POST, not a nonce'd link: see paintops_post_action_button() for why a GET
// that deletes loses its own confirmation to the service worker.
$n_del = paintops_post_action_id('paintops_delete_note', 'paintops_note_del_');
if ($n_del > 0) {
    $wpdb->delete($po_notes_table, ['id' => $n_del], ['%d']);
    $po_notes_notice = '<div class="paintops-notice is-success">Note deleted.</div>';
}

// ---- Data ------------------------------------------------------------------
$po_notes_rows = $wpdb->get_results("SELECT id, title, body, updated_on, created_on FROM {$po_notes_table} ORDER BY pinned DESC, COALESCE(updated_on, created_on) DESC, id DESC");
$po_notes_rows = is_array($po_notes_rows) ? $po_notes_rows : [];
$po_note_edit_id = (int) ($_GET['editNote'] ?? 0);
$po_notes_add_open = isset($_POST['paintops_add_note']) && strpos($po_notes_notice, 'is-error') !== false;

$po_note_date = function ($row) {
    $ts = !empty($row->updated_on) ? $row->updated_on : ($row->created_on ?? '');
    return $ts ? paintops_fmt_date(strtotime((string) $ts)) : '';
};
?>
<div class="cs-financial-box">
    <?php echo wp_kses($po_notes_notice, paintops_kses_allowed_html(), paintops_kses_protocols()); ?>

    <p class="description" style="margin-top:0;">A simple place for business notes: reminders, vendor account numbers, insurance renewal dates, anything you want to keep. Available on Free and Pro.</p>

    <?php echo wp_kses($po_jobnote_notice, paintops_kses_allowed_html(), paintops_kses_protocols()); ?>

    <details class="cs-fin-acc" id="poJobNoteAcc" style="margin:0 0 12px;"<?php echo $po_jobnote_open ? ' open' : ''; ?>>
        <summary><span class="cs-fin-acc-title" style="font-size:14.5px;">Add a Note to a Job</span></summary>
        <div class="cs-fin-acc-body">
            <p class="description" style="margin:0 0 10px;">Jot something onto a job's Notes &amp; Photos log without leaving this page. It is stamped with the time and your name, the same as a note added on the job itself.</p>
            <?php if (empty($po_jobnote_choices)) : ?>
                <p style="margin:0;color:var(--po-text-muted,#777);">No open requests or jobs to add a note to.</p>
            <?php else : ?>
            <form method="post" style="margin:0;">
                <?php paintops_nonce_field('paintops_jobnote_add', 'paintops_jobnote_nonce'); ?>
                <?php echo wp_kses(function_exists('paintops_once_field') ? paintops_once_field() : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                <p style="margin:0 0 10px;">
                    <label for="poJobNoteJob" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Job</label>
                    <select name="jobnote_job_id" id="poJobNoteJob" translate="no" class="notranslate" style="width:100%;max-width:520px;box-sizing:border-box;">
                        <option value="0">Pick a request or job...</option>
                        <?php foreach ($po_jobnote_choices as $jc) :
                            $jc_name  = trim((string) $jc->custFirst . ' ' . (string) $jc->custLast);
                            $jc_title = trim((string) $jc->jobTitle);
                            $jc_label = '#' . (int) $jc->id . ' ' . ($jc_name !== '' ? $jc_name : 'Customer') . ($jc_title !== '' ? ', ' . $jc_title : '') . ((int) $jc->jobType === 2 ? ' (job)' : ' (request)');
                        ?>
                            <option value="<?php echo esc_attr((string) (int) $jc->id); ?>"<?php selected($po_jobnote_job, (int) $jc->id); ?>><?php echo esc_html($jc_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p style="margin:0 0 12px;">
                    <label for="poJobNoteText" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Note</label>
                    <textarea name="jobnote_text" id="poJobNoteText" rows="3" placeholder="What happened, or what to remember about this job" style="width:100%;max-width:640px;box-sizing:border-box;"><?php echo esc_textarea($po_jobnote_text); ?></textarea>
                </p>
                <p style="margin:0;"><button type="submit" name="paintops_add_job_note_here" value="1" class="paintops-btn paintops-btn-primary">Add to Job Log</button></p>
            </form>
            <?php endif; ?>
        </div>
    </details>

    <details class="cs-fin-acc" style="margin:0 0 18px;"<?php echo $po_notes_add_open ? ' open' : ''; ?>>
        <summary><span class="cs-fin-acc-title" style="font-size:14.5px;">New Note</span></summary>
        <div class="cs-fin-acc-body">
            <form method="post" style="margin:0;">
                <?php paintops_nonce_field('paintops_note_add', 'paintops_note_nonce'); ?>
                <?php echo wp_kses(function_exists('paintops_once_field') ? paintops_once_field() : '', paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                <p style="margin:0 0 10px;">
                    <label for="poNoteTitleNew" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Title</label>
                    <input type="text" name="note_title" id="poNoteTitleNew" placeholder="Short title" style="width:100%;max-width:520px;box-sizing:border-box;">
                </p>
                <p style="margin:0 0 12px;">
                    <label for="poNoteBodyNew" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Note</label>
                    <textarea name="note_body" id="poNoteBodyNew" rows="4" placeholder="Write your note here" style="width:100%;max-width:640px;box-sizing:border-box;"></textarea>
                </p>
                <p style="margin:0;"><button type="submit" name="paintops_add_note" value="1" class="paintops-btn paintops-btn-primary">Save Note</button></p>
            </form>
        </div>
    </details>

    <?php if (empty($po_notes_rows)) : ?>
        <p style="color:var(--po-text-muted,#777);">No notes yet. Use <strong>New Note</strong> above to add your first one.</p>
    <?php else : ?>
        <div class="paintops-notes-list" style="display:flex;flex-direction:column;gap:12px;">
            <?php foreach ($po_notes_rows as $r) :
                $r_id = (int) $r->id;
                $is_editing = ($po_note_edit_id === $r_id);
                $edit_url = paintops_href(['notes' => 1, 'editNote' => $r_id]);
                $del_btn  = paintops_post_action_button([
                    'action'  => 'paintops_delete_note',
                    'value'   => $r_id,
                    'nonce'   => 'paintops_note_del_' . $r_id,
                    'label'   => 'Delete',
                    'confirm' => 'Delete this note?',
                    'url'     => paintops_href(['notes' => 1]),
                ]);
                $cancel_url = paintops_href(['notes' => 1]);
            ?>
                <div class="cs-fin-section" style="padding:14px 16px;">
                    <?php if ($is_editing) : ?>
                        <form method="post" action="<?php echo esc_url(remove_query_arg('editNote')); ?>" style="margin:0;">
                            <?php paintops_nonce_field('paintops_note_edit_' . $r_id, 'paintops_note_edit_nonce'); ?>
                            <p style="margin:0 0 10px;">
                                <label for="<?php echo esc_attr('poNoteTitle' . $r_id); ?>" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Title</label>
                                <input type="text" name="note_title" id="<?php echo esc_attr('poNoteTitle' . $r_id); ?>" value="<?php echo esc_attr((string) $r->title); ?>" style="width:100%;max-width:520px;box-sizing:border-box;">
                            </p>
                            <p style="margin:0 0 12px;">
                                <label for="<?php echo esc_attr('poNoteBody' . $r_id); ?>" style="font-size:13px;font-weight:600;display:block;margin-bottom:4px;">Note</label>
                                <textarea name="note_body" id="<?php echo esc_attr('poNoteBody' . $r_id); ?>" rows="5" style="width:100%;max-width:640px;box-sizing:border-box;"><?php echo esc_textarea((string) $r->body); ?></textarea>
                            </p>
                            <p style="margin:0;">
                                <button type="submit" name="paintops_update_note" value="<?php echo esc_attr((string) $r_id); ?>" class="paintops-btn paintops-btn-primary">Save changes</button>
                                <a href="<?php echo esc_url($cancel_url); ?>" class="paintops-btn paintops-btn-secondary" style="margin-left:8px;">Cancel</a>
                            </p>
                        </form>
                    <?php else : ?>
                        <div style="display:flex;gap:12px;align-items:flex-start;">
                            <div style="flex:1;min-width:0;">
                                <div style="font-weight:700;font-size:15px;"><?php echo esc_html((string) $r->title); ?></div>
                                <?php if (trim((string) $r->body) !== '') : ?>
                                    <div style="margin:5px 0 6px;color:#48505b;font-size:13.5px;white-space:pre-wrap;"><?php echo esc_html((string) $r->body); ?></div>
                                <?php endif; ?>
                                <div style="color:var(--po-text-muted,#8a929c);font-size:11.5px;">Updated <?php echo esc_html($po_note_date($r)); ?></div>
                            </div>
                            <div style="white-space:nowrap;flex:none;">
                                <a href="<?php echo esc_url($edit_url); ?>" style="color:var(--po-accent,#4682B4);font-weight:600;">Edit</a>
                                <span style="color:#ccc;">&middot;</span>
                                <?php echo wp_kses($del_btn, paintops_kses_allowed_html(), paintops_kses_protocols()); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

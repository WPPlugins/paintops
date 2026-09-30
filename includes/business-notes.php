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

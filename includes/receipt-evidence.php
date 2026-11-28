<?php
/**
 * ---------------------------------------------------------------------
 * SUPPORTING DOCUMENTS ON A RECEIPT
 * ---------------------------------------------------------------------
 *
 * WHAT THIS IS FOR. A receipt often does not explain itself. A big-box
 * store prints a reference number and the itemized detail lives on a
 * separate order page. A card statement line proves a payment a faded
 * thermal receipt no longer can. A warranty belongs with the purchase it
 * covers. This lets any saved expense carry those extra files beside its
 * primary receipt, each with an optional label saying what it shows.
 *
 * Nothing here is analysis. No AI reads these files, no total is derived
 * from them, no report counts them. They are stored exactly as captured
 * and handed back exactly as stored, which is the whole point of
 * evidence.
 *
 * ---------------------------------------------------------------------
 * WHY THESE FILES ARE NOT IN THE MEDIA LIBRARY
 * ---------------------------------------------------------------------
 *
 * Every receipt photo PaintClarity has ever stored goes through
 * wp_insert_attachment(), which means it sits in wp-content/uploads/ and
 * is readable by anyone who knows or guesses the URL. No login, no
 * capability check, no referrer test. That is how WordPress uploads work.
 *
 * Supporting documents are exactly the files where that matters most.
 * The three examples above include a bank statement line, and a statement
 * line at a public URL is a worse leak than a photo of a paint receipt.
 * So these files do NOT go in the media library. They go in a directory
 * the web server refuses to serve, under names the uploader does not
 * choose, and they come back out through ONE route that checks the
 * viewer's capability first (Mike's call, 2026-09-24).
 *
 * THIS LEAVES AN INCONSISTENCY AND IT IS A KNOWN ONE. Until receipt
 * images move to the same storage, a supporting document is protected
 * while the receipt it supports is not. Moving the existing images is a
 * data migration across live installs plus a rewrite of every display
 * path, so it is its own piece of work rather than a rider on this one.
 *
 * ---------------------------------------------------------------------
 * THE FOUR RULES THE SERVING ROUTE KEEPS
 * ---------------------------------------------------------------------
 *
 * Ported verbatim from the PropertyDesk implementation, because each one
 * closes a specific hole:
 *
 *   1. Capability first, before anything else is read or sent.
 *   2. The stored name comes from the row, never from the request, and a
 *      name containing '..' is refused outright.
 *   3. An explicit Content-Type from an extension allow-list, plus
 *      X-Content-Type-Options: nosniff, so the browser cannot be talked
 *      into treating an upload as something executable.
 *   4. Inline display only for image and PDF types. Everything else is a
 *      download, with the user's own file name sanitized into the
 *      Content-Disposition header.
 */

if (!defined('ABSPATH')) {
    exit;
}



/**
 * The three expense surfaces, and everything that differs between them.
 *
 * ONE DESCRIPTION PER SURFACE, READ BY EVERYTHING ELSE. The three tables
 * disagree about almost every column name: the date is expense_date on
 * two of them and entry_date on the third, the amount is DECIMAL dollars
 * on one and BIGINT cents on the other two, and the vehicle log has no
 * vendor column at all. Spreading those differences through the upload
 * handler, the duplicate query and the panel renderer would mean three
 * places to get each one wrong. They live here instead.
 */
function paintops_expense_scopes(): array {
    return [
        'job' => [
            'table'      => 'job_expenses',
            'date_col'   => 'expense_date',
            'amount_col' => 'amount',
            // Dollars in a DECIMAL column, not cents.
            'amount_in_cents' => false,
            'vendor_col' => 'vendor',
            'desc_col'   => 'description',
            // WHO ENTERED THE ROW. Used to decide what a viewer without
            // financial visibility may be told about it: their own
            // receipts, and nothing else. Read by
            // paintops_evidence_parent().
            'owner_col'  => 'created_by',
            'label'      => 'job receipt',
            'label_plural' => 'job receipts',
        ],
        'business' => [
            'table'      => 'business_expenses',
            'date_col'   => 'expense_date',
            'amount_col' => 'amount_cents',
            'amount_in_cents' => true,
            'vendor_col' => 'vendor',
            'desc_col'   => 'notes',
            // NULL MEANS OFFICE ONLY. The overhead ledger has no concept
            // of a painter's own row: the whole table is the business's
            // books, and a viewer without financial visibility is told
            // nothing about any of it.
            'owner_col'  => null,
            'label'      => 'overhead expense',
            'label_plural' => 'overhead expenses',
        ],
        'vehicle' => [
            'table'      => 'vehicle_log',
            'date_col'   => 'entry_date',
            'amount_col' => 'amount_cents',
            'amount_in_cents' => true,
            // THE VEHICLE LOG HAS NO VENDOR COLUMN. Every caller has to
            // cope with that rather than assume one, which is why this is
            // null and not ''. The duplicate check drops its vendor rule
            // entirely for this surface; see paintops_find_duplicate_expenses().
            'vendor_col' => null,
            'desc_col'   => 'notes',
            // The driver, matching the vehicle log's own rule that a
            // non-owner sees their own entries and no one else's.
            'owner_col'  => 'user_id',
            'label'      => 'vehicle entry',
            'label_plural' => 'vehicle entries',
        ],
    ];
}

/**
 * How much of a surface the CURRENT VIEWER is allowed to read.
 *
 * THIS IS A DISCLOSURE RULE, NOT A CONVENIENCE. Every screen in
 * PaintClarity already scopes what it shows: the overhead ledger is
 * behind paintops_user_can_view_financials(), the vehicle log pins a
 * non-owner to their own rows, and a job's Add Expense page hides the
 * money from a painter entirely. Anything that reads these tables on
 * their behalf has to honor the same lines, or it becomes a way to ask
 * the database questions the screens refuse to answer.
 *
 * Returns one of:
 *   'all'   read the whole table.
 *   'own'   read only rows this user entered, via the owner column.
 *   'none'  read nothing here.
 */
function paintops_expense_scope_reach(string $scope): string {
    $cfg = paintops_expense_scope($scope);
    if ($cfg === null) {
        return 'none';
    }
    if (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()) {
        return 'all';
    }
    return ($cfg['owner_col'] === null) ? 'none' : 'own';
}

/** One scope's description, or null when the name is not a real scope. */
function paintops_expense_scope(string $scope): ?array {
    $scopes = paintops_expense_scopes();
    return $scopes[$scope] ?? null;
}



/**
 * Is the documents table actually there?
 *
 * paintops_table() hands back a name for any slug it knows, whether or
 * not the table was ever created, so every `$t === ''` guard in this
 * file catches a typo and never the case that matters: an upgrade that
 * did not finish. Without this the panel rendered, the upload moved the
 * file into the private folder, the insert failed, and the person was
 * told their document had been added.
 *
 * One SHOW TABLES per request, cached, and the whole feature stands down
 * when the answer is no.
 */
function paintops_evidence_table_ready(): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $t = paintops_table('expense_files');
    $ready = ($t !== '') && paintops_table_exists($t);
    return $ready;
}




/**
 * Per-request memo of what is attached to an expense.
 *
 * A table of expenses asks about every row twice: once for the count on the
 * fold's summary, once for the panel inside it. Unmemoized that is two
 * queries per row, so a twenty row ledger paid forty of them to render a
 * feature most rows are not using. The keys are "<scope>:<id>", and a value
 * of [] is a real answer, not a miss.
 */
function paintops_evidence_memo(string $key, ?array $set = null, bool $flush = false): ?array {
    static $memo = [];
    if ($flush) {
        $memo = [];
        return null;
    }
    if ($set !== null) {
        $memo[$key] = $set;
    }
    return $memo[$key] ?? null;
}

/**
 * Read the documents for a whole table of expenses in ONE query.
 *
 * Every screen that lists expenses calls this once, with the ids it is about
 * to render, before its row loop. Rows with nothing attached are memoized as
 * empty, so they cost nothing either.
 *
 * Skipping it is not a bug, only slower: paintops_evidence_list() falls back
 * to its own query on a miss.
 */
function paintops_evidence_preload(string $scope, array $expense_ids): void {
    global $wpdb;
    if (paintops_expense_scope($scope) === null || !paintops_evidence_table_ready()) {
        return;
    }
    $ids = [];
    foreach ($expense_ids as $raw) {
        $id = (int) $raw;
        if ($id > 0) { $ids[$id] = $id; }
    }
    $ids = array_values($ids);
    $t = paintops_table('expense_files');
    if (!$ids || $t === '') {
        return;
    }
    foreach ($ids as $id) {
        paintops_evidence_memo($scope . ':' . $id, []);
    }
    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE scope = %s AND expense_id IN ({$placeholders}) ORDER BY id ASC",
        array_merge([$t, $scope], $ids)
    ));
    foreach ((array) $rows as $row) {
        $key  = $scope . ':' . (int) $row->expense_id;
        $have = paintops_evidence_memo($key);
        $have = is_array($have) ? $have : [];
        $have[] = $row;
        paintops_evidence_memo($key, $have);
    }
}

/** Every supporting document on one expense, oldest first. */
function paintops_evidence_list(string $scope, int $expense_id): array {
    global $wpdb;
    if ($expense_id <= 0 || paintops_expense_scope($scope) === null || !paintops_evidence_table_ready()) {
        return [];
    }
    $memo = paintops_evidence_memo($scope . ':' . $expense_id);
    if ($memo !== null) {
        return $memo;
    }
    $t = paintops_table('expense_files');
    if ($t === '') {
        return [];
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE scope = %s AND expense_id = %d ORDER BY id ASC",
        $t,
        $scope,
        $expense_id
    ));
    $rows = is_array($rows) ? $rows : [];
    paintops_evidence_memo($scope . ':' . $expense_id, $rows);
    return $rows;
}

/**
 * Can this user see and open the supporting documents on this expense?
 *
 * Deliberately the same gate as the screen each panel lives on, never
 * looser. A job receipt's documents follow the job; overhead and vehicle
 * documents are office records.
 */




/**
 * THE ONE ROUTE THAT SERVES A SUPPORTING DOCUMENT.
 *
 * Hooked to admin_post so it runs inside a loaded WordPress with the
 * current user resolved, and to admin_post_nopriv only so that a logged
 * out request gets an honest 403 instead of a redirect to a login screen
 * that leaks whether the id exists.
 */
function paintops_evidence_serve(): void {
    $id = isset($_GET['doc']) ? (int) $_GET['doc'] : 0;

    // RULE 1: A LOGIN, BEFORE ANYTHING ELSE IS READ.
    if (!is_user_logged_in()) {
        status_header(403);
        wp_die('You need to be signed in to open this document.', 'Not allowed', ['response' => 403]);
    }

    check_admin_referer('paintops_evidence_view_' . $id);

    global $wpdb;
    $t = paintops_table('expense_files');
    if ($t === '' || $id <= 0) {
        status_header(404);
        wp_die('That document could not be found.', 'Not found', ['response' => 404]);
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $t, $id));
    if (!$row) {
        status_header(404);
        wp_die('That document could not be found.', 'Not found', ['response' => 404]);
    }

    $scope     = (string) $row->scope;
    $parentJob = paintops_evidence_parent_job($scope, (int) $row->expense_id);
    if (!paintops_evidence_can_view($scope, (int) $row->expense_id, $parentJob)) {
        status_header(403);
        wp_die('You do not have permission to open this document.', 'Not allowed', ['response' => 403]);
    }

    // RULE 2: THE NAME COMES FROM THE ROW, AND STILL GETS CHECKED.
    $stored = (string) $row->stored_file;
    if ($stored === '' || strpos($stored, '..') !== false || strpos($stored, '/') !== false || strpos($stored, '\\') !== false) {
        status_header(400);
        wp_die('That document could not be read.', 'Bad request', ['response' => 400]);
    }

    $dir = paintops_private_dir();
    $path = ($dir === '') ? '' : $dir . '/' . $stored;
    if ($path === '' || !is_file($path)) {
        status_header(404);
        wp_die('That document is no longer on the server.', 'Not found', ['response' => 404]);
    }

    // RULE 3: AN EXPLICIT TYPE FROM THE ALLOW-LIST, AND NO SNIFFING.
    $ext     = strtolower((string) pathinfo($stored, PATHINFO_EXTENSION));
    $allowed = paintops_private_allowed_types();
    if (!isset($allowed[$ext])) {
        status_header(400);
        wp_die('That document type cannot be opened.', 'Bad request', ['response' => 400]);
    }

    // RULE 4: INLINE ONLY FOR THINGS A BROWSER SHOULD DISPLAY.
    $download  = !empty($_GET['download']) || !in_array($ext, paintops_private_inline_types(), true);
    $filename  = sanitize_file_name((string) ($row->original_name ?: ('document.' . $ext)));
    $disposition = $download ? 'attachment' : 'inline';

    // NOTHING ELSE MAY HAVE WRITTEN TO THE RESPONSE. admin-post.php runs
    // admin_init before this handler, and any plugin that echoes there,
    // or one PHP notice with display_errors on, means header() silently
    // does nothing and the Content-Length below describes the wrong
    // thing. The download then arrives truncated or corrupt, which is a
    // worse answer than an error.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    nocache_headers();
    header('Content-Type: ' . $allowed[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: ' . $disposition . '; filename="' . str_replace('"', '', $filename) . '"');
    header('Referrer-Policy: no-referrer');

    readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a verified file out of the plugin's private directory after the capability check above
    exit;
}
add_action('admin_post_paintops_evidence', 'paintops_evidence_serve');
add_action('admin_post_nopriv_paintops_evidence', 'paintops_evidence_serve');

/** The nonce-carrying URL that opens one document. */
function paintops_evidence_url(int $doc_id, bool $download = false): string {
    $args = [
        'action' => 'paintops_evidence',
        'doc'    => $doc_id,
    ];
    if ($download) {
        $args['download'] = 1;
    }
    $url = add_query_arg($args, admin_url('admin-post.php'));
    return wp_nonce_url($url, 'paintops_evidence_view_' . $doc_id);
}

/**
 * Handle the add and remove POSTs. Called early on any screen that shows
 * a panel; returns a notice string, or '' when this request was neither.
 */
function paintops_evidence_handle_post(): string {
    // RUN ONCE PER REQUEST, WHOEVER ASKS. Every screen that shows a panel
    // calls this, and a page can show several panels (one per expense
    // row), so without this guard a single add would be attempted once
    // per panel on the page and the file would be stored several times.
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    if (empty($_POST['paintops_evidence_action'])) {
        $done = '';
        return $done;
    }
    $action = sanitize_key(wp_unslash((string) $_POST['paintops_evidence_action']));
    $scope  = sanitize_key(wp_unslash((string) ($_POST['evidence_scope'] ?? '')));
    $eid    = (int) ($_POST['evidence_expense_id'] ?? 0);

    if (paintops_expense_scope($scope) === null || $eid <= 0) {
        $done = '';
        return $done;
    }
    // NONCE CHECKED, BUT NOT WITH check_admin_referer(): these panels sit on
    // front-end pages, and that function answers an expired nonce by killing
    // the page with "Are you sure you want to do this?". A form left open
    // overnight is the common case, and a notice the person can act on is a
    // better answer than a dead end. Nothing is written either way.
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), 'paintops_evidence_' . $scope . '_' . $eid)) {
        $done = '<div class="paintops-notice is-error">' . esc_html__('That request expired. Reload the page and try again.', 'paintops') . '</div>';
        return $done;
    }
    // A resent upload form (Back then "Resend") added the file again (2026-10-26).
    if (function_exists('paintops_once_check') && !paintops_once_check()) {
        $done = '<div class="paintops-notice">' . esc_html__('That was already saved once, so it was not added again.', 'paintops') . '</div>';
        return $done;
    }

    $parentJob = paintops_evidence_parent_job($scope, $eid);

    // THE SERVER REFUSES REGARDLESS OF WHAT THE PAGE OFFERED. A read-only
    // role sees the documents and no buttons; this is the check that
    // matters if someone posts the form anyway.
    if (!paintops_evidence_can_edit($scope, $eid, $parentJob)) {
        $done = '<div class="paintops-notice is-error">' . esc_html__('You do not have permission to change the documents on this receipt.', 'paintops') . '</div>';
        return $done;
    }

    global $wpdb;
    if (!paintops_evidence_table_ready()) {
        $done = '<div class="paintops-notice is-error">' . esc_html__('PaintClarity has not finished setting up supporting documents on this site yet. Open the WordPress admin once to complete the update, then try again.', 'paintops') . '</div>';
        return $done;
    }
    $t = paintops_table('expense_files');

    if ($action === 'add') {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the FILES entry is sanitized field by field by paintops_sanitize_upload() and then type-checked in paintops_private_store_upload()
        $file = function_exists('paintops_sanitize_upload') ? paintops_sanitize_upload($_FILES['evidence_file'] ?? null) : null;
        if (!$file || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $done = '<div class="paintops-notice is-error">' . esc_html__('Pick a file to add first.', 'paintops') . '</div>';
            return $done;
        }
        $stored = paintops_private_store_upload($file);
        if (is_wp_error($stored)) {
            $done = '<div class="paintops-notice is-error">' . esc_html($stored->get_error_message()) . '</div>';
            return $done;
        }
        $label = sanitize_text_field(wp_unslash((string) ($_POST['evidence_label'] ?? '')));
        $ok = $wpdb->insert($t, [
            'scope'         => $scope,
            'expense_id'    => $eid,
            'stored_file'   => $stored[0],
            'original_name' => $stored[1],
            'label'         => ($label !== '') ? mb_substr($label, 0, 150) : null,
            'uploaded_by'   => get_current_user_id(),
            'created_at'    => current_time('mysql'),
        ], ['%s', '%d', '%s', '%s', '%s', '%d', '%s']);

        // THE FILE IS ALREADY ON DISK BY NOW. If the row does not land,
        // saying "added" would be a lie twice over: the person believes
        // their evidence is filed, and an unreferenced file sits in the
        // private folder with nothing that will ever clean it up. The
        // most likely cause is the table not existing yet on a site
        // whose upgrade did not complete.
        if ($ok === false) {
            paintops_private_delete_file($stored[0]);
            if (function_exists('paintops_report_db_error')) {
                paintops_report_db_error('supporting document add');
            }
            $done = '<div class="paintops-notice is-error">' . esc_html__('That document could not be saved, so nothing was kept. Please try again.', 'paintops') . '</div>';
            return $done;
        }

        paintops_evidence_memo('', null, true);
        $done = '<div class="paintops-notice is-success">' . esc_html__('Supporting document added.', 'paintops') . '</div>';
        return $done;
    }

    if ($action === 'remove') {
        $doc = (int) ($_POST['evidence_doc_id'] ?? 0);
        if ($doc <= 0) {
            $done = '';
            return $done;
        }
        // SCOPED TO THE PARENT, so a document id cannot be removed from
        // some other expense by guessing the number.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d AND scope = %s AND expense_id = %d",
            $t,
            $doc,
            $scope,
            $eid
        ));
        if (!$row) {
            $done = '';
            return $done;
        }

        // THE PAGE HID THE BUTTON; THIS IS THE CHECK THAT MATTERS. A
        // delete here is permanent, so whoever did not upload it does
        // not get to remove it unless they are the office.
        if (!paintops_evidence_can_remove($scope, $eid, (int) $row->uploaded_by, $parentJob)) {
            $done = '<div class="paintops-notice is-error">' . esc_html__('You can only remove a document you uploaded yourself.', 'paintops') . '</div>';
            return $done;
        }

        $gone = $wpdb->delete($t, ['id' => $doc], ['%d']);
        if ($gone === false) {
            if (function_exists('paintops_report_db_error')) {
                paintops_report_db_error('supporting document remove');
            }
            $done = '<div class="paintops-notice is-error">' . esc_html__('That document could not be removed, please try again.', 'paintops') . '</div>';
            return $done;
        }

        // The row is gone, so the file has nothing pointing at it. Unlink
        // it AFTER the row, not before: a failed delete above would
        // otherwise leave a row pointing at a file that no longer exists,
        // which reads to everyone as a document that will not open.
        paintops_private_delete_file((string) $row->stored_file);
        paintops_evidence_memo('', null, true);
        $done = '<div class="paintops-notice is-success">' . esc_html__('Supporting document removed.', 'paintops') . '</div>';
        return $done;
    }

    $done = '';
    return $done;
}

/**
 * Remove every document belonging to one expense, from disk and table.
 * Called by the delete path on each surface.
 */
function paintops_evidence_delete_for_expense(string $scope, int $expense_id): void {
    global $wpdb;
    if ($expense_id <= 0 || paintops_expense_scope($scope) === null) {
        return;
    }
    $t = paintops_table('expense_files');
    if ($t === '') {
        return;
    }
    foreach (paintops_evidence_list($scope, $expense_id) as $row) {
        paintops_private_delete_file((string) $row->stored_file);
    }
    $wpdb->delete($t, ['scope' => $scope, 'expense_id' => $expense_id], ['%s', '%d']);
    // AFTER the delete, not before: the list above repopulates the memo with
    // the very rows this just removed, so a flush on the way in would be
    // undone on the way out and the page would still show them.
    paintops_evidence_memo('', null, true);
}

/**
 * Remove every document belonging to a whole job's expenses, used when a
 * job is deleted. The job's own expense rows go with it; these would
 * otherwise be left on disk with nothing pointing at them.
 */
function paintops_evidence_delete_for_job(int $job_id): void {
    global $wpdb;
    if ($job_id <= 0) {
        return;
    }
    $expenses = paintops_table('job_expenses');
    $files    = paintops_table('expense_files');
    if ($expenses === '' || $files === '') {
        return;
    }
    $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE job_id = %d", $expenses, $job_id));
    foreach ((array) $ids as $eid) {
        paintops_evidence_delete_for_expense('job', (int) $eid);
    }
}

/**
 * The expense row a document hangs off, or null when it is gone.
 *
 * ONE READ, CACHED FOR THE REQUEST. Every gate below needs the same two
 * facts about the parent (who entered it, and which job it belongs to),
 * and the serving route and the POST handler each ask once per request.
 * This used to be a SHOW COLUMNS plus a SELECT every time, which on a
 * twenty row table undid most of what paintops_evidence_preload() saves.
 *
 * Returns ['owner' => int, 'job_id' => int] or null. A null is a DENIAL
 * everywhere it is used: a document whose expense has been deleted has
 * no one left to be authorized against, so nobody may open it.
 */
function paintops_evidence_parent(string $scope, int $expense_id): ?array {
    global $wpdb;
    static $cache = [];

    $cfg = paintops_expense_scope($scope);
    if ($cfg === null || $expense_id <= 0) {
        return null;
    }
    $key = $scope . ':' . $expense_id;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $t = paintops_table($cfg['table']);
    if ($t === '') {
        $cache[$key] = null;
        return null;
    }

    // The overhead ledger has a job_id column and the other two do too,
    // but only the job surface means anything by it, so the others are
    // read as 0 rather than trusted to tie a document to a job.
    $owner_col = (string) ($cfg['owner_col'] ?? 'created_by');
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $t, $expense_id), ARRAY_A);
    if (!$row) {
        $cache[$key] = null;
        return null;
    }

    $cache[$key] = [
        'owner'  => (int) ($row[$owner_col] ?? 0),
        'job_id' => ($scope === 'job') ? (int) ($row['job_id'] ?? 0) : 0,
    ];
    return $cache[$key];
}

/** Backwards-compatible shim: the parent job id, or 0. */
function paintops_evidence_parent_job(string $scope, int $expense_id): int {
    $parent = paintops_evidence_parent($scope, $expense_id);
    return $parent === null ? 0 : (int) $parent['job_id'];
}

/**
 * May the current viewer see the documents on this expense?
 *
 * THE GATE IS THE ONE ON THE SCREEN THE EXPENSE LIVES ON, NOT A LOOSER
 * ONE. That sounds obvious and the first version of this file got it
 * wrong in a way worth writing down.
 *
 * It asked paintops_user_can_view_job() for the job surface. A job's
 * Add Expense page is deliberately built so a Painter/Helper without
 * financial visibility never sees a dollar amount on it
 * ($addReceiptShowCosts in manage-jobs.php). But the documents panel
 * rendered under every expense row regardless, so an assigned painter
 * could open the card statement line the office had attached to a
 * subcontractor payment, on the very screen that hides the amount of
 * that payment from them. The header of this file names a statement
 * line as the worst thing it could leak, and that was the leak.
 *
 * So: the office sees everything. Everyone else sees the documents on
 * the receipts they filed themselves, and nothing else. A painter who
 * photographs a receipt can still attach the itemized order page to it,
 * which is the whole reason the feature is in the free tier.
 */
function paintops_evidence_can_view(string $scope, int $expense_id, int $parent_job_id = 0): bool {
    // THE PARENT IS CHECKED FIRST, BEFORE ANY ROLE. A document whose
    // expense has been deleted has nobody left to be authorized against
    // and no screen that would ever show it, so the answer is no for
    // everyone, the office included. Otherwise an orphan row stays
    // servable forever to anyone who ever held a link to it.
    $parent = paintops_evidence_parent($scope, $expense_id);
    if ($parent === null) {
        return false;
    }

    if (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()) {
        return true;
    }

    // Overhead is the business's books. There is no "my own row" here.
    if ($scope === 'business') {
        return false;
    }

    $me = get_current_user_id();
    if ($me <= 0 || $parent['owner'] !== $me) {
        return false;
    }

    if ($scope === 'job') {
        $job = $parent['job_id'] > 0 ? $parent['job_id'] : $parent_job_id;
        return $job > 0
            && function_exists('paintops_user_can_view_job')
            && paintops_user_can_view_job($job);
    }

    // vehicle: their own entry, and they still have to have the log.
    return function_exists('paintops_user_can_use_vehicle_log') && paintops_user_can_use_vehicle_log();
}

/**
 * May the current viewer ADD a document to this expense?
 *
 * Same line as viewing, plus the permission to put a receipt on the job
 * in the first place. Seeing a receipt is not the same as being allowed
 * to attach paperwork to it.
 */
function paintops_evidence_can_edit(string $scope, int $expense_id, int $parent_job_id = 0): bool {
    if (!paintops_evidence_can_view($scope, $expense_id, $parent_job_id)) {
        return false;
    }
    if (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()) {
        return true;
    }
    if ($scope === 'job') {
        $parent = paintops_evidence_parent($scope, $expense_id);
        $job    = ($parent !== null && $parent['job_id'] > 0) ? $parent['job_id'] : $parent_job_id;
        return $job > 0
            && function_exists('paintops_user_can_add_job_receipt')
            && paintops_user_can_add_job_receipt($job);
    }
    return true; // vehicle: can_view already proved it is their own entry
}

/**
 * May the current viewer REMOVE this particular document?
 *
 * A delete here is permanent: the row goes and the file is unlinked,
 * with no trash to fish it back out of. So this is stricter than adding,
 * and it matches the rule the receipt PHOTOS on the same screen already
 * keep (paintops_can_current_user_delete_upload): the office may remove
 * anything, everyone else may remove only what they uploaded themselves.
 *
 * Without this an assigned painter could permanently destroy a document
 * the office attached, from a fold on the job page.
 */
function paintops_evidence_can_remove(string $scope, int $expense_id, int $uploaded_by, int $parent_job_id = 0): bool {
    if (!paintops_evidence_can_edit($scope, $expense_id, $parent_job_id)) {
        return false;
    }
    if (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()) {
        return true;
    }
    $me = get_current_user_id();
    return $me > 0 && $uploaded_by === $me;
}

/**
 * The Supporting documents panel.
 *
 * Rendered inside the receipt area of whichever screen the expense lives
 * on, once the record exists. Returns HTML; the caller echoes it through
 * the kses pass like everything else.
 *
 * A FORM PER BUTTON, AND ALL OF THEM OUTSIDE ANY TABLE. A <form> cannot
 * wrap <td> elements, and every one of these panels can end up inside a
 * table of expense rows, so the markup here is block level and each
 * control carries its own form. Same pattern the Production Rates page
 * uses for its row buttons.
 */
function paintops_evidence_panel(string $scope, int $expense_id, int $parent_job_id = 0): string {
    if (paintops_expense_scope($scope) === null || $expense_id <= 0) {
        return '';
    }
    if (!paintops_evidence_table_ready()) {
        return ''; // the upgrade has not created the table yet
    }
    if (!paintops_evidence_can_view($scope, $expense_id, $parent_job_id)) {
        return '';
    }

    paintops_enqueue_style('receipt-evidence');

    $docs   = paintops_evidence_list($scope, $expense_id);
    $canAdd = paintops_evidence_can_edit($scope, $expense_id, $parent_job_id);

    // A read-only viewer with nothing to see gets no empty panel at all.
    if (empty($docs) && !$canAdd) {
        return '';
    }

    $formId = 'po-ev-add-' . $scope . '-' . $expense_id;

    $html  = '<div class="po-ev">';
    $html .= '<div class="po-ev-head">' . esc_html__('Supporting documents', 'paintops') . '</div>';
    $html .= '<p class="po-ev-lead">' . esc_html__('Extra proof that goes with this receipt: the itemized order page for a reference-number receipt, a statement line, a warranty. Screenshots and PDFs both work.', 'paintops') . '</p>';

    if (!empty($docs)) {
        $html .= '<ul class="po-ev-list">';
        foreach ($docs as $doc) {
            $name  = (string) ($doc->label !== null && $doc->label !== '' ? $doc->label : ($doc->original_name ?: __('Document', 'paintops')));
            $view  = paintops_evidence_url((int) $doc->id, false);
            $down  = paintops_evidence_url((int) $doc->id, true);
            $html .= '<li class="po-ev-item">';
            $html .= '<a class="po-ev-name" href="' . esc_url($view) . '" target="_blank" rel="noopener noreferrer">' . esc_html($name) . '</a>';
            // The file name sits under a label so the label is not the
            // only clue what the file actually is.
            if ($doc->label !== null && $doc->label !== '' && (string) $doc->original_name !== '') {
                $html .= '<span class="po-ev-file">' . esc_html((string) $doc->original_name) . '</span>';
            }
            $html .= '<span class="po-ev-acts">';
            $html .= '<a href="' . esc_url($down) . '">' . esc_html__('Download', 'paintops') . '</a>';
            // REMOVE IS PER DOCUMENT, NOT PER EXPENSE. A painter may add
            // to their own receipt and remove what they added, and never
            // what the office attached. Same rule the receipt photos on
            // this screen already keep.
            if (paintops_evidence_can_remove($scope, $expense_id, (int) $doc->uploaded_by, $parent_job_id)) {
                $rmId = 'po-ev-rm-' . (int) $doc->id;
                $html .= '<form method="post" id="' . esc_attr($rmId) . '" class="po-ev-form">';
                $html .= paintops_nonce_field('paintops_evidence_' . $scope . '_' . $expense_id, '_wpnonce', true, false);
                $html .= '<input type="hidden" name="paintops_evidence_action" value="remove">';
                $html .= '<input type="hidden" name="evidence_scope" value="' . esc_attr($scope) . '">';
                $html .= '<input type="hidden" name="evidence_expense_id" value="' . esc_attr((string) $expense_id) . '">';
                $html .= '<input type="hidden" name="evidence_doc_id" value="' . esc_attr((string) (int) $doc->id) . '">';
                $html .= '</form>';
                $html .= '<button type="submit" form="' . esc_attr($rmId) . '" class="po-ev-remove" onclick="return confirm(\'' . esc_js(__('Remove this supporting document? The file is deleted.', 'paintops')) . '\');">' . esc_html__('Remove', 'paintops') . '</button>';
            }
            $html .= '</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';
    }

    if ($canAdd) {
        $html .= '<form method="post" id="' . esc_attr($formId) . '" class="po-ev-add" enctype="multipart/form-data">';
        $html .= paintops_nonce_field('paintops_evidence_' . $scope . '_' . $expense_id, '_wpnonce', true, false);
        $html .= function_exists('paintops_once_field') ? paintops_once_field() : ''; // one render, one upload (2026-10-26)
        $html .= '<input type="hidden" name="paintops_evidence_action" value="add">';
        $html .= '<input type="hidden" name="evidence_scope" value="' . esc_attr($scope) . '">';
        $html .= '<input type="hidden" name="evidence_expense_id" value="' . esc_attr((string) $expense_id) . '">';
        $html .= '<label class="po-ev-label">' . esc_html__('What it shows (optional)', 'paintops') . '<input type="text" name="evidence_label" maxlength="150" placeholder="' . esc_attr__('i.e. Itemized order detail', 'paintops') . '"></label>';
        $html .= '<label class="po-ev-label">' . esc_html__('File', 'paintops') . '<input type="file" name="evidence_file" accept=".jpg,.jpeg,.png,.webp,.gif,.heic,.pdf,image/*,application/pdf"></label>';
        $html .= '<button type="submit" class="po-ev-btn">' . esc_html__('Add document', 'paintops') . '</button>';
        $html .= '</form>';
    }

    $html .= '</div>';
    return $html;
}

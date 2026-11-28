<?php
/**
 * ---------------------------------------------------------------------
 * RECEIPT IMAGES, OUT OF THE MEDIA LIBRARY
 * ---------------------------------------------------------------------
 *
 * A receipt is a purchase record: a vendor, an amount, a date, and very
 * often the last four digits of the card it was paid with. Until this
 * file existed every one of them sat in wp-content/uploads/ at a public
 * URL, readable by anyone who knew or guessed it, because that is what
 * the WordPress media library is. The supporting documents feature shipped
 * with private storage from the start and left the receipts it supports
 * exposed, which was the wrong way round (Mike, 2026-09-24: "all receipts
 * need to be in a private folder as well").
 *
 * So receipts now live in the same private directory as everything else
 * PaintClarity keeps to itself (see includes/private-files.php) and come
 * back out through ONE route that checks who is asking. Job PHOTOS
 * followed in 1.2.081 (includes/photo-storage.php, its own route with a
 * wider rule); the migration card and batch below move both.
 *
 * ---------------------------------------------------------------------
 * WHAT A RECEIPT IS ATTACHED TO
 * ---------------------------------------------------------------------
 *
 * Three surfaces, three different homes, as always:
 *
 *   job       a row in cs_job_photos with context='receipt', which
 *             carries job_id and expense_id. The row is the receipt.
 *   business  cs_business_expenses.receipt_attachment_id, one per row.
 *   vehicle   cs_vehicle_log.receipt_attachment_id, one per row.
 *
 * ---------------------------------------------------------------------
 * THE TWO STATES, AND WHY BOTH HAVE TO WORK AT ONCE
 * ---------------------------------------------------------------------
 *
 * Existing sites have thousands of receipts already in the media library.
 * Moving them is a batched job the owner starts and can stop (see
 * paintops_receipt_migrate_batch()), so for as long as that takes, a
 * table holds BOTH kinds of row:
 *
 *   private   a stored_file name in the new column. Served by this file.
 *   legacy    an attachment id and no stored_file. Served by WordPress,
 *             exactly as before.
 *
 * Every resolver here reads the private column first and falls back to
 * the attachment. Nothing anywhere needs to know which state a given
 * receipt is in, and a half-migrated site is a normal state rather than
 * a broken one. DO NOT collapse this into one branch until a release has
 * shipped that leaves no attachment ids behind.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The nonce action for one receipt's link. */
function paintops_receipt_nonce_action(string $kind, int $ref_id): string {
    return 'paintops_receipt_' . $kind . '_' . $ref_id;
}

/**
 * The three kinds, and where each one keeps its file name.
 *
 * Same idea as paintops_expense_scopes(): the differences between the
 * surfaces live in one place and everything else reads them.
 */
function paintops_receipt_kinds(): array {
    return [
        'job' => [
            'table'    => 'job_photos',
            'file_col' => 'private_file',
            'att_col'  => 'attachment_id',
            'label'    => 'job receipt',
        ],
        'business' => [
            'table'    => 'business_expenses',
            'file_col' => 'receipt_file',
            'att_col'  => 'receipt_attachment_id',
            'label'    => 'overhead receipt',
        ],
        'vehicle' => [
            'table'    => 'vehicle_log',
            'file_col' => 'receipt_file',
            'att_col'  => 'receipt_attachment_id',
            'label'    => 'vehicle receipt',
        ],
    ];
}

/** One kind's description, or null. */
function paintops_receipt_kind(string $kind): ?array {
    $kinds = paintops_receipt_kinds();
    return $kinds[$kind] ?? null;
}

/**
 * Has this site got the private columns yet?
 *
 * Same reasoning as paintops_evidence_table_ready(): paintops_table()
 * names a table whether or not a column was ever added, so an update
 * that did not finish would otherwise be discovered by a failed INSERT
 * with the file already on disk. Asked once per request per table.
 */
function paintops_receipt_columns_ready(string $kind): bool {
    global $wpdb;
    static $ready = [];
    if (isset($ready[$kind])) {
        return $ready[$kind];
    }
    $cfg = paintops_receipt_kind($kind);
    if ($cfg === null) {
        $ready[$kind] = false;
        return false;
    }
    $t = paintops_table($cfg['table']);
    if ($t === '' || !paintops_table_exists($t)) {
        $ready[$kind] = false;
        return false;
    }
    $cols = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $t));
    $ready[$kind] = is_array($cols) && in_array($cfg['file_col'], $cols, true);
    return $ready[$kind];
}

/* =====================================================================
 * STORING
 * ================================================================== */

/**
 * Take an upload and put it in private storage.
 *
 * Returns ['file' => stored name, 'name' => the original name] or a
 * WP_Error. The caller writes the stored name onto its own row.
 *
 * THIS DOES NOT CREATE AN ATTACHMENT, which is the whole point. It also
 * does not resize: paintops_resize_and_compress_image() is applied to the
 * temporary file first, in place, exactly as the media-library path did,
 * so a 12 megapixel phone photo of a receipt still comes down to
 * something sensible before it is stored.
 */
function paintops_receipt_store(array $file) {
    if (empty($file['name']) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return 0; // nothing uploaded; a receipt is optional everywhere
    }

    // The shared rules: real extension from an allow-list, a measured
    // size cap, a generated name, move_uploaded_file.
    //
    // Resize BEFORE the move, on the temp file, because afterwards the
    // file lives under a name nothing else knows how to find.
    if (!empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])
        && function_exists('paintops_resize_and_compress_image')) {
        $ext = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if ($ext !== '' && $ext !== 'pdf') {
            paintops_resize_and_compress_image($file['tmp_name']);
        }
    }

    $stored = paintops_private_store_upload($file);
    if (is_wp_error($stored)) {
        return $stored;
    }
    return ['file' => $stored[0], 'name' => $stored[1]];
}

/**
 * Delete a receipt's file, whichever way it is stored.
 *
 * Takes the same two values every row has: the private name (may be '')
 * and the legacy attachment id (may be 0). Safe to call with both empty.
 */
function paintops_receipt_delete(string $stored_file, int $attachment_id): void {
    if ($stored_file !== '') {
        // A job photo has a thumbnail beside it (includes/photo-storage.php);
        // a receipt has none, and deleting a name that is not there is a no-op.
        if (function_exists('paintops_photo_delete_files')) {
            paintops_photo_delete_files($stored_file);
        } else {
            paintops_private_delete_file($stored_file);
        }
    }
    if ($attachment_id > 0) {
        wp_delete_attachment($attachment_id, true);
    }
}

/* =====================================================================
 * READING
 * ================================================================== */

/**
 * Everything a screen or a report needs to show one receipt.
 *
 * Give it the kind, the id of the row it hangs off, and that row's two
 * storage columns. It answers the same shape for a private receipt and a
 * legacy one, so no caller has to care which it got:
 *
 *   url       what to put in an <img> or an href. '' when there is none.
 *   file_url  the original file, for "open the PDF" links.
 *   is_pdf    true when the receipt is a PDF rather than a photo.
 *   filename  a name to show a person.
 *   private   true when it came out of private storage.
 *
 * A PRIVATE URL IS NONCED AND EXPIRES. That is not a problem for a page
 * that renders the link and a person who clicks it, which is every use
 * here, but it does mean a receipt URL is not something to store, email
 * or print into a document that outlives the day.
 */
function paintops_receipt_view(string $kind, int $ref_id, string $stored_file, int $attachment_id): array {
    $out = ['url' => '', 'file_url' => '', 'is_pdf' => false, 'filename' => '', 'private' => false];

    $stored_file = trim($stored_file);
    if ($stored_file !== '') {
        $ext = strtolower((string) pathinfo($stored_file, PATHINFO_EXTENSION));
        $out['private']  = true;
        $out['is_pdf']   = ($ext === 'pdf');
        $out['url']      = paintops_receipt_url($kind, $ref_id, false);
        $out['file_url'] = $out['url'];
        $out['filename'] = $stored_file;
        return $out;
    }

    if ($attachment_id > 0) {
        $out['file_url'] = (string) wp_get_attachment_url($attachment_id);
        $out['is_pdf']   = (get_post_mime_type($attachment_id) === 'application/pdf');
        $attached        = (string) get_attached_file($attachment_id);
        $out['filename'] = $attached !== '' ? basename($attached) : basename($out['file_url']);
        $out['url']      = $out['is_pdf'] ? $out['file_url'] : $out['file_url'];
    }
    return $out;
}

/**
 * A thumbnail-ish URL for a receipt.
 *
 * Private receipts have no generated sizes: the file is stored once, at
 * the size paintops_resize_and_compress_image() left it, which is
 * already bounded. A legacy one still uses the 'medium' WordPress made
 * for it. Callers that used to ask for 'medium' call this.
 */
function paintops_receipt_thumb_url(string $kind, int $ref_id, string $stored_file, int $attachment_id): string {
    if (trim($stored_file) !== '') {
        return paintops_receipt_url($kind, $ref_id, false);
    }
    if ($attachment_id > 0) {
        $src = wp_get_attachment_image_url($attachment_id, 'medium');
        if ($src) {
            return (string) $src;
        }
        return (string) wp_get_attachment_url($attachment_id);
    }
    return '';
}

/** The link that serves one receipt through the capability check. */
function paintops_receipt_url(string $kind, int $ref_id, bool $download = false): string {
    $args = [
        'action'   => 'paintops_receipt',
        'kind'     => $kind,
        'ref'      => $ref_id,
        '_wpnonce' => wp_create_nonce(paintops_receipt_nonce_action($kind, $ref_id)),
    ];
    if ($download) {
        $args['download'] = 1;
    }
    return add_query_arg($args, admin_url('admin-post.php'));
}

/* =====================================================================
 * WHO MAY SEE A RECEIPT
 * ================================================================== */

/**
 * The row a receipt hangs off, read once per request.
 *
 * Returns ['file' => stored name, 'att' => attachment id, 'job' => job
 * id, 'owner' => the user who entered it] or null when the row is gone,
 * which denies.
 */
function paintops_receipt_row(string $kind, int $ref_id): ?array {
    global $wpdb;
    static $cache = [];

    $cfg = paintops_receipt_kind($kind);
    if ($cfg === null || $ref_id <= 0) {
        return null;
    }
    $key = $kind . ':' . $ref_id;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $t = paintops_table($cfg['table']);
    if ($t === '') {
        $cache[$key] = null;
        return null;
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $t, $ref_id), ARRAY_A);
    if (!$row) {
        $cache[$key] = null;
        return null;
    }

    // A job receipt's owner is the person who uploaded the photo row; the
    // other two record it as the person who entered the expense.
    $owner_col = ($kind === 'job') ? 'uploaded_by' : (($kind === 'vehicle') ? 'user_id' : 'created_by');

    $cache[$key] = [
        'file'  => (string) ($row[$cfg['file_col']] ?? ''),
        'att'   => (int) ($row[$cfg['att_col']] ?? 0),
        'job'   => (int) ($row['job_id'] ?? 0),
        'owner' => (int) ($row[$owner_col] ?? 0),
        'ctx'   => (string) ($row['context'] ?? ''),
    ];
    return $cache[$key];
}

/**
 * May the current viewer open this receipt?
 *
 * THE LINE IS THE ONE THE SCREEN ALREADY DRAWS, which for receipt IMAGES
 * is deliberately wider than it is for the supporting documents attached
 * to them:
 *
 *   job       the person who filed it, on a job they can view (1.2.080,
 *             decision 17a; it was anyone on the job until then). The
 *             office, with financial visibility, sees every one.
 *   business  financial visibility. Overhead is the office's books.
 *   vehicle   financial visibility, or the driver's own entry.
 *
 * Supporting documents are stricter (own receipts only) because they are
 * the statement lines and account pages the office attaches, not the
 * crew's own photos. See paintops_evidence_can_view().
 */
function paintops_receipt_can_view(string $kind, int $ref_id): bool {
    $row = paintops_receipt_row($kind, $ref_id);
    if ($row === null) {
        return false; // the record is gone, so nobody is authorized
    }

    if (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials()) {
        return true;
    }

    if ($kind === 'job') {
        // THEIR OWN RECEIPTS ONLY (1.2.080, audit 2026-10-13, decision
        // 17a). A painter on the job used to be able to open any receipt
        // image filed on it, a colleague's included; the amount was hidden
        // on the screen but the photo itself shows it. The line now
        // matches the 1.2.064 note and the supporting documents: the
        // person who filed it, or the office.
        $me = get_current_user_id();
        return $row['job'] > 0
            && $me > 0
            && $row['owner'] === $me
            && function_exists('paintops_user_can_view_job')
            && paintops_user_can_view_job($row['job']);
    }

    if ($kind === 'vehicle') {
        $me = get_current_user_id();
        return $me > 0
            && $row['owner'] === $me
            && function_exists('paintops_user_can_use_vehicle_log')
            && paintops_user_can_use_vehicle_log();
    }

    return false; // overhead is office only
}

/* =====================================================================
 * SERVING
 * ================================================================== */

/**
 * The one way a private receipt reaches a browser.
 *
 * The same four rules the documents route keeps, in the same order, for
 * the same reasons: a login before anything is read, the file name taken
 * from the row rather than the request, an explicit Content-Type from an
 * allow-list plus nosniff, and inline display only for things a browser
 * should display.
 *
 * A LEGACY RECEIPT IS REDIRECTED, NOT PROXIED. Until a site finishes
 * migrating, some rows still point at a media-library attachment whose
 * URL is public anyway. Sending a redirect keeps one link shape across
 * both states so every caller can build the same URL, without pretending
 * the old file is protected when it is not.
 */
function paintops_receipt_serve(): void {
    $kind = isset($_GET['kind']) ? sanitize_key(wp_unslash((string) $_GET['kind'])) : '';
    $ref  = isset($_GET['ref']) ? (int) $_GET['ref'] : 0;

    // RULE 1: A LOGIN, BEFORE ANYTHING ELSE IS READ.
    if (!is_user_logged_in()) {
        status_header(403);
        wp_die('You need to be signed in to open this receipt.', 'Not allowed', ['response' => 403]);
    }

    if (paintops_receipt_kind($kind) === null || $ref <= 0) {
        status_header(404);
        wp_die('That receipt could not be found.', 'Not found', ['response' => 404]);
    }

    check_admin_referer(paintops_receipt_nonce_action($kind, $ref));

    $row = paintops_receipt_row($kind, $ref);
    if ($row === null) {
        status_header(404);
        wp_die('That receipt could not be found.', 'Not found', ['response' => 404]);
    }

    if (!paintops_receipt_can_view($kind, $ref)) {
        status_header(403);
        wp_die('You do not have permission to open this receipt.', 'Not allowed', ['response' => 403]);
    }

    // A row that never moved: hand the browser the media library URL it
    // would have used anyway.
    if ($row['file'] === '' && $row['att'] > 0) {
        $url = (string) wp_get_attachment_url($row['att']);
        if ($url !== '') {
            wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the site's own uploads URL, built by WordPress
            exit;
        }
    }

    // RULE 2: THE NAME COMES FROM THE ROW, AND STILL GETS CHECKED.
    $stored = (string) $row['file'];
    if ($stored === '' || strpos($stored, '..') !== false || strpos($stored, '/') !== false || strpos($stored, '\\') !== false) {
        status_header(400);
        wp_die('That receipt could not be read.', 'Bad request', ['response' => 400]);
    }

    $dir  = paintops_private_dir();
    $path = ($dir === '') ? '' : $dir . '/' . $stored;
    if ($path === '' || !is_file($path)) {
        status_header(404);
        wp_die('That receipt is no longer on the server.', 'Not found', ['response' => 404]);
    }

    // RULE 3: AN EXPLICIT TYPE FROM THE ALLOW-LIST, AND NO SNIFFING.
    $ext     = strtolower((string) pathinfo($stored, PATHINFO_EXTENSION));
    $allowed = paintops_private_allowed_types();
    if (!isset($allowed[$ext])) {
        status_header(400);
        wp_die('That receipt type cannot be opened.', 'Bad request', ['response' => 400]);
    }

    // RULE 4: INLINE ONLY FOR THINGS A BROWSER SHOULD DISPLAY.
    $download    = !empty($_GET['download']) || !in_array($ext, paintops_private_inline_types(), true);
    $disposition = $download ? 'attachment' : 'inline';
    $filename    = sanitize_file_name('receipt-' . $kind . '-' . $ref . '.' . $ext);

    // Nothing else may have written to the response; see the same guard
    // on the documents route for what this prevents.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // CACHEABLE, BUT ONLY IN THIS PERSON'S OWN BROWSER. A receipt photo
    // never changes once filed, and the app is used on phones in the
    // field where every re-fetch costs the painter time and data. private
    // keeps it out of any shared proxy, and the service worker is told
    // about this route explicitly (assets/js/paintops-sw-src.js) because
    // it otherwise skips everything under wp-admin.
    header('Content-Type: ' . $allowed[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: ' . $disposition . '; filename="' . str_replace('"', '', $filename) . '"');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, max-age=86400');

    readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a verified file out of the plugin's private directory after the capability check above
    exit;
}
add_action('admin_post_paintops_receipt', 'paintops_receipt_serve');
add_action('admin_post_nopriv_paintops_receipt', 'paintops_receipt_serve');

/* =====================================================================
 * MOVING WHAT IS ALREADY THERE
 * ================================================================== */

/**
 * How many receipts are still in the media library, per surface.
 *
 * Counts rows that have an attachment id and no private file yet. A site
 * that has never had a receipt, or has finished moving, reads zero
 * everywhere and the whole migration UI disappears.
 */
function paintops_receipt_migration_counts(): array {
    global $wpdb;
    $out = ['job' => 0, 'business' => 0, 'vehicle' => 0, 'photo' => 0, 'total' => 0];

    foreach (paintops_receipt_kinds() as $kind => $cfg) {
        if (!paintops_receipt_columns_ready($kind)) {
            continue;
        }
        $t = paintops_table($cfg['table']);
        $where = '%i > 0 AND (%i IS NULL OR %i = %s)';
        $args  = [$t, $cfg['att_col'], $cfg['file_col'], $cfg['file_col'], ''];
        if ($kind === 'job') {
            // The receipt rows of the shared table; the photo rows are
            // counted below, on their own line of the card.
            $where .= ' AND %i = %s';
            array_push($args, 'context', 'receipt');
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the only interpolation is the literal clause assembled directly above; every identifier and value is bound
        $out[$kind] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$where}", $args));
        $out['total'] += $out[$kind];
    }

    // JOB PHOTOS (1.2.081, includes/photo-storage.php): every non-receipt
    // row that still points at a media-library attachment.
    if (paintops_receipt_columns_ready('job')) {
        $out['photo'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE attachment_id > 0 AND (private_file IS NULL OR private_file = '') AND context <> 'receipt'",
            paintops_table('job_photos')
        ));
        $out['total'] += $out['photo'];
    }
    return $out;
}

/**
 * Move one batch of receipts out of the media library.
 *
 * BATCHED AND RESUMABLE BY DESIGN, and the design is worth explaining
 * because the obvious alternative is worse. Doing this in one pass on
 * upgrade would mean a shared host rewriting hundreds of a business's
 * files during a request nobody is watching, with a timeout partway
 * through leaving a state nobody can see. Instead the owner presses a
 * button, watches a count go down, and can stop.
 *
 * EACH FILE IS COPIED, THEN THE ROW IS UPDATED, THEN THE ATTACHMENT IS
 * DELETED, IN THAT ORDER. Every other order can lose a receipt:
 *
 *   delete first    the row still points at a file that is gone.
 *   move first      a failed row update leaves the file orphaned in the
 *                   private folder and the row pointing at nothing.
 *
 * Copying costs disk for the length of one batch and makes every failure
 * mode a no-op: if anything goes wrong the original attachment is still
 * there and the row still points at it, so the next run simply tries
 * again.
 *
 * Returns ['moved', 'kept', 'missing', 'failed', 'remaining'] (ints):
 * kept = copied, but the attachment stays in the media library because
 * the website uses it (photos only); missing = the file is not on the
 * server right now and the row was left alone; failed = nothing changed.
 * A batch also stops after about twenty seconds of work, so a slow host
 * never runs into its own execution limit part way through a row.
 */
function paintops_receipt_migrate_batch(int $limit = 100): array {
    global $wpdb;

    $limit   = max(1, min(500, $limit));
    $moved   = 0;
    $kept    = 0;
    $missing = 0;
    $failed  = 0;
    $started = microtime(true);
    $budget  = (float) apply_filters('paintops_migration_batch_seconds', 20.0);
    $out_of_time = static function () use ($started, $budget): bool {
        return (microtime(true) - $started) > $budget;
    };

    // Rows are walked by id with a cursor, a page at a time, so a run of
    // rows that are skipped (missing files) at the low end does not hide
    // the movable rows behind them on every batch (review of 1.2.081).
    // $reached_end is true when every kind has been walked to its last
    // row; only then can "nothing but missing files" be said of the site.
    $reached_end = true;
    $done_work   = static function () use (&$moved, &$kept, &$failed): int {
        return $moved + $kept + $failed;
    };

    foreach (paintops_receipt_kinds() as $kind => $cfg) {
        if ($done_work() >= $limit) {
            $reached_end = false;
            break;
        }
        if (!paintops_receipt_columns_ready($kind)) {
            continue;
        }
        $t     = paintops_table($cfg['table']);
        $after = 0;
        while ($done_work() < $limit) {
            if ($out_of_time()) {
                $reached_end = false;
                break 2;
            }
            $take  = $limit - $done_work();
            $where = '%i > 0 AND (%i IS NULL OR %i = %s) AND %i > %d';
            $args  = [$t, $cfg['att_col'], $cfg['file_col'], $cfg['file_col'], '', 'id', $after];
            if ($kind === 'job') {
                $where .= ' AND %i = %s';
                array_push($args, 'context', 'receipt');
            }
            array_push($args, 'id', $take);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the only interpolation is the literal clause assembled directly above; every identifier and value is bound
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, {$cfg['att_col']} AS att FROM %i WHERE {$where} ORDER BY %i ASC LIMIT %d",
                $args
            ));
            if (!$rows) {
                break; // this kind is walked to the end
            }

        foreach ((array) $rows as $row) {
            $after = max($after, (int) $row->id);
            if ($out_of_time()) {
                $reached_end = false;
                break 3;
            }
            $att = (int) $row->att;

            if ($att > 0 && get_post($att) === null) {
                // The attachment itself was deleted from the Media Library:
                // nothing can come back, so the row stops pointing at it.
                $wpdb->update($t, [$cfg['att_col'] => null], ['id' => (int) $row->id], ['%d'], ['%d']);
                $moved++;
                continue;
            }
            $path = $att > 0 ? (string) get_attached_file($att) : '';

            if ($path === '' || !is_file($path)) {
                // The file is not on the server right now. Until 1.2.081
                // this cleared the row and deleted the attachment on the
                // reasoning that the receipt was already lost; on a site
                // whose uploads are offloaded, being restored from a
                // backup, or on a mount that is briefly away, that turned
                // every receipt into a row pointing at nothing and
                // reported success. Now the row and the attachment are
                // left exactly as they are and counted so the card can say
                // so (review of 1.2.081).
                $missing++;
                continue;
            }

            // 1. COPY into private storage, leaving the original alone.
            $adopted = paintops_private_adopt_file($path, basename($path), true);
            if (is_wp_error($adopted)) {
                $failed++;
                continue;
            }

            // 2. POINT THE ROW AT THE COPY, and only then let go of the
            //    attachment. If this update fails the copy is orphaned,
            //    so it is cleaned up and the row is left exactly as it
            //    was for the next run to retry.
            $ok = $wpdb->update(
                $t,
                [$cfg['file_col'] => $adopted[0], $cfg['att_col'] => null],
                ['id' => (int) $row->id],
                ['%s', '%d'],
                ['%d']
            );
            if ($ok === false) {
                paintops_private_delete_file($adopted[0]);
                $failed++;
                continue;
            }

            // 3. NOW the public copy can go, along with every generated
            //    size WordPress made for it.
            wp_delete_attachment($att, true);
            $moved++;
        }
        }
    }

    // JOB PHOTOS, with whatever is left of the batch (1.2.081). The same
    // copy, point, delete order, plus the thumbnail; see
    // paintops_photo_migrate_row() in includes/photo-storage.php.
    if ($done_work() < $limit && $reached_end && function_exists('paintops_photo_migrate_row') && paintops_receipt_columns_ready('job')) {
        $after = 0;
        while ($done_work() < $limit) {
            if ($out_of_time()) {
                $reached_end = false;
                break;
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, attachment_id AS att FROM %i WHERE attachment_id > 0 AND (private_file IS NULL OR private_file = '') AND context <> 'receipt' AND id > %d ORDER BY id ASC LIMIT %d",
                paintops_table('job_photos'), $after, $limit - $done_work()
            ));
            if (!$rows) {
                break;
            }
            foreach ((array) $rows as $row) {
                $after = max($after, (int) $row->id);
                if ($out_of_time()) {
                    $reached_end = false;
                    break 2;
                }
                $res = paintops_photo_migrate_row((int) $row->id, (int) $row->att);
                if ($res === 'failed') {
                    $failed++;
                } elseif ($res === 'missing') {
                    $missing++;
                } elseif ($res === 'kept') {
                    $kept++;
                } else {
                    $moved++;
                }
            }
        }
    } elseif ($done_work() >= $limit) {
        $reached_end = false;
    }

    $counts = paintops_receipt_migration_counts();
    return ['moved' => $moved, 'kept' => $kept, 'missing' => $missing, 'failed' => $failed, 'remaining' => (int) $counts['total'], 'reached_end' => $reached_end];
}

/**
 * The migration card, for the Checkup screen.
 *
 * Renders nothing at all once there is nothing left to move, which is
 * the state every site reaches and then stays in.
 */
function paintops_receipt_migration_card(): string {
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        return '';
    }
    $counts = paintops_receipt_migration_counts();
    if ((int) $counts['total'] <= 0) {
        return '';
    }

    $n       = (int) $counts['total'];
    $photos  = (int) ($counts['photo'] ?? 0);
    $rcpts   = $n - $photos;
    $done    = (int) get_option('paintops_receipts_moved_total', 0);
    $fails   = (int) get_option('paintops_receipts_move_failed', 0);
    $kept    = (int) get_option('paintops_photos_kept_public', 0);
    // The last batch found nothing it could do (every row left is a file
    // that is not on the server right now): say so instead of offering a
    // button that would say the same thing again. The option holds the
    // count at that moment; a count that has changed since means there
    // is something new to try.
    $stalled = ((int) get_option('paintops_files_move_stalled', 0) === $n);
    $parts   = [];
    if ($photos > 0) {
        $parts[] = $photos === 1 ? 'one job photo' : number_format_i18n($photos) . ' job photos';
    }
    if ($rcpts > 0) {
        $parts[] = $rcpts === 1 ? 'one receipt image' : number_format_i18n($rcpts) . ' receipt images';
    }
    $what = implode(' and ', $parts);

    ob_start();
    ?>
    <div class="cs-financial-box po-receipt-move">
        <h3 style="margin-top:0;">Move <?php echo esc_html($photos > 0 && $rcpts > 0 ? 'photos and receipts' : ($photos > 0 ? 'photos' : 'receipts')); ?> into private storage</h3>
        <p class="description" style="margin-top:0;">
            <?php echo esc_html(ucfirst($what) . ($n === 1 ? ' is' : ' are') . ' still stored in your WordPress media library.'); ?>
            Anything in the media library sits at a web address that works for anyone who has it, signed in or not.
            Moving them puts each one behind the same permission check as the rest of PaintClarity<?php
                echo $photos > 0 ? ': a job photo opens for you and the crew on that job' : '';
                echo $rcpts > 0 ? ($photos > 0 ? ', a receipt' : ': a receipt') . ' for you and the person who filed it' : '';
            ?>, and for nobody else.
        </p>
        <p class="description">
            This runs in batches so it never ties up your site. You can stop after any batch and pick it up later.
            Everything you have already moved keeps working the whole time<?php echo $photos > 0 ? ', and a photo on an invoice still shows to the customer holding that invoice link' : ''; ?>.
            <?php if ($photos > 0) : ?>A photo that your website also uses (in a page or a gallery) is copied and left in the media library as well, so the website keeps it.<?php endif; ?>
        </p>
        <?php if ($done > 0 || $kept > 0 || $fails > 0) : ?>
            <p class="description"><strong translate="no" class="notranslate"><?php echo esc_html(number_format_i18n($done)); ?></strong> moved so far<?php
                echo $kept > 0 ? ', ' . esc_html(number_format_i18n($kept)) . ' copied and also left in the media library because your website uses them' : '';
                echo $fails > 0 ? ', ' . esc_html(number_format_i18n($fails)) . ' could not be moved and were left alone' : ''; ?>.</p>
        <?php endif; ?>
        <?php if ($stalled) : ?>
            <p class="description"><strong>Nothing more can be moved right now.</strong>
                <?php echo esc_html(($n === 1 ? 'The file for the remaining one is' : 'The files for the remaining ' . number_format_i18n($n) . ' are') . ' not on the server at the moment (an uploads folder that is offloaded, being restored, or missing). They were left exactly as they are; if the files come back, this card will offer the button again.'); ?>
            </p>
        <?php else : ?>
        <form method="post" style="margin:12px 0 0;">
            <?php paintops_nonce_field('paintops_move_receipts', 'paintops_move_receipts_nonce'); ?>
            <button type="submit" name="paintops_move_receipts" value="1" class="paintops-btn paintops-btn-primary">
                <?php echo esc_html($n <= 100 ? 'Move all ' . number_format_i18n($n) : 'Move the next 100'); ?>
            </button>
        </form>
        <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * Handle the migration button. Returns a notice, or '' when this request
 * did not carry the form.
 */
function paintops_receipt_migration_handle_post(): string {
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    if (empty($_POST['paintops_move_receipts'])) {
        $done = '';
        return $done;
    }
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_move_receipts_nonce'] ?? ''))), 'paintops_move_receipts')) {
        $done = '<div class="paintops-notice is-error">That request expired. Reload the page and try again.</div>';
        return $done;
    }
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        $done = '<div class="paintops-notice is-error">You do not have permission to move files.</div>';
        return $done;
    }

    $res = paintops_receipt_migrate_batch(100);

    $did = (int) $res['moved'] + (int) $res['kept'];
    update_option('paintops_receipts_moved_total', (int) get_option('paintops_receipts_moved_total', 0) + $did, false);
    if ((int) $res['kept'] > 0) {
        update_option('paintops_photos_kept_public', (int) get_option('paintops_photos_kept_public', 0) + (int) $res['kept'], false);
    }
    // The failure count is this batch's, not a running total: a clean
    // batch clears it, so the card does not repeat an old number forever.
    update_option('paintops_receipts_move_failed', (int) $res['failed'], false);
    // Every row left is a missing file: remember the count so the card
    // stops offering the button until that count changes.
    update_option('paintops_files_move_stalled', ($did === 0 && (int) $res['failed'] === 0 && (int) $res['missing'] > 0 && !empty($res['reached_end'])) ? (int) $res['remaining'] : 0, false);

    if ($did === 0 && (int) $res['failed'] === 0 && (int) $res['missing'] === 0) {
        $done = '<div class="paintops-notice is-success">There was nothing left to move.</div>';
        return $done;
    }
    if ($did === 0 && (int) $res['failed'] === 0) {
        $done = '<div class="paintops-notice is-warning">' . esc_html(number_format_i18n((int) $res['missing']) . ' file' . ((int) $res['missing'] === 1 ? ' is' : 's are') . ' not on the server right now, so nothing was moved. They were left exactly as they are.' . (empty($res['reached_end']) ? ' Press the button again to carry on past them.' : '')) . '</div>';
        return $done;
    }

    $msg = number_format_i18n((int) $res['moved']) . ' file' . ((int) $res['moved'] === 1 ? '' : 's') . ' moved into private storage.';
    if ((int) $res['kept'] > 0) {
        $msg .= ' ' . number_format_i18n((int) $res['kept']) . ' ' . ((int) $res['kept'] === 1 ? 'photo was' : 'photos were') . ' copied and also left in the media library because your website uses ' . ((int) $res['kept'] === 1 ? 'it' : 'them') . '.';
    }
    if ((int) $res['remaining'] > 0) {
        $msg .= ' ' . number_format_i18n((int) $res['remaining']) . ' still to go, press the button again to continue.';
    } else {
        $msg .= ' That was the last of them.';
    }
    if ((int) $res['missing'] > 0) {
        $msg .= ' ' . number_format_i18n((int) $res['missing']) . ' ' . ((int) $res['missing'] === 1 ? 'is' : 'are') . ' not on the server right now and ' . ((int) $res['missing'] === 1 ? 'was' : 'were') . ' left alone.';
    }
    if ((int) $res['failed'] > 0) {
        // Named plainly rather than buried: a file that would not move is
        // still exactly where it was, and pressing the button again is
        // the right next step.
        $msg .= ' ' . number_format_i18n((int) $res['failed']) . ' could not be moved and were left where they are.';
    }

    $done = '<div class="paintops-notice ' . (((int) $res['failed'] > 0 || (int) $res['missing'] > 0) ? 'is-warning' : 'is-success') . '">' . esc_html($msg) . '</div>';
    return $done;
}

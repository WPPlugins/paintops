<?php
/**
 * ---------------------------------------------------------------------
 * JOB PHOTOS, OUT OF THE MEDIA LIBRARY (1.2.081)
 * ---------------------------------------------------------------------
 *
 * Receipts left the media library in 1.2.058 (includes/receipt-storage.php)
 * and job PHOTOS stayed, on the reasoning that a photo of a finished fence
 * is the thing an owner wants to text to a customer and nothing on it is
 * private. The 2026-10-13 audit (decision 18, Mike: "these need to be moved
 * in a private folder on a future release. Same method as we did with
 * receipts") settled it the other way: a job photo shows the inside of
 * somebody's house, the address is on the job, and the media library sits
 * at a web address that works for anyone who has it, signed in or not.
 *
 * So a photo now lives in the same private directory as the receipts and
 * comes back out through ONE route, admin-post.php?action=paintops_photo,
 * that checks who is asking. The route is the only thing that knows where
 * the file is; nothing prints a file name or an uploads URL.
 *
 * ---------------------------------------------------------------------
 * HOW IT DIFFERS FROM A RECEIPT
 * ---------------------------------------------------------------------
 *
 *   who may open it   anyone who can view the JOB (the office, or a
 *                     painter assigned to it), not only the person who
 *                     filed it. The crew looks at each other's photos
 *                     all day; that was always the screen's own rule.
 *                     Receipts keep the 1.2.080 own-receipts line.
 *
 *   the thumbnail     a receipt is served at the size it was stored and
 *                     there are few of them. A job has up to a few dozen
 *                     photos and the gallery, the Before/After pairs and
 *                     the job page strip all show them small, on phones,
 *                     so every stored photo gets a second file beside it:
 *                     <stored>-thumb.<ext>, longest side capped by
 *                     paintops_photo_thumb_max(). ?size=thumb serves it.
 *
 *   no nonce          a receipt link carries a nonce and expires with
 *                     the day. A photo link does not: the route checks
 *                     the login and the job every time, so the nonce
 *                     bought nothing, and a stable address is what lets
 *                     the browser and the service worker cache a photo
 *                     for the painter standing in a basement with no
 *                     signal. The cache keeps only what the server
 *                     already agreed to send this person.
 *
 *   a customer        the invoice document can carry photos, and the
 *                     customer opens it signed out, holding only the
 *                     invoice token. For that one case the photo link
 *                     carries the invoice id and token, runs on the
 *                     site's front page like the invoice itself (so a
 *                     host that blocks /wp-admin/ to visitors does not
 *                     break it), and the route lets the photo through
 *                     when the token is right and the photo is one the
 *                     invoice names.
 *
 * ---------------------------------------------------------------------
 * THE TWO STATES, AS WITH RECEIPTS
 * ---------------------------------------------------------------------
 *
 * Existing sites have every photo in the media library. The move is the
 * same batched, resumable, copy-then-point-then-delete job the receipts
 * use, run from the same card on Checkup (see
 * paintops_receipt_migrate_batch()). Until it has run, a photo row has an
 * attachment id and no private file, and every reader below falls back to
 * the attachment exactly as before. DO NOT collapse the two branches until
 * a release has shipped that leaves no attachment ids behind.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Longest side of the thumbnail file stored beside each photo. */
function paintops_photo_thumb_max(): int {
    // 480 is sharp on a 100 to 200 pixel tile on a 2x or 3x phone screen
    // and about a tenth of the full file.
    return (int) apply_filters('paintops_photo_thumb_max', 480);
}

/** The thumbnail's file name for a stored photo: po-abc.jpg becomes po-abc-thumb.jpg. */
function paintops_photo_thumb_name(string $stored, string $suffix = 'thumb'): string {
    $stored = trim($stored);
    if ($stored === '') {
        return '';
    }
    $ext  = (string) pathinfo($stored, PATHINFO_EXTENSION);
    $stem = $ext !== '' ? substr($stored, 0, -(strlen($ext) + 1)) : $stored;
    return $stem . '-' . $suffix . ($ext !== '' ? '.' . $ext : '');
}

/**
 * Write the thumbnail for a stored photo. True when a thumbnail exists
 * afterwards (made now, or already there). False is not a failure of the
 * photo: a HEIC on a host whose image library cannot read it simply has no
 * thumbnail, and the route serves the full file in its place.
 */
function paintops_photo_make_thumb(string $stored): bool {
    $dir = paintops_private_dir();
    if ($dir === '' || $stored === '' || strpos($stored, '..') !== false || strpos($stored, '/') !== false) {
        return false;
    }
    $src   = $dir . '/' . $stored;
    $thumb = $dir . '/' . paintops_photo_thumb_name($stored);
    if (!is_file($src)) {
        return false;
    }
    if (is_file($thumb) && (int) filesize($thumb) > 0) {
        return true;
    }
    if (!function_exists('wp_get_image_editor')) {
        return false;
    }
    $editor = wp_get_image_editor($src);
    if (is_wp_error($editor)) {
        return false;
    }
    $max  = paintops_photo_thumb_max();
    $size = $editor->get_size();
    if (is_array($size) && max((int) $size['width'], (int) $size['height']) > $max) {
        if (is_wp_error($editor->resize($max, $max, false))) {
            return false;
        }
    }
    if (method_exists($editor, 'set_quality')) {
        $editor->set_quality(80);
    }
    // Written under a temporary name and renamed into place, so a request
    // that arrives mid-write never finds a half file under the real name,
    // and a write that dies (disk full) leaves nothing the route would
    // serve and cache for a day. The editor keeps the extension, which is
    // what tells it the format.
    $tmp   = $dir . '/' . paintops_photo_thumb_name($stored, 'thumb-' . wp_generate_password(6, false, false));
    $saved = $editor->save($tmp);
    if (is_wp_error($saved)) {
        return false;
    }
    $written = (!empty($saved['path']) && is_file($saved['path'])) ? (string) $saved['path'] : $tmp;
    clearstatcache(true, $written);
    if (!is_file($written) || (int) filesize($written) <= 0) {
        if (is_file($written)) {
            wp_delete_file($written);
        }
        return false;
    }
    if (!@rename($written, $thumb)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rename -- a thumbnail under the plugin's own private folder; a miss falls back to the full file
        wp_delete_file($written);
        return false;
    }
    @chmod($thumb, 0644); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort, the directory itself is denied
    clearstatcache(true, $thumb);
    return is_file($thumb) && (int) filesize($thumb) > 0;
}

/**
 * Take a photo that is already on disk (the upload handler has resized it
 * in place; the migration has the media-library file) into private
 * storage and make its thumbnail. Returns the stored name or a WP_Error.
 * $keep_source as in paintops_private_adopt_file().
 */
function paintops_photo_store_file(string $path, bool $keep_source = false) {
    $adopted = paintops_private_adopt_file($path, basename($path), $keep_source);
    if (is_wp_error($adopted)) {
        return $adopted;
    }
    paintops_photo_make_thumb($adopted[0]);
    return $adopted[0];
}

/** Delete a stored photo and its thumbnail. Safe with ''. */
function paintops_photo_delete_files(string $stored): void {
    $stored = trim($stored);
    if ($stored === '') {
        return;
    }
    paintops_private_delete_file(paintops_photo_thumb_name($stored));
    paintops_private_delete_file($stored);
}

/* =====================================================================
 * LINKS
 * ================================================================== */

/**
 * The link that serves one photo through the capability check.
 * $size is 'full' or 'thumb'. No nonce, on purpose (see the header).
 */
function paintops_photo_url(int $photo_id, string $size = 'full'): string {
    $args = ['action' => 'paintops_photo', 'id' => $photo_id];
    if ($size === 'thumb') {
        $args['size'] = 'thumb';
    }
    // The viewer's id rides along and the route ignores it: it makes the
    // browser's and the service worker's cache keys per person, so on a
    // shared phone one painter's cached photo is never handed to the next
    // (review of 1.2.081). The nonce did that for receipts.
    $uid = get_current_user_id();
    if ($uid > 0) {
        $args['u'] = $uid;
    }
    return add_query_arg($args, admin_url('admin-post.php'));
}

/**
 * The same photo for a customer holding an invoice. The invoice id and its
 * public token ride along, and the route checks the photo is one that
 * invoice carries. Only the invoice document builds these.
 *
 * ON THE FRONT END, NOT admin-post.php: a common hardening rule blocks
 * /wp-admin/ to visitors who are not signed in, and the customer is not.
 * The public quote and invoice pages already run on the site's front
 * page for the same reason (paintops_public_param()), so the customer's
 * photo link does too: ?paintclarity_photo=<row>&inv=..&token=..[&size=thumb].
 */
function paintops_photo_public_url(int $photo_id, object $invoice, string $size = 'full'): string {
    if (empty($invoice->id) || empty($invoice->public_token)) {
        return '';
    }
    $args = [
        (function_exists('paintops_public_param_key') ? paintops_public_param_key('photo') : 'paintclarity_photo') => $photo_id,
        'inv'   => (int) $invoice->id,
        'token' => (string) $invoice->public_token,
    ];
    if ($size === 'thumb') {
        $args['size'] = 'thumb';
    }
    return add_query_arg($args, home_url('/'));
}

/**
 * The front-end entry for the customer's photo link (init, before the
 * theme). Hands the id to the one serving function; everything else,
 * including the token check, is the same.
 */
function paintops_photo_public_request(): void {
    if (!function_exists('paintops_public_param')) {
        return;
    }
    $id = paintops_public_param('photo');
    if ($id === null) {
        return;
    }
    if (function_exists('paintops_noindex_header')) {
        paintops_noindex_header();
    }
    paintops_photo_serve((int) $id);
}
add_action('init', 'paintops_photo_public_request', 9);

/**
 * Everything a screen needs to show one private photo, in the shape
 * paintops_get_job_photos() returns: url (the thumbnail), full_url,
 * is_pdf (always false), private (always true).
 */
function paintops_photo_view(int $photo_id): array {
    return [
        'url'      => paintops_photo_url($photo_id, 'thumb'),
        'full_url' => paintops_photo_url($photo_id, 'full'),
        'is_pdf'   => false,
        'private'  => true,
    ];
}

/* =====================================================================
 * WHO MAY SEE A PHOTO
 * ================================================================== */

/**
 * The row a photo link names, read once per request. ['job', 'ctx',
 * 'file', 'att'] or null when the row is gone, which denies.
 */
function paintops_photo_row(int $photo_id): ?array {
    global $wpdb;
    static $cache = [];
    if ($photo_id <= 0) {
        return null;
    }
    if (array_key_exists($photo_id, $cache)) {
        return $cache[$photo_id];
    }
    $t = paintops_table('job_photos');
    $row = ($t === '') ? null : $wpdb->get_row($wpdb->prepare(
        "SELECT id, job_id, context, attachment_id, private_file FROM %i WHERE id = %d", $t, $photo_id), ARRAY_A);
    if (!$row) {
        $cache[$photo_id] = null;
        return null;
    }
    $cache[$photo_id] = [
        'job'  => (int) ($row['job_id'] ?? 0),
        'ctx'  => (string) ($row['context'] ?? ''),
        'file' => trim((string) ($row['private_file'] ?? '')),
        'att'  => (int) ($row['attachment_id'] ?? 0),
    ];
    return $cache[$photo_id];
}

/**
 * May the signed-in viewer open this photo? Anyone who can view the job.
 * A receipt row is never served here: it has its own route and a
 * narrower rule.
 */
function paintops_photo_can_view(array $row): bool {
    if ($row['ctx'] === 'receipt' || $row['job'] <= 0) {
        return false;
    }
    return is_user_logged_in()
        && function_exists('paintops_user_can_view_job')
        && paintops_user_can_view_job($row['job']);
}

/**
 * May the holder of an invoice link open this photo? Only when the token
 * matches the invoice, the invoice still stands, its link has not expired
 * under Settings > Privacy, and the photo is one the invoice names. The
 * same four things the public invoice page checks before it prints the
 * link, repeated here because a link can be copied out of that page.
 */
function paintops_photo_invoice_allows(int $photo_id, array $row, int $invoice_id, string $token): bool {
    if ($row['ctx'] === 'receipt' || $invoice_id <= 0 || $token === '' || !function_exists('paintops_get_invoice')) {
        return false;
    }
    $invoice = paintops_get_invoice($invoice_id);
    if (!$invoice || empty($invoice->public_token) || !hash_equals((string) $invoice->public_token, $token)) {
        return false;
    }
    if ((int) $invoice->job_id !== $row['job'] || (string) $invoice->status === 'void') {
        return false;
    }
    if (function_exists('paintops_public_link_is_expired') && function_exists('paintops_public_link_anchor')
        && paintops_public_link_is_expired(paintops_public_link_anchor((string) ($invoice->created_on ?? ''), 'invoice', (int) $invoice->id))) {
        return false;
    }
    $ids = array_map('intval', explode(',', (string) ($invoice->photo_ids ?? '')));
    return in_array($photo_id, $ids, true);
}

/* =====================================================================
 * SERVING
 * ================================================================== */

/**
 * The one way a private photo reaches a browser. The receipt route's four
 * rules, in the same order: who is asking before anything is read, the
 * file name from the row and still checked, an explicit type from the
 * allow-list with nosniff, inline only for what a browser should display.
 * A row that has not been moved yet is redirected to its media-library
 * URL, which is public anyway, so every caller builds one link shape.
 */
function paintops_photo_serve(int $id = 0): void {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only image route; who may read is decided by the login and the job below, or by an invoice token checked with hash_equals
    if ($id <= 0) {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    }
    $size  = (isset($_GET['size']) && $_GET['size'] === 'thumb') ? 'thumb' : 'full';
    $inv   = isset($_GET['inv']) ? (int) $_GET['inv'] : 0;
    $token = (isset($_GET['token']) && is_string($_GET['token'])) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    $row = $id > 0 ? paintops_photo_row($id) : null;

    // RULE 1: WHO IS ASKING, BEFORE ANYTHING IS READ. A missing row and a
    // refused viewer both answer the same way to someone signed out, so
    // the route does not confirm which photo ids exist.
    $allowed = $row !== null && (paintops_photo_can_view($row) || ($inv > 0 && paintops_photo_invoice_allows($id, $row, $inv, $token)));
    if (!$allowed) {
        if (!is_user_logged_in()) {
            status_header(403);
            wp_die('You need to be signed in to open this photo.', 'Not allowed', ['response' => 403]);
        }
        if ($row === null) {
            status_header(404);
            wp_die('That photo could not be found.', 'Not found', ['response' => 404]);
        }
        status_header(403);
        wp_die('You do not have permission to open this photo.', 'Not allowed', ['response' => 403]);
    }

    // A row that never moved: hand the browser the media-library URL it
    // would have used anyway, the generated medium size for a thumbnail.
    if ($row['file'] === '' && $row['att'] > 0) {
        $url = ($size === 'thumb') ? (string) wp_get_attachment_image_url($row['att'], 'medium') : '';
        if ($url === '') {
            $url = (string) wp_get_attachment_url($row['att']);
        }
        if ($url !== '') {
            wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the site's own uploads URL, built by WordPress
            exit;
        }
    }

    // RULE 2: THE NAME COMES FROM THE ROW, AND STILL GETS CHECKED.
    $stored = $row['file'];
    if ($stored === '' || strpos($stored, '..') !== false || strpos($stored, '/') !== false || strpos($stored, '\\') !== false) {
        status_header(404);
        wp_die('That photo is no longer on the server.', 'Not found', ['response' => 404]);
    }
    $dir = paintops_private_dir();
    if ($dir === '') {
        status_header(404);
        wp_die('That photo is no longer on the server.', 'Not found', ['response' => 404]);
    }
    $path = $dir . '/' . $stored;
    if ($size === 'thumb') {
        $thumb = $dir . '/' . paintops_photo_thumb_name($stored);
        if ((is_file($thumb) && (int) filesize($thumb) > 0) || paintops_photo_make_thumb($stored)) {
            $path = $thumb;
        }
    }
    if (!is_file($path)) {
        status_header(404);
        wp_die('That photo is no longer on the server.', 'Not found', ['response' => 404]);
    }

    // RULE 3: AN EXPLICIT TYPE FROM THE ALLOW-LIST, AND NO SNIFFING.
    $ext   = strtolower((string) pathinfo($stored, PATHINFO_EXTENSION));
    $types = paintops_private_allowed_types();
    if (!isset($types[$ext]) || $ext === 'pdf') {
        status_header(400);
        wp_die('That photo type cannot be opened.', 'Bad request', ['response' => 400]);
    }

    // RULE 4: INLINE ONLY FOR THINGS A BROWSER SHOULD DISPLAY.
    $inline   = in_array($ext, paintops_private_inline_types(), true);
    $filename = sanitize_file_name('job-photo-' . $id . ($size === 'thumb' ? '-thumb' : '') . '.' . $ext);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // Cacheable in this person's own browser only, for a day: a photo
    // never changes once filed, the address is stable, and the painter's
    // phone re-opens the same job page all day. The service worker keeps
    // its own copy as well (assets/js/paintops-sw-src.js).
    header('Content-Type: ' . $types[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $filename) . '"');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, max-age=86400');

    readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a verified file out of the plugin's private directory after the checks above
    exit;
}
// accepted_args 0: do_action() hands a callback an empty string when it
// has nothing to pass, and the id parameter is typed.
add_action('admin_post_paintops_photo', 'paintops_photo_serve', 10, 0);
add_action('admin_post_nopriv_paintops_photo', 'paintops_photo_serve', 10, 0);

/* =====================================================================
 * MOVING WHAT IS ALREADY THERE
 * ================================================================== */

/** The path of a legacy attachment's generated 'medium' file, or ''. */
function paintops_photo_attachment_medium_path(int $attachment_id): string {
    $full = (string) get_attached_file($attachment_id);
    $meta = wp_get_attachment_metadata($attachment_id);
    if ($full === '' || !is_array($meta) || empty($meta['sizes']['medium']['file'])) {
        return '';
    }
    $path = dirname($full) . '/' . (string) $meta['sizes']['medium']['file'];
    return is_file($path) ? $path : '';
}

/**
 * Is this attachment used anywhere else on the site? Job photos sat in
 * the media library until now, and the media library lets an owner put
 * any of them in a page, a gallery block or a featured image. Such a
 * file is COPIED into private storage and the attachment is left where
 * it is, so the website keeps its pictures. Three signs are checked: an
 * attachment parent, a featured-image meta naming it, and the file's
 * base name or wp-image-<id> inside any published content.
 */
function paintops_photo_attachment_in_use(int $attachment_id, string $path): bool {
    global $wpdb;
    $post = get_post($attachment_id);
    if (!$post) {
        return false;
    }
    if ((int) $post->post_parent > 0) {
        return true;
    }

    // HOW CONTENT REFERS TO AN UPLOAD, and nothing looser: a URL carries
    // "/<stem>." (the original) or "/<stem>-" (a generated size), and a
    // block or classic editor image carries class wp-image-<id> followed
    // by a quote or a space. A bare "<stem>" was matching the word
    // "image" on every page for a phone photo called image.jpg (review).
    // When WordPress kept a -scaled or -rotated original, the sizes use
    // the plain stem, so both stems are tried.
    $stems = [];
    $stem  = (string) pathinfo(basename($path), PATHINFO_FILENAME);
    if ($stem !== '') {
        $stems[] = $stem;
        $plain = preg_replace('/-(?:scaled|rotated)$/', '', $stem);
        if ($plain !== $stem && $plain !== '') {
            $stems[] = $plain;
        }
    }
    $patterns = [
        '%' . $wpdb->esc_like('wp-image-' . $attachment_id . '"') . '%',
        '%' . $wpdb->esc_like('wp-image-' . $attachment_id . ' ') . '%',
    ];
    foreach ($stems as $st) {
        $patterns[] = '%' . $wpdb->esc_like('/' . $st . '.') . '%';
        $patterns[] = '%' . $wpdb->esc_like('/' . $st . '-') . '%';
    }
    $or = implode(' OR ', array_fill(0, count($patterns), 'post_content LIKE %s'));

    // Posts and pages.
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $or is a list of "post_content LIKE %s" built above; every value is bound
    $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type NOT IN ('attachment', 'revision') AND post_status <> 'trash' AND ({$or})", $patterns));
    if ($n === null || $wpdb->last_error !== '' || (int) $n > 0) {
        return true; // a query that failed reads as "in use": never delete on a guess
    }

    // Featured images, page-builder and custom-field data (Elementor, ACF
    // galleries, image fields) live in postmeta as the id or the URL. The
    // bare id is matched only under a key that names a picture (any
    // numeric meta, an edit lock or a menu item's object id, would
    // otherwise collide with an attachment id all the time); a URL or an
    // image class is matched under any key.
    $or_meta  = str_replace('post_content LIKE', 'meta_value LIKE', $or);
    $key_like = [];
    foreach (['thumbnail', 'image', 'photo', 'gallery', 'logo', 'picture', 'background', 'banner', 'hero', 'media', 'attachment'] as $w) {
        $key_like[] = '%' . $wpdb->esc_like($w) . '%';
    }
    $key_or = implode(' OR ', array_fill(0, count($key_like), 'meta_key LIKE %s'));
    // An attachment's own rows (_wp_attached_file, _wp_attachment_metadata,
    // its alt text) name the file by definition and are not a use of it.
    $args   = array_merge([$wpdb->esc_like('_wp_attach') . '%', (string) $attachment_id], $key_like, $patterns);
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
    $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key NOT LIKE %s AND ((meta_value = %s AND ({$key_or})) OR ({$or_meta}))", $args));
    if ($n === null || $wpdb->last_error !== '' || (int) $n > 0) {
        return true;
    }

    // Widgets, the customizer and theme settings live in options.
    $or_opt = str_replace('post_content LIKE', 'option_value LIKE', $or);
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
    $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND ({$or_opt})", array_merge([$wpdb->esc_like('_transient') . '%', $wpdb->esc_like('_site_transient') . '%'], $patterns)));
    if ($n === null || $wpdb->last_error !== '' || (int) $n > 0) {
        return true;
    }
    return false;
}

/**
 * A legacy photo the private store would refuse as it is (a BMP, a TIFF,
 * an AVIF, a file over the cap) is re-saved as a JPEG through the image
 * editor into a temporary file, which the caller adopts. '' when it
 * cannot be converted on this host.
 */
function paintops_photo_convertible_copy(string $path): string {
    if (!function_exists('wp_get_image_editor')) {
        return '';
    }
    $max    = function_exists('paintops_job_photo_max_dimension') ? paintops_job_photo_max_dimension() : 1600;
    $editor = wp_get_image_editor($path);
    if (is_wp_error($editor)) {
        // WordPress's editors do not take a BMP even where GD can read
        // one; go straight to GD for that one type.
        if (strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) === 'bmp' && function_exists('imagecreatefrombmp') && function_exists('imagejpeg')) {
            $im = @imagecreatefrombmp($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a false here is handled on the next line
            if (!$im) {
                return '';
            }
            $w = imagesx($im); $h = imagesy($im);
            if (max($w, $h) > $max) {
                $scaled = ($w >= $h) ? imagescale($im, $max) : imagescale($im, (int) round($w * $max / $h), $max);
                if ($scaled) {
                    imagedestroy($im);
                    $im = $scaled;
                }
            }
            $tmp = trailingslashit(get_temp_dir()) . 'po-convert-' . wp_generate_password(12, false, false) . '.jpg';
            $ok  = imagejpeg($im, $tmp, function_exists('paintops_job_photo_jpeg_quality') ? paintops_job_photo_jpeg_quality() : 82);
            imagedestroy($im);
            return ($ok && is_file($tmp)) ? $tmp : '';
        }
        return '';
    }
    $size = $editor->get_size();
    if (is_array($size) && max((int) $size['width'], (int) $size['height']) > $max) {
        $editor->resize($max, $max, false);
    }
    if (method_exists($editor, 'set_quality')) {
        $editor->set_quality(function_exists('paintops_job_photo_jpeg_quality') ? paintops_job_photo_jpeg_quality() : 82);
    }
    $tmp   = trailingslashit(get_temp_dir()) . 'po-convert-' . wp_generate_password(12, false, false) . '.jpg';
    $saved = $editor->save($tmp, 'image/jpeg');
    if (is_wp_error($saved) || empty($saved['path']) || !is_file($saved['path'])) {
        return '';
    }
    return (string) $saved['path'];
}

/**
 * Move one legacy photo (an attachment row) into private storage.
 *
 * COPY, POINT THE ROW, THEN THE THUMBNAIL, THEN THE ATTACHMENT. The row
 * is updated before the thumbnail is made because a batch that is killed
 * mid-way (a slow host resizing a hundred HEICs) must leave rows that
 * already find their copy; the route makes a missing thumbnail on demand.
 *
 * Returns one of:
 *   moved    the private copy is the only copy now.
 *   kept     the private copy is in place but the attachment was left in
 *            the media library, because the website uses it (see
 *            paintops_photo_attachment_in_use()) or WordPress would not
 *            delete it. The row no longer points at it.
 *   missing  the attachment's file is not on the server right now. The
 *            row and the attachment are LEFT ALONE: a site whose uploads
 *            folder is offloaded, being restored, or briefly unmounted
 *            must not have every photo turned into a row that points at
 *            nothing and reported as moved.
 *   gone     the attachment itself was deleted from the Media Library,
 *            so nothing can come back: the row's attachment id is
 *            cleared so the row stops being counted. Nothing is deleted.
 *   failed   the copy or the row update did not work; nothing changed.
 */
function paintops_photo_migrate_row(int $photo_id, int $attachment_id): string {
    global $wpdb;
    $t = paintops_table('job_photos');

    if ($attachment_id <= 0 || get_post($attachment_id) === null) {
        $wpdb->update($t, ['attachment_id' => null], ['id' => $photo_id], ['%d'], ['%d']);
        return 'gone';
    }
    $path = (string) get_attached_file($attachment_id);
    if ($path === '' || !is_file($path)) {
        return 'missing';
    }

    // 1. COPY into private storage, leaving the original alone. A type
    //    the store refuses is converted to a JPEG first (the media
    //    library took any image; the private store takes the few every
    //    browser shows).
    $adopted = paintops_private_adopt_file($path, basename($path), true);
    if (is_wp_error($adopted)) {
        $converted = paintops_photo_convertible_copy($path);
        if ($converted === '') {
            return 'failed';
        }
        $adopted = paintops_private_adopt_file($converted, basename($converted), false);
        if (is_wp_error($adopted)) {
            wp_delete_file($converted);
            return 'failed';
        }
    }
    $stored = $adopted[0];

    // 2. POINT THE ROW AT THE COPY.
    $ok = $wpdb->update($t, ['private_file' => $stored, 'attachment_id' => null], ['id' => $photo_id], ['%s', '%d'], ['%d']);
    if ($ok === false) {
        paintops_photo_delete_files($stored);
        return 'failed';
    }

    // 3. THE THUMBNAIL: WordPress already made a 'medium' for most of
    //    these, so copy that rather than resizing again; make one only
    //    when it is missing (a HEIC, a converted file, a site whose medium
    //    size was switched off). A miss here costs nothing: the route
    //    makes it on demand.
    $medium = paintops_photo_attachment_medium_path($attachment_id);
    $dir    = paintops_private_dir();
    $thumb  = $dir !== '' ? $dir . '/' . paintops_photo_thumb_name($stored) : '';
    $copied = false;
    if ($medium !== '' && $thumb !== '' && strtolower((string) pathinfo($medium, PATHINFO_EXTENSION)) === strtolower((string) pathinfo($stored, PATHINFO_EXTENSION))) {
        $copied = @copy($medium, $thumb); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy -- falls through to a fresh resize
        if ($copied) {
            @chmod($thumb, 0644); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort
        }
    }
    if (!$copied) {
        paintops_photo_make_thumb($stored);
    }

    // 4. NOW the public copy can go, with every generated size, unless
    //    the website is using it.
    if (paintops_photo_attachment_in_use($attachment_id, $path)) {
        return 'kept';
    }
    $deleted = wp_delete_attachment($attachment_id, true);
    return $deleted ? 'moved' : 'kept';
}

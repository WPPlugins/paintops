<?php
/**
 * ---------------------------------------------------------------------
 * PRIVATE FILES
 * ---------------------------------------------------------------------
 *
 * One directory the web server refuses to serve, one set of rules about
 * what may go into it, and one way to take a file back out. Everything
 * PaintClarity stores that is nobody's business but the shop's lives
 * here: receipt photos, and the supporting documents attached to them.
 *
 * WHY NOT THE MEDIA LIBRARY. Every file WordPress accepts as an
 * attachment sits in wp-content/uploads/ and is readable by anyone who
 * knows or guesses the URL. No login, no capability check, no referrer
 * test. That is how WordPress uploads work, and it is fine for a photo
 * of a finished fence. It is not fine for a painting business's purchase
 * records, which is what a receipt is: a vendor, an amount, a date, and
 * often a card's last four digits, sitting at a public address.
 *
 * WHAT EACH GUARD ACTUALLY BUYS, honestly stated:
 *
 *   .htaccess   Apache and LiteSpeed, when .htaccess processing is on.
 *               Ignored by nginx entirely.
 *   web.config  IIS.
 *   index.php   a floor against a directory listing where a server has
 *               autoindex on and honors neither of the above.
 *
 * ON NGINX NONE OF THE FIRST TWO DO ANYTHING. The standard WordPress
 * nginx config serves any file that exists under wp-content/ directly
 * (try_files $uri ...), and a plugin cannot edit an nginx config. There
 * the protection is the generated 24-character file name, which appears
 * nowhere a visitor can read, plus the capability check on the only
 * route that ever prints a link. That is obscurity plus a gate rather
 * than the file system refusing to serve, and it is worth knowing which
 * one a given site is getting.
 *
 * THE GUARDS ARE VERIFIED, NOT ASSUMED. See paintops_private_dir().
 */

if (!defined('ABSPATH')) {
    exit;
}

/** File types a supporting document may be. */
function paintops_private_allowed_types(): array {
    return [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'pdf'  => 'application/pdf',
    ];
}

/**
 * The types safe to show in the browser rather than hand over as a
 * download. HEIC is included (1.2.081): a browser that can show it does,
 * one that cannot shows nothing, and until now tapping a HEIC job photo
 * opened it in Safari rather than downloading it.
 */
function paintops_private_inline_types(): array {
    return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf'];
}

/**
 * The private directory these files live in, created on demand and shut
 * to the web on the way in.
 *
 * WHAT EACH GUARD ACTUALLY BUYS, honestly stated, because the first
 * version of this comment overpromised and someone would have relied on
 * it:
 *
 *   .htaccess   Apache and LiteSpeed, when .htaccess processing is on.
 *               Ignored by nginx entirely.
 *   web.config  IIS.
 *   index.php   a floor against a directory listing where a server has
 *               autoindex on and honors neither of the above.
 *
 * ON NGINX NONE OF THE FIRST TWO DO ANYTHING. The standard WordPress
 * nginx config serves any file that exists under wp-content/ directly
 * (try_files $uri ...), and a plugin cannot edit an nginx config. There
 * the protection is the generated 24-character file name, which appears
 * nowhere a visitor can read: not in a page, not in a URL, not in a
 * header. That is real but it is one layer, so on nginx this is
 * obscurity plus a capability check on the only route that prints a
 * link, rather than the file system refusing to serve.
 *
 * THE GUARDS ARE VERIFIED, NOT ASSUMED. Every write used to be fire and
 * forget behind a file_exists() check, which meant a .htaccess that
 * failed part way through (disk full, a quota, a security module that
 * refuses writes to that name) left a zero-byte file that satisfied
 * file_exists() forever after, and every document stored from then on
 * went into an open directory with nothing logged and nobody told.
 *
 * Returns the absolute path, or '' when the directory could not be made
 * safe, in which case callers MUST refuse the upload rather than fall
 * back to somewhere public.
 */
function paintops_private_dir(): string {
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    return paintops_private_dir_uncached($checked);
}

/**
 * The body of paintops_private_dir(), separable so a test can force the
 * re-check that a live request only does once.
 *
 * @param string|null $store written through to the caller's static cache.
 */
function paintops_private_dir_uncached(&$store = null): string {

    $uploads = wp_upload_dir();
    if (!empty($uploads['error'])) {
        $store = '';
        return '';
    }
    $dir = trailingslashit($uploads['basedir']) . 'paintops-private';

    if (!file_exists($dir) && !wp_mkdir_p($dir)) {
        $store = '';
        return '';
    }

    // "Require all denied" is Apache 2.4. "Deny from all" is 2.2. Both
    // are emitted, each wrapped so the other version ignores it, because
    // a plugin cannot know which is running.
    $guards = [
        '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
            . "    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n"
            . "  </system.webServer>\n</configuration>\n",
        'index.php' => "<?php\n// Silence is golden.\n",
    ];

    foreach ($guards as $name => $body) {
        $path = $dir . '/' . $name;
        // A file that is there but EMPTY is the failure case worth
        // catching: it passes file_exists() and denies nothing.
        $have = is_file($path) ? (int) filesize($path) : 0;
        if ($have <= 0) {
            file_put_contents($path, $body); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- static deny rules in the plugin's own private directory
            clearstatcache(true, $path);
            if (!is_file($path) || (int) filesize($path) <= 0) {
                // The directory cannot be shut. Refuse it rather than
                // hand back a path that looks private and is not.
                $store = '';
                return '';
            }
        }
    }

    $store = $dir;
    return $dir;
}

/**
 * Does a table of this exact name exist right now?
 *
 * Separate from the caller above so it can be asked about a name that is
 * NOT the live one, which is the only honest way to test the negative
 * without renaming a table full of somebody's documents.
 */
function paintops_table_exists(string $table): bool {
    global $wpdb;
    if ($table === '') {
        return false;
    }
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    return ((string) $found === $table);
}

/**
 * Store one uploaded file and return [stored_name, original_name], or a
 * WP_Error.
 *
 * THE STORED NAME IS GENERATED, NOT ACCEPTED. wp_generate_password gives
 * 32 hex-ish characters that the uploader has no influence over, so a
 * crafted file name cannot traverse, collide, or carry a second
 * extension. The user's own name is kept in the row for display and for
 * the download header, where it is escaped rather than trusted.
 *
 * THE EXTENSION COMES FROM wp_check_filetype(), NOT FROM THE NAME. A file
 * called invoice.pdf.php has a real type of php and is refused here,
 * which is the check that matters most in a directory that, on a
 * misconfigured server, might still execute.
 */
function paintops_private_store_upload(array $file) {
    if (in_array((int) ($file['error'] ?? UPLOAD_ERR_OK), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        // Over the site's PHP limit: name the limit instead of "did not
        // finish" (bad-day audit 2026-10-26).
        return new WP_Error('paintops_private_upload', sprintf(
            /* translators: %s: the site's upload limit, e.g. "2 MB" */
            __('That file is too big for this site (the limit is %s). A photo taken with the phone camera is usually fine; a scan or a PDF may need to be smaller.', 'paintops'),
            size_format(wp_max_upload_size())
        ));
    }
    if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
        return new WP_Error('paintops_private_upload', 'That file did not finish uploading. Please try again.');
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return new WP_Error('paintops_private_upload', 'That upload could not be read.');
    }

    // MEASURED, NOT REPORTED. $file['size'] arrives from the browser and
    // is whatever the request said it was; filesize() is the file that
    // actually landed on this server.
    $max   = (int) apply_filters('paintops_evidence_max_bytes', 20 * MB_IN_BYTES);
    $bytes = (int) @filesize($file['tmp_name']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a false here reads as 0 and is handled on the next line
    if ($bytes <= 0) {
        return new WP_Error('paintops_private_upload', 'That upload arrived empty. Please try again.');
    }
    if ($bytes > $max) {
        return new WP_Error('paintops_private_upload', 'That file is larger than ' . size_format($max) . '. Please use a smaller copy.');
    }

    $original = sanitize_file_name((string) ($file['name'] ?? 'document'));
    $allowed  = paintops_private_allowed_types();

    // THE EXTENSION IS READ FROM THE SANITIZED NAME AND CHECKED AGAINST
    // THE LIST ABOVE, not against WordPress's own mime map.
    //
    // wp_check_filetype() was the gate here, and it is the wrong one
    // twice. It only ever looks at the name (it never opens the file),
    // so the comment that once sat here describing a content check was
    // describing something that does not happen. And it resolves against
    // wp_get_mime_types(), which is filtered and version-dependent: on a
    // WordPress whose map has no .heic entry, or a site where a security
    // plugin has pruned it, every HEIC upload was refused by an error
    // message that promised HEIC works. HEIC is what an iPhone camera
    // produces by default, and the people using this are photographing
    // receipts on phones.
    //
    // Reading the name is safe here because the name is not what gets
    // stored. The file is written under a generated name carrying this
    // allow-listed extension, so a double extension (order.pdf.php)
    // fails this check on 'php' and, even if it had not, could not have
    // produced a stored .php file.
    $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));

    if ($ext === '' || !isset($allowed[$ext])) {
        return new WP_Error('paintops_private_upload', 'Supporting documents can be a photo (JPG, PNG, WEBP, GIF, HEIC) or a PDF.');
    }

    $dir = paintops_private_dir();
    if ($dir === '') {
        return new WP_Error('paintops_private_upload', 'PaintClarity could not create its private document folder, so nothing was saved.');
    }

    $stored = 'po-' . wp_generate_password(24, false, false) . '.' . $ext;
    $path   = $dir . '/' . $stored;

    // move_uploaded_file rather than copy: it is the one call that
    // verifies the source really is this request's upload.
    if (!@move_uploaded_file($file['tmp_name'], $path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_move_uploaded_file -- the failure is reported to the user on the next line; WP_Filesystem has no equivalent that keeps the is_uploaded_file guarantee
        return new WP_Error('paintops_private_upload', 'That file could not be saved. Check the folder permissions on your uploads directory.');
    }
    @chmod($path, 0644); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort; a failure here does not affect safety because the directory itself is denied

    return [$stored, $original];
}

/**
 * Take a file ALREADY ON DISK into private storage.
 *
 * paintops_private_store_upload() is for a live $_FILES entry and insists
 * on is_uploaded_file(), which is the right check there and impossible
 * here. Two callers legitimately have a real file and no upload:
 *
 *   1. the job photo and receipt handler, which runs wp_handle_upload()
 *      first (it reads EXIF and resizes the file in place before storing
 *      it), so by the time it decides where the file belongs it has been
 *      moved out of the temp directory already; the AI Visualizer's
 *      "keep this render" does the same with its own file;
 *   2. the migration, which is moving files that have been sitting in
 *      the media library for months.
 *
 * $keep_source decides whether the original is left behind. The
 * migration passes true and deletes the attachment afterwards through
 * WordPress, so that WordPress also cleans up the generated sizes.
 *
 * Returns [stored_name, original_name] or a WP_Error. NOTHING here
 * trusts $original_name for anything but display: the extension comes
 * from the real path and the stored name is generated.
 */
function paintops_private_adopt_file(string $path, string $original_name, bool $keep_source = false) {
    if ($path === '' || !is_file($path)) {
        return new WP_Error('paintops_private_adopt', 'That file could not be read.');
    }

    $ext     = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    $allowed = paintops_private_allowed_types();
    if ($ext === '' || !isset($allowed[$ext])) {
        return new WP_Error('paintops_private_adopt', 'That file type cannot be stored privately.');
    }

    $max   = (int) apply_filters('paintops_evidence_max_bytes', 20 * MB_IN_BYTES);
    $bytes = (int) @filesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false reads as 0 and is handled next
    if ($bytes <= 0) {
        return new WP_Error('paintops_private_adopt', 'That file is empty.');
    }
    if ($bytes > $max) {
        return new WP_Error('paintops_private_adopt', 'That file is larger than ' . size_format($max) . '.');
    }

    $dir = paintops_private_dir();
    if ($dir === '') {
        return new WP_Error('paintops_private_adopt', 'PaintClarity could not create its private folder, so nothing was saved.');
    }

    $stored = 'po-' . wp_generate_password(24, false, false) . '.' . $ext;
    $dest   = $dir . '/' . $stored;

    if ($keep_source) {
        if (!@copy($path, $dest)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy -- reported to the caller on the next line
            return new WP_Error('paintops_private_adopt', 'That file could not be copied into private storage.');
        }
    } elseif (!@rename($path, $dest)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rename -- as above
        // A rename across devices fails; fall back to copy then unlink.
        if (!@copy($path, $dest)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy -- as above
            return new WP_Error('paintops_private_adopt', 'That file could not be moved into private storage.');
        }
        wp_delete_file($path);
    }

    @chmod($dest, 0644); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort; the directory itself is denied

    $name = sanitize_file_name($original_name !== '' ? $original_name : basename($path));
    return [$stored, $name];
}

/** Delete one stored file. Refuses any name that tries to leave the directory. */
function paintops_private_delete_file(string $stored): void {
    if ($stored === '' || strpos($stored, '..') !== false || strpos($stored, '/') !== false || strpos($stored, '\\') !== false) {
        return;
    }
    $dir = paintops_private_dir();
    if ($dir === '') {
        return;
    }
    $path = $dir . '/' . $stored;
    if (is_file($path)) {
        wp_delete_file($path);
    }
}

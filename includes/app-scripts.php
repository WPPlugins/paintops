<?php
/**
 * Keep other plugins' front-end scripts and styles off the app page
 * (1.2.067, Mike's ask after Rank Math's Frontend Stats Bar made every app
 * screen jump: it inserts a bar for logged-in admins, asks its API for the
 * post's stats, gets a 404 on the app page and removes the bar again).
 *
 * The app page is a private, noindex workspace, so an SEO plugin, a chat
 * widget, a cookie banner or a page builder's front-end bundle has no job
 * there and only adds weight and surprises. On an app page request every
 * enqueued script and style whose file lives under wp-content/plugins/ in a
 * folder other than ours is dequeued before it prints.
 * WordPress core, the active theme, must-use plugins and anything loaded from
 * another host (Cloudflare Turnstile, fonts) are left alone, and so is any
 * plugin folder named in the exceptions box under Settings > Appearance >
 * Navigation. Scripts a plugin prints straight into wp_head() without
 * enqueueing are out of reach of this and stay.
 *
 * Runs at the end of wp_enqueue_scripts and again right before each print
 * pass (head styles, head scripts, footer scripts) so a plugin that enqueues
 * late, from wp_footer for example, is caught too. Off switch and exceptions
 * are plain options; nothing here touches the rest of the site or wp-admin.
 */

if (!defined('ABSPATH')) {
    exit;
}

function paintops_app_isolation_enabled(): bool {
    return get_option('paintops_app_isolation', '1') === '1';
}

/**
 * Plugin folder names (as under wp-content/plugins/) whose assets may stay on
 * the app page. Stored one per line or comma separated; returned lower-case.
 *
 * @return string[]
 */
function paintops_app_isolation_allow(): array {
    $raw = (string) get_option('paintops_app_isolation_allow', '');
    return paintops_app_isolation_parse_allow($raw);
}

/**
 * @return string[]
 */
function paintops_app_isolation_parse_allow(string $raw): array {
    $parts = preg_split('/[\s,]+/', strtolower($raw));
    $out = array();
    foreach ((array) $parts as $p) {
        $p = trim($p, " \t\n\r\0\x0B/");
        if ($p === '' || !preg_match('/^[a-z0-9._\-]+$/', $p)) {
            continue;
        }
        $out[$p] = true;
    }
    return array_keys($out);
}

/**
 * The plugin folder a registered asset src lives in, or '' when the file is
 * not under wp-content/plugins/ (core, theme, mu-plugins, another host).
 */
function paintops_app_isolation_plugin_folder(string $src): string {
    if ($src === '') {
        return '';
    }
    $base = plugins_url(); // e.g. https://site.com/wp-content/plugins
    $candidates = array($base);
    $host_less = preg_replace('#^https?:#i', '', $base); // //site.com/wp-content/plugins
    if (is_string($host_less) && $host_less !== $base) {
        $candidates[] = $host_less;
    }
    $path_only = (string) wp_parse_url($base, PHP_URL_PATH); // /wp-content/plugins
    if ($path_only !== '' && $path_only !== $base) {
        $candidates[] = $path_only;
    }
    foreach ($candidates as $prefix) {
        $prefix = rtrim($prefix, '/') . '/';
        if (stripos($src, $prefix) === 0) {
            $rest = substr($src, strlen($prefix));
            $folder = strtolower(strtok($rest, '/?'));
            return is_string($folder) ? $folder : '';
        }
    }
    return '';
}

/**
 * Our own folder name(s): whatever the plugin was installed as (paintops on
 * wp.org, paintops-premium from Freemius) plus both spellings in case a site
 * carries one copy and loads assets from the other.
 *
 * @return string[]
 */
function paintops_app_isolation_own_folders(): array {
    $own = array('paintops', 'paintops-premium');
    $own[] = strtolower(basename(dirname(PAINTOPS_PLUGIN_FILE)));
    return array_values(array_unique($own));
}

/**
 * Decide, for one handle, whether it belongs to another plugin that is not
 * on the exceptions list.
 */
function paintops_app_isolation_should_strip(string $src, array $own, array $allow): bool {
    $folder = paintops_app_isolation_plugin_folder($src);
    if ($folder === '') {
        return false;
    }
    if (in_array($folder, $own, true) || in_array($folder, $allow, true)) {
        return false;
    }
    return true;
}

/**
 * Dequeue third-party plugin assets from one dependency
 * registry (scripts or styles). Returns the handles removed.
 *
 * @return string[]
 */
function paintops_app_isolation_strip_registry(WP_Dependencies $reg, array $own, array $allow): array {
    $removed = array();
    foreach ((array) $reg->queue as $handle) {
        $handle = (string) $handle;
        if (!isset($reg->registered[$handle])) {
            continue;
        }
        $src = (string) $reg->registered[$handle]->src;
        if (!paintops_app_isolation_should_strip($src, $own, $allow)) {
            continue;
        }
        // Dequeue only, never deregister: a theme script that happens to
        // depend on a plugin handle keeps working (the dependency prints with
        // it) instead of vanishing with no error.
        $reg->dequeue($handle);
        $removed[] = $handle;
    }
    return $removed;
}

/**
 * The hook body. Safe to run several times per request; each pass only sees
 * what is queued at that moment.
 */
function paintops_app_isolation_strip(): void {
    static $seen = array();
    if (is_admin() || !paintops_app_isolation_enabled()) {
        return;
    }
    if (!function_exists('paintops_is_app_page_request') || !paintops_is_app_page_request()) {
        return;
    }
    $own = paintops_app_isolation_own_folders();
    $allow = paintops_app_isolation_allow();
    $removed = array_merge(
        paintops_app_isolation_strip_registry(wp_scripts(), $own, $allow),
        paintops_app_isolation_strip_registry(wp_styles(), $own, $allow)
    );
    if ($removed) {
        $seen = array_values(array_unique(array_merge($seen, $removed)));
        // Remembered for the settings screen so an admin can see what was
        // kept off the app page and name a folder in the exceptions box.
        paintops_app_isolation_remember($seen);
    }
}

/**
 * The "what was kept off the app page" record, written only when it would
 * change (a handle not seen before, or a record older than an hour), not
 * on every app page view (audit 2026-10-13: a transient write per view on
 * a busy site is a database write per view for nothing).
 */
function paintops_app_isolation_remember(array $handles): void {
    static $known = null;
    if ($known === null) {
        $last  = get_transient('paintops_app_isolation_last');
        $known = array(
            'when'    => (is_array($last) && !empty($last['when'])) ? (int) $last['when'] : 0,
            'handles' => (is_array($last) && !empty($last['handles'])) ? array_values((array) $last['handles']) : array(),
        );
    }
    $merged = array_values(array_unique(array_merge($known['handles'], array_map('strval', $handles))));
    if (count($merged) === count($known['handles']) && $known['when'] > time() - HOUR_IN_SECONDS) {
        return;
    }
    $known = array('when' => time(), 'handles' => $merged);
    set_transient('paintops_app_isolation_last', $known, DAY_IN_SECONDS);
}

/**
 * Handles some KEPT script or style depends on, so the print-time filter
 * below leaves them alone (audit 2026-10-13): the dequeue pass promises
 * that "a theme script that happens to depend on a plugin handle keeps
 * working", and the tag filter was then stripping that very dependency at
 * print time. Computed once per registry from everything queued that is
 * not itself being stripped, following dependencies all the way down.
 */
function paintops_app_isolation_kept_deps($reg, array $own, array $allow): array {
    $keep = array();
    if (!is_object($reg) || empty($reg->queue)) {
        return $keep;
    }
    $walk = function (string $handle, int $depth) use (&$walk, &$keep, $reg): void {
        if ($depth > 20 || empty($reg->registered[$handle]) || isset($keep[$handle])) {
            return;
        }
        $keep[$handle] = true;
        foreach ((array) $reg->registered[$handle]->deps as $dep) {
            $walk((string) $dep, $depth + 1);
        }
    };
    foreach ((array) $reg->queue as $handle) {
        $handle = (string) $handle;
        if (empty($reg->registered[$handle])) {
            continue;
        }
        $src = (string) $reg->registered[$handle]->src;
        if ($src !== '' && paintops_app_isolation_should_strip($src, $own, $allow)) {
            continue; // stripped itself, so what it depends on is not kept on its account
        }
        foreach ((array) $reg->registered[$handle]->deps as $dep) {
            $walk((string) $dep, 1);
        }
    }
    return $keep;
}
add_action('wp_enqueue_scripts', 'paintops_app_isolation_strip', PHP_INT_MAX);
add_action('wp_print_styles', 'paintops_app_isolation_strip', 0);
add_action('wp_print_scripts', 'paintops_app_isolation_strip', 0);
add_action('wp_print_footer_scripts', 'paintops_app_isolation_strip', 0);

/**
 * Second net at print time. A plugin can enqueue after the last pass above
 * (from the admin bar render at wp_footer 1000, or by calling
 * wp_print_scripts() itself) and the dequeue never sees it. These two filters
 * run on every tag WordPress prints, whenever it was queued, so a third-party
 * src on the app page comes out as nothing. Data a plugin attached with
 * wp_localize_script() still prints as a short inline block; harmless on its
 * own since the script that would read it is gone.
 */
function paintops_app_isolation_tag_filter($tag, $handle, $src = '') {
    static $ctx = null;
    if (is_admin() || !paintops_app_isolation_enabled()) {
        return $tag;
    }
    if ($ctx === null) {
        $ctx = array(
            'app'   => function_exists('paintops_is_app_page_request') && paintops_is_app_page_request(),
            'own'   => paintops_app_isolation_own_folders(),
            'allow' => paintops_app_isolation_allow(),
        );
    }
    if (!$ctx['app']) {
        return $tag;
    }
    if ($src === '' && preg_match('/(?:src|href)=["\']([^"\']+)["\']/i', (string) $tag, $m)) {
        $src = html_entity_decode($m[1]);
    }
    if (!paintops_app_isolation_should_strip((string) $src, $ctx['own'], $ctx['allow'])) {
        return $tag;
    }
    // A dependency of something that stays prints with it (see
    // paintops_app_isolation_kept_deps()).
    $is_style = (current_filter() === 'style_loader_tag');
    if (!isset($ctx[$is_style ? 'keep_styles' : 'keep_scripts'])) {
        $ctx[$is_style ? 'keep_styles' : 'keep_scripts'] = paintops_app_isolation_kept_deps($is_style ? wp_styles() : wp_scripts(), $ctx['own'], $ctx['allow']);
    }
    if (isset($ctx[$is_style ? 'keep_styles' : 'keep_scripts'][(string) $handle])) {
        return $tag;
    }
    paintops_app_isolation_remember(array((string) $handle));
    return '';
}
add_filter('script_loader_tag', 'paintops_app_isolation_tag_filter', PHP_INT_MAX, 3);
add_filter('style_loader_tag', 'paintops_app_isolation_tag_filter', PHP_INT_MAX, 3);

/**
 * One line for the settings screen: what the last app page load kept out.
 */
function paintops_app_isolation_last_line(): string {
    $last = get_transient('paintops_app_isolation_last');
    if (!is_array($last) || empty($last['handles'])) {
        return 'Nothing from another plugin has been kept off the app page in the last day.';
    }
    $handles = array_map('strval', (array) $last['handles']);
    sort($handles);
    return 'Kept off the app page in the last day: ' . implode(', ', $handles) . '.';
}

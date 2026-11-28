<?php
// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
/**
 * PaintClarity - Offline support (PWA app shell, tier 1)
 *
 * Field painters lose cell signal on job sites. This turns the PaintClarity
 * app into an installable Progressive Web App with a service worker so
 * that:
 *   1. The app "shell" (layout, styles, icons) and any job page a
 *      painter has already opened stay available with no signal. They
 *      can still read the address, scope, paint colors, and notes.
 *   2. The app can be added to a phone's home screen and opened like a
 *      native app (standalone window, no browser chrome).
 *   3. An "offline" banner tells them when they are looking at saved
 *      data and that changes cannot be saved until they reconnect.
 *
 * Read-focused: painters can read the app shell and any job page offline,
 * and today's scheduled jobs are pre-cached (tier 2) so they are on the
 * phone even if never opened. Capturing hours, expenses, or photos while
 * offline and syncing later (tier 3) is a separate, larger effort and is
 * NOT attempted here: the offline banner is honest that saving needs a
 * connection.
 *
 * How the service worker gets root scope
 * --------------------------------------
 * A service worker can only control pages at or below the path it is
 * served from. The app lives at the site's /paintops/ page, but plugin
 * files physically live deep under /wp-content/plugins/..., which could
 * never control /paintops/. So instead of serving the worker as a static
 * plugin file, we serve it from a virtual URL at the site root
 * (home_url('/paintops-sw.js')) by intercepting that request in
 * template_redirect. WordPress routes any not-a-real-file URL through
 * index.php, so this virtual path reaches us. Same trick for the web app
 * manifest. Nothing secret is served this way (the worker and manifest
 * are the same for everyone), so serving them to logged-out visitors is
 * fine.
 */

if (!defined('ABSPATH')) exit;

/**
 * Path (relative to the domain) that the app page lives at, e.g.
 * "/paintops/". The service worker only actively caches navigations
 * under this path so it never starts caching the marketing site or
 * wp-admin, even though it technically has whole-origin scope.
 */
function paintops_pwa_app_path(): string {
    $path = wp_parse_url(paintops_app_url(), PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        $path = '/';
    }
    if (substr($path, -1) !== '/') {
        $path .= '/';
    }
    return $path;
}

/**
 * URL the service worker script is served from.
 *
 * Served through admin-ajax.php (a fixed, always-present real path)
 * rather than an invented root URL like /paintops-sw.js. An invented URL
 * only reaches WordPress when pretty permalinks are on (the rewrite that
 * funnels not-a-real-file URLs to index.php); on a "Plain" permalinks
 * site the web server 404s it before PHP ever runs, and the whole
 * offline feature silently never initializes. admin-ajax works on every
 * install regardless of permalink settings. The catch, that a worker can
 * only control pages at or below its own path and admin-ajax lives under
 * /wp-admin/, is handled by the Service-Worker-Allowed header the script
 * is served with (see paintops_pwa_output_service_worker()).
 */
function paintops_pwa_sw_url(): string {
    return add_query_arg('action', 'paintops_sw', admin_url('admin-ajax.php'));
}

/** URL the web app manifest is served from (admin-ajax, permalink-independent). */
function paintops_pwa_manifest_url(): string {
    return add_query_arg('action', 'paintops_manifest', admin_url('admin-ajax.php'));
}

/** URL the today's-jobs pre-cache list is served from (admin-ajax, logged-in only). */
function paintops_pwa_precache_url(): string {
    return add_query_arg('action', 'paintops_precache_list', admin_url('admin-ajax.php'));
}

/**
 * URL of a PWA icon asset shipped with the plugin, stamped with the
 * plugin version. The version query means a plugin update changes every
 * icon URL, so browsers, the service worker cache, and the installed
 * app all fetch the new artwork instead of a stale cached copy.
 */
function paintops_pwa_icon_url(string $file): string {
    return add_query_arg('v', PAINTOPS_VERSION, plugins_url('assets/pwa/' . $file, PAINTOPS_PLUGIN_FILE));
}

/**
 * Is the current front-end request the PaintClarity app page? Mirrors the
 * detection used by paintops_send_nocache_headers_for_app(): the app is
 * whichever singular page embeds the [paintops_app] shortcode.
 */
function paintops_pwa_is_app_page(): bool {
    if (is_admin() || !is_singular()) {
        return false;
    }
    $post = get_post();
    return $post && has_shortcode((string) $post->post_content, 'paintops_app');
}

/*
 * Serve the worker and manifest through admin-ajax.php. Both are public
 * and identical for everyone, so the nopriv variants are registered too;
 * the manifest in particular is often fetched by the browser without
 * credentials. Each handler sets its own Content-Type and exits.
 */
add_action('wp_ajax_paintops_sw', 'paintops_pwa_output_service_worker');
add_action('wp_ajax_nopriv_paintops_sw', 'paintops_pwa_output_service_worker');
add_action('wp_ajax_paintops_manifest', 'paintops_pwa_output_manifest');
add_action('wp_ajax_nopriv_paintops_manifest', 'paintops_pwa_output_manifest');

/**
 * Return today's job-view URLs for the current user as JSON, for the
 * service worker to pre-cache (tier 2). A manager gets every job on
 * today's schedule; a painter gets only the jobs they are assigned to.
 * Logged-in only, since the list is user-specific (no nopriv variant),
 * and capped so a busy day cannot balloon the pre-cache.
 */
function paintops_pwa_precache_list(): void {
    if (!is_user_logged_in()) {
        wp_send_json(['urls' => []]);
    }

    global $wpdb;
    $jobs_table = paintops_table('jobs');

    // Same "spans today" logic as the Today's Crew widget and calendar:
    // a Job occupies reqDays, a Quote is a single day. The span is worked
    // out here rather than in SQL: the old TO_DAYS / DATE_ADD / IF() form
    // ran only on MySQL, and on SQLite hosts (WordPress Playground, Studio)
    // IF() returned the wrong branch, so a multi-day job was saved for
    // offline use on its first day only (audit 2026-10-13). The query
    // takes every job that started within the past year up to today and
    // the loop keeps the ones still running.
    $today_ts  = (int) current_time('timestamp');
    $today_int = (int) gmdate('Ymd', $today_ts);
    $floor_int = (int) gmdate('Ymd', $today_ts - 366 * DAY_IN_SECONDS);
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, reqWorkers, startYear, startMonth, startDay, reqDays, jobType FROM %i
         WHERE (startYear * 10000 + startMonth * 100 + startDay) BETWEEN %d AND %d
         ORDER BY startTime ASC", $jobs_table, $floor_int, $today_int));
    $rows = array_values(array_filter((array) $rows, static function ($r) use ($today_ts): bool {
        $start = mktime(0, 0, 0, (int) $r->startMonth, (int) $r->startDay, (int) $r->startYear);
        if ($start === false) {
            return false;
        }
        $span_days = ((int) $r->jobType === 2) ? max((int) $r->reqDays, 1) - 1 : 0;
        $end       = $start + $span_days * DAY_IN_SECONDS;
        return gmdate('Ymd', $end) >= gmdate('Ymd', $today_ts);
    }));

    $is_manager = function_exists('paintops_user_can_manage') && paintops_user_can_manage();
    $uid = (int) get_current_user_id();

    $urls = [];
    foreach ((array) $rows as $row) {
        if (!$is_manager) {
            $worker_ids = function_exists('paintops_parse_worker_ids')
                ? array_map('intval', paintops_parse_worker_ids($row->reqWorkers))
                : [];
            if (!in_array($uid, $worker_ids, true)) {
                continue; // Not this painter's job, skip.
            }
        }
        $urls[] = paintops_app_url(['viewEid' => (int) $row->id]);
        if (count($urls) >= 50) {
            break; // Sanity cap on the pre-cache size.
        }
    }

    wp_send_json(['urls' => $urls]);
}
add_action('wp_ajax_paintops_precache_list', 'paintops_pwa_precache_list');

/** Output the web app manifest JSON and exit. */
function paintops_pwa_output_manifest(): void {
    $manifest = [
        'name'             => 'PaintClarity',
        'short_name'       => 'PaintClarity',
        'description'      => 'Quotes, schedules, and job details for the field.',
        'start_url'        => paintops_app_url(),
        'scope'            => paintops_pwa_app_path(),
        'display'          => 'standalone',
        'orientation'      => 'portrait-primary',
        'background_color' => '#ffffff',
        'theme_color'      => '#2f5f7a',
        'icons'            => [
            [
                'src'   => paintops_pwa_icon_url('icon-192.png'),
                'sizes' => '192x192',
                'type'  => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src'   => paintops_pwa_icon_url('icon-512.png'),
                'sizes' => '512x512',
                'type'  => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src'   => paintops_pwa_icon_url('icon-maskable-512.png'),
                'sizes' => '512x512',
                'type'  => 'image/png',
                'purpose' => 'maskable',
            ],
        ],
    ];

    // Be explicit about a clean 200 so the browser always accepts the file.
    status_header(200);
    nocache_headers();
    header('Content-Type: application/manifest+json; charset=utf-8');
    echo wp_json_encode($manifest);
    exit;
}

/**
 * Output the service worker JavaScript and exit.
 *
 * The JS is kept in a nowdoc (no PHP interpolation) so its own `$` and
 * template literals are untouched; per-site values are swapped in with a
 * placeholder replace afterward.
 */
function paintops_pwa_output_service_worker(): void {
    $icons = [
        paintops_pwa_icon_url('icon-192.png'),
        paintops_pwa_icon_url('icon-512.png'),
        paintops_pwa_icon_url('icon-maskable-512.png'),
        paintops_pwa_icon_url('apple-touch-icon.png'),
        paintops_pwa_icon_url('icon-32.png'),
    ];

    $replacements = [
        '__VERSION__'   => PAINTOPS_VERSION,
        '__APP_PATH__'  => paintops_pwa_app_path(),
        '__START_URL__' => paintops_app_url(),
        '__ICONS__'     => wp_json_encode($icons),
    ];

    $js = paintops_pwa_service_worker_source();
    $js = strtr($js, $replacements);

    // Be explicit about a clean 200 so the browser always accepts the worker.
    status_header(200);
    nocache_headers();
    header('Content-Type: application/javascript; charset=utf-8');
    // Lets the worker, though served from under /wp-admin/, claim scope up
    // to the site root so it can control the /paintops/ app page.
    header('Service-Worker-Allowed: /');
    // This response is application/javascript (the service worker file),
    // not HTML: the source is the plugin's own static asset and every
    // per-site value swapped in above is wp_json_encode()d or a
    // same-site URL. HTML escaping would corrupt the script.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JS document; values injected via wp_json_encode, HTML escaping does not apply
    echo $js;
    exit;
}

/** The raw service worker source (placeholders swapped by the caller). */
function paintops_pwa_service_worker_source(): string {
    // The worker's JavaScript lives in its own static file
    // (assets/js/paintops-sw-src.js); this endpoint reads it and swaps in
    // the per-site placeholder values before serving it as
    // application/javascript. Keeping the JS in a real .js file keeps
    // script code out of PHP strings entirely.
    $path = plugin_dir_path(PAINTOPS_PLUGIN_FILE) . 'assets/js/paintops-sw-src.js';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the plugin's own bundled asset from disk, not a remote resource
    $src = file_get_contents($path);
    return is_string($src) ? $src : '';
}

/**
 * In the app page <head>: link the manifest, set the install/appearance
 * meta tags, and point iOS at the home-screen icon. Priority 5 so it
 * lands early in <head>.
 */
function paintops_pwa_head_tags(): void {
    if (!paintops_pwa_is_app_page()) {
        return;
    }
    ?>
<link rel="manifest" href="<?php echo esc_url(paintops_pwa_manifest_url()); ?>">
<meta name="theme-color" content="#2f5f7a">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="PaintClarity">
<link rel="apple-touch-icon" href="<?php echo esc_url(paintops_pwa_icon_url('apple-touch-icon.png')); ?>">
<?php
}
add_action('wp_head', 'paintops_pwa_head_tags', 5);

/**
 * On the app page: enqueue the PWA client (assets/js/pwa-app.js: service
 * worker registration, online/offline banner logic, logout cache-clear,
 * install chip) and its styles (assets/css/pwa-app.css). Per-site config
 * (SW/pre-cache URLs, scope) rides along as an inline before-fragment.
 * The app-page check works here because wp_enqueue_scripts fires after
 * the main query is set up.
 */
function paintops_pwa_enqueue_assets(): void {
    if (!paintops_pwa_is_app_page()) {
        return;
    }
    $cfg = [
        'swUrl'       => esc_url(paintops_pwa_sw_url()),
        'precacheUrl' => esc_url(paintops_pwa_precache_url()),
        'scope'       => esc_js(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/'),
        // The script's own wording, in the painter's language (1.2.083);
        // the script falls back to English when a key is missing.
        'i18n'        => [
            'queuedOne'  => __('A check-in or check-out saved on this phone is waiting to send. Log in and it will send on its own.', 'paintops'),
            /* translators: %d: number of saved check-ins or check-outs */
            'queuedMany' => __('%d check-ins or check-outs saved on this phone are waiting to send. Log in and it will send on its own.', 'paintops'),
            'iosInstall' => __('Install: tap Share, then Add to Home Screen', 'paintops'),
        ],
    ];
    paintops_enqueue_style('pwa-app');
    paintops_enqueue_script('pwa-app', 'var paintopsPwaCfg = ' . wp_json_encode($cfg) . ';');
}
add_action('wp_enqueue_scripts', 'paintops_pwa_enqueue_assets');

/**
 * In the app page footer: the offline banner markup that
 * assets/js/pwa-app.js (enqueued above) reads and drives. The install chip
 * is printed in the Jobs list instead (paintops_pwa_render_install_chip()).
 * Priority 10 (was 20 when the JS was printed inline right after this
 * markup): the enqueued script now prints with the footer scripts at
 * priority 20, and it looks these elements up as it runs, so the markup
 * must be on the page first.
 */
function paintops_pwa_footer(): void {
    if (!paintops_pwa_is_app_page()) {
        return;
    }
    // Some render paths (a few estimates/financials routes) reached here
    // without the head enqueue having fired, printing this markup with no
    // stylesheet: the banner then showed a false offline message on every
    // load (found 2026-08-31 walkthrough). Two defenses: enqueue here too
    // (late styles still print in the footer, and enqueues are idempotent)
    // and inline display:none so the markup is invisible until the JS
    // toggles it via the stylesheet's !important is-visible rules.
    paintops_pwa_enqueue_assets();
    ?>
<div id="paintops-offline-banner" role="status" aria-live="polite" style="display:none">
  <?php esc_html_e('You are offline. Showing saved job info. Check-ins and check-outs are saved on this phone and sent when you reconnect; other changes wait until then.', 'paintops'); ?>
</div>
<?php
}
add_action('wp_footer', 'paintops_pwa_footer', 10);

/**
 * Whether to offer "Install PaintClarity" (Add to Home Screen) at all
 * (setup audit 1.2.092, item 3):
 *
 * - Only on https. Browsers only install a secure site, and Setup Health
 *   already says the phone app waits for https, so an http site is never
 *   pushed to install.
 * - Not while the "Start here" card is still open for this person. First-run
 *   setup comes first; the offer appears once the card is done or hidden.
 */
function paintops_pwa_install_offered(): bool {
    if (!function_exists('paintops_site_is_secure') || !paintops_site_is_secure()) {
        return false;
    }
    if (function_exists('paintops_start_here_open') && paintops_start_here_open()) {
        return false;
    }
    return true;
}

/**
 * The "Install PaintClarity" chip, printed IN THE PAGE on the Jobs list
 * (under the setup cards), not as a floating bar. The floating version sat
 * on top of the bottom nav, the Start here card, form fields and the fixed
 * Save bar on a phone (setup audit 1.2.092, item 3). Printed in place, it
 * cannot cover anything, and it is never on a form screen.
 * assets/js/pwa-app.js shows it (phones only) and remembers the x.
 */
function paintops_pwa_render_install_chip(): void {
    if (!paintops_pwa_is_app_page() || !paintops_pwa_install_offered()) {
        return;
    }
    ?>
<button id="paintops-install-chip" type="button" aria-label="<?php esc_attr_e('Install PaintClarity app', 'paintops'); ?>" style="display:none">
  <span><?php esc_html_e('Install PaintClarity', 'paintops'); ?></span><span class="pi-x" data-role="dismiss" aria-label="<?php esc_attr_e('Hide', 'paintops'); ?>">&times;</span>
</button>
<?php
}

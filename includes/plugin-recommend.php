<?php
/**
 * PaintClarity: recommend another free plugin from inside the dashboard.
 *
 * Shared by the Free and Pro builds. Where PaintClarity suggests a plugin
 * (Setup Health: an SMTP plugin for email, an SSL plugin for https), the
 * link used to go to the plugin's WordPress.org page, which nudges a
 * painter toward downloading a zip and uploading it. From the release
 * after 1.2.092 the link opens WordPress's own plugin details window
 * (the same one the Add Plugins screen shows) with its Install Now
 * button, when this user is allowed to install plugins here.
 *
 * Rules, in order:
 *   - Active plugin: no recommendation at all (empty result).
 *   - Installed but turned off: an "Activate" link (nonce'd, the same URL
 *     the Plugins screen uses) when the user can activate plugins.
 *   - Not installed: the dashboard details window when the user can
 *     install plugins (current_user_can('install_plugins') already says
 *     no for DISALLOW_FILE_MODS and for a multisite site admin who is not
 *     a network admin). On multisite the window lives in the network
 *     admin, because wp-admin/plugin-install.php on a subsite redirects
 *     there and drops the query string.
 *   - Anyone else keeps the WordPress.org link, plus a short "ask your
 *     site admin" note for the caller to show once.
 *
 * Nothing here installs or activates anything by itself: every action is
 * a link the person clicks, then WordPress's own screens do the work
 * (WordPress.org guideline: recommending in context is fine, automatic
 * installs are not).
 *
 * URLs are returned RAW (plain "&") and escaped once with esc_url() where
 * they are printed, so the page never shows a double-encoded "&amp;amp;".
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Load wp-admin/includes/plugin.php when a caller runs outside wp-admin
 * (front-end app page, cron, REST), where get_plugins() and
 * is_plugin_active() are not loaded yet.
 */
function paintops_plugin_recommend_load_api(): void {
    if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
}

/**
 * Find an installed plugin by its WordPress.org slug (its folder name, or
 * the file name of a single-file plugin). Returns the plugin file such as
 * "wp-mail-smtp/wp_mail_smtp.php", or '' when it is not installed. If the
 * folder holds more than one plugin file, an active one wins.
 */
function paintops_plugin_recommend_file(string $slug): string {
    $slug = sanitize_key($slug);
    if ($slug === '') {
        return '';
    }
    paintops_plugin_recommend_load_api();
    $found = '';
    foreach (array_keys((array) get_plugins()) as $file) {
        $file = (string) $file;
        $folder = strpos($file, '/') !== false ? substr($file, 0, (int) strpos($file, '/')) : basename($file, '.php');
        if ($folder !== $slug) {
            continue;
        }
        if (is_plugin_active($file)) {
            return $file;
        }
        if ($found === '') {
            $found = $file;
        }
    }
    return $found;
}

/**
 * The dashboard's plugin details window for a slug (raw URL, not escaped).
 * The TB_iframe/width/height arguments stay last: ThickBox treats
 * everything from "TB_" on as its own settings.
 */
function paintops_plugin_install_details_url(string $slug): string {
    $path = 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode(sanitize_key($slug))
        . '&TB_iframe=true&width=772&height=550';
    return is_multisite() ? network_admin_url($path) : admin_url($path);
}

/**
 * The Plugins screen's own Activate link for an installed plugin file
 * (raw URL, nonce included). A network-only plugin can only be turned on
 * from the network admin, so that case points there.
 */
function paintops_plugin_activate_url(string $file): string {
    paintops_plugin_recommend_load_api();
    $path = 'plugins.php?action=activate&plugin=' . rawurlencode($file);
    $base = (is_multisite() && function_exists('is_network_only_plugin') && is_network_only_plugin($file))
        ? network_admin_url($path)
        : self_admin_url($path);
    // wp_nonce_url() returns an HTML-escaped URL ("&amp;"). Undo that here
    // so the value stays raw and esc_url() at output encodes it once.
    return str_replace('&amp;', '&', wp_nonce_url($base, 'activate-plugin_' . $file));
}

/**
 * Whether this user may turn on an installed plugin file here.
 */
function paintops_plugin_recommend_can_activate(string $file): bool {
    if (!current_user_can('activate_plugins') || !current_user_can('activate_plugin', $file)) {
        return false;
    }
    if (is_multisite() && function_exists('is_network_only_plugin') && is_network_only_plugin($file)) {
        return current_user_can('manage_network_plugins');
    }
    return true;
}

/**
 * Everything a caller needs to recommend one plugin.
 *
 * Returns:
 *   state  'active' | 'inactive' | 'missing'
 *   action 'none'     (active: show nothing)
 *          'activate' (Activate link)
 *          'install'  (dashboard details window with Install Now)
 *          'external' (WordPress.org page; this user cannot install)
 *          'ask'      (installed but this user cannot turn it on: name only)
 *   url    raw URL, or '' for none/ask
 *   html   ready-to-print link (escaped), or '' when active
 *   note   short plain sentence for the caller to show once, or ''
 *   file   installed plugin file, or ''
 *
 * $context 'admin' gives a ThickBox link on a wp-admin screen. Anything
 * else (front end, email) gives a normal link to the same admin URL.
 */
function paintops_plugin_recommendation(string $slug, string $name, string $context = 'admin'): array {
    $slug = sanitize_key($slug);
    $file = paintops_plugin_recommend_file($slug);
    $out  = ['state' => 'missing', 'action' => 'external', 'url' => '', 'html' => '', 'note' => '', 'file' => $file];
    $who  = is_multisite() ? 'network admin' : 'site admin';

    if ($file !== '' && is_plugin_active($file)) {
        $out['state']  = 'active';
        $out['action'] = 'none';
        return $out;
    }

    if ($file !== '') {
        $out['state'] = 'inactive';
        if (paintops_plugin_recommend_can_activate($file)) {
            $out['action'] = 'activate';
            $out['url']    = paintops_plugin_activate_url($file);
            $out['html']   = '<a href="' . esc_url($out['url']) . '" aria-label="' . esc_attr('Turn on ' . $name . '. It is already installed on this site.') . '">'
                . esc_html('Activate ' . $name) . '</a>';
            return $out;
        }
        $out['action'] = 'ask';
        $out['html']   = '<strong>' . esc_html($name) . '</strong> (already installed)';
        $out['note']   = 'Ask your ' . $who . ' to turn it on.';
        return $out;
    }

    if (current_user_can('install_plugins')) {
        $out['action'] = 'install';
        $out['url']    = paintops_plugin_install_details_url($slug);
        $label         = $name . ': see details and an Install Now button in a window on this page';
        if ($context === 'admin' && is_admin()) {
            if (function_exists('add_thickbox')) {
                add_thickbox();
            }
            // plugin-install.js sizes the details window to the screen,
            // the same as on the Add Plugins screen.
            wp_enqueue_script('plugin-install');
            $out['html'] = '<a href="' . esc_url($out['url']) . '" class="thickbox open-plugin-details-modal" aria-label="' . esc_attr($label) . '" data-title="' . esc_attr($name) . '">'
                . esc_html($name) . '</a>';
        } else {
            $out['html'] = '<a href="' . esc_url($out['url']) . '" aria-label="' . esc_attr($name . ': see details and install it in your dashboard') . '">'
                . esc_html($name) . '</a>';
        }
        return $out;
    }

    $out['url']  = 'https://wordpress.org/plugins/' . rawurlencode($slug) . '/';
    $out['html'] = '<a href="' . esc_url($out['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($name) . '</a>';
    $out['note'] = 'Ask your ' . $who . ' to install it.';
    return $out;
}

/**
 * Just the link for one recommended plugin: '' when it is already active.
 */
function paintops_plugin_recommend_link(string $slug, string $name, string $context = 'admin'): string {
    return paintops_plugin_recommendation($slug, $name, $context)['html'];
}

/**
 * Mailer plugins PaintClarity knows by name, keyed by WordPress.org slug
 * (the plugin folder). Each entry: the plain name painters see, plus
 * optional constants/classes the plugin defines when it is loaded (that
 * catches a renamed folder or a must-use copy).
 */
function paintops_mail_known_mailers(): array {
    return [
        'fluent-smtp'                         => ['name' => 'FluentSMTP', 'constants' => ['FLUENTMAIL'], 'classes' => ['FluentMail\\App\\Services\\Mailer\\Manager', 'FluentMail\\Includes\\Core\\Application']],
        'post-smtp'                           => ['name' => 'Post SMTP', 'constants' => ['POST_SMTP_VER'], 'classes' => ['PostmanSmtp']],
        'wp-mail-smtp'                        => ['name' => 'WP Mail SMTP', 'constants' => ['WPMS_PLUGIN_VER'], 'classes' => ['WPMailSMTP\\Core']],
        'wp-mail-smtp-pro'                    => ['name' => 'WP Mail SMTP Pro', 'constants' => [], 'classes' => []],
        'easy-wp-smtp'                        => ['name' => 'Easy WP SMTP', 'constants' => ['EasyWPSMTP_PLUGIN_VERSION'], 'classes' => ['EasyWPSMTP\\Core']],
        'smtp-mailer'                         => ['name' => 'SMTP Mailer', 'constants' => ['SMTP_MAILER_VERSION'], 'classes' => ['SMTP_MAILER']],
        'gmail-smtp'                          => ['name' => 'Gmail SMTP', 'constants' => ['GMAIL_SMTP_VERSION'], 'classes' => ['GMAIL_SMTP']],
        'mailin'                              => ['name' => 'Brevo', 'constants' => ['SIB_PLUGIN_VERSION'], 'classes' => ['SIB_Manager']],
        'sendinblue'                          => ['name' => 'Brevo (Sendinblue)', 'constants' => [], 'classes' => []],
        'sendgrid-email-delivery-simplified'  => ['name' => 'SendGrid', 'constants' => [], 'classes' => ['Sendgrid_Tools']],
        'mailgun'                             => ['name' => 'Mailgun', 'constants' => [], 'classes' => ['Mailgun']],
        'suremails'                           => ['name' => 'SureMail', 'constants' => ['SUREMAILS_VERSION'], 'classes' => []],
        'gosmtp'                              => ['name' => 'GoSMTP', 'constants' => ['GOSMTP_VERSION'], 'classes' => []],
        'wp-ses'                              => ['name' => 'WP Offload SES', 'constants' => [], 'classes' => []],
        'postmark-approved-wordpress-plugin'  => ['name' => 'Postmark', 'constants' => [], 'classes' => []],
        'site-mailer'                         => ['name' => 'Site Mailer', 'constants' => [], 'classes' => []],
        'wp-smtp'                             => ['name' => 'WP SMTP', 'constants' => [], 'classes' => []],
        'gravitysmtp'                         => ['name' => 'Gravity SMTP', 'constants' => [], 'classes' => []],
        'smtp2go'                             => ['name' => 'SMTP2GO', 'constants' => [], 'classes' => []],
    ];
}

/**
 * Cheap "set up yet?" check for the mailers whose settings are easy to
 * read. true = set up, false = on but not set up, null = cannot tell.
 */
function paintops_mail_mailer_configured(string $slug) {
    if ($slug === 'fluent-smtp') {
        $s = get_option('fluentmail-settings', []);
        return is_array($s) && !empty($s['connections']) && is_array($s['connections']);
    }
    if ($slug === 'wp-mail-smtp' || $slug === 'wp-mail-smtp-pro') {
        $s = get_option('wp_mail_smtp', []);
        $mailer = is_array($s) && isset($s['mail']['mailer']) ? (string) $s['mail']['mailer'] : '';
        return !in_array($mailer, ['', 'mail'], true);
    }
    return null;
}

/** Plain description of where a callback or function lives, or '' for core/PaintClarity. */
function paintops_mail_code_owner(string $file): string {
    $file = wp_normalize_path($file);
    if ($file === '') {
        return '';
    }
    $core = [wp_normalize_path(ABSPATH . WPINC . '/'), wp_normalize_path(ABSPATH . 'wp-admin/')];
    foreach ($core as $dir) {
        if (strpos($file, $dir) === 0) {
            return '';
        }
    }
    if (defined('PAINTOPS_PLUGIN_DIR') && strpos($file, wp_normalize_path(PAINTOPS_PLUGIN_DIR)) === 0) {
        return '';
    }
    $plugins = wp_normalize_path(trailingslashit(WP_PLUGIN_DIR));
    if (strpos($file, $plugins) === 0) {
        $folder = strtok(substr($file, strlen($plugins)), '/');
        $known = paintops_mail_known_mailers();
        if (isset($known[$folder])) {
            return $known[$folder]['name'];
        }
        paintops_plugin_recommend_load_api();
        foreach ((array) get_plugins() as $pfile => $data) {
            if (strtok((string) $pfile, '/') === $folder && !empty($data['Name'])) {
                return (string) $data['Name'];
            }
        }
        return 'the ' . $folder . ' plugin';
    }
    if (defined('WPMU_PLUGIN_DIR') && strpos($file, wp_normalize_path(trailingslashit(WPMU_PLUGIN_DIR))) === 0) {
        return 'a must-use plugin (' . basename($file) . ')';
    }
    if (strpos($file, wp_normalize_path(get_theme_root())) === 0) {
        return 'your theme';
    }
    return 'custom code on this site';
}

/** Source file of a hook callback, or ''. */
function paintops_mail_callback_file($cb): string {
    try {
        if (is_string($cb) && strpos($cb, '::') !== false) {
            $cb = explode('::', $cb, 2);
        }
        if (is_array($cb) && count($cb) === 2) {
            $r = new ReflectionMethod(is_object($cb[0]) ? get_class($cb[0]) : (string) $cb[0], (string) $cb[1]);
        } elseif (is_object($cb) && !($cb instanceof Closure)) {
            $r = new ReflectionMethod(get_class($cb), '__invoke');
        } else {
            $r = new ReflectionFunction($cb);
        }
        return (string) $r->getFileName();
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * THE one mail check. Setup Health, its email notice and the SMTP plugin
 * recommendations all read this, so when any mailer is on, nothing tells
 * a painter to install one.
 *
 * Returns:
 *   found      bool   something sends mail other than plain PHP mail()
 *   name       string plain name ("FluentSMTP", "a must-use plugin (x.php)")
 *   configured true|false|null  false = on but not set up yet
 *   source     'filter' | 'plugin' | 'wp_mail' | 'phpmailer_init' | ''
 *
 * Site owners can declare their mailer:
 *   add_filter('paintops_mail_transport', function () { return 'My host relay'; });
 * A string names it; an array may also pass 'configured'; false means
 * "no mailer" (forces the recommendation).
 */
function paintops_mail_transport_detect(): array {
    $none = ['found' => false, 'name' => '', 'configured' => null, 'source' => ''];
    $declared = apply_filters('paintops_mail_transport', null);
    if ($declared === false) {
        return $none;
    }
    if (is_string($declared) && trim($declared) !== '') {
        return ['found' => true, 'name' => trim($declared), 'configured' => true, 'source' => 'filter'];
    }
    if (is_array($declared) && !empty($declared['name'])) {
        return ['found' => true, 'name' => (string) $declared['name'], 'configured' => array_key_exists('configured', $declared) ? $declared['configured'] : true, 'source' => 'filter'];
    }

    // 1. A known mailer plugin that is turned on (single site or network).
    paintops_plugin_recommend_load_api();
    $active = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    $active_folders = [];
    foreach ($active as $file) {
        $active_folders[strtok((string) $file, '/')] = true;
    }
    foreach (paintops_mail_known_mailers() as $slug => $m) {
        $on = isset($active_folders[$slug]);
        foreach ($m['constants'] as $c) {
            $on = $on || defined($c);
        }
        foreach ($m['classes'] as $c) {
            $on = $on || class_exists($c, false);
        }
        if ($on) {
            return ['found' => true, 'name' => $m['name'], 'configured' => paintops_mail_mailer_configured($slug), 'source' => 'plugin'];
        }
    }

    // 2. wp_mail() replaced (pluggable) by a plugin or must-use plugin.
    if (function_exists('wp_mail')) {
        try {
            $f = (string) (new ReflectionFunction('wp_mail'))->getFileName();
        } catch (\Throwable $e) {
            $f = '';
        }
        if ($f !== '' && wp_normalize_path($f) !== wp_normalize_path(ABSPATH . WPINC . '/pluggable.php')) {
            $owner = paintops_mail_code_owner($f);
            if ($owner !== '') {
                return ['found' => true, 'name' => $owner, 'configured' => null, 'source' => 'wp_mail'];
            }
        }
    }

    // 3. Any phpmailer_init hook from code outside WordPress core and PaintClarity.
    global $wp_filter;
    if (isset($wp_filter['phpmailer_init']) && $wp_filter['phpmailer_init'] instanceof WP_Hook) {
        foreach ($wp_filter['phpmailer_init']->callbacks as $callbacks) {
            foreach ((array) $callbacks as $cb) {
                $file = paintops_mail_callback_file($cb['function'] ?? null);
                $owner = $file === '' ? 'custom code on this site' : paintops_mail_code_owner($file);
                if ($owner !== '') {
                    return ['found' => true, 'name' => $owner, 'configured' => null, 'source' => 'phpmailer_init'];
                }
            }
        }
    }
    return $none;
}

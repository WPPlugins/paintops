<?php
/**
 * ---------------------------------------------------------------------
 * LANGUAGES (1.2.083)
 * ---------------------------------------------------------------------
 *
 * A painter sees the app in the language the office picked for them on
 * PaintClarity > Painters/Helpers. Phase 1 (this build): the painter
 * screens, in Spanish. The owner screens, wp-admin and the site are
 * untouched, and so is every painter the office has not switched: with
 * no language file loaded, every wrapped string comes out exactly as it
 * was written.
 *
 * THE MECHANISM IS WORDPRESS'S OWN. Strings on the painter screens are
 * wrapped in gettext calls with the text domain 'paintops'; the
 * translations live in languages/paintops-<locale>.mo (compiled from the
 * .po beside it); the painter's language is the plugin's own per-user
 * meta ('paintops_language'), separate from WordPress's profile language.
 * At the start of a painter's request the plugin's own text domain is
 * pointed at their locale (see paintops_switch_painter_locale() for why
 * this is not core's switch_to_locale), so the screens, the notices and
 * the dates come out in their language. Emails the office sends TO a
 * painter switch around the send (paintops_with_user_locale()).
 *
 * ADDING A LANGUAGE is one entry in paintops_languages() plus a
 * languages/paintops-<locale>.po and .mo. Nothing else changes: the
 * select on the Painters/Helpers page lists the registry, the switch
 * accepts any registry locale, and a sibling locale (es_ES on a Spanish
 * site, say) is served the nearest file through the plugin_locale filter.
 * A site can add its own through the 'paintops_languages' filter with
 * its own .mo in wp-content/languages/plugins/ (the bundled file is
 * tried first, that folder second). No core language pack is needed
 * for any of it.
 *
 * Nothing here is written on upgrade. A painter with no language set is
 * in English, as before.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The languages the app can show a painter, keyed by WordPress locale.
 * 'label' is the name an English-speaking office sees on the Painters
 * page, 'native' the name in the language itself.
 *
 * @return array<string, array{label: string, native: string}>
 */
function paintops_languages(): array {
    $languages = [
        'en_US' => ['label' => 'English', 'native' => 'English'],
        'es_MX' => ['label' => 'Spanish', 'native' => 'Español'],
    ];
    $filtered = apply_filters('paintops_languages', $languages);
    return is_array($filtered) && !empty($filtered) ? $filtered : $languages;
}

/**
 * The registry locale that serves a given locale: an exact key, else the
 * first key with the same language ('es_ES' is served by 'es_MX'), else ''.
 */
function paintops_language_for_locale(string $locale): string {
    $locale = trim($locale);
    if ($locale === '') {
        return '';
    }
    $languages = paintops_languages();
    if (isset($languages[$locale])) {
        return $locale;
    }
    $lang = strtolower(substr($locale, 0, 2));
    foreach (array_keys($languages) as $key) {
        if (strtolower(substr((string) $key, 0, 2)) === $lang) {
            return (string) $key;
        }
    }
    return '';
}

/**
 * The language set for a user on the Painters/Helpers page: a registry
 * locale, or '' for "the site's language" (English on an English site).
 *
 * ITS OWN META KEY ('paintops_language'), not WordPress's per-user
 * 'locale'. The first cut stored it in 'locale', and a reviewer showed
 * what that costs: "Update User" on the painter's wp-admin profile puts
 * 'locale' back to "Site Default" (es_MX is no installed core pack, so
 * the profile's Language row shows it as nothing) and silently undid the
 * setting; and saving the roster rewrote or deleted the WordPress
 * language of every administrator listed on it. The plugin's choice and
 * WordPress's own profile language are now two different things, and
 * neither screen touches the other's.
 */
function paintops_user_language(int $user_id): string {
    if ($user_id <= 0) {
        return '';
    }
    $meta = get_user_meta($user_id, 'paintops_language', true);
    return is_string($meta) && $meta !== '' && isset(paintops_languages()[$meta]) ? $meta : '';
}

/**
 * Store a user's language ('' clears it, back to the site's language).
 * Anything not in the registry is ignored rather than stored. Never
 * writes WordPress's own 'locale' meta.
 */
function paintops_set_user_language(int $user_id, string $locale): void {
    if ($user_id <= 0) {
        return;
    }
    $locale = trim($locale);
    if ($locale === '') {
        delete_user_meta($user_id, 'paintops_language');
        return;
    }
    if (!isset(paintops_languages()[$locale])) {
        return;
    }
    update_user_meta($user_id, 'paintops_language', $locale);
}

/** Whether this user is a Painter/Helper (the role the switch applies to in Phase 1). */
function paintops_language_user_is_painter(int $user_id): bool {
    $user = $user_id > 0 ? get_userdata($user_id) : false;
    return $user && function_exists('paintops_worker_role_slug') && in_array(paintops_worker_role_slug(), (array) $user->roles, true);
}

/**
 * Load the plugin's text domain: the file for the forced language when
 * the request has one (a painter's switch, an email built for a
 * painter), else the file for the locale the request is running in (a
 * sibling locale is served the nearest file, see paintops_plugin_locale()).
 * On init, as WordPress 6.7 asks, and at priority 2 so it runs before
 * anything else the plugin hooks on init (the notification runner, say)
 * translates.
 *
 * WHY NOT load_plugin_textdomain(). Since 6.5 WordPress keeps ONE
 * current locale for every text domain (WP_Translation_Controller), and
 * every later load of any other domain resets it to the request's
 * locale. A file registered under "es_MX" on an "en_US" site is
 * therefore found only until the next plugin loads its own strings. So
 * the file is registered under the locale the request is running in,
 * which is where every lookup goes; the FILE is the painter's, the KEY
 * is the request's. Older WordPress (6.2 to 6.4) keeps one object per
 * domain and ignores the key. The bundled file is tried first (the
 * glossary is reviewed; a community language pack is not), then
 * wp-content/languages/plugins/ for a language a site added itself.
 *
 * THE SWITCHED STATE IS DECIDED HERE, by what actually loaded: a file in
 * a language other than English. A painter set to a language whose file
 * is missing, or forced to English on a non-English site, is then not
 * "switched": the dates keep their English shape and the page keeps the
 * site's lang attribute, rather than Spanish dates around English text.
 */
function paintops_load_textdomain(): void {
    $current = determine_locale();
    $locale  = (string) apply_filters('plugin_locale', $current, 'paintops');
    $mofile  = 'paintops-' . $locale . '.mo';
    if (isset($GLOBALS['l10n']['paintops'])) {
        // A reload (an email built in another language, or a request
        // that translated something before init); the first load of
        // an ordinary request skips the unload and its directory scan.
        unload_textdomain('paintops', true);
    }
    $loaded = load_textdomain('paintops', PAINTOPS_PLUGIN_DIR . 'languages/' . $mofile, $current)
        || load_textdomain('paintops', WP_LANG_DIR . '/plugins/' . $mofile, $current);
    $switched = $loaded && paintops_language_forced_locale() !== '' && !preg_match('/^en(_|$)/i', $locale);
    paintops_language_switched_state($switched);
    paintops_language_rebuild_wp_locale();
}
add_action('init', 'paintops_load_textdomain', 2);

/**
 * The locale this request is forced to for the plugin's own strings
 * ('' = whatever the request is running in). Set by the painter switch
 * and by paintops_with_user_locale(); read by the plugin_locale filter.
 */
function paintops_language_forced_locale(?string $set = null): string {
    static $forced = '';
    if ($set !== null) {
        $forced = $set;
    }
    return $forced;
}

/**
 * Switch a painter's request to their language. First thing on init
 * (before the text domain loads at 2, so the load already picks the
 * right file), on the front end and ajax only: wp-admin follows
 * WordPress's own per-user language, and painters do not use it.
 *
 * NOT switch_to_locale(). WordPress's switcher refuses any locale whose
 * CORE language pack is not installed under wp-content/languages, and
 * most English sites have no es_MX pack. This plugin ships its own
 * strings, so it needs nothing from core: it forces the locale for its
 * own text domain only (plugin_locale); the loader then marks the
 * request switched and rebuilds WP_Locale so month and day names come
 * through the gettext bridge below. Every other plugin and the theme
 * stay in the site's language, which is the right scope for a
 * per-painter setting.
 */
function paintops_switch_painter_locale(): void {
    if (is_admin() && !wp_doing_ajax()) {
        return;
    }
    $uid = (int) get_current_user_id();
    if ($uid <= 0 || !paintops_language_user_is_painter($uid)) {
        return;
    }
    $locale = paintops_user_language($uid);
    // Against the SITE's locale: a painter set to the site's own
    // language has nothing to switch.
    if ($locale === '' || $locale === get_locale()) {
        return;
    }
    paintops_language_forced_locale($locale);
}
add_action('init', 'paintops_switch_painter_locale', 1);

/**
 * The plugin's own strings follow the forced locale when there is one;
 * otherwise a sibling locale is served the nearest language file (a
 * site running in es_ES gets paintops-es_MX.mo rather than nothing).
 * Untyped on purpose: another plugin may apply this filter with one
 * argument, and a typed signature would be a fatal error there.
 */
function paintops_plugin_locale($locale, $domain = '') {
    if ($domain !== 'paintops' || !is_string($locale)) {
        return $locale;
    }
    $forced = paintops_language_forced_locale();
    if ($forced !== '') {
        return $forced;
    }
    $served = paintops_language_for_locale($locale);
    return $served !== '' ? $served : $locale;
}
add_filter('plugin_locale', 'paintops_plugin_locale', 10, 2);

/**
 * Rebuild WordPress's locale object so wp_date() reads month and day
 * names afresh, through the gettext bridge. The same thing core's own
 * switcher does on a switch.
 */
function paintops_language_rebuild_wp_locale(): void {
    if (class_exists('WP_Locale')) {
        $GLOBALS['wp_locale'] = new WP_Locale();
    }
}

/**
 * Put the plugin's strings in a given language for the rest of the
 * request ('' = whatever the request runs in): reloads the text domain
 * and the locale object. Used around email sends.
 */
function paintops_language_apply(string $locale): void {
    paintops_language_forced_locale($locale);
    paintops_load_textdomain();
}

/**
 * Run a callback (an email send, say) in a user's language, then put the
 * plugin back in the language the request was in. A user with no
 * language set gets the SITE's language, whatever the request itself is
 * running in (an owner whose own wp-admin is in Spanish still sends an
 * English painter an English invite).
 *
 * @param callable $callback
 * @return mixed whatever the callback returns
 */
function paintops_with_user_locale(int $user_id, callable $callback) {
    $locale = paintops_user_language($user_id);
    if ($locale === '') {
        $locale = get_locale();
    }
    $before    = paintops_language_forced_locale();
    $in_effect = $before !== '' ? $before : determine_locale();
    if ($locale === $in_effect) {
        return $callback();
    }
    paintops_language_apply($locale);
    try {
        return $callback();
    } finally {
        paintops_language_apply($before);
    }
}

/**
 * The page's lang attribute follows the painter's language while the
 * request is switched, so a browser's own translation offer and screen
 * readers see Spanish as Spanish. Nothing else about the theme changes.
 */
function paintops_language_attributes($output) {
    if (!is_string($output)) {
        return $output;
    }
    $locale = paintops_locale_is_switched() ? paintops_language_forced_locale() : '';
    if ($locale === '') {
        return $output;
    }
    $lang = str_replace('_', '-', $locale);
    $replaced = preg_replace('/\blang="[^"]*"/', 'lang="' . esc_attr($lang) . '"', $output);
    return is_string($replaced) ? $replaced : $output;
}
add_filter('language_attributes', 'paintops_language_attributes');

/**
 * Whether the current request is running the plugin in a language other
 * than English, i.e. a painter's switched locale with its file loaded.
 */
function paintops_locale_is_switched(): bool {
    return paintops_language_switched_state();
}

/**
 * The plugin's own record of whether it switched the language. Kept here
 * rather than read from WordPress's switcher because the plugin never
 * uses that switcher (see paintops_switch_painter_locale()).
 */
function paintops_language_switched_state(?bool $set = null): bool {
    static $switched = false;
    if ($set !== null) {
        $switched = $set;
    }
    return $switched;
}

/**
 * A date on a painter screen, in the painter's language.
 *
 * Not switched, this prints exactly what date() printed (gmdate: the
 * timestamps here were built with mktime/strtotime under PHP's UTC
 * default, so they must be read back in UTC, not in the site's zone, or
 * a job dated the 10th prints as the 9th on a US site), in English on
 * every site, as before. Switched, wp_date() in UTC: the month and day
 * names come from the plugin's own file through the gettext bridge
 * below, the FORMAT is translated too (context "date format": "M j"
 * reads "j M" in Spanish; the formats the painter screens use are in
 * languages/paintops.pot; one that is not translated keeps its order),
 * and the English ordinal suffix (jS: 10th) is dropped, since no other
 * language has it.
 */
function paintops_painter_date(string $format, int $timestamp): string {
    if (!paintops_locale_is_switched()) {
        return gmdate($format, $timestamp);
    }
    static $utc = null;
    if ($utc === null) {
        $utc = new DateTimeZone('UTC');
    }
    $format = str_replace('S', '', translate_with_gettext_context($format, 'date format', 'paintops'));
    return wp_date($format, $timestamp, $utc);
}

/**
 * The gettext bridge: while a painter's locale is switched, WordPress's
 * own strings that this plugin also translates (month and day names,
 * which wp_date() reads from WP_Locale through the 'default' domain)
 * come out of the plugin's file. A site without the core language pack
 * for that locale still gets Spanish month names on the painter screens.
 * Only strings the plugin's file knows are touched; everything else in
 * the default domain is left to WordPress. Untyped and guarded: these
 * run on every gettext call of every plugin, including __(null), and a
 * re-entrancy flag keeps another plugin's gettext filter that itself
 * translates from looping through here.
 */
function paintops_bridge_default_domain($translation, $text = '', $domain = 'default') {
    static $in = false;
    if ($in || $domain !== 'default' || !is_string($translation) || !is_string($text) || $translation !== $text || !paintops_locale_is_switched()) {
        return $translation;
    }
    $in = true;
    $ours = translate($text, 'paintops');
    $in = false;
    return (is_string($ours) && $ours !== $text) ? $ours : $translation;
}

function paintops_bridge_default_domain_with_context($translation, $text = '', $context = '', $domain = 'default') {
    static $in = false;
    if ($in || $domain !== 'default' || !is_string($translation) || !is_string($text) || !is_string($context) || $translation !== $text || !paintops_locale_is_switched()) {
        return $translation;
    }
    $in = true;
    $ours = translate_with_gettext_context($text, $context, 'paintops');
    $in = false;
    return (is_string($ours) && $ours !== $text) ? $ours : $translation;
}
add_filter('gettext', 'paintops_bridge_default_domain', 10, 3);
add_filter('gettext_with_context', 'paintops_bridge_default_domain_with_context', 10, 4);

/**
 * A record label ("Job", "Request") in the current language. The labels
 * are compared as English words in a few places, so the helper that
 * produces them stays English and the screens translate at the point of
 * display.
 */
function paintops_record_label_i18n(string $label): string {
    switch ($label) {
        case 'Job':
            return __('Job', 'paintops');
        case 'Request':
            return __('Request', 'paintops');
        case 'Quote':
            return __('Quote', 'paintops');
        case 'Estimate':
            return __('Estimate', 'paintops');
        case 'Bid':
            return __('Bid', 'paintops');
        default:
            return $label;
    }
}

/**
 * An expense category ("Materials/Supplies") in the current language. The
 * stored value stays English (reports and the Financials page compare it
 * as such); only the option a painter reads is translated.
 */
function paintops_expense_category_label(string $category): string {
    switch ($category) {
        case 'Materials/Supplies':
            return __('Materials/Supplies', 'paintops');
        case 'Subcontractor':
            return __('Subcontractor', 'paintops');
        case 'Equipment/Rental':
            return __('Equipment/Rental', 'paintops');
        case 'Other':
            return __('Other', 'paintops');
        default:
            return $category;
    }
}

<?php
/**
 * Included File: Larger text, per person (ease-of-use pass, 1.2.084)
 *
 * Mike 2026-10-26: "There are a lot of people that will try PaintClarity
 * without a good technical background ... font size and readability on
 * small phones." The phone text floor in paintops-app.css lifts the small
 * styles for everyone; this is the switch on top of it, the one a painter
 * over 45 finds on their own: "Larger text" in the More sheet, saved on
 * their own account (user meta paintops_text_large), so it follows them to
 * every phone they sign in on. On, the body carries po-text-large and the
 * app is drawn about 12% bigger (a zoom on the app root, the same thing a
 * browser's own zoom does, so nothing is laid out twice).
 *
 * The switch is a nonce'd POST to the current page, handled on
 * template_redirect at priority 1 like the other small toggles, then a
 * redirect back so a refresh never repeats it.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Is Larger text on for this person? Their own switch wins ('1' or '0' in
 * user meta); never touched, the site default applies: ON for a site
 * installed from 1.2.085 on (Mike 2026-10-26: "Default for new installs
 * 'larger'"), OFF for a site that updated into it (nothing shifts on a
 * live site without the person choosing it). paintops_text_large_default
 * is seeded by the installer with the same new-vs-upgrade test the other
 * defaults use.
 */
function paintops_text_large(int $uid = 0): bool {
    $uid = $uid > 0 ? $uid : get_current_user_id();
    if ($uid <= 0) {
        return false;
    }
    $own = (string) get_user_meta($uid, 'paintops_text_large', true);
    if ($own === '1' || $own === '0') {
        return $own === '1';
    }
    return (string) get_option('paintops_text_large_default', '0') === '1';
}

/** The body class the stylesheet keys on. */
function paintops_text_size_body_class(array $classes): array {
    if (paintops_text_large()) {
        $classes[] = 'po-text-large';
    }
    return $classes;
}
add_filter('body_class', 'paintops_text_size_body_class');

/**
 * The switch itself: one button, reads "Larger text: Off" or "Larger text: On".
 *
 * $where is 'sheet' (the phone's More sheet) or 'sidebar' (the laptop's
 * sidebar foot, audit 2026-10-26 decision 4). The zoom the switch
 * controls applies on phones only, so the sidebar's label says so: a
 * laptop owner is setting it for their own phone (it is per person).
 */
function paintops_render_text_size_toggle(string $where = 'sheet'): string {
    if (!is_user_logged_in()) {
        return '';
    }
    $on = paintops_text_large();
    $label = $where === 'sidebar' ? __('Larger text on your phone', 'paintops') : __('Larger text', 'paintops');
    $html  = '<form method="post" class="po-text-size-form">';
    $html .= paintops_nonce_field('paintops_text_size_action', 'paintops_text_size_nonce', true, false);
    $html .= '<input type="hidden" name="paintops_text_size_to" value="' . ($on ? '0' : '1') . '">';
    $html .= '<button type="submit" name="paintops_text_size_toggle" value="1" class="po-text-size-btn" aria-pressed="' . ($on ? 'true' : 'false') . '">'
        . '<span class="dashicons dashicons-editor-textcolor" aria-hidden="true"></span>'
        . esc_html($label) . ': <strong>' . ($on ? esc_html__('On', 'paintops') : esc_html__('Off', 'paintops')) . '</strong>'
        . '</button>';
    $html .= '</form>';
    return $html;
}

/** Save the switch and go back to the page it was pressed on. */
function paintops_handle_text_size_toggle(): void {
    if (!isset($_POST['paintops_text_size_toggle']) || !is_user_logged_in()) {
        return;
    }
    check_admin_referer('paintops_text_size_action', 'paintops_text_size_nonce');
    $to  = isset($_POST['paintops_text_size_to']) && (string) wp_unslash($_POST['paintops_text_size_to']) === '1';
    $uid = get_current_user_id();
    // '0' is stored, not deleted: an explicit Off has to beat a site
    // default of On.
    update_user_meta($uid, 'paintops_text_large', $to ? '1' : '0');
    $back = function_exists('paintops_current_url') ? paintops_current_url() : (function_exists('paintops_app_url') ? paintops_app_url() : home_url('/'));
    wp_safe_redirect($back);
    exit;
}
add_action('template_redirect', 'paintops_handle_text_size_toggle', 1);

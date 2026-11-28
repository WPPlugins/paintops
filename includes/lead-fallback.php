<?php
/** An inert placeholder when premium request-form files are not installed. */
if (!defined('ABSPATH')) { exit; }
function paintops_lead_unavailable_shortcode(): string {
    return current_user_can('manage_options') ? '<p class="paintops-notice">The quote request form is part of PaintClarity Pro. Visitors see nothing here.</p>' : '';
}
add_shortcode('paintops_quote_form', 'paintops_lead_unavailable_shortcode');
add_action('template_redirect', static function () {
    if (function_exists('paintops_lead_embed_render') || empty($_GET[paintops_public_param_key('quote_form')])) { return; }
    nocache_headers();
    status_header(404);
    header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
    echo '<!doctype html><html><head><meta name="robots" content="noindex,nofollow"><title>Form unavailable</title></head><body><p>This request form is not available. Please contact the business directly.</p></body></html>';
    exit;
}, 0);

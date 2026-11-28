<?php
// Plugin Check / PHPCS: category-level exclusions with reasons (the same four as paintops.php, where this code lived until the 1.2.083 slimming pass).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing and filter parameters (which screen/record to show); every state-changing handler verifies a nonce before writing.
/**
 * Included File: Setup banner, Help Center and Setup Health board
 *
 * paintops_setup_attention_items() (what a fresh install still needs),
 * paintops_render_setup_banner() (the dashboard nudge), the wp-admin
 * Help Center page (paintops_render_help_center()) and the Setup Health
 * board at the top of PaintClarity > Settings
 * (paintops_render_setup_health_section()). The settings page itself and
 * its save handlers are in includes/admin-pages.php and are untouched.
 *
 * Moved verbatim out of paintops.php in the 1.2.083 second slimming pass
 * (2026-10-20). Loaded from the main file right after includes/schema.php,
 * so every function here exists at the same moment it always did.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The items a fresh install still needs an Administrator to fill in
 * before quotes look professional: the identity fields that print on
 * every customer-facing document, plus the published Terms. Shared by
 * the dashboard setup banner and the Help Center checklist so the two
 * can never disagree. Empty array = fully set up.
 */
function paintops_setup_attention_items(): array {
    if (!function_exists('paintops_company_profile')) {
        return [];
    }
    $profile = paintops_company_profile();
    $business_url = paintops_settings_open_url('admin.php?page=paintops-business&po_open=company-profile');
    $items = [];
    if (trim((string) ($profile['name'] ?? '')) === '') {
        $items[] = ['label' => 'Business name', 'hint' => 'Prints on every quote and invoice.', 'url' => $business_url];
    }
    if (trim((string) ($profile['logo'] ?? '')) === '') {
        $items[] = ['label' => 'Business logo', 'hint' => 'Shown at the top of quotes, invoices, and the customer pages.', 'url' => $business_url];
    }
    if (trim((string) ($profile['email'] ?? '')) === '') {
        $items[] = ['label' => 'Business email', 'hint' => 'Where customer questions and notifications go.', 'url' => $business_url];
    }
    if (function_exists('paintops_quote_terms') && trim(paintops_quote_terms()) === '') {
        $items[] = ['label' => 'Quote Terms &amp; Conditions', 'hint' => 'Published terms customers sign against when accepting.', 'url' => $business_url];
    }
    return $items;
}

/**
 * "Finish setting up PaintClarity" banner on the Jobs dashboard (Mike's
 * request, 2026-07-21). Administrators only; renders nothing once the
 * core identity items are filled in, and a dismissal (per user, nonce
 * checked) hides it permanently for people who prefer the checklist in
 * Help. The links go straight to the screens that need the attention.
 */
/**
 * "Start here", the three things that make the app useful on day one
 * (ease-of-use pass, 1.2.084, audit section 4): your business name, your
 * first quote or job, your first painter. Administrators only, on the Jobs
 * dashboard above the setup banner. Each step ticks itself off from the
 * data, the card goes away on its own when all three are done, and "Hide
 * this" (per user, nonce checked) puts it away early for a one-person shop
 * that will never add a painter.
 */
function paintops_render_start_here_card(): void {
    if (!current_user_can('manage_options')) {
        return;
    }
    if (isset($_GET['dismissStartHere'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'paintops_dismiss_start_here')) {
        update_user_meta(get_current_user_id(), 'paintops_start_here_dismissed', '1');
        return;
    }
    if (!paintops_start_here_open()) {
        return; // hidden, or all three done: nothing to say
    }
    $steps = paintops_start_here_steps();
    $dismiss_url = esc_url(wp_nonce_url(add_query_arg('dismissStartHere', '1'), 'paintops_dismiss_start_here'));
    echo '<div class="po-start-here">';
    echo '<div class="po-start-head"><h3>Start here</h3><a class="po-start-hide" href="' . $dismiss_url . '" title="Hide this card">Hide this</a></div>';
    echo '<p class="po-start-intro">Three steps and PaintClarity is working for you. The card goes away on its own when they are done.</p>';
    echo '<ol class="po-start-steps">';
    foreach ($steps as $i => $s) {
        echo '<li class="po-start-step' . ($s['done'] ? ' is-done' : '') . '">';
        echo '<span class="po-start-mark" aria-hidden="true">' . ($s['done'] ? '&#10003;' : (int) ($i + 1)) . '</span>';
        echo '<span class="po-start-text"><strong>' . esc_html($s['label']) . '</strong> <span class="po-start-hint">' . esc_html($s['hint']) . '</span></span>';
        if (!$s['done']) {
            echo '<a class="paintops-btn paintops-btn-primary po-start-btn" href="' . esc_url($s['url']) . '">' . esc_html($s['button']) . '</a>';
        } else {
            echo '<span class="po-start-donelabel">Done</span>';
        }
        echo '</li>';
    }
    echo '</ol></div>';
}

/**
 * Whether the current user still has the "Start here" card in front of
 * them: an administrator who has not hidden it, with at least one of the
 * three steps still open. Everyone else never sees the card. The phone
 * install offer waits for this to be false (setup audit 1.2.092, item 3),
 * so it never competes with first-run setup.
 */
function paintops_start_here_open(): bool {
    if (!current_user_can('manage_options')) {
        return false;
    }
    if (get_user_meta(get_current_user_id(), 'paintops_start_here_dismissed', true) === '1') {
        return false;
    }
    foreach (paintops_start_here_steps() as $step) {
        if (!$step['done']) {
            return true;
        }
    }
    return false;
}

/**
 * The three steps, each with its done flag read from the data.
 */
function paintops_start_here_steps(): array {
    $profile = function_exists('paintops_company_profile') ? paintops_company_profile() : [];
    $has_name = trim((string) ($profile['name'] ?? '')) !== '';
    $has_job  = function_exists('paintops_jobs_exist') && paintops_jobs_exist();
    $painters = function_exists('paintops_worker_role_slug') ? get_users(['role' => paintops_worker_role_slug(), 'number' => 1, 'fields' => 'ID']) : [];
    return [
        ['label' => 'Add your business name', 'hint' => 'It prints on every quote and invoice.', 'done' => $has_name,
         'url' => paintops_settings_open_url('admin.php?page=paintops-business&po_open=company-profile'), 'button' => 'Add it'],
        ['label' => 'Create your first quote or job', 'hint' => 'A request, a quote or a job you already have.', 'done' => $has_job,
         'url' => paintops_admin_url(['newJob' => 1]), 'button' => 'New'],
        ['label' => 'Add a painter and send them the app', 'hint' => 'They get a link to their own jobs and time clock.', 'done' => !empty($painters),
         'url' => admin_url('admin.php?page=paintops-workers'), 'button' => 'Add a painter'],
    ];
}

function paintops_render_setup_banner(): void {
    if (!current_user_can('manage_options')) {
        return;
    }
    if (isset($_GET['dismissSetupBanner'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'paintops_dismiss_setup_banner')) {
        update_user_meta(get_current_user_id(), 'paintops_setup_banner_dismissed', '1');
        return;
    }
    if (get_user_meta(get_current_user_id(), 'paintops_setup_banner_dismissed', true) === '1') {
        return;
    }
    $items = paintops_setup_attention_items();
    if (!$items) {
        return; // fully set up, render nothing (house convention)
    }
    $dismiss_url = esc_url(wp_nonce_url(add_query_arg('dismissSetupBanner', '1'), 'paintops_dismiss_setup_banner'));
    $help_url    = esc_url(paintops_admin_url(['help' => 1]));

    // The background here is hardcoded amber, so the INK has to be hardcoded
    // too. Without it the heading inherits --po-heading and the list text
    // inherits --po-text, both of which a dark theme sets to light colours
    // meant for a near-black card: on this cream panel the heading measured
    // about 1.9:1. Any panel that fixes its own background must fix its own
    // text (2026-09-14).
    echo '<div class="po-setup-banner" style="border:1px solid #e0c36a;background:#fff8e5;border-radius:10px;padding:16px 18px;margin:0 0 16px;color:#5c4a1a;">';
    echo '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;">';
    echo '<h3 style="margin:0 0 6px;font-size:16px;color:#6b4f1a;">Finish setting up PaintClarity</h3>';
    echo wp_kses('<a href="' . esc_url($dismiss_url) . '" style="color:#8a6d3b;font-size:12px;white-space:nowrap;" title="Hide this permanently; the checklist stays available under More &gt; Help">Hide this</a>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '</div>';
    echo '<p style="margin:0 0 10px;font-size:13px;color:#6b5a1f;">A few details are still missing that print on your customer-facing quotes and invoices:</p>';
    echo '<ul style="margin:0 0 12px;padding-left:20px;font-size:14px;">';
    foreach ($items as $item) {
        echo wp_kses('<li style="margin-bottom:4px;"><a href="' . esc_url($item['url']) . '" style="font-weight:600;">' . esc_html($item['label']) . '</a> <span style="color:#8a7f3f;font-size:12px;">' . esc_html($item['hint']) . '</span></li>', paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    echo '</ul>';
    echo wp_kses('<a href="' . esc_url($help_url) . '" style="font-size:13px;font-weight:600;">Open the full setup checklist &rarr;</a>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '</div>';
}

/**
 * The in-app Help page (?help=1, reachable from the More menu; Mike's
 * request 2026-07-21). Everyone gets the Help Center link; only
 * Administrators additionally see the setup checklist with status dots
 * and direct links into wp-admin, since those screens are
 * manage_options-gated anyway.
 */
function paintops_render_help_center(): void {
    $kb_url   = 'https://paintclarity.com/help-center/';
    // The five-minute walkthrough video (Mike 2026-10-04). Links to the
    // help-center article, which holds the player and the chapter links,
    // rather than embedding YouTube here: nothing on this page should
    // call a third party on its own.
    $tour_url = 'https://paintclarity.com/help-center/#kb-paintclarity-walkthrough-full-app-tour';

    echo '<div class="cs-financial-box">';
    echo '<h3 style="margin-top:0;">' . esc_html__('Watch the walkthrough', 'paintops') . '</h3>';
    echo '<p style="margin:0 0 12px;">' . esc_html__('A five-minute tour of PaintClarity, from the first quote to the finished job, with chapter links so you can jump straight to the part you need.', 'paintops') . '</p>';
    echo '<p style="margin:0;"><a class="paintops-btn paintops-btn-primary" href="' . esc_url($tour_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Watch the walkthrough', 'paintops') . '</a></p>';
    echo '</div>';

    echo '<div class="cs-financial-box">';
    echo '<h3 style="margin-top:0;">' . esc_html__('Help Center', 'paintops') . '</h3>';
    echo '<p style="margin:0 0 12px;">' . esc_html__('Step-by-step guides for everything in PaintClarity: quoting, scheduling, crews, photos, payments, and reports.', 'paintops') . '</p>';
    echo '<p style="margin:0;"><a class="paintops-btn paintops-btn-primary" href="' . esc_url($kb_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open the Help Center', 'paintops') . '</a></p>';
    echo '</div>';

    if (!current_user_can('manage_options')) {
        return;
    }

    $profile      = function_exists('paintops_company_profile') ? paintops_company_profile() : [];
    $business_url = paintops_settings_open_url('admin.php?page=paintops-business&po_open=company-profile');
    $settings_url = admin_url('admin.php?page=paintops-settings');
    $health_url   = paintops_settings_open_url('admin.php?page=paintops-settings&po_open=setup-health');
    $stripe_url   = paintops_settings_open_url('admin.php?page=paintops-settings&po_open=stripe-payments');
    $openai_url   = paintops_settings_open_url('admin.php?page=paintops-settings&po_open=ai-settings');
    // Each row: done?, label, hint, destination. The first four mirror
    // paintops_setup_attention_items(); the rest are the wider setup
    // surface. Stripe/OpenAI rows exist only in the premium build.
    $rows = [
        [trim((string) ($profile['name'] ?? '')) !== '', 'Business name', 'Prints on every quote and invoice.', $business_url],
        [trim((string) ($profile['logo'] ?? '')) !== '', 'Business logo', 'Tops your quotes, invoices, and customer pages.', $business_url],
        [trim((string) ($profile['email'] ?? '')) !== '', 'Business email', 'Where customer questions and notifications go.', $business_url],
        [!function_exists('paintops_quote_terms') || trim(paintops_quote_terms()) !== '', 'Quote Terms &amp; Conditions', 'Customers sign against these when accepting.', $business_url],
        [!function_exists('paintops_maps_api_key') || trim((string) paintops_maps_api_key()) !== '', 'Google Maps key', 'Powers address autocomplete and job maps.', $health_url],
        [!function_exists('paintops_site_is_secure') || paintops_site_is_secure(), 'HTTPS', 'Required for the phone app, offline mode, and online payments.', $health_url],
    ];
    if (function_exists('paintops_stripe_is_configured')) {
        $rows[] = [paintops_stripe_is_configured(), 'Stripe keys', 'Enables online deposits and invoice payments.', $stripe_url];
    }
    if (function_exists('paintops_openai_is_configured')) {
        $rows[] = [paintops_openai_is_configured(), 'OpenAI key', 'Enables the AI estimating and receipt tools.', $openai_url];
    }

    echo '<div class="cs-financial-box po-help-list">';
    echo '<h3 style="margin-top:0;">Setup checklist</h3>';
    foreach ($rows as $r) {
        [$done, $label, $hint, $url] = $r;
        $dot = $done
            ? '<span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#46b450;flex:none;margin-top:4px;" title="Done"></span>'
            : '<span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#d68000;flex:none;margin-top:4px;" title="Needs attention"></span>';
        echo '<div style="display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-bottom:1px solid var(--po-card-border,#eee);">';
        echo wp_kses($dot, paintops_kses_allowed_html(), paintops_kses_protocols());
        echo wp_kses('<div style="flex:1;"><strong>' . $label . '</strong><br><span style="font-size:12px;color:var(--po-text-muted,#777);">' . esc_html($hint) . '</span></div>', paintops_kses_allowed_html(), paintops_kses_protocols());
        echo '<a href="' . esc_url($url) . '" style="font-size:13px;font-weight:600;white-space:nowrap;">' . ($done ? 'Review' : 'Set up') . '</a>';
        echo '</div>';
    }
    echo '<p style="margin:12px 0 0;font-size:12px;color:var(--po-text-muted,#777);">The full Setup Health board (app page, email sending, security detail) lives in <a href="' . esc_url($settings_url) . '">PaintClarity &gt; Settings</a>.</p>';
    echo '</div>';
}

/**
 * Setup Health board: one consolidated, status-driven panel at the top of
 * the Settings page. Shows at a glance whether each core piece of the
 * install is set up, and folds the actual control for each item inline so
 * the owner fixes it in place. Replaces the old standalone App Page, Date
 * & Time, Security (HTTPS), Google Maps, Job Notification, and Email
 * Deliverability sections (Mike's call, to thin Settings into a single
 * setup surface and shorten the page). Stripe and AI keep their own
 * sections for now (heavier Pro-gated forms, deferred).
 *
 * Every folded control still POSTs with the SAME field name + nonce it
 * always used, so the save handlers at the top of
 * paintops_render_settings_page() are untouched: only the markup moved.
 *
 * Status per item: 'good' green, 'attention' amber (recommended, take a
 * look), 'blocked' red (a real feature is off), 'optional' gray (fine to
 * leave unset). The summary chip counts attention + blocked only. A
 * 'blocked' item (or the email test result) opens its row automatically so
 * the problem is visible without a click.
 */
function paintops_render_setup_health_section(int $page_id, string $app_url, string $last_error, ?bool $test_email_result): void {
    list($tz_label, $tz_named) = paintops_timezone_label();
    $secure   = paintops_site_is_secure();
    $maps_set = paintops_maps_api_key() !== '';
    $notif_on = paintops_notifications_enabled();
    // One shared mail check (includes/plugin-recommend.php): known mailer
    // plugins such as FluentSMTP, a replaced wp_mail(), or a phpmailer_init
    // hook from outside WordPress core and PaintClarity.
    $mail_det = function_exists('paintops_mail_transport_detect')
        ? paintops_mail_transport_detect()
        : ['found' => function_exists('paintops_mail_transport_configured') && paintops_mail_transport_configured(), 'name' => '', 'configured' => null, 'source' => ''];
    $mail_ok  = $mail_det['found'] && $mail_det['configured'] !== false;

    // Per-item status.
    $st_app     = $last_error ? 'blocked' : 'good';
    $st_time    = $tz_named ? 'good' : 'attention';
    $st_https   = $secure ? 'good' : 'blocked';
    $st_offline = $secure ? 'good' : 'blocked';
    $st_maps    = $maps_set ? 'good' : 'optional';
    // Updates: only a pending update counts as needing attention. Having
    // automatic updates switched off while the site is current is a
    // legitimate choice (a lot of hosts and agencies manage updates
    // centrally), so it reads as optional rather than nagging every owner
    // forever in the section's summary chip.
    $po_pending_update = paintops_pending_update_version();
    $po_auto_supported = paintops_auto_updates_supported();
    $po_auto_enabled   = $po_auto_supported && paintops_auto_updates_enabled();
    $po_upd_blocked = paintops_updates_blocked_by_license();
    if ($po_upd_blocked || $po_pending_update !== '') {
        $st_upd = 'attention';
    } else {
        $st_upd = $po_auto_enabled ? 'good' : 'optional';
    }
    $st_notif   = $notif_on ? 'good' : 'attention';
    // Email: only when no mailer was found at all, recommend a free SMTP
    // plugin through the shared helper (details window with Install Now,
    // or Activate when it is installed but off).
    $mail_recs = [];
    if (!$mail_det['found'] && function_exists('paintops_plugin_recommendation')) {
        foreach (['wp-mail-smtp' => 'WP Mail SMTP', 'post-smtp' => 'Post SMTP'] as $po_slug => $po_name) {
            $po_rec = paintops_plugin_recommendation($po_slug, $po_name);
            if ($po_rec['state'] !== 'active') {
                $mail_recs[] = $po_rec;
            }
        }
    }
    $st_mail    = $mail_ok ? 'good' : 'attention';
    // Quote form (2026-10-01, Codex): a Turnstile key pair that cannot be a
    // key pair, or a run of token-less requests, means the spam check is not
    // working. Since 1.2.092 those requests wait in Unverified requests for
    // review. That belongs on the health board, not only inside the Quote
    // Request Form section.
    $po_lead_on   = function_exists('paintops_lead_settings') && !empty(paintops_lead_settings()['enabled']);
    $po_ts_warn   = ($po_lead_on && function_exists('paintops_lead_turnstile_warning')) ? paintops_lead_turnstile_warning() : '';
    $st_lead      = !$po_lead_on ? 'optional' : ($po_ts_warn !== '' ? 'blocked' : 'good');

    $need = 0;
    foreach ([$st_app, $st_upd, $st_time, $st_https, $st_offline, $st_maps, $st_notif, $st_mail, $st_lead] as $s) {
        if ($s === 'attention' || $s === 'blocked') {
            $need++;
        }
    }

    if ($need === 0) {
        $chip = '<span style="color:#1a7f37;font-weight:600;">All set</span>';
    } else {
        $has_blocked = ($st_app === 'blocked' || $st_https === 'blocked' || $st_offline === 'blocked' || $st_lead === 'blocked');
        $chip_color = $has_blocked ? '#a94442' : '#8a5a00';
        $chip = '<span style="color:' . $chip_color . ';font-weight:600;">' . esc_html((string) $need) . ' need' . ($need === 1 ? 's' : '') . ' attention</span>';
    }

    $glyph = static function (string $status): string {
        switch ($status) {
            case 'good':      return '&#10003;';
            case 'attention': return '!';
            case 'blocked':   return '&times;';
            default:          return '-';
        }
    };

    paintops_enqueue_style('settings-health');

    echo wp_kses('<details class="paintops-settings-section" open><summary>Setup Health' . paintops_settings_summary_right($chip) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<p class="po-health-intro">A quick status check of your PaintClarity setup. Open any item to fix it right here.</p>';

    // Opens one status row. Force-open a blocked item (or an item flagged by
    // the caller) so a real problem is visible without a click. The status
    // text sits to the right of the name, then the shared entry caret.
    $open_entry = static function (string $status, string $name, string $stat_text, bool $force_open = false) use ($glyph) {
        $open = ($status === 'blocked' || $force_open) ? ' open' : '';
        echo wp_kses('<details class="paintops-settings-entry"' . esc_attr($open) . '><summary>', paintops_kses_allowed_html(), paintops_kses_protocols());
        echo wp_kses('<span class="po-health-dot ' . esc_attr($status) . '">' . $glyph($status) . '</span> ', paintops_kses_allowed_html(), paintops_kses_protocols());
        echo esc_html($name);
        // Plain separator for screen readers and copied text ("Email
        // deliverability: No SMTP detected"); on screen the status sits
        // at the right, so it stays visually hidden.
        echo '<span class="screen-reader-text">: </span><span class="po-health-stat">' . esc_html($stat_text) . '</span>';
        echo '</summary><div class="paintops-settings-entry-body">';
    };
    $close_entry = static function () {
        echo '</div></details>';
    };

    // --- App Page ---
    $open_entry($st_app, 'App Page', $last_error ? 'Error, see below' : 'Page ID ' . $page_id);
    echo '<table class="form-table" role="presentation">';
    echo wp_kses('<tr><th scope="row">Address</th><td><a href="' . esc_url($app_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($app_url) . '</a>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<p class="description">Created automatically on activation; holds the <code>[paintops_app]</code> shortcode.</p></td></tr>';
    echo '<tr><th scope="row">Page ID</th><td>' . esc_html((string) $page_id) . '</td></tr>';
    if ($last_error) {
        echo '<tr><th scope="row">Last Page Error</th><td><code>' . esc_html((string) $last_error) . '</code></td></tr>';
    }
    echo '</table>';
    echo '<form method="post">';
    paintops_nonce_field('paintops_recreate_page_action');
    echo '<p><button type="submit" name="paintops_recreate_page" value="1" class="button">Check / Recreate App Page</button></p>';
    echo '</form>';
    $close_entry();

    // --- Updates ---
    // Placed high on purpose. The owner works on the front-end app page and
    // may never open wp-admin > Plugins, so this and the in-app banner are
    // the only two places PaintClarity ever tells them a version is waiting.
    if ($po_upd_blocked) {
        $upd_stat = 'Not receiving updates';
    } elseif ($po_pending_update !== '') {
        $upd_stat = $po_pending_update . ' available';
    } elseif (!$po_auto_supported) {
        $upd_stat = 'Managed by your host';
    } else {
        $upd_stat = $po_auto_enabled ? 'Automatic' : 'Manual';
    }
    $open_entry($st_upd, 'Updates', $upd_stat, $po_upd_blocked || $po_pending_update !== '');
    echo '<p class="description">This is <strong>PaintClarity ' . esc_html(paintops_edition_label()) . '</strong> on version <strong>' . esc_html(PAINTOPS_VERSION) . '</strong>. Updates carry fixes, new features, and WordPress compatibility work.</p>';

    if ($po_upd_blocked) {
        echo '<div class="paintops-settings-info" style="border-color:#f3c2bd;background:#fdecea;color:#8a1f1a;">';
        echo '<strong>This site is not receiving updates.</strong> It is running PaintClarity Pro without an active license. ';
        echo 'Pro sites are updated through your PaintClarity account rather than through WordPress.org, and that only happens while a license is active, so this copy will stay on version ' . esc_html(PAINTOPS_VERSION) . ' until something changes.';
        echo '</div>';
        echo '<p>Two ways to fix it, whichever suits this site:</p>';
        echo '<ul style="margin:0 0 12px 18px;list-style:disc;">';
        echo wp_kses('<li style="margin:4px 0;"><strong><a href="' . esc_url(paintops_license_activation_url()) . '">Activate a license</a></strong> if you already have a key. That opens the license box on the Plugins screen, which is the only place WordPress lets a key be entered: the Upgrade screen is a checkout and has no key field. Updates resume straight away.</li>', paintops_kses_allowed_html(), paintops_kses_protocols());
        echo '<li style="margin:4px 0;"><strong>Switch to the free version</strong> from WordPress.org, if this site does not need the Pro features. Your jobs, quotes, customers and photos are not touched by the switch: they live in your database and media library, not in the plugin folder, and PaintClarity has no uninstall routine that removes them.</li>';
        echo '</ul>';
        // The plugin search screen is a dead end here and people get stuck on
        // it: the free and Pro builds share the folder paintops/ and the
        // wordpress.org slug on purpose (that shared identity is what lets a
        // site move between channels without reinstalling), so Add Plugin
        // matches by slug, reports "Installed" and offers no button. The
        // upload route is the one that works. WordPress 6.9 allows the
        // overwrite whether the uploaded zip is newer, older or the SAME
        // version, it only blocks on a PHP or WordPress requirement mismatch,
        // and both builds carry identical requirements. Verified in core:
        // wp-admin/includes/class-plugin-installer-skin.php.
        echo '<div class="paintops-settings-info" style="border-color:#c4d4ee;background:#f3f9fd;color:#1f4f66;">';
        echo '<strong>How to switch.</strong> The plugin search screen will show PaintClarity as <em>Installed</em> with no button. That is expected: the free and Pro builds share one plugin folder, so WordPress already sees it there. Use the upload route instead.';
        echo '</div>';
        echo '<ol style="margin:0 0 12px 18px;list-style:decimal;">';
        echo wp_kses('<li style="margin:4px 0;">Download the zip from <a href="https://wordpress.org/plugins/paintops/" target="_blank" rel="noopener noreferrer">wordpress.org/plugins/paintops</a>.</li>', paintops_kses_allowed_html(), paintops_kses_protocols());
        echo '<li style="margin:4px 0;">Go to <strong>Plugins &rarr; Add Plugin</strong>, click <strong>Upload Plugin</strong> at the top, choose that zip, and click <strong>Install Now</strong>.</li>';
        echo '<li style="margin:4px 0;">WordPress shows the installed copy beside the uploaded one. Click <strong>Replace current with uploaded</strong>.</li>';
        echo '</ol>';
        echo '<p class="description" style="margin:0 0 12px;">Do not delete PaintClarity first. Deleting and reinstalling also keeps your data, but between the two steps your app page shows unprocessed shortcode text to anyone who visits it.</p>';
    } elseif ($po_pending_update !== '') {
        echo '<div class="paintops-settings-info" style="border-color:#e3c27e;background:#fff8ec;color:#8a5a00;">';
        echo '<strong>Version ' . esc_html($po_pending_update) . ' is waiting to install.</strong> Updating takes a few seconds and does not touch your jobs, quotes, customers, or photos.';
        echo '</div>';
        echo wp_kses('<p><a class="button button-primary" href="' . esc_url(paintops_update_now_url()) . '">Update to ' . esc_html($po_pending_update) . ' now</a></p>', paintops_kses_allowed_html(), paintops_kses_protocols());
    } else {
        echo '<div class="notice notice-success inline"><p>This site is running the newest version PaintClarity knows about.</p></div>';
    }

    if ($po_upd_blocked) {
        // The automatic-updates switch is deliberately not offered here. It
        // writes WordPress's list, and WordPress is not the update source for
        // a Pro site, so turning it on would look like a fix and change
        // nothing. Sort the license or the build first.
        echo '';
    } elseif (!$po_auto_supported) {
        echo '<p class="description">Automatic updates are switched off for this whole site, usually by the host or by a setting in <code>wp-config.php</code>. Ask your host if you want them on. Until then, check back here now and then, or watch for the banner in the app.</p>';
    } else {
        echo '<form method="post">';
        paintops_nonce_field('paintops_save_auto_updates_action');
        echo '<p><label><input type="checkbox" name="paintops_auto_updates" value="1"' . checked($po_auto_enabled, true, false) . '> Install PaintClarity updates automatically</label></p>';
        echo '<p class="description">Recommended. WordPress installs each new version on its own, in the background, so the office never has to remember to. This is the same switch as the Auto-updates column on the Plugins screen, so turning it on here turns it on there too.</p>';
        echo '<p><button type="submit" name="paintops_save_auto_updates" value="1" class="button button-primary">Save</button></p>';
        echo '</form>';
    }
    $close_entry();

    // --- Date & Time (timezone) ---
    $open_entry($st_time, 'Date & Time', $tz_label);
    echo '<p class="description">PaintClarity shows every date and time (schedules, the calendar, check-in / check-out, and quote dates) in your site\'s timezone.</p>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row">Current time</th><td><strong>' . esc_html(wp_date('l, F j, Y g:i a')) . '</strong></td></tr>';
    echo '<tr><th scope="row">Timezone</th><td>' . esc_html($tz_label) . '</td></tr>';
    echo '</table>';
    if (!$tz_named) {
        echo '<div class="paintops-settings-info" style="border-color:#e3c27e;background:#fff8ec;color:#8a5a00;">';
        echo '<strong>Heads up:</strong> your timezone is a fixed UTC offset, which does not adjust for daylight saving, so times can be an hour off for part of the year. For accurate local time year-round, pick your city (for example New York, Chicago, Denver, or Los Angeles) instead of an offset.';
        echo '</div>';
    }
    echo '<p>If the time above looks wrong, set it under <a href="' . esc_url(admin_url('options-general.php#timezone_string')) . '">Settings &rarr; General &rarr; Timezone</a>: choose your city, then Save Changes. This adjusts times everywhere in WordPress, not just PaintClarity.</p>';
    $close_entry();

    // --- Security (HTTPS) ---
    $open_entry($st_https, 'Security (HTTPS)', $secure ? 'Secure' : 'Not secure');
    if ($secure) {
        echo '<p>Your site is served over <strong>HTTPS</strong>. Nothing to do: everything in PaintClarity works, and customer, login, and payment data is encrypted in transit.</p>';
    } else {
        echo '<div class="paintops-settings-info" style="border-color:#f3c2bd;background:#fdecea;color:#8a1f1a;">';
        echo '<strong>Your site is not on https (the padlock in the browser).</strong> PaintClarity still runs, but the phone app, offline mode and online payments wait until it is. Your host turns this on, usually with one click under SSL or Security in the hosting panel.';
        echo '<details style="margin-top:8px;"><summary style="cursor:pointer;font-weight:600;">Details</summary><ul style="margin:8px 0 0 18px;list-style:disc;">';
        foreach (paintops_https_impacted_features() as $item) {
            echo '<li style="margin:4px 0;">' . esc_html($item) . '</li>';
        }
        echo '</ul></details></div>';
        $po_ssl = function_exists('paintops_plugin_recommendation') ? paintops_plugin_recommendation('really-simple-ssl', 'Really Simple Security') : ['state' => 'missing', 'html' => 'Really Simple Security', 'note' => ''];
        if ($po_ssl['state'] === 'active') {
            $po_ssl_text = 'Most hosts offer free SSL (Let\'s Encrypt) with a one-click toggle in your hosting panel. Really Simple Security is already turned on here, so check its settings too.';
        } else {
            $po_ssl_text = 'Most hosts offer free SSL (Let\'s Encrypt) with a one-click toggle in your hosting panel, or a free plugin such as ' . $po_ssl['html'] . ' (formerly Really Simple SSL) can handle it.'
                . ($po_ssl['note'] !== '' ? ' ' . esc_html($po_ssl['note']) : '');
        }
        echo wp_kses('<p>' . $po_ssl_text . ' If your site actually is on HTTPS and this warning is wrong (some reverse-proxy setups can confuse the check), it\'s safe to ignore.</p>', paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    $close_entry();

    // --- Offline app (PWA) ---
    $open_entry($st_offline, 'Offline app', $secure ? 'Ready' : 'Needs HTTPS');
    if ($secure) {
        echo '<p>The offline app is <strong>ready</strong>. Crews can install PaintClarity to their phone home screen and keep reading jobs (and using the offline time clock) with no signal; queued check-ins sync when they reconnect.</p>';
    } else {
        echo '<p>The offline app and home-screen install need <strong>HTTPS</strong> to run, browsers only register the service worker on a secure site. Fix the Security item above and this turns on automatically.</p>';
    }
    $close_entry();

    // --- Google Maps key ---
    $open_entry($st_maps, 'Google Maps key', $maps_set ? 'Configured' : 'Optional, not set');
    echo '<p class="description">Powers address autocomplete, embedded maps, and geocoding. Directions work without it. <a href="https://console.cloud.google.com/google/maps-apis/credentials" target="_blank" rel="noopener noreferrer">Get / manage a key</a> and restrict it to your site\'s domain.</p>';
    echo '<form method="post">';
    paintops_nonce_field('paintops_save_maps_key_action');
    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="paintops_maps_api_key">API Key</label></th><td>';
    echo '<input type="text" id="paintops_maps_api_key" name="paintops_maps_api_key" class="regular-text" value="' . esc_attr(paintops_maps_api_key()) . '">';
    echo '</td></tr></table>';
    echo '<p><button type="submit" name="paintops_save_maps_key" value="1" class="button button-primary">Save Key</button></p>';
    echo '</form>';
    $close_entry();

    // --- Job notifications ---
    $open_entry($st_notif, 'Job notifications', $notif_on ? 'On' : 'Off');
    echo '<p class="description">Sends each assigned Painter/Helper a "job starts tomorrow" reminder email the day before, with the job address, customer, and time.</p>';
    echo '<form method="post">';
    paintops_nonce_field('paintops_save_notifications_enabled_action');
    echo '<p><label><input type="checkbox" name="notifications_enabled" value="1"' . checked($notif_on, true, false) . '> Send job reminder notifications</label></p>';
    echo '<p><button type="submit" name="paintops_save_notifications_enabled" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';
    $notif_url = esc_url(add_query_arg([
        'sendNotif' => 1,
        'token'     => paintops_notif_token(),
    ], home_url('/')));
    echo '<p class="description">Notifications also run once a day via WP-Cron (when the setting above is on). On a low-traffic site WP-Cron can be unreliable, so you can optionally point an external uptime/cron service at this URL as a backup trigger. Keep it private: anyone with this exact URL (including the token) can trigger it.</p>';
    echo wp_kses('<p><code>' . esc_html($notif_url) . '</code></p>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<form method="post">';
    paintops_nonce_field('paintops_regen_token_action');
    echo '<p><button type="submit" name="paintops_regen_token" value="1" class="button" onclick="return confirm(\'This invalidates the current URL. Continue?\');">Regenerate Token</button></p>';
    echo '</form>';
    $close_entry();

    // --- Email deliverability ---
    if ($mail_ok) {
        $po_mail_stat = $mail_det['name'] !== '' ? 'Sent through ' . $mail_det['name'] : 'SMTP active';
    } elseif ($mail_det['found']) {
        $po_mail_stat = $mail_det['name'] . ' not set up yet';
    } else {
        $po_mail_stat = 'No SMTP detected';
    }
    $open_entry($st_mail, 'Email deliverability', $po_mail_stat, $test_email_result !== null);
    echo '<p class="description">PaintClarity emails quotes, deposit confirmations, and job reminders through WordPress\'s standard mail system. By default (with no SMTP plugin installed), WordPress sends mail through your web host using PHP\'s built-in <code>mail()</code> function, which most inboxes (Gmail, Outlook, Yahoo, etc.) are increasingly likely to reject or send straight to spam because it isn\'t authenticated. A missed quote or deposit email is a missed job.</p>';
    if ($mail_ok && $mail_det['name'] !== '') {
        echo '<div class="notice notice-success inline"><p><strong>Email is sent through ' . esc_html($mail_det['name']) . '.</strong> This is the recommended setup. Use Send Test Email below now and then to check that mail still arrives.</p></div>';
    } elseif ($mail_ok) {
        echo '<div class="notice notice-success inline"><p>An SMTP plugin (or other mail customization) appears to be active on this site. This is the recommended setup.</p></div>';
    } elseif ($mail_det['found']) {
        echo '<div class="notice notice-warning inline"><p><strong>' . esc_html($mail_det['name']) . ' is on but not set up yet.</strong> Open its settings and connect it to your email provider (Gmail, Outlook, your hosting email, etc.), then use Send Test Email below to check that mail arrives.</p></div>';
    } else {
        $po_links = [];
        $po_notes = [];
        $po_any_install  = false;
        $po_any_activate = false;
        foreach ($mail_recs as $po_rec) {
            $po_links[] = $po_rec['html'];
            if ($po_rec['note'] !== '' && !in_array($po_rec['note'], $po_notes, true)) {
                $po_notes[] = $po_rec['note'];
            }
            $po_any_install  = $po_any_install || $po_rec['action'] === 'install';
            $po_any_activate = $po_any_activate || $po_rec['action'] === 'activate';
        }
        if ($po_links === []) {
            // Helper missing (should not happen): keep the original links.
            $po_links = ['<a href="https://wordpress.org/plugins/wp-mail-smtp/" target="_blank" rel="noopener noreferrer">WP Mail SMTP</a>', '<a href="https://wordpress.org/plugins/post-smtp/" target="_blank" rel="noopener noreferrer">Post SMTP</a>'];
        }
        $po_msg = '<strong>No SMTP plugin detected.</strong> We recommend installing a free one and connecting it to your email provider (Gmail, Outlook, your hosting email, etc.) so quotes and notifications reliably reach customers\' inboxes instead of their spam folder. '
            . (count($po_links) > 1 ? 'Two solid free options: ' : 'A solid free option: ') . implode(' or ', $po_links) . '.';
        if ($po_any_install) {
            $po_msg .= ' Click a name to see its details and an Install Now button without leaving this page.';
        }
        if ($po_any_activate) {
            $po_msg .= ' Activate turns on a plugin that is already installed here.';
        }
        foreach ($po_notes as $po_note) {
            $po_msg .= ' ' . esc_html($po_note);
        }
        echo wp_kses('<div class="notice notice-warning inline paintops-smtp-recommend"><p>' . $po_msg . '</p></div>', paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    if ($test_email_result !== null) {
        if ($test_email_result) {
            echo '<div class="notice notice-success inline"><p>Test email sent, check the inbox for your Company Profile email (or the site admin email if none is set). Delivery being accepted here doesn\'t guarantee it landed in the inbox rather than spam, so check both.</p></div>';
        } else {
            echo '<div class="notice notice-error inline"><p>wp_mail() reported failure sending the test email. This usually means your host\'s mail() function is disabled or an SMTP plugin is misconfigured, check your SMTP plugin\'s logs if you have one installed.</p></div>';
        }
    }
    echo '<form method="post">';
    paintops_nonce_field('paintops_send_test_email_action');
    echo '<p><button type="submit" name="paintops_send_test_email" value="1" class="button">Send Test Email</button></p>';
    echo '</form>';
    $close_entry();

    $open_entry($st_lead, 'Quote request form', !$po_lead_on ? 'Off' : ($po_ts_warn !== '' ? 'Spam check needs attention' : (function_exists('paintops_lead_turnstile_on') && paintops_lead_turnstile_on() ? 'On, Turnstile' : 'On')), $po_ts_warn !== '');
    if (function_exists('paintops_lead_setup_health_content')) {
        echo wp_kses(paintops_lead_setup_health_content($po_lead_on, $po_ts_warn), paintops_kses_allowed_html(), paintops_kses_protocols());
    } else {
        echo '<p class="description">The quote request form is part of PaintClarity Pro. Privacy and retention tools still cover previously saved requests.</p>';
    }
    $close_entry();

    echo '</div></details>';
}

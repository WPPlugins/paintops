<?php

/**
 * PaintClarity: the three big wp-admin settings screens.
 *
 * Moved out of paintops.php in 1.2.022, unchanged. Freemius's deployment
 * re-emits the MAIN plugin file and then edits its header block; above roughly
 * half a megabyte of printed output that header edit silently produces a
 * zero-byte paintops.php and the whole package is dead on arrival. Includes are
 * not re-emitted the same way, so the fix is simply to keep the main file small.
 * These three functions were 149KB of the 523KB main file and the single
 * cheapest thing to move, since nothing else refers to their internals.
 *
 * Measured: the add worked at 490,687 printed bytes on 2026-09-19 and failed at
 * 561,037 on 2026-09-17. Keep paintops.php under 480,000 bytes of source.
 * New admin settings markup belongs in here, not in the main file.
 *
 * Not gated: all three screens exist in the free build. The Pro-only rows
 * inside them gate themselves at the row level, as they always did.
 *
 * @package PaintClarity
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
function paintops_render_settings_page() : void {
    if ( !current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to manage PaintClarity settings.', 'paintops' ) );
    }
    if ( isset( $_POST['paintops_recreate_page'] ) && check_admin_referer( 'paintops_recreate_page_action' ) ) {
        delete_option( 'paintops_app_page_id' );
        $page_id = paintops_get_app_page_id();
        echo '<div class="notice notice-success"><p>PaintClarity app page checked. Page ID: ' . esc_html( (string) $page_id ) . '</p></div>';
    }
    if ( function_exists( 'paintops_handle_privacy_settings_save' ) ) {
        paintops_handle_privacy_settings_save();
    }
    if ( isset( $_POST['paintops_save_maps_key'] ) && check_admin_referer( 'paintops_save_maps_key_action' ) ) {
        update_option( 'paintops_maps_api_key', sanitize_text_field( wp_unslash( $_POST['paintops_maps_api_key'] ?? '' ) ) );
        echo '<div class="notice notice-success"><p>Maps API key saved.</p></div>';
    }
    if ( isset( $_POST['paintops_regen_token'] ) && check_admin_referer( 'paintops_regen_token_action' ) ) {
        update_option( 'paintops_notif_token', wp_generate_password( 32, false, false ) );
        echo '<div class="notice notice-success"><p>Notification trigger token regenerated. Update any external cron/uptime pinger with the new URL below.</p></div>';
    }
    if ( isset( $_POST['paintops_save_notifications_enabled'] ) && check_admin_referer( 'paintops_save_notifications_enabled_action' ) ) {
        update_option( 'paintops_notifications_enabled', ( !empty( $_POST['notifications_enabled'] ) ? '1' : '0' ) );
        echo '<div class="notice notice-success"><p>Job Notification setting saved.</p></div>';
    }
    if ( isset( $_POST['paintops_save_auto_updates'] ) && check_admin_referer( 'paintops_save_auto_updates_action' ) ) {
        // Second capability check on top of the page-level manage_options
        // gate: writing core's auto-update list is an update_plugins
        // action, and on multisite that is a super admin only power.
        if ( !current_user_can( 'update_plugins' ) ) {
            echo '<div class="notice notice-error"><p>You do not have permission to change update settings on this site.</p></div>';
        } else {
            $po_auto_on = !empty( $_POST['paintops_auto_updates'] );
            paintops_set_auto_updates( $po_auto_on );
            echo '<div class="notice notice-success"><p>' . (( $po_auto_on ? 'PaintClarity will now install its own updates automatically.' : 'Automatic updates for PaintClarity are off. You will need to update manually.' )) . '</p></div>';
        }
    }
    if ( isset( $_POST['paintops_save_appearance'] ) && check_admin_referer( 'paintops_save_appearance_action' ) ) {
        // One combined handler for the merged Appearance section: theme +
        // navigation + app page display, one form and one Save button
        // (2026-07-19, Mike's request; replaced the three separate
        // paintops_save_app_theme / paintops_save_nav_style /
        // paintops_save_app_chrome handlers). Each group only updates when
        // its field is present in the POST, so a subsection that did not
        // render (function_exists guard) can never reset its options.
        if ( isset( $_POST['paintops_app_theme'] ) ) {
            $theme_input = sanitize_key( wp_unslash( $_POST['paintops_app_theme'] ) );
            if ( !function_exists( 'paintops_app_themes' ) || !isset( paintops_app_themes()[$theme_input] ) ) {
                $theme_input = 'seaside';
            }
            update_option( 'paintops_app_theme', $theme_input );
        }
        if ( isset( $_POST['paintops_nav_fields'] ) ) {
            // The checkboxes are absent from POST when unchecked, so they
            // are keyed off this hidden marker field (always posted when
            // the Navigation subsection rendered). The old menu-style
            // radios are gone (Pills/Tabs retired 2026-07-19, unified app
            // bar).
            update_option( 'paintops_nav_sticky', ( !empty( $_POST['paintops_nav_sticky'] ) ? '1' : '0' ) );
            update_option( 'paintops_hide_admin_bar', ( !empty( $_POST['paintops_hide_admin_bar'] ) ? '1' : '0' ) );
            update_option( 'paintops_app_shell', ( !empty( $_POST['paintops_app_shell'] ) ? '1' : '0' ) );
            update_option( 'paintops_app_isolation', ( !empty( $_POST['paintops_app_isolation'] ) ? '1' : '0' ) );
            if ( isset( $_POST['paintops_app_isolation_allow'] ) ) {
                $allow_raw = sanitize_textarea_field( wp_unslash( $_POST['paintops_app_isolation_allow'] ) );
                $allow_list = ( function_exists( 'paintops_app_isolation_parse_allow' ) ? paintops_app_isolation_parse_allow( $allow_raw ) : array() );
                update_option( 'paintops_app_isolation_allow', implode( "\n", $allow_list ) );
            }
        }
        if ( isset( $_POST['paintops_app_chrome_mode'] ) ) {
            // Two values since 2026-07-19 ('all' retired): show on mobile
            // ('off') or hide on mobile ('mobile'). Desktop always shows
            // the theme chrome.
            $chrome_in = sanitize_key( wp_unslash( $_POST['paintops_app_chrome_mode'] ) );
            if ( !in_array( $chrome_in, ['off', 'mobile'], true ) ) {
                $chrome_in = 'off';
            }
            update_option( 'paintops_app_chrome_mode', $chrome_in );
        }
        if ( isset( $_POST['paintops_app_chrome_desktop'] ) ) {
            $chrome_desk_in = sanitize_key( wp_unslash( $_POST['paintops_app_chrome_desktop'] ) );
            if ( !in_array( $chrome_desk_in, ['show', 'hide'], true ) ) {
                $chrome_desk_in = 'show';
            }
            update_option( 'paintops_app_chrome_desktop', $chrome_desk_in );
        }
        echo '<div class="notice notice-success"><p>Appearance settings saved.</p></div>';
    }
    if ( isset( $_POST['paintops_holiday_action'] ) && check_admin_referer( 'paintops_save_holidays_action' ) ) {
        // Start from the current effective list (this seeds the defaults into
        // the option the first time the admin adds/removes anything).
        $holidays = ( function_exists( 'paintops_calendar_holidays' ) ? paintops_calendar_holidays() : [] );
        $action = sanitize_key( (string) ($_POST['paintops_holiday_action'] ?? '') );
        if ( $action === 'add' ) {
            $label = sanitize_text_field( wp_unslash( (string) ($_POST['holiday_label'] ?? '') ) );
            $type = ( sanitize_key( (string) ($_POST['holiday_type'] ?? 'fixed') ) === 'float' ? 'float' : 'fixed' );
            if ( $label === '' ) {
                echo '<div class="notice notice-error"><p>Enter a label for the holiday.</p></div>';
            } elseif ( $type === 'float' ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
                $m = (int) ($_POST['holiday_fmonth'] ?? 0);
                $week = sanitize_key( (string) ($_POST['holiday_week'] ?? '') );
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- accepted only if in_array() matches a fixed weekday name below
                $weekday = (string) ($_POST['holiday_weekday'] ?? '');
                if ( $m >= 1 && $m <= 12 && in_array( $week, paintops_holiday_week_ordinals(), true ) && in_array( $weekday, paintops_holiday_weekday_names(), true ) ) {
                    $holidays[] = [
                        'type'    => 'float',
                        'month'   => $m,
                        'week'    => $week,
                        'weekday' => $weekday,
                        'label'   => $label,
                    ];
                    update_option( 'paintops_calendar_holidays', array_values( $holidays ) );
                    echo '<div class="notice notice-success"><p>Holiday added.</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>Pick a week, weekday, and month for the repeating rule.</p></div>';
                }
            } else {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
                $m = (int) ($_POST['holiday_month'] ?? 0);
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
                $d = (int) ($_POST['holiday_day'] ?? 0);
                if ( $m >= 1 && $m <= 12 && $d >= 1 ) {
                    // Clamp the day to the chosen month's length (2024 is a leap
                    // year so February allows 29), so e.g. "Feb 31" can't be saved.
                    $maxDay = (int) date( 't', mktime(
                        0,
                        0,
                        0,
                        $m,
                        1,
                        2024
                    ) );
                    if ( $d > $maxDay ) {
                        $d = $maxDay;
                    }
                    $holidays[] = [
                        'type'  => 'fixed',
                        'month' => $m,
                        'day'   => $d,
                        'label' => $label,
                    ];
                    update_option( 'paintops_calendar_holidays', array_values( $holidays ) );
                    echo '<div class="notice notice-success"><p>Holiday added.</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>Pick a month and day.</p></div>';
                }
            }
        } elseif ( $action === 'preset' ) {
            $key = sanitize_key( (string) ($_POST['holiday_preset'] ?? '') );
            $presets = paintops_us_holiday_presets();
            if ( isset( $presets[$key] ) ) {
                $new = $presets[$key];
                // Skip if a holiday with the same label is already present, so
                // clicking a preset twice doesn't duplicate it.
                $exists = false;
                foreach ( $holidays as $h ) {
                    if ( strcasecmp( (string) $h['label'], (string) $new['label'] ) === 0 ) {
                        $exists = true;
                        break;
                    }
                }
                if ( $exists ) {
                    echo '<div class="notice notice-info"><p>' . esc_html( $new['label'] ) . ' is already in the list.</p></div>';
                } else {
                    $holidays[] = $new;
                    update_option( 'paintops_calendar_holidays', array_values( $holidays ) );
                    echo '<div class="notice notice-success"><p>Added ' . esc_html( $new['label'] ) . '.</p></div>';
                }
            }
        } elseif ( $action === 'remove' ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
            $idx = (int) ($_POST['holiday_index'] ?? -1);
            if ( isset( $holidays[$idx] ) ) {
                array_splice( $holidays, $idx, 1 );
                update_option( 'paintops_calendar_holidays', array_values( $holidays ) );
                echo '<div class="notice notice-success"><p>Holiday removed.</p></div>';
            }
        }
    }
    $test_email_result = null;
    if ( isset( $_POST['paintops_send_test_email'] ) && check_admin_referer( 'paintops_send_test_email_action' ) ) {
        $test_email_result = paintops_send_test_email();
    }
    // Stripe and OpenAI key saves, premium build only.
    if ( function_exists( 'paintops_handle_pro_settings_saves' ) ) {
        paintops_handle_pro_settings_saves();
    }
    $page_id = paintops_get_app_page_id();
    $app_url = esc_url( paintops_app_url() );
    $last_error = get_option( 'paintops_app_page_last_error', '' );
    echo '<div class="wrap paintops-admin-wrap">';
    echo '<h1>PaintClarity Settings</h1>';
    echo '<p class="description">Click a section below to open it.</p>';
    paintops_echo_settings_accordion_styles();
    // Setup Health: one consolidated, status-driven board at the very top,
    // folding in what used to be the separate App Page, Date & Time,
    // Security (HTTPS), Offline, Google Maps, Job Notification, and Email
    // Deliverability sections. Same POST fields + nonces, so the save
    // handlers above are unchanged. (Stripe and AI keep their own sections.)
    paintops_render_setup_health_section(
        (int) $page_id,
        $app_url,
        (string) $last_error,
        $test_email_result
    );
    // Appearance: the app theme library (see includes/app-themes.php) PLUS
    // the Navigation style and App Page Display choices, folded into this
    // one section with a single Save button (2026-07-19, Mike's request;
    // they are all "how the app looks" settings). Any nav style works with
    // any theme. See paintops_render_app_nav() (manage-jobs.php) and
    // paintops_app_chrome_mode()/paintops_render_app_canvas_if_hidden().
    // Theme picker stays radio cards with color swatches rather than a bare
    // dropdown, so an admin can see roughly what they're picking.
    $app_themes = ( function_exists( 'paintops_app_themes' ) ? paintops_app_themes() : [] );
    $active_theme = ( function_exists( 'paintops_app_theme' ) ? paintops_app_theme() : 'classic' );
    $nav_sticky = ( function_exists( 'paintops_nav_sticky' ) ? paintops_nav_sticky() : false );
    $chrome_mode = paintops_app_chrome_mode();
    $appearance_meta = [];
    if ( $app_themes ) {
        $appearance_meta[] = $app_themes[$active_theme]['label'] ?? ucfirst( $active_theme );
    }
    // The EFFECTIVE layout (2026-10-01, Codex: the line read "App bar
    // (sticky), full screen on mobile" while the sidebar layout was on,
    // which replaces the app bar and takes over App Page Display on every
    // device). When the sidebar is on, the line says so and names what it
    // overrides; the body marks those controls the same way.
    $po_shell_on = function_exists( 'paintops_app_shell_enabled' ) && paintops_app_shell_enabled();
    if ( $po_shell_on ) {
        $appearance_meta[] = 'Sidebar layout, full screen on every device (overrides App bar and App Page Display)';
    } else {
        $appearance_meta[] = 'App bar' . (( $nav_sticky ? ' (sticky)' : '' ));
        $appearance_meta[] = ( $chrome_mode === 'mobile' ? 'full screen on mobile' : 'header shown' );
    }
    echo wp_kses( '<details class="paintops-settings-section"><summary>Appearance' . paintops_settings_summary_right( esc_html( implode( ', ', $appearance_meta ) ) ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">How the app looks for everyone on the team: color theme, menu style, and whether your site\'s header and footer wrap the app page. Customer-facing quote pages keep their own clean look and are not affected.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_appearance_action' );
    if ( $app_themes ) {
        echo '<h3 style="margin:18px 0 4px;">Theme</h3>';
        echo '<p class="description">The app\'s color scheme and styling, applies to the whole PaintClarity app (nav, cards, forms, Job Board).</p>';
        echo '<div style="display:flex;flex-wrap:wrap;gap:12px;margin:12px 0;">';
        foreach ( $app_themes as $theme_key => $theme_def ) {
            $vars = (array) ($theme_def['vars'] ?? []);
            // Swatch strip: nav bar, accent, card surface, page/tile
            // surface, enough to convey the personality at a glance.
            // Classic's accent var references --nv-primary-accent, which
            // has no value in wp-admin, so show its fallback color.
            $swatches = [
                $vars['--po-nav-bg'] ?? '#4682B4',
                $vars['--po-accent'] ?? '#4682B4',
                $vars['--po-card-bg'] ?? '#fff',
                $vars['--po-tile-bg'] ?? '#fafbfc'
            ];
            foreach ( $swatches as $i => $sw ) {
                if ( strpos( $sw, 'var(' ) === 0 ) {
                    $swatches[$i] = '#4682B4';
                }
            }
            $checked = ( $theme_key === $active_theme ? ' checked' : '' );
            $border = ( $theme_key === $active_theme ? '2px solid #4682B4' : '1px solid #ccd0d4' );
            echo wp_kses( '<label style="border:' . esc_attr( $border ) . ';border-radius:8px;padding:12px 14px;cursor:pointer;min-width:220px;max-width:280px;background:#fff;color:#3c434a;">', paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( '<input type="radio" name="paintops_app_theme" value="' . esc_attr( $theme_key ) . '"' . $checked . ' style="margin-right:6px;">', paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo '<strong>' . esc_html( $theme_def['label'] ?? ucfirst( $theme_key ) ) . '</strong>';
            echo '<span style="display:flex;gap:4px;margin:8px 0 6px;">';
            foreach ( $swatches as $sw ) {
                echo '<span style="display:inline-block;width:34px;height:18px;border-radius:3px;border:1px solid rgba(0,0,0,.15);background:' . esc_attr( $sw ) . ';"></span>';
            }
            echo '</span>';
            echo '<span class="description" style="display:block;font-size:12px;">' . esc_html( $theme_def['description'] ?? '' ) . '</span>';
            echo '</label>';
        }
        echo '</div>';
    }
    // Navigation subsection (same form). The Pills/Tabs menu-style radios
    // are gone (retired 2026-07-19): the app now has ONE navigation, an
    // app-style bar, fixed to the bottom on phones (Jobs, a raised center
    // New Request, and More) and shown as a matching bar at the top on
    // larger screens. Only the sticky preference remains.
    if ( function_exists( 'paintops_nav_sticky' ) ) {
        echo '<h3 style="margin:22px 0 4px;">Navigation</h3>';
        echo '<p class="description">The app uses one unified menu bar: fixed to the bottom on phones (Jobs, + New, and More), and the same style across the top on larger screens.</p>';
        echo '<input type="hidden" name="paintops_nav_fields" value="1">';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row">Sticky</th><td>';
        echo '<p><label><input type="checkbox" name="paintops_nav_sticky" value="1"' . checked( $nav_sticky, true, false ) . '> Keep the bar pinned to the top while scrolling on large screens. (Phones are unaffected, the bottom bar is always in reach.)</label></p>';
        if ( $po_shell_on ) {
            echo '<p class="description" style="color:#8a5a00;"><strong>Not in effect:</strong> the sidebar layout below replaces the app bar. This is kept for when the sidebar is turned off.</p>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row">WordPress admin bar</th><td>';
        echo '<p><label><input type="checkbox" name="paintops_hide_admin_bar" value="1"' . checked( ( function_exists( 'paintops_hide_admin_bar_on_app' ) ? paintops_hide_admin_bar_on_app() : true ), true, false ) . '> Hide the WordPress admin bar on the app page wherever the site header &amp; footer are hidden (see App Page Display below). The rest of your site and wp-admin keep it.</label></p>';
        echo '</td></tr>';
        $iso_on = ( function_exists( 'paintops_app_isolation_enabled' ) ? paintops_app_isolation_enabled() : true );
        $iso_allow = ( function_exists( 'paintops_app_isolation_allow' ) ? implode( "\n", paintops_app_isolation_allow() ) : '' );
        echo '<tr><th scope="row">Other plugins</th><td>';
        echo '<p><label><input type="checkbox" name="paintops_app_isolation" value="1"' . checked( $iso_on, true, false ) . '> Keep other plugins\' scripts and styles off the app page. SEO toolbars, chat widgets, cookie banners and page-builder bundles have no job on the private app screens and can make them jump or slow down. Your theme, WordPress itself and anything loaded from another site (Cloudflare Turnstile, fonts) are not affected, and the rest of your site is untouched.</label></p>';
        echo '<p style="margin-top:6px;"><label for="paintops_app_isolation_allow">Exceptions, one plugin folder per line (the folder name under wp-content/plugins, for example <code>woocommerce</code>):</label><br>';
        echo '<textarea id="paintops_app_isolation_allow" name="paintops_app_isolation_allow" rows="2" cols="40" class="code">' . esc_textarea( $iso_allow ) . '</textarea></p>';
        if ( function_exists( 'paintops_app_isolation_last_line' ) ) {
            echo '<p class="description">' . esc_html( paintops_app_isolation_last_line() ) . '</p>';
        }
        echo '</td></tr>';
        $app_shell_on = ( function_exists( 'paintops_app_shell_enabled' ) ? paintops_app_shell_enabled() : false );
        echo '<tr><th scope="row">Layout</th><td>';
        echo '<p><label><input type="checkbox" name="paintops_app_shell" value="1"' . checked( $app_shell_on, true, false ) . '> <strong>Sidebar layout (full screen).</strong> Show the app with a left sidebar menu and no site header or footer, on every device. This replaces the top menu bar with a sidebar and takes over the App Page Display setting below while it is on.</label></p>';
        echo '<p class="description" style="margin-top:4px;">A cleaner, app-style layout with more room. Your business logo (Company Profile) appears in the sidebar when set. Leave off to keep the classic top-bar layout.</p>';
        echo '</td></tr>';
        echo '</table>';
    }
    // App Page Display subsection (same form). Split per device class
    // (2026-07-22, Mike's request): mobile and desktop each get their own
    // choice; new installs default to hide-on-mobile + show-on-desktop.
    $chrome_desktop = ( function_exists( 'paintops_app_chrome_desktop_mode' ) ? paintops_app_chrome_desktop_mode() : 'show' );
    echo '<h3 style="margin:22px 0 4px;">App Page Display</h3>';
    if ( $po_shell_on ) {
        echo '<p class="description" style="color:#8a5a00;"><strong>Not in effect while the sidebar layout is on:</strong> the sidebar shows the app full screen on every device. These choices apply again when the sidebar is turned off.</p>';
    }
    echo '<p class="description">Your theme\'s header and footer can be hidden on the PaintClarity app page so the app gets the whole screen. Phones and desktops are set separately; this only affects the app page, not the rest of your site.</p>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row">Site header &amp; footer on mobile</th><td>';
    echo '<p><label><input type="radio" name="paintops_app_chrome_mode" value="mobile"' . checked( $chrome_mode, 'mobile', false ) . '> <strong>Hide on mobile</strong> (recommended): phones get the full-screen app.</label></p>';
    echo '<p><label><input type="radio" name="paintops_app_chrome_mode" value="off"' . checked( $chrome_mode, 'off', false ) . '> <strong>Show on mobile</strong>: phones see the theme header and footer.</label></p>';
    echo '</td></tr>';
    echo '<tr><th scope="row">Site header &amp; footer on desktop</th><td>';
    echo '<p><label><input type="radio" name="paintops_app_chrome_desktop" value="show"' . checked( $chrome_desktop, 'show', false ) . '> <strong>Show on desktop</strong> (recommended): the app sits inside your normal site layout.</label></p>';
    echo '<p><label><input type="radio" name="paintops_app_chrome_desktop" value="hide"' . checked( $chrome_desktop, 'hide', false ) . '> <strong>Hide on desktop</strong>: desktops also get the app on the whole screen.</label></p>';
    echo '</td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_appearance" value="1" class="button button-primary">Save Appearance</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Calendar Holidays, display-only labels shown on their date in the
    // Calendar (paintops_calendar_holidays() + includes/calendar.php). Notes
    // only, not time off/scheduling. Each recurs every year; fixed dates or
    // floating "Nth weekday of month" rules (e.g. Thanksgiving).
    if ( function_exists( 'paintops_calendar_holidays' ) ) {
        $holidays = paintops_calendar_holidays();
        $holYear = (int) gmdate( 'Y', current_time( 'timestamp' ) );
        echo wp_kses( '<details class="paintops-settings-section"><summary>Calendar Holidays' . paintops_settings_summary_right( esc_html( (string) count( $holidays ) ) . ' shown' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '<p class="description">Add holiday labels to the Calendar. They repeat each year but do not block work dates or mark anyone off. Choose a fixed date, such as December 25, or a weekday rule, such as the fourth Thursday in November.</p>';
        if ( $holidays ) {
            echo '<table class="form-table" role="presentation"><tbody>';
            foreach ( $holidays as $i => $h ) {
                $when = esc_html( paintops_calendar_holiday_when_label( $h ) );
                $yearNote = '';
                if ( ($h['type'] ?? 'fixed') === 'float' ) {
                    $rd = paintops_calendar_holiday_day( $h, $holYear );
                    if ( $rd !== null ) {
                        $yearNote = ' <span style="color:#787c82;">(' . esc_html( paintops_fmt_date( mktime(
                            0,
                            0,
                            0,
                            (int) $h['month'],
                            $rd,
                            $holYear
                        ) ) ) . ')</span>';
                    }
                }
                echo '<tr><th scope="row" style="font-weight:400;">' . esc_html( $h['label'] ) . '</th><td>';
                echo wp_kses( '<span style="display:inline-block;min-width:190px;color:#50575e;">' . $when . $yearNote . '</span> ', paintops_kses_allowed_html(), paintops_kses_protocols() );
                echo '<form method="post" style="display:inline;">';
                paintops_nonce_field( 'paintops_save_holidays_action' );
                echo '<input type="hidden" name="paintops_holiday_action" value="remove">';
                echo '<input type="hidden" name="holiday_index" value="' . esc_attr( (string) $i ) . '">';
                echo '<button type="submit" class="button-link" style="color:#b32d2e;">Remove</button>';
                echo '</form></td></tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p><em>No holidays yet. Add one below.</em></p>';
        }
        // One-click US presets (Thanksgiving, Memorial Day, etc.).
        echo '<h4 style="margin:16px 0 6px;">Quick add (US holidays)</h4>';
        echo '<form method="post" style="margin-bottom:6px;">';
        paintops_nonce_field( 'paintops_save_holidays_action' );
        echo '<input type="hidden" name="paintops_holiday_action" value="preset">';
        echo '<div style="display:flex;flex-wrap:wrap;gap:6px;">';
        foreach ( paintops_us_holiday_presets() as $pkey => $pdef ) {
            echo '<button type="submit" name="holiday_preset" value="' . esc_attr( $pkey ) . '" class="button">' . esc_html( $pdef['label'] ) . '</button>';
        }
        echo '</div>';
        echo '</form>';
        // Add your own, fixed date OR a floating "Nth weekday of month" rule.
        echo '<h4 style="margin:16px 0 6px;">Add your own</h4>';
        echo '<form method="post" id="paintops-add-holiday">';
        paintops_nonce_field( 'paintops_save_holidays_action' );
        echo '<input type="hidden" name="paintops_holiday_action" value="add">';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row"><label for="holiday_label">Label</label></th><td><input type="text" id="holiday_label" name="holiday_label" class="regular-text" placeholder="e.g. Independence Day" required></td></tr>';
        echo '<tr><th scope="row">When</th><td>';
        echo '<p style="margin-top:0;"><label><input type="radio" name="holiday_type" value="fixed" checked> Fixed date (same day every year)</label> &nbsp; ';
        echo '<label><input type="radio" name="holiday_type" value="float"> Repeating weekday (moves each year)</label></p>';
        echo '</td></tr>';
        echo '<tr class="paintops-hol-fixed"><th scope="row">Date</th><td>';
        echo '<select name="holiday_month" aria-label="Month">';
        for ($mm = 1; $mm <= 12; $mm++) {
            echo wp_kses( '<option value="' . (int) $mm . '">' . esc_html( date( 'F', mktime(
                0,
                0,
                0,
                $mm,
                1,
                2024
            ) ) ) . '</option>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '</select> ';
        echo '<input type="number" name="holiday_day" min="1" max="31" step="1" placeholder="Day" style="width:80px;" aria-label="Day of month">';
        echo '</td></tr>';
        echo '<tr class="paintops-hol-float" style="display:none;"><th scope="row">Rule</th><td>';
        echo '<select name="holiday_week" aria-label="Week">';
        foreach ( paintops_holiday_week_ordinals() as $ord ) {
            echo '<option value="' . esc_attr( $ord ) . '">' . esc_html( ucfirst( $ord ) ) . '</option>';
        }
        echo '</select> ';
        echo '<select name="holiday_weekday" aria-label="Weekday">';
        foreach ( paintops_holiday_weekday_names() as $wd ) {
            echo '<option value="' . esc_attr( $wd ) . '">' . esc_html( $wd ) . '</option>';
        }
        echo '</select> of ';
        echo '<select name="holiday_fmonth" aria-label="Month">';
        for ($mm = 1; $mm <= 12; $mm++) {
            echo wp_kses( '<option value="' . (int) $mm . '"' . (( $mm === 11 ? ' selected' : '' )) . '>' . esc_html( date( 'F', mktime(
                0,
                0,
                0,
                $mm,
                1,
                2024
            ) ) ) . '</option>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '</select> <span class="description">e.g. Fourth Thursday of November</span>';
        echo '</td></tr>';
        echo '</table>';
        echo '<p><button type="submit" class="button button-primary">Add Holiday</button></p>';
        echo '</form>';
        // Progressive enhancement: show only the field row matching the chosen
        // type. Both rows work without JS (the handler reads holiday_type).
        paintops_enqueue_script( 'settings-holiday-form' );
        echo '</div></details>';
    }
    // Email Deliverability now lives in the Setup Health board at the top of
    // this page (folded in with its Send Test Email control; the test result
    // is passed to the board via $test_email_result).
    // Privacy & Customer Data (FREE, 1.2.052). Lives in includes/privacy.php
    // with the exporter, eraser and no-index helpers it belongs with,
    // rendered here the same way the premium sections below are.
    if ( function_exists( 'paintops_render_privacy_settings_section' ) ) {
        paintops_render_privacy_settings_section();
    }
    // Import Customers (FREE). Lives in includes/import-screen.php. Under
    // Settings rather than under Business because business.php is wholly
    // premium-only: Freemius strips that page from the free build, and a
    // free feature behind a Pro page is a feature nobody it was built for
    // can reach.
    if ( function_exists( 'paintops_render_import_settings_section' ) ) {
        paintops_render_import_settings_section();
    }
    // Import Jobs and Quotes (FREE). Lives in
    // includes/import-requests-screen.php. Directly after the customer
    // importer, because the order on the page is the order the painter should
    // do them in: customers first, then the jobs that attach to them.
    if ( function_exists( 'paintops_render_import_requests_section' ) ) {
        paintops_render_import_requests_section();
    }
    // Old records saved as Quote (FREE). Lives in includes/old-doc-types.php.
    if ( function_exists( 'paintops_render_old_doc_types_settings_section' ) ) {
        paintops_render_old_doc_types_settings_section();
    }
    // Quote Request Form and Leads (Pro, 1.2.059). Lives in
    // includes/lead-capture.php. The function exists in both builds and
    // returns without drawing anything when the site is not Pro, so the
    // free settings page is unchanged.
    if ( function_exists( 'paintops_render_lead_settings_section' ) ) {
        paintops_render_lead_settings_section();
    }
    // Stripe settings section, premium build only.
    if ( function_exists( 'paintops_render_stripe_settings_section' ) ) {
        paintops_render_stripe_settings_section();
    }
    // AI settings section, premium build only.
    if ( function_exists( 'paintops_render_ai_settings_section' ) ) {
        paintops_render_ai_settings_section();
    }
    // Google Reviews settings section, premium build only.
    if ( function_exists( 'paintops_render_review_settings_section' ) ) {
        paintops_render_review_settings_section();
    }
    echo '</div>';
}

/**
 * Render the Business settings page: company profile, job categories,
 * and pricing rules. This is what makes the plugin usable for any
 * painting business rather than one specific company.
 */
function paintops_render_business_settings_page() : void {
    if ( !current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to manage PaintClarity business settings.', 'paintops' ) );
    }
    // --- Save: company profile ---
    if ( isset( $_POST['paintops_save_company_profile'] ) && check_admin_referer( 'paintops_save_company_profile_action' ) ) {
        // Sanitized dropdown reads, validated against the fixed option
        // lists in the profile array below (unknown values fall back).
        $po_country_in = sanitize_text_field( wp_unslash( (string) ($_POST['company_country'] ?? '') ) );
        $po_currency_in = strtoupper( sanitize_text_field( wp_unslash( (string) ($_POST['company_currency'] ?? '') ) ) );
        $po_units_in = sanitize_text_field( wp_unslash( (string) ($_POST['company_units'] ?? '') ) );
        // Normalize a user-typed URL (Mike 2026-09-12): people enter a bare
        // domain like "evergreenhousepainting.co" with no scheme. Prepend
        // https:// so esc_url_raw keeps it (and it works as a real click-through
        // link), rather than silently dropping a schemeless value. The Website
        // and Logo inputs were also relaxed from type=url to type=text so the
        // browser stops rejecting a schemeless domain before the form can save.
        $po_norm_url = static function ( $raw ) : string {
            $u = trim( (string) wp_unslash( $raw ) );
            if ( $u === '' ) {
                return '';
            }
            if ( !preg_match( '#^https?://#i', $u ) ) {
                $u = 'https://' . $u;
            }
            return esc_url_raw( $u );
        };
        $profile = [
            'name'     => sanitize_text_field( wp_unslash( $_POST['company_name'] ?? '' ) ),
            'address1' => sanitize_text_field( wp_unslash( $_POST['company_address1'] ?? '' ) ),
            'address2' => sanitize_text_field( wp_unslash( $_POST['company_address2'] ?? '' ) ),
            'phone'    => sanitize_text_field( wp_unslash( $_POST['company_phone'] ?? '' ) ),
            'email'    => sanitize_email( wp_unslash( $_POST['company_email'] ?? '' ) ),
            'website'  => $po_norm_url( $_POST['company_website'] ?? '' ),
            'logo'     => ( ($po_logo_builtin = ( isset( $_POST['company_logo_builtin'] ) ? sanitize_key( (string) wp_unslash( $_POST['company_logo_builtin'] ) ) : '' )) !== '' && isset( paintops_builtin_logos()[$po_logo_builtin] ) ? 'builtin:' . $po_logo_builtin : $po_norm_url( $_POST['company_logo'] ?? '' ) ),
            'country'  => ( array_key_exists( $po_country_in, paintops_address_format_options() ) ? $po_country_in : 'US' ),
            'currency' => ( array_key_exists( $po_currency_in, paintops_supported_currencies() ) ? $po_currency_in : 'USD' ),
            'units'    => ( array_key_exists( $po_units_in, paintops_measurement_units_options() ) ? $po_units_in : 'imperial' ),
        ];
        update_option( 'paintops_company_profile', $profile );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        update_option( 'paintops_job_photo_limit', max( 1, (int) ($_POST['job_photo_limit'] ?? 15) ) );
        // Quote T&C (v1.0.105): plain text with line breaks, kses'd on
        // save AND on output. Saving an empty box is a deliberate "show
        // no terms" (stores '', distinct from never-saved null).
        //
        // Setup audit 1.2.092, item 7: the starter text is shown in the box
        // until terms are first saved, and the same Save button also saves
        // the name and address. Saving the starter exactly as shipped no
        // longer publishes it. It goes live once the painter edits it, or
        // ticks "Use these terms on my quotes as they are". Sites that have
        // already saved terms (or saved an empty box) work as before.
        $po_terms_in = wp_kses_post( wp_unslash( $_POST['paintops_quote_terms'] ?? '' ) );
        $po_terms_kept_off = get_option( 'paintops_quote_terms', null ) === null && empty( $_POST['paintops_quote_terms_publish'] ) && paintops_quote_terms_is_starter( $po_terms_in );
        if ( !$po_terms_kept_off ) {
            update_option( 'paintops_quote_terms', $po_terms_in );
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        update_option( 'paintops_quote_valid_days', max( 0, (int) ($_POST['paintops_quote_valid_days'] ?? 30) ) );
        echo '<div class="notice notice-success"><p>Company profile saved.' . (( $po_terms_kept_off ? ' Your Quote Terms &amp; Conditions are not on your quotes yet. Fill in the [bracketed] parts and save, or tick <strong>Use these terms on my quotes as they are</strong> and save.' : '' )) . '</p></div>';
    }
    // Vehicle & Mileage save, premium build only.
    if ( function_exists( 'paintops_handle_vehicle_settings_save' ) ) {
        paintops_handle_vehicle_settings_save();
    }
    // --- Save: Quote & Invoice branding credit, opt-in on every tier ---
    if ( isset( $_POST['paintops_save_branding'] ) && check_admin_referer( 'paintops_save_branding_action' ) ) {
        update_option( 'paintops_show_powered_by', ( !empty( $_POST['paintops_show_powered_by'] ) ? '1' : '0' ) );
        echo '<div class="notice notice-success"><p>Quote &amp; invoice branding saved.</p></div>';
    }
    // --- Save: 1099 reporting threshold ---
    // Moved here from the Business page's Vendors & 1099 section (Mike
    // 2026-09-20). It is a setting, not a thing you do while reading a
    // vendor list, and it had been sitting inside that section's Save button
    // making the button look like it only saved the number beside it.
    //
    // An EMPTY box clears the option, which is not the same as zero: cleared
    // means "use the IRS figure for whichever year is on screen", which is
    // the right default now that the statutory number differs by year
    // ($600 through 2025, $2,000 from 2026). Storing the statutory figure
    // would freeze this year's number into every future year.
    if ( isset( $_POST['paintops_save_1099'] ) && check_admin_referer( 'paintops_save_1099_action' ) ) {
        $po_1099_raw = preg_replace( '/[^0-9.]/', '', (string) wp_unslash( (string) ($_POST['paintops_1099_threshold'] ?? '') ) );
        if ( $po_1099_raw === '' || (float) $po_1099_raw <= 0 ) {
            delete_option( 'paintops_1099_threshold_cents' );
            echo '<div class="notice notice-success"><p>1099 threshold cleared. Each year now uses the IRS figure for that year.</p></div>';
        } else {
            update_option( 'paintops_1099_threshold_cents', (int) round( (float) $po_1099_raw * 100 ) );
            echo '<div class="notice notice-success"><p>1099 threshold saved.</p></div>';
        }
    }
    // --- Save: pricing rules ---
    if ( isset( $_POST['paintops_save_pricing'] ) && check_admin_referer( 'paintops_save_pricing_action' ) ) {
        $rules = [
            'labor_rate_per_day'     => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['labor_rate_per_day'] ?? 0) ) ) ),
            'markup_percent'         => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['markup_percent'] ?? 0) ) ) ),
            'deposit_high_threshold' => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['deposit_high_threshold'] ?? 0) ) ) ),
            'deposit_high_percent'   => min( 100, max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['deposit_high_percent'] ?? 0) ) ) ) ),
            'deposit_mid_threshold'  => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['deposit_mid_threshold'] ?? 0) ) ) ),
            'deposit_mid_percent'    => min( 100, max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['deposit_mid_percent'] ?? 0) ) ) ) ),
            'card_fee_percent'       => ( paintops_is_pro() ? max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['card_fee_percent'] ?? 0) ) ) ) : max( 0, (float) (paintops_pricing_rules()['card_fee_percent'] ?? 0) ) ),
            'card_fee_charge'        => ( paintops_is_pro() ? ( !empty( $_POST['card_fee_charge'] ) ? 1 : 0 ) : (( !empty( paintops_pricing_rules()['card_fee_charge'] ) ? 1 : 0 )) ),
            'hourly_earnings_goal'   => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['hourly_earnings_goal'] ?? 0) ) ) ),
            'workday_hours'          => min( 24, max( 1, (float) sanitize_text_field( wp_unslash( (string) ($_POST['workday_hours'] ?? 8) ) ) ) ),
            'production_rate'        => (static function () : float {
                $typed = (float) sanitize_text_field( wp_unslash( (string) ($_POST['production_rate'] ?? 0) ) );
                if ( $typed <= 0 ) {
                    return 300.0;
                }
                // Kept exactly when it prints the same as what is stored
                // (1.2.083): see paintops_rate_typed_to_storage().
                $existing = (float) (( ( get_option( 'paintops_pricing_rules', [] ) ?: [] ) )['production_rate'] ?? 0);
                $stored = ( function_exists( 'paintops_rate_typed_to_storage' ) ? paintops_rate_typed_to_storage( $typed, $existing ) : round( ( function_exists( 'paintops_area_to_storage' ) ? paintops_area_to_storage( $typed ) : $typed ), 2 ) );
                return max( 1.0, $stored );
            })(),
            'tax_label'              => ( sanitize_text_field( wp_unslash( (string) ($_POST['tax_label'] ?? 'Tax') ) ) ?: 'Tax' ),
            'tax_percent'            => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['tax_percent'] ?? 0) ) ) ),
            'tax2_label'             => sanitize_text_field( wp_unslash( (string) ($_POST['tax2_label'] ?? '') ) ),
            'tax2_percent'           => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['tax2_percent'] ?? 0) ) ) ),
            'tax_default_on'         => ( !empty( $_POST['tax_default_on'] ) ? 1 : 0 ),
            'tax_rates'              => (static function () : array {
                $labels = (array) wp_unslash( $_POST['tax_rate_label'] ?? [] );
                $percents = (array) wp_unslash( $_POST['tax_rate_percent'] ?? [] );
                $labels2 = (array) wp_unslash( $_POST['tax_rate_label2'] ?? [] );
                $percents2 = (array) wp_unslash( $_POST['tax_rate_percent2'] ?? [] );
                $out = [];
                foreach ( $percents as $i => $raw ) {
                    $percent = max( 0, (float) sanitize_text_field( (string) $raw ) );
                    $percent2 = max( 0, (float) sanitize_text_field( (string) ($percents2[$i] ?? '') ) );
                    if ( $percent + $percent2 <= 0 ) {
                        continue;
                    }
                    $out[] = [
                        'label'    => sanitize_text_field( (string) ($labels[$i] ?? '') ),
                        'percent'  => $percent,
                        'label2'   => ( $percent2 > 0 ? sanitize_text_field( (string) ($labels2[$i] ?? '') ) : '' ),
                        'percent2' => $percent2,
                    ];
                    if ( count( $out ) >= 20 ) {
                        break;
                    }
                }
                return $out;
            })(),
        ];
        update_option( 'paintops_pricing_rules', $rules );
        echo '<div class="notice notice-success"><p>Pricing rules saved.</p></div>';
    }
    // --- Save: job categories ---
    if ( isset( $_POST['paintops_save_categories'] ) && check_admin_referer( 'paintops_save_categories_action' ) ) {
        $categories = [];
        // What is saved now, for the keys this form has no field for and
        // would otherwise drop on every save (1.2.082): the template a
        // category came from (the card's "Added" state), the email phrase
        // ("painting quote for your home", read by the quote email) and
        // the default quote title (the quote screen's placeholder).
        $po_saved_cats = paintops_job_categories();
        $ids = map_deep( wp_unslash( $_POST['cat_id'] ?? [] ), 'sanitize_textarea_field' );
        $names = map_deep( wp_unslash( $_POST['cat_name'] ?? [] ), 'sanitize_textarea_field' );
        $standards = map_deep( wp_unslash( $_POST['cat_standards'] ?? [] ), 'sanitize_textarea_field' );
        // Calculators is a checkbox list built from
        // paintops_calculator_options() (includes/trade-calculators.php)
        //, a category can have more than one checked at once (e.g. an
        // interior residential category offering Paint, Cabinet & Trim,
        // and Labor Days together). $cat_calculators[$i] arrives as its
        // own array of checked keys (or missing entirely if none are
        // checked), validated against the registry below rather than
        // trusted as free text, same reasoning as any other checkbox/
        // select: nothing stops a crafted POST from sending a key that
        // was never actually in the list.
        $calculatorKeysByRow = map_deep( wp_unslash( $_POST['cat_calculators'] ?? [] ), 'sanitize_textarea_field' );
        $validCalculatorKeys = array_filter( ( function_exists( 'paintops_calculator_options' ) ? array_keys( paintops_calculator_options() ) : [] ), static function ( string $key ) : bool {
            return $key !== '';
            // '' is the "None" placeholder, not a real selectable calculator
        } );
        // Per-category production rate, typed in the site's own unit and
        // stored in sq ft. Blank or 0 means "use the business figure",
        // which is why an empty string cannot be allowed to become 0.0
        // silently: both mean the same thing here, so both save as 0.
        $catProdRates = map_deep( wp_unslash( $_POST['cat_production_rate'] ?? [] ), 'sanitize_textarea_field' );
        $supplyHint1 = map_deep( wp_unslash( $_POST['cat_supply_hint_1'] ?? [] ), 'sanitize_textarea_field' );
        $supplyHint2 = map_deep( wp_unslash( $_POST['cat_supply_hint_2'] ?? [] ), 'sanitize_textarea_field' );
        $supplyHint3 = map_deep( wp_unslash( $_POST['cat_supply_hint_3'] ?? [] ), 'sanitize_textarea_field' );
        $supplyHint4 = map_deep( wp_unslash( $_POST['cat_supply_hint_4'] ?? [] ), 'sanitize_textarea_field' );
        $supplyHint5 = map_deep( wp_unslash( $_POST['cat_supply_hint_5'] ?? [] ), 'sanitize_textarea_field' );
        $deletes = map_deep( wp_unslash( $_POST['cat_delete'] ?? [] ), 'sanitize_textarea_field' );
        // Scope Components: a per-category checklist, so these arrive
        // nested one level deeper than the fields above, keyed first by
        // the category's row index ($i, same as everything else here),
        // then by the component's own stable id (same reasoning as
        // sit_delete[]/term_delete[] elsewhere in this file: a delete
        // checkbox or edit must target the actual row, not whatever
        // position it happens to render in after an earlier row was
        // deleted).
        $compIds = map_deep( wp_unslash( $_POST['cat_comp_id'] ?? [] ), 'sanitize_textarea_field' );
        $compLabels = map_deep( wp_unslash( $_POST['cat_comp_label'] ?? [] ), 'sanitize_textarea_field' );
        $compTexts = map_deep( wp_unslash( $_POST['cat_comp_text'] ?? [] ), 'sanitize_textarea_field' );
        $compAppliesTo = map_deep( wp_unslash( $_POST['cat_comp_applies_to'] ?? [] ), 'sanitize_textarea_field' );
        $compDeletes = map_deep( wp_unslash( $_POST['cat_comp_delete'] ?? [] ), 'sanitize_textarea_field' );
        $newCompLabels = map_deep( wp_unslash( $_POST['new_cat_comp_label'] ?? [] ), 'sanitize_textarea_field' );
        $newCompTexts = map_deep( wp_unslash( $_POST['new_cat_comp_text'] ?? [] ), 'sanitize_textarea_field' );
        $newCompAppliesTo = map_deep( wp_unslash( $_POST['new_cat_comp_applies_to'] ?? [] ), 'sanitize_textarea_field' );
        $valid_applies_to = ['interior', 'exterior', 'both'];
        foreach ( $ids as $i => $id ) {
            $id = (int) $id;
            if ( $id <= 0 || !empty( $deletes[$i] ) ) {
                continue;
                // skip deleted rows
            }
            $name = sanitize_text_field( $names[$i] ?? '' );
            if ( $name === '' ) {
                continue;
                // skip rows with no name
            }
            $components = [];
            $rowCompIds = (array) ($compIds[$i] ?? []);
            $rowCompLabels = (array) ($compLabels[$i] ?? []);
            $rowCompTexts = (array) ($compTexts[$i] ?? []);
            $rowCompAppliesTo = (array) ($compAppliesTo[$i] ?? []);
            $rowCompDeletes = (array) ($compDeletes[$i] ?? []);
            foreach ( $rowCompIds as $ci => $comp_id ) {
                $comp_id = (int) $comp_id;
                if ( $comp_id <= 0 || !empty( $rowCompDeletes[$comp_id] ) ) {
                    continue;
                }
                $comp_label = sanitize_text_field( wp_unslash( $rowCompLabels[$ci] ?? '' ) );
                if ( $comp_label === '' ) {
                    continue;
                }
                $comp_applies_to = sanitize_key( wp_unslash( $rowCompAppliesTo[$ci] ?? 'both' ) );
                if ( !in_array( $comp_applies_to, $valid_applies_to, true ) ) {
                    $comp_applies_to = 'both';
                }
                $components[$comp_id] = [
                    'label'      => $comp_label,
                    'text'       => sanitize_textarea_field( wp_unslash( $rowCompTexts[$ci] ?? '' ) ),
                    'applies_to' => $comp_applies_to,
                ];
            }
            $new_comp_label = sanitize_text_field( $newCompLabels[$i] ?? '' );
            if ( $new_comp_label !== '' ) {
                $next_comp_id = ( empty( $components ) ? 1 : max( array_keys( $components ) ) + 1 );
                $new_comp_applies_to = sanitize_key( $newCompAppliesTo[$i] ?? 'both' );
                if ( !in_array( $new_comp_applies_to, $valid_applies_to, true ) ) {
                    $new_comp_applies_to = 'both';
                }
                $components[$next_comp_id] = [
                    'label'      => $new_comp_label,
                    'text'       => sanitize_textarea_field( $newCompTexts[$i] ?? '' ),
                    'applies_to' => $new_comp_applies_to,
                ];
            }
            $row_calculators = array_map( static function ( $key ) : string {
                return sanitize_key( wp_unslash( (string) $key ) );
            }, (array) ($calculatorKeysByRow[$i] ?? []) );
            $row_calculators = array_values( array_intersect( $row_calculators, $validCalculatorKeys ) );
            $row_prod_rate = (float) ($catProdRates[$i] ?? 0);
            if ( $row_prod_rate > 0 ) {
                // Kept exactly when it prints the same as what is stored
                // (1.2.083): see paintops_rate_typed_to_storage().
                $row_prod_rate = ( function_exists( 'paintops_rate_typed_to_storage' ) ? paintops_rate_typed_to_storage( $row_prod_rate, (float) ($po_saved_cats[$id]['production_rate'] ?? 0) ) : round( ( function_exists( 'paintops_area_to_storage' ) ? paintops_area_to_storage( $row_prod_rate ) : $row_prod_rate ), 2 ) );
            }
            $row_prod_rate = ( $row_prod_rate > 0 ? $row_prod_rate : 0 );
            $categories[$id] = [
                'name'             => $name,
                'standards'        => sanitize_textarea_field( $standards[$i] ?? '' ),
                'calculators'      => $row_calculators,
                'production_rate'  => $row_prod_rate,
                'resource_title'   => '',
                'resource_links'   => '',
                'supply_hints'     => [
                    sanitize_text_field( $supplyHint1[$i] ?? '' ),
                    sanitize_text_field( $supplyHint2[$i] ?? '' ),
                    sanitize_text_field( $supplyHint3[$i] ?? '' ),
                    sanitize_text_field( $supplyHint4[$i] ?? '' ),
                    sanitize_text_field( $supplyHint5[$i] ?? '' )
                ],
                'scope_components' => $components,
            ];
            if ( isset( $po_saved_cats[$id] ) ) {
                foreach ( ['template', 'email_phrase', 'default_quote_title'] as $po_keep ) {
                    if ( !empty( $po_saved_cats[$id][$po_keep] ) ) {
                        $categories[$id][$po_keep] = ( $po_keep === 'template' ? sanitize_key( (string) $po_saved_cats[$id][$po_keep] ) : sanitize_text_field( (string) $po_saved_cats[$id][$po_keep] ) );
                    }
                }
            }
        }
        // Handle a new category, if one was filled in.
        $new_name = sanitize_text_field( wp_unslash( $_POST['new_cat_name'] ?? '' ) );
        if ( $new_name !== '' ) {
            // Beyond every id on the form, deleted rows included (1.2.083):
            // a deleted highest id used to be handed to the new category in
            // the same save, so its jobs and its figures changed hands.
            $po_all_ids = array_merge( array_keys( $categories ), array_map( 'intval', (array) $ids ) );
            $next_id = ( empty( $po_all_ids ) ? 1 : max( $po_all_ids ) + 1 );
            $categories[$next_id] = paintops_normalize_job_category( [
                'name'      => $new_name,
                'standards' => sanitize_textarea_field( wp_unslash( $_POST['new_cat_standards'] ?? '' ) ),
            ] );
        }
        if ( !empty( $categories ) ) {
            update_option( 'paintops_job_categories', $categories );
            // The pair rates (1.2.083), typed in the site's own unit and
            // stored in sq ft under paintops_production_rates['cat_class'];
            // blank or 0 removes the key, and a deleted category takes its
            // pairs with it.
            $po_cc_posted = map_deep( wp_unslash( $_POST['cat_class_rate'] ?? [] ), 'sanitize_text_field' );
            $po_rates_opt = get_option( 'paintops_production_rates', [] );
            if ( !is_array( $po_rates_opt ) ) {
                $po_rates_opt = [];
            }
            $po_cc_new = [];
            $po_cc_old = ( is_array( $po_rates_opt['cat_class'] ?? null ) ? $po_rates_opt['cat_class'] : [] );
            $po_class_ids = array_map( 'intval', array_keys( paintops_job_classifications() ) );
            foreach ( $ids as $i => $id ) {
                $id = (int) $id;
                if ( !isset( $categories[$id] ) || !empty( $deletes[$i] ) ) {
                    continue;
                    // a deleted row's figures go with it
                }
                foreach ( (array) ($po_cc_posted[$i] ?? []) as $po_class_id => $po_typed ) {
                    $po_class_id = (int) $po_class_id;
                    $po_typed = ( is_scalar( $po_typed ) && is_numeric( $po_typed ) ? (float) $po_typed : 0.0 );
                    if ( $po_class_id <= 0 || !in_array( $po_class_id, $po_class_ids, true ) || $po_typed <= 0 ) {
                        continue;
                    }
                    $po_existing = ( is_array( $po_cc_old[$id] ?? null ) ? (float) ($po_cc_old[$id][$po_class_id] ?? 0) : 0.0 );
                    $po_cc_new[$id][$po_class_id] = ( function_exists( 'paintops_rate_typed_to_storage' ) ? paintops_rate_typed_to_storage( $po_typed, $po_existing ) : round( ( function_exists( 'paintops_area_to_storage' ) ? paintops_area_to_storage( $po_typed ) : $po_typed ), 2 ) );
                }
            }
            $po_rates_opt['cat_class'] = $po_cc_new;
            update_option( 'paintops_production_rates', $po_rates_opt );
            echo '<div class="notice notice-success"><p>Job categories saved.</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>You need at least one job category. Nothing was saved.</p></div>';
        }
    }
    // --- Save: job classifications ---
    if ( isset( $_POST['paintops_save_job_classifications'] ) && check_admin_referer( 'paintops_save_job_classifications_action' ) ) {
        $classifications = [];
        $classIds = map_deep( wp_unslash( $_POST['class_id'] ?? [] ), 'sanitize_textarea_field' );
        $classLabels = map_deep( wp_unslash( $_POST['class_label'] ?? [] ), 'sanitize_textarea_field' );
        $classDeletes = map_deep( wp_unslash( $_POST['class_delete'] ?? [] ), 'sanitize_textarea_field' );
        foreach ( $classIds as $i => $id ) {
            $id = (int) $id;
            // class_delete[] is keyed by the classification's actual id,
            // not loop position, same reasoning as term_delete[] etc.
            if ( $id <= 0 || !empty( $classDeletes[$id] ) ) {
                continue;
            }
            $label = sanitize_text_field( $classLabels[$i] ?? '' );
            if ( $label === '' ) {
                continue;
            }
            $classifications[$id] = $label;
        }
        $new_label = sanitize_text_field( wp_unslash( $_POST['new_class_label'] ?? '' ) );
        if ( $new_label !== '' ) {
            // Beyond every id on the form, deleted rows included (1.2.083),
            // so a deleted id is never handed to the new classification.
            $po_all_class_ids = array_merge( array_keys( $classifications ), array_map( 'intval', (array) $classIds ) );
            $next_id = ( empty( $po_all_class_ids ) ? 1 : max( $po_all_class_ids ) + 1 );
            $classifications[$next_id] = $new_label;
        }
        if ( !empty( $classifications ) ) {
            update_option( 'paintops_job_classifications', $classifications );
            // The classification rates (1.2.083), typed in the site's own
            // unit and stored in sq ft under paintops_production_rates['class'];
            // blank or 0 removes the key, and a deleted classification
            // takes its figure and its category pairs with it.
            $po_class_posted = map_deep( wp_unslash( $_POST['class_production_rate'] ?? [] ), 'sanitize_text_field' );
            $po_rates_opt = get_option( 'paintops_production_rates', [] );
            if ( !is_array( $po_rates_opt ) ) {
                $po_rates_opt = [];
            }
            $po_class_new = [];
            $po_class_old = ( is_array( $po_rates_opt['class'] ?? null ) ? $po_rates_opt['class'] : [] );
            foreach ( $classifications as $po_class_id => $po_label ) {
                if ( !empty( $classDeletes[$po_class_id] ) ) {
                    continue;
                    // never reached (deleted rows are not in the list), kept as a guard
                }
                $po_typed = $po_class_posted[$po_class_id] ?? '';
                $po_typed = ( is_scalar( $po_typed ) && is_numeric( $po_typed ) ? (float) $po_typed : 0.0 );
                if ( $po_typed > 0 ) {
                    $po_class_new[(int) $po_class_id] = ( function_exists( 'paintops_rate_typed_to_storage' ) ? paintops_rate_typed_to_storage( $po_typed, (float) ($po_class_old[(int) $po_class_id] ?? 0) ) : round( ( function_exists( 'paintops_area_to_storage' ) ? paintops_area_to_storage( $po_typed ) : $po_typed ), 2 ) );
                }
            }
            $po_rates_opt['class'] = $po_class_new;
            // A deleted classification takes its pairs with it. The stored
            // shape is checked rather than cast: a corrupt value here must
            // not take the save down with it.
            if ( !is_array( $po_rates_opt['cat_class'] ?? null ) ) {
                $po_rates_opt['cat_class'] = [];
            }
            foreach ( $po_rates_opt['cat_class'] as $po_cat => $po_per ) {
                if ( !is_array( $po_per ) ) {
                    unset($po_rates_opt['cat_class'][$po_cat]);
                    continue;
                }
                foreach ( array_keys( $po_per ) as $po_class_id ) {
                    if ( !isset( $classifications[(int) $po_class_id] ) ) {
                        unset($po_rates_opt['cat_class'][$po_cat][$po_class_id]);
                    }
                }
                if ( empty( $po_rates_opt['cat_class'][$po_cat] ) ) {
                    unset($po_rates_opt['cat_class'][$po_cat]);
                }
            }
            update_option( 'paintops_production_rates', $po_rates_opt );
            echo '<div class="notice notice-success"><p>Job classifications saved.</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>You need at least one job classification. Nothing was saved.</p></div>';
        }
    }
    // --- Save: scope terms (scanned-word library) ---
    if ( isset( $_POST['paintops_save_scope_terms'] ) && check_admin_referer( 'paintops_save_scope_terms_action' ) ) {
        $terms = [];
        $termIds = map_deep( wp_unslash( $_POST['term_id'] ?? [] ), 'sanitize_textarea_field' );
        $termWords = map_deep( wp_unslash( $_POST['term_word'] ?? [] ), 'sanitize_textarea_field' );
        $termDisclaimers = map_deep( wp_unslash( $_POST['term_disclaimer'] ?? [] ), 'sanitize_textarea_field' );
        $termDeletes = map_deep( wp_unslash( $_POST['term_delete'] ?? [] ), 'sanitize_textarea_field' );
        foreach ( $termIds as $i => $id ) {
            $id = (int) $id;
            // term_delete[]/term_disclaimer[] checkboxes are rendered
            // keyed by the term's actual id (see the admin UI below),
            // not by loop position, so this must look them up by $id,
            // not $i, or deletes/edits silently apply to the wrong row
            // whenever term ids aren't a plain 0,1,2... sequence.
            if ( $id <= 0 || !empty( $termDeletes[$id] ) ) {
                continue;
            }
            $word = sanitize_text_field( $termWords[$i] ?? '' );
            if ( $word === '' ) {
                continue;
            }
            $terms[$id] = [
                'term'       => $word,
                'disclaimer' => sanitize_textarea_field( $termDisclaimers[$i] ?? '' ),
            ];
        }
        $new_term = sanitize_text_field( wp_unslash( $_POST['new_term_word'] ?? '' ) );
        if ( $new_term !== '' ) {
            $next_id = ( empty( $terms ) ? 1 : max( array_keys( $terms ) ) + 1 );
            $terms[$next_id] = [
                'term'       => $new_term,
                'disclaimer' => sanitize_textarea_field( wp_unslash( $_POST['new_term_disclaimer'] ?? '' ) ),
            ];
        }
        update_option( 'paintops_scope_terms', $terms );
        echo '<div class="notice notice-success"><p>Scope terms saved.</p></div>';
    }
    // --- Save: situational clauses (always-available checklist) ---
    if ( isset( $_POST['paintops_save_scope_situational'] ) && check_admin_referer( 'paintops_save_scope_situational_action' ) ) {
        $clauses = [];
        $clauseIds = map_deep( wp_unslash( $_POST['sit_id'] ?? [] ), 'sanitize_textarea_field' );
        $clauseLabels = map_deep( wp_unslash( $_POST['sit_label'] ?? [] ), 'sanitize_textarea_field' );
        $clauseDisclaimers = map_deep( wp_unslash( $_POST['sit_disclaimer'] ?? [] ), 'sanitize_textarea_field' );
        $clauseDefaults = map_deep( wp_unslash( $_POST['sit_default'] ?? [] ), 'sanitize_textarea_field' );
        $clauseDeletes = map_deep( wp_unslash( $_POST['sit_delete'] ?? [] ), 'sanitize_textarea_field' );
        foreach ( $clauseIds as $i => $id ) {
            $id = (int) $id;
            // sit_delete[]/sit_default[] checkboxes are keyed by the
            // clause's actual id (see the admin UI below), not by loop
            // position, same reasoning as term_delete[] above.
            if ( $id <= 0 || !empty( $clauseDeletes[$id] ) ) {
                continue;
            }
            $label = sanitize_text_field( $clauseLabels[$i] ?? '' );
            if ( $label === '' ) {
                continue;
            }
            $clauses[$id] = [
                'label'      => $label,
                'disclaimer' => sanitize_textarea_field( $clauseDisclaimers[$i] ?? '' ),
                'default_on' => !empty( $clauseDefaults[$id] ),
            ];
        }
        $new_label = sanitize_text_field( wp_unslash( $_POST['new_sit_label'] ?? '' ) );
        if ( $new_label !== '' ) {
            $next_id = ( empty( $clauses ) ? 1 : max( array_keys( $clauses ) ) + 1 );
            $clauses[$next_id] = [
                'label'      => $new_label,
                'disclaimer' => sanitize_textarea_field( wp_unslash( $_POST['new_sit_disclaimer'] ?? '' ) ),
                'default_on' => !empty( $_POST['new_sit_default'] ),
            ];
        }
        update_option( 'paintops_scope_situational', $clauses );
        echo '<div class="notice notice-success"><p>Situational clauses saved.</p></div>';
    }
    // --- Save: price list (reference sheet) ---
    if ( isset( $_POST['paintops_save_price_list'] ) && check_admin_referer( 'paintops_save_price_list_action' ) ) {
        $valid_units = array_keys( paintops_price_list_units() );
        $priceItems = [];
        $priceIds = map_deep( wp_unslash( $_POST['price_id'] ?? [] ), 'sanitize_textarea_field' );
        $priceLabels = map_deep( wp_unslash( $_POST['price_label'] ?? [] ), 'sanitize_textarea_field' );
        $priceUnits = map_deep( wp_unslash( $_POST['price_unit'] ?? [] ), 'sanitize_textarea_field' );
        $priceAmounts = map_deep( wp_unslash( $_POST['price_amount'] ?? [] ), 'sanitize_textarea_field' );
        $priceNotes = map_deep( wp_unslash( $_POST['price_note'] ?? [] ), 'sanitize_textarea_field' );
        $priceDeletes = map_deep( wp_unslash( $_POST['price_delete'] ?? [] ), 'sanitize_textarea_field' );
        foreach ( $priceIds as $i => $id ) {
            $id = (int) $id;
            // price_delete[] is keyed by the item's actual id, not loop
            // position, same reasoning as term_delete[]/sit_delete[].
            if ( $id <= 0 || !empty( $priceDeletes[$id] ) ) {
                continue;
            }
            $label = sanitize_text_field( $priceLabels[$i] ?? '' );
            if ( $label === '' ) {
                continue;
            }
            $unit = sanitize_key( $priceUnits[$i] ?? 'flat' );
            if ( !in_array( $unit, $valid_units, true ) ) {
                $unit = 'flat';
            }
            $priceItems[$id] = [
                'label' => $label,
                'unit'  => $unit,
                'price' => max( 0, (float) ($priceAmounts[$i] ?? 0) ),
                'note'  => sanitize_text_field( $priceNotes[$i] ?? '' ),
            ];
        }
        $new_label = sanitize_text_field( wp_unslash( $_POST['new_price_label'] ?? '' ) );
        if ( $new_label !== '' ) {
            $new_unit = sanitize_key( wp_unslash( $_POST['new_price_unit'] ?? 'flat' ) );
            if ( !in_array( $new_unit, $valid_units, true ) ) {
                $new_unit = 'flat';
            }
            $next_id = ( empty( $priceItems ) ? 1 : max( array_keys( $priceItems ) ) + 1 );
            $priceItems[$next_id] = [
                'label' => $new_label,
                'unit'  => $new_unit,
                'price' => max( 0, (float) sanitize_text_field( wp_unslash( (string) ($_POST['new_price_amount'] ?? 0) ) ) ),
                'note'  => sanitize_text_field( wp_unslash( $_POST['new_price_note'] ?? '' ) ),
            ];
        }
        update_option( 'paintops_price_list', $priceItems );
        echo '<div class="notice notice-success"><p>Price list saved.</p></div>';
    }
    // --- Save: reusable documents (labels + deletes) ---
    if ( isset( $_POST['paintops_save_documents'] ) && check_admin_referer( 'paintops_save_documents_action' ) ) {
        $documents = paintops_documents_library();
        $docIds = map_deep( wp_unslash( $_POST['doc_id'] ?? [] ), 'sanitize_textarea_field' );
        $docLabels = map_deep( wp_unslash( $_POST['doc_label'] ?? [] ), 'sanitize_textarea_field' );
        $docDeletes = map_deep( wp_unslash( $_POST['doc_delete'] ?? [] ), 'sanitize_textarea_field' );
        foreach ( $docIds as $i => $id ) {
            $id = (int) $id;
            if ( !isset( $documents[$id] ) ) {
                continue;
            }
            if ( !empty( $docDeletes[$id] ) ) {
                // Remove the underlying file along with the library entry,
                // otherwise deleted documents just pile up, unused, in the
                // uploads folder forever.
                if ( !empty( $documents[$id]['file'] ) && file_exists( $documents[$id]['file'] ) ) {
                    wp_delete_file( $documents[$id]['file'] );
                }
                unset($documents[$id]);
                continue;
            }
            $label = sanitize_text_field( $docLabels[$i] ?? '' );
            if ( $label !== '' ) {
                $documents[$id]['label'] = $label;
            }
        }
        update_option( 'paintops_documents', $documents );
        echo '<div class="notice notice-success"><p>Documents saved.</p></div>';
    }
    // --- Upload a new reusable document ---
    // Its own standalone multipart form (see the admin UI below),
    // browsers don't support nested <form> elements, and the main
    // Documents form above doesn't need enctype="multipart/form-data"
    // since it's just editing labels/deletes on already-uploaded files.
    if ( isset( $_POST['paintops_upload_document'] ) && check_admin_referer( 'paintops_upload_document_action' ) ) {
        $new_doc_label = sanitize_text_field( wp_unslash( $_POST['new_doc_label'] ?? '' ) );
        if ( $new_doc_label === '' ) {
            echo '<div class="notice notice-error"><p>Enter a label for the document before uploading.</p></div>';
        } elseif ( empty( $_FILES['new_doc_file']['tmp_name'] ) ) {
            echo '<div class="notice notice-error"><p>Choose a file to upload.</p></div>';
        } else {
            if ( !function_exists( 'wp_handle_upload' ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            // Explicit allow-list scoped to "documents", without this,
            // wp_handle_upload() falls back to the site's full global
            // upload allow-list, which is wider than this feature intends.
            $document_mimes = [
                'pdf'          => 'application/pdf',
                'doc'          => 'application/msword',
                'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'jpg|jpeg|jpe' => 'image/jpeg',
                'png'          => 'image/png',
            ];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the whole FILES entry is sanitized field-by-field by paintops_sanitize_upload() before wp_handle_upload() validates it
            $new_doc_file = paintops_sanitize_upload( $_FILES['new_doc_file'] );
            // wp_handle_upload() takes its file by reference; a temporary cannot be passed
            $upload = wp_handle_upload( $new_doc_file, [
                'test_form' => false,
                'mimes'     => $document_mimes,
            ] );
            if ( isset( $upload['error'] ) ) {
                echo '<div class="notice notice-error"><p>Upload failed: ' . esc_html( $upload['error'] ) . '</p></div>';
            } else {
                $documents = paintops_documents_library();
                $next_id = ( empty( $documents ) ? 1 : max( array_keys( $documents ) ) + 1 );
                $documents[$next_id] = [
                    'label'       => $new_doc_label,
                    'file'        => $upload['file'],
                    'url'         => $upload['url'],
                    'filename'    => basename( $upload['file'] ),
                    'uploaded_at' => current_time( 'mysql' ),
                ];
                update_option( 'paintops_documents', $documents );
                echo '<div class="notice notice-success"><p>&ldquo;' . esc_html( $new_doc_label ) . '&rdquo; uploaded.</p></div>';
            }
        }
    }
    // --- Save: follow-up email/SMS template ---
    if ( isset( $_POST['paintops_save_followup_template'] ) && check_admin_referer( 'paintops_save_followup_template_action' ) ) {
        $template = [
            'email_subject' => sanitize_text_field( wp_unslash( $_POST['followup_email_subject'] ?? '' ) ),
            'email_body'    => sanitize_textarea_field( wp_unslash( $_POST['followup_email_body'] ?? '' ) ),
            'sms_body'      => sanitize_textarea_field( wp_unslash( $_POST['followup_sms_body'] ?? '' ) ),
        ];
        update_option( 'paintops_followup_template', $template );
        echo '<div class="notice notice-success"><p>Follow-up template saved.</p></div>';
    }
    // --- Add a category from a template ---
    if ( isset( $_POST['paintops_add_category_template'] ) && check_admin_referer( 'paintops_add_category_template_action' ) ) {
        $template_key = sanitize_key( wp_unslash( $_POST['template_key'] ?? '' ) );
        $library = paintops_category_template_library();
        if ( isset( $library[$template_key] ) ) {
            $categories = paintops_job_categories();
            $already = paintops_category_from_template( $template_key, $categories );
            if ( $already > 0 ) {
                // A second press of the same card (or a stale tab): one
                // Fence category is the most anyone wants.
                echo '<div class="notice notice-warning"><p>&ldquo;' . esc_html( $library[$template_key]['name'] ) . '&rdquo; is already one of your categories (&ldquo;' . esc_html( (string) $categories[$already]['name'] ) . '&rdquo; below), so nothing was added.</p></div>';
            } else {
                $next_id = ( empty( $categories ) ? 1 : max( array_keys( $categories ) ) + 1 );
                $categories[$next_id] = paintops_normalize_job_category( $library[$template_key] );
                // Remember where it came from, so the card can say "Added"
                // from now on (1.2.082). Nothing reads this but the card.
                $categories[$next_id]['template'] = $template_key;
                update_option( 'paintops_job_categories', $categories );
                echo '<div class="notice notice-success"><p>&ldquo;' . esc_html( $library[$template_key]['name'] ) . '&rdquo; category added below. Scroll down to Job Categories to customize or remove it.</p></div>';
            }
        } else {
            echo '<div class="notice notice-error"><p>That template could not be found.</p></div>';
        }
    }
    $profile = paintops_company_profile();
    $rules = paintops_pricing_rules();
    $categories = paintops_job_categories();
    echo '<div class="wrap paintops-admin-wrap">';
    echo '<h1>PaintClarity Business Settings</h1>';
    echo '<p class="description">This information helps fill in your Quote, Estimate and Bid documents, their emails, and pricing suggestions. Click a section below to open it.</p>';
    // Each section below is a native <details> disclosure, collapsed by
    // default so a page that used to be one long unbroken scroll of every
    // setting at once now only shows what you actually came here to
    // change. No JS required for the open/close behavior itself; the
    // small counts next to each title are just a preview of what's
    // inside without having to open it.
    paintops_echo_settings_accordion_styles();
    // Company profile form.
    echo wp_kses( '<details class="paintops-settings-section"><summary>Company Profile' . paintops_settings_summary_right() . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_company_profile_action' );
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row"><label for="company_name">Company Name</label></th><td><input type="text" id="company_name" name="company_name" class="regular-text" placeholder="Your Company Name, LLC" value="' . esc_attr( $profile['name'] ) . '"><p class="description">Shown on the PDF quote header, the quote email signature, and the public quote page customers open to accept/pay.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_address1">Address Line 1</label></th><td><input type="text" id="company_address1" name="company_address1" class="regular-text" placeholder="123 Main St, Ste 100" value="' . esc_attr( $profile['address1'] ) . '"><p class="description">Shown with Address Line 2 below it on the PDF quote header and the public quote page.</p></td></tr>';
    $po_af = ( function_exists( 'paintops_address_format' ) ? paintops_address_format() : [
        'state_label'   => 'State',
        'zip_label'     => 'ZIP',
        'example_city'  => 'City',
        'example_state' => 'ST',
        'example_zip'   => '00000',
    ] );
    $po_af_state = str_replace( ' (Optional)', '', (string) ($po_af['state_label'] ?? 'State') );
    echo '<tr><th scope="row"><label for="company_address2">Address Line 2 (City, ' . esc_html( $po_af_state . ' ' . ($po_af['zip_label'] ?? 'ZIP') ) . ')</label></th><td><input type="text" id="company_address2" name="company_address2" class="regular-text" placeholder="' . esc_attr( trim( (string) ($po_af['example_city'] ?? 'City') . ', ' . (string) ($po_af['example_state'] ?? '') . ' ' . (string) ($po_af['example_zip'] ?? '') ) ) . '" value="' . esc_attr( $profile['address2'] ) . '"></td></tr>';
    echo '<tr><th scope="row"><label for="company_country">Country</label></th><td><select id="company_country" name="company_country">';
    foreach ( paintops_address_format_options() as $country_code => $country_format ) {
        echo '<option value="' . esc_attr( $country_code ) . '"' . selected( $profile['country'] ?? 'US', $country_code, false ) . '>' . esc_html( $country_format['label'] ) . '</option>';
    }
    echo '</select><p class="description">Changes the State/Zip field labels and examples shown on the New Request / Job and Customer forms (e.g. "Province" and "Postal Code" for Canada). Doesn\'t restrict what can actually be typed in, just what the form calls things.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_currency">Currency</label></th><td><select id="company_currency" name="company_currency">';
    foreach ( paintops_supported_currencies() as $currency_code => $currency_info ) {
        echo '<option value="' . esc_attr( $currency_code ) . '"' . selected( paintops_currency_code(), $currency_code, false ) . '>' . esc_html( $currency_info['label'] ) . '</option>';
    }
    echo '</select><p class="description">The currency customers are actually charged in when they pay a deposit online through Stripe, and what symbol shows next to every dollar amount throughout the app.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_units">Measurement Units</label></th><td><select id="company_units" name="company_units">';
    foreach ( paintops_measurement_units_options() as $units_code => $units_info ) {
        echo '<option value="' . esc_attr( $units_code ) . '"' . selected( paintops_measurement_unit(), $units_code, false ) . '>' . esc_html( $units_info['label'] ) . '</option>';
    }
    echo '</select><p class="description">Switches the built-in Paint Calculator\'s fields to meters/sq meters (and leads the Price List\'s Unit dropdown with metric options). Doesn\'t restrict what can actually be typed in, just what the tools call things and start with.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_phone">Phone</label></th><td><input type="text" id="company_phone" name="company_phone" class="regular-text" placeholder="(555) 555-5555" value="' . esc_attr( $profile['phone'] ) . '"><p class="description">Shown in the signature line of the quote email sent to customers.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_email">Email</label></th><td><input type="email" id="company_email" name="company_email" class="regular-text" placeholder="you@yourcompany.com" value="' . esc_attr( $profile['email'] ) . '"><p class="description">Shown on the PDF quote header, the quote email signature, and the public quote page.</p></td></tr>';
    echo '<tr><th scope="row"><label for="company_website">Website</label></th><td><input type="text" inputmode="url" id="company_website" name="company_website" class="regular-text" placeholder="yourcompany.com" value="' . esc_attr( $profile['website'] ) . '"><p class="description">Used as the logo\'s click-through link on quotes, and shown (without "https://") in the quote email signature. You can type just the domain (like yourcompany.com); we\'ll add https:// for you.</p></td></tr>';
    // The logo field reads from the RAW profile, not the resolved one: if a
    // stock logo is picked, $profile['logo'] is already a plugins_url() and
    // putting that in the text box would save it back as a hardcoded URL on
    // the next save, quietly discarding the marker that makes it portable.
    $po_logo_raw = (string) (paintops_company_profile_raw()['logo'] ?? '');
    $po_logo_builtin = paintops_company_logo_builtin_slug( $po_logo_raw );
    $po_logo_typed = ( $po_logo_builtin === '' ? $po_logo_raw : '' );
    echo '<tr><th scope="row"><label for="company_logo">Logo URL</label></th><td>';
    echo '<input type="text" inputmode="url" id="company_logo" name="company_logo" class="regular-text" placeholder="yourcompany.com/logo.png" value="' . esc_attr( $po_logo_typed ) . '">';
    echo '<p class="description">Shown at the top of quotes, invoices, and the customer pages.</p>';
    // "Need a logo?" picker. Collapsed by default so it stays out of the way
    // of anyone who already has one, which is the common case for an
    // established business.
    echo '<style>
      .po-logo-picker summary { cursor:pointer; font-weight:600; color:#2271b1; }
      .po-logo-picker .po-logo-opt { display:block; flex:0 0 148px; border:2px solid #dcdcde; border-radius:8px; padding:10px; background:#fff; color:#3c434a; cursor:pointer; text-align:center; }
      .po-logo-picker .po-logo-opt.is-picked { border-color:#2271b1; }
      .po-logo-picker .po-logo-opt:has(input:checked) { border-color:#2271b1; }
      .po-logo-picker .po-logo-opt img { display:block; width:100%; height:78px; object-fit:contain; margin:0 auto 6px; }
      .po-logo-picker .po-logo-name { font-size:12px; font-weight:600; line-height:1.3; }
      .po-logo-picker .po-logo-own { flex:1 1 100%; display:flex; align-items:center; gap:8px; text-align:left; padding:10px 12px; }
      .po-logo-picker .po-logo-own .po-logo-name { font-size:13px; }
    </style>';
    echo '<details class="po-logo-picker" style="margin-top:10px;"' . (( $po_logo_builtin !== '' ? ' open' : '' )) . '>';
    echo '<summary>Need a logo?</summary>';
    echo '<div style="border:1px solid #c3c4c7;background:#fff;color:#3c434a;border-radius:8px;padding:14px 16px;margin-top:8px;max-width:760px;">';
    echo '<p class="description" style="margin:0 0 12px;">Pick one to use on your quotes, invoices and customer pages until you have a logo of your own. The artwork is AI-generated and ships with PaintClarity, so it is free for you to use but is shared with other businesses using it, and two companies can end up with the same mark. Your own logo is always the better answer once you have one.</p>';
    echo '<div style="display:flex;flex-wrap:wrap;gap:12px;align-items:stretch;">';
    // First option: keep whatever is typed in the box above (including nothing).
    $po_own_picked = ( $po_logo_builtin === '' ? ' is-picked' : '' );
    echo '<label class="po-logo-opt po-logo-own' . esc_attr( $po_own_picked ) . '">';
    echo '<input type="radio" name="company_logo_builtin" value=""' . (( $po_logo_builtin === '' ? ' checked' : '' )) . ' style="margin:0;">';
    echo '<span class="po-logo-name">Use my own logo, from the URL box above</span>';
    echo '</label>';
    foreach ( paintops_builtin_logos() as $po_slug => $po_logo ) {
        $po_picked = ( $po_logo_builtin === $po_slug ? ' is-picked' : '' );
        echo '<label class="po-logo-opt' . esc_attr( $po_picked ) . '">';
        echo '<input type="radio" name="company_logo_builtin" value="' . esc_attr( $po_slug ) . '"' . (( $po_logo_builtin === $po_slug ? ' checked' : '' )) . ' style="margin-bottom:8px;">';
        echo '<img src="' . esc_url( paintops_builtin_logo_url( $po_slug ) ) . '" alt="' . esc_attr( $po_logo['label'] ) . '">';
        echo '<span class="po-logo-name">' . esc_html( $po_logo['label'] ) . '</span>';
        echo '</label>';
    }
    echo '</div>';
    echo '<p class="description" style="margin:12px 0 0;">Choosing one clears the Logo URL box, and switching back to <strong>Use my own logo</strong> puts whatever you type there back in charge. Save the form to apply.</p>';
    echo '</div></details>';
    echo '</td></tr>';
    echo '<tr><th scope="row"><label for="job_photo_limit">Job Photo Limit</label></th><td><input type="number" id="job_photo_limit" name="job_photo_limit" class="small-text" min="1" step="1" value="' . esc_attr( (string) paintops_job_photo_limit() ) . '"><p class="description">The most photos you can save on one job. The starting limit is 15. Raise it if you need more.</p></td></tr>';
    // Quote Terms & Conditions (2026-07-19, v1.0.105, Mike's pick:
    // business-level, written once). Shown collapsed-but-expandable on the
    // public quote page ABOVE the typed-name signature (so the signature
    // covers it) and in full on the printable quote. Empty = nothing
    // renders anywhere. The textarea seeds a starter contract when never
    // saved, it only reaches customers after the owner saves it.
    $quote_terms_saved = get_option( 'paintops_quote_terms', null );
    $quote_terms_value = ( $quote_terms_saved === null ? paintops_quote_terms_starter() : (string) $quote_terms_saved );
    echo '<tr><th scope="row"><label for="paintops_quote_terms">Quote Terms &amp; Conditions</label></th><td>' . '<textarea id="paintops_quote_terms" name="paintops_quote_terms" rows="10" class="large-text" style="font-size:13px;">' . esc_textarea( $quote_terms_value ) . '</textarea>' . '<p class="description">Shown on every customer quote page (expandable, above the signature line) and on the printable quote. ' . (( $quote_terms_saved === null ? '<strong>This starter text is not on your quotes yet.</strong> Fill in the [bracketed] parts and save, or tick the box below. Saving your name or address alone does not put it on your quotes. ' : '' )) . 'Empty the text above and save to show no terms. Have an attorney review your final wording; this starter is not legal advice.</p>' . (( $quote_terms_saved === null ? '<p><label><input type="checkbox" name="paintops_quote_terms_publish" value="1"> Use these terms on my quotes as they are</label></p>' : '' )) . '</td></tr>';
    echo '<tr><th scope="row"><label for="paintops_quote_valid_days">Quote Valid For (days)</label></th><td>' . '<input type="number" id="paintops_quote_valid_days" name="paintops_quote_valid_days" min="0" step="1" value="' . (int) paintops_quote_valid_days() . '" style="width:90px;">' . '<p class="description">Quotes print a valid-until date this many days after creation, and the customer accept page stops taking online acceptances once it passes. Set 0 to disable expiration.</p></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_company_profile" value="1" class="button button-primary">Save Company Profile</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Pricing rules form.
    // Vehicle & Mileage settings section, premium build only.
    if ( function_exists( 'paintops_render_vehicle_settings_section' ) ) {
        paintops_render_vehicle_settings_section();
    }
    // Quote and Invoice Branding credit, strictly opt-in on every tier.
    $branding_shown = paintops_show_powered_by();
    $branding_meta = ( $branding_shown ? 'Shown' : 'Hidden' );
    echo wp_kses( '<details class="paintops-settings-section"><summary>Quote &amp; Invoice Branding' . paintops_settings_summary_right( esc_html( $branding_meta ) ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">If you\'d like to support PaintClarity, you can show a small <strong>' . esc_html( paintops_powered_by_label() ) . ' &middot; paintclarity.com</strong> credit at the bottom of your customer quotes and invoices (the printable/PDF documents, the public quote and invoice pages, and the quote/invoice emails). It stays off unless you turn it on here.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_branding_action' );
    echo '<p><label><input type="checkbox" name="paintops_show_powered_by" value="1"' . checked( $branding_shown, true, false ) . '> Show the &ldquo;' . esc_html( paintops_powered_by_label() ) . '&rdquo; credit on customer quotes and invoices</label></p>';
    echo '<p class="description">Your Company Profile branding (logo, name, address) is unaffected either way.</p>';
    echo '<p><button type="submit" name="paintops_save_branding" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';
    echo '</div></details>';
    echo wp_kses( '<details class="paintops-settings-section"><summary>Pricing Rules' . paintops_settings_summary_right() . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">These drive the auto-filled ' . esc_html( strtolower( paintops_spelling( 'Labor', 'Labour' ) ) ) . ' cost suggestion, the itemized quote markup, and the deposit terms shown on quotes.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_pricing_action' );
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row"><label for="labor_rate_per_day">Suggested ' . esc_html( strtolower( paintops_spelling( 'Labor', 'Labour' ) ) ) . ' cost (' . esc_html( paintops_currency_symbol() ) . ' / worker / day)</label></th><td><input type="number" step="1" min="0" id="labor_rate_per_day" name="labor_rate_per_day" value="' . esc_attr( (string) $rules['labor_rate_per_day'] ) . '"><p class="description">Pre-fills the ' . esc_html( strtolower( paintops_spelling( 'Labor', 'Labour' ) ) ) . ' line on a new quote (days &times; workers &times; this amount). It is a suggestion: edit that line on the quote and the quote\'s own figure is what the job is held to. Job Pulse compares payroll with the quote\'s labor line, not with this setting.</p></td></tr>';
    echo '<tr><th scope="row"><label for="markup_percent">Itemized quote markup (%)</label></th><td><input type="number" step="1" min="0" id="markup_percent" name="markup_percent" value="' . esc_attr( (string) $rules['markup_percent'] ) . '"><p class="description">Applied on top of the itemized subtotal to suggest a quote total on the New/Edit Quote screen\'s calculator.</p></td></tr>';
    echo '<tr><th scope="row"><label for="deposit_high_threshold">Large-job threshold (' . esc_html( paintops_currency_symbol() ) . ')</label></th><td><input type="number" step="1" min="0" id="deposit_high_threshold" name="deposit_high_threshold" value="' . esc_attr( (string) $rules['deposit_high_threshold'] ) . '"> <span class="description">Quotes above this use the large-job deposit %</span></td></tr>';
    echo '<tr><th scope="row"><label for="deposit_high_percent">Large-job deposit (%)</label></th><td><input type="number" step="1" min="0" max="100" id="deposit_high_percent" name="deposit_high_percent" value="' . esc_attr( (string) $rules['deposit_high_percent'] ) . '"></td></tr>';
    echo '<tr><th scope="row"><label for="deposit_mid_threshold">Medium-job threshold (' . esc_html( paintops_currency_symbol() ) . ')</label></th><td><input type="number" step="1" min="0" id="deposit_mid_threshold" name="deposit_mid_threshold" value="' . esc_attr( (string) $rules['deposit_mid_threshold'] ) . '"> <span class="description">Quotes above this (and below the large-job threshold) use the medium-job deposit %</span></td></tr>';
    echo '<tr><th scope="row"><label for="deposit_mid_percent">Medium-job deposit (%)</label></th><td><input type="number" step="1" min="0" max="100" id="deposit_mid_percent" name="deposit_mid_percent" value="' . esc_attr( (string) $rules['deposit_mid_percent'] ) . '"></td></tr>';
    // end paintops_fs()->is__premium_only()
    echo '<tr><th scope="row"><label for="workday_hours">Standard work day (hours)</label></th><td><input type="number" step="0.5" min="1" max="24" id="workday_hours" name="workday_hours" value="' . esc_attr( (string) $rules['workday_hours'] ) . '"><p class="description">Used only to turn a scheduled day count into an hours figure, so scheduled labor can be compared against logged hours. It never affects pay, which always comes from real logged hours. On a job that has hours logged against it, Job Pulse can switch this comparison to the day length that job actually ran.</p></td></tr>';
    // PRODUCTION RATE sits directly under Standard work day on purpose:
    // the two of them together are what turn a job's area into painter-
    // days, and reading one without the other tells you nothing. Shown in
    // the site's own unit; stored in sq ft.
    $po_rate_unit = ( function_exists( 'paintops_area_unit_label' ) ? paintops_area_unit_label() : 'sq ft' );
    $po_rate_shown = ( function_exists( 'paintops_area_from_storage' ) ? round( paintops_area_from_storage( (float) ($rules['production_rate'] ?? 300) ), 2 ) : (float) ($rules['production_rate'] ?? 300) );
    echo '<tr><th scope="row"><label for="production_rate">Production rate (' . esc_html( $po_rate_unit ) . ' per painter per day)</label></th><td><input type="number" step="any" min="1" id="production_rate" name="production_rate" value="' . esc_attr( (string) $po_rate_shown ) . '"><p class="description">How much area one painter covers in one work day, across your business. The ' . esc_html( paintops_spelling( 'Labor', 'Labour' ) ) . ' Days calculator starts from this figure, and a job category can override it under Job Categories below if that kind of work runs at a different pace. This is your number to set: the Rates page shows what your finished jobs actually measured, so you can compare the two, and changes this field only when you press Use measured rate there.</p></td></tr>';
    echo '<tr><th scope="row"><label for="hourly_earnings_goal">Hourly earnings goal (' . esc_html( paintops_currency_symbol() ) . ' / hour)</label></th><td><input type="number" step="1" min="0" id="hourly_earnings_goal" name="hourly_earnings_goal" value="' . esc_attr( (string) $rules['hourly_earnings_goal'] ) . '"><p class="description">What you want the business to clear per hour worked, after materials and payroll. Job Pulse uses it two ways: before a job, how many hours the quoted profit supports at this rate, and after a job, how the real profit per hour compared. Set it to what your time is worth, not what you pay a helper.</p></td></tr>';
    echo '<tr><th scope="row"><label for="tax_label">Tax label</label></th><td><input type="text" id="tax_label" name="tax_label" class="regular-text" value="' . esc_attr( (string) $rules['tax_label'] ) . '" placeholder="Tax"><p class="description">Whatever this is called where you work: "Tax", "Sales Tax", "Gross Receipts Tax", "VAT", "GST", "HST". Shown on the price breakdown, printed document and customer document page.</p></td></tr>';
    echo '<tr><th scope="row"><label for="tax_percent">Default tax rate (%)</label></th><td><input type="number" step="0.0001" min="0" id="tax_percent" name="tax_percent" value="' . esc_attr( (string) $rules['tax_percent'] ) . '"><p class="description">The rate offered on the job form as "Has X% tax". Applied to the marked-up quote total. Leave at 0 if your work is not taxed where you are (painting services are not taxed in Florida, for example). No tax line appears anywhere and the job form shows no tax option.</p></td></tr>';
    // Second tax line on the default rate (1.2.079). A province with two
    // taxes on the same work (GST + PST) fills this in; everyone else leaves
    // it blank and nothing changes. The job is stamped with the two rates
    // added together; quotes, invoices and the tax report print them apart.
    $po_tax2_label = (string) ($rules['tax2_label'] ?? '');
    $po_tax2_pct = (float) ($rules['tax2_percent'] ?? 0);
    echo '<tr><th scope="row"><label for="tax2_label">Second tax (optional)</label></th><td>' . '<input type="text" id="tax2_label" name="tax2_label" style="width:160px;" value="' . esc_attr( $po_tax2_label ) . '" placeholder="e.g. PST"> ' . '<input type="number" step="0.0001" min="0" id="tax2_percent" name="tax2_percent" style="width:110px;" value="' . esc_attr( ( $po_tax2_pct > 0 ? paintops_format_tax_percent( $po_tax2_pct ) : '' ) ) . '" placeholder="0"> %' . '<p class="description">Only for places that charge two taxes on the same work, such as GST and PST in British Columbia, Saskatchewan, Manitoba and Quebec. Put the first tax above (for example GST, 5) and the second here (PST, 7). Quotes, invoices and the tax report show the two lines separately; the customer\'s total adds them together.</p></td></tr>';
    echo '<tr><th scope="row">Tag new jobs as taxable</th><td><label><input type="checkbox" name="tax_default_on" value="1" ' . checked( !empty( $rules['tax_default_on'] ), true, false ) . '> Start every new job with tax turned on</label><p class="description">Leave this off if only some of your work is taxed, and check the box on the jobs that are. Has no effect while the default rate above is 0.</p></td></tr>';
    // Additional jurisdictions. Plain repeated rows rather than a JS
    // repeater: a blank row is always rendered at the bottom, so adding
    // one rate per save needs no scripting at all, and clearing a rate
    // to 0 (or blank) deletes it on save.
    $po_extra_rates = (array) ($rules['tax_rates'] ?? []);
    echo '<tr><th scope="row">Additional rates</th><td>';
    echo '<table class="widefat striped" style="max-width:760px;"><thead><tr><th style="width:36%;">Name</th><th>Rate (%)</th><th style="width:26%;">Second tax (optional)</th><th>Rate (%)</th></tr></thead><tbody>';
    $po_rate_rows = array_merge( $po_extra_rates, [[
        'label'   => '',
        'percent' => '',
    ]] );
    foreach ( $po_rate_rows as $po_rate ) {
        $po_rate_pct = (float) ($po_rate['percent'] ?? 0);
        $po_rate_pct2 = (float) ($po_rate['percent2'] ?? 0);
        echo '<tr><td><input type="text" name="tax_rate_label[]" class="regular-text" style="width:100%;" value="' . esc_attr( (string) ($po_rate['label'] ?? '') ) . '" placeholder="e.g. Los Angeles County"></td>' . '<td><input type="number" step="0.0001" min="0" name="tax_rate_percent[]" style="width:100px;" value="' . esc_attr( ( $po_rate_pct > 0 ? paintops_format_tax_percent( $po_rate_pct ) : '' ) ) . '" placeholder="0"></td>' . '<td><input type="text" name="tax_rate_label2[]" style="width:100%;" value="' . esc_attr( (string) ($po_rate['label2'] ?? '') ) . '" placeholder="e.g. PST"></td>' . '<td><input type="number" step="0.0001" min="0" name="tax_rate_percent2[]" style="width:100px;" value="' . esc_attr( ( $po_rate_pct2 > 0 ? paintops_format_tax_percent( $po_rate_pct2 ) : '' ) ) . '" placeholder="0"></td></tr>';
    }
    echo '</tbody></table>';
    echo '<p class="description">The second tax columns are for a place that charges two taxes on the same work (GST + PST); the row is offered as one pick, both lines print separately. When you fill in a second tax, Name is the first tax on its own ("GST", not "GST + PST"): the picker joins the two names for you. ' . 'Only needed if you work across more than one taxing jurisdiction. When you have more than one rate, the job form offers a rate picker instead of a single checkbox. A blank row is ignored; clearing a rate to 0 removes it. Jobs already tagged with a rate keep the rate and name they were tagged with, so retiring a rate here never restates finished books.</p>';
    echo '</td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_pricing" value="1" class="button button-primary">Save Pricing Rules</button></p>';
    echo '</form>';
    echo '</div></details>';
    // 1099 reporting threshold. Tax-adjacent, so it sits with Pricing Rules
    // rather than off on its own page.
    $po_1099_saved = get_option( 'paintops_1099_threshold_cents', null );
    $po_1099_year = (int) wp_date( 'Y' );
    $po_1099_stat = ( function_exists( 'paintops_vendor_1099_statutory_cents' ) ? paintops_vendor_1099_statutory_cents( $po_1099_year ) : 60000 );
    $po_1099_is_set = $po_1099_saved !== null && $po_1099_saved !== '';
    $po_1099_meta = ( $po_1099_is_set ? paintops_currency_symbol() . number_format( (int) $po_1099_saved / 100, 2 ) : 'IRS figure' );
    // end paintops_fs()->is__premium_only()
    // Job categories editor.
    echo wp_kses( '<details class="paintops-settings-section"><summary>Job Categories' . paintops_settings_summary_right( esc_html( (string) count( $categories ) ) . ' categories' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">These appear in the job form dropdown, the calendar, and the printed document headline. Removing a category does not delete its jobs. Those jobs show the old category number instead of a name. Each category can have its own document-writing tips, resources and calculator.</p>';
    // "Add from Template" lives in its own set of small forms, each posting
    // independently, it must stay OUTSIDE the main categories form below
    // (browsers don't support nested <form> elements).
    echo '<h3>Add from Template</h3>';
    echo '<p class="description">Choose a ready-made category if you also do other kinds of work. It comes with standards, tips and example supply descriptions. Nothing is added until you choose it. Use Work Areas and Job Classification on the job to describe interior or exterior work, repaints and new construction.</p>';
    $template_library = paintops_category_template_library();
    echo '<div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:20px;">';
    foreach ( $template_library as $template_key => $template ) {
        // display:flex column + flex-grow on the description is what makes
        // "Add This Category" land in the same bottom-left spot on every
        // card regardless of how long that card's description happens to
        // be, the parent row above is also flex/wrap, which stretches
        // every card in a row to match the tallest one, so the button
        // lines up horizontally across cards too, not just within one.
        //
        // A card whose category is already in the list reads "Added" with
        // the category's name, disabled rather than hidden (1.2.082, Mike:
        // a live card made a second Fence on a second press): the owner
        // can see why it is not offered, and deleting that category brings
        // the card back on its own.
        $po_added_id = paintops_category_from_template( $template_key, $categories );
        echo '<form method="post" style="border:1px solid #ccd0d4;border-radius:4px;padding:10px 14px;background:#fff;color:#3c434a;width:220px;display:flex;flex-direction:column;' . (( $po_added_id > 0 ? 'opacity:.75;' : '' )) . '">';
        paintops_nonce_field( 'paintops_add_category_template_action' );
        echo '<input type="hidden" name="template_key" value="' . esc_attr( $template_key ) . '">';
        echo '<strong>' . esc_html( $template['name'] ) . '</strong>';
        echo '<p class="description" style="margin:4px 0 8px;flex:1 0 auto;">' . esc_html( wp_trim_words( wp_strip_all_tags( $template['standards'] ), 14 ) ) . '</p>';
        if ( $po_added_id > 0 ) {
            $po_added_name = (string) ($categories[$po_added_id]['name'] ?? $template['name']);
            echo '<button type="button" class="button" disabled style="align-self:flex-start;" title="' . esc_attr( 'Already in your categories as "' . $po_added_name . '". Delete that category below if you want to add this template again.' ) . '">Added</button>';
            echo '<span class="description" style="margin-top:4px;">' . (( $po_added_name === (string) $template['name'] ? 'Already in Your Categories below.' : 'In Your Categories as &ldquo;' . esc_html( $po_added_name ) . '&rdquo;.' )) . '</span>';
        } else {
            echo '<button type="submit" name="paintops_add_category_template" value="1" class="button" style="align-self:flex-start;">Add This Category</button>';
        }
        echo '</form>';
    }
    echo '</div>';
    echo '<h3>Your Categories</h3>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_categories_action' );
    $row_index = 0;
    foreach ( $categories as $id => $cat ) {
        $cat = paintops_normalize_job_category( $cat );
        $hints = $cat['supply_hints'];
        echo '<fieldset style="border:1px solid #ccd0d4;border-radius:4px;padding:15px 20px 20px;margin-bottom:15px;background:#fff;color:#3c434a;">';
        echo '<legend style="padding:0 8px;"><strong>Category #' . esc_html( (string) $id ) . '</strong></legend>';
        echo '<input type="hidden" name="cat_id[]" value="' . esc_attr( (string) $id ) . '">';
        echo '<table class="form-table" role="presentation" style="margin-top:0;">';
        echo '<tr><th scope="row">Name</th><td><input type="text" name="cat_name[]" class="regular-text" value="' . esc_attr( $cat['name'] ) . '"><p class="description">Shown in the category dropdown, the calendar, and the printed document headline.</p></td></tr>';
        echo '<tr><th scope="row">Our Standards</th><td><textarea name="cat_standards[]" rows="3" style="width:100%;max-width:600px;">' . esc_textarea( $cat['standards'] ) . '</textarea><p class="description">Shown on the printed Quote, Estimate or Bid, right under the job description. A good place for a line or two on how you approach the work (prep steps, materials used, etc.).</p></td></tr>';
        echo '<tr><th scope="row">Delete</th><td><label><input type="checkbox" name="cat_delete[' . esc_attr( (string) $row_index ) . ']" value="1"> Delete this category</label><p class="description">Jobs already using this category keep their number; they won\'t be relabeled or lost, just shown as an unlabeled category.</p></td></tr>';
        echo '</table>';
        // Scope Components: an optional checklist of common line items for
        // this category, shown as checkboxes on the New/Edit Quote screen.
        // 'Label' is only what shows in that checklist (a short punch-list
        // item like "Caulk windows & doors"); 'Scope text' is the fuller,
        // specific wording actually inserted into the quote's Description
        // of Work when checked (e.g. "Caulk windows and doors as needed.
        // Caulk will be applied to inner joints only."). Splitting the two
        // lets the checklist stay scannable while the quote itself still
        // reads as specific, deliberate wording rather than a bare label.
        $components = $cat['scope_components'];
        $applies_to_labels = [
            'interior' => 'Interior only',
            'exterior' => 'Exterior only',
            'both'     => 'Interior & Exterior',
        ];
        echo wp_kses( '<details class="paintops-settings-section" style="margin-top:4px;"><summary>Scope Components' . paintops_settings_summary_right( esc_html( (string) count( $components ) ) . ' items' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '<p class="description">A checklist for Quote, Estimate and Bid documents in this category. Select an item to add its Scope Text to the work description. Use Applies To to show an item only for interior work, exterior work or both.</p>';
        foreach ( $components as $comp_id => $comp ) {
            $comp_display = ( ($comp['label'] ?? '') !== '' ? $comp['label'] : '(untitled item)' );
            $comp_applies_to = $comp['applies_to'] ?? 'both';
            echo '<details class="paintops-settings-entry"><summary>' . esc_html( $comp_display ) . '</summary><div class="paintops-settings-entry-body">';
            echo '<input type="hidden" name="cat_comp_id[' . esc_attr( (string) $row_index ) . '][]" value="' . esc_attr( (string) $comp_id ) . '">';
            echo '<table class="form-table" role="presentation" style="margin:0;">';
            echo '<tr><th scope="row" style="width:140px;">Checklist label</th><td><input type="text" name="cat_comp_label[' . esc_attr( (string) $row_index ) . '][]" class="regular-text" value="' . esc_attr( $comp['label'] ?? '' ) . '"><p class="description">Keep it short. This is all that shows in the checklist itself.</p></td></tr>';
            echo '<tr><th scope="row">Scope text</th><td><textarea name="cat_comp_text[' . esc_attr( (string) $row_index ) . '][]" rows="2" style="width:100%;max-width:700px;">' . esc_textarea( $comp['text'] ?? '' ) . '</textarea><p class="description">Inserted into the Description of Work when this item is checked. Write it the way you want the customer to read it.</p></td></tr>';
            echo '<tr><th scope="row">Applies to</th><td><select name="cat_comp_applies_to[' . esc_attr( (string) $row_index ) . '][]">';
            foreach ( $applies_to_labels as $val => $lbl ) {
                echo '<option value="' . esc_attr( $val ) . '"' . selected( $comp_applies_to, $val, false ) . '>' . esc_html( $lbl ) . '</option>';
            }
            echo '</select></td></tr>';
            echo '<tr><th scope="row">Delete</th><td><label><input type="checkbox" name="cat_comp_delete[' . esc_attr( (string) $row_index ) . '][' . esc_attr( (string) $comp_id ) . ']" value="1"> Delete this item</label></td></tr>';
            echo '</table>';
            echo '</div></details>';
        }
        echo '<h4 style="margin-bottom:6px;">Add a Scope Component</h4>';
        echo '<table class="form-table" role="presentation" style="margin-top:0;">';
        echo '<tr><th scope="row" style="width:140px;">Checklist label</th><td><input type="text" name="new_cat_comp_label[' . esc_attr( (string) $row_index ) . ']" class="regular-text" placeholder="i.e. Caulk windows &amp; doors"></td></tr>';
        echo '<tr><th scope="row">Scope text</th><td><textarea name="new_cat_comp_text[' . esc_attr( (string) $row_index ) . ']" rows="2" style="width:100%;max-width:700px;" placeholder="i.e. Caulk windows and doors as needed. Caulk will be applied to inner joints only."></textarea></td></tr>';
        echo '<tr><th scope="row">Applies to</th><td><select name="new_cat_comp_applies_to[' . esc_attr( (string) $row_index ) . ']">';
        foreach ( $applies_to_labels as $val => $lbl ) {
            echo '<option value="' . esc_attr( $val ) . '"' . selected( $val, 'both', false ) . '>' . esc_html( $lbl ) . '</option>';
        }
        echo '</select></td></tr>';
        echo '</table>';
        echo '</div></details>';
        // The rest is optional polish, not required for a category to
        // function, tucked behind its own toggle so a category with none
        // of it filled in doesn't clutter the page with empty-looking
        // fields. Only expand this if you actually use a calculator or
        // resource tips.
        //
        // Note: this used to also have "Quote note" and "Job Description
        // template" fields here. Both were removed, a fixed per-category
        // template was less useful than real data: Job Description now
        // relies solely on the "Copy Title & Description From a Past Job"
        // picker on the job form (real past text beats a generic
        // template), and Quote note's job (a reusable reminder, optionally
        // on by default) is now covered by Situational Clauses below,
        // which are editable per quote instead of silently fixed. Any
        // quote_note text that was already set was carried forward
        // automatically into a new default-on situational clause.
        echo '<details style="margin-top:4px;"><summary style="cursor:pointer;color:#787c82;font-size:13px;">Advanced (calculators, production rate, hints)</summary>';
        echo '<table class="form-table" role="presentation" style="margin-top:8px;">';
        $calculator_options = ( function_exists( 'paintops_calculator_options' ) ? paintops_calculator_options() : [
            '' => 'None',
        ] );
        $row_calculators = (array) ($cat['calculators'] ?? []);
        echo '<tr><th scope="row">Calculators</th><td>';
        foreach ( $calculator_options as $calc_key => $calc_label ) {
            if ( $calc_key === '' ) {
                continue;
                // no explicit "None" checkbox, leaving everything unchecked already means none
            }
            $checked = in_array( $calc_key, $row_calculators, true );
            echo '<label style="display:block;margin-bottom:6px;font-weight:normal;"><input type="checkbox" name="cat_calculators[' . esc_attr( (string) $row_index ) . '][]" value="' . esc_attr( $calc_key ) . '"' . checked( $checked, true, false ) . '> ' . esc_html( $calc_label ) . '</label>';
        }
        echo '<p class="description">Pick as many as apply, each one shows as its own tool on the New/Edit Quote screen for jobs in this category (e.g. an interior residential category might offer Paint, Cabinet &amp; Trim, and ' . esc_html( paintops_spelling( 'Labor', 'Labour' ) ) . ' Days together).</p></td></tr>';
        // This category's production rate, directly under Calculators
        // because the Labor Days calculator in that list is the one thing
        // that reads it. Blank means "use the business figure", and the
        // placeholder shows what that figure currently is so the field is
        // never a blank box with no idea what it would fall back to.
        $po_cat_rate_unit = ( function_exists( 'paintops_area_unit_label' ) ? paintops_area_unit_label() : 'sq ft' );
        $po_cat_rate_raw = (float) ($cat['production_rate'] ?? 0);
        $po_cat_rate_val = ( $po_cat_rate_raw > 0 && function_exists( 'paintops_area_from_storage' ) ? (string) round( paintops_area_from_storage( $po_cat_rate_raw ), 2 ) : '' );
        $po_biz_rate_val = ( function_exists( 'paintops_default_production_rate' ) ? round( ( function_exists( 'paintops_area_from_storage' ) ? paintops_area_from_storage( paintops_default_production_rate() ) : paintops_default_production_rate() ), 2 ) : 300 );
        echo '<tr><th scope="row">Production rate</th><td><input type="number" step="any" min="0" name="cat_production_rate[' . esc_attr( (string) $row_index ) . ']" value="' . esc_attr( $po_cat_rate_val ) . '" placeholder="' . esc_attr( (string) $po_biz_rate_val ) . '" style="width:120px;"> <span class="description">' . esc_html( $po_cat_rate_unit ) . ' per painter per day</span>';
        echo '<p class="description">Only if this kind of work runs at a different pace than the rest of your business. Leave it blank and jobs in this category use your business figure of ' . esc_html( (string) $po_biz_rate_val ) . ' ' . esc_html( $po_cat_rate_unit ) . ' per painter per day, set under Pricing Rules. The Rates page can fill this in from what this category\'s finished jobs measured, when you press Use measured rate there.</p></td></tr>';
        // Per classification within this category (1.2.083): one small
        // field per classification, blank by default. A job quotes from
        // the pair's figure first, then its classification's, then this
        // category's, then the business figure.
        $po_cc_all = ( function_exists( 'paintops_production_rate_overrides' ) ? paintops_production_rate_overrides() : [
            'class'     => [],
            'cat_class' => [],
        ] );
        $po_cc_own = $po_cc_all['cat_class'][(int) $id] ?? [];
        echo '<tr><th scope="row">By classification</th><td>';
        foreach ( paintops_job_classifications() as $po_class_id => $po_class_label ) {
            $po_cc_raw = (float) ($po_cc_own[(int) $po_class_id] ?? 0);
            $po_cc_val = ( $po_cc_raw > 0 && function_exists( 'paintops_area_from_storage' ) ? (string) round( paintops_area_from_storage( $po_cc_raw ), 2 ) : '' );
            echo '<label style="display:inline-flex;align-items:center;gap:6px;margin:0 14px 6px 0;font-weight:normal;">' . '<input type="number" step="any" min="0" name="cat_class_rate[' . esc_attr( (string) $row_index ) . '][' . esc_attr( (string) (int) $po_class_id ) . ']" value="' . esc_attr( $po_cc_val ) . '" placeholder="not set" style="width:110px;">' . '<span>' . esc_html( (string) $po_class_label ) . '</span></label>';
        }
        echo '<p class="description">Only where this category and a classification together run at their own pace (a new construction job in this category, say). Blank means the classification\'s own figure under Job Classifications, if set, else this category\'s figure above. The Rates page fills these in too.</p>';
        echo '</td></tr>';
        echo '</table>';
        echo '<div class="paintops-settings-info"><strong>Supply field hints:</strong> example descriptions shown in grey while you write a Quote, Estimate or Bid. Choose "Click to Itemize Expenses" to see the labor and supply fields. The examples are not saved unless you replace them with your own words. The separate "Show itemized price breakdown to the customer?" option controls what the customer sees.</div>';
        echo '<table class="form-table" role="presentation" style="margin-top:0;">';
        echo '<tr><th scope="row">Supply field hints</th><td>';
        for ($h = 0; $h < 5; $h++) {
            echo wp_kses( '<input type="text" name="cat_supply_hint_' . ($h + 1) . '[]" value="' . esc_attr( $hints[$h] ?? '' ) . '" placeholder="Supply hint ' . ($h + 1) . '" style="width:19%;margin:0 1% 4px 0;">', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '<p class="description">Hint 1 &rarr; the "[1] Total Labor Description" field. Hints 2-5 &rarr; the four "Supply Description" fields.</p></td></tr>';
        echo '</table>';
        echo '<table class="form-table" role="presentation" style="margin-top:0;">';
        // Resource tip title/content fields removed 2026-07-22 (feature
        // retired entirely, Mike: admin clutter; render side removed in
        // 1.0.152/1.0.153). The resource_title/resource_links keys survive
        // in the data model as empty strings only.
        echo '</table>';
        echo '</details>';
        echo '</fieldset>';
        $row_index++;
    }
    echo '<h3>Add a Category</h3>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row"><label for="new_cat_name">Name</label></th><td><input type="text" id="new_cat_name" name="new_cat_name" class="regular-text"></td></tr>';
    echo '<tr><th scope="row"><label for="new_cat_standards">Our Standards</label></th><td><textarea id="new_cat_standards" name="new_cat_standards" rows="3" style="width:100%;"></textarea></td></tr>';
    echo '</table>';
    echo '<p class="description">New categories start without a calculator or resource tips. Save first, then edit the new category above to fill those in.</p>';
    echo '<p><button type="submit" name="paintops_save_categories" value="1" class="button button-primary">Save Job Categories</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Job Classifications editor.
    $classifications = paintops_job_classifications();
    echo wp_kses( '<details class="paintops-settings-section"><summary>Job Classifications' . paintops_settings_summary_right( esc_html( (string) count( $classifications ) ) . ' classifications' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">A second, independent label from Job Category above, this describes the nature of how the job came about (routine repaint, new construction, a referral channel, storm/insurance work, etc.), used to break down profit by classification on the Profits page.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_job_classifications_action' );
    echo '<div class="paintops-settings-info"><strong>Where this shows up:</strong> as the "Job Classification" dropdown on the New Job/Quote form, and as the row label on the Profit By Job Classification report (Profits page) once a job with that classification has financials.</div>';
    $po_class_rates = ( function_exists( 'paintops_production_rate_overrides' ) ? paintops_production_rate_overrides()['class'] : [] );
    $po_class_unit = ( function_exists( 'paintops_area_unit_label' ) ? paintops_area_unit_label() : 'sq ft' );
    foreach ( $classifications as $id => $label ) {
        $po_class_raw = (float) ($po_class_rates[(int) $id] ?? 0);
        $po_class_val = ( $po_class_raw > 0 && function_exists( 'paintops_area_from_storage' ) ? (string) round( paintops_area_from_storage( $po_class_raw ), 2 ) : '' );
        echo '<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;">';
        echo '<input type="hidden" name="class_id[]" value="' . esc_attr( (string) $id ) . '">';
        echo '<input type="text" name="class_label[]" class="regular-text" value="' . esc_attr( $label ) . '">';
        // Production rate per classification (1.2.083): blank means the
        // category or business figure applies.
        echo '<label style="font-weight:normal;display:inline-flex;align-items:center;gap:6px;"><span class="description">Production rate</span><input type="number" step="any" min="0" name="class_production_rate[' . esc_attr( (string) $id ) . ']" value="' . esc_attr( $po_class_val ) . '" placeholder="not set" style="width:110px;"><span class="description">' . esc_html( $po_class_unit ) . '/painter/day</span></label>';
        echo '<label style="font-weight:normal;"><input type="checkbox" name="class_delete[' . esc_attr( (string) $id ) . ']" value="1"> Delete</label>';
        echo '</div>';
    }
    echo '<p class="description">A production rate here is for jobs of that classification whatever their category (new construction and a realtor turnover run at different paces). It sits above the category figure and below a figure set for a category and classification together. The Rates page can fill these in from your finished jobs.</p>';
    echo '<p><label for="new_class_label"><strong>Add a Classification:</strong></label> <input type="text" id="new_class_label" name="new_class_label" class="regular-text"></p>';
    echo '<p><button type="submit" name="paintops_save_job_classifications" value="1" class="button button-primary">Save Job Classifications</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Exclusions library, named to match the customer/staff-facing
    // "Exclusions" label (see paintops_render_quote_body_fragment() in
    // customer-payments.php). Internal function/option names still say
    // "scope" (paintops_scope_terms(), scope_notes column, etc.),
    // renaming those touches many call sites for no user-visible
    // benefit, so only the displayed text changed here.
    $scope_terms = paintops_scope_terms();
    $situational_clauses = paintops_scope_situational_clauses();
    echo wp_kses( '<details class="paintops-settings-section"><summary>Exclusions Library' . paintops_settings_summary_right( esc_html( (string) count( $scope_terms ) ) . ' terms, ' . esc_html( (string) count( $situational_clauses ) ) . ' clauses' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">Helps you explain what is not included in the Quote, Estimate or Bid. For example, "caulk baseboards" might sound like caulking all the way to the floor. Add a clear limit before the customer signs.</p>';
    echo '<h3>Scanned Terms</h3>';
    echo '<p class="description">While typing the quote wording, any of these words/phrases found will show a one-click suggestion to add its disclaimer to Exclusions.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_scope_terms_action' );
    foreach ( $scope_terms as $id => $term ) {
        $term_display = ( ($term['term'] ?? '') !== '' ? $term['term'] : '(untitled term)' );
        echo '<details class="paintops-settings-entry"><summary>' . esc_html( $term_display ) . '</summary><div class="paintops-settings-entry-body">';
        echo '<input type="hidden" name="term_id[]" value="' . esc_attr( (string) $id ) . '">';
        echo '<table class="form-table" role="presentation" style="margin:0;">';
        echo '<tr><th scope="row" style="width:140px;">Term</th><td><input type="text" name="term_word[]" class="regular-text" value="' . esc_attr( $term['term'] ?? '' ) . '"><p class="description">Matched against the quote wording as it\'s typed on the New/Edit Quote screen (not case-sensitive).</p></td></tr>';
        echo '<tr><th scope="row">Disclaimer</th><td><textarea name="term_disclaimer[]" rows="2" style="width:100%;max-width:700px;">' . esc_textarea( $term['disclaimer'] ?? '' ) . '</textarea><p class="description">Added to the document\'s Exclusions section with one click when the Term above is spotted. This is the wording the customer sees on the document.</p></td></tr>';
        echo '<tr><th scope="row">Delete</th><td><label><input type="checkbox" name="term_delete[' . esc_attr( (string) $id ) . ']" value="1"> Delete this term</label></td></tr>';
        echo '</table>';
        echo '</div></details>';
    }
    echo '<h4>Add a Term</h4>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row" style="width:140px;"><label for="new_term_word">Term</label></th><td><input type="text" id="new_term_word" name="new_term_word" class="regular-text"></td></tr>';
    echo '<tr><th scope="row"><label for="new_term_disclaimer">Disclaimer</label></th><td><textarea id="new_term_disclaimer" name="new_term_disclaimer" rows="2" style="width:100%;max-width:700px;"></textarea></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_scope_terms" value="1" class="button button-primary">Save Terms</button></p>';
    echo '</form>';
    echo '<h3>Situational Clauses</h3>';
    echo '<p class="description">Shown as a checklist in the document builder regardless of what\'s typed. Check "Default on" for any clause you always want pre-filled into Exclusions on new documents.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_scope_situational_action' );
    foreach ( $situational_clauses as $id => $clause ) {
        $clause_display = ( ($clause['label'] ?? '') !== '' ? $clause['label'] : '(untitled clause)' );
        $default_meta = ( !empty( $clause['default_on'] ) ? ' <span class="paintops-settings-entry-meta">Default on</span>' : '' );
        echo wp_kses( '<details class="paintops-settings-entry"><summary>' . esc_html( $clause_display ) . $default_meta . '</summary><div class="paintops-settings-entry-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '<input type="hidden" name="sit_id[]" value="' . esc_attr( (string) $id ) . '">';
        echo '<table class="form-table" role="presentation" style="margin:0;">';
        echo '<tr><th scope="row" style="width:140px;">Label</th><td><input type="text" name="sit_label[]" class="regular-text" value="' . esc_attr( $clause['label'] ?? '' ) . '"><p class="description">The name shown on its checkbox in the Exclusions checklist on the New/Edit Quote screen.</p></td></tr>';
        echo '<tr><th scope="row">Disclaimer</th><td><textarea name="sit_disclaimer[]" rows="2" style="width:100%;max-width:700px;">' . esc_textarea( $clause['disclaimer'] ?? '' ) . '</textarea><p class="description">Added to the document\'s Exclusions section when this checkbox is checked. This is the wording the customer sees on the document.</p></td></tr>';
        echo '<tr><th scope="row">Default on</th><td><label><input type="checkbox" name="sit_default[' . esc_attr( (string) $id ) . ']" value="1"' . (( !empty( $clause['default_on'] ) ? ' checked' : '' )) . '> Pre-fill this clause into every new quote</label></td></tr>';
        echo '<tr><th scope="row">Delete</th><td><label><input type="checkbox" name="sit_delete[' . esc_attr( (string) $id ) . ']" value="1"> Delete this clause</label></td></tr>';
        echo '</table>';
        echo '</div></details>';
    }
    echo '<h4>Add a Clause</h4>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row" style="width:140px;"><label for="new_sit_label">Label</label></th><td><input type="text" id="new_sit_label" name="new_sit_label" class="regular-text"></td></tr>';
    echo '<tr><th scope="row"><label for="new_sit_disclaimer">Disclaimer</label></th><td><textarea id="new_sit_disclaimer" name="new_sit_disclaimer" rows="2" style="width:100%;max-width:700px;"></textarea></td></tr>';
    echo '<tr><th scope="row">Default on</th><td><label><input type="checkbox" name="new_sit_default" value="1"> Pre-fill this clause into every new quote</label></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_scope_situational" value="1" class="button button-primary">Save Situational Clauses</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Price List (reference sheet).
    $price_list = paintops_price_list();
    $price_units = paintops_price_list_units();
    echo wp_kses( '<details class="paintops-settings-section"><summary>Price List' . paintops_settings_summary_right( esc_html( (string) count( $price_list ) ) . ' items' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">Starting prices for common painting work. These are rough US averages, not prices calculated for your business. Adjust them for your own market. Open the list from the document builder.</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_price_list_action' );
    foreach ( $price_list as $id => $item ) {
        echo '<fieldset style="border:1px solid #ccd0d4;border-radius:4px;padding:12px 16px;margin-bottom:10px;background:#fff;color:#3c434a;">';
        echo '<input type="hidden" name="price_id[]" value="' . esc_attr( (string) $id ) . '">';
        echo '<table class="form-table" role="presentation" style="margin:0;">';
        echo '<tr><th scope="row" style="width:140px;">Label</th><td><input type="text" name="price_label[]" class="regular-text" value="' . esc_attr( $item['label'] ?? '' ) . '"><p class="description">The row name shown in the Price List popup on the New/Edit Quote screen.</p></td></tr>';
        echo '<tr><th scope="row">Unit</th><td><select name="price_unit[]">';
        foreach ( $price_units as $unit_key => $unit_label ) {
            echo '<option value="' . esc_attr( $unit_key ) . '"' . selected( $item['unit'] ?? 'flat', $unit_key, false ) . '>' . esc_html( $unit_label ) . '</option>';
        }
        echo '</select><p class="description">How the Price (' . esc_html( paintops_currency_symbol() ) . ') below is labeled next to it (per linear ft, per sq ft, or a flat price).</p></td></tr>';
        echo '<tr><th scope="row">Price (' . esc_html( paintops_currency_symbol() ) . ')</th><td><input type="number" step="0.01" min="0" name="price_amount[]" value="' . esc_attr( (string) ($item['price'] ?? 0) ) . '"><p class="description">Reference only, not used in any calculation. It\'s just what shows next to the label in the popup.</p></td></tr>';
        echo '<tr><th scope="row">Note</th><td><input type="text" name="price_note[]" class="regular-text" value="' . esc_attr( $item['note'] ?? '' ) . '" placeholder="e.g. published range this was drawn from"><p class="description">Optional. Shown in its own "Note" column next to the price in the popup, e.g. a source or a range.</p></td></tr>';
        echo '<tr><th scope="row">Delete</th><td><label><input type="checkbox" name="price_delete[' . esc_attr( (string) $id ) . ']" value="1"> Delete this item</label></td></tr>';
        echo '</table>';
        echo '</fieldset>';
    }
    echo '<h4>Add an Item</h4>';
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row" style="width:140px;"><label for="new_price_label">Label</label></th><td><input type="text" id="new_price_label" name="new_price_label" class="regular-text"></td></tr>';
    echo '<tr><th scope="row">Unit</th><td><select id="new_price_unit" name="new_price_unit">';
    foreach ( $price_units as $unit_key => $unit_label ) {
        echo '<option value="' . esc_attr( $unit_key ) . '">' . esc_html( $unit_label ) . '</option>';
    }
    echo '</select></td></tr>';
    echo '<tr><th scope="row"><label for="new_price_amount">Price (' . esc_html( paintops_currency_symbol() ) . ')</label></th><td><input type="number" step="0.01" min="0" id="new_price_amount" name="new_price_amount"></td></tr>';
    echo '<tr><th scope="row"><label for="new_price_note">Note</label></th><td><input type="text" id="new_price_note" name="new_price_note" class="regular-text"></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_price_list" value="1" class="button button-primary">Save Price List</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Reusable Documents, standing PDFs (insurance cert, contract
    // terms, etc.) offered as one-click attachments on the Email This
    // Quote form (estimates.php), instead of digging up and re-attaching
    // the same file by hand on every quote.
    $documents = paintops_documents_library();
    echo wp_kses( '<details class="paintops-settings-section"><summary>Reusable Documents' . paintops_settings_summary_right( esc_html( (string) count( $documents ) ) . ' documents' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">Upload standing paperwork once (insurance certificate, standard contract terms, W-9, etc.) and it shows up as a one-click checkbox to attach on the Email This Quote form. No more digging up and re-attaching the same file by hand every time.</p>';
    if ( !empty( $documents ) ) {
        echo '<form method="post">';
        paintops_nonce_field( 'paintops_save_documents_action' );
        foreach ( $documents as $id => $doc ) {
            $doc_label = ( ($doc['label'] ?? '') !== '' ? $doc['label'] : '(untitled document)' );
            echo '<div style="display:flex;align-items:center;gap:10px;border:1px solid #ccd0d4;border-radius:4px;padding:10px 14px;margin-bottom:8px;background:#fff;color:#3c434a;">';
            echo '<input type="hidden" name="doc_id[]" value="' . esc_attr( (string) $id ) . '">';
            echo '<input type="text" name="doc_label[]" class="regular-text" value="' . esc_attr( $doc_label ) . '" style="flex:1;">';
            if ( !empty( $doc['url'] ) ) {
                echo '<a href="' . esc_url( $doc['url'] ) . '" target="_blank" rel="noopener noreferrer" class="button button-secondary">View</a>';
            }
            echo '<label style="font-weight:normal;white-space:nowrap;"><input type="checkbox" name="doc_delete[' . esc_attr( (string) $id ) . ']" value="1"> Delete</label>';
            echo '</div>';
        }
        echo '<p><button type="submit" name="paintops_save_documents" value="1" class="button button-primary">Save Documents</button></p>';
        echo '</form>';
    } else {
        echo '<p class="description">No documents uploaded yet.</p>';
    }
    echo '<h4>Upload a Document</h4>';
    echo '<form method="post" enctype="multipart/form-data">';
    paintops_nonce_field( 'paintops_upload_document_action' );
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row" style="width:140px;"><label for="new_doc_label">Label</label></th><td><input type="text" id="new_doc_label" name="new_doc_label" class="regular-text" placeholder="e.g. Certificate of Insurance"></td></tr>';
    echo '<tr><th scope="row"><label for="new_doc_file">File</label></th><td><input type="file" id="new_doc_file" name="new_doc_file"></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_upload_document" value="1" class="button button-primary">Upload Document</button></p>';
    echo '</form>';
    echo '</div></details>';
    // Follow-Up Templates, the email subject/body and SMS text used
    // when nudging a customer who hasn't accepted a quote yet. Kept
    // editable here so Mike can tune the wording without a code change.
    $followup = paintops_followup_template();
    echo wp_kses( '<details class="paintops-settings-section"><summary>Follow-Up Templates' . paintops_settings_summary_right( '' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">Used by the &ldquo;Send Follow-Up&rdquo; email and text actions on stale quotes. Placeholders: <code>{customer_name}</code>, <code>{business_name}</code>, <code>{quote_link}</code>, <code>{document}</code> (quote, estimate or bid, whichever was sent).</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_followup_template_action' );
    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row"><label for="followup_email_subject">Email subject</label></th><td><input type="text" id="followup_email_subject" name="followup_email_subject" class="regular-text" value="' . esc_attr( $followup['email_subject'] ) . '"></td></tr>';
    echo '<tr><th scope="row"><label for="followup_email_body">Email body</label></th><td><textarea id="followup_email_body" name="followup_email_body" rows="8" class="large-text">' . esc_textarea( $followup['email_body'] ) . '</textarea></td></tr>';
    echo '<tr><th scope="row"><label for="followup_sms_body">Text message</label></th><td><textarea id="followup_sms_body" name="followup_sms_body" rows="3" class="large-text">' . esc_textarea( $followup['sms_body'] ) . '</textarea></td></tr>';
    echo '</table>';
    echo '<p><button type="submit" name="paintops_save_followup_template" value="1" class="button button-primary">Save Follow-Up Template</button></p>';
    echo '</form>';
    echo '</div></details>';
    // --- Your Data: the export, on every plan (audit 2026-10-26, decision 21a) ---
    // The export handler (backup-export.php, paintops_maybe_export_data on
    // wp_loaded) has always shipped in Free, but the only link to it was on
    // the app's Business page, which is Pro. It is their data: the download
    // lives here too, where a Free owner can reach it (Mike 2026-10-28:
    // "in the backend business settings looks good for this").
    $po_export_url = wp_nonce_url( add_query_arg( [
        'paintops_data_export' => 1,
    ], remove_query_arg( ['paintops_data_export', '_wpnonce'] ) ), 'paintops_data_export' );
    $po_backup_help = ( function_exists( 'paintops_backup_help_url' ) ? paintops_backup_help_url() : 'https://paintclarity.com/backing-up-your-paintclarity-data/' );
    echo wp_kses( '<details class="paintops-settings-section" id="paintops-your-data"><summary>' . 'Your Data' . paintops_settings_summary_right() . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">' . 'A ZIP of spreadsheet (CSV) files, one per table (jobs, customers, payments, expenses, worker hours, vehicle log, invoices and more) plus your settings. Handy for your accountant, a spare off-site copy, or moving to a new site. Free on every plan.' . '</p>';
    echo '<p style="margin:12px 0 4px;"><a class="button button-primary" href="' . esc_url( $po_export_url ) . '"><span class="dashicons dashicons-download" aria-hidden="true" style="vertical-align:middle;"></span> ' . 'Download PaintClarity Data (.zip)' . '</a></p>';
    echo '<p class="description" style="margin-top:6px;">' . 'Records only. This does not include your photo or receipt image files; they live in a private folder under your WordPress uploads (wp-content/uploads/paintops-private). A complete, restorable copy needs your database and those files, which is what a WordPress site-backup plugin does.' . ' <a href="' . esc_url( $po_backup_help ) . '" target="_blank" rel="noopener noreferrer">' . 'PaintClarity backup guide' . '</a></p>';
    echo '<p class="description" style="margin-top:14px;">' . 'Bringing a customer list in from another system?' . ' <a href="' . esc_url( admin_url( 'admin.php?page=paintops-settings' ) ) . '">' . 'Settings, Import Customers' . '</a></p>';
    echo '</div></details>';
    echo '</div>';
}

function paintops_render_workers_page() : void {
    if ( !current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to manage PaintClarity workers.', 'paintops' ) );
    }
    // --- Save: Time Clock + Team Login Duration (moved here from the
    // Business/Settings pages 2026-07-22, Mike's call: both are settings
    // ABOUT the team, so they live with the team) ---
    if ( isset( $_POST['paintops_save_timeclock'] ) && check_admin_referer( 'paintops_save_timeclock_action' ) ) {
        update_option( 'paintops_timeclock_enabled', ( !empty( $_POST['paintops_timeclock_enabled'] ) ? '1' : '0' ) );
        echo '<div class="notice notice-success"><p>Time Clock setting saved.</p></div>';
    }
    if ( isset( $_POST['paintops_save_login_duration'] ) && check_admin_referer( 'paintops_save_login_duration_action' ) ) {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        $login_days_input = (int) ($_POST['paintops_login_duration_days'] ?? 30);
        if ( !in_array( $login_days_input, paintops_login_duration_choices(), true ) ) {
            $login_days_input = 30;
        }
        update_option( 'paintops_login_duration_days', (string) $login_days_input );
        echo '<div class="notice notice-success"><p>Login duration saved. It applies to each team member the next time they log in.</p></div>';
    }
    $role_slug = paintops_worker_role_slug();
    // App invite (2026-07-21, Mike's onboarding request): per-row nonce
    // link, same GET-action pattern as the vehicle rows. Generates a
    // fresh one-time set-password key each click, so re-sending is the
    // fix for an expired link.
    if ( isset( $_GET['paintops_invite'] ) ) {
        $invite_uid = (int) $_GET['paintops_invite'];
        if ( $invite_uid > 0 && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'paintops_invite_' . $invite_uid ) ) {
            $invite = paintops_send_worker_invite( $invite_uid );
            if ( is_wp_error( $invite ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html( $invite->get_error_message() ) . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>Invite emailed to <strong>' . esc_html( $invite['email'] ) . '</strong> with a one-time set-password link and the app address.</p>';
                echo '<p style="margin-bottom:4px;">Prefer to text it? Copy this (the link inside works once and expires in 24 hours):</p>';
                echo wp_kses( '<textarea readonly onclick="this.select()" style="width:100%;max-width:640px;font-size:12px;" rows="3">' . esc_textarea( $invite['sms'] ) . '</textarea></div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
        } else {
            echo '<div class="notice notice-error"><p>That invite link is invalid or expired, please try again from the row below.</p></div>';
        }
    }
    // One-step "Add a new Painter/Helper" (2026-07-21, Mike's flow
    // review): creates the account WITH the role already attached and
    // sends ONLY the app invite. Creating users programmatically sends
    // no WordPress notification email, so the painter gets exactly one
    // message instead of the old double set-your-password pair (WP's
    // new-user email at creation + the invite later).
    if ( isset( $_POST['paintops_add_worker'] ) && check_admin_referer( 'paintops_add_worker_action' ) ) {
        $nw_name = sanitize_text_field( wp_unslash( $_POST['new_worker_name'] ?? '' ) );
        $nw_email = sanitize_email( wp_unslash( $_POST['new_worker_email'] ?? '' ) );
        $nw_phone = sanitize_text_field( wp_unslash( $_POST['new_worker_phone'] ?? '' ) );
        $nw_lang = sanitize_text_field( wp_unslash( $_POST['new_worker_language'] ?? '' ) );
        if ( $nw_name === '' || !is_email( $nw_email ) ) {
            echo '<div class="notice notice-error"><p>A name and a valid email address are both required.</p></div>';
        } elseif ( email_exists( $nw_email ) ) {
            echo '<div class="notice notice-error"><p>A user with that email already exists. Search for them below, tick Painter/Helper, Save, then use their Send app invite link.</p></div>';
        } else {
            // Username from the email's local part (their most memorable
            // handle), uniquified; falls back to the squashed name.
            $nw_base = sanitize_user( strtolower( (string) current( explode( '@', $nw_email ) ) ), true );
            if ( $nw_base === '' ) {
                $nw_base = sanitize_user( strtolower( str_replace( ' ', '', $nw_name ) ), true );
            }
            if ( $nw_base === '' ) {
                $nw_base = 'painter';
            }
            $nw_login = $nw_base;
            $nw_n = 1;
            while ( username_exists( $nw_login ) ) {
                $nw_login = $nw_base . $nw_n;
                $nw_n++;
            }
            // Deliberate, admin-initiated account creation: PaintClarity is a team app and the site owner (manage_options, checked at the top of this function) creates accounts for their own painters here, behind the paintops_add_worker_action nonce above. The account gets the plugin's limited paintops_worker role, a random 24-char password the admin never sees, and access only via the emailed one-time set-password link, no self-registration, no login handling of our own (core wp_signon/cookies untouched).
            $nw_uid = wp_insert_user( [
                'user_login'   => $nw_login,
                'user_email'   => $nw_email,
                'user_pass'    => wp_generate_password( 24 ),
                'display_name' => $nw_name,
                'first_name'   => (string) current( explode( ' ', $nw_name ) ),
                'role'         => $role_slug,
            ] );
            if ( is_wp_error( $nw_uid ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html( $nw_uid->get_error_message() ) . '</p></div>';
            } else {
                if ( $nw_phone !== '' ) {
                    update_user_meta( (int) $nw_uid, 'paintops_worker_phone', $nw_phone );
                }
                // Language before the invite, so the invite goes out in it.
                if ( $nw_lang !== '' && function_exists( 'paintops_set_user_language' ) ) {
                    paintops_set_user_language( (int) $nw_uid, $nw_lang );
                }
                $invite = paintops_send_worker_invite( (int) $nw_uid );
                if ( is_wp_error( $invite ) ) {
                    echo '<div class="notice notice-warning"><p>' . esc_html( $nw_name ) . ' was created as a Painter/Helper (username <code>' . esc_html( $nw_login ) . '</code>), but the invite email failed: ' . esc_html( $invite->get_error_message() ) . ' Use their Send app invite link below to retry.</p></div>';
                } else {
                    echo '<div class="notice notice-success"><p><strong>' . esc_html( $nw_name ) . '</strong> was added as a Painter/Helper (username <code>' . esc_html( $nw_login ) . '</code>) and the app invite was emailed to <strong>' . esc_html( $invite['email'] ) . '</strong>.</p>';
                    echo '<p style="margin-bottom:4px;">Prefer to text it? Copy this (the link inside works once and expires in 24 hours):</p>';
                    echo wp_kses( '<textarea readonly onclick="this.select()" style="width:100%;max-width:640px;font-size:12px;" rows="3">' . esc_textarea( $invite['sms'] ) . '</textarea></div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                }
            }
        }
    }
    // Crew CRUD (v1.0.105), handled before any output so the crew list
    // below reflects the change immediately. Same admin-only gate as the
    // rest of this page.
    if ( isset( $_POST['paintops_save_crew'] ) && check_admin_referer( 'paintops_crew_action' ) && (!function_exists( 'paintops_once_check' ) || paintops_once_check()) ) {
        // a resent form made a second crew (2026-10-26)
        global $wpdb;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
        $crew_id = (int) ($_POST['crew_id'] ?? 0);
        $crew_name = sanitize_text_field( wp_unslash( $_POST['crew_name'] ?? '' ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- paintops_sanitize_crew_color() reduces the value to a known safe palette value
        $crew_color = paintops_sanitize_crew_color( (string) ($_POST['crew_color'] ?? '') );
        $crew_members = array_values( array_unique( array_filter( array_map( 'intval', (array) ($_POST['crew_members'] ?? []) ) ) ) );
        $crew_member_str = ( $crew_members ? '#' . implode( '##', $crew_members ) . '#' : '' );
        $crew_active = ( !empty( $_POST['crew_active'] ) ? 1 : 0 );
        if ( $crew_name !== '' ) {
            $crew_data = [
                'name'       => $crew_name,
                'color'      => $crew_color,
                'member_ids' => $crew_member_str,
                'active'     => $crew_active,
            ];
            $crew_formats = [
                '%s',
                '%s',
                '%s',
                '%d'
            ];
            if ( $crew_id > 0 ) {
                $wpdb->update(
                    paintops_table( 'crews' ),
                    $crew_data,
                    [
                        'id' => $crew_id,
                    ],
                    $crew_formats,
                    ['%d']
                );
            } else {
                $wpdb->insert( paintops_table( 'crews' ), $crew_data, $crew_formats );
            }
            echo '<div class="notice notice-success"><p>Crew saved.</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>Give the crew a name.</p></div>';
        }
    }
    if ( isset( $_POST['paintops_delete_crew'] ) && check_admin_referer( 'paintops_crew_action' ) ) {
        global $wpdb;
        $del_id = (int) $_POST['paintops_delete_crew'];
        if ( $del_id > 0 ) {
            $wpdb->delete( paintops_table( 'crews' ), [
                'id' => $del_id,
            ], ['%d'] );
            // Un-stamp jobs that referenced it; their workers are untouched
            // (reqWorkers is the source of truth, the crew was only a label).
            $wpdb->update(
                paintops_table( 'jobs' ),
                [
                    'crew_id'    => 0,
                    'updated_on' => paintops_db_now(),
                ],
                [
                    'crew_id' => $del_id,
                ],
                ['%d', '%s'],
                ['%d']
            );
            echo '<div class="notice notice-success"><p>Crew deleted. Jobs kept their assigned workers.</p></div>';
        }
    }
    if ( isset( $_POST['paintops_save_workers'] ) && check_admin_referer( 'paintops_save_workers_action' ) ) {
        $selected_ids = array_map( 'intval', (array) ($_POST['worker_role'] ?? []) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized or cast where consumed
        $rates = (array) ($_POST['worker_rate'] ?? []);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized or cast where consumed
        $phones = (array) ($_POST['worker_phone'] ?? []);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized or cast where consumed
        $nicknames = (array) ($_POST['worker_nickname'] ?? []);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized
        $languages = (array) ($_POST['worker_language'] ?? []);
        // One checkbox list per permission, e.g. worker_perm['view_financials'][] = uid
        //, mirrors the worker_role[] pattern above, so a permission is "on"
        // for a user only if their ID appears in that permission's submitted list.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized or cast where consumed
        $submitted_perms = (array) ($_POST['worker_perm'] ?? []);
        // Only reconcile the role for users that were actually rendered in
        // THIS submission (worker_known_id[], one hidden input per row
        // below), on a site with a lot of users, the table below only
        // ever shows current Painters/Helpers plus whoever a search
        // matched, never every user. If we instead looped every user on
        // the site (like this used to), submitting a filtered/searched
        // view would read as "nobody else has the role" and silently
        // strip Painter/Helper from everyone who just wasn't on screen.
        $known_ids = array_map( 'intval', (array) ($_POST['worker_known_id'] ?? []) );
        foreach ( $known_ids as $uid ) {
            $user = new WP_User($uid);
            if ( !$user->exists() ) {
                continue;
            }
            $has_role = in_array( $role_slug, (array) $user->roles, true );
            $should_have_role = in_array( $uid, $selected_ids, true );
            if ( $should_have_role && !$has_role ) {
                $user->add_role( $role_slug );
            } elseif ( !$should_have_role && $has_role ) {
                $user->remove_role( $role_slug );
            }
            $rate = ( isset( $rates[$uid] ) ? max( 0.0, (float) $rates[$uid] ) : 0.0 );
            update_user_meta( $uid, 'paintops_hourly_rate', $rate );
            // Paid as a subcontractor (feeds the 1099 vendor rollup).
            // Reconciled ONLY when the column was on screen: the column
            // is premium-build-only, so without this guard saving the
            // roster on a free build would quietly clear a flag the
            // owner set on a Pro build, and they would never see it go.
            if ( !empty( $_POST['worker_sub_column'] ) ) {
                $is_sub = in_array( $uid, array_map( 'intval', (array) ($_POST['worker_subcontractor'] ?? []) ), true );
                update_user_meta( $uid, 'paintops_is_subcontractor', ( $is_sub ? '1' : '0' ) );
            }
            // Opt-in contact number for on-the-job communication. Stored as
            // free text (sanitized) so any local/international format works;
            // the tel:/sms: links derive their own digits at render time.
            $phone = ( isset( $phones[$uid] ) ? sanitize_text_field( wp_unslash( $phones[$uid] ) ) : '' );
            update_user_meta( $uid, 'paintops_worker_phone', $phone );
            // Short display nickname used on the job list in place of the
            // WP username. Free text, kept short.
            $nickname = ( isset( $nicknames[$uid] ) ? sanitize_text_field( wp_unslash( $nicknames[$uid] ) ) : '' );
            update_user_meta( $uid, 'paintops_worker_nickname', $nickname );
            // The language this person sees the app in (1.2.083): a
            // registry locale or '' for the site's language, in the
            // plugin's own meta (see includes/languages.php), never
            // WordPress's profile language. Written only when it changed,
            // so saving the roster leaves untouched rows untouched.
            if ( function_exists( 'paintops_set_user_language' ) ) {
                $po_lang = ( isset( $languages[$uid] ) && is_string( $languages[$uid] ) ? sanitize_text_field( wp_unslash( $languages[$uid] ) ) : '' );
                if ( $po_lang !== paintops_user_language( $uid ) ) {
                    paintops_set_user_language( $uid, $po_lang );
                }
            }
            foreach ( array_keys( paintops_worker_permissions() ) as $perm_key ) {
                $perm_ids = array_map( 'intval', (array) ($submitted_perms[$perm_key] ?? []) );
                $has_perm = in_array( $uid, $perm_ids, true );
                update_user_meta( $uid, paintops_worker_permission_meta_key( $perm_key ), ( $has_perm ? '1' : '0' ) );
            }
        }
        echo '<div class="notice notice-success"><p>Painters/Helpers saved.</p></div>';
    }
    // Search, by name/username/email, on a site with a lot of users,
    // always loading get_users() with no filter (the old behavior) would
    // mean loading and rendering every single WP user on every page
    // load, which doesn't scale and isn't useful anyway (you came here to
    // manage a short list of workers, not browse your whole user base).
    // Default view: just your current Painters/Helpers (already a short,
    // relevant list). Searching looks across ALL users so you can find
    // and add someone new, capped at $search_limit results.
    $search_term = ( isset( $_GET['worker_search'] ) ? sanitize_text_field( wp_unslash( $_GET['worker_search'] ) ) : '' );
    $search_limit = 50;
    $result_note = '';
    if ( $search_term !== '' ) {
        $found_users = get_users( [
            'search'         => '*' . $search_term . '*',
            'search_columns' => ['user_login', 'user_email', 'display_name'],
            'orderby'        => 'display_name',
            'number'         => $search_limit,
        ] );
        $result_note = ( count( $found_users ) >= $search_limit ? 'Showing the first ' . $search_limit . ' matches. Try a more specific search if you don\'t see who you\'re looking for.' : count( $found_users ) . ' match' . (( count( $found_users ) === 1 ? '' : 'es' )) . ' found.' );
    } else {
        // Current Painters/Helpers, plus Administrators, very common,
        // especially for a one-person shop, for the site's own admin to
        // also be the one out on jobs. Without this they'd never show up
        // here unless they searched for themselves. Administrator count
        // is realistically always small (unlike the full user base), so
        // this stays safe on a large site.
        $found_users = get_users( [
            'role__in' => [$role_slug, 'administrator'],
            'orderby'  => 'display_name',
        ] );
    }
    echo '<div class="wrap paintops-admin-wrap">';
    echo '<h1>Painters/Helpers</h1>';
    // Accordion sections (Mike 2026-07-23: "That page has grown"), the
    // same shared look as the Settings and Business admin screens. This
    // supersedes the 2026-07-22 "plain sections, no accordion" call for
    // Time Clock / Login Duration below, the page simply got too long
    // since (roster, add flows, crews, and two settings groups). The
    // Team Roster starts open, it's the daily check; any other section
    // whose form just POSTed opens too, so the saved result (or the
    // search box's Clear button) is on screen instead of hidden behind
    // a collapsed summary. EVERY section starts collapsed (Mike's
    // follow-up: the roster too), the Quick Guide lives inside Team
    // Roster below the table.
    paintops_echo_settings_accordion_styles();
    $acc_roster_open = isset( $_POST['paintops_save_workers'] ) || $search_term !== '';
    $acc_add_open = isset( $_POST['paintops_add_worker'] ) || $search_term !== '';
    $acc_crews_open = isset( $_POST['paintops_save_crew'] ) || isset( $_POST['paintops_delete_crew'] );
    $acc_tc_open = isset( $_POST['paintops_save_timeclock'] );
    $acc_login_open = isset( $_POST['paintops_save_login_duration'] );
    echo wp_kses( '<details class="paintops-settings-section"' . (( $acc_roster_open ? ' open' : '' )) . '><summary>Team Roster' . paintops_settings_summary_right( esc_html( (string) count( $found_users ) ) . ' shown' ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    if ( $search_term === '' ) {
        echo '<p class="description">Showing your current Painters/Helpers and site Administrators (check the box for yourself here if you also work jobs). Use Option A or B below to find and add anyone else.</p>';
    } elseif ( $result_note !== '' ) {
        echo wp_kses( '<p class="description">' . $result_note . '</p>', paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_workers_action' );
    if ( function_exists( 'paintops_pro_code_present' ) ) {
        echo '<input type="hidden" name="worker_sub_column" value="1">';
    }
    // Mobile scroll wrapper (2026-07-26).
    echo '<div style="overflow-x:auto;">';
    echo '<table class="widefat striped">';
    // The subcontractor column exists only where the report it feeds
    // exists, so a free build never shows a checkbox that does nothing.
    $po_sub_col = function_exists( 'paintops_pro_code_present' );
    echo '<thead><tr><th>Name</th><th>Nickname</th><th>Email</th><th>Painter/Helper</th><th>Hourly Rate (' . esc_html( paintops_currency_symbol() ) . ')</th>';
    if ( $po_sub_col ) {
        echo '<th>Paid as sub <span class="dashicons dashicons-editor-help" style="font-size:14px;width:14px;height:14px;vertical-align:text-top;color:#888;cursor:help;" title="Tick for someone you pay as a subcontractor rather than through payroll. Their logged hours then roll up as vendor spend on the 1099 report under Business. It changes nothing else about their account."></span></th>';
    }
    echo '<th>Phone (for job contact)</th><th>Language <span class="dashicons dashicons-editor-help" style="font-size:14px;width:14px;height:14px;vertical-align:text-top;color:#888;cursor:help;" title="The language this painter sees the app in: their jobs, hours, time clock, notes and photos, receipts and the emails the app sends them. Office screens and your own view are not affected. Site language means English on an English site."></span></th><th>Permissions</th></tr></thead>';
    echo '<tbody>';
    if ( empty( $found_users ) ) {
        echo '<tr><td colspan="' . (( $po_sub_col ? 8 : 7 )) . '">' . (( $search_term !== '' ? 'No matching users found.' : 'No Painters/Helpers yet. Use Option A or B below to add one.' )) . '</td></tr>';
    }
    $worker_permissions = paintops_worker_permissions();
    foreach ( $found_users as $user ) {
        $is_worker = in_array( $role_slug, (array) $user->roles, true );
        $rate = paintops_get_worker_hourly_rate( (int) $user->ID );
        // An Administrator already passes every one of these permission
        // checks unconditionally (paintops_user_can_manage() /
        // current_user_can('manage_options') is checked first and short-
        // circuits to true before the saved checkbox is ever consulted,
        // see paintops_user_can_view_financials()/paintops_user_can_create_job()/
        // paintops_user_can_create_quote()/paintops_user_can_manage_job_photos()/
        // paintops_user_can_add_job_receipt()). Showing live, toggleable
        // checkboxes for them would suggest unchecking one takes something
        // away, when it does nothing at all, so an admin row gets a plain
        // note instead, and never submits worker_perm[] entries for itself.
        $is_admin_user = in_array( 'administrator', (array) $user->roles, true );
        echo '<tr>';
        echo '<td>' . esc_html( $user->display_name ) . '</td>';
        $worker_nickname = paintops_get_worker_nickname( (int) $user->ID );
        echo '<td><input type="text" name="worker_nickname[' . esc_attr( (string) $user->ID ) . ']" value="' . esc_attr( $worker_nickname ) . '" placeholder="' . esc_attr( $user->display_name ) . '" style="width:120px;"></td>';
        echo '<td>' . esc_html( $user->user_email );
        $invite_url = wp_nonce_url( add_query_arg( 'paintops_invite', (int) $user->ID, admin_url( 'admin.php?page=paintops-workers' ) ), 'paintops_invite_' . (int) $user->ID );
        echo '<br><a href="' . esc_url( $invite_url ) . '" style="font-size:12px;white-space:nowrap;" title="Emails them a one-time set-password link, the app address, and Add to Home Screen steps. Tip: save the Painter/Helper checkbox first so the app shows them their jobs.">Send app invite</a>';
        echo '</td>';
        echo '<td><input type="hidden" name="worker_known_id[]" value="' . esc_attr( (string) $user->ID ) . '"><input type="checkbox" name="worker_role[]" value="' . esc_attr( (string) $user->ID ) . '"' . checked( $is_worker, true, false ) . '></td>';
        echo '<td><input type="text" name="worker_rate[' . esc_attr( (string) $user->ID ) . ']" value="' . esc_attr( ( $rate > 0 ? number_format(
            $rate,
            2,
            '.',
            ''
        ) : '' ) ) . '" placeholder="0.00" style="width:90px;"></td>';
        if ( $po_sub_col ) {
            $is_sub_user = paintops_worker_is_subcontractor( (int) $user->ID );
            echo '<td style="text-align:center;"><input type="checkbox" name="worker_subcontractor[]" value="' . esc_attr( (string) $user->ID ) . '"' . checked( $is_sub_user, true, false ) . '></td>';
        }
        $worker_phone = paintops_get_worker_phone( (int) $user->ID );
        echo '<td><input type="tel" name="worker_phone[' . esc_attr( (string) $user->ID ) . ']" value="' . esc_attr( $worker_phone ) . '" placeholder="(555) 555-5555" autocomplete="off" style="width:140px;"></td>';
        // Language (1.2.083): the registry in includes/languages.php; the
        // first option is the site's own language. An administrator's
        // row shows it too (they may also be a painter), but the switch
        // only applies to Painter/Helper accounts on the front end.
        $po_user_lang = ( function_exists( 'paintops_user_language' ) ? paintops_user_language( (int) $user->ID ) : '' );
        echo '<td><select name="worker_language[' . esc_attr( (string) $user->ID ) . ']" style="min-width:120px;">';
        echo '<option value=""' . selected( $po_user_lang, '', false ) . '>Site language</option>';
        if ( function_exists( 'paintops_languages' ) ) {
            foreach ( paintops_languages() as $po_lang_key => $po_lang ) {
                echo '<option value="' . esc_attr( (string) $po_lang_key ) . '"' . selected( $po_user_lang, (string) $po_lang_key, false ) . '>' . esc_html( (string) ($po_lang['label'] ?? $po_lang_key) ) . (( (string) ($po_lang['native'] ?? '') !== '' && (string) ($po_lang['native'] ?? '') !== (string) ($po_lang['label'] ?? '') ? ' (' . esc_html( (string) $po_lang['native'] ) . ')' : '' )) . '</option>';
            }
        }
        echo '</select></td>';
        echo '<td>';
        if ( $is_admin_user ) {
            echo '<span style="font-size:12px;color:#777;">Full access (Administrator)</span>';
        } else {
            foreach ( $worker_permissions as $perm_key => $perm_info ) {
                $has_perm = paintops_worker_has_permission( $perm_key, (int) $user->ID );
                echo '<label style="display:block;font-size:12px;white-space:nowrap;margin-bottom:2px;">';
                echo '<input type="checkbox" name="worker_perm[' . esc_attr( $perm_key ) . '][]" value="' . esc_attr( (string) $user->ID ) . '"' . checked( $has_perm, true, false ) . '> ';
                echo esc_html( $perm_info['label'] );
                if ( !empty( $perm_info['tooltip'] ) ) {
                    echo ' <span class="dashicons dashicons-editor-help" style="font-size:14px;width:14px;height:14px;vertical-align:text-top;color:#888;cursor:help;" title="' . esc_attr( $perm_info['tooltip'] ) . '"></span>';
                }
                echo '</label>';
            }
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
    echo '</div>';
    echo '<p><button type="submit" name="paintops_save_workers" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';
    echo wp_kses( paintops_render_workers_guide(), paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '</div></details>';
    // Add/find live BELOW the roster (Mike 2026-07-22): the table is what
    // you check daily, adding someone is the occasional task. Its heading
    // is now the accordion summary itself.
    echo wp_kses( '<details class="paintops-settings-section"' . (( $acc_add_open ? ' open' : '' )) . '><summary>Add Someone to the Team' . paintops_settings_summary_right() . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    // One step, one email: account + role + app invite together.
    echo '<div style="border:1px solid #c3c4c7;background:#fff;color:#3c434a;border-radius:8px;padding:14px 16px;margin:0 0 16px;max-width:720px;">';
    echo '<h3 style="margin:0 0 4px;">Option A: Add a New Painter/Helper</h3>';
    echo '<p class="description" style="margin:0 0 10px;">Creates their account with the Painter/Helper role and sends the app invite in one step, they get a single email with a set-password link that lands them in the app. (Adding people on the WordPress Users screen instead? Untick &ldquo;Send the new user an email&rdquo; there, then use Send app invite in the table above, so they are not asked to set a password twice.)</p>';
    echo '<form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;">';
    paintops_nonce_field( 'paintops_add_worker_action' );
    echo '<label style="display:block;font-size:12px;">Name<br><input type="text" name="new_worker_name" placeholder="e.g. Chris Ramirez" required style="width:180px;"></label>';
    echo '<label style="display:block;font-size:12px;">Email<br><input type="email" name="new_worker_email" placeholder="chris@example.com" required style="width:220px;"></label>';
    echo '<label style="display:block;font-size:12px;">Phone (optional)<br><input type="tel" name="new_worker_phone" placeholder="(555) 555-5555" style="width:150px;"></label>';
    // Language (1.2.083): set here so the invite itself goes out in it.
    echo '<label style="display:block;font-size:12px;">App language<br><select name="new_worker_language" style="min-width:140px;">';
    echo '<option value="">Site language</option>';
    if ( function_exists( 'paintops_languages' ) ) {
        foreach ( paintops_languages() as $po_lang_key => $po_lang ) {
            echo '<option value="' . esc_attr( (string) $po_lang_key ) . '">' . esc_html( (string) ($po_lang['label'] ?? $po_lang_key) ) . (( (string) ($po_lang['native'] ?? '') !== '' && (string) ($po_lang['native'] ?? '') !== (string) ($po_lang['label'] ?? '') ? ' (' . esc_html( (string) $po_lang['native'] ) . ')' : '' )) . '</option>';
        }
    }
    echo '</select></label>';
    echo '<button type="submit" name="paintops_add_worker" value="1" class="button button-primary">Create &amp; Send App Invite</button>';
    echo '</form>';
    echo '</div>';
    echo '<div style="border:1px solid #c3c4c7;background:#fff;color:#3c434a;border-radius:8px;padding:14px 16px;margin:0 0 16px;max-width:720px;">';
    echo '<h3 style="margin:0 0 4px;">Option B: Find an Existing User</h3>';
    echo '<p class="description" style="margin:0 0 10px;">Already have a WordPress account for them? Find it here, then tick <strong>Painter/Helper</strong> on their row in the table above and Save (search results replace the table).</p>';
    echo '<form method="get" style="margin:0;">';
    echo '<input type="hidden" name="page" value="paintops-workers">';
    echo '<label for="worker_search" class="screen-reader-text">Find someone by name, username, or email</label>';
    echo '<input type="text" id="worker_search" name="worker_search" value="' . esc_attr( $search_term ) . '" placeholder="Name, username, or email" style="max-width:280px;">';
    echo ' <button type="submit" class="button">Search</button>';
    if ( $search_term !== '' ) {
        echo ' <a class="button" href="' . esc_url( remove_query_arg( 'worker_search' ) ) . '">Clear (show current Painters/Helpers)</a>';
    }
    echo '</form>';
    echo '</div>';
    echo '</div></details>';
    // ---- Crews (2026-07-19, v1.0.105) ---------------------------------
    // Named, colored groups of the workers above. Picking a crew on the
    // job form checks its members in and stamps the job's crew_id (see
    // manage-jobs.php); the calendar can filter by crew and Profits rolls
    // up per crew. CRUD handlers ran at the top of this function so the
    // list below always reflects this request's change. Crew data is
    // fetched before the summary renders so the count meta is right.
    $crew_people = get_users( [
        'role__in' => [$role_slug, 'administrator'],
        'orderby'  => 'display_name',
    ] );
    $all_crews = ( function_exists( 'paintops_get_crews' ) ? paintops_get_crews( true ) : [] );
    echo wp_kses( '<details class="paintops-settings-section"' . (( $acc_crews_open ? ' open' : '' )) . '><summary>Crews' . paintops_settings_summary_right( esc_html( (string) count( $all_crews ) ) . (( count( $all_crews ) === 1 ? ' crew' : ' crews' )) ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description">Group your painters into crews (e.g. "Crew A", "Interior crew"). On a job, picking a crew fills in its members with one tap, and the Calendar and Profits pages can filter and report by crew. You can still adjust individual workers on any job after picking a crew.</p>';
    $render_crew_form = function ( $crew ) use($crew_people) {
        $cid = ( $crew ? (int) $crew->id : 0 );
        $members = ( $crew ? paintops_crew_member_ids( $crew ) : [] );
        echo '<form method="post" style="border:1px solid #ccd0d4;border-radius:8px;padding:14px 16px;margin:0 0 12px;background:#fff;color:#3c434a;max-width:720px;">';
        paintops_nonce_field( 'paintops_crew_action' );
        echo ( function_exists( 'paintops_once_field' ) ? paintops_once_field() : '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed hidden input, the value is esc_attr()'d inside; one render, one save (2026-10-26)
        echo '<input type="hidden" name="crew_id" value="' . (int) $cid . '">';
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">';
        echo '<input type="text" name="crew_name" value="' . esc_attr( $crew->name ?? '' ) . '" placeholder="Crew name" required style="flex:1 1 200px;">';
        echo '<label style="display:flex;align-items:center;gap:6px;">Color <input type="color" name="crew_color" value="' . esc_attr( paintops_sanitize_crew_color( (string) ($crew->color ?? '#4682B4') ) ) . '"></label>';
        if ( $cid > 0 ) {
            echo '<label style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="crew_active" value="1"' . checked( (int) ($crew->active ?? 1), 1, false ) . '> Active</label>';
        } else {
            echo '<input type="hidden" name="crew_active" value="1">';
        }
        echo '</div>';
        echo '<div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:10px;">';
        foreach ( $crew_people as $p ) {
            $checked = ( in_array( (int) $p->ID, $members, true ) ? ' checked' : '' );
            echo wp_kses( '<label style="display:flex;align-items:center;gap:5px;"><input type="checkbox" name="crew_members[]" value="' . (int) $p->ID . '"' . $checked . '> ' . esc_html( $p->display_name ) . '</label>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '</div>';
        echo '<button type="submit" name="paintops_save_crew" value="1" class="button button-primary">' . (( $cid > 0 ? 'Save Crew' : 'Add Crew' )) . '</button> ';
        if ( $cid > 0 ) {
            echo wp_kses( '<button type="submit" name="paintops_delete_crew" value="' . (int) $cid . '" class="button" onclick="return confirm(\'Delete this crew? Jobs keep their workers; only the crew label goes away.\');">Delete</button>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '</form>';
    };
    foreach ( $all_crews as $crew_row ) {
        $render_crew_form( $crew_row );
    }
    echo '<h3 style="margin-top:18px;">Add a crew</h3>';
    $render_crew_form( null );
    echo '</div></details>';
    // ---- Team settings (Time Clock + Login Duration). These were plain
    // boxed sections by Mike's 2026-07-22 call; folded into the shared
    // accordion look 2026-07-23 when the whole page went accordion. ----
    $timeclock_on = paintops_timeclock_enabled();
    echo wp_kses( '<details class="paintops-settings-section"' . (( $acc_tc_open ? ' open' : '' )) . '><summary>Time Clock' . paintops_settings_summary_right( ( $timeclock_on ? 'On' : 'Off' ) ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description" style="margin:0 0 10px;">The Time Clock lets staff and assigned Painters/Helpers Check In when they arrive at a job and Check Out when they leave, logging hours to the job automatically (it also works offline and syncs when back online).</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_timeclock_action' );
    echo '<p style="margin:0 0 8px;"><label><input type="checkbox" name="paintops_timeclock_enabled" value="1"' . checked( $timeclock_on, true, false ) . '> Enable the per-job Time Clock (Check In / Check Out)</label></p>';
    echo '<p class="description" style="margin:0 0 10px;">When off, the Time Clock box is hidden from every job and no new check-ins can be recorded. Hours already logged stay put, and staff can still enter or correct hours by hand in Financials &amp; Profitability.</p>';
    echo '<p style="margin:0;"><button type="submit" name="paintops_save_timeclock" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';
    echo '</div></details>';
    $login_days = paintops_login_duration_days();
    echo wp_kses( '<details class="paintops-settings-section"' . (( $acc_login_open ? ' open' : '' )) . '><summary>Team Login Duration' . paintops_settings_summary_right( ( $login_days > 0 ? esc_html( $login_days . ' days' ) : 'WP default' ) ) . '</summary><div class="paintops-settings-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<p class="description" style="margin:0 0 10px;">How long staff and Painter/Helpers stay logged in before WordPress asks them to sign in again. WordPress normally logs people out after 2 days (14 with "Remember Me"), which is a nuisance for a crew pulling up job details on their phones. The clock restarts each day a person uses PaintClarity, so someone who opens the app regularly stays signed in; it only runs out after this many days without using it. Applies to everyone from their next visit, including sessions that already exist. Customer-facing quote links are unaffected (those never require a login).</p>';
    echo '<form method="post">';
    paintops_nonce_field( 'paintops_save_login_duration_action' );
    echo '<p style="margin:0 0 8px;"><label for="paintops_login_duration_days"><strong>Stay logged in for</strong></label> ';
    echo '<select id="paintops_login_duration_days" name="paintops_login_duration_days">';
    foreach ( paintops_login_duration_choices() as $choice ) {
        $label = ( $choice > 0 ? $choice . ' days' : 'WordPress default (2 days / 14 with Remember Me)' );
        echo '<option value="' . esc_attr( (string) $choice ) . '"' . selected( $login_days, $choice, false ) . '>' . esc_html( $label ) . '</option>';
    }
    echo '</select></p>';
    echo '<p class="description" style="margin:0 0 10px;">Longer is more convenient but means a lost or stolen phone stays logged in longer. If a device goes missing, change that team member\'s password. This signs them out on all devices.</p>';
    echo '<p style="margin:0;"><button type="submit" name="paintops_save_login_duration" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';
    echo '</div></details>';
    echo '</div>';
}

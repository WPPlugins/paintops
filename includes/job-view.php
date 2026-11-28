<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
/**
 * PaintClarity - Job View Card
 *
 * The single-job page (?viewEid=X) that gets emailed to a painter the
 * day before a job, redesigned for "hopping into the van ready to go":
 * a quick-action bar (call/text/directions), an at-a-glance card, the
 * Paint Colors section, and a collapsible "More Details" section for
 * the less time-critical fields.
 *
 * One shared renderer, paintops_render_job_view_card(), is used for
 * both the staff view (paintops_fetch_csjobs() in manage-jobs.php) and the
 * painter/helper view (paintops_render_worker_job_view() below). The
 * $opts['is_staff'] flag controls which extra fields/links show, the
 * job profit report is never passed into or rendered by this shared
 * function at all, staff-only code appends it separately, so there's
 * no path by which a painter's view can leak profit data.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Whether the current user may view a specific job's page.
 *
 * True for any staff-level user (paintops_user_can_manage()). Also true
 * for a Painter/Helper role account, but ONLY for a job they're actually
 * listed in (job.reqWorkers), never the job list, never another job,
 * never financials. Everyone else (including any other logged-in
 * non-staff account, e.g. a customer) is denied.
 */
function paintops_user_can_view_job(  int $job_id, ?object $job_row = null  ) : bool {
    if ( !is_user_logged_in() || $job_id <= 0 ) {
        return false;
    }
    if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() ) {
        return true;
    }
    if ( !function_exists( 'paintops_worker_role_slug' ) ) {
        return false;
    }
    $user = wp_get_current_user();
    if ( !in_array( paintops_worker_role_slug(), (array) $user->roles, true ) ) {
        return false;
    }
    global $wpdb;
    if ( !$job_row ) {
        // Per-request memo (speed audit 2026-10-26): a painter's job page
        // asked this up to 23 times for one job. Dropped after any write.
        static $paintops_req_memo = [];
        $paintops_req_gen = ( function_exists( 'paintops_db_write_gen' ) ? paintops_db_write_gen() : -1 );
        if ( $paintops_req_gen >= 0 && isset( $paintops_req_memo[$job_id] ) && $paintops_req_memo[$job_id][0] === $paintops_req_gen ) {
            $job_row = $paintops_req_memo[$job_id][1];
        } else {
            $job_row = $wpdb->get_row( $wpdb->prepare( "SELECT reqWorkers FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
            if ( $paintops_req_gen >= 0 ) {
                $paintops_req_memo[$job_id] = [$paintops_req_gen, $job_row];
            }
        }
    }
    if ( !$job_row || !isset( $job_row->reqWorkers ) ) {
        return false;
    }
    $assigned_ids = paintops_parse_worker_ids( $job_row->reqWorkers );
    return in_array( (int) $user->ID, $assigned_ids, true );
}

/**
 * The maps apps the "Directions" action can open, all via keyless URL
 * schemes (no Google Maps API key needed). Array order is the menu order.
 */
function paintops_directions_providers() : array {
    return [
        'google' => __( 'Google Maps', 'paintops' ),
        'apple'  => __( 'Apple Maps', 'paintops' ),
        'waze'   => __( 'Waze', 'paintops' ),
    ];
}

/**
 * The current user's preferred maps app for Directions, saved per-user in
 * usermeta. Defaults to Google; validated against the provider whitelist so
 * a stale/unknown value can't get through.
 */
function paintops_user_directions_provider(  int $user_id = 0  ) : string {
    $user_id = ( $user_id > 0 ? $user_id : get_current_user_id() );
    $saved = ( $user_id > 0 ? (string) get_user_meta( $user_id, 'paintops_directions_provider', true ) : '' );
    return ( array_key_exists( $saved, paintops_directions_providers() ) ? $saved : 'google' );
}

/**
 * Build a keyless "start navigation to this address" URL for one provider.
 * All three open the native maps app on a phone and the web otherwise.
 */
function paintops_directions_url(  string $provider, string $address  ) : string {
    $enc = urlencode( trim( $address ) );
    switch ( $provider ) {
        case 'apple':
            return 'https://maps.apple.com/?daddr=' . $enc;
        case 'waze':
            return 'https://waze.com/ul?q=' . $enc . '&navigate=yes';
        case 'google':
        default:
            return 'https://www.google.com/maps/dir/?api=1&destination=' . $enc;
    }
}

/**
 * AJAX: remember the current user's preferred Directions maps app. Any
 * logged-in user can set their own preference; the value is validated
 * against the whitelist so only google/apple/waze can be stored.
 */
function paintops_ajax_set_directions_provider() : void {
    if ( !is_user_logged_in() || !check_ajax_referer( 'paintops_dir_provider', 'nonce', false ) ) {
        wp_send_json_error( [
            'message' => 'Could not save that preference.',
        ], 403 );
    }
    $provider = ( isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '' );
    if ( !array_key_exists( $provider, paintops_directions_providers() ) ) {
        wp_send_json_error( [
            'message' => 'Unknown maps app.',
        ], 400 );
    }
    update_user_meta( get_current_user_id(), 'paintops_directions_provider', $provider );
    wp_send_json_success( [
        'provider' => $provider,
    ] );
}

add_action( 'wp_ajax_paintops_set_directions_provider', 'paintops_ajax_set_directions_provider' );
/**
 * THE MAPS APP CHOICE IN THE MORE SHEET (Mike 2026-10-26: "If the directions
 * settings (Google Maps, Waze, Apple) has a hard time fitting there, then
 * the more menu can list the setting next to font size"). The job card's
 * green Directions button goes straight to this app; the gear menu that
 * used to sit on the tile is gone from the card. Three small buttons, the
 * current one marked; a nonce'd POST handled on template_redirect at
 * priority 1 like the Larger text switch, then back to the same page.
 */
function paintops_render_directions_provider_choice() : string {
    if ( !is_user_logged_in() ) {
        return '';
    }
    $current = paintops_user_directions_provider();
    $html = '<form method="post" class="po-dir-choice">';
    $html .= paintops_nonce_field(
        'paintops_dir_choice_action',
        'paintops_dir_choice_nonce',
        true,
        false
    );
    $html .= '<span class="po-dir-choice-label"><span class="dashicons dashicons-location-alt" aria-hidden="true"></span>' . esc_html__( 'Directions open in', 'paintops' ) . ':</span>';
    $html .= '<span class="po-dir-choice-pills">';
    foreach ( paintops_directions_providers() as $key => $label ) {
        $is = $key === $current;
        $html .= '<button type="submit" name="paintops_dir_choice" value="' . esc_attr( $key ) . '" class="po-dir-choice-btn' . (( $is ? ' is-current' : '' )) . '" aria-pressed="' . (( $is ? 'true' : 'false' )) . '">' . esc_html( $label ) . '</button>';
    }
    $html .= '</span></form>';
    return $html;
}

function paintops_handle_directions_provider_choice() : void {
    if ( !isset( $_POST['paintops_dir_choice'] ) || !is_user_logged_in() ) {
        return;
    }
    check_admin_referer( 'paintops_dir_choice_action', 'paintops_dir_choice_nonce' );
    $provider = sanitize_key( wp_unslash( $_POST['paintops_dir_choice'] ) );
    if ( array_key_exists( $provider, paintops_directions_providers() ) ) {
        update_user_meta( get_current_user_id(), 'paintops_directions_provider', $provider );
    }
    $back = ( function_exists( 'paintops_current_url' ) ? paintops_current_url() : (( function_exists( 'paintops_app_url' ) ? paintops_app_url() : home_url( '/' ) )) );
    wp_safe_redirect( $back );
    exit;
}

add_action( 'template_redirect', 'paintops_handle_directions_provider_choice', 1 );
/**
 * Crisp inline line-icons for the job action tiles / menus, drawn from the
 * same Lucide-style family as the sidebar (paintops_shell_icon), so the
 * Directions / Add Expense / Notes & Photos / More Actions row matches the
 * main menu instead of the heavier dashicons glyphs (Mike 2026-09-10). Uses
 * currentColor so it inherits the link color and stays sharp at any zoom.
 * Keyed by the action-item 'key' (plus 'overview' and 'more').
 */
function paintops_action_icon(  string $key  ) : string {
    $p = [
        'overview'   => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6M9 16h6"/>',
        'directions' => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
        'expense'    => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1Z"/><path d="M8 7h8M8 11h8M8 15h5"/>',
        'photos'     => '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3Z"/><circle cx="12" cy="13" r="3"/>',
        'pulse'      => '<path d="M3 12h4l2.5-7 4 14L16 12h5"/>',
        'financials' => '<line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'invoices'   => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v5h5"/><path d="M14 12.5h-3.25a1.75 1.75 0 0 0 0 3.5h1.5a1.75 1.75 0 0 1 0 3.5H9"/><line x1="11.5" y1="11" x2="11.5" y2="21"/>',
        'quote'      => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v5h5"/><path d="M8 13h8M8 17h8"/>',
        'visualizer' => '<path d="M12 2.7 6.8 9.1a7 7 0 1 0 10.4 0Z"/><path d="M8.6 14.4h6.8"/>',
        'hours'      => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'payments'   => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 12h.01M18 12h.01"/>',
        'edit'       => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
        'callback'   => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M3 10h18M8 2v4M16 2v4M12 14v4M10 16h4"/>',
        'call'       => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92Z"/>',
        'text'       => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'comms'      => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M7 7h10M7 11h6"/>',
        'more'       => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2Z"/><circle cx="12" cy="12" r="3"/>',
        'dots'       => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
    ];
    $inner = $p[$key] ?? '';
    return '<svg class="po-act-ic" viewBox="0 0 24 24" aria-hidden="true">' . $inner . '</svg>';
}

/**
 * The "Directions" quick action rendered as a split control: the main button
 * opens the user's preferred maps app, and a small gear beside it opens a
 * menu to pick Google / Apple / Waze. Picking one opens that app now and
 * remembers it (per-user, via the AJAX handler above) so the main button
 * uses it next time. Prints its small script once per page.
 */
function paintops_render_directions_widget(  array $item  ) : string {
    $current = (string) ($item['provider'] ?? 'google');
    $menu = (array) ($item['directions_menu'] ?? []);
    static $widget_n = 0;
    $widget_n++;
    $dom = 'pv-dir-' . $widget_n;
    ob_start();
    ?>
    <span class="pv-dir-wrap">
        <a class="pv-dir-main" href="<?php 
    echo esc_url( $item['url'] );
    ?>" target="_blank" rel="noopener noreferrer"><?php 
    echo wp_kses( paintops_action_icon( 'directions' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    esc_html_e( 'Directions', 'paintops' );
    ?></a><button type="button" class="pv-dir-gear" title="<?php 
    esc_attr_e( 'Choose maps app', 'paintops' );
    ?>" aria-label="<?php 
    esc_attr_e( 'Choose maps app', 'paintops' );
    ?>" aria-haspopup="true" aria-expanded="false" onclick="paintopsDirToggle('<?php 
    echo esc_js( $dom );
    ?>');return false;"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></button>
        <span id="<?php 
    echo esc_attr( $dom );
    ?>" class="pv-dir-menu">
            <?php 
    foreach ( $menu as $m ) {
        $is_cur = (string) $m['provider'] === $current;
        ?>
                <a href="<?php 
        echo esc_url( $m['url'] );
        ?>" target="_blank" rel="noopener noreferrer" data-provider="<?php 
        echo esc_attr( $m['provider'] );
        ?>" onclick="paintopsDirPick(this);"<?php 
        echo wp_kses( ( $is_cur ? ' class="is-current"' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>><span class="pv-dir-check dashicons dashicons-yes" aria-hidden="true" style="<?php 
        echo esc_attr( ( $is_cur ? '' : 'visibility:hidden;' ) );
        ?>"></span><?php 
        echo esc_html( $m['label'] );
        ?></a>
            <?php 
    }
    ?>
        </span>
    </span>
    <?php 
    paintops_enqueue_directions_picker_script();
    return (string) ob_get_clean();
}

/**
 * The one-time JS for the Directions gear menu (toggle open/close, and on
 * pick update the main button + checkmark and POST the choice to usermeta;
 * the chosen menu item is a real link too, so it also opens that maps app).
 * The static logic lives in assets/js/job-view-directions.js; only the
 * ajax URL + nonce config is attached here as an inline before-fragment.
 * Footer execution is fine: both globals are only ever called from
 * onclick attributes, never during parse.
 */
function paintops_enqueue_directions_picker_script() : void {
    static $enqueued = false;
    if ( $enqueued ) {
        return;
    }
    $enqueued = true;
    paintops_enqueue_script( 'job-view-directions', 'var paintopsDirCfg = ' . wp_json_encode( [
        'ajax'  => admin_url( 'admin-ajax.php' ),
        'nonce' => wp_create_nonce( 'paintops_dir_provider' ),
    ] ) . ';' );
}

/**
 * The single ordered list of every possible quick-action for a job,
 * each with its own visibility rule. Shared by the job list cards and
 * Job Board cards (manage-jobs.php / job-pipeline.php, one flat gear
 * dropdown) and this page's own Quick Actions / More Actions submenus
 * (paintops_render_job_view_card() below), one place to define who
 * sees what, so all three surfaces can never drift out of sync.
 *
 * This doesn't gate page access, it assumes the caller already has
 * permission to see this row at all (staff-only cards, or a worker
 * already cleared by paintops_user_can_view_job()), it only decides
 * which of these 9 actions apply to this one job for that viewer.
 */
function paintops_job_action_items(  object $row  ) : array {
    $job_id = (int) $row->id;
    $isJobType = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : (( (int) $row->jobType === 1 ? 'Quote' : 'Job' )) );
    $address = trim( $row->custServiceAddress . ', ' . $row->custServiceCity . ' ' . (string) ($row->custServiceState ?? '') . ' ' . $row->custServiceZip );
    $address = preg_replace( '/\\s+/', ' ', $address );
    // collapse the extra space when custServiceState is blank
    // The "Directions" action opens the driver's preferred maps app
    // (Google/Apple/Waze, saved per-user, see paintops_user_directions_provider())
    // in DIRECTIONS mode with this job as the destination, so tapping it starts
    // navigation right away instead of just showing the address on a map. All
    // three URL schemes are keyless (no Google Maps API key needed). The gear
    // beside the button (rendered by paintops_render_directions_widget()) picks
    // the app. The plain "Address:" links elsewhere still use a view/search URL.
    $dir_provider = paintops_user_directions_provider();
    $map_url = paintops_directions_url( $dir_provider, $address );
    $dir_menu = [];
    foreach ( paintops_directions_providers() as $dp_key => $dp_label ) {
        $dir_menu[] = [
            'provider' => $dp_key,
            'label'    => $dp_label,
            'url'      => paintops_directions_url( $dp_key, $address ),
        ];
    }
    $customerPhoneDigits = preg_replace( '/\\D+/', '', (string) ($row->custPhone ?? '') );
    $is_staff = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
    $can_view_financials = function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
    $can_add_expense = function_exists( 'paintops_user_can_add_job_receipt' ) && paintops_user_can_add_job_receipt( $job_id );
    $can_add_photos = function_exists( 'paintops_user_can_manage_job_photos' ) && paintops_user_can_manage_job_photos( $job_id );
    $worker_can_create_quote = !$is_staff && function_exists( 'paintops_user_can_create_quote' ) && paintops_user_can_create_quote( $job_id );
    // Free build defaults (backlog 4): the free Hours and Payments pages, no
    // Pro marker (the Pro items below are hidden there anyway). The Pro
    // answers are stripped from the Free build by Freemius.
    $po_pro_unlicensed = false;
    $po_hours_url = paintops_admin_url( [
        'jobHours' => $job_id,
    ] );
    $po_payments_url = paintops_admin_url( [
        'jobPayments' => $job_id,
    ] );
    // NOTE: "Log Vehicle Expense / Log Mileage" used to be a per-job action
    // here (it deep-linked to the Vehicle page with this job pre-selected).
    // Removed from the job actions (Mike's call): vehicle costs are a
    // business-level expense for taxes (deducted on the return, not against a
    // single job), and one gas fill-up rarely maps cleanly to one job, so
    // prompting to attach it to a job caused confusion. Vehicle logging still
    // lives on the standalone Vehicle page (nav / More), which can still
    // optionally tag a job for anyone who wants internal per-job insight.
    $has_quote = (int) ($row->estimateID ?? 0) > 0;
    $quoteShow = $is_staff || $worker_can_create_quote && !$has_quote;
    // Quote/Estimate/Bid, whatever this business/record actually calls it.
    $docWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : 'Quote' );
    $quoteLabel = ( $has_quote ? "View {$docWord}" : "Create {$docWord}" );
    $quoteUrl = ( $has_quote ? paintops_admin_url( [
        'estimates' => 1,
        'viewID'    => (int) $row->estimateID,
    ] ) : paintops_admin_url( [
        'estimates' => 1,
        'csaction'  => 'create',
        'jobID'     => $job_id,
    ] ) );
    // The record label itself is now "Request" pre-conversion (see
    // paintops_job_record_label), so no suffix logic needed anymore.
    $editLabel = "Edit {$isJobType}";
    // Order here is the render order within each group (the quick row and the
    // More Actions panel each pull their own subset of keys, in this order).
    // Quick row stays the few field-constant actions; Manage Financials moved
    // into More Actions to de-clutter, and Log Vehicle Expense sits above the
    // quote link.
    // THIS ARRAY'S ORDER IS THE MENU'S ORDER, everywhere. Every renderer
    // preserves it and none of them re-sort, so moving an entry here is how
    // the menu is reordered on all four surfaces at once.
    //
    // Order set by Mike, 2026-09-29: Edit, Job Pulse, Job Financials, Hours,
    // Add Expense, Notes & Photos, quote, Invoices, Color Visualizer,
    // Callback/Punchlist, Directions, Message History, Call, Text.
    //
    // ADD EXPENSE WAS NOT IN THE LIST HE GAVE and is kept deliberately rather
    // than dropped: it is a field action a painter reaches for at the
    // merchant's counter. Placed with Hours because both are "log what this
    // job cost me". Say the word and it moves.
    return [
        [
            'key'   => 'edit',
            'icon'  => 'dashicons-edit',
            'label' => $editLabel,
            'url'   => paintops_admin_url( [
                'editEid' => $job_id,
            ] ),
            'show'  => $is_staff,
        ],
        [
            'key'     => 'pulse',
            'icon'    => 'dashicons-chart-line',
            'label'   => __( 'Job Pulse', 'paintops' ),
            'pro_sup' => $po_pro_unlicensed,
            'url'     => paintops_admin_url( [
                'jobPulse' => $job_id,
            ] ),
            'show'    => $can_view_financials && function_exists( 'paintops_pro_code_present' ),
        ],
        [
            'key'     => 'financials',
            'icon'    => 'dashicons-money-alt',
            'label'   => __( 'Job Financials', 'paintops' ),
            'pro_sup' => $po_pro_unlicensed,
            'url'     => paintops_admin_url( [
                'jobFinancials' => $job_id,
            ] ),
            'show'    => $can_view_financials && function_exists( 'paintops_pro_code_present' ),
        ],
        [
            'key'   => 'hours',
            'icon'  => 'dashicons-clock',
            'label' => __( 'Hours', 'paintops' ),
            'url'   => $po_hours_url,
            'show'  => $is_staff,
        ],
        [
            'key'   => 'payments',
            'icon'  => 'dashicons-money',
            'label' => __( 'Payments', 'paintops' ),
            'url'   => $po_payments_url,
            'show'  => $can_view_financials,
        ],
        [
            'key'   => 'expense',
            'icon'  => 'dashicons-media-spreadsheet',
            'label' => __( 'Add Expense', 'paintops' ),
            'url'   => paintops_admin_url( [
                'jobAddReceipt' => $job_id,
            ] ),
            'show'  => $can_add_expense,
        ],
        [
            'key'   => 'photos',
            'icon'  => 'dashicons-format-status',
            'label' => __( 'Notes & Photos', 'paintops' ),
            'url'   => paintops_admin_url( [
                'jobPhotos' => $job_id,
            ] ),
            'show'  => $can_add_photos,
        ],
        [
            'key'   => 'quote',
            'icon'  => 'dashicons-media-document',
            'label' => $quoteLabel,
            'url'   => $quoteUrl,
            'show'  => $quoteShow,
        ],
        [
            'key'     => 'invoices',
            'icon'    => 'dashicons-media-text',
            'label'   => __( 'Invoices', 'paintops' ),
            'pro_sup' => $po_pro_unlicensed,
            'url'     => paintops_admin_url( [
                'jobFinancials' => $job_id,
                'fin'           => 'invoices',
            ] ) . '#paintops-invoices',
            'show'    => $can_view_financials && function_exists( 'paintops_pro_code_present' ) && function_exists( 'paintops_user_can_manage_invoices' ) && paintops_user_can_manage_invoices(),
        ],
        [
            'key'   => 'visualizer',
            'icon'  => 'dashicons-art',
            'label' => paintops_spelling( __( 'Color Visualizer', 'paintops' ), __( 'Colour Visualizer', 'paintops' ) ),
            'url'   => paintops_admin_url( [
                'visualizer' => 1,
                'job'        => $job_id,
            ] ),
            'show'  => $is_staff,
        ],
        [
            'key'   => 'callback',
            'icon'  => 'dashicons-calendar-alt',
            'label' => __( 'Add Callback / Punchlist', 'paintops' ),
            'url'   => paintops_admin_url( [
                'scheduleFollowUp' => $job_id,
            ] ),
            'show'  => $is_staff,
        ],
        [
            'key'             => 'directions',
            'icon'            => 'dashicons-location-alt',
            'label'           => __( 'Directions', 'paintops' ),
            'url'             => $map_url,
            'target_blank'    => true,
            'show'            => true,
            'provider'        => $dir_provider,
            'directions_menu' => $dir_menu,
        ],
        [
            'key'   => 'comms',
            'icon'  => 'dashicons-phone',
            'label' => __( 'Communication History', 'paintops' ),
            'url'   => paintops_admin_url( [
                'jobComms' => $job_id,
            ] ),
            'show'  => function_exists( 'paintops_can_log_communication' ) && paintops_can_log_communication( $job_id ),
        ],
        [
            'key'            => 'call',
            'icon'           => 'dashicons-phone',
            'label'          => __( 'Call Customer', 'paintops' ),
            'url'            => 'tel:' . $customerPhoneDigits,
            'show'           => $customerPhoneDigits !== '',
            'comm'           => 'call',
            'comm_recipient' => $customerPhoneDigits,
        ],
        [
            'key'            => 'text',
            'icon'           => 'dashicons-format-chat',
            'label'          => __( 'Text Customer', 'paintops' ),
            'url'            => 'sms:' . $customerPhoneDigits,
            'show'           => $customerPhoneDigits !== '',
            'comm'           => 'text',
            'comm_recipient' => $customerPhoneDigits,
        ]
    ];
}

/**
 * Every action key, in menu order, taken from the master array itself.
 *
 * WHY THIS EXISTS. The flat menus each carried their own hardcoded copy of
 * the same key list: one in paintops_render_job_actions_menu() and another in
 * paintops_render_jobs_row_actions() in job-rows.php. Adding an action meant
 * remembering both, and forgetting one meant an action that existed on the
 * board and not in the rows view with nothing to say so. Deriving the list
 * means a new entry in paintops_job_action_items() shows up in every flat menu
 * the moment it is added (Mike 2026-09-29: "so all get updated together").
 * That is also why no count of the keys is written down here: it went stale
 * the first time an action was added.
 *
 * THE THREE RENDERERS AND EVERY SURFACE THEY FEED. Adding an action means
 * touching paintops_job_action_items() and nothing else, but when you are
 * checking a change by eye, this is the full list of places to look:
 *
 *   paintops_render_jobs_row_actions()  job-rows.php
 *       Jobs page in ROW view (Active, Upcoming, Requests, Completed)
 *       Needs Your Attention, via dashboard-alerts.php
 *   paintops_render_job_actions_menu()  this file, the gear dropdown
 *       Jobs page in BOARD view, via paintops_render_job_pipeline()
 *           in job-pipeline.php, which is also ?pipeline=1
 *       Job search, ?jobSearch=1, in manage-jobs.php
 *       Profit per Hour rankings, ?jobRanks=1
 *   paintops_render_job_actions_bar()   this file, the job view bar
 *       ?viewEid=x and EVERY job sub-page: Financials, Pulse, Photos,
 *       Add Expense, Edit, Quote, Communications, Callback
 *
 * NOT ONE OF THESE: leads-screen.php builds its own list. A lead is not a
 * job and its actions are genuinely different, but it copies this markup,
 * so a lead's menu and a job's menu look identical on screen. That has
 * already fooled one browser test into clicking the wrong toggle.
 *
 * The Job View page's own bar is the one deliberate exception: it splits the
 * same list into an always-visible quick row and a More Actions panel, so it
 * names the few inline keys and takes everything else, which is still one
 * decision rather than a second list to maintain.
 *
 * @param string[] $except Keys to leave out.
 * @return string[]
 */
function paintops_job_action_keys(  object $row, array $except = []  ) : array {
    $keys = [];
    foreach ( paintops_job_action_items( $row ) as $item ) {
        if ( !in_array( $item['key'], $except, true ) ) {
            $keys[] = $item['key'];
        }
    }
    return $keys;
}

/**
 * The subset of paintops_job_action_items() matching $only_keys and
 * actually visible to this viewer, shared by both the plain inline
 * links renderer and the gear-dropdown renderer below, so filtering
 * logic lives in exactly one place.
 */
function paintops_filter_job_action_items(  object $row, array $only_keys  ) : array {
    $items = [];
    foreach ( paintops_job_action_items( $row ) as $item ) {
        if ( !empty( $item['show'] ) && in_array( $item['key'], $only_keys, true ) ) {
            $items[] = $item;
        }
    }
    return $items;
}

/**
 * Render a subset of paintops_job_action_items() as plain, always-
 * visible icon links (no dropdown), used for the Job View page's
 * Quick Actions row, which stays bare links rather than a toggle since
 * these are the ones reached for constantly (Mike's call: the original
 * Directions/Add Expense/Add Photos row never needed a click-to-reveal
 * step, and Manage Financials joining them doesn't change that).
 */
function paintops_render_job_actions_inline(  object $row, array $only_keys, string $active_key = ''  ) : string {
    $items = paintops_filter_job_action_items( $row, $only_keys );
    if ( empty( $items ) ) {
        return '';
    }
    ob_start();
    foreach ( $items as $item ) {
        // Directions renders as a split button + gear menu (pick Google/
        // Apple/Waze), not a plain link.
        if ( $item['key'] === 'directions' && !empty( $item['directions_menu'] ) ) {
            echo wp_kses( paintops_render_directions_widget( $item ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            continue;
        }
        $is_active = $active_key !== '' && $item['key'] === $active_key;
        ?>
        <a class="po-act-link<?php 
        echo ( $is_active ? ' po-act-active' : '' );
        ?>"<?php 
        echo ( $is_active ? ' aria-current="page"' : '' );
        ?> href="<?php 
        echo esc_attr( $item['url'] );
        ?>"<?php 
        echo wp_kses( ( !empty( $item['target_blank'] ) ? ' target="_blank" rel="noopener noreferrer"' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo wp_kses( ( !empty( $item['comm'] ) ? ' data-po-comm="' . esc_attr( $item['comm'] ) . '" data-po-job="' . (int) $row->id . '" data-po-recipient="' . esc_attr( (string) ($item['comm_recipient'] ?? '') ) . '" data-po-src="job actions"' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>><?php 
        echo wp_kses( paintops_action_icon( $item['key'] ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo esc_html( $item['label'] );
        echo wp_kses( ( !empty( $item['pro_sup'] ) ? '<sup class="pro-badge">Pro</sup>' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
        <?php 
    }
    return ob_get_clean();
}

/**
 * Build one gear-dropdown group (a toggle link + its hidden panel) from
 * a subset of paintops_job_action_items(), pass every key for a
 * single flat "Actions" dropdown (job list / Job Board cards), or the
 * More Actions subset on the Job View page. $dom_id must be unique per
 * group per page (multiple cards/groups can render at once).
 *
 * Returns ['toggle' => <a> html, 'panel' => hidden-box html] rather
 * than one combined string, so callers can group the toggle link into
 * a .pv-quick-actions row (alongside any inline links from
 * paintops_render_job_actions_inline()) and place the panel as a
 * sibling after it.
 */
function paintops_build_job_actions_group(
    object $row,
    array $only_keys,
    string $dom_id,
    string $menu_label,
    string $active_key = '',
    bool $as_floating_menu = false
) : array {
    $items = paintops_filter_job_action_items( $row, $only_keys );
    if ( empty( $items ) ) {
        return [
            'toggle' => '',
            'panel'  => '',
        ];
    }
    // When the page you're on is one of the actions tucked inside this menu
    // (e.g. Edit, or Job Financials, reached from a sub-section page), flag
    // the toggle so it reads as the current section, but leave the panel
    // COLLAPSED by default (Mike 2026-09-10: an auto-expanded sub-menu was
    // too much on screen). A tap opens it and the active item is highlighted.
    $active_inside = $active_key !== '';
    if ( $active_inside ) {
        $active_inside = false;
        foreach ( $items as $item ) {
            if ( $item['key'] === $active_key ) {
                $active_inside = true;
                break;
            }
        }
    }
    ob_start();
    // The label does not change to "Hide ..." when open (Mike 2026-09-29):
    // the longer text wrapped to two lines on the tile and every sibling
    // tile grew to match. The open state is carried by the chevron and
    // aria-expanded; po-toggles.js only swaps text when the two differ.
    ?>
    <?php 
    paintops_enqueue_script( 'po-toggles' );
    ?>
    <button type="button" class="pv-more-toggle<?php 
    echo ( $active_inside ? ' po-act-active' : '' );
    ?>" data-po-toggle="<?php 
    echo esc_attr( $dom_id );
    ?>" data-open-label="<?php 
    echo esc_attr( $menu_label );
    ?>" data-closed-label="<?php 
    echo esc_attr( $menu_label );
    ?>" aria-expanded="false" aria-controls="<?php 
    echo esc_attr( $dom_id );
    ?>"><?php 
    echo wp_kses( paintops_action_icon( 'more' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?><span class="po-toggle-label"><?php 
    echo esc_html( $menu_label );
    ?></span> <span class="pv-more-chevron">&#9662;</span></button>
    <?php 
    $toggle = ob_get_clean();
    ob_start();
    ?>
    <?php 
    // .po-menu-overlay is a po-toggles.js hook, not a look: it makes an
    // outside click or Escape close the panel. It goes on the FLOATING
    // variant only. An in-flow panel (the job list and Job Board cards)
    // pushes the page around when it opens and closing it on any stray
    // click would be a surprise; a menu drawn OVER the page is expected
    // to close that way.
    ?>
    <div id="<?php 
    echo esc_attr( $dom_id );
    ?>" class="hidden-box pv-more-actions<?php 
    echo ( $as_floating_menu ? ' po-menu-overlay' : '' );
    ?>">
        <?php 
    foreach ( $items as $item ) {
        ?>
            <?php 
        // esc_attr(), not esc_url(), for the href, esc_url()'s
        // protocol whitelist doesn't include "sms:", which would
        // silently strip the Text Customer link. Every URL here is
        // built by this function itself (never raw user input), so
        // esc_attr()'s plain HTML-entity escaping is all that's
        // actually needed.
        ?>
            <?php 
        $is_active = $active_key !== '' && $item['key'] === $active_key;
        ?>
            <a class="po-act-link<?php 
        echo ( $is_active ? ' po-act-active' : '' );
        ?>"<?php 
        echo ( $is_active ? ' aria-current="page"' : '' );
        ?> href="<?php 
        echo esc_attr( $item['url'] );
        ?>"<?php 
        echo wp_kses( ( !empty( $item['target_blank'] ) ? ' target="_blank" rel="noopener noreferrer"' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo wp_kses( ( !empty( $item['comm'] ) ? ' data-po-comm="' . esc_attr( $item['comm'] ) . '" data-po-job="' . (int) $row->id . '" data-po-recipient="' . esc_attr( (string) ($item['comm_recipient'] ?? '') ) . '" data-po-src="job actions menu"' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>><?php 
        echo wp_kses( paintops_action_icon( $item['key'] ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo esc_html( $item['label'] );
        echo wp_kses( ( !empty( $item['pro_sup'] ) ? '<sup class="pro-badge">Pro</sup>' : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
        <?php 
    }
    ?>
    </div>
    <?php 
    $panel = ob_get_clean();
    return [
        'toggle' => $toggle,
        'panel'  => $panel,
    ];
}

/**
 * The shared job actions bar for every job SUB-SECTION page (Add Expense,
 * Notes & Photos, Financials, Edit, the quote view). Renders a leading
 * "overview" tile that goes back to the record's main page, then the exact
 * same Quick Actions tiles + More Actions menu the Job View page shows,
 * with the current section highlighted ($active_key). This replaces the
 * lone "< View Job" back link those pages used to carry, so navigating
 * between a job's sections is one consistent, permission-gated menu instead
 * of bouncing back to the overview each time (Mike 2026-09-10). Every item
 * still self-gates in paintops_job_action_items(), so a worker only ever
 * sees the subset they're allowed to use.
 *
 * $active_key is one of the action keys ('expense', 'photos', 'financials',
 * 'edit', 'quote', ...) or 'overview' for the record's own page.
 */
function paintops_render_job_actions_bar(  object $row, string $active_key = ''  ) : string {
    // THE JOB CARD (Mike 2026-10-26 17:59, option B of the job-bar mockups:
    // "I like B a lot"). The five bordered tiles are now one card: who and
    // where at the top (record number, the job, the customer and address,
    // a date or Completed pill), and under a hairline a row of five round
    // buttons the way a phone's contacts app lays out Call, Text and Map:
    // View, Expense, Notes, a green Directions, More. The "where am I" line
    // of the ease-of-use pass is the card's own eyebrow now ("Request #8 ·
    // Add Expense"). Directions goes straight to the painter's chosen maps
    // app; the Google / Apple / Waze choice lives in the More sheet next to
    // Larger text (paintops_render_directions_provider_choice()), where it
    // fits, instead of a gear on the button.
    $job_id = (int) $row->id;
    $record_label = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : 'Job' );
    $items = [];
    foreach ( paintops_job_action_items( $row ) as $item ) {
        $items[(string) ($item['key'] ?? '')] = $item;
    }
    $quick_keys = ['directions', 'expense', 'photos'];
    $group = paintops_build_job_actions_group(
        $row,
        paintops_job_action_keys( $row, $quick_keys ),
        'pv-actions-more-' . $job_id,
        __( 'More', 'paintops' ),
        $active_key,
        true
    );
    // The eyebrow: "Request #8", plus " · Add Expense" on a sub-page.
    $section_label = '';
    if ( $active_key !== '' && $active_key !== 'overview' ) {
        foreach ( paintops_job_action_items( $row ) as $item ) {
            if ( ($item['key'] ?? '') === $active_key ) {
                $section_label = (string) ($item['label'] ?? '');
                break;
            }
        }
    }
    $eyebrow = ( $section_label !== '' ? sprintf(
        /* translators: 1: Job or Request, 2: the job number, 3: the section, e.g. Add Expense */
        __( '%1$s #%2$s · %3$s', 'paintops' ),
        paintops_record_label_i18n( $record_label ),
        (string) $job_id,
        $section_label
    ) : sprintf( 
        /* translators: 1: Job or Request, 2: the job number */
        __( '%1$s #%2$s', 'paintops' ),
        paintops_record_label_i18n( $record_label ),
        (string) $job_id
     ) );
    $category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $row->jobCat, 0 ) : '' );
    $title = ( function_exists( 'paintops_job_display_title' ) ? paintops_job_display_title( $category, (string) ($row->jobTitle ?? '') ) : (string) ($row->jobTitle ?? '') );
    $who = trim( (string) ($row->custFirst ?? '') . ' ' . (string) ($row->custLast ?? '') );
    $where = trim( (string) ($row->custServiceAddress ?? '') );
    $sub = implode( ' · ', array_filter( [$who, $where], static function ( $x ) {
        return $x !== '';
    } ) );
    // The pill: Completed, else the scheduled day, else the record word.
    if ( !empty( $row->completed ) ) {
        $pill = __( 'Completed', 'paintops' );
        $pill_class = 'is-done';
    } elseif ( (int) ($row->startYear ?? 0) > 0 && (int) ($row->startMonth ?? 0) > 0 && (int) ($row->startDay ?? 0) > 0 ) {
        $pill = ( function_exists( 'paintops_painter_date' ) ? paintops_painter_date( 'M j', gmmktime(
            12,
            0,
            0,
            (int) $row->startMonth,
            (int) $row->startDay,
            (int) $row->startYear
        ) ) : gmdate( 'M j', gmmktime(
            12,
            0,
            0,
            (int) $row->startMonth,
            (int) $row->startDay,
            (int) $row->startYear
        ) ) );
        $pill_class = 'is-date';
    } else {
        $pill = paintops_record_label_i18n( $record_label );
        $pill_class = 'is-kind';
    }
    $act = static function (
        array $item,
        string $label,
        bool $active,
        string $extra_class = '',
        string $short = ''
    ) use($active_key) : string {
        $cls = 'po-jobcard-act' . (( $active ? ' po-act-active' : '' )) . (( $extra_class !== '' ? ' ' . $extra_class : '' ));
        $attrs = ( $active ? ' aria-current="page"' : '' );
        if ( ($item['key'] ?? '') === 'directions' ) {
            $attrs .= ' target="_blank" rel="noopener noreferrer"';
        }
        // A short form of the label for narrow phones (audit 2026-10-26 P3,
        // decision 17): "Directions" ran into "Notes" at 360 px and under,
        // and the Spanish "Cómo llegar" wrapped at 390. The small script
        // below swaps to the short word only when the long one does not
        // fit its button, in any language, and swaps back when it does.
        $lbl = '<span class="po-jobcard-lbl"' . (( $short !== '' ? ' data-po-long="' . esc_attr( $label ) . '" data-po-short="' . esc_attr( $short ) . '"' : '' )) . '>' . esc_html( $label ) . '</span>';
        return '<a class="' . esc_attr( $cls ) . '"' . $attrs . ' href="' . esc_attr( (string) $item['url'] ) . '">' . '<span class="po-jobcard-ico">' . paintops_action_icon( (string) $item['key'] ) . '</span>' . $lbl . '</a>';
    };
    if ( function_exists( 'paintops_add_inline_script' ) ) {
        paintops_add_inline_script( '(function(){function fit(){document.querySelectorAll(".po-jobcard-lbl[data-po-short]").forEach(function(l){var a=l.closest(".po-jobcard-act");if(!a){return;}l.textContent=l.getAttribute("data-po-long");if(l.scrollWidth>a.clientWidth+1){l.textContent=l.getAttribute("data-po-short");}});}fit();window.addEventListener("resize",fit);if(document.fonts&&document.fonts.ready){document.fonts.ready.then(fit);}})();' );
    }
    $overview_item = [
        'key' => 'overview',
        'url' => paintops_admin_url( [
            'viewEid' => $job_id,
        ] ),
    ];
    ob_start();
    ?>
    <div class="po-jobcard po-job-actions-bar">
        <div class="po-jobcard-head">
            <div class="po-jobcard-text">
                <p class="po-jobcard-where po-bar-where"><?php 
    echo esc_html( $eyebrow );
    ?></p>
                <p class="po-jobcard-title"><?php 
    echo esc_html( $title );
    ?></p>
                <?php 
    if ( $sub !== '' ) {
        ?><p class="po-jobcard-sub notranslate" translate="no"><?php 
        echo esc_html( $sub );
        ?></p><?php 
    }
    ?>
            </div>
            <span class="po-jobcard-pill <?php 
    echo esc_attr( $pill_class );
    ?>"><?php 
    echo esc_html( $pill );
    ?></span>
        </div>
        <div class="po-jobcard-acts">
            <?php 
    echo wp_kses( $act( $overview_item, __( 'View', 'paintops' ), $active_key === 'overview' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
            <?php 
    if ( isset( $items['expense'] ) ) {
        echo wp_kses( $act( $items['expense'], __( 'Expense', 'paintops' ), $active_key === 'expense' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>
            <?php 
    if ( isset( $items['photos'] ) ) {
        echo wp_kses( $act( $items['photos'], __( 'Notes', 'paintops' ), $active_key === 'photos' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>
            <?php 
    if ( isset( $items['directions'] ) ) {
        echo wp_kses( $act(
            $items['directions'],
            __( 'Directions', 'paintops' ),
            false,
            'po-jobcard-go',
            __( 'Map', 'paintops' )
        ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>
            <?php 
    if ( $group['toggle'] !== '' ) {
        ?>
            <div class="pv-more-wrap po-jobcard-more">
                <?php 
        // the toggle's gear becomes three dots here (kses lower-cased
        // viewBox in the toggle, so match the whole svg, not the icon string)
        echo wp_kses( (string) preg_replace(
            '~<svg class="po-act-ic"[^>]*>.*?</svg>~s',
            paintops_action_icon( 'dots' ),
            $group['toggle'],
            1
        ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
                <?php 
        echo wp_kses( $group['panel'], paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
            </div>
            <?php 
    }
    ?>
        </div>
    </div>
    <?php 
    return (string) ob_get_clean();
}

/**
 * Render a single flat gear dropdown containing every applicable
 * action for a job, used by the job list cards and Job Board cards,
 * which (unlike the Job View page) show one combined "Actions" menu
 * rather than two separate submenus.
 */
function paintops_render_job_actions_menu(  object $row, string $dom_id  ) : string {
    // Everything, derived. See paintops_job_action_keys().
    $group = paintops_build_job_actions_group(
        $row,
        paintops_job_action_keys( $row ),
        $dom_id,
        'Job actions'
    );
    if ( $group['toggle'] === '' ) {
        return '';
    }
    return '<div class="pv-quick-actions" style="margin:6px 0;">' . $group['toggle'] . '</div>' . $group['panel'];
}

/**
 * A small "make sure this is the right job" box, Customer, Address
 * (linked to a map search), and Scheduled date/time/duration, shown
 * right under the <h2> heading on every job sub-page (Financials, Add
 * Expense, Photos, Create Quote, Schedule Follow-Up). Mike's point: it's
 * easy to land on one of these pages, get pulled away, and come back
 * to add photos/hours/an expense to what you assume is still the same
 * job, so every one of these single-job forms gets the same at-a-
 * glance reminder of whose job this actually is.
 *
 * $include_scheduled defaults true, but the Schedule Follow-Up form
 * passes false: $row there is the *parent* job being followed up on,
 * so its own startYear/Time is the original visit's schedule, not the
 * new one this form is about to create, showing it would look like
 * the new visit's date rather than a stale, unrelated one.
 */
/**
 * "Jul 18th, 2026 07:00 for 4 days", the schedule line shown on the job
 * view's glance box and the Jobs page Today widget (2026-07-22), built
 * in ONE place so the two can't drift. Empty string when the record has
 * no start date. Naive date()/mktime() on the stored wall-clock values,
 * per the plugin's timezone convention.
 */
function paintops_job_scheduled_text(  object $row  ) : string {
    if ( (int) ($row->startYear ?? 0) <= 0 ) {
        return '';
    }
    $dateText = paintops_fmt_date( mktime(
        0,
        0,
        0,
        (int) ($row->startMonth ?? 1),
        (int) ($row->startDay ?? 1),
        (int) $row->startYear
    ) );
    $startTime = trim( (string) ($row->startTime ?? '') );
    $reqDays = (int) ($row->reqDays ?? 0);
    if ( $reqDays === 1 ) {
        $reqDaysText = ' ' . __( 'for 1 day', 'paintops' );
    } elseif ( $reqDays > 1 ) {
        $reqDaysText = ' ' . sprintf( 
            /* translators: %d: number of scheduled days */
            __( 'for %d days', 'paintops' ),
            $reqDays
         );
    } else {
        $reqDaysText = ' ' . __( 'for < a day', 'paintops' );
    }
    return trim( $dateText . ' ' . $startTime ) . $reqDaysText;
}

function paintops_render_job_customer_summary(  object $row, bool $include_scheduled = true  ) : string {
    $custName = trim( ($row->custFirst ?? '') . ' ' . ($row->custLast ?? '') );
    // (2026-07-19, Mike's call) The Address row (with its maps link) was
    // dropped from this glance block: it renders only on job SUB-pages
    // (Financials, Notes & Photos, Add Expense, the quote form), where
    // the address is noise, the job view itself still shows the address
    // and Directions. In its place, the Scheduled row carries a View Job
    // link back to the full job.
    $scheduledText = ( $include_scheduled ? paintops_job_scheduled_text( $row ) : '' );
    if ( $custName === '' && $scheduledText === '' ) {
        return '';
    }
    ob_start();
    ?>
    <div class="cs-financial-box pv-glance-inline" style="margin-bottom:18px;padding:12px 20px;">
        <?php 
    if ( $custName !== '' ) {
        ?>
            <div class="pv-glance-row"><strong><?php 
        esc_html_e( 'Customer:', 'paintops' );
        ?></strong> <span translate="no" class="notranslate"><?php 
        echo esc_html( $custName );
        ?></span></div>
        <?php 
    }
    ?>
        <?php 
    /* No View Job link here (2026-07-19, Mike's call, same
       day it was added): every sub-page showing this block
       already carries a correctly-labeled "Back to Quote /
       Job / Estimate / Bid" link at the top, so the extra
       link was a duplicate with a worse label. */
    ?>
        <?php 
    if ( $scheduledText !== '' ) {
        ?>
            <div class="pv-glance-row"><strong><?php 
        esc_html_e( 'Scheduled:', 'paintops' );
        ?></strong> <?php 
        echo esc_html( $scheduledText );
        ?></div>
        <?php 
    }
    ?>
    </div>
    <?php 
    return ob_get_clean();
}

/**
 * Shared job-view card. $row is a full row from the jobs table.
 * $opts:
 *   'is_staff' (bool) - show edit links, quote/invoice IDs, and the
 *                        audit fields (added by / created / updated).
 *                        Defaults false (the painter-safe rendering).
 */
function paintops_render_job_view_card(  $row, array $opts = []  ) : string {
    $is_staff = !empty( $opts['is_staff'] );
    $startTime = trim( (string) $row->startTime );
    if ( $startTime !== '' && strpos( $startTime, ':' ) === false ) {
        $startTime = str_pad(
            $startTime,
            2,
            '0',
            STR_PAD_LEFT
        ) . ':00';
    }
    $dateString = "{$row->startMonth} {$row->startDay}, {$row->startYear} {$startTime}";
    $target = DateTime::createFromFormat( 'n j, Y H:i', $dateString, wp_timezone() );
    if ( !$target instanceof DateTime ) {
        // A blank or malformed arrival time makes createFromFormat() return
        // false (it needs H:i), and $now->diff(false) is a fatal TypeError on
        // PHP 8 that white-screens the whole job view. Fall back to the date
        // at midnight so a job with a date but no time still renders; a truly
        // unscheduled job (year 0) stays false and is handled below.
        $target = DateTime::createFromFormat( 'n j, Y H:i', "{$row->startMonth} {$row->startDay}, {$row->startYear} 00:00", wp_timezone() );
    }
    $hasSchedule = $target instanceof DateTime && (int) $row->startYear > 0;
    $dateText = ( $hasSchedule ? paintops_painter_date( 'M jS, Y', strtotime( "{$row->startYear}-{$row->startMonth}-{$row->startDay}" ) ) : __( 'Not scheduled yet', 'paintops' ) );
    $now = new DateTime('now', wp_timezone());
    // "Started X ago" / "Arrive in X" line, only when the job has a real
    // scheduled date to compare against. Two most significant units (Mike
    // 2026-07-23: DateInterval->d is only the days component, so months/years
    // were dropped; "8 months, 18 days" now).
    // A finished job has no arrival to count down to (2026-10-01, Codex:
    // job #58 was marked completed before its scheduled start and still
    // read "Arrive in 12 days"). Completed wins over the schedule.
    $po_is_done = (int) ($row->completed ?? 0) === 1 || (string) ($row->job_status ?? '') === 'completed';
    if ( $po_is_done ) {
        $po_done_ts = ( !empty( $row->completed_date ) ? strtotime( (string) $row->completed_date ) : false );
        $arriveBy = ( $po_done_ts ? sprintf( 
            /* translators: %s: the completion date */
            __( 'Completed %s', 'paintops' ),
            ( function_exists( 'paintops_fmt_date' ) ? paintops_fmt_date( $po_done_ts ) : gmdate( 'M j, Y', $po_done_ts ) )
         ) : __( 'Completed', 'paintops' ) );
    } elseif ( $hasSchedule ) {
        $po_started = $target < $now;
        $diff = $now->diff( $target );
        // Whole calendar days once it is more than a day away, the way the
        // Status line counts ("Starts in 7 days"); it used to read "Arrive in
        // 6 days, 20 hours" beside it (audit 2026-10-13). Hours and minutes
        // only inside the last day.
        $pvDayDiff = ( new DateTime($now->format( 'Y-m-d' ), wp_timezone()) )->diff( new DateTime($target->format( 'Y-m-d' ), wp_timezone()) );
        if ( (int) $pvDayDiff->days >= 1 ) {
            $diff = $pvDayDiff;
        }
        // Each unit is its own plural string so a translator can inflect it.
        $pvUnits = [
            'y' => _n_noop( '%d year', '%d years', 'paintops' ),
            'm' => _n_noop( '%d month', '%d months', 'paintops' ),
            'd' => _n_noop( '%d day', '%d days', 'paintops' ),
            'h' => _n_noop( '%d hour', '%d hours', 'paintops' ),
            'i' => _n_noop( '%d minute', '%d minutes', 'paintops' ),
        ];
        $parts = [];
        foreach ( $pvUnits as $pvProp => $pvUnit ) {
            $pvVal = (int) $diff->{$pvProp};
            if ( $pvVal > 0 ) {
                $parts[] = sprintf( translate_nooped_plural( $pvUnit, $pvVal, 'paintops' ), $pvVal );
            }
            if ( count( $parts ) === 2 ) {
                break;
            }
        }
        if ( !$parts ) {
            $parts[] = __( 'moments', 'paintops' );
        }
        $arriveBy = ( $po_started ? sprintf( 
            /* translators: %s: how long ago, e.g. "22 days" */
            __( 'Started %s ago', 'paintops' ),
            implode( ', ', $parts )
         ) : sprintf( 
            /* translators: %s: how far away, e.g. "2 months, 12 days" */
            __( 'Arrive in %s', 'paintops' ),
            implode( ', ', $parts )
         ) );
    } else {
        $arriveBy = __( 'Not scheduled yet', 'paintops' );
    }
    // For staff on an actual Job, the Complete/Not Complete pill is a
    // TOGGLE (Mike 2026-07-23): click flips it, both directions, behind a
    // confirm() and a nonce (handler in manage-jobs.php's viewEid route).
    // Workers and non-Job records keep the static pill.
    $pvCompleteIsOn = (int) $row->completed === 1;
    $pvCompleteClass = ( $pvCompleteIsOn ? 'job-badge-complete-yes' : 'job-badge-complete-no' );
    $pvCompleteLabel = ( $pvCompleteIsOn ? __( 'Complete', 'paintops' ) : __( 'Not Complete', 'paintops' ) );
    if ( $is_staff && (int) $row->jobType === 2 && function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() ) {
        // A tiny POST form styled as the same pill (2026-08-31): the old
        // GET link could be prefetched or double-requested, toggling the
        // job twice in a row so nothing seemed to stick (Mike's 1.0.273
        // stale-state report). Forms are never prefetched.
        $pvConfirm = ( $pvCompleteIsOn ? __( 'Mark this job as NOT complete?', 'paintops' ) : __( 'Mark this job complete?', 'paintops' ) );
        $pvTitle = ( $pvCompleteIsOn ? __( 'Click to mark as not complete', 'paintops' ) : __( 'Click to mark complete', 'paintops' ) );
        $isCompleted = '<form method="post" action="' . esc_url( paintops_admin_url( [
            'viewEid' => (int) $row->id,
        ] ) ) . '" style="display:inline;margin:0;" onsubmit="return confirm(' . esc_attr( wp_json_encode( $pvConfirm ) ) . ');">' . paintops_nonce_field(
            'paintops_toggle_complete_' . (int) $row->id,
            'paintops_toggle_nonce',
            true,
            false
        ) . '<button type="submit" name="paintopsToggleComplete" value="1" class="job-badge ' . $pvCompleteClass . '" style="margin-left:8px;vertical-align:middle;cursor:pointer;border:none;font-family:inherit;" title="' . esc_attr( $pvTitle ) . '">' . esc_html( $pvCompleteLabel ) . '</button>' . '</form>';
    } elseif ( (int) $row->jobType === 2 ) {
        $isCompleted = '<span class="job-badge ' . $pvCompleteClass . '" style="margin-left:8px;vertical-align:middle;">' . esc_html( $pvCompleteLabel ) . '</span>';
    } else {
        // A Request (quote/estimate/bid) has no meaningful complete state
        // (Mike 2026-07-23): no pill at all until it becomes a Job. A
        // record marked Not Won shows that instead.
        $isCompleted = ( (int) ($row->not_won ?? 0) === 1 ? '<span class="job-badge job-badge-muted" style="margin-left:8px;vertical-align:middle;">' . esc_html__( 'Not Won', 'paintops' ) . '</span>' : '' );
    }
    // Balance badge (2026-07-22, Mike): a Job shows what's still owed right
    // in its header, same canonical summary the board cards use. Dollar
    // amounts only for viewers with the financials opt-in. On Pro the
    // Balance Due badge links straight to the Payments log on the
    // Financials page; on free (which has no Financials page) a separate
    // Mark-as-Paid button renders below (staff view only), otherwise every
    // free job would show a balance forever with no way to clear it.
    $balanceBadge = '';
    $pvBalanceRemaining = 0.0;
    if ( (int) $row->jobType === 2 && function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials() && function_exists( 'paintops_job_financial_summary' ) ) {
        $pvFin = paintops_job_financial_summary( (int) $row->id );
        $pvGross = (float) ($pvFin['gross'] ?? 0);
        $pvBalanceRemaining = (float) ($pvFin['remaining_balance'] ?? 0);
        $pvCur = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
        if ( $pvGross > 0 ) {
            if ( $pvBalanceRemaining > 0.005 ) {
                $pvBalanceText = esc_html( sprintf( 
                    /* translators: %s: the amount still owed, with its currency symbol */
                    __( '%s Balance Due', 'paintops' ),
                    $pvCur . number_format( $pvBalanceRemaining, 2 )
                 ) );
                $balanceBadge = '<span class="job-badge job-badge-complete-no" style="margin-left:8px;vertical-align:middle;">' . $pvBalanceText . '</span>';
            } else {
                // An overpayment is named, not hidden under "Paid in full"
                // (audit 2026-10-13).
                $pvOver = (float) ($pvFin['overpaid_amount'] ?? 0);
                $balanceBadge = '<span class="job-badge job-badge-complete-yes" style="margin-left:8px;vertical-align:middle;">' . (( $pvOver > 0.005 ? esc_html( sprintf( 
                    /* translators: %s: the overpaid amount, with its currency symbol */
                    __( 'Paid in full, %s over', 'paintops' ),
                    $pvCur . number_format( $pvOver, 2 )
                 ) ) : esc_html__( 'Paid in full', 'paintops' ) )) . '</span>';
            }
        }
    }
    $isJobType = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : (( $row->jobType == 1 ? 'Quote' : 'Job' )) );
    if ( $row->reqDays == 1 ) {
        $reqDaysText = ' ' . __( 'for 1 day', 'paintops' );
    } elseif ( $row->reqDays > 1 ) {
        $reqDaysText = ' ' . sprintf( 
            /* translators: %d: number of scheduled days */
            __( 'for %d days', 'paintops' ),
            (int) $row->reqDays
         );
    } else {
        $reqDaysText = ' ' . __( 'for < a day', 'paintops' );
    }
    $address = $row->custServiceAddress . ', ' . $row->custServiceCity . ' ' . (string) ($row->custServiceState ?? '') . ' ' . $row->custServiceZip;
    $address = preg_replace( '/\\s+/', ' ', $address );
    // collapse the extra space when custServiceState is blank
    $map_url = "https://www.google.com/maps/search/?api=1&query=" . urlencode( $address );
    // Assigned team members for the "Workers:" glance row. Each shows the
    // person's nickname (falling back to display name), plus one-tap Call
    // and Text links when they've saved an opt-in phone number under
    // PaintClarity > Painters/Helpers, so others assigned to this same job
    // can reach them on site. The job view is already access-controlled to
    // staff + workers assigned to this job, so these numbers are never
    // exposed to customers.
    $userIds = paintops_parse_worker_ids( $row->reqWorkers ?? '' );
    $current_uid = get_current_user_id();
    $teamMembersHtml = '';
    foreach ( $userIds as $userId ) {
        $userId = (int) $userId;
        $label = ( function_exists( 'paintops_worker_display_label' ) ? paintops_worker_display_label( $userId ) : '' );
        if ( $label === '' ) {
            $u = get_userdata( $userId );
            $label = ( $u ? $u->display_name : '' );
        }
        if ( $label === '' ) {
            continue;
        }
        $is_self = $userId === (int) $current_uid;
        // Each worker renders as its own bordered chip (Mike 2026-07-22:
        // plain names ran together and were hard to tell apart), with the
        // YOU tag or Call/Text mini-pills grouped INSIDE the same capsule
        // so it stays compact. pv-team-nameonly evens out the right padding
        // on a chip with no inner pills.
        $memberExtras = '';
        if ( $is_self ) {
            // No point offering to call/text yourself; tag the chip instead
            // so it's clear which assigned worker is the person viewing.
            $memberExtras .= '<span class="pv-team-you">' . esc_html__( 'You', 'paintops' ) . '</span>';
        } else {
            $phone = ( function_exists( 'paintops_get_worker_phone' ) ? paintops_get_worker_phone( $userId ) : '' );
            $phoneDigits = ( $phone !== '' && function_exists( 'paintops_phone_href_digits' ) ? paintops_phone_href_digits( $phone ) : '' );
            if ( $phoneDigits !== '' ) {
                $memberExtras .= '<a class="pv-team-contact" href="tel:' . esc_attr( $phoneDigits ) . '" title="' . esc_attr( sprintf( 
                    /* translators: 1: painter name, 2: phone number */
                    __( 'Call %1$s (%2$s)', 'paintops' ),
                    $label,
                    $phone
                 ) ) . '">' . esc_html__( 'Call', 'paintops' ) . '</a>';
                $memberExtras .= '<a class="pv-team-contact" href="sms:' . esc_attr( $phoneDigits ) . '" title="' . esc_attr( sprintf( 
                    /* translators: 1: painter name, 2: phone number */
                    __( 'Text %1$s (%2$s)', 'paintops' ),
                    $label,
                    $phone
                 ) ) . '">' . esc_html__( 'Text', 'paintops' ) . '</a>';
            }
        }
        $memberHtml = '<span class="pv-team-member' . (( $memberExtras === '' ? ' pv-team-nameonly' : '' )) . '"><span class="pv-team-name notranslate" translate="no">' . esc_html( $label ) . '</span>' . $memberExtras . '</span>';
        $teamMembersHtml .= $memberHtml . ' ';
    }
    $addedByUser = ( (int) ($row->addedBy ?? 0) > 0 ? get_userdata( (int) $row->addedBy ) : false );
    $addedByName = ( $addedByUser ? $addedByUser->display_name : __( 'Unknown', 'paintops' ) );
    $categoryName = ( function_exists( 'paintops_get_category_details' ) ? paintops_get_category_details( $row->jobCat, 0 ) : '' );
    // The <h1> below reads "{type} #{id} {category} {title}". A job with no
    // resolvable category would make that "Job #1 Uncategorized Kitchen
    // repaint", so the heading drops the segment and lets the job's own
    // title carry the line. The More Details table further down still shows
    // "Uncategorized" under Job Category, where naming the state is the
    // point. (Before 2026-09-20 this printed "[0]" in the heading.)
    // paintops_job_display_title() is the shared rule; the alert rows, the
    // jobs board and the calendar feed compose the same string with it.
    $headingTitle = ( function_exists( 'paintops_job_display_title' ) ? paintops_job_display_title( $categoryName, (string) $row->jobTitle ) : trim( $categoryName . ' ' . (string) $row->jobTitle ) );
    $customerPhoneDigits = preg_replace( '/\\D+/', '', (string) $row->custPhone );
    $customerPhFm = ( function_exists( 'paintops_format_phone_number' ) ? paintops_format_phone_number( (string) $row->custPhone, 1 ) : esc_html( $row->custPhone ) );
    if ( $row->estimateID > 0 ) {
        $estLink = '<a href="' . paintops_href( [
            'estimates' => 1,
            'viewID'    => (int) $row->estimateID,
        ] ) . '">' . (int) $row->estimateID . '</a>';
    } else {
        $estLink = '<a href="' . paintops_href( [
            'estimates' => 1,
            'csaction'  => 'create',
            'jobID'     => (int) $row->id,
        ] ) . '">None</a>';
    }
    $invoiceLink = ( $row->invoiceID > 0 ? '<a href="' . paintops_href( [
        'invoices' => 1,
        'viewID'   => (int) $row->invoiceID,
    ] ) . '">' . (int) $row->invoiceID . '</a>' : 'None' );
    if ( function_exists( 'paintops_maps_api_key' ) && paintops_maps_api_key() !== '' ) {
        // Reuses $address (already built above from the actual address/
        // city/zip fields) instead of re-concatenating the pieces with a
        // hardcoded "FL", this plugin has no state field, and the
        // literal state was wrong for any business outside Florida.
        // urlencode() also fixes addresses containing "#", "&", or "+",
        // which previously broke or truncated the embed URL.
        $embed_src = esc_url( 'https://www.google.com/maps/embed/v1/place?key=' . paintops_maps_api_key() . '&q=' . urlencode( $address ) );
        $mapEmbedHtml = '<iframe width="100%" height="320" style="border:0;max-width:600px;" loading="lazy" allowfullscreen referrerpolicy="no-referrer-when-downgrade" src="' . $embed_src . '"></iframe>';
    } else {
        // No API key: the embedded preview needs one, but directions do not.
        // Google's Maps URLs API (maps/dir and maps/search with api=1) is
        // keyless and opens the maps app on a phone, so fall back to plain
        // links instead of an error, the actionable part still works.
        $addr_trim = trim( (string) $address );
        if ( $addr_trim !== '' ) {
            $dir_url = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode( $addr_trim );
            $search_url = 'https://www.google.com/maps/search/?api=1&query=' . urlencode( $addr_trim );
            $mapEmbedHtml = '<p style="margin:0;">' . '<a class="paintops-btn paintops-btn-secondary" target="_blank" rel="noopener noreferrer" href="' . esc_url( $dir_url ) . '"><span class="dashicons dashicons-location-alt" aria-hidden="true"></span> ' . esc_html__( 'Get Directions', 'paintops' ) . '</a> ' . '<a class="paintops-btn paintops-btn-secondary" target="_blank" rel="noopener noreferrer" href="' . esc_url( $search_url ) . '"><span class="dashicons dashicons-location" aria-hidden="true"></span> ' . esc_html__( 'View on Google Maps', 'paintops' ) . '</a>' . '</p>' . '<p class="description" style="margin-top:6px;">' . esc_html__( 'The inline map preview needs a Google Maps API key (PaintClarity > Settings). These links work without one and open the maps app.', 'paintops' ) . '</p>';
        } else {
            $mapEmbedHtml = '<p class="description" style="margin:0;">' . esc_html__( 'No service address on file for this job.', 'paintops' ) . '</p>';
        }
    }
    $paintColorsHtml = ( function_exists( 'paintops_render_paint_colors_list' ) ? paintops_render_paint_colors_list( (int) $row->id ) : '' );
    $jobPhotosHtml = ( function_exists( 'paintops_render_job_photos_list' ) ? paintops_render_job_photos_list( (int) $row->id ) : '' );
    $visitBadge = ( function_exists( 'paintops_visit_type_badge_html' ) ? paintops_visit_type_badge_html( (string) ($row->visit_type ?? 'original') ) : '' );
    $followupsHtml = ( function_exists( 'paintops_render_followups_section' ) ? paintops_render_followups_section( $row, $is_staff ) : '' );
    // Exclusions (labeled "Scope & Exclusions" in older comments/settings
    // names, but just "Exclusions" wherever it's displayed, the job
    // description above already is the scope, this field only ever holds
    // what's not included) lives on the quote/estimate itself (see
    // includes/estimates.php) rather than the job record, a job can go
    // through several estimate revisions before it's awarded, so this
    // pulls whichever one is most recent, the same one that was actually
    // sent to (or will be sent to) the customer.
    $scopeNotesHtml = '';
    global $wpdb;
    $latest_scope_notes = $wpdb->get_var( $wpdb->prepare( "SELECT scope_notes FROM %i WHERE jobID = %d AND scope_notes IS NOT NULL AND scope_notes != '' ORDER BY estID DESC LIMIT 1", paintops_table( 'estimates' ), (int) $row->id ) );
    if ( !empty( $latest_scope_notes ) ) {
        // Same helper the customer-facing quote uses, so the internal view
        // and the document the customer signs can never render the same
        // exclusions differently (1.2.044, when the field became rich text).
        $scopeNotesHtml = paintops_exclusions_to_html( (string) $latest_scope_notes );
    }
    // When this record is an awarded Job (not a quote/estimate/bid) that has a
    // quote attached, the most useful scope in the field is the quote's own
    // Description of Work (estDetails), the version actually sent to the
    // customer, shown above Exclusions. The plain Job Description is then
    // less needed up top, so it moves down into More Details.
    $has_quote = (int) ($row->estimateID ?? 0) > 0;
    $quoteScopeHtml = '';
    if ( $isJobType === 'Job' && $has_quote ) {
        $latest_details = $wpdb->get_var( $wpdb->prepare( "SELECT estDetails FROM %i WHERE jobID = %d AND estDetails IS NOT NULL AND estDetails != '' ORDER BY estID DESC LIMIT 1", paintops_table( 'estimates' ), (int) $row->id ) );
        if ( !empty( $latest_details ) ) {
            $quoteScopeHtml = wp_kses_post( stripslashes( $latest_details ) );
        }
    }
    $moveJobDescToDetails = $quoteScopeHtml !== '';
    ob_start();
    ?>
    <?php 
    // .pv-quick-actions/.pv-more-toggle now live in job-style.php
    // (required on every app page), so both this page and the quote
    // view page (?estimates=1&viewID=X, see includes/estimates.php)
    // share one copy instead of drifting apart. Only the rules
    // specific to this page's own layout live in the page's own
    // stylesheet (assets/css/job-view-card.css), .pv-glance-row
    // also moved to job-style.php since paintops_render_job_customer_summary()
    // now reuses it on other job sub-pages too.
    paintops_enqueue_style( 'job-view-card' );
    ?>

    <?php 
    // THE CARD FIRST, THEN A SHORT HEADING (audit 2026-10-26 P3, decision 16a):
    // the card carries the number, the title, the customer and the day, so
    // the heading no longer repeats them; it names the record and holds the
    // badges. For a painter the Time Clock follows at once (decision 15c),
    // ahead of the status line and Mark Job Complete, so the bar's Check In
    // never lands on a page whose punch button sits under the bar.
    ?>
    <?php 
    // Every possible action for this job is defined once in
    // paintops_job_action_items() (job-view.php, above). Quick Actions
    // (Directions, Add Expense, Notes & Photos) stay as plain always-visible
    // links, these are reached for constantly, so no click-to-reveal step.
    // More Actions (Log Vehicle Expense, quote, edit, callback, Manage
    // Financials, call/text, less frequent) stays behind its gear toggle.
    // Manage Financials moved here to de-clutter the quick row. Each item
    // still re-checks its own permission inside paintops_job_action_items(),
    // so an assigned worker only ever sees the subset they're allowed to use.
    // Same shared bar every job sub-section uses, with the "View Job" tile
    // marked active here since this IS the record's overview (Mike 2026-09-10:
    // the overview tile should appear on the Job View page too, not just the
    // sub-pages, so the menu is identical everywhere).
    ?>
    <?php 
    echo wp_kses( paintops_render_job_actions_bar( $row, 'overview' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>

    <h1 class="job-title">
        <span class="job-id"><?php 
    echo esc_html( paintops_record_label_i18n( $isJobType ) );
    echo wp_kses( $visitBadge, paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo wp_kses( $isCompleted, paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo wp_kses( $balanceBadge, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></span>
    </h1>
    <?php 
    echo wp_kses( ( function_exists( 'paintops_screen_lead' ) ? paintops_screen_lead( 'job' ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>


    <?php 
    // Time Clock (check in / check out, see includes/job-checkin.php),
    // placed here, above the job details, because it's the first thing a
    // crew member needs on arrival. The box also self-gates (renders '' for
    // anyone who can't punch this job's clock, including when the shop-wide
    // Time Clock toggle is off), but we ALSO check that toggle here so the
    // job view never even calls the box when the feature is disabled. Belt
    // and suspenders: the toggle lives in paintops.php while the box's own
    // gate lives in job-checkin.php, so gating at this call site keeps the
    // job view honoring the setting even if an older job-checkin.php (from
    // before the toggle shipped, which carried no version bump) is deployed.
    $timeclock_on = !function_exists( 'paintops_timeclock_enabled' ) || paintops_timeclock_enabled();
    // Jobs only (Mike 2026-07-23): checking in to a not-yet-accepted
    // Request makes no sense, the box appears once it's a real Job.
    if ( $timeclock_on && (int) $row->jobType === 2 && function_exists( 'paintops_render_job_checkin_box' ) ) {
        echo wp_kses( paintops_render_job_checkin_box( (int) $row->id ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>

    <?php 
    // Muted meta line, not shouty body text, "Started 19 days, 14
    // hours, 34 minutes ago [Refresh Time]" at 120% with a bracketed
    // blue link read like debug output at the top of the page. Same
    // info, styled like the metadata it is; #777 is one of the inline
    // grays the Dark theme knows how to re-color.
    ?>
    <?php 
    if ( (int) $row->jobType === 2 ) {
        // "Started/Arrive in" only makes sense for a real Job (Mike 2026-07-23)
        ?>
    <div style="font-size:13px;color:#777;margin:2px 0 4px;">
        <?php 
        // The inline text-decoration:none that used to sit on this link is
        // gone (2026-09-15). Links in the content area carry an underline now,
        // and an inline style is the one thing a stylesheet rule cannot
        // override without !important. Same removal was made on the review-site
        // links in business.php, the two pipeline links, and the print link on
        // Job Financials. The ones deliberately LEFT are not text links: the
        // balance badge below, the whole-card link in the follow-ups list, the
        // green Pay button on an invoice, the login button, the calendar pill
        // and the whole-row receipt link.
        echo esc_html( $arriveBy );
        ?> &middot; <a href="#" class="po-refresh-link" style="font-weight:600;" onclick="location.reload(true); return false;"><?php 
        esc_html_e( 'Refresh status', 'paintops' );
        ?></a>
    </div>
    <?php 
    }
    ?>


    <?php 
    if ( !$is_staff && (int) $row->jobType === 2 && (int) $row->completed !== 1 ) {
        // Worker "Mark Complete" (2026-07-19): only on the worker view of
        // an active, not-yet-complete job; POST handled by the worker
        // ?viewEid= route in manage-jobs.php (job-scoped nonce, assignment
        // re-checked there via the route's own gate).
        ?>
    <?php 
        // data-paintops-offline-complete: with no signal the tap is kept on
        // the phone and sent when it is back (pwa-timeclock.js, backlog 3).
        // data-po-seen is the job's last-changed time as this page saw it,
        // so a queued tap is not applied to a job the office changed since.
        ?>
    <form method="post" style="margin:10px 0 4px;" data-paintops-offline-complete="<?php 
        echo (int) $row->id;
        ?>" data-po-seen="<?php 
        echo esc_attr( (string) ($row->updated_on ?? '') );
        ?>" onsubmit="return confirm('<?php 
        echo esc_js( __( 'Mark this job complete? The office will be notified.', 'paintops' ) );
        ?>');">
        <?php 
        paintops_nonce_field( 'paintops_worker_complete_' . (int) $row->id, 'paintops_worker_complete_nonce' );
        ?>
        <input type="hidden" name="job_id" value="<?php 
        echo (int) $row->id;
        ?>">
        <button type="submit" name="paintops_worker_complete" value="1" class="paintops-btn paintops-btn-primary">&#10003; <?php 
        esc_html_e( 'Mark Job Complete', 'paintops' );
        ?></button>
    </form>
    <?php 
    }
    ?>

    <?php 
    if ( $is_staff && (int) $row->jobType === 1 ) {
        // 1.2.095: the big button follows the next step. Create the document
        // first, then email it, then mark that the customer said yes.
        $po_doc_word = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : 'Quote' );
        $po_has_doc = (int) ($row->estimateID ?? 0) > 0;
        $po_sent = $po_has_doc && function_exists( 'paintops_quote_last_send' ) && paintops_quote_last_send( (int) $row->id, (int) $row->estimateID );
        if ( !$po_has_doc ) {
            $po_create = paintops_admin_url( [
                'estimates' => 1,
                'csaction'  => 'create',
                'jobID'     => (int) $row->id,
            ] );
            ?>
    <a class="paintops-btn paintops-btn-primary po-request-next" style="margin:10px 0 4px;display:inline-block;" href="<?php 
            echo esc_url( $po_create );
            ?>"><?php 
            echo esc_html( sprintf( 
                /* translators: %s: Quote, Estimate or Bid */
                __( 'Create %s', 'paintops' ),
                $po_doc_word
             ) );
            ?></a>
        <?php 
        } elseif ( !$po_sent ) {
            $po_email = paintops_admin_url( [
                'estimates' => 1,
                'csaction'  => 'send',
                'getEstId'  => (int) $row->estimateID,
            ] );
            ?>
    <a class="paintops-btn paintops-btn-primary po-request-next" style="margin:10px 0 4px;display:inline-block;" href="<?php 
            echo esc_url( $po_email );
            ?>"><?php 
            echo esc_html( sprintf( 
                /* translators: %s: Quote, Estimate or Bid */
                __( 'Email %s', 'paintops' ),
                $po_doc_word
             ) );
            ?></a>
        <?php 
        }
        ?>
    <?php 
        if ( $po_has_doc ) {
            ?>
    <form method="post" style="margin:10px 0 4px;display:inline-block;" onsubmit="return confirm('<?php 
            echo esc_js( __( 'Record that the customer said yes? This turns the request into a Job.', 'paintops' ) );
            ?>');">
        <?php 
            paintops_nonce_field( 'paintops_mark_won_action', 'paintops_mark_won_nonce' );
            ?>
        <input type="hidden" name="job_id" value="<?php 
            echo (int) $row->id;
            ?>">
        <button type="submit" name="paintops_mark_won" value="1" class="paintops-btn po-request-next <?php 
            echo ( $po_sent ? 'paintops-btn-primary' : 'paintops-btn-secondary' );
            ?>"><?php 
            esc_html_e( 'Customer said yes', 'paintops' );
            ?></button>
    </form>
    <?php 
        }
        ?>
    <?php 
        if ( $po_has_doc && (int) ($row->not_won ?? 0) !== 1 ) {
            ?>
    <form method="post" style="margin:10px 0 4px 6px;display:inline-block;" onsubmit="return confirm('<?php 
            echo esc_js( __( 'Record that the customer said no? It moves to the Not Won drawer on the Job Board, where it can be revived later.', 'paintops' ) );
            ?>');">
        <?php 
            paintops_nonce_field( 'paintops_mark_not_won_action', 'paintops_mark_not_won_nonce' );
            ?>
        <input type="hidden" name="job_id" value="<?php 
            echo (int) $row->id;
            ?>">
        <button type="submit" name="paintops_mark_not_won" value="1" class="paintops-btn paintops-btn-secondary"><?php 
            esc_html_e( 'Customer said no', 'paintops' );
            ?></button>
    </form>
    <?php 
        }
        ?>
    <?php 
        if ( $po_sent && function_exists( 'paintops_quote_sent_label' ) ) {
            $po_sent_line = paintops_quote_sent_label( (int) $row->id, (int) ($row->estimateID ?? 0), $po_doc_word );
            if ( $po_sent_line !== '' ) {
                echo '<p class="po-quote-sent-line" style="margin:6px 0 0;">' . esc_html( $po_sent_line ) . '</p>';
            }
        }
        ?>
    <?php 
    }
    ?>

    <?php 
    // Communications log moved DOWN next to the Map drawer (Mike
    // 2026-07-22: useful record, rarely opened, didn't earn a top slot).
    // See right above the Map <details> further down.
    ?>

    <?php 
    // "Where does this job stand in time" status chip (Mike 2026-07-22):
    // the page told you everything about the job except whether it's
    // upcoming, mid-run, or past. Jobs only; a Request's stage lives on
    // the Job Board. Date math on the scheduled start + reqDays.
    $jobStatusLine = '';
    if ( (int) $row->jobType === 2 && (int) $row->startYear > 2000 && (int) $row->startMonth >= 1 && (int) $row->startDay >= 1 ) {
        $psDays = max( (int) $row->reqDays, 1 );
        $psStart = mktime(
            0,
            0,
            0,
            (int) $row->startMonth,
            (int) $row->startDay,
            (int) $row->startYear
        );
        $psToday = strtotime( gmdate( 'Y-m-d', current_time( 'timestamp' ) ) );
        $psDiff = (int) floor( ($psToday - $psStart) / DAY_IN_SECONDS );
        if ( (int) ($row->completed ?? 0) === 1 ) {
            $jobStatusLine = '<span class="pv-status-chip pv-status-done">' . esc_html__( 'Completed', 'paintops' ) . '</span>';
        } elseif ( $psDiff < 0 ) {
            $inDays = -$psDiff;
            $jobStatusLine = '<span class="pv-status-chip pv-status-upcoming">' . esc_html( ( $inDays === 1 ? __( 'Starts tomorrow', 'paintops' ) : sprintf( 
                /* translators: %d: number of days until the job starts */
                __( 'Starts in %d days', 'paintops' ),
                $inDays
             ) ) ) . '</span>';
        } elseif ( $psDiff < $psDays ) {
            $jobStatusLine = '<span class="pv-status-chip pv-status-active">' . esc_html( ( $psDays === 1 ? __( 'In progress today', 'paintops' ) : sprintf( 
                /* translators: 1: the day number within the job, 2: the number of scheduled days */
                __( 'Day %1$d of %2$d', 'paintops' ),
                $psDiff + 1,
                $psDays
             ) ) ) . '</span>';
        } else {
            $jobStatusLine = '<span class="pv-status-chip pv-status-past">' . esc_html( sprintf( 
                /* translators: %s: the date the scheduled days ended */
                __( 'Scheduled days ended %s', 'paintops' ),
                paintops_fmt_date( $psStart + ($psDays - 1) * DAY_IN_SECONDS )
             ) ) . '</span>';
        }
    }
    ?>
    <div class="cs-financial-box">
        <?php 
    // Job Pulse beside the status chip (Mike 2026-09-16). It was only
    // reachable from More Actions, which buries the one screen that
    // reads this job's money, and the status chip is exactly where
    // someone is already asking "how is this job doing?". Gated
    // identically to the More Actions entry and to the Financials
    // page it shares its numbers with, never more loosely.
    $pvPulseLink = '';
    if ( function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials() && function_exists( 'paintops_pro_code_present' ) ) {
        $pvPulseUrl = paintops_admin_url( [
            'jobPulse' => (int) $row->id,
        ] );
        $pvPulseIsPro = false;
        $pvPulseLink = ' <a class="pv-pulse-link" href="' . esc_url( $pvPulseUrl ) . '" title="' . esc_attr__( 'See how this job is tracking against its quote, hours, and profit', 'paintops' ) . '">' . esc_html__( 'Job Pulse', 'paintops' ) . (( $pvPulseIsPro ? '' : ' <sup class="pro-badge">Pro</sup>' )) . '</a>';
    }
    ?>
        <?php 
    if ( $jobStatusLine !== '' || $pvPulseLink !== '' ) {
        ?>
            <div class="pv-glance-row"><strong><?php 
        esc_html_e( 'Status:', 'paintops' );
        ?></strong> <?php 
        echo wp_kses( $jobStatusLine . $pvPulseLink, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
        <?php 
    }
    ?>
        <?php 
    // Customer contact is a two-click reveal (Mike 2026-07-22):
    // tapping the NAME shows the Call/Text pills, so a pocket
    // tap can't dial the customer. Workers keep one-tap pills,
    // a stray call to a coworker is understood.
    ?>
        <div class="pv-glance-row"><strong><?php 
    esc_html_e( 'Customer:', 'paintops' );
    ?></strong>
            <?php 
    if ( $customerPhoneDigits !== '' ) {
        ?>
                <span class="pv-cust-toggle" onclick="var c=document.getElementById('pv-custc-<?php 
        echo (int) $row->id;
        ?>'); var open=(c.style.display==='none'); c.style.display=open?'':'none'; var ch=this.querySelector('.pv-more-chevron'); if(ch){ch.innerHTML=open?'&#9652;':'&#9662;';}" title="<?php 
        esc_attr_e( 'Show call/text options', 'paintops' );
        ?>"><span translate="no" class="notranslate"><?php 
        echo esc_html( trim( $row->custFirst . ' ' . $row->custLast ) );
        ?></span> <span class="pv-more-chevron">&#9662;</span></span>
                <span id="pv-custc-<?php 
        echo (int) $row->id;
        ?>" style="display:none;">
                    <a class="pv-team-contact" href="tel:<?php 
        echo esc_attr( $customerPhoneDigits );
        ?>" data-po-comm="call" data-po-job="<?php 
        echo (int) $row->id;
        ?>" data-po-recipient="<?php 
        echo esc_attr( $customerPhoneDigits );
        ?>" data-po-src="job page" title="<?php 
        echo esc_attr( sprintf( 
            /* translators: 1: customer name, 2: phone number */
            __( 'Call %1$s (%2$s)', 'paintops' ),
            trim( $row->custFirst . ' ' . $row->custLast ),
            wp_strip_all_tags( $customerPhFm )
         ) );
        ?>"><?php 
        esc_html_e( 'Call', 'paintops' );
        ?></a>
                    <a class="pv-team-contact" href="sms:<?php 
        echo esc_attr( $customerPhoneDigits );
        ?>" data-po-comm="text" data-po-job="<?php 
        echo (int) $row->id;
        ?>" data-po-recipient="<?php 
        echo esc_attr( $customerPhoneDigits );
        ?>" data-po-src="job page" title="<?php 
        echo esc_attr( sprintf( 
            /* translators: 1: customer name, 2: phone number */
            __( 'Text %1$s (%2$s)', 'paintops' ),
            trim( $row->custFirst . ' ' . $row->custLast ),
            wp_strip_all_tags( $customerPhFm )
         ) );
        ?>"><?php 
        esc_html_e( 'Text', 'paintops' );
        ?></a>
                </span>
            <?php 
    } else {
        ?>
                <span translate="no" class="notranslate"><?php 
        echo esc_html( trim( $row->custFirst . ' ' . $row->custLast ) );
        ?></span>
            <?php 
    }
    ?>
        </div>
        <?php 
    // Plain text address (Mike 2026-07-22): the Directions tile
    // sits right above this box, the map-search link duplicated
    // it and invited accidental taps.
    ?>
        <div class="pv-glance-row"><strong><?php 
    esc_html_e( 'Address:', 'paintops' );
    ?></strong> <span translate="no" class="notranslate"><?php 
    echo esc_html( $address );
    ?></span></div>
        <div class="pv-glance-row"><strong><?php 
    esc_html_e( 'Scheduled:', 'paintops' );
    ?></strong> <?php 
    echo esc_html( $dateText . ' ' . $row->startTime . $reqDaysText );
    ?></div>
        <?php 
    if ( trim( $teamMembersHtml ) !== '' ) {
        ?>
            <div class="pv-glance-row"><strong><?php 
        esc_html_e( 'Painters:', 'paintops' );
        ?></strong> <?php 
        echo wp_kses( trim( $teamMembersHtml ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
        <?php 
    }
    ?>
        <?php 
    // A painter's line to the office (audit 2026-09-29). Empty for staff.
    ?>
        <?php 
    $officeLinks = ( function_exists( 'paintops_office_contact_links' ) ? paintops_office_contact_links( $row, 'job page' ) : '' );
    ?>
        <?php 
    if ( $officeLinks !== '' ) {
        ?>
            <div class="pv-glance-row"><strong><?php 
        esc_html_e( 'Office:', 'paintops' );
        ?></strong> <?php 
        echo wp_kses( $officeLinks, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
        <?php 
    }
    ?>

        <?php 
    if ( $moveJobDescToDetails ) {
        ?>
            <div class="job-desc" style="margin-top:14px;">
                <strong><?php 
        esc_html_e( 'Description of Work:', 'paintops' );
        ?></strong><br><br>
                <?php 
        echo wp_kses( $quoteScopeHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
            </div>
        <?php 
    } else {
        ?>
            <?php 
        // An empty description used to print the heading and nothing
        // under it, which reads as a page that failed to load rather
        // than a field nobody filled in (Mike 2026-09-15). Staff get
        // the prompt and a link straight to the edit form, same
        // treatment as the empty Master Notes box below. A worker, who
        // cannot edit the job, gets no heading at all: an empty label
        // is noise to someone who can do nothing about it.
        $jobDescText = trim( stripslashes( (string) $row->jobDesc ) );
        ?>
            <?php 
        if ( $jobDescText !== '' ) {
            ?>
            <p class="job-desc" style="margin-top:14px;">
                <strong><?php 
            esc_html_e( 'Job Description:', 'paintops' );
            ?></strong><br><br>
                <?php 
            echo wp_kses( nl2br( esc_html( $jobDescText ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?>
            </p>
            <?php 
        } elseif ( $is_staff ) {
            ?>
            <p class="job-desc" style="margin-top:14px;">
                <strong><?php 
            esc_html_e( 'Job Description:', 'paintops' );
            ?></strong><br><br>
                <span style="color:var(--po-text-muted,#888);">Empty. <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'editEid' => (int) $row->id,
            ] ) );
            ?>">Add a description</a>.</span>
            </p>
            <?php 
        }
        ?>
        <?php 
    }
    ?>

        <?php 
    if ( $scopeNotesHtml !== '' ) {
        ?>
            <div class="job-desc" style="margin-top:14px;">
                <strong><?php 
        esc_html_e( 'Exclusions:', 'paintops' );
        ?></strong><br><br>
                <?php 
        echo wp_kses( $scopeNotesHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
            </div>
        <?php 
    }
    ?>
    </div>

    <?php 
    // Master Notes: pinned, always-visible crew reference (materials, door
    // codes, parking, pets, quiet hours). Anyone who can see this job reads
    // it; only staff edit (inline, via the paintops_save_job_master_notes
    // AJAX endpoint). Shown to staff even when empty (with an add prompt);
    // hidden from crew when empty.
    // stripslashes: legacy rows saved before the 2026-07-23 wp_unslash
    // fix in manage-jobs.php may hold escaped apostrophes.
    $masterNotesRaw = ( isset( $row->master_notes ) ? stripslashes( (string) $row->master_notes ) : '' );
    $hasMasterNotes = trim( $masterNotesRaw ) !== '';
    $mnEmptyPrompt = 'No master notes yet. Click Edit to add door codes, parking, pets, materials, and other on-site details.';
    if ( $is_staff || $hasMasterNotes ) {
        ?>
    <div class="cs-financial-box pv-master-notes" style="margin-top:18px;" id="pv-mn-<?php 
        echo (int) $row->id;
        ?>">
        <h3 style="margin-top:0;display:flex;align-items:center;gap:12px;"><?php 
        esc_html_e( 'Master Notes', 'paintops' );
        echo "\n";
        ?>
            <?php 
        if ( $is_staff ) {
            ?><button type="button" class="button pv-mn-edit" style="font-size:12px;line-height:1.6;"><?php 
            esc_html_e( 'Edit', 'paintops' );
            ?></button><?php 
        }
        ?>
        </h3>
        <div class="pv-mn-display"<?php 
        echo wp_kses( ( $hasMasterNotes ? '' : ' style="color:var(--po-text-muted,#888);"' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>><?php 
        echo wp_kses( ( $hasMasterNotes ? nl2br( esc_html( $masterNotesRaw ) ) : (( $is_staff ? esc_html( $mnEmptyPrompt ) : '' )) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
        <?php 
        if ( $is_staff ) {
            ?>
        <div class="pv-mn-editor" style="display:none;margin-top:8px;">
            <textarea class="pv-mn-textarea" rows="6" aria-label="<?php 
            esc_attr_e( 'Master notes for this job', 'paintops' );
            ?>" style="width:100%;box-sizing:border-box;" placeholder="Materials & supplies, gate/door code, parking, pets, quiet hours, etc."><?php 
            echo esc_textarea( $masterNotesRaw );
            ?></textarea>
            <p style="margin:8px 0 0;"><button type="button" class="paintops-btn paintops-btn-primary pv-mn-save"><?php 
            esc_html_e( 'Save Notes', 'paintops' );
            ?></button> <button type="button" class="paintops-btn paintops-btn-secondary pv-mn-cancel"><?php 
            esc_html_e( 'Cancel', 'paintops' );
            ?></button> <span class="pv-mn-status" style="margin-left:8px;font-size:13px;"></span></p>
        </div>
        <?php 
        }
        ?>
    </div>
    <?php 
        if ( $is_staff ) {
            // Master Notes inline editor wiring. Dynamic per card (box id, job
            // id, fresh nonce), so it goes through the scripts API as a captured
            // fragment rather than a script file; it prints with the footer
            // scripts, when the box markup above already exists.
            ob_start();
            ?>
    (function(){
        var box = document.getElementById('pv-mn-<?php 
            echo (int) $row->id;
            ?>');
        if (!box) { return; }
        var editBtn = box.querySelector('.pv-mn-edit'), editor = box.querySelector('.pv-mn-editor'),
            display = box.querySelector('.pv-mn-display'), ta = box.querySelector('.pv-mn-textarea'),
            saveBtn = box.querySelector('.pv-mn-save'), cancelBtn = box.querySelector('.pv-mn-cancel'),
            statusEl = box.querySelector('.pv-mn-status');
        var ajaxUrl = <?php 
            echo wp_json_encode( admin_url( 'admin-ajax.php' ) );
            ?>;
        var nonce = <?php 
            echo wp_json_encode( wp_create_nonce( 'paintops_job_master_notes' ) );
            ?>;
        var jobId = <?php 
            echo (int) $row->id;
            ?>;
        var emptyPrompt = <?php 
            echo wp_json_encode( $mnEmptyPrompt );
            ?>;
        function esc(s){ return String(s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
        function show(edit){ editor.style.display = edit ? '' : 'none'; display.style.display = edit ? 'none' : ''; if (editBtn) editBtn.style.display = edit ? 'none' : ''; }
        if (editBtn) { editBtn.addEventListener('click', function(){ show(true); ta.focus(); }); }
        cancelBtn.addEventListener('click', function(){ show(false); statusEl.textContent = ''; });
        saveBtn.addEventListener('click', function(){
            saveBtn.disabled = true; statusEl.textContent = 'Saving…';
            var b = new URLSearchParams();
            b.append('action', 'paintops_save_job_master_notes'); b.append('nonce', nonce);
            b.append('job_id', jobId); b.append('mode', 'replace'); b.append('notes', ta.value);
            fetch(ajaxUrl, {method:'POST', body:b, credentials:'same-origin'}).then(function(r){ return r.json(); }).then(function(res){
                saveBtn.disabled = false;
                if (!res || !res.success) { statusEl.textContent = (res && res.data && res.data.message) || 'Save failed.'; return; }
                var notes = (res.data && res.data.notes) || '';
                if (notes.trim() !== '') { display.innerHTML = esc(notes).replace(/\n/g, '<br>'); display.style.color = ''; }
                else { display.innerHTML = esc(emptyPrompt); display.style.color = 'var(--po-text-muted,#888)'; }
                statusEl.textContent = 'Saved.'; show(false);
            }).catch(function(){ saveBtn.disabled = false; statusEl.textContent = 'Could not reach the server.'; });
        });
    })();
    <?php 
            paintops_add_inline_script( (string) ob_get_clean() );
            ?>
    <?php 
        }
        ?>
    <?php 
    }
    ?>

    <?php 
    if ( $is_staff && function_exists( 'paintops_render_completed_job_sharing' ) ) {
        echo wp_kses( paintops_render_completed_job_sharing( $row ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    ?>

    <?php 
    if ( $paintColorsHtml !== '' ) {
        ?>
        <div style="margin-top:18px;"><?php 
        echo wp_kses( $paintColorsHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
    <?php 
    }
    ?>

    <?php 
    // Communications log (Mike 2026-07-21, moved down 2026-07-22):
    // staff-only record of outbound customer emails for this job (quote
    // sent, follow-up sent, invoice sent) so "did we already follow up,
    // and when?" has an answer on the job page. Lives with the other
    // rarely-opened drawers above the Map, restyled to the same
    // cs-fin-acc look with the count as its summary meta. Renders
    // nothing when empty (house convention). Deliberately NOT shown to
    // workers, it is customer-contact history, not field information.
    if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() && function_exists( 'paintops_get_job_communications' ) ) {
        $pv_comms = paintops_get_job_communications( (int) $row->id, 8 );
        // ALWAYS RENDERS NOW, including when empty. The old guard
        // (`if ($pv_comms)`) is why this log went unfound for months: a
        // drawer that disappears when it has nothing to say never teaches
        // anyone it exists, so the first time it appears you do not know
        // what it is. An empty state that names the feature and links to
        // the full page costs one line and fixes that.
        $pv_comms_url = paintops_admin_url( [
            'jobComms' => (int) $row->id,
        ] );
        $pv_comms_meta = ( $pv_comms ? count( $pv_comms ) . ' logged' : 'None yet' );
        echo wp_kses( '<details class="cs-fin-acc" style="margin-top:18px;"><summary><span class="cs-fin-acc-title">Communication History</span><span class="cs-fin-acc-meta">' . esc_html( $pv_comms_meta ) . '</span></summary><div class="cs-fin-acc-body">', paintops_kses_allowed_html(), paintops_kses_protocols() );
        if ( !$pv_comms ) {
            echo '<p style="margin:0 0 8px;font-size:13px;color:var(--po-text-muted,#777);">Nothing logged for this job yet. Quotes, invoices, payment reminders and review requests sent from PaintClarity land here on their own. Anything that happened elsewhere, a call, a text, a conversation on site, you record yourself.</p>';
        } else {
            echo '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
            foreach ( $pv_comms as $pv_cm ) {
                $pv_conf = ( function_exists( 'paintops_comm_confidence' ) ? paintops_comm_confidence( $pv_cm ) : [
                    'label'     => '',
                    'confirmed' => true,
                    'key'       => 'confirmed',
                ] );
                $pv_when = strtotime( (string) (( $pv_cm->occurred_at ?: $pv_cm->sent_at )) );
                $pv_in = (string) ($pv_cm->direction ?? 'out') === 'in';
                $pv_bg = ( !empty( $pv_conf['confirmed'] ) ? '#e4f0e6' : (( ($pv_conf['key'] ?? '') === 'opened' ? '#f6e4c4' : '#e7ecf2' )) );
                $pv_fg = ( !empty( $pv_conf['confirmed'] ) ? '#1f5b2c' : (( ($pv_conf['key'] ?? '') === 'opened' ? '#6d4a06' : '#3a4b5c' )) );
                echo '<tr style="border-bottom:1px solid var(--po-card-border,#eee);">' . '<td style="padding:6px 8px 6px 0;white-space:nowrap;vertical-align:top;">' . esc_html( ( $pv_when ? paintops_fmt_datetime( $pv_when ) : '' ) ) . '</td>' . '<td style="padding:6px 0 6px 8px;vertical-align:top;"><strong>' . esc_html( ( function_exists( 'paintops_comm_type_label' ) ? paintops_comm_type_label( (string) $pv_cm->comm_type ) : $pv_cm->comm_type ) ) . '</strong> ' . esc_html( ( $pv_in ? 'from ' : 'to ' ) ) . esc_html( $pv_cm->recipient ) . ' <span style="font-size:11px;font-weight:600;padding:1px 7px;border-radius:9px;background:' . esc_attr( $pv_bg ) . ';color:' . esc_attr( $pv_fg ) . ';white-space:nowrap;">' . esc_html( (string) ($pv_conf['label'] ?? '') ) . '</span>' . '<br><span style="color:var(--po-text-muted,#777);">' . esc_html( $pv_cm->subject ) . '</span></td>' . '</tr>';
            }
            echo '</table>';
        }
        echo '<p style="margin:10px 0 0;"><a href="' . esc_url( $pv_comms_url ) . '">Open the full log, and record a call, text or visit</a></p>';
        echo '</div></details>';
    }
    ?>
    <?php 
    // Map as a collapsed drawer (Mike 2026-07-22): usually already
    // seen, Directions covers navigation, and it saves a lot of
    // vertical space. NOTE (audit correction): browsers DO fetch an
    // iframe inside a closed <details>, so the perf win comes from
    // the loading="lazy" attribute on the iframe (off-viewport skip),
    // not from the drawer being closed.
    ?>
    <details class="cs-fin-acc" style="margin-top:18px;">
        <summary><span class="cs-fin-acc-title"><?php 
    esc_html_e( 'Map', 'paintops' );
    ?></span></summary>
        <div class="cs-fin-acc-body"><?php 
    echo wp_kses( $mapEmbedHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></div>
    </details>

    <?php 
    if ( $jobPhotosHtml !== '' ) {
        ?>
        <div style="margin-top:18px;"><?php 
        echo wp_kses( $jobPhotosHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
    <?php 
    }
    ?>

    <?php 
    if ( $followupsHtml !== '' ) {
        ?>
        <div style="margin-top:18px;"><?php 
        echo wp_kses( $followupsHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
    <?php 
    }
    ?>

    <?php 
    // More Details as a real accordion (Mike 2026-07-22), the same
    // cs-fin-acc drawer as the Financials page, replacing the old
    // toggle-link + hidden box. Keeps the pv-more-details class for
    // its table spacing rule.
    ?>
    <details class="cs-fin-acc pv-more-details" id="pv-more-<?php 
    echo (int) $row->id;
    ?>" style="margin-top:18px;">
        <summary><span class="cs-fin-acc-title"><?php 
    esc_html_e( 'More Details', 'paintops' );
    ?></span></summary>
        <div class="cs-fin-acc-body">
        <div class="cs-financial-box">
            <?php 
    if ( $moveJobDescToDetails && trim( (string) $row->jobDesc ) !== '' ) {
        ?>
            <p class="job-desc" style="margin-top:0;">
                <strong><?php 
        esc_html_e( 'Job Description:', 'paintops' );
        ?></strong><br><br>
                <?php 
        echo wp_kses( nl2br( esc_html( stripslashes( (string) $row->jobDesc ) ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
            </p>
            <?php 
    }
    ?>
            <table class="cs-fin-table">
                <tr><td><?php 
    esc_html_e( 'Job Category', 'paintops' );
    ?></td><td><?php 
    echo esc_html( $categoryName );
    ?></td></tr>
                <tr><td><?php 
    esc_html_e( 'Job Class', 'paintops' );
    ?></td><td><?php 
    echo esc_html( ( function_exists( 'paintops_get_job_class_name' ) ? paintops_get_job_class_name( $row->jobClass ) : '' ) );
    ?></td></tr>
                <tr><td><?php 
    esc_html_e( '# Days', 'paintops' );
    ?></td><td><?php 
    echo esc_html( (string) $row->reqDays );
    ?></td></tr>
                <tr><td><?php 
    esc_html_e( 'Customer Phone', 'paintops' );
    ?></td><td translate="no" class="notranslate"><?php 
    echo wp_kses( $customerPhFm, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></td></tr>
                <tr><td><?php 
    esc_html_e( 'Customer Email', 'paintops' );
    ?></td><td translate="no" class="notranslate"><?php 
    echo esc_html( $row->custEmail );
    ?></td></tr>
                <?php 
    if ( $is_staff ) {
        ?>
                    <tr><td><?php 
        echo esc_html( sprintf( 
            /* translators: %s: Quote, Estimate or Bid */
            __( '%s ID', 'paintops' ),
            paintops_record_label_i18n( paintops_doc_type_label( $row ) )
         ) );
        ?></td><td><?php 
        echo wp_kses( $estLink, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></td></tr>
                    <tr><td><?php 
        esc_html_e( 'Invoice ID', 'paintops' );
        ?></td><td><?php 
        echo wp_kses( $invoiceLink, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></td></tr>
                    <tr><td><?php 
        esc_html_e( 'Added By', 'paintops' );
        ?></td><td><?php 
        echo esc_html( $addedByName );
        ?></td></tr>
                    <tr><td><?php 
        esc_html_e( 'Job Added On', 'paintops' );
        ?></td><td><?php 
        // created_on is written in site time (1.2.078) and printed
        // in the site's date and time format (audit 2026-10-13).
        $po_add_ts = ( !empty( $row->created_on ) && strpos( (string) $row->created_on, '0000-00-00' ) !== 0 ? (int) strtotime( (string) $row->created_on ) : 0 );
        echo esc_html( ( $po_add_ts > 0 ? paintops_fmt_datetime( $po_add_ts ) : '' ) );
        ?></td></tr>
                    <tr><td><?php 
        esc_html_e( 'Last Updated On', 'paintops' );
        ?></td><td><?php 
        // The database writes this stamp from its own clock; read it in site time (paintops_db_stamp_to_site_ts).
        $po_upd_ts = ( !empty( $row->updated_on ) && function_exists( 'paintops_db_stamp_to_site_ts' ) ? paintops_db_stamp_to_site_ts( (string) $row->updated_on ) : 0 );
        echo esc_html( ( $po_upd_ts > 0 ? paintops_fmt_datetime( $po_upd_ts ) : (string) $row->updated_on ) );
        ?></td></tr>
                <?php 
    }
    ?>
            </table>
        </div>
        </div>
    </details>

    <?php 
    return ob_get_clean();
}

/**
 * Painter/Helper entry point: one job, read-only, no edit links, no
 * profit data, just what they need to show up and do the work.
 */
function paintops_render_worker_job_view(  int $job_id  ) : string {
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
    if ( !$row ) {
        return '<p>Job not found.</p>';
    }
    if ( !paintops_user_can_view_job( $job_id, $row ) ) {
        return '<div class="paintops-login-required"><p>You do not have access to this job.</p></div>';
    }
    return paintops_render_job_view_card( $row, [
        'is_staff' => false,
    ] );
}

/**
 * AJAX: save a job's Master Notes. Two modes:
 *   - 'replace' : overwrite with the submitted text (the inline editor on
 *     the job view).
 *   - 'append'  : append the submitted text to whatever is already there,
 *     separated by a blank line (the "Add to job notes" button on the AI
 *     materials list, over on the quote builder).
 * Editing is staff-only (crew can read master notes but not change them),
 * matching paintops_user_can_manage(). Returns the full saved notes so the
 * caller can refresh its display.
 */
function paintops_ajax_save_job_master_notes() : void {
    if ( !check_ajax_referer( 'paintops_job_master_notes', 'nonce', false ) ) {
        wp_send_json_error( [
            'message' => 'That request could not be verified, please refresh the page and try again.',
        ], 403 );
    }
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        wp_send_json_error( [
            'message' => 'Only staff can edit master notes.',
        ], 403 );
    }
    $job_id = (int) ($_POST['job_id'] ?? 0);
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
    if ( $job_id <= 0 ) {
        wp_send_json_error( [
            'message' => 'Missing job.',
        ], 400 );
    }
    global $wpdb;
    $jobs = paintops_table( 'jobs' );
    // Confirm the job exists before writing (a stale tab could post a
    // deleted job's id).
    $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d LIMIT 1", $jobs, $job_id ) );
    if ( $exists <= 0 ) {
        wp_send_json_error( [
            'message' => 'That job could not be found.',
        ], 404 );
    }
    $mode = ( ($_POST['mode'] ?? 'replace') === 'append' ? 'append' : 'replace' );
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the ternary whitelists the value to append or replace, raw input is never used
    $incoming = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
    if ( $mode === 'append' ) {
        $incoming = trim( $incoming );
        if ( $incoming === '' ) {
            wp_send_json_error( [
                'message' => 'There is nothing to add.',
            ] );
        }
        $current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT master_notes FROM %i WHERE id = %d", $jobs, $job_id ) );
        $notes = ( trim( $current ) === '' ? $incoming : rtrim( $current ) . "\n\n" . $incoming );
    } else {
        $notes = $incoming;
    }
    $result = $wpdb->update(
        $jobs,
        [
            'master_notes' => $notes,
            'updated_on'   => paintops_db_now(),
        ],
        [
            'id' => $job_id,
        ],
        ['%s', '%s'],
        ['%d']
    );
    if ( $result === false ) {
        wp_send_json_error( [
            'message' => 'Could not save the notes. Please try again.',
        ] );
    }
    wp_send_json_success( [
        'notes' => $notes,
    ] );
}

add_action( 'wp_ajax_paintops_save_job_master_notes', 'paintops_ajax_save_job_master_notes' );
/**
 * Worker home: "My Jobs" (2026-07-19, pre-launch audit P0 #5).
 *
 * A worker (non-staff) who opens the app with no route params used to hit
 * "You do not have access to this job.", a dead-end error, as their very
 * first screen, and their ONLY path to a job was the deep link in the
 * night-before email. This renders their actual landing page instead:
 * every not-completed record they're assigned to (jobs AND quote visits,
 * membership via the reqWorkers '#id#' convention), grouped Today /
 * Upcoming / Needs attention (past-dated or unscheduled, still open),
 * each row linking to the painter-safe ?viewEid= card they already know.
 * Mike's original scope call: today + upcoming + recent unfinished, not
 * completed history.
 *
 * 2026-07-25 (Mike: "show past jobs the painter was assigned to... may be
 * notes, receipts needed to be uploaded or verbal callbacks"): added a
 * collapsed "Past Jobs" drawer, closed by default so it doesn't bury the
 * still-open work above, listing every COMPLETED job/visit this worker
 * was on. A completed job's ?viewEid= card and its Add Receipt/Notes
 * actions were always reachable, paintops_user_can_view_job() only checks
 * assignment, never completed status, a painter just had no way to find
 * an old job again once it dropped out of Today/Upcoming; this is that
 * way back in. Follow-up visits (Callback/Punch List/Add-On) get a small
 * badge in both this drawer and the sections above, so a painter can spot
 * which of their old jobs was a callback at a glance. Called from the
 * worker gate in paintops_fetch_csjobs() (manage-jobs.php); the caller
 * handles styling includes and footer.
 */
function paintops_render_worker_home(  int $user_id  ) : string {
    global $wpdb;
    $needle = '%' . $wpdb->esc_like( '#' . $user_id . '#' ) . '%';
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i\n         WHERE completed != 1 AND reqWorkers LIKE %s\n         ORDER BY startYear DESC, startMonth DESC, startDay DESC\n         LIMIT 100", paintops_table( 'jobs' ), $needle ) );
    // Past Jobs drawer source: same assignment membership check, completed
    // jobs only, newest-scheduled first (there's no completed-at timestamp
    // on the table, startDate is the closest proxy to "most recently
    // worked").
    $past_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i\n         WHERE completed = 1 AND reqWorkers LIKE %s\n         ORDER BY startYear DESC, startMonth DESC, startDay DESC\n         LIMIT 100", paintops_table( 'jobs' ), $needle ) );
    $todayKey = (int) current_time( 'Ymd' );
    $today = [];
    $upcoming = [];
    $needsAttention = [];
    foreach ( (array) $rows as $row ) {
        $y = (int) $row->startYear;
        $m = (int) $row->startMonth;
        $d = (int) $row->startDay;
        $key = ( $y > 0 && $m > 0 && $d > 0 ? $y * 10000 + $m * 100 + $d : 0 );
        // A JOB spans max(reqDays, 1) days (same rule as the calendar and the
        // feed). Day 2 of a 4-day job is Today, not "Needs attention"
        // (2026-09-29 audit, P2: the home page said something was wrong on
        // every job past its first day).
        $endKey = $key;
        if ( $key > 0 && (int) $row->jobType === 2 ) {
            $span = max( 1, (int) ($row->reqDays ?? 1) );
            $endKey = (int) date( 'Ymd', strtotime( sprintf(
                '%04d-%02d-%02d',
                $y,
                $m,
                $d
            ) . ' +' . ($span - 1) . ' days' ) );
        }
        if ( $key === $todayKey || $key > 0 && $key < $todayKey && $endKey >= $todayKey ) {
            $today[] = $row;
        } elseif ( $key > $todayKey ) {
            $upcoming[] = $row;
        } else {
            // Past-dated but not completed, or never scheduled.
            $needsAttention[] = $row;
        }
    }
    // Upcoming reads soonest-first; the fetch sorted newest-first.
    $upcoming = array_reverse( $upcoming );
    // Same follow-up-visit labels paintops_render_worker_add_receipt_box()
    // uses to suggest logging an expense on the parent job; here they're
    // just a glance-able badge, not a link.
    $visit_type_badges = [
        'callback'   => __( 'Callback', 'paintops' ),
        'punch_list' => __( 'Punch List', 'paintops' ),
        'addon'      => __( 'Add-On', 'paintops' ),
    ];
    $card = function ( $row ) use($visit_type_badges) : string {
        $label = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : (( (int) $row->jobType === 1 ? __( 'Quote', 'paintops' ) : __( 'Job', 'paintops' ) )) );
        $dateText = ( (int) $row->startYear > 0 && (int) $row->startMonth > 0 && (int) $row->startDay > 0 ? paintops_painter_date( 'D, M jS', strtotime( sprintf(
            '%04d-%02d-%02d',
            (int) $row->startYear,
            (int) $row->startMonth,
            (int) $row->startDay
        ) ) ) : __( 'Not scheduled yet', 'paintops' ) );
        $place = trim( (string) $row->custServiceAddress . ', ' . (string) $row->custServiceCity );
        $visit_type = (string) ($row->visit_type ?? 'original');
        $badge = ( isset( $visit_type_badges[$visit_type] ) ? ' <span style="display:inline-block;font-size:11px;font-weight:600;color:#8a5a00;background:#fff8ec;border:1px solid #e0c36a;border-radius:4px;padding:1px 6px;margin-left:6px;vertical-align:middle;">' . esc_html( $visit_type_badges[$visit_type] ) . '</span>' : '' );
        return '<a href="' . esc_url( paintops_admin_url( [
            'viewEid' => (int) $row->id,
        ] ) ) . '"' . ' style="display:block;padding:12px 14px;margin:0 0 10px;border:1px solid var(--po-card-border,#ddd);border-radius:var(--po-radius,8px);background:var(--po-card-bg,#fff);text-decoration:none;color:var(--po-text,#333);">' . '<strong>' . esc_html( paintops_record_label_i18n( $label ) ) . ' ' . paintops_nt( esc_html( stripslashes( '#' . (int) $row->id . ' ' . (string) $row->jobTitle ) ) ) . '</strong>' . $badge . '<span style="display:block;font-size:13px;color:var(--po-text-muted,#667581);margin-top:3px;">' . paintops_nt( esc_html( $dateText ) ) . (( $place !== ',' && $place !== '' ? ' &middot; ' . paintops_nt( esc_html( trim( $place, ', ' ) ) ) : '' )) . '</span></a>';
    };
    // Today's card carries its two actions (the menu pass, 1.2.084, Mike's
    // option A): Check In (Check Out while checked in) opens the job, where
    // the Time Clock is, and Directions opens the painter's maps app.
    $todayCard = function ( $row ) use($card, $user_id) : string {
        $job_id = (int) $row->id;
        $open = ( function_exists( 'paintops_get_open_checkin' ) ? paintops_get_open_checkin( $job_id, $user_id ) : null );
        $dir = '';
        if ( function_exists( 'paintops_job_action_items' ) ) {
            foreach ( paintops_job_action_items( $row ) as $item ) {
                if ( ($item['key'] ?? '') === 'directions' && !empty( $item['url'] ) ) {
                    $dir = (string) $item['url'];
                    break;
                }
            }
        }
        $out = '<div class="po-today">' . $card( $row ) . '<div class="po-today-actions">';
        $out .= '<a class="po-today-btn ' . (( $open ? 'po-today-out' : 'po-today-in' )) . '" href="' . esc_url( paintops_admin_url( [
            'viewEid' => $job_id,
        ] ) ) . '">' . (( $open ? esc_html__( 'Check Out', 'paintops' ) : esc_html__( 'Check In', 'paintops' ) )) . '</a>';
        if ( $dir !== '' ) {
            $out .= '<a class="po-today-btn po-today-dir" href="' . esc_attr( $dir ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Directions', 'paintops' ) . '</a>';
        }
        return $out . '</div></div>';
    };
    $section = function (
        string $title,
        array $list,
        string $note = '',
        bool $today_mode = false
    ) use($card, $todayCard) : string {
        if ( !$list ) {
            return '';
        }
        $out = '<h3 style="margin:18px 0 8px;">' . esc_html( $title ) . '</h3>' . (( $note !== '' ? '<p class="po-section-note">' . esc_html( $note ) . '</p>' : '' ));
        foreach ( $list as $row ) {
            $out .= ( $today_mode ? $todayCard( $row ) : $card( $row ) );
        }
        return $out;
    };
    $body = $section(
        __( 'Today', 'paintops' ),
        $today,
        '',
        true
    ) . $section( __( 'Upcoming', 'paintops' ), $upcoming ) . $section( __( 'Needs attention', 'paintops' ), $needsAttention, __( 'Jobs past their scheduled day that are not marked complete.', 'paintops' ) );
    if ( $past_rows ) {
        $past_body = '';
        foreach ( $past_rows as $row ) {
            $past_body .= $card( $row );
        }
        $body .= '<details style="margin-top:18px;">' . '<summary style="cursor:pointer;font-weight:600;min-height:44px;display:flex;align-items:center;padding:4px 0;">' . esc_html( sprintf( 
            /* translators: %d: number of completed jobs this painter was on */
            __( 'Past Jobs (%d)', 'paintops' ),
            (int) count( $past_rows )
         ) ) . '</summary>' . '<div style="margin-top:10px;">' . '<p style="color:var(--po-text-muted,#667581);font-size:13px;margin-top:0;">' . esc_html__( 'Old jobs you were on, in case there\'s a note to leave, a receipt still to upload, or a callback to follow up on.', 'paintops' ) . '</p>' . $past_body . '</div>' . '</details>';
    }
    if ( $body === '' ) {
        $body = '<p style="color:var(--po-text-muted,#667581);">' . esc_html__( 'No jobs are assigned to you yet. When the office assigns you to a job, it will show up here (and you\'ll get an email the day before with the details).', 'paintops' ) . '</p>';
    }
    $po_t = paintops_screen_title_tag();
    // The greeting (the menu pass, 1.2.084): the date, "Hi Marcus", then the
    // lead sentence; My Jobs stays the bar's and the sheet's name for here.
    $po_who = get_userdata( $user_id );
    $po_first = ( $po_who ? trim( (string) $po_who->first_name ) : '' );
    if ( $po_first === '' && $po_who ) {
        $po_first = trim( (string) strtok( (string) $po_who->display_name, ' ' ) );
    }
    $po_date = paintops_painter_date( 'D, M j', (int) current_time( 'timestamp' ) );
    return '<div class="job-form"><p class="po-home-date notranslate" translate="no">' . esc_html( $po_date ) . '</p>' . '<' . $po_t . ' class="po-screen-title po-home-hi" style="margin-top:0;">' . (( $po_first !== '' ? esc_html( sprintf( 
        /* translators: %s: the painter's first name */
        __( 'Hi %s', 'paintops' ),
        $po_first
     ) ) : esc_html__( 'My Jobs', 'paintops' ) )) . '</' . $po_t . '>' . (( function_exists( 'paintops_screen_lead' ) ? paintops_screen_lead( 'myjobs' ) : '' )) . $body . '</div>';
}

/**
 * Worker "My Hours" (2026-07-19): a worker's own logged hours and pay,
 * grouped by week, newest first. Data is the same cs_job_worker_hours
 * rows the Time Clock checkout and Job Financials write; ONLY the
 * current user's own rows are ever queried (the route passes
 * get_current_user_id(), never a request param), so there's no way to
 * see a teammate's hours or rate. Earnings = hours x the hourly_rate
 * snapshotted on each row (so a raise doesn't rewrite past weeks).
 * Reached from the worker nav ("My Hours") and the My Jobs home.
 */
function paintops_render_worker_hours(  int $user_id  ) : string {
    global $wpdb;
    if ( $user_id <= 0 ) {
        return '';
    }
    // Last ~12 weeks of rows, joined to the job for a friendly label.
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT h.work_date, h.hours, h.hourly_rate, h.job_id, j.jobTitle\n         FROM %i h\n         LEFT JOIN %i j ON j.id = h.job_id\n         WHERE h.user_id = %d AND h.work_date >= DATE_SUB(CURDATE(), INTERVAL 84 DAY)\n         ORDER BY h.work_date DESC, h.id DESC",
        paintops_table( 'job_worker_hours' ),
        paintops_table( 'jobs' ),
        $user_id
    ) );
    $currency = ( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' );
    $po_t = paintops_screen_title_tag();
    $out = '<div class="job-form"><' . $po_t . ' class="po-screen-title" style="margin-top:0;">' . esc_html__( 'My Hours', 'paintops' ) . '</' . $po_t . '>';
    if ( !$rows ) {
        $out .= '<p style="color:var(--po-text-muted,#667581);">' . esc_html__( 'No hours logged in the last 12 weeks. Hours show up here when you check in and out with the Time Clock on a job (or when the office logs them for you).', 'paintops' ) . '</p></div>';
        return $out;
    }
    // Group by week starting Monday. Keys sort naturally (Y-m-d of that
    // week's Monday).
    $weeks = [];
    foreach ( $rows as $r ) {
        $ts = strtotime( (string) $r->work_date );
        $monday = date( 'Y-m-d', strtotime( 'monday this week', $ts ) );
        if ( !isset( $weeks[$monday] ) ) {
            $weeks[$monday] = [
                'hours'    => 0.0,
                'earnings' => 0.0,
                'rows'     => [],
            ];
        }
        // Same rate precedence the business side uses
        // (paintops_job_labor_cost): the rate stamped on the row, falling
        // back to the worker's current rate for rows written before rates
        // were recorded. Reading the stamp alone silently valued every
        // legacy row at zero, so a painter was shown less than the
        // business booked for the identical hours, and a week made
        // entirely of legacy rows printed no pay at all (2026-09-16
        // audit).
        $po_mh_rate = (float) $r->hourly_rate;
        if ( $po_mh_rate <= 0 && function_exists( 'paintops_get_worker_hourly_rate' ) ) {
            $po_mh_rate = paintops_get_worker_hourly_rate( $user_id );
        }
        $weeks[$monday]['hours'] += (float) $r->hours;
        $weeks[$monday]['earnings'] += (float) $r->hours * $po_mh_rate;
        $weeks[$monday]['rows'][] = $r;
    }
    krsort( $weeks );
    $this_monday = gmdate( 'Y-m-d', strtotime( 'monday this week', current_time( 'timestamp' ) ) );
    $first = true;
    foreach ( $weeks as $monday => $wk ) {
        $sunday = paintops_painter_date( 'M jS', strtotime( $monday . ' +6 days' ) );
        $is_named_week = $monday === $this_monday || $monday === gmdate( 'Y-m-d', strtotime( 'monday last week', current_time( 'timestamp' ) ) );
        $label = ( $monday === $this_monday ? __( 'This week', 'paintops' ) : (( $monday === gmdate( 'Y-m-d', strtotime( 'monday last week', current_time( 'timestamp' ) ) ) ? __( 'Last week', 'paintops' ) : paintops_painter_date( 'M jS', strtotime( $monday ) ) . ' to ' . $sunday )) );
        // Figures, dates and names carry the no-translate marker (1.2.077's
        // pass missed this screen, audit 2026-10-13); the words around them
        // may translate.
        $summaryLine = (( $is_named_week ? esc_html( $label ) : paintops_nt( esc_html( $label ) ) )) . ' &middot; <strong>' . paintops_nt( esc_html( number_format( $wk['hours'], 1 ) ) ) . ' ' . esc_html__( 'hrs', 'paintops' ) . '</strong>' . (( $wk['earnings'] > 0 ? ' &middot; ' . paintops_nt( esc_html( $currency . number_format( $wk['earnings'], 2 ) ) ) : '' ));
        // Current week open, older weeks collapsed.
        $out .= '<details' . (( $first ? ' open' : '' )) . ' style="border:1px solid var(--po-card-border,#ddd);border-radius:var(--po-radius,8px);background:var(--po-card-bg,#fff);margin:0 0 10px;padding:10px 14px;">';
        // 44 px tall summaries and rows (audit 2026-10-26 P3, decision 18a).
        $out .= '<summary style="cursor:pointer;font-size:15px;min-height:44px;display:flex;align-items:center;">' . $summaryLine . '</summary>';
        $out .= '<div style="margin-top:8px;">';
        foreach ( $wk['rows'] as $r ) {
            $jobLabel = ( trim( (string) ($r->jobTitle ?? '') ) !== '' ? (string) $r->jobTitle : sprintf( 
                /* translators: %d: job number */
                __( 'Job #%d', 'paintops' ),
                (int) $r->job_id
             ) );
            $out .= '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;min-height:44px;padding:4px 0;border-top:1px solid var(--po-line,#eee);font-size:14px;">' . '<span>' . paintops_nt( esc_html( paintops_painter_date( 'D, M j', strtotime( (string) $r->work_date ) ) ) ) . ' &middot; <a href="' . esc_url( paintops_admin_url( [
                'viewEid' => (int) $r->job_id,
            ] ) ) . '" style="" translate="no" class="notranslate">' . esc_html( $jobLabel ) . '</a></span>' . '<span style="white-space:nowrap;">' . paintops_nt( esc_html( number_format( (float) $r->hours, 1 ) ) ) . ' ' . esc_html__( 'hrs', 'paintops' ) . '</span>' . '</div>';
        }
        $out .= '</div></details>';
        $first = false;
    }
    $out .= '<p style="font-size:12px;color:var(--po-text-soft,#8b96a3);margin:12px 0 0;">' . esc_html__( 'Showing the last 12 weeks. Rates are what was in effect when each day was logged; questions about hours or pay go to the office.', 'paintops' ) . '</p>';
    $out .= '</div>';
    return $out;
}

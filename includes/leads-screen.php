<?php
/**
 * THE LEADS SCREEN (Pro)
 * =====================================================================
 * What the painter sees after a homeowner fills in the quote request
 * form. Two surfaces, on purpose:
 *
 *   A "New Leads" section AT THE TOP OF THE JOBS PAGE. This is the one
 *   that matters. Mike's brief said the request should "show up in the
 *   Jobs list as Leads", and he is right: a lead nobody looks at is
 *   worth exactly as much as the email nobody read, which is the thing
 *   this feature exists to replace. So an unscreened lead is the first
 *   thing on the screen a painter opens the app to, not something behind
 *   a menu item they have to remember to check.
 *
 *   A Leads page of its own, for the whole list: the spam, the ones
 *   already converted, the ones dismissed, and a search across all of
 *   them. That is the filing cabinet, and the jobs page is the inbox.
 *
 * EVERYTHING HERE USES THE JOBS ROW COMPONENTS, not a table of its own.
 * Same .po-jrow six-column grid, same .po-jrows-card, same section
 * heading, same floating Actions menu, same collapse to two columns
 * under 900px with each cell carrying its own label. A lead sitting
 * above the active jobs has to look like it belongs there, and the way
 * to be sure of that is to use the same parts rather than parts that
 * merely resemble them.
 *
 * NOTHING ON THESE SCREENS IS VISIBLE TO A WORKER. Leads carry a
 * stranger's name, address, phone number and email, and a painter on the
 * crew has no reason to hold any of it. paintops_leads_can_manage()
 * is the single gate and every entry point goes through it.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * 1. WHO GETS IN
 * ===================================================================== */

/**
 * May the current user work with leads?
 *
 * THREE THINGS, AND ALL THREE ARE REQUIRED. Staff, because a lead is a
 * stranger's contact details. Pro, because the feature is licensed. And
 * the table, because an install that has not run its upgrade yet must
 * show an empty screen rather than a database error.
 *
 * Deliberately NOT paintops_lead_form_active(): a painter who has
 * switched the public form off still needs to read and convert the leads
 * they already collected.
 */
function paintops_leads_can_manage(): bool {
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return false;
    }
    if (!function_exists('paintops_is_pro') || !paintops_is_pro()) {
        return false;
    }
    return function_exists('paintops_leads_table_ready') && paintops_leads_table_ready();
}

/**
 * Load the leads stylesheet. Cheap to call repeatedly: wp_enqueue_style
 * no-ops on a handle it already has, and WordPress prints a late
 * enqueue with the footer styles.
 *
 * Called from the four places that draw leads markup, INCLUDING the nav
 * badge, because the nav renders on every app screen and the badge chip
 * would otherwise be an unstyled number on pages that draw no leads.
 */
function paintops_leads_styles(): void {
    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('leads');
    }
}

/* =====================================================================
 * 2. READING THE LIST
 * ===================================================================== */

/**
 * The tabs across the top of the Leads page, in order.
 *
 * 'new' is first and is the default, because the only question the
 * screen exists to answer is "is there anything I have not dealt with".
 */
function paintops_lead_filters(): array {
    return [
        'new'       => 'New',
        'converted' => 'Converted',
        'dismissed' => 'Dismissed',
        'spam'      => 'Spam',
        'all'       => 'All',
    ];
}

/**
 * Leads in one status, newest first.
 *
 * $status is a key from paintops_lead_filters(); anything else is read
 * as 'new', so a hand-typed URL cannot produce an unfiltered dump.
 */
function paintops_lead_list(string $status = 'new', int $limit = 100, int $offset = 0): array {
    global $wpdb;

    if (!paintops_leads_table_ready()) {
        return [];
    }

    $limit  = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $table  = paintops_table('leads');

    if ($status === 'all') {
        return paintops_lead_list_primed((array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
            $table, $limit, $offset)));
    }

    if (!paintops_lead_status_valid($status)) {
        $status = 'new';
    }

    return paintops_lead_list_primed((array) $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE status = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
        $table, $status, $limit, $offset)));
}

/**
 * Hand the page's rows to the customer-match primer, then return them.
 *
 * Every row's Actions menu asks paintops_lead_convert_url() which screen
 * to point at, and the honest answer needs to know whether a customer
 * matches. Asked row by row that was two queries each; asked here it is
 * two for the page. Wrapped around the list query rather than dropped
 * into the two render loops so a third list, whenever it arrives, gets it
 * without anybody remembering to.
 */
function paintops_lead_list_primed(array $leads): array {
    if (!empty($leads) && function_exists('paintops_lead_prime_customer_matches')) {
        paintops_lead_prime_customer_matches($leads);
    }

    return $leads;
}

/**
 * How many leads are in one status.
 *
 * Its own query rather than counting the list above, because the list is
 * capped and a heading that reported the cap as the total would be a
 * quiet lie. The same mistake was found on the Active Jobs heading in
 * the 2026-09-16 audit.
 */
function paintops_lead_list_count(string $status = 'new'): int {
    global $wpdb;

    if (!paintops_leads_table_ready()) {
        return 0;
    }

    $table = paintops_table('leads');

    if ($status === 'all') {
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
    }

    if (!paintops_lead_status_valid($status)) {
        $status = 'new';
    }

    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM %i WHERE status = %s", $table, $status));
}

/* =====================================================================
 * 3. ACTING ON ONE
 * ===================================================================== */

/**
 * Every move a painter can make on a lead, and what it does.
 *
 * 'delete' is the only one that loses anything, and it is the only one
 * the interface asks about first.
 */
function paintops_lead_actions(): array {
    return [
        'spam'    => ['label' => 'Mark as spam',  'status' => 'spam'],
        'notspam' => ['label' => 'Not spam',      'status' => 'new'],
        'dismiss' => ['label' => 'Dismiss',       'status' => 'dismissed'],
        'reopen'  => ['label' => 'Move back to new', 'status' => 'new'],
        'delete'  => ['label' => 'Delete',        'status' => ''],
    ];
}

/**
 * Carries the result of an action from the handler to whatever renders
 * next, so the screen can say what just happened.
 */
function paintops_lead_action_notice(?string $set = null): string {
    static $notice = '';

    if ($set !== null) {
        $notice = $set;
    }

    return $notice;
}

/**
 * Process a lead action POSTed from a row menu or the single-lead view.
 *
 * Runs at the top of every screen that draws a lead, before anything
 * queries, so a lead that was just moved lands in its new section on
 * this same page load rather than the next one. The static guard means
 * calling it from both the Jobs page section and the Leads page is safe.
 */
function paintops_handle_lead_action(): void {
    static $done = false;

    if ($done) {
        return;
    }
    $done = true;

    if (!isset($_POST['paintops_lead_action'])) {
        return;
    }
    if (!check_admin_referer('paintops_lead_action_do', 'paintops_lead_nonce')) {
        return;
    }
    // The capability check is AFTER the nonce on purpose: check_admin_referer
    // dies on a bad nonce, so a request that reaches here at least came
    // from a page this site printed. Both still have to pass.
    if (!paintops_leads_can_manage()) {
        return;
    }

    $action  = sanitize_key(wp_unslash($_POST['paintops_lead_action']));
    $lead_id = (int) ($_POST['lead_id'] ?? 0);

    $all = paintops_lead_actions();
    if ($lead_id <= 0 || !isset($all[$action])) {
        return;
    }

    $lead = paintops_lead_get($lead_id);
    if (!$lead) {
        // Already gone. Say so rather than leave the painter wondering
        // whether their click did anything.
        paintops_lead_action_notice('That request is no longer here. Somebody may have deleted it.');
        return;
    }

    $who = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    $who = ($who !== '') ? $who : 'That request';

    if ($action === 'delete') {
        if (paintops_lead_delete($lead_id)) {
            paintops_lead_action_notice($who . ' was deleted.');
        }
        return;
    }

    $target = $all[$action]['status'];
    $extra  = ($action === 'spam') ? ['spam_reason' => 'manual'] : [];

    if (paintops_lead_set_status($lead_id, $target, $extra)) {
        switch ($action) {
            case 'spam':
                paintops_lead_action_notice($who . ' was marked as spam. It is in the Spam list if you change your mind.');
                break;
            case 'notspam':
                paintops_lead_action_notice($who . ' was put back in New.');
                break;
            case 'dismiss':
                paintops_lead_action_notice($who . ' was dismissed.');
                break;
            default:
                paintops_lead_action_notice($who . ' was moved back to New.');
                break;
        }
    }
}

/* =====================================================================
 * 4. ONE ROW
 * ===================================================================== */

/**
 * Has this lead already become a job?
 *
 * job_id, never the status. The status is movable by hand and job_id is
 * not, so a lead someone marked as spam and then un-marked still points at
 * the work it became. Reading the status instead is what let one request
 * become two jobs; see paintops_lead_mark_converted().
 */
function paintops_lead_is_converted($lead): bool {
    return (int) ($lead->job_id ?? 0) > 0;
}

/**
 * The status dot and word for one lead.
 *
 * @return array{0: string, 1: string} dot class, label
 */
function paintops_lead_status_dot($lead): array {
    $status = (string) ($lead->status ?? 'new');

    switch ($status) {
        case 'converted':
            return ['po-dot-green', 'Converted'];
        case 'dismissed':
            return ['po-dot-gray', 'Dismissed'];
        case 'spam':
            return ['po-dot-red', 'Spam'];
        default:
            // Amber rather than green: a new lead is not a good state, it
            // is an unanswered one, and the color should say so.
            return ['po-dot-amber', 'New'];
    }
}

/**
 * The best single way to reach this person, for the narrow row column.
 *
 * Phone first. A painter with a phone number calls; a painter with only
 * an email types. The one they can act on right now goes in the column
 * they can see without opening anything.
 */
function paintops_lead_contact_short($lead): string {
    $phone = trim((string) ($lead->phone ?? ''));
    if ($phone !== '') {
        return $phone;
    }

    return trim((string) ($lead->email ?? ''));
}

/**
 * The Actions menu for one lead row.
 *
 * Built to match paintops_render_jobs_row_actions() exactly: the same
 * .pv-more-toggle button, the same floating .po-jrow-actions-panel, the
 * same po-toggles script, so one menu is open at a time across both and
 * an outside click or Escape closes either. Returns the toggle and the
 * panel separately so the caller can put the toggle in the actions cell
 * and the panel as a sibling inside the same .po-jrow, which is its
 * positioning context.
 *
 * @return array{toggle: string, panel: string}
 */
function paintops_lead_row_actions($lead): array {
    $id = (int) ($lead->id ?? 0);
    if ($id <= 0) {
        return ['toggle' => '', 'panel' => ''];
    }

    if (function_exists('paintops_enqueue_script')) {
        paintops_enqueue_script('po-toggles');
    }

    $status = (string) ($lead->status ?? 'new');
    $dom    = 'po-lead-act-' . $id;

    $toggle = '<button type="button" class="pv-more-toggle po-jrow-actions-toggle" data-po-toggle="' . esc_attr($dom) . '"'
        . ' data-open-label="Close" data-closed-label="Actions" aria-expanded="false" aria-haspopup="true"'
        . ' aria-controls="' . esc_attr($dom) . '"><span class="po-toggle-label">Actions</span> <span class="pv-more-chevron">&#9662;</span></button>';

    $panel = '<div id="' . esc_attr($dom) . '" class="hidden-box pv-more-actions po-jrow-actions-panel po-menu-overlay">';

    // Open it. First, because reading the whole request is what a
    // painter wants nine times out of ten.
    $panel .= '<a href="' . esc_url(paintops_admin_url(['leads' => 1, 'leadId' => $id])) . '">Open</a>';

    // Convert to Request. THE POINT OF THE WHOLE FEATURE, so it sits
    // directly under Open and reads as the thing to do. Not offered on a
    // lead that already became a job: doing it twice makes two requests
    // for one piece of work, and the second one has nobody expecting it.
    if (!paintops_lead_is_converted($lead) && function_exists('paintops_lead_convert_url')) {
        $panel .= '<a class="po-jrow-convert" href="' . esc_url(paintops_lead_convert_url($lead)) . '"><strong>Convert to Request</strong></a>';
    }

    // Reach them, when there is something to reach them with. tel: and
    // mailto: rather than a copy button: on the phone this is a tap that
    // starts the call, which is the whole job.
    $phone = trim((string) ($lead->phone ?? ''));
    if ($phone !== '') {
        $panel .= '<a href="tel:' . esc_attr(preg_replace('/[^\d+]/', '', $phone)) . '">Call ' . esc_html($phone) . '</a>';
    }
    $email = trim((string) ($lead->email ?? ''));
    if ($email !== '' && is_email($email)) {
        $panel .= '<a href="mailto:' . esc_attr($email) . '">Email them</a>';
    }

    $panel .= paintops_lead_action_buttons($lead, $status);
    $panel .= '</div>';

    return ['toggle' => $toggle, 'panel' => $panel];
}

/**
 * The state-change forms, shared by the row menu and the single view.
 *
 * Which ones appear depends on where the lead already is, so the menu
 * never offers a move that would not change anything. Each is its own
 * small POST form with its own nonce, the same shape the pipeline moves
 * use in the jobs rows.
 */
function paintops_lead_action_buttons($lead, string $status): string {
    $id  = (int) ($lead->id ?? 0);
    $out = '';
    $converted = paintops_lead_is_converted($lead);

    $form = function (string $action, string $label, string $confirm = '') use ($id) {
        $attr = ($confirm !== '')
            ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"'
            : '';

        $html  = '<form method="post" class="po-jrow-move-form"' . $attr . '>';
        $html .= paintops_nonce_field('paintops_lead_action_do', 'paintops_lead_nonce', true, false);
        $html .= '<input type="hidden" name="lead_id" value="' . (int) $id . '">';
        // No "where I came from" field. These forms POST to the page they
        // are already on and nothing redirects afterwards, so the painter
        // lands back where they clicked either way. One was plumbed through
        // three functions here and never read by the handler; it is gone
        // rather than left looking load bearing.
        $html .= '<button type="submit" name="paintops_lead_action" value="' . esc_attr($action) . '" class="po-jrow-move-item">'
            . esc_html($label) . '</button>';
        $html .= '</form>';

        return $html;
    };

    // A LEAD THAT BECAME A JOB GETS NO STATUS MOVES AT ALL, only Delete.
    // Offering "Mark as spam" on one was the first of the two clicks that
    // put it back in the New list still pointing at its job, with nothing
    // on screen saying so. There is also nothing sensible those moves could
    // mean: the work is already in the pipeline.
    if (!$converted) {
        if ($status === 'spam') {
            $out .= $form('notspam', 'Not spam, put it back');
        } else {
            $out .= $form('spam', 'Mark as spam');
        }

        if ($status === 'new') {
            $out .= $form('dismiss', 'Dismiss');
        } elseif ($status === 'dismissed') {
            $out .= $form('reopen', 'Move back to new');
        }
    }

    // The only move that loses something, so it is the only one that
    // asks. Deleting is genuinely gone: there is no trash for these.
    $out .= $form('delete', 'Delete', 'Delete this request for good? This cannot be undone.');

    return $out;
}

/**
 * One lead as a jobs-style row.
 *
 * COLUMNS, in the same six-column grid every jobs row uses:
 *   status | received | who and what | contact | work | actions
 */
function paintops_lead_row_html($lead): string {
    $id = (int) ($lead->id ?? 0);

    list($dot, $status_label) = paintops_lead_status_dot($lead);

    $name = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    if ($name === '') {
        $name = 'No name given';
    }

    // The sub line is where a painter decides whether to call: where the
    // house is, and the first few words of what they asked for.
    $bits = [];
    $city = trim((string) ($lead->city ?? ''));
    if ($city !== '') {
        $bits[] = $city;
    }
    $said = trim(wp_strip_all_tags((string) ($lead->remarks ?? '')));
    if ($said !== '') {
        $bits[] = wp_trim_words($said, 12, '...');
    }
    $sub = implode(' &middot; ', array_map('esc_html', $bits));
    if ($sub === '') {
        $sub = '<span class="po-lead-none">Nothing else said</span>';
    }

    $when = function_exists('paintops_lead_local_time')
        ? paintops_lead_local_time((string) ($lead->created_at ?? ''))
        : (string) ($lead->created_at ?? '');
    // Just the date in the narrow column. The single-lead view carries
    // the time, which is where anyone who needs it is looking.
    $when_short = '';
    $ts = strtotime((string) ($lead->created_at ?? ''));
    if ($ts !== false) {
        $when_short = date_i18n((int) date('Y', $ts) === (int) current_time('Y') ? 'M j' : 'M j, Y', $ts);
    }

    $contact = paintops_lead_contact_short($lead);
    $work    = function_exists('paintops_lead_category_name') ? paintops_lead_category_name($lead) : '';

    $acts = paintops_lead_row_actions($lead);

    $html  = '<div class="po-jrow">';
    $html .= '<div class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($status_label) . '</div>';
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-jrow-when"><span class="po-jrow-clabel">Received</span><span title="' . esc_attr($when) . '">'
        . esc_html($when_short) . '</span></div>';
    $html .= '<div class="po-jrow-main"><a class="po-jrow-title" href="'
        . esc_url(paintops_admin_url(['leads' => 1, 'leadId' => $id])) . '">#' . (int) $id . ' &middot; '
        . esc_html($name) . '</a><span class="po-jrow-sub">' . wp_kses_post($sub) . '</span></div>';
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-lead-contact"><span class="po-jrow-clabel">Contact</span><span'
        . ($contact !== '' ? ' title="' . esc_attr($contact) . '"' : '') . '>'
        . ($contact !== '' ? esc_html($contact) : '<span class="po-lead-none">None given</span>') . '</span></div>';
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-lead-work"><span class="po-jrow-clabel">Work</span><span'
        . ($work !== '' ? ' title="' . esc_attr($work) . '"' : '') . '>'
        . ($work !== '' ? esc_html($work) : '<span class="po-lead-none">Not said</span>') . '</span></div>';
    $html .= '<div class="po-jrow-actions">' . $acts['toggle'] . '</div>';
    $html .= $acts['panel'];
    $html .= '</div>';

    return $html;
}

/**
 * The notice bar after an action, or ''.
 */
function paintops_lead_notice_html(): string {
    $notice = paintops_lead_action_notice();

    if ($notice === '') {
        return '';
    }

    return '<div class="paintops-notice" role="status"><p>' . esc_html($notice) . '</p></div>';
}

/* =====================================================================
 * 5. THE SECTION ON THE JOBS PAGE
 * ===================================================================== */

/**
 * How many new leads to show above the jobs.
 *
 * Small on purpose. This is the top of the busiest screen in the app and
 * it belongs to the jobs underneath it; a shop that comes back from a
 * week away to forty requests should see the newest few and a link, not
 * be pushed off their own schedule.
 */
if (!defined('PAINTOPS_LEADS_ON_JOBS_PAGE')) {
    define('PAINTOPS_LEADS_ON_JOBS_PAGE', 5);
}

/**
 * The "New Leads" block that sits above Active Jobs.
 *
 * Returns '' when there is nothing waiting, which is the normal state.
 * An empty section that says "no new leads" every day is a section that
 * teaches people to stop looking at the top of the page.
 */
function paintops_render_leads_jobs_section(): string {
    if (!paintops_leads_can_manage()) {
        return '';
    }

    paintops_leads_styles();
    paintops_handle_lead_action();

    $total = paintops_lead_list_count('new');
    $notice = paintops_lead_notice_html();

    if ($total === 0) {
        // The notice still has to print even when the list is now empty:
        // dismissing the last waiting lead is exactly when a painter
        // needs to be told it worked.
        return $notice;
    }

    $leads = paintops_lead_list('new', PAINTOPS_LEADS_ON_JOBS_PAGE);

    $meta = $total . ' waiting';
    if ($total > count($leads)) {
        $meta = 'showing ' . count($leads) . ' of ' . $total;
    }

    $html  = $notice;
    $html .= paintops_jobs_rows_heading('New Leads', $meta);
    $html .= '<div class="po-jrows-card">';
    $html .= paintops_jobs_rows_header('Received', 'Work', 'Contact', false, 'Who and what');

    foreach ($leads as $lead) {
        $html .= paintops_lead_row_html($lead);
    }

    $html .= '</div>';
    $html .= '<p class="po-lead-more"><a href="' . esc_url(paintops_admin_url(['leads' => 1])) . '">See all quote requests</a></p>';

    return $html;
}

/* =====================================================================
 * 6. THE LEADS PAGE
 * ===================================================================== */

/**
 * The full Leads screen.
 */
function paintops_render_leads_page(): string {
    if (!paintops_leads_can_manage()) {
        return paintops_render_leads_unavailable();
    }

    paintops_leads_styles();
    paintops_handle_lead_action();

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing, validated against a fixed list below
    $show = isset($_GET['show']) ? sanitize_key(wp_unslash($_GET['show'])) : 'new';
    $filters = paintops_lead_filters();
    if (!isset($filters[$show])) {
        $show = 'new';
    }

    $counts = paintops_lead_counts();
    $counts['all'] = array_sum($counts);

    $html = paintops_lead_notice_html();

    /* ---- The tabs -------------------------------------------------- */
    $html .= '<div class="po-lead-tabs" role="navigation" aria-label="Filter quote requests">';
    foreach ($filters as $key => $label) {
        $n   = (int) ($counts[$key] ?? 0);
        $cls = 'po-lead-tab' . ($key === $show ? ' is-active' : '');
        $html .= '<a class="' . esc_attr($cls) . '" href="' . esc_url(paintops_admin_url(['leads' => 1, 'show' => $key])) . '"'
            . ($key === $show ? ' aria-current="page"' : '') . '>'
            . esc_html($label)
            . ' <span class="po-lead-tab-n">' . (int) $n . '</span></a>';
    }
    $html .= '</div>';

    $total = paintops_lead_list_count($show);
    $leads = paintops_lead_list($show, 100);

    $meta = $total . ' request' . ($total === 1 ? '' : 's');
    if ($total > count($leads)) {
        $meta = 'showing ' . count($leads) . ' of ' . $total;
    }

    $html .= paintops_jobs_rows_heading($filters[$show] === 'All' ? 'All Quote Requests' : $filters[$show] . ' Quote Requests', $meta);
    $html .= '<div class="po-jrows-card">';

    if (empty($leads)) {
        $html .= '<div class="po-jrow po-jrow-empty">' . esc_html(paintops_leads_empty_text($show)) . '</div>';
    } else {
        $html .= paintops_jobs_rows_header('Received', 'Work', 'Contact', false, 'Who and what');
        foreach ($leads as $lead) {
            $html .= paintops_lead_row_html($lead);
        }
    }

    $html .= '</div>';

    if ($show === 'spam' && !empty($leads)) {
        $days = (int) paintops_lead_settings()['spam_days'];
        $html .= '<p class="po-lead-more">'
            . esc_html($days > 0
                ? 'Flagged requests are deleted automatically after ' . $days . ' days. Nothing else is.'
                : 'Flagged requests are kept until you delete them. You can change that under Settings.')
            . '</p>';
    }

    return $html;
}

/**
 * What an empty list says, which depends on why it is empty.
 *
 * "No results" is a true sentence that helps nobody. Each of these says
 * what the painter is looking at and, where it matters, what to do.
 */
function paintops_leads_empty_text(string $show): string {
    switch ($show) {
        case 'new':
            return 'Nothing waiting. New quote requests from your website land here and at the top of your Jobs page.';
        case 'converted':
            return 'Nothing converted yet. A request you turn into a job moves here and keeps a note of which job it became.';
        case 'dismissed':
            return 'Nothing dismissed. A real request you have decided not to chase goes here rather than in Spam.';
        case 'spam':
            return 'No junk so far. Anything the form flags is kept here rather than thrown away, so you can always check.';
        default:
            return 'No quote requests yet. Add the form to your contact page and they will appear here.';
    }
}

/**
 * The Leads page for a site that cannot use it.
 *
 * Three different reasons and three different answers, because "not
 * available" would leave a licensed owner mid-upgrade staring at an
 * upsell.
 */
function paintops_render_leads_unavailable(): string {
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '<div class="cs-financial-box"><p style="margin:0;">Quote requests are not part of your access.</p></div>';
    }

    if (!function_exists('paintops_is_pro') || !paintops_is_pro()) {
        if (function_exists('paintops_render_upgrade_notice')) {
            ob_start();
            paintops_render_upgrade_notice(
                'Quote Requests',
                'Put a request form on your website and every homeowner who fills it in becomes a record here, ready to turn into a job, instead of an email you have to remember.'
            );
            return (string) ob_get_clean();
        }
        return '';
    }

    return '<div class="cs-financial-box"><p style="margin:0;">PaintClarity is still finishing an update. Reload this page in a moment and your quote requests will be here.</p></div>';
}

/* =====================================================================
 * 7. ONE LEAD IN FULL
 * ===================================================================== */

/**
 * The single-lead screen: everything the homeowner sent, and what to do
 * about it.
 */
function paintops_render_lead_view(int $lead_id): string {
    if (!paintops_leads_can_manage()) {
        return paintops_render_leads_unavailable();
    }

    paintops_leads_styles();
    paintops_handle_lead_action();

    $lead = paintops_lead_get($lead_id);

    if (!$lead) {
        return paintops_lead_notice_html()
            . '<div class="cs-financial-box"><p style="margin:0 0 10px;">That quote request is not here. It may have been deleted.</p>'
            . '<p style="margin:0;"><a href="' . esc_url(paintops_admin_url(['leads' => 1])) . '">Back to quote requests</a></p></div>';
    }

    list($dot, $status_label) = paintops_lead_status_dot($lead);
    $status = (string) ($lead->status ?? 'new');

    $html = paintops_lead_notice_html();

    $html .= '<div class="po-lead-detail cs-financial-box">';

    /* ---- The heading strip ------------------------------------------ */
    $html .= '<div class="po-lead-detail-head">';
    $html .= '<span class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($status_label) . '</span>';
    $html .= '<span class="po-lead-detail-when">Received ' . esc_html(paintops_lead_local_time((string) ($lead->created_at ?? ''))) . '</span>';
    $html .= '</div>';

    /* ---- Why it was flagged, when it was ---------------------------- */
    // Above everything else on purpose. If this request was flagged, that
    // is the first thing the painter has to weigh before reading a word
    // of it, and the reason is what tells them whether the form got it
    // wrong.
    if ($status === 'spam') {
        $reason = paintops_lead_spam_reason_label((string) ($lead->spam_reason ?? ''));
        $html .= '<div class="paintops-notice is-warning"><p><strong>This was flagged as junk and kept.</strong>'
            . ($reason !== '' ? ' ' . esc_html($reason) . '.' : '')
            . ' Nothing was thrown away. If it is a real customer, put it back and work it as normal.</p></div>';
    }

    /* ---- Who ---------------------------------------------------------- */
    $name = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    $html .= '<h2 class="po-lead-detail-name">' . esc_html($name !== '' ? $name : 'No name given') . '</h2>';

    $rows = [];

    $email = trim((string) ($lead->email ?? ''));
    if ($email !== '' && is_email($email)) {
        $rows['Email'] = '<a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a>';
    } elseif ($email !== '') {
        $rows['Email'] = esc_html($email);
    }

    $phone = trim((string) ($lead->phone ?? ''));
    if ($phone !== '') {
        $rows['Phone'] = '<a href="tel:' . esc_attr(preg_replace('/[^\d+]/', '', $phone)) . '">' . esc_html($phone) . '</a>';
    }

    $where = function_exists('paintops_lead_address_line') ? paintops_lead_address_line($lead) : '';
    if ($where !== '') {
        $rows['Property'] = esc_html($where);
    }

    if (!empty($lead->preferred_contact) && function_exists('paintops_lead_contact_choices')) {
        $choices = paintops_lead_contact_choices();
        $rows['Prefers'] = esc_html((string) ($choices[$lead->preferred_contact] ?? $lead->preferred_contact));
    }

    $work = function_exists('paintops_lead_category_name') ? paintops_lead_category_name($lead) : '';
    if ($work !== '') {
        $rows['Type of work'] = esc_html($work);
    }

    $html .= '<dl class="po-lead-facts">';
    foreach ($rows as $label => $value) {
        $html .= '<dt>' . esc_html($label) . '</dt><dd>' . wp_kses_post($value) . '</dd>';
    }
    if (empty($rows)) {
        $html .= '<dd class="po-lead-none">They left no contact details.</dd>';
    }
    $html .= '</dl>';

    /* ---- What they said ----------------------------------------------- */
    $said = trim((string) ($lead->remarks ?? ''));
    if ($said !== '') {
        $html .= '<h3 class="po-lead-detail-sub">What they need done</h3>';
        // nl2br over esc_html, never the raw value: this is the one field
        // on the whole screen that a stranger typed at length, and their
        // line breaks are part of what they meant.
        $html .= '<div class="po-lead-said">' . nl2br(esc_html($said)) . '</div>';
    }

    /* ---- The owner's own questions -------------------------------------- */
    $answers = function_exists('paintops_lead_custom_answers') ? paintops_lead_custom_answers($lead) : [];
    if (!empty($answers)) {
        $html .= '<h3 class="po-lead-detail-sub">Your questions</h3>';
        $html .= '<dl class="po-lead-facts">';
        foreach ($answers as $question => $answer) {
            $html .= '<dt>' . esc_html((string) $question) . '</dt><dd>' . esc_html((string) $answer) . '</dd>';
        }
        $html .= '</dl>';
    }

    /* ---- Where it came from ---------------------------------------------- */
    $html .= '<h3 class="po-lead-detail-sub">Where it came from</h3>';
    $html .= '<dl class="po-lead-facts po-lead-facts-quiet">';
    $src = trim((string) ($lead->source_url ?? ''));
    if ($src !== '') {
        $html .= '<dt>Page</dt><dd><a href="' . esc_url($src) . '" target="_blank" rel="noopener noreferrer">' . esc_html($src) . '</a></dd>';
    }
    $ip = trim((string) ($lead->submitted_ip ?? ''));
    $html .= '<dt>Internet address</dt><dd>' . ($ip !== '' ? esc_html($ip) : '<span class="po-lead-none">Not kept</span>') . '</dd>';

    $handled_at = trim((string) ($lead->handled_at ?? ''));
    if ($handled_at !== '') {
        $by   = (int) ($lead->handled_by ?? 0);
        $user = $by > 0 ? get_userdata($by) : null;
        $name_of = ($user && $user->exists()) ? ($user->display_name !== '' ? $user->display_name : $user->user_login) : '';
        $html .= '<dt>Last touched</dt><dd>' . esc_html(paintops_lead_local_time($handled_at))
            . ($name_of !== '' ? ' by ' . esc_html($name_of) : '') . '</dd>';
    }
    $html .= '</dl>';

    /* ---- What it became, if it became anything ------------------------------ */
    if (paintops_lead_is_converted($lead)) {
        $job_id = (int) ($lead->job_id ?? 0);
        $html .= '<div class="paintops-notice" role="status"><p><strong>This request has been converted.</strong>'
            . ($job_id > 0
                ? ' It became <a href="' . esc_url(paintops_admin_url(['viewEid' => $job_id])) . '">request #' . (int) $job_id . '</a>.'
                : '')
            . '</p></div>';
    }

    /* ---- What to do about it ---------------------------------------------- */
    $html .= '<div class="po-lead-detail-actions">';

    // The primary action, and the first button, unless it has already
    // been done. Everything beside it is housekeeping.
    if (!paintops_lead_is_converted($lead) && function_exists('paintops_lead_convert_url')) {
        $html .= '<a class="paintops-btn paintops-btn-primary" href="'
            . esc_url(paintops_lead_convert_url($lead)) . '">Convert to Request</a>';
    }

    $html .= paintops_lead_action_buttons($lead, $status);
    $html .= '</div>';

    $html .= '<p class="po-lead-more"><a href="' . esc_url(paintops_admin_url(['leads' => 1])) . '">Back to quote requests</a></p>';

    $html .= '</div>';

    return $html;
}

/* =====================================================================
 * 8. THE NAV BADGE
 * ===================================================================== */

/**
 * The count that rides on the Leads nav item, or ''.
 *
 * ONLY UNSCREENED LEADS COUNT. A badge that included the spam would go
 * up every time the form caught a robot, which is the opposite of
 * useful: the number has to mean "this many people are waiting to hear
 * from you" or it means nothing and gets ignored.
 *
 * Returns '' when there is nothing waiting, so the nav item itself is
 * steady and only the badge comes and goes. A menu entry that appears
 * and disappears is a menu people stop trusting.
 *
 * Capped at 99+ because the rail is narrow and the difference between
 * 140 and 200 waiting requests is not a difference anyone acts on
 * differently.
 *
 * The returned markup is escaped here and is printed unescaped by the
 * three nav renderers, which is why nothing user-supplied goes into it.
 */
function paintops_leads_nav_badge(): string {
    if (!paintops_leads_can_manage()) {
        return '';
    }

    $n = paintops_lead_new_count();
    if ($n < 1) {
        return '';
    }

    paintops_leads_styles();

    $label = ($n > 99) ? '99+' : (string) (int) $n;

    return ' <span class="po-nav-count" aria-label="' . esc_attr($n . ' waiting') . '">' . esc_html($label) . '</span>';
}

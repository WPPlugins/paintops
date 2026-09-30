<?php
/**
 * Row-based Jobs home (2026-08-31 redesign, Mike's spec + approved
 * mockups): replaces the three-column Job Board as the DEFAULT Jobs
 * view with grouped rows in a fixed scan order, Active Jobs, then
 * Quotes Out, then Wrapping Up, so the page reads the same every day.
 * The board is kept intact behind a view toggle (option
 * paintops_jobs_view, 'rows' default / 'board'); nothing pipeline-side
 * was removed. Free-shipping file: everything here is free-plan
 * functionality (scheduling + quoting), no premium code.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The saved Jobs view, validated. Rows is the default. */
function paintops_jobs_view(): string {
    $view = (string) get_option('paintops_jobs_view', 'rows');
    return in_array($view, ['rows', 'board'], true) ? $view : 'rows';
}

/**
 * The small Board/Rows switch, one nonce'd POST form. Rendered by the
 * rows footer and after the board so either view can reach the other.
 */
function paintops_render_jobs_view_toggle(): string {
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }
    $to = paintops_jobs_view() === 'rows' ? 'board' : 'rows';
    $label = $to === 'board' ? 'Switch to Board view' : 'Switch to Row view';
    $out  = '<form method="post" style="display:inline;margin:0;">';
    $out .= paintops_nonce_field('paintops_jobs_view_action', 'paintops_jobs_view_nonce', true, false);
    $out .= '<input type="hidden" name="paintops_jobs_view_to" value="' . esc_attr($to) . '">';
    $out .= '<button type="submit" name="paintops_jobs_view_toggle" value="1" style="background:none;border:none;padding:0;margin:0;font-family:inherit;font-size:inherit;cursor:pointer;">' . esc_html($label) . '</button>';
    $out .= '</form>';
    return $out;
}

/**
 * The shared jobs-list footer: the "View All Jobs" search link plus the
 * Board/Rows toggle, in one .po-jrows-foot row so BOTH views render it
 * identically (Mike 2026-09-10: the board view was missing the link, and its
 * toggle, sitting outside .po-jrows-foot, lost the accent styling and went
 * illegible on the Seaside theme). One source, one look, both views.
 *
 * Renamed from "Completed & all jobs" on 2026-09-20 (Mike).
 */
function paintops_render_jobs_footer(): string {
    $html  = '<div class="po-jrows-foot">';
    $html .= '<a href="' . esc_url(paintops_admin_url(['jobSearch' => 1])) . '">View All Jobs &rarr;</a>';
    $toggle = paintops_render_jobs_view_toggle();
    if ($toggle !== '') {
        $html .= '<span class="po-jrows-sep">|</span>';
        $html .= $toggle;
    }
    $html .= '</div>';
    return $html;
}

/** Processes the view-toggle POST; call once before rendering either view. */
function paintops_handle_jobs_view_toggle(): void {
    if (!isset($_POST['paintops_jobs_view_toggle'])) {
        return;
    }
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return;
    }
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['paintops_jobs_view_nonce'] ?? '')), 'paintops_jobs_view_action')) {
        return;
    }
    $to = sanitize_key(wp_unslash($_POST['paintops_jobs_view_to'] ?? ''));
    if (in_array($to, ['rows', 'board'], true)) {
        update_option('paintops_jobs_view', $to);
    }
}

/**
 * Crew initials chips for a reqWorkers list, capped at three plus a
 * "+N" overflow chip. User lookups are memoized per request.
 */
function paintops_jobs_row_crew_html($raw_worker_ids): string {
    static $names = null;
    if ($names === null) {
        $names = [];
        foreach (get_users(['fields' => ['ID', 'display_name']]) as $u) {
            $names[(int) $u->ID] = (string) $u->display_name;
        }
    }
    $ids = function_exists('paintops_parse_worker_ids') ? paintops_parse_worker_ids($raw_worker_ids) : [];
    if (empty($ids)) {
        return '<span class="po-jrow-dim">&mdash;</span>';
    }
    $out = '<span class="po-jrow-crew">';
    $shown = 0;
    foreach ($ids as $wid) {
        if ($shown >= 3) {
            break;
        }
        $n = trim((string) ($names[(int) $wid] ?? ''));
        if ($n === '') {
            continue;
        }
        $bits = preg_split('/\s+/', $n);
        $ini = strtoupper(substr((string) $bits[0], 0, 1) . (count($bits) > 1 ? substr((string) $bits[count($bits) - 1], 0, 1) : ''));
        $out .= '<span class="po-jrow-avatar" title="' . esc_attr($n) . '">' . esc_html($ini) . '</span>';
        $shown++;
    }
    if (count($ids) > $shown) {
        $out .= '<span class="po-jrow-avatar po-jrow-avatar-more">+' . (count($ids) - $shown) . '</span>';
    }
    $out .= '</span>';
    return $out;
}

/** One section heading: uppercase label plus a muted count/meta. */
function paintops_jobs_rows_heading(string $label, string $meta): string {
    return '<div class="po-jrows-head"><span class="po-jrows-label">' . esc_html($label) . '</span>'
        . ($meta !== '' ? '<span class="po-jrows-meta">' . esc_html($meta) . '</span>' : '') . '</div>';
}

/**
 * The column header strip for a jobs table (Mike 2026-09-19: "the jobs rows
 * need to have row headers, naming what is in each column").
 *
 * Same six-column grid as .po-jrow so the headings line up with the cells
 * under them; .po-jrow-head styles it and hides it under 900px, where the
 * grid collapses to two columns and every cell carries its own
 * .po-jrow-clabel instead. $money is the label for the last money column,
 * which says Balance on Active and Value on Upcoming and Quotes.
 *
 * $third names the wide middle column and defaults to what every jobs
 * table calls it. The Leads section above Active Jobs reuses this whole
 * strip and its rows, and the one thing that is not true of a lead is
 * that it is a job, so it passes its own label rather than getting a
 * near-copy of this function to maintain alongside it.
 */
function paintops_jobs_rows_header(string $when, string $money, string $fourth = 'Crew', bool $fifth_is_money = true, string $third = 'Job and customer'): string {
    $cell = function (string $t) {
        return '<div>' . esc_html($t) . '</div>';
    };
    // The fifth header cell carries .po-jrow-money when the column under it
    // does, so the label sits over its own figures instead of being pushed
    // right by a rule that assumed every fifth column was money. The
    // Communication list's fifth column is words, and it reads left.
    $fifth = $fifth_is_money
        ? '<div class="po-jrow-money">' . esc_html($money) . '</div>'
        : $cell($money);
    // aria-hidden because this strip is decoration, not structure: the rows
    // under it are divs in a grid, not a <table>, so a screen reader gets
    // nothing from a row of loose words. The per-cell .po-jrow-clabel spans
    // inside each row are what actually name the values, and they are the
    // ones that stay readable when the grid collapses on a phone.
    return '<div class="po-jrow po-jrow-head" aria-hidden="true">'
        . $cell('Status')
        . $cell($when)
        . $cell($third)
        . $cell($fourth)
        . $fifth
        . '<div></div>'
        . '</div>';
}

/**
 * One row's Actions menu (Mike 2026-09-10): the row view was missing the
 * stage moves the board has (Mark Completed, Back to Request, etc.). This is
 * a compact "Actions" dropdown, not a pill, matching the row look: the
 * stage-move actions for $stage first, then the standard job actions
 * (View / Invoices / Financials / Add Expense / Notes & Photos / Quote /
 * Edit / Callback / Call / Text). Returns ['toggle' => .., 'panel' => ..] so
 * the caller can place the toggle in the row's actions cell and the panel as
 * a sibling inside the same .po-jrow. Since 2026-09-13 the panel FLOATS
 * (absolutely positioned against that row, right-aligned under the toggle)
 * rather than expanding inline, so opening it no longer pushes the rows
 * below it down the page.
 *
 * $stage is the board stage: 'active', 'quote', or 'completed'.
 */
function paintops_render_jobs_row_actions($row, string $stage): array {
    global $wpdb;
    $job_id = (int) ($row->id ?? ($row->job_id ?? 0));
    if ($job_id <= 0) {
        return ['toggle' => '', 'panel' => ''];
    }

    // The Wrapping-Up rows come from the dashboard-alert scans, which return
    // only a few columns; the standard action items need the full job row, so
    // fetch it when fields are missing (Active/Quotes already SELECT j.*).
    if (!isset($row->jobType) || !isset($row->custServiceAddress)) {
        $full = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
        if ($full) {
            $row = $full;
        }
    }
    if (!isset($row->jobType)) {
        return ['toggle' => '', 'panel' => ''];
    }

    $dom = 'po-jrow-act-' . $job_id;
    $moves = function_exists('paintops_pipeline_move_targets') ? paintops_pipeline_move_targets($stage) : [];
    // Every action, derived from the master array rather than listed again
    // here. This was a second copy of the same thirteen keys and it is how a
    // new action could end up on the board and not in the rows view. See
    // paintops_job_action_keys() in job-view.php.
    $items = function_exists('paintops_filter_job_action_items') && function_exists('paintops_job_action_keys')
        ? paintops_filter_job_action_items($row, paintops_job_action_keys($row))
        : [];

    if (empty($moves) && empty($items)) {
        return ['toggle' => '', 'panel' => ''];
    }

    if (function_exists('paintops_enqueue_script')) {
        paintops_enqueue_script('po-toggles');
    }

    $toggle = '<button type="button" class="pv-more-toggle po-jrow-actions-toggle" data-po-toggle="' . esc_attr($dom) . '" data-open-label="Close" data-closed-label="Actions" aria-expanded="false" aria-haspopup="true" aria-controls="' . esc_attr($dom) . '"><span class="po-toggle-label">Actions</span> <span class="pv-more-chevron">&#9662;</span></button>';

    // .po-menu-overlay marks this as a FLOATING menu for po-toggles.js:
    // one open at a time, and an outside click or Escape closes it. The
    // panel is still a sibling inside .po-jrow, which is its positioning
    // context (see .po-jrow-actions-panel.show in paintops-app.css).
    $panel = '<div id="' . esc_attr($dom) . '" class="hidden-box pv-more-actions po-jrow-actions-panel po-menu-overlay">';
    // Stage moves first (state-change POSTs), styled as bold menu rows.
    foreach ($moves as $target => $label) {
        $panel .= '<form method="post" class="po-jrow-move-form">'
            . paintops_nonce_field('paintops_pipeline_move_action', 'paintops_pipeline_nonce', true, false)
            . '<input type="hidden" name="job_id" value="' . (int) $job_id . '">'
            . '<input type="hidden" name="target_stage" value="' . esc_attr($target) . '">'
            . '<button type="submit" name="paintops_pipeline_move" value="1" class="po-jrow-move-item">' . esc_html($label) . '</button>'
            . '</form>';
    }
    // Then the standard job actions, same set/order as the board's gear menu.
    foreach ($items as $item) {
        $icon = function_exists('paintops_action_icon') ? paintops_action_icon($item['key']) : '';
        $blank = !empty($item['target_blank']) ? ' target="_blank" rel="noopener noreferrer"' : '';
        $comm = !empty($item['comm'])
            ? ' data-po-comm="' . esc_attr($item['comm']) . '" data-po-job="' . (int) $job_id . '" data-po-recipient="' . esc_attr((string) ($item['comm_recipient'] ?? '')) . '" data-po-src="job rows"'
            : '';
        $panel .= '<a href="' . esc_attr($item['url']) . '"' . $blank . $comm . '>' . $icon . esc_html($item['label']) . '</a>';
    }
    $panel .= '</div>';

    return ['toggle' => $toggle, 'panel' => $panel];
}

/**
 * The "waiting on payment" drawer for the rows view.
 *
 * One line when collapsed, the rows when opened, every figure straight from
 * paintops_receivables_snapshot() so it agrees with the alerts card above it
 * and with the board's Completed column meta.
 *
 * Returns '' for anyone who cannot view financials, and '' when nothing is
 * owed, so a clean screen stays clean.
 */
function paintops_render_waiting_on_payment_drawer(): string {
    if (!function_exists('paintops_receivables_snapshot')) {
        return '';
    }

    // The gate lives inside the snapshot, which returns an empty picture to
    // anyone without money access rather than the figures.
    $recv = paintops_receivables_snapshot();
    if ((int) $recv['count'] < 1) {
        return '';
    }

    $cur = function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$';
    $n   = (int) $recv['count'];

    $out  = '<details style="margin-top:16px;border:1px solid var(--po-card-border,#ddd);border-radius:var(--po-radius,8px);padding:10px 14px;background:var(--po-tile-bg,#fafbfc);">';
    $out .= '<summary style="cursor:pointer;font-weight:600;color:var(--po-text-muted,#667581);">Waiting on payment ('
        . (int) $n . ') - ' . esc_html(paintops_money_tidy((float) $recv['total'], $cur))
        . ' still to collect</summary>';
    $out .= '<div style="margin-top:10px;">';

    foreach ($recv['invoices'] as $inv) {
        $who = trim((string) ($inv->custFirst ?? '') . ' ' . (string) ($inv->custLast ?? ''));
        $amt = (float) ((int) ($inv->outstanding_cents ?? $inv->amount_cents)) / 100;
        $out .= '<div style="padding:6px 0;border-bottom:1px solid var(--po-card-border,#eee);">'
            . '<a href="' . esc_url(paintops_admin_url(['jobInvoice' => (int) $inv->job_id])) . '">'
            . esc_html('Invoice ' . (string) ($inv->invoice_number ?? '')) . '</a>'
            . ($who !== '' ? ' <span style="color:var(--po-text-muted,#667581);">' . esc_html($who) . '</span>' : '')
            . ' <strong>' . esc_html(paintops_money_tidy($amt, $cur)) . '</strong>'
            . '</div>';
    }

    foreach ($recv['jobs'] as $job) {
        $who = trim((string) ($job->custFirst ?? '') . ' ' . (string) ($job->custLast ?? ''));
        $title = trim((string) ($job->jobTitle ?? ''));
        $out .= '<div style="padding:6px 0;border-bottom:1px solid var(--po-card-border,#eee);">'
            . '<a href="' . esc_url(paintops_admin_url(['viewEid' => (int) $job->id])) . '">'
            . esc_html($title !== '' ? $title : ('Job #' . (int) $job->id)) . '</a>'
            . ($who !== '' ? ' <span style="color:var(--po-text-muted,#667581);">' . esc_html($who) . '</span>' : '')
            . ' <strong>' . esc_html(paintops_money_tidy((float) ($job->po_balance ?? 0), $cur)) . '</strong>'
            . '</div>';
    }

    $out .= '</div></details>';

    return $out;
}

/**
 * The rows view itself. Sections:
 *   ACTIVE JOBS  jobType 2, not completed: started first, then by date.
 *   QUOTES OUT   jobType 1, open (not completed, not Not Won).
 *   WRAPPING UP  completed jobs still owed money or missing receipts,
 *                straight from the dashboard-alert scans.
 * Statuses reuse the board's semantics (paintops_today_local naive
 * date math) so the two views never disagree about a job's state.
 */
function paintops_render_job_rows(): string {
    global $wpdb;
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }

    // Process a stage move POSTed from a row's Actions menu (Mark Completed,
    // Back to Request, etc.). The board runs this inside its own renderer;
    // in rows view the board isn't drawn, so run it here before we query the
    // lists, so a just-moved job lands in its new section on this same load.
    if (function_exists('paintops_handle_pipeline_action')) {
        paintops_handle_pipeline_action();
    }

    $jobs_t = paintops_table('jobs');
    $est_t  = paintops_table('estimates');
    $comm_t = paintops_table('comm_log');
    $cur    = function_exists('paintops_currency_symbol') ? paintops_currency_symbol() : '$';
    $today  = function_exists('paintops_today_local') ? paintops_today_local() : current_time('Y-m-d');
    $tp     = array_map('intval', explode('-', $today));
    $today_ts = mktime(0, 0, 0, $tp[1], $tp[2], $tp[0]);

    $day_diff = function ($row) use ($today_ts) {
        if ((int) ($row->startYear ?? 0) <= 0) {
            return null;
        }
        $ts = mktime(0, 0, 0, (int) $row->startMonth, (int) $row->startDay, (int) $row->startYear);
        return (int) round(($ts - $today_ts) / DAY_IN_SECONDS);
    };
    $short_date = function ($row) use ($today_ts) {
        if ((int) ($row->startYear ?? 0) <= 0) {
            return '';
        }
        $ts = mktime(0, 0, 0, (int) $row->startMonth, (int) $row->startDay, (int) $row->startYear);
        return date('M j' . (((int) $row->startYear !== (int) date('Y', $today_ts)) ? ', Y' : ''), $ts);
    };
    $money = function ($n) use ($cur) {
        $n = (float) $n;
        return $n > 0 ? $cur . number_format($n, ($n == floor($n) ? 0 : 2)) : '';
    };
    // Row value: prefer the latest estimate's total, but add-on/follow-up
    // visits (and any job priced from the Financials page rather than an
    // estimate) carry their amount as the job's gross/payout, so estTotal
    // is empty and the Value column showed blank. Fall back to the same
    // figure the job page shows via paintops_job_financial_summary().
    $row_value = function ($row) {
        $t = (float) ($row->rowTotal ?? 0);
        if ($t <= 0 && function_exists('paintops_job_financial_summary')) {
            $t = (float) (paintops_job_financial_summary((int) $row->id)['gross'] ?? 0);
        }
        return $t;
    };
    $row_open = '<div class="po-jrow">';

    // ---- Active Jobs -------------------------------------------------
    $active = $wpdb->get_results($wpdb->prepare(
        "SELECT j.*, (SELECT e.estTotal FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1) AS rowTotal
         FROM %i j WHERE j.jobType = 2 AND j.completed = 0
         ORDER BY j.id DESC LIMIT 100", $est_t, $jobs_t)) ?: [];
    usort($active, function ($a, $b) use ($day_diff) {
        // Started/today first, then upcoming soonest-first, then unscheduled.
        $da = $day_diff($a);
        $db = $day_diff($b);
        $ka = ($da === null) ? 2 : (($da <= 0) ? 0 : 1);
        $kb = ($db === null) ? 2 : (($db <= 0) ? 0 : 1);
        if ($ka !== $kb) {
            return $ka <=> $kb;
        }
        if ($ka === 1) {
            return $da <=> $db;
        }
        if ($ka === 0) {
            return $db <=> $da;
        }
        return $b->id <=> $a->id;
    });

    // The LIMIT above caps what is LISTED; the heading must not present
    // that cap as the size of the pipeline. A shop with 140 active jobs
    // read as 100 with nothing to say otherwise (2026-09-16 audit).
    $active_all = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM %i WHERE jobType = 2 AND completed = 0", $jobs_t));

    // ACTIVE AND UPCOMING ARE TWO TABLES NOW (Mike 2026-09-19). One query
    // still, split in PHP on the same $day_diff the sort above already
    // computed, so this costs nothing extra.
    //
    // Active   = started, or starting today.
    // Upcoming = starts in the future, OR has no date at all. An undated
    //            job is not underway, and putting it here is what makes
    //            "Pick a date" read as the next thing to do rather than as
    //            a fault on a job you think is running.
    $active_now = [];
    $upcoming   = [];
    foreach ($active as $j) {
        $dd = $day_diff($j);
        if ($dd !== null && $dd <= 0) {
            $active_now[] = $j;
        } else {
            $upcoming[] = $j;
        }
    }
    $capped = ($active_all > count($active)) ? ' of ' . $active_all . ' total' : '';

    // NEW LEADS FIRST, above everything (Mike's brief: the request should
    // "show up in the Jobs list as Leads"). A lead nobody looks at is
    // worth as much as the email nobody read, which is the thing the
    // quote request form exists to replace, so an unscreened one belongs
    // at the top of the screen a painter opens the app to. Returns ''
    // when nothing is waiting, which is the normal state: a section that
    // says "no new leads" every day teaches people to stop looking at
    // the top of the page. Free builds and workers get '' as well.
    $html = function_exists('paintops_render_leads_jobs_section')
        ? paintops_render_leads_jobs_section()
        : '';

    $html .= paintops_jobs_rows_heading('Active Jobs', (string) count($active_now) . ' underway' . $capped);
    $html .= '<div class="po-jrows-card">';
    if (empty($active_now)) {
        $html .= '<div class="po-jrow po-jrow-empty">Nothing underway today. Anything scheduled is in Upcoming below.</div>';
    } else {
        $html .= paintops_jobs_rows_header('Started', 'Value');
    }
    foreach ($active_now as $j) {
        $dd = $day_diff($j);
        if ($dd === null) {
            $dot = 'po-dot-amber';
            $status = 'Not scheduled';
        } elseif ($dd === 0) {
            $dot = 'po-dot-green';
            $status = 'Starts today';
        } elseif ($dd < 0) {
            $dot = 'po-dot-green';
            // No date here (Mike 2026-09-15). "Started Sep 9" next to a bare
            // "Scheduled" made the column look like it sometimes carried a
            // date and sometimes did not; the date column says when, for
            // every row, and it now sits directly to the right of this one.
            $status = 'Started';
        } else {
            $dot = 'po-dot-blue';
            $status = 'Scheduled';
        }
        $name = trim((string) $j->custFirst . ' ' . (string) $j->custLast);
        $sub  = trim($name . (trim((string) $j->custServiceCity) !== '' ? ' · ' . trim((string) $j->custServiceCity) : ''), ' ·');
        $when = ($dd !== null && $dd > 0)
            ? (($dd === 1 ? 'Tomorrow' : $short_date($j)))
            : (($dd === null) ? '<a href="' . esc_url(paintops_admin_url(['editEid' => (int) $j->id])) . '">Pick a date</a>' : 'On the board');
        if ($dd !== null && $dd <= 0) {
            $when = $short_date($j);
        }
        // COLUMN ORDER, all three sections: status, WHEN, what, who or
        // next step, money, actions (Mike 2026-09-15: "move the date column
        // next to it, connects better"). The status and the date are one
        // thought, and they were four columns apart.
        $html .= $row_open;
        $html .= '<div class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($status) . '</div>';
        $html .= '<div class="po-jrow-cell po-jrow-labeled po-jrow-when"><span class="po-jrow-clabel">Date</span><span>' . wp_kses_post($when) . '</span></div>';
        $html .= '<div class="po-jrow-main"><a class="po-jrow-title" href="' . esc_url(paintops_admin_url(['viewEid' => (int) $j->id])) . '">#' . (int) $j->id . ' · ' . esc_html(trim((string) $j->jobTitle) !== '' ? (string) $j->jobTitle : 'Job') . '</a><span class="po-jrow-sub">' . esc_html($sub) . '</span></div>';
        $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Crew</span>' . paintops_jobs_row_crew_html($j->reqWorkers ?? '') . '</div>';
        $html .= '<div class="po-jrow-money po-jrow-labeled"><span class="po-jrow-clabel">Value</span><span>' . esc_html($money($row_value($j))) . '</span></div>';
        $j_acts = paintops_render_jobs_row_actions($j, 'active');
        $html .= '<div class="po-jrow-actions">' . $j_acts['toggle'] . '</div>';
        $html .= $j_acts['panel'];
        $html .= '</div>';
    }
    $html .= '</div>';

    // ---- Upcoming ----------------------------------------------------
    $up_dated = 0;
    $up_undated = 0;
    foreach ($upcoming as $j) {
        if ($day_diff($j) === null) { $up_undated++; } else { $up_dated++; }
    }
    $up_meta = $up_dated . ' scheduled' . ($up_undated > 0 ? ', ' . $up_undated . ' needs a date' : '');
    $html .= paintops_jobs_rows_heading('Upcoming', $upcoming ? $up_meta : '');
    $html .= '<div class="po-jrows-card">';
    if (empty($upcoming)) {
        $html .= '<div class="po-jrow po-jrow-empty">Nothing scheduled ahead. Win a quote below and it lands here.</div>';
    } else {
        $html .= paintops_jobs_rows_header('Starts', 'Value');
    }
    foreach ($upcoming as $j) {
        $dd = $day_diff($j);
        if ($dd === null) {
            $dot = 'po-dot-amber';
            $status = 'Not scheduled';
        } else {
            $dot = 'po-dot-blue';
            $status = 'Scheduled';
        }
        $name = trim((string) $j->custFirst . ' ' . (string) $j->custLast);
        $sub  = trim($name . (trim((string) $j->custServiceCity) !== '' ? ' · ' . trim((string) $j->custServiceCity) : ''), ' ·');
        $when = ($dd === null)
            ? '<a href="' . esc_url(paintops_admin_url(['editEid' => (int) $j->id])) . '">Pick a date</a>'
            : ($dd === 1 ? 'Tomorrow' : $short_date($j));
        $html .= $row_open;
        $html .= '<div class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($status) . '</div>';
        $html .= '<div class="po-jrow-cell po-jrow-labeled po-jrow-when"><span class="po-jrow-clabel">Starts</span><span>' . wp_kses_post($when) . '</span></div>';
        $html .= '<div class="po-jrow-main"><a class="po-jrow-title" href="' . esc_url(paintops_admin_url(['viewEid' => (int) $j->id])) . '">#' . (int) $j->id . ' · ' . esc_html(trim((string) $j->jobTitle) !== '' ? (string) $j->jobTitle : 'Job') . '</a><span class="po-jrow-sub">' . esc_html($sub) . '</span></div>';
        $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Crew</span>' . paintops_jobs_row_crew_html($j->reqWorkers ?? '') . '</div>';
        $html .= '<div class="po-jrow-money po-jrow-labeled"><span class="po-jrow-clabel">Value</span><span>' . esc_html($money($row_value($j))) . '</span></div>';
        $u_acts = paintops_render_jobs_row_actions($j, 'active');
        $html .= '<div class="po-jrow-actions">' . $u_acts['toggle'] . '</div>';
        $html .= $u_acts['panel'];
        $html .= '</div>';
    }
    $html .= '</div>';

    // ---- Quotes Out --------------------------------------------------
    $quotes = $wpdb->get_results($wpdb->prepare(
        "SELECT j.*,
            (SELECT e.estTotal  FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1) AS rowTotal,
            (SELECT e.viewed_at FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1) AS rowViewed,
            (SELECT e.createdOn FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1) AS rowCreated,
            (SELECT MAX(c.sent_at) FROM %i c WHERE c.job_id = j.id AND c.comm_type IN ('quote_email','quote_text')) AS rowSent
         FROM %i j WHERE j.jobType = 1 AND j.completed = 0 AND j.not_won != 1
         ORDER BY j.id DESC LIMIT 50", $est_t, $est_t, $est_t, $comm_t, $jobs_t)) ?: [];

    // Count AND value across every open quote, not just the 50 that are
    // listed. The heading reads as the state of the pipeline, and the
    // LIMIT is newest-first, so the quotes it dropped were the oldest,
    // which are exactly the ones worth chasing (2026-09-16 audit).
    $quotes_all = $wpdb->get_row($wpdb->prepare(
        "SELECT COUNT(*) AS n,
                COALESCE(SUM((SELECT e.estTotal FROM %i e WHERE e.jobID = j.id ORDER BY e.estID DESC LIMIT 1)), 0) AS total
           FROM %i j
          WHERE j.jobType = 1 AND j.completed = 0 AND j.not_won != 1", $est_t, $jobs_t));
    $quotes_n     = $quotes_all ? (int) $quotes_all->n : count($quotes);
    $open_total   = $quotes_all ? (float) $quotes_all->total : 0.0;
    if (!$quotes_all) {
        foreach ($quotes as $q) {
            $open_total += (float) ($q->rowTotal ?? 0);
        }
    }
    // ACCORDION (Mike 2026-09-19). Quotes are a sales list, not today's
    // work, so they fold under Active and Upcoming. The summary carries the
    // count, the open value and how many have gone quiet, which is enough
    // to decide whether to open it. It starts open only when something in
    // it has gone quiet, since that is the only part that needs a person.
    $stale_n = 0;
    foreach ($quotes as $q) {
        $q_age = isset($q->rowCreated) && $q->rowCreated
            ? (int) floor((current_time('timestamp') - strtotime((string) $q->rowCreated)) / DAY_IN_SECONDS)
            : 0;
        if ($q_age >= (defined('PAINTOPS_QUOTE_STALE_DAYS') ? PAINTOPS_QUOTE_STALE_DAYS : 7)) {
            $stale_n++;
        }
    }
    $q_meta = $quotes_n . ($open_total > 0 ? ' · ' . $cur . number_format($open_total, 0) . ' open' : '')
        . ($stale_n > 0 ? ' · ' . $stale_n . ' quiet' : '');
    // CLOSED, ALWAYS (Mike 2026-09-20, asked twice). It opened itself
    // whenever a quote had gone quiet, which on any real book is most days,
    // so on Mike's own data it was never once seen folded and did not read
    // as an accordion at all. The summary already says "4 · $25,200 open ·
    // 4 quiet", which is the whole point of folding it: the count is the
    // headline and the rows are the detail. An accordion that decides for
    // itself when to be open is a card with extra steps.
    $html .= '<details class="po-jrows-acc">';
    $html .= '<summary class="po-jrows-accsum"><span class="po-jrows-label">Quotes Out</span>'
        . '<span class="po-jrows-meta">' . esc_html($q_meta) . '</span></summary>';
    $html .= '<div class="po-jrows-card">';
    if (empty($quotes)) {
        $html .= '<div class="po-jrow po-jrow-empty">No open quotes. Start one from New Request.</div>';
    } else {
        $html .= paintops_jobs_rows_header('Sent', 'Value');
    }
    foreach ($quotes as $q) {
        $viewed = !empty($q->rowViewed);
        $sent_ts = !empty($q->rowSent) ? strtotime((string) $q->rowSent) : 0;
        $age_days = $sent_ts > 0 ? (int) floor((current_time('timestamp') - $sent_ts) / DAY_IN_SECONDS) : null;
        $stale = ($age_days !== null && $age_days >= (defined('PAINTOPS_QUOTE_STALE_DAYS') ? PAINTOPS_QUOTE_STALE_DAYS : 7));
        if ($stale) {
            $dot = 'po-dot-amber';
            $status = 'Quiet · ' . (int) $age_days . 'd';
        } elseif ($viewed) {
            $dot = 'po-dot-green';
            $status = 'Viewed';
        } elseif ($sent_ts > 0) {
            $dot = 'po-dot-blue';
            $status = 'Sent';
        } else {
            $dot = 'po-dot-gray';
            $status = 'Not sent yet';
        }
        $valid_line = '';
        if (!empty($q->rowCreated) && function_exists('paintops_quote_expiration_ts')) {
            $exp = paintops_quote_expiration_ts((object) ['createdOn' => (string) $q->rowCreated, 'accepted' => 0]);
            if ($exp !== null) {
                $valid_line = 'Valid until ' . gmdate('M j', $exp);
            }
        }
        $mid = $sent_ts > 0 ? 'Sent ' . date('M j', $sent_ts) : 'Created' . (!empty($q->rowCreated) ? ' ' . date('M j', strtotime((string) $q->rowCreated)) : '');
        $name = trim((string) $q->custFirst . ' ' . (string) $q->custLast);
        $sub  = trim($name . (trim((string) $q->custServiceCity) !== '' ? ' · ' . trim((string) $q->custServiceCity) : ''), ' ·');
        $action = $stale
            ? '<a href="' . esc_url(paintops_admin_url(['followupCompose' => (int) $q->id])) . '">Follow up</a>'
            : esc_html($valid_line);
        $html .= $row_open;
        $html .= '<div class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($status) . '</div>';
        $html .= '<div class="po-jrow-cell">' . esc_html($mid) . '</div>';
        $html .= '<div class="po-jrow-main"><a class="po-jrow-title" href="' . esc_url(paintops_admin_url(['viewEid' => (int) $q->id])) . '">' . esc_html(trim((string) $q->jobTitle) !== '' ? (string) $q->jobTitle : ('Request #' . (int) $q->id)) . '</a><span class="po-jrow-sub">' . esc_html($sub) . '</span></div>';
        $html .= '<div class="po-jrow-cell">' . wp_kses_post($action) . '</div>';
        $html .= '<div class="po-jrow-money">' . esc_html($money($q->rowTotal)) . '</div>';
        $q_acts = paintops_render_jobs_row_actions($q, 'quote');
        $html .= '<div class="po-jrow-actions">' . $q_acts['toggle'] . '</div>';
        $html .= $q_acts['panel'];
        $html .= '</div>';
    }
    $html .= '</div>';

    $html .= '</details>';

    // ---- Waiting on payment -------------------------------------------
    // THE ROWS VIEW USED TO GO QUIET ABOUT MONEY ENTIRELY (Mike,
    // 2026-09-28: "I was missing some warnings about payments being due on
    // the row view. Shows that everything is good"). With nothing underway,
    // nothing scheduled and no quotes out, every heading on this screen read
    // as all clear while work sat uncollected. The board never had that
    // problem: its Completed column header carries "N unpaid, $X
    // outstanding" where it cannot be missed.
    //
    // This is NOT the Wrapping Up section that was removed on 2026-09-19,
    // and the two defects that removal was about are both addressed rather
    // than inherited:
    //
    //   1. It gated on paintops_user_can_manage() only, while the same
    //      figures in the alerts card gate on
    //      paintops_user_can_view_financials(), so staff without money
    //      access read balances here that were hidden from them above.
    //      This drawer is financials-gated, inside the function it calls.
    //   2. It ran the two receivable scans WITHOUT the netting the alerts
    //      card applies, so a job already covered by an unpaid invoice was
    //      counted twice, which is the $9,500-reads-as-$19,000 bug. This
    //      goes through paintops_receivables_snapshot(), which IS that
    //      netting, and which the alerts card now reads from as well.
    //
    // Collapsed, in the same visual language as the Not Won drawer beneath
    // it, so the number is visible at a glance and the rows cost nothing
    // until asked for.
    $html .= paintops_render_waiting_on_payment_drawer();

    // ---- Wrapping Up: REMOVED 2026-09-19 -----------------------------
    // It called paintops_get_unpaid_completed_jobs() and
    // paintops_get_jobs_missing_expenses(), which are the SAME two
    // functions behind "Completed Jobs With a Balance Due" and "Completed
    // Jobs Missing Expenses" in the alerts card. Every row it drew was
    // already on the page, one heading higher.
    //
    // Two real bugs went with it, which is why this is a deletion and not
    // a move:
    //   1. It gated on paintops_user_can_manage() only, while the alerts
    //      card gates those same figures on
    //      paintops_user_can_view_financials(). Staff without money access
    //      were reading balances here that were hidden from them above.
    //   2. It skipped the de-duplication the alerts card added on
    //      2026-09-16, where a job already covered by an unpaid invoice is
    //      dropped from the job-level list. A job with an invoice was
    //      therefore counted twice, which is the $9,500-reads-as-$19,000
    //      bug that audit fixed in one place and not the other.
    //
    // Both scans also ran TWICE per page load, once for each list, and
    // neither memoizes; paintops_get_jobs_missing_expenses() can be 250
    // queries on its own.
    //
    // Its two UNIQUE pieces moved into the alerts card, do not lose them:
    //   * the Collect link, whose free-tier target is the job view rather
    //     than the Pro-only Financials payments anchor;
    //   * the row Actions menu, which is the only route to Reopen as Job
    //     from this screen.

    // The "View All Jobs" / view-toggle line used to close this list.
    // It now renders ABOVE it, directly under Today's Crew, because at the
    // bottom of three sections of rows it was neither findable nor scannable
    // (Mike 2026-09-15). manage-jobs.php places it for BOTH views, so it is
    // deliberately NOT emitted here.
    return $html;
}

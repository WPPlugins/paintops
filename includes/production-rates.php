<?php
/**
 * ---------------------------------------------------------------------
 * PRODUCTION RATES
 * ---------------------------------------------------------------------
 *
 * WHAT THIS SCREEN IS FOR. A painting business runs on one number it
 * almost never actually knows: how much area one painter covers in one
 * day. Every quote leans on it, and in most shops it is a figure someone
 * half-remembers from a job that went well three years ago.
 *
 * PaintClarity already holds both halves of the answer. Hours are
 * recorded to the minute in cs_job_worker_hours, because that is how
 * payroll and job costing work. Job SIZE is cs_jobs.paintable_sqft. Area
 * divided by painter-days is the rate, and this screen does that
 * division over the last N completed jobs and shows the work.
 *
 * IT MEASURES, IT DOES NOT DECIDE. This was the design argument worth
 * having (Mike, 2026-09-21): an earlier build had the Labor Days
 * calculator silently load this measured median as its default once a
 * shop had five scored jobs. That is wrong, and not by a little. A
 * measured rate carries the February rain, the third-floor walk-up, the
 * callback that ran long, and the four sprayers who walked a warehouse
 * with lifts. None of that is in the number. The owner is the only one
 * who can weigh it. So the rate the calculator loads is the rate the
 * owner SET (Business > Pricing Rules, or per category under Job
 * Categories), and this page is the evidence beside it. Two numbers, one
 * screen, a human in the middle.
 *
 * WHY IT IS FREE. Capturing the area is free, so the shop that does the
 * work of filling the field in gets to see what it bought. Nothing here
 * touches revenue, cost, payroll or margin; it is square feet and hours.
 *
 * THE WINDOW COUNTS COMPLETED JOBS, NOT SCORED ONES. A shop with ten
 * finished jobs and four areas recorded sees ten rows, four of them with
 * a rate and six asking for an area, and the average says "from 4 of the
 * last 10". The alternative (list only the jobs that already score) hides
 * the six that need attention, so a thin page reads as a slow quarter
 * rather than a missing field. As a shop fills the field in routinely the
 * two rules converge on their own; the other direction never does.
 *
 * THE OWNER CAN OVERRULE ANY ROW. Outlier bounds catch typos, not
 * judgment: 2,000 sq ft per painter-day is absurd on a stairwell and
 * perfectly real in a warehouse. So a flagged row can be counted anyway,
 * a normal row can be left out, and either can go back to automatic. The
 * decision lives on cs_jobs.rate_review so it travels with the job.
 *
 * UNITS. Every area and rate in this file is SQ FT, always, matching the
 * column. Conversion happens only where a number is printed or read (see
 * paintops_area_from_storage() in paintops.php).
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Outlier bounds, in sq ft per painter-day. A rate outside these is
 * shown in its own section as probably a data-entry problem rather than
 * quietly averaged in.
 *
 * 25 is low enough to pass genuinely slow work (fine trim, cabinet
 * enamel, a heritage restoration) and still catch the common mistake of
 * logging a week of crew hours against one small job. 2,000 passes real
 * spray production on open commercial walls and still catches an area
 * typed with an extra zero, which is the single most likely bad entry on
 * this whole screen.
 *
 * Filterable because the honest bound depends on the trade, and a
 * cabinet shop and a warehouse painter are not the same business.
 */
if (!defined('PAINTOPS_RATE_MIN_PER_DAY')) {
    define('PAINTOPS_RATE_MIN_PER_DAY', 25);
}
if (!defined('PAINTOPS_RATE_MAX_PER_DAY')) {
    define('PAINTOPS_RATE_MAX_PER_DAY', 2000);
}

/** How many completed jobs the page looks at when nothing is chosen. */
if (!defined('PAINTOPS_RATE_WINDOW_DEFAULT')) {
    define('PAINTOPS_RATE_WINDOW_DEFAULT', 10);
}

/** The window sizes offered in the picker. */
function paintops_rate_window_options(): array {
    return [5, 10, 20, 50];
}

/**
 * The window size for this request: whatever was picked, else the
 * default. Validated against the offered list rather than clamped, so a
 * crafted query string cannot ask for 50,000 rows.
 */
function paintops_rate_window(): int {
    $asked = isset($_GET['rateWindow']) ? (int) $_GET['rateWindow'] : 0;
    return in_array($asked, paintops_rate_window_options(), true) ? $asked : PAINTOPS_RATE_WINDOW_DEFAULT;
}

/**
 * The outlier bounds, filtered, as [min, max] in sq ft per painter-day.
 * Always returns a sane pair: a filter that inverts or zeroes them falls
 * back to the constants rather than silently flagging every job.
 */
function paintops_rate_bounds(): array {
    $min = (float) apply_filters('paintops_rate_min_per_day', PAINTOPS_RATE_MIN_PER_DAY);
    $max = (float) apply_filters('paintops_rate_max_per_day', PAINTOPS_RATE_MAX_PER_DAY);
    if ($min <= 0 || $max <= 0 || $min >= $max) {
        return [(float) PAINTOPS_RATE_MIN_PER_DAY, (float) PAINTOPS_RATE_MAX_PER_DAY];
    }
    return [$min, $max];
}

/**
 * The last $limit completed jobs, each with whatever it can contribute to
 * a production rate, newest first.
 *
 * Every returned row carries a 'state' saying what it is:
 *   scored    counted in the average
 *   flagged   a rate outside the bounds, shown separately, not counted
 *   excluded  the owner left it out by hand
 *   no_area   finished, hours logged, nobody recorded how big it was
 *   no_hours  finished and measured, but no hours were ever logged
 *
 * WHAT IS LEFT OUT OF THE WINDOW ENTIRELY, rather than listed and
 * skipped:
 *   - jobs flagged "exclude from reports", the same flag the Business
 *     Financial Report already honors. If a job is not in the books it is
 *     not in the rates either.
 *   - callbacks and punch-list visits (visit_type <> 'original'). Their
 *     hours belong to the original job, and a two-hour touch-up against a
 *     3,000 sq ft area would read as a spectacular day's work.
 *   - anything not finished. A job half-done has all of its area and only
 *     some of its hours, which is the exact shape of a fake record rate.
 *
 * MEDIAN, NOT MEAN, for the headline. One mistyped area drags a mean
 * somewhere useless, and a painter who checks the number against their
 * gut once and finds it absurd never looks again.
 *
 * @return array{
 *   rows: array<int, array<string, mixed>>,
 *   scored: int,
 *   flagged: int,
 *   excluded: int,
 *   missing: int,
 *   total: int,
 *   median: float,
 *   by_category: array<int, array{rate: float, samples: int, name: string}>
 * }
 */
function paintops_production_rate_rows(int $limit = 0): array {
    global $wpdb;

    $limit = $limit > 0 ? $limit : PAINTOPS_RATE_WINDOW_DEFAULT;

    $out = [
        'rows'        => [],
        'scored'      => 0,
        'flagged'     => 0,
        'excluded'    => 0,
        'missing'     => 0,
        'total'       => 0,
        'median'      => 0.0,
        'by_category' => [],
    ];

    $jobs_t  = paintops_table('jobs');
    $hours_t = paintops_table('job_worker_hours');
    if ($jobs_t === '' || $hours_t === '') {
        return $out;
    }

    // A partially migrated install has neither column yet. Read the real
    // table rather than assuming the CREATE statement describes it: every
    // column added by ALTER is invisible to that statement, which is the
    // mistake that produced two shipped defects in 1.2.052.
    $cols = $wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM %i", $jobs_t));
    $cols = is_array($cols) ? $cols : [];
    if (!in_array('paintable_sqft', $cols, true)) {
        return $out;
    }
    $has_review = in_array('rate_review', $cols, true);

    // completed_date DESC puts undated-but-completed jobs last on both
    // MySQL and SQLite (NULLs sort last on DESC in each), which is the
    // order that reads right: a job with a real completion date is better
    // evidence of "recent" than one without.
    $review_select = $has_review ? 'j.rate_review' : '0 AS rate_review';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT j.id, j.jobTitle, j.jobCat, j.paintable_sqft, j.completed_date, {$review_select}
           FROM %i j
          WHERE j.exclude_from_reports = 0
            AND j.visit_type = 'original'
            AND (j.completed = 1 OR j.completed_date IS NOT NULL OR j.job_status = 'completed')
          ORDER BY j.completed_date DESC, j.id DESC
          LIMIT %d",
        $jobs_t,
        $limit
    ));
    $rows = is_array($rows) ? $rows : [];
    if (empty($rows)) {
        return $out;
    }

    $ids = array_map(static function ($r) { return (int) $r->id; }, $rows);

    // Hours per job AND who logged them, in one pass. Grouping by both
    // columns gives the worker list for free; summing in PHP gives the
    // job total. A second query for the same rows would just be a second
    // chance for the two to disagree.
    $id_in = implode(',', array_fill(0, count($ids), '%d'));
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- literal %d placeholder list sized to the id array; every value travels through prepare()
    $hour_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT job_id, user_id, SUM(hours) AS h FROM %i WHERE job_id IN ({$id_in}) GROUP BY job_id, user_id",
        array_merge([$hours_t], $ids)
    ));

    $job_hours   = [];
    $job_workers = [];
    foreach ((array) $hour_rows as $hr) {
        $jid = (int) $hr->job_id;
        $h   = (float) $hr->h;
        if ($h <= 0) {
            continue; // a zero-hour row says someone opened the form and closed it
        }
        $job_hours[$jid] = ($job_hours[$jid] ?? 0.0) + $h;
        $job_workers[$jid][(int) $hr->user_id] = $h;
    }

    // Worker display names for everyone who logged an hour in this window,
    // in one query instead of one per row.
    $worker_ids = [];
    foreach ($job_workers as $per_job) {
        foreach (array_keys($per_job) as $wid) {
            $worker_ids[$wid] = true;
        }
    }
    $names = [];
    if (!empty($worker_ids)) {
        foreach (get_users(['include' => array_keys($worker_ids), 'fields' => ['ID', 'display_name']]) as $u) {
            $names[(int) $u->ID] = (string) $u->display_name;
        }
    }

    $categories    = function_exists('paintops_job_categories') ? paintops_job_categories() : [];
    $hours_per_day = paintops_rate_workday_hours();
    [$min_rate, $max_rate] = paintops_rate_bounds();

    $scored_rates   = [];
    $cat_rates      = [];

    foreach ($rows as $r) {
        $jid    = (int) $r->id;
        $area   = ($r->paintable_sqft === null || $r->paintable_sqft === '') ? null : (float) $r->paintable_sqft;
        $hours  = (float) ($job_hours[$jid] ?? 0);
        $review = (int) $r->rate_review;
        $cat_id = (int) $r->jobCat;

        $crew = [];
        foreach (($job_workers[$jid] ?? []) as $wid => $wh) {
            $crew[] = [
                'id'    => (int) $wid,
                'name'  => (string) ($names[(int) $wid] ?? ''),
                'hours' => (float) $wh,
            ];
        }
        // Most hours first: on a mixed crew the person who was actually
        // there all week should be the first name you read.
        usort($crew, static function ($a, $b) { return $b['hours'] <=> $a['hours']; });

        $painter_days = $hours > 0 ? ($hours / $hours_per_day) : 0.0;
        $rate = ($area !== null && $area > 0 && $painter_days > 0) ? ($area / $painter_days) : 0.0;

        // STATE, IN THIS ORDER, AND THE ORDER IS THE POINT. A hand
        // exclusion wins over everything, including over the data being
        // fine, because that is what the owner asked for. Missing data
        // comes next, because a job with no area is not an outlier, it is
        // an unanswered question. Only then do the bounds get a say, and
        // a hand inclusion overrules them.
        if ($review === 2) {
            $state = 'excluded';
        } elseif ($area === null || $area <= 0) {
            $state = 'no_area';
        } elseif ($hours <= 0) {
            $state = 'no_hours';
        } elseif (($rate < $min_rate || $rate > $max_rate) && $review !== 1) {
            $state = 'flagged';
        } else {
            $state = 'scored';
        }

        if ($state === 'scored') {
            $scored_rates[] = $rate;
            if ($cat_id > 0) {
                $cat_rates[$cat_id][] = $rate;
            }
            $out['scored']++;
        } elseif ($state === 'flagged') {
            $out['flagged']++;
        } elseif ($state === 'excluded') {
            $out['excluded']++;
        } else {
            $out['missing']++;
        }

        $out['rows'][] = [
            'id'           => $jid,
            'title'        => trim((string) $r->jobTitle) !== '' ? (string) $r->jobTitle : 'Job',
            'cat_id'       => $cat_id,
            'cat_name'     => (string) ($categories[$cat_id]['name'] ?? ''),
            'date'         => ($r->completed_date === null || $r->completed_date === '') ? '' : (string) $r->completed_date,
            'area'         => $area,
            'hours'        => $hours,
            'painter_days' => $painter_days,
            'rate'         => $rate,
            'crew'         => $crew,
            'review'       => $review,
            'state'        => $state,
        ];
    }

    $out['total']  = count($out['rows']);
    $out['median'] = paintops_rate_median($scored_rates);

    foreach ($cat_rates as $cat_id => $list) {
        $out['by_category'][$cat_id] = [
            'rate'    => paintops_rate_median($list),
            'samples' => count($list),
            'name'    => (string) ($categories[$cat_id]['name'] ?? ('Category ' . $cat_id)),
        ];
    }
    // Strongest evidence first, so the pill a shop should trust most is
    // the one nearest the headline it sits beside.
    uasort($out['by_category'], static function ($a, $b) { return $b['samples'] <=> $a['samples']; });

    return $out;
}

/** Median of a list of rates. Returns 0.0 for an empty list. */
function paintops_rate_median(array $rates): float {
    $rates = array_values(array_filter(array_map('floatval', $rates), static function ($r) { return $r > 0; }));
    $n = count($rates);
    if ($n === 0) {
        return 0.0;
    }
    sort($rates, SORT_NUMERIC);
    $mid = (int) floor($n / 2);
    $median = ($n % 2 === 0) ? (($rates[$mid - 1] + $rates[$mid]) / 2) : $rates[$mid];
    return round($median, 1);
}

/**
 * The length of a work day used to turn logged hours into painter-days,
 * from Business Settings > Pricing Rules. A shop on ten hour days and a
 * shop on eight hour days do not have comparable "days", which is the
 * whole reason this is a setting and not an 8 in this file.
 */
function paintops_rate_workday_hours(): float {
    $rules = function_exists('paintops_pricing_rules') ? paintops_pricing_rules() : [];
    $hours = (float) ($rules['workday_hours'] ?? 8);
    return $hours > 0 ? $hours : 8.0;
}

/**
 * A stored sq ft rate, printed in this site's own unit.
 *
 * ONE DECIMAL ON A METRIC SITE, NONE ON AN IMPERIAL ONE, and the reason is
 * the size of the numbers rather than a preference. 300 sq ft per
 * painter-day is 27.9 sq meters, so rounding both to whole numbers turns a
 * 300-vs-320 comparison into 28 vs 30 and a real 6% difference reads as
 * 7%. A whole sq ft is a rounding error; a whole sq meter is 11 of them.
 */
function paintops_rate_display(float $stored_rate): string {
    $shown = paintops_area_from_storage($stored_rate);
    return number_format($shown, paintops_uses_metric() ? 1 : 0);
}

/**
 * Handle an include/exclude/automatic click. Returns a notice string, or
 * '' when this request was not one.
 */
function paintops_rate_handle_review(): string {
    if (empty($_POST['paintops_rate_review'])) {
        return '';
    }
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }
    check_admin_referer('paintops_rate_review_action');

    $job_id = (int) ($_POST['rate_job_id'] ?? 0);
    $value  = (int) ($_POST['rate_review_value'] ?? 0);
    if ($job_id <= 0 || !in_array($value, [0, 1, 2], true)) {
        return '';
    }

    global $wpdb;
    $jobs_t = paintops_table('jobs');
    if ($jobs_t === '') {
        return '';
    }
    $cols = $wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM %i", $jobs_t));
    if (!is_array($cols) || !in_array('rate_review', $cols, true)) {
        return '';
    }

    $wpdb->update($jobs_t, ['rate_review' => $value], ['id' => $job_id], ['%d'], ['%d']);

    if ($value === 1) {
        return 'Job #' . $job_id . ' is now counted in your rates.';
    }
    if ($value === 2) {
        return 'Job #' . $job_id . ' is now left out of your rates.';
    }
    return 'Job #' . $job_id . ' is back to being decided automatically.';
}

/**
 * One include/exclude/automatic button, as its own tiny POST form.
 *
 * A form per button rather than a checkbox grid on purpose: a checkbox
 * needs a Save button somewhere, and a Save button on a page of twenty
 * rows means an owner can tick four boxes, read the page, and never
 * realize the numbers in front of them are the old ones. One click, one
 * change, one recomputed page.
 */
function paintops_rate_review_button(int $job_id, int $value, string $label, string $title = ''): string {
    $html = '<form method="post" class="po-prates-act">';
    $html .= paintops_nonce_field('paintops_rate_review_action', '_wpnonce', true, false);
    $html .= '<input type="hidden" name="rate_job_id" value="' . esc_attr((string) $job_id) . '">';
    $html .= '<input type="hidden" name="rate_review_value" value="' . esc_attr((string) $value) . '">';
    $html .= '<button type="submit" name="paintops_rate_review" value="1" class="po-prates-btn"'
        . ($title !== '' ? ' title="' . esc_attr($title) . '"' : '') . '>' . esc_html($label) . '</button>';
    $html .= '</form>';
    return $html;
}

/** The crew cell: the same avatar treatment the jobs page row view uses. */
function paintops_rate_crew_html(array $crew): string {
    if (empty($crew)) {
        return '<span class="po-jrow-dim">&mdash;</span>';
    }
    $out = '<span class="po-jrow-crew">';
    $shown = 0;
    foreach ($crew as $member) {
        if ($shown >= 3) {
            break;
        }
        $name = trim((string) $member['name']);
        if ($name === '') {
            continue;
        }
        $bits = preg_split('/\s+/', $name);
        $ini = strtoupper(substr((string) $bits[0], 0, 1) . (count($bits) > 1 ? substr((string) $bits[count($bits) - 1], 0, 1) : ''));
        $out .= '<span class="po-jrow-avatar" title="' . esc_attr($name . ' - ' . number_format((float) $member['hours'], 1) . ' hours') . '">' . esc_html($ini) . '</span>';
        $shown++;
    }
    if (count($crew) > $shown) {
        $out .= '<span class="po-jrow-avatar po-jrow-avatar-more">+' . (int) (count($crew) - $shown) . '</span>';
    }
    $out .= '</span>';

    // Names as text under the avatars. On every other screen the avatars
    // alone are enough because the row is about the job; here the row is
    // partly about WHO, and initials in a circle do not answer that.
    $first_names = [];
    foreach ($crew as $member) {
        $name = trim((string) $member['name']);
        if ($name === '') {
            continue;
        }
        $bits = preg_split('/\s+/', $name);
        $first_names[] = (string) $bits[0];
    }
    if (!empty($first_names)) {
        $out .= '<span class="po-prates-crewnames">' . esc_html(implode(', ', array_slice($first_names, 0, 4))) . '</span>';
    }

    return $out;
}

/** One row of the jobs table. */
function paintops_rate_row_html(array $row, string $unit, bool $can_manage): string {
    $rate_txt = '';
    if ($row['rate'] > 0) {
        $rate_txt = paintops_rate_display((float) $row['rate']);
    }

    $date = $row['date'] !== '' ? date_i18n('M j, Y', strtotime($row['date'])) : 'No date';

    $sub_bits = [];
    if ($row['cat_name'] !== '') {
        $sub_bits[] = $row['cat_name'];
    }
    if ($row['painter_days'] > 0) {
        $sub_bits[] = number_format((float) $row['painter_days'], 1) . ' painter-days';
    }

    $area_txt = ($row['area'] !== null && $row['area'] > 0)
        ? number_format(paintops_area_from_storage((float) $row['area']), 0)
        : '';

    $html = '<div class="po-jrow po-prates-row is-' . esc_attr($row['state']) . '">';

    // Column 1: the rate, or why there isn't one. This is the leftmost
    // cell rather than the last because it is the only reason the row is
    // on the page at all.
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-prates-rate"><span class="po-jrow-clabel">Rate</span>';
    if ($rate_txt !== '') {
        $html .= '<span class="po-prates-ratenum">' . esc_html($rate_txt) . '</span><span class="po-prates-rateunit">' . esc_html($unit) . '/day</span>';
    } elseif ($row['state'] === 'no_area') {
        $html .= '<span class="po-jrow-dim">No area</span>';
    } elseif ($row['state'] === 'no_hours') {
        $html .= '<span class="po-jrow-dim">No hours</span>';
    } else {
        $html .= '<span class="po-jrow-dim">&mdash;</span>';
    }
    $html .= '</div>';

    // Column 2: the job itself.
    $html .= '<div class="po-jrow-main">'
        . '<a class="po-jrow-title" href="' . esc_url(paintops_admin_url(['viewEid' => (int) $row['id']])) . '">#' . (int) $row['id'] . ' &middot; ' . esc_html($row['title']) . '</a>'
        . '<span class="po-jrow-sub">' . esc_html(implode(' · ', $sub_bits)) . '</span>'
        . '</div>';

    // Column 3: date completed.
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Completed</span><span>' . esc_html($date) . '</span></div>';

    // Column 4: area, with a link to go and fill it in when it is missing.
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Area</span>';
    if ($area_txt !== '') {
        $html .= '<span>' . esc_html($area_txt) . ' ' . esc_html($unit) . '</span>';
    } else {
        $html .= '<a href="' . esc_url(paintops_admin_url(['editEid' => (int) $row['id']])) . '">Add area</a>';
    }
    $html .= '</div>';

    // Column 5: hours logged.
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Hours</span>';
    if ($row['hours'] > 0) {
        $html .= '<span>' . esc_html(number_format((float) $row['hours'], 1)) . '</span>';
    } else {
        $html .= '<a href="' . esc_url(paintops_admin_url(['jobPulse' => (int) $row['id']])) . '">Add hours</a>';
    }
    $html .= '</div>';

    // Column 6: who was on it.
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-prates-crew"><span class="po-jrow-clabel">Crew</span>'
        . paintops_rate_crew_html((array) $row['crew']) . '</div>';

    // Column 7: the owner's override, and a marker saying when one is in
    // force. A number that was decided by hand should never look like a
    // number that was decided by arithmetic.
    $html .= '<div class="po-jrow-cell po-prates-actions">';
    if ($can_manage) {
        if ($row['review'] === 1) {
            $html .= '<span class="po-prates-tag">Counted by you</span>'
                . paintops_rate_review_button((int) $row['id'], 0, 'Undo', 'Go back to letting PaintClarity decide');
        } elseif ($row['review'] === 2) {
            $html .= '<span class="po-prates-tag is-out">Left out by you</span>'
                . paintops_rate_review_button((int) $row['id'], 0, 'Undo', 'Go back to letting PaintClarity decide');
        } elseif ($row['state'] === 'flagged') {
            $html .= paintops_rate_review_button((int) $row['id'], 1, 'Count it anyway', 'Use this job in your rates even though the number looks unusual');
        } elseif ($row['state'] === 'scored') {
            $html .= paintops_rate_review_button((int) $row['id'], 2, 'Leave out', 'Keep this job out of your rates');
        }
    } elseif ($row['review'] === 1) {
        $html .= '<span class="po-prates-tag">Counted by hand</span>';
    } elseif ($row['review'] === 2) {
        $html .= '<span class="po-prates-tag is-out">Left out by hand</span>';
    }
    $html .= '</div>';

    $html .= '</div>';
    return $html;
}

/**
 * The Production Rates screen.
 */
function paintops_render_production_rates_page(): string {
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '<p>You do not have permission to view production rates.</p>';
    }

    paintops_enqueue_style('production-rates');

    $notice = paintops_rate_handle_review();

    $window = paintops_rate_window();
    $data   = paintops_production_rate_rows($window);
    $unit   = paintops_area_unit_label();

    $set = paintops_category_production_rate(0);

    [$min_rate, $max_rate] = paintops_rate_bounds();

    $can_manage = true; // gated at the top of this function

    ob_start();

    echo wp_kses(paintops_screen_title(
        'Production Rates',
        paintops_screen_context([
            'last ' . (int) $window . ' completed jobs',
            $data['scored'] > 0 ? $data['scored'] . ' with a rate' : 'nothing measured yet',
        ])
    ), paintops_kses_allowed_html(), paintops_kses_protocols());

    if ($notice !== '') {
        echo '<div class="paintops-notice is-success">' . esc_html($notice) . '</div>';
    }

    // ------------------------------------------------------------------
    // THE HEADLINE. One measured number, the categories beside it, and
    // the rate the owner actually quotes from underneath. The comparison
    // between those last two is the entire point of the screen, so it is
    // never more than one glance away from the number it comments on.
    // ------------------------------------------------------------------
    echo '<div class="po-prates-hero">';
    echo '<div class="po-prates-hero-label">Measured from your own finished work</div>';

    if ($data['median'] > 0) {
        echo '<div class="po-prates-hero-row">';
        echo '<div class="po-prates-hero-num">' . esc_html(paintops_rate_display((float) $data['median'])) . '<span class="po-prates-hero-unit">' . esc_html($unit) . ' per painter-day</span></div>';

        if (!empty($data['by_category'])) {
            echo '<div class="po-prates-pills">';
            foreach ($data['by_category'] as $cat) {
                echo '<span class="po-prates-pill" title="' . esc_attr('Median of ' . $cat['samples'] . ' ' . ($cat['samples'] === 1 ? 'job' : 'jobs') . ' in this window') . '">'
                    . '<span class="po-prates-pill-name">' . esc_html($cat['name']) . '</span>'
                    . '<span class="po-prates-pill-rate">' . esc_html(paintops_rate_display((float) $cat['rate'])) . '</span>'
                    . '<span class="po-prates-pill-n">' . esc_html((string) (int) $cat['samples']) . '</span>'
                    . '</span>';
            }
            echo '</div>';
        }
        echo '</div>';

        $from_bits = [
            'from ' . (int) $data['scored'] . ' of the last ' . (int) $data['total'] . ' completed ' . ($data['total'] === 1 ? 'job' : 'jobs'),
        ];
        if ($data['missing'] > 0) {
            $from_bits[] = (int) $data['missing'] . ' missing an area or hours';
        }
        if ($data['flagged'] > 0) {
            $from_bits[] = (int) $data['flagged'] . ' set aside as unlikely';
        }
        if ($data['excluded'] > 0) {
            $from_bits[] = (int) $data['excluded'] . ' you left out';
        }
        echo '<div class="po-prates-hero-sub">' . esc_html(implode(' · ', $from_bits)) . '</div>';
    } else {
        echo '<div class="po-prates-hero-row"><div class="po-prates-hero-num po-prates-hero-empty">Not yet</div></div>';
        if ($data['total'] === 0) {
            echo '<div class="po-prates-hero-sub">Nothing to measure yet. Once a job is finished, has a Paintable Area on it, and has hours logged against it, its rate shows up here.</div>';
        } else {
            echo '<div class="po-prates-hero-sub">' . esc_html('None of your last ' . (int) $data['total'] . ' completed jobs has both an area and logged hours yet. Fill in Paintable Area on a finished job and its rate appears below.') . '</div>';
        }
    }

    // The set rate, and how it compares. Said in words, not as a
    // percentage: an owner reading this wants to know whether to change
    // the figure they quote from, not to admire a variance.
    echo '<div class="po-prates-set">';
    echo '<span class="po-prates-set-label">You quote from</span> ';
    echo '<strong>' . esc_html(paintops_rate_display((float) $set['rate'])) . ' ' . esc_html($unit) . ' per painter-day</strong>';
    if ($data['median'] > 0) {
        // THE GAP IS SAID AS A PERCENTAGE, NOT A DIFFERENCE IN AREA. "12%
        // higher" is a sentence an owner can act on; "5 sq meters higher"
        // needs the reader to divide it back out before it means anything,
        // and on a metric site the rounded whole numbers made the same gap
        // look like a different one.
        $diff = (float) $data['median'] - (float) $set['rate'];
        $pct  = $set['rate'] > 0 ? abs($diff) / (float) $set['rate'] * 100 : 0;
        if ($pct >= 10) {
            echo ', and your finished work measured about ' . esc_html(number_format($pct, 0)) . '% ' . ($diff > 0 ? 'higher' : 'lower') . '. Worth a look before your next quote.';
        } else {
            echo ', which is close to what your finished work measured.';
        }
    } else {
        echo '.';
    }
    echo ' <a href="' . esc_url(admin_url('admin.php?page=paintops-business')) . '">Change it under Business &gt; Pricing Rules</a>, or per category under Job Categories.';
    echo '</div>';

    echo '</div>'; // .po-prates-hero

    // ------------------------------------------------------------------
    // THE WINDOW PICKER: LINKS, NOT A FORM.
    //
    // It was a GET form with a hidden prodRates field, and on the FRONT END
    // that quietly did not work. The app page is reached as
    // ?page_id=4&prodRates=1, and a GET form submits only its own fields,
    // so choosing 5 navigated to /?prodRates=1&rateWindow=5, dropped the
    // page_id, and WordPress served the blog index instead of the app. The
    // window looked like it had been ignored.
    //
    // paintops_admin_url() is the one thing in the plugin that knows both
    // contexts (admin.php?page=paintops vs the app page's permalink), so a
    // link built with it is right in both. No hidden fields to forget, no
    // scripting, and each option is a real URL a shop can bookmark.
    // ------------------------------------------------------------------
    echo '<div class="po-prates-window"><span class="po-prates-window-label">Look at the last</span>';
    foreach (paintops_rate_window_options() as $opt) {
        $is_on = ($opt === $window);
        echo '<a class="po-prates-wopt' . ($is_on ? ' is-on' : '') . '" href="'
            . esc_url(paintops_admin_url(['prodRates' => 1, 'rateWindow' => $opt])) . '"'
            . ($is_on ? ' aria-current="true"' : '') . '>' . esc_html((string) $opt) . '</a>';
    }
    echo '<span class="po-prates-window-label">completed jobs</span></div>';

    // ------------------------------------------------------------------
    // THE JOBS. Every completed job in the window, scored or not, so the
    // gaps are as visible as the numbers.
    // ------------------------------------------------------------------
    $normal  = [];
    $flagged = [];
    foreach ($data['rows'] as $row) {
        if ($row['state'] === 'flagged') {
            $flagged[] = $row;
        } else {
            $normal[] = $row;
        }
    }

    echo wp_kses(paintops_jobs_rows_heading('Jobs in this window', count($normal) . ' ' . (count($normal) === 1 ? 'job' : 'jobs')), paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<div class="po-jrows-card po-prates">';
    echo '<div class="po-jrow po-jrow-head po-prates-row" aria-hidden="true">'
        . '<div class="po-prates-rate">Rate</div>'
        . '<div>Job</div>'
        . '<div>Completed</div>'
        . '<div>Area</div>'
        . '<div>Hours</div>'
        . '<div>Crew</div>'
        . '<div></div>'
        . '</div>';
    if (empty($normal)) {
        echo '<div class="po-jrow po-jrow-empty">No completed jobs yet. A job shows up here once it is marked complete.</div>';
    }
    foreach ($normal as $row) {
        echo wp_kses(paintops_rate_row_html($row, $unit, $can_manage), paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    echo '</div>';

    // ------------------------------------------------------------------
    // THE FLAGGED JOBS. Their own section, with the reason said plainly,
    // because "we ignored these" is a claim that owes an explanation.
    // ------------------------------------------------------------------
    if (!empty($flagged)) {
        echo wp_kses(paintops_jobs_rows_heading('Probably needs a correction', count($flagged) . ' ' . (count($flagged) === 1 ? 'job' : 'jobs')), paintops_kses_allowed_html(), paintops_kses_protocols());
        echo '<div class="po-prates-explain">';
        echo esc_html('These jobs worked out to less than ' . paintops_rate_display($min_rate) . ' or more than ' . paintops_rate_display($max_rate) . ' ' . $unit . ' per painter-day, which usually means an area was typed with a digit too many or too few, or hours are still missing. They are not counted in the numbers above.');
        echo ' ' . esc_html('If one of them is real, count it: four sprayers on open warehouse walls genuinely do move that fast.');
        echo '</div>';
        echo '<div class="po-jrows-card po-prates">';
        foreach ($flagged as $row) {
            echo wp_kses(paintops_rate_row_html($row, $unit, $can_manage), paintops_kses_allowed_html(), paintops_kses_protocols());
        }
        echo '</div>';
    }

    // How the arithmetic works, once, at the bottom, for the reader who
    // wants to check it rather than take it.
    echo '<div class="po-prates-foot">';
    echo esc_html('How this is worked out: every hour logged against a job is added up and divided by your ' . number_format(paintops_rate_workday_hours(), 1) . ' hour work day to give painter-days, then the job\'s paintable area is divided by that. The headline is the middle value of those rates, not the average, so one bad entry cannot drag it. Callbacks, punch-list visits and jobs marked "exclude from reports" are not included at all.');
    echo '</div>';

    return (string) ob_get_clean();
}

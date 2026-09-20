<?php
/**
 * CREW AVAILABILITY
 * =====================================================================
 * Answers one question for the job form: on the days this job runs, is
 * each worker free?
 *
 * Two answers, and they are deliberately NOT the same strength
 * (Mike 2026-09-17):
 *
 *   TIME OFF is a HARD BLOCK. Approved time off is a promise the
 *   business already made to a person, and a scheduling tool that lets
 *   you book over it is worse than no tool, because it launders the
 *   mistake through something that looked authoritative. The save is
 *   refused server-side, not just warned about in the browser.
 *
 *   ALREADY ON ANOTHER JOB is a WARNING ONLY. Mike: "I have been on 2
 *   different callbacks in a day and suspect this is common. A
 *   supervisor may be scheduled to work at 2-3 jobs and will be on the
 *   same schedule." Overlap is normal in this trade; the tool's job is
 *   to make sure it is deliberate, not to forbid it.
 *
 * This file is FREE (scheduling is the core loop, not a Pro report).
 *
 * WHAT WAS HERE BEFORE: the job form ran a single query for other jobs
 * sharing the exact START DAY. It missed a three-day job overlapping
 * another one on day two, never ran at all on a NEW job (it sat inside
 * the edit branch), never looked at time off, and could not update when
 * the date changed because it was rendered once server-side.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every calendar day a job occupies, as 'Y-m-d'. Scheduled days are
 * calendar days here, matching how the job chips and Job Pulse already
 * count them; a business that does not work weekends still has the
 * crew committed across them as far as the schedule is concerned.
 */
function paintops_job_date_span(int $year, int $month, int $day, int $days): array {
    if ($year < 1970 || $month < 1 || $month > 12 || $day < 1 || $day > 31) {
        return [];
    }
    $days  = max(1, min(90, $days));
    $start = mktime(0, 0, 0, $month, $day, $year);
    if ($start === false) {
        return [];
    }
    $out = [];
    for ($i = 0; $i < $days; $i++) {
        $out[] = date('Y-m-d', strtotime("+{$i} day", $start));
    }
    return $out;
}

/**
 * Time-off dates per worker, expanded from cs_timeoff.
 *
 * The table stores a start day/month/year, a run length, and a repeat
 * flag, with user_id as the same '#1##5#' delimited list the rest of the
 * plugin uses. A REPEATING entry is an annual one (a birthday, a
 * standing day), so it is projected onto whichever years the job being
 * checked actually touches rather than only the current one, which is
 * what the calendar does. Otherwise a job booked next January would miss
 * a repeat the calendar will happily draw when January arrives.
 *
 * Returns user_id => ['Y-m-d' => true].
 */
function paintops_worker_timeoff_dates(array $years): array {
    global $wpdb;

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, day, month, year, daysOff, isRepeat FROM %i", paintops_table('timeoff')));

    $years = array_values(array_unique(array_map('intval', $years)));
    $out   = [];

    foreach ((array) $rows as $row) {
        $ids     = function_exists('paintops_parse_worker_ids') ? paintops_parse_worker_ids($row->user_id) : [];
        $len     = max(1, (int) $row->daysOff);
        $repeat  = (int) $row->isRepeat === 1;
        $subject = $repeat ? $years : [(int) $row->year];

        foreach ($subject as $y) {
            $start = mktime(0, 0, 0, (int) $row->month, (int) $row->day, $y);
            if ($start === false) {
                continue;
            }
            for ($i = 0; $i < $len; $i++) {
                $date = date('Y-m-d', strtotime("+{$i} day", $start));
                foreach ($ids as $uid) {
                    $out[(int) $uid][$date] = true;
                }
            }
        }
    }

    return $out;
}

/**
 * The full availability picture for a set of workers over a job's span.
 *
 * Returns user_id => [
 *   'off'  => ['Y-m-d', ...],                       // hard blockers
 *   'jobs' => [ ['id'=>int,'title'=>string,'dates'=>['Y-m-d',...]] ]  // warnings
 * ]
 *
 * Only workers with something to report appear, so an empty array means
 * the whole crew is clear and the form has nothing to say.
 */
function paintops_crew_availability(array $user_ids, int $year, int $month, int $day, int $days, int $exclude_job_id = 0): array {
    global $wpdb;

    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
    $span     = paintops_job_date_span($year, $month, $day, $days);
    if (!$user_ids || !$span) {
        return [];
    }

    $span_set = array_fill_keys($span, true);
    $years    = array_values(array_unique(array_map(static function ($d) {
        return (int) substr($d, 0, 4);
    }, $span)));

    $out = [];

    // --- time off ---
    $off_map = paintops_worker_timeoff_dates($years);
    foreach ($user_ids as $uid) {
        $hits = array_keys(array_intersect_key($off_map[$uid] ?? [], $span_set));
        if ($hits) {
            sort($hits);
            $out[$uid]['off'] = $hits;
        }
    }

    // --- other jobs ---
    // Candidates are narrowed by year in SQL and the actual overlap is
    // computed in PHP, because the schedule is stored as separate
    // day/month/year integers plus a length and cannot be range-queried.
    // A job starting in December can run into January, so the year
    // before each span year is included.
    $year_in = array_values(array_unique(array_merge($years, array_map(static function ($y) {
        return $y - 1;
    }, $years))));
    $place = implode(',', array_fill(0, count($year_in), '%d'));

    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- literal %d placeholder list sized to the year array; args travel as one merged array
    $jobs = $wpdb->get_results($wpdb->prepare(
        "SELECT id, jobTitle, jobCat, reqWorkers, startYear, startMonth, startDay, reqDays, visit_type
         FROM %i
         WHERE jobType = 2
           AND id <> %d
           AND COALESCE(not_won, 0) = 0
           AND startYear IN ({$place})",
        array_merge([paintops_table('jobs'), $exclude_job_id], $year_in)));

    foreach ((array) $jobs as $job) {
        $job_span = paintops_job_date_span(
            (int) $job->startYear, (int) $job->startMonth, (int) $job->startDay, max(1, (int) $job->reqDays));
        if (!$job_span) {
            continue;
        }
        $overlap = array_values(array_intersect($job_span, $span));
        if (!$overlap) {
            continue;
        }
        $assigned = function_exists('paintops_parse_worker_ids') ? paintops_parse_worker_ids($job->reqWorkers) : [];
        foreach ($user_ids as $uid) {
            if (!in_array($uid, $assigned, true)) {
                continue;
            }
            $title = trim((string) $job->jobTitle);
            if ($title === '' && function_exists('paintops_get_category_details')) {
                $title = (string) paintops_get_category_details((int) $job->jobCat, 0);
            }
            $out[$uid]['jobs'][] = [
                'id'    => (int) $job->id,
                'title' => $title !== '' ? $title : ('Job #' . (int) $job->id),
                'dates' => $overlap,
            ];
        }
    }

    return $out;
}

/**
 * One short human sentence for a worker's conflicts, or ''.
 * $kind is 'off' or 'jobs'; they are never mixed, because one is a
 * refusal and the other is a caution and blurring them would make the
 * refusal negotiable.
 */
function paintops_availability_phrase(array $entry, string $kind): string {
    if ($kind === 'off') {
        $dates = $entry['off'] ?? [];
        if (!$dates) {
            return '';
        }
        // No "off" prefix: every caller already labels this as time off
        // (the badge says "Time off:", the save error says "has approved
        // time off on these days"), so leading with the word again gave
        // "Time off: off Sep 16 to Sep 17".
        return paintops_availability_date_list($dates);
    }

    $jobs = $entry['jobs'] ?? [];
    if (!$jobs) {
        return '';
    }
    $bits = [];
    foreach ($jobs as $job) {
        $bits[] = $job['title'] . ' (#' . $job['id'] . ') ' . paintops_availability_date_list($job['dates']);
    }
    return 'already on ' . implode(', ', $bits);
}

/** "Sep 15", or "Sep 15 to Sep 17" for a run, or a short list. */
function paintops_availability_date_list(array $dates): string {
    $dates = array_values(array_unique($dates));
    sort($dates);
    if (!$dates) {
        return '';
    }
    $fmt = static function ($d) {
        $ts = strtotime($d);
        return $ts ? date('M j', $ts) : $d;
    };
    if (count($dates) === 1) {
        return $fmt($dates[0]);
    }
    // Contiguous run reads as a range; anything gappy is listed.
    $contiguous = true;
    for ($i = 1; $i < count($dates); $i++) {
        if (strtotime($dates[$i]) - strtotime($dates[$i - 1]) !== DAY_IN_SECONDS) {
            $contiguous = false;
            break;
        }
    }
    if ($contiguous) {
        return $fmt($dates[0]) . ' to ' . $fmt($dates[count($dates) - 1]);
    }
    return implode(', ', array_map($fmt, array_slice($dates, 0, 4)))
        . (count($dates) > 4 ? ' and ' . (count($dates) - 4) . ' more' : '');
}

/**
 * Live re-check for the job form. The date, the day count and the crew
 * all change without a page reload, so a server-rendered answer goes
 * stale the moment someone picks a different Tuesday.
 */
function paintops_ajax_crew_availability(): void {
    if (!check_ajax_referer('paintops_crew_availability', 'nonce', false)) {
        wp_send_json_error(['message' => 'expired'], 403);
    }
    if (!function_exists('paintops_user_can_manage')
        || (!paintops_user_can_manage()
            && !(function_exists('paintops_user_can_create_job') && paintops_user_can_create_job()))) {
        wp_send_json_error(['message' => 'forbidden'], 403);
    }

    $ids = isset($_POST['workers']) ? array_map('intval', (array) wp_unslash($_POST['workers'])) : [];
    $out = paintops_crew_availability(
        $ids,
        isset($_POST['year']) ? (int) $_POST['year'] : 0,
        isset($_POST['month']) ? (int) $_POST['month'] : 0,
        isset($_POST['day']) ? (int) $_POST['day'] : 0,
        isset($_POST['days']) ? (int) $_POST['days'] : 1,
        isset($_POST['job_id']) ? (int) $_POST['job_id'] : 0
    );

    $payload = [];
    foreach ($out as $uid => $entry) {
        $payload[(string) $uid] = [
            'off'  => paintops_availability_phrase($entry, 'off'),
            'jobs' => paintops_availability_phrase($entry, 'jobs'),
        ];
    }
    wp_send_json_success(['conflicts' => $payload]);
}
add_action('wp_ajax_paintops_crew_availability', 'paintops_ajax_crew_availability');

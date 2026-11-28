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
 * THE HUMAN CAN PRESS A BUTTON (1.2.082, Mike 2026-10-19). "Use measured
 * rate" beside the set figure, and beside each category, copies the
 * measured median into the setting the calculator reads, with an Undo in
 * the notice. The page still never does this on its own; the button is
 * the owner weighing the number and deciding. See
 * paintops_rate_handle_apply().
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
if ( !defined( 'ABSPATH' ) ) {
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
if ( !defined( 'PAINTOPS_RATE_MIN_PER_DAY' ) ) {
    define( 'PAINTOPS_RATE_MIN_PER_DAY', 25 );
}
if ( !defined( 'PAINTOPS_RATE_MAX_PER_DAY' ) ) {
    define( 'PAINTOPS_RATE_MAX_PER_DAY', 2000 );
}
/** How many completed jobs the page looks at when nothing is chosen. */
if ( !defined( 'PAINTOPS_RATE_WINDOW_DEFAULT' ) ) {
    define( 'PAINTOPS_RATE_WINDOW_DEFAULT', 10 );
}
/** The window sizes offered in the picker. */
function paintops_rate_window_options() : array {
    return [
        5,
        10,
        20,
        50
    ];
}

/**
 * The window size for this request: whatever was picked, else the
 * default. Validated against the offered list rather than clamped, so a
 * crafted query string cannot ask for 50,000 rows.
 */
function paintops_rate_window() : int {
    $asked = ( isset( $_GET['rateWindow'] ) ? (int) $_GET['rateWindow'] : 0 );
    return ( in_array( $asked, paintops_rate_window_options(), true ) ? $asked : PAINTOPS_RATE_WINDOW_DEFAULT );
}

/**
 * The outlier bounds, filtered, as [min, max] in sq ft per painter-day.
 * Always returns a sane pair: a filter that inverts or zeroes them falls
 * back to the constants rather than silently flagging every job.
 */
function paintops_rate_bounds() : array {
    $min = (float) apply_filters( 'paintops_rate_min_per_day', PAINTOPS_RATE_MIN_PER_DAY );
    $max = (float) apply_filters( 'paintops_rate_max_per_day', PAINTOPS_RATE_MAX_PER_DAY );
    if ( $min <= 0 || $max <= 0 || $min >= $max ) {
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
 *   by_category: array<int, array{rate: float, samples: int, name: string}>,
 *   by_class: array<int, array{rate: float, samples: int, name: string}>,
 *   by_cat_class: array<int, array<int, array{rate: float, samples: int, name: string}>>
 * }
 */
function paintops_production_rate_rows(  int $limit = 0  ) : array {
    global $wpdb;
    $limit = ( $limit > 0 ? $limit : PAINTOPS_RATE_WINDOW_DEFAULT );
    $out = [
        'rows'         => [],
        'scored'       => 0,
        'flagged'      => 0,
        'excluded'     => 0,
        'missing'      => 0,
        'total'        => 0,
        'median'       => 0.0,
        'by_category'  => [],
        'by_class'     => [],
        'by_cat_class' => [],
    ];
    $jobs_t = paintops_table( 'jobs' );
    $hours_t = paintops_table( 'job_worker_hours' );
    if ( $jobs_t === '' || $hours_t === '' ) {
        return $out;
    }
    // A partially migrated install has neither column yet. Read the real
    // table rather than assuming the CREATE statement describes it: every
    // column added by ALTER is invisible to that statement, which is the
    // mistake that produced two shipped defects in 1.2.052.
    $cols = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $jobs_t ) );
    $cols = ( is_array( $cols ) ? $cols : [] );
    if ( !in_array( 'paintable_sqft', $cols, true ) ) {
        return $out;
    }
    $has_review = in_array( 'rate_review', $cols, true );
    // "Exclude from financial reports" does NOT apply here (Mike 2026-10-01).
    // That flag keeps a job's money out of Profits and the year report; a
    // production rate is hours over square feet, and a job the crew painted
    // is evidence of pace whatever its books say. Until 1.2.070 the query
    // filtered on it, so a flagged job never appeared in this list.
    // completed_date DESC puts undated-but-completed jobs last on both
    // MySQL and SQLite (NULLs sort last on DESC in each), which is the
    // order that reads right: a job with a real completion date is better
    // evidence of "recent" than one without.
    $review_select = ( $has_review ? 'j.rate_review' : '0 AS rate_review' );
    // Since 1.2.080 the viewer can leave flagged jobs out (decision 15);
    // counted unless they asked, see paintops_rates_skip_excluded().
    $skip_sql = ( function_exists( 'paintops_rates_skip_excluded' ) && paintops_rates_skip_excluded() && in_array( 'exclude_from_reports', $cols, true ) ? ' AND (j.exclude_from_reports IS NULL OR j.exclude_from_reports != 1)' : '' );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $skip_sql is a fixed literal fragment chosen above, never request input
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT j.id, j.jobTitle, j.jobCat, j.jobClass, j.paintable_sqft, j.completed_date, j.startYear, j.startMonth, j.startDay, {$review_select}\n           FROM %i j\n          WHERE j.visit_type = 'original'\n            AND (j.completed = 1 OR j.completed_date IS NOT NULL OR j.job_status = 'completed')" . $skip_sql . "\n          ORDER BY j.completed_date DESC, j.id DESC\n          LIMIT %d", $jobs_t, $limit ) );
    $rows = ( is_array( $rows ) ? $rows : [] );
    if ( empty( $rows ) ) {
        return $out;
    }
    $ids = array_map( static function ( $r ) {
        return (int) $r->id;
    }, $rows );
    // Hours per job AND who logged them, in one pass. Grouping by both
    // columns gives the worker list for free; summing in PHP gives the
    // job total. A second query for the same rows would just be a second
    // chance for the two to disagree.
    $id_in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- literal %d placeholder list sized to the id array; every value travels through prepare()
    $hour_rows = $wpdb->get_results( $wpdb->prepare( "SELECT job_id, user_id, SUM(hours) AS h FROM %i WHERE job_id IN ({$id_in}) GROUP BY job_id, user_id", array_merge( [$hours_t], $ids ) ) );
    $job_hours = [];
    $job_workers = [];
    foreach ( (array) $hour_rows as $hr ) {
        $jid = (int) $hr->job_id;
        $h = (float) $hr->h;
        if ( $h <= 0 ) {
            continue;
            // a zero-hour row says someone opened the form and closed it
        }
        $job_hours[$jid] = ($job_hours[$jid] ?? 0.0) + $h;
        $job_workers[$jid][(int) $hr->user_id] = $h;
    }
    // Worker display names for everyone who logged an hour in this window,
    // in one query instead of one per row.
    $worker_ids = [];
    foreach ( $job_workers as $per_job ) {
        foreach ( array_keys( $per_job ) as $wid ) {
            $worker_ids[$wid] = true;
        }
    }
    $names = [];
    if ( !empty( $worker_ids ) ) {
        foreach ( get_users( [
            'include' => array_keys( $worker_ids ),
            'fields'  => ['ID', 'display_name'],
        ] ) as $u ) {
            $names[(int) $u->ID] = (string) $u->display_name;
        }
    }
    $categories = ( function_exists( 'paintops_job_categories' ) ? paintops_job_categories() : [] );
    $classes = ( function_exists( 'paintops_job_classifications' ) ? paintops_job_classifications() : [] );
    $hours_per_day = paintops_rate_workday_hours();
    [$min_rate, $max_rate] = paintops_rate_bounds();
    $scored_rates = [];
    $cat_rates = [];
    $class_rates = [];
    // by classification, across categories (1.2.083)
    $cc_rates = [];
    // by category and classification together
    foreach ( $rows as $r ) {
        $jid = (int) $r->id;
        $area = ( $r->paintable_sqft === null || $r->paintable_sqft === '' ? null : (float) $r->paintable_sqft );
        $hours = (float) ($job_hours[$jid] ?? 0);
        $review = (int) $r->rate_review;
        $cat_id = (int) $r->jobCat;
        $class_id = (int) ($r->jobClass ?? 0);
        $crew = [];
        foreach ( $job_workers[$jid] ?? [] as $wid => $wh ) {
            $crew[] = [
                'id'    => (int) $wid,
                'name'  => (string) ($names[(int) $wid] ?? ''),
                'hours' => (float) $wh,
            ];
        }
        // Most hours first: on a mixed crew the person who was actually
        // there all week should be the first name you read.
        usort( $crew, static function ( $a, $b ) {
            return $b['hours'] <=> $a['hours'];
        } );
        $painter_days = ( $hours > 0 ? $hours / $hours_per_day : 0.0 );
        $rate = ( $area !== null && $area > 0 && $painter_days > 0 ? $area / $painter_days : 0.0 );
        // STATE, IN THIS ORDER, AND THE ORDER IS THE POINT. A hand
        // exclusion wins over everything, including over the data being
        // fine, because that is what the owner asked for. Missing data
        // comes next, because a job with no area is not an outlier, it is
        // an unanswered question. Only then do the bounds get a say, and
        // a hand inclusion overrules them.
        if ( $review === 2 ) {
            $state = 'excluded';
        } elseif ( $area === null || $area <= 0 ) {
            $state = 'no_area';
        } elseif ( $hours <= 0 ) {
            $state = 'no_hours';
        } elseif ( ($rate < $min_rate || $rate > $max_rate) && $review !== 1 ) {
            $state = 'flagged';
        } else {
            $state = 'scored';
        }
        if ( $state === 'scored' ) {
            $scored_rates[] = $rate;
            if ( $cat_id > 0 ) {
                $cat_rates[$cat_id][] = $rate;
            }
            if ( $class_id > 0 ) {
                $class_rates[$class_id][] = $rate;
                if ( $cat_id > 0 ) {
                    $cc_rates[$cat_id][$class_id][] = $rate;
                }
            }
            $out['scored']++;
        } elseif ( $state === 'flagged' ) {
            $out['flagged']++;
        } elseif ( $state === 'excluded' ) {
            $out['excluded']++;
        } else {
            $out['missing']++;
        }
        $out['rows'][] = [
            'id'           => $jid,
            'title'        => ( trim( (string) $r->jobTitle ) !== '' ? (string) $r->jobTitle : 'Job' ),
            'cat_id'       => $cat_id,
            'cat_name'     => (string) ($categories[$cat_id]['name'] ?? ''),
            'class_id'     => $class_id,
            'class_name'   => (string) ($classes[$class_id] ?? ''),
            'date'         => ( (int) $r->startYear > 2000 && (int) $r->startMonth > 0 && (int) $r->startDay > 0 ? sprintf(
                '%04d-%02d-%02d',
                (int) $r->startYear,
                (int) $r->startMonth,
                (int) $r->startDay
            ) : (( $r->completed_date === null || $r->completed_date === '' ? '' : (string) $r->completed_date )) ),
            'area'         => $area,
            'hours'        => $hours,
            'painter_days' => $painter_days,
            'rate'         => $rate,
            'crew'         => $crew,
            'review'       => $review,
            'state'        => $state,
        ];
    }
    $out['total'] = count( $out['rows'] );
    $out['median'] = paintops_rate_median( $scored_rates );
    foreach ( $cat_rates as $cat_id => $list ) {
        $out['by_category'][$cat_id] = [
            'rate'    => paintops_rate_median( $list ),
            'samples' => count( $list ),
            'name'    => (string) ($categories[$cat_id]['name'] ?? 'Category ' . $cat_id),
        ];
    }
    // Strongest evidence first, so the row a shop should trust most is
    // the one nearest the headline.
    $by_samples = static function ( $a, $b ) {
        return $b['samples'] <=> $a['samples'];
    };
    uasort( $out['by_category'], $by_samples );
    foreach ( $class_rates as $class_id => $list ) {
        $out['by_class'][$class_id] = [
            'rate'    => paintops_rate_median( $list ),
            'samples' => count( $list ),
            'name'    => (string) ($classes[$class_id] ?? 'Classification ' . $class_id),
        ];
    }
    uasort( $out['by_class'], $by_samples );
    foreach ( $cc_rates as $cat_id => $per_class ) {
        foreach ( $per_class as $class_id => $list ) {
            $out['by_cat_class'][$cat_id][$class_id] = [
                'rate'    => paintops_rate_median( $list ),
                'samples' => count( $list ),
                'name'    => (string) ($classes[$class_id] ?? 'Classification ' . $class_id),
            ];
        }
        uasort( $out['by_cat_class'][$cat_id], $by_samples );
    }
    return $out;
}

/** Median of a list of rates. Returns 0.0 for an empty list. */
function paintops_rate_median(  array $rates  ) : float {
    $rates = array_values( array_filter( array_map( 'floatval', $rates ), static function ( $r ) {
        return $r > 0;
    } ) );
    $n = count( $rates );
    if ( $n === 0 ) {
        return 0.0;
    }
    sort( $rates, SORT_NUMERIC );
    $mid = (int) floor( $n / 2 );
    $median = ( $n % 2 === 0 ? ($rates[$mid - 1] + $rates[$mid]) / 2 : $rates[$mid] );
    return round( $median, 1 );
}

/**
 * The length of a work day used to turn logged hours into painter-days,
 * from Business Settings > Pricing Rules. A shop on ten hour days and a
 * shop on eight hour days do not have comparable "days", which is the
 * whole reason this is a setting and not an 8 in this file.
 */
function paintops_rate_workday_hours() : float {
    $rules = ( function_exists( 'paintops_pricing_rules' ) ? paintops_pricing_rules() : [] );
    $hours = (float) ($rules['workday_hours'] ?? 8);
    return ( $hours > 0 ? $hours : 8.0 );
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
function paintops_rate_display(  float $stored_rate  ) : string {
    $shown = paintops_area_from_storage( $stored_rate );
    return number_format( $shown, ( paintops_uses_metric() ? 1 : 0 ) );
}

/**
 * Handle an include/exclude/automatic click. Returns a notice string, or
 * '' when this request was not one.
 */
function paintops_rate_handle_review() : string {
    if ( empty( $_POST['paintops_rate_review'] ) ) {
        return '';
    }
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        return '';
    }
    check_admin_referer( 'paintops_rate_review_action' );
    $job_id = (int) ($_POST['rate_job_id'] ?? 0);
    $value = (int) ($_POST['rate_review_value'] ?? 0);
    if ( $job_id <= 0 || !in_array( $value, [0, 1, 2], true ) ) {
        return '';
    }
    global $wpdb;
    $jobs_t = paintops_table( 'jobs' );
    if ( $jobs_t === '' ) {
        return '';
    }
    $cols = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $jobs_t ) );
    if ( !is_array( $cols ) || !in_array( 'rate_review', $cols, true ) ) {
        return '';
    }
    $wpdb->update(
        $jobs_t,
        [
            'rate_review' => $value,
            'updated_on'  => paintops_db_now(),
        ],
        [
            'id' => $job_id,
        ],
        ['%d', '%s'],
        ['%d']
    );
    if ( $value === 1 ) {
        return 'Job #' . $job_id . ' is now counted in your rates.';
    }
    if ( $value === 2 ) {
        return 'Job #' . $job_id . ' is now left out of your rates.';
    }
    return 'Job #' . $job_id . ' is back to being decided automatically.';
}

/**
 * ---------------------------------------------------------------------
 * "USE MEASURED RATE" (Mike 2026-10-19). The page keeps measuring and
 * still never decides, but the owner can now press a button here to copy
 * a measured figure into the rate they quote from, instead of carrying
 * the number across to Pricing Rules or to a category's Advanced panel by
 * hand. Four actions, each one click, one change, one recomputed page:
 *
 *   business   the headline median becomes the business figure
 *   category   one category's measured median becomes its own figure
 *   clear      a category goes back to the business figure
 *   all        every measured category takes its own median at once
 *   class      one classification's measured median becomes its figure (1.2.083)
 *   cat_class  one category-and-classification median becomes that pair's figure
 *   clear_class, clear_cat_class   remove those figures again
 *
 * plus 'restore', the Undo offered in the notice after any of them, which
 * puts back exactly the values the click replaced.
 *
 * THE FIGURE WRITTEN IS COMPUTED HERE, NOT READ FROM THE FORM. The button
 * carries no number: the handler measures the current window again at
 * the moment of the click, so what is saved is what the page shows (or,
 * if a job changed in between, the fresh figure the page is about to
 * show). Undo is the one place a value comes in from the form, because
 * nothing else remembers the previous setting; those values are checked
 * as plain bounded numbers.
 *
 * Both settings already exist and are written in the same shape their own
 * forms write them (sq ft, two decimals; 0 on a category meaning "use the
 * business figure"), so nothing here is new on disk and nothing changes
 * on an upgrade.
 * ---------------------------------------------------------------------
 */
/** Largest rate the Undo form is allowed to put back, in sq ft per painter-day. */
if ( !defined( 'PAINTOPS_RATE_RESTORE_MAX' ) ) {
    define( 'PAINTOPS_RATE_RESTORE_MAX', 100000 );
}
/**
 * Write the business-wide production rate (sq ft). A value of 0 or less
 * removes the key, which is how "never set" reads: the shipped 300 comes
 * back through paintops_default_production_rate(). Returns the previous
 * raw value (0 when there was none) for the Undo form.
 */
function paintops_rate_set_business(  float $stored  ) : float {
    $rules = get_option( 'paintops_pricing_rules', [] );
    if ( !is_array( $rules ) ) {
        $rules = [];
    }
    $prev = (float) ($rules['production_rate'] ?? 0);
    if ( $stored > 0 ) {
        $rules['production_rate'] = round( max( 1.0, $stored ), 2 );
    } else {
        unset($rules['production_rate']);
    }
    update_option( 'paintops_pricing_rules', $rules );
    return $prev;
}

/**
 * Write one category's own production rate (sq ft; 0 = use the business
 * figure). Edits the saved option in place so nothing else about the
 * category is touched; a site still on the shipped defaults (no option
 * saved yet) gets them saved first, exactly as "Add from Template" does.
 * Returns the previous value, or null when there is no such category.
 */
function paintops_rate_set_category(  int $category_id, float $stored  ) : ?float {
    $saved = get_option( 'paintops_job_categories', null );
    $categories = ( !is_array( $saved ) || empty( $saved ) ? paintops_default_job_categories() : $saved );
    if ( $category_id <= 0 || !isset( $categories[$category_id] ) || !is_array( $categories[$category_id] ) ) {
        return null;
    }
    $prev = (float) ($categories[$category_id]['production_rate'] ?? 0);
    $categories[$category_id]['production_rate'] = ( $stored > 0 ? round( $stored, 2 ) : 0 );
    update_option( 'paintops_job_categories', $categories );
    return $prev;
}

/**
 * Write one classification's rate, or one category-and-classification
 * rate (sq ft; 0 removes it), in the `paintops_production_rates` option.
 * Returns the previous value (0 when there was none), or null for an
 * unknown classification or category.
 */
function paintops_rate_set_class(  int $class_id, float $stored  ) : ?float {
    $classes = paintops_job_classifications();
    if ( $class_id <= 0 || !isset( $classes[$class_id] ) ) {
        return null;
    }
    $saved = get_option( 'paintops_production_rates', [] );
    if ( !is_array( $saved ) ) {
        $saved = [];
    }
    if ( !is_array( $saved['class'] ?? null ) ) {
        $saved['class'] = [];
    }
    $prev = (float) ($saved['class'][$class_id] ?? 0);
    if ( $stored > 0 ) {
        $saved['class'][$class_id] = round( $stored, 2 );
    } else {
        unset($saved['class'][$class_id]);
    }
    update_option( 'paintops_production_rates', $saved );
    return $prev;
}

function paintops_rate_set_cat_class(  int $category_id, int $class_id, float $stored  ) : ?float {
    $classes = paintops_job_classifications();
    if ( $class_id <= 0 || !isset( $classes[$class_id] ) || $category_id <= 0 || !isset( paintops_job_categories()[$category_id] ) ) {
        return null;
    }
    $saved = get_option( 'paintops_production_rates', [] );
    if ( !is_array( $saved ) ) {
        $saved = [];
    }
    if ( !is_array( $saved['cat_class'] ?? null ) ) {
        $saved['cat_class'] = [];
    }
    if ( !is_array( $saved['cat_class'][$category_id] ?? null ) ) {
        $saved['cat_class'][$category_id] = [];
    }
    $prev = (float) ($saved['cat_class'][$category_id][$class_id] ?? 0);
    if ( $stored > 0 ) {
        $saved['cat_class'][$category_id][$class_id] = round( $stored, 2 );
    } else {
        unset($saved['cat_class'][$category_id][$class_id]);
        if ( empty( $saved['cat_class'][$category_id] ) ) {
            unset($saved['cat_class'][$category_id]);
        }
    }
    update_option( 'paintops_production_rates', $saved );
    return $prev;
}

/**
 * Whether two stored rates print as the same figure on this site. The
 * page prints whole sq ft (or sq m to one decimal), so "matches" has to be
 * judged at that precision: an owner who typed the 313 they saw for a
 * median of 312.5 has matched it, and a metric figure that went through
 * the settings form (shown to two decimals, stored back as sq ft) must
 * not drift from "Using measured" into a button on a plain re-save.
 */
function paintops_rate_same(  float $a, float $b  ) : bool {
    return paintops_rate_display( $a ) === paintops_rate_display( $b );
}

/**
 * Where a quoted-from figure comes from, in the words the rows and
 * notices use: "its own" (the pair's own figure), "New Construction
 * figure", "category figure", "business figure".
 *
 * @param array{rate: float, source: string, label: string} $picked paintops_production_rate_for_job()
 */
function paintops_rate_source_words(  array $picked, bool $in_cell = false  ) : string {
    switch ( (string) $picked['source'] ) {
        case 'cat_class':
            return 'its own';
        case 'class':
            // In a row cell the name goes in the title: "Insurance/Storm
            // Restoration figure" does not fit a 148px track.
            return ( $in_cell || trim( (string) $picked['label'] ) === '' ? 'classification figure' : (string) $picked['label'] . ' figure' );
        case 'category':
            return 'category figure';
        default:
            return 'business figure';
    }
}

/** "420 sq ft per painter-day", for the notices. */
function paintops_rate_said(  float $stored  ) : string {
    return paintops_rate_display( $stored ) . ' ' . paintops_area_unit_label() . ' per painter-day';
}

/**
 * Handle a "Use measured rate", "Back to business figure", "every
 * category" or Undo click. Returns the notice to show, its class, and the
 * Undo form (already escaped markup, '' when there is nothing to undo).
 *
 * @return array{notice: string, class: string, undo: string, data: ?array}
 *         data is the measured window when this click measured it, for the
 *         page to reuse rather than measure again.
 */
function paintops_rate_handle_apply() : array {
    $none = [
        'notice' => '',
        'class'  => 'is-success',
        'undo'   => '',
        'data'   => null,
    ];
    if ( empty( $_POST['paintops_rate_apply'] ) ) {
        return $none;
    }
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        return $none;
    }
    check_admin_referer( 'paintops_rate_apply_action' );
    $action = ( isset( $_POST['rate_apply_action'] ) && is_string( $_POST['rate_apply_action'] ) ? sanitize_key( wp_unslash( $_POST['rate_apply_action'] ) ) : '' );
    $cat_id = (int) ($_POST['rate_apply_cat'] ?? 0);
    $categories = paintops_job_categories();
    $business_now = paintops_default_production_rate();
    // The Undo: put back what the last click replaced. Values arrive in
    // sq ft, exactly as the setters returned them; anything that is not a
    // sane number is ignored rather than written.
    if ( $action === 'restore' ) {
        $said = [];
        if ( isset( $_POST['rate_restore_business'] ) && is_scalar( $_POST['rate_restore_business'] ) ) {
            $raw = sanitize_text_field( wp_unslash( (string) $_POST['rate_restore_business'] ) );
            $val = ( is_numeric( $raw ) ? (float) $raw : -1.0 );
            if ( is_finite( $val ) && $val >= 0 && $val <= PAINTOPS_RATE_RESTORE_MAX ) {
                paintops_rate_set_business( $val );
                $said[] = 'You quote from ' . paintops_rate_said( paintops_default_production_rate() ) . ' again.';
            }
        }
        $restore_cats = ( isset( $_POST['rate_restore_cat'] ) && is_array( $_POST['rate_restore_cat'] ) ? map_deep( wp_unslash( $_POST['rate_restore_cat'] ), 'sanitize_text_field' ) : [] );
        foreach ( $restore_cats as $id => $raw ) {
            $id = (int) $id;
            if ( !is_scalar( $raw ) || !isset( $categories[$id] ) ) {
                continue;
            }
            $val = ( is_numeric( $raw ) ? (float) $raw : -1.0 );
            if ( !is_finite( $val ) || $val < 0 || $val > PAINTOPS_RATE_RESTORE_MAX ) {
                continue;
            }
            if ( paintops_rate_set_category( $id, $val ) === null ) {
                continue;
            }
            $said[] = (string) $categories[$id]['name'] . ' quotes from ' . (( $val > 0 ? paintops_rate_said( $val ) . ' again' : 'the business figure again' )) . '.';
        }
        $classes = paintops_job_classifications();
        $restore_classes = ( isset( $_POST['rate_restore_class'] ) && is_array( $_POST['rate_restore_class'] ) ? map_deep( wp_unslash( $_POST['rate_restore_class'] ), 'sanitize_text_field' ) : [] );
        foreach ( $restore_classes as $id => $raw ) {
            $id = (int) $id;
            if ( !is_scalar( $raw ) || !isset( $classes[$id] ) ) {
                continue;
            }
            $val = ( is_numeric( $raw ) ? (float) $raw : -1.0 );
            if ( !is_finite( $val ) || $val < 0 || $val > PAINTOPS_RATE_RESTORE_MAX || paintops_rate_set_class( $id, $val ) === null ) {
                continue;
            }
            $said[] = (string) $classes[$id] . ' jobs quote from ' . (( $val > 0 ? paintops_rate_said( $val ) . ' again' : 'the category or business figure again' )) . '.';
        }
        $restore_cc = ( isset( $_POST['rate_restore_cc'] ) && is_array( $_POST['rate_restore_cc'] ) ? map_deep( wp_unslash( $_POST['rate_restore_cc'] ), 'sanitize_text_field' ) : [] );
        foreach ( $restore_cc as $cat => $per ) {
            $cat = (int) $cat;
            if ( !is_array( $per ) || !isset( $categories[$cat] ) ) {
                continue;
            }
            foreach ( $per as $id => $raw ) {
                $id = (int) $id;
                if ( !is_scalar( $raw ) || !isset( $classes[$id] ) ) {
                    continue;
                }
                $val = ( is_numeric( $raw ) ? (float) $raw : -1.0 );
                if ( !is_finite( $val ) || $val < 0 || $val > PAINTOPS_RATE_RESTORE_MAX || paintops_rate_set_cat_class( $cat, $id, $val ) === null ) {
                    continue;
                }
                $said[] = (string) $categories[$cat]['name'] . ', ' . (string) $classes[$id] . ' quotes from ' . (( $val > 0 ? paintops_rate_said( $val ) . ' again' : 'the next figure up again' )) . '.';
            }
        }
        if ( empty( $said ) ) {
            return [
                'notice' => 'Nothing to put back.',
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        return [
            'notice' => implode( ' ', $said ),
            'class'  => 'is-success',
            'undo'   => '',
        ];
    }
    if ( !in_array( $action, [
        'business',
        'category',
        'clear',
        'all',
        'class',
        'cat_class',
        'clear_class',
        'clear_cat_class'
    ], true ) ) {
        return $none;
    }
    $undo = [
        'business' => null,
        'cats'     => [],
        'classes'  => [],
        'cc'       => [],
    ];
    $notice = '';
    $classes = paintops_job_classifications();
    $class_id = (int) ($_POST['rate_apply_class'] ?? 0);
    if ( $action === 'clear_class' || $action === 'clear_cat_class' ) {
        if ( !isset( $classes[$class_id] ) || $action === 'clear_cat_class' && !isset( $categories[$cat_id] ) ) {
            return [
                'notice' => ( $action === 'clear_cat_class' ? 'That category or classification could not be found.' : 'That classification could not be found.' ),
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        if ( $action === 'clear_class' ) {
            $prev = paintops_rate_set_class( $class_id, 0.0 );
            $undo['classes'][$class_id] = (float) $prev;
            $notice = (string) $classes[$class_id] . ' jobs now quote from their category or business figure' . (( $prev > 0 ? ' (the classification figure was ' . paintops_rate_display( (float) $prev ) . ').' : '.' ));
        } else {
            $prev = paintops_rate_set_cat_class( $cat_id, $class_id, 0.0 );
            $undo['cc'][$cat_id][$class_id] = (float) $prev;
            $next = paintops_production_rate_for_job( $cat_id, $class_id );
            $notice = (string) $categories[$cat_id]['name'] . ', ' . (string) $classes[$class_id] . ' now quotes from ' . paintops_rate_said( (float) $next['rate'] ) . ' (' . paintops_rate_source_words( $next ) . ')' . (( $prev > 0 ? '; its own figure was ' . paintops_rate_display( (float) $prev ) . '.' : '.' ));
        }
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
        ];
    }
    if ( $action === 'clear' ) {
        if ( !isset( $categories[$cat_id] ) ) {
            return [
                'notice' => 'That category could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        $prev = paintops_rate_set_category( $cat_id, 0.0 );
        if ( $prev === null ) {
            return [
                'notice' => 'That category could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        $undo['cats'][$cat_id] = $prev;
        $notice = (string) $categories[$cat_id]['name'] . ' now quotes from the business figure, ' . paintops_rate_said( $business_now ) . (( $prev > 0 ? ' (its own figure was ' . paintops_rate_display( $prev ) . ').' : '.' ));
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
        ];
    }
    // Measured now, for the window the page is showing. The window rides
    // on the query string, which the forms post back to unchanged. The
    // rows are handed back to the page so it does not measure twice.
    $data = paintops_production_rate_rows( paintops_rate_window() );
    if ( $action === 'business' ) {
        if ( (float) $data['median'] <= 0 ) {
            return [
                'notice' => 'Nothing measured yet, so there is nothing to apply.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $prev = paintops_rate_set_business( (float) $data['median'] );
        $undo['business'] = $prev;
        $notice = 'You now quote from ' . paintops_rate_said( (float) $data['median'] ) . ', your measured rate (it was ' . paintops_rate_display( $business_now ) . '). The ' . paintops_spelling( 'Labor', 'Labour' ) . ' Days calculator starts from it on your next quote.';
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
            'data'   => $data,
        ];
    }
    if ( $action === 'category' ) {
        if ( !isset( $categories[$cat_id] ) ) {
            return [
                'notice' => 'That category could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        $measured = $data['by_category'][$cat_id] ?? null;
        if ( !is_array( $measured ) || (float) $measured['rate'] <= 0 ) {
            return [
                'notice' => 'Nothing measured for ' . (string) $categories[$cat_id]['name'] . ' in this window, so there is nothing to apply.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $prev = paintops_rate_set_category( $cat_id, (float) $measured['rate'] );
        if ( $prev === null ) {
            return [
                'notice' => 'That category could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
            ];
        }
        $undo['cats'][$cat_id] = $prev;
        $notice = (string) $categories[$cat_id]['name'] . ' now quotes from ' . paintops_rate_said( (float) $measured['rate'] ) . ', its measured rate (it was ' . (( $prev > 0 ? 'its own ' . paintops_rate_display( $prev ) : 'the business figure, ' . paintops_rate_display( $business_now ) )) . ').';
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
            'data'   => $data,
        ];
    }
    if ( $action === 'class' ) {
        if ( !isset( $classes[$class_id] ) ) {
            return [
                'notice' => 'That classification could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $measured = $data['by_class'][$class_id] ?? null;
        if ( !is_array( $measured ) || (float) $measured['rate'] <= 0 ) {
            return [
                'notice' => 'Nothing measured for ' . (string) $classes[$class_id] . ' jobs in this window, so there is nothing to apply.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $prev = paintops_rate_set_class( $class_id, (float) $measured['rate'] );
        $undo['classes'][$class_id] = (float) $prev;
        $notice = (string) $classes[$class_id] . ' jobs now quote from ' . paintops_rate_said( (float) $measured['rate'] ) . ', their measured rate' . (( $prev > 0 ? ' (it was ' . paintops_rate_display( (float) $prev ) . ').' : ', unless their category and classification together have a figure of their own.' ));
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
            'data'   => $data,
        ];
    }
    if ( $action === 'cat_class' ) {
        if ( !isset( $categories[$cat_id] ) || !isset( $classes[$class_id] ) ) {
            return [
                'notice' => 'That category or classification could not be found.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $measured = $data['by_cat_class'][$cat_id][$class_id] ?? null;
        if ( !is_array( $measured ) || (float) $measured['rate'] <= 0 ) {
            return [
                'notice' => 'Nothing measured for ' . (string) $categories[$cat_id]['name'] . ', ' . (string) $classes[$class_id] . ' in this window, so there is nothing to apply.',
                'class'  => 'is-error',
                'undo'   => '',
                'data'   => $data,
            ];
        }
        $prev = paintops_rate_set_cat_class( $cat_id, $class_id, (float) $measured['rate'] );
        $undo['cc'][$cat_id][$class_id] = (float) $prev;
        $notice = (string) $categories[$cat_id]['name'] . ', ' . (string) $classes[$class_id] . ' now quotes from ' . paintops_rate_said( (float) $measured['rate'] ) . ', its measured rate' . (( $prev > 0 ? ' (it was ' . paintops_rate_display( (float) $prev ) . ').' : '.' ));
        return [
            'notice' => $notice,
            'class'  => 'is-success',
            'undo'   => paintops_rate_undo_form( $undo ),
            'data'   => $data,
        ];
    }
    // 'all': every category with a measured rate in this window that is
    // not already quoting from it, the same rows that showed a button. A
    // category following the business figure that happens to equal its
    // measured rate is left following it rather than pinned.
    $bits = [];
    foreach ( $data['by_category'] as $id => $measured ) {
        $id = (int) $id;
        if ( !isset( $categories[$id] ) || (float) $measured['rate'] <= 0 ) {
            continue;
        }
        $own = (float) ($categories[$id]['production_rate'] ?? 0);
        if ( paintops_rate_same( ( $own > 0 ? $own : $business_now ), (float) $measured['rate'] ) ) {
            continue;
        }
        $prev = paintops_rate_set_category( $id, (float) $measured['rate'] );
        if ( $prev === null ) {
            continue;
        }
        $undo['cats'][$id] = $prev;
        $bits[] = (string) $categories[$id]['name'] . ' ' . paintops_rate_display( (float) $measured['rate'] );
    }
    if ( empty( $bits ) ) {
        return [
            'notice' => 'Every measured category already quotes from its measured rate, so there is nothing to apply.',
            'class'  => 'is-error',
            'undo'   => '',
            'data'   => $data,
        ];
    }
    $notice = 'Each category now quotes from its measured rate: ' . implode( ', ', $bits ) . ' ' . paintops_area_unit_label() . ' per painter-day.';
    return [
        'notice' => $notice,
        'class'  => 'is-success',
        'undo'   => paintops_rate_undo_form( $undo ),
        'data'   => $data,
    ];
}

/**
 * The Undo form for the notice: the previous values, as hidden fields,
 * behind one quiet button. Nothing to put back gives ''.
 *
 * @param array{business?: ?float, cats?: array<int, float>, classes?: array<int, float>, cc?: array<int, array<int, float>>} $undo
 */
function paintops_rate_undo_form(  array $undo  ) : string {
    $undo += [
        'business' => null,
        'cats'     => [],
        'classes'  => [],
        'cc'       => [],
    ];
    if ( $undo['business'] === null && empty( $undo['cats'] ) && empty( $undo['classes'] ) && empty( $undo['cc'] ) ) {
        return '';
    }
    $html = '<form method="post" class="po-prates-act po-prates-undo">';
    $html .= paintops_nonce_field(
        'paintops_rate_apply_action',
        '_wpnonce',
        true,
        false
    );
    $html .= '<input type="hidden" name="rate_apply_action" value="restore">';
    if ( $undo['business'] !== null ) {
        $html .= '<input type="hidden" name="rate_restore_business" value="' . esc_attr( number_format(
            (float) $undo['business'],
            2,
            '.',
            ''
        ) ) . '">';
    }
    foreach ( $undo['cats'] as $id => $prev ) {
        $html .= '<input type="hidden" name="rate_restore_cat[' . (int) $id . ']" value="' . esc_attr( number_format(
            (float) $prev,
            2,
            '.',
            ''
        ) ) . '">';
    }
    foreach ( $undo['classes'] as $id => $prev ) {
        $html .= '<input type="hidden" name="rate_restore_class[' . (int) $id . ']" value="' . esc_attr( number_format(
            (float) $prev,
            2,
            '.',
            ''
        ) ) . '">';
    }
    foreach ( $undo['cc'] as $cat => $per ) {
        foreach ( (array) $per as $id => $prev ) {
            $html .= '<input type="hidden" name="rate_restore_cc[' . (int) $cat . '][' . (int) $id . ']" value="' . esc_attr( number_format(
                (float) $prev,
                2,
                '.',
                ''
            ) ) . '">';
        }
    }
    $html .= '<button type="submit" name="paintops_rate_apply" value="1" class="po-prates-btn" title="Put back the rate this replaced">Undo</button>';
    $html .= '</form>';
    return $html;
}

/**
 * One apply/clear/all button, as its own tiny POST form (the same shape as
 * the per-job buttons below, for the same reason). Drawn as a text link
 * rather than a boxed button: on this page the numbers lead and the
 * action follows (Mike 2026-10-19). The Undo in the notice keeps the box,
 * because a notice has no numbers to compete with.
 */
function paintops_rate_apply_button(
    string $action,
    string $label,
    string $title = '',
    int $category_id = 0,
    int $class_id = 0
) : string {
    $html = '<form method="post" class="po-prates-act">';
    $html .= paintops_nonce_field(
        'paintops_rate_apply_action',
        '_wpnonce',
        true,
        false
    );
    $html .= '<input type="hidden" name="rate_apply_action" value="' . esc_attr( $action ) . '">';
    if ( $category_id > 0 ) {
        $html .= '<input type="hidden" name="rate_apply_cat" value="' . esc_attr( (string) $category_id ) . '">';
    }
    if ( $class_id > 0 ) {
        $html .= '<input type="hidden" name="rate_apply_class" value="' . esc_attr( (string) $class_id ) . '">';
    }
    $html .= '<button type="submit" name="paintops_rate_apply" value="1" class="po-prates-btn po-prates-btn-quiet' . (( strpos( $action, 'clear' ) === 0 ? ' is-muted' : '' )) . '"' . (( $title !== '' ? ' title="' . esc_attr( $title ) . '"' : '' )) . '>' . esc_html( $label ) . '</button>';
    $html .= '</form>';
    return $html;
}

/**
 * The classification sub-rows under one category row (1.2.083). Each is
 * the pair "category, classification": what it measured, what it quotes
 * from today (the most specific figure set, named), and the button when
 * the two differ. Only classifications measured in the window, or
 * carrying a figure of their own, are listed; the rest would be rows of
 * "Not yet" seven deep under every category.
 */
function paintops_rate_cat_class_rows_html(
    int $cat_id,
    string $cat_name,
    array $data,
    string $unit
) : string {
    $classes = paintops_job_classifications();
    $overrides = paintops_production_rate_overrides();
    $measured_all = $data['by_cat_class'][$cat_id] ?? [];
    $own_all = $overrides['cat_class'][$cat_id] ?? [];
    // Known classifications first (measured, then set), then any measured
    // classification that was since deleted: its jobs still score, so it
    // is shown read-only, as the category block shows a deleted category.
    $class_ids = [];
    foreach ( $measured_all as $cid => $m ) {
        if ( isset( $classes[(int) $cid] ) ) {
            $class_ids[(int) $cid] = true;
        }
    }
    foreach ( $own_all as $cid => $r ) {
        if ( isset( $classes[(int) $cid] ) ) {
            $class_ids[(int) $cid] = true;
        }
    }
    foreach ( $measured_all as $cid => $m ) {
        if ( !isset( $classes[(int) $cid] ) ) {
            $class_ids[(int) $cid] = true;
        }
    }
    if ( empty( $class_ids ) ) {
        return '';
    }
    $html = '';
    foreach ( array_keys( $class_ids ) as $cid ) {
        $is_gone = !isset( $classes[$cid] );
        $class_name = ( $is_gone ? 'Classification ' . $cid : (string) $classes[$cid] );
        $m = $measured_all[$cid] ?? null;
        $measured = ( is_array( $m ) && (float) $m['rate'] > 0 ? (float) $m['rate'] : 0.0 );
        $samples = ( is_array( $m ) ? (int) $m['samples'] : 0 );
        $own = ( $is_gone ? 0.0 : (float) ($own_all[$cid] ?? 0) );
        $picked = paintops_production_rate_for_job( $cat_id, ( $is_gone ? 0 : $cid ) );
        $pair = $cat_name . ', ' . $class_name;
        $html .= '<div class="po-prates-cat po-prates-sub' . (( $is_gone ? ' is-gone' : '' )) . '">';
        $html .= '<div class="po-prates-cat-name"><span class="po-prates-sub-mark" aria-hidden="true"></span>' . esc_html( $class_name ) . (( $is_gone ? ' <span class="po-prates-cat-n">no longer in Job Classifications</span>' : '' )) . '</div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Measured</span><span class="po-prates-cat-val">';
        if ( $measured > 0 ) {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $measured ) ) . '</span> ' . '<span class="po-prates-cat-n' . (( $samples < 3 ? ' is-thin' : '' )) . '" title="' . esc_attr( ( $samples < 3 ? 'Only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . ' in this window: thin evidence, worth waiting for more' : 'Median of ' . $samples . ' jobs in this window' ) ) . '">' . esc_html( $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . (( $samples < 3 ? ', thin' : '' )) ) . '</span>';
        } else {
            $html .= '<span class="po-jrow-dim">Not yet</span>';
        }
        $html .= '</span></div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Quotes from</span><span class="po-prates-cat-val">' . '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( (float) $picked['rate'] ) ) . '</span> <span class="po-prates-cat-n"' . (( $picked['source'] === 'class' ? ' title="' . esc_attr( paintops_rate_source_words( $picked ) ) . '"' : '' )) . '>' . esc_html( paintops_rate_source_words( $picked, true ) ) . '</span>' . '</span></div>';
        $html .= '<div class="po-prates-cat-act">';
        if ( $is_gone ) {
            // nothing to set for a classification that no longer exists
        } elseif ( $measured > 0 && paintops_rate_same( (float) $picked['rate'], $measured ) ) {
            $html .= '<span class="po-prates-tag">' . (( $own > 0 ? 'Using measured' : 'Matches measured' )) . '</span>';
        } elseif ( $measured > 0 ) {
            $html .= paintops_rate_apply_button(
                'cat_class',
                'Use measured rate',
                'Set ' . $pair . ' to ' . paintops_rate_display( $measured ) . ' ' . $unit . ' per painter-day' . (( $samples < 3 ? ', from only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) : '' )),
                $cat_id,
                $cid
            );
        }
        if ( $own > 0 ) {
            $html .= paintops_rate_apply_button(
                'clear_cat_class',
                'Back to the next figure up',
                'Drop the figure set for ' . $pair . ' and quote from the classification, category or business figure instead',
                $cat_id,
                $cid
            );
        }
        $html .= '</div>';
        $html .= '</div>';
    }
    return $html;
}

/**
 * The by-classification block (1.2.083): what each classification
 * measured across every category, and the figure set for it, which a job
 * quotes from when its category and classification together have none
 * of their own. Only classifications measured in the window or carrying
 * a figure are listed.
 */
function paintops_rate_class_block_html(  array $data, float $business, string $unit  ) : string {
    $classes = paintops_job_classifications();
    $overrides = paintops_production_rate_overrides();
    $ids = [];
    foreach ( $data['by_class'] as $cid => $m ) {
        if ( isset( $classes[(int) $cid] ) ) {
            $ids[(int) $cid] = true;
        }
    }
    foreach ( $overrides['class'] as $cid => $r ) {
        if ( isset( $classes[(int) $cid] ) ) {
            $ids[(int) $cid] = true;
        }
    }
    foreach ( $data['by_class'] as $cid => $m ) {
        if ( !isset( $classes[(int) $cid] ) ) {
            $ids[(int) $cid] = true;
            // deleted, still measured: read-only, last
        }
    }
    if ( empty( $ids ) ) {
        return '';
    }
    // Whether any category carries a figure of its own (or any pair does).
    // When none does and the business figure already equals what a
    // classification measured, there is nothing to apply: a figure pinned
    // then would silently outrank any category figure set later, which is
    // the same reason the category block shows "Matches measured".
    $any_category_figure = !empty( $overrides['cat_class'] );
    foreach ( paintops_job_categories() as $cat ) {
        if ( (float) ($cat['production_rate'] ?? 0) > 0 ) {
            $any_category_figure = true;
            break;
        }
    }
    $html = '<div class="po-prates-cats po-prates-classes">';
    $html .= '<div class="po-prates-cats-label">By classification</div>';
    $html .= '<div class="po-prates-cats-note">A job quotes from the most specific figure set: its category and classification together, then its classification, then its category, then your business figure.</div>';
    $html .= '<div class="po-prates-cat po-prates-cat-head" aria-hidden="true"><div>Classification</div><div>Measured</div><div>Figure set</div><div></div></div>';
    foreach ( array_keys( $ids ) as $cid ) {
        $is_gone = !isset( $classes[$cid] );
        $name = ( $is_gone ? 'Classification ' . $cid : (string) $classes[$cid] );
        $m = $data['by_class'][$cid] ?? null;
        $measured = ( is_array( $m ) && (float) $m['rate'] > 0 ? (float) $m['rate'] : 0.0 );
        $samples = ( is_array( $m ) ? (int) $m['samples'] : 0 );
        $own = ( $is_gone ? 0.0 : (float) ($overrides['class'][$cid] ?? 0) );
        $html .= '<div class="po-prates-cat' . (( $is_gone ? ' is-gone' : '' )) . '">';
        $html .= '<div class="po-prates-cat-name">' . esc_html( $name ) . (( $is_gone ? ' <span class="po-prates-cat-n">no longer in Job Classifications</span>' : '' )) . '</div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Measured</span><span class="po-prates-cat-val">';
        if ( $measured > 0 ) {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $measured ) ) . '</span> ' . '<span class="po-prates-cat-n' . (( $samples < 3 ? ' is-thin' : '' )) . '" title="' . esc_attr( ( $samples < 3 ? 'Only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . ' in this window, across every category: thin evidence, worth waiting for more' : 'Median of ' . $samples . ' jobs in this window, across every category' ) ) . '">' . esc_html( $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . (( $samples < 3 ? ', thin' : '' )) ) . '</span>';
        } else {
            $html .= '<span class="po-jrow-dim">Not yet</span>';
        }
        $html .= '</span></div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Figure set</span><span class="po-prates-cat-val">';
        if ( $own > 0 ) {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $own ) ) . '</span> <span class="po-prates-cat-n">for these jobs</span>';
        } else {
            $html .= '<span class="po-jrow-dim" title="The category or business figure applies to these jobs">None set</span>';
        }
        $html .= '</span></div>';
        $html .= '<div class="po-prates-cat-act">';
        if ( $is_gone ) {
            // nothing to set for a classification that no longer exists
        } elseif ( $measured > 0 && $own > 0 && paintops_rate_same( $own, $measured ) ) {
            $html .= '<span class="po-prates-tag">Using measured</span>';
        } elseif ( $measured > 0 && $own <= 0 && !$any_category_figure && paintops_rate_same( $business, $measured ) ) {
            $html .= '<span class="po-prates-tag">Matches measured</span>';
        } elseif ( $measured > 0 ) {
            $html .= paintops_rate_apply_button(
                'class',
                'Use measured rate',
                'Set ' . $name . ' jobs to ' . paintops_rate_display( $measured ) . ' ' . $unit . ' per painter-day' . (( $samples < 3 ? ', from only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) : '' )),
                0,
                $cid
            );
        }
        if ( $own > 0 ) {
            $html .= paintops_rate_apply_button(
                'clear_class',
                'Back to category or business figure',
                'Drop the figure set for ' . $name . ' jobs',
                0,
                $cid
            );
        }
        $html .= '</div>';
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * The by-category block inside the hero: one quiet row per category with
 * what was measured, what it quotes from, and the button when the two
 * differ. Every category is listed, measured or not, because "which
 * categories have no evidence yet" is half of what an owner comes here
 * to learn (Mike 2026-10-19: "it misses specific categories").
 *
 * THE BUTTONS ARE NOT THE POINT OF THE ROW. They sit last, in the row's
 * smallest type, and a row whose own rate already equals its measured one
 * shows a tag instead of a button. The numbers lead.
 */
function paintops_rate_category_block_html(
    array $data,
    array $categories,
    string $unit,
    float $business
) : string {
    if ( empty( $categories ) ) {
        return '';
    }
    // Measured categories first, strongest evidence first (by_category is
    // already in that order), then the rest in their own order, then any
    // measured category that is no longer in Job Categories (its jobs
    // still move the headline, so it is shown, read-only, under the
    // "Category N" name by_category already gives it).
    $ordered = [];
    $gone = [];
    foreach ( $data['by_category'] as $id => $m ) {
        if ( isset( $categories[(int) $id] ) ) {
            $ordered[(int) $id] = $categories[(int) $id];
        } else {
            $gone[(int) $id] = [
                'name'            => (string) ($m['name'] ?? 'Category ' . (int) $id),
                'production_rate' => 0,
                'gone'            => true,
            ];
        }
    }
    foreach ( $categories as $id => $cat ) {
        if ( !isset( $ordered[(int) $id] ) ) {
            $ordered[(int) $id] = $cat;
        }
    }
    foreach ( $gone as $id => $cat ) {
        $ordered[$id] = $cat;
    }
    $apply_count = 0;
    // rows offering "Use measured rate"
    $html = '<div class="po-prates-cats">';
    $html .= '<div class="po-prates-cats-label">By category</div>';
    $html .= '<div class="po-prates-cat po-prates-cat-head" aria-hidden="true"><div>Category</div><div>Measured</div><div>Quotes from</div><div></div></div>';
    foreach ( $ordered as $id => $cat ) {
        $id = (int) $id;
        $name = (string) ($cat['name'] ?? 'Category ' . $id);
        $own = (float) ($cat['production_rate'] ?? 0);
        $m = $data['by_category'][$id] ?? null;
        $measured = ( is_array( $m ) && (float) $m['rate'] > 0 ? (float) $m['rate'] : 0.0 );
        $samples = ( is_array( $m ) ? (int) $m['samples'] : 0 );
        $is_gone = !empty( $cat['gone'] );
        $html .= '<div class="po-prates-cat' . (( $is_gone ? ' is-gone' : '' )) . '">';
        $html .= '<div class="po-prates-cat-name">' . esc_html( $name ) . (( $is_gone ? ' <span class="po-prates-cat-n">no longer in Job Categories</span>' : '' )) . '</div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Measured</span><span class="po-prates-cat-val">';
        if ( $measured > 0 ) {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $measured ) ) . '</span> ' . '<span class="po-prates-cat-n' . (( $samples < 3 ? ' is-thin' : '' )) . '" title="' . esc_attr( ( $samples < 3 ? 'Only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . ' in this window: thin evidence, worth waiting for more' : 'Median of ' . $samples . ' jobs in this window' ) ) . '">' . esc_html( $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) . (( $samples < 3 ? ', thin' : '' )) ) . '</span>';
        } else {
            $html .= '<span class="po-jrow-dim">Not yet</span>';
        }
        $html .= '</span></div>';
        $html .= '<div class="po-prates-cat-cell"><span class="po-prates-cat-clabel">Quotes from</span><span class="po-prates-cat-val">';
        if ( $own > 0 ) {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $own ) ) . '</span> <span class="po-prates-cat-n">its own</span>';
        } else {
            $html .= '<span class="po-prates-cat-num">' . esc_html( paintops_rate_display( $business ) ) . '</span> <span class="po-prates-cat-n">business figure</span>';
        }
        $html .= '</span></div>';
        // The rate this category actually quotes from today: its own, or
        // the business figure. When that already equals the measured one
        // there is nothing to apply, so the row says so instead of
        // offering a button that would change nothing.
        $effective = ( $own > 0 ? $own : $business );
        $html .= '<div class="po-prates-cat-act">';
        if ( $is_gone ) {
            // nothing to set on a category that no longer exists
        } elseif ( $measured > 0 && paintops_rate_same( $effective, $measured ) ) {
            $html .= '<span class="po-prates-tag">' . (( $own > 0 ? 'Using measured' : 'Matches measured' )) . '</span>';
        } elseif ( $measured > 0 ) {
            $apply_count++;
            $html .= paintops_rate_apply_button(
                'category',
                'Use measured rate',
                ( $samples < 3 ? 'Set ' . $name . ' to ' . paintops_rate_display( $measured ) . ' ' . $unit . ' per painter-day, from only ' . $samples . ' ' . (( $samples === 1 ? 'job' : 'jobs' )) : 'Set ' . $name . ' to ' . paintops_rate_display( $measured ) . ' ' . $unit . ' per painter-day' ),
                $id
            );
        }
        if ( $own > 0 ) {
            $html .= paintops_rate_apply_button(
                'clear',
                'Back to business figure',
                'Quote ' . $name . ' from the business figure instead of its own',
                $id
            );
        }
        $html .= '</div>';
        $html .= '</div>';
        // The category's classifications (1.2.083): one quiet sub-row per
        // classification that was measured in this window, plus any that
        // carry a figure of their own (so it can be cleared). The pair's
        // "quotes from" is the ladder's answer for that pair.
        if ( !$is_gone ) {
            $html .= paintops_rate_cat_class_rows_html(
                $id,
                $name,
                $data,
                $unit
            );
        }
    }
    // One click for all of them, offered only when at least two rows have
    // something to apply; with one, the row's own button is the same click.
    if ( $apply_count >= 2 ) {
        $html .= '<div class="po-prates-cats-foot">' . paintops_rate_apply_button( 'all', 'Use measured rate for every category', 'Give each measured category its own measured rate, all at once' ) . '</div>';
    }
    $html .= '</div>';
    return $html;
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
function paintops_rate_review_button(
    int $job_id,
    int $value,
    string $label,
    string $title = ''
) : string {
    $html = '<form method="post" class="po-prates-act">';
    $html .= paintops_nonce_field(
        'paintops_rate_review_action',
        '_wpnonce',
        true,
        false
    );
    $html .= '<input type="hidden" name="rate_job_id" value="' . esc_attr( (string) $job_id ) . '">';
    $html .= '<input type="hidden" name="rate_review_value" value="' . esc_attr( (string) $value ) . '">';
    $html .= '<button type="submit" name="paintops_rate_review" value="1" class="po-prates-btn"' . (( $title !== '' ? ' title="' . esc_attr( $title ) . '"' : '' )) . '>' . esc_html( $label ) . '</button>';
    $html .= '</form>';
    return $html;
}

/** The crew cell: the same avatar treatment the jobs page row view uses. */
function paintops_rate_crew_html(  array $crew  ) : string {
    if ( empty( $crew ) ) {
        return '<span class="po-jrow-dim">No crew</span>';
    }
    $out = '<span class="po-jrow-crew">';
    $shown = 0;
    foreach ( $crew as $member ) {
        if ( $shown >= 3 ) {
            break;
        }
        $name = trim( (string) $member['name'] );
        if ( $name === '' ) {
            continue;
        }
        $ini = paintops_initials( $name );
        // whole accented letters (1.2.094)
        $out .= '<span class="po-jrow-avatar notranslate" translate="no" title="' . esc_attr( $name . ': ' . number_format( (float) $member['hours'], 1 ) . ' hours' ) . '">' . esc_html( $ini ) . '</span>';
        $shown++;
    }
    if ( count( $crew ) > $shown ) {
        $out .= '<span class="po-jrow-avatar po-jrow-avatar-more notranslate" translate="no">+' . (int) (count( $crew ) - $shown) . '</span>';
    }
    $out .= '</span>';
    // Names as text under the avatars. On every other screen the avatars
    // alone are enough because the row is about the job; here the row is
    // partly about WHO, and initials in a circle do not answer that.
    $first_names = [];
    foreach ( $crew as $member ) {
        $name = trim( (string) $member['name'] );
        if ( $name === '' ) {
            continue;
        }
        $bits = preg_split( '/\\s+/', $name );
        $first_names[] = (string) $bits[0];
    }
    if ( !empty( $first_names ) ) {
        $out .= '<span class="po-prates-crewnames notranslate" translate="no">' . esc_html( implode( ', ', array_slice( $first_names, 0, 4 ) ) ) . '</span>';
    }
    return $out;
}

/** One row of the jobs table. */
function paintops_rate_row_html(  array $row, string $unit, bool $can_manage  ) : string {
    $rate_txt = '';
    if ( $row['rate'] > 0 ) {
        $rate_txt = paintops_rate_display( (float) $row['rate'] );
    }
    $date = ( $row['date'] !== '' ? paintops_fmt_date( strtotime( $row['date'] ) ) : 'No date' );
    $sub_bits = [];
    if ( $row['cat_name'] !== '' ) {
        $sub_bits[] = $row['cat_name'];
    }
    if ( $row['painter_days'] > 0 ) {
        $sub_bits[] = number_format( (float) $row['painter_days'], 1 ) . ' painter-days';
    }
    $area_txt = ( $row['area'] !== null && $row['area'] > 0 ? number_format( paintops_area_from_storage( (float) $row['area'] ), 0 ) : '' );
    $html = '<div class="po-jrow po-prates-row is-' . esc_attr( $row['state'] ) . '">';
    // Column 1: the rate, or why there isn't one. This is the leftmost
    // cell rather than the last because it is the only reason the row is
    // on the page at all.
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-prates-rate"><span class="po-jrow-clabel">Rate</span>';
    if ( $rate_txt !== '' ) {
        $html .= '<span class="po-prates-ratenum">' . esc_html( $rate_txt ) . '</span><span class="po-prates-rateunit">' . esc_html( $unit ) . '/day</span>';
    } elseif ( $row['state'] === 'no_area' ) {
        $html .= '<span class="po-jrow-dim">No area</span>';
    } elseif ( $row['state'] === 'no_hours' ) {
        $html .= '<span class="po-jrow-dim">No hours</span>';
    } else {
        $html .= '<span class="po-jrow-dim">No rate</span>';
    }
    $html .= '</div>';
    // Column 2: the job itself.
    $html .= '<div class="po-jrow-main">' . '<a class="po-jrow-title" href="' . esc_url( paintops_admin_url( [
        'viewEid' => (int) $row['id'],
    ] ) ) . '">#' . (int) $row['id'] . ' &middot; ' . esc_html( $row['title'] ) . '</a>' . '<span class="po-jrow-sub">' . esc_html( implode( ' · ', $sub_bits ) ) . '</span>' . '</div>';
    // Column 3: date completed.
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Started</span><span>' . esc_html( $date ) . '</span></div>';
    // Column 4: area. When it is missing, "Add area" is the same one-field
    // Save form the completion notice uses (Mike 2026-10-03; it used to
    // send the owner off to Edit Job). The toggle sits in this cell; the
    // panel it opens is appended as the row's LAST grid item below, spanning
    // every column, because a number field and a Save button do not fit a
    // 96px track. Saved by paintops_handle_area_quick_save() at the top of
    // this page, so the rate shows on the same load.
    $area_panel = '';
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Area</span>';
    if ( $area_txt !== '' ) {
        $html .= '<span>' . esc_html( $area_txt ) . ' ' . esc_html( $unit ) . '</span>';
    } elseif ( $can_manage && function_exists( 'paintops_area_quick_toggle' ) ) {
        $panel_id = 'po-area-quick-' . (int) $row['id'];
        $html .= paintops_area_quick_toggle( $panel_id );
        $area_panel = paintops_area_quick_panel( (int) $row['id'], $panel_id, 'po-prates-areapanel' );
    } else {
        $html .= '<a href="' . esc_url( paintops_admin_url( [
            'editEid' => (int) $row['id'],
        ] ) ) . '">Add area</a>';
    }
    $html .= '</div>';
    // Column 5: hours logged. "Add hours" opens the job's Hours page, which
    // is where hours are entered (it used to open Job Pulse, which only
    // reads them).
    $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Hours</span>';
    if ( $row['hours'] > 0 ) {
        $html .= '<span>' . esc_html( number_format( (float) $row['hours'], 1 ) ) . '</span>';
    } else {
        // The same place the job page's Hours action goes: the Financials
        // hours section on Pro, the free Hours page otherwise (audit
        // 2026-10-13: Pro was sent to the Free page).
        $po_hours_url = paintops_admin_url( [
            'jobHours' => (int) $row['id'],
        ] );
        $html .= '<a href="' . esc_url( $po_hours_url ) . '">Add hours</a>';
    }
    $html .= '</div>';
    // Column 6: who was on it.
    $html .= '<div class="po-jrow-cell po-jrow-labeled po-prates-crew"><span class="po-jrow-clabel">Painters</span>' . paintops_rate_crew_html( (array) $row['crew'] ) . '</div>';
    // Column 7: the owner's override, and a marker saying when one is in
    // force. A number that was decided by hand should never look like a
    // number that was decided by arithmetic.
    $html .= '<div class="po-jrow-cell po-prates-actions">';
    if ( $can_manage ) {
        if ( $row['review'] === 1 ) {
            $html .= '<span class="po-prates-tag">Counted by you</span>' . paintops_rate_review_button(
                (int) $row['id'],
                0,
                'Undo',
                'Go back to letting PaintClarity decide'
            );
        } elseif ( $row['review'] === 2 ) {
            $html .= '<span class="po-prates-tag is-out">Left out by you</span>' . paintops_rate_review_button(
                (int) $row['id'],
                0,
                'Undo',
                'Go back to letting PaintClarity decide'
            );
        } elseif ( $row['state'] === 'flagged' ) {
            $html .= paintops_rate_review_button(
                (int) $row['id'],
                1,
                'Count it anyway',
                'Use this job in your rates even though the number looks unusual'
            );
        } elseif ( $row['state'] === 'scored' ) {
            $html .= paintops_rate_review_button(
                (int) $row['id'],
                2,
                'Leave out',
                'Keep this job out of your rates'
            );
        }
    } elseif ( $row['review'] === 1 ) {
        $html .= '<span class="po-prates-tag">Counted by hand</span>';
    } elseif ( $row['review'] === 2 ) {
        $html .= '<span class="po-prates-tag is-out">Left out by hand</span>';
    }
    $html .= '</div>';
    $html .= $area_panel;
    // '' unless the Area cell holds the toggle
    $html .= '</div>';
    return $html;
}

/**
 * The Production Rates screen.
 */
/**
 * Whether this viewer leaves jobs marked "exclude from reports" out of the
 * rates (audit 2026-10-13, Mike's decision 15): counted by default, since a
 * job the crew painted is evidence of pace whatever its books say (Mike
 * 2026-10-01), with a per-user switch to leave them out, the same shape as
 * the Profits page's toggle.
 */
function paintops_rates_skip_excluded() : bool {
    $uid = (int) get_current_user_id();
    return $uid > 0 && get_user_meta( $uid, 'paintops_rates_skip_excluded', true ) === '1';
}

function paintops_rates_handle_skip_toggle() : void {
    if ( !isset( $_POST['paintops_rates_skip_submit'] ) ) {
        return;
    }
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        return;
    }
    if ( !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_rates_skip_nonce'] ?? '' ) ), 'paintops_rates_skip' ) ) {
        return;
    }
    update_user_meta( get_current_user_id(), 'paintops_rates_skip_excluded', ( !empty( $_POST['paintops_rates_skip_excluded'] ) ? '1' : '0' ) );
}

function paintops_rates_render_skip_toggle() : string {
    $on = paintops_rates_skip_excluded();
    ob_start();
    ?>
    <form method="post" class="po-excl-toggle">
        <?php 
    paintops_nonce_field( 'paintops_rates_skip', 'paintops_rates_skip_nonce' );
    ?>
        <input type="hidden" name="paintops_rates_skip_submit" value="1">
        <label class="po-excl-label">
            <input type="checkbox" name="paintops_rates_skip_excluded" value="1" onchange="this.form.submit()"<?php 
    checked( $on );
    ?>>
            <span>Leave out jobs marked &ldquo;exclude from reports&rdquo;</span>
        </label>
        <span class="po-excl-note">Off, every completed job counts: a crew's pace is evidence whatever the job's books say. On, a personal job or a freebie with loose hours stays out of the rates.</span>
    </form>
    <?php 
    return (string) ob_get_clean();
}

function paintops_render_production_rates_page() : string {
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        return '<p>You do not have permission to view production rates.</p>';
    }
    paintops_rates_handle_skip_toggle();
    paintops_enqueue_style( 'production-rates' );
    paintops_enqueue_script( 'po-toggles' );
    // the "Add area" show/hide in the rows
    $notice = paintops_rate_handle_review();
    // "Use measured rate" and its Undo. Before the rows and the set rate
    // are read, so the page shows the figure it just wrote.
    $notice_class = 'is-success';
    $notice_undo = '';
    $applied = paintops_rate_handle_apply();
    if ( $applied['notice'] !== '' ) {
        $notice = $applied['notice'];
        $notice_class = $applied['class'];
        $notice_undo = $applied['undo'];
    }
    // "Add area" posted from a row (see paintops_rate_row_html). Must run
    // before the rows are computed so the job scores on this same load.
    // The handler reports through the pipeline notice statics; read both
    // here (the extra re-rendered form is dropped, the row has its own).
    if ( function_exists( 'paintops_handle_area_quick_save' ) ) {
        $area_result = paintops_handle_area_quick_save();
        if ( $area_result !== '' ) {
            $notice = paintops_pipeline_notice();
            $notice_class = ( $area_result === 'error' ? 'is-error' : 'is-success' );
            paintops_pipeline_notice_extra();
        }
    }
    $window = paintops_rate_window();
    // An apply click already measured this window (the settings it wrote
    // do not change the rows), so reuse that rather than measure again.
    $data = ( is_array( $applied['data'] ?? null ) ? $applied['data'] : paintops_production_rate_rows( $window ) );
    $unit = paintops_area_unit_label();
    $set = paintops_category_production_rate( 0 );
    [$min_rate, $max_rate] = paintops_rate_bounds();
    $can_manage = true;
    // gated at the top of this function
    ob_start();
    echo wp_kses( paintops_screen_title( 'Production Rates', paintops_screen_context( ['last ' . (int) $window . ' completed jobs', ( $data['scored'] > 0 ? $data['scored'] . ' with a rate' : 'nothing measured yet' )] ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    if ( $notice !== '' ) {
        // The Undo form is plugin-built markup (hidden numbers and one
        // button), escaped where it was assembled.
        echo '<div class="paintops-notice ' . esc_attr( $notice_class ) . (( $notice_undo !== '' ? ' po-prates-notice-undo' : '' )) . '">' . esc_html( $notice ) . (( $notice_undo !== '' ? ' ' . wp_kses( $notice_undo, paintops_kses_allowed_html(), paintops_kses_protocols() ) : '' )) . '</div>';
    }
    // ------------------------------------------------------------------
    // THE HEADLINE. One measured number, the rate the owner actually
    // quotes from underneath, and the categories under that (1.2.082; they
    // were pills beside the number, which said what was measured but not
    // what each category quotes from). The comparison between measured
    // and set is the entire point of the screen, so it is never more than
    // one glance away from the number it comments on.
    // ------------------------------------------------------------------
    echo '<div class="po-prates-hero">';
    echo '<div class="po-prates-hero-label">Measured from your own finished work</div>';
    if ( $data['median'] > 0 ) {
        echo '<div class="po-prates-hero-row">';
        echo '<div class="po-prates-hero-num">' . esc_html( paintops_rate_display( (float) $data['median'] ) ) . '<span class="po-prates-hero-unit">' . esc_html( $unit ) . ' per painter-day</span></div>';
        echo '</div>';
        $from_bits = ['from ' . (int) $data['scored'] . ' of the last ' . (int) $data['total'] . ' completed ' . (( $data['total'] === 1 ? 'job' : 'jobs' ))];
        if ( $data['missing'] > 0 ) {
            $from_bits[] = (int) $data['missing'] . ' missing an area or hours';
        }
        if ( $data['flagged'] > 0 ) {
            $from_bits[] = (int) $data['flagged'] . ' set aside as unlikely';
        }
        if ( $data['excluded'] > 0 ) {
            $from_bits[] = (int) $data['excluded'] . ' you left out';
        }
        echo '<div class="po-prates-hero-sub">' . esc_html( implode( ' · ', $from_bits ) ) . '</div>';
    } else {
        echo '<div class="po-prates-hero-row"><div class="po-prates-hero-num po-prates-hero-empty">Not yet</div></div>';
        if ( $data['total'] === 0 ) {
            echo '<div class="po-prates-hero-sub">Nothing to measure yet. Once a job is finished, has a Paintable Area on it, and has hours logged against it, its rate shows up here.</div>';
        } else {
            echo '<div class="po-prates-hero-sub">' . esc_html( 'None of your last ' . (int) $data['total'] . ' completed jobs has both an area and logged hours yet. Fill in Paintable Area on a finished job and its rate appears below.' ) . '</div>';
        }
    }
    // The set rate, and how it compares. Said in words, not as a
    // percentage: an owner reading this wants to know whether to change
    // the figure they quote from, not to admire a variance.
    echo '<div class="po-prates-set">';
    echo '<span class="po-prates-set-text"><span class="po-prates-set-label">You quote from</span> ';
    echo '<strong>' . esc_html( paintops_rate_display( (float) $set['rate'] ) ) . ' ' . esc_html( $unit ) . ' per painter-day</strong>';
    $set_matches = false;
    if ( $data['median'] > 0 ) {
        // THE GAP IS SAID AS A PERCENTAGE, NOT A DIFFERENCE IN AREA. "12%
        // higher" is a sentence an owner can act on; "5 sq meters higher"
        // needs the reader to divide it back out before it means anything,
        // and on a metric site the rounded whole numbers made the same gap
        // look like a different one.
        $diff = (float) $data['median'] - (float) $set['rate'];
        $pct = ( $set['rate'] > 0 ? abs( $diff ) / (float) $set['rate'] * 100 : 0 );
        $set_matches = paintops_rate_same( (float) $set['rate'], (float) $data['median'] );
        if ( $set_matches ) {
            echo ', which is exactly what your finished work measured.';
        } elseif ( $pct >= 10 ) {
            echo ', and your finished work measured about ' . esc_html( number_format( $pct, 0 ) ) . '% ' . (( $diff > 0 ? 'higher' : 'lower' )) . '. Worth a look before your next quote.';
        } else {
            echo ', which is close to what your finished work measured.';
        }
    } else {
        echo '.';
    }
    echo ' <a href="' . esc_url( admin_url( 'admin.php?page=paintops-business' ) ) . '">Change it under Business &gt; Pricing Rules</a>, or per category below.</span>';
    // The button, after the sentence and in the row's smallest type: the
    // reading comes first, the action is there for the owner who has
    // weighed it (Mike 2026-10-19: not the focal point of the page).
    if ( $data['median'] > 0 && !$set_matches ) {
        echo ' ' . wp_kses( paintops_rate_apply_button( 'business', 'Use measured rate', 'Set your business figure to ' . paintops_rate_display( (float) $data['median'] ) . ' ' . $unit . ' per painter-day, the measured rate above' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    echo '</div>';
    echo wp_kses( paintops_rate_category_block_html(
        $data,
        paintops_job_categories(),
        $unit,
        (float) $set['rate']
    ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo wp_kses( paintops_rate_class_block_html( $data, (float) $set['rate'], $unit ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '</div>';
    // .po-prates-hero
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
    foreach ( paintops_rate_window_options() as $opt ) {
        $is_on = $opt === $window;
        echo '<a class="po-prates-wopt' . (( $is_on ? ' is-on' : '' )) . '" href="' . esc_url( paintops_admin_url( [
            'prodRates'  => 1,
            'rateWindow' => $opt,
        ] ) ) . '"' . (( $is_on ? ' aria-current="true"' : '' )) . '>' . esc_html( (string) $opt ) . '</a>';
    }
    echo '<span class="po-prates-window-label">completed jobs</span></div>';
    echo wp_kses( paintops_rates_render_skip_toggle(), paintops_kses_allowed_html(), paintops_kses_protocols() );
    // ------------------------------------------------------------------
    // THE JOBS. Every completed job in the window, scored or not, so the
    // gaps are as visible as the numbers.
    // ------------------------------------------------------------------
    $normal = [];
    $flagged = [];
    foreach ( $data['rows'] as $row ) {
        if ( $row['state'] === 'flagged' ) {
            $flagged[] = $row;
        } else {
            $normal[] = $row;
        }
    }
    echo wp_kses( paintops_jobs_rows_heading( 'Jobs in this window', count( $normal ) . ' ' . (( count( $normal ) === 1 ? 'job' : 'jobs' )) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    echo '<div class="po-jrows-card po-prates">';
    echo '<div class="po-jrow po-jrow-head po-prates-row" aria-hidden="true">' . '<div class="po-prates-rate">Rate</div>' . '<div>Job</div>' . '<div>Started</div>' . '<div>Area</div>' . '<div>Hours</div>' . '<div>Painters</div>' . '<div></div>' . '</div>';
    if ( empty( $normal ) ) {
        echo '<div class="po-jrow po-jrow-empty">No completed jobs yet. A job shows up here once it is marked complete.</div>';
    }
    foreach ( $normal as $row ) {
        echo wp_kses( paintops_rate_row_html( $row, $unit, $can_manage ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    echo '</div>';
    // ------------------------------------------------------------------
    // THE FLAGGED JOBS. Their own section, with the reason said plainly,
    // because "we ignored these" is a claim that owes an explanation.
    // ------------------------------------------------------------------
    if ( !empty( $flagged ) ) {
        echo wp_kses( paintops_jobs_rows_heading( 'Probably needs a correction', count( $flagged ) . ' ' . (( count( $flagged ) === 1 ? 'job' : 'jobs' )) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '<div class="po-prates-explain">';
        echo esc_html( 'These jobs worked out to less than ' . paintops_rate_display( $min_rate ) . ' or more than ' . paintops_rate_display( $max_rate ) . ' ' . $unit . ' per painter-day, which usually means an area was typed with a digit too many or too few, or hours are still missing. They are not counted in the numbers above.' );
        echo ' ' . esc_html( 'If one of them is real, count it: four sprayers on open warehouse walls genuinely do move that fast.' );
        echo '</div>';
        echo '<div class="po-jrows-card po-prates">';
        foreach ( $flagged as $row ) {
            echo wp_kses( paintops_rate_row_html( $row, $unit, $can_manage ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        echo '</div>';
    }
    // How the arithmetic works, once, at the bottom, for the reader who
    // wants to check it rather than take it.
    echo '<div class="po-prates-foot">';
    echo esc_html( 'How this is worked out: every hour logged against a job is added up and divided by your ' . number_format( paintops_rate_workday_hours(), 1 ) . ' hour work day to give painter-days, then the job\'s paintable area is divided by that. The headline is the middle value of those rates, not the average, so one bad entry cannot drag it. Callbacks and punch-list visits are not included at all. Jobs marked "exclude from reports" ' . (( paintops_rates_skip_excluded() ? 'are left out because you asked above' : 'count here (the switch above leaves them out)' )) . '.' );
    echo '</div>';
    return (string) ob_get_clean();
}

<?php
// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
/**
 * Included File: Quote Stats Widget
 *
 * A small "how's the quoting side of the business doing" card on the
 * main Jobs page, next to Today's Crew / Needs Your Attention. Two
 * figures:
 *
 *   1. Quote Acceptance Rate, all-time, computed per distinct JOB
 *      quoted, not per estimate row. Each save on the New/Edit Quote
 *      screen creates a new cs_estimates revision (see estimates.php),
 *      so a job that took 3 rounds of edits before the customer said
 *      yes would otherwise look like "2 rejected, 1 accepted" and drag
 *      the rate down for no real reason, it's one accepted quote, not
 *      three quotes with a 33% success rate. Counting DISTINCT jobID
 *      avoids that.
 *
 *   2. # of Quotes, this year vs last year, same DISTINCT-jobID logic,
 *      grouped by the year the quote was created (cs_estimates.createdOn),
 *      so it reads as "how many jobs did I quote" rather than "how many
 *      times did I hit save."
 *
 * Gated behind paintops_user_can_view_financials(), same as the
 * Financials/Profits pages and the "missing expenses" alert in
 * dashboard-alerts.php, since win-rate is business performance data,
 * not day-to-day operational info a painter/helper needs.
 */

if (!defined('ABSPATH')) exit;

/**
 * Raw numbers behind the widget, exposed as its own function in case
 * another report wants these later (e.g. a future Profits page tile)
 * without duplicating the queries.
 */
function paintops_get_quote_stats(): array {
    global $wpdb;
    $estimates_table = paintops_table('estimates');

    $this_year = (int) current_time('Y');
    $last_year = $this_year - 1;

    // exclude_from_reports IS HONORED HERE, as every money total in the app
    // already does (see paintops_customer_lifetime_value(), fixed the same way
    // on 2026-09-16). This card was the last place still counting a row the
    // owner had explicitly flagged as not theirs to count.
    //
    // It also stops the request importer from wrecking this number. An
    // importer bringing 300 historical quotes across adds 300 to this
    // denominator and nothing to the numerator, and a painter with a healthy
    // 45% rate would open PaintClarity after importing and see single digits.
    // Nothing would be wrong with the import; the number would simply be
    // answering a different question than the one on the label.
    //
    // COALESCE, not a plain comparison: with a LEFT JOIN the flag is NULL for
    // an estimate whose job row is missing, and NULL != 1 is NULL, which would
    // silently drop those orphans from a count that includes them today.
    $jobs_table = paintops_table('jobs');
    $total_quoted_jobs = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(DISTINCT e.jobID)
           FROM %i e
           LEFT JOIN %i j ON j.id = e.jobID
          WHERE COALESCE(j.exclude_from_reports, 0) != 1", $estimates_table, $jobs_table) );
    // A request counts as accepted when its document was accepted online
    // OR the record was won into a real Job (jobType 2), a phone-call or
    // handshake win never touches the online Accept button but is still a
    // win (Mike 2026-07-22: two won, completed, paid-in-full jobs read as
    // 0% acceptance). The win actions now also stamp the estimate row
    // (paintops_mark_estimate_accepted_on_win), the join keeps history
    // from before that stamping honest.
    $accepted_jobs = (int) $wpdb->get_var( $wpdb->prepare("SELECT COUNT(DISTINCT e.jobID)
         FROM %i e
         LEFT JOIN %i j ON j.id = e.jobID
         WHERE (e.accepted = 1 OR j.jobType = 2)
           AND COALESCE(j.exclude_from_reports, 0) != 1", $estimates_table, $jobs_table) );
    $acceptance_rate = $total_quoted_jobs > 0 ? round(($accepted_jobs / $total_quoted_jobs) * 100, 1) : null;

    // Full per-year breakdown (one row per year the business has quoted in),
    // newest first: jobs quoted that year, how many were accepted, and the
    // per-year acceptance rate. Same DISTINCT-jobID logic as the totals so a
    // multi-revision quote counts once. Grouped by the year the quote was
    // created (createdOn).
    $by_year = [];
    // Year basis is the request's SCHEDULED date (jobs.startYear), NOT
    // when its quote document was created (Mike 2026-07-22: bulk-loading
    // 2025 history made every request read as 2026, while the Profits
    // page, which buckets by schedule, was right; new users loading old
    // jobs will hit the same thing). Falls back to the quote's createdOn
    // year only when the request has no scheduled date.
    // ONE YEAR PER REQUEST, not per revision (2026-09-16 audit). The year
    // used to be derived inside the outer GROUP BY, so a request with no
    // scheduled date fell back to each REVISION's own createdOn: a quote
    // written in December and revised in January counted once in each
    // year, and the year column no longer summed to the all-time total
    // the same card prints. The inner query collapses each job to a
    // single year first (its schedule year, else the year of its FIRST
    // quote), so every request lands in exactly one row.
    $rows = $wpdb->get_results( $wpdb->prepare("SELECT per_job.yr AS yr,
                COUNT(*) AS quotes,
                SUM(per_job.won) AS accepted
         FROM (
             SELECT e.jobID AS job_id,
                    (CASE WHEN COALESCE(j.startYear, 0) BETWEEN 2000 AND 2100
                          THEN j.startYear
                          ELSE YEAR(MIN(e.createdOn)) END) AS yr,
                    MAX(CASE WHEN e.accepted = 1 OR j.jobType = 2 THEN 1 ELSE 0 END) AS won
               FROM %i e
               LEFT JOIN %i j ON j.id = e.jobID
              WHERE COALESCE(j.exclude_from_reports, 0) != 1
              GROUP BY e.jobID, j.startYear
         ) per_job
         WHERE per_job.yr > 0
         GROUP BY per_job.yr
         ORDER BY per_job.yr DESC", $estimates_table, $jobs_table), ARRAY_A ) ?: [];
    foreach ($rows as $r) {
        $yr_quotes   = (int) $r['quotes'];
        $yr_accepted = (int) $r['accepted'];
        $by_year[] = [
            'year'     => (int) $r['yr'],
            'quotes'   => $yr_quotes,
            'accepted' => $yr_accepted,
            'rate'     => $yr_quotes > 0 ? round(($yr_accepted / $yr_quotes) * 100, 1) : null,
        ];
    }

    // Derived from the by-year rows so they can never use a different
    // year basis than the table shows.
    $quotes_this_year = 0;
    $quotes_last_year = 0;
    foreach ($by_year as $byr) {
        if ($byr['year'] === $this_year) { $quotes_this_year = $byr['quotes']; }
        if ($byr['year'] === $last_year) { $quotes_last_year = $byr['quotes']; }
    }

    return [
        'this_year'         => $this_year,
        'last_year'         => $last_year,
        'quotes_this_year'  => $quotes_this_year,
        'quotes_last_year'  => $quotes_last_year,
        'total_quoted_jobs' => $total_quoted_jobs,
        'accepted_jobs'     => $accepted_jobs,
        'acceptance_rate'   => $acceptance_rate, // null when nothing has been quoted yet
        'by_year'           => $by_year,
    ];
}

/**
 * The one-line teaser that replaced this card on the Jobs page
 * (Mike 2026-09-19). The full report moved to its own page at
 * ?requestPerf=1, deliberately NOT in the menu: it is something you look
 * at now and then, not a place you navigate to.
 *
 * Same gate and the same paintops_get_quote_stats() call as the full
 * report, so the headline figure here and the figure over there can never
 * disagree. Nothing about the calculation moved or changed.
 */
function paintops_render_quote_stats_teaser(): string {
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        return '';
    }
    $stats = paintops_get_quote_stats();
    if ((int) $stats['total_quoted_jobs'] === 0) {
        return '';
    }
    $rate = $stats['acceptance_rate'] !== null
        ? number_format((float) $stats['acceptance_rate'], 1) . '%'
        : '-';
    $cls = '';
    if ($stats['acceptance_rate'] !== null) {
        $cls = $stats['acceptance_rate'] >= 50 ? 'cs-fin-positive' : 'cs-fin-negative';
    }
    $out  = '<a class="po-reqperf-teaser" href="' . esc_url(paintops_admin_url(['requestPerf' => 1])) . '">';
    $out .= '<span class="po-reqperf-teaser-fig">';
    $out .= '<span class="po-reqperf-teaser-lab">Request acceptance rate, all time</span>';
    $out .= '<span class="po-reqperf-teaser-val ' . esc_attr($cls) . '">' . esc_html($rate) . '</span>';
    $out .= '</span>';
    $out .= '<span class="po-reqperf-teaser-meta">' . esc_html(
        (int) $stats['total_quoted_jobs'] . ' priced, ' . (int) $stats['accepted_jobs'] . ' accepted'
    ) . '</span>';
    $out .= '<span class="po-reqperf-teaser-go">Request performance &rarr;</span>';
    $out .= '</a>';
    return $out;
}

/**
 * The standalone Request Performance page (?requestPerf=1). It is the same
 * card as before plus a year chart, so the numbers are untouched; only
 * where it lives changed.
 */
function paintops_render_request_perf_page(): string {
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        return '<div class="cs-financial-box"><p>You do not have permission to view this report.</p></div>';
    }
    $stats = paintops_get_quote_stats();
    $out  = '<p style="margin:0 0 6px;"><a href="' . esc_url(paintops_admin_url([])) . '">&larr; Back to Jobs</a></p>';
    $out .= paintops_render_quote_stats_widget();
    if ((int) $stats['total_quoted_jobs'] === 0) {
        $out .= '<div class="cs-financial-box"><p>Nothing has been quoted yet, so there is no rate to report.</p></div>';
        return $out;
    }

    // The bar chart. Rows are the same $by_year the card already built, so
    // this adds no query; it draws what the table underneath states.
    $by_year = (array) $stats['by_year'];
    if (!empty($by_year)) {
        $out .= paintops_jobs_rows_heading('Acceptance Rate By Year', '');
        $out .= '<div class="cs-financial-box"><div class="po-reqperf-chart">';
        foreach ($by_year as $row) {
            // Use the row's OWN 'rate', already computed in
            // paintops_get_quote_stats(), rather than dividing again here.
            // Two places computing the same percentage is how a chart ends
            // up disagreeing with the table printed under it.
            $yr     = (int) ($row['year'] ?? 0);
            $priced = (int) ($row['quotes'] ?? 0);
            $rate   = $row['rate']; // float, or null when nothing was priced
            $pct    = ($rate === null) ? 0.0 : max(0.0, min(100.0, (float) $rate));
            $out .= '<div class="po-reqperf-bar">';
            $out .= '<span class="po-reqperf-bar-yr">' . esc_html((string) $yr) . '</span>';
            $out .= '<span class="po-reqperf-bar-track"><span class="po-reqperf-bar-fill" style="width:' . esc_attr(number_format($pct, 1, '.', '')) . '%;"></span></span>';
            $out .= '<span class="po-reqperf-bar-rate">' . esc_html($rate === null ? '-' : number_format((float) $rate, 1) . '%') . '</span>';
            $out .= '</div>';
            unset($priced);
        }
        $out .= '</div>';

        // The same rows as numbers, folded away. The chart answers "is this
        // getting better"; the table answers "by exactly how much", which is
        // the second question, so it opens on demand. Both read the row's
        // own stored 'rate', so they cannot disagree.
        $out .= '<details class="po-reqperf-acc">';
        $out .= '<summary class="po-reqperf-accsum">Year by year numbers</summary>';
        $out .= '<div class="cs-fin-tablewrap" style="margin-top:14px;">';
        $out .= '<table class="cs-fin-table"><thead><tr><th>Year</th>'
              . '<th style="text-align:right;">Priced</th>'
              . '<th style="text-align:right;">Accepted</th>'
              . '<th style="text-align:right;">Rate</th></tr></thead><tbody>';
        foreach ($by_year as $row) {
            $out .= '<tr><td>' . esc_html((string) (int) ($row['year'] ?? 0)) . '</td>'
                  . '<td style="text-align:right;">' . esc_html((string) (int) ($row['quotes'] ?? 0)) . '</td>'
                  . '<td style="text-align:right;">' . esc_html((string) (int) ($row['accepted'] ?? 0)) . '</td>'
                  . '<td style="text-align:right;">' . esc_html($row['rate'] === null ? '-' : number_format((float) $row['rate'], 1) . '%') . '</td></tr>';
        }
        $out .= '</tbody></table></div></details>';

        $out .= '</div>';
    }
    return $out;
}

function paintops_render_quote_stats_widget(): string {
    if (!function_exists('paintops_user_can_view_financials') || !paintops_user_can_view_financials()) {
        return '';
    }

    $stats = paintops_get_quote_stats();

    // Nothing quoted at all yet (brand-new install), don't show an
    // empty/zero card, matching the "invisible until there's something
    // to show" convention used by the other dashboard widgets.
    if ($stats['total_quoted_jobs'] === 0) {
        return '';
    }

    $rate_display = $stats['acceptance_rate'] !== null
        ? number_format((float) $stats['acceptance_rate'], 1) . '%'
        : '-';
    $rate_class = '';
    if ($stats['acceptance_rate'] !== null) {
        $rate_class = $stats['acceptance_rate'] >= 50 ? 'cs-fin-positive' : 'cs-fin-negative';
    }

    ob_start();
    ?>
    <?php
    // No eyebrow heading here any more (2026-09-19). This card used to open
    // the Jobs page and needed a label of its own; it is now the body of the
    // Request Performance page, whose screen title already says the same
    // words directly above it. Two identical headings stacked is not a
    // section label, it is a stutter.
    ?>
    <div class="cs-financial-box po-reqperf">
        <div class="cs-fin-summary-grid" style="margin-top:0;">
            <?php // "Quoted" is one painter's word for it (Mike 2026-09-15). A
                  // record carries its own document word, Quote or Estimate or
                  // Bid (paintops_quote_doc_word()), and this card counts a mix
                  // of all three at once, so it cannot honestly pick one of
                  // them. PRICED is the thing they have in common: the request
                  // went out with a number on it. ?>
            <div class="cs-fin-stat cs-fin-primary <?php echo esc_attr($rate_class); ?>">
                <span>Request Acceptance Rate (All-Time)</span>
                <strong><?php echo esc_html($rate_display); ?></strong>
            </div>
            <div class="cs-fin-stat">
                <span>Requests Priced (All-Time)</span>
                <strong><?php echo esc_html((string) $stats['total_quoted_jobs']); ?></strong>
            </div>
            <div class="cs-fin-stat">
                <span>Accepted (All-Time)</span>
                <strong><?php echo esc_html((string) $stats['accepted_jobs']); ?></strong>
            </div>
        </div>

        <p class="description" style="margin:10px 0 0;">Counted once per request, so a request you revised several times before it was accepted still counts once. Each year uses the request&rsquo;s scheduled date; a request that was never scheduled uses the date it was priced.</p>
        <?php // The year-by-year table used to live here. It moved to the
              // Request Performance page (2026-09-19) so it sits directly
              // under the chart that draws the same numbers, instead of
              // above it in a different card. ?>

    </div>
    <?php
    return ob_get_clean();
}

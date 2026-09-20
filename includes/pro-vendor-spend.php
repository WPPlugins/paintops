<?php

/**
 * VENDOR SPEND AND 1099 TOTALS (Pro)
 * =====================================================================
 * Answers one question at tax time: who did this business pay this year,
 * how much, and which of them needs a 1099.
 *
 * WHAT THIS IS NOT. It does not decide anyone's 1099 obligation and it
 * does not print a 1099 form. It cannot: whether a payment is reportable
 * turns on things the plugin has no way to know (whether the vendor is a
 * corporation, whether the money was for services or for merchandise,
 * whether it went out on a card and is therefore the processor's to
 * report on a 1099-K). What it does is total the spend accurately, let
 * the owner record a decision per vendor ONCE, and then hold that
 * decision forever so January is reading rather than re-deciding. The
 * page says as much out loud, because a report that implied otherwise
 * would be worse than no report.
 *
 * THREE SOURCES, ONE ROLLUP (Mike 2026-09-17):
 *   1. Job receipts        cs_job_expenses.vendor     (DECIMAL dollars)
 *   2. Overhead expenses   cs_business_expenses.vendor (BIGINT cents)
 *   3. Subcontractor labor cs_job_worker_hours         (hours x rate)
 *
 * The third is the one that matters most and the one a pure expense
 * report would miss. Mike's point: for a painting shop the real 1099
 * dollars are usually the person paid by the hour who is not on payroll,
 * and those hours live in the time log, not in the receipts. A team
 * member marked "paid as a subcontractor" on Painters/Helpers has their
 * paid hours rolled up here as if they were a vendor, using the rate
 * STAMPED on each hours row, never the rate on their profile today, so a
 * raise in March cannot restate January.
 *
 * EVERYTHING IS IN CENTS in here, because the two expense tables disagree
 * about units (one DECIMAL dollars, one BIGINT cents) and floats are not
 * how you add up a year of money. Job-expense dollars are converted on
 * the way in and nothing downstream sees a float.
 *
 * FLAGGED JOBS. Jobs marked "exclude from reports" are left out, the same
 * hard rule the Business Financial Report and the coversheets follow. But
 * a 1099 obligation does not care about a bookkeeping preference, so
 * rather than dropping that money silently the page reports what was
 * excluded as its own line. Nothing disappears without saying so.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// end premium-only block
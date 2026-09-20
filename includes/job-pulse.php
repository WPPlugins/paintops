<?php

/**
 * PaintClarity Job Pulse + After Action Review (Pro).
 *
 * One page per job (?jobPulse=ID) that answers "how is this job doing?"
 * in whatever terms actually apply right now: a quote that has not been
 * accepted, a job that has not started, a job that is running, or a job
 * that is finished (the After Action Review).
 *
 * TWO RULES GOVERN THIS WHOLE FILE.
 *
 * 1. Every number is computed here, deterministically, from data that is
 *    already stored. There are no new tables and no new columns. The AI
 *    button narrates the figures this file produced and never calculates
 *    anything, exactly like the profit summary and estimate-vs-actual
 *    explainers it is modeled on.
 *
 * 2. Actuals come from paintops_job_financial_summary() and nothing else,
 *    so Job Pulse, the Financials page, and the Profits report can never
 *    disagree about the same job. Where Pulse shows a figure the other
 *    screens do not have (the add-on roll-up), it is on its own clearly
 *    labeled line beside the parent figure rather than silently folded
 *    into it.
 *
 * WHERE THE PLANNED SIDE COMES FROM. The quote builder's itemize card is
 * a cost basis, not a price list: the line items sum to a Subtotal, the
 * Pricing Rules markup is applied to that subtotal to suggest a total,
 * and tax rides on top (see calculateTotal() in
 * assets/js/estimates-itemize-calc.js and paintops_calc_tax_amount()).
 * So supplyCost1-5 plus the supplyExtra overflow rows are what the job
 * was expected to COST, and estTotal minus estTax is what it was
 * expected to EARN. Nothing else in the plugin stores an expected cost.
 *
 * TWO ASSUMPTIONS ARE STATED ON SCREEN RATHER THAN HIDDEN.
 *
 * - Expected labor hours are the assigned crew size times the scheduled
 *   day count times an 8 hour day, the same derivation
 *   paintops_job_estimate_vs_actual() already uses. The crew and the day
 *   count are live job fields, so this is "at today's crew", not a
 *   historical record of who was assigned when. Tracking that properly
 *   would mean a change log on job workers, which V1 does not do, so the
 *   page says so instead.
 * - Scheduled days are calendar days, because reqDays is a calendar day
 *   count and the plugin has no workday or holiday calendar to subtract
 *   from it.
 *
 * ACTUAL DURATION. `completed_date` sat unwritten in the schema for a
 * long time, which is why an earlier pass left duration off the page
 * entirely. It is now stamped by paintops_set_job_completion_date()
 * from all three sites that flip `completed`, so scheduled days against
 * real days is a genuine figure and it is shown. It is shown ONLY where
 * the stamp exists: a job completed before that shipped has no date, and
 * the page says the date was not recorded rather than backing into one
 * from `updated_on`, which moves on any later edit.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// end is__premium_only
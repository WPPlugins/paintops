<?php

/**
 * Expenses page (front-end app hub, route ?expenses=1).
 *
 * A READ-ONLY YEAR SUMMARY: where the money went, across the three streams a
 * painting business files receipts for (job materials, vehicle, overhead).
 *
 * It used to be the overhead ledger. That moved back to the Business page on
 * 2026-09-20 (Mike: "the content on ?expenses=1 moves to ?business=1"), which
 * left this route free to answer the question the ledger never could: not
 * "what did I log" but "where is the money going".
 *
 * NOTHING ON THIS PAGE WRITES. Every figure links to the place that owns it,
 * so there is exactly one screen that can change any given number. Filing a
 * receipt is File a Receipt's job; editing a logged overhead row is the
 * Business page's.
 *
 * Pro-only, gated on paintops_user_can_view_financials().
 *
 * @package PaintClarity
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() || !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
    echo '<div class="cs-financial-box"><p>You do not have permission to view Expenses.</p></div>';
    return;
}
if ( !function_exists( 'paintops_pro_code_present' ) ) {
    // As of 1.1.002 the free build's nav links here, badged Pro, so this
    // is a real landing and has to say what the feature does.
    if ( function_exists( 'paintops_render_upgrade_notice' ) ) {
        paintops_render_upgrade_notice( 'Expenses', 'See a year of spending in one place: job materials, vehicle and overhead side by side, what each category costs you, who your biggest suppliers are, and a month by month list you can check against a card statement.' );
    } elseif ( function_exists( 'paintops_render_pro_pointer' ) ) {
        paintops_render_pro_pointer( 'The Expenses page' );
    }
    return;
}
// paintops_fs()->is__premium_only()
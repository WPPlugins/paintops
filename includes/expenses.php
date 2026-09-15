<?php

/**
 * Expenses page (front-end app hub, route ?expenses=1).
 *
 * Business / overhead receipts and the logged-expense list, split off the
 * Business page (Mike 2026-09-10) so Business keeps only the tax buckets,
 * reports, team, and backup. This is also where "File a Receipt -> Not Tied
 * to a Job" lands, and where the "+ New -> File a Receipt" overhead path
 * ends up.
 *
 * Pro-only (business/overhead expenses are a Pro feature), gated on
 * paintops_user_can_view_financials(). Required inline by the router in
 * manage-jobs.php, same as business.php.
 *
 * @package PaintClarity
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
    echo '<div class="cs-financial-box"><p>You do not have permission to view Expenses.</p></div>';
    return;
}
if ( !function_exists( 'paintops_pro_code_present' ) ) {
    // As of 1.1.002 the free build's nav links here, badged Pro, so this
    // is a real landing and has to say what the feature does.
    if ( function_exists( 'paintops_render_upgrade_notice' ) ) {
        paintops_render_upgrade_notice( 'Expenses', 'Track business overhead separately from job costs: insurance, rent, software, tools and everything else that is not billable to one job but still comes out of the year.' );
    } elseif ( function_exists( 'paintops_render_pro_pointer' ) ) {
        paintops_render_pro_pointer( 'The Expenses page' );
    }
    return;
}
// paintops_fs()->is__premium_only()
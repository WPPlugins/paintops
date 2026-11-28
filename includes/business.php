<?php

/**
 * Business page (front-end app hub, route ?business=1).
 *
 * An overview + links hub for the "who and what" of the operation, kept out
 * of the per-job screens:
 *   - Painters roster (read-only) with a link to the WP-admin Painters/
 *     Helpers management page.
 *   - Vehicles with a company-vs-contractor OWNER (editable here; drives the
 *     Company/Contractor split on the vehicle expense report). Full add/
 *     retire management still lives on the Vehicle log page.
 *   - Taxes: a year selector, side-by-side year totals (job costs vs vehicle
 *     expenses, the two tax buckets), and one-click links to the vehicle
 *     expense report and each job's receipt coversheet for the year.
 *
 * Owner/admin only (this shows cost/tax figures), gated on
 * paintops_user_can_view_financials(). Required inline by the router in
 * manage-jobs.php, same as vehicle-log.php.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() || !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
    echo '<div class="cs-financial-box"><p>You do not have permission to view the Business page.</p></div>';
    return;
}
// Save the per-user "show excluded jobs" toggle (Mike 2026-09-10). When on it
// (a) reveals the view-only "Excluded jobs" section below AND (b) folds flagged
// jobs back into the on-screen tiles (Income / Job Materials / Materials, Vehicle and Overhead)
// -- Mike 2026-09-12. The coversheets and the Business Financial Report ALWAYS
// exclude flagged jobs (Mike's rule); they live in pro-expense-reports.php with
// their own hardcoded filter and are never touched by this toggle.
if ( function_exists( 'paintops_handle_show_excluded_toggle' ) ) {
    paintops_handle_show_excluded_toggle();
}
// Vendor / 1099 decisions post back to this page, and they have to be
// written BEFORE anything below reads a total, or the table would redraw
// showing the state you just changed away from.
if ( function_exists( 'paintops_handle_vendor_meta_save' ) ) {
    paintops_handle_vendor_meta_save();
    if ( function_exists( 'paintops_handle_vendor_payrun' ) ) {
        paintops_handle_vendor_payrun();
    }
}
if ( !function_exists( 'paintops_pro_code_present' ) ) {
    // The page body exists only in the premium build. As of 1.1.002 the
    // free build's nav DOES link here, badged Pro, so this is a real
    // landing and has to say what the feature does.
    if ( function_exists( 'paintops_render_upgrade_notice' ) ) {
        paintops_render_upgrade_notice( 'Business', 'Your whole-business picture: overhead alongside job costs, the accountant-ready financial report, and duplicate-expense checks so the same receipt is never counted twice.' );
    } elseif ( function_exists( 'paintops_render_pro_pointer' ) ) {
        paintops_render_pro_pointer( 'The Business page' );
    }
    return;
}
// paintops_fs()->is__premium_only()
<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables; the three counts below run only on the Checkup page.
/**
 * Included File: Review ask on the Checkup page (FREE, Mike 2026-10-05)
 *
 * One card at the foot of ?checkup=1 asking the site owner for an honest
 * WordPress.org review. It lives on Checkup rather than in the menu or as
 * an admin notice because Checkup is the screen for things that need doing
 * once, and because a review request anywhere else would be a nag.
 *
 * Who sees it: administrators only (manage_options), on top of the office
 * gate the Checkup page already applies. Painters and office users without
 * the site role never see it.
 *
 * When: once the site has used the app for real, which is either
 *   - 3 or more completed jobs, or
 *   - 30 days of meaningful use: the oldest job or request is at least 30
 *     days old AND at least 3 jobs, quotes or invoices were created in the
 *     last 30 days.
 * A site that was set up, poked once and left alone never qualifies on the
 * time rule; a shop that quotes every week does, even before its third
 * completion.
 *
 * Buttons: "Leave an honest review" opens the WordPress.org review form in
 * a new tab, "Review on Capterra" the Capterra listing (since 1.2.079).
 * "I already reviewed" hides the card for good. "Maybe later" hides it for
 * 60 days. Those two are nonce-checked POSTs back to this page.
 *
 * Rules this card keeps on purpose: nothing is offered for a review and no
 * rating is suggested. WordPress.org deletes every review from a period in
 * which reviews were compensated, and a second offence removes the plugin
 * from the directory. Do not add a coupon, a free month, or a star picker.
 *
 * The copy is Mike's (2026-10-05) and is reproduced as written.
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('paintops_review_ask_urls')) {
/**
 * The two WordPress.org URLs the card uses. Kept in one place so a test can
 * assert them and a later Capterra button can join them through the filter.
 *
 * @return array<string,string>
 */
function paintops_review_ask_urls(): array {
    $urls = [
        'review'   => 'https://wordpress.org/support/plugin/paintops/reviews/#new-post',
        'register' => 'https://login.wordpress.org/register',
        // Capterra's own "Write a Review" form for the PaintClarity listing
        // (vendor-portal URL, Mike 2026-10-17; the listing itself is
        // https://www.capterra.com/p/10186495/PaintClarity/ and was the
        // button's target from 1.2.079 until this one was known).
        'capterra' => 'https://reviews.capterra.com/products/new/284c5b7b-1c06-4716-9507-998121438b4e/',
    ];
    /**
     * Lets a site (or a later release) add or change the review destinations,
     * for example a Capterra listing once one exists.
     *
     * @param array<string,string> $urls
     */
    return (array) apply_filters('paintops_review_ask_urls', $urls);
}
}

if (!function_exists('paintops_review_ask_state')) {
/**
 * Stored answer, if any: ['state' => 'done'|'snoozed', 'on' => 'Y-m-d H:i:s', 'until' => 'Y-m-d H:i:s'].
 *
 * @return array<string,string>
 */
function paintops_review_ask_state(): array {
    $s = get_option('paintops_review_ask', []);
    return is_array($s) ? $s : [];
}
}

if (!function_exists('paintops_review_ask_qualifies')) {
/**
 * Has this site used PaintClarity enough for a review to mean something?
 * Three cheap queries at most, and only on the Checkup page.
 */
function paintops_review_ask_qualifies(): bool {
    global $wpdb;
    $jobs = paintops_table('jobs');

    $completed = (int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE completed = 1");
    if ($completed >= 3) {
        return true;
    }

    // 30 days of meaningful use. Stamps are site-local since 1.2.078; older
    // rows may carry the database clock, which at a 30-day granularity does
    // not matter.
    $first = (string) $wpdb->get_var("SELECT MIN(created_on) FROM $jobs WHERE created_on IS NOT NULL AND created_on <> '0000-00-00 00:00:00'");
    if ($first === '') {
        return false;
    }
    $now      = (int) current_time('timestamp');
    $first_ts = strtotime($first);
    if ($first_ts !== false && $first_ts > $now - 30 * DAY_IN_SECONDS) {
        return false;
    }

    $since  = gmdate('Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS);
    $recent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $jobs WHERE created_on >= %s", $since));
    if ($recent < 3) {
        $recent += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE createdOn >= %s", paintops_table('estimates'), $since));
    }
    if ($recent < 3) {
        $recent += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE created_on >= %s", paintops_table('job_invoices'), $since));
    }
    return $recent >= 3;
}
}

if (!function_exists('paintops_review_ask_visible')) {
/**
 * Everything that decides whether the card renders, in one place.
 */
function paintops_review_ask_visible(): bool {
    if (!current_user_can('manage_options')) {
        return false;
    }
    $state = paintops_review_ask_state();
    if (($state['state'] ?? '') === 'done') {
        return false;
    }
    if (($state['state'] ?? '') === 'snoozed') {
        $until = strtotime((string) ($state['until'] ?? ''));
        if ($until !== false && $until > (int) current_time('timestamp')) {
            return false;
        }
    }
    return paintops_review_ask_qualifies();
}
}

if (!function_exists('paintops_review_ask_handle_post')) {
/**
 * The two buttons. Returns a notice, or '' when this request did not carry
 * the form. Called before the Checkup scans run so the page that follows
 * already reflects the answer.
 */
function paintops_review_ask_handle_post(): string {
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    $action = isset($_POST['paintops_review_ask_action']) ? sanitize_key(wp_unslash((string) $_POST['paintops_review_ask_action'])) : '';
    if ($action === '') {
        $done = '';
        return $done;
    }
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_review_ask_nonce'] ?? ''))), 'paintops_review_ask')) {
        $done = '<div class="paintops-notice is-error">That request expired. Reload the page and try again.</div>';
        return $done;
    }
    if (!current_user_can('manage_options')) {
        $done = '<div class="paintops-notice is-error">Only an administrator can answer this.</div>';
        return $done;
    }

    $now = current_time('mysql');
    if ($action === 'done') {
        update_option('paintops_review_ask', ['state' => 'done', 'on' => $now], false);
        $done = '<div class="paintops-notice is-success">Thank you. The review card will not show again.</div>';
        return $done;
    }
    if ($action === 'later') {
        $until = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') + 60 * DAY_IN_SECONDS);
        update_option('paintops_review_ask', ['state' => 'snoozed', 'on' => $now, 'until' => $until], false);
        $done = '<div class="paintops-notice is-success">No problem. We will bring this back in about two months.</div>';
        return $done;
    }
    $done = '';
    return $done;
}
}

if (!function_exists('paintops_review_ask_card')) {
/**
 * The card. Empty string whenever it should not show.
 */
function paintops_review_ask_card(): string {
    if (!paintops_review_ask_visible()) {
        return '';
    }
    $urls = paintops_review_ask_urls();
    ob_start();
    ?>
    <div class="cs-financial-box po-review-ask">
        <h3 style="margin-top:0;">Help other painters find PaintClarity</h3>
        <p class="description" style="margin-top:0;">PaintClarity is still new, and honest reviews from contractors who actually use it help other painters decide whether it's worth trying.</p>
        <p class="description">If PaintClarity has been useful to your business, we'd appreciate a review on WordPress.org or Capterra. Share what you like, what could be better, or what you'd like to see next. We're looking for honest feedback, not a particular rating.</p>
        <form method="post" class="po-review-ask-actions">
            <?php paintops_nonce_field('paintops_review_ask', 'paintops_review_ask_nonce'); ?>
            <a class="paintops-btn paintops-btn-primary" href="<?php echo esc_url($urls['review']); ?>" target="_blank" rel="noopener">Leave an honest review</a>
            <?php if (!empty($urls['capterra'])) : ?>
            <a class="paintops-btn paintops-btn-secondary" href="<?php echo esc_url($urls['capterra']); ?>" target="_blank" rel="noopener">Review on Capterra</a>
            <?php endif; ?>
            <button type="submit" name="paintops_review_ask_action" value="done" class="paintops-btn paintops-btn-secondary">I already reviewed</button>
            <button type="submit" name="paintops_review_ask_action" value="later" class="paintops-btn paintops-btn-secondary">Maybe later</button>
        </form>
        <p class="description">Not sure what to write? A few words about how you use PaintClarity or what you'd like to see improved is plenty.</p>
        <p class="description po-review-ask-fine">Reviews are never paid or rewarded. Your experience is what matters.</p>
        <details class="po-review-ask-account">
            <summary>Need a WordPress.org account? It is free and separate from this site's login.</summary>
            <ol>
                <li>Register at <a href="<?php echo esc_url($urls['register']); ?>" target="_blank" rel="noopener">login.wordpress.org/register</a> with a username (lower case letters and numbers) and your email. WordPress.org emails you a link to set a password.</li>
                <li>Come back here and click Leave an honest review, sign in on WordPress.org, and write it.</li>
            </ol>
        </details>
    </div>
    <?php
    return (string) ob_get_clean();
}
}

<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing and filter parameters (which screen/record to show); every state-changing handler verifies a nonce before writing.
/**
 * Included File: Job Manager
 * Description: A custom admin page that displays and manages jobs to schedule.
 * Version: 1.3
 * Author: You
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// Admin permission-error rescue for PaintClarity pages (see the file for why it lives there).
require_once __DIR__ . '/upgrade-routing.php';
global $wpdb;
require_once __DIR__ . '/job-financials-addon.php';
/**
 * Report a DB error without leaking query/schema details to visitors.
 * Full detail goes to the PHP error log; only admins see it on-screen.
 */
function paintops_report_db_error(  string $context = ''  ) : void {
    global $wpdb;
    if ( !$wpdb->last_error ) {
        return;
    }
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( 'PaintClarity DB error' . (( $context ? " ({$context})" : '' )) . ': ' . $wpdb->last_error );
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberately WP_DEBUG-gated diagnostics, silent in production.
    }
    if ( current_user_can( 'manage_options' ) ) {
        echo "<p style='color:red'>DB Error: " . esc_html( $wpdb->last_error ) . "</p>";
    } else {
        echo "<p style='color:red'>Something went wrong loading that data. Please try again.</p>";
    }
}

function paintops_create_link_arrow(
    $size = 24,
    $color = 'currentColor',
    $margin = '7px',
    $marginbottom = '2px'
) {
    // Plain concatenation (no heredoc, per wp.org review guidance); the only
    // dynamic values are the integer size and CSS-token parameters this
    // internal helper is called with.
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '"' . ' viewBox="0 0 24 24" fill="none" stroke="' . $color . '" stroke-width="2"' . ' stroke-linecap="round" stroke-linejoin="round"' . ' style="vertical-align: middle; margin-left: ' . $margin . '; margin-bottom: ' . $marginbottom . ';">' . '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>' . '<polyline points="15 3 21 3 21 9"/>' . '<line x1="10" y1="14" x2="21" y2="3"/>' . '</svg>';
}

/**
 * A small "(i)" hover tooltip next to a label, for a short note that
 * doesn't need a permanent line under the field (see .paintops-tooltip
 * in job-style.php). Used in place of a `<p class="description">` when
 * the note is a one-time clarification rather than something worth
 * always keeping visible.
 */
function paintops_tooltip(  string $text, string $id = '', string $title = ''  ) : string {
    // $id is for the handful of tooltips whose text changes at runtime (the
    // Color Visualizer's mode note), so the script has something to write to
    // rather than the page needing a second tooltip implementation.
    $attr = ( $id !== '' ? ' id="' . esc_attr( $id ) . '"' : '' );
    // The keep-it-on-screen script travels with the tooltip rather than
    // being enqueued per screen, so a tooltip added anywhere later is
    // covered without anyone remembering to wire it up. Once per request.
    static $paintops_tip_js = false;
    if ( !$paintops_tip_js && function_exists( 'paintops_enqueue_script' ) ) {
        $paintops_tip_js = true;
        paintops_enqueue_script( 'tooltip-position' );
    }
    // Optional bold first line (2026-09-20). A tooltip carrying a whole
    // paragraph reads better with a name on it, and it lets a notice that
    // used to be a banner become a tooltip without losing what it was
    // called. Rendered as a block by CSS, so no <br> is needed here.
    $head = ( $title !== '' ? '<strong class="paintops-tooltip-title">' . esc_html( $title ) . '</strong>' : '' );
    return '<span class="paintops-tooltip" tabindex="0">i<span class="paintops-tooltip-text"' . $attr . '>' . $head . esc_html( $text ) . '</span></span>';
}

// Note: this used to be where create_customer_user_if_needed() lived,
// it silently created a real WordPress user account (with login
// credentials) for anyone whose email showed up on a job, with no
// notice or consent. Removed for privacy; see
// paintops_find_or_create_customer() in paintops.php, which now matches
// or creates a plain customer *data record* instead, never an account.
/**
 * Format phone number
 */
function paintops_format_phone_number(  $number, $link  ) {
    // Remove non-digits
    $digits = preg_replace( '/\\D+/', '', $number );
    // Only format if exactly 10 digits
    if ( strlen( $digits ) === 10 ) {
        $formatted = sprintf(
            '(%s) %s-%s',
            substr( $digits, 0, 3 ),
            substr( $digits, 3, 3 ),
            substr( $digits, 6 )
        );
        if ( $link == 1 ) {
            return '<a href="tel:' . $digits . '">' . $formatted . '</a>';
        } else {
            return $formatted;
        }
    }
    // esc_html() here is defense-in-depth: $number is echoed straight
    // back out in this fallback string, so even though callers are
    // expected to pass an already-sanitized value, this guarantees it
    // can never render as raw HTML/script if one doesn't.
    return esc_html( $number ) . ' is not a valid phone number';
}

function paintops_starts_in_days(  string $date  ) : string {
    $target = new DateTime($date, wp_timezone());
    $today = new DateTime("today", wp_timezone());
    $diff = $today->diff( $target );
    $days = (int) $diff->format( "%r%a" );
    // signed number of days
    $absDays = abs( $days );
    $dayWord = ( $absDays === 1 ? "day" : "days" );
    if ( $days > 0 ) {
        return "Starts in {$absDays} {$dayWord}";
    } elseif ( $days === 0 ) {
        return "Starts <b>today</b>";
    } elseif ( $days === 1 ) {
        return "Starts <b>tomorrow</b>";
    } else {
        return "Started {$absDays} {$dayWord} ago";
    }
}

function paintops_get_job_class_name(  $jobClass  ) {
    $jclasses = ( function_exists( 'paintops_job_classifications' ) ? paintops_job_classifications() : [] );
    return $jclasses[(int) $jobClass] ?? 'Unknown';
}

/**
 * Derives the "Quote/Estimate/Bid/Job" label for a job record from its
 * stored jobType/isBid/quote_label columns, using the same precedence as
 * the "Current Status" pills on the job form (see $recordStatus in the
 * save handler below): Job always wins once jobType flips to 2, then
 * Bid, then Estimate, else Quote. Centralized here so this label can't
 * drift out of sync in any one place that shows it, the edit heading,
 * the save confirmation banner, the job list cards, the Financials
 * button, etc., the way it used to (several spots only ever checked
 * jobType and hardcoded everything else to "Quote").
 */
function paintops_job_record_label(  int $jobType, int $isBid, string $quote_label  ) : string {
    // Terminology (Mike 2026-07-22): a record is a REQUEST until it's won
    // (then a Job); Quote/Estimate/Bid is reserved for the DOCUMENT (see
    // paintops_quote_doc_word()). Before this, the record label reused the
    // document words, which made "quote" mean two different things.
    // $isBid/$quote_label stay as parameters so call sites don't change
    // (and so a future per-type record label has what it needs).
    if ( $jobType === 2 ) {
        return 'Job';
    }
    return 'Request';
}

/**
 * The word for the quote DOCUMENT attached to a record, Quote, Estimate,
 * or Bid, regardless of whether the record itself has already been
 * converted to a Job. Labels and subjects that talk about the document
 * (Email X, Text X, View X, "X For ..." email subjects) use this, not
 * paintops_job_record_label(), which says what the RECORD is (Request or
 * Job). One derivation so wording can't drift between screens (Mike
 * 2026-07-22: "Email Quote"/"Quote For ..." read wrong to a contractor
 * sending Estimates or a GC bid).
 */
/**
 * When a request is WON into a real Job (Mark as Won on the job view, or
 * the Job Board's "Mark as Job" move), its quote document is by
 * definition accepted, so stamp the job's current estimate row. Covers
 * the phone-call/handshake win that never touches the online Accept
 * button (Mike 2026-07-22: won+completed jobs showed 0% acceptance).
 * Fills only what a manual win can know, accepted + accepted_date; the
 * typed-name/IP e-signature fields stay exclusive to the online accept.
 * Clears a stale decline the same way a real accept does. No-op when the
 * job has no estimate or it's already accepted.
 */
function paintops_mark_estimate_accepted_on_win(  int $job_id  ) : void {
    global $wpdb;
    $est_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT estimateID FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
    if ( $est_id <= 0 ) {
        return;
    }
    $wpdb->query( $wpdb->prepare(
        "UPDATE %i SET accepted = 1, accepted_date = %s, declined_date = NULL, declined_reason = ''" . " WHERE estID = %d AND accepted != 1",
        paintops_table( 'estimates' ),
        current_time( 'mysql' ),
        $est_id
    ) );
}

/**
 * The mirror of paintops_mark_estimate_accepted_on_win(): when a record
 * is demoted back to a Request or marked Not Won, remove the accepted
 * stamp a manual win put on its estimate, otherwise Request Performance
 * keeps counting it as accepted forever (Mike 2026-07-22: moving Ruth
 * back to a quote + Not Won left the rate at 100%). ONLY clears
 * manual-win stamps (accepted with NO typed name and NO accepted_at):
 * a real customer e-signature acceptance is a legal record and is never
 * silently un-accepted by a status toggle.
 */
function paintops_clear_estimate_win_stamp(  int $job_id  ) : void {
    global $wpdb;
    $est_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT estimateID FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
    if ( $est_id <= 0 ) {
        return;
    }
    $wpdb->query( $wpdb->prepare( "UPDATE %i SET accepted = 0, accepted_date = NULL" . " WHERE estID = %d AND accepted = 1" . " AND (accepted_name IS NULL OR accepted_name = '')" . " AND accepted_at IS NULL", paintops_table( 'estimates' ), $est_id ) );
}

function paintops_quote_doc_word(  int $isBid, string $quote_label  ) : string {
    if ( $isBid === 1 ) {
        return 'Bid';
    }
    if ( $quote_label === 'estimate' ) {
        return 'Estimate';
    }
    return 'Quote';
}

/**
 * The shared document-type label for a record: 'Quote', 'Estimate' or
 * 'Bid'. Pass the job row (and, when there is one, the estimate row).
 * The Bid flag and the Quote/Estimate choice live on the JOB, so a job
 * that changed from Bid to Estimate reads right at once; the estimate
 * row's own isBid copy is only a fallback when the job row lacks it.
 * Everything that names a specific document (customer pages, the
 * estimate screen, emails, cards, notices) goes through here or
 * paintops_quote_doc_word(), so the wording cannot drift.
 * $case: 'title' (Quote), 'lower' (quote).
 */
function paintops_doc_type_label(  $job, $estimate = null, string $case = 'title'  ) : string {
    $isBid = 0;
    if ( is_object( $job ) && isset( $job->isBid ) ) {
        $isBid = (int) $job->isBid;
    } elseif ( is_object( $estimate ) && isset( $estimate->isBid ) ) {
        $isBid = (int) $estimate->isBid;
    }
    $label = ( is_object( $job ) ? (string) ($job->quote_label ?? 'quote') : 'quote' );
    $word = paintops_quote_doc_word( $isBid, $label );
    return ( $case === 'lower' ? strtolower( $word ) : $word );
}

/**
 * A painter marks an active job complete from the field (the worker's
 * Mark Job Complete button, live or queued offline). One-way: only staff
 * can un-complete. Records the completion date and emails the office once.
 * Shared by the live POST (manage-jobs.php ?viewEid= route) and the
 * offline sync endpoint (pwa-timeclock.php), so both do exactly the same.
 *
 * Returns ['status' => 'completed'|'already'|'not_active'|'missing'|'error',
 *          'mail' => bool, 'message' => string].
 */
function paintops_worker_mark_job_complete(  int $job_id  ) : array {
    global $wpdb;
    $completeRow = $wpdb->get_row( $wpdb->prepare( "SELECT id, jobTitle, custFirst, custLast, jobType, completed FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
    if ( !$completeRow ) {
        return [
            'status'  => 'missing',
            'mail'    => false,
            'message' => '',
        ];
    }
    if ( (int) $completeRow->completed === 1 ) {
        return [
            'status'  => 'already',
            'mail'    => false,
            'message' => __( 'This job was already marked complete.', 'paintops' ),
        ];
    }
    if ( (int) $completeRow->jobType !== 2 ) {
        return [
            'status'  => 'not_active',
            'mail'    => false,
            'message' => '',
        ];
    }
    $completionSaved = $wpdb->update(
        paintops_table( 'jobs' ),
        [
            'completed'  => 1,
            'updated_on' => paintops_db_now(),
        ],
        [
            'id' => $job_id,
        ],
        ['%d', '%s'],
        ['%d']
    );
    if ( $completionSaved === false ) {
        return [
            'status'  => 'error',
            'mail'    => false,
            'message' => '',
        ];
    }
    // Record WHEN, not just that (2026-09-16). See
    // paintops_set_job_completion_date() in paintops.php.
    paintops_set_job_completion_date( $job_id, true );
    $completer = wp_get_current_user();
    $completerName = ( function_exists( 'paintops_worker_display_label' ) ? paintops_worker_display_label( (int) $completer->ID ) : '' );
    if ( $completerName === '' ) {
        $completerName = $completer->display_name;
    }
    $ownerProfile = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [
        'email' => '',
    ] );
    $ownerTo = ( !empty( $ownerProfile['email'] ) ? $ownerProfile['email'] : get_option( 'admin_email' ) );
    $completeUrl = paintops_admin_url( [
        'viewEid' => $job_id,
    ] );
    $completionMailAccepted = wp_mail(
        $ownerTo,
        "Job #{$job_id} marked complete by {$completerName}",
        "{$completerName} just marked this job complete from the field.\n\nJob #{$job_id}: {$completeRow->jobTitle}\nCustomer: {$completeRow->custFirst} {$completeRow->custLast}\n\nReview it (and invoice the balance) here: {$completeUrl}",
        ( function_exists( 'paintops_mail_headers' ) ? paintops_mail_headers() : [] )
    );
    $completionMessage = ( $completionMailAccepted ? __( 'The job is marked complete. Your website passed the office email to its email service. We cannot confirm it arrived.', 'paintops' ) : __( 'The job is marked complete, but the office email could not be sent. Please contact the office directly.', 'paintops' ) );
    return [
        'status'  => 'completed',
        'mail'    => (bool) $completionMailAccepted,
        'message' => $completionMessage,
    ];
}

/** The document-type label for a job id ('Quote' when the job is missing). */
function paintops_doc_type_label_for_job(  int $job_id, string $case = 'title'  ) : string {
    global $wpdb;
    $row = ( $job_id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT isBid, quote_label FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) ) : null );
    return paintops_doc_type_label( ( $row ?: null ), null, $case );
}

/**
 * Look up job category display data.
 *
 * Categories used to be a hardcoded if/elseif chain here. They now come
 * from the paintops_job_categories option (editable under PaintClarity >
 * Business), so any business can rename, add, or remove categories
 * without touching code. Existing jobCat IDs stored in the database keep
 * resolving the same way as long as the category with that ID still
 * exists; if it's been deleted, this falls back to "[N]" exactly like
 * the old code did for an unrecognized category.
 */
function paintops_get_category_details(  $jobCat, $opt  ) {
    $categories = ( function_exists( 'paintops_job_categories' ) ? paintops_job_categories() : [] );
    $jobCat = (int) $jobCat;
    $category = $categories[$jobCat] ?? null;
    // FALLBACK IS A WORD, NOT A BRACKETED ID (2026-09-20 painter audit).
    //
    // This returned "[$jobCat]" for any job whose category is missing, and
    // opt 0 feeds the JOB TITLE, so a painter's screen read
    // "Job #1 [0] Kitchen repaint". The same string goes into the More
    // Details table, the quote PDF headline (opt 1) and the customer email
    // phrase (opt 3), so a deleted category could print a debug-looking
    // token in front of a customer. A category goes missing two ways: a job
    // saved before categories existed (jobCat 0), or a category deleted in
    // Settings while jobs still point at it.
    //
    // "Uncategorized" is deliberately plain: it reads as a real state, and
    // it sorts and searches like a word instead of punctuation. Do not put
    // the id back; if the id is ever needed for support, log it, do not
    // print it on a customer document.
    $jobCatName = ( isset( $category['name'] ) && trim( (string) $category['name'] ) !== '' ? (string) $category['name'] : (( function_exists( 'paintops_uncategorized_label' ) ? paintops_uncategorized_label() : 'Uncategorized' )) );
    $ourStandards = $category['standards'] ?? '';
    $jobCatN1 = ( !empty( $category['email_phrase'] ) ? $category['email_phrase'] : null );
    // Category name. Used in PDF and Calendar
    if ( $opt == 0 ) {
        return $jobCatName;
    } elseif ( $opt == 1 ) {
        $jobCatName = "{$jobCatName} Quote";
        return $jobCatName;
    } elseif ( $opt == 2 ) {
        return $ourStandards;
    } elseif ( $opt == 3 ) {
        if ( !isset( $jobCatN1 ) ) {
            $jobCatN1 = strtolower( $jobCatName );
        }
        return $jobCatN1;
    }
}

/**
 * Consistent top navigation shown across every view in the app,
 * Jobs, Customers, Profits, Calendar, Resources, instead of each
 * sub-view showing only a bare "Return to Main Page" link with no way
 * to jump straight to another section.
 *
 * There's no separate "New Request" tile: creating one is a
 * prominent "+ New Request" button at the top of the Jobs list
 * itself (same pattern as "+ New Customer" on the Customers page), so
 * $active still accepts 'newJob' here purely to keep the Jobs tile
 * highlighted while that form is open.
 *
 * $active names which tile (if any) represents the page currently being
 * rendered ('dashboard', 'newJob', 'customers', 'profits', 'calendar',
 * 'resources'), so that tile can be highlighted while the rest stay the
 * same neutral color.
 */
/**
 * Inline SVG cargo-van icon for the Vehicle menu items (2026-07-19,
 * Mike's ask: "not too many cars in painting"). Dashicons has no
 * truck/van glyph, so this is drawn in currentColor at the caller's
 * size, matching how the pipeline view icon is done. Box profile with a
 * windshield notch + two wheels, reads as a work van at 20-24px.
 */
function paintops_van_icon(  int $size = 24, string $extra_style = ''  ) : string {
    $s = (int) $size;
    return '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="flex:0 0 auto;vertical-align:middle;' . esc_attr( $extra_style ) . '">' . '<path d="M2 7.5C2 6.7 2.7 6 3.5 6H14v9.5H2V7.5Z" fill="currentColor" opacity="0.9"/>' . '<path d="M14 8h3.6c.5 0 .9.2 1.2.6l2.7 3.3c.3.4.5.9.5 1.4v2.2h-8V8Z" fill="currentColor" opacity="0.55"/>' . '<path d="M15.5 9.5h2l1.9 2.5h-3.9V9.5Z" fill="#fff" opacity="0.85"/>' . '<circle cx="7" cy="16.5" r="1.9" fill="currentColor"/>' . '<circle cx="17.5" cy="16.5" r="1.9" fill="currentColor"/>' . '<circle cx="7" cy="16.5" r="0.8" fill="#fff" opacity="0.8"/>' . '<circle cx="17.5" cy="16.5" r="0.8" fill="#fff" opacity="0.8"/>' . '</svg>';
}

/**
 * One standardized screen title (2026-07-19, Mike's consistency pass):
 * every app screen renders its name through this, same element (h2, per
 * Mike, NOT h1, which also keeps these clear of the theme-title H1
 * hider in paintops.php), same class, same themed styling
 * (.po-screen-title in job-style.php). Text is escaped here; pass plain
 * text.
 *
 * $context (2026-09-13 visual pass) is an optional one-line factual
 * summary rendered under the title inside the same .po-page-head block,
 * e.g. "6 customers" or "2026  ·  9 jobs". Build it with
 * paintops_screen_context() and ONLY from data the screen has already
 * loaded; it is a label for what is on the page, never a new query.
 */
/**
 * Sanitize a $_FILES entry at intake. tmp_name is left as-is on purpose:
 * it is a server-generated path that wp_handle_upload() verifies with
 * is_uploaded_file() before anything touches it.
 */
function paintops_sanitize_upload(  $file  ) : ?array {
    if ( !is_array( $file ) ) {
        return null;
    }
    return [
        'name'     => sanitize_file_name( (string) ($file['name'] ?? '') ),
        'type'     => sanitize_mime_type( (string) ($file['type'] ?? '') ),
        'tmp_name' => (string) ($file['tmp_name'] ?? ''),
        'error'    => (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE),
        'size'     => (int) ($file['size'] ?? 0),
    ];
}

/**
 * Escape-at-echo for app-built HTML: wp_kses with an allow-list covering
 * the form controls and app chrome the PaintClarity builders emit. Dynamic
 * values are escaped where they are assembled; this output pass enforces
 * safe structure at the echo site (no stray tags, filtered URLs/CSS).
 */
function paintops_kses_allowed_html() : array {
    static $allowed = null;
    if ( null !== $allowed ) {
        return $allowed;
    }
    $allowed = wp_kses_allowed_html( 'post' );
    $globals = [
        'id'                    => true,
        'class'                 => true,
        'style'                 => true,
        'title'                 => true,
        'tabindex'              => true,
        'role'                  => true,
        'hidden'                => true,
        'lang'                  => true,
        'translate'             => true,
        'dir'                   => true,
        'draggable'             => true,
        'data-*'                => true,
        'aria-activedescendant' => true,
        'aria-atomic'           => true,
        'aria-autocomplete'     => true,
        'aria-busy'             => true,
        'aria-checked'          => true,
        'aria-controls'         => true,
        'aria-current'          => true,
        'aria-describedby'      => true,
        'aria-details'          => true,
        'aria-disabled'         => true,
        'aria-expanded'         => true,
        'aria-haspopup'         => true,
        'aria-hidden'           => true,
        'aria-invalid'          => true,
        'aria-keyshortcuts'     => true,
        'aria-label'            => true,
        'aria-labelledby'       => true,
        'aria-level'            => true,
        'aria-live'             => true,
        'aria-modal'            => true,
        'aria-multiselectable'  => true,
        'aria-orientation'      => true,
        'aria-owns'             => true,
        'aria-placeholder'      => true,
        'aria-posinset'         => true,
        'aria-pressed'          => true,
        'aria-readonly'         => true,
        'aria-relevant'         => true,
        'aria-required'         => true,
        'aria-roledescription'  => true,
        'aria-selected'         => true,
        'aria-setsize'          => true,
        'aria-sort'             => true,
        'aria-valuemax'         => true,
        'aria-valuemin'         => true,
        'aria-valuenow'         => true,
        'aria-valuetext'        => true,
        'onclick'               => true,
        'onchange'              => true,
        'onsubmit'              => true,
        'oninput'               => true,
        'onmouseover'           => true,
        'onkeyup'               => true,
    ];
    $extra = [
        'form'     => [
            'action'         => true,
            'method'         => true,
            'enctype'        => true,
            'target'         => true,
            'novalidate'     => true,
            'name'           => true,
            'accept-charset' => true,
            'autocomplete'   => true,
        ],
        'input'    => [
            'type'           => true,
            'name'           => true,
            'value'          => true,
            'placeholder'    => true,
            'checked'        => true,
            'required'       => true,
            'min'            => true,
            'max'            => true,
            'step'           => true,
            'minlength'      => true,
            'maxlength'      => true,
            'pattern'        => true,
            'readonly'       => true,
            'disabled'       => true,
            'autocomplete'   => true,
            'autocapitalize' => true,
            'autofocus'      => true,
            'inputmode'      => true,
            'accept'         => true,
            'capture'        => true,
            'multiple'       => true,
            'size'           => true,
            'list'           => true,
            'form'           => true,
        ],
        'select'   => [
            'name'         => true,
            'multiple'     => true,
            'size'         => true,
            'required'     => true,
            'disabled'     => true,
            'form'         => true,
            'autocomplete' => true,
        ],
        'option'   => [
            'value'    => true,
            'selected' => true,
            'disabled' => true,
            'label'    => true,
        ],
        'optgroup' => [
            'label'    => true,
            'disabled' => true,
        ],
        'textarea' => [
            'name'         => true,
            'rows'         => true,
            'cols'         => true,
            'placeholder'  => true,
            'required'     => true,
            'maxlength'    => true,
            'readonly'     => true,
            'disabled'     => true,
            'form'         => true,
            'wrap'         => true,
            'autocomplete' => true,
        ],
        'button'   => [
            'type'       => true,
            'name'       => true,
            'value'      => true,
            'disabled'   => true,
            'form'       => true,
            'formaction' => true,
            'formtarget' => true,
        ],
        'label'    => [
            'for' => true,
        ],
        'fieldset' => [
            'name'     => true,
            'disabled' => true,
            'form'     => true,
        ],
        'legend'   => [],
        'datalist' => [],
        'progress' => [
            'value' => true,
            'max'   => true,
        ],
        'meter'    => [
            'value'   => true,
            'min'     => true,
            'max'     => true,
            'low'     => true,
            'high'    => true,
            'optimum' => true,
        ],
        'canvas'   => [
            'width'  => true,
            'height' => true,
        ],
        'details'  => [
            'open' => true,
        ],
        'summary'  => [],
        'dialog'   => [
            'open' => true,
        ],
        'iframe'   => [
            'src'             => true,
            'width'           => true,
            'height'          => true,
            'frameborder'     => true,
            'allow'           => true,
            'allowfullscreen' => true,
            'loading'         => true,
            'referrerpolicy'  => true,
            'sandbox'         => true,
        ],
        'svg'      => [
            'xmlns'               => true,
            'viewbox'             => true,
            'width'               => true,
            'height'              => true,
            'fill'                => true,
            'stroke'              => true,
            'stroke-width'        => true,
            'stroke-linecap'      => true,
            'stroke-linejoin'     => true,
            'preserveaspectratio' => true,
            'focusable'           => true,
            'opacity'             => true,
        ],
        'path'     => [
            'd'               => true,
            'fill'            => true,
            'stroke'          => true,
            'stroke-width'    => true,
            'stroke-linecap'  => true,
            'stroke-linejoin' => true,
            'fill-rule'       => true,
            'clip-rule'       => true,
            'opacity'         => true,
        ],
        'g'        => [
            'fill'      => true,
            'stroke'    => true,
            'transform' => true,
            'opacity'   => true,
        ],
        'circle'   => [
            'cx'           => true,
            'cy'           => true,
            'r'            => true,
            'fill'         => true,
            'stroke'       => true,
            'stroke-width' => true,
            'opacity'      => true,
        ],
        'rect'     => [
            'x'      => true,
            'y'      => true,
            'width'  => true,
            'height' => true,
            'rx'     => true,
            'ry'     => true,
            'fill'   => true,
            'stroke' => true,
        ],
        'line'     => [
            'x1'             => true,
            'y1'             => true,
            'x2'             => true,
            'y2'             => true,
            'stroke'         => true,
            'stroke-width'   => true,
            'stroke-linecap' => true,
        ],
        'polyline' => [
            'points'       => true,
            'fill'         => true,
            'stroke'       => true,
            'stroke-width' => true,
        ],
        'polygon'  => [
            'points' => true,
            'fill'   => true,
            'stroke' => true,
        ],
    ];
    foreach ( $extra as $tag => $attrs ) {
        $allowed[$tag] = ( isset( $allowed[$tag] ) ? array_merge( $allowed[$tag], $attrs ) : $attrs );
    }
    foreach ( $allowed as $tag => $attrs ) {
        $allowed[$tag] = array_merge( ( is_array( $attrs ) ? $attrs : [] ), $globals );
    }
    // img extras the photo tools use.
    if ( isset( $allowed['img'] ) ) {
        $allowed['img'] = array_merge( $allowed['img'], [
            'srcset'   => true,
            'sizes'    => true,
            'loading'  => true,
            'decoding' => true,
        ] );
    }
    if ( isset( $allowed['a'] ) ) {
        $allowed['a'] = array_merge( $allowed['a'], [
            'download' => true,
            'target'   => true,
            'rel'      => true,
        ] );
    }
    return $allowed;
}

/**
 * wp_nonce_field() with a unique element id.
 *
 * wp_nonce_field() sets the hidden input's id to the nonce NAME, so any page
 * that renders the same nonce in more than one form repeats that id. That is
 * invalid HTML and it makes getElementById() and label[for] ambiguous. This
 * wrapper leaves the name alone, so every existing $_POST verification keeps
 * working unchanged, and only disambiguates the id: the first render on a
 * page keeps the original id, later ones get "name-2", "name-3" and so on.
 *
 * Use this instead of wp_nonce_field() anywhere a nonce can render more than
 * once on a single request.
 */
function paintops_nonce_field(
    string $action,
    string $name = '_wpnonce',
    bool $referer = true,
    bool $echo = true
) : string {
    static $seen = [];
    $seen[$name] = ($seen[$name] ?? 0) + 1;
    $html = wp_nonce_field(
        $action,
        $name,
        $referer,
        false
    );
    if ( $seen[$name] > 1 ) {
        $html = preg_replace(
            '/ id="' . preg_quote( $name, '/' ) . '"/',
            ' id="' . esc_attr( $name . '-' . $seen[$name] ) . '"',
            $html,
            1
        );
    }
    if ( $echo ) {
        echo wp_kses( $html, paintops_kses_allowed_html(), paintops_kses_protocols() );
    }
    return $html;
}

/** CSS properties the app uses beyond core's safecss defaults. */
function paintops_kses_style_props(  array $props  ) : array {
    return array_merge( $props, [
        'cursor',
        'gap',
        'row-gap',
        'column-gap',
        'position',
        'top',
        'right',
        'bottom',
        'left',
        'z-index',
        'transform',
        'transition',
        'object-fit',
        'overflow',
        'overflow-x',
        'overflow-y',
        'box-shadow',
        'outline',
        'white-space',
        'pointer-events',
        'opacity',
        'visibility',
        'resize',
        'word-break',
        'overflow-wrap',
        'box-sizing',
        'flex-flow',
        'inset',
        'appearance',
        'line-break',
        'text-transform',
        'letter-spacing',
        'flex-wrap',
        'align-self',
        'justify-self',
        'place-items',
        'text-overflow',
        '-webkit-line-clamp',
        '-webkit-box-orient',
        // display/grid/list-style are not in WP core's safe_style_css
        // allow-list, so inline display:block/flex/grid/none (and
        // display:-webkit-box line-clamping) were silently stripped by
        // wp_kses, collapsing any kses-filtered markup that relied on them
        // (e.g. the painter "My Jobs" cards). Allow them here; none is an
        // XSS vector.
        'display',
        'grid',
        'list-style',
    ] );
}

/**
 * Allowed URL protocols for app HTML: core's list lacks sms: (Text
 * Customer / Text Quote links) and webcal: (the calendar subscribe
 * link); without them wp_kses strips those hrefs entirely.
 */
function paintops_kses_protocols() : array {
    return array_merge( wp_allowed_protocols(), ['sms', 'webcal'] );
}

// The extended CSS-property list applies whenever kses filters our
// markup. Registered globally (the properties are all benign layout
// props) so the literal wp_kses(...) calls at every echo site, which
// Plugin Check recognizes as escaping, get the same treatment the old
// wp_kses(, paintops_kses_allowed_html(), paintops_kses_protocols()) wrapper scoped per call.
add_filter( 'safe_style_css', 'paintops_kses_style_props' );
/**
 * Escape-late helper kept for internal callers; echo sites now call
 * wp_kses($html, paintops_kses_allowed_html(), paintops_kses_protocols())
 * literally so scanners recognize the escaping function by name.
 */
function paintops_kses(  string $html  ) : string {
    return wp_kses( $html, paintops_kses_allowed_html(), paintops_kses_protocols() );
}

function paintops_screen_title(  string $title, string $context = '', string $lead = ''  ) : string {
    $tag = paintops_screen_title_tag();
    $html = '<div class="po-page-head"><' . $tag . ' class="po-screen-title">' . esc_html( $title ) . '</' . $tag . '>';
    if ( $context !== '' ) {
        $html .= '<p class="po-page-context notranslate" translate="no">' . esc_html( $context ) . '</p>';
    }
    // The one-line "what this screen is for" (ease-of-use pass, 1.2.084):
    // $lead names the screen, or '' to look it up from the title; 'none'
    // keeps a screen without one on purpose.
    if ( $lead !== 'none' ) {
        $html .= paintops_screen_lead( ( $lead !== '' ? $lead : paintops_screen_lead_key_for_title( $title ) ) );
    }
    return $html . '</div>' . paintops_oversized_post_notice();
}

/**
 * One plain sentence under each screen title, for the painter who has
 * never seen the app before (Mike 2026-10-26, the ease-of-use audit: 23 of
 * the 24 owner screens opened on a title and then content). Keyed by
 * screen; the office screens are English (Phase 2), the painter screens
 * are wrapped for Spanish.
 */
function paintops_screen_leads() : array {
    return [
        'jobs'         => 'Every request, quote and job, newest first. Tap a job to open it.',
        'calendar'     => 'Who is working where, day by day. Tap a day to add a job or time off.',
        'customers'    => 'Everyone you have quoted or worked for. Tap a name for their details and jobs.',
        'leads'        => 'Requests from the quote form on your website. Convert one to start the job.',
        'profits'      => 'What each job and the whole business earned, after costs and hours.',
        'expenses'     => 'Every receipt and bill, by month, job and supplier.',
        'business'     => 'Your year in numbers: income, costs, who still owes you, and the reports for your accountant. Pick the tax year at the top.',
        'vehicle'      => __( 'Miles and vehicle costs for taxes. Log a trip or a gas receipt.', 'paintops' ),
        'rates'        => 'How much your crews finish per day, measured from past jobs, to price the next one.',
        'visualizer'   => 'Show a customer their house or room in a new color, from a photo.',
        'notes'        => 'Reminders and notes for the office that do not belong to one job.',
        'resources'    => __( 'Links and videos the office keeps for the crew.', 'paintops' ),
        'help'         => __( 'The walkthrough, the Help Center and what is still unset.', 'paintops' ),
        'newjob'       => 'Start a request, quote or job. Only the starred fields are required; everything else can wait.',
        'edit'         => 'Change the details of this job. The starred fields are required.',
        'job'          => __( 'The work, the schedule, the crew and everything filed under this job.', 'paintops' ),
        'photos'       => __( 'Before and after photos and notes for this job, for the office and the customer.', 'paintops' ),
        'expense'      => __( 'Log what you bought for this job and attach the receipt.', 'paintops' ),
        'receipt'      => __( 'Log what you bought and attach the receipt; the chooser files it under the right job.', 'paintops' ),
        'hours'        => __( 'Time logged on this job from the Time Clock.', 'paintops' ),
        'payments'     => 'What the customer has paid on this job and what is still due.',
        'financials'   => 'Costs, hours and profit for this job, against the quote.',
        'pulse'        => 'Where this job stands: quote, schedule, money and photos on one screen.',
        'comms'        => __( 'Every call, text and email about this job, in one list.', 'paintops' ),
        'comms_worker' => __( 'Call or text the customer or the office from here, and note the contact so the office knows.', 'paintops' ),
        'myjobs'       => __( 'Your jobs, soonest first. Tap one to check in, add photos or file a receipt.', 'paintops' ),
        'timeoff'      => __( 'Days people are away, blocked out on the calendar.', 'paintops' ),
    ];
}

/**
 * A "?" beside a section heading that opens the section's help inline
 * (Mike 2026-10-28: "remove the help text above the sections and put the
 * text in a help icon ... Compatible with a mouse or mobile click"). The
 * paragraphs that used to sit under the heading took the first screen of
 * every page before a straightforward task could start; now they are one
 * tap away and out of the way. One icon per section: where two paragraphs
 * sat together they share a panel.
 *
 * paintops_help_icon($key) prints the button, beside the heading (inside a
 * <summary> is fine: the script stops the click from toggling the section
 * and opens it instead when it is closed). paintops_help_panel($key, $html)
 * prints the panel wherever in the section it should open: a block that
 * pushes the content down, never a floating tooltip, so a phone cannot
 * clip it. A tap or click opens it, a second one or Escape closes it,
 * opening one closes any other. The script prints once per page.
 */
function paintops_help_icon(  string $key, string $label = ''  ) : string {
    static $wired = false;
    if ( !$wired ) {
        $wired = true;
        if ( function_exists( 'paintops_add_inline_script' ) ) {
            paintops_add_inline_script( '(function(){if(window.paintopsHelpWired){return;}window.paintopsHelpWired=true;function panel(b){var id=b.getAttribute("aria-controls");return id?document.getElementById(id):null;}function set(b,open){var p=panel(b);if(!p){return;}p.hidden=!open;b.setAttribute("aria-expanded",open?"true":"false");if(open){var d=p.closest("details");if(d&&!d.open){d.open=true;}}}function closeAll(except){Array.prototype.forEach.call(document.querySelectorAll(".po-help-btn[aria-expanded=true]"),function(b){if(b!==except){set(b,false);}});}document.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest(".po-help-btn"):null;if(!b){return;}e.preventDefault();e.stopPropagation();var open=b.getAttribute("aria-expanded")!=="true";closeAll(b);set(b,open);});document.addEventListener("keydown",function(e){if(e.key==="Escape"){closeAll(null);}});})();' );
        }
    }
    $label = ( $label !== '' ? $label : __( 'Help', 'paintops' ) );
    // An outlined circle with a question mark, in a soft grey (Mike 2026-10-28:
    // "A circle help icon would be nice ... Not too dark please").
    return '<button type="button" class="po-help-btn" aria-expanded="false" aria-controls="po-help-' . esc_attr( $key ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">' . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M9.3 9.6a2.7 2.7 0 1 1 3.9 2.4c-.8.45-1.2.95-1.2 1.9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="17" r="1.15" fill="currentColor"/></svg></button>';
}

/**
 * The panel a help icon opens. $html is paragraphs (kses'd); hidden until
 * the icon is tapped.
 */
function paintops_help_panel(  string $key, string $html  ) : string {
    return '<div class="po-help-pop" id="po-help-' . esc_attr( $key ) . '" hidden>' . wp_kses( $html, paintops_kses_allowed_html(), paintops_kses_protocols() ) . '</div>';
}

/**
 * The lead for a screen, as a paragraph, or '' when the screen has none.
 */
function paintops_screen_lead(  string $key  ) : string {
    if ( $key === '' ) {
        return '';
    }
    $leads = paintops_screen_leads();
    if ( empty( $leads[$key] ) ) {
        return '';
    }
    return '<p class="po-screen-lead">' . esc_html( $leads[$key] ) . '</p>';
}

/**
 * Which lead a title gets: the exact titles the screens pass to
 * paintops_screen_title(), in English or in the painter's language, plus the
 * three sub-page titles that start with a job number ("Notes for Job #13
 * ..."), matched on the translated prefix.
 */
function paintops_screen_lead_key_for_title(  string $title  ) : string {
    $exact = [
        'Jobs'                  => 'jobs',
        'Calendar'              => 'calendar',
        'Customers'             => 'customers',
        'Quote Requests'        => 'leads',
        'Profits'               => 'profits',
        'Expenses'              => 'expenses',
        'Business'              => 'business',
        'Vehicle Log'           => 'vehicle',
        'Production Rates'      => 'rates',
        'Color Visualizer'      => 'visualizer',
        'Colour Visualizer'     => 'visualizer',
        'Business Notes'        => 'notes',
        'Resources'             => 'resources',
        'Help'                  => 'help',
        'File a Receipt'        => 'receipt',
        'Hours'                 => 'hours',
        'Payments'              => 'payments',
        'Communication History' => 'comms',
        'Time Off'              => 'timeoff',
    ];
    foreach ( $exact as $en => $key ) {
        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- the English title doubles as the lookup key
        if ( $title === $en || $title === __( $en, 'paintops' ) ) {
            return $key;
        }
    }
    $prefixes = [
        'Job Pulse' => 'pulse',
    ];
    foreach ( $prefixes as $fmt => $key ) {
        $cut = strpos( $fmt, '%' );
        $prefix = ( $cut === false ? $fmt : substr( $fmt, 0, $cut ) );
        if ( $prefix !== '' && strpos( $title, $prefix ) === 0 ) {
            return $key;
        }
    }
    return '';
}

/**
 * Join the parts of a screen's context line (2026-09-13 visual pass).
 *
 * The context line is the short factual sentence under a screen title,
 * "6 customers", "2026 &middot; 9 jobs". It is only ever built from data the
 * page has ALREADY loaded for its own rendering: nothing here queries, and
 * nothing here is estimated. Empty parts drop out, so a caller can pass a
 * value that may not exist without guarding each one.
 */
function paintops_screen_context(  array $parts  ) : string {
    $clean = array_values( array_filter( array_map( static function ( $p ) {
        return trim( (string) $p );
    }, $parts ), static function ( $p ) {
        return $p !== '';
    } ) );
    return implode( '  ·  ', $clean );
}

/**
 * Heading level for a screen title: h1 or h2 (2026-09-13 audit, B4).
 *
 * These were made h2 in July so they would not collide with the THEME's
 * <h1> on the app page. That reasoning only holds in the classic layout,
 * where the theme still renders its header. In the sidebar shell, which
 * has been the default for every install since 1.0.281, and in
 * header/footer-off mode, the plugin renders the entire document itself
 * (see paintops_render_app_canvas_if_hidden() in paintops.php) and there
 * is no theme <h1> at all, so the app's own pages were shipping with no
 * top-level heading. Both of those modes set $GLOBALS['paintops_canvas
 * _active'], which is exactly the "the plugin owns this document"
 * signal, so key off it: h1 where the plugin owns the page, h2 where the
 * theme still provides one. .po-screen-title styles both identically, so
 * nothing moves on screen either way.
 */
function paintops_screen_title_tag() : string {
    return ( !empty( $GLOBALS['paintops_canvas_active'] ) ? 'h1' : 'h2' );
}

/**
 * Per-user "show excluded jobs in the dashboards" preference (Mike
 * 2026-09-10). Jobs flagged "exclude from reports" (Edit Job) are normally
 * kept out of the Profits and Business DASHBOARD stats; a viewer can flip
 * this on, saved per user, to fold them back into what they see. It NEVER
 * affects the accountant sheet / Business Financial Report, that always
 * excludes flagged jobs (Mike's explicit rule).
 */
function paintops_show_excluded_jobs() : bool {
    if ( !function_exists( 'get_current_user_id' ) ) {
        return false;
    }
    $uid = get_current_user_id();
    if ( $uid <= 0 ) {
        return false;
    }
    return get_user_meta( $uid, 'paintops_show_excluded_jobs', true ) === '1';
}

/**
 * SQL fragment that keeps flagged jobs OUT of a dashboard query, honoring the
 * per-user toggle above: returns '' when the user has chosen to show them.
 * $col is the exclude_from_reports column reference (add the table alias when
 * the query joins, e.g. 'j.exclude_from_reports'). The fragment is a fixed
 * literal (never request input), safe to concatenate into a query string.
 */
function paintops_exclude_jobs_clause(  string $col = 'exclude_from_reports', string $bool = 'AND'  ) : string {
    if ( paintops_show_excluded_jobs() ) {
        return '';
    }
    return ' ' . $bool . ' (' . $col . ' IS NULL OR ' . $col . ' != 1)';
}

/**
 * Save the show-excluded toggle when its little form is submitted. Called at
 * the top of the Profits and Business renderers, before any stat is read.
 */
function paintops_handle_show_excluded_toggle() : void {
    if ( !isset( $_POST['paintops_show_excluded_submit'] ) ) {
        return;
    }
    if ( !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
        return;
    }
    if ( !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_show_excluded_nonce'] ?? '' ) ), 'paintops_show_excluded' ) ) {
        return;
    }
    $val = ( !empty( $_POST['paintops_show_excluded_jobs'] ) ? '1' : '0' );
    update_user_meta( get_current_user_id(), 'paintops_show_excluded_jobs', $val );
}

/**
 * The show-excluded toggle control for the Profits / Business pages: a
 * per-user checkbox that auto-submits. Reassures that the accountant sheet is
 * never affected.
 */
function paintops_render_show_excluded_toggle() : string {
    if ( !function_exists( 'paintops_user_can_view_financials' ) || !paintops_user_can_view_financials() ) {
        return '';
    }
    $on = paintops_show_excluded_jobs();
    ob_start();
    ?>
    <form method="post" class="po-excl-toggle">
        <?php 
    paintops_nonce_field( 'paintops_show_excluded', 'paintops_show_excluded_nonce' );
    ?>
        <input type="hidden" name="paintops_show_excluded_submit" value="1">
        <label class="po-excl-label">
            <input type="checkbox" name="paintops_show_excluded_jobs" value="1" onchange="this.form.submit()"<?php 
    checked( $on );
    ?>>
            <span>Include jobs marked &ldquo;exclude from reports&rdquo; in these stats</span>
        </label>
        <span class="po-excl-note">Only changes what you see here. Your accountant sheet never includes these jobs.</span>
    </form>
    <?php 
    return (string) ob_get_clean();
}

function paintops_render_app_nav(  string $active = ''  ) : string {
    // Financials (Profits, worker profit-per-hour rankings, a job's own
    // expenses) are Administrator-only, see paintops_user_can_view_financials().
    // Non-admin staff (Editors, Contributors, Painters/Helpers who somehow
    // reach this) never even see the button, rather than seeing it and
    // hitting a permission wall after clicking.
    $can_view_financials = function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
    // Premium-build presence: the wp.org free build ships none of the Pro
    // pages (Profits, Vehicle, Business), so their nav items are simply
    // absent there. On a premium build without an active license the items
    // show with a small Pro marker plus an Upgrade link.
    $pro_present = function_exists( 'paintops_pro_code_present' );
    // Only a paid build can be unlicensed; stripped from Free (backlog 4).
    $pro_unlicensed = false;
    // FREE BUILD (2026-09-14): the Pro pages are not shipped at all, so the
    // nav used to hide them and a free user never learned the product had
    // financials in it. They now show, badged, pointing at a page that
    // explains the feature and offers the upgrade.
    //
    // WP.ORG POSITION, so the next person does not have to re-derive it:
    // guideline 5 forbids shipping functionality that is "restricted or
    // locked, only to be made available by payment or upgrade" (the free
    // build ships NONE of the Pro code, so nothing here is locked, it is
    // absent) and then says plainly that "attempting to upsell the user on
    // ad-hoc products and features IS acceptable, provided it falls within
    // bounds of guideline 11." Guideline 11 wants prompts "limited in scope
    // and used sparingly, be that contextually or only on the plugin's
    // setting page." These markers live only on PaintClarity's own page,
    // never in the wider dashboard, and are static text rather than a
    // notice, an alert or anything dismissible. Filterable so it can be
    // switched off without a code change if a reviewer reads it otherwise.
    // Only offer the upgrade to someone who can actually take it. A
    // Painter/Helper passes paintops_user_can_use_vehicle_log() (the worker
    // role is enough) and can pass paintops_user_can_view_financials() when
    // individually opted in, so without this they were shown badged Pro
    // items whose Upgrade button lands on a Freemius pricing page their
    // account cannot open. Advertising to people who cannot buy is the
    // weakest form of this feature and the one a wp.org reviewer would
    // object to. (2026-09-15 audit, raised independently by both passes.)
    $pro_teaser = !$pro_present && current_user_can( 'manage_options' ) && (bool) apply_filters( 'paintops_show_pro_teasers', true );
    $pro_nav_show = $pro_present || $pro_teaser;
    $profits_badge = ( $pro_unlicensed || $pro_teaser ? ' <span class="pro-badge">Pro</span>' : '' );
    $upgrade_url = ( $pro_unlicensed && function_exists( 'paintops_upgrade_url' ) ? esc_url( paintops_upgrade_url() ) : '' );
    // Role-aware items (2026-07-19): the nav only shows what the CURRENT
    // USER can actually open. Before this, a default worker saw Calendar/
    // Customers/etc., all of which bounced them to their My Jobs home,
    // links that LOOK like features but never work read as broken. Staff
    // see everything (as before); workers see Jobs (= their My Jobs home),
    // New Request only with the create permission, and a More menu of
    // My Hours + Vehicle (permission-gated). Financials gating unchanged.
    $is_staff_nav = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
    $can_new_nav = $is_staff_nav || function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job();
    $can_vehicle_nav = ($is_staff_nav || function_exists( 'paintops_user_can_use_vehicle_log' ) && paintops_user_can_use_vehicle_log()) && $pro_nav_show;
    // All items share one inactive (muted) color; whichever one matches
    // the page you're currently on gets the accent color instead, so it's
    // obvious at a glance where you are. Same classes desktop + mobile.
    $is_dashboard = ( $active === 'dashboard' ? ' is-active' : '' );
    $is_new = ( $active === 'newJob' ? ' is-active' : '' );
    $is_customers = ( $active === 'customers' ? ' is-active' : '' );
    $is_leads = ( $active === 'leads' ? ' is-active' : '' );
    $is_profits = ( $active === 'profits' ? ' is-active' : '' );
    $is_prod_rates = ( $active === 'prodRates' ? ' is-active' : '' );
    $is_calendar = ( $active === 'calendar' ? ' is-active' : '' );
    $is_resources = ( $active === 'resources' ? ' is-active' : '' );
    $is_vehicle = ( $active === 'vehicle' ? ' is-active' : '' );
    $is_business = ( $active === 'business' ? ' is-active' : '' );
    $is_expenses = ( $active === 'expenses' ? ' is-active' : '' );
    $is_visualizer = ( $active === 'visualizer' ? ' is-active' : '' );
    $is_notes = ( $active === 'notes' ? ' is-active' : '' );
    $is_checkup = ( $active === 'checkup' ? ' is-active' : '' );
    // Vehicle/Resources/Business are used less often than Jobs/Calendar/
    // Customers/Profits, so on desktop they live under one "More"
    // dropdown at the bar's right end, keeps the bar from growing every
    // time a new section gets added (this is also where Pipeline or Time
    // Off could go later). The More button itself still picks up the
    // accent when you're on one of its pages, but the panel always
    // starts collapsed, staying open after navigating there just adds
    // clutter once you've already arrived.
    $desktop_more_active = $is_vehicle !== '' || $is_resources !== '' || $is_business !== '' || $is_expenses !== '' || $is_visualizer !== '' || $is_notes !== '' || $is_prod_rates !== '';
    $is_more = ( $desktop_more_active ? ' is-active' : '' );
    // Dashicons ships with WordPress core (wp-includes/css/dashicons.min.css)
    // so the nav icons work with zero external dependency, no CDN font to
    // fail to load, no extra request beyond what WordPress already serves.
    wp_enqueue_style( 'dashicons' );
    // One unified app-bar navigation (2026-07-19, Mike's call): the retired
    // Pills / Plain Tabs styles are gone, and the mobile bottom bar's design
    // language now also drives a TOP app bar on large screens, so phone and
    // desktop share the same icons, labels, grouping, and accent treatment.
    // Desktop (>=783px): a horizontal bar with the common destinations
    // inline (Jobs, a raised accent "+" New Request, Calendar, Customers,
    // Profits) and a right-aligned More dropdown for the long tail
    // (Vehicle, Resources, Business, Upgrade), same groups as the phone
    // sheet. Mobile (<=782px): the fixed bottom bar + sheet, unchanged.
    // Sticky (Settings > Appearance) pins the desktop bar while scrolling.
    $navSticky = function_exists( 'paintops_nav_sticky' ) && paintops_nav_sticky();
    // Unified app bar CSS (desktop top bar + mobile bottom bar/sheet):
    // the static rules load from assets/css/app-nav.css through the styles
    // API. (The old inline block here also carried a stray </style> closer
    // for the since-retired "job-style.php leaves its stylesheet open"
    // convention; the design system is an enqueued asset now, see
    // paintops_enqueue_app_style(), so no closer is needed.)
    paintops_enqueue_style( 'app-nav' );
    if ( $navSticky ) {
        // position:sticky is silently defeated by ANY ancestor with a
        // clipping overflow (overflow:hidden/auto/scroll). The Neve theme
        // (and many others) wraps the whole page in a div.wrapper set to
        // overflow:hidden, that becomes the sticky element's scroll
        // container, but it never scrolls itself (the page body does), so
        // the nav "sticks" to something that doesn't move and looks like
        // it isn't sticky at all. Relax that clip so the nav binds to the
        // real scroller (the body). This fragment only emits when the
        // sticky nav is enabled, so it can't affect the rest of the site;
        // horizontal overflow is still contained by the body's own
        // overflow-x.
        paintops_add_inline_style( '.wrapper { overflow: visible !important; }' );
    }
    // Nav behavior (More dropdown outside-click close, contact-tap logging
    // beacon, mobile bottom sheet, link "jail", double-submit guard) lives
    // in assets/js/app-nav.js; the beacon's endpoint + nonce ride along.
    paintops_enqueue_script( 'app-nav', 'var paintopsAppNavCfg = ' . wp_json_encode( [
        'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
        'logContactNonce' => wp_create_nonce( 'paintops_log_contact' ),
    ] ) . ';' );
    // The main job search bar belongs on EVERY layout (Mike 2026-09-14), not
    // just the sidebar shell, which is the only place it used to live
    // (paintops_render_jobs_search_box() was called from
    // paintops_render_shell_topbar() and nowhere else). Emitted here as its
    // own row above the classic app bar.
    //
    // GATED ON THE SHELL BEING OFF, and that matters: this whole nav function
    // still RUNS in shell mode, where app-shell.css merely hides
    // .paintops-appbar. Emitting the box unconditionally would put a second
    // copy in the DOM with duplicate ids (#poJobSearch, #poJobSearchInput),
    // and the suggest script binds by id, so the shell's real search bar
    // would quietly stop working.
    $classic_search = '';
    if ( $is_staff_nav && !(function_exists( 'paintops_app_shell_enabled' ) && paintops_app_shell_enabled()) && function_exists( 'paintops_render_jobs_search_box' ) ) {
        $classic_search = paintops_render_jobs_search_box();
    }
    ob_start();
    ?>
	<?php 
    if ( $classic_search !== '' ) {
        ?>
	<div class="po-classic-search"><?php 
        echo wp_kses( $classic_search, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></div>
	<?php 
    }
    ?>
	<nav class="paintops-appbar<?php 
    echo esc_attr( ( $navSticky ? ' paintops-appbar-sticky' : '' ) );
    ?>" aria-label="<?php 
    esc_attr_e( 'Primary', 'paintops' );
    ?>">
		<a class="pab-item<?php 
    echo esc_attr( $is_dashboard );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url() );
    ?>">
			<span class="dashicons dashicons-admin-home" aria-hidden="true"></span><span class="pab-label"><?php 
    echo esc_attr( ( $is_staff_nav ? __( 'Jobs', 'paintops' ) : __( 'My Jobs', 'paintops' ) ) );
    ?></span>
		</a>
		<?php 
    if ( $is_staff_nav ) {
        ?>
		<?php 
        // + New is a small chooser for staff (Mike 2026-09-10): a New
        // Request or File a Receipt, since receipts are filed far more
        // often than the old single-purpose button allowed. Reuses the
        // same <details> dropdown as the More menu. Workers who can
        // create jobs keep the direct New Request link below.
        ?>
		<details class="pab-more pab-new-menu">
			<summary class="pab-item pab-new<?php 
        echo esc_attr( $is_new );
        ?>"><span class="pab-plus"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></span><span class="pab-label"><?php 
        esc_html_e( 'New', 'paintops' );
        ?></span></summary>
			<div class="pab-panel">
				<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php 
        esc_html_e( 'New Request / Job', 'paintops' );
        ?></a>
				<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
        esc_html_e( 'File a Receipt', 'paintops' );
        ?></a>
			</div>
		</details>
		<?php 
    } elseif ( $can_new_nav ) {
        ?>
		<a class="pab-item pab-new<?php 
        echo esc_attr( $is_new );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>" aria-label="<?php 
        esc_attr_e( 'New Request / Job', 'paintops' );
        ?>">
			<span class="pab-plus"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></span><span class="pab-label"><?php 
        esc_html_e( 'New', 'paintops' );
        ?></span>
		</a>
		<?php 
    }
    ?>
		<?php 
    if ( $is_staff_nav ) {
        ?>
		<a class="pab-item<?php 
        echo esc_attr( $is_calendar );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'calendar' => 1,
        ] ) );
        ?>">
			<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><span class="pab-label"><?php 
        esc_html_e( 'Calendar', 'paintops' );
        ?></span>
		</a>
		<a class="pab-item<?php 
        echo esc_attr( $is_customers );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'customers' => 1,
        ] ) );
        ?>">
			<span class="dashicons dashicons-groups" aria-hidden="true"></span><span class="pab-label"><?php 
        esc_html_e( 'Customers', 'paintops' );
        ?></span>
		</a>
		<?php 
        // Quote requests (Pro). ONE OF THREE COPIES, see the note further
        // down this file: the appbar, the sidebar and the bottom sheet
        // each decide their own nav, and a change to who sees this has
        // to be made in all three. The count badge only draws when
        // something is actually waiting, so the item is steady and the
        // badge is the thing that appears.
        ?>
		<?php 
        if ( $pro_nav_show ) {
            ?>
		<a class="pab-item<?php 
            echo esc_attr( $is_leads );
            ?>" href="<?php 
            echo esc_url( paintops_admin_url( [
                'leads' => 1,
            ] ) );
            ?>">
			<span class="dashicons dashicons-email-alt" aria-hidden="true"></span><span class="pab-label">Quote Requests<?php 
            echo wp_kses( ( function_exists( 'paintops_leads_nav_badge' ) ? paintops_leads_nav_badge() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?></span>
		</a>
		<?php 
        }
        ?>
		<?php 
    } else {
        ?>
		<a class="pab-item<?php 
        echo esc_attr( ( isset( $_GET['myHours'] ) ? ' is-active' : '' ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'myHours' => 1,
        ] ) );
        ?>">
			<span class="dashicons dashicons-clock" aria-hidden="true"></span><span class="pab-label"><?php 
        esc_html_e( 'My Hours', 'paintops' );
        ?></span>
		</a>
		<?php 
    }
    ?>
		<?php 
    // STAFF ONLY SINCE 2026-09-20 (painter audit). $can_view_financials
    // is true for a Painter/Helper with the "Can manage financials"
    // permission, and Profits is business-wide with no job to scope
    // it by, so this was showing one painter the whole book plus
    // every other crew member's profit share. Their permission is
    // per-job and the nav now says so. Same for Checkup, Expenses
    // and Business below, which were ALSO dead links for a worker:
    // the router never had a branch for them, so clicking one
    // silently reloaded My Jobs.
    ?>
		<?php 
    if ( $is_staff_nav && $can_view_financials && $pro_nav_show ) {
        ?>
		<a class="pab-item<?php 
        echo esc_attr( $is_profits );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'profits' => 1,
        ] ) );
        ?>">
			<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><span class="pab-label">Profits<?php 
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></span>
		</a>
		<?php 
    }
    ?>
		<?php 
    // Always (2026-10-19): File a Receipt, Resources and Help are
    // in here for everyone, so a Free painter on a desktop had
    // no More menu and no way to those three from this bar.
    ?>
		<details class="pab-more">
			<summary class="pab-item<?php 
    echo esc_attr( $is_more );
    ?>"><span class="dashicons dashicons-menu" aria-hidden="true"></span><span class="pab-label"><?php 
    esc_html_e( 'More', 'paintops' );
    ?></span></summary>
			<div class="pab-panel">
				<div class="pab-group"><?php 
    esc_html_e( 'On the job', 'paintops' );
    ?></div>
				<?php 
    // Painters reach File a Receipt too as of 2026-09-14; the
    // chooser self-gates and scopes its own job list.
    ?>
				<a href="<?php 
    echo esc_url( paintops_admin_url( [
        'newReceipt' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
    esc_html_e( 'File a Receipt', 'paintops' );
    ?></a>
				<?php 
    if ( $can_vehicle_nav ) {
        ?>
				<a class="<?php 
        echo esc_attr( trim( '' . $is_vehicle ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'vehicle' => 1,
        ] ) );
        ?>"><?php 
        echo wp_kses( paintops_van_icon( 20, 'color:var(--po-accent,#4682B4);' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        esc_html_e( 'Vehicle', 'paintops' );
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
				<?php 
    }
    ?>
				<?php 
    // Resources for painters too (Mike 2026-10-19): the page
    // self-gates its add form and AI suggestions on
    // manage_options, so a painter sees the list only.
    ?>
				<a class="<?php 
    echo esc_attr( trim( '' . $is_resources ) );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url( [
        'resources' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span><?php 
    esc_html_e( 'Resources', 'paintops' );
    ?></a>
				<?php 
    if ( $is_staff_nav && $can_view_financials ) {
        ?>
				<div class="pab-group"><?php 
        esc_html_e( 'Office', 'paintops' );
        ?></div>
				<a class="<?php 
        echo esc_attr( trim( '' . $is_checkup ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'checkup' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php 
        esc_html_e( 'Checkup', 'paintops' );
        ?></a>
				<?php 
        if ( $pro_nav_show ) {
            ?>
				<a class="<?php 
            echo esc_attr( trim( '' . $is_expenses ) );
            ?>" href="<?php 
            echo esc_url( paintops_admin_url( [
                'expenses' => 1,
            ] ) );
            ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
            esc_html_e( 'Expenses', 'paintops' );
            echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?></a>
				<a class="<?php 
            echo esc_attr( trim( '' . $is_business ) );
            ?>" href="<?php 
            echo esc_url( paintops_admin_url( [
                'business' => 1,
            ] ) );
            ?>"><span class="dashicons dashicons-building" aria-hidden="true"></span><?php 
            esc_html_e( 'Business', 'paintops' );
            echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?></a>
				<?php 
        }
        ?>
				<?php 
    }
    ?>
				<?php 
    if ( $is_staff_nav ) {
        ?>
				<a class="<?php 
        echo esc_attr( trim( '' . $is_prod_rates ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'prodRates' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span>Rates</a>
				<a class="<?php 
        echo esc_attr( trim( '' . $is_visualizer ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'visualizer' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-art" aria-hidden="true"></span><?php 
        esc_html_e( 'Visualizer', 'paintops' );
        ?></a>
				<a class="<?php 
        echo esc_attr( trim( '' . $is_notes ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'notes' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-welcome-write-blog" aria-hidden="true"></span><?php 
        esc_html_e( 'Notes', 'paintops' );
        ?></a>
				<?php 
    }
    ?>
				<a class="<?php 
    echo esc_attr( ( $active === 'help' ? 'is-active' : '' ) );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url( [
        'help' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php 
    esc_html_e( 'Help', 'paintops' );
    ?></a>
				<?php 
    if ( $is_staff_nav && $upgrade_url !== '' ) {
        ?>
					<a class="paintops-nav-upgrade" href="<?php 
        echo esc_url( $upgrade_url );
        ?>" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span><?php 
        esc_html_e( 'Upgrade to Pro', 'paintops' );
        ?></a>
				<?php 
    }
    ?>
				<?php 
    // The same two per-person switches the phone sheet and the
    // sidebar foot have (audit 2026-10-26, decision 4), for a
    // laptop in theme-chrome mode, where this bar is the menu.
    ?>
				<div class="pab-prefs">
					<?php 
    echo wp_kses( ( function_exists( 'paintops_render_text_size_toggle' ) ? paintops_render_text_size_toggle( 'sidebar' ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
					<?php 
    echo wp_kses( ( function_exists( 'paintops_render_directions_provider_choice' ) ? paintops_render_directions_provider_choice() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
				</div>
			</div>
		</details>
	</nav>
	<?php 
    // Mobile bottom bar (always on; the top app bar above is what desktop
    // sees, and it hides itself at <=782px where this fixed bar takes over).
    // Three balanced slots, Jobs, a raised center New Request, and More,
    // with More opening an upward sheet that groups the on-the-job
    // destinations above the office ones. On screens with a fixed Save bar
    // (.paintops-sticky-save) that bar is lifted to sit ABOVE this one (see
    // job-style.php) so they stack rather than overlap, and the content
    // padding below leaves room for both.
    $bn_jobs_active = $is_dashboard;
    $bn_new_active = $is_new;
    $bn_more_active = ( $active === 'calendar' || $active === 'profits' || $is_customers !== '' || $desktop_more_active ? ' is-active' : '' );
    ?>

		<?php 
    // FIVE SLOTS (the menu pass, 1.2.084, Mike's option A). Staff:
    // Jobs, Calendar, New, Customers, More. Painters: My Jobs, Hours,
    // Check In (green; Check Out while checked in), Receipt, More. A
    // painter who may create jobs finds New in the More sheet.
    $pbn_clock = ( !$is_staff_nav && function_exists( 'paintops_worker_clock_target' ) ? paintops_worker_clock_target( get_current_user_id() ) : null );
    ?>
		<nav class="paintops-bottomnav pbn-five" aria-label="<?php 
    esc_attr_e( 'Primary', 'paintops' );
    ?>">
			<a class="pbn-item<?php 
    echo esc_attr( $bn_jobs_active );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url() );
    ?>">
				<?php 
    // The bar's own, shorter wording (decision 17): "Mis trabajos" wrapped to two lines at 390 px.
    ?>
				<span class="dashicons dashicons-admin-home" aria-hidden="true"></span><span class="pbn-label"><?php 
    echo esc_attr( ( $is_staff_nav ? __( 'Jobs', 'paintops' ) : _x( 'My Jobs', 'bottom bar label', 'paintops' ) ) );
    ?></span>
			</a>
			<?php 
    if ( $is_staff_nav ) {
        ?>
			<a class="pbn-item<?php 
        echo esc_attr( $is_calendar );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'calendar' => 1,
        ] ) );
        ?>">
				<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><span class="pbn-label"><?php 
        esc_html_e( 'Calendar', 'paintops' );
        ?></span>
			</a>
			<?php 
    } else {
        ?>
			<a class="pbn-item<?php 
        echo esc_attr( ( isset( $_GET['myHours'] ) ? ' is-active' : '' ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'myHours' => 1,
        ] ) );
        ?>">
				<span class="dashicons dashicons-clock" aria-hidden="true"></span><span class="pbn-label"><?php 
        esc_html_e( 'Hours', 'paintops' );
        ?></span>
			</a>
			<?php 
    }
    ?>
			<?php 
    if ( $is_staff_nav && $can_new_nav ) {
        ?>
			<?php 
        // Staff: the raised "+" opens the two-way chooser (New Request
        // or File a Receipt), the same as the sidebar's + New.
        ?>
			<button type="button" class="pbn-center pbn-new-btn<?php 
        echo esc_attr( $bn_new_active );
        ?>" aria-haspopup="dialog" aria-expanded="false" aria-label="<?php 
        esc_attr_e( 'New', 'paintops' );
        ?>">
				<span class="pbn-plus"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></span><span class="pbn-label"><?php 
        esc_html_e( 'New', 'paintops' );
        ?></span>
			</button>
			<?php 
    } elseif ( $pbn_clock && !empty( $pbn_clock['punch'] ) && (int) ($pbn_clock['job'] ?? 0) > 0 ) {
        ?>
			<?php 
        // One tap punches (decision 15c): a form to the job page with the
        // Time Clock's own nonce and button name, so the job page's handler
        // records it and redirects back with the banner; offline, the
        // timeclock script queues it like the box's own form.
        ?>
			<form method="post" class="pbn-center-form" action="<?php 
        echo esc_url( $pbn_clock['url'] );
        ?>" data-paintops-timeclock="<?php 
        echo (int) $pbn_clock['job'];
        ?>">
				<?php 
        paintops_nonce_field( 'paintops_job_checkin_' . (int) $pbn_clock['job'], 'paintops_job_checkin_nonce' );
        ?>
				<button type="submit" name="<?php 
        echo ( $pbn_clock['punch'] === 'out' ? 'paintops_job_checkout' : 'paintops_job_checkin' );
        ?>" value="1" class="pbn-center pbn-clock pbn-clock-<?php 
        echo esc_attr( $pbn_clock['state'] );
        ?>">
					<span class="pbn-plus"><span class="dashicons <?php 
        echo ( $pbn_clock['state'] === 'in' ? 'pbn-icon-stop' : 'dashicons-yes' );
        ?>" aria-hidden="true"></span></span><span class="pbn-label"><?php 
        echo esc_html( $pbn_clock['label'] );
        ?></span>
				</button>
			</form>
			<?php 
    } elseif ( $pbn_clock ) {
        ?>
			<a class="pbn-center pbn-clock pbn-clock-<?php 
        echo esc_attr( $pbn_clock['state'] );
        ?>" href="<?php 
        echo esc_url( $pbn_clock['url'] );
        ?>">
				<span class="pbn-plus"><span class="dashicons <?php 
        echo ( $pbn_clock['state'] === 'in' ? 'pbn-icon-stop' : 'dashicons-yes' );
        ?>" aria-hidden="true"></span></span><span class="pbn-label"><?php 
        echo esc_html( $pbn_clock['label'] );
        ?></span>
			</a>
			<?php 
    } else {
        ?>
			<a class="pbn-center<?php 
        echo esc_attr( $bn_new_active );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>" aria-label="<?php 
        esc_attr_e( 'New Request / Job', 'paintops' );
        ?>">
				<span class="pbn-plus"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></span><span class="pbn-label"><?php 
        esc_html_e( 'New', 'paintops' );
        ?></span>
			</a>
			<?php 
    }
    ?>
			<?php 
    if ( $is_staff_nav ) {
        ?>
			<a class="pbn-item<?php 
        echo esc_attr( $is_customers );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'customers' => 1,
        ] ) );
        ?>">
				<span class="dashicons dashicons-groups" aria-hidden="true"></span><span class="pbn-label"><?php 
        esc_html_e( 'Customers', 'paintops' );
        ?></span>
			</a>
			<?php 
    } else {
        ?>
			<a class="pbn-item<?php 
        echo esc_attr( ( isset( $_GET['newReceipt'] ) ? ' is-active' : '' ) );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
        ] ) );
        ?>">
				<span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><span class="pbn-label"><?php 
        esc_html_e( 'Receipt', 'paintops' );
        ?></span>
			</a>
			<?php 
    }
    ?>
			<?php 
    // Same waiting count as the Quote Requests menu item (Pro admins
    // only, new leads plus unverified, no double count). On a phone
    // the side menu is hidden, so the number lives on this button.
    $pbn_more_badge = ( function_exists( 'paintops_leads_nav_badge' ) ? paintops_leads_nav_badge() : '' );
    $pbn_more_say = ( $pbn_more_badge !== '' && function_exists( 'paintops_leads_waiting' ) ? (string) (paintops_leads_waiting()['say'] ?? '') : '' );
    ?>
			<button type="button" class="pbn-item pbn-more-btn<?php 
    echo esc_attr( $bn_more_active );
    ?>" aria-haspopup="dialog" aria-expanded="false"<?php 
    echo ( $pbn_more_say !== '' ? ' aria-label="' . esc_attr( sprintf( 
        /* translators: %s: "N waiting" or "N waiting: X new, Y unverified" */
        __( 'More, %s', 'paintops' ),
        $pbn_more_say
     ) ) . '"' : '' );
    ?>>
				<span class="dashicons dashicons-menu" aria-hidden="true"></span><span class="pbn-label"><?php 
    esc_html_e( 'More', 'paintops' );
    echo wp_kses( $pbn_more_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></span>
			</button>
		</nav>

		<div class="pbn-sheet-backdrop" hidden></div>
		<?php 
    // The "+ New" chooser sheet. Same component as the More sheet
    // below (one shared backdrop, one open at a time, see app-nav.js),
    // and the labels match the sidebar's + New menu word for word so
    // the two entry points read as the same control.
    ?>
		<?php 
    if ( $can_new_nav && $is_staff_nav ) {
        ?>
		<div class="pbn-sheet pbn-sheet-new" role="dialog" aria-modal="true" aria-label="<?php 
        esc_attr_e( 'New', 'paintops' );
        ?>" hidden>
			<div class="pbn-sheet-handle" aria-hidden="true"></div>
			<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php 
        esc_html_e( 'New Request / Job', 'paintops' );
        ?></a>
			<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
        esc_html_e( 'File a Receipt', 'paintops' );
        ?></a>
		</div>
		<?php 
    }
    ?>
		<div class="pbn-sheet pbn-sheet-more" role="dialog" aria-modal="true" aria-label="<?php 
    esc_attr_e( 'More', 'paintops' );
    ?>" hidden>
			<div class="pbn-sheet-handle" aria-hidden="true"></div>
			<?php 
    // Who is signed in, at the top of the sheet (the menu pass, 1.2.084):
    // initials, name, the company, Sign out.
    ?>
			<?php 
    $pbn_who = wp_get_current_user();
    $pbn_who_name = ( $pbn_who && $pbn_who->exists() ? (string) $pbn_who->display_name : '' );
    // paintops_initials keeps an accented first letter whole (1.2.094: "Émile Ñuñez" showed only "É").
    $pbn_who_init = paintops_initials( $pbn_who_name );
    $pbn_co = ( function_exists( 'paintops_company_profile' ) ? trim( (string) (paintops_company_profile()['name'] ?? '') ) : '' );
    ?>
			<?php 
    if ( $pbn_who_name !== '' ) {
        ?>
			<div class="pbn-sheet-who notranslate" translate="no">
				<span class="pbn-avatar" aria-hidden="true"><?php 
        echo esc_html( $pbn_who_init );
        ?></span>
				<span class="pbn-who-text"><strong><?php 
        echo esc_html( $pbn_who_name );
        ?></strong><?php 
        if ( $pbn_co !== '' ) {
            ?><span><?php 
            echo esc_html( $pbn_co );
            ?></span><?php 
        }
        ?></span>
				<a class="pbn-signout" href="<?php 
        echo esc_url( wp_logout_url( ( function_exists( 'paintops_app_url' ) ? paintops_app_url() : home_url( '/' ) ) ) );
        ?>"><?php 
        esc_html_e( 'Sign out', 'paintops' );
        ?></a>
			</div>
			<?php 
    }
    ?>

			<div class="pbn-sheet-group"><?php 
    esc_html_e( 'On the job', 'paintops' );
    ?></div>
			<?php 
    // File a Receipt is available to painters too as of
    // 2026-09-14: the chooser self-gates and scopes its job list,
    // and a crew member standing at a pump or a paint counter is
    // exactly who needs it most.
    ?>
			<?php 
    if ( !$is_staff_nav && $can_new_nav ) {
        ?>
			<a data-hint="<?php 
        esc_attr_e( 'A request or a job', 'paintops' );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php 
        esc_html_e( 'New Request / Job', 'paintops' );
        ?></a>
			<?php 
    }
    ?>
			<a data-hint="<?php 
    esc_attr_e( 'Snap it, pick the job', 'paintops' );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url( [
        'newReceipt' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
    esc_html_e( 'File a Receipt', 'paintops' );
    ?></a>
			<?php 
    if ( $is_staff_nav ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( $active === 'calendar' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Who is working where';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'calendar' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><?php 
        esc_html_e( 'Calendar', 'paintops' );
        ?></a>
			<?php 
    }
    ?>
			<?php 
    if ( !$is_staff_nav && $can_new_nav ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( isset( $_GET['myHours'] ) ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        esc_attr_e( 'Check-ins and totals', 'paintops' );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'myHours' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php 
        esc_html_e( 'My Hours', 'paintops' );
        ?></a>
			<?php 
    }
    ?>
			<?php 
    if ( $can_vehicle_nav ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( $active === 'vehicle' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        esc_attr_e( 'Log a trip or gas', 'paintops' );
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'vehicle' => 1,
        ] ) );
        ?>"><?php 
        echo wp_kses( paintops_van_icon( 22, 'color:var(--po-accent,#4682B4);' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        esc_html_e( 'Vehicle', 'paintops' );
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
			<?php 
    }
    ?>
			<a class="<?php 
    echo esc_attr( ( $active === 'resources' ? 'is-active' : '' ) );
    ?>" data-hint="<?php 
    esc_attr_e( 'Videos and links', 'paintops' );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url( [
        'resources' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span><?php 
    esc_html_e( 'Resources', 'paintops' );
    ?></a>
			<?php 
    if ( $is_staff_nav ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( $active === 'customers' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Everyone you work for';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'customers' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php 
        esc_html_e( 'Customers', 'paintops' );
        ?></a>
			<?php 
        if ( $pro_nav_show ) {
            ?>
			<a class="<?php 
            echo esc_attr( ( $active === 'leads' ? 'is-active' : '' ) );
            ?>" data-hint="<?php 
            echo 'From your website form';
            ?>" href="<?php 
            echo esc_url( paintops_admin_url( [
                'leads' => 1,
            ] ) );
            ?>"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>Quote Requests<?php 
            echo wp_kses( ( function_exists( 'paintops_leads_nav_badge' ) ? paintops_leads_nav_badge() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?></a>
			<?php 
        }
        ?>
			<?php 
    }
    ?>

			<?php 
    // STAFF ONLY, third copy of this gate (2026-09-20 painter audit).
    // THERE ARE THREE NAV RENDERERS IN THIS FILE that each decide
    // the Office group for themselves: the appbar (pab-), the
    // sidebar (po-side-) and this bottom sheet (pbn-sheet-).
    // Fixing the first two left these four links sitting in the
    // DOM on both widths, invisible only because the sheet was
    // closed. IF YOU CHANGE WHO SEES A NAV ITEM, CHANGE IT IN
    // ALL THREE AND THEN COUNT THE LINKS IN THE RENDERED PAGE,
    // not just the ones you can see.
    ?>
			<?php 
    if ( $is_staff_nav && $can_view_financials && $pro_nav_show ) {
        ?>
			<div class="pbn-sheet-group"><?php 
        esc_html_e( 'Office', 'paintops' );
        ?></div>
			<a class="<?php 
        echo esc_attr( ( $active === 'profits' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'What each job earned';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'profits' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>Profits<?php 
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
			<a class="<?php 
        echo esc_attr( ( $active === 'expenses' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Receipts by month';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'expenses' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php 
        esc_html_e( 'Expenses', 'paintops' );
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
			<a class="<?php 
        echo esc_attr( ( $active === 'business' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Your company and pricing';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'business' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-building" aria-hidden="true"></span><?php 
        esc_html_e( 'Business', 'paintops' );
        echo wp_kses( $profits_badge, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></a>
			<?php 
    } elseif ( $is_staff_nav && $upgrade_url !== '' ) {
        ?>
			<div class="pbn-sheet-group"><?php 
        esc_html_e( 'Office', 'paintops' );
        ?></div>
			<?php 
    }
    ?>

			<?php 
    if ( $is_staff_nav ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( $active === 'prodRates' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Sq ft per painter-day';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'prodRates' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span>Rates</a>
			<a class="<?php 
        echo esc_attr( ( $active === 'visualizer' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'A new color on a photo';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'visualizer' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-art" aria-hidden="true"></span><?php 
        esc_html_e( 'Visualizer', 'paintops' );
        ?></a>
			<a class="<?php 
        echo esc_attr( ( $active === 'notes' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Office reminders';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'notes' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-welcome-write-blog" aria-hidden="true"></span><?php 
        esc_html_e( 'Notes', 'paintops' );
        ?></a>
			<?php 
    }
    ?>
			<?php 
    // Checkup was the ONE destination the sidebar offered and this
    // sheet did not (2026-09-20 menu reconciliation, before the
    // hamburger was hidden on phones). Gated the same way it is
    // gated in the sidebar and in the desktop appbar menu.
    ?>
			<?php 
    if ( $is_staff_nav && $can_view_financials ) {
        ?>
			<a class="<?php 
        echo esc_attr( ( $active === 'checkup' ? 'is-active' : '' ) );
        ?>" data-hint="<?php 
        echo 'Nine automatic checks';
        ?>" href="<?php 
        echo esc_url( paintops_admin_url( [
            'checkup' => 1,
        ] ) );
        ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php 
        esc_html_e( 'Checkup', 'paintops' );
        ?></a>
			<?php 
    }
    ?>
			<a class="pbn-row <?php 
    echo esc_attr( ( $active === 'help' ? 'is-active' : '' ) );
    ?>" data-hint="<?php 
    esc_attr_e( 'Walkthrough and guides', 'paintops' );
    ?>" href="<?php 
    echo esc_url( paintops_admin_url( [
        'help' => 1,
    ] ) );
    ?>"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php 
    esc_html_e( 'Help', 'paintops' );
    ?></a>
			<?php 
    if ( $is_staff_nav && $upgrade_url !== '' ) {
        ?>
			<a class="paintops-nav-upgrade" href="<?php 
        echo esc_url( $upgrade_url );
        ?>" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span><?php 
        esc_html_e( 'Upgrade to Pro', 'paintops' );
        ?></a>
			<?php 
    }
    ?>

			<?php 
    // The sidebar's foot, which carried the version, who you are
    // signed in as, and an administrator's Settings link (Mike
    // 2026-10-04: was "WP Admin" to the dashboard; now PaintClarity's
    // own Settings page, which is where an owner actually heads).
    // With the hamburger hidden on phones this sheet is the only
    // menu, so it carries them too or they are unreachable there.
    $pbn_ver = ( defined( 'PAINTOPS_VERSION' ) ? (string) PAINTOPS_VERSION : '' );
    $pbn_user = wp_get_current_user();
    $pbn_uname = ( $pbn_user && $pbn_user->exists() ? (string) $pbn_user->display_name : '' );
    ?>
			<div class="pbn-sheet-foot notranslate" translate="no">
				<?php 
    if ( $pbn_ver !== '' ) {
        ?><span>PaintClarity <?php 
        echo esc_html( ( function_exists( 'paintops_edition_label' ) ? paintops_edition_label() . ' ' : '' ) );
        echo esc_html( $pbn_ver );
        ?></span><?php 
    }
    ?>
				<?php 
    // Same Sign out as the sidebar foot. The sheet is the ONLY
    // menu on a phone (the hamburger is hidden there), so
    // leaving it out would mean a painter on a phone, which
    // is every painter, still had no way out.
    ?>
				<?php 
    if ( current_user_can( 'manage_options' ) ) {
        ?><span><a href="<?php 
        echo esc_url( admin_url( 'admin.php?page=paintops-settings' ) );
        ?>"><?php 
        esc_html_e( 'Settings', 'paintops' );
        ?></a> &middot; <a href="<?php 
        echo esc_url( admin_url( 'admin.php?page=paintops-workers' ) );
        ?>"><?php 
        esc_html_e( 'Painters/Helpers', 'paintops' );
        ?></a></span><?php 
    }
    ?>
				<?php 
    // Larger text, per person (ease-of-use pass, 1.2.084): the
    // setting a painter over 45 finds on their own.
    ?>
				<?php 
    echo wp_kses( ( function_exists( 'paintops_render_text_size_toggle' ) ? paintops_render_text_size_toggle() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
				<?php 
    // Which maps app Directions opens (2026-10-26): beside Larger
    // text, where Mike asked for it, since the job card's round
    // Directions button has no room for the old gear menu.
    ?>
				<?php 
    echo wp_kses( ( function_exists( 'paintops_render_directions_provider_choice' ) ? paintops_render_directions_provider_choice() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
			</div>
		</div>

		<?php 
    // The banner a redirect-after-save left for this screen, once.
    echo ( function_exists( 'paintops_flash_take' ) ? paintops_flash_take() : '' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the handler escaped it with wp_kses before storing it; the nav is kses'd again at the echo site
    return ob_get_clean();
}

/**
 * Sidebar app-shell (2026-09-10, Mike): an opt-in Property Desk-style
 * left-sidebar layout. Rendered by the canvas path in paintops.php only when
 * paintops_app_shell_enabled() is on, so the classic top-bar layout is
 * untouched for everyone who doesn't turn it on. The sidebar and top bar are
 * emitted OUTSIDE the app content; the in-content top appbar / bottom nav are
 * hidden by app-shell.css in shell mode.
 */
function paintops_shell_route_key() : string {
    // Receipt-filing screens light up Expenses in the sidebar (Mike
    // 2026-09-10): the File a Receipt landing and a job's Add Expense page
    // are both "filing a receipt," so they read as Expenses, not Jobs.
    if ( isset( $_GET['newReceipt'] ) || isset( $_GET['jobAddReceipt'] ) || isset( $_GET['expenses'] ) ) {
        return 'expenses';
    }
    foreach ( [
        'calendar',
        'customers',
        'profits',
        'prodRates',
        'business',
        'vehicle',
        'visualizer',
        'notes',
        'resources',
        'checkup',
        'help',
        'newJob',
        'myHours',
        'leads'
    ] as $k ) {
        if ( isset( $_GET[$k] ) ) {
            return $k;
        }
    }
    return 'dashboard';
}

/**
 * Crisp inline line-icons for the sidebar (same family as the approved
 * mockup). currentColor so they inherit the link color, sharp at any zoom.
 */
function paintops_shell_icon(  string $name  ) : string {
    $p = [
        'dashboard'  => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>',
        'calendar'   => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M3 10h18M8 2v4M16 2v4"/>',
        'customers'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'profits'    => '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>',
        'expenses'   => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1Z"/><path d="M8 7h8M8 11h8M8 15h5"/>',
        'business'   => '<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M9 21v-5h6v5"/><path d="M8 7h.01M12 7h.01M16 7h.01M8 11h.01M12 11h.01M16 11h.01"/>',
        'vehicle'    => '<path d="M3 17V6a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v11"/><path d="M15 8h3.4a2 2 0 0 1 1.7.9l1.6 2.5a2 2 0 0 1 .3 1.1V17"/><path d="M2 17h1M22 17h-1M6.5 17h9"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
        'visualizer' => '<path d="M12 2.7 6.8 9.1a7 7 0 1 0 10.4 0Z"/><path d="M8.6 14.4h6.8"/>',
        'notes'      => '<path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4Z"/>',
        'resources'  => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'checkup'    => '<path d="M21.8 10A10 10 0 1 1 17 3.34"/><path d="m9 11 3 3L22 4"/>',
        'prodRates'  => '<path d="M3.5 18a10 10 0 1 1 17 0"/><path d="m12 14 4.5-4.5"/><circle cx="12" cy="14" r="1.6"/>',
        'help'       => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.82 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
        'myHours'    => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'leads'      => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M4.4 6.6 3 13v5a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-5l-1.4-6.4A2 2 0 0 0 17.7 5H6.3a2 2 0 0 0-1.9 1.6z"/>',
        'receipt'    => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1Z"/><path d="M8 7h8M8 11h8M8 15h5"/>',
        'newjob'     => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v5h5"/><path d="M12 12v6M9 15h6"/>',
        'menu'       => '<path d="M3 12h18M3 6h18M3 18h18"/>',
        'plus'       => '<path d="M12 5v14M5 12h14"/>',
    ];
    $inner = $p[$name] ?? '';
    return '<svg class="po-side-ic" viewBox="0 0 24 24" aria-hidden="true">' . $inner . '</svg>';
}

function paintops_render_sidebar() : string {
    $active = paintops_shell_route_key();
    $is_staff = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
    $can_view_financials = function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
    $pro_present = function_exists( 'paintops_pro_code_present' );
    $pro_unlicensed = false;
    // See the note on $pro_teaser in paintops_render_app_nav() above.
    $pro_teaser = !$pro_present && current_user_can( 'manage_options' ) && (bool) apply_filters( 'paintops_show_pro_teasers', true );
    $pro_nav_show = $pro_present || $pro_teaser;
    $pro_badge = ( $pro_unlicensed || $pro_teaser ? ' <span class="po-side-pro">Pro</span>' : '' );
    $can_vehicle = ($is_staff || function_exists( 'paintops_user_can_use_vehicle_log' ) && paintops_user_can_use_vehicle_log()) && $pro_nav_show;
    $can_new = $is_staff || function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job();
    $profile = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [] );
    // No $logo here on purpose: the sidebar shows the PaintClarity mark, not
    // the company's. paintops_company_profile()['logo'] is still read by every
    // document renderer (estimates, job-invoices, customer-payments,
    // pro-expense-reports, job-financials-addon).
    $bizname = ( isset( $profile['name'] ) && $profile['name'] !== '' ? (string) $profile['name'] : get_bloginfo( 'name' ) );
    $u = wp_get_current_user();
    $uname = ( $u && $u->exists() ? ( $u->display_name !== '' ? $u->display_name : $u->user_login ) : '' );
    $version = ( defined( 'PAINTOPS_VERSION' ) ? PAINTOPS_VERSION : '' );
    // $count is pre-escaped markup from a *_nav_badge() helper, not user
    // input, and it is the only argument here that is not escaped on the
    // way out. Pass nothing else through it.
    $link = function (
        string $key,
        string $label,
        array $args,
        bool $pro = false,
        string $count = ''
    ) use($active) {
        $cls = ( $active === $key ? ' class="is-active"' : '' );
        $badge = ( $pro ? ' <span class="po-side-pro">Pro</span>' : '' );
        return '<a' . $cls . ' href="' . esc_url( paintops_admin_url( $args ) ) . '">' . paintops_shell_icon( $key ) . '<span class="po-side-label">' . esc_html( $label ) . $count . '</span>' . $badge . '</a>';
    };
    ob_start();
    ?>
	<aside class="po-side" id="poSide" aria-label="<?php 
    esc_attr_e( 'Primary', 'paintops' );
    ?>">
		<?php 
    // Brand block (Mike 2026-09-13): the MENU identifies the product, so
    // it always shows the PaintClarity mark and wordmark, whether or not
    // the contractor has uploaded a logo. The company's own logo is a
    // DOCUMENT mark and is unchanged everywhere it belongs: quotes,
    // invoices, expense reports, customer payment pages. The business
    // name still appears here, under the product name, because the rail
    // should say whose books these are.
    // The mark sits on a white chip (.po-side-mark) since its brush
    // handle is dark navy and would vanish straight onto the navy rail.
    ?>
		<div class="po-side-brand">
			<?php 
    if ( defined( 'PAINTOPS_PLUGIN_FILE' ) ) {
        ?>
				<img class="po-side-mark" src="<?php 
        echo esc_url( plugins_url( 'assets/img/paintclarity-mark.png', PAINTOPS_PLUGIN_FILE ) );
        ?>" alt="" aria-hidden="true">
			<?php 
    }
    ?>
			<span class="po-side-word notranslate" translate="no">PaintClarity</span>
			<?php 
    // Which build this is (Mike 2026-09-16). Not gated: the free
    // build says Free, the licensed premium build says Pro, and a
    // premium build with no live licence says Free because that is
    // what it can actually do. See paintops_edition_label().
    ?>
			<?php 
    if ( function_exists( 'paintops_edition_label' ) ) {
        ?>
				<?php 
        $po_edition = paintops_edition_label();
        ?>
				<span translate="no" class="notranslate po-side-edition is-<?php 
        echo esc_attr( strtolower( $po_edition ) );
        ?>"><?php 
        echo esc_html( $po_edition );
        ?></span>
			<?php 
    }
    ?>
			<?php 
    if ( $bizname !== '' ) {
        ?><div class="po-side-biz"><?php 
        echo esc_html( $bizname );
        ?></div><?php 
    }
    ?>
		</div>
		<nav class="po-side-nav">
			<a<?php 
    echo ( $active === 'dashboard' ? ' class="is-active"' : '' );
    ?> href="<?php 
    echo esc_url( paintops_admin_url() );
    ?>"><?php 
    echo paintops_shell_icon( 'dashboard' );
    ?><span class="po-side-label"><?php 
    echo esc_html( ( $is_staff ? __( 'Jobs', 'paintops' ) : __( 'My Jobs', 'paintops' ) ) );
    ?></span></a>
			<?php 
    if ( $is_staff ) {
        ?>
				<?php 
        echo $link( 'calendar', __( 'Calendar', 'paintops' ), [
            'calendar' => 1,
        ] );
        ?>
				<?php 
        echo $link( 'customers', __( 'Customers', 'paintops' ), [
            'customers' => 1,
        ] );
        ?>
				<?php 
        // Third and last copy of this nav decision.
        ?>
				<?php 
        if ( $pro_nav_show ) {
            ?>
					<?php 
            echo $link(
                'leads',
                __( 'Quote Requests', 'paintops' ),
                [
                    'leads' => 1,
                ],
                $pro_unlicensed || $pro_teaser,
                ( function_exists( 'paintops_leads_nav_badge' ) ? paintops_leads_nav_badge() : '' )
            );
            ?>
				<?php 
        }
        ?>
			<?php 
    } else {
        ?>
				<a<?php 
        echo ( $active === 'myHours' ? ' class="is-active"' : '' );
        ?> href="<?php 
        echo esc_url( paintops_admin_url( [
            'myHours' => 1,
        ] ) );
        ?>"><?php 
        echo paintops_shell_icon( 'myHours' );
        ?><span class="po-side-label"><?php 
        esc_html_e( 'My Hours', 'paintops' );
        ?></span></a>
				<?php 
        // Staff get File a Receipt in the + New menu at the top of
        // the page; a painter has no + New menu, so it lives here
        // in their main list instead (2026-09-14).
        ?>
				<a<?php 
        echo ( $active === 'expenses' ? ' class="is-active"' : '' );
        ?> href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
        ] ) );
        ?>"><?php 
        echo paintops_shell_icon( 'receipt' );
        ?><span class="po-side-label"><?php 
        esc_html_e( 'File a Receipt', 'paintops' );
        ?></span></a>
			<?php 
    }
    ?>

			<?php 
    // THE MONEY GROUP IS STAFF ONLY SINCE 2026-09-20 (painter audit).
    // It used to key off $can_view_financials alone, which a
    // Painter/Helper can hold through the "Can manage financials"
    // permission. That produced two problems at once. Profits
    // WORKED and showed the whole business (no job in the route
    // to scope it by, so a painter read year-to-date profit,
    // margin, rankings across jobs they were never on, and every
    // other worker's profit share), while Expenses and Business
    // did NOT work at all: the worker router has no branch for
    // either, so clicking one silently reloaded My Jobs. A
    // painter's financial access is per-job, reached from the job
    // itself, and the nav now matches that. Vehicle stays: it has
    // its own worker permission AND a real worker route.
    ?>
			<?php 
    $money_grp_staff = $is_staff && $can_view_financials && $pro_nav_show;
    ?>
			<?php 
    if ( $money_grp_staff || $can_vehicle ) {
        ?>
				<div class="po-side-grp"><?php 
        esc_html_e( 'Money', 'paintops' );
        ?></div>
				<?php 
        if ( $money_grp_staff ) {
            ?>
					<?php 
            echo $link(
                'profits',
                __( 'Profits', 'paintops' ),
                [
                    'profits' => 1,
                ],
                $pro_unlicensed || $pro_teaser
            );
            ?>
					<?php 
            echo $link(
                'expenses',
                __( 'Expenses', 'paintops' ),
                [
                    'expenses' => 1,
                ],
                $pro_unlicensed || $pro_teaser
            );
            ?>
					<?php 
            echo $link(
                'business',
                __( 'Business', 'paintops' ),
                [
                    'business' => 1,
                ],
                $pro_unlicensed || $pro_teaser
            );
            ?>
				<?php 
        }
        ?>
				<?php 
        if ( $can_vehicle ) {
            ?>
					<?php 
            echo $link(
                'vehicle',
                __( 'Vehicle', 'paintops' ),
                [
                    'vehicle' => 1,
                ],
                $pro_unlicensed || $pro_teaser
            );
            ?>
				<?php 
        }
        ?>
			<?php 
    }
    ?>

			<div class="po-side-grp"><?php 
    esc_html_e( 'Tools', 'paintops' );
    ?></div>
			<?php 
    if ( $is_staff ) {
        ?>
				<?php 
        // FREE, and staff only. Not in the Money group above:
        // nothing on this screen is money, and that group is
        // Pro-gated, which would have hidden a free feature
        // behind an upgrade badge.
        ?>
				<?php 
        echo $link( 'prodRates', __( 'Rates', 'paintops' ), [
            'prodRates' => 1,
        ] );
        ?>
				<?php 
        echo $link( 'visualizer', __( 'Visualizer', 'paintops' ), [
            'visualizer' => 1,
        ] );
        ?>
				<?php 
        echo $link( 'notes', __( 'Notes', 'paintops' ), [
            'notes' => 1,
        ] );
        ?>
			<?php 
    }
    ?>
			<?php 
    // Resources for everyone (Mike 2026-10-19); the page itself keeps its editing to the office.
    ?>
			<?php 
    echo $link( 'resources', __( 'Resources', 'paintops' ), [
        'resources' => 1,
    ] );
    ?>
			<?php 
    // Staff only too, same reason: no worker route exists for it.
    ?>
			<?php 
    if ( $is_staff && $can_view_financials ) {
        ?>
				<?php 
        echo $link( 'checkup', __( 'Checkup', 'paintops' ), [
            'checkup' => 1,
        ] );
        ?>
			<?php 
    }
    ?>
			<?php 
    echo $link( 'help', __( 'Help', 'paintops' ), [
        'help' => 1,
    ] );
    ?>
		</nav>
		<div class="po-side-foot notranslate" translate="no">
			<?php 
    if ( $version !== '' ) {
        ?><span>PaintClarity <?php 
        echo esc_html( ( function_exists( 'paintops_edition_label' ) ? paintops_edition_label() . ' ' : '' ) );
        echo esc_html( $version );
        ?></span><?php 
    }
    ?>
			<?php 
    // SIGN OUT, NEXT TO WHO YOU ARE (Mike 2026-09-20: "Painters
    // without admin rights have no way of logging out").
    //
    // THE APP HAD NO LOGOUT ANYWHERE. An Administrator could go
    // out through WP Admin, which is why this was never noticed;
    // a Painter/Helper holds only 'read', so they had no route
    // off the app at all short of clearing cookies. Shown to
    // EVERY logged-in user, not gated.
    //
    // REDIRECTS BACK TO THE APP PAGE, NOT TO wp-login. Landing
    // on the app logged out renders paintops_login_required_box(),
    // and assets/js/pwa-app.js posts 'paintops-clear-pages' to the
    // service worker from that view, which drops the cached job
    // pages. On a shared phone that is the difference between
    // signing out and leaving the last painter's jobs readable
    // offline. DO NOT point this at wp_logout_url() with no
    // redirect, or that cache clear never runs.
    ?>
			<?php 
    if ( $uname !== '' ) {
        ?><span><?php 
        echo esc_html( $uname );
        ?> &middot; <a class="po-side-logout" href="<?php 
        echo esc_url( wp_logout_url( ( function_exists( 'paintops_app_url' ) ? paintops_app_url() : home_url( '/' ) ) ) );
        ?>"><?php 
        esc_html_e( 'Sign out', 'paintops' );
        ?></a></span><?php 
    }
    ?>
			<?php 
    // "Settings", into PaintClarity > Settings (Mike 2026-10-04). It
    // was "WP Admin" to the dashboard; the class name stays so the
    // app-shell.css hover rules keep matching.
    ?>
			<?php 
    // "Page Settings" folds the two per-person switches below (Mike
    // 2026-10-28: "The text size and direction settings can be
    // collapsed on larger screens. Next to settings (for admins) and
    // same place for non admins, please add 'Page Settings' with a
    // show/hide"). Collapsed by default; app-shell.js remembers a
    // person's choice in localStorage so a switch's reload keeps
    // the fold where they left it.
    ?>
			<span class="po-side-links"><?php 
    if ( current_user_can( 'manage_options' ) ) {
        ?><a class="po-side-wpadmin" href="<?php 
        echo esc_url( admin_url( 'admin.php?page=paintops-settings' ) );
        ?>"><?php 
        esc_html_e( 'Settings', 'paintops' );
        ?></a> &middot; <?php 
    }
    ?><button type="button" class="po-side-prefs-toggle" id="poSidePrefsToggle" aria-expanded="false" aria-controls="poSidePrefs"><?php 
    esc_html_e( 'Page Settings', 'paintops' );
    ?><svg class="po-side-chev" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></button></span>
			<?php 
    // THE SAME TWO PER-PERSON SWITCHES THE PHONE SHEET HAS (audit
    // 2026-10-26 P2-7, decision 4): a laptop had no way to set
    // Larger text (it is on by default on a new install and the
    // job card's gear is gone) or to pick the maps app. The zoom
    // itself applies on phones only; the sidebar label says so.
    ?>
			<div class="po-side-prefs" id="poSidePrefs" hidden>
				<?php 
    echo wp_kses( ( function_exists( 'paintops_render_text_size_toggle' ) ? paintops_render_text_size_toggle( 'sidebar' ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
				<?php 
    echo wp_kses( ( function_exists( 'paintops_render_directions_provider_choice' ) ? paintops_render_directions_provider_choice() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?>
			</div>
		</div>
	</aside>
	<?php 
    return ob_get_clean();
}

function paintops_render_shell_topbar() : string {
    $is_staff = function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage();
    $can_new = $is_staff || function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job();
    $u = wp_get_current_user();
    $uname = ( $u && $u->exists() ? ( $u->display_name !== '' ? $u->display_name : $u->user_login ) : '' );
    ob_start();
    ?>
	<header class="po-topbar">
		<button type="button" class="po-side-toggle" id="poSideToggle" aria-label="<?php 
    esc_attr_e( 'Menu', 'paintops' );
    ?>"><?php 
    echo paintops_shell_icon( 'menu' );
    ?></button>
		<span class="po-topbar-spacer"></span>
		<?php 
    // App-wide job search, next to + New (Mike 2026-09-10): the live
    // search box now rides in the top bar on every screen, not just the
    // Jobs page. Staff-only, matching the Search Jobs page.
    ?>
		<?php 
    if ( $is_staff && function_exists( 'paintops_render_jobs_search_box' ) ) {
        ?>
		<?php 
        echo wp_kses( paintops_render_jobs_search_box(), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
		<?php 
    }
    ?>
		<?php 
    if ( $uname !== '' ) {
        ?><span class="po-topbar-who"><?php 
        esc_html_e( 'Logged in as', 'paintops' );
        ?> <strong translate="no" class="notranslate"><?php 
        echo esc_html( $uname );
        ?></strong></span><?php 
    }
    ?>
		<?php 
    if ( $is_staff ) {
        ?>
		<details class="po-new">
			<summary class="po-new-btn"><?php 
        echo paintops_shell_icon( 'plus' );
        ?> New</summary>
			<div class="po-new-menu">
				<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>"><?php 
        echo paintops_shell_icon( 'newjob' );
        ?><span><?php 
        esc_html_e( 'New Request / Job', 'paintops' );
        ?></span></a>
				<a href="<?php 
        echo esc_url( paintops_admin_url( [
            'newReceipt' => 1,
        ] ) );
        ?>"><?php 
        echo paintops_shell_icon( 'receipt' );
        ?><span><?php 
        esc_html_e( 'File a Receipt', 'paintops' );
        ?></span></a>
			</div>
		</details>
		<?php 
    } elseif ( $can_new ) {
        ?>
		<a class="po-new-btn" href="<?php 
        echo esc_url( paintops_admin_url( [
            'newJob' => 1,
        ] ) );
        ?>"><?php 
        echo paintops_shell_icon( 'plus' );
        ?> New</a>
		<?php 
    }
    ?>
	</header>
	<?php 
    return ob_get_clean();
}

/**
 * Main job manager function (shortcode + page renderer)
 */
function paintops_fetch_csjobs() {
    global $wpdb;
    // A Painter/Helper account can't pass the staff gate just below (they
    // only have 'read'), but they still need to: open the single job link
    // emailed to them the day before a job (?viewEid=X), add before/after
    // or damage photos to it (?jobPhotos=X), log an expense + receipt for
    // something they bought on-site (?jobAddReceipt=X), and, if their
    // individual PaintClarity > Painters/Helpers permissions allow it (see
    // paintops_worker_has_permission()), create a new job/quote
    // (?newJob=1), create a quote for a job they're on (?estimates=1),
    // or view financials (?jobFinancials=X, ?profits=1, ?jobRanks=1).
    // Every one of these is checked against the specific per-job or
    // per-user permission it needs; nothing else in this function (the
    // job list, another job, another worker's financials, customers,
    // calendar) is reachable for them.
    if ( is_user_logged_in() && !paintops_user_can_manage() ) {
        $workerJobId = 0;
        $allowedKey = '';
        if ( isset( $_GET['viewEid'] ) && (int) $_GET['viewEid'] > 0 ) {
            $workerJobId = (int) $_GET['viewEid'];
            $allowedKey = 'viewEid';
        } elseif ( isset( $_GET['jobPhotos'] ) && (int) $_GET['jobPhotos'] > 0 ) {
            $workerJobId = (int) $_GET['jobPhotos'];
            $allowedKey = 'jobPhotos';
        } elseif ( isset( $_GET['jobAddReceipt'] ) && (int) $_GET['jobAddReceipt'] > 0 ) {
            $workerJobId = (int) $_GET['jobAddReceipt'];
            $allowedKey = 'jobAddReceipt';
        } elseif ( isset( $_GET['jobComms'] ) && (int) $_GET['jobComms'] > 0 ) {
            // Communications. A worker reaching this gets the record-it
            // form and NOT the history; that split lives in
            // paintops_render_job_communications(), so the gate here is
            // the ordinary per-job check every worker route uses.
            $workerJobId = (int) $_GET['jobComms'];
            $allowedKey = 'jobComms';
        } elseif ( isset( $_GET['jobPulse'] ) && (int) $_GET['jobPulse'] > 0 ) {
            // Job Pulse is the same money as Financials read a different
            // way, so it passes through the same per-job check and never
            // a looser one.
            $workerJobId = (int) $_GET['jobPulse'];
            $allowedKey = 'jobPulse';
        } elseif ( isset( $_GET['jobFinancials'] ) && (int) $_GET['jobFinancials'] > 0 ) {
            $workerJobId = (int) $_GET['jobFinancials'];
            $allowedKey = 'jobFinancials';
        } elseif ( isset( $_GET['estimates'] ) && (int) ($_GET['jobID'] ?? 0) > 0 ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
            $workerJobId = (int) $_GET['jobID'];
            $allowedKey = 'estimates';
        }
        $workerAllowed = $workerJobId > 0 && function_exists( 'paintops_user_can_view_job' ) && paintops_user_can_view_job( $workerJobId );
        // The permission-gated routes below have no existing job to check
        // against (a brand-new job doesn't exist yet; Help, the vehicle log
        // and File a Receipt are business-wide), so they're evaluated
        // separately from the per-job check above.
        $workerCanCreateJob = !$workerAllowed && isset( $_GET['newJob'] ) && !isset( $_GET['editEid'] ) && function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job();
        if ( $workerCanCreateJob ) {
            $allowedKey = 'newJob';
        }
        // PROFITS AND RANKINGS ARE NO LONGER REACHABLE BY A PAINTER/HELPER
        // (2026-09-20 painter audit). They used to be, gated on
        // paintops_user_can_view_financials() alone.
        //
        // THE FLAW WAS THAT THOSE ARE THE ONLY TWO FINANCIAL ROUTES WITH NO
        // JOB ID IN THEM. Every other one (jobFinancials, jobPulse,
        // jobInvoice) names a job, so paintops_user_can_view_job() scopes it
        // to that worker's own assignments and the per-job promise holds.
        // profits=1 and jobRanks=1 name nothing, so there was nothing to
        // scope by, and a painter with "Can manage financials" ticked saw
        // the whole book: year-to-date profit and margin for the business,
        // rankings across every job including ones they were never on, and a
        // Profit by Worker table listing each crew member's hours and profit
        // share. The permission's own tooltip promised the opposite ("only
        // for jobs this person is assigned to").
        //
        // The permission still does what it says: full financial access to
        // the jobs they are assigned to. It no longer means the business's
        // books. DO NOT ADD A JOB-LESS FINANCIAL ROUTE TO A WORKER'S ALLOWED
        // KEYS; if one is ever wanted, it has to filter by assignment itself.
        $workerCanViewFinancials = false;
        // Help is routable for a worker (2026-09-20 painter audit). The
        // sidebar has always shown it to everyone, but the worker router had
        // no branch for it, so a painter clicking Help silently got My Jobs
        // back. paintops_render_help_center() already gates its own setup
        // checklist on manage_options, so a worker sees only the guides link.
        // Resources too (Mike 2026-10-19): the list is read-only for
        // anyone without manage_options (paintops_display_resources()
        // gates the add form and the AI suggestions itself).
        $workerCanSeeHelp = !$workerAllowed && !$workerCanCreateJob && (isset( $_GET['help'] ) || isset( $_GET['resources'] ));
        if ( $workerCanSeeHelp ) {
            $allowedKey = ( isset( $_GET['help'] ) ? 'help' : 'resources' );
        }
        // Vehicle log is business-wide (each worker logs their own trips/
        // expenses), so like Profits it has no per-job check, just the
        // Painter/Helper-or-staff gate in paintops_user_can_use_vehicle_log().
        $workerCanUseVehicle = !$workerAllowed && !$workerCanCreateJob && !$workerCanViewFinancials && isset( $_GET['vehicle'] ) && function_exists( 'paintops_user_can_use_vehicle_log' ) && paintops_user_can_use_vehicle_log();
        if ( $workerCanUseVehicle ) {
            $allowedKey = 'vehicle';
        }
        // File a Receipt (2026-09-14): business-wide like the vehicle log, so
        // it carries no job id to check. The page itself computes which of
        // the three destinations this person can reach and scopes its job
        // list through paintops_user_can_add_job_receipt(), so any logged-in
        // worker may open it; someone with nothing available gets an empty
        // state rather than a permission error.
        $workerCanFileReceipt = !$workerAllowed && !$workerCanCreateJob && !$workerCanViewFinancials && !$workerCanUseVehicle && !$workerCanSeeHelp && isset( $_GET['newReceipt'] );
        if ( $workerCanFileReceipt ) {
            $allowedKey = 'newReceipt';
        }
        // My Hours (2026-07-19): a worker's own logged hours/pay. Always
        // available to any logged-in worker, it can ONLY ever show their
        // own rows (the renderer is called with get_current_user_id(),
        // the request carries no user id to tamper with).
        if ( !$workerAllowed && !$workerCanCreateJob && !$workerCanViewFinancials && !$workerCanUseVehicle && !$workerCanFileReceipt && !$workerCanSeeHelp && isset( $_GET['myHours'] ) ) {
            ob_start();
            require __DIR__ . '/job-style.php';
            echo wp_kses( paintops_render_app_nav( '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_worker_hours' ) ? paintops_render_worker_hours( get_current_user_id() ) : '<p>' . esc_html__( 'Hours view unavailable.', 'paintops' ) . '</p>' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( !$workerAllowed && !$workerCanCreateJob && !$workerCanViewFinancials && !$workerCanUseVehicle && !$workerCanFileReceipt && !$workerCanSeeHelp ) {
            // No specific job/action matched. This is a worker's HOME, not
            // an error (2026-07-19, pre-launch audit P0 #5): before this, a
            // default worker who typed the app's base URL or tapped "Jobs"
            // in the nav got "You do not have access to this job." as their
            // very first screen, and their only path to any job was the
            // deep link in the night-before email. Render "My Jobs"
            // (today / upcoming / needs-attention, see
            // paintops_render_worker_home() in job-view.php) plus links to
            // anything their individual permissions unlock.
            $can_create_job_general = function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job();
            ob_start();
            require __DIR__ . '/job-style.php';
            echo wp_kses( paintops_render_app_nav( 'dashboard' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_worker_home' ) ? paintops_render_worker_home( get_current_user_id() ) : '<div class="job-form"><h2>PaintClarity ' . esc_html( ( function_exists( 'paintops_edition_label' ) ? paintops_edition_label() : '' ) ) . '</h2></div>' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // A BUTTON, NOT A BULLETED LIST (2026-09-20 painter audit).
            //
            // This used to be a <ul> inside a .job-form that paints no card on
            // this screen, so it rendered as a lone disc bullet floating in
            // ~660px of empty space under the job list, reading as leftover
            // markup rather than an action. It also carried a second item,
            // "Profits", which both duplicated the sidebar and pointed at a
            // business-wide page a painter should not have; that route is gone
            // (see the worker router above), so the only thing left here is
            // the one action a painter with "Can create jobs" can take.
            //
            // Rendered only for a painter who actually holds that permission;
            // a default painter still sees nothing after their job list.
            if ( $can_create_job_general ) {
                echo '<p style="margin:18px 0 0;"><a class="paintops-btn paintops-btn-primary" href="' . esc_url( paintops_admin_url( [
                    'newJob' => 1,
                ] ) ) . '">' . esc_html__( '+ New', 'paintops' ) . '</a></p>';
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        // Close off a parameter-pollution hole: several branches further
        // down in this function trust a $_GET key being present with no
        // capability check of their own (Calendar, for instance, has none
        // at all). Without this, a worker could pair an allowed key with
        // an unrelated one in the same query string (e.g.
        // "?jobPhotos=<their job>&calendar=1") and reach a page meant to
        // be staff-only. Scrub every other recognized routing key so only
        // the one this worker was actually just cleared for survives.
        foreach ( [
            'viewEid',
            'jobPhotos',
            'jobAddReceipt',
            'jobPulse',
            'jobComms',
            'jobHours',
            'jobPayments',
            'jobFinancials',
            'jobInvoice',
            'estimates',
            'newJob',
            'editEid',
            'profits',
            'jobRanks',
            'calendar',
            'customers',
            'resources',
            'pipeline',
            'timeOff',
            'vehicle',
            'scheduleFollowUp',
            'jobSearch',
            'myHours',
            'help',
            'newReceipt',
            'prodRates',
            'leads',
            'business',
            'expenses',
            'checkup',
            'visualizer',
            'notes',
            'requestPerf',
            'jobInvoice'
        ] as $routingKey ) {
            if ( $routingKey !== $allowedKey ) {
                unset($_GET[$routingKey]);
            }
        }
        // ?viewEid= gets its own dedicated painter-safe card here (no edit
        // links, no financial data) rather than falling through to the
        // staff routing below. The other allowed routes fall through on
        // purpose, the same branches staff use further down already
        // re-check this exact per-job or per-user permission themselves
        // (see paintops_user_can_manage_job_photos() /
        // paintops_user_can_add_job_receipt() / paintops_user_can_view_financials() /
        // paintops_user_can_create_quote()), so reusing that routing avoids
        // maintaining two copies of the same render logic.
        if ( $allowedKey === 'viewEid' ) {
            ob_start();
            require __DIR__ . '/job-style.php';
            echo wp_kses( paintops_render_app_nav( 'dashboard' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // Worker "Mark Complete" (2026-07-19): an assigned painter can
            // close out an active job from the field, which is exactly when
            // it's known. Guarded by the same per-job assignment check as
            // the page itself + a job-scoped nonce; one-way (only staff can
            // un-complete, via the edit form) and the owner is emailed so
            // completion can trigger invoicing. Runs BEFORE render so the
            // page shows the new state.
            if ( isset( $_POST['paintops_worker_complete'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_worker_complete_nonce'] ?? '' ) ), 'paintops_worker_complete_' . $workerJobId ) && (int) ($_POST['job_id'] ?? 0) === $workerJobId ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
                // One shared routine for the live button and the offline
                // queue (backlog 3): see paintops_worker_mark_job_complete().
                $completion = paintops_worker_mark_job_complete( $workerJobId );
                if ( $completion['status'] === 'error' ) {
                    echo '<div class="paintops-notice is-error" style="margin:0 0 12px;">' . esc_html__( 'The job could not be marked complete. Please try again or contact the office.', 'paintops' ) . '</div>';
                } elseif ( $completion['status'] === 'completed' ) {
                    echo '<div class="paintops-notice ' . (( $completion['mail'] ? 'is-success' : 'is-warning' )) . '" style="margin:0 0 12px;">' . esc_html( $completion['message'] ) . '</div>';
                }
            }
            if ( function_exists( 'paintops_render_worker_job_view' ) ) {
                echo wp_kses( paintops_render_worker_job_view( $workerJobId ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                echo '<p>' . esc_html__( 'Job view unavailable.', 'paintops' ) . '</p>';
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
    } elseif ( !is_user_logged_in() ) {
        // Defense in depth: paintops_render_app() already gates the page
        // this shortcode normally renders on, but the shortcode itself is
        // also registered globally and could be embedded elsewhere, or hit
        // directly by a direct request. Never show job/customer/financial
        // data to anyone not logged in.
        return ( function_exists( 'paintops_login_required_box' ) ? paintops_login_required_box() : '<div class="paintops-login-required" data-po-signed-out="1"><p>' . esc_html__( 'Please log in to access PaintClarity.', 'paintops' ) . '</p></div>' );
    }
    ob_start();
    require __DIR__ . '/job-style.php';
    // Prevents all jobs, email, phone API from running.
    if ( isset( $_GET['resources'] ) || isset( $_GET['calendar'] ) || isset( $_GET['jobRanks'] ) || isset( $_GET['profits'] ) || isset( $_GET['customers'] ) || isset( $_GET['newJob'] ) || isset( $_GET['viewEid'] ) && $_GET['viewEid'] > 0 || isset( $_GET['editEid'] ) || isset( $_GET['estimates'] ) || isset( $_GET['timeOff'] ) || isset( $_GET['pipeline'] ) || isset( $_GET['jobPulse'] ) || isset( $_GET['jobComms'] ) || isset( $_GET['jobHours'] ) || isset( $_GET['jobPayments'] ) || isset( $_GET['jobFinancials'] ) || isset( $_GET['jobInvoice'] ) || isset( $_GET['jobPhotos'] ) || isset( $_GET['jobAddReceipt'] ) || isset( $_GET['scheduleFollowUp'] ) || isset( $_GET['jobSearch'] ) || isset( $_GET['vehicle'] ) || isset( $_GET['business'] ) || isset( $_GET['checkup'] ) || isset( $_GET['help'] ) || isset( $_GET['expenses'] ) || isset( $_GET['visualizer'] ) || isset( $_GET['notes'] ) || isset( $_GET['newReceipt'] ) || isset( $_GET['prodRates'] ) || isset( $_GET['requestPerf'] ) || isset( $_GET['leads'] ) ) {
        $actionSelected = 1;
        $active_nav = '';
        if ( isset( $_GET['calendar'] ) ) {
            $active_nav = 'calendar';
        } elseif ( isset( $_GET['expenses'] ) ) {
            $active_nav = 'expenses';
        } elseif ( isset( $_GET['visualizer'] ) ) {
            $active_nav = 'visualizer';
        } elseif ( isset( $_GET['notes'] ) ) {
            $active_nav = 'notes';
        } elseif ( isset( $_GET['resources'] ) ) {
            $active_nav = 'resources';
        } elseif ( isset( $_GET['profits'] ) ) {
            $active_nav = 'profits';
        } elseif ( isset( $_GET['prodRates'] ) ) {
            $active_nav = 'prodRates';
        } elseif ( isset( $_GET['customers'] ) ) {
            $active_nav = 'customers';
        } elseif ( isset( $_GET['leads'] ) ) {
            $active_nav = 'leads';
        } elseif ( isset( $_GET['vehicle'] ) ) {
            $active_nav = 'vehicle';
        } elseif ( isset( $_GET['business'] ) ) {
            $active_nav = 'business';
        } elseif ( isset( $_GET['checkup'] ) ) {
            $active_nav = 'checkup';
        } elseif ( isset( $_GET['help'] ) ) {
            $active_nav = 'help';
        } elseif ( isset( $_GET['newJob'] ) ) {
            $active_nav = 'newJob';
        } else {
            // Everything else this big if-condition covers just above
            // (viewEid, editEid, estimates, jobPhotos,
            // jobAddReceipt, jobFinancials, scheduleFollowUp) is a single
            // job's own sub-page, none of them are a separate nav
            // destination, they're all just "inside a job," so the Jobs tile
            // stays highlighted here the same way it already does for
            // newJob, instead of leaving the nav bar showing nothing active.
            $active_nav = 'dashboard';
        }
        echo wp_kses( paintops_render_app_nav( $active_nav ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        // Request Performance, its own page (Mike 2026-09-19). Deliberately not
        // in the menu: it is reached from the teaser on the New Quote screen.
        // Same gate and the same paintops_get_quote_stats() call as the card
        // always used, so the numbers cannot drift from what Jobs used to show.
        if ( isset( $_GET['requestPerf'] ) ) {
            echo wp_kses( paintops_render_app_nav( 'dashboard' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( paintops_screen_title( 'Request Performance' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_request_perf_page' ) ? paintops_render_request_perf_page() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['estimates'] ) ) {
            // ?estimates=1 on its own has no quote to show and no job to start
            // one for, so estimates.php rendered app chrome and nothing else:
            // a blank canvas with no heading. Not reachable from the nav, but a
            // bookmark, a shared link or a trimmed URL lands here, and a blank
            // page reads as broken rather than as a page needing context.
            // (2026-09-15.)
            //
            // EVERY WAY IN HAS TO BE LISTED HERE. (2026-09-15, same day, found
            // in Mike's Pro test: "Email a quote produces an issue.") The first
            // version of this guard knew about jobID and viewID only, so
            // ?estimates=1&csaction=send&getEstId=N, which is how Email Quote is
            // reached from the quote view and straight after a save, carries
            // NEITHER and was swallowed by the helper message. The estimates
            // route has four entry shapes and they are all here:
            //   csaction=create + jobID            new quote / replace
            //   csaction=create + jobID + editEid  revise an existing revision
            //   viewID                             view a quote
            //   csaction=send   + getEstId         email a quote
            // Deliberately keyed on the RECORD ids rather than on csaction: a
            // bare ?estimates=1&csaction=create with no job is still nothing
            // this page can render, and should still land on the message.
            $po_est_job = (int) ($_GET['jobID'] ?? 0);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Recommended -- cast to int, read-only routing
            $po_est_view = (int) ($_GET['viewID'] ?? 0);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Recommended -- cast to int, read-only routing
            $po_est_edit = (int) ($_GET['editEid'] ?? 0);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Recommended -- cast to int, read-only routing
            $po_est_send = (int) ($_GET['getEstId'] ?? 0);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Recommended -- cast to int, read-only routing
            if ( $po_est_job <= 0 && $po_est_view <= 0 && $po_est_edit <= 0 && $po_est_send <= 0 ) {
                echo wp_kses( paintops_screen_title( 'Quotes' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                echo '<div class="cs-financial-box" style="color:#3c434a;"><p style="margin:0 0 10px;">A quote opens from the job it belongs to, so this page needs to know which one.</p>';
                echo wp_kses( '<p style="margin:0;"><a href="' . esc_url( paintops_admin_url() ) . '">Go to Jobs</a> and open a job, then use New Quote or pick an existing quote from its record.</p>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                echo '</div>';
                if ( !is_admin() ) {
                    get_footer();
                    exit;
                }
                return ob_get_clean();
            }
            require __DIR__ . '/estimates.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        // A stripped package keeps only the locked navigation placeholder.
        if ( isset( $_GET['leads'] ) ) {
            if ( function_exists( 'paintops_render_lead_route' ) ) {
                echo wp_kses( paintops_render_lead_route(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                paintops_render_upgrade_notice( 'Quote Requests' );
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['calendar'] ) ) {
            require __DIR__ . '/calendar.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['timeOff'] ) ) {
            echo wp_kses( paintops_screen_title( __( 'Time Off', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/timeoff.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['vehicle'] ) ) {
            echo wp_kses( paintops_screen_title( __( 'Vehicle Log', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/vehicle-log.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['business'] ) ) {
            echo wp_kses( paintops_screen_title( 'Business' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/business.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['expenses'] ) ) {
            echo wp_kses( paintops_screen_title( 'Expenses' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/expenses.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['visualizer'] ) ) {
            echo wp_kses( paintops_screen_title( paintops_spelling( 'Color', 'Colour' ) . ' Visualizer' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( function_exists( 'paintops_render_color_visualizer' ) ) {
                paintops_render_color_visualizer();
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['notes'] ) ) {
            echo wp_kses( paintops_screen_title( 'Business Notes' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/business-notes.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['newReceipt'] ) ) {
            echo wp_kses( paintops_screen_title( __( 'File a Receipt', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/file-receipt.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['checkup'] ) ) {
            // Business Checkup (Mike 2026-07-23): FREE what's-falling-through-
            // the-cracks scans, see includes/business-checkup.php.
            echo wp_kses( paintops_screen_title( 'Business Checkup' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require __DIR__ . '/business-checkup.php';
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobRanks'] ) ) {
            if ( !paintops_user_can_view_financials() ) {
                echo '<p>You do not have permission to view financials.</p>';
            } else {
                // 2026-09-13 audit, B3: this screen rendered no standardized title.
                echo wp_kses( paintops_screen_title( 'Profit Per Hour Rankings' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                require_once __DIR__ . '/job-financials-addon.php';
                require_once __DIR__ . '/job-profit-hour-rankings.php';
                // Guarded since the premium stripping (2026-07-21): the rankings
                // engine is absent from the free build; never fatal a nav route.
                if ( function_exists( 'paintops_render_profit_per_hour_rankings' ) ) {
                    echo wp_kses( paintops_render_profit_per_hour_rankings( 3 ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                } elseif ( function_exists( 'paintops_render_upgrade_notice' ) ) {
                    paintops_render_upgrade_notice( 'Profit Per Hour Rankings', 'See which jobs made you the most (and least) money per hour worked.' );
                } else {
                    echo '<p>Profit Per Hour Rankings is a PaintClarity Pro feature.</p>';
                }
            }
        }
        if ( isset( $_GET['pipeline'] ) ) {
            // 2026-09-13 audit, B3: this screen rendered no standardized title.
            echo wp_kses( paintops_screen_title( 'Pipeline' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require_once __DIR__ . '/job-pipeline.php';
            echo wp_kses( paintops_render_job_pipeline(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobSearch'] ) ) {
            if ( !paintops_user_can_manage() ) {
                echo '<p>You do not have permission to search jobs.</p>';
            } else {
                echo wp_kses( paintops_render_job_search_page(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['prodRates'] ) ) {
            // STAFF ONLY, NOT FINANCIALS-GATED. This screen is square feet and
            // hours, with no revenue, cost, payroll or margin anywhere on it,
            // so it does not sit behind paintops_user_can_view_financials()
            // the way Profits does. It IS business-wide with no job to scope
            // it by, which is why it is staff only rather than open to an
            // assigned painter: the renderer re-checks the same permission.
            require_once __DIR__ . '/production-rates.php';
            echo wp_kses( paintops_render_production_rates_page(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['profits'] ) ) {
            if ( !paintops_user_can_view_financials() ) {
                echo '<p>You do not have permission to view financials.</p>';
            } else {
                // $profitYear is read up here rather than inside the branch below
                // so the screen title can say WHICH year is on screen (2026-09-13
                // visual pass). Same value, same source, just resolved earlier.
                $profitYear = ( !empty( $_GET['profitYear'] ) ? (int) $_GET['profitYear'] : null );
                $profitCtx = ( function_exists( 'paintops_screen_context' ) ? paintops_screen_context( [(string) (( $profitYear ?: (int) current_time( 'Y' ) )), ( $profitYear ? '' : 'year to date' )] ) : '' );
                echo wp_kses( paintops_screen_title( 'Profits', $profitCtx ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                require_once __DIR__ . '/job-financials-addon.php';
                if ( function_exists( 'paintops_render_yearly_financial_dashboard' ) ) {
                    paintops_render_yearly_financial_dashboard( $profitYear );
                } else {
                    // Teaser, not an error (2026-07-21): on a free build the
                    // dashboard renderer may be absent entirely.
                    if ( function_exists( 'paintops_render_upgrade_notice' ) ) {
                        paintops_render_upgrade_notice( 'Profits', 'See yearly gross revenue, profit, margin, and profit-per-hour across your whole business.' );
                    } else {
                        echo '<p>Profits is a PaintClarity Pro feature.</p>';
                    }
                }
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['customers'] ) ) {
            require_once __DIR__ . '/customers.php';
            echo wp_kses( paintops_render_customers_page(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobInvoice'] ) ) {
            $invId = (int) $_GET['jobInvoice'];
            // Every other route in this router leads with a screen title; this
            // one did not, so a missing or unknown id produced a bare sentence
            // floating on the canvas with nothing naming the page. (2026-09-15.)
            echo wp_kses( paintops_screen_title( 'Invoice' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !function_exists( 'paintops_user_can_manage_invoices' ) || !paintops_user_can_manage_invoices() ) {
                echo wp_kses( paintops_permission_denied_box( __( 'this job\'s invoices', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                $invoiceRow = ( function_exists( 'paintops_get_invoice' ) ? paintops_get_invoice( $invId ) : null );
                if ( !$invoiceRow ) {
                    echo '<p>Invoice not found.</p>';
                } else {
                    $invoiceNotice = ( function_exists( 'paintops_process_invoice_owner_action' ) ? paintops_process_invoice_owner_action( $invoiceRow ) : '' );
                    if ( $invoiceNotice !== '' ) {
                        $invoiceRow = paintops_get_invoice( $invId );
                        // reflect status change (e.g. sent)
                    }
                    echo '<a href="' . esc_url( paintops_admin_url( [
                        'jobFinancials' => (int) $invoiceRow->job_id,
                    ] ) ) . '" class="paintops-back-link paintops-noprint"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>Back to Financials</a>';
                    if ( $invoiceNotice !== '' ) {
                        echo wp_kses( '<div class="paintops-noprint">' . $invoiceNotice . '</div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                    echo wp_kses( paintops_render_invoice_document( $invoiceRow, false ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                }
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobFinancials'] ) ) {
            require_once __DIR__ . '/job-financials-addon.php';
            $financialsJobId = (int) $_GET['jobFinancials'];
            if ( !paintops_user_can_view_financials() ) {
                echo wp_kses( paintops_permission_denied_box( __( 'this job\'s financials', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                // Inline "Add Expense" form (the same one the ?jobAddReceipt=
                // page uses) posts here now that it is embedded on the
                // Financials page.
                if ( isset( $_POST['paintops_save_worker_receipt'] ) ) {
                    $financialsExpNotices = paintops_save_worker_expense_receipt( $financialsJobId );
                    foreach ( $financialsExpNotices as $financialsExpNotice ) {
                        echo wp_kses( $financialsExpNotice, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                }
                // Same nonce this page rendered the form with (see
                // paintops_render_job_financial_box()), so this only ever saves
                // the job the form on screen was actually showing.
                if ( isset( $_POST['cs_save_financials_only'] ) ) {
                    $financialsSaveResult = paintops_save_job_financials_from_post( $financialsJobId );
                    if ( !empty( $financialsSaveResult['saved'] ) ) {
                        echo '<div class="paintops-notice is-success">Financials saved.</div>';
                        // The Hours fold below says so too, inside the section (2026-10-30).
                        $GLOBALS['paintops_fin_just_saved'] = true;
                    } elseif ( !empty( $financialsSaveResult['conflict'] ) ) {
                        // Payments or hours changed underneath the open page
                        // (a crew check-out, an online payment, or another
                        // admin), saving the stale snapshot would have wiped
                        // the newer rows (2026-07-23, Mike's concurrency
                        // question). The page below now shows the fresh data.
                        echo '<div class="paintops-form-errors" role="alert"><strong>Not saved: this job\'s payments or hours changed while the page was open</strong> (a crew check-out or an online payment came in). The form below now shows the latest data, please re-apply your edits and save again.</div>';
                    } else {
                        // Expired nonce (page open too long), permission, or
                        // lapsed Pro: the submit did NOT save. Say so instead
                        // of a false success (2026-07-22 audit).
                        echo '<div class="paintops-form-errors" role="alert"><strong>Those changes were not saved.</strong> This page had been open too long, so the save was rejected for safety. The form below shows what is actually stored, please re-apply your edits and save again.</div>';
                    }
                    foreach ( $financialsSaveResult['notices'] ?? [] as $financialsSaveNotice ) {
                        echo wp_kses( $financialsSaveNotice, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                }
                if ( function_exists( 'paintops_process_job_receipts_post' ) ) {
                    require_once __DIR__ . '/job-photos.php';
                    $receiptsStatusMsg = paintops_process_job_receipts_post( $financialsJobId );
                    if ( $receiptsStatusMsg !== '' ) {
                        echo wp_kses( $receiptsStatusMsg, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                }
                $financialsJobRow = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $financialsJobId ) );
                if ( !$financialsJobRow ) {
                    echo '<p>Job not found.</p>';
                } else {
                    $financialsIsJobType = paintops_job_record_label( (int) $financialsJobRow->jobType, (int) $financialsJobRow->isBid, (string) $financialsJobRow->quote_label );
                    $financialsCategory = ( function_exists( 'paintops_get_category_details' ) ? paintops_get_category_details( (int) $financialsJobRow->jobCat, 0 ) : '' );
                    // The card first, then a short title (audit 2026-10-26 P3, decision
                    // 16a): the card names the job and the customer, so the title does
                    // not, and the old "Customer / Scheduled" box is gone.
                    echo wp_kses( paintops_render_job_actions_bar( $financialsJobRow, 'financials' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    echo wp_kses( paintops_screen_title( 'Financials', '', 'financials' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    // Requests have no financials (Mike 2026-07-23): whether
                    // reached from the record or straight from the admin menu,
                    // this page just explains when financials will exist,
                    // instead of tiles/accordions that read like real money.
                    if ( (int) $financialsJobRow->jobType !== 2 ) {
                        echo '<div class="cs-financial-box"><p style="margin:0 0 8px;font-weight:600;">Nothing to track yet.</p><p style="margin:0;color:var(--po-text-muted,#777);">Financials &amp; profitability, payments, invoices, expenses, and hours, will appear here once this ' . esc_html( strtolower( $financialsIsJobType ) ) . ' is won and becomes a Job. Win it from the record\'s page ("Mark as Won, convert to Job") or from the Job Board.</p></div>';
                        if ( !is_admin() ) {
                            get_footer();
                            exit;
                        }
                        return ob_get_clean();
                    }
                    paintops_render_job_financial_box( $financialsJobId );
                }
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobHours'] ) ) {
            // The free hours log (job-hours.php). Staff only; the worker
            // pre-router above already scrubbed it for painters.
            $hoursJobId = (int) $_GET['jobHours'];
            if ( !function_exists( 'paintops_render_job_hours_page' ) ) {
                echo '<p>The hours log is not available.</p>';
            } else {
                paintops_render_job_hours_page( $hoursJobId );
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobPayments'] ) ) {
            // The free payment log (job-payments.php). Money access only; the
            // page checks paintops_user_can_view_financials() itself.
            $paymentsJobId = (int) $_GET['jobPayments'];
            if ( !function_exists( 'paintops_render_job_payments_page' ) ) {
                echo '<p>The payment log is not available.</p>';
            } else {
                paintops_render_job_payments_page( $paymentsJobId );
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobComms'] ) ) {
            $commsJobId = (int) $_GET['jobComms'];
            if ( !function_exists( 'paintops_render_job_communications' ) ) {
                echo '<p>The communications log is not available.</p>';
            } else {
                paintops_render_job_communications( $commsJobId );
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobPulse'] ) ) {
            $pulseJobId = (int) $_GET['jobPulse'];
            // Job Pulse is Pro: the check and the page are stripped from Free (backlog 4).
            $po_pulse_ok = false;
            if ( !paintops_user_can_view_financials() ) {
                echo wp_kses( paintops_permission_denied_box( __( 'this job\'s figures', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } elseif ( !$po_pulse_ok ) {
                // Free build: the whole feature is stripped, so the route
                // exists but has nothing to render. Say so plainly rather
                // than 404-ing a link the user just clicked. The licence check
                // covers a Pro build whose licence lapsed: the function still
                // exists there, and it used to keep working while Financials,
                // Profits and Business locked (audit 2026-09-29).
                echo '<p>Job Pulse is a PaintClarity Pro feature.</p>';
            } else {
                // end paintops_fs()->is__premium_only()
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        // Paint Colors used to be its own destination page (?jobPaintColors=X,
        // same "own page" pattern as Financials/Photos above). Mike's call was
        // that a simple color/area/quantity table didn't need a whole extra
        // page, so it's now embedded directly in the Job Edit form instead
        // (see the editEid branch further down, paintops_render_job_paint_colors_box()
        // call). A stale bookmark/link to the old URL just falls through to the
        // normal Jobs list below rather than erroring.
        if ( isset( $_GET['jobPhotos'] ) ) {
            require_once __DIR__ . '/job-photos.php';
            $photosJobId = (int) $_GET['jobPhotos'];
            if ( !function_exists( 'paintops_user_can_manage_job_photos' ) || !paintops_user_can_manage_job_photos( $photosJobId ) ) {
                echo wp_kses( paintops_permission_denied_box( __( 'this job\'s photos', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                $photosStatusMsg = paintops_process_job_photos_post( $photosJobId );
                if ( $photosStatusMsg !== '' ) {
                    echo wp_kses( $photosStatusMsg, paintops_kses_allowed_html(), paintops_kses_protocols() );
                }
                $photosJobRow = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $photosJobId ) );
                if ( !$photosJobRow ) {
                    echo '<p>Job not found.</p>';
                } else {
                    $photosIsJobType = paintops_job_record_label( (int) $photosJobRow->jobType, (int) $photosJobRow->isBid, (string) $photosJobRow->quote_label );
                    $photosCategory = ( function_exists( 'paintops_get_category_details' ) ? paintops_get_category_details( (int) $photosJobRow->jobCat, 0 ) : '' );
                    // The card first, then a short title (decision 16a); the customer box is gone.
                    echo wp_kses( paintops_render_job_actions_bar( $photosJobRow, 'photos' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    echo wp_kses( paintops_screen_title( __( 'Notes & Photos', 'paintops' ), '', 'photos' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    if ( function_exists( 'paintops_render_job_notes_box' ) ) {
                        paintops_render_job_notes_box( $photosJobId );
                    } else {
                        paintops_render_job_photos_box( $photosJobId );
                    }
                }
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['jobAddReceipt'] ) ) {
            require_once __DIR__ . '/job-financials-addon.php';
            require_once __DIR__ . '/job-photos.php';
            $addReceiptJobId = (int) $_GET['jobAddReceipt'];
            if ( !function_exists( 'paintops_user_can_add_job_receipt' ) || !paintops_user_can_add_job_receipt( $addReceiptJobId ) ) {
                echo wp_kses( paintops_permission_denied_box( __( 'receipts on this job', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                if ( isset( $_POST['paintops_save_worker_receipt'] ) ) {
                    $addReceiptNotices = paintops_save_worker_expense_receipt( $addReceiptJobId );
                    $addReceiptHtml = '';
                    foreach ( $addReceiptNotices as $addReceiptNotice ) {
                        $addReceiptHtml .= wp_kses( $addReceiptNotice, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                    // Saved: come back by GET with the notices (redirect after
                    // post, 2026-10-26). A failed save prints inline, values kept.
                    if ( strpos( $addReceiptHtml, 'is-success' ) !== false && function_exists( 'paintops_save_and_go' ) ) {
                        paintops_save_and_go( [
                            'jobAddReceipt' => (int) $addReceiptJobId,
                        ], $addReceiptHtml );
                    }
                    echo $addReceiptHtml;
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses()'d above
                }
                if ( function_exists( 'paintops_process_job_receipts_post' ) ) {
                    $addReceiptDeleteMsg = paintops_process_job_receipts_post( $addReceiptJobId );
                    if ( $addReceiptDeleteMsg !== '' ) {
                        echo wp_kses( $addReceiptDeleteMsg, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                }
                $addReceiptJobRow = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $addReceiptJobId ) );
                if ( !$addReceiptJobRow ) {
                    echo '<p>Job not found.</p>';
                } else {
                    $addReceiptIsJobType = paintops_job_record_label( (int) $addReceiptJobRow->jobType, (int) $addReceiptJobRow->isBid, (string) $addReceiptJobRow->quote_label );
                    $addReceiptCategory = ( function_exists( 'paintops_get_category_details' ) ? paintops_get_category_details( (int) $addReceiptJobRow->jobCat, 0 ) : '' );
                    // The card first, then a short title (decision 16a); the customer box is gone.
                    echo wp_kses( paintops_render_job_actions_bar( $addReceiptJobRow, 'expense' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    echo wp_kses( paintops_screen_title( __( 'Add Expense', 'paintops' ), '', 'expense' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    paintops_render_worker_add_receipt_box( $addReceiptJobId );
                    if ( function_exists( 'paintops_render_job_receipts_box' ) ) {
                        // Show the vendor/category/amount columns only to someone
                        // allowed to see money (Administrator, or a worker with the
                        // view_financials opt-in); a plain Painter/Helper still sees
                        // only which receipt goes where, never the dollar amounts,
                        // same privacy rule the rest of the app uses. Expense logging
                        // itself is free, so this list is reachable on the free tier.
                        $addReceiptShowCosts = function_exists( 'paintops_user_can_view_financials' ) && paintops_user_can_view_financials();
                        paintops_render_job_receipts_box( $addReceiptJobId, $addReceiptShowCosts, false );
                        // no "Manage or Add Expenses" button, it linked to this same page (Mike 2026-07-22)
                    }
                }
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['scheduleFollowUp'] ) ) {
            // 2026-09-13 audit, B3: this screen rendered no standardized title.
            echo wp_kses( paintops_screen_title( 'Schedule Follow-Up' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require_once __DIR__ . '/job-followups.php';
            paintops_render_schedule_followup_form( (int) $_GET['scheduleFollowUp'] );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['help'] ) ) {
            echo wp_kses( paintops_screen_title( __( 'Help', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( function_exists( 'paintops_render_help_center' ) ) {
                paintops_render_help_center();
            }
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
        if ( isset( $_GET['resources'] ) ) {
            echo wp_kses( paintops_screen_title( __( 'Resources', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            require_once __DIR__ . '/resource-links.php';
            echo wp_kses( paintops_display_resources(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !is_admin() ) {
                get_footer();
                exit;
            }
            return ob_get_clean();
        }
    } else {
        $actionSelected = 0;
    }
    // ===================================================
    // Handle new job submission
    // ===================================================
    if ( (isset( $_POST['newjob'] ) || isset( $_POST['editjobId'] )) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_job_nonce'] ?? '' ) ), 'paintops_save_job' ) && (paintops_user_can_manage() || isset( $_POST['newjob'] ) && !isset( $_POST['editjobId'] ) && function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job()) && (!function_exists( 'paintops_once_check' ) || paintops_once_check()) ) {
        if ( isset( $_POST['editjobId'] ) ) {
            $editJobId = intval( $_POST['editjobId'] );
        }
        $required_fields = [
            'jobCat'             => 'Job Type',
            'custFirst'          => 'First Name',
            'custLast'           => 'Last Name',
            'custServiceAddress' => 'Service Address',
            'custServiceCity'    => 'City',
            'custServiceZip'     => 'Zip',
            'custPhone'          => 'Customer Phone',
            'jobDesc'            => 'Job Description',
        ];
        $missing_fields = [];
        $clean_input = [];
        $formErr = '';
        foreach ( $required_fields as $field => $label ) {
            // wp_unslash BEFORE sanitizing (Mike 2026-07-23: the job view
            // showed \' for apostrophes): WP slashes ALL request data, so
            // without this, names/addresses/descriptions were stored as
            // "O\'Brien". Same fix the Add Expense vendor got 2026-07-22.
            $value = trim( wp_unslash( $_POST[$field] ?? '' ) );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only length-checked here, sanitized per field type immediately below (sanitize_textarea_field for jobDesc, sanitize_text_field for the rest)
            if ( $value === '' ) {
                $missing_fields[] = $label;
            } else {
                if ( $field == 'jobDesc' ) {
                    $clean_input[$field] = sanitize_textarea_field( $value );
                } else {
                    $clean_input[$field] = sanitize_text_field( $value );
                }
            }
        }
        if ( $missing_fields ) {
            echo '<div class="paintops-form-errors" role="alert" tabindex="-1"><strong>Missing required fields:</strong> ' . esc_html( implode( ', ', $missing_fields ) ) . '</div>';
        }
        // Create variables for fields. Explicit loop instead of extract()
        // (2026-07-22, Plugin Check flags extract; $clean_input is fully
        // sanitized above, this is a like-for-like replacement).
        foreach ( $clean_input as $paintops_ci_key => $paintops_ci_val ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- keys come from the fixed $clean_input field whitelist built above, never user-chosen names, so no global (incl. $wpdb) can be overwritten.
            ${$paintops_ci_key} = $paintops_ci_val;
        }
        // Extra fields
        $custEmail = sanitize_email( wp_unslash( $_POST['custEmail'] ?? '' ) );
        // Not in $required_fields above, State is optional (unlike
        // Address/City/Zip), so a job saved without it never blocks on a
        // "missing field" error.
        // See paintops_state_case(). Uppercase only where the country writes
        // the field as a code, so a UK county keeps its own casing.
        $custServiceState = paintops_state_case( sanitize_text_field( wp_unslash( $_POST['custServiceState'] ?? '' ) ) );
        $reqWorkersArr = array_map( 'absint', (array) wp_unslash( $_POST['reqWorkers'] ?? [] ) );
        //$reqWorkersArr = $_POST['reqWorkers']; // How many workers are required to be there?
        $reqWorkers = '';
        $reqWorkersCount = 0;
        $reqWorkerIds = [];
        if ( is_array( $reqWorkersArr ) ) {
            foreach ( $reqWorkersArr as $reqWorker ) {
                $reqWorkerIds[] = intval( $reqWorker );
            }
        }
        // A Painter/Helper creating this job via the "Can create jobs"
        // permission isn't shown (or wouldn't necessarily check) their own
        // name in the Workers checklist above, without being added here,
        // they'd have no way to view the job they just created at all
        // (paintops_user_can_view_job() only allows an assigned worker
        // through). Staff aren't affected: paintops_user_can_manage()
        // already gives them full access regardless of reqWorkers.
        if ( !paintops_user_can_manage() && isset( $_POST['newjob'] ) ) {
            $reqWorkerIds[] = get_current_user_id();
        }
        foreach ( array_unique( array_filter( $reqWorkerIds ) ) as $reqWorker ) {
            $reqWorkers .= '#' . $reqWorker . '#';
            $reqWorkersCount += 1;
        }
        //$reqWorkers = $reqWorker;
        // Paintable area: BLANK STAYS NULL. A job nobody measured is not a
        // job of size zero, and only non-null rows feed a measured rate.
        //
        // STORED IN SQ FT, TYPED IN THE SITE'S UNIT. The field above this
        // form is labelled Sq Meters on a metric site, so the typed number
        // is converted on the way in and back again on the way out (see
        // the $paintableSqft redisplay block further down). The column is
        // one unit on every install; see paintops_area_to_storage().
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- cast to a number below, sanitization not applicable
        $po_area_raw = trim( (string) ($_POST['paintableSqft'] ?? '') );
        $paintableSqft = ( $po_area_raw === '' ? null : max( 0, (float) $po_area_raw ) );
        if ( $paintableSqft !== null && $paintableSqft <= 0 ) {
            $paintableSqft = null;
        }
        if ( $paintableSqft !== null && function_exists( 'paintops_area_to_storage' ) ) {
            $paintableSqft = round( paintops_area_to_storage( (float) $paintableSqft ), 2 );
        }
        $reqDays = max( 1, intval( $_POST['reqDays'] ?? 1 ) );
        // How many days are required for the job? Field only shows once "Job" is picked (see updateJobOnlyFieldsVisibility() below); floors to 1 so a quote/estimate/bid saved without it never ends up at 0.
        // Interior/Exterior: not mutually exclusive, a full repaint
        // checks both. Used to filter the Job Category's Scope Components
        // checklist on the New/Edit Quote screen down to what's actually
        // relevant to this job (see estimates.php).
        $scopeInterior = ( !empty( $_POST['scopeInterior'] ) ? 1 : 0 );
        $scopeExterior = ( !empty( $_POST['scopeExterior'] ) ? 1 : 0 );
        // Master Notes: single free-form crew-reference note (materials,
        // door code, parking, pets, quiet hours, etc.). Multi-line free
        // text, so sanitize_textarea_field (keeps newlines, strips tags).
        $master_notes = sanitize_textarea_field( wp_unslash( $_POST['master_notes'] ?? '' ) );
        // Exclude this job from the Business Financial Report + tax totals.
        $exclude_from_reports = ( !empty( $_POST['exclude_from_reports'] ) ? 1 : 0 );
        // Per-job tax tag. The form posts a checkbox plus, when the
        // business has more than one rate configured, which rate. What is
        // STORED is the rate and the name themselves, not a pointer into
        // the settings, so a rate change or a renamed jurisdiction never
        // rewrites a job that was already tagged (see the PER-JOB SALES
        // TAX block in paintops.php). A rate the settings no longer offer
        // is rejected here rather than trusted off the form.
        $tax_rate = 0.0;
        $tax_label = '';
        $tax2_rate = 0.0;
        // second line (1.2.079, GST + PST): its share of $tax_rate
        $tax2_label = '';
        if ( !empty( $_POST['has_job_tax'] ) && function_exists( 'paintops_tax_rates' ) ) {
            $po_rates = paintops_tax_rates();
            // The picker posts an entry KEY ('default', 'r3') or 'stamp' since
            // 1.2.080; a bare percent is the pre-1.2.080 form and is matched
            // the old way below.
            $po_key_in = ( isset( $_POST['job_tax_rate'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_tax_rate'] ) ) : '' );
            $po_rate_in = ( $po_key_in !== '' && is_numeric( $po_key_in ) ? (float) $po_key_in : null );
            $po_picked = null;
            // THE EXISTING STAMP, read from the database and never off the
            // form. The contract above ("never rewrites a job that was
            // already tagged") was broken in practice (2026-09-29 audit, P1):
            // an untouched edit re-saved the DEFAULT rate whenever the
            // stamped one had been retired or the default had changed,
            // because the select only lists today's rates and the fallback
            // below was the first of them. A sent quote's tax line moved and
            // the year's tax collected moved with it.
            $po_stamp_rate = 0.0;
            $po_stamp_label = '';
            $po_stamp_rate2 = 0.0;
            $po_stamp_label2 = '';
            if ( isset( $_POST['editjobId'] ) && function_exists( 'paintops_job_tax' ) ) {
                $po_stamp = paintops_job_tax( (int) $_POST['editjobId'] );
                $po_stamp_rate = (float) ($po_stamp['rate'] ?? 0);
                // label1, not label: 'label' is the display name ("GST + PST")
                // and would overwrite the stored first-line label on re-save.
                $po_stamp_label = (string) ($po_stamp['label1'] ?? $po_stamp['label'] ?? '');
                $po_stamp_rate2 = (float) ($po_stamp['rate2'] ?? 0);
                $po_stamp_label2 = (string) ($po_stamp['label2'] ?? '');
            }
            if ( $po_key_in !== '' && $po_rate_in === null && $po_key_in !== 'stamp' ) {
                foreach ( $po_rates as $po_rate ) {
                    if ( (string) ($po_rate['key'] ?? '') === $po_key_in ) {
                        $po_picked = $po_rate;
                        break;
                    }
                }
            }
            // 'stamp' (the retired-rate option), an empty post (single-rate
            // checkbox on an old form), or an unknown key: a job that already
            // carries a stamp keeps it, exactly as stored, both lines.
            if ( $po_picked === null && $po_stamp_rate > 0 && $po_rate_in === null ) {
                $po_picked = [
                    'percent'  => $po_stamp_rate,
                    'label'    => $po_stamp_label,
                    'percent2' => $po_stamp_rate2,
                    'label2'   => $po_stamp_label2,
                ];
            }
            // A bare percent from a pre-1.2.080 form: the stamp wins when it
            // is the same percent (audit 2026-10-13, P2-4), otherwise the
            // first offered rate at that percent.
            if ( $po_picked === null && $po_rate_in !== null ) {
                if ( $po_stamp_rate > 0 && abs( $po_rate_in - $po_stamp_rate ) < 5.0E-5 ) {
                    $po_picked = [
                        'percent'  => $po_stamp_rate,
                        'label'    => $po_stamp_label,
                        'percent2' => $po_stamp_rate2,
                        'label2'   => $po_stamp_label2,
                    ];
                } else {
                    foreach ( $po_rates as $po_rate ) {
                        if ( abs( (float) $po_rate['percent'] - $po_rate_in ) < 5.0E-5 ) {
                            $po_picked = $po_rate;
                            break;
                        }
                    }
                }
            }
            // A new job, or a stamped job whose select was deliberately moved
            // to a rate that has since vanished: the default is the only
            // sensible answer.
            if ( $po_picked === null && !empty( $po_rates ) ) {
                $po_picked = $po_rates[0];
            }
            if ( $po_picked !== null ) {
                $tax_rate = (float) $po_picked['percent'];
                $tax_label = (string) $po_picked['label'];
                $tax2_rate = min( $tax_rate, max( 0, (float) ($po_picked['percent2'] ?? 0) ) );
                $tax2_label = ( $tax2_rate > 0 ? (string) ($po_picked['label2'] ?? '') : '' );
            }
        }
        $estimateID = intval( $_POST['estimateID'] ?? 0 );
        $invoiceID = intval( $_POST['invoiceID'] ?? 0 );
        $startTime = sanitize_text_field( wp_unslash( $_POST['startTime'] ?? '' ) );
        $startDay = intval( $_POST['startDay'] ?? '' );
        // Which crew quick-filled the workers (0 = none), v1.0.105.
        $crew_id = intval( $_POST['crew_id'] ?? 0 );
        $startMonth = intval( $_POST['startMonth'] ?? '' );
        $startYear = intval( $_POST['startYear'] ?? '' );
        // custPhone is intentionally NOT re-read from $_POST here, it's
        // already sanitized via sanitize_text_field() into $clean_input
        // above (custPhone is one of $required_fields) and extracted into
        // scope at line ~731. Re-reading the raw POST value here used to
        // silently overwrite that sanitized value with unsanitized input.
        // $completed is deliberately NO LONGER read or saved here (Mike
        // 2026-07-23): completion is toggled from the job view's
        // Complete/Not Complete pill (paintopsToggleComplete route), the
        // board's pipeline moves, and the worker mark-complete action.
        // The edit form's old "Check If Job Is Complete" checkbox was
        // clutter, and keeping the column out of this save means editing
        // a job can never silently flip its completion state.
        // "Current Status" on the form is one Quote/Estimate/Bid/Job
        // choice, translated here into the fields other features already
        // read: jobType (1 = not yet a job, 2 = Job, unchanged, still
        // what Pipeline/Calendar/Financials/etc. all key off of), isBid
        // (persists even after a bid is awarded and jobType flips to
        // Job, for future bid-specific features like punch lists), and
        // quote_label (Quote vs Estimate is just a wording choice shown
        // on the customer-facing quote page, see
        // paintops_render_public_quote_details() in customer-payments.php).
        $recordStatus = sanitize_text_field( wp_unslash( $_POST['recordStatus'] ?? 'quote' ) );
        // Remember this user's pick so the next New Request form defaults
        // to it, companies have concrete habits about which of these they
        // create (Mike 2026-07-22). See the $currentStatus derivation.
        if ( in_array( $recordStatus, array(
            'quote',
            'estimate',
            'bid',
            'job'
        ), true ) && get_current_user_id() ) {
            update_user_meta( get_current_user_id(), 'paintops_last_record_status', $recordStatus );
        }
        $jobType = ( $recordStatus === 'job' ? 2 : 1 );
        $isBid = ( $recordStatus === 'bid' ? 1 : 0 );
        $quote_label = ( $recordStatus === 'estimate' ? 'estimate' : 'quote' );
        $jobClass = intval( $_POST['jobClass'] ?? 1 );
        // Repaint, New Construction, etc
        $jobTitle = sanitize_text_field( wp_unslash( $_POST['jobTitle'] ?? '' ) );
        // A save without the plan field keeps a saved request's own plan, and
        // only a new one takes the site default (setup audit 1.2.092: the Free
        // default is now no deposit, and saved requests must not change).
        $paintops_plan_fallback = ( isset( $editJobId ) && $editJobId > 0 ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT payment_plan FROM %i WHERE id = %d", paintops_table( 'jobs' ), (int) $editJobId ) ) : '' );
        if ( $paintops_plan_fallback === '' ) {
            $paintops_plan_fallback = ( function_exists( 'paintops_default_payment_plan' ) ? paintops_default_payment_plan() : 'no_deposit' );
        }
        $payment_plan = ( isset( $_POST['payment_plan'] ) ? paintops_sanitize_payment_plan( (string) $_POST['payment_plan'] ) : $paintops_plan_fallback );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- paintops_sanitize_payment_plan() whitelists the value against the fixed plan keys. How the deposit is collected, checked before any Stripe call is made for this job.
        // Date is optional (1.2.095). An unscheduled request stores year 0
        // and shows as "Not scheduled yet". If they pick a date, it still
        // has to be a real day in 2025-2099.
        $paintops_unscheduled = $startYear <= 0 && $startMonth <= 0 && $startDay <= 0;
        if ( $paintops_unscheduled ) {
            $startYear = 0;
            $startMonth = 0;
            $startDay = 0;
        } else {
            if ( $startYear < 2025 ) {
                $formErr .= "Year must be greater than or equal to 2025<br>";
            } elseif ( $startYear > 2099 ) {
                $formErr .= "Year must be less than 2100<br>";
            }
            if ( $startMonth < 1 ) {
                $formErr .= "Month must be greater than or equal to 1<br>";
            } elseif ( $startMonth > 12 ) {
                $formErr .= "Month must be less than or equal to 12<br>";
            }
            if ( $startDay < 1 ) {
                $formErr .= "Day must be greater than or equal to 1<br>";
            } elseif ( $startDay > 31 ) {
                $formErr .= "Day must be less than or equal to 31<br>";
            }
        }
        // APPROVED TIME OFF IS A HARD BLOCK (Mike 2026-09-17). Booking
        // someone over a day the business already promised them is the
        // one scheduling mistake a tool must not launder, so this refuses
        // the save rather than warning about it, and does so HERE on the
        // server, where a browser with scripts off or a stale form cannot
        // get around it. Being on another job is deliberately NOT checked
        // here: that one is a warning on the form and a save is allowed,
        // because callbacks and supervisors legitimately run two or three
        // jobs in a day. See includes/crew-availability.php.
        if ( !$paintops_unscheduled && function_exists( 'paintops_crew_availability' ) && !empty( $reqWorkersArr ) ) {
            $po_avail = paintops_crew_availability(
                $reqWorkersArr,
                (int) $startYear,
                (int) $startMonth,
                (int) $startDay,
                max( 1, (int) $reqDays ),
                ( isset( $editJobId ) ? (int) $editJobId : 0 )
            );
            foreach ( $po_avail as $po_av_uid => $po_av_entry ) {
                if ( empty( $po_av_entry['off'] ) ) {
                    continue;
                }
                $po_av_user = get_userdata( (int) $po_av_uid );
                $po_av_name = ( $po_av_user ? $po_av_user->display_name : 'Worker #' . (int) $po_av_uid );
                $formErr .= esc_html( $po_av_name ) . ' has approved time off on these days (' . esc_html( paintops_availability_date_list( $po_av_entry['off'] ) ) . '), so they cannot be scheduled for this job. Remove them, or change the dates.<br>';
            }
        }
        if ( $formErr ) {
            echo wp_kses( '<div class="paintops-form-errors" role="alert" tabindex="-1"><strong>There are incorrect items for this job</strong><br>' . $formErr . '<br>Please correct this and submit the job again.</div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        // If anything failed validation, make sure the crew actually SEES it.
        // The Save button is fixed to the footer, so after a submit the page
        // can reload scrolled near the bottom with the error off-screen above,
        // which reads as "it saved". This scrolls the first error banner into
        // view (and focuses it) on load so a failed save is never assumed good.
        if ( $missing_fields || $formErr ) {
            // On an edit the form used to redraw from the row and drop what
            // was typed; keep the typed values (2026-10-26, same refill as a
            // timed-out save).
            $paintops_job_refill = true;
            paintops_add_inline_script( '(function(){function go(){var e=document.querySelector(".paintops-form-errors");if(!e){return;}try{e.scrollIntoView({behavior:"smooth",block:"center"});}catch(x){e.scrollIntoView();}if(typeof e.focus==="function"){try{e.focus({preventScroll:true});}catch(y){e.focus();}}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",function(){setTimeout(go,60);});}else{setTimeout(go,60);}})();' );
        }
        // SOMEONE ELSE SAVED THIS JOB WHILE YOU HAD IT OPEN (2026-10-26, bad-day
        // audit proposal 4). The edit form carries the row's updated_on from
        // when it was opened; if the row's stamp has moved since, the save is
        // refused once, with the time, and the form comes back filled in
        // with THIS person's values and the row's current stamp, so pressing
        // Save again is an explicit "overwrite theirs with mine".
        $paintops_job_conflict = false;
        if ( isset( $editJobId ) && $editJobId > 0 && isset( $_POST['po_row_updated_on'] ) && empty( $missing_fields ) && empty( $formErr ) ) {
            $paintops_seen_stamp = sanitize_text_field( wp_unslash( $_POST['po_row_updated_on'] ) );
            $paintops_now_stamp = (string) $wpdb->get_var( $wpdb->prepare( "SELECT updated_on FROM %i WHERE id = %d", paintops_table( 'jobs' ), (int) $editJobId ) );
            if ( $paintops_seen_stamp !== '' && $paintops_now_stamp !== '' && $paintops_seen_stamp !== $paintops_now_stamp ) {
                $paintops_job_conflict = true;
                $paintops_job_refill = true;
                // the form below shows THIS person's values, not the row's
                echo wp_kses( '<div class="paintops-form-errors po-conflict" role="alert" tabindex="-1"><strong>' . esc_html__( 'This job was changed by someone else while you had it open', 'paintops' ) . '</strong><br>' . esc_html__( 'Their save went in after you opened this form, so yours was not saved: it would have put their change back the way it was.', 'paintops' ) . ' <a href="' . paintops_href( [
                    'viewEid' => (int) $editJobId,
                ] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the job as it is now', 'paintops' ) . '</a> ' . esc_html__( 'to see what changed. Your values are still below: press Save again to keep yours.', 'paintops' ) . '</div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                paintops_add_inline_script( '(function(){function go(){var e=document.querySelector(".paintops-form-errors");if(!e){return;}try{e.scrollIntoView({behavior:"smooth",block:"center"});}catch(x){e.scrollIntoView();}if(typeof e.focus==="function"){try{e.focus({preventScroll:true});}catch(y){e.focus();}}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",function(){setTimeout(go,60);});}else{setTimeout(go,60);}})();' );
            }
        }
        // Insert or update job
        if ( empty( $missing_fields ) && empty( $formErr ) && !$paintops_job_conflict ) {
            $custWPId = intval( $_POST['custId'] ?? '' );
            $addedBy = intval( $_POST['addedBy'] ?? '' );
            // Match or create a customer *data record*, never a WP user
            // account. See paintops_find_or_create_customer(): this only
            // ever writes to the customers table, so a customer's info
            // showing up here never silently gives them a login they
            // never asked for.
            //
            // If the "Select Existing Customer" picker on the form was
            // used, trust that ID directly instead of re-matching,
            // avoids creating a duplicate customer record for someone
            // already on file, and avoids accidentally re-linking to a
            // *different* existing customer who happens to share an
            // email or phone number.
            //
            // Otherwise, always match-or-create, this used to be
            // gated on "only if an email was entered," which meant a
            // job saved with just a name/phone/address (email is
            // optional on this form) never created a customer record at
            // all, and so never showed up on the Customers page.
            // custFirst/custLast/custPhone/address are all required
            // fields above, so there's always enough here to record.
            $selectedCustomerId = intval( $_POST['selected_customer_id'] ?? 0 );
            // "NO, ADD THEM AS A NEW CUSTOMER" ON THE CONVERT SCREEN.
            // That screen offers a candidate on the same two keys
            // paintops_find_or_create_customer() matches on, so without
            // this flag the save re-derived the match the painter had just
            // declined and attached the job to it anyway, silently
            // discarding the new person's email. The painter has already
            // answered the identity question; the save must not ask it
            // again.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the enclosing block verified paintops_job_nonce
            $paintops_force_new_customer = !empty( $_POST['force_new_customer'] );
            if ( $selectedCustomerId > 0 ) {
                $customerId = $selectedCustomerId;
            } elseif ( $paintops_force_new_customer && function_exists( 'paintops_create_customer' ) ) {
                $customerId = paintops_create_customer(
                    (string) $custEmail,
                    (string) ($custFirst ?? ''),
                    (string) ($custLast ?? ''),
                    (string) ($custPhone ?? ''),
                    (string) ($custServiceAddress ?? ''),
                    (string) ($custServiceCity ?? ''),
                    (string) ($custServiceZip ?? ''),
                    (string) ($custServiceState ?? '')
                );
            } else {
                $customerId = paintops_find_or_create_customer(
                    (string) $custEmail,
                    (string) ($custFirst ?? ''),
                    (string) ($custLast ?? ''),
                    (string) ($custPhone ?? ''),
                    (string) ($custServiceAddress ?? ''),
                    (string) ($custServiceCity ?? ''),
                    (string) ($custServiceZip ?? ''),
                    (string) ($custServiceState ?? '')
                );
            }
            // New job. Updates are passed as a hidden field via $_POST['addedBy']
            if ( empty( $addedBy ) ) {
                $addedBy = get_current_user_id();
            }
            $estimateID = $estimateID ?? '';
            $invoiceID = $invoiceID ?? '';
            // Collect job data in one place
            $job_data = [
                'jobCat'               => $jobCat,
                'jobClass'             => $jobClass,
                'jobType'              => $jobType,
                'isBid'                => $isBid,
                'quote_label'          => $quote_label,
                'custFirst'            => $custFirst,
                'custLast'             => $custLast,
                'custServiceAddress'   => $custServiceAddress,
                'custServiceCity'      => $custServiceCity,
                'custServiceState'     => $custServiceState,
                'custServiceZip'       => $custServiceZip,
                'custPhone'            => $custPhone,
                'jobTitle'             => $jobTitle,
                'jobDesc'              => $jobDesc,
                'custEmail'            => $custEmail,
                'reqWorkers'           => $reqWorkers,
                'reqDays'              => $reqDays,
                'paintable_sqft'       => $paintableSqft,
                'crew_id'              => $crew_id,
                'scopeInterior'        => $scopeInterior,
                'scopeExterior'        => $scopeExterior,
                'master_notes'         => $master_notes,
                'exclude_from_reports' => $exclude_from_reports,
                'tax_rate'             => $tax_rate,
                'tax_label'            => $tax_label,
                'tax2_rate'            => $tax2_rate,
                'tax2_label'           => $tax2_label,
                'startTime'            => $startTime,
                'startDay'             => $startDay,
                'startMonth'           => $startMonth,
                'startYear'            => $startYear,
                'estimateID'           => $estimateID,
                'invoiceID'            => $invoiceID,
                'addedBy'              => $addedBy,
                'custId'               => $custWPId,
                'customer_id'          => $customerId,
                'payment_plan'         => $payment_plan,
            ];
            // Keep document fields untouched on Job updates, including legacy values.
            // Omitting them avoids a stale read overwriting a concurrent document edit.
            if ( isset( $editJobId ) && $editJobId > 0 && $recordStatus === 'job' ) {
                unset($job_data['isBid'], $job_data['quote_label']);
            }
            $formats = [
                'jobCat'               => '%d',
                'jobClass'             => '%d',
                'jobType'              => '%d',
                'isBid'                => '%d',
                'quote_label'          => '%s',
                'custFirst'            => '%s',
                'custLast'             => '%s',
                'custServiceAddress'   => '%s',
                'custServiceCity'      => '%s',
                'custServiceState'     => '%s',
                'custServiceZip'       => '%s',
                'custPhone'            => '%s',
                'jobTitle'             => '%s',
                'jobDesc'              => '%s',
                'custEmail'            => '%s',
                'reqWorkers'           => '%s',
                'reqDays'              => '%d',
                'paintable_sqft'       => '%f',
                'crew_id'              => '%d',
                'scopeInterior'        => '%d',
                'scopeExterior'        => '%d',
                'master_notes'         => '%s',
                'exclude_from_reports' => '%d',
                'tax_rate'             => '%f',
                'tax_label'            => '%s',
                'tax2_rate'            => '%f',
                'tax2_label'           => '%s',
                'startTime'            => '%s',
                'startDay'             => '%d',
                'startMonth'           => '%d',
                'startYear'            => '%d',
                'estimateID'           => '%d',
                'invoiceID'            => '%d',
                'payment_plan'         => '%s',
                'addedBy'              => '%d',
                'custId'               => '%d',
                'customer_id'          => '%d',
            ];
            // Built by walking $job_data's own key order (not $formats')
            // and looking up each field's format by name, $wpdb->insert()/
            // update() match a format ARRAY to a data array purely by
            // position, not by key, so if $job_data and $formats ever list
            // their keys in a different order, fields silently get the
            // wrong format (this previously corrupted payment_plan,
            // a string, into 0 by matching it against customer_id's %d).
            // Deriving the format list from $job_data's actual order makes
            // this correct regardless of how $formats above is ordered.
            $job_formats = [];
            foreach ( array_keys( $job_data ) as $job_data_key ) {
                $job_formats[] = $formats[$job_data_key] ?? '%s';
            }
            // Update existing job
            if ( isset( $editJobId ) && $editJobId > 0 ) {
                // (2026-07-19, v1.0.104) If the START DATE changed, clear the
                // per-worker notification ledger (and the legacy notifsSent
                // flag) so the night-before cron re-notifies EVERYONE for the
                // new date; a stale "you were told about Tuesday" ledger must
                // not suppress the email about Thursday. A reqWorkers-only
                // change deliberately does NOT clear it, the ledger's whole
                // point is that newly added workers get emailed while the
                // already-notified crew isn't re-spammed (see
                // paintops_run_job_notifications in job-manager-notifications.php).
                $prior_dates = $wpdb->get_row( $wpdb->prepare( "SELECT startYear, startMonth, startDay, tax_rate FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $editJobId ) );
                // Whether this save is CHANGING the tax tag, so the
                // job's quotes can have their tax line re-derived below.
                $paintops_tax_changed = $prior_dates && abs( (float) ($prior_dates->tax_rate ?? 0) - (float) $tax_rate ) > 5.0E-5;
                if ( $prior_dates && ((int) $prior_dates->startYear !== (int) $startYear || (int) $prior_dates->startMonth !== (int) $startMonth || (int) $prior_dates->startDay !== (int) $startDay) ) {
                    $job_data['notified_worker_ids'] = '';
                    $job_data['notifsSent'] = 0;
                    $job_formats[] = '%s';
                    $job_formats[] = '%d';
                }
                // The stamp the database used to move itself; written by hand
                // since 1.2.086 so SQLite hosts get it too (decision 19a).
                $job_data['updated_on'] = paintops_db_now();
                $job_formats[] = '%s';
                $result = $wpdb->update(
                    paintops_table( 'jobs' ),
                    $job_data,
                    [
                        'id' => $editJobId,
                    ],
                    // WHERE clause
                    array_values( $job_formats ),
                    // field formats
                    ['%d']
                );
            } else {
                // BACK, THEN CREATE (audit 2026-10-26 P2-6, decision 20c). The
                // once token refuses the SAME form twice, but Back after a save
                // re-fetches the form with a fresh token, and a browser that
                // puts the typed values back lets Create make a twin a minute
                // later. A record for the same customer, title and service
                // address inside the last minute IS that twin: nothing is
                // written and the person lands on the one already saved, with
                // the "already saved once" note. created_on is site time.
                $paintops_twin_id = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM %i WHERE custFirst = %s AND custLast = %s AND jobTitle = %s AND custServiceAddress = %s AND created_on >= %s ORDER BY id DESC LIMIT 1",
                    paintops_table( 'jobs' ),
                    $custFirst,
                    $custLast,
                    $jobTitle,
                    $custServiceAddress,
                    gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - MINUTE_IN_SECONDS )
                ) );
                if ( $paintops_twin_id > 0 ) {
                    $result = null;
                } else {
                    // created_on in site time (1.2.078); the column default is
                    // the database's own clock, UTC on most hosts, which put a
                    // late-evening US job on the next day in "Job Added On".
                    $job_data['created_on'] = current_time( 'mysql' );
                    $job_formats[] = '%s';
                    $result = $wpdb->insert( paintops_table( 'jobs' ), $job_data, array_values( $job_formats ) );
                }
            }
            if ( !empty( $paintops_twin_id ) ) {
                $paintops_twin_banner = wp_kses( '<div class="notice notice-info paintops-save-banner" tabindex="-1">' . esc_html__( 'That form was already saved once, so nothing was added a second time.', 'paintops' ) . ' <a href="' . paintops_href( [
                    'viewEid' => (int) $paintops_twin_id,
                ] ) . '">' . esc_html__( 'View it', 'paintops' ) . '</a></div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                if ( !function_exists( 'paintops_save_and_go' ) || !paintops_save_and_go( [
                    'viewEid' => (int) $paintops_twin_id,
                ], $paintops_twin_banner ) ) {
                    echo $paintops_twin_banner;
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses()'d above
                }
            } elseif ( $result === false ) {
                paintops_report_db_error( 'save job' );
            } else {
                $isJobType = paintops_job_record_label( (int) $jobType, (int) $isBid, (string) $quote_label );
                $bannerStyle = "margin:14px 0;padding:12px 16px;background:#d7f5d7;border-radius:6px;font-size:15px;";
                $savedJobId = ( isset( $editJobId ) && $editJobId > 0 ? (int) $editJobId : intval( $wpdb->insert_id ) );
                // Optional paid integration runs only after the validated save succeeds.
                $paintops_request_note = (string) apply_filters(
                    'paintops_saved_request_note',
                    '',
                    $savedJobId,
                    (int) ($editJobId ?? 0),
                    (int) ($customerId ?? 0)
                );
                // Tagging a job for tax (or untagging it, or moving
                // it to another rate) changes how its quote total splits
                // between revenue and tax, so the quote document's tax
                // line is re-derived here. The total itself is untouched:
                // what the customer owes is a pricing decision, not a
                // side effect of a checkbox. (2026-09-16)
                if ( !empty( $paintops_tax_changed ) && $savedJobId > 0 && function_exists( 'paintops_resync_job_estimate_tax' ) ) {
                    paintops_resync_job_estimate_tax( $savedJobId, (float) $tax_rate );
                }
                // Same "does this job already have a quote/estimate/bid
                // document?" check the job list cards use, offer the
                // natural next step right in the save banner instead of
                // making you go find it: a link to the existing document,
                // or straight to "Create Quote" if there isn't one yet.
                // A Painter/Helper who just created this job via the
                // "Can create jobs" permission never gets "View Quote"
                // (viewID stays staff-only, see estimates.php's own gate)
                // and only gets "Create Quote" if they also separately have
                // "Can create quotes"; the "edit it" link is likewise
                // staff-only (editEid), so it's dropped for them too.
                if ( $jobType !== 2 && function_exists( 'paintops_clear_estimate_win_stamp' ) ) {
                    paintops_clear_estimate_win_stamp( $savedJobId );
                }
                $bannerJobRow = $wpdb->get_row( $wpdb->prepare( "SELECT estimateID, isBid, quote_label FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $savedJobId ) );
                $bannerEstimateId = (int) ($bannerJobRow->estimateID ?? 0);
                // Quote/Estimate/Bid, so the banner link says what the
                // document is ("Bid #2 was updated ... View Quote" read
                // wrong, Mike 2026-07-22).
                $bannerDocWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($bannerJobRow->isBid ?? 0), (string) ($bannerJobRow->quote_label ?? 'quote') ) : 'Quote' );
                $bannerIsStaff = paintops_user_can_manage();
                if ( $bannerIsStaff ) {
                    $quoteLinkHtml = ( $bannerEstimateId > 0 ? " <a href=\"" . paintops_href( [
                        'estimates' => 1,
                        'viewID'    => (int) $bannerEstimateId,
                    ] ) . "\">View {$bannerDocWord} Document</a>" : " <a href=\"" . paintops_href( [
                        'estimates' => 1,
                        'csaction'  => 'create',
                        'jobID'     => (int) $savedJobId,
                    ] ) . "\">Create {$bannerDocWord}</a>" );
                } elseif ( function_exists( 'paintops_user_can_create_quote' ) && paintops_user_can_create_quote( $savedJobId ) ) {
                    $quoteLinkHtml = " <a href=\"" . paintops_href( [
                        'estimates' => 1,
                        'csaction'  => 'create',
                        'jobID'     => (int) $savedJobId,
                    ] ) . "\">Create {$bannerDocWord}</a>";
                } else {
                    $quoteLinkHtml = '';
                }
                if ( isset( $editJobId ) && $editJobId > 0 ) {
                    // Financials/Photos are still saved separately via their
                    // own pages (?jobFinancials=ID / ?jobPhotos=ID). Paint
                    // Colors used to be the same way, but now rides along in
                    // this same POST (see paintops_render_job_paint_colors_box()'s
                    // $embedded=true fields in the form above), so it's saved
                    // right here alongside the job itself.
                    if ( function_exists( 'paintops_save_job_paint_colors_from_post' ) ) {
                        paintops_save_job_paint_colors_from_post( $editJobId );
                    }
                    $paintops_save_banner = wp_kses( "<div class=\"notice notice-success paintops-save-banner\" tabindex=\"-1\" style=\"{$bannerStyle}\">{$isJobType} #{$editJobId} was updated. <a href=\"" . paintops_href( [
                        'viewEid' => (int) $editJobId,
                    ] ) . "\">View it here</a>.{$quoteLinkHtml}</div>", paintops_kses_allowed_html(), paintops_kses_protocols() );
                } elseif ( $bannerIsStaff ) {
                    $paintops_save_banner = wp_kses( "<div class=\"notice notice-success paintops-save-banner\" tabindex=\"-1\" style=\"{$bannerStyle}\">{$isJobType} #{$savedJobId} was added.{$paintops_request_note} <a href=\"" . paintops_href( [
                        'viewEid' => (int) $savedJobId,
                    ] ) . "\">View it</a> or <a href=\"" . paintops_href( [
                        'editEid' => (int) $savedJobId,
                    ] ) . "\">edit it</a> if you need to make changes.{$quoteLinkHtml}</div>", paintops_kses_allowed_html(), paintops_kses_protocols() );
                } else {
                    $paintops_save_banner = wp_kses( "<div class=\"notice notice-success paintops-save-banner\" tabindex=\"-1\" style=\"{$bannerStyle}\">{$isJobType} #{$savedJobId} was added.{$paintops_request_note} <a href=\"" . paintops_href( [
                        'viewEid' => (int) $savedJobId,
                    ] ) . "\">View it</a>.{$quoteLinkHtml}</div>", paintops_kses_allowed_html(), paintops_kses_protocols() );
                }
                // Redirect after the save (2026-10-26): a new job lands on its own
                // page, an edit comes back to the edit form by GET, and the banner
                // travels along; Back and refresh no longer offer to resend the
                // form. Theme-chrome mode cannot redirect and prints it here.
                $paintops_save_go = ( isset( $editJobId ) && $editJobId > 0 ? [
                    'editEid' => (int) $editJobId,
                ] : [
                    'viewEid' => (int) $savedJobId,
                ] );
                if ( !function_exists( 'paintops_save_and_go' ) || !paintops_save_and_go( $paintops_save_go, $paintops_save_banner ) ) {
                    echo $paintops_save_banner;
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses()'d above
                }
                // The Save button is fixed to the footer, so after a submit the
                // page can stay scrolled near the bottom, leaving this success
                // banner off-screen at the top (reads as "nothing happened").
                // Scroll it into view and focus it on load, mirroring the error
                // banner's behavior above.
                // paintableSqft and exclude_from_reports joined the list on
                // 2026-10-01 (Codex: after creating job #59 the cleared form still
                // carried 432 sq ft and the financial-reports exclusion). The
                // area lives in $paintableSqft on the POST path, not under the
                // column name, and the checkbox had never been on the list.
                // A NEW record was just created: render the form EMPTY under the
                // banner (2026-09-29 audit, P2). It used to come back still
                // filled in, and a second Create made a duplicate. An EDIT keeps
                // its values, since the owner is usually still on that job.
                if ( !isset( $editJobId ) || (int) $editJobId <= 0 ) {
                    foreach ( array_merge( array_keys( $clean_input ), [
                        'custEmail',
                        'custServiceState',
                        'reqWorkersArr',
                        'startDay',
                        'startMonth',
                        'startYear',
                        'startTime',
                        'estimateID',
                        'invoiceID',
                        'crew_id',
                        'jobDesc',
                        'jobTitle',
                        'jobCat',
                        'jobClass',
                        'tax_rate',
                        'tax_label',
                        'payment_plan',
                        'scopeInterior',
                        'scopeExterior',
                        'customer_id',
                        'quote_label',
                        'isBid',
                        'jobType',
                        'reqDays',
                        'paintable_sqft',
                        'paintableSqft',
                        'exclude_from_reports',
                        'master_notes'
                    ] ) as $paintops_clear_key ) {
                        unset(${$paintops_clear_key});
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- same fixed field list as the loop above
                    }
                    unset(
                        $_POST['newjob'],
                        $_POST['from_lead'],
                        $_POST['force_new_customer'],
                        $_POST['recordStatus']
                    );
                }
                paintops_add_inline_script( '(function(){function go(){var e=document.querySelector(".paintops-save-banner");if(!e){return;}try{e.scrollIntoView({behavior:"smooth",block:"center"});}catch(x){e.scrollIntoView();}if(typeof e.focus==="function"){try{e.focus({preventScroll:true});}catch(y){e.focus();}}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",function(){setTimeout(go,60);});}else{setTimeout(go,60);}})();' );
            }
        }
    } else {
        paintops_enqueue_style( 'job-form-hidden-box' );
        // The same form posted a second time (Back then "Resend", a refresh
        // after "was added", a stale tab): the once token above refused it,
        // so say so instead of showing a silent empty form (bad-day audit
        // 2026-10-26).
        $paintops_replay_once = sanitize_text_field( wp_unslash( $_POST['paintops_once'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only; the nonce is checked on the next line
        if ( (isset( $_POST['newjob'] ) || isset( $_POST['editjobId'] )) && $paintops_replay_once !== '' && preg_match( '/^[A-Za-z0-9]{10,32}$/', $paintops_replay_once ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_job_nonce'] ?? '' ) ), 'paintops_save_job' ) && get_transient( 'paintops_once_' . $paintops_replay_once ) ) {
            echo '<div class="notice notice-info paintops-save-banner" tabindex="-1">' . esc_html__( 'That form was already saved once, so nothing was added a second time.', 'paintops' ) . ' <a href="' . esc_url( paintops_href( [] ) ) . '">' . esc_html__( 'Go to Jobs', 'paintops' ) . '</a></div>';
        } elseif ( (isset( $_POST['newjob'] ) || isset( $_POST['editjobId'] )) && !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_job_nonce'] ?? '' ) ), 'paintops_save_job' ) ) {
            // The form sat open past the security token's life (a phone left
            // on this page overnight) and the save was refused with no word
            // and an empty form. Say so, and keep what was typed (the refill
            // is below, where the form's values are set).
            $paintops_job_nonce_stale = true;
            echo '<div class="notice notice-warning paintops-save-banner" tabindex="-1">' . esc_html__( 'This page sat open too long, so the save was not accepted. What you typed is still here: check it and press the button again.', 'paintops' ) . '</div>';
        }
    }
    // ===================================================
    // Handle delete
    // ===================================================
    // POST, NOT A LINK (2026-09-20). This is the most destructive route in the
    // app and it was a URL: anything that fetched it fired it. The service
    // worker does fetch a navigation twice, which is how the missing delete
    // confirmations elsewhere were traced. See paintops_post_action_button().
    if ( isset( $_POST['paintops_delete_job'] ) ) {
        $event_id = (int) $_POST['paintops_delete_job'];
        // Administrators only (manage_options), matching the Delete control on
        // the job view. Tightened from the old staff-level gate now that this
        // route triggers the full cascade delete (paintops_delete_job_deep).
        $valid_request = current_user_can( 'manage_options' ) && paintops_post_action_id( 'paintops_delete_job', 'paintops_delete_job_' ) === $event_id && $event_id > 0;
        if ( !$valid_request ) {
            echo "<div style=\"color:red\">That delete request is invalid or expired.</div>";
        } else {
            // Deep delete: removes the job AND all of its child records
            // (estimates, financials, expenses, hours, payments, paint
            // colors, photos/receipts + their media files, check-ins,
            // invoices) plus any follow-up visits, rather than the old
            // shallow jobs-row-only delete that orphaned all of that.
            $deleted = ( function_exists( 'paintops_delete_job_deep' ) ? paintops_delete_job_deep( $event_id ) : $wpdb->delete( paintops_table( 'jobs' ), [
                'id' => $event_id,
            ], ['%d'] ) );
            if ( $deleted ) {
                echo wp_kses( "<div class=\"paintops-notice is-success\">Job #{$event_id} deleted.</div>", paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
        }
    }
    // Follow-Up email compose/preview screen (Mike's request 2026-07-21;
    // replaces the old one-click ?sendFollowupEmail= GET, which sent the
    // templated email immediately with no preview and no chance to edit).
    // GET ?followupCompose=<job> renders the prefilled, EDITABLE email;
    // only the form's POST actually sends. Old ?sendFollowupEmail= links
    // are treated as an alias for the compose screen, nothing sends on
    // GET anymore.
    $followup_compose_id = intval( $_GET['followupCompose'] ?? $_GET['sendFollowupEmail'] ?? 0 );
    if ( $followup_compose_id > 0 ) {
        if ( !paintops_user_can_manage() ) {
            echo "<div style=\"color:red\">You do not have permission to send follow-ups.</div>";
        } else {
            $followup_job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", paintops_table( 'jobs' ), $followup_compose_id ) );
            $followup_estimate = ( $followup_job && function_exists( 'paintops_get_latest_estimate_for_job' ) ? paintops_get_latest_estimate_for_job( $followup_compose_id ) : null );
            // Same "at least a day old and not yet accepted" rule the
            // Send Follow-Up link is only shown under (see estimates.php),
            // enforced server-side so it can't be bypassed by hand-typing.
            $followup_eligible = $followup_estimate && empty( $followup_estimate->accepted ) && !empty( $followup_estimate->createdOn ) && strtotime( $followup_estimate->createdOn ) <= strtotime( '-1 day', current_time( 'timestamp' ) );
            if ( !$followup_job || !$followup_estimate ) {
                echo "<div style=\"color:red\">Couldn't find a " . esc_html( paintops_doc_type_label( ( $followup_job ?: null ), null, 'lower' ) ) . " for that job to follow up on.</div>";
            } elseif ( !$followup_eligible ) {
                echo "<div style=\"color:red\">This " . esc_html( paintops_doc_type_label( $followup_job, $followup_estimate, 'lower' ) ) . " is too new or has already been accepted, so there's nothing to follow up on.</div>";
            } elseif ( empty( $followup_job->custEmail ) || !is_email( $followup_job->custEmail ) ) {
                echo "<div style=\"color:red\">No valid email address is on file for this customer.</div>";
            } elseif ( isset( $_POST['paintops_send_followup'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_followup_nonce'] ?? '' ) ), 'paintops_send_followup_' . $followup_compose_id ) ) {
                // The SEND: uses whatever the owner edited on the form.
                $followup_subject = sanitize_text_field( wp_unslash( $_POST['followup_subject'] ?? '' ) );
                $followup_body = sanitize_textarea_field( wp_unslash( $_POST['followup_body'] ?? '' ) );
                if ( $followup_subject === '' || $followup_body === '' ) {
                    echo "<div style=\"color:red\">Subject and message are both required.</div>";
                } elseif ( wp_mail(
                    $followup_job->custEmail,
                    $followup_subject,
                    $followup_body,
                    paintops_mail_headers()
                ) ) {
                    if ( function_exists( 'paintops_log_communication' ) ) {
                        paintops_log_communication( [
                            'job_id'      => (int) $followup_job->id,
                            'estimate_id' => (int) $followup_estimate->estID,
                            'comm_type'   => 'followup_email',
                            'recipient'   => (string) $followup_job->custEmail,
                            'subject'     => $followup_subject,
                        ] );
                    }
                    echo "<div class=\"paintops-notice is-success\">Follow-up email passed to your email service for " . esc_html( $followup_job->custEmail ) . ". We cannot confirm it arrived.</div>";
                    echo '<a href="' . paintops_href( [
                        'viewEid' => (int) $followup_job->id,
                    ] ) . '" class="paintops-back-link"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>View Job</a>';
                    if ( !is_admin() ) {
                        get_footer();
                        exit;
                    }
                } else {
                    echo "<div style=\"color:red\">The email could not be sent. Check your site's email settings and try again.</div>";
                }
            } else {
                // The COMPOSE screen: template prefilled with placeholders
                // resolved, fully editable before anything is sent.
                $followup_template = ( function_exists( 'paintops_followup_template' ) ? paintops_followup_template() : [
                    'email_subject' => '',
                    'email_body'    => '',
                ] );
                $followup_prefill_subject = ( function_exists( 'paintops_render_followup_placeholders' ) ? paintops_render_followup_placeholders( $followup_template['email_subject'], $followup_job, $followup_estimate ) : $followup_template['email_subject'] );
                $followup_prefill_body = ( function_exists( 'paintops_render_followup_placeholders' ) ? paintops_render_followup_placeholders( $followup_template['email_body'], $followup_job, $followup_estimate ) : $followup_template['email_body'] );
                echo wp_kses( paintops_screen_title( 'Send Follow-Up' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?>
                <div class="cs-financial-box">
                    <p style="margin-top:0;color:var(--po-text-muted,#777);font-size:13px;">Review and edit before sending. The wording comes from your Follow-Up Template (Business Settings); changes here apply to this email only.</p>
                    <form method="post">
                        <?php 
                paintops_nonce_field( 'paintops_send_followup_' . (int) $followup_job->id, 'paintops_followup_nonce' );
                ?>
                        <p>
                            <label><strong>To</strong></label><br>
                            <input type="text" value="<?php 
                echo esc_attr( $followup_job->custEmail );
                ?>" readonly style="width:100%;max-width:420px;background:var(--po-tile-bg,#f6f7f8);">
                        </p>
                        <p>
                            <label for="followup_subject"><strong>Subject</strong></label><br>
                            <input type="text" id="followup_subject" name="followup_subject" value="<?php 
                echo esc_attr( $followup_prefill_subject );
                ?>" required style="width:100%;max-width:560px;">
                        </p>
                        <p>
                            <label for="followup_body"><strong>Message</strong></label><br>
                            <textarea id="followup_body" name="followup_body" rows="10" required style="width:100%;max-width:560px;"><?php 
                echo esc_textarea( $followup_prefill_body );
                ?></textarea>
                        </p>
                        <p>
                            <button type="submit" name="paintops_send_followup" value="1" class="paintops-btn paintops-btn-primary">Send Follow-Up Email</button>
                            <a href="<?php 
                echo paintops_href( [
                    'viewEid' => (int) $followup_job->id,
                ] );
                ?>" class="paintops-back-link" style="margin-left:10px;"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>Cancel</a>
                        </p>
                    </form>
                </div>
                <?php 
                if ( !is_admin() ) {
                    get_footer();
                    exit;
                }
            }
        }
    }
    // Google review request compose/preview screen (premium; the render
    // function only exists in the Pro build, so the free build falls
    // straight through to the normal Jobs page).
    $review_compose_id = intval( $_GET['reviewCompose'] ?? 0 );
    if ( $review_compose_id > 0 && function_exists( 'paintops_render_review_compose_page' ) ) {
        paintops_render_review_compose_page( $review_compose_id );
    }
    // ===================================================
    // Generate form
    // ===================================================
    if ( isset( $_GET['newJob'] ) || isset( $_GET['editEid'] ) ) {
        // Generate results to edit
        if ( isset( $_GET['editEid'] ) ) {
            $getEditId = intval( $_GET['editEid'] );
            // STAGE MOVES POSTED FROM THE STRIP BELOW ARE APPLIED FIRST, BEFORE
            // THE SELECT (Mike 2026-09-20). The handler is the same one the board
            // and the rows view use, so Mark Completed here sets the completion
            // date and Mark as Job stamps the estimate accepted exactly as they
            // do there. Running it after the read would redraw the form from the
            // state the record was in before the button was pressed, which looks
            // like the button did nothing.
            if ( function_exists( 'paintops_handle_pipeline_action' ) ) {
                paintops_handle_pipeline_action();
            }
            $submitName = "Update Job";
            $results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $getEditId ) );
            if ( $wpdb->last_error ) {
                paintops_report_db_error();
            }
            if ( $results ) {
                foreach ( $results as $row ) {
                    foreach ( $row as $field => $value ) {
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- keys are column names of a plugin-owned table row, a fixed schema list, so no global (incl. $wpdb) can be overwritten.
                        ${$field} = $value;
                        // creates $custFirst, $custLast, etc.
                    }
                }
                // Keep the full row object for the shared job actions bar rendered
                // at the top of the edit form (Mike 2026-09-10), the loop above
                // only spreads it into scalars.
                $paintops_edit_job_row = $results[0];
                // The row's stamp as it was when this form was opened: the save
                // compares it to the row's stamp then, so two people editing the
                // same job cannot overwrite each other without knowing (2026-10-26).
                $paintops_edit_stamp = esc_attr( (string) ($paintops_edit_job_row->updated_on ?? '') );
                $formAction = "\n\t\t\t<input type=\"hidden\" name=\"editjobId\" value=\"{$getEditId}\">\n\t\t\t<input type=\"hidden\" name=\"po_row_updated_on\" value=\"{$paintops_edit_stamp}\">\n\t\t\t<input type=\"hidden\" name=\"addedBy\" value=\"{$addedBy}\">\n\t\t\t<input type=\"hidden\" name=\"custId\" value=\"{$custId}\">\n\t\t\t<input type=\"hidden\" name=\"estimateID\" value=\"{$estimateID}\">\n\t\t\t<input type=\"hidden\" name=\"invoiceID\" value=\"{$invoiceID}\">\n\t\t\t" . paintops_nonce_field(
                    'paintops_save_job',
                    'paintops_job_nonce',
                    true,
                    false
                ) . "\n\t\t\t" . (( function_exists( 'paintops_once_field' ) ? paintops_once_field() : '' )) . "\n\t\t\t";
            }
        } else {
            // The once token travels with the Create form too (bad-day audit
            // 2026-10-26): without it, Back then "Resend" or a refresh after
            // "was added" posted the same form again and made a second job.
            $formAction = "<input type=\"hidden\" name=\"newjob\" value=\"1\">" . paintops_nonce_field(
                'paintops_save_job',
                'paintops_job_nonce',
                true,
                false
            ) . (( function_exists( 'paintops_once_field' ) ? paintops_once_field() : '' ));
            $submitName = "Create";
            // The lead this request came from, carried through the save so the
            // quote request can be marked converted once there is a real job
            // id to point at. Appended to $formAction below, after the prefill
            // block has had its chance to zero it out.
            //$jobCat = $jobTitle = $jobDesc = $custFirst = $custLast = $custServiceAddress = $custPhone = $custEmail = $custServiceCity = $custServiceZip = $custServiceZip ?? '';
            // PREFILL ONLY ON A FRESH GET, NEVER ON A POST.
            //
            // This branch is re-entered when the form redraws after a failed
            // validation, because the form carries no action and posts back to
            // the same ?newJob=1&fromLead=N url. Without this guard both prefill
            // blocks below re-ran and overwrote the variables that were just
            // populated from $_POST a few hundred lines up: a painter who fixed
            // the address, rewrote the description, and then forgot the zip got
            // the form back with every edit silently reverted to the lead's raw
            // values. Measured in a browser before this guard existed. It landed
            // on the feature's main flow the first time anyone missed a field.
            $paintops_is_form_post = !empty( $_POST['newjob'] );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only; the save path above verified paintops_job_nonce
            // Arriving here from a "New Request" link on the Customers page
            // (?newJob=1&customerId=X), pre-fill the customer fields and
            // remember the ID so the existing-customer picker below shows
            // this customer already selected, instead of making someone
            // re-pick a customer they just came from.
            // THE ID SURVIVES A REDRAW EVEN THOUGH THE VALUES DO NOT. The picker
            // below has to stay on the customer the painter confirmed, or a
            // failed save would quietly detach them and the retry would create a
            // duplicate. Only the field VALUES are withheld on a POST.
            $prefillCustomerId = intval( $_GET['customerId'] ?? 0 );
            if ( $prefillCustomerId > 0 && !$paintops_is_form_post ) {
                $prefill_customer_row = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_name, last_name, service_address, service_city, service_state, service_zip, phone, email FROM %i WHERE id = %d LIMIT 1", paintops_table( 'customers' ), $prefillCustomerId ) );
                if ( $prefill_customer_row ) {
                    $custFirst = $prefill_customer_row->first_name;
                    $custLast = $prefill_customer_row->last_name;
                    $custServiceAddress = $prefill_customer_row->service_address;
                    $custServiceCity = $prefill_customer_row->service_city;
                    $custServiceState = $prefill_customer_row->service_state;
                    $custServiceZip = $prefill_customer_row->service_zip;
                    $custPhone = $prefill_customer_row->phone;
                    $custEmail = $prefill_customer_row->email;
                } else {
                    $prefillCustomerId = 0;
                    // not found, fall back to a blank form
                }
            }
            // Optional form integrations return only known fields and sanitized hidden markup.
            $paintops_current_fields = [];
            foreach ( [
                'custFirst',
                'custLast',
                'custEmail',
                'custPhone',
                'custServiceAddress',
                'custServiceCity',
                'custServiceState',
                'custServiceZip',
                'jobCat',
                'jobDesc'
            ] as $paintops_field ) {
                $paintops_current_fields[$paintops_field] = ${$paintops_field} ?? '';
            }
            $paintops_form_extension = apply_filters(
                'paintops_request_form_extension',
                [
                    'fields' => [],
                    'hidden' => '',
                ],
                $paintops_is_form_post,
                $prefillCustomerId,
                $paintops_current_fields
            );
            foreach ( $paintops_current_fields as $paintops_field => $paintops_existing_value ) {
                if ( isset( $paintops_form_extension['fields'][$paintops_field] ) ) {
                    ${$paintops_field} = $paintops_form_extension['fields'][$paintops_field];
                }
            }
            $formAction .= wp_kses( (string) ($paintops_form_extension['hidden'] ?? ''), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // Preserve an explicit new-customer choice when the form is redrawn.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only routing; the save path verified paintops_job_nonce
            $paintops_new_customer_asked = !empty( $_GET['newCustomer'] ) || !empty( $_POST['force_new_customer'] );
            if ( $paintops_new_customer_asked && $prefillCustomerId <= 0 ) {
                $formAction .= "<input type=\"hidden\" name=\"force_new_customer\" value=\"1\">";
            }
            $prefillDate = sanitize_text_field( wp_unslash( $_GET['prefillDate'] ?? '' ) );
            if ( $prefillDate !== '' && preg_match( '/^(\\d{4})-(\\d{2})-(\\d{2})$/', $prefillDate, $prefillDateParts ) ) {
                if ( checkdate( (int) $prefillDateParts[2], (int) $prefillDateParts[3], (int) $prefillDateParts[1] ) ) {
                    $startYear = (int) $prefillDateParts[1];
                    $startMonth = (int) $prefillDateParts[2];
                    $startDay = (int) $prefillDateParts[3];
                }
            }
        }
        // toggleFade + the date-field sync + the job-only field visibility
        // toggle for this form load from assets/js/job-form.js (footer;
        // toggleFade is only ever invoked by user clicks on onclick= toggles,
        // so footer timing is safe).
        paintops_enqueue_script( 'job-form' );
        // Live crew availability (2026-09-17). The whole conflict answer is
        // computed server-side; this only carries the endpoint, a nonce and
        // which job is being edited (so the job cannot conflict with itself).
        paintops_enqueue_script( 'crew-availability', 'window.paintopsAvailCfg = ' . wp_json_encode( [
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'paintops_crew_availability' ),
            'jobId' => (string) (int) ($getEditId ?? 0),
        ] ) . ';' );
        ?>

<div class="job-form">
	
	<?php 
        if ( isset( $_GET['editEid'] ) ) {
            $isJobType = paintops_job_record_label( (int) ($jobType ?? 1), (int) ($isBid ?? 0), (string) ($quote_label ?? 'quote') );
            // Shared job actions bar (Edit highlighted) instead of a lone back link,
            // so the record's sections all carry the same permission-based menu
            // (Mike 2026-09-10). Only when we actually loaded the row to edit.
            if ( isset( $paintops_edit_job_row ) && $paintops_edit_job_row && function_exists( 'paintops_render_job_actions_bar' ) ) {
                echo wp_kses( paintops_render_job_actions_bar( $paintops_edit_job_row, 'edit' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            echo wp_kses( paintops_screen_title( "Edit {$isJobType} #{$getEditId}", '', 'edit' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // WHERE THIS RECORD SITS, AND THE BUTTONS TO MOVE IT (Mike 2026-09-20:
            // "no way to change the status of the job... when editing a job, which
            // should be available there as well").
            //
            // NOT the same question as the "Current Status" pills inside the form
            // below. Those pick Quote / Estimate / Bid / Job, which is what KIND of
            // record this is (jobType, isBid, the customer-facing wording). This is
            // the lifecycle: open, active, completed, Not Won. The form had no
            // control for completed or not_won at all, so a job could be marked
            // complete from the board and from the rows menu but not from the one
            // screen dedicated to editing it.
            //
            // MUST STAY ABOVE THE <form> TAG: each button is its own form and
            // nested forms do not work.
            if ( isset( $paintops_edit_job_row ) && $paintops_edit_job_row && function_exists( 'paintops_render_stage_move_strip' ) ) {
                if ( function_exists( 'paintops_pipeline_notice' ) ) {
                    $po_edit_stage_notice = paintops_pipeline_notice();
                    if ( $po_edit_stage_notice !== '' ) {
                        echo '<div class="paintops-notice is-success" style="margin:0 0 12px;">' . esc_html( $po_edit_stage_notice ) . '</div>';
                    }
                }
                echo wp_kses( paintops_render_stage_move_strip( $paintops_edit_job_row ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            echo wp_kses( "<div>", paintops_kses_allowed_html(), paintops_kses_protocols() );
        } else {
            // Nav is already shown once at the top of the page (see the routing
            // block above), this branch only runs for ?newJob=1, its own
            // dedicated page now rather than a collapsible box on the
            // dashboard, so no need to render it again here.
            $po_nt = paintops_screen_title_tag();
            echo "<{$po_nt} id=\"paintopsNewJobHeading\" class=\"po-screen-title\">New Request / Job</{$po_nt}>" . paintops_screen_lead( 'newjob' ) . "<div>";
            // Every "+ New Request" link across the app (Jobs list, Customers
            // page, dashboard alerts) points at ?newJob=1, the Current Status
            // pill just inside the form is where Quote/Estimate/Bid/Job actually
            // gets picked, so this heading deliberately doesn't try to name all
            // four itself. Landing here puts the nav bar above the fold, so
            // jump straight past it to the actual form instead of leaving the
            // visitor to scroll down manually every time.
            paintops_add_inline_script( "document.addEventListener('DOMContentLoaded', function () { var h = document.getElementById('paintopsNewJobHeading'); if (h) { h.scrollIntoView({block: 'start'}); } });" );
        }
        if ( !empty( $paintops_job_nonce_stale ) || !empty( $paintops_job_refill ) ) {
            // Refill the typed fields after a timed-out save, a refused save
            // (someone else's change) or a validation error on an edit. Read-only:
            // nothing here is saved, the user presses the button again.
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce failed, that is why this runs; nothing is written
            foreach ( [
                'custFirst',
                'custLast',
                'custPhone',
                'custEmail',
                'custServiceAddress',
                'custServiceCity',
                'custServiceState',
                'custServiceZip',
                'jobTitle',
                'jobCat',
                'jobClass',
                'startYear',
                'startMonth',
                'startDay',
                'startTime',
                'reqDays'
            ] as $paintops_refill_key ) {
                if ( isset( $_POST[$paintops_refill_key] ) && !is_array( $_POST[$paintops_refill_key] ) ) {
                    ${$paintops_refill_key} = sanitize_text_field( wp_unslash( $_POST[$paintops_refill_key] ) );
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the form's own value variables
                }
            }
            if ( isset( $_POST['jobDesc'] ) ) {
                $jobDesc = sanitize_textarea_field( wp_unslash( $_POST['jobDesc'] ) );
            }
            // EVERYTHING ELSE THE FORM POSTS (audit 2026-10-26 P2-5, decision 3).
            // The list above covered the text boxes only, so the notes, the
            // painters, the scope boxes, the plan, the exclude box, the status,
            // the crew, the tax picker and the area came back from the row (or
            // the defaults) under a banner saying "your values are still below",
            // and Save again then stored a mix. Now every field comes back.
            $master_notes = sanitize_textarea_field( wp_unslash( $_POST['master_notes'] ?? '' ) );
            $scopeInterior = ( !empty( $_POST['scopeInterior'] ) ? 1 : 0 );
            $scopeExterior = ( !empty( $_POST['scopeExterior'] ) ? 1 : 0 );
            $exclude_from_reports = ( !empty( $_POST['exclude_from_reports'] ) ? 1 : 0 );
            if ( isset( $_POST['payment_plan'] ) && !is_array( $_POST['payment_plan'] ) ) {
                $payment_plan = ( function_exists( 'paintops_sanitize_payment_plan' ) ? paintops_sanitize_payment_plan( sanitize_text_field( wp_unslash( $_POST['payment_plan'] ) ) ) : sanitize_text_field( wp_unslash( $_POST['payment_plan'] ) ) );
            }
            $crew_id = ( isset( $_POST['crew_id'] ) && !is_array( $_POST['crew_id'] ) ? (int) $_POST['crew_id'] : (int) ($crew_id ?? 0) );
            // The painters, as the stored "#1##5#" string the checklist reads.
            $reqWorkers = '';
            foreach ( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['reqWorkers'] ?? [] ) ) ) ) as $paintops_refill_worker ) {
                $reqWorkers .= '#' . $paintops_refill_worker . '#';
            }
            // The area, typed in the site's unit: stored-unit here, the way the
            // save path does it, so the redisplay block below converts it back
            // once and the field shows what was typed.
            $paintops_refill_area = trim( (string) ($_POST['paintableSqft'] ?? '') );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- cast to a number
            if ( $paintops_refill_area !== '' && (float) $paintops_refill_area > 0 ) {
                $paintableSqft = ( function_exists( 'paintops_area_to_storage' ) ? round( paintops_area_to_storage( (float) $paintops_refill_area ), 2 ) : (float) $paintops_refill_area );
            } else {
                $paintableSqft = '';
                $paintable_sqft = null;
            }
            // The status pill and the tax picker are applied where each is
            // derived further down (see $paintops_refill_status / _tax).
            $paintops_refill_status = sanitize_text_field( wp_unslash( $_POST['recordStatus'] ?? '' ) );
            if ( !in_array( $paintops_refill_status, [
                'quote',
                'estimate',
                'bid',
                'job'
            ], true ) ) {
                $paintops_refill_status = '';
            }
            $paintops_refill_tax_on = !empty( $_POST['has_job_tax'] );
            $paintops_refill_tax_key = ( isset( $_POST['job_tax_rate'] ) && !is_array( $_POST['job_tax_rate'] ) ? sanitize_text_field( wp_unslash( $_POST['job_tax_rate'] ) ) : '' );
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }
        $reqWorkers = $reqWorkers ?? '';
        // the checklist reads it whenever a day is set; a new form has no row to spread
        $jobCat = $jobCat ?? '';
        $jobClass = $jobClass ?? '';
        $jobType = $jobType ?? '';
        $reqDays = ( isset( $reqDays ) && $reqDays !== '' ? $reqDays : 1 );
        // Defaults to 1 day, shown/editable whenever "Job" is picked, new or existing.
        // Paintable area comes in under TWO different names and both have to
        // be honored: editing an existing job spreads the row into scalars, so
        // it arrives as the COLUMN name ($paintable_sqft), while redisplaying
        // a form that failed validation carries the POST name ($paintableSqft).
        // Whichever is set wins, in that order, and neither being set leaves
        // the field blank rather than 0.
        if ( !isset( $paintableSqft ) || $paintableSqft === '' ) {
            $paintableSqft = ( isset( $paintable_sqft ) && $paintable_sqft !== null && $paintable_sqft !== '' ? $paintable_sqft : '' );
        }
        // Both of those names now hold SQ FT (the POST path converts on the way
        // in, the column is sq ft by definition), so one conversion here covers
        // both and the field shows the unit its own label claims.
        if ( $paintableSqft !== '' && $paintableSqft !== null && function_exists( 'paintops_area_from_storage' ) ) {
            $paintableSqft = round( paintops_area_from_storage( (float) $paintableSqft ), 2 );
        }
        $isBid = $isBid ?? 0;
        $quote_label = $quote_label ?? 'quote';
        // A new request starts on the site's default plan (no deposit on Free,
        // setup audit 1.2.092). It used to start on the online card deposit,
        // which then stayed listed on Free with its Stripe note. A saved
        // request always arrives here with its own plan and keeps it.
        $payment_plan = $payment_plan ?? (( function_exists( 'paintops_default_payment_plan' ) ? paintops_default_payment_plan() : 'no_deposit' ));
        $jobTitle = $jobTitle ?? '';
        $jobDesc = $jobDesc ?? '';
        $master_notes = $master_notes ?? '';
        $exclude_from_reports = ( isset( $exclude_from_reports ) ? (int) $exclude_from_reports : 0 );
        // A NEW job inherits whatever Business Settings says new jobs should
        // do; an existing job shows its own stamp and nothing else.
        $tax_rate = ( isset( $tax_rate ) ? (float) $tax_rate : -1 );
        if ( $tax_rate < 0 ) {
            // The COMBINED default (first entry of the rate list), so a
            // GST + PST default selects its own option in the picker (1.2.079).
            // All four stamp fields are seeded, not just the percent: the
            // picker matches an option line for line since 1.2.080, and a
            // percent with no label would read as a retired stamp.
            $po_tax_first = ( function_exists( 'paintops_tax_rates' ) ? paintops_tax_rates() : [] );
            $po_tax_seed = ( function_exists( 'paintops_tax_default_on' ) && paintops_tax_default_on() ? $po_tax_first[0] ?? null : null );
            $tax_rate = ( $po_tax_seed ? (float) $po_tax_seed['percent'] : 0.0 );
            $tax_label = ( $po_tax_seed ? (string) $po_tax_seed['label'] : '' );
            $tax2_rate = ( $po_tax_seed ? (float) ($po_tax_seed['percent2'] ?? 0) : 0.0 );
            $tax2_label = ( $po_tax_seed ? (string) ($po_tax_seed['label2'] ?? '') : '' );
        }
        $tax2_rate = ( isset( $tax2_rate ) ? (float) $tax2_rate : 0.0 );
        $tax2_label = $tax2_label ?? '';
        $custFirst = $custFirst ?? '';
        $custLast = $custLast ?? '';
        $custServiceAddress = $custServiceAddress ?? '';
        $custServiceCity = $custServiceCity ?? '';
        $custServiceState = $custServiceState ?? '';
        $custServiceZip = $custServiceZip ?? '';
        $custPhone = $custPhone ?? '';
        $custEmail = $custEmail ?? '';
        // The single "Current Status" dropdown below shows one of four
        // choices, derived from jobType + isBid + quote_label (which is all
        // that's actually stored), Job always wins if jobType is already
        // 2, then Bid, then Estimate, else Quote. New (non-edit) forms fall
        // through to 'quote', matching what "Quote" used to be the only
        // real default.
        if ( (string) $jobType === '2' ) {
            $currentStatus = 'job';
        } elseif ( !empty( $isBid ) ) {
            $currentStatus = 'bid';
        } elseif ( $quote_label === 'estimate' ) {
            $currentStatus = 'estimate';
        } else {
            $currentStatus = 'quote';
        }
        // A NEW request defaults to whatever this user picked last time
        // (stored at save, see paintops_last_record_status), quoting habits
        // are sticky per company. An edit keeps showing the record's real
        // stored status derived above.
        if ( !isset( $_GET['editEid'] ) ) {
            $paintopsLastStatus = (string) get_user_meta( get_current_user_id(), 'paintops_last_record_status', true );
            if ( in_array( $paintopsLastStatus, array(
                'quote',
                'estimate',
                'bid',
                'job'
            ), true ) ) {
                $currentStatus = $paintopsLastStatus;
            }
        }
        // A refused save keeps the pill the person had chosen (decision 3).
        if ( !empty( $paintops_refill_status ) ) {
            $currentStatus = $paintops_refill_status;
        }
        ?>

	<?php 
        if ( paintops_maps_api_key() !== '' ) {
            ?>
	<?php 
            // The Maps JS loader is enqueued with the script that defines
            // initAutocomplete as a dependency (see the addr-row below), so the
            // async load can never run the callback before it exists (Mike
            // 2026-07-24: autocomplete dead until a refresh won the race).
            ?>
	<?php 
        } else {
            ?>
	<?php 
            if ( current_user_can( 'manage_options' ) ) {
                ?>
	<p class="description po-maps-off" style="margin:0 0 10px;color:var(--po-text-muted,#777);"><em>Address suggestions are off. Type the address below, or <a href="<?php 
                echo esc_url( paintops_settings_open_url( 'admin.php?page=paintops-settings&po_open=setup-health&po_entry=google-maps-key' ) );
                ?>">turn them on under PaintClarity &gt; Settings &gt; Google Maps</a>.</em></p>
	<?php 
            }
            ?>
	<?php 
        }
        ?>


  <?php 
        // po-reqform scopes the section-separation styles to THIS form
        // (Mike 2026-09-20: "please separate sections with css"). Scoped, not
        // global: .job-form-section is used by dashboards and half a dozen other
        // forms across the app, and restyling it everywhere to fix one screen is
        // how a visual pass turns into a regression hunt.
        ?>
  <?php 
        // autocomplete="off" (audit 2026-10-26 P2-6, decision 20c): after a
        // save and Back, the browser re-fetched this form and put the typed values
        // back into it, and Create made a twin. The customer picker fills the
        // fields by script, which is unaffected.
        ?>
  <form method="POST" class="po-reqform" autocomplete="off">
	<span class="paintops-required">*</span> Required fields.<hr><br>
	

<div class="job-form-section">Customer Info</div>

<?php 
        // Existing-customer picker: fills First/Last/Address/City/Zip/Phone/
        // Email from a customer already in the Customers table (see
        // includes/customers.php), the same "select known, or + New" pattern
        // already used for expense Vendors on the Financials form. "+ New
        // Customer" (or leaving the picker on its default option) just leaves
        // the fields below exactly as they already were, manual entry, same
        // as before this picker existed.
        /*
         * THE PICKER IS CAPPED, AND THE CAP IS BY RECENCY, NOT BY ALPHABET
         * (Mike 2026-09-20).
         *
         * Two payloads hang off this one query, not one. The <option> list is the
         * obvious half; the other is paintopsCustomerPickerData below, a JSON map of
         * every customer plus every address from their past jobs, inlined so the
         * picker can fill the fields with no round trip. MEASURED IN THE HARNESS
         * WITH SYNTHETIC CUSTOMERS, THE JSON RUNS ABOUT 2.8x THE OPTION LIST:
         *
         *      customers      options      picker JSON      whole page
         *              5        0.3 KB           0.9 KB          68 KB
         *            300         19 KB            54 KB         145 KB
         *          1,000         63 KB           178 KB         325 KB
         *          3,000        193 KB           538 KB         848 KB
         *
         * So capping the dropdown alone would have left the bigger half untouched.
         * Both are built from THIS result set, which is why one LIMIT fixes both.
         * If you ever split them, cap both.
         *
         * ORDER BY last job, NOT by name, and this is the part that matters. An
         * alphabetical list cut at 500 truncates somewhere around the letter M: the
         * customer is missing because of their name, which is arbitrary and
         * invisible. Cutting by "who have I actually worked for lately" drops people
         * nobody has touched in years instead, which is the right thing to lose. The
         * kept rows are then sorted BY NAME IN PHP for display, so the list still
         * reads alphabetically. Sorting in SQL would have fought the LIMIT.
         *
         * MAX(job id) is the recency signal rather than a date column: it needs no
         * date parsing, no timezone, and no agreement between MySQL and SQLite about
         * date functions. Customers with no job at all sort last but are still
         * eligible, so a customer added by hand this morning is not excluded.
         */
        $paintops_customer_cap = (int) apply_filters( 'paintops_customer_picker_cap', 500 );
        $paintops_customer_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", paintops_table( 'customers' ) ) );
        $existing_customers = $wpdb->get_results( $wpdb->prepare(
            "SELECT c.id, c.first_name, c.last_name, c.service_address, c.service_city, c.service_state, c.service_zip, c.phone, c.email\n       FROM %i c\n       LEFT JOIN (SELECT customer_id, MAX(id) AS last_job FROM %i WHERE customer_id > 0 GROUP BY customer_id) j\n         ON j.customer_id = c.id\n      ORDER BY CASE WHEN j.last_job IS NULL THEN 1 ELSE 0 END ASC, j.last_job DESC, c.id DESC\n      LIMIT %d",
            paintops_table( 'customers' ),
            paintops_table( 'jobs' ),
            $paintops_customer_cap
        ) );
        $existing_customers = ( $existing_customers ?: [] );
        /*
         * A CUSTOMER THE PAGE WAS OPENED FOR IS ALWAYS IN THE LIST, CAP OR NO CAP.
         * Arriving from "New Quote" on the Customers page, or editing an old job,
         * names a specific customer. If that person happens to sit outside the most
         * recent 500, the picker would come up blank on the one customer the screen
         * exists for, and the form would look like it had forgotten them. So when
         * the prefill id is not in the capped set, fetch that single row and put it
         * in. One extra query, and only on the pages that name a customer.
         */
        $paintops_prefill_cid = (int) ($prefillCustomerId ?? 0);
        if ( $paintops_prefill_cid > 0 ) {
            $paintops_have_prefill = false;
            foreach ( $existing_customers as $c ) {
                if ( (int) $c->id === $paintops_prefill_cid ) {
                    $paintops_have_prefill = true;
                    break;
                }
            }
            if ( !$paintops_have_prefill ) {
                $paintops_prefill_row = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_name, last_name, service_address, service_city, service_state, service_zip, phone, email FROM %i WHERE id = %d", paintops_table( 'customers' ), $paintops_prefill_cid ) );
                if ( $paintops_prefill_row ) {
                    $existing_customers[] = $paintops_prefill_row;
                }
            }
        }
        // Alphabetical for display, which is how a person reads a list of names.
        // Case-insensitive so "de Vries" does not sort away from "De Vries".
        usort( $existing_customers, static function ( $a, $b ) {
            $cmp = strcasecmp( (string) $a->first_name, (string) $b->first_name );
            return ( $cmp !== 0 ? $cmp : strcasecmp( (string) $a->last_name, (string) $b->last_name ) );
        } );
        $paintops_customer_hidden = max( 0, $paintops_customer_total - count( $existing_customers ) );
        // Keep the manual entry fields collapsed by default only when a real,
        // specific customer is already selected, either because we're editing a
        // job that has real data to show, or because we arrived here from a "New
        // Quote" link on the Customers page with $prefillCustomerId already set
        // (see above). Otherwise (no customers yet, or a brand-new job where
        // nobody has picked anyone from the dropdown) show the fields open,
        // there's no other way to type in a new customer's info, since the
        // picker's own "+ New Customer" option only reveals them via JS after
        // it's touched (see the change handler below), and someone creating a
        // job as a shortcut may never touch the picker at all.
        $show_customer_fields = empty( $existing_customers ) || isset( $_GET['editEid'] ) || empty( $prefillCustomerId ?? 0 );
        $customer_lookup = [];
        foreach ( ( $existing_customers ?: [] ) as $c ) {
            $customer_lookup[(int) $c->id] = [
                'first'   => $c->first_name,
                'last'    => $c->last_name,
                'address' => $c->service_address,
                'city'    => $c->service_city,
                'state'   => $c->service_state,
                'zip'     => $c->service_zip,
                'phone'   => $c->phone,
                'email'   => $c->email,
            ];
        }
        // Multiple addresses per customer (2026-07-19, Mike's ask, DERIVED
        // design): a customer's known addresses = their primary (above) plus
        // every distinct service address on their past jobs, no separate
        // address book to maintain, importing old jobs grows each customer's
        // list automatically. One grouped query for all customers; each
        // customer's list is attached to the same lookup map the picker JS
        // already uses. Dedupe is case-insensitive on address+zip.
        $paintops_addr_rows = $wpdb->get_results( $wpdb->prepare( "SELECT customer_id, custServiceAddress, custServiceCity, custServiceState, custServiceZip, COUNT(*) AS uses\n     FROM %i\n     WHERE customer_id > 0 AND custServiceAddress != ''\n     GROUP BY customer_id, custServiceAddress, custServiceCity, custServiceState, custServiceZip", paintops_table( 'jobs' ) ) );
        foreach ( (array) $paintops_addr_rows as $ar ) {
            $cid = (int) $ar->customer_id;
            if ( !isset( $customer_lookup[$cid] ) ) {
                continue;
            }
            if ( !isset( $customer_lookup[$cid]['addresses'] ) ) {
                // Primary first (when set), so it stays the default pick.
                $customer_lookup[$cid]['addresses'] = [];
                if ( trim( (string) $customer_lookup[$cid]['address'] ) !== '' ) {
                    $customer_lookup[$cid]['addresses'][] = [
                        'address' => $customer_lookup[$cid]['address'],
                        'city'    => $customer_lookup[$cid]['city'],
                        'state'   => $customer_lookup[$cid]['state'],
                        'zip'     => $customer_lookup[$cid]['zip'],
                    ];
                }
            }
            $dupe = false;
            foreach ( $customer_lookup[$cid]['addresses'] as $known ) {
                if ( strcasecmp( trim( (string) $known['address'] ), trim( (string) $ar->custServiceAddress ) ) === 0 && strcasecmp( trim( (string) $known['zip'] ), trim( (string) $ar->custServiceZip ) ) === 0 ) {
                    $dupe = true;
                    break;
                }
            }
            if ( !$dupe ) {
                $customer_lookup[$cid]['addresses'][] = [
                    'address' => $ar->custServiceAddress,
                    'city'    => $ar->custServiceCity,
                    'state'   => $ar->custServiceState,
                    'zip'     => $ar->custServiceZip,
                ];
            }
        }
        ?>
<div class="po-custpick">
    <label for="existingCustomerPicker">Select Existing Customer</label>
    <?php 
        // TYPE TO FILTER, NOT A SECOND QUERY (Mike 2026-09-20, picking this over
        // an AJAX search). The box filters the options ALREADY ON THE PAGE, so
        // there is no endpoint, no nonce, no loading state, and it keeps working
        // on a job site with no signal. The input is rendered here rather than
        // created in JS so it is in the markup for anyone reading the page, but
        // it starts hidden and job-form-customer-filter.js reveals it: with no
        // JS a filter box that filters nothing is worse than no box at all.
        //
        // Only worth showing once the list is long enough to be a nuisance. At a
        // dozen customers the select itself is faster than typing.
        $paintops_show_filter = count( $existing_customers ) >= 12;
        if ( $paintops_show_filter ) {
            ?>
    <input type="search" id="existingCustomerFilter" class="po-custpick-filter" hidden
           autocomplete="off" autocapitalize="none" spellcheck="false"
           placeholder="Filter by name or address"
           aria-controls="existingCustomerPicker">
    <p class="po-custpick-count" id="existingCustomerCount" hidden aria-live="polite"></p>
    <?php 
        }
        ?>
    <select id="existingCustomerPicker" translate="no" class="notranslate">
        <option value="">-- Select existing customer --</option>
        <?php 
        foreach ( $existing_customers as $c ) {
            $picker_label = trim( $c->first_name . ' ' . $c->last_name );
            if ( $picker_label === '' ) {
                $picker_label = 'Customer #' . $c->id;
            }
            if ( !empty( $c->service_address ) ) {
                $picker_label .= ', ' . $c->service_address;
            }
            ?>
        <option value="<?php 
            echo (int) $c->id;
            ?>" <?php 
            selected( (int) $c->id, (int) ($prefillCustomerId ?? 0) );
            ?>><?php 
            echo esc_html( $picker_label );
            ?></option>
        <?php 
        }
        ?>
        <option value="__new__">+ New Customer</option>
    </select>
    <?php 
        // SAY SO WHEN THE CAP BITES. A list that silently stops is the thing
        // that makes someone re-add a customer they already have, and then the
        // books carry two of them. This names the number and points at the one
        // screen that holds all of them.
        if ( $paintops_customer_hidden > 0 ) {
            ?>
    <p class="po-custpick-more">
        Showing your <?php 
            echo esc_html( number_format( count( $existing_customers ) ) );
            ?> most recent customers.
        <?php 
            echo esc_html( number_format( $paintops_customer_hidden ) );
            ?> older
        <?php 
            echo esc_html( ( $paintops_customer_hidden === 1 ? 'one is' : 'ones are' ) );
            ?> not in this list.
        <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'customers' => 1,
            ] ) );
            ?>">Find them in Customers</a>.
    </p>
    <?php 
        }
        ?>
    <input type="hidden" id="selected_customer_id" name="selected_customer_id" value="<?php 
        echo esc_attr( ( !empty( $prefillCustomerId ) ? (int) $prefillCustomerId : '' ) );
        ?>">
</div>

<div id="customerAddressPickWrap" style="display:none;margin-top:10px;">
    <label for="customerAddressPick">Service address for this job</label>
    <select id="customerAddressPick"></select>
</div>

<?php 
        // Existing-customer picker behavior (fill/collapse the manual fields,
        // known-address picker) lives in assets/js/job-form-customer-picker.js;
        // the lookup map built above rides along as its config.
        paintops_enqueue_script( 'job-form-customer-picker', 'var paintopsCustomerPickerData = ' . wp_json_encode( $customer_lookup ) . ';' );
        if ( $paintops_show_filter ) {
            // Travels with the filter input above; if that input stops rendering,
            // this stops being enqueued with it.
            paintops_enqueue_script( 'job-form-customer-filter' );
        }
        ?>

    <div id="customerManualFields" class="hidden-box<?php 
        echo esc_attr( ( $show_customer_fields ? ' show' : '' ) );
        ?>">
    <label for="custFirst">First Name <span class="paintops-required">*</span></label>
    <input type="text" id="custFirst" name="custFirst" autocomplete="given-name" autocapitalize="words" placeholder="i.e. Stacy" value="<?php 
        echo esc_attr( $custFirst );
        ?>">

    <label for="custLast">Last Name <span class="paintops-required">*</span></label>
    <input type="text" id="custLast" name="custLast" autocomplete="family-name" autocapitalize="words"  placeholder="i.e. Holmes" value="<?php 
        echo esc_attr( $custLast );
        ?>">
<?php 
        // City/State/Zip placeholder examples pulled from this business's own
        // Company Profile address (PaintClarity > Business > Company Profile),
        // falls back to a generic example for any part that isn't set/parseable,
        // e.g. on a fresh install with only the sample defaults still in place.
        $paintopsAddrFmt = ( function_exists( 'paintops_address_format' ) ? paintops_address_format() : [
            'state_label'     => 'State',
            'state_maxlength' => 2,
            'state_uppercase' => true,
            'zip_label'       => 'Zip Code',
            'example_city'    => 'Englewood',
            'example_state'   => 'FL',
            'example_zip'     => '34224',
        ] );
        $paintopsBizAddr = ( function_exists( 'paintops_business_address_parts' ) ? paintops_business_address_parts() : [
            'city'  => '',
            'state' => '',
            'zip'   => '',
        ] );
        $cityPlaceholder = 'i.e. ' . (( $paintopsBizAddr['city'] !== '' ? $paintopsBizAddr['city'] : $paintopsAddrFmt['example_city'] ));
        $statePlaceholder = 'i.e. ' . (( $paintopsBizAddr['state'] !== '' ? $paintopsBizAddr['state'] : $paintopsAddrFmt['example_state'] ));
        $zipPlaceholder = 'i.e. ' . (( $paintopsBizAddr['zip'] !== '' ? $paintopsBizAddr['zip'] : $paintopsAddrFmt['example_zip'] ));
        // Country (Business Settings > Company Profile) drives the State/Zip
        // field labels below and whether State gets capped to 2 letters + forced
        // uppercase, US/Canadian province codes fit that, Australian ones
        // (NSW, VIC...) don't, and most other countries don't use a short code
        // at all, so this only applies where it actually holds.
        $stateFieldLabel = esc_html( $paintopsAddrFmt['state_label'] );
        $zipFieldLabel = esc_html( $paintopsAddrFmt['zip_label'] );
        $stateMaxlengthAttr = ( (int) $paintopsAddrFmt['state_maxlength'] > 0 ? ' maxlength="' . (int) $paintopsAddrFmt['state_maxlength'] . '"' : '' );
        $stateUppercaseStyle = ( !empty( $paintopsAddrFmt['state_uppercase'] ) ? ' style="text-transform:uppercase;"' : '' );
        ?>
<div class="addr-row">
	<?php 
        // Defines the global initAutocomplete() Maps callback
        // (assets/js/job-form-address-autocomplete.js); the Google loader below
        // lists that handle as a dependency, so the async Maps load can never
        // run the callback before it exists (Mike 2026-07-24: autocomplete dead
        // until a refresh won the race).
        paintops_enqueue_script( 'job-form-address-autocomplete' );
        if ( paintops_maps_api_key() !== '' ) {
            wp_enqueue_script(
                'paintops-google-maps-job-form',
                'https://maps.googleapis.com/maps/api/js?key=' . paintops_maps_api_key() . '&loading=async&libraries=places&callback=initAutocomplete',
                ['paintops-job-form-address-autocomplete'],
                null,
                [
                    'strategy'  => 'async',
                    'in_footer' => true,
                ]
            );
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google serves the current Maps JS; a version pin is not applicable
        }
        ?>

	<div>
    <label for="custServiceAddress">Service Address <span class="paintops-required">*</span></label>
    <input type="text" id="custServiceAddress" name="custServiceAddress" autocomplete="street-address" autocapitalize="words"  placeholder="i.e. 1234 Easy St" value="<?php 
        echo esc_attr( $custServiceAddress );
        ?>">
    </div>

	<div>
    <label for="custServiceCity">City <span class="paintops-required">*</span></label>
    <input type="text" id="custServiceCity" name="custServiceCity" autocomplete="address-level2" autocapitalize="words"  placeholder="<?php 
        echo esc_attr( $cityPlaceholder );
        ?>" value="<?php 
        echo esc_attr( $custServiceCity );
        ?>">
    </div>

	<div>
    <label for="custServiceState"><?php 
        echo wp_kses( $stateFieldLabel, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></label>
    <input type="text" id="custServiceState" name="custServiceState" autocomplete="address-level1" autocapitalize="characters"<?php 
        echo wp_kses( $stateMaxlengthAttr, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?> placeholder="<?php 
        echo esc_attr( $statePlaceholder );
        ?>" value="<?php 
        echo esc_attr( $custServiceState );
        ?>"<?php 
        echo wp_kses( $stateUppercaseStyle, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>>
    </div>

	<div>
    <label for="custServiceZip"><?php 
        echo wp_kses( $zipFieldLabel, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?> <span class="paintops-required">*</span></label>
    <input type="text" id="custServiceZip" name="custServiceZip" inputmode="numeric" autocomplete="postal-code"  placeholder="<?php 
        echo esc_attr( $zipPlaceholder );
        ?>" value="<?php 
        echo esc_attr( $custServiceZip );
        ?>">
    </div>
</div>
    <label for="custPhone">Customer Phone <span class="paintops-required">*</span></label>
    <input type="tel" id="custPhone" name="custPhone" inputmode="tel" autocomplete="tel"  placeholder="i.e. 941-123-4567" value="<?php 
        echo esc_attr( $custPhone );
        ?>">
    
    <label for="custEmail">Customer Email <i>(Optional)</i> Not required until a quote is complete.</label>
    <input type="email" id="custEmail" name="custEmail" inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false"  placeholder="i.e. somebody@gmail.com" value="<?php 
        echo esc_attr( $custEmail );
        ?>">
    </div>
    
<div class="job-form-section">Job Info</div>
    <label>Current Status <span class="paintops-required">*</span></label>
    <div class="paintops-status-pills" id="recordStatusPills">
      <div class="paintops-status-pill<?php 
        echo esc_attr( ( $currentStatus === 'quote' ? ' active' : '' ) );
        ?>" data-value="quote">Quote</div>
      <div class="paintops-status-pill<?php 
        echo esc_attr( ( $currentStatus === 'estimate' ? ' active' : '' ) );
        ?>" data-value="estimate">Estimate</div>
      <div class="paintops-status-pill<?php 
        echo esc_attr( ( $currentStatus === 'bid' ? ' active' : '' ) );
        ?>" data-value="bid">Bid</div>
      <div class="paintops-status-pill<?php 
        echo esc_attr( ( $currentStatus === 'job' ? ' active' : '' ) );
        ?>" data-value="job">Job</div>
    </div>
    <input type="hidden" id="recordStatus" name="recordStatus" value="<?php 
        echo esc_attr( $currentStatus );
        ?>">
    <?php 
        // Describe only the document headings and working status implemented here.
        $status_descriptions = [
            'quote'    => 'Use Quote to prepare a Quote document for this request. Save the request, then create its document.',
            'estimate' => 'Use Estimate to prepare an Estimate document for this request. Save the request, then create its document.',
            'bid'      => 'Use Bid to prepare a Bid proposal for this request. The document uses bid headings for the scope of work.',
            'job'      => 'Use Job to plan the work and track its progress. Existing records keep their document type; a new Job starts with Quote.',
        ];
        ?>
    <div id="recordStatusDescription" class="paintops-status-description"><?php 
        echo esc_html( $status_descriptions[$currentStatus] ?? '' );
        ?></div>
    <details><summary>Document type and Job status</summary><p>Quote, Estimate and Bid keep their selected document headings. Converting a request to a Job, using Mark as Won or editing a Job keeps its saved document type. A new Job starts with Quote. These are PaintClarity document and work-status labels.</p></details>

<?php 
        paintops_enqueue_style( 'job-form' );
        // .paintops-status-description + .paintops-scope-area-checks (assets/css/job-form.css)
        ob_start();
        ?>
(function() {
    var pillsWrap = document.getElementById('recordStatusPills');
    var hiddenField = document.getElementById('recordStatus');
    var descriptionBox = document.getElementById('recordStatusDescription');
    var statusDescriptions = <?php 
        echo wp_json_encode( $status_descriptions );
        ?>;
    if (!pillsWrap || !hiddenField) return;

    pillsWrap.addEventListener('click', function(e) {
        var pill = e.target.closest('.paintops-status-pill');
        if (!pill) return;

        pillsWrap.querySelectorAll('.paintops-status-pill').forEach(function(p) {
            p.classList.remove('active');
        });
        pill.classList.add('active');
        var value = pill.getAttribute('data-value');
        hiddenField.value = value;
        hiddenField.dispatchEvent(new Event('change', { bubbles: true }));
        if (descriptionBox) {
            descriptionBox.textContent = statusDescriptions[value] || '';
        }
    });
})();
<?php 
        paintops_add_inline_script( (string) ob_get_clean() );
        ?>

    <label for="jobCat">Job Category <span class="paintops-required">*</span> <?php 
        echo wp_kses( paintops_tooltip( 'Manage categories under PaintClarity > Business.' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></label>
    <select id="jobCat" name="jobCat">
      <?php 
        foreach ( paintops_job_categories() as $cat_id => $cat ) {
            ?>
      <option value="<?php 
            echo esc_attr( (string) $cat_id );
            ?>" <?php 
            selected( $jobCat, (string) $cat_id );
            ?>><?php 
            echo esc_html( $cat['name'] ?? "[{$cat_id}]" );
            ?></option>
      <?php 
        }
        ?>
    </select>

    <label>Work Areas <?php 
        echo wp_kses( paintops_tooltip( 'Check any that apply, a full repaint checks both. Narrows the Scope Components checklist on the New/Edit Quote screen to just what\'s relevant (interior items won\'t show up on an exterior-only job, and vice versa).' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></label>
    <div class="paintops-scope-area-checks">
        <label class="paintops-scope-area-check"><input type="checkbox" id="scopeInterior" name="scopeInterior" value="1" <?php 
        checked( !empty( $scopeInterior ) );
        ?>> Interior</label>
        <label class="paintops-scope-area-check"><input type="checkbox" id="scopeExterior" name="scopeExterior" value="1" <?php 
        checked( !empty( $scopeExterior ) );
        ?>> Exterior</label>
    </div>
    <?php 
        // .paintops-scope-area-checks styling is part of
        // assets/css/job-form.css (enqueued just above).
        ?>

    <label for="jobClass">Job Classification <?php 
        echo wp_kses( paintops_tooltip( 'For internal financial report usage. This allows PaintClarity to calculate profits per job classification.' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></label>
	<select id="jobClass" name="jobClass">
	  <?php 
        foreach ( paintops_job_classifications() as $class_id => $class_label ) {
            ?>
	  <option value="<?php 
            echo esc_attr( (string) $class_id );
            ?>" <?php 
            selected( $jobClass, (string) $class_id );
            ?>><?php 
            echo esc_html( $class_label );
            ?></option>
	  <?php 
        }
        ?>
	</select>

    <label for="payment_plan">Deposit / Payment Plan <?php 
        echo wp_kses( paintops_tooltip( ( function_exists( 'paintops_online_payments_ready' ) && paintops_online_payments_ready() ? 'Set this before sending the quote. It decides whether the customer is asked for a deposit before work starts, and whether they get a link to pay it by card.' : 'Set this before sending the quote. It decides whether the customer is asked for a deposit before work starts.' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?></label>
    <select id="payment_plan" name="payment_plan">
      <?php 
        $paintops_plan_default = ( function_exists( 'paintops_default_payment_plan' ) ? paintops_default_payment_plan() : 'deposit_online' );
        // Online card deposits are Pro; the Pro answer is stripped from Free (backlog 4).
        $po_deposit_online_ok = false;
        foreach ( paintops_payment_plan_options() as $plan_key => $plan_label ) {
            // Free tier: don't OFFER the online-card plan (Stripe is Pro),
            // but keep it listed when this record already uses it, so
            // editing an old job never silently rewrites its plan.
            if ( $plan_key === 'deposit_online' && !$po_deposit_online_ok && (string) ($payment_plan ?? '') !== 'deposit_online' ) {
                continue;
            }
            ?>
      <option value="<?php 
            echo esc_attr( $plan_key );
            ?>" <?php 
            selected( $payment_plan ?? $paintops_plan_default, $plan_key );
            ?>><?php 
            echo esc_html( $plan_label );
            ?></option>
      <?php 
        }
        ?>
    </select>

<?php 
        if ( paintops_user_can_manage() ) {
            // The picker below lists the 40 most recent jobs' customer names and
            // description snippets across the whole business, fine for staff,
            // but well beyond what a Painter/Helper's "Can create jobs" permission
            // is meant to expose, so it's staff-only rather than shown to a
            // worker creating a job of their own.
            // Job Title Remarks / Job Description helper: a "copy from a past job"
            // picker that fills both fields at once from a real past job, this used
            // to be paired with a separate, category-based static template, but real
            // past jobs are consistently more useful than a generic one, so the
            // template field was removed and this picker is now the only auto-fill.
            $past_jobs = $wpdb->get_results( $wpdb->prepare( "SELECT id, jobTitle, jobCat, custFirst, custLast, jobDesc FROM %i WHERE jobDesc != '' ORDER BY id DESC LIMIT 40", paintops_table( 'jobs' ) ) );
            $past_job_lookup = [];
            foreach ( ( $past_jobs ?: [] ) as $pj ) {
                $past_job_lookup[(int) $pj->id] = [
                    'title' => stripslashes( $pj->jobTitle ),
                    'desc'  => stripslashes( $pj->jobDesc ),
                ];
            }
            ?>
<div class="pv-quick-actions" style="margin:-6px 0 14px;">
    <a class="job-form-toggle" onclick="toggleFade('pastJobPickerBox')"><span class="dashicons dashicons-backup" aria-hidden="true"></span>Copy Title &amp; Description From a Past Job</a>
</div>
<div id="pastJobPickerBox" class="hidden-box">
    <label for="pastJobPicker">Select a Past Job</label>
    <select id="pastJobPicker">
        <option value="">-- Select a past job --</option>
        <?php 
            foreach ( ( $past_jobs ?: [] ) as $pj ) {
                $pj_label = trim( $pj->custFirst . ' ' . $pj->custLast );
                if ( !empty( $pj->jobTitle ) ) {
                    $pj_label .= ', ' . stripslashes( $pj->jobTitle );
                }
                $pj_snippet = trim( str_replace( ["\r", "\n"], ' ', stripslashes( $pj->jobDesc ) ) );
                if ( strlen( $pj_snippet ) > 60 ) {
                    $pj_snippet = substr( $pj_snippet, 0, 60 ) . '...';
                }
                ?>
        <option value="<?php 
                echo (int) $pj->id;
                ?>"><?php 
                echo esc_html( trim( $pj_label . ' (' . $pj_snippet . ')' ) );
                ?></option>
        <?php 
            }
            ?>
    </select>
    <p class="description">Picking one fills in both Job Title Add-On and Job Description below. You'll be asked to confirm if either already has text.</p>
</div>
<?php 
        } else {
            $past_job_lookup = [];
        }
        ?>

    <label for="jobTitle">Job Title Add-On (Optional, Keep it Short)</label>
    <input type="text" id="jobTitle" name="jobTitle" placeholder="i.e. Touchups Only" value="<?php 
        echo esc_attr( stripslashes( $jobTitle ) );
        ?>">

    <label for="jobDesc">Brief Job Description <span class="paintops-required">*</span></label>
    <textarea id="jobDesc" name="jobDesc" rows="8" placeholder="i.e. Full house exterior quote for stucco and facia. Owner will be home for a walkaround the property."><?php 
        echo esc_textarea( stripslashes( $jobDesc ) );
        ?></textarea>
<?php 
        // NO AI SCOPE TOOLS ON THIS FORM (Mike 2026-09-20: "AI feedback should
        // be available in new quotes, not a new request since requests will not be
        // given to the customer").
        //
        // paintops_render_ai_scope_tools() used to render here as well as on the
        // quote builder. The three tools it draws all exist to improve wording the
        // CUSTOMER will read: feedback on the description, a rewrite of it, and a
        // materials list drawn from it. A request's Brief Job Description is an
        // internal note that never leaves the office, so polishing its prose bought
        // nothing and put three AI buttons in front of someone just trying to write
        // down what a caller wanted. They live on the quote builder alone now,
        // against the Description of Work, which is the wording that is actually
        // sent out. See the AI Tools drawer in estimates.php.
        ?>

    <label for="master_notes">Master Notes (Optional)</label>
    <textarea id="master_notes" name="master_notes" rows="5" placeholder="Pinned reference for the crew, e.g.:&#10;Materials &amp; supplies: 6 gal SW Emerald exterior, 12 tubes caulk&#10;Gate/door code: 4821#&#10;Parking: driveway only, don't block neighbor&#10;Pets: friendly dog in back yard&#10;Quiet hours: no loud work before 8am"><?php 
        echo esc_textarea( stripslashes( $master_notes ) );
        ?></textarea>
    <p class="description">Always-visible notes shown on the job page for anyone assigned to this job. Good for the practical details a crew needs on site. The AI materials list has an "Add to job notes" button that drops its results in here.</p>

    <?php 
        // The "No materials needed" flag MOVED to the Add Expense page
        // (?jobAddReceipt=, Mike 2026-07-23: "probably my first place to
        // look", it's where the no-materials reminder links to). The job
        // save deliberately does NOT write no_materials_needed at all,
        // so editing a job never resets a flag set over there.
        ?>
    <label style="display:block;margin-top:14px;font-weight:normal;">
        <input type="checkbox" name="exclude_from_reports" value="1" <?php 
        checked( $exclude_from_reports, 1 );
        ?>>
        Exclude this job from financial reports
    </label>
    <p class="description">When checked, this job's payments, costs, and hours are left out of the Business Financial Report and the Business page's tax-year totals. Use it for a demo, a freebie, or a personal job you don't want in the books. (It still appears normally everywhere else.)</p>

<?php 
        // Per-job tax. Nothing renders at all when the business has no
        // rate configured, which is the whole Florida case: painting services
        // aren't taxed there, so the owner should never see a tax control.
        // One rate configured gives the plain checkbox; more than one adds a
        // picker beside it for a shop working across a county or state line.
        // The wording is whatever the owner named the rate, because the same
        // mechanic is sales tax in South Dakota, gross receipts tax in New
        // Mexico, and 19% VAT in Germany.
        $po_tax_rates = ( function_exists( 'paintops_tax_rates' ) ? paintops_tax_rates() : [] );
        // A job stamped with a rate that is no longer in the list (retired
        // jurisdiction, or the default changed) shows and posts ITS OWN rate,
        // so an untouched save keeps it (2026-09-29 audit). The stamp is what
        // the sent quote says; only a deliberate change should move it.
        $po_tax_stamped = (float) $tax_rate > 0;
        // "In the list" means an offered rate equal to the stamp LINE FOR LINE
        // (both percents and both labels), not merely the same combined
        // percent (audit 2026-10-13, P2-4): a stamp of GST 5 + PST 7 is not
        // "HST 12%", and an untouched save must not turn one into the other.
        // Each option posts the entry's key; the stamp posts 'stamp'.
        $po_tax_stamp = [
            'rate'   => (float) $tax_rate,
            'rate2'  => (float) ($tax2_rate ?? 0),
            'label1' => (string) ($tax_label ?? ''),
            'label2' => (string) ($tax2_label ?? ''),
        ];
        $po_tax_in_list = false;
        $po_tax_selected = '';
        if ( $po_tax_stamped && function_exists( 'paintops_tax_entry_matches_stamp' ) ) {
            foreach ( $po_tax_rates as $po_rate_chk ) {
                if ( paintops_tax_entry_matches_stamp( $po_rate_chk, $po_tax_stamp ) ) {
                    $po_tax_in_list = true;
                    $po_tax_selected = (string) ($po_rate_chk['key'] ?? '');
                    break;
                }
            }
        }
        if ( $po_tax_stamped && !$po_tax_in_list ) {
            // "GST + PST" for a split stamp: the row's scalars are spread into
            // $tax_label / $tax2_label / $tax2_rate on an edit (1.2.079).
            $po_tax_stamp_name = (string) ($tax_label ?? 'Tax');
            if ( !empty( $tax2_rate ) && (float) $tax2_rate > 0 ) {
                $po_tax_stamp_name .= ' + ' . (string) (( ($tax2_label ?? '') !== '' ? $tax2_label : 'Tax 2' ));
            }
            $po_tax_rates[] = [
                'label'   => $po_tax_stamp_name . ' (no longer offered)',
                'percent' => (float) $tax_rate,
                'stamped' => true,
                'key'     => 'stamp',
            ];
            $po_tax_selected = 'stamp';
        }
        if ( !$po_tax_stamped && !empty( $po_tax_rates ) ) {
            $po_tax_selected = (string) ($po_tax_rates[0]['key'] ?? '');
        }
        if ( !empty( $po_tax_rates ) ) {
            $po_tax_on = (float) $tax_rate > 0;
            // A refused save keeps the picker as the person left it (decision 3);
            // a key the list does not offer is ignored, the stamp stays.
            if ( isset( $paintops_refill_tax_on ) ) {
                $po_tax_on = (bool) $paintops_refill_tax_on;
                foreach ( $po_tax_rates as $po_rate_refill ) {
                    if ( (string) ($po_rate_refill['key'] ?? '') === (string) $paintops_refill_tax_key ) {
                        $po_tax_selected = (string) $paintops_refill_tax_key;
                        break;
                    }
                }
            }
            $po_tax_multi = count( $po_tax_rates ) > 1;
            ?>
    <label style="display:block;margin-top:14px;font-weight:normal;">
        <input type="checkbox" name="has_job_tax" id="has_job_tax" value="1" <?php 
            checked( $po_tax_on, true );
            ?>>
        <?php 
            if ( $po_tax_multi ) {
                ?>
            This job is taxed
        <?php 
            } else {
                ?>
            Has <?php 
                echo esc_html( paintops_format_tax_percent( (float) $po_tax_rates[0]['percent'] ) );
                ?>% <?php 
                echo esc_html( (string) ($po_tax_rates[0]['name'] ?? $po_tax_rates[0]['label']) );
                ?>
        <?php 
            }
            ?>
    </label>
    <?php 
            if ( !$po_tax_multi ) {
                ?>
        <input type="hidden" name="job_tax_rate" value="<?php 
                echo esc_attr( $po_tax_selected );
                ?>">
    <?php 
            }
            ?>
    <?php 
            if ( $po_tax_multi ) {
                ?>
    <p style="margin:6px 0 0 24px;">
        <label for="job_tax_rate" style="font-weight:normal;">Rate</label>
        <select name="job_tax_rate" id="job_tax_rate">
            <?php 
                foreach ( $po_tax_rates as $po_rate ) {
                    ?>
                <option value="<?php 
                    echo esc_attr( (string) ($po_rate['key'] ?? '') );
                    ?>" <?php 
                    selected( (string) ($po_rate['key'] ?? '') === $po_tax_selected );
                    ?>>
                    <?php 
                    echo esc_html( ($po_rate['name'] ?? $po_rate['label']) . ': ' . paintops_format_tax_percent( (float) $po_rate['percent'] ) . '%' );
                    ?>
                </option>
            <?php 
                }
                ?>
        </select>
    </p>
    <?php 
            }
            ?>
    <?php 
            if ( $po_tax_stamped && !$po_tax_in_list ) {
                ?>
        <p class="description" style="margin-left:24px;">This job is stamped at <?php 
                echo esc_html( paintops_format_tax_percent( (float) $tax_rate ) );
                ?>% <?php 
                echo esc_html( $po_tax_stamp_name ?? (string) $tax_label );
                ?>, which is not one of today's rates. Saving keeps that stamp unless you pick a different rate above.</p>
    <?php 
            }
            ?>
    <p class="description">The quote total includes this; it is passed through to the taxing authority, so it is <strong>not</strong> income: profit, margin, and every report that measures what the business earned read this job net of it. What the customer owes, the deposit, the invoice, and the balance due all still include it. Rates and what to call them are set under Business Settings &gt; Pricing Rules.</p>
<?php 
        }
        ?>

<?php 
        ob_start();
        ?>
(function() {
    var pastJobData = <?php 
        echo wp_json_encode( $past_job_lookup );
        ?>;
    var jobTitleField = document.getElementById('jobTitle');
    var jobDescField = document.getElementById('jobDesc');

    document.addEventListener('change', function(e) {
        if (e.target.id === 'pastJobPicker') {
            var picked = e.target.value;
            var data = pastJobData[picked];
            if (picked === '' || !data) return;

            var hasExisting = (jobTitleField && jobTitleField.value.trim() !== '') || (jobDescField && jobDescField.value.trim() !== '');
            if (hasExisting && !window.confirm('Replace the current Job Title Add-On and/or Job Description with this past job\'s text?')) {
                e.target.value = '';
                return;
            }

            if (jobTitleField) jobTitleField.value = data.title || '';
            if (jobDescField) jobDescField.value = data.desc || '';
            e.target.value = '';
        }
    });
})();
<?php 
        paintops_add_inline_script( (string) ob_get_clean() );
        ?>


	<div class="job-form-section" id="schedule">Scheduling</div>


<div class="addr-row addr-row-2">
	<div>
    <label for="jobDate">Date <i>(Optional)</i></label>
    <?php 
        $paintops_date_set = isset( $startYear ) && (int) $startYear > 2000;
        $paintops_date_val = ( $paintops_date_set ? sprintf(
            '%04d-%02d-%02d',
            (int) $startYear,
            (int) ($startMonth ?? 1),
            (int) ($startDay ?? 1)
        ) : '' );
        ?>
    <input type="date" id="jobDate" min="2025-01-01" max="2099-12-31" value="<?php 
        echo esc_attr( $paintops_date_val );
        ?>">
    <input type="hidden" id="pyear" name="startYear" value="<?php 
        echo esc_attr( ( $paintops_date_set ? (string) (int) $startYear : '0' ) );
        ?>">
    <input type="hidden" id="pmonth" name="startMonth" value="<?php 
        echo esc_attr( ( $paintops_date_set ? (string) (int) $startMonth : '0' ) );
        ?>">
    <input type="hidden" id="pday" name="startDay" value="<?php 
        echo esc_attr( ( $paintops_date_set ? (string) (int) $startDay : '0' ) );
        ?>">
    <?php 
        // The jobDate -> hidden year/month/day sync is part of
        // assets/js/job-form.js (enqueued at the top of this form).
        ?>
    </div>

	<div>
	<label for="startTime">Arrival Time <i>(Optional)</i></label>
	<select id="startTime" name="startTime">
	  <?php 
        $paintops_time_set = isset( $startTime ) && is_string( $startTime ) && $startTime !== '';
        echo wp_kses( '<option value=""' . (( $paintops_time_set ? '' : ' selected' )) . '>Not scheduled yet</option>', paintops_kses_allowed_html(), paintops_kses_protocols() );
        // Generate 15-minute intervals from 7:00 to 19:00
        for ($h = 7; $h <= 19; $h++) {
            for ($m = 0; $m < 60; $m += 15) {
                $time = sprintf( '%02d:%02d', $h, $m );
                $label = date( 'g:i A', strtotime( $time ) );
                $selected = ( $paintops_time_set && $startTime === $time ? 'selected' : '' );
                echo wp_kses( "<option value=\"{$time}\" {$selected}>{$label}</option>", paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
        }
        // The old note here warned that conflicts were not checked until the
        // job was saved. That stopped being true in v1.2.014: time off and
        // overlapping jobs are now checked live on new and existing jobs
        // alike. See includes/crew-availability.php.
        ?>
	</select>
	<div>
    <label for="reqWorkers">Workers Or Estimator(s)</label>
	  <?php 
        // Crew quick-fill (2026-07-19, v1.0.105): picking a crew checks its
        // members into the boxes below and stamps the hidden crew_id
        // (recorded on the job for the calendar filter + per-crew profit).
        // Manual checkbox changes after picking keep the stamp, real life
        // is "Crew A plus Danny"; picking "No crew" clears the stamp and
        // unchecks everyone. Workers stay the source of truth (reqWorkers).
        $paintops_form_crews = ( function_exists( 'paintops_get_crews' ) ? paintops_get_crews() : [] );
        $paintops_form_crew_id = (int) ($crew_id ?? 0);
        if ( $paintops_form_crews ) {
            echo '<div style="margin:0 0 10px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">';
            echo '<label for="paintopsCrewPick" style="margin:0;">Quick-fill a crew:</label>';
            echo '<select id="paintopsCrewPick" style="min-width:160px;">';
            echo '<option value="0">No crew</option>';
            foreach ( $paintops_form_crews as $pc ) {
                $pc_members = paintops_crew_member_ids( $pc );
                echo wp_kses( '<option value="' . (int) $pc->id . '" data-members="' . esc_attr( implode( ',', $pc_members ) ) . '"' . selected( $paintops_form_crew_id, (int) $pc->id, false ) . '>' . esc_html( $pc->name ) . ' (' . count( $pc_members ) . ')</option>', paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            echo '</select>';
            // (2026-09-15) The little crew-color swatch that used to sit here
            // is GONE. It was a 14px unlabeled square carrying the crew's
            // calendar color, and because this row wraps, it routinely broke
            // onto its own line and floated alone above the worker
            // checkboxes, where it reads as a rendering glitch rather than
            // as information (Mike: "a blue box about 5px x 5px is being
            // displayed, it should not be there"). Nothing else on this form
            // used it. The crew color still drives the calendar.
            echo '</div>';
            echo '<input type="hidden" name="crew_id" id="paintopsCrewId" value="' . (int) $paintops_form_crew_id . '">';
            paintops_add_inline_script( '
			(function(){
				var sel = document.getElementById("paintopsCrewPick");
				if (!sel) { return; }
				sel.addEventListener("change", function(){
					var opt = sel.options[sel.selectedIndex];
					var ids = (opt.getAttribute("data-members") || "").split(",").filter(Boolean);
					document.querySelectorAll("input[name=\'reqWorkers[]\']").forEach(function(cb){
						cb.checked = ids.indexOf(cb.value) !== -1;
					});
					var hid = document.getElementById("paintopsCrewId");
					if (hid) { hid.value = sel.value; }
				});
			})();
			' );
        }
        // Administrators/Editors plus anyone with the Painter/Helper role
        // (see paintops_get_assignable_workers(), a plain user_level
        // check alone misses Painter/Helper accounts, which don't carry one).
        $results = paintops_get_assignable_workers();
        if ( $results ) {
            foreach ( $results as $row ) {
                $uid = $row->ID;
                // Prefer the person's Painters/Helpers nickname over the WP
                // username/display name so assignment reads in friendly names.
                $display_name = ( function_exists( 'paintops_worker_display_label' ) ? paintops_worker_display_label( (int) $uid ) : $row->display_name );
                if ( $display_name === '' ) {
                    $display_name = $row->display_name;
                }
                // The conflict badge is rendered by the availability script
                // below, not baked in here (2026-09-17). What used to sit
                // at this spot was one query for other jobs sharing the
                // exact START DAY: it could not see a three-day job
                // overlapping this one on day two, never ran on a NEW job
                // because it lived inside the edit branch, never looked at
                // time off at all, and went stale the moment someone
                // changed the date, since it was rendered once and never
                // again. See includes/crew-availability.php.
                if ( !empty( $startDay ) ) {
                    // $reqWorkers stored like #1##5##6#
                    if ( in_array( (int) $uid, paintops_parse_worker_ids( $reqWorkers ), true ) ) {
                        $checked = " checked";
                    } else {
                        $checked = "";
                    }
                } else {
                    $checked = "";
                }
                // data-po-worker is what the availability script hangs its
                // per-worker badge off; the badge itself is injected into
                // .po-worker-flags so nothing here has to know about it.
                $po_tpl_html = "<div class='po-worker-row' data-po-worker='" . (int) $uid . "'>\n    <input \n        style='width: 28px; height: 28px; margin: 0 8px 0 0;' \n        type='checkbox' \n        id='worker_{$uid}' \n        value='{$uid}' \n        name='reqWorkers[]' {$checked}>\n    <label for='worker_{$uid}' style='margin: 0; line-height: 28px;'>{$display_name}</label>\n    <span class='po-worker-flags'></span>\n</div>";
                echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
        }
        ?>

    </div>
	
	<div id="job-only-reqdays">
    <label for="reqDays"># Day Job (For Calendar &amp; Scheduling)</label>
    <input type="number" step="1" min="1" max="90" inputmode="numeric" id="reqDays" name="reqDays" value="<?php 
        echo esc_attr( $reqDays ?? '' );
        ?>">
    </div>

    <?php 
        // Paintable area (1.2.056+). Sits with Workers and Days on purpose:
        // those three together ARE a production rate, and this is the one of
        // the three the plugin never kept. Optional everywhere; a blank stays
        // NULL rather than becoming 0, so an unanswered job never drags a
        // measured rate down. The Paint Calculator can fill it in for you
        // from its own result, see includes/trade-calculators.php.
        //
        // The label says Sq Meters on a metric site and the number typed here
        // is read in that unit; the column itself is always sq ft. See
        // paintops_area_to_storage() in paintops.php.
        //
        // step="any", NOT step="1". On a metric site the value shown here is a
        // converted figure (2,400 sq ft reads as 222.97 sq meters), and with a
        // step of 1 the browser refuses to submit the form at all until
        // someone rounds it: "Please enter a valid value". The field was
        // blocking its own page for every metric install.
        $po_area_unit = ( function_exists( 'paintops_area_unit_label' ) ? paintops_area_unit_label( true ) : 'Sq Ft' );
        ?>
    <div>
    <label for="paintableSqft">Paintable Area (<?php 
        echo esc_html( $po_area_unit );
        ?>, optional)</label>
    <input type="number" step="any" min="0" max="10000000" inputmode="decimal" id="paintableSqft" name="paintableSqft" value="<?php 
        echo esc_attr( ( isset( $paintableSqft ) && $paintableSqft !== null && $paintableSqft !== '' ? (string) (float) $paintableSqft : '' ) );
        ?>" placeholder="i.e. 2400">
    <p class="description" style="margin:4px 0 0;font-size:12px;">Used with the hours your crew logs to work out your own production rate. Leave blank if you are not sure.</p>
    </div>

    </div>

</div>
<?php 
        // "Check If Job Is Complete" removed (Mike 2026-07-23): completion
        // lives on the job view's Complete pill / board moves, the edit
        // form no longer reads or writes the completed column at all.
        ?>

<?php 
        // The "# Day Job" / Paint Colors job-only visibility toggle is part of
        // assets/js/job-form.js (enqueued at the top of this form).
        ?>

	<br><br>

    <?php 
        // Paint Colors used to be its own click-through page (?jobPaintColors=X),
        // then its own separate <form>/save-button sitting below this one,
        // Mike's call both times was that a color/area/quantity table doesn't
        // need a save action of its own, it should just be part of saving the
        // job. $embedded=true here skips that inner <form>/submit button (a
        // <form> can't nest inside this one anyway) and just renders the
        // fields + hidden nonce, so they ride along inside THIS form and get
        // saved by paintops_save_job_paint_colors_from_post() from the main job-save
        // handler above once "Update Job" is clicked, see the
        // isset($editJobId) success branch.
        if ( isset( $_GET['editEid'] ) && function_exists( 'paintops_render_job_paint_colors_box' ) ) {
            // Paint Colors only applies once this is an actual Job (Mike
            // 2026-07-22): a Quote/Estimate/Bid record hides the table via the
            // same job-only toggle as reqDays/complete above, and it appears
            // live the moment the "Job" pill is picked. The fields still ride
            // along in the POST while hidden, so any color rows already saved
            // survive a record that moves between statuses.
            echo '<div id="job-only-paintcolors" style="margin-top:18px;' . (( $currentStatus === 'job' ? '' : 'display:none;' )) . '">';
            paintops_render_job_paint_colors_box( $getEditId, true );
            echo '</div>';
        }
        ?>

    <?php 
        echo wp_kses( $formAction, paintops_kses_allowed_html(), paintops_kses_protocols() );
        ?>
    <div class="paintops-sticky-save">
        <button type="submit" class="button button-primary"><?php 
        echo esc_html( $submitName );
        ?></button>
    </div>
  </form>
  <?php 
        if ( isset( $_GET['editEid'] ) ) {
            ?>
    <p style="margin-top:16px;">
        <?php 
            if ( paintops_user_can_view_financials() ) {
                ?>
        <a href="<?php 
                echo esc_url( paintops_admin_url( [
                    'jobFinancials' => (int) $getEditId,
                ] ) );
                ?>" class="paintops-btn paintops-btn-secondary">Edit Financials for this <?php 
                echo esc_html( $isJobType );
                ?> &rarr;</a>
        <?php 
            }
            ?>
        <a href="<?php 
            echo esc_url( paintops_admin_url( [
                'jobPhotos' => (int) $getEditId,
            ] ) );
            ?>" class="paintops-btn paintops-btn-secondary">Job Notes &amp; Photos &rarr;</a>
        <?php 
            // Mike 2026-09-15. It belongs in THIS row rather than inside the
            // Paint Colors card above: this row is the form's "related
            // screens for this job" row, and the Visualizer is a place you
            // go, not a control on this form. Carrying the job id is the
            // point of the link, it is what fills the customer name and
            // service address into the printed Color Proposal
            // (paintops_visualizer_sheet_subject()). Same manage gate as
            // the page it opens, which turns away anyone who fails it.
            ?>
        <?php 
            if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() ) {
                ?>
        <a href="<?php 
                echo esc_url( paintops_admin_url( [
                    'visualizer' => 1,
                    'job'        => (int) $getEditId,
                ] ) );
                ?>" class="paintops-btn paintops-btn-secondary">Color Visualizer &rarr;</a>
        <?php 
            }
            ?>
    </p>
    <p style="color:#777;font-size:13px;">Financials and photos still save separately from their own links above, paint colors now save together with the rest of the job.</p>
  <?php 
        }
        ?>
</div>
</div>

    <?php 
    }
    // ===================================================
    // Show single job
    // ===================================================
    if ( isset( $_GET['viewEid'] ) && $_GET['viewEid'] > 0 ) {
        $getJobID = intval( $_GET['viewEid'] );
        // "Mark as Won" from the job view (2026-07-19, audit P0 #1): staff
        // converts a quote-stage record to an active Job right where they're
        // looking, same state change as the Job Board's "Mark as Job" move.
        // Runs BEFORE the row fetch below so the page renders the new state.
        // The posted id must be the job being viewed, this is a per-record
        // action, not a bulk endpoint.
        if ( isset( $_POST['paintops_mark_won'] ) && paintops_user_can_manage() && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_mark_won_nonce'] ?? '' ) ), 'paintops_mark_won_action' ) && (int) ($_POST['job_id'] ?? 0) === $getJobID ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
            $wpdb->update(
                paintops_table( 'jobs' ),
                [
                    'jobType'    => 2,
                    'completed'  => 0,
                    'not_won'    => 0,
                    'updated_on' => paintops_db_now(),
                ],
                [
                    'id' => $getJobID,
                ],
                [
                    '%d',
                    '%d',
                    '%d',
                    '%s'
                ],
                ['%d']
            );
            // completed goes back to 0 above, so a completion stamp left
            // over from a previous life would outlive the state it
            // described.
            paintops_set_job_completion_date( $getJobID, false );
            if ( function_exists( 'paintops_mark_estimate_accepted_on_win' ) ) {
                paintops_mark_estimate_accepted_on_win( $getJobID );
            }
            // Offer to set the schedule right away (Mike 2026-09-12): a newly
            // won job usually needs a start date next, so link straight to the
            // Scheduling section of Edit Job (#schedule anchor on that form).
            $po_sched_url = paintops_admin_url( [
                'editEid' => $getJobID,
            ] ) . '#schedule';
            echo '<div class="paintops-notice is-success" style="margin:0 0 12px;">Marked as won. This record is now an active Job. <a href="' . esc_url( $po_sched_url ) . '">Edit the schedule &rarr;</a></div>';
        }
        // Mark as Not Won from the job view (Mike 2026-07-23), the losing
        // mirror of Mark as Won above. Same state change as the Job Board's
        // not_won move (job-pipeline.php): not_won = 1, jobType untouched,
        // and the manual win stamp cleared so Request Performance stays
        // honest. The record lands in the board's Not Won drawer (revivable).
        if ( isset( $_POST['paintops_mark_not_won'] ) && paintops_user_can_manage() && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_mark_not_won_nonce'] ?? '' ) ), 'paintops_mark_not_won_action' ) && (int) ($_POST['job_id'] ?? 0) === $getJobID ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- value is cast to a number, sanitization not applicable
            $wpdb->update(
                paintops_table( 'jobs' ),
                [
                    'not_won'    => 1,
                    'updated_on' => paintops_db_now(),
                ],
                [
                    'id' => $getJobID,
                ],
                ['%d', '%s'],
                ['%d']
            );
            if ( function_exists( 'paintops_clear_estimate_win_stamp' ) ) {
                paintops_clear_estimate_win_stamp( $getJobID );
            }
            echo '<div class="paintops-notice is-success" style="margin:0 0 12px;">Marked as Not Won. It now lives in the Not Won drawer on the Job Board, where it can be revived if the customer comes back.</div>';
        }
        // Toggle complete from the header pill (Mike 2026-07-23): staff
        // clicks the Complete / Not Complete badge on the job view to flip
        // it, both directions, behind a nonce + a confirm() on the pill.
        // Jobs only; runs BEFORE the row fetch so the page renders the new
        // state. The worker-facing Mark Complete flow (one-way, emails the
        // office) is separate and unchanged.
        // POST, not GET (2026-08-31): a state-changing GET link could be
        // fired by link prefetchers or duplicated requests, silently
        // flipping the job and flipping it right back, which matches the
        // stale-state symptom Mike reported on 1.0.273. A form post is
        // never prefetched.
        // The write + redirect MOVED OUT to paintops_handle_complete_toggle()
        // on template_redirect priority 1 (2026-09-16). It cannot live here:
        // the app canvas renders at priority 5 and has already sent output by
        // the time this shortcode runs, so the redirect-after-write could
        // never fire. It flipped the job and then emitted "Cannot modify
        // header information" and a truncated page with no success notice.
        // Nothing replaces it here on purpose; the handler owns the whole
        // action, and the ?completeToggled= notice below is what the owner
        // lands on afterwards.
        if ( isset( $_GET['completeToggled'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice flag set by the nonce-verified toggle redirect above, value compared against fixed strings
            echo '<div class="paintops-notice is-success" style="margin:0 0 12px;">' . (( sanitize_key( wp_unslash( $_GET['completeToggled'] ) ) === 'yes' ? 'Marked complete.' : 'Marked as not complete.' )) . '</div>';
        }
        // (The free-tier "Mark as Paid" action lived here 1.0.140-1.0.144;
        // it moved to the Needs Your Attention card on the main Jobs page,
        // Mike's call 2026-07-22, see dashboard-alerts.php.)
        $results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $getJobID ) );
        if ( $wpdb->last_error ) {
            paintops_report_db_error();
        }
        if ( $results ) {
            foreach ( $results as $row ) {
                // Shared with the painter-facing view, see
                // includes/job-view.php. is_staff => true here shows the
                // edit links, quote/invoice IDs, and audit fields; the
                // profit report is deliberately kept out of that shared
                // renderer entirely and only ever appended here, in the
                // staff-only code path.
                echo wp_kses( ( function_exists( 'paintops_render_job_view_card' ) ? paintops_render_job_view_card( $row, [
                    'is_staff' => true,
                ] ) : '<p>Job view unavailable.</p>' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                // The embedded profit report is Pro: stripped from Free (backlog 4).
                $po_fin_minimal_ok = false;
                if ( paintops_user_can_view_financials() ) {
                    // Pro + existence gated (2026-07-22, live bug on the free
                    // tier): the report shell wp_die()d its Pro teaser, which
                    // APPENDS WordPress's 500 die page (and its body
                    // max-width:700px CSS) onto the already-rendered job view,
                    // silent 500 + the whole desktop app squeezed to phone
                    // width. Embedded contexts never call into it on free.
                    if ( (int) $row->jobType !== 2 ) {
                        // A Request has no financials yet (Mike 2026-07-23):
                        // no gross/profit tiles that read like real money,
                        // just say when they'll appear.
                        $pvFinLabel = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote') ) : 'quote' );
                        echo '<div class="cs-financial-box"><p style="margin:0;color:var(--po-text-muted,#777);">Financials &amp; profitability will appear here once this ' . esc_html( strtolower( $pvFinLabel ) ) . ' is won and becomes a Job.</p></div>';
                    } elseif ( !function_exists( 'paintops_pro_code_present' ) ) {
                        if ( function_exists( 'paintops_render_pro_pointer' ) ) {
                            paintops_render_pro_pointer( 'Job Financials & Profitability' );
                        }
                    } elseif ( $po_fin_minimal_ok ) {
                        paintops_render_job_profit_report_page_minimal( (int) $row->id );
                    } elseif ( function_exists( 'paintops_render_upgrade_notice' ) ) {
                        paintops_render_upgrade_notice( 'Job Financials & Profitability', 'Track gross revenue, expenses, and hours for every job to see real profit and profit-per-hour.' );
                    }
                }
                // Administrators-only permanent delete. Only on the full job
                // view (never the shared card, so workers and non-admins never
                // see it). Posts paintops_delete_job, which runs the cascade
                // delete (paintops_delete_job_deep) and lands back on the list.
                if ( current_user_can( 'manage_options' ) ) {
                    $del_label = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $row->jobType, (int) $row->isBid, (string) $row->quote_label ) : 'job' );
                    // Money on the record is named in the confirm (audit 2026-09-29,
                    // "no period lock"): deleting a job silently took its payments
                    // and paid invoices out of every year-end report. The count is
                    // what an accountant would want said out loud before the click.
                    $del_money = '';
                    $del_pay_n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d", paintops_table( 'job_payments' ), (int) $row->id ) );
                    $del_pay_s = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE job_id = %d", paintops_table( 'job_payments' ), (int) $row->id ) );
                    $del_inv_n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %d AND status = 'paid'", paintops_table( 'job_invoices' ), (int) $row->id ) );
                    if ( $del_pay_n > 0 || $del_inv_n > 0 ) {
                        $del_money = ' This record carries ' . (( $del_pay_n > 0 ? $del_pay_n . ' payment' . (( $del_pay_n === 1 ? '' : 's' )) . ' totalling ' . paintops_currency_symbol() . number_format( $del_pay_s, 2 ) : '' )) . (( $del_pay_n > 0 && $del_inv_n > 0 ? ' and ' : '' )) . (( $del_inv_n > 0 ? $del_inv_n . ' paid invoice' . (( $del_inv_n === 1 ? '' : 's' )) : '' )) . '; deleting it removes that money from every report and tax summary for the year it was received. If the books for that year are closed, do not delete it.';
                    }
                    $del_btn = paintops_post_action_button( [
                        'action'  => 'paintops_delete_job',
                        'value'   => (int) $row->id,
                        'nonce'   => 'paintops_delete_job_' . (int) $row->id,
                        'label'   => 'Permanently Delete',
                        'confirm' => 'Permanently delete this ' . $del_label . ' and everything attached to it? This cannot be undone.' . $del_money,
                        'url'     => paintops_admin_url( [] ),
                        'tone'    => 'btn-danger',
                    ] );
                    // Neutral drawer (Mike 2026-07-22): with the drawer AND the
                    // confirm() as two deliberate steps, an always-red box read
                    // as an alarm on every visit. White card, gray border, muted
                    // summary; only the Permanently Delete button inside stays
                    // red, it's the actual destructive control and is only seen
                    // after the drawer is opened on purpose.
                    echo '<details style="border:1px solid var(--po-card-border,#ccd0d4);background:var(--po-card-bg,#fff);border-radius:8px;margin:26px 0 20px;max-width:560px;overflow:hidden;">';
                    echo '<summary style="cursor:pointer;padding:12px 16px;font-weight:600;color:var(--po-text-muted,#666);list-style:none;">Delete this ' . esc_html( $del_label ) . '</summary>';
                    echo '<div style="padding:2px 16px 16px;color:var(--po-text,#444);font-size:14px;">';
                    echo '<p style="margin:8px 0;"><strong>Permanently deletes this ' . esc_html( $del_label ) . '</strong> and everything attached to it: quotes and their add-ons, financials, expenses, hours, payments, paint colors, photos, notes and receipts, check-ins, invoices, logged messages, and any follow-up visits. This cannot be undone.</p>';
                    if ( $del_money !== '' ) {
                        echo '<p style="margin:8px 0;color:var(--po-negative,#b3261e);">' . esc_html( trim( $del_money ) ) . '</p>';
                    }
                    echo '<p style="margin:12px 0 4px;">' . wp_kses( $del_btn, paintops_kses_allowed_html(), paintops_kses_protocols() ) . '</p>';
                    echo '</div></details>';
                }
            }
        } else {
            echo "<p>Job not found.</p>";
        }
    } elseif ( $actionSelected != 1 ) {
        // THE VIEW TOGGLE IS HANDLED FIRST, BEFORE ANY OUTPUT (Mike
        // 2026-09-20: "clicking it does not update the link text").
        //
        // It used to run AFTER the title row had already been echoed, so the
        // label was drawn from the OLD stored view and the body from the new
        // one. Clicking "Switch to Board view" gave you the board under a
        // link still offering to switch to it. The state was always correct;
        // only the label was one click behind.
        //
        // ANY READ OF paintops_jobs_view() MUST HAPPEN AFTER THIS CALL.
        if ( function_exists( 'paintops_handle_jobs_view_toggle' ) ) {
            paintops_handle_jobs_view_toggle();
        }
        echo wp_kses( paintops_render_app_nav( 'dashboard' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        // The job search now lives app-wide in the top bar (Mike 2026-09-10:
        // "remove the search bar from the jobs page since that is now on the
        // app-wide header"), so the Jobs page just shows its title.
        // TITLE, THEN AN ACTION ROW UNDER IT (Mike 2026-09-20: "the new jobs
        // button is misaligned on desktop and mobile").
        //
        // The title used to be a FLEX ITEM in the same row as the button and
        // the links, and that is what looked broken. paintops_screen_title()
        // returns a .po-page-head masthead that carries the header rule as
        // its own border-bottom, so as a flex item the rule only spanned the
        // title's share of the row and stopped dead before the button. The
        // links bring a second rule of their own (.po-jrows-foot has a
        // border-bottom too), sitting at a different height again. Two part
        // rules at two heights with a tall solid button straddling them.
        //
        // So the masthead is back on its own line, full width, with one rule
        // under it, and the actions sit in a plain row beneath. This is the
        // SAME SHAPE AS ?expenses=1, which Mike called out as looking right:
        // title and rule, then "File a Receipt" left with the year tabs
        // pushed right by margin-left:auto. Do not put the title back in the
        // flex row.
        echo wp_kses( paintops_screen_title( 'Jobs' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '<div class="po-jobs-actions">';
        // A NEW JOB ACTION AT THE TOP OF THE LIST (Mike 2026-09-20: "there
        // needs to be an action to create a new job at the top").
        //
        // A standalone button sat here until 2026-07-19, when it was removed
        // on the grounds that the app bar puts a raised "+ New" on every page
        // and this was duplication. That argument was about the CHROME; this
        // is about the PAGE. The one screen whose whole subject is jobs should
        // name the action in its own words rather than making you find a
        // generic "+" that could mean six things, and on a phone the bottom
        // bar's "+" is at the far end of the screen from the list you are
        // reading. Gated exactly as that "+" is, so nobody sees an action
        // they cannot take.
        // The gate is written out in full rather than borrowed: $is_staff_nav
        // is local to paintops_render_app_nav() and does not exist in this
        // scope, which the first version of this line assumed and got an
        // "Undefined variable" warning printed onto the page for.
        if ( function_exists( 'paintops_user_can_manage' ) && paintops_user_can_manage() || function_exists( 'paintops_user_can_create_job' ) && paintops_user_can_create_job() ) {
            echo '<a class="paintops-btn paintops-btn-primary po-jobs-newbtn" href="' . esc_url( paintops_admin_url( [
                'newJob' => 1,
            ] ) ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>New Request / Job</a>';
            // was "New" (Mike 2026-10-07: the menu already says New; this one goes straight to the form)
        }
        echo wp_kses( ( function_exists( 'paintops_render_jobs_footer' ) ? paintops_render_jobs_footer() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        echo '</div>';
        // 1.2.095: the job list comes first. Setup cards and the old-records
        // note print after it (see $paintops_jobs_after_list below), so a
        // new request is not buried under two cards on a phone.
        ob_start();
        if ( function_exists( 'paintops_render_start_here_card' ) ) {
            paintops_render_start_here_card();
        }
        $paintops_start_here = ob_get_clean();
        ob_start();
        // One setup card: hide "Finish setting up" while Start here is open.
        if ( $paintops_start_here === '' && function_exists( 'paintops_render_setup_banner' ) ) {
            paintops_render_setup_banner();
        }
        $paintops_setup_banner = ob_get_clean();
        ob_start();
        if ( function_exists( 'paintops_odt_render_dashboard_notice' ) ) {
            paintops_odt_render_dashboard_notice();
        }
        if ( function_exists( 'paintops_pwa_render_install_chip' ) ) {
            paintops_pwa_render_install_chip();
        }
        $paintops_jobs_after_list = $paintops_start_here . $paintops_setup_banner . ob_get_clean();
        // (The view toggle is handled at the top of this branch now, before
        // the title row that draws its label.)
        // PAGE ORDER (Mike 2026-09-19). The work you are doing comes first.
        //   1. Active jobs, then Upcoming, as two tables with column headers
        //   2. Requests and Completed, folded  ] both inside paintops_render_job_rows()
        //   3. Needs Your Attention, folded
        //   4. Today's crew
        //   5. Communication, last contact per job
        //   6. Request Performance, a one-line teaser to its own page
        //
        // Needs Your Attention used to open the page and ran its scans on
        // every load whether or not anyone read them. It is now an accordion
        // UNDER the lists, and it summarizes itself in its summary line.
        //
        // The board branch keeps the old shape: it is not part of this
        // reorganization and its own renderer draws what it needs.
        if ( function_exists( 'paintops_jobs_view' ) && paintops_jobs_view() === 'rows' && function_exists( 'paintops_render_job_rows' ) ) {
            echo wp_kses( paintops_render_job_rows(), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !empty( $paintops_jobs_after_list ) ) {
                echo wp_kses( $paintops_jobs_after_list, paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            echo wp_kses( ( function_exists( 'paintops_render_dashboard_alerts' ) ? paintops_render_dashboard_alerts() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // Review Requests card, premium build only (see pro-services.php).
            echo wp_kses( ( function_exists( 'paintops_render_review_requests_card' ) ? paintops_render_review_requests_card() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_jobs_comms_section' ) ? paintops_render_jobs_comms_section() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            // NOT WON BELONGS TO BOTH VIEWS (Mike 2026-09-20). It was written
            // inline at the foot of the board, so a painter... an owner in the
            // rows view had no route to a lost lead at all: a Not Won record
            // shows in no board column and no row section, and this drawer is
            // the only way back to one. Same function the board calls.
            echo wp_kses( ( function_exists( 'paintops_render_not_won_drawer' ) ? paintops_render_not_won_drawer() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        } else {
            echo wp_kses( ( function_exists( 'paintops_render_dashboard_alerts' ) ? paintops_render_dashboard_alerts() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_review_requests_card' ) ? paintops_render_review_requests_card() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            echo wp_kses( ( function_exists( 'paintops_render_job_pipeline' ) ? paintops_render_job_pipeline() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            if ( !empty( $paintops_jobs_after_list ) ) {
                echo wp_kses( $paintops_jobs_after_list, paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            // COMMUNICATION BELONGS TO BOTH VIEWS TOO (Mike 2026-09-20:
            // 'Communication "nothing logged yet" is not shown when viewing
            // board view'). The same reconciliation as Not Won above, in the
            // other direction: this section was only ever added to the rows
            // branch. Its own renderer handles the empty case, which is the
            // state Mike was looking at.
            echo wp_kses( ( function_exists( 'paintops_render_jobs_comms_section' ) ? paintops_render_jobs_comms_section() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
        // TODAY'S CREW IS NOT ON THIS PAGE EITHER (Mike 2026-09-20). It
        // drew a heading with today's date and, under it, the jobs
        // scheduled for today. Every one of those was already in Active
        // Jobs at the top of the same page, with more about it: the
        // customer, the crew, the value and an Actions menu. A card whose
        // whole content is a subset of the first thing on the page is a
        // second place to look, not a second piece of information. On the
        // commonest day, nothing scheduled, it was a card that existed to
        // say nothing.
        //
        // paintops_render_todays_crew_widget() and its stylesheet went with
        // it rather than being left behind unreferenced, so it is two
        // deletes at wp.org: includes/todays-crew-widget.php and
        // assets/css/todays-crew-widget.css.
        // REQUEST PERFORMANCE IS NOT ON THIS PAGE (Mike 2026-09-19). It was
        // an always-open card at the bottom running three whole-table
        // aggregates over cs_estimates on every Jobs load, for a figure
        // nobody opens Jobs to read. The teaser now sits on the New Quote
        // screen, where the acceptance rate is actually relevant, and the
        // full report is its own page at ?requestPerf=1. Nothing about the
        // calculation moved: see includes/quote-stats-widget.php.
    }
    return ob_get_clean();
}

/**
 * The live AJAX search box shown top-right of the Jobs page (Mike
 * 2026-09-10). Typing 3+ characters queries paintops_ajax_job_search_suggest
 * and shows a dropdown of matching jobs; picking one opens that job
 * (?viewEid=), and pressing Enter jumps to the full Search Jobs results
 * page with searchIn=all. Markup only; the behavior lives in
 * assets/js/job-search-suggest.js, enqueued here with its config.
 */
function paintops_render_jobs_search_box() : string {
    // The Enter-key destination: the full results page, all fields, all
    // jobs, newest first. The term is appended by the JS (&searchFor=...).
    $search_base = paintops_admin_url( [
        'jobSearch'     => 1,
        'orderby'       => 'dStrt',
        'showCompleted' => 'showAllJobs',
        'searchIn'      => 'all',
    ] );
    paintops_enqueue_script( 'job-search-suggest', 'var paintopsJobSearchCfg = ' . wp_json_encode( [
        'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
        'nonce'      => wp_create_nonce( 'paintops_job_search_suggest' ),
        'action'     => 'paintops_job_search_suggest',
        'searchBase' => $search_base,
        'minChars'   => 3,
    ] ) . ';' );
    ob_start();
    ?>
	<div class="po-jobs-search" id="poJobSearch">
		<svg class="po-jobs-search-ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.35-4.35"/></svg>
		<input type="search" id="poJobSearchInput" class="po-jobs-search-input" placeholder="Search jobs&hellip;" autocomplete="off" role="combobox" aria-label="Search jobs" aria-expanded="false" aria-autocomplete="list" aria-controls="poJobSearchMenu">
		<div class="po-jobs-search-menu" id="poJobSearchMenu" role="listbox" hidden></div>
	</div>
	<?php 
    return (string) ob_get_clean();
}

/**
 * AJAX: live job-search suggestions for the Jobs-page search box. Returns
 * up to 10 jobs matching the term across name, address, phone, email, job
 * title, and (numeric term) job #, newest first. Staff-only.
 */
function paintops_ajax_job_search_suggest() : void {
    if ( !check_ajax_referer( 'paintops_job_search_suggest', 'nonce', false ) ) {
        wp_send_json_error( [
            'message' => 'Bad nonce.',
        ], 403 );
    }
    if ( !function_exists( 'paintops_user_can_manage' ) || !paintops_user_can_manage() ) {
        wp_send_json_error( [
            'message' => 'Not allowed.',
        ], 403 );
    }
    $term = ( isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '' );
    if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $term ) < 3 : strlen( $term ) < 3 ) ) {
        wp_send_json_success( [
            'results' => [],
        ] );
    }
    global $wpdb;
    $like = '%' . $wpdb->esc_like( $term ) . '%';
    $columns = [
        'custFirst',
        'custLast',
        'custEmail',
        'custServiceAddress',
        'custPhone',
        'jobTitle'
    ];
    $where = [];
    $values = [];
    foreach ( $columns as $c ) {
        $where[] = "{$c} LIKE %s";
        $values[] = $like;
    }
    if ( ctype_digit( $term ) ) {
        $where[] = "id = %d";
        $values[] = (int) $term;
    }
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only literal "col LIKE %s" fragments built in lockstep with $values; %i is the table name
    $sql = "SELECT id, jobType, isBid, quote_label, jobTitle, jobCat, custFirst, custLast, custServiceAddress, custServiceCity, custServiceState, completed, not_won FROM %i WHERE (" . implode( ' OR ', $where ) . ") ORDER BY startYear DESC, startMonth DESC, startDay DESC, id DESC LIMIT 10";
    $args = array_merge( [paintops_table( 'jobs' )], $values );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders ($sql) and $args are assembled in lockstep above
    $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
    if ( $wpdb->last_error ) {
        wp_send_json_error( [
            'message' => 'Query failed.',
        ], 500 );
    }
    $results = [];
    foreach ( (array) $rows as $r ) {
        $type = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) $r->jobType, (int) ($r->isBid ?? 0), (string) ($r->quote_label ?? 'quote') ) : 'Job' );
        $category = ( function_exists( 'paintops_get_category_details' ) ? (string) paintops_get_category_details( (int) $r->jobCat, 1 ) : '' );
        $name = trim( (string) $r->custFirst . ' ' . (string) $r->custLast );
        $title = paintops_job_display_title( $category, (string) $r->jobTitle );
        $label = '#' . (int) $r->id . ' ' . $title . (( $name !== '' ? ' (' . $name . ')' : '' ));
        $addr = trim( trim( (string) $r->custServiceAddress ) . ', ' . trim( (string) ($r->custServiceCity ?? '') . ' ' . (string) ($r->custServiceState ?? '') ), ' ,' );
        $status = ( (int) ($r->not_won ?? 0) === 1 ? 'Not Won' : (( (int) $r->jobType !== 2 ? $type : (( (int) $r->completed === 1 ? 'Complete' : 'Active' )) )) );
        // Literal middot (not the HTML entity) so esc_html keeps it as one
        // character instead of double-escaping it in the JSON the JS inserts.
        $sub = trim( $status . (( $addr !== '' ? ' ' . "·" . ' ' . $addr : '' )) );
        $results[] = [
            'label' => esc_html( $label ),
            'sub'   => esc_html( $sub ),
            'url'   => esc_url_raw( paintops_app_url( [
                'viewEid' => (int) $r->id,
            ] ) ),
        ];
    }
    wp_send_json_success( [
        'results' => $results,
    ] );
}

add_action( 'wp_ajax_paintops_job_search_suggest', 'paintops_ajax_job_search_suggest' );
/**
 * Dedicated job-search page (?jobSearch=1). This used to be the
 * "Filter These Results" section baked directly into the bottom of the
 * Jobs list (sort/completion filters, a single-column search, then up
 * to 20 matching job rows), it was pulled out onto its own page so
 * the Jobs page itself stays short (nav, New Request, alerts, crew,
 * Job Board, quote stats) instead of growing a search form and a
 * second job list underneath everything else. Reached via the search
 * box in the Job Board header (see paintops_render_job_pipeline() in
 * job-pipeline.php) rather than a nav link, since this is an
 * occasional lookup tool, not a primary destination.
 */
function paintops_render_job_search_page() : string {
    global $wpdb;
    ob_start();
    echo '<a href="' . esc_url( paintops_admin_url( [] ) ) . '" class="paintops-back-link"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>Back to Jobs</a>';
    echo wp_kses( paintops_screen_title( 'Search Jobs' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    $selJn = "";
    $selDs = " selected";
    $sqlExtra = '';
    $ob = "startYear DESC, startMonth DESC, startDay DESC, startTime DESC";
    // Default (no orderby param, e.g. a quick ?q= search): schedule date, newest first, so recent jobs lead instead of jobs scheduled long ago (Mike 2026-09-12)
    $searchFor = $selJAll = $selJActive = $selInAll = $selInFirst = $selInLast = $selInEmail = $selInAddress = $selInPhone = $selInJobNum = $selJCompleted = $empty ?? '';
    if ( isset( $_GET['orderby'] ) ) {
        if ( $_GET['orderby'] == 'jobNum' ) {
            $selJn = " selected";
            $ob = "id DESC";
        } else {
            $selDs = " selected";
            $ob = "startYear DESC, startMonth DESC, startDay DESC, startTime DESC";
        }
    }
    if ( !empty( $_GET['searchFor'] ) && isset( $_GET['searchIn'] ) ) {
        $searchFor = sanitize_text_field( wp_unslash( $_GET['searchFor'] ) );
        // term
        $searchField = sanitize_text_field( wp_unslash( $_GET['searchIn'] ) );
        // custFirst
        if ( $searchField === 'all' ) {
            // All Fields (Mike 2026-09-10): one term OR'd across every
            // searchable column at once, the same breadth the Jobs-page
            // live search box uses, and the Search Jobs page's own default
            // now. A purely numeric term also matches the job #.
            $selInAll = " selected";
            $allLike = '%' . $wpdb->esc_like( $searchFor ) . '%';
            $allColumns = [
                'custFirst',
                'custLast',
                'custEmail',
                'custServiceAddress',
                'custPhone',
                'jobTitle'
            ];
            $allWhere = [];
            $allValues = [];
            foreach ( $allColumns as $allColumn ) {
                $allWhere[] = "{$allColumn} LIKE %s";
                $allValues[] = $allLike;
            }
            if ( ctype_digit( $searchFor ) ) {
                $allWhere[] = "id = %d";
                $allValues[] = (int) $searchFor;
            }
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- allWhere holds only literal "col LIKE %s" fragments built in lockstep with allValues
            $sqlExtra = $wpdb->prepare( " WHERE (" . implode( ' OR ', $allWhere ) . ")", $allValues );
        } else {
            if ( $searchField == 'jobNum' ) {
                $searchField = 'id';
                $selInJobNum = " selected";
            }
            // Whitelist the column name before it ever touches SQL. Column
            // names can't be parameterized with $wpdb->prepare(), so this
            // explicit allow-list is what prevents SQL injection here.
            $searchable_columns = [
                'id',
                'custFirst',
                'custLast',
                'custEmail',
                'custServiceAddress',
                'custPhone'
            ];
            if ( !in_array( $searchField, $searchable_columns, true ) ) {
                $searchField = 'custFirst';
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $searchField passed the explicit column allow-list check above
            $sqlExtra = $wpdb->prepare( " WHERE {$searchField} LIKE %s", '%' . $wpdb->esc_like( $searchFor ) . '%' );
            if ( $searchField == 'custFirst' ) {
                $selInFirst = " selected";
            } elseif ( $searchField == 'custLast' ) {
                $selInLast = " selected";
            } elseif ( $searchField == 'custEmail' ) {
                $selInEmail = " selected";
            } elseif ( $searchField == 'custServiceAddress' ) {
                $selInAddress = " selected";
            } else {
                $selInPhone = " selected";
            }
        }
    }
    // Quick multi-field search from the Job Board header's search box
    // (see paintops_render_job_pipeline() in job-pipeline.php), one term
    // OR'd across every searchable column at once, unlike the "Search
    // For" + "Search In" pair above which only searches one column at
    // a time. Only applies when the advanced form's own searchFor
    // wasn't already submitted, so a bookmarked advanced-search link
    // still behaves exactly as before.
    if ( empty( $sqlExtra ) && !empty( $_GET['q'] ) ) {
        $quickTerm = sanitize_text_field( wp_unslash( $_GET['q'] ) );
        $searchFor = $quickTerm;
        $quickLike = '%' . $wpdb->esc_like( $quickTerm ) . '%';
        $quickColumns = [
            'custFirst',
            'custLast',
            'custEmail',
            'custServiceAddress',
            'custPhone'
        ];
        $quickWhere = [];
        $quickValues = [];
        foreach ( $quickColumns as $quickColumn ) {
            $quickWhere[] = "{$quickColumn} LIKE %s";
            $quickValues[] = $quickLike;
        }
        // A job # match only makes sense if the term is purely
        // numeric, "id LIKE '%25%'" would otherwise also match job
        // #125, #251, #1250, etc. for a search that was never about
        // numbers.
        if ( ctype_digit( $quickTerm ) ) {
            $quickWhere[] = "id = %d";
            $quickValues[] = (int) $quickTerm;
        }
        $sqlExtra = $wpdb->prepare( " WHERE (" . implode( ' OR ', $quickWhere ) . ")", $quickValues );
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- quickWhere holds only literal "field LIKE %s" fragments built in lockstep with quickValues in the loop above; placeholder and argument counts always match
    }
    $showCompleted = sanitize_text_field( wp_unslash( $_GET['showCompleted'] ?? '' ) );
    if ( $showCompleted == 'showCompletedOnly' ) {
        $selJCompleted = " selected";
        if ( !empty( $sqlExtra ) ) {
            $sqlExtra .= " AND completed='1'";
        } else {
            $sqlExtra = " WHERE completed='1'";
        }
    } elseif ( $showCompleted == 'showActiveOnly' ) {
        $selJActive = " selected";
        if ( !empty( $sqlExtra ) ) {
            $sqlExtra .= " AND completed!='1'";
        } else {
            $sqlExtra = " WHERE completed!='1'";
        }
    } else {
        $selJAll = " selected";
    }
    // SECURITY (2026-07-19, audit P1): the search term is echoed into a
    // value="" attribute inside the big string below. sanitize_text_field
    // strips tags but does NOT encode quotes, so a crafted link
    // (?searchFor=x" onmouseover=...) could break out of the attribute,
    // reflected XSS against any logged-in staffer. esc_attr closes it.
    $searchForAttr = esc_attr( $searchFor );
    $po_tpl_html = "<div class=\"cs-financial-box\">\n<div class=\"job-form-section\" style=\"margin-bottom:12px;\">Filter These Results</div>\n<form method=\"GET\">\n  <!-- Keep the app on the Search Jobs page when the filter is submitted.\n       Without this, a plain GET drops ?jobSearch=1 and the router falls\n       back to the main Jobs page instead of re-running the search. -->\n  <input type=\"hidden\" name=\"jobSearch\" value=\"1\">\n  <div style=\"display:flex; flex-wrap:wrap; gap:16px; align-items:flex-end;\">\n\n    <div>\n      <label for=\"orderby\">Order By</label><br>\n      <select style=\"height:40px;border:1px solid var(--po-input-border,#ccc);border-radius:4px;padding:0 8px;\" id=\"orderby\" name=\"orderby\">\n        <option{$selDs} value=\"dStrt\">Schedule Date</option>\n        <option{$selJn} value=\"jobNum\">Job #</option>\n      </select>\n    </div>\n\n    <div>\n      <label for=\"showCompleted\">Job Completion</label><br>\n      <select style=\"height:40px;border:1px solid var(--po-input-border,#ccc);border-radius:4px;padding:0 8px;\" id=\"showCompleted\" name=\"showCompleted\">\n        <option{$selJActive} value=\"showActiveOnly\">Show Active Jobs Only</option>\n        <option{$selJCompleted} value=\"showCompletedOnly\">Show Completed Jobs Only</option>\n        <option{$selJAll} value=\"showAllJobs\">Show All Jobs</option>\n      </select>\n    </div>\n\n    <!-- Search For grows to fill the row, matching the wide search input\n         on the Customers page (.paintops-customers-search). -->\n    <div style=\"flex:1 1 240px; min-width:200px;\">\n      <label for=\"searchFor\">Search For</label><br>\n      <input style=\"width:100%; box-sizing:border-box; height:40px;border:1px solid var(--po-input-border,#ccc);border-radius:4px;padding:0 10px;\" type=\"text\" id=\"searchFor\" value=\"{$searchForAttr}\" name=\"searchFor\" placeholder=\"Name, email, address, phone, or job #\">\n    </div>\n\n    <div>\n      <label for=\"searchIn\">Search In</label><br>\n      <select style=\"height:40px;border:1px solid var(--po-input-border,#ccc);border-radius:4px;padding:0 8px;\" id=\"searchIn\" name=\"searchIn\">\n        <option{$selInAll} value=\"all\">All Fields</option>\n        <option{$selInFirst} value=\"custFirst\">First Name</option>\n        <option{$selInLast} value=\"custLast\">Last Name</option>\n        <option{$selInEmail} value=\"custEmail\">Email</option>\n        <option{$selInAddress} value=\"custServiceAddress\">Street Address</option>\n        <option{$selInPhone} value=\"custPhone\">Phone Number</option>\n        <option{$selInJobNum} value=\"jobNum\">Job #</option>\n      </select>\n    </div>\n\n    <div>\n      <label>&nbsp;</label><br> <!-- dummy label to align button -->\n      <button class=\"paintops-btn paintops-btn-primary\" type=\"submit\">Filter</button>\n    </div>\n\n  </div>\n</form></div>";
    echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sqlExtra is pre-prepared above with an allow-listed column; $ob is one of the fixed literal ORDER BY strings set in this block
    $results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i{$sqlExtra} ORDER BY {$ob} LIMIT 20", paintops_table( 'jobs' ) ) );
    if ( $wpdb->last_error ) {
        paintops_report_db_error();
    }
    if ( $results ) {
        foreach ( $results as $row ) {
            $dateText = date( "M jS, Y", strtotime( "{$row->startYear}-{$row->startMonth}-{$row->startDay}" ) );
            $shortDesc = substr( $row->jobDesc, 0, 100 );
            // first 100 chars
            if ( strlen( $row->jobDesc ) > 100 ) {
                $shortDesc .= '...';
            }
            // Escape-at-output for the card below (wp.org review
            // 2026-07-20); fullWorkTitle already gets esc_html later.
            $shortDesc = esc_html( $shortDesc );
            // "Starts in / Started ago" is a Job concept; requests
            // show their scheduled date in the meta line instead.
            $startsText = ( (int) $row->jobType === 2 && (int) ($row->not_won ?? 0) !== 1 ? paintops_starts_in_days( "{$dateText}" ) : '' );
            // Request-aware status badge (Mike 2026-07-23: a Not
            // Won request read "Not Complete / Started 260 days
            // ago"). Not Won wins; Complete/Not Complete is Jobs
            // only; a pending request says Pending.
            if ( (int) ($row->not_won ?? 0) === 1 ) {
                $completedBadgeClass = "job-badge-muted";
                $completedLabel = "Not Won";
            } elseif ( (int) $row->jobType !== 2 ) {
                $completedBadgeClass = "job-badge-muted";
                $completedLabel = "Pending";
            } elseif ( $row->completed == 1 ) {
                $completedBadgeClass = "job-badge-complete-yes";
                $completedLabel = "Complete";
            } else {
                $completedBadgeClass = "job-badge-complete-no";
                $completedLabel = "Not Complete";
            }
            // Current Status (Quote/Estimate/Bid/Job), same
            // precedence as the "Current Status" pills on the job
            // form itself (see paintops_job_record_label()), so
            // this list never shows a stale label like "Quote"
            // for a job that's actually an Estimate or Bid.
            $isJobType = paintops_job_record_label( (int) $row->jobType, (int) $row->isBid, (string) $row->quote_label );
            $badgeClass = 'job-badge-' . strtolower( $isJobType );
            if ( $row->reqDays == 1 ) {
                $reqDaysText = " for 1 day";
            } elseif ( $row->reqDays > 1 ) {
                $reqDaysText = " for {$row->reqDays} days";
            } else {
                $reqDaysText = " for < a day";
            }
            // The View/Create Quote link itself now lives in the
            // per-card gear dropdown (paintops_render_job_actions_menu(),
            // which recomputes it from $row->estimateID on its own),
            // but the quoted dollar amount is worth keeping visible
            // on the card face rather than burying it in the menu.
            $quoteInfo = '';
            if ( $row->estimateID > 0 ) {
                $resultsQ = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE jobID = %d ORDER BY estID desc LIMIT 1", paintops_table( 'estimates' ), (int) $row->id ) );
                if ( $wpdb->last_error ) {
                    paintops_report_db_error();
                }
                if ( $resultsQ ) {
                    foreach ( $resultsQ as $rowQ ) {
                        $totalQuotePrice = $rowQ->estTotal;
                    }
                    $quoteInfo = paintops_doc_type_label( $row ) . " of " . paintops_currency_symbol() . number_format( $totalQuotePrice );
                }
            }
            // The document's real type, not a fixed "Quote" (see paintops_doc_type_label()).
            $categoryName = trim( paintops_get_category_details( $row->jobCat, 0 ) . ' ' . paintops_doc_type_label( $row ) );
            // esc_html() on every user-controllable piece (job title,
            // customer first/last name), this card is echoed
            // directly into the Jobs list markup below.
            $fullWorkTitle = esc_html( $categoryName ) . ' ' . esc_html( $row->jobTitle ) . ' (' . esc_html( $row->custFirst ) . ' ' . esc_html( $row->custLast ) . ')';
            //$jobFinancials = paintops_get_job_quote_for_financials($row->id, "");
            $perHourReturnRes = "";
            // end paintops_fs()->is__premium_only()
            $address = $row->custServiceAddress . ', ' . $row->custServiceCity . ' ' . $row->custServiceZip;
            $map_url = "https://www.google.com/maps/search/?api=1&query=" . urlencode( $address );
            // Every action for this job (Directions, Manage Financials,
            // Add Expense, Add Photos, Create/View Quote, Edit, Add
            // Callback/Punchlist, Call/Text Customer) now lives in one
            // gear dropdown instead of a pipe-separated link row,
            // see paintops_job_action_items() in job-view.php for the
            // single shared list of what shows and why. $dom_id needs
            // to be unique per card since this whole list can render
            // many cards on one page.
            $actionsMenuHtml = ( function_exists( 'paintops_render_job_actions_menu' ) ? paintops_render_job_actions_menu( $row, 'job-actions-' . (int) $row->id ) : '' );
            // Callback/Punch List/Add-On visit pill on the card too
            // (Mike 2026-07-23), same badge the job view shows.
            $cardVisitBadge = ( function_exists( 'paintops_visit_type_badge_html' ) ? paintops_visit_type_badge_html( (string) ($row->visit_type ?? 'original') ) : '' );
            $po_tpl_html = "<div class=\"job-card\">\n\t\t\t\t<div class=\"job-card-header\">\n\t\t\t\t<a href='" . paintops_href( [
                'viewEid' => (int) $row->id,
            ] ) . "'><b class=\"job-title\">{$isJobType} #{$row->id} {$fullWorkTitle}</b></a>\n\t\t\t\t<div class=\"job-card-badges\">\n\t\t\t\t  <span class=\"job-badge {$badgeClass}\">{$isJobType}</span>{$cardVisitBadge}\n\t\t\t\t  <span class=\"job-badge {$completedBadgeClass}\">{$completedLabel}</span>\n\t\t\t\t  " . (( $startsText !== '' ? "<span class=\"job-badge job-badge-muted\">{$startsText}</span>" : "" )) . "\n\t\t\t\t</div>\n\t\t\t\t </div>\n\t\t\t\t  <div class=\"job-meta\">\n\t\t\t\t\t<span class=\"job-date\">Scheduled for {$dateText}{$reqDaysText} | Customer: " . esc_html( $row->custFirst ) . " " . esc_html( $row->custLast ) . " Phone: " . esc_html( paintops_format_phone_number( "{$row->custPhone}", 0 ) ) . "<br>Address: <a href=\"" . esc_url( $map_url ) . "\" target=\"_blank\" rel=\"noopener noreferrer\">" . esc_html( $address ) . "</a></span>\n\t\t\t\t  </div>\n\t\t\t\t  {$actionsMenuHtml}\n\t\t\t\t  <div class=\"job-desc\">{$shortDesc}</div>\n\t\t\t\t  <div class=\"job-financials-line\" style=\"font-size:13px;color:#555;margin-top:6px;\">{$perHourReturnRes}" . (( $quoteInfo !== '' ? ' | ' . $quoteInfo : '' )) . "</div>\n\t\t\t\t</div>";
            echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
    } else {
        echo "<p style=\"color:#777;\">No jobs found.</p>";
    }
    return ob_get_clean();
}

<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// Line-level findings in this file are handled individually below.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// Wrapped in a named function (2026-07-27, wp.org hosted Plugin Check run):
// this file only ever runs via require from inside paintops_fetch_csjobs()
// in manage-jobs.php, so every variable below is function-local at runtime.
// PHPCS reads the file in isolation, saw code at file scope, and warned that
// every variable here was an unprefixed global. The wrapper makes the real
// scope explicit. function_exists() guard because the file is require'd (not
// require_once) and some SEO plugins run do_shortcode() early, which can pull
// it in twice in one request.
if ( !function_exists( 'paintops_render_estimates_screen' ) ) {
    function paintops_render_estimates_screen() {
        global $wpdb;
        // This file is only ever require()'d from inside paintops_fetch_csjobs() in
        // manage-jobs.php. Staff (paintops_user_can_manage()) can reach every
        // branch below. A Painter/Helper with the "Can create quotes" permission
        // (see paintops_user_can_create_quote()) can also reach it, but ONLY for
        // the single "create a new quote for a job I'm assigned to" action,
        // the quote list, viewing/editing an existing estimate by ID (?viewID=,
        // ?editEid=), emailing, PDFs, and deleting all stay staff-only. Checked
        // again here as defense in depth even though paintops_fetch_csjobs() in
        // manage-jobs.php already confirmed the *job* itself is one this worker
        // can see before routing here, that earlier check says nothing about
        // which specific action inside this file is safe to allow.
        $getAction = sanitize_text_field( wp_unslash( $_GET['csaction'] ?? '' ) );
        $postAction = sanitize_text_field( wp_unslash( $_POST['csaction'] ?? '' ) );
        $getJobID = intval( $_GET['jobID'] ?? 0 );
        $paintops_estimates_is_staff = paintops_user_can_manage();
        if ( !$paintops_estimates_is_staff ) {
            $worker_wants_create_form = $getAction === 'create' && !isset( $_GET['editEid'] );
            $worker_wants_save = $postAction === 'addEstimate' && !isset( $_POST['editestId'] );
            // On a save POST, authorize against the job id that will actually be
            // written ($_POST['jobID']), not the URL's (see the P0 #4 note at the
            // save handler below); on a plain create-form load there is no POST
            // and the URL id is the one the form will be built for.
            $worker_gate_job_id = ( $worker_wants_save ? intval( $_POST['jobID'] ?? 0 ) : $getJobID );
            $worker_can_create_quote = function_exists( 'paintops_user_can_create_quote' ) && paintops_user_can_create_quote( $worker_gate_job_id );
            if ( !$worker_can_create_quote || !($worker_wants_create_form || $worker_wants_save) ) {
                echo wp_kses( paintops_permission_denied_box( __( 'this quote', 'paintops' ) ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                return;
            }
        }
        // AI Photo Estimate runs entirely over AJAX (see
        // includes/ai-photo-estimate.php), nothing to handle here on page load.
        // SECURITY (2026-07-19, pre-launch audit P0 #4): authorize the job id the
        // save actually WRITES ($_POST['jobID']), never the one in the URL. The
        // old check used $getJobID from $_GET, so a worker with create-quote
        // permission on job A could load ?csaction=create&jobID=A and submit the
        // hidden jobID field tampered to job B, creating an estimate on (and
        // repointing estimates of) a job they were never assigned. This is the
        // regression SECURITY-AUDIT.md's earlier entry described; the fix now
        // checks the POST id, the id used for every write below.
        $paintops_post_job_id = intval( $_POST['jobID'] ?? 0 );
        if ( $postAction == 'addEstimate' && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_estimate_nonce'] ?? '' ) ), 'paintops_save_estimate' ) && ($paintops_estimates_is_staff || function_exists( 'paintops_user_can_create_quote' ) && paintops_user_can_create_quote( $paintops_post_job_id )) && (!function_exists( 'paintops_once_check' ) || paintops_once_check()) ) {
            $current_user_id = get_current_user_id();
            $jobID = $paintops_post_job_id;
            $quoteTitle = sanitize_text_field( wp_unslash( $_POST['quoteTitle'] ?? '' ) );
            $supplyDesc1 = sanitize_text_field( wp_unslash( $_POST['supplyDesc1'] ?? '' ) );
            $supplyDesc2 = sanitize_text_field( wp_unslash( $_POST['supplyDesc2'] ?? '' ) );
            $supplyDesc3 = sanitize_text_field( wp_unslash( $_POST['supplyDesc3'] ?? '' ) );
            $supplyDesc4 = sanitize_text_field( wp_unslash( $_POST['supplyDesc4'] ?? '' ) );
            $supplyDesc5 = sanitize_text_field( wp_unslash( $_POST['supplyDesc5'] ?? '' ) );
            // Whether this is a bid for a GC is a job-level fact (set once, via
            // the job's own "Current Status" picker, see the recordStatus
            // handling in manage-jobs.php), not something to ask about again on
            // every quote document for that job. Every estimate just inherits the
            // job's current isBid instead of asking the user to check a
            // redundant box here (which used to risk drifting out of sync with
            // the job's own status).
            $paintopsSaveJobRow = $wpdb->get_row( $wpdb->prepare( "SELECT isBid, quote_label FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $jobID ) );
            $isBid = (int) ($paintopsSaveJobRow->isBid ?? 0);
            // Quote/Estimate/Bid, for the save notices below.
            $paintopsSaveDocWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( $isBid, (string) ($paintopsSaveJobRow->quote_label ?? 'quote') ) : 'Quote' );
            $showItemized = intval( $_POST['showItemized'] ?? 0 );
            $supplyCost1 = intval( $_POST['supplyCost1'] ?? 0 );
            $supplyCost2 = intval( $_POST['supplyCost2'] ?? 0 );
            $supplyCost3 = intval( $_POST['supplyCost3'] ?? 0 );
            $supplyCost4 = intval( $_POST['supplyCost4'] ?? 0 );
            $supplyCost5 = intval( $_POST['supplyCost5'] ?? 0 );
            // Overflow line items (slots 6-20, see the "+ Add Line" button and
            // the calculators' slot-claiming JS) come in as two parallel arrays
            // in DOM order rather than individually-named fields, since there
            // can be anywhere from 0 to 15 of them, zipped together here and
            // stored as one JSON blob (supplyExtra) rather than 30 more discrete
            // columns. Blank pairs (nothing typed, row never revealed) are
            // dropped so the stored JSON only ever reflects real entries.
            // Each element is sanitized right here at intake: descriptions with
            // sanitize_text_field, costs cast to int.
            $supplyExtraDescRaw = array_map( 'sanitize_text_field', array_map( 'wp_unslash', (array) ($_POST['supplyExtraDesc'] ?? []) ) );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitized element-by-element by the array_map wrappers on this line
            $supplyExtraCostRaw = array_map( 'intval', (array) ($_POST['supplyExtraCost'] ?? []) );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitized element-by-element by the intval array_map on this line
            $supplyExtraItems = [];
            foreach ( $supplyExtraDescRaw as $i => $rawDesc ) {
                $extraDesc = (string) $rawDesc;
                $extraCost = intval( $supplyExtraCostRaw[$i] ?? 0 );
                if ( $extraDesc === '' && $extraCost === 0 ) {
                    continue;
                }
                $supplyExtraItems[] = [
                    'desc' => $extraDesc,
                    'cost' => $extraCost,
                ];
            }
            $supplyExtra = wp_json_encode( $supplyExtraItems );
            // estDetails is RICH TEXT from the contenteditable editor (bold,
            // lists, line structure live in HTML tags, not newlines), so it is
            // sanitized with wp_kses_post: formatting tags survive, scripts and
            // event handlers are stripped. sanitize_textarea_field here (added in
            // the 2026-07 security sweep) deleted every tag and flattened saved
            // descriptions into one unformatted blob.
            $estDetails = wp_kses_post( wp_unslash( $_POST['estDetails'] ?? '' ) );
            $estTotal = round( (float) ($_POST['estTotal'] ?? 0), 2 );
            // cents since 1.2.064
            // Tax amount, computed client-side by the itemize card's
            // own calculateTotal() JS (see further down this file and
            // paintops_calc_tax_amount() in paintops.php) and submitted alongside
            // estTotal (which already has tax baked into it). Stored as its own
            // column purely so the PDF/email/customer view can show it as its
            // own line item rather than a silent, invisible part of the total,
            // same reasoning as storing supplyCost1-5 individually instead of
            // just one lump estTotal. Defaults to 0 for quotes saved before this
            // feature existed or with tax_percent at 0 (no tax configured).
            $estTax = round( (float) ($_POST['estTax'] ?? 0), 2 );
            // RECOMPUTED SERVER-SIDE from the total that was actually submitted
            // (2026-09-16 audit). The itemize card only re-syncs estTax when a
            // COST LINE changes; typing straight into Quote Total, which is what
            // happens on every negotiated price, left the old tax figure behind.
            // The customer's quote then printed "Includes Tax of $495.00"
            // under a $6,000 total, where $495 is not the configured rate on any
            // number on the document, and Job Pulse read revenue off that stale
            // figure too.
            //
            // estTotal is tax-INCLUSIVE, so the tax inside it is
            // total x pct / (100 + pct). With no rate configured the answer is 0,
            // which is exactly what a site that has never set one already stores.
            //
            // The rate comes from THE JOB, not from Business Settings: tax
            // on painting services exists in some states and not others, so a job
            // carries its own stamped rate (cs_jobs.tax_rate) and an untagged job
            // is simply not taxed. See the PER-JOB SALES TAX block in paintops.php.
            if ( function_exists( 'paintops_job_tax_rate' ) ) {
                $paintops_tax_pct = (float) paintops_job_tax_rate( (int) $jobID );
                $estTax = ( $paintops_tax_pct > 0 && $estTotal > 0 ? round( $estTotal * $paintops_tax_pct / (100 + $paintops_tax_pct), 2 ) : 0 );
            }
            // Exclusions for this specific quote/estimate document, see
            // paintops_scope_terms()/paintops_scope_situational_clauses() and the
            // scanner+checklist above the quote editor.
            // RICH TEXT SINCE 1.2.044, same as estDetails above: the exclusions
            // box is a contenteditable and posts HTML through the hidden
            // #scopeNotes textarea. sanitize_textarea_field() strips every tag,
            // which stored "<p>a</p><p>b</p>" as "ab" with the paragraph break
            // gone, so the customer read two clauses run together as one
            // sentence. wp_kses_post keeps formatting and drops scripts and
            // event handlers. Rows saved before this are plain text and still
            // render correctly: paintops_exclusions_to_html() detects which
            // form a value is in.
            $scopeNotes = wp_kses_post( wp_unslash( $_POST['scopeNotes'] ?? '' ) );
            // Collect job data in one place
            $est_data = [
                'jobID'         => $jobID,
                'createdBy'     => $current_user_id,
                'createdOn'     => current_time( 'mysql' ),
                'quoteTitle'    => $quoteTitle,
                'isBid'         => $isBid,
                'show_itemized' => $showItemized,
                'supplyDesc1'   => $supplyDesc1,
                'supplyDesc2'   => $supplyDesc2,
                'supplyDesc3'   => $supplyDesc3,
                'supplyDesc4'   => $supplyDesc4,
                'supplyDesc5'   => $supplyDesc5,
                'supplyCost1'   => $supplyCost1,
                'supplyCost2'   => $supplyCost2,
                'supplyCost3'   => $supplyCost3,
                'supplyCost4'   => $supplyCost4,
                'supplyCost5'   => $supplyCost5,
                'supplyExtra'   => $supplyExtra,
                'estDetails'    => $estDetails,
                'estTotal'      => $estTotal,
                'estTax'        => $estTax,
                'scope_notes'   => $scopeNotes,
            ];
            $formats = [
                'jobID'         => '%d',
                'createdBy'     => '%d',
                'quoteTitle'    => '%s',
                'isBid'         => '%d',
                'show_itemized' => '%d',
                'supplyDesc1'   => '%s',
                'supplyDesc2'   => '%s',
                'supplyDesc3'   => '%s',
                'supplyDesc4'   => '%s',
                'supplyDesc5'   => '%s',
                'supplyCost1'   => '%d',
                'supplyCost2'   => '%d',
                'supplyCost3'   => '%d',
                'supplyCost4'   => '%d',
                'supplyCost5'   => '%d',
                'supplyExtra'   => '%s',
                'estDetails'    => '%s',
                'estTotal'      => '%f',
                'estTax'        => '%f',
                'scope_notes'   => '%s',
            ];
            // Built by walking $est_data's own key order and looking up each
            // field's format by name, $wpdb->insert() matches a format ARRAY to
            // a data array purely by position, not by key, so this only stays
            // correct if both arrays list their keys in the exact same order.
            // Deriving the format list from $est_data's actual order (rather than
            // $formats' own order) makes this correct regardless (see the same
            // fix applied to the job-save arrays in manage-jobs.php, where the
            // two lists having drifted out of order had silently corrupted the
            // payment_plan field).
            $est_formats = [];
            foreach ( array_keys( $est_data ) as $est_data_key ) {
                $est_formats[] = $formats[$est_data_key] ?? '%s';
            }
            // Optional add-ons (2026-09-16). Collected here and written after the
            // insert below, because they hang off the estimate id that insert
            // creates. Parallel arrays from the repeatable rows; empty rows are
            // dropped by paintops_save_estimate_upsells().
            $paintops_upsell_rows = [];
            if ( isset( $_POST['upsell_title'] ) && is_array( $_POST['upsell_title'] ) ) {
                $po_ups_titles = (array) wp_unslash( $_POST['upsell_title'] );
                $po_ups_descs = (array) wp_unslash( $_POST['upsell_desc'] ?? [] );
                $po_ups_prices = (array) wp_unslash( $_POST['upsell_price'] ?? [] );
                $po_ups_costs = (array) wp_unslash( $_POST['upsell_cost'] ?? [] );
                foreach ( $po_ups_titles as $po_ups_i => $po_ups_title ) {
                    $paintops_upsell_rows[] = [
                        'title'       => (string) $po_ups_title,
                        'description' => (string) ($po_ups_descs[$po_ups_i] ?? ''),
                        'price'       => (string) ($po_ups_prices[$po_ups_i] ?? ''),
                        'cost'        => (string) ($po_ups_costs[$po_ups_i] ?? ''),
                    ];
                }
            }
            $paintops_zero_confirm = !empty( $_POST['paintops_zero_total_confirm'] );
            $paintops_block_zero = function_exists( 'paintops_quote_total_is_zero' ) && paintops_quote_total_is_zero( $estTotal ) && !$paintops_zero_confirm;
            if ( $paintops_block_zero ) {
                $zw = ( isset( $paintopsSaveDocWord ) ? (string) $paintopsSaveDocWord : 'Quote' );
                $paintops_est_banner = '<div class="paintops-notice is-error"><p>' . esc_html( ( function_exists( 'paintops_zero_total_block_message' ) ? paintops_zero_total_block_message( $zw ) : 'This quote is $0. Add your price first.' ) ) . ' ' . esc_html( ( function_exists( 'paintops_zero_total_confirm_prompt' ) ? paintops_zero_total_confirm_prompt( $zw ) : 'Save this as $0 anyway?' ) ) . '</p></div>';
                $paintops_est_banner .= '<form method="post" style="margin-top:12px;">';
                $paintops_est_banner .= ( function_exists( 'paintops_hidden_post_fields' ) ? paintops_hidden_post_fields( wp_unslash( $_POST ) ) : '' );
                $paintops_est_banner .= '<input type="hidden" name="paintops_zero_total_confirm" value="1">';
                $paintops_est_banner .= paintops_nonce_field(
                    'paintops_save_estimate',
                    'paintops_estimate_nonce',
                    true,
                    false
                );
                $paintops_est_banner .= '<button type="submit" class="paintops-btn paintops-btn-primary" name="csaction" value="addEstimate">' . esc_html( ( function_exists( 'paintops_zero_total_confirm_prompt' ) ? paintops_zero_total_confirm_prompt( $zw ) : 'Save this as $0 anyway?' ) ) . '</button>';
                if ( !empty( $jobID ) ) {
                    $paintops_est_banner .= ' <a class="paintops-btn paintops-btn-secondary" style="margin-left:8px;" href="' . esc_url( paintops_admin_url( [
                        'estimates' => 1,
                        'csaction'  => 'create',
                        'jobID'     => (int) $jobID,
                    ] ) ) . '">Go back and add a price</a>';
                }
                $paintops_est_banner .= '</form>';
                echo wp_kses( $paintops_est_banner, paintops_kses_allowed_html(), paintops_kses_protocols() );
            } else {
                $result = $wpdb->insert( paintops_table( 'estimates' ), $est_data, $est_formats );
                if ( $result === false ) {
                    paintops_report_db_error( 'save estimate' );
                } else {
                    // Every save writes a NEW estimates row, so the add-ons have to be
                    // written onto that new revision or an edit would silently drop
                    // the options the customer is about to be shown.
                    $paintops_new_est_id = (int) $wpdb->insert_id;
                    if ( $paintops_new_est_id > 0 && function_exists( 'paintops_save_estimate_upsells' ) ) {
                        // Anything already ACCEPTED on the revision being edited comes
                        // across first and untouched: a customer's signature travels
                        // with the money it agreed to, and the editor cannot unpick it.
                        if ( isset( $getEditId ) && (int) $getEditId > 0 && function_exists( 'paintops_estimate_accepted_upsells' ) ) {
                            foreach ( paintops_estimate_accepted_upsells( (int) $getEditId ) as $po_ups_kept ) {
                                $wpdb->insert( paintops_table( 'estimate_upsells' ), [
                                    'estID'           => $paintops_new_est_id,
                                    'sort_order'      => (int) $po_ups_kept['sort_order'],
                                    'title'           => (string) $po_ups_kept['title'],
                                    'description'     => (string) ($po_ups_kept['description'] ?? ''),
                                    'price'           => (int) $po_ups_kept['price'],
                                    'cost'            => (int) $po_ups_kept['cost'],
                                    'accepted'        => 1,
                                    'accepted_at'     => (string) ($po_ups_kept['accepted_at'] ?? ''),
                                    'accepted_amount' => (float) ($po_ups_kept['accepted_amount'] ?? 0),
                                ], [
                                    '%d',
                                    '%d',
                                    '%s',
                                    '%s',
                                    '%d',
                                    '%d',
                                    '%d',
                                    '%s',
                                    '%f'
                                ] );
                            }
                        }
                        paintops_save_estimate_upsells( $paintops_new_est_id, $paintops_upsell_rows );
                    }
                    // (The "was updated" branch for an edited quote is gone with the edit
                    // form, decision 8a: every save is a new revision.)
                    // Captured BEFORE the add-on inserts below ran, because each of
                    // those is its own $wpdb->insert() and moves insert_id. Reading
                    // it here would have handed back an add-on row's id and sent
                    // the owner's "Open quote" link to a quote that does not exist.
                    $newEstId = $paintops_new_est_id;
                    // The old one-line banner sat alone on an otherwise empty page and
                    // its convert-to-PDF mention was not even a link (2026-08-31
                    // walkthrough). Give the three real next steps as actions instead;
                    // printing and PDF live on the document view behind Open.
                    $paintops_est_banner = '<div class="paintops-notice is-success">' . esc_html( $paintopsSaveDocWord ) . ' #' . (int) $newEstId . ' was added.</div>';
                    $paintops_est_banner .= '<p style="margin:14px 0 0;">' . '<a class="paintops-btn paintops-btn-primary" href="' . esc_url( paintops_admin_url( [
                        'estimates' => 1,
                        'viewID'    => $newEstId,
                    ] ) ) . '">Open ' . esc_html( $paintopsSaveDocWord ) . '</a>' . ' <a class="paintops-btn paintops-btn-secondary" style="margin-left:8px;" href="' . esc_url( paintops_admin_url( [
                        'estimates' => 1,
                        'csaction'  => 'send',
                        'getEstId'  => (int) $newEstId,
                    ] ) ) . '">Email It to the Customer</a>' . ' <a style="margin-left:12px;" href="' . esc_url( paintops_admin_url( [
                        'viewEid' => (int) $jobID,
                    ] ) ) . '">Back to the job</a>' . '</p>';
                    // Update job with estimate ID
                    if ( !empty( $newEstId ) ) {
                        $result = $wpdb->update(
                            paintops_table( 'jobs' ),
                            [
                                'estimateID' => $newEstId,
                                'updated_on' => paintops_db_now(),
                            ],
                            [
                                'id' => $jobID,
                            ],
                            // WHERE clause
                            ['%d', '%s'],
                            // formats for estimateID, updated_on
                            ['%d']
                        );
                        if ( $result === false ) {
                            paintops_report_db_error();
                        } elseif ( $result === 0 ) {
                            // Job row missing (shouldn't happen with a validated
                            // jobID); surface it as a real notice, not debug text.
                            $paintops_est_banner .= '<div class="paintops-notice is-error">The estimate was saved but could not be linked to the job. Please open the job and try again.</div>';
                        }
                        // Success is already covered by the green notice above;
                        // the old "<br>Linked job #X with estimate #Y" debug echo
                        // is gone (2026-07-19, audit P0 #6).
                    }
                    // Redirect after the save (2026-10-26): the new document opens
                    // with the banner and its next steps on top; theme-chrome mode
                    // prints them here, on the empty page, as before.
                    if ( !function_exists( 'paintops_save_and_go' ) || !paintops_save_and_go( [
                        'estimates' => 1,
                        'viewID'    => (int) $newEstId,
                    ], $paintops_est_banner ) ) {
                        echo $paintops_est_banner;
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piece by piece above
                    }
                }
            }
            // end $0 confirm gate
        } elseif ( $getAction == 'create' ) {
            // THE EDIT FORM IS GONE (audit 2026-10-26 P2-13, decision 8a). It posted
            // without the csaction the save handler requires, so its Update button
            // had never saved anything; Replace Quote on the quote screen is the one
            // way to change a quote (a new revision, the old one kept). An old link
            // with ?editEid= opens that quote's screen instead. The isset(editEid)
            // guards further down are inert now and left as they are.
            if ( isset( $_GET['editEid'] ) ) {
                $po_edit_target = [
                    'estimates' => 1,
                    'viewID'    => intval( $_GET['editEid'] ),
                ];
                if ( !function_exists( 'paintops_save_and_go' ) || !paintops_save_and_go( $po_edit_target, '' ) ) {
                    echo '<p><a class="paintops-btn paintops-btn-primary" href="' . esc_url( paintops_admin_url( $po_edit_target ) ) . '">Open the quote</a> (a quote is changed with Replace Quote on its own screen).</p>';
                    return;
                }
            }
            $formAction = "<input type=\"hidden\" name=\"csaction\" value=\"addEstimate\">" . paintops_nonce_field(
                'paintops_save_estimate',
                'paintops_estimate_nonce',
                true,
                false
            ) . (( function_exists( 'paintops_once_field' ) ? paintops_once_field() : '' ));
            // one render, one save (bad-day audit 2026-10-26)
            $submitName = "Add Quote or Bid";
            // This form's small static helpers (toggleFade, toggleSection,
            // fillTextareaFromSelect, formatText/syncEditor,
            // paintopsRevealNextSupplyRow), formerly several short inline script
            // blocks scattered through this branch, merged into one asset in
            // original page order (wp.org enqueue conversion 2026-07).
            paintops_enqueue_script( 'estimates-quote-form' );
            // Get Job Info
            // isBid/quote_label are read here (the job's own current values) rather
            // than trusted from an existing estimate row, if this is ?editEid=,
            // the loop just above already set $isBid/$quote_label from that old
            // estimate, but the job's own "Current Status" picker is the actual
            // source of truth (see manage-jobs.php), so this intentionally
            // overwrites them with whatever the job says right now.
            $results = $wpdb->get_results( $wpdb->prepare( "SELECT jobTitle, jobCat, jobClass, estimateID, custFirst, custLast, custServiceAddress, custServiceCity, custServiceState, custServiceZip, jobDesc, reqWorkers, reqDays, isBid, quote_label, scopeInterior, scopeExterior FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $getJobID ) );
            if ( $wpdb->last_error ) {
                paintops_report_db_error();
                exit;
            }
            if ( $results ) {
                foreach ( $results as $row ) {
                    foreach ( $row as $field => $value ) {
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- keys are column names of a plugin-owned table row, a fixed schema list, so no global (incl. $wpdb) can be overwritten.
                        ${$field} = $value;
                        // creates $custFirst, $custLast, etc.
                    }
                }
            } else {
                echo "Job ID Not Found.";
                get_footer();
                exit;
            }
            $jobDesc = nl2br( $jobDesc );
            // What this document actually is, Quote, Estimate, or Bid, same
            // derivation used on the customer-facing pages (see
            // paintops_render_quote_body_fragment() in customer-payments.php), so
            // the heading below says what the record really is instead of the
            // generic "Quote/Estimate" it used to.
            $recordWord = paintops_quote_doc_word( (int) ($isBid ?? 0), (string) ($quote_label ?? 'quote') );
            // Exclusions: this quote/estimate's own field (see the
            // scope_notes column on cs_estimates), editing an existing estimate
            // re-populates $scope_notes above via the `${$field} = $value` loop over
            // the fetched estimates row; a brand-new estimate starts with the
            // Situational Clauses marked "Default on" in Business Settings
            // pre-filled in, same idea as the job form used to do before this moved
            // here.
            if ( isset( $_GET['editEid'] ) ) {
                $scope_notes = $scope_notes ?? '';
            } else {
                $scope_notes = '';
                // INTERIOR-ONLY JOBS SKIP THE WEATHER CLAUSE (Codex 2026-10-03): a
                // bedroom quote opened with "Exterior work is weather-dependent" in its
                // exclusions because the Weather clause was switched on as a default.
                // The job's own Interior/Exterior boxes decide: interior ticked and
                // exterior not, the weather clause stays out even when it is on by
                // default. Every other default clause is unchanged, and so is a job
                // with both boxes, neither box, or exterior.
                $po_interior_only = !empty( $scopeInterior ) && empty( $scopeExterior );
                if ( function_exists( 'paintops_scope_situational_clauses' ) ) {
                    foreach ( paintops_scope_situational_clauses() as $clause_key => $clause ) {
                        if ( $po_interior_only && ((int) $clause_key === 4 || stripos( (string) ($clause['label'] ?? ''), 'weather' ) !== false) ) {
                            continue;
                        }
                        if ( !empty( $clause['default_on'] ) && !empty( $clause['disclaimer'] ) ) {
                            // Appended through the helper so the value stays in ONE
                            // format. A brand-new quote starts as plain text and the
                            // editor converts it on render; the helper keeps appending
                            // correctly once it has become HTML.
                            $scope_notes = paintops_exclusions_append( $scope_notes, (string) $clause['disclaimer'] );
                        }
                    }
                }
            }
            $extraTools = '';
            // Category-specific resources: fully data-driven (see
            // paintops_job_categories() in paintops.php and
            // includes/trade-calculators.php). Adding a calculator, tip content, or a
            // quote note for a different trade never requires editing this file, it's
            // all just data on the job category, editable under PaintClarity > Business.
            $category = paintops_job_categories()[$jobCat] ?? paintops_normalize_job_category( [] );
            $supplyHints = $category['supply_hints'];
            $placeHolder1 = $supplyHints[0] ?? '';
            $placeHolder2 = $supplyHints[1] ?? '';
            $placeHolder3 = $supplyHints[2] ?? '';
            $placeHolder4 = $supplyHints[3] ?? '';
            $placeHolder5 = $supplyHints[4] ?? '';
            $placeHolderT = ( $category['default_quote_title'] !== '' ? $category['default_quote_title'] : $jobTitle );
            $catResourceTitle = $category['resource_title'];
            $catResources = $category['resource_links'];
            // This job's Interior/Exterior checkboxes (see manage-jobs.php), same
            // $scopeInterior/$scopeExterior columns the scope-components filter
            // below (search $job_scope_interior) uses, just computed here too so
            // the calculator can be told which section(s) are actually relevant to
            // this job (an exterior-only job doesn't need Baseboards, etc.). Fail
            // open (both true) if neither checkbox is set, same rule as scope
            // components, so older jobs saved before this existed still see
            // everything rather than a calculator that looks broken/empty.
            $job_scope_interior = !empty( $scopeInterior );
            $job_scope_exterior = !empty( $scopeExterior );
            // A category can have more than one calculator assigned (see the
            // 'calculators' array + Job Categories admin checkbox list),
            // paintops_render_category_calculators() renders each as its own tool
            // card + modal, all sharing this same $context.
            // If the estimator just clicked "Save ... as this job's paintable area"
            // in the Paint Calculator, write it before the calculators render again,
            // so the job form and any measured production rate see it immediately.
            $po_saved_area = ( function_exists( 'paintops_maybe_save_job_area' ) ? paintops_maybe_save_job_area( (int) $getJobID ) : null );
            $extraTools = ( function_exists( 'paintops_render_category_calculators' ) ? paintops_render_category_calculators( (array) ($category['calculators'] ?? []), [
                'interior'           => $job_scope_interior,
                'exterior'           => $job_scope_exterior,
                'job_category'       => (int) $jobCat,
                'job_classification' => (int) ($jobClass ?? 0),
                'job_id'             => (int) $getJobID,
            ] ) : '' );
            // The category "Tip: <resource title>" expander used to render here on
            // the quote form; removed entirely (Mike 2026-07-22). The Resource tip
            // title / Reference links fields remain in Business > Job Categories but
            // no longer surface on this page.
            // Get coordinates for Google Earth
            //
            // Guarded with function_exists() because this file is require()'d (not
            // require_once) from inside paintops_fetch_csjobs() in manage-jobs.php. If
            // paintops_fetch_csjobs() is ever invoked more than once in the same request (some
            // SEO/social-preview plugins run do_shortcode() early to build a meta
            // description, then the theme renders the real content again), this file
            // gets pulled in a second time and an unguarded function declaration here
            // would fatal with "Cannot redeclare paintops_get_coordinates()", exactly the
            // kind of WordPress "critical error" this function_exists() check
            // prevents.
            if ( !function_exists( 'paintops_get_coordinates' ) ) {
                function paintops_get_coordinates(  $address  ) {
                    $api_key = ( function_exists( 'paintops_maps_api_key' ) ? paintops_maps_api_key() : '' );
                    if ( $api_key === '' ) {
                        return null;
                    }
                    $encodedAddress = urlencode( $address );
                    $url = "https://maps.googleapis.com/maps/api/geocode/json?address={$encodedAddress}&key=" . $api_key;
                    $response = wp_remote_get( $url );
                    if ( is_wp_error( $response ) ) {
                        return null;
                    }
                    $data = json_decode( wp_remote_retrieve_body( $response ), true );
                    if ( !empty( $data['status'] ) && $data['status'] === 'OK' ) {
                        $location = $data['results'][0]['geometry']['location'];
                        return [
                            'lat' => $location['lat'],
                            'lng' => $location['lng'],
                        ];
                    } else {
                        return null;
                        // Handle errors accordingly
                    }
                }

            }
            // Was hardcoded "+FL$custServiceZip", silently geocoded every job as if
            // it were in Florida, regardless of the job's actual state (now that
            // custServiceState is a real field, use it instead of assuming).
            $cfAddress = "{$custServiceAddress}+{$custServiceCity}+" . (( $custServiceState !== '' ? "{$custServiceState} " : '' )) . "{$custServiceZip}";
            $coords = paintops_get_coordinates( $cfAddress );
            $lat = $coords['lat'] ?? null;
            $lng = $coords['lng'] ?? null;
            $earthUrl = ( $lat !== null && $lng !== null ? "https://earth.google.com/web/@{$lat},{$lng},100a,0d,35y,0h,0t,0r" : '' );
            //
            // The document's real type (Quote, Estimate or Bid), not a fixed "Quote"
            // (paintops_get_category_details($cat, 1) always appended "Quote").
            $categoryName = trim( paintops_get_category_details( $jobCat, 0 ) . ' ' . $recordWord );
            // esc_html() on every user-controllable piece, this is echoed directly
            // into the page header below. The customer name is NOT appended here any
            // more: the header carries it on its own meta line, and having it inside
            // the job title too read as a stutter (2026-09-15).
            $paintops_work_title_plain = trim( esc_html( $categoryName ) . ' ' . esc_html( $jobTitle ) );
            $totalLaborSuggested = '';
            $reqWorkersDesc = '';
            $reqWorkersCount = 0;
            // Nothing shown by default, the pre-filled labor cost in the
            // itemize card below (see $totalLaborSuggested) speaks for itself once
            // workers/days are actually on the job; the note below only appears
            // once there's something to explain.
            $reqWorkersFormTip = '';
            $userIds = paintops_parse_worker_ids( $reqWorkers );
            $pricing = paintops_pricing_rules();
            $laborRatePerDay = $pricing['labor_rate_per_day'];
            $quoteMarkupPercent = $pricing['markup_percent'];
            // 'Labor'/'Labour', see paintops_spelling() in paintops.php. Only
            // ever used on visible text below (tips, field labels, PDF rows),
            // $laborRatePerDay and every other internal field/setting name stays
            // spelled "labor" regardless of Country.
            $laborWord = paintops_spelling( 'Labor', 'Labour' );
            $laborWordLower = strtolower( $laborWord );
            if ( $reqDays > 0 && !empty( $userIds ) ) {
                // Count workers directly
                $reqWorkersCount = count( $userIds );
                if ( $reqWorkersCount > 0 ) {
                    $totalLaborSuggested = $reqDays * $reqWorkersCount * $laborRatePerDay;
                    // Description
                    $reqWorkersDesc = "{$reqWorkersCount} Workers On-Site";
                    // Show that this is auto filled based on these inputs. New jobs
                    // always start at 1 day (see manage-jobs.php, duration isn't
                    // known until you've actually scoped the work), so say so and
                    // point at where to adjust it if the real job will run longer.
                    // Wording pass (2026-09-20). Three things were wrong with the old
                    // sentence and all three were the kind a reader trips on:
                    //   1. "worker(s)" and "day(s)". The count is known here, so say
                    //      "1 worker" or "3 workers" and let PHP do the plural.
                    //   2. A comma splice joined two unrelated instructions ("adjust
                    //      the labor line below, once it's an accepted Job, set the
                    //      real day count"), which read as one run-on thought.
                    //   3. It said the labor line is BELOW. It is not, and never was:
                    //      the itemize card sits ABOVE Quote Total on this screen.
                    //      Pointing someone the wrong way is worse than not pointing.
                    $po_worker_word = ( $reqWorkersCount === 1 ? 'worker' : 'workers' );
                    if ( $reqDays <= 1 ) {
                        $reqWorkersFormTip = "{$laborWord} is pre-filled for {$reqWorkersCount} {$po_worker_word} at \${$laborRatePerDay} a day, for one day. If the job will run longer, change the " . strtolower( $laborWord ) . " line in the itemize card above. Once it is an accepted job, set the real day count from Edit Job.";
                    } else {
                        $po_day_word = ( $reqDays === 1 ? 'day' : 'days' );
                        $reqWorkersFormTip = "{$laborWord} is pre-filled from the job: {$reqWorkersCount} {$po_worker_word} at \${$laborRatePerDay} a day, for {$reqDays} {$po_day_word}.";
                    }
                }
            }
            // Itemized cost fields: editing an existing estimate re-populates
            // $supplyDesc1-5/$supplyCost1-5/$estTotal above via the `${$field} =
            // $value` loop over the fetched estimates row (see the top of this
            // file), previously the input fields below just ignored all of that
            // and hardcoded blank values instead, so re-opening an already-itemized
            // quote looked like the line items had vanished, and the Quote Total
            // reset to blank every time. Fall back to a blank/suggested starting
            // point only for a genuinely new quote.
            if ( isset( $_GET['editEid'] ) ) {
                $supplyDesc1 = ( ($supplyDesc1 ?? '') !== '' ? $supplyDesc1 : $reqWorkersDesc );
                $supplyDesc2 = $supplyDesc2 ?? '';
                $supplyDesc3 = $supplyDesc3 ?? '';
                $supplyDesc4 = $supplyDesc4 ?? '';
                $supplyDesc5 = $supplyDesc5 ?? '';
                $supplyCost1 = ( ($supplyCost1 ?? '') !== '' ? $supplyCost1 : $totalLaborSuggested );
                $supplyCost2 = $supplyCost2 ?? '';
                $supplyCost3 = $supplyCost3 ?? '';
                $supplyCost4 = $supplyCost4 ?? '';
                $supplyCost5 = $supplyCost5 ?? '';
                $estTotal = $estTotal ?? '';
                $estTax = $estTax ?? 0;
            } else {
                $supplyDesc1 = $reqWorkersDesc;
                $supplyDesc2 = $supplyDesc3 = $supplyDesc4 = $supplyDesc5 = '';
                $supplyCost1 = $totalLaborSuggested;
                $supplyCost2 = $supplyCost3 = $supplyCost4 = $supplyCost5 = '';
                $estTotal = '';
                $estTax = 0;
                $supplyExtra = '';
            }
            // "Replace Quote" / a new quote for a job that already has one: carry the
            // most recent existing quote forward as the starting point, since a
            // replacement is almost always a modification of the last one, so the
            // estimator tweaks instead of retyping everything. Only on the create
            // path with no ?editEid= (editing loads the exact estimate being edited),
            // and only when a prior estimate actually exists (a job's very first quote
            // still starts from the job defaults set above). This still creates a NEW
            // estimate on save (csaction stays addEstimate), the old quote is left
            // intact. A calculator round-trip (?supplyDesc1=, handled just below) is
            // the fresher in-progress state and still wins over this.
            $paintops_carried_forward_quote = false;
            if ( $getAction === 'create' && !isset( $_GET['editEid'] ) ) {
                $paintops_prior_est = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE jobID = %d ORDER BY estID DESC LIMIT 1", paintops_table( 'estimates' ), (int) $getJobID ) );
                if ( $paintops_prior_est ) {
                    $paintops_carried_forward_quote = true;
                    // Description of Work: the editor (#quoteEditor) seeds from
                    // $jobDesc; use the prior quote's scope. estDetails is stored as
                    // HTML, so it must NOT be run through nl2br the way the plain job
                    // description was above.
                    if ( trim( (string) $paintops_prior_est->estDetails ) !== '' ) {
                        $jobDesc = (string) $paintops_prior_est->estDetails;
                    }
                    // Exclusions start from the prior quote's own field, THEN any
                    // default-on Situational Clause it doesn't already contain gets
                    // appended (Mike 2026-07-23: "pre-selected Situational clauses
                    // are not added under exclusions", the original verbatim
                    // carry-forward silently dropped every default-on clause the
                    // prior quote didn't happen to contain, e.g. quotes written or
                    // imported before a clause was added to the library or flagged
                    // Default on, and the chips below rendered unticked, so each one
                    // had to be clicked back on by hand). A clause deliberately
                    // removed on the prior quote does re-appear, but it re-appears
                    // as a TICKED chip that is one click to remove, which beats a
                    // liability clause silently vanishing from every replacement
                    // quote. The stripslashes probe mirrors the chip pre-tick check
                    // further down so chip state and textarea can never disagree.
                    $scope_notes = (string) ($paintops_prior_est->scope_notes ?? '');
                    // Same interior-only rule as the brand-new quote above (2026-10-03):
                    // the Weather clause is not re-added to a replacement quote for a
                    // job with Interior ticked and Exterior not. If the prior quote
                    // carried it, it stays, since that was a deliberate inclusion.
                    $po_cf_interior_only = !empty( $scopeInterior ) && empty( $scopeExterior );
                    if ( function_exists( 'paintops_scope_situational_clauses' ) ) {
                        foreach ( paintops_scope_situational_clauses() as $paintops_cf_key => $paintops_cf_clause ) {
                            $paintops_cf_disc = (string) ($paintops_cf_clause['disclaimer'] ?? '');
                            if ( empty( $paintops_cf_clause['default_on'] ) || $paintops_cf_disc === '' ) {
                                continue;
                            }
                            if ( $po_cf_interior_only && ((int) $paintops_cf_key === 4 || stripos( (string) ($paintops_cf_clause['label'] ?? ''), 'weather' ) !== false) ) {
                                continue;
                            }
                            // Carried forward from the previous quote, which may be
                            // plain text or HTML depending on when it was saved. Both
                            // the check and the append are format-aware.
                            if ( !paintops_exclusions_contains( $scope_notes, $paintops_cf_disc ) ) {
                                $scope_notes = paintops_exclusions_append( $scope_notes, $paintops_cf_disc );
                            }
                        }
                    }
                    // Itemized supplies / costs / overflow items / total / tax.
                    $supplyDesc1 = (string) $paintops_prior_est->supplyDesc1;
                    $supplyDesc2 = (string) $paintops_prior_est->supplyDesc2;
                    $supplyDesc3 = (string) $paintops_prior_est->supplyDesc3;
                    $supplyDesc4 = (string) $paintops_prior_est->supplyDesc4;
                    $supplyDesc5 = (string) $paintops_prior_est->supplyDesc5;
                    $supplyCost1 = $paintops_prior_est->supplyCost1;
                    $supplyCost2 = $paintops_prior_est->supplyCost2;
                    $supplyCost3 = $paintops_prior_est->supplyCost3;
                    $supplyCost4 = $paintops_prior_est->supplyCost4;
                    $supplyCost5 = $paintops_prior_est->supplyCost5;
                    $supplyExtra = (string) ($paintops_prior_est->supplyExtra ?? '');
                    $estTotal = $paintops_prior_est->estTotal;
                    $estTax = (float) ($paintops_prior_est->estTax ?? 0);
                }
            }
            // A calculator's own "Calculate" button is a real <form method="get">
            // submit (see includes/trade-calculators.php), with more than one
            // calculator assigned to this category, submitting a *different*
            // calculator's form reloads this whole page, which would otherwise
            // throw away any not-yet-saved itemize edits made via an earlier
            // calculator's "Add These Numbers to Quote" button (that's plain DOM
            // manipulation, never part of $_GET/$_POST, so a fresh page load has no
            // way to know about it). Every calc form now snapshots the itemize
            // card's live field values into itself right before it submits (see the
            // shared JS in paintops_calc_add_to_quote_script()), so they ride along
            // in its GET request, prefer those over whatever POST-save or
            // DB-row-editing logic above already set, since they're the freshest
            // state of the itemize card the browser actually had.
            if ( isset( $_GET['supplyDesc1'] ) ) {
                $supplyDesc1 = sanitize_text_field( wp_unslash( (string) ($_GET['supplyDesc1'] ?? '') ) );
                $supplyDesc2 = sanitize_text_field( wp_unslash( (string) ($_GET['supplyDesc2'] ?? '') ) );
                $supplyDesc3 = sanitize_text_field( wp_unslash( (string) ($_GET['supplyDesc3'] ?? '') ) );
                $supplyDesc4 = sanitize_text_field( wp_unslash( (string) ($_GET['supplyDesc4'] ?? '') ) );
                $supplyDesc5 = sanitize_text_field( wp_unslash( (string) ($_GET['supplyDesc5'] ?? '') ) );
                $supplyCost1 = intval( $_GET['supplyCost1'] ?? 0 );
                $supplyCost2 = intval( $_GET['supplyCost2'] ?? 0 );
                $supplyCost3 = intval( $_GET['supplyCost3'] ?? 0 );
                $supplyCost4 = intval( $_GET['supplyCost4'] ?? 0 );
                $supplyCost5 = intval( $_GET['supplyCost5'] ?? 0 );
                // Each element is sanitized right here at intake, same treatment as
                // the POST path above.
                $getExtraDesc = array_map( 'sanitize_text_field', array_map( 'wp_unslash', (array) ($_GET['supplyExtraDesc'] ?? []) ) );
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitized element-by-element by the array_map wrappers on this line
                $getExtraCost = array_map( 'intval', (array) ($_GET['supplyExtraCost'] ?? []) );
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitized element-by-element by the intval array_map on this line
                $getExtraItems = [];
                foreach ( $getExtraDesc as $paintops_gi => $paintops_gd ) {
                    $paintops_gd = (string) $paintops_gd;
                    $paintops_gc = intval( $getExtraCost[$paintops_gi] ?? 0 );
                    if ( $paintops_gd === '' && $paintops_gc === 0 ) {
                        continue;
                    }
                    $getExtraItems[] = [
                        'desc' => $paintops_gd,
                        'cost' => $paintops_gc,
                    ];
                }
                $supplyExtra = wp_json_encode( $getExtraItems );
            }
            // Overflow line items (slots 6-20), see paintops_decode_supply_extra_items()
            // and the "+ Add Line" button below. $supplyExtra itself was already
            // repopulated (as a raw JSON string) by the same `${$field} = $value`
            // loop mentioned above when editing an existing quote, or overridden
            // just above if a calculator's own submission just carried fresher
            // values forward.
            $supplyExtraItems = ( function_exists( 'paintops_decode_supply_extra_items' ) ? paintops_decode_supply_extra_items( $supplyExtra ?? null ) : [] );
            // Auto-expand the itemize card when editing a quote that already has
            // itemized line items on it, otherwise the numbers are technically
            // still there (see above) but hidden behind the collapsed "Click to
            // Itemize Expenses" toggle, which looks exactly like an empty, never-
            // itemized quote.
            //
            // Slot 1 always carries an auto-suggested labor cost by default (see
            // $totalLaborSuggested above), even on a brand-new, never-itemized
            // quote, counting it here unconditionally meant the itemize card
            // auto-expanded on every single new quote regardless of whether the
            // estimator had actually itemized anything yet. Slot 1 only counts
            // toward "has data" when editing an existing quote (its saved value is
            // genuinely meaningful) or right after a calculator's own round trip
            // (isset($_GET['supplyDesc1']), the estimator just took a real
            // action, e.g. clicked Add These Numbers to Quote then Calculate on a
            // different section), a brand-new quote's still-untouched default
            // doesn't count.
            $slot1CountsAsItemizeData = isset( $_GET['editEid'] ) || isset( $_GET['supplyDesc1'] ) || !empty( $paintops_carried_forward_quote );
            $itemizeHasData = $slot1CountsAsItemizeData && (float) $supplyCost1 > 0 || (float) $supplyCost2 > 0 || (float) $supplyCost3 > 0 || (float) $supplyCost4 > 0 || (float) $supplyCost5 > 0 || !empty( $supplyExtraItems );
            // ONE PAGE HEADER (Mike 2026-09-15). This screen used to open with a
            // hardcoded #2f5aae bold line ("Create a New Quote For Job #43 ...") which
            // was the only heading in the app painted that color, then print a SECOND
            // heading ("New Quote") further down, and then a THIRD block, a bordered
            // white card holding Customer and Scheduled, which is read-only but looks
            // exactly like a form field. Three blocks saying who and what, two of them
            // competing to be the title.
            //
            // They are now one header: the screen title in the app's heading ink like
            // every other page, the job it belongs to underneath it as a link, and the
            // customer and schedule as a quiet meta line. No card, no border, nothing
            // that can be mistaken for something you fill in.
            $po_et = paintops_screen_title_tag();
            $paintops_quote_job_row = ( $getJobID > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $getJobID ) ) : null );
            $paintops_head_meta = [];
            if ( $paintops_quote_job_row ) {
                $po_head_cust = trim( (string) ($paintops_quote_job_row->custFirst ?? '') . ' ' . (string) ($paintops_quote_job_row->custLast ?? '') );
                if ( $po_head_cust !== '' ) {
                    $paintops_head_meta[] = $po_head_cust;
                }
                if ( function_exists( 'paintops_job_scheduled_text' ) ) {
                    $po_head_sched = paintops_job_scheduled_text( $paintops_quote_job_row );
                    if ( $po_head_sched !== '' ) {
                        $paintops_head_meta[] = $po_head_sched;
                    }
                }
            }
            $paintops_is_edit = isset( $getEditId ) && $getEditId;
            ?>
<div class="po-quote-head">
    <<?php 
            echo esc_attr( $po_et );
            ?> class="po-screen-title"><?php 
            echo esc_html( ( $paintops_is_edit ? "Edit {$recordWord} #" . (int) $getEditId : "New {$recordWord}" ) );
            ?></<?php 
            echo esc_attr( $po_et );
            ?>>
    <?php 
            if ( !$paintops_is_edit && $getJobID > 0 ) {
                ?>
    <p class="po-quote-head-job">For <a target="_blank" href="<?php 
                echo paintops_href( [
                    'viewEid' => (int) $getJobID,
                ] );
                ?>">Job #<?php 
                echo (int) $getJobID;
                ?></a><?php 
                echo wp_kses( ( $paintops_work_title_plain !== '' ? ' &middot; ' . $paintops_work_title_plain : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?></p>
    <?php 
            }
            ?>
    <?php 
            if ( $paintops_head_meta ) {
                ?>
    <p class="po-quote-head-meta notranslate" translate="no"><?php 
                echo esc_html( implode( ' · ', $paintops_head_meta ) );
                ?></p>
    <?php 
            }
            ?>
</div>
<?php 
            // REQUEST PERFORMANCE TEASER (Mike 2026-09-19). It used to sit at the
            // bottom of the Jobs page, which is not where anyone thinks about their
            // win rate. Here, on the screen where a quote is being written, "you close
            // two out of three" is context for the number you are about to type.
            //
            // New quotes only, not a revision: on an edit the quote already exists and
            // the figure is noise. Its own gate is paintops_user_can_view_financials(),
            // and it renders nothing on a site that has never quoted anything.
            // The acceptance-rate teaser used to render here (Mike 2026-09-20 moved it
            // to the Business page, above Outstanding Balances, reversing his own
            // earlier ask to put it on quotes). An all-time rate is a fact about the
            // business, not about the quote being written, and above a half-written
            // quote it was a number you could not act on. See the Request Performance
            // accordion in business.php. paintops_render_quote_stats_teaser() is left
            // in place, unused by this screen, in case a one-line version is wanted
            // somewhere a full card will not fit.
            // The "Prefilled from this job's most recent quote" notice used to be
            // a full-width green banner here (Mike 2026-09-20 moved it). It is a one-time
            // explanation of why the Description of Work already has words in it, so it
            // now rides as a tooltip on that field's own label, where the question
            // actually occurs to you. A banner at the top of the screen answers a
            // question you have not asked yet and then takes a line of the page forever.
            // The text is unchanged; see the "Description of Work" label below.
            ?>

<?php 
            // Anchor <form> for every calculator's fields/buttons (see
            // includes/trade-calculators.php), deliberately declared here, well
            // before the big <form method="POST"> below opens (that one wraps the
            // actual quote-save fields and doesn't close until near the bottom of
            // this page). The calculator markup itself still renders further down,
            // visually right above the itemize card, INSIDE that POST form, but
            // its own <input>/<select>/<button> elements use the HTML5 form="..."
            // attribute to belong to THIS form instead of physically nesting a
            // second <form> inside the POST one. Nested <form> elements are invalid
            // HTML; browsers silently drop the inner form tag and hand its controls
            // to whichever form is still open, so a nested calculator form's
            // Calculate button would submit the whole quote-save POST form instead
            // (looks like the calculator's modal "just closes", nothing about
            // the calculator ever actually runs). form="" sidesteps that entirely:
            // it works regardless of where the referenced form lives in the DOM.
            ?>
<form id="paintopsCalcForm" method="get" class="paintops-calc-form" style="display:none;"></form>

<?php 
            // This screen's static styles (tool cards, editor toolbar/box, itemize
            // card), formerly three inline style blocks on this form, merged into
            // one stylesheet in original page order (wp.org enqueue conversion
            // 2026-07).
            paintops_enqueue_style( 'estimates-quote-form' );
            // QUOTE TOOLS, ONE DRAWER (Mike 2026-09-20). Google Earth, the Price List
            // and this category's calculators are all the same kind of thing: a
            // reference you open while pricing, none of them part of the quote you are
            // filling in. They used to be two separate loose rows of links half a page
            // apart, which read as page furniture in both places.
            //
            // The calculators MOVED UP HERE from just above the itemize card, reversing
            // a 2026-07 placement whose stated reason was that after Calculate reloads
            // the page, the itemize card the numbers land in is right there rather than
            // a long scroll away. THAT CONCERN IS REAL AND IS NOW SOLVED PROPERLY, in
            // behavior rather than in placement: "Add These Numbers to Quote" opens the
            // itemize card and scrolls it into view (see trade-calc-add-to-quote.js).
            // DO NOT MOVE THE CALCULATORS BACK DOWN WITHOUT REMOVING THAT SCROLL, and
            // do not remove that scroll while they live up here.
            //
            // Open by default when there is no Earth link, because then the drawer is
            // carrying a warning about a missing API key that nobody would go looking
            // for behind a closed summary.
            // OPEN WHEN A CALCULATOR IS REOPENING ITSELF (Mike 2026-09-20: after
            // Calculate "it is hidden in the current show/hide div").
            //
            // THIS IS A BUG THE DRAWER CREATED IN 1.2.039 AND IT IS WORTH UNDERSTANDING.
            // Clicking Calculate reloads the page with calc_active_panel= set, and that
            // calculator's modal re-renders carrying .show so it reopens where you left
            // it. The modal markup lives INSIDE this <details>. A closed <details> hides
            // its contents outright, so the modal was being told to show inside a box
            // that was not rendering: the numbers were computed, the panel was flagged
            // open, and nothing appeared. The drawer has to be open for the modal to
            // exist at all.
            //
            // Fixed by opening the drawer rather than by refusing to let it close.
            // Mike suggested disallowing close; a section you cannot shut is worse than
            // one that opens itself when it has something to show you, and it would
            // take the drawer away from everyone who is not mid-calculation.
            // paintops-quote-tools-open.js is the belt to this braces: it forces the
            // drawer open if it ever finds a shown modal inside a closed one.
            $po_tools_open = $earthUrl === '' || function_exists( 'paintops_calc_active_panel' ) && paintops_calc_active_panel() !== '';
            $po_tools_count = 2 + (( $extraTools !== '' ? substr_count( $extraTools, 'class="paintops-tool-card' ) : 0 ));
            ?>
<details class="po-quote-tools"<?php 
            echo ( $po_tools_open ? ' open' : '' );
            ?>>
  <summary>
    <span class="po-quote-tools-title"><?php 
            echo esc_html( $recordWord );
            ?> Tools</span>
    <span class="po-quote-tools-sub">measuring, price list<?php 
            echo ( $extraTools !== '' ? ' and calculators' : '' );
            ?></span>
  </summary>
  <div class="po-quote-tools-body">
<?php 
            paintops_enqueue_script( 'quote-tools-open' );
            // CONFIRM THE AREA SAVE. paintops_maybe_save_job_area() runs way above
            // this, writes the column and returns the figure, and until now nothing
            // said so: the page reloaded, the modal closed, and the estimator had no
            // way to tell the click had landed. Printed in the site's own unit, which
            // is what the button they pressed was labelled in.
            if ( !empty( $po_saved_area ) ) {
                $po_saved_area_unit = ( function_exists( 'paintops_area_unit_label' ) ? paintops_area_unit_label() : 'sq ft' );
                ?>
<div class="paintops-notice is-success">Saved <?php 
                echo esc_html( number_format( (float) $po_saved_area, 0 ) );
                ?> <?php 
                echo esc_html( $po_saved_area_unit );
                ?> as this job&#39;s paintable area. You can change it on the job form.</div>
<?php 
            }
            ?>
<div class="paintops-tool-cards">
    <?php 
            if ( $earthUrl !== '' ) {
                ?>
    <a class="paintops-tool-card" href="<?php 
                echo esc_url( $earthUrl );
                ?>" target="_blank" rel="noopener noreferrer">
        <span class="tool-card-title"><?php 
                echo wp_kses( paintops_tool_icon( 'measure' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?>Measure Perimeter &amp; True Exterior SF <?php 
                echo wp_kses( paintops_create_link_arrow(
                    14,
                    '#2563eb',
                    '6px',
                    '6px'
                ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?></span>
        <span class="tool-card-sub">Google Earth: <?php 
                echo esc_html( $custServiceAddress );
                ?></span>
    </a>
    <?php 
            } else {
                // No coordinates = no Earth link. Say WHY instead of rendering a
                // dead card with a blank href (Mike 2026-07-22: the missing-key
                // warning had silently disappeared): geocoding needs the Maps API
                // key, so no key gets the settings pointer (same message family
                // as the address-autocomplete notice), and a key with a failed
                // lookup points at the address instead.
                $paintopsMapsKeyMissing = !function_exists( 'paintops_maps_api_key' ) || paintops_maps_api_key() === '';
                ?>
    <div class="paintops-tool-card" style="cursor:default;">
        <span class="tool-card-title" style="color:var(--po-text-muted,#777);"><?php 
                echo wp_kses( paintops_tool_icon( 'measure' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?>Measure Perimeter &amp; True Exterior SF</span>
        <?php 
                // THE "ADD ONE IN SETTINGS" LINK IS ADMIN ONLY (2026-09-20 painter
                // audit). This screen is reachable by a Painter/Helper who has the
                // "Can create quotes" permission, and that role holds nothing but
                // 'read', so the link handed them a WordPress permission error on a
                // page they could never fix. Anyone who cannot open Settings gets
                // told who can instead. Same wording pattern as My Hours: when the
                // answer is not theirs to change, point at the office.
                $paintopsCanOpenSettings = current_user_can( 'manage_options' );
                if ( $paintopsMapsKeyMissing && $paintopsCanOpenSettings ) {
                    $paintopsMapsNote = 'Needs a Google Maps API key to open this address in Google Earth. <a href="' . esc_url( paintops_settings_open_url( 'admin.php?page=paintops-settings&po_open=setup-health&po_entry=google-maps-key' ) ) . '">Add one in PaintClarity &gt; Settings</a>.';
                } elseif ( $paintopsMapsKeyMissing ) {
                    $paintopsMapsNote = 'Needs a Google Maps API key to open this address in Google Earth. Ask the office to add one.';
                } else {
                    $paintopsMapsNote = 'Could not locate this address on the map. Double-check the service address on this job.';
                }
                ?>
        <span class="tool-card-sub" style="color:#b00;"><?php 
                echo wp_kses( $paintopsMapsNote, paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?></span>
    </div>
    <?php 
            }
            ?>
    <?php 
            echo wp_kses( ( function_exists( 'paintops_render_price_list_popup_link' ) ? paintops_render_price_list_popup_link() : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?>
    <?php 
            // AI Photo Estimate's trigger + box now live down by the
            // Description of Work label instead of here, it's the exact field
            // the tool reads context from and writes its result into, so it
            // belongs right next to it rather than disconnected from it up here.
            ?>
    <?php 
            // The category's calculators join the same row. Each one is a
            // link that opens its own modal, so where the markup sits on the page
            // is presentational only; the modals are fixed overlays and every
            // control inside them carries form="paintopsCalcForm", which is
            // declared just above this block.
            ?>
    <?php 
            if ( $extraTools !== '' ) {
                echo wp_kses( $extraTools, paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            ?>
</div>
  </div>
</details>

<?php 
            // AI Photo Estimating settings panel: Pro, stripped from the Free build (backlog 4).
            // end paintops_fs()->is__premium_only()
            ?>

<?php 
            // BOTH OF THESE MOVED DOWN THE PAGE (Mike 2026-09-15). They used to sit
            // between the heading and the first field, so the form opened with four
            // lines of prose before anything you could type in. Neither is lost:
            // the binding-price warning renders beside the save button, which is where
            // the commitment actually happens, and the labor pre-fill note renders
            // beside the Quote Total, which is the number it explains. Held in
            // variables here because both are built from wording set further up.
            $paintops_binding_note = 'This ' . strtolower( $recordWord ) . " is a firm, binding price once it's sent, so double-check the numbers before saving. Each save creates a new revision rather than changing the original. " . $laborWord . ' and supplies stay as one total unless you check "itemized" above.';
            ?>

<div class="job-form">
<?php 
            // No <hr><br> here any more. The rule plus a line break was the old
            // page's way of separating the header from the fields; the header
            // block above carries its own bottom rule now, and a <br> is not
            // spacing.
            ?>
<form id="paintopsQuoteForm" method="POST" onsubmit="syncEditor()">
<input type="hidden" name="paintops_zero_total_confirm" id="paintops_zero_total_confirm" value="">
<script>
(function () {
  var form = document.getElementById("paintopsQuoteForm");
  if (!form || form.getAttribute("data-po-zero-bound") === "1") return;
  form.setAttribute("data-po-zero-bound", "1");
  form.addEventListener("submit", function (e) {
    var totalEl = document.getElementById("estTotal");
    var flag = document.getElementById("paintops_zero_total_confirm");
    if (!totalEl || !flag) return;
    var total = parseFloat(String(totalEl.value || "0"), 10);
    if (!(total <= 0) || flag.value === "1") return;
    e.preventDefault();
    var word = (document.getElementById("estTotal") && document.querySelector("label[for=estTotal]")) ? (document.querySelector("label[for=estTotal]").textContent || "quote").replace(/\s+Total$/i, "").trim() : "quote";
    var prompt = "Save this " + word.toLowerCase() + " as $0 anyway?";
    if (window.confirm(prompt)) {
      flag.value = "1";
      if (typeof form.requestSubmit === "function") form.requestSubmit();
      else form.submit();
    }
  });
})();
</script>

<?php 
            // toggleSection() ships in estimates-quote-form.js, enqueued above.
            // Whether this is a GC bid used to be a checkbox right here, separate
            // from (and sometimes out of sync with) the job's own "Current Status"
            // picker on the job form. It's not asked here anymore, every quote for
            // this job just inherits the job's status automatically (see $isBid
            // above), since a bid is a property of the job/engagement, not something
            // that varies per quote document.
            ?>
<div>
    <label for="quoteTitle">Title <?php 
            echo wp_kses( paintops_tooltip( 'The main title shown on this document, whichever it is, a quote, an estimate, or a bid.' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?></label>
    <input type="text" id="quoteTitle" name="quoteTitle" placeholder="" value="<?php 
            echo esc_attr( $placeHolderT );
            ?>">
</div>

<?php 
            // The Scope wording helper used to render here, above the Description
            // of Work. It moved DOWN to sit directly above Exclusions (Mike 2026-09-20),
            // so the two wording libraries stand together: one lists what IS included,
            // the other what is not, and both draw from the same admin library.
            //
            // THE TRADE, RECORDED BECAUSE IT IS REAL: the helper writes its lines INTO
            // the Description of Work, so the control now sits BELOW the field it fills
            // and a tick changes text you have scrolled past. Mike chose this with that
            // cost stated. It is mitigated by the confirmation line the helper prints
            // when it inserts; if that line is ever removed, this placement gets worse,
            // not just plainer.
            ?>

<?php 
            // THE PHOTO ESTIMATOR SITS ABOVE THE DESCRIPTION (Mike 2026-09-19). It used
            // to live in the collapsed "AI Tools" drawer BELOW the editor, alongside the
            // feedback and rewrite buttons. That was backwards: those tools read what you
            // have already written, while this one WRITES the description for you. Having
            // it below meant scrolling past the empty field you were trying to fill, and
            // its own guidance was out of sight while you typed.
            //
            // The scope tools stayed where they were. Only the estimator moved.
            // Both AI tools are Pro and stripped from the Free build (backlog 4).
            $po_ai_photo_ok = false;
            $po_ai_scope_ok = false;
            // end paintops_fs()->is__premium_only()
            ?>

    <label for="estDetails"><?php 
            echo esc_attr( ( $recordWord === 'Bid' ? 'Inclusions' : 'Description of Work' ) );
            // Only when this quote WAS prefilled. On a blank quote there is nothing
            // to explain and the icon would be a question with no question.
            if ( !empty( $paintops_carried_forward_quote ) ) {
                echo wp_kses( paintops_tooltip( "Prefilled from this job's most recent quote so you can adjust it. Saving creates a new quote and leaves the previous one intact.", '', 'Prefilled' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            ?></label>

	<?php 
            // fillTextareaFromSelect(), formatText(), and syncEditor() ship
            // in estimates-quote-form.js, enqueued above.
            ?>

<?php 
            // ONE CONTROL: TOOLBAR, STANDARD LINES, TEXT BOX (Mike 2026-09-20).
            // The shell owns the border now; the toolbar and the editor box each drop
            // their own, so the three parts read as one field rather than three
            // stacked boxes. Styles are in estimates-quote-form.css.
            ?>
<div class="po-editor-shell">
	  <div class="editor-toolbar">
    <button type="button" onclick="formatText('bold')" title="Bold"><b>B</b></button>
    <button type="button" onclick="formatText('italic')" title="Italic"><i>I</i></button>
    <button type="button" onclick="formatText('underline')" title="Underline"><u>U</u></button>
    <span class="editor-toolbar-sep"></span>
    <button type="button" onclick="formatText('insertUnorderedList')" title="Bulleted list">&bull;&nbsp;List</button>
    <button type="button" onclick="formatText('insertOrderedList')" title="Numbered list">1.&nbsp;List</button>
    <span class="editor-toolbar-sep"></span>
    <button type="button" onclick="formatText('insertHorizontalRule')" title="Insert divider">Line</button>
    <button type="button" onclick="formatText('removeFormat')" title="Clear formatting">Tx</button>
  </div>

<?php 
            // Scope wording helper: an optional, per-category checklist (see
            // paintops_normalize_job_category() / Business Settings > Job Categories >
            // Scope Components in paintops.php). Unlike the Exclusions checklist below
            // (which adds a disclaimer about what's NOT included), ticking one of
            // these auto-inserts specific, ready-to-read wording about what IS
            // included straight into the Description of Work editor below, a fast way
            // to build an accurate quote without retyping the same line every time.
            // Presented as a COLLAPSED drawer above the editor (Mike 2026-07-22): the
            // description often already covers the scope in the owner's own words, so
            // the boilerplate stays one click away instead of always on screen.
            // Filtered by this job's Interior/Exterior checkboxes (see manage-jobs.php)
            // so the checklist only offers what's actually relevant; 'both' components
            // always show. If neither checkbox is set on the job, fail open and show
            // every component rather than hiding the whole drawer. A chip renders
            // pre-ticked when its exact wording is already in the description.
            // $job_scope_interior/$job_scope_exterior are computed once, up near
            // paintops_render_category_calculator() above, and reused here.
            $scope_components_list = $category['scope_components'] ?? [];
            if ( $job_scope_interior || $job_scope_exterior ) {
                $scope_components_list = array_filter( $scope_components_list, function ( $comp ) use($job_scope_interior, $job_scope_exterior) {
                    $applies_to = $comp['applies_to'] ?? 'both';
                    if ( $applies_to === 'both' ) {
                        return true;
                    }
                    if ( $applies_to === 'interior' ) {
                        return $job_scope_interior;
                    }
                    if ( $applies_to === 'exterior' ) {
                        return $job_scope_exterior;
                    }
                    return true;
                } );
            }
            $scope_helper_area = ( $job_scope_interior || $job_scope_exterior ? trim( (( $job_scope_interior ? 'Interior' : '' )) . (( $job_scope_interior && $job_scope_exterior ? ' + ' : '' )) . (( $job_scope_exterior ? 'Exterior' : '' )) ) : '' );
            if ( !empty( $scope_components_list ) ) {
                ?>
<details class="paintops-scope-helper po-scope-tool">
    <summary class="po-scope-tool-sum">
      <span class="po-scope-tool-twisty" aria-hidden="true"></span>
      <span class="po-scope-tool-lab">Standard lines</span>
      <span class="po-scope-tool-meta"><?php 
                echo esc_html( (string) count( $scope_components_list ) );
                ?> for <?php 
                echo esc_html( ( $category['name'] !== '' ? $category['name'] : 'this category' ) );
                echo wp_kses( ( $scope_helper_area !== '' ? ', ' . esc_html( $scope_helper_area ) : '' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?></span>
    </summary>
    <div class="po-scope-tool-body">
        <p class="description" style="margin:0 0 10px;">Standard wording for <?php 
                echo esc_html( ( $category['name'] !== '' ? $category['name'] : 'this category' ) );
                ?>. Tick to insert it into the box below, untick to take it back out. Lines already in the description are pre-ticked.</p>
        <div class="paintops-situational-grid">
            <?php 
                foreach ( $scope_components_list as $comp_id => $comp ) {
                    $comp_text = $comp['text'] ?? '';
                    // Compare against both the raw and the decoded/unslashed
                    // editor content (2026-07-22 audit): components containing
                    // & or an apostrophe were rendering unticked even when
                    // their wording was already in the description.
                    $comp_already_included = $comp_text !== '' && (strpos( $jobDesc, $comp_text ) !== false || strpos( html_entity_decode( stripslashes( $jobDesc ), ENT_QUOTES ), $comp_text ) !== false);
                    ?>
            <label class="paintops-situational-chip<?php 
                    echo esc_attr( ( $comp_already_included ? ' checked' : '' ) );
                    ?>">
                <input type="checkbox" class="scope-component-check" data-scope-text="<?php 
                    echo esc_attr( $comp_text );
                    ?>" <?php 
                    checked( $comp_already_included );
                    ?>>
                <span><?php 
                    echo esc_html( $comp['label'] ?? '' );
                    ?></span>
            </label>
            <?php 
                }
                ?>
        </div>
        <?php 
                // Filled by estimates-scope-tools.js on every tick. The helper
                // sits below the field it writes into now, so this line is the only
                // evidence a tick did anything.
                ?>
        <p class="po-scope-echo" id="scopeHelperEcho" hidden aria-live="polite"></p>
    </div>
</details>
<?php 
            }
            ?>

  <div id="quoteEditor" class="editor-box" contenteditable="true">
    <?php 
            // wp_kses_post, not raw (wp.org review 2026-07-20): estDetails is
            // saved raw, and a Painter/Helper with only the create_quotes
            // opt-in can write it. Echoing it unfiltered here executed any
            // planted script in the STAFF session that next opened this
            // editor. kses keeps all the formatting the editor needs.
            echo wp_kses_post( stripslashes( $jobDesc ) );
            ?>
  </div>
</div>
<?php 
            // end paintops_fs()->is__premium_only()
            ?>
    <textarea style="display:none;" id="estDetails" name="estDetails"></textarea>

<?php 
            // Scope Components moved ABOVE the Description of Work as a collapsed
            // "Scope wording helper" drawer (Mike 2026-07-22, his pick from the
            // presented options): it's a helper that auto-inserts standard lines,
            // not a required section, so it sits above the editor as an input to
            // the description instead of reading like a duplicate checklist after
            // it. See the drawer right above the editor label further up.
            // Exclusions: lives on this quote/estimate, not the job, see
            // paintops_scope_terms() and paintops_scope_situational_clauses() in
            // paintops.php (both managed under PaintClarity > Business > Scope &
            // Exclusions Library, that admin tool's own name is unchanged, it's
            // just the library of reusable disclaimers this field draws from). The
            // scanner watches the quote editor above (the actual customer-facing
            // wording) rather than the internal Job Description, since that's the
            // document this disclaimer is protecting. Labeled "Exclusions" (not
            // "Scope & Exclusions") here and everywhere it's displayed, the quote
            // description above already is the scope; this field only ever holds
            // what's NOT included.
            $scope_terms_list = ( function_exists( 'paintops_scope_terms' ) ? paintops_scope_terms() : [] );
            $scope_situational_list = ( function_exists( 'paintops_scope_situational_clauses' ) ? paintops_scope_situational_clauses() : [] );
            // ONE EXCLUSIONS SECTION, CLAUSES FIRST (Mike 2026-09-20: "can be
            // above the textbox it applies to, and look like it's part of that section
            // more distinctively").
            //
            // The chips WRITE INTO the textarea below them; ticking one appends its
            // disclaimer, unticking removes it. Sitting underneath the box they fed,
            // with nothing tying them to it, they read as a separate afterthought
            // checklist and the cause-and-effect was invisible. They are an INPUT to
            // the field, so they now come before it, inside one bordered section that
            // says so. Same markup, same JS, same ids: only the order and the wrapper
            // changed.
            // The Scope wording helper is no longer a section of its own. It
            // lives INSIDE the Description of Work control, between that field's
            // formatting toolbar and its text box (Mike 2026-09-20: "neither above nor
            // below feels right. Living as a form control would tie it in perfectly").
            // He is right, and this is the third placement: above the editor, then
            // down here beside Exclusions, and now neither, because the answer was
            // never a position on the page. It writes into that field, so it belongs
            // to that field, the way a toolbar belongs to the box it formats.
            ?>

<section class="po-excl">
  <div class="po-excl-head">
    <h3 class="po-excl-title">Exclusions</h3>
    <p class="po-excl-note">Optional. Printed on this <?php 
            echo esc_html( strtolower( $recordWord ) );
            ?> so the customer sees the boundary of the work up front.</p>
    <?php 
            if ( !isset( $_GET['editEid'] ) && function_exists( 'paintops_default_on_note_names' ) && function_exists( 'paintops_default_on_notes_notice' ) ) {
                $paintops_default_notes = paintops_default_on_note_names( $scope_situational_list );
                $paintops_default_note = paintops_default_on_notes_notice( $paintops_default_notes );
                if ( $paintops_default_note !== '' ) {
                    echo '<p class="po-excl-note po-excl-defaults">' . esc_html( $paintops_default_note ) . '</p>';
                }
            }
            ?>
  </div>

  <label class="po-excl-label" for="scopeNotesEditor">What this <?php 
            echo esc_html( strtolower( $recordWord ) );
            ?> does not cover</label>
  <div id="scopeSuggestions" class="hidden-box" style="max-height:none;overflow:visible;"></div>

<?php 
            // SAME SHAPE AS THE DESCRIPTION OF WORK (Mike 2026-09-20): one
            // bordered control holding a formatting toolbar, the clause chips, and the
            // text. The clauses write into this field, so they belong to it, the same
            // reasoning that moved the Scope wording helper inside the editor above.
            //
            // THE FIELD IS NOW RICH TEXT AND THAT IS A STORAGE CHANGE. It was a plain
            // textarea printed with nl2br(esc_html()) everywhere, so HTML would have
            // been shown to the customer as literal angle brackets. Every read now goes
            // through paintops_exclusions_to_html() / _to_text() / _contains(), which
            // handle plain text saved before this release and HTML saved after it. See
            // the block comment on those functions in paintops.php before touching any
            // of this.
            ?>
<div class="po-editor-shell">
  <div class="editor-toolbar">
    <?php 
            // Same commands as the description's toolbar, aimed explicitly at
            // this editor rather than relying on focus, so a click that steals focus
            // cannot format the wrong box.
            ?>
    <button type="button" onclick="formatText('bold', null, 'scopeNotesEditor')" title="Bold"><b>B</b></button>
    <button type="button" onclick="formatText('italic', null, 'scopeNotesEditor')" title="Italic"><i>I</i></button>
    <button type="button" onclick="formatText('underline', null, 'scopeNotesEditor')" title="Underline"><u>U</u></button>
    <span class="editor-toolbar-sep"></span>
    <button type="button" onclick="formatText('insertUnorderedList', null, 'scopeNotesEditor')" title="Bulleted list">&bull;&nbsp;List</button>
    <button type="button" onclick="formatText('insertOrderedList', null, 'scopeNotesEditor')" title="Numbered list">1.&nbsp;List</button>
    <span class="editor-toolbar-sep"></span>
    <button type="button" onclick="formatText('insertHorizontalRule', null, 'scopeNotesEditor')" title="Insert divider">Line</button>
    <button type="button" onclick="formatText('removeFormat', null, 'scopeNotesEditor')" title="Clear formatting">Tx</button>
  </div>

<?php 
            if ( !empty( $scope_situational_list ) ) {
                // Folded by default, like Standard lines on the description. That is where
                // the page height Mike wanted back comes from: eight chips open on every
                // quote whether or not any apply.
                $po_sit_on = 0;
                foreach ( $scope_situational_list as $po_sit_probe ) {
                    $po_sit_d = (string) ($po_sit_probe['disclaimer'] ?? '');
                    if ( $po_sit_d !== '' && paintops_exclusions_contains( $scope_notes, $po_sit_d ) ) {
                        $po_sit_on++;
                    }
                }
                ?>
<details class="po-scope-tool po-excl-tool"<?php 
                echo ( $po_sit_on > 0 ? ' open' : '' );
                ?>>
  <summary class="po-scope-tool-sum">
    <span class="po-scope-tool-twisty" aria-hidden="true"></span>
    <span class="po-scope-tool-lab">Situational clauses</span>
    <span class="po-scope-tool-meta"><?php 
                echo esc_html( (string) count( $scope_situational_list ) );
                ?> available<?php 
                echo ( $po_sit_on > 0 ? esc_html( ', ' . $po_sit_on . ' in use' ) : '' );
                ?></span>
  </summary>
  <div class="po-scope-tool-body">
    <p class="po-excl-clauses-lede">Tick anything that applies and the wording is added below. Untick it to take it back out.</p>
    <div class="paintops-situational-grid">
        <?php 
                foreach ( $scope_situational_list as $sit_id => $sit ) {
                    $sit_disclaimer = $sit['disclaimer'] ?? '';
                    // paintops_exclusions_contains() compares on the TEXT of the
                    // value, so a chip pre-ticks whether its wording was saved as
                    // plain text, wrapped in tags, or carrying encoded apostrophes.
                    // The old raw strpos pair failed on all three.
                    $already_included = $sit_disclaimer !== '' && paintops_exclusions_contains( $scope_notes, $sit_disclaimer );
                    ?>
        <label class="paintops-situational-chip<?php 
                    echo esc_attr( ( $already_included ? ' checked' : '' ) );
                    ?>">
            <input type="checkbox" class="scope-situational-check" data-disclaimer="<?php 
                    echo esc_attr( $sit_disclaimer );
                    ?>" <?php 
                    checked( $already_included );
                    ?>>
            <span><?php 
                    echo esc_html( $sit['label'] ?? '' );
                    ?></span>
        </label>
        <?php 
                }
                ?>
    </div>
  </div>
</details>
<?php 
                // Chip grid styles + the checked-class toggler, converted to assets
                // (wp.org enqueue conversion 2026-07).
                paintops_enqueue_style( 'estimates-situational-chips' );
                paintops_enqueue_script( 'estimates-situational-chips' );
            }
            ?>

  <div id="scopeNotesEditor" class="editor-box editor-box-excl" contenteditable="true" data-placeholder="i.e. Caulking limited to wall-to-trim joints; does not include baseboard-to-floor gaps."><?php 
            echo wp_kses_post( paintops_exclusions_to_html( (string) $scope_notes ) );
            ?></div>
</div>
<?php 
            // The real posted field. syncEditor() copies the editor's HTML in on
            // submit, exactly as #estDetails works for the description.
            ?>
<textarea id="scopeNotes" name="scopeNotes" style="display:none;"></textarea>
</section>

<?php 
            // Exclusions scanner + chip wiring lives in
            // assets/js/estimates-scope-tools.js; only the term/disclaimer list is
            // dynamic and rides along as config.
            paintops_enqueue_script( 'estimates-scope-tools', 'var paintopsScopeTerms = ' . wp_json_encode( array_values( array_map( function ( $t ) {
                return [
                    'term'       => $t['term'] ?? '',
                    'disclaimer' => $t['disclaimer'] ?? '',
                ];
            }, $scope_terms_list ) ) ) . ';' );
            ?>

<?php 
            // The calculators used to render here. They are in the Quote Tools
            // drawer at the top of the screen now, alongside Google Earth and the
            // Price List, because all three are references you open while pricing.
            // The reason they were parked here, keeping the itemize card within
            // reach of a Calculate, is handled by the scroll in
            // trade-calc-add-to-quote.js. See the long note at the drawer.
            ?>

<?php 
            // Itemize-card styles merged into estimates-quote-form.css (enqueued above).
            //
            // THE "show an itemized breakdown" CHECKBOX LIVES INSIDE THIS CARD
            // (Mike 2026-09-20). It used to float on the page background between the
            // calculators and the card, belonging to neither, which made it read as a
            // question about the whole quote rather than about these very lines. It is
            // one decision about one thing: these itemized lines, and whether the
            // customer sees them broken out or as a single total. So it sits in the
            // card, under the header and above the lines it governs, and it stays
            // visible whether the card is open or shut because it is still the answer
            // to "what will the customer see" either way.
            //
            // It is NOT inside #quote1: collapsing the line editor must not hide a
            // setting that changes what gets sent.
            ?>
<div class="paintops-itemize-card<?php 
            echo ( !empty( $show_itemized ) ? ' is-open' : '' );
            ?>">
    <?php 
            // The header is a button in behavior but was plain text in
            // appearance, so nothing said it could be opened except the word
            // "Click". Given a twisty and a hover, the word is no longer doing
            // that job alone and the label can say what the section IS.
            ?>
    <div class="paintops-itemize-card-header" onclick="toggleSection('quote1'); this.parentElement.classList.toggle('is-open');" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}">
        <span class="po-itemize-twisty" aria-hidden="true"></span>
        <span><strong>Itemize expenses</strong> <span class="po-itemize-head-sub">or just give a total below</span></span>
    </div>

    <?php 
            // Collapsed on page load (Mike 2026-08-31); the header click or a
            // calculator's Add to Quote opens it.
            //
            // EXCEPT when "show itemized" is already ticked. The checkbox now lives
            // INSIDE this panel (Mike 2026-09-20: "move the checkbox into the hidden
            // div. Show when it is clicked to be itemized"), which reverses the
            // 1.2.039 placement and its stated reason, that collapsing the line
            // editor must not hide a setting which changes what the customer is
            // sent. HIS LAYOUT IS RIGHT AND THAT RISK IS STILL REAL, so it is
            // handled rather than argued: a quote that already has the box ticked
            // opens the panel, so the setting is never both on and out of sight.
            // DO NOT REMOVE THIS CONDITION WHILE THE CHECKBOX LIVES IN HERE.
            $po_itemize_open = !empty( $show_itemized );
            ?>
    <div id="quote1" style="<?php 
            echo ( $po_itemize_open ? '' : 'display:none;' );
            ?>margin-top:14px;">
        <div class="po-itemize-show">
            <label for="showItemized" class="po-itemize-show-label">
                <input type="checkbox" name="showItemized" id="showItemized" value="1"<?php 
            echo esc_attr( ( !empty( $show_itemized ) ? ' checked' : '' ) );
            ?>>
                <span>Show an itemized price breakdown to the customer?</span>
            </label>
            <span class="po-itemize-show-note">Most quotes just show one total. Check this only if the customer specifically asked to see <?php 
            echo esc_html( strtolower( $laborWord ) );
            ?>/material costs broken out.</span>
        </div>

		<div class="addr-row" id="supplyRow1">
			<div>
			<label for="supplyDesc1">[1] Total <?php 
            echo esc_html( $laborWord );
            ?> Description</label>
			<input type="text" id="supplyDesc1" name="supplyDesc1" placeholder="<?php 
            echo esc_attr( $placeHolder1 );
            ?>" value="<?php 
            echo esc_attr( $supplyDesc1 );
            ?>">
			</div>
			<div>
			<label for="supplyCost1">[1] Total <?php 
            echo esc_html( $laborWord );
            ?> Cost</label>
			<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost1" name="supplyCost1" value="<?php 
            echo esc_attr( $supplyCost1 );
            ?>">
			</div>
		</div>
		<?php 
            // Line 1 is THE labor line (audit 2026-10-13, decision 11): Job Pulse
            // holds payroll against it, so it is named as such here rather
            // than found by its wording.
            ?>
		<p class="description" style="margin:-4px 0 10px;">Line 1 is the <?php 
            echo esc_html( strtolower( $laborWord ) );
            ?> line: Job Pulse compares it with what the crew is paid on this job. Keep paint, materials and other costs on lines 2 to 5.</p>
		<div class="addr-row" id="supplyRow2">
			<div>
			<label for="supplyDesc2">[2] Supply Description</label>
			<input type="text" id="supplyDesc2" name="supplyDesc2" placeholder="<?php 
            echo esc_attr( $placeHolder2 );
            ?>" value="<?php 
            echo esc_attr( $supplyDesc2 );
            ?>">
			</div>
			<div>
			<label for="supplyCost2">[2] Supply Cost</label>
			<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost2" name="supplyCost2" value="<?php 
            echo esc_attr( $supplyCost2 );
            ?>">
			</div>
		</div>
		<div class="addr-row" id="supplyRow3">
			<div>
			<label for="supplyDesc3">[3] Supply Description 3</label>
			<input type="text" id="supplyDesc3" name="supplyDesc3" placeholder="<?php 
            echo esc_attr( $placeHolder3 );
            ?>" value="<?php 
            echo esc_attr( $supplyDesc3 );
            ?>">
			</div>
			<div>
			<label for="supplyCost3">[3] Supply Cost</label>
			<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost3" name="supplyCost3" value="<?php 
            echo esc_attr( $supplyCost3 );
            ?>">
			</div>
		</div>
		<div class="addr-row" id="supplyRow4">
			<div>
			<label for="supplyDesc4">[4] Supply Description</label>
			<input type="text" id="supplyDesc4" name="supplyDesc4" placeholder="<?php 
            echo esc_attr( $placeHolder4 );
            ?>" value="<?php 
            echo esc_attr( $supplyDesc4 );
            ?>">
			</div>
			<div>
			<label for="supplyCost4">[4] Supply Cost</label>
			<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost4" name="supplyCost4" value="<?php 
            echo esc_attr( $supplyCost4 );
            ?>">
			</div>
		</div>
		<div class="addr-row" id="supplyRow5">
			<div>
			<label for="supplyDesc5">[5] Supply Description</label>
			<input type="text" id="supplyDesc5" name="supplyDesc5" placeholder="<?php 
            echo esc_attr( $placeHolder5 );
            ?>" value="<?php 
            echo esc_attr( $supplyDesc5 );
            ?>">
			</div>
			<div>
			<label for="supplyCost5">[5] Supply Cost</label>
			<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost5" name="supplyCost5" value="<?php 
            echo esc_attr( $supplyCost5 );
            ?>">
			</div>
		</div>

		<?php 
            // Overflow line items, 15 more slots (6-20) beyond the original
            // fixed 5, added because a single interior job can now easily stack
            // paint + cabinet/trim + labor calculators into the same quote and
            // run out of room. These render server-side every time (not built
            // by cloning a JS template) so an existing quote that already has
            // overflow rows saved shows them immediately with no flash/JS
            // dependency, rows with no saved data just start hidden. Both the
            // "+ Add Line" button below and any calculator's "Add These Numbers
            // to Quote" button (see paintops_calc_add_to_quote_script() in
            // includes/trade-calculators.php) can reveal them on demand by
            // slot id (supplyRow6..supplyRow20).
            for ($paintops_extra_i = 1; $paintops_extra_i <= 15; $paintops_extra_i++) {
                $paintops_extra_slot = $paintops_extra_i + 5;
                // 6..20
                $paintops_extra_row = $supplyExtraItems[$paintops_extra_i - 1] ?? [
                    'desc' => '',
                    'cost' => '',
                ];
                $paintops_extra_desc = $paintops_extra_row['desc'];
                $paintops_extra_cost = $paintops_extra_row['cost'];
                $paintops_extra_has_data = $paintops_extra_desc !== '' || (float) $paintops_extra_cost !== 0.0;
                ?>
			<div class="addr-row paintops-extra-supply-row" id="supplyRow<?php 
                echo (int) $paintops_extra_slot;
                ?>" style="<?php 
                echo esc_attr( ( $paintops_extra_has_data ? '' : 'display:none;' ) );
                ?>">
				<div>
				<label for="supplyDesc<?php 
                echo (int) $paintops_extra_slot;
                ?>">[<?php 
                echo (int) $paintops_extra_slot;
                ?>] Supply Description</label>
				<input type="text" id="supplyDesc<?php 
                echo (int) $paintops_extra_slot;
                ?>" name="supplyExtraDesc[]" value="<?php 
                echo esc_attr( $paintops_extra_desc );
                ?>">
				</div>
				<div>
				<label for="supplyCost<?php 
                echo (int) $paintops_extra_slot;
                ?>">[<?php 
                echo (int) $paintops_extra_slot;
                ?>] Supply Cost</label>
				<input type="number" class="calc-field" inputmode="numeric" step="1" min="0" max="50000" id="supplyCost<?php 
                echo (int) $paintops_extra_slot;
                ?>" name="supplyExtraCost[]" value="<?php 
                echo esc_attr( $paintops_extra_cost );
                ?>">
				</div>
			</div>
		<?php 
            }
            ?>

		<button type="button" class="button" onclick="paintopsRevealNextSupplyRow()" style="margin:4px 0 10px;">+ Add Line</button>

		<?php 
            // paintopsRevealNextSupplyRow() ships in estimates-quote-form.js, enqueued above.
            ?>

		<?php 
            // Tax on the work, see paintops_tax_percent()/paintops_tax_label()
            // in paintops.php (driven by PaintClarity > Business > Pricing Rules).
            // Defaults to 0%, in which case $showTaxLine stays false and
            // nothing below changes at all from how this looked before tax
            // support existed, same "Total Suggested" line, no extra rows,
            // no behavior change for anyone who hasn't set a rate.
            // The rate and its name come off THE JOB'S stamp, so a quote for
            // an untagged job shows no tax line and one for a tagged job
            // shows the rate that job was tagged with, even after the owner
            // changes or retires that rate in Business Settings. An estimate
            // being edited (?editEid=) carries its own row's jobID, which the
            // extract above put in $jobID; a new quote has ?jobID= only.
            $paintopsTaxJobId = ( isset( $jobID ) && (int) $jobID > 0 ? (int) $jobID : (int) $getJobID );
            $paintopsTaxPercent = ( function_exists( 'paintops_job_tax_rate' ) ? paintops_job_tax_rate( $paintopsTaxJobId ) : 0 );
            $paintopsTaxLabel = ( function_exists( 'paintops_job_tax_label' ) ? paintops_job_tax_label( $paintopsTaxJobId ) : 'Tax' );
            $showTaxLine = $paintopsTaxPercent > 0;
            // Trimmed display like "8.25" or "20" instead of "8.250000",
            // number_format always pads to 2 decimals, so strip trailing
            // zeros (and a trailing dot if nothing's left after that).
            $paintopsTaxPercentDisplay = ( function_exists( 'paintops_format_tax_percent' ) ? paintops_format_tax_percent( (float) $paintopsTaxPercent ) : rtrim( rtrim( number_format( $paintopsTaxPercent, 2 ), '0' ), '.' ) );
            ?>
		<?php 
            // calculateTotal() and its listeners live in
            // assets/js/estimates-itemize-calc.js; only the pricing-rule
            // numbers and the prefilled-total flag are dynamic config.
            paintops_enqueue_script( 'estimates-itemize-calc', 'var paintopsQuoteMarkupMultiplier = 1 + (' . (float) $quoteMarkupPercent . " / 100);\n" . 'var paintopsTaxPercent = ' . (float) $paintopsTaxPercent . ";\n" . 'var paintopsEstTotalPrefilled = ' . (( isset( $estTotal ) && (float) $estTotal > 0 ? 'true' : 'false' )) . ';' );
            ?>
		<?php 
            // Was a stack of <br> tags from the original page. Real rows
            // now, so the figures line up and the spacing matches the
            // rest of the form instead of whatever a line break gives.
            ?>
		<dl class="po-calc-totals">
			<div><dt>Subtotal</dt><dd><?php 
            echo esc_html( paintops_currency_symbol() );
            ?><span id="calc-subtotal">0.00</span></dd></div>
			<div><dt>Total suggested (with <?php 
            echo esc_html( (string) $quoteMarkupPercent );
            ?>% markup)</dt><dd><?php 
            echo esc_html( paintops_currency_symbol() );
            ?><span id="calc-total">0.00</span></dd></div>
			<?php 
            if ( $showTaxLine ) {
                ?>
			<div><dt><?php 
                echo esc_html( $paintopsTaxLabel );
                ?> (<?php 
                echo esc_html( $paintopsTaxPercentDisplay );
                ?>%)</dt><dd><?php 
                echo esc_html( paintops_currency_symbol() );
                ?><span id="calc-tax">0.00</span></dd></div>
			<div class="is-grand"><dt>Grand total</dt><dd><?php 
                echo esc_html( paintops_currency_symbol() );
                ?><span id="calc-grand-total">0.00</span></dd></div>
			<?php 
            }
            ?>
		</dl>
    </div>
</div>

<label for="estTotal"><?php 
            echo esc_html( $recordWord );
            ?> Total</label>
<?php 
            if ( $reqWorkersFormTip !== '' ) {
                // The labor pre-fill note, beside the number it explains rather than
                // four lines above the first field.
                ?>
<p class="po-quote-note" style="margin:-2px 0 8px;"><?php 
                echo wp_kses( $reqWorkersFormTip, paintops_kses_allowed_html(), paintops_kses_protocols() );
                ?></p>
<?php 
            }
            ?>
<input type="number" step="0.01" min="0" max="500000" inputmode="decimal" id="estTotal" name="estTotal" value="<?php 
            echo esc_attr( $estTotal );
            ?>" required>
<input type="hidden" id="estTax" name="estTax" value="<?php 
            echo esc_attr( $estTax );
            ?>">

<?php 
            // ---------------------------------------------------------------------
            // OPTIONAL ADD-ONS
            // ---------------------------------------------------------------------
            // Quote the work the customer has decided on, and offer the rest here.
            // They tick what they want when they sign, and the ticked prices fold
            // into the total at that moment (see paintops_accept_estimate_upsells).
            // These are PRICES, unlike the itemize card above, which is a cost
            // basis; the cost box beside each price is what keeps the profit figures
            // honest once one is sold.
            $po_ups_existing = ( function_exists( 'paintops_estimate_upsells' ) && isset( $getEditId ) && (int) $getEditId > 0 ? paintops_estimate_upsells( (int) $getEditId ) : [] );
            $po_ups_max = ( function_exists( 'paintops_estimate_upsell_max' ) ? paintops_estimate_upsell_max() : 6 );
            // Always one blank row to type into, and never more rows than the cap.
            $po_ups_rows = $po_ups_existing;
            if ( count( $po_ups_rows ) < $po_ups_max ) {
                $po_ups_rows[] = [
                    'id'          => 0,
                    'title'       => '',
                    'description' => '',
                    'price'       => '',
                    'cost'        => '',
                    'accepted'    => 0,
                ];
            }
            $po_ups_sym = paintops_currency_symbol();
            // AN ACCORDION (Mike 2026-09-20). Most quotes have no add-ons, and the
            // section was three fields, a paragraph and two buttons sitting open at the
            // foot of every quote whether or not anyone ever used it.
            //
            // OPEN WHEN THERE IS SOMETHING IN IT, and that test is the whole point: a
            // folded section that is hiding real add-ons is worse than no folding, and
            // an accepted add-on is money the customer has already agreed to. So any
            // saved row opens it. $po_ups_rows always holds at least one blank row (see
            // the seed above), so "has content" means a row with a title, not a row.
            $po_ups_has_content = false;
            foreach ( $po_ups_rows as $po_ups_probe ) {
                if ( trim( (string) ($po_ups_probe['title'] ?? '') ) !== '' || (int) ($po_ups_probe['accepted'] ?? 0) === 1 ) {
                    $po_ups_has_content = true;
                    break;
                }
            }
            $po_ups_count = 0;
            foreach ( $po_ups_rows as $po_ups_probe ) {
                if ( trim( (string) ($po_ups_probe['title'] ?? '') ) !== '' ) {
                    $po_ups_count++;
                }
            }
            ?>
<details class="po-quote-upsells po-ups-acc"<?php 
            echo ( $po_ups_has_content ? ' open' : '' );
            ?>>
  <summary class="po-ups-summary">
    <span class="po-ups-twisty" aria-hidden="true"></span>
    <span class="po-ups-head">Optional add-ons <span>(shown to the customer as tick boxes when they accept)</span></span>
    <?php 
            if ( $po_ups_count > 0 ) {
                ?>
    <span class="po-ups-count"><?php 
                echo esc_html( (string) $po_ups_count );
                ?></span>
    <?php 
            }
            ?>
  </summary>
  <div class="po-ups-body">
  <p class="po-quote-note" style="margin:2px 0 10px;">Use these for work the customer has not committed to. Quote the living room and kitchen above, then offer the bedrooms here. Nothing is added to the total unless they tick it.</p>
  <div id="po-ups-list">
  <?php 
            foreach ( $po_ups_rows as $po_ups_i => $po_ups_row ) {
                ?>
    <?php 
                $po_ups_locked = (int) ($po_ups_row['accepted'] ?? 0) === 1;
                ?>
    <div class="po-ups-row<?php 
                echo ( $po_ups_locked ? ' is-accepted' : '' );
                ?>">
      <div class="po-ups-main">
        <input type="text" name="upsell_title[]" maxlength="190" placeholder="Add-on title, e.g. Master bedroom" value="<?php 
                echo esc_attr( (string) $po_ups_row['title'] );
                ?>"<?php 
                echo ( $po_ups_locked ? ' readonly' : '' );
                ?>>
        <textarea name="upsell_desc[]" rows="2" placeholder="What it covers (optional)"<?php 
                echo ( $po_ups_locked ? ' readonly' : '' );
                ?>><?php 
                echo esc_textarea( (string) ($po_ups_row['description'] ?? '') );
                ?></textarea>
      </div>
      <div class="po-ups-money">
        <label>Price <span><?php 
                echo esc_html( $po_ups_sym );
                ?></span>
          <input type="number" step="1" min="0" max="500000" inputmode="numeric" class="po-ups-price" name="upsell_price[]" value="<?php 
                echo esc_attr( (string) $po_ups_row['price'] );
                ?>"<?php 
                echo ( $po_ups_locked ? ' readonly' : '' );
                ?>>
        </label>
        <label>Your cost <span><?php 
                echo esc_html( $po_ups_sym );
                ?></span>
          <input type="number" step="1" min="0" max="500000" inputmode="numeric" class="po-ups-cost" name="upsell_cost[]" value="<?php 
                echo esc_attr( (string) $po_ups_row['cost'] );
                ?>"<?php 
                echo ( $po_ups_locked ? ' readonly' : '' );
                ?>>
        </label>
        <?php 
                if ( $po_ups_locked ) {
                    ?>
          <span class="po-ups-locked-tag">Accepted</span>
        <?php 
                } else {
                    ?>
          <button type="button" class="button po-ups-remove">Remove</button>
        <?php 
                }
                ?>
      </div>
    </div>
  <?php 
            }
            ?>
  </div>
  <p><button type="button" class="button" id="po-ups-add">+ Add another option</button></p>
  <p class="po-quote-note" style="margin:0;">"Your cost" is what the add-on costs you to do, the same basis as the cost lines above. It is never shown to the customer; it is what keeps profit right if they buy it. An accepted add-on is locked here so a later edit cannot reprice something already signed for.</p>
  </div>
</details>
<?php 
            // Cost prefill and the repeatable row live in one small script, enqueued
            // through the styles/scripts API like the rest of this page's JS.
            paintops_enqueue_script( 'estimates-upsells', 'var paintopsUpsellMax = ' . (int) $po_ups_max . ";\n" . 'var paintopsUpsellMarkup = ' . (float) $quoteMarkupPercent . ";\n" . 'var paintopsUpsellSymbol = ' . wp_json_encode( $po_ups_sym ) . ';' );
            ?>

    <?php 
            echo wp_kses( $formAction, paintops_kses_allowed_html(), paintops_kses_protocols() );
            ?>
    <input type="hidden" name="jobID" value="<?php 
            echo (int) $getJobID;
            ?>">
    <?php 
            // The binding-price warning, next to the button that does the
            // binding. It is the last thing read before saving instead of the
            // first thing read on arrival.
            ?>
    <p class="po-quote-note po-quote-note-save"><?php 
            echo esc_html( $paintops_binding_note );
            ?></p>
    <div class="paintops-sticky-save">
        <button type="submit" class="button button-primary"><?php 
            echo esc_html( ( $submitName === 'Add Quote or Bid' ? 'Save ' . $recordWord : $submitName ) );
            ?></button>
    </div>
  </form>
</div>
</div>
<?php 
        } elseif ( $getAction == 'send' ) {
            $getEstId = intval( $_GET['getEstId'] ?? 0 );
            $results = $wpdb->get_results( $wpdb->prepare(
                "SELECT e.estID as d_estID, e.jobID as d_jobID, j.isBid, j.jobCat, j.custEmail, j.custServiceAddress, j.id as d_id, j.custFirst, j.jobTitle, j.quote_label FROM %i j, %i e WHERE e.estID = %d AND e.jobID=j.id LIMIT 1",
                paintops_table( 'jobs' ),
                paintops_table( 'estimates' ),
                $getEstId
            ) );
            if ( !$results ) {
                // A stale or hand-typed id used to fall through into the form with every
                // job field undefined (five PHP warnings) and a misleading "no email
                // address on file" notice. Say what happened instead.
                echo '<div class="notice notice-error"><p>That quote could not be found. It may have been deleted or replaced. <a href="' . esc_url( paintops_admin_url( [
                    'estimates' => 1,
                ] ) ) . '">Back to quotes</a></p></div>';
                return;
            }
            foreach ( $results as $row ) {
                foreach ( $row as $field => $value ) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- keys are column names of a plugin-owned table row, a fixed schema list, so no global (incl. $wpdb) can be overwritten.
                    ${$field} = $value;
                    // creates $custFirst, $custLast, etc.
                }
            }
            $current_user = wp_get_current_user();
            $first_name = $current_user->first_name;
            $last_name = $current_user->last_name;
            $jobCatN1 = paintops_get_category_details( $jobCat, 3 );
            // Quote / Estimate / Bid, for the heading, the pre-filled subject line,
            // and the accept wording in the message body (Mike 2026-07-22: a
            // contractor sending an Estimate shouldn't email "Quote For ...").
            $sendDocWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($isBid ?? 0), (string) ($quote_label ?? 'quote') ) : 'Quote' );
            $sendDocWordLower = strtolower( $sendDocWord );
            // The category email phrase is often just a noun phrase ("commercial
            // painting"), which made the opener read "Here is your commercial
            // painting for the work at ..." (Mike 2026-07-22). When the phrase does
            // not already name the document, append the record word so it reads
            // "your commercial painting estimate". A phrase the owner wrote WITH
            // quote/estimate/bid in it is left exactly as configured.
            if ( stripos( $jobCatN1, 'quote' ) === false && stripos( $jobCatN1, 'estimate' ) === false && stripos( $jobCatN1, 'bid' ) === false ) {
                $jobCatN1 = trim( $jobCatN1 . ' ' . $sendDocWordLower );
            }
            if ( !isset( $_POST['send_email'] ) ) {
                $send_email_nonce_field = paintops_nonce_field(
                    'paintops_send_quote_email',
                    'paintops_send_quote_email_nonce',
                    true,
                    false
                );
                $company = paintops_company_profile();
                $companyWebsiteHost = preg_replace( '#^https?://#', '', rtrim( $company['website'], '/' ) );
                // Give the customer a link to view and accept the quote online
                // (and pay a deposit by card, for jobs set up that way) if we can
                // generate one; otherwise fall back to the original email-reply
                // acceptance, so this never blocks sending a quote.
                $quote_link = ( function_exists( 'paintops_customer_quote_url' ) ? paintops_customer_quote_url( (int) $getEstId ) : '' );
                // The total and the valid-until date in the email itself, and a
                // re-send after acceptance says "view", not "accept" (audit
                // 2026-10-13: the email never stated the amount, and a customer whose
                // deposit was paid was still told to accept).
                global $wpdb;
                $po_send_est = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE estID = %d LIMIT 1", paintops_table( 'estimates' ), (int) $getEstId ) );
                $po_send_total = ( $po_send_est ? (( function_exists( 'paintops_currency_symbol' ) ? paintops_currency_symbol() : '$' )) . number_format( (float) $po_send_est->estTotal, 2 ) : '' );
                if ( $po_send_est && function_exists( 'paintops_quote_total_is_zero' ) && paintops_quote_total_is_zero( $po_send_est->estTotal ) ) {
                    $zw = ( isset( $sendDocWord ) ? (string) $sendDocWord : 'Quote' );
                    echo '<div class="notice notice-error"><p>' . esc_html( paintops_zero_total_block_message( $zw ) ) . '</p></div>';
                    $job_back = (int) ($getJobID ?? $results[0]->d_jobID ?? 0);
                    if ( $job_back > 0 ) {
                        echo '<p><a class="paintops-btn paintops-btn-primary" href="' . esc_url( paintops_admin_url( [
                            'viewEid' => $job_back,
                        ] ) ) . '">Back to the job</a></p>';
                    }
                    return;
                }
                $po_send_done = $po_send_est && (int) $po_send_est->accepted === 1;
                $po_send_valid = ( $po_send_est && function_exists( 'paintops_quote_validity_line' ) ? paintops_quote_validity_line( $po_send_est, $sendDocWordLower ) : '' );
                $po_send_amount_line = ( $po_send_total !== '' ? "The total comes to {$po_send_total}." . (( $po_send_valid !== '' ? ' ' . $po_send_valid : '' )) . "\n\n" : '' );
                if ( $quote_link !== '' && $po_send_done ) {
                    $accept_instructions = "You have already accepted this {$sendDocWordLower}; here is your copy to keep:\n\t{$quote_link}";
                } elseif ( $quote_link !== '' ) {
                    // No "or just reply to this email" alternative here (Mike
                    // 2026-07-22): the link IS the acceptance flow (view + sign
                    // online), and offering an email-reply shortcut alongside it
                    // undercuts getting a signed record. The reply fallback below
                    // stays for the no-link case, where it's the only path.
                    $accept_instructions = "To move forward, view and accept your {$sendDocWordLower} here:\n\t{$quote_link}";
                } else {
                    $accept_instructions = "To move forward, simply reply with \"I accept this {$sendDocWordLower}\" and we'll get you on the schedule.";
                }
                // Plain-text email body (concatenation, no heredoc, per wp.org review
                // guidance).
                // Signature from the parts that actually exist (2026-08-31): with no
                // user name and no company profile yet, the old fixed lines produced
                // a bare "Best regards," followed by blanks in every email sent
                // before setup was finished. Fall back to the display name and the
                // site title so the email always signs off as somebody.
                $paintops_sender_name = trim( "{$first_name} {$last_name}" );
                if ( $paintops_sender_name === '' ) {
                    $paintops_sender_name = (string) $current_user->display_name;
                }
                $paintops_company_display = trim( (string) ($company['name'] ?? '') );
                if ( $paintops_company_display === '' ) {
                    $paintops_company_display = (string) get_bloginfo( 'name' );
                }
                $paintops_signature_lines = [];
                foreach ( [
                    $paintops_sender_name,
                    $paintops_company_display,
                    trim( (string) ($company['phone'] ?? '') ),
                    trim( (string) ($company['email'] ?? '') ),
                    trim( (string) $companyWebsiteHost )
                ] as $paintops_sig_line ) {
                    if ( $paintops_sig_line !== '' ) {
                        $paintops_signature_lines[] = $paintops_sig_line;
                    }
                }
                $paintops_email_intro = ( function_exists( 'paintops_quote_email_intro' ) ? paintops_quote_email_intro( $sendDocWordLower, (string) ($custServiceAddress ?? ''), (string) ($jobTitle ?? '') ) : 'Here is your ' . $sendDocWordLower . '.' );
                $message = "Hi {$custFirst},\n\n" . $paintops_email_intro . "\n\n" . $po_send_amount_line . "If you have any questions, feel free to reach out. I'm happy to help.\n\n" . "{$accept_instructions}\n\n" . "Best regards,\n\n" . implode( "\n", $paintops_signature_lines );
                $message = stripslashes( $message );
                // Opt-in credit line at the very bottom of the email (plain text;
                // shown only when the admin enabled it, see paintops_show_powered_by()).
                if ( function_exists( 'paintops_powered_by_footer_text' ) ) {
                    $paintops_pb = paintops_powered_by_footer_text();
                    if ( $paintops_pb !== '' ) {
                        $message .= "\n\n" . $paintops_pb;
                    }
                }
                // Pre-escaped versions for the two form-field values interpolated
                // directly into the raw HTML string below (value="..." attributes).
                $jobTitleAttr = esc_attr( $jobTitle );
                $custEmailAttr = esc_attr( $custEmail );
                $paintops_email_subject = ( function_exists( 'paintops_quote_email_subject' ) ? paintops_quote_email_subject( $sendDocWord, (object) [
                    'jobTitle'           => $jobTitle,
                    'custFirst'          => $custFirst ?? '',
                    'custLast'           => $custLast ?? '',
                    'custServiceAddress' => $custServiceAddress ?? '',
                ], $company ?? null ) : (( trim( (string) $jobTitle ) !== '' ? $sendDocWord . ' For ' . $jobTitle : 'Your ' . strtolower( (string) $sendDocWord ) )) );
                $paintops_email_subject_attr = esc_attr( $paintops_email_subject );
                $po_tpl_html = "<div class=\"paintops-email-quote-box\">\n\t<h2>Email This {$sendDocWord}</h2>" . (( empty( $custEmail ) ? "<div class=\"notice notice-warning\"><p>No email address is on file for this customer. The To field below is blank. Enter one here to send just this once, or add it to the job/customer record so it's there next time.</p></div>" : "" )) . "\n\t<form method=\"post\" enctype=\"multipart/form-data\">\n\t{$send_email_nonce_field}\n\t<p>\n\t\t<label for=\"to\">To</label>\n\t\t<input type=\"email\" id=\"to\" name=\"to\" value=\"{$custEmailAttr}\" required>\n\t</p>\n\t<p>\n\t\t<label for=\"subject\">Subject</label>\n\t\t<input type=\"text\" id=\"subject\" name=\"subject\" value=\"{$paintops_email_subject_attr}\" required>\n\t</p>\n\t<p>\n\t\t<label for=\"message\">Message</label>\n\t\t<textarea id=\"message\" name=\"message\" rows=\"15\" required>" . htmlspecialchars( $message, ENT_NOQUOTES, 'UTF-8' ) . "</textarea>\n\t</p>\n\t<p>\n\t\t<label for=\"attachment\">Attach a file (optional)</label>" . (( $quote_link !== '' ? "<span style=\"color:#777;font-size:13px;display:block;margin-bottom:6px;\">Not required. The message above already includes a secure link to view and accept the current {$sendDocWordLower} online. Only attach a file if you want to send something extra (e.g. a signed contract or photos).</span>" : '' )) . "\n\t\t<input type=\"file\" id=\"attachment\" name=\"attachment\">\n\t</p>" . paintops_document_checklist_field() . "\n\t<p>\n\t\t<button type=\"submit\" name=\"send_email\" class=\"button button-primary\">Send Email</button>\n\t</p>\n\t</form>\n\t</div>";
                echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
            }
            if ( isset( $_POST['send_email'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_send_quote_email_nonce'] ?? '' ) ), 'paintops_send_quote_email' ) && paintops_user_can_manage() ) {
                $to = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) );
                $subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
                $message = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
                $attachments = [];
                // The To field is blank whenever the customer has no email on
                // file (see the notice above the form), the <input required>
                // stops that in a normal browser, but a blank/malformed address
                // could still reach here (autofill quirks, the field cleared
                // after the page loaded, etc.), and wp_mail() with an empty
                // recipient fails in ways that aren't always obvious from the
                // "Failed to send" message alone. Catch it explicitly instead.
                if ( !is_email( $to ) ) {
                    echo '<div class="notice notice-error"><p>No valid email address was entered, so nothing was sent. Enter one in the To field above and try again.</p></div>';
                    return;
                }
                $paintops_send_total = 0.0;
                if ( !empty( $results[0]->d_estID ) || !empty( $getEstId ) ) {
                    $paintops_send_row = $wpdb->get_row( $wpdb->prepare( "SELECT estTotal FROM %i WHERE estID = %d LIMIT 1", paintops_table( 'estimates' ), (int) (( $getEstId ?: $results[0]->d_estID ?? 0 )) ) );
                    $paintops_send_total = ( $paintops_send_row ? (float) $paintops_send_row->estTotal : 0.0 );
                }
                if ( function_exists( 'paintops_quote_total_is_zero' ) && paintops_quote_total_is_zero( $paintops_send_total ) ) {
                    $zw = ( isset( $sendDocWord ) ? (string) $sendDocWord : 'Quote' );
                    echo '<div class="notice notice-error"><p>' . esc_html( paintops_zero_total_block_message( $zw ) ) . '</p></div>';
                    return;
                }
                if ( function_exists( 'paintops_company_name_is_missing' ) && paintops_company_name_is_missing( $company ?? null ) && empty( $_POST['paintops_send_without_business_name'] ) ) {
                    $warn = '<div class="notice notice-warning"><p>' . esc_html( paintops_business_name_send_warning() ) . '</p></div>';
                    $warn .= '<form method="post">';
                    $warn .= ( function_exists( 'paintops_hidden_post_fields' ) ? paintops_hidden_post_fields( wp_unslash( $_POST ) ) : '' );
                    $warn .= '<input type="hidden" name="paintops_send_without_business_name" value="1">';
                    $warn .= paintops_nonce_field(
                        'paintops_send_quote_email',
                        'paintops_send_quote_email_nonce',
                        true,
                        false
                    );
                    $warn .= '<p><button type="submit" name="send_email" class="button button-primary">Send anyway</button></p></form>';
                    echo wp_kses( $warn, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    return;
                }
                // The one-off attachment lands in the public uploads folder only so
                // wp_mail() can read it; it is deleted again right after the send,
                // sent or not, so a customer's file never stays at a public URL
                // (1.2.090 audit). Reusable Documents below are left alone.
                $po_one_off_attachment = '';
                if ( !empty( $_FILES['attachment']['tmp_name'] ) ) {
                    // The app page is front end, where wp-admin/includes/file.php
                    // (wp_handle_upload) is not loaded, and wp_handle_upload() takes
                    // its file array by reference, so it gets a variable.
                    if ( !function_exists( 'wp_handle_upload' ) ) {
                        require_once ABSPATH . 'wp-admin/includes/file.php';
                    }
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the whole FILES entry is sanitized field-by-field by paintops_sanitize_upload() before wp_handle_upload() validates it
                    $po_quote_file = paintops_sanitize_upload( $_FILES['attachment'] );
                    $upload = wp_handle_upload( $po_quote_file, [
                        'test_form' => false,
                    ] );
                    if ( !isset( $upload['error'] ) ) {
                        $attachments[] = $upload['file'];
                        $po_one_off_attachment = (string) $upload['file'];
                    }
                }
                // Reusable Documents, standing paperwork (insurance cert,
                // contract terms, etc.) the sender checked off above.
                $selected_docs = $_POST['send_doc_ids'] ?? [];
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- array is iterated below and each element is individually sanitized or cast where consumed
                if ( !empty( $selected_docs ) && function_exists( 'paintops_documents_library' ) ) {
                    $doc_library = paintops_documents_library();
                    foreach ( $selected_docs as $doc_id ) {
                        $doc_id = (int) $doc_id;
                        if ( !empty( $doc_library[$doc_id]['file'] ) && file_exists( $doc_library[$doc_id]['file'] ) ) {
                            $attachments[] = $doc_library[$doc_id]['file'];
                        }
                    }
                }
                $email_sent = wp_mail(
                    $to,
                    $subject,
                    $message,
                    paintops_mail_headers(),
                    $attachments
                );
                if ( $po_one_off_attachment !== '' && is_file( $po_one_off_attachment ) ) {
                    wp_delete_file( $po_one_off_attachment );
                }
                if ( $email_sent ) {
                    $paintops_who = trim( (string) ($custFirst ?? '') );
                    if ( $paintops_who === '' ) {
                        $paintops_who = $to;
                    }
                    $paintops_when = ( function_exists( 'wp_date' ) ? wp_date( 'M j \\a\\t g:i a' ) : date( 'M j \\a\\t g:i a' ) );
                    $paintops_doc = ( isset( $sendDocWord ) ? (string) $sendDocWord : 'Quote' );
                    $paintops_sent_box = '<div class="notice notice-success paintops-quote-sent"><p>' . esc_html( $paintops_doc ) . ' sent to ' . esc_html( $paintops_who ) . ' on ' . esc_html( $paintops_when ) . '.</p>';
                    $paintops_sent_box .= '<p>We handed it to your email service. We cannot tell if it arrived. If they do not see it in a day, ask them to check their spam folder.</p>';
                    $job_back = ( !empty( $results[0]->d_jobID ) ? (int) $results[0]->d_jobID : (int) ($getJobID ?? 0) );
                    $paintops_sent_box .= '<p>';
                    if ( $job_back > 0 ) {
                        $paintops_sent_box .= '<a class="paintops-btn paintops-btn-primary" href="' . esc_url( paintops_admin_url( [
                            'viewEid' => $job_back,
                        ] ) ) . '">Back to the job</a> ';
                    }
                    $paintops_sent_box .= '<a class="paintops-btn paintops-btn-secondary" href="' . esc_url( paintops_admin_url( [
                        'estimates' => 1,
                        'csaction'  => 'send',
                        'getEstId'  => (int) $getEstId,
                    ] ) ) . '">Send to someone else</a></p></div>';
                    echo wp_kses( $paintops_sent_box, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    // Communications log (2026-07-21): record the send so the job
                    // page can show "Quote emailed on <date>".
                    if ( function_exists( 'paintops_log_communication' ) ) {
                        paintops_log_communication( [
                            'job_id'      => ( $results ? (int) $results[0]->d_jobID : 0 ),
                            'estimate_id' => intval( $_GET['getEstId'] ?? 0 ),
                            'comm_type'   => 'quote_email',
                            'recipient'   => $to,
                            'subject'     => $subject,
                        ] );
                    }
                    // === Append to IMAP "Sent" folder ===
                    // Opt-in convenience: runs ONLY when all three MAILBOX_IMAP_*
                    // constants are defined in wp-config.php AND the imap extension
                    // exists. Previously only function_exists was checked, so on an
                    // ordinary site every quote email attempted imap_open(null,
                    // null, null): a guaranteed failed login, a PHP 8.1+ null
                    // deprecation, and a scary "failed to connect" notice for a
                    // feature the site never configured (wp.org review 2026-07-20).
                    // Sites without the constants skip all of this silently.
                    if ( function_exists( 'imap_open' ) && defined( 'MAILBOX_IMAP_HOST' ) && defined( 'MAILBOX_IMAP_USER' ) && defined( 'MAILBOX_IMAP_PASS' ) ) {
                        $imap_host = MAILBOX_IMAP_HOST;
                        $imap_user = MAILBOX_IMAP_USER;
                        $imap_pass = MAILBOX_IMAP_PASS;
                        $sent_folder = '.Sent';
                        // May also be 'Sent Items' or 'INBOX.Sent'
                        $headers = "From: PaintClarity <" . get_option( 'admin_email' ) . ">\r\n";
                        $headers .= "To: {$to}\r\n";
                        $headers .= "Subject: {$subject}\r\n";
                        $headers .= "Date: " . date( "r" ) . "\r\n";
                        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
                        $headers .= "\r\n";
                        $full_email = $headers . $message;
                        $imap_stream = @imap_open( $imap_host, $imap_user, $imap_pass );
                        if ( $imap_stream ) {
                            $append_result = imap_append(
                                $imap_stream,
                                $imap_host . $sent_folder,
                                $full_email,
                                "\\Seen"
                            );
                            imap_close( $imap_stream );
                            if ( !$append_result ) {
                                echo "<div class=\"notice notice-warning\"><p>Email sent, but could not save to Sent folder: " . esc_html( (string) imap_last_error() ) . "</p></div>";
                            }
                        } else {
                            echo "<div class=\"notice notice-warning\"><p>Email sent, but failed to connect to IMAP: " . esc_html( (string) imap_last_error() ) . "</p></div>";
                        }
                    }
                } else {
                    // A failed wp_mail used to dead-end the whole flow with one bare
                    // line (2026-08-31 walkthrough). Cheap hosts often ship with no
                    // working mail service, so hand the owner the customer link to
                    // send themselves and say what to fix.
                    $paintops_fail_est_id = absint( wp_unslash( $_GET['getEstId'] ?? 0 ) );
                    $paintops_fail_link = ( $paintops_fail_est_id > 0 && function_exists( 'paintops_customer_quote_url' ) ? paintops_customer_quote_url( $paintops_fail_est_id ) : '' );
                    echo "<div class=\"notice notice-error\"><p><strong>The email to " . esc_html( $to ) . " could not be sent.</strong> This usually means the site's hosting has no mail service configured; an SMTP plugin normally fixes it.</p>";
                    if ( $paintops_fail_link !== '' ) {
                        echo "<p>The customer link still works. Copy it and text or email it yourself:</p>";
                        echo "<p><input type=\"text\" readonly value=\"" . esc_attr( $paintops_fail_link ) . "\" style=\"width:100%;max-width:560px;\"></p>";
                    }
                    echo "<p>You can also use the Text " . esc_html( $sendDocWord ) . " option from the " . esc_html( $sendDocWordLower ) . " page.</p></div>";
                }
            }
        } elseif ( isset( $_GET['viewID'] ) ) {
            $viewID = intval( $_GET['viewID'] );
            $d_jobCat = 0;
            $d_jobID = 0;
            $results = $wpdb->get_results( $wpdb->prepare( "SELECT jobID, viewed_at, view_count, createdOn, accepted, accepted_date, accepted_name, accepted_at, accepted_ip, accepted_by, accepted_how, declined_date, declined_reason FROM %i WHERE estID = %d LIMIT 1", paintops_table( 'estimates' ), $viewID ) );
            $quoteExtraNotes = '';
            $d_viewedAt = null;
            $d_viewCount = 0;
            $d_createdOn = null;
            $d_accepted = 0;
            $d_acceptedDate = null;
            $d_acceptedName = '';
            $d_acceptedAt = null;
            $d_acceptedIp = '';
            $d_acceptedBy = 0;
            $d_acceptedHow = '';
            $d_declinedDate = null;
            $d_declinedReason = '';
            if ( $results ) {
                foreach ( $results as $row ) {
                    $d_jobID = $row->jobID;
                    $d_viewedAt = $row->viewed_at;
                    $d_viewCount = (int) $row->view_count;
                    $d_createdOn = $row->createdOn;
                    $d_accepted = (int) $row->accepted;
                    $d_acceptedDate = $row->accepted_date ?? null;
                    $d_acceptedName = (string) ($row->accepted_name ?? '');
                    $d_acceptedAt = $row->accepted_at ?? null;
                    $d_acceptedIp = (string) ($row->accepted_ip ?? '');
                    $d_acceptedBy = (int) ($row->accepted_by ?? 0);
                    $d_acceptedHow = (string) ($row->accepted_how ?? '');
                    $d_declinedDate = $row->declined_date ?? null;
                    $d_declinedReason = (string) ($row->declined_reason ?? '');
                }
                $d_custPhone = '';
                $d_custFirst = '';
                $d_custEmail = '';
                if ( !empty( $d_jobID ) ) {
                    $d_job_row = $wpdb->get_row( $wpdb->prepare( "SELECT jobCat, jobType, isBid, custPhone, custFirst, custLast, custEmail, quote_label FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $d_jobID ) );
                    if ( $d_job_row ) {
                        $d_jobCat = (int) $d_job_row->jobCat;
                        $d_custPhone = (string) $d_job_row->custPhone;
                        $d_custFirst = (string) $d_job_row->custFirst;
                        $d_custLast = (string) ($d_job_row->custLast ?? '');
                        $d_custEmail = (string) $d_job_row->custEmail;
                        $d_quoteLabel = (string) ($d_job_row->quote_label ?? 'quote');
                        // The JOB's isBid, not the estimate row's snapshot: isBid is a
                        // job-level fact, and a record switched Bid -> Estimate was
                        // still showing "Email Bid"/"Text Bid" from the stale snapshot
                        // on its existing documents (Mike 2026-07-22).
                        $d_isBid = (int) ($d_job_row->isBid ?? 0);
                        $d_jobType = (int) ($d_job_row->jobType ?? 1);
                    }
                }
                // RECORD ACCEPTANCE BY HAND (audit 2026-10-26 P1-1, decision 1b). The
                // customer said yes on the phone, in person, on paper or by email, and
                // the office records it here: a deliberate form with its own
                // confirmation, never the customer's page (which refuses a staff
                // post). It writes the same acceptance the online path writes (the
                // name as given, the moment, the won flag, any add-on the customer
                // asked for) plus WHO recorded it and HOW, so the badge and the
                // history say "recorded by the office", and it claims no signature:
                // accepted_ip stays empty and no "we have your signed quote" email
                // goes out. The quote screen's own once token and nonce guard it.
                $po_ra_hows = [
                    'phone'     => 'by phone',
                    'in_person' => 'in person',
                    'paper'     => 'on paper',
                    'email'     => 'by email',
                ];
                $po_record_accept_error = '';
                $po_ra_docword = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($d_isBid ?? 0), (string) ($d_quoteLabel ?? 'quote') ) : 'Quote' );
                if ( $paintops_estimates_is_staff && isset( $_POST['paintops_record_acceptance'] ) && !empty( $d_jobID ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['paintops_record_acceptance_nonce'] ?? '' ) ), 'paintops_record_acceptance_' . (int) $viewID ) && (!function_exists( 'paintops_once_check' ) || paintops_once_check()) ) {
                    $po_ra_name = sanitize_text_field( wp_unslash( $_POST['po_acc_name'] ?? '' ) );
                    $po_ra_how = sanitize_key( wp_unslash( $_POST['po_acc_how'] ?? '' ) );
                    if ( !isset( $po_ra_hows[$po_ra_how] ) ) {
                        $po_ra_how = 'phone';
                    }
                    if ( $d_accepted === 1 ) {
                        $po_record_accept_error = 'This ' . strtolower( $po_ra_docword ) . ' is already accepted.';
                    } elseif ( $po_ra_name === '' ) {
                        $po_record_accept_error = 'Type the customer\'s name as they gave it.';
                    } else {
                        $po_ra_now = current_time( 'mysql' );
                        $wpdb->update(
                            paintops_table( 'estimates' ),
                            [
                                'accepted'        => 1,
                                'accepted_date'   => current_time( 'Y-m-d' ),
                                'accepted_name'   => $po_ra_name,
                                'accepted_at'     => $po_ra_now,
                                'accepted_ip'     => '',
                                'accepted_by'     => get_current_user_id(),
                                'accepted_how'    => $po_ra_how,
                                'declined_date'   => null,
                                'declined_reason' => null,
                            ],
                            [
                                'estID' => (int) $viewID,
                            ],
                            [
                                '%d',
                                '%s',
                                '%s',
                                '%s',
                                '%s',
                                '%d',
                                '%s',
                                '%s',
                                '%s'
                            ],
                            ['%d']
                        );
                        // Any add-on the customer asked for folds in the way a ticked
                        // box on their page does; prices come from the database.
                        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the record-acceptance nonce was verified above
                        $po_ra_chosen = ( isset( $_POST['paintops_upsell'] ) && is_array( $_POST['paintops_upsell'] ) ? array_values( array_filter( array_map( 'intval', (array) wp_unslash( $_POST['paintops_upsell'] ) ) ) ) : [] );
                        if ( $po_ra_chosen && function_exists( 'paintops_accept_estimate_upsells' ) ) {
                            paintops_accept_estimate_upsells( (int) $viewID, $po_ra_chosen, ( function_exists( 'paintops_job_tax_rate' ) ? paintops_job_tax_rate( (int) $d_jobID ) : 0.0 ) );
                        }
                        // Acceptance = won, as on every other path.
                        $wpdb->update(
                            paintops_table( 'jobs' ),
                            [
                                'jobType'    => 2,
                                'not_won'    => 0,
                                'updated_on' => paintops_db_now(),
                            ],
                            [
                                'id' => (int) $d_jobID,
                            ],
                            ['%d', '%d', '%s'],
                            ['%d']
                        );
                        $po_ra_staff = wp_get_current_user();
                        $po_ra_staff_name = (string) ($po_ra_staff->display_name ?? '');
                        if ( function_exists( 'paintops_log_communication' ) ) {
                            paintops_log_communication( [
                                'job_id'      => (int) $d_jobID,
                                'estimate_id' => (int) $viewID,
                                'comm_type'   => 'quote_accepted',
                                'recipient'   => (string) $d_custEmail,
                                'subject'     => 'Recorded by the office (' . $po_ra_staff_name . '): accepted ' . $po_ra_hows[$po_ra_how] . ' as ' . $po_ra_name,
                            ] );
                        }
                        $po_ra_banner = wp_kses( '<div class="paintops-notice is-success">Acceptance recorded: ' . esc_html( $po_ra_name ) . ', ' . esc_html( $po_ra_hows[$po_ra_how] ) . '. The job is marked won and the customer\'s link now shows the ' . esc_html( strtolower( $po_ra_docword ) ) . ' as accepted. Nothing was emailed.</div>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                        if ( !function_exists( 'paintops_save_and_go' ) || !paintops_save_and_go( [
                            'estimates' => 1,
                            'viewID'    => (int) $viewID,
                        ], $po_ra_banner ) ) {
                            echo wp_kses( $po_ra_banner, paintops_kses_allowed_html(), paintops_kses_protocols() );
                            // theme-chrome mode: headers already sent
                            $d_accepted = 1;
                            $d_acceptedName = $po_ra_name;
                            $d_acceptedAt = $po_ra_now;
                            $d_acceptedBy = get_current_user_id();
                            $d_acceptedHow = $po_ra_how;
                        }
                    }
                }
                // Category-specific "Quote note" used to be injected here, but that
                // field was removed in favor of Situational Clauses (PaintClarity >
                // Business > Exclusions Library), same idea, a reusable
                // reminder that can default on, but editable per quote instead of
                // silently fixed. $quoteExtraNotes stays declared (see above) so the
                // "What's Next?" paragraph below still works with nothing prepended.
            }
            // Quote-view action menu pieces, built here (where the customer/quote
            // vars are in scope) and echoed as one toolbar right above the white
            // quote sheet further down, so the layout mirrors the Job View page.
            // Initialized empty so the toolbar echo is always safe even if $d_jobID
            // turns out empty.
            // What this document is called on every action label below,
            // Quote / Estimate / Bid (see paintops_quote_doc_word()).
            $d_docWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) ($d_isBid ?? 0), (string) ($d_quoteLabel ?? 'quote') ) : 'Quote' );
            $d_docWordLower = strtolower( $d_docWord );
            $emailQuoteLink = '';
            $textQuoteLink = '';
            $moreItemsHtml = '';
            $statusBadgesHtml = '';
            $quoteMoreId = 'pv-more-actions-quote-' . (int) $viewID;
            if ( !empty( $d_jobID ) ) {
                // Optional "click-to-text" link: opens the office staff's own phone/
                // desktop messaging app with the customer's number and quote link
                // pre-filled, for the occasional customer who asks for a text instead
                // of an email. No SMS provider/account needed, staff still hits
                // send themselves, from their own number. Only shown when a phone
                // number is on file. Promoted next to Email Quote (was buried in
                // More) since it's used just as often.
                if ( !empty( $d_custPhone ) && function_exists( 'paintops_customer_quote_url' ) ) {
                    $smsQuoteUrl = paintops_customer_quote_url( (int) $viewID );
                    if ( $smsQuoteUrl !== '' ) {
                        $smsPhone = preg_replace( '/[^0-9+]/', '', $d_custPhone );
                        $smsFirst = ( $d_custFirst !== '' ? $d_custFirst : 'there' );
                        $smsBody = rawurlencode( "Hi {$smsFirst}, here's your {$d_docWordLower}: {$smsQuoteUrl}" );
                        // "?&body=" (rather than plain "?body=" or ";body=") is the
                        // widely-used pattern that opens correctly pre-filled on both
                        // current iOS and Android messaging apps.
                        $smsHref = 'sms:' . $smsPhone . '?&body=' . $smsBody;
                        // Class + data attrs feed the tap logger below (Mike
                        // 2026-07-23), see paintops_ajax_log_quote_text in
                        // paintops.php for why a tap is what gets logged.
                        $textQuoteLink = '<a href="' . esc_attr( $smsHref ) . '" class="paintops-text-quote-log" data-po-job="' . (int) $d_jobID . '" data-po-est="' . (int) $viewID . '" data-po-doc="' . esc_attr( $d_docWordLower ) . '" data-po-phone="' . esc_attr( $smsPhone ) . '"><span class="dashicons dashicons-format-chat" aria-hidden="true"></span>Text ' . esc_html( $d_docWord ) . '</a>';
                    }
                }
                // Follow-Up actions, a one-click nudge for a quote that's gone
                // quiet, using the editable template from PaintClarity > Business >
                // Follow-Up Templates. The text version reuses the exact same
                // sms: deep-link pattern as "Text Quote" above (opens staff's own
                // messaging app, pre-filled, no SMS provider involved). Both
                // Send Follow-Up Email and Text Follow-Up only show once the quote
                // has had a day to be read on its own and hasn't been accepted yet,
                // following up sooner than that just feels pushy, whichever channel
                // it's sent through.
                // Follow-Up actions live in the "More Actions" panel (built as list
                // items with icons, exactly like the Job View page's More Actions
                // dropdown). Both only show once the quote has had a day to be read
                // and hasn't been accepted, following up sooner just feels pushy.
                $followupEmailItem = '';
                $followupTextItem = '';
                $followupEligible = empty( $d_accepted ) && !empty( $d_createdOn ) && strtotime( $d_createdOn ) <= strtotime( '-1 day', current_time( 'timestamp' ) );
                if ( !empty( $d_jobID ) && !empty( $d_custEmail ) && $followupEligible && function_exists( 'paintops_followup_template' ) && function_exists( 'paintops_render_followup_placeholders' ) ) {
                    $followupNonce = wp_create_nonce( 'paintops_send_followup_' . (int) $d_jobID );
                    // Links to the compose/preview screen (2026-07-21); the send
                    // itself happens from that form's POST, never from a bare GET.
                    $followupEmailItem = '<a href="' . paintops_href( [
                        'followupCompose' => (int) $d_jobID,
                    ] ) . '"><span class="dashicons dashicons-email" aria-hidden="true"></span>Send Follow-Up Email</a>';
                    if ( !empty( $d_custPhone ) ) {
                        $followupJobForSms = (object) [
                            'custFirst'   => $d_custFirst,
                            'custLast'    => '',
                            'isBid'       => (int) ($d_isBid ?? 0),
                            'quote_label' => (string) ($d_quoteLabel ?? 'quote'),
                        ];
                        $followupEstForSms = (object) [
                            'estID' => (int) $viewID,
                        ];
                        $followupTemplate = paintops_followup_template();
                        $followupSmsText = paintops_render_followup_placeholders( $followupTemplate['sms_body'], $followupJobForSms, $followupEstForSms );
                        $followupSmsPhone = preg_replace( '/[^0-9+]/', '', $d_custPhone );
                        $followupSmsHref = 'sms:' . $followupSmsPhone . '?&body=' . rawurlencode( $followupSmsText );
                        $followupTextItem = '<a href="' . esc_attr( $followupSmsHref ) . '" data-po-comm="text" data-po-job="' . (int) $d_jobID . '" data-po-recipient="' . esc_attr( $followupSmsPhone ) . '" data-po-src="Follow-Up nudge"><span class="dashicons dashicons-format-chat" aria-hidden="true"></span>Text Follow-Up</a>';
                    }
                }
                // Email Quote only shows when there's an email on file to send to
                // (Mike's call), otherwise the action would open the email screen
                // with no recipient. When contact info is missing, the status badge
                // below points staff to add it.
                $emailQuoteLink = ( !empty( $d_custEmail ) ? '<a href="' . paintops_href( [
                    'estimates' => 1,
                    'csaction'  => 'send',
                    'getEstId'  => (int) $viewID,
                ] ) . '"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>Email ' . esc_html( $d_docWord ) . '</a>' : '' );
                // More Actions panel items (the less-frequent actions, one tap behind
                // the gear, same treatment as the Job View page). Built as an array so
                // we can count them: when only one action is left (typically just
                // Replace Quote, before a quote is a day old and the Follow-Up items
                // appear), there's nothing to tuck away, so it renders as a plain
                // quick action instead of a one-item dropdown (Mike 2026-09-10).
                $replaceItem = '<a href="' . paintops_href( [
                    'estimates' => 1,
                    'csaction'  => 'create',
                    'jobID'     => (int) $d_jobID,
                ] ) . '"><span class="dashicons dashicons-update" aria-hidden="true"></span>Replace ' . esc_html( $d_docWord ) . '</a>';
                $moreItems = [];
                if ( $followupEmailItem !== '' ) {
                    $moreItems[] = $followupEmailItem;
                }
                if ( $followupTextItem !== '' ) {
                    $moreItems[] = $followupTextItem;
                }
                $moreItems[] = $replaceItem;
                $moreItemsHtml = implode( '', $moreItems );
                // "Opened" status + missing-contact nudge, shown as small badges just
                // above the action row. See paintops_mark_quote_viewed() in
                // customer-payments.php for where viewed_at/view_count are set.
                // A win the office marked by hand (Mark as Won, or Mark as Job on the
                // Job Board) stamps accepted with no name, no time and no staff id. The
                // customer may never open the link, so "Not yet viewed" next to
                // "Accepted" read like a contradiction (Mike 2026-11-09, live test).
                // Real customer views are always shown; the not-viewed line is left
                // out once the document is accepted.
                $d_officeWin = $d_accepted === 1 && $d_acceptedBy === 0 && $d_acceptedName === '' && empty( $d_acceptedAt );
                if ( !empty( $d_viewedAt ) ) {
                    $viewedDisplay = date( "M jS, Y g:ia", strtotime( $d_viewedAt ) );
                    $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes">Viewed by customer: ' . esc_html( $viewedDisplay ) . (( $d_viewCount > 1 ? ' (' . esc_html( (string) $d_viewCount ) . ' opens)' : '' )) . '</span>';
                } elseif ( $d_accepted !== 1 ) {
                    $statusBadgesHtml .= '<span class="job-badge job-badge-muted">Not yet viewed by customer</span>';
                }
                if ( function_exists( 'paintops_quote_sent_label' ) ) {
                    $paintops_sent_line = paintops_quote_sent_label( (int) ($d_jobID ?? 0), (int) ($viewID ?? 0), (string) ($d_docWord ?? 'Quote') );
                    if ( $paintops_sent_line !== '' ) {
                        $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes">' . esc_html( $paintops_sent_line ) . '</span>';
                    }
                }
                // The e-signature acceptance record (2026-07-19, v1.0.104): typed
                // name + exact time + IP, captured on the public accept page. Older
                // acceptances (before these columns existed) fall back to the legacy
                // date-only display so they still read as accepted.
                if ( $d_accepted === 1 ) {
                    if ( $d_acceptedBy > 0 ) {
                        // Recorded by the office (decision 1b): says so, names who, and
                        // claims no signature.
                        $po_ra_user = get_userdata( $d_acceptedBy );
                        $po_ra_by = ( $po_ra_user ? (string) $po_ra_user->display_name : 'the office' );
                        $po_ra_when = ( !empty( $d_acceptedAt ) ? date( "M jS, Y g:ia", strtotime( $d_acceptedAt ) ) : '' );
                        $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes">Accepted ' . esc_html( $po_ra_hows[$d_acceptedHow] ?? 'by phone' ) . (( $d_acceptedName !== '' ? ' as ' . esc_html( $d_acceptedName ) : '' )) . ', recorded by ' . esc_html( $po_ra_by ) . (( $po_ra_when !== '' ? ': ' . esc_html( $po_ra_when ) : '' )) . '</span>';
                    } elseif ( $d_acceptedName !== '' && !empty( $d_acceptedAt ) ) {
                        $acceptedDisplay = date( "M jS, Y g:ia", strtotime( $d_acceptedAt ) );
                        $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes" title="Accepting IP: ' . esc_attr( $d_acceptedIp ) . '">Accepted &amp; signed by ' . esc_html( $d_acceptedName ) . ': ' . esc_html( $acceptedDisplay ) . '</span>';
                    } else {
                        $legacyAccepted = ( !empty( $d_acceptedDate ) ? date( "M jS, Y", strtotime( $d_acceptedDate ) ) : '' );
                        // Only a by-hand win says so. Older online acceptances from
                        // before the signature fields existed keep the plain wording.
                        $legacyLabel = ( $d_officeWin && empty( $d_viewedAt ) ? esc_html( $d_docWord ) . ' marked as won by your office' : 'Accepted' );
                        $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes">' . $legacyLabel . (( $legacyAccepted !== '' ? ': ' . esc_html( $legacyAccepted ) : '' )) . '</span>';
                    }
                }
                // Optional add-ons, as a badge per outcome (2026-09-16). The one thing
                // the office needs at a glance on an accepted quote is WHAT the
                // customer bought beyond the base scope, because that is the part
                // nobody discussed on the phone and the crew has to be told about.
                if ( function_exists( 'paintops_estimate_upsells' ) ) {
                    $po_ups_all = paintops_estimate_upsells( (int) $viewID );
                    if ( $po_ups_all ) {
                        $po_ups_yes = array_values( array_filter( $po_ups_all, static function ( $r ) {
                            return (int) $r['accepted'] === 1;
                        } ) );
                        $po_ups_no = array_values( array_filter( $po_ups_all, static function ( $r ) {
                            return (int) $r['accepted'] !== 1;
                        } ) );
                        if ( $po_ups_yes ) {
                            $po_ups_names = [];
                            $po_ups_sum = 0.0;
                            foreach ( $po_ups_yes as $po_ups_y ) {
                                $po_ups_names[] = (string) $po_ups_y['title'];
                                $po_ups_sum += (float) $po_ups_y['price'];
                            }
                            $statusBadgesHtml .= '<span class="job-badge job-badge-complete-yes" title="' . esc_attr( implode( ', ', $po_ups_names ) ) . '">' . esc_html( count( $po_ups_yes ) . ' add-on' . (( count( $po_ups_yes ) === 1 ? '' : 's' )) . ' accepted, +' . paintops_currency_symbol() . number_format( $po_ups_sum, 2 ) . ' before tax' ) . '</span>';
                        }
                        if ( $po_ups_no ) {
                            $po_ups_names2 = [];
                            foreach ( $po_ups_no as $po_ups_n2 ) {
                                $po_ups_names2[] = (string) $po_ups_n2['title'];
                            }
                            $statusBadgesHtml .= '<span class="job-badge job-badge-muted" title="' . esc_attr( implode( ', ', $po_ups_names2 ) ) . '">' . esc_html( count( $po_ups_no ) . ' add-on' . (( count( $po_ups_no ) === 1 ? '' : 's' )) . (( $d_accepted === 1 ? ' not taken' : ' offered' )) ) . '</span>';
                        }
                    }
                }
                // Declined (v1.0.105): red badge with the customer's optional reason in
                // the tooltip. Only while not accepted, an accept clears the decline
                // (re-accept allowed), so the two never show together.
                if ( $d_accepted !== 1 && !empty( $d_declinedDate ) ) {
                    $declinedDisplay = date( "M jS, Y", strtotime( $d_declinedDate ) );
                    $declinedTitle = ( $d_declinedReason !== '' ? ' title="Their reason: ' . esc_attr( $d_declinedReason ) . '"' : '' );
                    $statusBadgesHtml .= '<span class="job-badge job-badge-complete-no"' . $declinedTitle . '>Declined by customer: ' . esc_html( $declinedDisplay ) . (( $d_declinedReason !== '' ? ' (hover for reason)' : '' )) . '</span>';
                }
                $missingContact = [];
                if ( empty( $d_custEmail ) ) {
                    $missingContact[] = 'email';
                }
                if ( empty( $d_custPhone ) ) {
                    $missingContact[] = 'phone';
                }
                if ( !empty( $missingContact ) ) {
                    $statusBadgesHtml .= '<span class="job-badge job-badge-muted">No ' . esc_html( implode( ' or ', $missingContact ) ) . ' on file. <a href="' . paintops_href( [
                        'editEid' => (int) $d_jobID,
                    ] ) . '">Add contact info</a></span>';
                }
            }
            $results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE estID = %d LIMIT 1", paintops_table( 'estimates' ), $viewID ) );
            if ( $wpdb->last_error ) {
                paintops_report_db_error();
            }
            if ( $results ) {
                foreach ( $results as $row ) {
                    $dateText = date( "M jS, Y", strtotime( "{$row->createdOn}" ) );
                    //$quoteTitle  = $row->quoteTitle;
                    $estDetails = $row->estDetails;
                    $estTotal = $row->estTotal;
                    $estTax = (float) ($row->estTax ?? 0);
                    // Get prefills
                    $results = $wpdb->get_results( $wpdb->prepare( "SELECT jobCat, jobTitle, custFirst, custLast, custServiceAddress, custServiceCity, custServiceState, custServiceZip, custPhone, custEmail, payment_plan FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $row->jobID ) );
                    if ( $results ) {
                        foreach ( $results as $rowJ ) {
                            foreach ( $rowJ as $field => $value ) {
                                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- keys are column names of a plugin-owned table row, a fixed schema list, so no global (incl. $wpdb) can be overwritten.
                                ${$field} = $value;
                                // creates $custFirst, $custLast, etc.
                            }
                        }
                    }
                    // Full job row for the shared quote-body renderer below, and the
                    // record word (Quote/Estimate/Bid) the letterhead label uses,
                    // same derivation as the customer pages. isBid comes from the
                    // JOB (job-level fact), not the estimate row's stale snapshot.
                    $paintopsQuoteJob = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), (int) $row->jobID ) );
                    $isBid = (int) ($paintopsQuoteJob->isBid ?? $row->isBid);
                    // Is this a GC bid?
                    $paintopsQuoteWord = ( function_exists( 'paintops_quote_doc_word' ) ? paintops_quote_doc_word( (int) $isBid, (string) ($paintopsQuoteJob->quote_label ?? 'quote') ) : 'Quote' );
                    // The quote-document body (title line, price table incl. the
                    // itemized/tax logic, Description of Work, Exclusions, Our
                    // Standard) is NOT built here anymore: it renders below via the
                    // shared paintops_render_quote_body_fragment(), the exact same
                    // function both customer-facing quote pages use
                    // (customer-payments.php), so the three views can never drift
                    // apart again (2026-07-21; this file used to carry its own copy,
                    // and it HAD drifted: raw unformatted prices, and quotes labeled
                    // "Quote" even when the business setting says "Estimate"). Only
                    // the letterhead, What's Next, Payment Terms, and the legal
                    // footer remain page-specific further down.
                    ?>

			<?php 
                    // Action menu + status badges, styled and positioned exactly
                    // like the Job View page (job-view.php): an icon quick-actions
                    // row with a gear "More Actions" dropdown, sitting right above
                    // the content it acts on, here, the white quote sheet below.
                    // Constrained to the sheet's width so its left edge lines up.
                    // The toggle onclick is copied verbatim from
                    // paintops_build_job_actions_group() so behavior is identical.
                    if ( !empty( $d_jobID ) ) {
                        ?>
			<?php 
                        $d_recordLabel = ( function_exists( 'paintops_job_record_label' ) ? paintops_job_record_label( (int) ($d_jobType ?? 1), (int) ($d_isBid ?? 0), (string) ($d_quoteLabel ?? 'quote') ) : 'Job' );
                        ?>
			<?php 
                        // Shared job actions bar (Quote highlighted) instead of a lone
                        // "< View Job" back link, so the quote view carries the same
                        // permission-based section menu as the record's other pages
                        // (Mike 2026-09-10). The overview tile is the way back.
                        ?>
			<?php 
                        if ( isset( $paintopsQuoteJob ) && $paintopsQuoteJob && function_exists( 'paintops_render_job_actions_bar' ) ) {
                            ?>
				<?php 
                            echo wp_kses( paintops_render_job_actions_bar( $paintopsQuoteJob, 'quote' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                            ?>
			<?php 
                        } else {
                            ?>
				<a href="<?php 
                            echo paintops_href( [
                                'viewEid' => (int) $d_jobID,
                            ] );
                            ?>" class="paintops-back-link"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>View <?php 
                            echo esc_html( $d_recordLabel );
                            ?></a>
			<?php 
                        }
                        ?>
			<?php 
                        // 2026-09-13 audit, B3/B4: this screen had no standardized title
                        // and no top-level heading. It sits ABOVE #printableArea, and the
                        // print rules in estimates-quote-view.css hide everything outside
                        // that container, so it never prints.
                        // It is deliberately OUTSIDE .paintops-quote-toolbar (which is a
                        // centered 700px column matching the paper below it) so the page
                        // title lines up with every other screen's title instead of
                        // floating in the middle of the page.
                        echo wp_kses( paintops_screen_title( $d_docWord . ' #' . (int) $viewID ), paintops_kses_allowed_html(), paintops_kses_protocols() );
                        ?>
			<div class="paintops-quote-toolbar" style="max-width:700px;margin:0 auto;">
				<?php 
                        if ( $statusBadgesHtml !== '' ) {
                            ?>
					<div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;"><?php 
                            echo wp_kses( $statusBadgesHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
                            ?></div>
				<?php 
                        }
                        ?>
				<div class="pv-quick-actions" style="margin:0 0 6px;">
					<?php 
                        if ( $emailQuoteLink !== '' ) {
                            echo wp_kses( $emailQuoteLink, paintops_kses_allowed_html(), paintops_kses_protocols() );
                        }
                        ?>
					<?php 
                        echo wp_kses( $textQuoteLink, paintops_kses_allowed_html(), paintops_kses_protocols() );
                        ?>
					<?php 
                        if ( $textQuoteLink !== '' ) {
                            ?>
					<?php 
                            // Short dynamic fragment (nonce + ajax URL baked in),
                            // routed through the scripts API; captured body only, the
                            // API prints its own script tags.
                            ob_start();
                            ?>
					(function() {
						// Log the Text-link tap via sendBeacon so the sms:
						// navigation is never delayed; the endpoint notes
						// that delivery itself is not trackable.
						document.querySelectorAll('.paintops-text-quote-log').forEach(function(a) {
							if (a.dataset.poLogWired) { return; }
							a.dataset.poLogWired = '1';
							a.addEventListener('click', function() {
								try {
									var fd = new FormData();
									fd.append('action', 'paintops_log_quote_text');
									fd.append('nonce', <?php 
                            echo wp_json_encode( wp_create_nonce( 'paintops_log_quote_text' ) );
                            ?>);
									fd.append('job_id', a.getAttribute('data-po-job') || '0');
									fd.append('estimate_id', a.getAttribute('data-po-est') || '0');
									fd.append('doc', a.getAttribute('data-po-doc') || 'quote');
									fd.append('recipient', a.getAttribute('data-po-phone') || '');
									navigator.sendBeacon(<?php 
                            echo wp_json_encode( admin_url( 'admin-ajax.php' ) );
                            ?>, fd);
								} catch (e) {}
							});
						});
					})();
					<?php 
                            paintops_add_inline_script( (string) ob_get_clean() );
                            ?>
					<?php 
                        }
                        ?>
					<a href="#" onclick="printQuoteWithFilename();return false;"><span class="dashicons dashicons-printer" aria-hidden="true"></span>Print / PDF</a>
					<?php 
                        // PREVIEW ONLINE QUOTE (Mike 2026-10-02): the page the customer
                        // gets, opened in a new tab, for a demo or a last look before
                        // sending. Same token the email carries (minted here if the
                        // quote has never been sent). A staff open is NOT a customer
                        // view: paintops_mark_quote_viewed() returns early for anyone
                        // logged in who can manage jobs, and nothing on that page
                        // marks the quote sent; only Email Quote and Text Quote do.
                        // Opened in preview mode (audit 2026-10-26 P1-1): the same
                        // off-switch the embedded page below has, so the office
                        // cannot accept or decline from this tab either.
                        $previewUrl = ( function_exists( 'paintops_customer_quote_url' ) ? add_query_arg( 'po_preview', '1', paintops_customer_quote_url( (int) $viewID ) ) : '' );
                        if ( $previewUrl !== '' ) {
                            ?>
					<a href="<?php 
                            echo esc_url( $previewUrl );
                            ?>" target="_blank" rel="noopener" class="paintops-quote-preview-link"><span class="dashicons dashicons-external" aria-hidden="true"></span>Preview Online <?php 
                            echo esc_html( $d_docWord );
                            ?></a>
					<?php 
                        }
                        ?>
					<?php 
                        if ( count( $moreItems ) > 1 ) {
                            ?>
						<?php 
                            paintops_enqueue_script( 'po-toggles' );
                            ?>
						<button type="button" class="pv-more-toggle" data-po-toggle="<?php 
                            echo esc_attr( $quoteMoreId );
                            ?>" data-open-label="More Actions" data-closed-label="More Actions" aria-expanded="false" aria-controls="<?php 
                            echo esc_attr( $quoteMoreId );
                            ?>"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><span class="po-toggle-label">More Actions</span> <span class="pv-more-chevron">&#9662;</span></button>
					<?php 
                        } else {
                            ?>
						<?php 
                            // Only one action left (Replace Quote): no dropdown, show
                            // it right in the quick-actions row (Mike 2026-09-10).
                            ?>
						<?php 
                            echo wp_kses( $moreItems[0], paintops_kses_allowed_html(), paintops_kses_protocols() );
                            ?>
					<?php 
                        }
                        ?>
				</div>
				<?php 
                        if ( count( $moreItems ) > 1 ) {
                            ?>
				<div id="<?php 
                            echo esc_attr( $quoteMoreId );
                            ?>" class="hidden-box pv-more-actions"><?php 
                            echo wp_kses( $moreItemsHtml, paintops_kses_allowed_html(), paintops_kses_protocols() );
                            ?></div>
				<?php 
                        }
                        ?>
			</div>
			<?php 
                    }
                    ?>

			<?php 
                    if ( $po_record_accept_error !== '' ) {
                        ?>
			<div class="paintops-notice is-error" style="max-width:700px;margin:0 auto 12px;"><?php 
                        echo esc_html( $po_record_accept_error );
                        ?></div>
			<?php 
                    }
                    ?>
			<?php 
                    if ( $paintops_estimates_is_staff && $d_accepted !== 1 && !empty( $d_jobID ) ) {
                        // Record acceptance by hand (decision 1b): see the handler above.
                        $po_ra_ups = ( function_exists( 'paintops_estimate_upsells' ) ? array_values( array_filter( paintops_estimate_upsells( (int) $viewID ), static function ( $r ) {
                            return (int) $r['accepted'] !== 1 && (float) $r['price'] > 0;
                        } ) ) : [] );
                        $po_ra_full = trim( (string) $d_custFirst . ' ' . (string) ($d_custLast ?? '') );
                        ?>
			<details class="po-record-accept" style="max-width:700px;margin:0 auto 12px;"<?php 
                        echo ( $po_record_accept_error !== '' ? ' open' : '' );
                        ?>>
				<summary>Record an acceptance the customer gave by phone, in person or on paper</summary>
				<form method="post" class="po-record-accept-form" onsubmit="return confirm(<?php 
                        echo esc_attr( wp_json_encode( 'Record that the customer accepted ' . $d_docWord . ' #' . (int) $viewID . '? The job is marked won and the customer\'s link shows it as accepted. Nothing is emailed.' ) );
                        ?>);">
					<?php 
                        echo paintops_nonce_field(
                            'paintops_record_acceptance_' . (int) $viewID,
                            'paintops_record_acceptance_nonce',
                            true,
                            false
                        );
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce field markup
                        ?>
					<?php 
                        echo ( function_exists( 'paintops_once_field' ) ? paintops_once_field() : '' );
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hidden field markup built by the plugin
                        ?>
					<label class="po-record-accept-field">Customer's name, as they gave it
						<input type="text" name="po_acc_name" value="<?php 
                        echo esc_attr( $po_ra_full );
                        ?>" required maxlength="190">
					</label>
					<label class="po-record-accept-field">How they accepted
						<select name="po_acc_how">
							<?php 
                        foreach ( $po_ra_hows as $po_ra_k => $po_ra_v ) {
                            ?>
								<option value="<?php 
                            echo esc_attr( $po_ra_k );
                            ?>"><?php 
                            echo esc_html( ucfirst( $po_ra_v ) );
                            ?></option>
							<?php 
                        }
                        ?>
						</select>
					</label>
					<?php 
                        if ( $po_ra_ups ) {
                            ?>
						<div class="po-record-accept-ups">
							<span class="po-record-accept-ups-lead">Add-ons the customer asked for (optional):</span>
							<?php 
                            foreach ( $po_ra_ups as $po_ra_u ) {
                                ?>
								<label><input type="checkbox" name="paintops_upsell[]" value="<?php 
                                echo (int) $po_ra_u['id'];
                                ?>"> <?php 
                                echo esc_html( (string) $po_ra_u['title'] );
                                ?> (+<?php 
                                echo esc_html( paintops_currency_symbol() . number_format( (float) $po_ra_u['price'], 2 ) );
                                ?> before tax)</label>
							<?php 
                            }
                            ?>
						</div>
					<?php 
                        }
                        ?>
					<p class="po-record-accept-note">This records the acceptance as the office's doing, not as the customer's signature: the badge above and the history will say who recorded it. The customer is not emailed.</p>
					<button type="submit" name="paintops_record_acceptance" value="1" class="paintops-btn paintops-btn-secondary">Record acceptance</button>
				</form>
			</details>
			<?php 
                    }
                    ?>
			<?php 
                    // WHAT THE CUSTOMER SEES, RIGHT HERE (Mike 2026-10-26: "the quote
                    // preview would look better if the actual quote the customer sees
                    // from the link is shown. There are 2 addons that are not shown
                    // either"). The customer's own page is embedded below, in staff
                    // preview mode (a note on top, the Accept / Decline / Pay buttons
                    // off): same logo, same total, the add-ons on offer, the details
                    // fold, exactly as the link opens on their phone. The frame sizes
                    // itself to the page (same origin), and grows when a fold opens.
                    // The white sheet that follows stays in the markup for Print / PDF,
                    // which prints that sheet (Mike 2026-07-22), but is hidden on screen.
                    $po_live_url = ( function_exists( 'paintops_customer_quote_url' ) ? paintops_customer_quote_url( (int) $viewID ) : '' );
                    if ( $po_live_url !== '' ) {
                        paintops_add_inline_script( '(function(){var f=document.querySelector(".po-quote-live-frame");if(!f){return;}function fit(){try{var d=f.contentDocument;if(!d||!d.documentElement){return;}var h=Math.max(d.documentElement.scrollHeight,d.body?d.body.scrollHeight:0);if(h>200){f.style.height=(h+24)+"px";}}catch(e){}}f.addEventListener("load",function(){fit();try{var d=f.contentDocument;if(window.ResizeObserver&&d&&d.documentElement){new ResizeObserver(fit).observe(d.documentElement);}}catch(e){}});window.setTimeout(fit,800);window.addEventListener("resize",fit);})();' );
                        ?>
			<div class="po-quote-live">
				<iframe class="po-quote-live-frame" src="<?php 
                        echo esc_url( add_query_arg( 'po_preview', '1', $po_live_url ) );
                        ?>" title="<?php 
                        esc_attr_e( 'What your customer sees', 'paintops' );
                        ?>"></iframe>
			</div>
			<?php 
                    }
                    ?>
			<?php 
                    // White-sheet document styling + print/phone rules for the quote
                    // preview, moved to assets/css/estimates-quote-view.css (wp.org
                    // enqueue conversion 2026-07). @media print rules apply the same
                    // from an enqueued stylesheet.
                    paintops_enqueue_style( 'estimates-quote-view' );
                    ?>
			<div id="printableArea" class="po-print-only">
			<?php 
                    // 13px, NOT 12px, and it matches .paintops-quote-full in
                    // customer-doc.css on purpose: this preview and the page the
                    // customer actually opens are the same document, so they have
                    // to read at the same size. See the type note in
                    // assets/css/estimates-quote-view.css.
                    ?>
			<div style="padding: 30px;font-family: Arial, sans-serif; font-size: 13px; max-width: 700px; width: 100%; box-sizing: border-box; margin: 20px auto;" id="estimateArea">

			  <!-- Header -->
			  <?php 
                    $company = paintops_company_profile();
                    ?>
			  <div class="po-quote-header" style="display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #333; margin-bottom: 20px;">
				<!-- Logo + Company Info -->
				<div>
				  <?php 
                    // Guard the logo the same way the other six company-logo outputs
                    // do (job-invoices, job-financials-addon, customer-payments x2,
                    // pro-expense-reports x2). Without a logo set in Company Profile
                    // this used to emit <a href=""><img src="">, and an empty src makes
                    // the browser re-request the current page and can print a broken
                    // image box on the sheet the customer signs. This view is also the
                    // Print / PDF source, so it is the one that matters most.
                    // The tag also used to carry TWO style attributes; browsers honor
                    // the first and ignore the second, so the float:left never applied.
                    // It is dropped rather than merged, to keep this sheet rendering
                    // exactly as it does today.
                    if ( !empty( $company['logo'] ) ) {
                        $po_logo_img = '<img style="max-width: 150px;" src="' . esc_url( (string) $company['logo'] ) . '" alt="' . esc_attr( (string) $company['name'] ) . '">';
                        if ( !empty( $company['website'] ) ) {
                            echo wp_kses( '<a href="' . esc_url( (string) $company['website'] ) . '">' . $po_logo_img . '</a>', paintops_kses_allowed_html(), paintops_kses_protocols() );
                        } else {
                            echo wp_kses( $po_logo_img, paintops_kses_allowed_html(), paintops_kses_protocols() );
                        }
                        ?>
				  <br>
				  <?php 
                    }
                    ?>
				  <span translate="no" class="notranslate"><strong><?php 
                    echo esc_html( $company['name'] );
                    ?></strong><br>
				  <?php 
                    echo esc_html( $company['address1'] );
                    ?><br>
				  <?php 
                    echo esc_html( $company['address2'] );
                    ?><br>
				  <?php 
                    echo esc_html( $company['email'] );
                    ?></span>
				</div>

				<!-- Customer Info -->
				<div style="text-align: right;">
				  <strong><?php 
                    echo esc_html( $paintopsQuoteWord );
                    ?> For:</strong><br>
			  <?php 
                    $jobID = $row->jobID;
                    $estID = $row->estID;
                    $createdOn = $row->createdOn;
                    // Filename convention: customerfirst-customerlast-jobid-estid
                    // (e.g. "bob-price-29-34"), matching the naming Mike already
                    // uses when manually saving from the browser's print dialog.
                    // sanitize_title() lowercases, strips punctuation, and turns
                    // spaces into hyphens, so names like "Bob O'Brien" become a
                    // safe "bob-obrien" instead of breaking the filename.
                    $pdfBaseName = trim( sanitize_title( "{$custFirst} {$custLast}" ), '-' );
                    if ( $pdfBaseName === '' ) {
                        $pdfBaseName = 'customer';
                    }
                    $pdfBaseName .= "-{$jobID}-{$estID}";
                    $pdfFileName = "{$pdfBaseName}.pdf";
                    // Was hardcoded "FL", printed every quote's PDF header as if
                    // the customer were in Florida regardless of their actual
                    // state. Uses the real custServiceState now that it exists.
                    $custCityStateLine = trim( $custServiceCity . (( $custServiceState !== '' ? ', ' . $custServiceState : ',' )) . ' ' . $custServiceZip );
                    // Escape-at-output (wp.org review 2026-07-20): job-save
                    // sanitizing strips tags on the way in, but output escaping
                    // is the rule reviewers check.
                    echo '<span translate="no" class="notranslate">' . esc_html( trim( "{$custFirst} {$custLast}" ) ) . "<br>\n\t\t\t  " . esc_html( $custServiceAddress ) . "<br>\n\t\t\t  " . esc_html( $custCityStateLine ) . "<br>\n\t\t\t  " . esc_html( $custEmail ) . "<br>\n\t\t\t  </span></div></div>";
                    if ( $paintopsQuoteJob ) {
                        // Shared quote body, same renderer as the customer pages.
                        // false = no next-steps section; this page has its own
                        // What's Next + Payment Terms below.
                        paintops_render_quote_body_fragment( $row, $paintopsQuoteJob, false );
                    }
                    // OPTIONS ON PAPER (audit 2026-10-26 P4, decision 22a). The
                    // customer's page offers the optional add-ons as tick boxes and
                    // the body above prints only the ones already accepted, so a
                    // printed or PDF quote said nothing about them. Until the quote
                    // is accepted, the offer is listed here, each at the price the
                    // online page shows (tax folded in the same way), so the paper
                    // and the link agree.
                    $po_print_ups = [];
                    if ( $d_accepted !== 1 && function_exists( 'paintops_estimate_upsells' ) ) {
                        foreach ( paintops_estimate_upsells( (int) $viewID ) as $po_pu ) {
                            if ( (int) $po_pu['accepted'] !== 1 && (float) $po_pu['price'] > 0 ) {
                                $po_print_ups[] = $po_pu;
                            }
                        }
                    }
                    if ( $po_print_ups ) {
                        $po_pu_rate = ( function_exists( 'paintops_job_tax_rate' ) && !empty( $d_jobID ) ? paintops_job_tax_rate( (int) $d_jobID ) : 0.0 );
                        $po_pu_sym = paintops_currency_symbol();
                        ?>
				  <div class="quote-print-options" style="margin-bottom: 20px;">
					<h3>Options</h3>
					<p style="margin: 0 0 8px;">These are optional and are not in the total above. Tick any of them when you open the <?php 
                        echo esc_html( $d_docWordLower );
                        ?> online and the total updates; or tell us and we will add them for you.</p>
					<table style="width:100%;border-collapse:collapse;font-size:13px;">
					<?php 
                        foreach ( $po_print_ups as $po_pu ) {
                            $po_pu_add = ( function_exists( 'paintops_upsell_price_with_tax' ) ? paintops_upsell_price_with_tax( (float) $po_pu['price'], (float) $po_pu_rate ) : (float) $po_pu['price'] );
                            ?>
						<tr>
							<td style="padding:4px 8px 4px 0;vertical-align:top;border-bottom:1px solid #e5e5e5;"><strong><?php 
                            echo esc_html( (string) $po_pu['title'] );
                            ?></strong><?php 
                            if ( trim( (string) ($po_pu['description'] ?? '') ) !== '' ) {
                                ?><br><span style="color:#555;"><?php 
                                echo esc_html( (string) $po_pu['description'] );
                                ?></span><?php 
                            }
                            ?></td>
							<td style="padding:4px 0;text-align:right;white-space:nowrap;vertical-align:top;border-bottom:1px solid #e5e5e5;">+<?php 
                            echo paintops_nt( esc_html( $po_pu_sym . number_format( $po_pu_add, 2 ) ) );
                            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html()'d value in a fixed span
                            ?></td>
						</tr>
					<?php 
                        }
                        ?>
					</table>
				  </div>
				  <?php 
                    }
                    ?>
			  <!-- Work Acceptance -->
			  <?php 
                    if ( $isBid != 1 ) {
                        $po_tpl_html = "<div style=\"margin-bottom: 20px;\">\n\t\t\t\t\t<h3>What's Next?</h3>\n\t\t\t\t\t<p style=\"margin: 0;\">\n\t\t\t\t\t{$quoteExtraNotes}\n\t\t\t\t\t  To move forward, open your {$d_docWordLower} online and press Accept; the link is in the email or text it came with. If you have this on paper, let us know and we will send you the link. We will email, text or call you to schedule the work.\n\t\t\t\t\t</p>\n\t\t\t\t  </div>";
                        echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                    ?>
			  
			  <!-- Payments -->
			  <?php 
                    $pricing = paintops_pricing_rules();
                    // Only promise a fee the checkout actually collects
                    // (2026-09-16). This used to render on every quote off
                    // card_fee_percent alone, while the Stripe session was built
                    // from the deposit amount with nothing added, so the quote
                    // told the customer about a fee they were never charged.
                    // paintops_card_fee_percent() returns 0 whenever the fee is
                    // switched off, so the sentence and the charge now come from
                    // the same source. Card is still offered either way; it is
                    // only the fee sentence that comes and goes.
                    $paintopsCardFeePct = ( function_exists( 'paintops_card_fee_percent' ) ? paintops_card_fee_percent() : 0.0 );
                    $cardFeeText = ( $paintopsCardFeePct > 0 ? "We also accept credit card payments, but there is a " . rtrim( rtrim( number_format( $paintopsCardFeePct, 2 ), '0' ), '.' ) . "% processing fee added at checkout." : "We also accept credit card payments." );
                    // Business Settings > Company Profile > Currency's symbol, was
                    // hardcoded "$" below regardless of what currency was configured.
                    $currencySymbol = paintops_currency_symbol();
                    $payment_plan = paintops_sanitize_payment_plan( (string) ($payment_plan ?? 'deposit_online') );
                    $deposit_info = paintops_calculate_deposit( (float) $estTotal, $payment_plan, (float) ($estTax ?? 0) );
                    // This is a larger job.
                    if ( $isBid == 1 ) {
                    } elseif ( $payment_plan === 'no_deposit' ) {
                        $paymentMsg = "As a valued repeat customer, no deposit is required for this job. Payment is due upon completion of work. Payments can be made in cash or by check. {$cardFeeText}";
                    } elseif ( $deposit_info['requires_deposit'] ) {
                        $po_dep_pct_v = (float) $deposit_info['percent'];
                        if ( isset( $deposit_info['nominal_percent'] ) && abs( (float) $deposit_info['nominal_percent'] - $po_dep_pct_v ) < 0.1 ) {
                            $po_dep_pct_v = (float) $deposit_info['nominal_percent'];
                        }
                        $depositPct = rtrim( rtrim( number_format( $po_dep_pct_v, 2 ), '0' ), '.' );
                        // Formatted like every other figure on the document ("$1,060.00",
                        // not "$1060" beside "$3,392.00", audit 2026-10-13).
                        $deposit = number_format( (float) $deposit_info['amount'], 2 );
                        $remainingBalance = number_format( (float) $deposit_info['remaining'], 2 );
                        // The percentage belongs to the DEPOSIT only. It is a
                        // percentage of the job before tax (see
                        // paintops_calculate_deposit), while the remainder is
                        // tax-inclusive because the customer still owes the tax,
                        // so "(100 - deposit%)" was simply not the remainder's
                        // share of anything on a taxed job, and stopped being
                        // right at all once the deposit could be clamped
                        // upward by the monotonic floor (2026-09-16). The
                        // remainder now states its amount and leaves it there.
                        $po_dep_phrase = ( function_exists( 'paintops_deposit_percent_phrase' ) ? paintops_deposit_percent_phrase( $deposit_info ) : "{$depositPct}% of the work" );
                        $paymentMsg = "A deposit of <b>{$currencySymbol}{$deposit}</b> ({$po_dep_phrase}) must be made within 10 days before work begins. If scheduled sooner than 10 days, please submit payment as soon as possible to avoid delays. This allows {$company['name']} to purchase materials and secures scheduling.<br><br>\n\t\t\t\t  The remainder <b>{$currencySymbol}{$remainingBalance}</b> is due upon completion of work. Payments can be made in cash or by check. {$cardFeeText}";
                    } else {
                        $paymentMsg = "Payment is due upon completion of work. Payments can be made in cash or by check. {$cardFeeText}";
                    }
                    if ( $isBid != 1 ) {
                        $po_tpl_html = "\n\t\t\t\t  <div style=\"margin-bottom: 20px;\">\n\t\t\t\t\t<h3>Payment Terms</h3>\n\t\t\t\t\t<p style=\"margin: 0;\">\n\t\t\t\t\t  {$paymentMsg}\n\t\t\t\t\t</p>\n\t\t\t\t  </div>";
                        echo wp_kses( $po_tpl_html, paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                    // Footer / Legal: the owner's Quote Terms & Conditions from
                    // Business Settings (paintops_quote_terms()), rendered in FULL,
                    // exactly like the customer's printable quote page
                    // (customer-payments.php), so what staff prints and what the
                    // customer signs against are the same document. The settings
                    // field always said it appears "on the printable quote"; this
                    // staff sheet IS the printable quote when staff hits Print/PDF
                    // (Mike 2026-07-22). Only when no terms are configured does the
                    // old one-line generic disclaimer render as a fallback (worded
                    // with the record's own Quote/Estimate/Bid word).
                    $paintopsValidityEst = (object) [
                        'createdOn' => $createdOn,
                        'accepted'  => $d_accepted,
                    ];
                    $paintopsValidityLine = ( function_exists( 'paintops_quote_validity_line' ) ? paintops_quote_validity_line( $paintopsValidityEst, strtolower( $paintopsQuoteWord ) ) : '' );
                    if ( $paintopsValidityLine !== '' ) {
                        echo '<div style="margin-top:22px;font-size:12px;color:#555;">' . esc_html( $paintopsValidityLine ) . '</div>';
                    }
                    $paintopsStaffTerms = ( function_exists( 'paintops_quote_terms' ) ? paintops_quote_terms() : '' );
                    if ( $paintopsStaffTerms !== '' ) {
                        echo '<div style="margin-top:28px;border-top:1px solid #ddd;padding-top:16px;">' . '<h3 style="font-size:15px;margin:0 0 8px;">Terms &amp; Conditions</h3>' . '<div style="font-size:12px;color:#444;line-height:1.55;white-space:pre-line;">' . wp_kses_post( $paintopsStaffTerms ) . '</div>' . '</div>';
                    } elseif ( $isBid != 1 ) {
                        echo '<div style="font-size: 10px; color: #555; border-top: 1px solid #ccc; padding-top: 10px; margin-top: 40px;">' . '<p style="margin: 0;">Legal Disclaimer: Change requests may impact the price of this ' . esc_html( strtolower( $paintopsQuoteWord ) ) . '. Scheduling is subject to change depending on environmental conditions.</p>' . '</div>';
                    }
                    ?>
			  <?php 
                    if ( function_exists( 'paintops_powered_by_footer_html' ) ) {
                        echo wp_kses( paintops_powered_by_footer_html(), paintops_kses_allowed_html(), paintops_kses_protocols() );
                    }
                    ?>
			  </div>
			</div>
</div></div>
			
    <?php 
                    // Short dynamic fragment (the suggested PDF filename is baked
                    // in), routed through the scripts API; captured body only, the API
                    // prints its own script tags.
                    ob_start();
                    ?>
      // "Print/PDF (Small File)" uses the browser's own print engine, which
      // already produces a real, small, selectable-text PDF, no library
      // needed. The one bit of friction was having to manually rename the
      // file every time. Browsers use the current page title as the
      // suggested file name in the print/save dialog, so this swaps
      // document.title to the same customerfirst-customerlast-jobid-estid
      // convention already used for $pdfFileName above, right before
      // printing, then restores the tab's normal title afterward.
      function printQuoteWithFilename() {
        var originalTitle = document.title;
        document.title = "<?php 
                    echo esc_js( $pdfBaseName );
                    ?>";
        window.print();
        window.setTimeout(function () {
          document.title = originalTitle;
        }, 1000);
      }
    <?php 
                    paintops_add_inline_script( (string) ob_get_clean() );
                }
                // end foreach ($results as $row)
            }
            // end if ($results)
        }
        // end elseif (isset($_GET['viewID']))
    }

    // end paintops_render_estimates_screen()
}
// end function_exists() guard
paintops_render_estimates_screen();
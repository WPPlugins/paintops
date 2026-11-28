<?php
/**
 * PaintClarity: privacy, data subject requests, and document exposure.
 * =====================================================================
 *
 * WHO IS RESPONSIBLE FOR WHAT, because it drives every decision below.
 *
 * PaintClarity stores the painting business's own records in the
 * business's own WordPress database, on the business's own hosting. The
 * plugin author never sees any of it. Under GDPR (and the US state laws
 * that copy its shape) the business running the site is the controller;
 * they are the one who answers a customer's "what do you have on me?"
 * or "delete me" request. PaintClarity's job is not to be "compliant"
 * on their behalf, which is not something a plugin can be. Its job is
 * to make sure the controller CAN answer, which is something only the
 * plugin can provide, because only the plugin knows where the data sits.
 *
 * So everything here is plumbing for the site owner:
 *
 *   1. Customer-facing documents (quotes, invoices) stay out of search
 *      engines. These are token-gated pages, but a token in a URL can
 *      leak through a referrer header, a shared link, or a toolbar, and
 *      once a crawler has it the customer's name, address and pricing
 *      are in a search index.
 *   2. The WordPress core exporter and eraser (Tools > Export/Erase
 *      Personal Data) are wired up to PaintClarity's tables, so a data
 *      subject request is a two-click job instead of a DBA task.
 *   3. Suggested privacy policy text is registered, so the site's own
 *      policy can actually describe what this plugin stores.
 *   4. Optional retention limits, all OFF by default, because quietly
 *      deleting a contractor's records would be a betrayal, not a
 *      feature. A US shop with no GDPR exposure should see no change.
 *
 * ALL OF THIS IS FREE. Gating a compliance obligation behind a paywall
 * would be a poor thing to do and would read badly in the EU plugin
 * directories where this plugin is listed.
 *
 * WHY THE ERASER ANONYMIZES INSTEAD OF DELETING: a painting business is
 * required to keep invoices and payment records for years (IRS: 3 to 7;
 * most EU member states: 6 to 10). GDPR Art. 17(3)(b) carves out exactly
 * that case. A blanket row delete would destroy the contractor's books
 * to satisfy a request that never required it. So identifying fields are
 * cleared and the financial rows stay, and the erase response tells the
 * site owner plainly that this is what happened.
 *
 * @package PaintClarity
 * @since   1.2.052
 */

if (!defined('ABSPATH')) exit;

/* =====================================================================
 * 1. KEEPING CUSTOMER DOCUMENTS OUT OF SEARCH ENGINES
 * ===================================================================== */

/**
 * Send the no-index header for a customer-facing document.
 *
 * Call this at the TOP of a request handler, before any output. The
 * public quote and invoice pages render standalone HTML on 'init' and
 * exit, so they never reach wp_head() and core's wp_robots filter never
 * runs for them; that is why this is explicit rather than a filter.
 *
 * noarchive is included deliberately: it tells a crawler that already
 * has the URL not to keep a cached copy, which is the part that turns a
 * leaked quote link into a permanent public record.
 */
function paintops_noindex_header(): void {
    if (!headers_sent()) {
        header('X-Robots-Tag: noindex, nofollow, noarchive, noimageindex', true);
    }
}

/**
 * The matching meta tag. Call this inside <head> on any standalone
 * document the plugin renders itself. Belt and braces with the header
 * above: a crawler that ignores one usually honors the other.
 */
function paintops_noindex_meta(): void {
    echo '<meta name="robots" content="noindex,nofollow,noarchive,noimageindex">' . "\n";
    echo '<meta name="referrer" content="no-referrer">' . "\n";
}

/* =====================================================================
 * 2. SCHEMA HELPERS
 * ===================================================================== */

/**
 * Column names that actually exist on a table right now.
 *
 * Several columns this file touches (accepted_name, accepted_ip,
 * public_token) were added by ALTER in later versions rather than being
 * in the original CREATE, so a site that has not run the upgrade yet
 * will not have them. Every read and write below is filtered through
 * this so a partially-migrated install degrades instead of fataling.
 *
 * Cached per request: a data subject request touches the same handful
 * of tables many times over.
 */
function paintops_privacy_table_columns(string $table, ?bool &$failed = null): array {
    $failed = false;
    static $cache = [];

    if ($table === '') {
        return [];
    }
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    global $wpdb;
    $rows = $wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM %i", $table));
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    $cache[$table] = is_array($rows) ? $rows : [];

    return $cache[$table];
}

/**
 * Keep only the pairs whose column exists on this table. Used to build
 * every $wpdb->update() payload in this file.
 */
function paintops_privacy_filter_columns(string $table, array $pairs, ?bool &$failed = null): array {
    $have = paintops_privacy_table_columns($table, $failed);
    if (empty($have)) {
        return [];
    }

    $out = [];
    foreach ($pairs as $col => $val) {
        if (in_array($col, $have, true)) {
            $out[$col] = $val;
        }
    }

    return $out;
}

/* =====================================================================
 * 3. FINDING EVERYTHING TIED TO ONE EMAIL ADDRESS
 * ===================================================================== */

/**
 * Customer record ids for an email address.
 *
 * cs_customers.email is indexed, and MySQL's default collation is
 * case-insensitive, so a plain = is both correct and fast here.
 */
function paintops_privacy_customer_ids(string $email, ?bool &$failed = null): array {
    $failed = false;
    global $wpdb;
    $table = paintops_table('customers');
    if ($table === '' || $email === '') {
        return [];
    }

    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM %i WHERE email = %s", $table, $email));

    if ($wpdb->last_error !== '') { $failed = true; return []; }
    return array_map('intval', (array) $ids);
}

/**
 * Lead ids belonging to an email address.
 *
 * Matches on the lead's own email, AND on the phone number of any
 * customer record with that address. The second half is not
 * over-reaching: the form can be set up to ask for a phone number and
 * not an email, so a person who later became a customer can have an
 * earlier quote request that carries no email at all. Matching their
 * customer phone is the only way that request is ever found, and without
 * it an erasure request would quietly leave it behind.
 *
 * The phone is compared on DIGITS, through the same normalizer the form
 * writes with, so the punctuation someone typed cannot decide whether
 * their data gets erased.
 */
function paintops_privacy_lead_ids(string $email, ?bool &$failed = null): array {
    $failed = false;
    global $wpdb;

    $table = paintops_table('leads');
    if ($email === '' || $table === '' || !function_exists('paintops_leads_table_ready') || !paintops_leads_table_ready()) {
        $failed = $wpdb->last_error !== '';
        return [];
    }

    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM %i WHERE email = %s", $table, $email));
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    $ids = array_map('intval', (array) $ids);

    if (function_exists('paintops_phone_digits')) {
        $ctable = paintops_table('customers');
        if ($ctable !== '') {
            $phones = $wpdb->get_col($wpdb->prepare(
                "SELECT phone FROM %i WHERE email = %s AND phone <> ''", $ctable, $email));
            if ($wpdb->last_error !== '') { $failed = true; return []; }

            foreach ((array) $phones as $phone) {
                $digits = paintops_phone_digits((string) $phone);
                if ($digits === '') {
                    continue;
                }
                $more = $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM %i WHERE phone_digits = %s", $table, $digits));
                if ($wpdb->last_error !== '') { $failed = true; return []; }
                foreach ((array) $more as $mid) {
                    $ids[] = (int) $mid;
                }
            }
        }
    }

    // THIRD PASS: leads already attached to one of this person's customer
    // records. A lead converted from a request that carried a typo'd email
    // matches on neither pass above once the painter has corrected the
    // record, and it still holds their full name, property address, phone,
    // own words and submitting address. Same class of miss as the
    // custId/customer_id mix-up documented further down this file, which
    // shipped broken in 1.2.052.
    $po_cust_ids = paintops_privacy_customer_ids($email, $failed);
    if ($failed) { return []; }
    if (!empty($po_cust_ids)) {
        $po_csv = implode(',', array_map('intval', $po_cust_ids));
        $more = $wpdb->get_col(
            "SELECT id FROM `" . esc_sql($table) . "` WHERE customer_id IN ({$po_csv})"
        );
        if ($wpdb->last_error !== '') { $failed = true; return []; }
        foreach ((array) $more as $mid) {
            $ids[] = (int) $mid;
        }
    }

    $ids = array_values(array_unique(array_filter($ids)));
    sort($ids);

    return $ids;
}

/**
 * Job ids for an email address.
 *
 * Customer details are denormalized onto cs_jobs (custEmail, custFirst,
 * custPhone and the rest) as well as living in cs_customers, and the two
 * can disagree: a job created before the customer record existed, or a
 * customer who changed their email after the job was written. So this
 * matches on BOTH the job's own copy of the email AND the customer id,
 * which is the only way to catch every job that belongs to this person.
 *
 * THE CUSTOMER LINK IS `customer_id`, NOT `custId`. THEY ARE DIFFERENT
 * THINGS AND THE NAMES INVITE EXACTLY THE WRONG GUESS. `customer_id` is
 * the foreign key to `cs_customers.id`. `custId` is a legacy WordPress
 * USER id, written from a separate posted field; the job save in
 * includes/manage-jobs.php writes BOTH on the same row. Joining a
 * `cs_customers.id` against `custId` compares two unrelated id spaces:
 * it misses the jobs that really belong to the person, and it can match
 * a stranger's jobs whenever a customer row id happens to equal some WP
 * user id. In an erasure that anonymizes the wrong customer's records.
 * Wrong in 1.2.052 as shipped; fixed in 1.2.053.
 */
function paintops_privacy_job_ids(string $email, ?bool &$failed = null): array {
    $failed = false;
    global $wpdb;
    $table = paintops_table('jobs');
    if ($table === '' || $email === '') {
        return [];
    }

    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM %i WHERE custEmail = %s", $table, $email));
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    $ids = array_map('intval', (array) $ids);

    // Only on installs that have run the customer-link migration; the
    // column is an ALTER, not part of the original CREATE.
    $columns = paintops_privacy_table_columns($table);
    if ($wpdb->last_error !== '') { $failed = true; return []; }
    if (in_array('customer_id', $columns, true)) {
        $cust_ids = paintops_privacy_customer_ids($email);
        if ($wpdb->last_error !== '') { $failed = true; return []; }
        foreach ($cust_ids as $cid) {
            $more = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM %i WHERE customer_id = %d", $table, $cid));
            if ($wpdb->last_error !== '') { $failed = true; return []; }
            foreach ((array) $more as $m) {
                $ids[] = (int) $m;
            }
        }
    }

    $ids = array_values(array_unique(array_filter($ids)));
    sort($ids);

    return $ids;
}

/**
 * One name/value pair for an export group, skipping empties so the
 * export report does not fill up with blank rows.
 */
function paintops_privacy_pair(array &$data, string $name, $value): void {
    $value = is_scalar($value) ? trim((string) $value) : '';
    if ($value === '') {
        return;
    }
    $data[] = ['name' => $name, 'value' => $value];
}

/* =====================================================================
 * 4. EXPORTER  (Tools > Export Personal Data)
 * ===================================================================== */

/**
 * How many jobs one export page covers. WordPress calls the exporter
 * repeatedly until it reports done, so this only controls how much work
 * happens per request, not how much is exported. Kept modest because a
 * job pulls its quotes, invoices and payments along with it.
 */
if (!defined('PAINTOPS_PRIVACY_EXPORT_PAGE_SIZE')) {
    define('PAINTOPS_PRIVACY_EXPORT_PAGE_SIZE', 20);
}

function paintops_register_privacy_exporter($exporters) {
    $exporters['paintops'] = [
        'exporter_friendly_name' => 'PaintClarity',
        'callback'               => 'paintops_privacy_exporter',
    ];
    return $exporters;
}
add_filter('wp_privacy_personal_data_exporters', 'paintops_register_privacy_exporter');

/**
 * Everything PaintClarity holds about one email address.
 *
 * Page 1 also emits the customer record and the communication log,
 * which are small and keyed directly on the address. Jobs (and the
 * quotes, invoices and payments hanging off them) are paged.
 */
function paintops_privacy_exporter($email_address, $page = 1) {
    global $wpdb;

    $email = trim((string) $email_address);
    $page  = max(1, (int) $page);
    $items = [];

    if ($email === '') {
        return ['data' => [], 'done' => true];
    }

    $currency = function_exists('paintops_currency_code') ? paintops_currency_code() : 'USD';

    /* ---- Customer record, page 1 only ---------------------------- */
    if ($page === 1) {
        $ctable = paintops_table('customers');
        if ($ctable !== '') {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE email = %s", $ctable, $email));
            if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }

            foreach ((array) $rows as $row) {
                $data = [];
                paintops_privacy_pair($data, 'First name', $row->first_name ?? '');
                paintops_privacy_pair($data, 'Last name', $row->last_name ?? '');
                paintops_privacy_pair($data, 'Email', $row->email ?? '');
                paintops_privacy_pair($data, 'Phone', $row->phone ?? '');
                paintops_privacy_pair($data, 'Service address', $row->service_address ?? '');
                paintops_privacy_pair($data, 'City', $row->service_city ?? '');
                paintops_privacy_pair($data, 'State or region', $row->service_state ?? '');
                paintops_privacy_pair($data, 'Postal code', $row->service_zip ?? '');
                paintops_privacy_pair($data, 'Notes', $row->notes ?? '');
                paintops_privacy_pair($data, 'Record created', $row->created_at ?? '');

                $items[] = [
                    'group_id'          => 'paintops-customer',
                    'group_label'       => 'Customer record',
                    'group_description' => 'The customer record PaintClarity keeps for this email address.',
                    'item_id'           => 'paintops-customer-' . (int) ($row->id ?? 0),
                    'data'              => $data,
                ];
            }
        }

        /* ---- Communication log ----------------------------------- */
        $ltable = paintops_table('comm_log');
        if ($ltable !== '') {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE recipient = %s ORDER BY sent_at DESC LIMIT 500",
                $ltable, $email));
            if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }

            foreach ((array) $rows as $row) {
                $data = [];
                paintops_privacy_pair($data, 'Type', $row->comm_type ?? '');
                paintops_privacy_pair($data, 'Direction', (($row->direction ?? 'out') === 'out') ? 'Sent to customer' : 'Received from customer');
                paintops_privacy_pair($data, 'Subject', $row->subject ?? '');
                paintops_privacy_pair($data, 'Recipient', $row->recipient ?? '');
                paintops_privacy_pair($data, 'Date', $row->sent_at ?? '');
                paintops_privacy_pair($data, 'Note', $row->note ?? '');

                $items[] = [
                    'group_id'          => 'paintops-communications',
                    'group_label'       => 'Communication history',
                    'group_description' => 'A log of quotes, follow-ups and invoices emailed to this address.',
                    'item_id'           => 'paintops-comm-' . (int) ($row->id ?? 0),
                    'data'              => $data,
                ];
            }
        }

        /* ---- Quote requests from the website form ------------------ */
        // Public form submissions (includes/lead-capture.php). Exported
        // whatever state they are in, INCLUDING the ones the spam checks
        // flagged: a request this site decided was junk is still a
        // request this person says they made, and leaving it out of their
        // own export would be the plugin deciding which of their data
        // counts. The IP address the request came from is in here for the
        // same reason, it is theirs.
        $lead_ids = paintops_privacy_lead_ids($email, $lookup_failed);
        if ($lookup_failed) { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }
        if (!empty($lead_ids)) {
            $ltable2  = paintops_table('leads');
            $statuses = function_exists('paintops_lead_statuses') ? paintops_lead_statuses() : [];

            foreach ($lead_ids as $lead_id) {
                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM %i WHERE id = %d LIMIT 1", $ltable2, $lead_id));
                if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }
                if (!$row) {
                    continue;
                }

                $data = [];
                paintops_privacy_pair($data, 'First name', $row->first_name ?? '');
                paintops_privacy_pair($data, 'Last name', $row->last_name ?? '');
                paintops_privacy_pair($data, 'Email', $row->email ?? '');
                paintops_privacy_pair($data, 'Phone', $row->phone ?? '');
                paintops_privacy_pair($data, 'Property address', $row->address ?? '');
                paintops_privacy_pair($data, 'City', $row->city ?? '');
                paintops_privacy_pair($data, 'State or region', $row->state ?? '');
                paintops_privacy_pair($data, 'Postal code', $row->zip ?? '');
                paintops_privacy_pair($data, 'How they asked to be contacted', $row->preferred_contact ?? '');
                paintops_privacy_pair($data, 'What they asked for', wp_strip_all_tags((string) ($row->remarks ?? '')));

                // The owner's own extra questions, exported under the
                // wording the person actually read on the form.
                if (function_exists('paintops_lead_custom_answers')) {
                    foreach (paintops_lead_custom_answers($row) as $q_label => $q_value) {
                        paintops_privacy_pair($data, (string) $q_label, $q_value);
                    }
                }

                $po_status = (string) ($row->status ?? '');
                paintops_privacy_pair($data, 'Status', (string) ($statuses[$po_status] ?? $po_status));
                if ($po_status === 'spam' && function_exists('paintops_lead_spam_reason_label')) {
                    paintops_privacy_pair($data, 'Why it was flagged', paintops_lead_spam_reason_label((string) ($row->spam_reason ?? '')));
                }
                paintops_privacy_pair($data, 'Page it was sent from', $row->source_url ?? '');
                paintops_privacy_pair($data, 'Internet address it came from', $row->submitted_ip ?? '');
                paintops_privacy_pair($data, 'Received', $row->created_at ?? '');

                $items[] = [
                    'group_id'          => 'paintops-leads',
                    'group_label'       => 'Quote requests',
                    'group_description' => 'Requests for a quote sent through the form on this website.',
                    'item_id'           => 'paintops-lead-' . $lead_id,
                    'data'              => $data,
                ];
            }
        }
    }

    /* ---- Jobs, paged --------------------------------------------- */
    $all_job_ids = paintops_privacy_job_ids($email, $lookup_failed);
    if ($lookup_failed) { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }
    $offset      = ($page - 1) * PAINTOPS_PRIVACY_EXPORT_PAGE_SIZE;
    $job_ids     = array_slice($all_job_ids, $offset, PAINTOPS_PRIVACY_EXPORT_PAGE_SIZE);

    foreach ($job_ids as $job_id) {
        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
        if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }
        if (!$job) {
            continue;
        }

        $data = [];
        paintops_privacy_pair($data, 'Job title', $job->jobTitle ?? '');
        paintops_privacy_pair($data, 'Description', wp_strip_all_tags((string) ($job->jobDesc ?? '')));
        paintops_privacy_pair($data, 'Name on the job', trim(($job->custFirst ?? '') . ' ' . ($job->custLast ?? '')));
        paintops_privacy_pair($data, 'Service address', $job->custServiceAddress ?? '');
        paintops_privacy_pair($data, 'City', $job->custServiceCity ?? '');
        paintops_privacy_pair($data, 'State or region', $job->custServiceState ?? '');
        paintops_privacy_pair($data, 'Postal code', $job->custServiceZip ?? '');
        paintops_privacy_pair($data, 'Phone', $job->custPhone ?? '');
        paintops_privacy_pair($data, 'Email', $job->custEmail ?? '');
        paintops_privacy_pair($data, 'Scope notes', wp_strip_all_tags((string) ($job->scope_notes ?? '')));
        paintops_privacy_pair($data, 'Internal notes on the job', wp_strip_all_tags((string) ($job->master_notes ?? '')));
        paintops_privacy_pair($data, 'Status', $job->job_status ?? '');
        paintops_privacy_pair($data, 'Created', $job->created_on ?? '');
        paintops_privacy_pair($data, 'Completed', $job->completed_date ?? '');

        $items[] = [
            'group_id'          => 'paintops-jobs',
            'group_label'       => 'Jobs and requests',
            'group_description' => 'Work requested at, quoted for, or carried out at this customer\'s property.',
            'item_id'           => 'paintops-job-' . $job_id,
            'data'              => $data,
        ];

        /* ---- Quotes on this job ---------------------------------- */
        $etable = paintops_table('estimates');
        $ecols  = paintops_privacy_table_columns($etable, $schema_failed);
        if ($schema_failed) { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }
        $quotes = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE jobID = %d ORDER BY estID ASC", $etable, $job_id));
        if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }

        foreach ((array) $quotes as $q) {
            $data = [];
            paintops_privacy_pair($data, 'Quote title', $q->quoteTitle ?? '');
            paintops_privacy_pair($data, 'Total', $currency . ' ' . number_format_i18n((float) ($q->estTotal ?? 0)));
            paintops_privacy_pair($data, 'Status', $q->status ?? '');
            paintops_privacy_pair($data, 'Created', $q->createdOn ?? '');
            paintops_privacy_pair($data, 'Scope of work', wp_strip_all_tags((string) ($q->estDetails ?? '')));
            paintops_privacy_pair($data, 'Inclusions and exclusions', wp_strip_all_tags((string) ($q->scope_notes ?? '')));

            // The itemized lines as they appeared on the customer's own
            // quote. Part of the document they received, so an export
            // without them is not a copy of what they were sent.
            for ($po_sd = 1; $po_sd <= 5; $po_sd++) {
                $po_col = 'supplyDesc' . $po_sd;
                paintops_privacy_pair($data, 'Line item ' . $po_sd, $q->$po_col ?? '');
            }
            paintops_privacy_pair($data, 'Additional line items', wp_strip_all_tags((string) ($q->supplyExtra ?? '')));

            paintops_privacy_pair($data, 'Accepted on', $q->accepted_date ?? '');
            paintops_privacy_pair($data, 'Declined on', $q->declined_date ?? '');
            // Written by the customer on the public decline form.
            paintops_privacy_pair($data, 'Reason they gave for declining', $q->declined_reason ?? '');

            // Quote-open tracking. This is behavioral data about an
            // identified person: when they first opened their private
            // link and how many times since. Easy to forget it is
            // personal data at all, which is exactly why it belongs here.
            if (in_array('viewed_at', $ecols, true)) {
                paintops_privacy_pair($data, 'First opened the quote', $q->viewed_at ?? '');
            }
            if (in_array('view_count', $ecols, true) && (int) ($q->view_count ?? 0) > 0) {
                paintops_privacy_pair($data, 'Times the quote was opened', (string) (int) $q->view_count);
            }

            // Only present on installs that have run the e-signature
            // migration. These are the audit trail for "I never agreed
            // to that", so they matter in an export.
            if (in_array('accepted_name', $ecols, true)) {
                paintops_privacy_pair($data, 'Signed by (typed name)', $q->accepted_name ?? '');
            }
            if (in_array('accepted_at', $ecols, true)) {
                paintops_privacy_pair($data, 'Signed at', $q->accepted_at ?? '');
            }
            if (in_array('accepted_ip', $ecols, true)) {
                paintops_privacy_pair($data, 'IP address at signing', $q->accepted_ip ?? '');
            }

            $items[] = [
                'group_id'          => 'paintops-quotes',
                'group_label'       => 'Quotes',
                'group_description' => 'Quotes prepared for this customer, including the online acceptance record where one exists.',
                'item_id'           => 'paintops-quote-' . (int) ($q->estID ?? 0),
                'data'              => $data,
            ];
        }

        /* ---- Invoices on this job -------------------------------- */
        $itable = paintops_table('job_invoices');
        if ($itable !== '') {
            $invoices = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE job_id = %d ORDER BY id ASC", $itable, $job_id));
            if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }

            foreach ((array) $invoices as $inv) {
                $data = [];
                paintops_privacy_pair($data, 'Invoice number', $inv->invoice_number ?? '');
                paintops_privacy_pair($data, 'Billed to', $inv->customer_name ?? '');
                paintops_privacy_pair($data, 'Amount', $currency . ' ' . number_format_i18n(((float) ($inv->amount_cents ?? 0)) / 100, 2));
                paintops_privacy_pair($data, 'Status', $inv->status ?? '');
                paintops_privacy_pair($data, 'Message', $inv->message ?? '');
                paintops_privacy_pair($data, 'Created', $inv->created_on ?? '');
                paintops_privacy_pair($data, 'Sent', $inv->sent_at ?? '');
                paintops_privacy_pair($data, 'Paid', $inv->paid_at ?? '');

                $items[] = [
                    'group_id'          => 'paintops-invoices',
                    'group_label'       => 'Invoices',
                    'group_description' => 'Invoices issued to this customer.',
                    'item_id'           => 'paintops-invoice-' . (int) ($inv->id ?? 0),
                    'data'              => $data,
                ];
            }
        }

        /* ---- Payments recorded against this job ------------------ */
        $ptable = paintops_table('job_payments');
        if ($ptable !== '') {
            $payments = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE job_id = %d ORDER BY payment_date ASC", $ptable, $job_id));
            if ($wpdb->last_error !== '') { return new WP_Error('paintops_privacy_export_db', 'Personal data could not be fully read. Repair the database and retry the export.'); }

            foreach ((array) $payments as $pay) {
                $data = [];
                paintops_privacy_pair($data, 'Date', $pay->payment_date ?? '');
                paintops_privacy_pair($data, 'Amount', $currency . ' ' . number_format_i18n((float) ($pay->amount ?? 0), 2));
                paintops_privacy_pair($data, 'Method', $pay->method ?? '');
                paintops_privacy_pair($data, 'Note', $pay->note ?? '');

                $items[] = [
                    'group_id'          => 'paintops-payments',
                    'group_label'       => 'Payments',
                    'group_description' => 'Payments this customer made against their jobs.',
                    'item_id'           => 'paintops-payment-' . (int) ($pay->id ?? 0),
                    'data'              => $data,
                ];
            }
        }
    }

    $done = ($offset + PAINTOPS_PRIVACY_EXPORT_PAGE_SIZE) >= count($all_job_ids);

    return ['data' => $items, 'done' => $done];
}

/* =====================================================================
 * 5. ERASER  (Tools > Erase Personal Data)
 * ===================================================================== */

/**
 * What an erased text field is replaced with where a blank would make a
 * screen look broken (a job list with no name at all reads as a bug).
 */
if (!defined('PAINTOPS_PRIVACY_REDACTED')) {
    define('PAINTOPS_PRIVACY_REDACTED', 'Removed');
}

function paintops_register_privacy_eraser($erasers) {
    $erasers['paintops'] = [
        'eraser_friendly_name' => 'PaintClarity',
        'callback'             => 'paintops_privacy_eraser',
    ];
    return $erasers;
}
add_filter('wp_privacy_personal_data_erasers', 'paintops_register_privacy_eraser');

/**
 * Remove one customer's identifying details from PaintClarity.
 *
 * DELETED OUTRIGHT: the communication log. It is an append-only record
 * of emails sent, it carries the address itself, and nothing legal
 * requires keeping it. Also the quote requests this person sent through
 * the website form, for the same reason: an inquiry is not a financial
 * record, so nothing exempts it from an erasure request.
 *
 * ANONYMIZED IN PLACE: customers, jobs, quotes and invoices. The rows
 * survive with their money and dates intact and their names, addresses,
 * phone numbers, email addresses, typed signature and signing IP
 * cleared. This is deliberate. Wiping the rows would take the
 * contractor's invoices and payment history with them, which tax law in
 * both the US and the EU requires them to keep, and which GDPR
 * Art. 17(3)(b) explicitly exempts from an erasure request.
 *
 * ALSO KILLED: the public_token on every affected quote and invoice, so
 * any customer link still sitting in an inbox stops resolving.
 *
 * LEFT ALONE, and reported as retained: job photos. They are work
 * product, a plugin should not delete a contractor's site photos on its
 * own initiative, and the site owner is told where to look.
 *
 * Runs in a single pass and reports done. Pagination would be actively
 * unsafe here: the first write clears the very email address the next
 * page would search on, so page two would find nothing and silently
 * report success over a half-finished erasure.
 */
/** @return int|false A zero is already revoked; false is a failed database write. */
function paintops_delete_color_share_option(int $job_id) {
    global $wpdb;
    if ($job_id < 1) { return false; }
    $key = 'paintops_color_share_' . $job_id;
    $deleted = $wpdb->delete($wpdb->options, ['option_name'=>$key], ['%s']);
    wp_cache_delete($key, 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete('alloptions', 'options');
    return $deleted;
}

/** Stop on failed SQL without claiming untouched data was erased. */
function paintops_privacy_erase_db_failure(bool $removed): array {
    return ['items_removed'=>$removed, 'items_retained'=>true, 'messages'=>['Some personal data could not be removed because of a database error. Contact details needed to retry were kept where removal was incomplete. Repair the database and retry erasure. Already removed data was not restored.'], 'done'=>true];
}

function paintops_privacy_eraser($email_address, $page = 1) {
    global $wpdb;

    $email    = trim((string) $email_address);
    $removed  = false;
    $retained = false;
    $messages = [];

    if ($email === '' || (int) $page > 1) {
        return [
            'items_removed'  => false,
            'items_retained' => false,
            'messages'       => [],
            'done'           => true,
        ];
    }

    if (function_exists('paintops_quarantine_erase')) {
        $quarantine = paintops_quarantine_erase($email);
        if (is_wp_error($quarantine)) {
            $data = $quarantine->get_error_data();
            return ['items_removed'=>(bool) ($data['items_removed'] ?? false), 'items_retained'=>true, 'messages'=>[$quarantine->get_error_message()], 'done'=>true];
        }
        $removed = (bool) $quarantine;
    }

    // Collect every id FIRST. Nothing below may run before this, because
    // the updates clear the fields these lookups match on.
    $customer_ids = paintops_privacy_customer_ids($email);
    if ($wpdb->last_error !== '') {
        return ['items_removed'=>$removed, 'items_retained'=>true, 'messages'=>['Customer details could not be checked. Customer contact details were not anonymized. Repair the database and retry erasure.'], 'done'=>true];
    }
    $job_ids = paintops_privacy_job_ids($email, $job_lookup_failed);
    if ($job_lookup_failed) {
        return ['items_removed'=>$removed, 'items_retained'=>true, 'messages'=>['Job color links could not be checked. Customer contact details were not anonymized. Repair the database and retry erasure.'], 'done'=>true];
    }
    // Revoke before anonymization so failures retain the identifiers needed for retry.
    foreach ($job_ids as $jid) {
        $deleted = paintops_delete_color_share_option((int) $jid);
        if ($deleted === false) {
            return ['items_removed'=>$removed, 'items_retained'=>true, 'messages'=>['A customer color link could not be revoked. Customer contact details were kept so erasure can be retried. Repair the database and retry erasure.'], 'done'=>true];
        }
        $removed = $deleted > 0 || $removed;
    }
    // Collected here with the rest and for the same reason. This one
    // matters twice over: paintops_privacy_lead_ids() finds phone-only
    // quote requests by reading the phone off the CUSTOMER record, and
    // the customer anonymize step below clears that phone. Look leads up
    // after it and the phone-only ones are invisible.
    $lead_ids = paintops_privacy_lead_ids($email, $lookup_failed);
    if ($lookup_failed) { return paintops_privacy_erase_db_failure($removed); }

    /* ---- Communication log: delete --------------------------------- */
    $ltable = paintops_table('comm_log');
    if ($ltable !== '') {
        $deleted = $wpdb->delete($ltable, ['recipient' => $email], ['%s']);
        if ($deleted === false) { return paintops_privacy_erase_db_failure($removed); }
        if ($deleted) {
            $removed = true;
        }
    }

    /* ---- Quote requests from the website form: delete -------------- */
    // A real delete, not an anonymize, and this is the one place in this
    // function where that is the clearly correct answer. A quote request
    // is an inquiry, not a financial record. No tax rule anywhere
    // requires a business to keep the ones it never quoted, so the
    // exemption that keeps the invoices does not reach these.
    //
    // A request that WAS converted leaves its job behind, anonymized
    // along with every other job above. What goes is the note saying the
    // job started life as a form submission on a particular day from a
    // particular address, which is exactly the part that is about the
    // person rather than about the work.
    $lead_table = paintops_table('leads');
    if ($lead_table !== '' && !empty($lead_ids)) {
        foreach ($lead_ids as $lead_id) {
            $changed = $wpdb->delete($lead_table, ['id' => (int) $lead_id], ['%d']);
            if ($changed === false) { return paintops_privacy_erase_db_failure($removed); }
            if ($changed > 0) { $removed = true; }
        }
    }

    /* ---- Quotes: clear the signature trail, kill the link ---------- */
    $etable   = paintops_table('estimates');
    $quote_n  = 0;
    if ($etable !== '' && !empty($job_ids)) {
        $fields = paintops_privacy_filter_columns($etable, [
            'accepted_name' => '',
            'accepted_ip'   => '',
            // The customer's OWN WORDS when they turned the quote down
            // (written by them on the public decline form), so it is their
            // content, not the contractor's business record. It goes.
            'declined_reason' => '',
            'public_token'  => null,
        ], $schema_failed);
        if ($schema_failed) { return paintops_privacy_erase_db_failure($removed); }

        if (!empty($fields)) {
            foreach ($job_ids as $jid) {
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT estID FROM %i WHERE jobID = %d", $etable, $jid));
                if ($wpdb->last_error !== '') { return paintops_privacy_erase_db_failure($removed); }
                foreach ((array) $ids as $eid) {
                    $changed = $wpdb->update($etable, $fields, ['estID' => (int) $eid], null, ['%d']);
                    if ($changed === false) { return paintops_privacy_erase_db_failure($removed); }
                    if ($changed > 0) { $removed = true; }
                    $quote_n++;
                }
            }
        }
    }

    /* ---- Invoices: anonymize, kill the link ------------------------ */
    $itable  = paintops_table('job_invoices');
    $inv_n   = 0;
    if ($itable !== '' && !empty($job_ids)) {
        $fields = paintops_privacy_filter_columns($itable, [
            'customer_name' => PAINTOPS_PRIVACY_REDACTED,
            'public_token'  => null,
        ], $schema_failed);
        if ($schema_failed) { return paintops_privacy_erase_db_failure($removed); }

        if (!empty($fields)) {
            foreach ($job_ids as $jid) {
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM %i WHERE job_id = %d", $itable, $jid));
                if ($wpdb->last_error !== '') { return paintops_privacy_erase_db_failure($removed); }
                foreach ((array) $ids as $iid) {
                    $changed = $wpdb->update($itable, $fields, ['id' => (int) $iid], null, ['%d']);
                    if ($changed === false) { return paintops_privacy_erase_db_failure($removed); }
                    if ($changed > 0) { $removed = true; }
                    $inv_n++;
                }
            }
        }
    }

    if ($quote_n > 0 || $inv_n > 0) {
        $retained   = true;
        $messages[] = sprintf(
            'PaintClarity anonymized %d quote%s and %d invoice%s for this customer rather than deleting them. The names, addresses, phone numbers, typed signatures and signing IP addresses are gone; the amounts and dates remain, because tax rules in most countries require a business to keep its invoices and payment records, and data protection law allows keeping them for that reason. Any customer quote or invoice link that was sent to this address no longer works.',
            $quote_n, ($quote_n === 1 ? '' : 's'),
            $inv_n,   ($inv_n   === 1 ? '' : 's')
        );
    }

    /* ---- Free-text notes: flagged, never auto-cleared -------------- */
    // Scope notes and internal job notes are the contractor's own record
    // of the work and are kept, but a person can be named inside free
    // text and no automated pass can tell. Say so rather than let the
    // site owner assume the erase was exhaustive.
    if (!empty($job_ids)) {
        $nt = paintops_table('jobs');
        $nc = paintops_privacy_table_columns($nt, $schema_failed);
        if ($schema_failed) { return paintops_privacy_erase_db_failure($removed); }
        $parts = [];
        foreach (['scope_notes', 'master_notes'] as $col) {
            if (in_array($col, $nc, true)) {
                $parts[] = "(" . $col . " <> '' AND " . $col . " IS NOT NULL)";
            }
        }
        if (!empty($parts)) {
            $id_csv = implode(',', array_map('intval', $job_ids));
            $n_notes = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM `" . esc_sql($nt) . "` WHERE id IN ({$id_csv}) AND (" . implode(' OR ', $parts) . ")"
            );
            if ($wpdb->last_error !== '') { return paintops_privacy_erase_db_failure($removed); }
            if ($n_notes > 0) {
                $retained   = true;
                $messages[] = sprintf(
                    'PaintClarity kept the scope and internal notes on %d of this customer\'s job%s. Those are your own record of the work, so they are not cleared automatically, but free text can name a person anywhere inside it. Worth a read if this request needs to be thorough.',
                    $n_notes, ($n_notes === 1 ? '' : 's')
                );
            }
        }
    }

    /* ---- Job photos: flagged, never auto-deleted ------------------- */
    $phtable = paintops_table('job_photos');
    if ($phtable !== '' && !empty($job_ids)) {
        $ph_ids   = implode(',', array_map('intval', $job_ids));
        $ph_count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM `" . esc_sql($phtable) . "` WHERE job_id IN ({$ph_ids})"
        );
        if ($wpdb->last_error !== '') { return paintops_privacy_erase_db_failure($removed); }

        if ($ph_count > 0) {
            $retained   = true;
            $messages[] = sprintf(
                'PaintClarity did not delete %d job photo%s attached to this customer\'s work. Site photos are the contractor\'s own work record, they can show the property, and some carry GPS coordinates from the camera that took them, so removing them is a judgment call rather than an automatic one. Review them under Jobs if they need to go.',
                $ph_count, ($ph_count === 1 ? '' : 's')
            );
        }
    }

    // Clear retry identifiers only after dependent records have been handled.
    /* ---- Jobs: anonymize the denormalized customer copy ------------ */
    $jtable = paintops_table('jobs');
    if ($jtable !== '' && !empty($job_ids)) {
        $fields = paintops_privacy_filter_columns($jtable, [
            'custFirst'          => '',
            'custLast'           => PAINTOPS_PRIVACY_REDACTED,
            'custEmail'          => '',
            'custPhone'          => '',
            'custServiceAddress' => '',
            'custServiceCity'    => '',
            'custServiceZip'     => '',
            'custServiceState'   => '',
        ], $schema_failed);
        if ($schema_failed) { return paintops_privacy_erase_db_failure($removed); }

        if (!empty($fields)) {
            $fields['updated_on'] = paintops_db_now();
            foreach ($job_ids as $jid) {
                $changed = $wpdb->update($jtable, $fields, ['id' => $jid], null, ['%d']);
                if ($changed === false) { return paintops_privacy_erase_db_failure($removed); }
                if ($changed > 0) { $removed = true; }
            }
        }
    }

    /* ---- Customer records: anonymize ------------------------------- */
    $ctable = paintops_table('customers');
    if ($ctable !== '' && !empty($customer_ids)) {
        $fields = paintops_privacy_filter_columns($ctable, [
            'first_name'      => '',
            'last_name'       => PAINTOPS_PRIVACY_REDACTED,
            'email'           => '',
            'phone'           => '',
            'phone_digits'    => '',
            'service_address' => '',
            'service_city'    => '',
            'service_zip'     => '',
            'service_state'   => '',
            'notes'           => '',
        ], $schema_failed);
        if ($schema_failed) { return paintops_privacy_erase_db_failure($removed); }

        if (!empty($fields)) {
            foreach ($customer_ids as $cid) {
                $changed = $wpdb->update($ctable, $fields, ['id' => $cid], null, ['%d']);
                if ($changed === false) { return paintops_privacy_erase_db_failure($removed); }
                if ($changed > 0) { $removed = true; }
            }
        }
    }

    return [
        'items_removed'  => $removed,
        'items_retained' => $retained,
        'messages'       => $messages,
        'done'           => true,
    ];
}

/* =====================================================================
 * 6. SUGGESTED PRIVACY POLICY TEXT
 * ===================================================================== */

/**
 * Register suggested wording for the site's own privacy policy.
 *
 * This appears under Settings > Privacy > Policy Guide, where the site
 * owner can copy what applies to them into their published policy. It
 * is deliberately written for a painting contractor to hand to their
 * customers, not for a developer, and it names the third parties that
 * can receive data so the owner is not left guessing.
 */
function paintops_privacy_policy_content(): void {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }

    // Core throws a _doing_it_wrong notice if this is called outside
    // wp-admin. The hook below is admin_init, which normally guarantees
    // that, but admin_init is fired by hand often enough (WP-CLI, other
    // plugins bootstrapping, test harnesses) that the guard is worth it.
    if (!is_admin()) {
        return;
    }

    $c  = '<h2>' . esc_html('What PaintClarity stores') . '</h2>';
    $c .= '<p>' . esc_html('PaintClarity runs our painting business inside this website. When you ask us for a quote or we carry out work for you, it stores your name, email address, phone number and the address of the property, along with the quote, the scope of work, any invoices, and the payments recorded against them. It keeps a log of the quotes, follow-ups and invoices we have emailed you. Photos our crew takes of the work are stored with the job, and some cameras add the location where the photo was taken.') . '</p>';

    $c .= '<p>' . esc_html('If you accept a quote online, we record the name you typed as your signature, the date and time, and the IP address it came from. This exists so both sides have a record of what was agreed.') . '</p>';

    $c .= '<h2>' . esc_html('How long we keep it') . '</h2>';
    $c .= '<p>' . esc_html('Quotes, invoices and payment records are kept for as long as tax and accounting rules require us to keep our books, which is several years. Other details are kept while you are a customer and for a reasonable period afterwards.') . '</p>';

    $c .= '<h2>' . esc_html('Who else can see it') . '</h2>';
    $c .= '<p>' . esc_html('Your details stay in this website\'s own database. They are not sold or shared for marketing. Depending on which features we have switched on, limited information may be sent to:') . '</p>';
    $c .= '<ul>';
    $c .= '<li>' . esc_html('Stripe, if you pay a deposit or an invoice online, to process the card payment.') . '</li>';
    $c .= '<li>' . esc_html('Google Maps, if we use address lookup, which sends the address text we type to Google.') . '</li>';
    $c .= '<li>' . esc_html('OpenAI, if we use the AI helpers to draft a description of work or read a receipt. The text or photo involved is sent to them and the result comes back; they are based in the United States.') . '</li>';
    $c .= '</ul>';

    $c .= '<h2>' . esc_html('Your quote and invoice links') . '</h2>';
    $c .= '<p>' . esc_html('The quote and invoice links we email you are private addresses that do not require a password. They are blocked from search engines. Please treat them as you would any other private link and avoid posting them publicly.') . '</p>';

    $c .= '<h2>' . esc_html('Seeing or removing your details') . '</h2>';
    $c .= '<p>' . esc_html('You can ask us for a copy of what we hold about you, or ask us to remove it. Where we are required to keep the financial record of work we did, we will remove your personal details from it rather than delete the record itself.') . '</p>';

    wp_add_privacy_policy_content('PaintClarity', wp_kses_post($c));
}
add_action('admin_init', 'paintops_privacy_policy_content');

/* =====================================================================
 * 7. OPTIONAL RETENTION LIMITS
 * ===================================================================== */

/**
 * The three privacy settings, all of which are OFF when zero, and all of
 * which default to zero.
 *
 * Off by default is not laziness. A US shop with no European customers
 * has no reason to want any of this, and a plugin update that quietly
 * started deleting their communication history or breaking quote links
 * they had already emailed out would be a genuine betrayal. The owner
 * turns these on when they have a reason to.
 */
function paintops_privacy_settings(): array {
    $saved = get_option('paintops_privacy', []);
    if (!is_array($saved)) {
        $saved = [];
    }

    return [
        // Delete emailed-communication log rows older than this many
        // months. The log holds recipient addresses and nothing a tax
        // authority wants, so a real delete is appropriate.
        'comm_log_months'  => max(0, (int) ($saved['comm_log_months'] ?? 0)),

        // Clear the IP address captured when a quote was signed online,
        // once the signature is this many months old. The IP exists to
        // settle a dispute; past the window where one can arise it is
        // just a retained identifier. The typed name and timestamp stay,
        // so the acceptance record itself survives.
        //
        // ALSO covers the IP recorded against a quote request from the
        // website form (includes/lead-privacy.php, which reads this same
        // number and does its own clearing, because it owns that table).
        // One control rather than two: a shop that wants to stop keeping
        // one kind of visitor IP wants to stop keeping the other, and the
        // form's flood cap only ever looks at the last hour, so clearing
        // old ones costs it nothing.
        'accept_ip_months' => max(0, (int) ($saved['accept_ip_months'] ?? 0)),

        // Stop serving a customer quote or invoice page once the record
        // is this many days old. Separate from the quote's own price
        // validity window: an expired quote currently still RENDERS,
        // showing the customer's name, address and pricing to anyone
        // holding the link, however old it is.
        'link_expiry_days' => max(0, (int) ($saved['link_expiry_days'] ?? 0)),
    ];
}

/**
 * Daily housekeeping. Does nothing at all unless the owner has set a
 * retention window, which is the default.
 */
function paintops_privacy_retention_run(): void {
    global $wpdb;
    $s = paintops_privacy_settings();

    if ($s['comm_log_months'] > 0) {
        $table = paintops_table('comm_log');
        if ($table !== '') {
            // Local, not UTC: sent_at is written with current_time('mysql').
            // See paintops_window_start(); this site carried the mismatch from
            // 1.2.052 and it rounded away against a months-long window.
            $cutoff = paintops_window_start('-' . $s['comm_log_months'] . ' months');
            $wpdb->query($wpdb->prepare(
                "DELETE FROM %i WHERE sent_at < %s", $table, $cutoff));
        }
    }

    if ($s['accept_ip_months'] > 0) {
        $table = paintops_table('estimates');
        $cols  = paintops_privacy_table_columns($table);
        if ($table !== '' && in_array('accepted_ip', $cols, true) && in_array('accepted_at', $cols, true)) {
            $cutoff = paintops_window_start('-' . $s['accept_ip_months'] . ' months');
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET accepted_ip = '' WHERE accepted_ip <> '' AND accepted_ip IS NOT NULL AND accepted_at IS NOT NULL AND accepted_at < %s",
                $table, $cutoff));
        }
    }
}
add_action('paintops_privacy_retention', 'paintops_privacy_retention_run');

/**
 * Keep the daily event scheduled. Cheap no-op once it exists.
 */
function paintops_privacy_schedule_retention(): void {
    if (!wp_next_scheduled('paintops_privacy_retention')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'paintops_privacy_retention');
    }
}
add_action('init', 'paintops_privacy_schedule_retention');

/* =====================================================================
 * 8. OPTIONAL EXPIRY ON CUSTOMER DOCUMENT LINKS
 * ===================================================================== */

/**
 * Is a customer document past the owner's link expiry window?
 *
 * $created is the record's creation timestamp in MySQL format. Returns
 * false whenever the feature is off or the date is unusable, so a bad
 * value can never lock a customer out of a live quote.
 */
function paintops_public_link_is_expired($created): bool {
    $s = paintops_privacy_settings();
    if ($s['link_expiry_days'] <= 0) {
        return false;
    }

    $created = trim((string) $created);
    if ($created === '' || $created === '0000-00-00 00:00:00') {
        return false;
    }

    $ts = strtotime($created);
    if (!$ts) {
        return false;
    }

    return (current_time('timestamp') - $ts) > ($s['link_expiry_days'] * DAY_IN_SECONDS);
}

/**
 * The message shown in place of an expired document. Deliberately says
 * nothing about the customer, the amount, or whether the record exists.
 */
function paintops_public_link_expired_html(): string {
    return '<h1>This link has expired</h1><p>For privacy, links to quotes and invoices stop working after a while. Please reply to the email it came in, or give us a call, and we will send it again; a fresh send makes the link work again.</p>';
}

/**
 * The date a public link's privacy window counts from: the LAST time the
 * document was sent, not the day it was created. The expired page told the
 * customer to ask for a new link, and resending gave them the same expired
 * one because expiry ran from createdOn (audit 2026-09-29). Now a resend
 * (quote email or text, follow-up, invoice email or reminder) restarts the
 * window without the owner having to know to Replace Quote.
 */
function paintops_public_link_anchor(string $created, string $kind, int $id): string {
    global $wpdb;
    if ($id <= 0 || !function_exists('paintops_table')) {
        return $created;
    }
    if ($kind === 'invoice') {
        $last = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(sent_at) FROM %i WHERE invoice_id = %d AND comm_type IN ('invoice_email', 'reminder_email')",
            paintops_table('comm_log'), $id));
    } else {
        $last = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(sent_at) FROM %i WHERE estimate_id = %d AND comm_type IN ('quote_email', 'quote_text', 'followup_email')",
            paintops_table('comm_log'), $id));
    }
    $last = trim((string) $last);
    if ($last !== '' && strtotime($last) > (int) strtotime($created)) {
        return $last;
    }
    return $created;
}

/* =====================================================================
 * 9. THE SETTINGS SCREEN
 * ===================================================================== */

/**
 * Save handler for the Privacy section. Called from the top of
 * paintops_render_settings_page() alongside the other handlers there.
 */
function paintops_handle_privacy_settings_save(): void {
    if (!isset($_POST['paintops_save_privacy']) || !check_admin_referer('paintops_save_privacy_action')) {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }

    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- each value is cast to a number, sanitization not applicable
    $comm  = max(0, min(120, (int) ($_POST['paintops_privacy_comm_log_months'] ?? 0)));
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- numeric cast
    $ip    = max(0, min(120, (int) ($_POST['paintops_privacy_accept_ip_months'] ?? 0)));
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- numeric cast
    $links = max(0, min(3650, (int) ($_POST['paintops_privacy_link_expiry_days'] ?? 0)));

    update_option('paintops_privacy', [
        'comm_log_months'  => $comm,
        'accept_ip_months' => $ip,
        'link_expiry_days' => $links,
    ]);

    echo '<div class="notice notice-success"><p>Privacy settings saved.</p></div>';
}

/**
 * The Privacy and Customer Data section on the Settings page.
 *
 * Written to be read by a painting contractor, not a lawyer. Every
 * control says what turning it on will actually do to their records,
 * because the honest answer to "should I switch this on?" depends
 * entirely on whether they have customers in Europe, and they are the
 * only one who knows that.
 */
function paintops_render_privacy_settings_section(): void {
    $s = paintops_privacy_settings();

    $on = [];
    if ($s['comm_log_months'] > 0)  { $on[] = 'log ' . $s['comm_log_months'] . 'mo'; }
    if ($s['accept_ip_months'] > 0) { $on[] = 'IPs ' . $s['accept_ip_months'] . 'mo'; }
    if ($s['link_expiry_days'] > 0) { $on[] = 'links ' . $s['link_expiry_days'] . 'd'; }
    $meta = empty($on) ? 'Defaults' : implode(', ', $on);

    echo wp_kses(
        '<details class="paintops-settings-section"><summary>Privacy &amp; Customer Data'
        . paintops_settings_summary_right(esc_html($meta))
        . '</summary><div class="paintops-settings-body">',
        paintops_kses_allowed_html(),
        paintops_kses_protocols()
    );

    echo '<div class="paintops-settings-info"><strong>You probably do not need to change anything here.</strong> These three limits are off, and a shop working only in the United States can leave them that way. They exist for businesses with customers in Europe or the UK, where a customer can ask what you hold about them and ask you to remove it.</div>';

    echo '<p class="description" style="margin:0 0 14px;">Two things are already handled for you and need no setting. Quote and invoice pages are blocked from search engines, so a link that gets forwarded or posted somewhere cannot end up in Google. And under <strong>Tools &rarr; Export Personal Data</strong> and <strong>Tools &rarr; Erase Personal Data</strong>, WordPress can now search PaintClarity: type a customer\'s email address and it will collect their record, jobs, quotes, invoices, payments and the emails you sent them, or remove their details from all of it.</p>';

    echo '<div class="paintops-settings-info"><strong>What "erase" does to your books.</strong> It does not delete quotes, invoices or payments. It strips the name, address, phone, email, typed signature and IP address out of them and leaves the amounts and dates alone, because you are required to keep your financial records for several years and removing a customer\'s details does not change that. Any quote or invoice link you had sent that customer stops working. Job photos are left for you to review yourself.</div>';

    echo '<form method="post">';
    paintops_nonce_field('paintops_save_privacy_action');
    echo '<table class="form-table" role="presentation"><tbody>';

    echo '<tr><th scope="row"><label for="paintops_privacy_comm_log_months">Delete the email log after</label></th><td>';
    echo '<input type="number" min="0" max="120" step="1" id="paintops_privacy_comm_log_months" name="paintops_privacy_comm_log_months" value="' . esc_attr((string) $s['comm_log_months']) . '" class="small-text"> months ';
    echo '<span class="description">(0 = keep forever)</span>';
    echo '<p class="description">The Communication box on each job lists the quotes, follow-ups and invoices you emailed, and stores the address each went to. Setting a number here clears out entries older than that. You will lose the "did we already follow up?" history for those older jobs, which is the tradeoff.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_privacy_accept_ip_months">Forget visitor IP addresses after</label></th><td>';
    echo '<input type="number" min="0" max="120" step="1" id="paintops_privacy_accept_ip_months" name="paintops_privacy_accept_ip_months" value="' . esc_attr((string) $s['accept_ip_months']) . '" class="small-text"> months ';
    echo '<span class="description">(0 = keep forever)</span>';
    echo '<p class="description">When a customer accepts a quote online, PaintClarity records the name they typed, the time, and the internet address it came from. The IP is there to back you up in a dispute. Once a job is old enough that no dispute is coming, it is just an identifier sitting in your database. This clears only the IP; the typed name and the date stay, so your acceptance record survives intact. If you use the quote request form on your website, this also clears the address each request came from, and the form\'s junk-request checks are unaffected because they only ever look at the last hour.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_privacy_link_expiry_days">Quote and invoice links stop working after</label></th><td>';
    echo '<input type="number" min="0" max="3650" step="1" id="paintops_privacy_link_expiry_days" name="paintops_privacy_link_expiry_days" value="' . esc_attr((string) $s['link_expiry_days']) . '" class="small-text"> days ';
    echo '<span class="description">(0 = never expire)</span>';
    echo '<p class="description"><strong>Be careful with this one.</strong> It applies to links you have <em>already</em> sent, not just new ones, so a low number can break a quote a customer is looking at right now. It is measured from the last time the quote or invoice was emailed (or from its creation if it was never sent), so sending a fresh copy starts the clock again. A customer who opens an expired link is told to get in touch for a current copy, and nothing about them or the amount is shown. Note this is separate from the quote validity window under Business settings, which only stops the Accept button and still lets the customer see the quote.</p>';
    echo '</td></tr>';

    echo '</tbody></table>';
    echo '<p style="margin:0;"><button type="submit" name="paintops_save_privacy" value="1" class="button button-primary">Save</button></p>';
    echo '</form>';

    echo '<p class="description" style="margin:14px 0 0;">Suggested wording for your own privacy policy, covering what PaintClarity stores and who else sees it, is waiting under <strong>Settings &rarr; Privacy &rarr; Policy Guide</strong>. It is a starting point written for a painting business, not legal advice.</p>';

    echo '</div></details>';
}

/** A stripped Free install must not treat an unavailable private link as its home page. */
function paintops_handle_missing_shared_colors(): void {
    if (function_exists('paintops_handle_shared_colors') || !isset($_GET['paintops_colors'])) { return; }
    nocache_headers();
    header('Cache-Control: no-store, private, max-age=0', true);
    header('X-Robots-Tag: noindex, nofollow, noarchive', true);
    header('Referrer-Policy: no-referrer', true);
    header('X-Content-Type-Options: nosniff', true);
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'", true);
    header('Content-Type: text/html; charset=' . get_bloginfo('charset'), true);
    status_header(404);
    echo '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><title>Link unavailable</title></head><body><p>This link is unavailable. Please ask your painter for a new link.</p></body></html>';
    exit;
}
add_action('template_redirect', 'paintops_handle_missing_shared_colors', -11);

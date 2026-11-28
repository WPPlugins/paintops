<?php
// Plugin Check / PHPCS: category-level exclusions with reasons.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- PaintClarity keeps its records in its own custom tables; this file is the one place that creates and migrates them (dbDelta plus SHOW COLUMNS guarded ALTERs), which is inherently direct schema work.
/**
 * PaintClarity - Schema and migrations
 *
 * paintops_install() (dbDelta for every cs_ table), paintops_migrate_missing_columns()
 * (additive, SHOW COLUMNS guarded, never drops a shipped column), the option
 * seeder, and the one-shot migrations that run from inside paintops_install().
 * The activation hook, the deactivation hook and paintops_maybe_install_or_upgrade()
 * stay in paintops.php and call into here by name. Moved out of paintops.php on
 * 2026-09-29 (see defaults.php for why). Function bodies are byte-identical to
 * where they came from. Required at top level from paintops.php right after the
 * constants: the activation hook fires in the very request that first includes
 * the main file, after plugins_loaded has already passed, so anything required
 * from inside the plugins_loaded closure would not exist yet.
 */
if (!defined('ABSPATH')) { exit; }

/**
 * Clear a stored 1099 threshold that is only there because it was the old
 * shipped default.
 *
 * Until 2026-09-19 the threshold was a plain option defaulting to $600, and
 * the Vendors form wrote it back on EVERY vendor save, so most sites have
 * 60000 sitting in the database without anyone having chosen it. Left alone,
 * that stale value would override the new statutory $2,000 and quietly
 * under-report who needs a 1099 for 2026.
 *
 * Only the exact old default is cleared, and only once. A site that genuinely
 * typed some other figure keeps it, and a site that clears this and then wants
 * a fixed number can type one, which sticks.
 */
function paintops_migrate_1099_threshold(): void {
    if (get_option('paintops_1099_threshold_migrated_2026')) {
        return;
    }
    if ((int) get_option('paintops_1099_threshold_cents', 0) === 60000) {
        delete_option('paintops_1099_threshold_cents');
    }
    update_option('paintops_1099_threshold_migrated_2026', 1);
}

/**
 * One-time migration: Job Categories used to carry their own "Quote note"
 * (a fixed reminder auto-injected into every quote/email for that
 * category, e.g. "paint colors must be confirmed"). That's now redundant
 * with Situational Clauses, same idea (a reusable reminder, optionally
 * on by default) but editable per quote instead of silently baked in.
 *
 * Runs once per site (guarded by the paintops_quote_notes_migrated
 * option, set at the end) as part of paintops_install() so it fires
 * automatically the first time a site upgrades to the version that
 * removed the old field, any category quote_note still holding text
 * gets carried forward as a new default-on situational clause instead of
 * just silently vanishing.
 */
function paintops_migrate_category_quote_notes_to_situational(): void {
    if (get_option('paintops_quote_notes_migrated', false)) {
        return;
    }

    $categories = paintops_job_categories();
    $clauses = paintops_scope_situational_clauses();
    $next_id = empty($clauses) ? 1 : max(array_keys($clauses)) + 1;
    $migrated_any = false;

    foreach ($categories as $cat_id => $cat) {
        $note = trim((string) ($cat['quote_note'] ?? ''));
        if ($note === '') {
            continue;
        }

        // Both starter categories shipped the same note so migrating each one made two identical clauses that then printed the same paragraph twice on every quote.
        $note_already_exists = false;
        foreach ($clauses as $existing_clause) {
            if (trim((string) ($existing_clause['disclaimer'] ?? '')) === $note) {
                $note_already_exists = true;
                break;
            }
        }
        if ($note_already_exists) {
            $categories[$cat_id]['quote_note'] = '';
            $migrated_any = true;
            continue;
        }

        $clauses[$next_id] = [
            'label'       => ($cat['name'] ?? 'Category') . ' Note',
            'disclaimer'  => $note,
            'default_on'  => true,
        ];
        $next_id++;
        $categories[$cat_id]['quote_note'] = '';
        $migrated_any = true;
    }

    if ($migrated_any) {
        update_option('paintops_scope_situational', $clauses);
        update_option('paintops_job_categories', $categories);
    }

    update_option('paintops_quote_notes_migrated', 1);
}

// One-time cleanup for sites that already ran the migration above before it skipped duplicate texts and so carry two identical clauses that print the same paragraph twice on every new quote.
function paintops_dedupe_situational_clauses(): void {
    if (get_option('paintops_situational_deduped', false)) {
        return;
    }
    $saved = get_option('paintops_scope_situational', null);
    if (is_array($saved) && !empty($saved)) {
        $seen_texts = [];
        $removed_any = false;
        foreach ($saved as $clause_key => $clause) {
            $clause_text = trim((string) ($clause['disclaimer'] ?? ''));
            if ($clause_text !== '' && isset($seen_texts[$clause_text])) {
                unset($saved[$clause_key]);
                $removed_any = true;
                continue;
            }
            $seen_texts[$clause_text] = true;
        }
        if ($removed_any) {
            update_option('paintops_scope_situational', $saved);
        }
    }
    paintops_scrub_repeated_scope_paragraphs();
    update_option('paintops_situational_deduped', 1);
}

/**
 * One-time seed: Scope Components used to not exist at all, so any site
 * that installed PaintClarity before this shipped already has its own
 * "Residential Painting"/"Commercial Painting" categories saved to the
 * paintops_job_categories option with an empty scope_components list,
 * paintops_seed_default_options() only ever writes that option once, on
 * a brand-new install, so those sites would never pick up the new
 * starter checklist on their own. This runs once (guarded by the
 * paintops_scope_components_seeded option) and copies the starter
 * checklist from paintops_default_job_categories() into any *existing*
 * category that shares the same numeric ID and doesn't already have
 * components of its own, so a business's first category (usually the
 * old #1/#2) gets a real starting checklist instead of staying empty
 * forever, while anything already customized here is left untouched.
 */
function paintops_migrate_default_category_scope_components(): void {
    if (get_option('paintops_scope_components_seeded', false)) {
        return;
    }

    $categories = get_option('paintops_job_categories', null);
    if (is_array($categories)) {
        $defaults = paintops_default_job_categories();
        $changed = false;

        foreach ($categories as $cat_id => $cat) {
            $existing_components = is_array($cat) ? ($cat['scope_components'] ?? []) : [];
            if (!empty($existing_components)) {
                continue; // already has its own checklist, don't touch it
            }
            if (!empty($defaults[$cat_id]['scope_components'])) {
                $categories[$cat_id]['scope_components'] = $defaults[$cat_id]['scope_components'];
                $changed = true;
            }
        }

        if ($changed) {
            update_option('paintops_job_categories', $categories);
        }
    }

    update_option('paintops_scope_components_seeded', 1);
}

/**
 * Create or update the PaintClarity database tables.
 */
/*
 * NO SQL COMMENTS INSIDE THE CREATE TABLE STRINGS (2026-09-29 audit, P1).
 * dbDelta() explodes its input on ';' before it parses anything, so a
 * "-- ... ; ..." comment cut two CREATE statements in half and cs_vehicle_log
 * and cs_business_expenses were never created on any fresh install from
 * 1.2.059 on. The owner saw "Business expense saved." and the row was gone.
 * Column notes belong here, in PHP, never in the SQL. receipt_file on
 * job_photos / vehicle_log / business_expenses is the receipt's file in
 * private storage (includes/receipt-storage.php); a row has that OR
 * attachment_id, never both once migrated.
 */
function paintops_install(): void {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset = $wpdb->get_charset_collate();

    $calendar = paintops_table('calendar');
    $estimates = paintops_table('estimates');
    $estimate_upsells = paintops_table('estimate_upsells');
    $jobs = paintops_table('jobs');
    $expenses = paintops_table('job_expenses');
    $financials = paintops_table('job_financials');
    $hours = paintops_table('job_worker_hours');
    $payments = paintops_table('job_payments');
    $timeoff = paintops_table('timeoff');
    $customers = paintops_table('customers');
    $paint_colors = paintops_table('job_paint_colors');
    $photos = paintops_table('job_photos');
    $checkins = paintops_table('job_checkins');
    $vehicle_log = paintops_table('vehicle_log');
    $job_invoices = paintops_table('job_invoices');
    $comm_log = paintops_table('comm_log');
    $business_expenses = paintops_table('business_expenses');
    $vendor_meta = paintops_table('vendor_meta');

    dbDelta("CREATE TABLE {$calendar} (
        id INT(11) NOT NULL AUTO_INCREMENT,
        description TEXT NOT NULL,
        name TEXT NOT NULL,
        year INT(11) NOT NULL,
        month INT(11) NOT NULL,
        day INT(11) NOT NULL,
        PRIMARY KEY (id)
    ) {$charset};");

    dbDelta("CREATE TABLE {$estimates} (
        estID INT(11) NOT NULL AUTO_INCREMENT,
        jobID INT(11) NOT NULL DEFAULT 0,
        createdOn DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        createdBy INT(11) NOT NULL DEFAULT 0,
        quoteTitle TEXT NOT NULL,
        supplyDesc1 TEXT NOT NULL,
        supplyDesc2 TEXT NOT NULL,
        supplyDesc3 TEXT NOT NULL,
        supplyDesc4 TEXT NOT NULL,
        supplyDesc5 TEXT NOT NULL,
        supplyCost1 INT(11) NOT NULL DEFAULT 0,
        supplyCost2 INT(11) NOT NULL DEFAULT 0,
        supplyCost3 INT(11) NOT NULL DEFAULT 0,
        supplyCost4 INT(11) NOT NULL DEFAULT 0,
        supplyCost5 INT(11) NOT NULL DEFAULT 0,
        supplyExtra LONGTEXT NULL,
        estDetails LONGTEXT NOT NULL,
        estTotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        estTax DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        accepted TINYINT(4) NOT NULL DEFAULT 0,
        isBid TINYINT(1) NOT NULL DEFAULT 0,
        show_itemized TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(30) NOT NULL DEFAULT 'draft',
        accepted_date DATE NULL,
        declined_date DATE NULL,
        converted_to_job TINYINT(1) NOT NULL DEFAULT 0,
        public_token VARCHAR(64) NULL,
        deposit_paid TINYINT(1) NOT NULL DEFAULT 0,
        deposit_paid_at DATETIME NULL,
        stripe_checkout_session_id VARCHAR(120) NULL,
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        upsell_accepted_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        import_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        accepted_by INT(11) NULL,
        accepted_how VARCHAR(20) NULL,
        PRIMARY KEY (estID),
        KEY jobID (jobID),
        KEY status (status),
        KEY company_id (company_id),
        KEY public_token (public_token),
        KEY import_id (import_id)
    ) {$charset};");

    // Optional add-ons offered ON a quote (2026-09-16). The homeowner who
    // wants the living room and kitchen now, and is undecided about the
    // bedrooms, gets the decided work as the quote and the rest as options
    // they tick when they sign. One row per option, belonging to ONE
    // estimate revision; a new revision copies them forward.
    //
    // price and cost are BOTH tax-exclusive whole currency units, the same
    // convention as supplyCost1-5: price is what the customer pays for the
    // add-on, cost is what it costs to do. Keeping cost here is what lets
    // an accepted add-on land in the quote's cost basis as well as its
    // revenue, so expected profit does not jump by the whole add-on price.
    dbDelta("CREATE TABLE {$estimate_upsells} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        estID INT(11) NOT NULL DEFAULT 0,
        sort_order INT(11) NOT NULL DEFAULT 0,
        title VARCHAR(190) NOT NULL DEFAULT '',
        description TEXT NULL,
        price INT(11) NOT NULL DEFAULT 0,
        cost INT(11) NOT NULL DEFAULT 0,
        accepted TINYINT(1) NOT NULL DEFAULT 0,
        accepted_at DATETIME NULL,
        accepted_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        PRIMARY KEY (id),
        KEY estID (estID)
    ) {$charset};");

    dbDelta("CREATE TABLE {$jobs} (
        id INT(11) NOT NULL AUTO_INCREMENT,
        custId INT(11) NOT NULL DEFAULT 0,
        custFirst TEXT NOT NULL,
        custLast TEXT NOT NULL,
        custServiceAddress TEXT NOT NULL,
        custServiceCity TEXT NOT NULL,
        custServiceState VARCHAR(60) NOT NULL DEFAULT '',
        custServiceZip VARCHAR(20) NOT NULL DEFAULT '',
        paintable_sqft DECIMAL(12,2) NULL,
        rate_review TINYINT(1) NOT NULL DEFAULT 0,
        import_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        custPhone TEXT NOT NULL,
        custEmail TEXT NOT NULL,
        reqWorkers TEXT NOT NULL,
        reqDays INT(11) NOT NULL DEFAULT 0,
        jobCat TINYINT(4) NOT NULL DEFAULT 0,
        jobTitle TEXT NOT NULL,
        jobDesc LONGTEXT NOT NULL,
        estimateID INT(11) NOT NULL DEFAULT 0,
        invoiceID INT(11) NOT NULL DEFAULT 0,
        startTime TEXT NOT NULL,
        startDay TINYINT(4) NOT NULL DEFAULT 0,
        startMonth TINYINT(4) NOT NULL DEFAULT 0,
        startYear SMALLINT(4) NOT NULL DEFAULT 0,
        completed TINYINT(4) NOT NULL DEFAULT 0,
        addedBy INT(11) NOT NULL DEFAULT 0,
        created_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        notifsSent TINYINT(1) NOT NULL DEFAULT 0,
        jobType TINYINT(4) NOT NULL DEFAULT 0,
        isBid TINYINT(1) NOT NULL DEFAULT 0,
        quote_label VARCHAR(20) NOT NULL DEFAULT 'quote',
        jobClass TINYINT(1) NOT NULL DEFAULT 5,
        record_stage VARCHAR(30) NOT NULL DEFAULT 'estimate',
        quote_type VARCHAR(30) NOT NULL DEFAULT 'estimate',
        job_status VARCHAR(30) NOT NULL DEFAULT 'not_awarded',
        awarded_date DATE NULL,
        completed_date DATE NULL,
        payment_plan VARCHAR(20) NOT NULL DEFAULT 'deposit_online',
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        parent_job_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        visit_type VARCHAR(20) NOT NULL DEFAULT 'original',
        is_billable TINYINT(1) NOT NULL DEFAULT 1,
        not_won TINYINT(1) NOT NULL DEFAULT 0,
        no_materials_needed TINYINT(1) NOT NULL DEFAULT 0,
        review_dismissed TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY estimateID (estimateID),
        KEY job_status (job_status),
        KEY record_stage (record_stage),
        KEY company_id (company_id),
        KEY parent_job_id (parent_job_id),
        KEY import_id (import_id)
    ) {$charset};");

    dbDelta("CREATE TABLE {$financials} (
        job_id BIGINT UNSIGNED NOT NULL,
        gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        other_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        notes TEXT NULL,
        updated_by BIGINT UNSIGNED NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (job_id)
    ) {$charset};");

    dbDelta("CREATE TABLE {$expenses} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        expense_date DATE NULL,
        vendor VARCHAR(150) NOT NULL DEFAULT '',
        category VARCHAR(80) NOT NULL DEFAULT 'Materials',
        description TEXT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        created_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY expense_date (expense_date)
    ) {$charset};");

    dbDelta("CREATE TABLE {$hours} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        work_date DATE NOT NULL,
        hours DECIMAL(8,2) NOT NULL DEFAULT 0.00,
        hourly_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        notes TEXT NULL,
        paid_on DATE NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY user_id (user_id),
        KEY work_date (work_date)
    ) {$charset};");

    // Payments log for Job Financials' Gross / Payout section (see
    // paintops_render_job_financial_box() in job-financials-addon.php), one
    // row per payment (a deposit, a milestone, cash/check, the final
    // payment, etc.) rather than a single editable total, so a job with
    // several milestone payments keeps a full record of when and how each
    // one came in. stripe_checkout_session_id is set only for rows Stripe
    // logged automatically (see paintops_mark_deposit_paid() in
    // customer-payments.php), letting a webhook retry recognize a payment
    // it already logged instead of double-counting it.
    dbDelta("CREATE TABLE {$payments} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        payment_date DATE NOT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        method VARCHAR(20) NOT NULL DEFAULT 'Cash',
        note VARCHAR(190) NULL,
        stripe_checkout_session_id VARCHAR(120) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY payment_date (payment_date)
    ) {$charset};");

    dbDelta("CREATE TABLE {$timeoff} (
        id INT(11) NOT NULL AUTO_INCREMENT,
        user_id TEXT NOT NULL,
        day INT(11) NOT NULL,
        month INT(11) NOT NULL,
        year INT(11) NOT NULL,
        daysOff INT(11) NOT NULL DEFAULT 1,
        isRepeat TINYINT(4) NOT NULL DEFAULT 0,
        PRIMARY KEY (id)
    ) {$charset};");

    // Customers are stored here as data records only, never as WP user
    // accounts. Earlier code (create_customer_user_if_needed(), now
    // removed) silently created a real WordPress account with login
    // credentials for anyone whose email showed up on a job, with no
    // notice or consent. This table replaces that: matching by email on
    // a new job just links or creates a plain record here, the same as
    // adding someone to a paper customer list.
    dbDelta("CREATE TABLE {$customers} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        first_name VARCHAR(100) NOT NULL DEFAULT '',
        last_name VARCHAR(100) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(30) NOT NULL DEFAULT '',
        service_address TEXT NULL,
        service_city VARCHAR(100) NOT NULL DEFAULT '',
        service_state VARCHAR(60) NOT NULL DEFAULT '',
        service_zip VARCHAR(20) NOT NULL DEFAULT '',
        notes TEXT NULL,
        phone_digits VARCHAR(20) NOT NULL DEFAULT '',
        import_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY email (email),
        KEY phone_digits (phone_digits),
        KEY import_id (import_id),
        KEY company_id (company_id)
    ) {$charset};");

    // Paint colors needed for a job, name/code, where it goes (e.g.
    // "Trim and doors" or "Baby's room"), how much, and sheen/finish.
    // Its own table (rather than cramming this into jobs.jobDesc) so it
    // can be edited on its own small form, the same "own form, own save
    // button" pattern used for Job Financials.
    dbDelta("CREATE TABLE {$paint_colors} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        color_name VARCHAR(150) NOT NULL DEFAULT '',
        product VARCHAR(150) NOT NULL DEFAULT '',
        area VARCHAR(150) NOT NULL DEFAULT '',
        quantity VARCHAR(60) NOT NULL DEFAULT '',
        sheen VARCHAR(60) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY job_id (job_id)
    ) {$charset};");

    // Job photos and expense receipts, both are just images attached to
    // a job. Since 1.2.058 (receipts) and 1.2.081 (photos) the file is in
    // the plugin's private folder under the generated name in
    // private_file, served through a permission-checked route; rows from
    // before are media-library attachments (attachment_id) until the
    // Checkup card moves them. This table tracks which job/expense each
    // one belongs to and which of the two buckets it's in. "context"
    // separates general job photos (before/after, progress shots, an
    // operational feature, not gated behind Pro, same reasoning as Paint
    // Colors above) from expense receipts (tied to a specific row in
    // cs_job_expenses, which is itself a Pro-only feature, see
    // job-financials-addon.php, so a receipt can only ever exist
    // alongside an expense a Pro site already created).
    dbDelta("CREATE TABLE {$photos} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        expense_id BIGINT UNSIGNED NULL,
        context VARCHAR(20) NOT NULL DEFAULT 'photo',
        attachment_id BIGINT UNSIGNED NULL,
        private_file VARCHAR(190) NULL,
        uploaded_by BIGINT UNSIGNED NULL,
        uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        notes TEXT NULL,
        taken_at DATETIME NULL,
        gps_lat DECIMAL(10,7) NULL,
        gps_lng DECIMAL(10,7) NULL,
        photo_role VARCHAR(10) NULL,
        paired_photo_id BIGINT UNSIGNED NULL,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY expense_id (expense_id),
        KEY context (context)
    ) {$charset};");

    // Check-in/check-out sessions (see includes/job-checkin.php), the
    // punch-clock record with exact arrival/departure times. Deliberately
    // separate from cs_job_worker_hours: on checkout the computed hours
    // are INSERTed there (that table is what all the profit math reads),
    // while this table keeps the raw in/out audit trail. hours here is
    // the LOGGED (possibly capped) figure matching the hours row;
    // was_capped marks sessions that ran past the forgotten-checkout cap.
    dbDelta("CREATE TABLE {$checkins} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        checkin_at DATETIME NOT NULL,
        checkout_at DATETIME NULL,
        hours DECIMAL(8,2) NULL,
        was_capped TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY user_id (user_id),
        KEY checkout_at (checkout_at)
    ) {$charset};");

    // Vehicle Log (Pro), one row per mileage trip OR vehicle expense, per
    // driver. entry_type mirrors the business's chosen deduction method at
    // the time of entry; miles/from/to are used for 'mileage', amount_cents/
    // category for 'expense'. See includes/vehicle-log.php.
    dbDelta("CREATE TABLE {$vehicle_log} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        entry_date DATE NOT NULL,
        entry_type VARCHAR(10) NOT NULL DEFAULT 'mileage',
        miles DECIMAL(9,1) NULL,
        amount_cents BIGINT NULL,
        category VARCHAR(24) NULL,
        from_text VARCHAR(191) NULL,
        to_text VARCHAR(191) NULL,
        job_id BIGINT UNSIGNED NULL,
        recurring_id BIGINT UNSIGNED NULL,
        vehicle_id BIGINT UNSIGNED NULL,
        receipt_attachment_id BIGINT UNSIGNED NULL,
        receipt_file VARCHAR(190) NULL,
        notes TEXT NULL,
        created_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY user_id (user_id),
        KEY entry_date (entry_date),
        KEY entry_type (entry_type),
        KEY recurring_id (recurring_id),
        KEY vehicle_id (vehicle_id)
    ) {$charset};");

    // Invoices (Pro), a stored, numbered invoice for a job's remaining
    // balance (see includes/job-invoices.php). amount_cents is the balance due
    // snapshot at issue time; photo_ids/note_ids are the cs_job_photos rows the
    // owner chose to include; public_token backs the no-login customer pay page
    // (pass 2); status is draft/sent/paid/void.
    //
    // VOID IS A STATE, NOT A DELETE (2026-09-28). Until now the only fix for
    // a wrong invoice that had already been sent was to delete the row, which
    // (a) left no record that the document ever existed, (b) turned the pay
    // link already in the customer's inbox into a bare "Link not found", and
    // (c) made the next invoice number collide with a live one, because
    // numbering counted rows. A void keeps the row, keeps the link working,
    // and says what happened. Every scan that looks for receivables already
    // filters status = 'sent', so a voided invoice drops out of the money
    // totals for free.
    dbDelta("CREATE TABLE {$job_invoices} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        invoice_number VARCHAR(191) NOT NULL,
        customer_name VARCHAR(191) NULL,
        amount_cents BIGINT NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'draft',
        public_token VARCHAR(64) NULL,
        photo_ids TEXT NULL,
        note_ids TEXT NULL,
        message TEXT NULL,
        created_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sent_at DATETIME NULL,
        paid_at DATETIME NULL,
        voided_at DATETIME NULL,
        voided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        void_reason VARCHAR(190) NOT NULL DEFAULT '',
        replaces_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        replaced_by_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        stripe_checkout_session_id VARCHAR(191) NULL,
        paid_before_cents BIGINT NOT NULL DEFAULT -1,
        PRIMARY KEY (id),
        KEY job_id (job_id),
        KEY public_token (public_token),
        KEY status (status)
    ) {$charset};");

    // Communications log (FREE feature, Mike's request 2026-07-21): one
    // append-only row per outbound customer email (quote sent, follow-up
    // sent, invoice sent) so the job page can answer "did we already
    // follow up, and when?". Written by paintops_log_communication();
    // read by paintops_get_job_communications() (staff-only box on the
    // job view). Deliberately plain, no statuses, no editing.
    dbDelta("CREATE TABLE {$comm_log} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        estimate_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        invoice_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        comm_type VARCHAR(40) NOT NULL DEFAULT '',
        recipient VARCHAR(191) NOT NULL DEFAULT '',
        subject VARCHAR(255) NOT NULL DEFAULT '',
        sent_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sent_at DATETIME NOT NULL,
        direction VARCHAR(3) NOT NULL DEFAULT 'out',
        note TEXT NULL,
        occurred_at DATETIME NULL,
        entry_source VARCHAR(10) NOT NULL DEFAULT 'system',
        edited_at DATETIME NULL,
        edited_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY job_id (job_id),
        KEY occurred_at (occurred_at)
    ) {$charset};");

    // Business / overhead expenses (Pro), general operating costs that
    // aren't a job cost or a vehicle cost (marketing, supplies, software,
    // meals, events) plus capital assets (is_asset=1) for the accountant's
    // depreciation. Not job-costed; owner/admin only. Receipt image is a WP
    // attachment id (same pattern as the vehicle log).
    dbDelta("CREATE TABLE {$business_expenses} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        expense_date DATE NULL,
        category VARCHAR(80) NOT NULL DEFAULT 'Other',
        vendor VARCHAR(191) NOT NULL DEFAULT '',
        amount_cents BIGINT NOT NULL DEFAULT 0,
        is_asset TINYINT(1) NOT NULL DEFAULT 0,
        job_id BIGINT UNSIGNED NULL,
        notes TEXT NULL,
        receipt_attachment_id BIGINT UNSIGNED NULL,
        receipt_file VARCHAR(190) NULL,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY expense_date (expense_date),
        KEY is_asset (is_asset)
    ) {$charset};");

    // SUPPORTING DOCUMENTS ON A RECEIPT (2026-09-24). Extra files that go
    // with an expense: the itemized order page behind a reference-number
    // receipt, a statement line, a warranty. See
    // includes/receipt-evidence.php, which also explains why these files
    // are NOT in the media library.
    //
    // ONE TABLE FOR ALL THREE EXPENSE SURFACES, keyed by 'scope' ('job',
    // 'business', 'vehicle') plus the id within that surface. Three tables
    // would have meant three copies of the upload handler, the serving
    // route and the delete sweep, and three chances for one of them to
    // drift. The scope column costs one index.
    //
    // stored_file is a generated name in the private directory; the
    // uploader never chooses it. original_name is the user's own file
    // name, kept only for display and for the download header, where it
    // is escaped rather than trusted.
    $expense_files = paintops_table('expense_files');
    dbDelta("CREATE TABLE {$expense_files} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        scope VARCHAR(16) NOT NULL DEFAULT 'job',
        expense_id BIGINT UNSIGNED NOT NULL,
        stored_file VARCHAR(190) NOT NULL,
        original_name VARCHAR(190) NULL,
        label VARCHAR(150) NULL,
        uploaded_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY scope_expense (scope, expense_id)
    ) {$charset};");

    // Vendor settings for the 1099 / vendor spend rollup (Pro, 2026-09-17).
    // The vendor NAME is free text on job receipts and on overhead
    // expenses, and it stays that way, this table holds only what the
    // owner has DECIDED about a vendor, keyed by the normalized name
    // (paintops_vendor_key(): lowercased, whitespace collapsed), so
    // "Sherwin Williams" and "sherwin  williams" are one row without
    // anyone touching the receipts.
    //
    //   display_name  how to print it, the best-cased spelling seen
    //   merged_into   another vendor_key this folds into ('' = itself).
    //                 This is the MANUAL merge, for the cases casing
    //                 cannot catch ("Sherwin-Williams" vs "Sherwin
    //                 Williams"). Chains are resolved with a cycle guard.
    //   tax_status    0 undecided, 1 track for 1099, 2 do not track.
    //                 Undecided is a real state on purpose: a vendor over
    //                 the threshold that nobody has ruled on is exactly
    //                 what the report needs to surface, and defaulting it
    //                 either way would hide it.
    dbDelta("CREATE TABLE {$vendor_meta} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        vendor_key VARCHAR(191) NOT NULL DEFAULT '',
        display_name VARCHAR(191) NOT NULL DEFAULT '',
        merged_into VARCHAR(191) NOT NULL DEFAULT '',
        tax_status TINYINT(1) NOT NULL DEFAULT 0,
        legal_name VARCHAR(191) NOT NULL DEFAULT '',
        entity_type VARCHAR(20) NOT NULL DEFAULT '',
        payee_address VARCHAR(255) NOT NULL DEFAULT '',
        tin_last4 VARCHAR(4) NOT NULL DEFAULT '',
        pay_method VARCHAR(20) NOT NULL DEFAULT '',
        updated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY vendor_key (vendor_key),
        KEY merged_into (merged_into)
    ) {$charset};");

    // Crews (2026-07-19, v1.0.105, "lightweight crews", Mike's pick):
    // a crew is a named, colored GROUP of workers used to bulk-fill the
    // job form's worker checkboxes and to filter/report. member_ids uses
    // the same '#id#' convention as jobs.reqWorkers (parse with
    // paintops_parse_worker_ids), one convention everywhere. Workers on a
    // job remain the source of truth (jobs.reqWorkers, unchanged); the
    // job's crew_id column (see $job_columns) only records WHICH crew was
    // used, for the calendar filter and the per-crew profit rollup.
    $crews = paintops_table('crews');
    dbDelta("CREATE TABLE {$crews} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(100) NOT NULL DEFAULT '',
        color VARCHAR(7) NOT NULL DEFAULT '#4682B4',
        member_ids TEXT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY active (active)
    ) {$charset};");

    // Business Notes (2026-09-10, Mike): a simple business notebook,
    // reminders, vendor account numbers, renewal dates. Free + Pro.
    $business_notes = paintops_table('business_notes');
    dbDelta("CREATE TABLE {$business_notes} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(191) NOT NULL DEFAULT '',
        body TEXT NULL,
        pinned TINYINT(1) NOT NULL DEFAULT 0,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_on DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_on DATETIME NULL,
        PRIMARY KEY (id),
        KEY pinned (pinned),
        KEY updated_on (updated_on)
    ) {$charset};");

    // Quote-request leads (2026-09-24, Mike). A homeowner fills the
    // [paintops_quote_form] shortcode on the painter's own site and lands
    // here as a LEAD, not as a job.
    //
    // WHY A SEPARATE TABLE AND NOT A ROW IN cs_jobs. Two reasons, and the
    // first one is the deciding one. Business Checkup counts open work
    // with "WHERE jobType != 2 AND completed != 1 AND not_won != 1"
    // (includes/business-checkup.php), in two places. A lead parked in
    // cs_jobs would be counted by both the moment it arrived, so the
    // owner's "Requests going cold" list would fill up with spam that no
    // human has looked at yet. Every other rollup that walks cs_jobs has
    // the same exposure. Second: a lead is UNVERIFIED public input. It
    // has no customer, no address anyone has confirmed, and it may be a
    // bot. Keeping it out of the jobs table means nothing downstream has
    // to learn a new state to stay correct.
    //
    // status is the whole lifecycle: 'new' (nobody has looked),
    // 'spam' (flagged, KEPT ON PURPOSE so a false positive is
    // recoverable, never deleted on the spot), 'converted' (became a
    // request, job_id says which) and 'dismissed' (a real person, not
    // work worth chasing).
    //
    // phone_digits is the phone reduced to digits at write time, so
    // matching an existing customer can work on the NUMBER rather than on
    // the punctuation the homeowner happened to type. See
    // paintops_phone_digits().
    //
    // custom_fields is JSON, and it holds only the extra questions the
    // owner added in settings. The named columns above it are the fixed
    // fields every form has, because those are the ones the convert step
    // and the customer match read, and reading those out of JSON would be
    // slower and easier to get wrong.
    //
    // submitted_ip backs the per-IP flood cap and nothing else. It is a
    // personal identifier, so it is in the privacy export and the privacy
    // section's IP-forgetting window clears it (includes/privacy.php).
    $leads = paintops_table('leads');
    dbDelta("CREATE TABLE {$leads} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        first_name VARCHAR(100) NOT NULL DEFAULT '',
        last_name VARCHAR(100) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(30) NOT NULL DEFAULT '',
        phone_digits VARCHAR(20) NOT NULL DEFAULT '',
        address VARCHAR(191) NOT NULL DEFAULT '',
        city VARCHAR(100) NOT NULL DEFAULT '',
        state VARCHAR(60) NOT NULL DEFAULT '',
        zip VARCHAR(20) NOT NULL DEFAULT '',
        category_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        preferred_contact VARCHAR(20) NOT NULL DEFAULT '',
        remarks TEXT NULL,
        custom_fields LONGTEXT NULL,
        source VARCHAR(40) NOT NULL DEFAULT 'form',
        source_url VARCHAR(255) NOT NULL DEFAULT '',
        submitted_ip VARCHAR(45) NOT NULL DEFAULT '',
        spam_reason VARCHAR(40) NOT NULL DEFAULT '',
        customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        job_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        handled_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        handled_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY status_created (status, created_at),
        KEY email (email),
        KEY phone_digits (phone_digits),
        KEY created_at (created_at),
        KEY submitted_ip_created (submitted_ip, created_at)
    ) {$charset};");

    // ONE ROW PER IMPORT RUN, and the reason it is a table rather than a
    // column is undo. Deleting "everything from that import" needs to know
    // which rows those were, and the painter needs to see WHICH import they
    // are undoing: the file name, the day, and how many rows it added. A
    // GROUP BY on a token column could count the rows but could not tell
    // them they are about to undo customers.csv from Tuesday.
    //
    // rows_skipped and rows_matched are stored rather than recomputed
    // because the file is gone by then. They are the only record that 60
    // rows were left out, which is the number a painter asks about a week
    // later.
    $imports = paintops_table('imports');
    dbDelta("CREATE TABLE {$imports} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        kind VARCHAR(20) NOT NULL DEFAULT 'customers',
        filename VARCHAR(191) NOT NULL DEFAULT '',
        rows_read INT(11) NOT NULL DEFAULT 0,
        rows_added INT(11) NOT NULL DEFAULT 0,
        rows_skipped INT(11) NOT NULL DEFAULT 0,
        rows_matched INT(11) NOT NULL DEFAULT 0,
        rows_filled INT(11) NOT NULL DEFAULT 0,
        undone_at DATETIME NULL,
        undone_count INT(11) NOT NULL DEFAULT 0,
        undone_kept INT(11) NOT NULL DEFAULT 0,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        company_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY created_at (created_at),
        KEY kind_created (kind, created_at)
    ) {$charset};");

    paintops_migrate_missing_columns();
    paintops_migrate_resource_post_type();
    paintops_migrate_category_quote_notes_to_situational();
    paintops_dedupe_situational_clauses();
    paintops_migrate_default_category_scope_components();
    paintops_migrate_job_photos_nullable_attachment();
    paintops_seed_default_options();
    paintops_get_app_page_id();
    paintops_schedule_notifications_cron();
    if (function_exists('paintops_register_worker_role')) {
        paintops_register_worker_role();
    }
    if (function_exists('paintops_seed_default_resources')) {
        paintops_seed_default_resources();
    }
    if (function_exists('paintops_rebrand_resource_titles')) {
        paintops_rebrand_resource_titles();
    }
    if (function_exists('paintops_fix_resource_title_typo')) {
        paintops_fix_resource_title_typo();
    }
    if (function_exists('paintops_fix_resource_stale_urls')) {
        paintops_fix_resource_stale_urls();
    }
    if (function_exists('paintops_migrate_retired_themes')) {
        paintops_migrate_retired_themes();
    }
    paintops_migrate_1099_threshold();
    if (function_exists('paintops_convert_db_clock_stamps') && !paintops_convert_db_clock_stamps()) {
        // Very large history: the time fix stopped between batches to stay
        // inside the page's time limit. The version stays unsaved so the
        // next page load carries on where it stopped (upgrade audit F2).
        return;
    }

    update_option('paintops_db_version', PAINTOPS_VERSION);
}

if (!defined('PAINTOPS_UPGRADE_LOCK_TTL')) {
    define('PAINTOPS_UPGRADE_LOCK_TTL', 600);
}

/**
 * Short-lived upgrade lock (upgrade audit F1, 1.2.095), safe on MySQL,
 * MariaDB, SQLite and multisite (each site has its own options table).
 * The claim is one INSERT IGNORE on the options table's unique
 * option_name, so only one request can win, with or without an object
 * cache; add_option() is not used because it falls back to ON DUPLICATE
 * KEY UPDATE, which lets two requests both "add" the row. The value is
 * "unix time:random token". A lock older than PAINTOPS_UPGRADE_LOCK_TTL
 * seconds is from a load that died and is taken over with a compare and
 * swap on its old value, so only one request can take it over. Returns
 * the token, or '' when another load holds the lock (the caller skips the
 * upgrade, it never waits).
 */
function paintops_upgrade_lock_claim(): string {
    global $wpdb;
    $key = 'paintops_upgrade_lock';
    try {
        $rand = bin2hex(random_bytes(8));
    } catch (\Throwable $e) {
        $rand = str_replace('.', '', uniqid('', true));
    }
    $token = time() . ':' . $rand;
    for ($try = 0; $try < 2; $try++) {
        $inserted = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $key, $token, 'no'));
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        if ($inserted === 1) {
            return $token;
        }
        // get_row, not get_var: get_var() turns an empty value into null.
        $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $key));
        if (!$row) {
            continue; // released between the two queries: try once more
        }
        $held = (string) $row->option_value;
        $since = (int) strtok((string) $held, ':');
        if ($since > 0 && (time() - $since) < (int) PAINTOPS_UPGRADE_LOCK_TTL && $since <= time() + 60) {
            return '';
        }
        $taken = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $token, $key, $held));
        wp_cache_delete($key, 'options');
        return $taken === 1 ? $token : '';
    }
    return '';
}

/** Releases the upgrade lock, only if this request still holds it. */
function paintops_upgrade_lock_release(string $token): void {
    global $wpdb;
    if ($token === '') {
        return;
    }
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, 'paintops_upgrade_lock', $token));
    wp_cache_delete('paintops_upgrade_lock', 'options');
    wp_cache_delete('notoptions', 'options');
}

/**
 * Seed default option values on install/upgrade.
 *
 * The Maps API key used to be hardcoded directly in includes/estimates.php
 * and includes/manage-jobs.php, and lives in the paintops_maps_api_key
 * option now instead. This function intentionally does NOT seed a
 * default key, doing so would mean every new install (or every other
 * business this plugin is ever distributed to) silently shares one
 * developer's API key, which can be scraped out of the plugin source and
 * used to run up that key's quota/bill on unrelated sites. Each site is
 * expected to add its own key under PaintClarity > Settings; the "Not set"
 * label there makes it obvious when one is missing.
 */
function paintops_seed_default_options(): void {

    // Seed company profile, job categories, and pricing rules once, from
    // the values that used to be hardcoded, so an upgrade doesn't change
    // anything about how the site already looks and behaves. After this,
    // they're editable under PaintClarity > Business.
    if (get_option('paintops_company_profile', null) === null) {
        update_option('paintops_company_profile', paintops_default_company_profile());
    }
    if (get_option('paintops_job_categories', null) === null) {
        update_option('paintops_job_categories', paintops_default_job_categories());
    }
    if (get_option('paintops_pricing_rules', null) === null) {
        update_option('paintops_pricing_rules', paintops_default_pricing_rules());
    }

    // App-page chrome (the theme's own header/footer around the app page).
    // Brand-new installs default to "mobile" (header/footer hidden on phones)
    // so field crews get the whole screen; existing sites updating into this
    // version stay "off" (unchanged) so a live layout never shifts without the
    // owner opting in. A true first install is the only time paintops_db_version
    // is still unset here (paintops_install sets it at its very end), so that
    // absence is what distinguishes a new install from an upgrade.
    if (get_option('paintops_app_chrome_mode', null) === null) {
        $paintops_is_new_install = (get_option('paintops_db_version', false) === false);
        update_option('paintops_app_chrome_mode', $paintops_is_new_install ? 'mobile' : 'off');
    }
    if (get_option('paintops_app_chrome_desktop', null) === null) {
        update_option('paintops_app_chrome_desktop', 'show');
    }
    // Jobs list default view. Brand-new installs open in ROWS view
    // (Mike 2026-09-14, reversing the 2026-09-12 decision to seed 'board':
    // with the 1.1.000 visual pass the rows layout reads as the more
    // authoritative default). Existing sites are left untouched either way,
    // because the seed only runs on a true first install: anyone already on
    // this plugin has either toggled and saved their own choice, or has the
    // option unset and keeps whatever paintops_jobs_view() falls back to.
    // Same new-vs-upgrade test as the app-chrome block above, on a first
    // install paintops_db_version is still unset at this point.
    //
    // Kept as an explicit seed rather than deleted (the fallback in
    // paintops_jobs_view() is already 'rows', so the two now agree and this
    // block is a no-op in effect). It stays because this default has flipped
    // twice and this is the one documented place to flip it again, guard and
    // reasoning intact, instead of re-deriving the new-vs-upgrade test.
    if (get_option('paintops_jobs_view', null) === null
        && get_option('paintops_db_version', false) === false) {
        update_option('paintops_jobs_view', 'rows');
    }
    // Larger text, the per-person switch's site default (2026-10-26, Mike:
    // "Default for new installs 'larger'"): ON for a true first install,
    // OFF for a site updating into this version. Same new-vs-upgrade test
    // as the app-chrome block above. A person's own switch always wins.
    if (get_option('paintops_text_large_default', null) === null) {
        update_option('paintops_text_large_default', (get_option('paintops_db_version', false) === false) ? '1' : '0');
    }
    // Sidebar app-shell layout is ON by default (Mike 2026-09-10). New
    // installs start with it enabled.
    if (get_option('paintops_app_shell', null) === null) {
        update_option('paintops_app_shell', '1');
    }
    // One-time migration (1.0.281): turn the sidebar layout ON for EXISTING
    // installs too, exactly once. The flag makes sure we only ever flip it a
    // single time, so a site that later turns it back off stays off through
    // future updates.
    if (get_option('paintops_app_shell_defaulted', null) === null) {
        update_option('paintops_app_shell', '1');
        update_option('paintops_app_shell_defaulted', '1');
    }

    // Ensure a notification trigger token exists.
    paintops_notif_token();
}

/**
 * Make cs_job_photos.attachment_id NULLable so the Job Notes feed can hold a
 * text-only note (a row with no image). Original schema had it NOT NULL, since
 * every row was a photo/receipt. Idempotent: only ALTERs when the column is
 * still NOT NULL, so it's a no-op on fresh installs (already NULL) and on
 * upgrades after the first run.
 */
function paintops_migrate_job_photos_nullable_attachment(): void {
    global $wpdb;
    $table = paintops_table('job_photos');
    // SHOW COLUMNS, not information_schema: the latter answered zero rows on
    // Mike's test host (2026-09-29), which would have left this NOT NULL and
    // every AI render save failing there (a render has no attachment row).
    $col = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $table, 'attachment_id'), ARRAY_A);
    if (is_array($col) && strtoupper((string) ($col['Null'] ?? $col['null'] ?? '')) === 'NO') {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i MODIFY attachment_id BIGINT UNSIGNED NULL", $table) );
    }
}

// One-time version-gated rename of the legacy rl_resource CPT and its meta key to paintops-prefixed names; no-op when no old rows exist.
function paintops_migrate_resource_post_type(): void {
    global $wpdb;
    $wpdb->update($wpdb->posts, ['post_type' => 'paintops_resource'], ['post_type' => 'rl_resource'], ['%s'], ['%s']);
    // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time key rename during the version-gated upgrade
    $wpdb->update($wpdb->postmeta, ['meta_key' => '_paintops_resource_url'], ['meta_key' => '_rl_url'], ['%s'], ['%s']);
    // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
}

function paintops_migrate_missing_columns(): void {
    global $wpdb;

    $column_exists = static function (string $table, string $column) use ($wpdb): bool {
        $found = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $table, $column));
        return !empty($found);
    };

    $jobs = paintops_table('jobs');
    $job_columns = [
        // Persistent, job-level "this originated as a GC bid" flag,
        // separate from cs_estimates.isBid (which only describes how one
        // specific estimate document was worded/formatted). This one
        // stays set even after a bid is awarded and the job's jobType
        // flips from Quote to Job, so future bid-specific features
        // (e.g. punch lists) can still tell which jobs came from a bid.
        'isBid'          => $wpdb->prepare("ALTER TABLE %i ADD COLUMN isBid TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // A fresh column rather than reusing the older, already-present
        // (but never actually used) quote_type column above, that one
        // defaults every existing row to 'estimate', which would make
        // every job ever entered suddenly display as "Estimate" the
        // moment this shipped, not just the ones someone actually marks
        // that way going forward. quote_label defaults to 'quote' for
        // the same reason: existing jobs keep showing exactly what they
        // always have.
        'quote_label'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN quote_label VARCHAR(20) NOT NULL DEFAULT 'quote'", $jobs),
        'record_stage'   => $wpdb->prepare("ALTER TABLE %i ADD COLUMN record_stage VARCHAR(30) NOT NULL DEFAULT 'estimate'", $jobs),
        'quote_type'     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN quote_type VARCHAR(30) NOT NULL DEFAULT 'estimate'", $jobs),
        'job_status'     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN job_status VARCHAR(30) NOT NULL DEFAULT 'not_awarded'", $jobs),
        'awarded_date'   => $wpdb->prepare("ALTER TABLE %i ADD COLUMN awarded_date DATE NULL", $jobs),
        'completed_date' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN completed_date DATE NULL", $jobs),
        'payment_plan'   => $wpdb->prepare("ALTER TABLE %i ADD COLUMN payment_plan VARCHAR(20) NOT NULL DEFAULT 'deposit_online'", $jobs),
        'company_id'     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN company_id BIGINT UNSIGNED NOT NULL DEFAULT 1", $jobs),
        'customer_id'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0", $jobs),
        // Follow-Up Visits (callbacks, punch lists): a follow-up is just
        // another row in this same table (so Calendar/Pipeline/worker-
        // conflict-checking all keep working with zero extra code) that
        // points back at the job it followed up on. parent_job_id = 0
        // means "an original job/quote", exactly like every row before
        // this shipped, nothing existing changes meaning.
        'parent_job_id'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN parent_job_id BIGINT UNSIGNED NOT NULL DEFAULT 0", $jobs),
        'visit_type'     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN visit_type VARCHAR(20) NOT NULL DEFAULT 'original'", $jobs),
        // Whether a follow-up is paid work or free/warranty. Defaults to
        // 1 (billable) so it's a no-op for every existing job, the
        // Schedule Follow-Up form itself defaults its checkbox to
        // unchecked (free/warranty), since most callbacks and punch
        // lists are the business's own touch-up work.
        'is_billable'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN is_billable TINYINT(1) NOT NULL DEFAULT 1", $jobs),
        // Superseded, Exclusions moved onto the quote/estimate
        // itself (see the estimates table's own scope_notes column
        // below), since that's the customer-facing document and a job
        // can have several estimate revisions before one's awarded. Kept
        // here (unused) rather than dropped, since removing a column
        // that's already shipped to some installs is riskier than a
        // harmless dead one.
        'scope_notes'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN scope_notes TEXT NULL", $jobs),
        // Interior/Exterior checkboxes on the job form, not mutually
        // exclusive (a full repaint checks both). Lives on the job, not
        // the quote/estimate, since it describes the physical work itself
        // and should stay consistent across every quote revision for that
        // job. Used to filter the category's Scope Components checklist
        // on the New/Edit Quote screen down to what's actually relevant
        // (see paintops_normalize_job_category() and estimates.php).
        // Both default to 0 so existing jobs simply show every component
        // (fail open) until someone sets these on that job.
        'scopeInterior'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN scopeInterior TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        'scopeExterior'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN scopeExterior TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // Customer's service-address state, City/Zip have always been
        // on the job form, but State never had a column of its own. Kept
        // short (2-letter code, e.g. "FL") to match how it's actually
        // entered/used everywhere else (Google Places autocomplete
        // returns it as a short_name). Defaults to '' so existing jobs
        // just show a blank State until edited.
        'custServiceState' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN custServiceState VARCHAR(60) NOT NULL DEFAULT ''", $jobs),
        // Paintable area for this job, ALWAYS IN SQUARE FEET whatever the
        // site's Units setting says (see paintops_area_to_storage() and
        // the note above it). A metric site types and reads sq meters;
        // the conversion happens at the form and at the screen, never in
        // this column. Typed on the job form or pushed across from the
        // Paint Calculator's result.
        //
        // WHY IT EXISTS: it is the missing half of a production rate. The
        // plugin already records, precisely, how many hours went into a
        // job (cs_job_worker_hours), and how many workers and days were
        // planned (reqWorkers/reqDays). What it never kept was HOW BIG
        // THE JOB WAS, so "sq ft per painter per day" could only ever be
        // a number the estimator typed from memory. With this column the
        // shop's own rate becomes measurable from its own history; see
        // paintops_production_rate_rows() in includes/production-rates.php.
        //
        // NULLABLE ON PURPOSE. NULL means "nobody told us", which is a
        // different thing from 0, and only non-null rows are allowed to
        // influence a measured rate.
        'paintable_sqft' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN paintable_sqft DECIMAL(12,2) NULL", $jobs),
        // THE OWNER'S OVERRIDE ON THE PRODUCTION RATES PAGE. Three states:
        //   0  automatic  - the outlier bounds decide (the default)
        //   1  include    - count this job even though it looks wrong
        //   2  exclude    - leave this job out even though it looks fine
        //
        // WHY A COLUMN AND NOT AN OPTION. The alternative was one option
        // holding an array of job ids, which grows without a ceiling, has
        // to be pruned by hand, and leaves a stale entry behind every
        // time a job is deleted. On the row, the decision travels with
        // the job it is about and disappears with it. (Mike's ask:
        // "a crew with 4 sprayers painting an Amazon warehouse with
        // lifts" is a real 2,400 sq ft per painter-day, and the owner is
        // the only one who can say so.)
        //
        // NOT NULL DEFAULT 0 rather than nullable: unlike paintable_sqft
        // there is no difference here between "nobody said" and
        // "automatic". They are the same state.
        'rate_review'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN rate_review TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // Master Notes: a single free-form, always-on reference note per job
        // for crew logistics, materials & supplies, door/gate codes,
        // parking, pets, quiet hours, etc. Shown pinned on the job view
        // (assigned crew can read it; only staff edit) and in the job
        // add/edit form. Distinct from the chronological Job Notes feed
        // (job-photos.php), that's an activity log; this is pinned facts.
        // Nullable, defaults to blank, so it's a no-op for every existing job.
        'master_notes'   => $wpdb->prepare("ALTER TABLE %i ADD COLUMN master_notes LONGTEXT NULL", $jobs),
        // Exclude this job from the Business Financial Report + the Business
        // page's tax year totals (its payments/expenses/hours are skipped).
        // Defaults 0, every existing job stays included. For one-offs the
        // owner doesn't want in the books (a demo, a freebie, a personal job).
        'exclude_from_reports' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN exclude_from_reports TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // A quote/lead marked "Not Won" on the Job Board: a lost estimate the
        // business didn't win. A boolean flag parallel to `completed` (which
        // drives the Completed column), so the pipeline stays built on real
        // boolean fields. Defaults 0, so every existing quote keeps showing as
        // open. Once set, the Quotes column hides that card (it drops off the
        // board but the record stays in the main job list for win-rate stats).
        'not_won'        => $wpdb->prepare("ALTER TABLE %i ADD COLUMN not_won TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // "No materials needed" job flag (Mike 2026-07-23): the customer
        // supplies all paint/materials, so "no materials logged" is the
        // expected state, not a bookkeeping gap. Read by the dashboard
        // Needs Your Attention alert and the Business Checkup scan.
        'no_materials_needed' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN no_materials_needed TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // Hides a completed job from the Jobs-page Review Requests card.
        'review_dismissed' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN review_dismissed TINYINT(1) NOT NULL DEFAULT 0", $jobs),
        // Per-worker notification ledger (2026-07-19, v1.0.104): the
        // '#id#' list of workers who have ALREADY received the night-
        // before email for this job's current date. Replaces the one-way
        // notifsSent boolean as the source of truth so a worker ADDED
        // after the first send still gets notified on the next cron run
        // (the audit's "reassignment never re-notifies" bug); cleared by
        // the job-save handler when the start date changes so a
        // rescheduled job re-notifies everyone. notifsSent is kept
        // updated for back-compat but no longer gates the query.
        'notified_worker_ids' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN notified_worker_ids TEXT NULL", $jobs),
        // Which crew (cs_crews.id) was used to staff this job, 0 = none
        // (2026-07-19, v1.0.105). A stamp for filtering and per-crew
        // profit, NOT the worker source of truth (that stays reqWorkers).
        'crew_id'        => $wpdb->prepare("ALTER TABLE %i ADD COLUMN crew_id BIGINT UNSIGNED NOT NULL DEFAULT 0", $jobs),
        // Per-job tax stamp (see the PER-JOB TAX block above
        // paintops_tax_rates()). tax_rate 0 = this job is not taxable,
        // which is what every existing job gets until the backfill below
        // or an edit says otherwise. tax_label records what the rate was
        // CALLED at tagging time so an old job still reads correctly
        // after the owner renames or retires a rate.
        'tax_rate'       => $wpdb->prepare("ALTER TABLE %i ADD COLUMN tax_rate DECIMAL(7,4) NOT NULL DEFAULT 0.0000", $jobs),
        'tax_label'      => $wpdb->prepare("ALTER TABLE %i ADD COLUMN tax_label VARCHAR(60) NOT NULL DEFAULT ''", $jobs),
        // Second tax line (1.2.079, GST + PST): provinces that charge two
        // taxes on the same work. tax_rate stays the COMBINED percent every
        // money figure is computed with; tax2_rate is the part of it that
        // belongs to the second label, so a document can print the two
        // lines and the remittance report can split them. 0 = one line.
        'tax2_rate'      => $wpdb->prepare("ALTER TABLE %i ADD COLUMN tax2_rate DECIMAL(7,4) NOT NULL DEFAULT 0.0000", $jobs),
        'tax2_label'     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN tax2_label VARCHAR(60) NOT NULL DEFAULT ''", $jobs),
    ];
    // A refund is a NEGATIVE row in the payments log (see the Payments
    // section of paintops_render_job_financial_box()), which is what makes
    // every existing consumer correct for free: they all SUM(amount), so a
    // refund reduces what was collected, re-opens the remaining balance,
    // clears Paid in Full, puts the job back on the receivables list, and
    // reduces the year's income and the tax inside it, with no separate
    // ledger to keep in step. The one thing the table could not carry was
    // WHY, so this column does. It doubles as a memo on an ordinary
    // payment ("check #4021"). Nullable, so it is a no-op for every row
    // already logged.
    $upsell_columns = [
        // What this add-on ACTUALLY added to the quote total, tax
        // included, stamped at the moment it was accepted. Without it the
        // quote document recomputes the line from the job's CURRENT tax
        // rate, so changing that rate afterwards would make the printed
        // lines stop adding up to the total the customer signed for.
        'accepted_amount' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00", paintops_table('estimate_upsells')),
    ];
    foreach ($upsell_columns as $column => $sql) {
        if (!$column_exists(paintops_table('estimate_upsells'), $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built with $wpdb->prepare() and a %i identifier above
            $wpdb->query($sql);
        }
    }

    $payment_columns = [
        'note' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN note VARCHAR(190) NULL", paintops_table('job_payments')),
    ];
    foreach ($payment_columns as $column => $sql) {
        if (!$column_exists(paintops_table('job_payments'), $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built with $wpdb->prepare() and a %i identifier above
            $wpdb->query($sql);
        }
    }

    // One-time casing repair (2026-09-16). Rows written before the method
    // allowlist existed could hold "check" or "cash", which the Financials
    // dropdown could not match, so re-saving the form rewrote them to the
    // first option. The renderer and the save handler now compare
    // case-insensitively (paintops_normalize_payment_method), and this
    // brings the stored data up to the same canonical casing so the log
    // reads consistently. Values that are not ours at all, such as the
    // dashboard's "Marked as paid", are left exactly as they are.
    if (!get_option('paintops_payment_methods_normalized')) {
        // No "AND method <> 'Check'" guard here, deliberately. MySQL's
        // default collation is case-INSENSITIVE, so that comparison reads
        // 'check' as equal to 'Check' and excludes exactly the rows this
        // is meant to fix. (The harness's SQLite layer emulates the same
        // collation and showed the same zero-row result.) Rewriting a row
        // that is already canonical is a harmless no-op, so the repair
        // just writes the canonical value to every case-variant match.
        foreach (paintops_payment_methods() as $paintops_pm) {
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET method = %s WHERE LOWER(method) = %s",
                paintops_table('job_payments'), $paintops_pm, strtolower($paintops_pm)));
        }
        update_option('paintops_payment_methods_normalized', 1);
    }

    foreach ($job_columns as $column => $sql) {
        if (!$column_exists($jobs, $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every value in the array above is built with $wpdb->prepare() and a %i identifier
            $wpdb->query($sql);
        }
    }

    paintops_migrate_job_tax_tags();

    if ($column_exists($jobs, 'customer_id')) {
        $customer_id_index_exists = (bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM %i WHERE Key_name = %s", $jobs, 'customer_id'));
        if (!$customer_id_index_exists) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY customer_id (customer_id)", $jobs) );
        }
    }

    if ($column_exists($jobs, 'parent_job_id')) {
        $parent_job_id_index_exists = (bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM %i WHERE Key_name = %s", $jobs, 'parent_job_id'));
        if (!$parent_job_id_index_exists) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY parent_job_id (parent_job_id)", $jobs) );
        }
    }

    $estimates = paintops_table('estimates');
    $estimate_columns = [
        'status'                     => $wpdb->prepare("ALTER TABLE %i ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'draft'", $estimates),
        'accepted_date'              => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_date DATE NULL", $estimates),
        'declined_date'              => $wpdb->prepare("ALTER TABLE %i ADD COLUMN declined_date DATE NULL", $estimates),
        'converted_to_job'           => $wpdb->prepare("ALTER TABLE %i ADD COLUMN converted_to_job TINYINT(1) NOT NULL DEFAULT 0", $estimates),
        'public_token'               => $wpdb->prepare("ALTER TABLE %i ADD COLUMN public_token VARCHAR(64) NULL", $estimates),
        'deposit_paid'               => $wpdb->prepare("ALTER TABLE %i ADD COLUMN deposit_paid TINYINT(1) NOT NULL DEFAULT 0", $estimates),
        'deposit_paid_at'            => $wpdb->prepare("ALTER TABLE %i ADD COLUMN deposit_paid_at DATETIME NULL", $estimates),
        'stripe_checkout_session_id' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN stripe_checkout_session_id VARCHAR(120) NULL", $estimates),
        'company_id'                 => $wpdb->prepare("ALTER TABLE %i ADD COLUMN company_id BIGINT UNSIGNED NOT NULL DEFAULT 1", $estimates),
        // Defaults to 0 (basic total, no line items shown), most quotes
        // are sent this way; office staff check this only for the
        // occasional customer who specifically asks for a cost breakdown.
        'show_itemized'              => $wpdb->prepare("ALTER TABLE %i ADD COLUMN show_itemized TINYINT(1) NOT NULL DEFAULT 0", $estimates),
        // How much of estTotal came from optional add-ons the customer
        // ticked when they signed (2026-09-16). Tax-EXCLUSIVE, because
        // that is how an add-on price is entered and how it is folded in.
        // Keeping it means estTotal stays the one total every consumer
        // reads, while the base is still recoverable as
        // estTotal - estTax - upsell_accepted_total.
        'upsell_accepted_total'      => $wpdb->prepare("ALTER TABLE %i ADD COLUMN upsell_accepted_total DECIMAL(12,2) NOT NULL DEFAULT 0.00", $estimates),
        // Free-text "Exclusions" notes, built from the Scanned
        // Terms scanner + Situational Clauses checklist on the New/Edit
        // Estimate form (includes/estimates.php), always editable by
        // hand too. Lives here rather than on the job record, since it's
        // wording for THIS specific quote document, and a job can go
        // through several estimate revisions with different wording.
        'scope_notes'                => $wpdb->prepare("ALTER TABLE %i ADD COLUMN scope_notes TEXT NULL", $estimates),
        // First-viewed timestamp + a running view count for the public
        // quote page (see paintops_handle_public_quote_request() in
        // customer-payments.php), lets staff see (and get notified) the
        // moment a customer actually opens a quote, not just when they
        // accept or pay. viewed_at only ever gets set once (the first
        // open); view_count keeps incrementing on every open after that.
        'viewed_at'                  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN viewed_at DATETIME NULL", $estimates),
        'view_count'                 => $wpdb->prepare("ALTER TABLE %i ADD COLUMN view_count INT(11) NOT NULL DEFAULT 0", $estimates),
        // E-signature-grade acceptance record (2026-07-19, v1.0.104):
        // the typed full name, exact timestamp, and IP captured when the
        // customer accepts on the public quote page (accepted_date above
        // stays as the legacy date-only field; these are the full record).
        // See paintops_process_quote_accept() in customer-payments.php.
        'accepted_name'              => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_name VARCHAR(190) NULL", $estimates),
        'accepted_at'                => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_at DATETIME NULL", $estimates),
        'accepted_ip'                => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_ip VARCHAR(45) NULL", $estimates),
        // Optional customer-supplied reason from the public quote page's
        // Decline flow (2026-07-19, v1.0.105); declined_date above (which
        // predates the flow) records when. Both cleared if the customer
        // later accepts (re-accept allowed, Mike's pick).
        'declined_reason'            => $wpdb->prepare("ALTER TABLE %i ADD COLUMN declined_reason TEXT NULL", $estimates),
        // An acceptance the office recorded by hand (audit 2026-10-26,
        // decision 1b): the staff user who recorded it and how the
        // customer gave it (phone, in_person, paper, email). NULL on an
        // acceptance the customer made online, so the quote screen and
        // the history can say which it was.
        'accepted_by'                => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_by INT(11) NULL", $estimates),
        'accepted_how'               => $wpdb->prepare("ALTER TABLE %i ADD COLUMN accepted_how VARCHAR(20) NULL", $estimates),
    ];
    foreach ($estimate_columns as $column => $sql) {
        if (!$column_exists($estimates, $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every value in the array above is built with $wpdb->prepare() and a %i identifier
            $wpdb->query($sql);
        }
    }

    // Customer's service-address state, see the matching custServiceState
    // column on the jobs table above. Kept in sync here too so an existing
    // customer record picked on the job form (or matched by email/phone in
    // paintops_find_or_create_customer()) actually has somewhere to store
    // it, instead of the value only ever surviving on whichever one job it
    // was typed into.
    // WIDEN A COLUMN THAT IS TOO NARROW, ON WHICHEVER TABLE.
    //
    // THE WIDENING USED TO STOP AT THE BOUNDARY, and the case it was
    // undertaken for is the case that broke. cs_leads.state is VARCHAR(60)
    // and cs_customers.service_state was widened to match, but
    // cs_jobs.custServiceState stayed VARCHAR(2). So a UK site could take a
    // quote request saying "Greater London", store it perfectly, and then
    // fail the whole job insert on strict-mode MySQL the moment the painter
    // converted it, AFTER the customer record had already been created. On
    // a non-strict host it silently became "Gr" on every quote and invoice
    // while the customer record still read correctly.
    //
    // Same shape for the postal code: the lead holds 20 characters and both
    // downstream columns held 10, with no maxlength or server-side cap
    // anywhere. "34224-1234 (rear unit)" and most non-US postcodes with a
    // suffix are over 10; ZIP+4 is exactly 10 and squeaked through, which is
    // why nobody had hit it.
    //
    // Widening a VARCHAR is metadata-only and preserves every existing
    // value byte for byte, so this is safe on a live table.
    $po_widen = static function (string $table, string $column, int $to) use ($wpdb, $column_exists) {
        if (!$column_exists($table, $column)) {
            return;
        }
        $len = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            $table, $column));
        // A zero or NULL answer means INFORMATION_SCHEMA told us nothing.
        // Widen anyway: MODIFY to the same width is a no-op, and silently
        // leaving a column narrow is the failure this exists to prevent.
        if ($len === 0 || $len < $to) {
            $wpdb->query($wpdb->prepare(
                "ALTER TABLE %i MODIFY COLUMN %i VARCHAR(" . (int) $to . ") NOT NULL DEFAULT ''",
                $table, $column));
        }
    };

    $po_widen($jobs, 'custServiceState', 60);
    $po_widen($jobs, 'custServiceZip', 20);

    $customers = paintops_table('customers');
    if (!$column_exists($customers, 'service_state')) {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN service_state VARCHAR(60) NOT NULL DEFAULT ''", $customers) );
    }
    $po_widen($customers, 'service_state', 60);
    $po_widen($customers, 'service_zip', 20);

    // THE PHONE, REDUCED TO THE DIGITS THAT IDENTIFY IT (2026-09-24).
    //
    // paintops_find_or_create_customer() matched phones as EXACT STRINGS,
    // so "941-555-1234" and "(941) 555-1234" were two different people as
    // far as it was concerned, and a customer who once gave their number
    // one way and later the other got a second record. The quote request
    // form made that worse: a homeowner types their number however they
    // like and nobody is there to normalize it.
    //
    // Stored rather than computed per query on purpose. MySQL before 8.0
    // has no REGEXP_REPLACE, so there is no portable way to strip
    // punctuation in SQL, and doing it in PHP would mean reading every
    // customer row to answer one match.
    if (!$column_exists($customers, 'phone_digits')) {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN phone_digits VARCHAR(20) NOT NULL DEFAULT ''", $customers) );
    }
    // THE IMPORT STAMP. Every customer written by the CSV importer carries
    // the id of the import that created it, which is the only thing that
    // makes Undo possible: without it, "remove everything that import added"
    // has no way to know which rows those were. Zero means the record was
    // not imported, which is every customer that existed before this column.
    //
    // In the migration as well as the CREATE TABLE, because dbDelta cannot be
    // relied on to add a column on every host.
    if (!$column_exists($customers, 'import_id')) {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN import_id BIGINT UNSIGNED NOT NULL DEFAULT 0", $customers) );
    }
    if ($column_exists($customers, 'import_id')) {
        $po_imp_index = (bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM %i WHERE Key_name = %s", $customers, 'import_id'));
        if (!$po_imp_index) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY import_id (import_id)", $customers) );
        }
    }

    // VOID AND REVISION STATE ON INVOICES. voided_at/voided_by/void_reason
    // record what happened and why; replaces_id/replaced_by_id chain an
    // invoice to the one that superseded it, so a customer holding the old
    // number can be pointed at the new one. In the migration as well as the
    // CREATE TABLE, because dbDelta cannot be relied on to add a column on
    // every host.
    $po_inv_t = paintops_table('job_invoices');
    if ($po_inv_t !== '') {
        $po_inv_cols = [
            'voided_at'      => "ALTER TABLE %i ADD COLUMN voided_at DATETIME NULL",
            'voided_by'      => "ALTER TABLE %i ADD COLUMN voided_by BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'void_reason'    => "ALTER TABLE %i ADD COLUMN void_reason VARCHAR(190) NOT NULL DEFAULT ''",
            'replaces_id'    => "ALTER TABLE %i ADD COLUMN replaces_id BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'replaced_by_id' => "ALTER TABLE %i ADD COLUMN replaced_by_id BIGINT UNSIGNED NOT NULL DEFAULT 0",
            // What the job had already been paid when this invoice was raised, so
            // those payments are never subtracted from it again (2026-09-29 audit,
            // P1). -1 = raised before this column existed; the balance helper then
            // treats payments dated on or before the creation date as prior.
            'paid_before_cents' => "ALTER TABLE %i ADD COLUMN paid_before_cents BIGINT NOT NULL DEFAULT -1",
        ];
        foreach ($po_inv_cols as $po_inv_col => $po_inv_sql) {
            if (!$column_exists($po_inv_t, $po_inv_col)) {
                $wpdb->query( $wpdb->prepare($po_inv_sql, $po_inv_t) );
            }
        }
    }

    // QUOTE TOTALS IN CENTS (Mike 2026-09-29, "yes, please use decimals").
    // estTotal, estTax and upsell_accepted_total were INT dollars, so a quote
    // could never carry pence or cents and disagreed with Financials by up
    // to 99 cents. dbDelta does not reliably change a column's type, so the
    // MODIFY is explicit; an int value widens to x.00 with nothing lost.
    //
    // The type is read with SHOW COLUMNS, never information_schema: on Mike's
    // test host (2026-09-29 evening) an information_schema lookup by table
    // name answered zero rows (MySQL 8 compares TABLE_NAME case-sensitively
    // and some hosts store the name lower-cased), which would have skipped
    // the widening silently. SHOW COLUMNS is what $column_exists uses and it
    // answered correctly on the same host.
    $po_est_t = paintops_table('estimates');
    if ($po_est_t !== '') {
        $po_dec_targets = [
            [$po_est_t, 'estTotal'], [$po_est_t, 'estTax'], [$po_est_t, 'upsell_accepted_total'],
            [paintops_table('estimate_upsells'), 'accepted_amount'],
        ];
        foreach ($po_dec_targets as [$po_dec_tbl, $po_dec_col]) {
            if ($po_dec_tbl === '') {
                continue;
            }
            $po_dec_row  = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $po_dec_tbl, $po_dec_col), ARRAY_A);
            $po_dec_type = is_array($po_dec_row) ? strtolower((string) ($po_dec_row['Type'] ?? $po_dec_row['type'] ?? '')) : '';
            if ($po_dec_type !== '' && strpos($po_dec_type, 'decimal') !== 0) {
                $wpdb->query( $wpdb->prepare("ALTER TABLE %i MODIFY %i DECIMAL(12,2) NOT NULL DEFAULT 0.00", $po_dec_tbl, $po_dec_col) );
            }
        }
    }

    // 1099 ON A CASH BASIS (audit 2026-09-29, the accountant persona). A
    // 1099-NEC reports what was PAID in the calendar year; hours rows only
    // knew when the work was done. paid_on is stamped by the pay-run tool on
    // the Vendors page (NULL = not yet stamped, reported by work date with a
    // footnote). The payee fields on vendor_meta are what a 1099-NEC needs
    // beside the amount: the legal name, the entity type, the address, the
    // last four of the TIN (the full number stays on the W-9, never here)
    // and how the vendor is paid, since card payments are the processor's
    // 1099-K, not yours.
    $po_hours_t = paintops_table('job_worker_hours');
    if ($po_hours_t !== '' && !$column_exists($po_hours_t, 'paid_on')) {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN paid_on DATE NULL", $po_hours_t) );
    }
    $po_vm_t = paintops_table('vendor_meta');
    if ($po_vm_t !== '') {
        $po_vm_cols = [
            'legal_name'    => "ALTER TABLE %i ADD COLUMN legal_name VARCHAR(191) NOT NULL DEFAULT ''",
            'entity_type'   => "ALTER TABLE %i ADD COLUMN entity_type VARCHAR(20) NOT NULL DEFAULT ''",
            'payee_address' => "ALTER TABLE %i ADD COLUMN payee_address VARCHAR(255) NOT NULL DEFAULT ''",
            'tin_last4'     => "ALTER TABLE %i ADD COLUMN tin_last4 VARCHAR(4) NOT NULL DEFAULT ''",
            'pay_method'    => "ALTER TABLE %i ADD COLUMN pay_method VARCHAR(20) NOT NULL DEFAULT ''",
        ];
        foreach ($po_vm_cols as $po_vm_col => $po_vm_sql) {
            if (!$column_exists($po_vm_t, $po_vm_col)) {
                $wpdb->query( $wpdb->prepare($po_vm_sql, $po_vm_t) );
            }
        }
    }

    // THE REQUEST IMPORTER'S STAMP, on the job and on the quote hung off it.
    // Same reasoning as the customers column above: an undo has to know which
    // rows THIS import created, and 0 means not imported, which is every job
    // and quote that existed before this column. In the migration as well as
    // the CREATE TABLE, because dbDelta cannot be relied on to add a column
    // on every host.
    foreach ([$jobs, $estimates] as $po_imp_table) {
        if ($po_imp_table === '') {
            continue;
        }
        if (!$column_exists($po_imp_table, 'import_id')) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN import_id BIGINT UNSIGNED NOT NULL DEFAULT 0", $po_imp_table) );
        }
        if ($column_exists($po_imp_table, 'import_id')) {
            $po_imp_key = (bool) $wpdb->get_var($wpdb->prepare(
                "SHOW INDEX FROM %i WHERE Key_name = %s", $po_imp_table, 'import_id'));
            if (!$po_imp_key) {
                $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY import_id (import_id)", $po_imp_table) );
            }
        }
    }

    // THE FLOOD CAP'S INDEX. paintops_lead_count_recent_by_ip() filters on
    // submitted_ip and created_at together, and during a flood the rows in
    // range ARE the flood, so request N scanned about N rows. Composite
    // rather than two keys because both columns are in the same WHERE.
    // dbDelta adds it on a fresh install; this is for the one that already
    // has the table.
    $po_leads = paintops_table('leads');
    if ($po_leads !== '' && function_exists('paintops_table_exists') && paintops_table_exists($po_leads)) {
        $po_ip_index = (bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM %i WHERE Key_name = %s", $po_leads, 'submitted_ip_created'));
        if (!$po_ip_index) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY submitted_ip_created (submitted_ip, created_at)", $po_leads) );
        }
    }

    if ($column_exists($customers, 'phone_digits')) {
        $po_pd_index = (bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM %i WHERE Key_name = %s", $customers, 'phone_digits'));
        if (!$po_pd_index) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY phone_digits (phone_digits)", $customers) );
        }

        // BACKFILL, BOUNDED AND SELF-HEALING. Only rows that have a phone
        // and no digits yet, capped so a shop with a long customer list
        // cannot turn an upgrade into a timeout. The WHERE clause means a
        // later run picks up exactly where this one stopped, and a shop
        // whose list is longer than the cap simply keeps the old
        // exact-string match on the remainder until it catches up, which
        // is what they have today. (A phone with fewer than seven digits
        // normalizes to '' and so is re-read on every later run. Harmless:
        // it would take two thousand unreachable phone numbers on one site
        // to stall this, and such a row has nothing to match on anyway.)
        if (function_exists('paintops_phone_digits')) {
            $po_todo = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT id, phone FROM %i WHERE phone <> '' AND phone_digits = '' LIMIT 2000", $customers));
            foreach ($po_todo as $po_row) {
                $po_digits = paintops_phone_digits((string) $po_row->phone);
                if ($po_digits !== '') {
                    $wpdb->update($customers, ['phone_digits' => $po_digits], ['id' => (int) $po_row->id], ['%s'], ['%d']);
                }
            }
        }
    }

    // Job Photos: a free-text caption ("notes") plus whatever metadata
    // the photo itself already carried at capture time, see
    // paintops_extract_photo_exif() in job-photos.php. taken_at/gps_lat/
    // gps_lng only ever get populated when the phone/camera actually
    // embedded that EXIF data (many phones strip GPS by default for
    // privacy), so all three stay NULL, and simply don't render, on
    // any photo that didn't have it. Existing photos uploaded before
    // this shipped keep all four columns NULL/empty, which is exactly
    // how they already looked (no notes, no captured metadata).
    $photos = paintops_table('job_photos');
    $photo_columns = [
        'notes'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN notes TEXT NULL", $photos),
        'taken_at' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN taken_at DATETIME NULL", $photos),
        'gps_lat'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN gps_lat DECIMAL(10,7) NULL", $photos),
        'gps_lng'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN gps_lng DECIMAL(10,7) NULL", $photos),
        // Before/After pairing (see paintops_pair_photos() in
        // job-photos.php), photo_role is 'before'/'after'/NULL (an
        // ordinary, unpaired photo, the vast majority of existing
        // rows, unaffected by this feature). paired_photo_id points at
        // the other photo in the pair and is kept symmetric on both
        // rows (before.paired_photo_id = after.id and vice versa), so
        // either side can be looked up directly without a join.
        'photo_role'      => $wpdb->prepare("ALTER TABLE %i ADD COLUMN photo_role VARCHAR(10) NULL", $photos),
        'paired_photo_id' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN paired_photo_id BIGINT UNSIGNED NULL", $photos),
        // PRIVATE STORAGE (receipts 2026-09-24, job photos 1.2.081). A
        // row carries either this file name or the old attachment_id,
        // never both once it has been moved. See includes/receipt-storage.php,
        // includes/photo-storage.php and the batched migration on the
        // Checkup screen.
        'private_file'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN private_file VARCHAR(190) NULL", $photos),
    ];
    foreach ($photo_columns as $column => $sql) {
        if (!$column_exists($photos, $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every value in the array above is built with $wpdb->prepare() and a %i identifier
            $wpdb->query($sql);
        }
    }

    // The same private-storage column on the other two receipt surfaces.
    // These are listed here as well as in their CREATE TABLE statements
    // because dbDelta is not reliable at adding a column on every host,
    // and a missing column here means an upload that reports success and
    // stores nothing.
    foreach ([
        'business_expenses' => 'receipt_file',
        'vehicle_log'       => 'receipt_file',
    ] as $slug => $column) {
        $t = paintops_table($slug);
        if ($t !== '' && !$column_exists($t, $column)) {
            $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD COLUMN receipt_file VARCHAR(190) NULL", $t) );
        }
    }

    // Communications log, opened up from "what the platform emailed" to
    // "every way this business talked to this customer" (Mike
    // 2026-09-17). Every column is additive and every default keeps an
    // existing row reading exactly as it always has:
    //
    //   direction     'out' by default, because every row written before
    //                 this was something the business sent. 'in' is only
    //                 ever set by a hand-written entry.
    //   entry_source  'system' by default for the same reason. This is
    //                 the column that decides whether a row can be
    //                 edited, so it is stored rather than inferred from
    //                 the comm_type prefix: a record whose editability
    //                 depends on string matching is a record waiting to
    //                 be wrong.
    //   occurred_at   WHEN THE CONTACT HAPPENED, which is not sent_at.
    //                 sent_at is when the row was written, and for a
    //                 phone call remembered on Friday afternoon those
    //                 are different days. NULL on every existing row and
    //                 read with a COALESCE back to sent_at, so nothing
    //                 already logged moves.
    //   edited_at /   Stamped when a hand-written entry is corrected, so
    //   edited_by     the page can say a row was edited and by whom
    //                 rather than quietly presenting the new version.
    $comm_log = paintops_table('comm_log');
    $comm_columns = [
        'direction'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN direction VARCHAR(3) NOT NULL DEFAULT 'out'", $comm_log),
        'note'         => $wpdb->prepare("ALTER TABLE %i ADD COLUMN note TEXT NULL", $comm_log),
        'occurred_at'  => $wpdb->prepare("ALTER TABLE %i ADD COLUMN occurred_at DATETIME NULL", $comm_log),
        'entry_source' => $wpdb->prepare("ALTER TABLE %i ADD COLUMN entry_source VARCHAR(10) NOT NULL DEFAULT 'system'", $comm_log),
        'edited_at'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN edited_at DATETIME NULL", $comm_log),
        'edited_by'    => $wpdb->prepare("ALTER TABLE %i ADD COLUMN edited_by BIGINT UNSIGNED NOT NULL DEFAULT 0", $comm_log),
    ];
    foreach ($comm_columns as $column => $sql) {
        if (!$column_exists($comm_log, $column)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every value in the array above is built with $wpdb->prepare() and a %i identifier
            $wpdb->query($sql);
        }
    }

    if (!$column_exists($estimates, 'public_token')) {
        return; // ALTER above failed silently somehow; index add below would too.
    }
    $index_exists = (bool) $wpdb->get_var($wpdb->prepare(
        "SHOW INDEX FROM %i WHERE Key_name = %s", $estimates, 'public_token'));
    if (!$index_exists) {
        $wpdb->query( $wpdb->prepare("ALTER TABLE %i ADD KEY public_token (public_token)", $estimates) );
    }
}

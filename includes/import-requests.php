<?php
/**
 * PaintClarity request importer: the engine.
 *
 * Turns a CSV of jobs, quotes, estimates or bids into REQUESTS, which is to
 * say cs_jobs rows at jobType = 1, each one attached to a customer, with a
 * quote hung off it when the file carries money or line items.
 *
 * FREE, LIKE THE CUSTOMER IMPORTER. There is no paintops_is_pro() gate
 * anywhere in this file, and there is no is__premium_only() block around it
 * either, so Freemius leaves it byte-identical in the free build. That is
 * deliberate and it is checked: a feature that is free by intention and
 * premium-only by file placement fails silently, on customers' sites only.
 *
 * No HTML lives here. The screens are in includes/import-screen.php.
 *
 * WHY THIS ONE IS HARDER THAN CUSTOMERS. The customer importer is flat: every
 * row stands alone and the worst case is a duplicate, which is annoying. This
 * one is relational, and the worst case is a painter's work history attached
 * to the wrong homeowner. Every judgement call below is arranged around that,
 * which is why rows the code is not sure about are skipped rather than
 * guessed, and why nothing ever imports as a won job.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Field keys and the labels the painter sees on the mapping screen.
 *
 * All optional. There are no required columns, for the same reason the
 * customer importer has none: a required column rejects a whole file over a
 * naming difference. The floor is a rule about the finished row instead, in
 * paintops_import_request_usable().
 */
function paintops_import_request_fields(): array {
    return [
        'customer_name'  => 'Customer name',
        'customer_first' => 'Customer first name',
        'customer_last'  => 'Customer last name',
        'customer_email' => 'Customer email',
        'customer_phone' => 'Customer phone',
        'title'          => 'Job title',
        'description'    => 'Description of work',
        'address'        => 'Job address',
        'city'           => 'City',
        'state'          => 'State',
        'zip'            => 'Zip',
        'date'           => 'Date',
        'days'           => 'Days on site',
        'total'          => 'Quote total',
        'tax'            => 'Tax',
        'line_items'     => 'Line items',
        'notes'          => 'Notes',
    ];
}

/**
 * Header spellings from real exports, normalized the same way
 * paintops_import_normalize_header() normalizes a file's headers.
 *
 * Order matters inside each field: paintops_import_guess_map() takes the
 * first match and leaves the rest for the painter, so the likeliest spelling
 * goes first.
 */
function paintops_import_request_synonyms(): array {
    return [
        'customer_first' => ['client first name', 'customer first name', 'first name', 'contact first name'],
        'customer_last'  => ['client last name', 'customer last name', 'last name', 'contact last name'],
        'customer_name'  => [
            'client', 'client name', 'customer', 'customer name', 'contact',
            'contact name', 'company', 'company name', 'bill to', 'billed to',
            'client company name', 'customer full name', 'name',
        ],
        'customer_email' => ['client email', 'customer email', 'email', 'email address', 'contact email', 'e mail'],
        'customer_phone' => [
            'client phone', 'customer phone', 'phone', 'phone number',
            'main phone', 'mobile phone', 'mobile', 'cell', 'cell phone',
            'contact phone', 'telephone',
        ],
        'title'          => [
            'title', 'job title', 'job name', 'quote title', 'estimate title',
            'name of job', 'project', 'project name', 'service', 'service name',
            'job type', 'work type', 'subject',
        ],
        'description'    => [
            'description', 'description of work', 'job description', 'scope',
            'scope of work', 'work description', 'details', 'job details',
            'estimate description', 'quote description', 'work to be done',
        ],
        'address'        => [
            'address', 'job address', 'service address', 'street', 'street address',
            'address 1', 'address line 1', 'property address', 'site address',
            'job site', 'job site address', 'location',
        ],
        'city'           => ['city', 'job city', 'service city', 'town'],
        'state'          => ['state', 'job state', 'service state', 'province', 'state province', 'state or province'],
        'zip'            => ['zip', 'zip code', 'postal code', 'postcode', 'job zip', 'service zip'],
        'date'           => [
            'date', 'job date', 'start date', 'scheduled date', 'schedule date',
            'quote date', 'estimate date', 'created date', 'date created',
            'date sent', 'sent date', 'visit date', 'appointment date',
        ],
        'days'           => ['days', 'days on site', 'duration', 'duration days', 'number of days', 'job days'],
        'total'          => [
            'total', 'quote total', 'estimate total', 'job total', 'amount',
            'total amount', 'price', 'total price', 'grand total', 'subtotal',
            'value', 'quote amount', 'estimate amount',
        ],
        'tax'            => ['tax', 'tax amount', 'sales tax', 'total tax', 'gst', 'hst', 'vat'],
        'line_items'     => [
            'line items', 'line item', 'items', 'items and services',
            'products and services', 'line items and services', 'services',
            'line item description', 'work items',
        ],
        'notes'          => ['notes', 'note', 'internal notes', 'private notes', 'comments', 'remarks', 'memo', 'message'],
    ];
}

/**
 * The two things an imported request can be, which is the one question the
 * painter has to answer and the reason the dashboard does not lie afterwards.
 *
 * 'history' is the default and it sets exclude_from_reports, so the rows are
 * searchable and show on the customer's page but stay out of the quote
 * acceptance rate and out of "Needs Your Attention". A painter bringing
 * fourteen months of PaintScout across is not asking to be chased about any
 * of it.
 *
 * 'open' leaves the flag at 0, so the rows behave exactly like a quote typed
 * in by hand, follow-up reminders included.
 */
function paintops_import_request_modes(): array {
    return [
        'history' => 'Past work, for my records',
        'open'    => 'Open quotes I am still waiting on',
    ];
}

/* =====================================================================
 * 1. READING A ROW
 * ===================================================================== */

/**
 * Apply the column mapping to one row and clean up what came back.
 *
 * Deliberately a separate function from paintops_import_map_row() rather than
 * a wider version of it: this vocabulary has dates and money in it, and the
 * customer mapper has no business knowing about either.
 */
function paintops_import_request_map_row(array $row, array $map, array $headers = [], bool $keep_extra = false): array {
    $out = array_fill_keys(array_keys(paintops_import_request_fields()), '');

    foreach ($map as $i => $field) {
        $i = (int) $i;
        if (!array_key_exists($i, $row) || !isset($out[$field])) {
            continue;
        }
        $value = trim((string) $row[$i]);
        if ($value === '') {
            continue;
        }
        // description, line_items and notes are the three that can legitimately
        // carry newlines, so they keep them.
        $out[$field] = in_array($field, ['description', 'line_items', 'notes'], true)
            ? sanitize_textarea_field($value)
            : sanitize_text_field($value);
    }

    // The combined name only fills what a split pair left empty, so a file
    // carrying both keeps its good data. Same rule, and the same splitter, as
    // the customer importer, which is what makes a customer file and a job
    // file from the same system agree with each other for free.
    if ($out['customer_name'] !== '') {
        list($first, $last) = paintops_import_split_name($out['customer_name']);
        if ($out['customer_first'] === '') {
            $out['customer_first'] = $first;
        }
        if ($out['customer_last'] === '') {
            $out['customer_last'] = $last;
        }
    }
    unset($out['customer_name']);

    if ($out['state'] !== '' && function_exists('paintops_state_case')) {
        $out['state'] = paintops_state_case($out['state']);
    }

    // Anything we cannot hold goes in the notes rather than in the bin. Same
    // reasoning as the customer importer: a tag, a lead source, a salesperson
    // column has nowhere to live on cs_jobs, and dropping it silently would be
    // the importer quietly losing a painter's data.
    if ($keep_extra && !empty($headers)) {
        $extra = [];
        foreach ($headers as $i => $header) {
            $i = (int) $i;
            if (isset($map[$i])) {
                continue;
            }
            $header = trim((string) $header);
            $value  = isset($row[$i]) ? trim((string) $row[$i]) : '';
            if ($header === '' || $value === '') {
                continue;
            }
            $extra[] = sanitize_text_field($header) . ': ' . sanitize_text_field($value);
        }
        if (!empty($extra)) {
            $block = "Imported from your old system:\n" . implode("\n", $extra);
            $out['notes'] = ($out['notes'] === '') ? $block : $out['notes'] . "\n\n" . $block;
        }
    }

    return $out;
}

/**
 * Parse a date into day, month and year integers, or zeros.
 *
 * cs_jobs has no date column. It has startDay, startMonth and startYear, so a
 * date has to be taken apart, and taking a date apart wrongly is how an
 * imported job ends up scheduled in the wrong month.
 *
 * TWO FORMATS ONLY, AND EVERYTHING ELSE IS LEFT UNSCHEDULED. ISO first because
 * YYYY-MM-DD cannot be read two ways, then month/day/year because this plugin
 * is United States English only and the mapping screen says so out loud.
 * 03/04/2026 is March 4th here and the UI must not leave that to chance.
 *
 * An unscheduled imported request is a small nuisance the painter can fix in
 * one click. A request scheduled in the wrong month is a missed appointment,
 * so a date this function cannot read with certainty is not a date.
 *
 * @return array{d:int,m:int,y:int,ok:bool,given:bool}
 */
function paintops_import_parse_date(string $raw): array {
    $none = ['d' => 0, 'm' => 0, 'y' => 0, 'ok' => false, 'given' => false];

    $raw = trim($raw);
    if ($raw === '') {
        return $none;
    }
    $none['given'] = true;

    // Drop a time portion if one rode along ("2026-03-04 09:30", "3/4/2026 9am").
    $raw = (string) preg_replace('/[T\s]+\d{1,2}:\d{2}(:\d{2})?\s*(am|pm|AM|PM)?.*$/', '', $raw);
    $raw = (string) preg_replace('/\s+\d{1,2}\s*(am|pm|AM|PM)$/', '', $raw);
    $raw = trim($raw);

    $d = $m = $y = 0;

    // ISO: 2026-03-04 or 2026/03/04.
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $raw, $hit)) {
        $y = (int) $hit[1];
        $m = (int) $hit[2];
        $d = (int) $hit[3];
    // United States order: 3/4/2026, 03-04-26.
    } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $raw, $hit)) {
        $m = (int) $hit[1];
        $d = (int) $hit[2];
        $y = (int) $hit[3];
        if ($y < 100) {
            // A two-digit year is already a guess. Keep it a narrow one: 70 to
            // 99 is the 1900s, everything else this century.
            $y += ($y >= 70) ? 1900 : 2000;
        }
    } else {
        return $none;
    }

    if (!checkdate($m, $d, $y)) {
        return $none;
    }

    // A year outside this range is a typo or a serial number, not a date.
    if ($y < 1990 || $y > 2100) {
        return $none;
    }

    return ['d' => $d, 'm' => $m, 'y' => $y, 'ok' => true, 'given' => true];
}

/**
 * Parse a money value, to the cent, or null when it is not a number.
 *
 * Whole dollars until 1.2.080: estTotal and estTax became DECIMAL in
 * 1.2.064 and the importer kept rounding, so a $1,234.56 quote imported as
 * $1,235.00 and the screen still said "stored in whole dollars" (audit
 * 2026-10-13, P2-14). Cents are kept now.
 *
 * Returns null rather than 0 for unparseable input, because 0 is a real
 * amount and a silent 0 is a fabricated one.
 */
function paintops_import_parse_money(string $raw): ?float {
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }

    // An accounting-style negative, ($1,200.00).
    $negative = (bool) preg_match('/^\(.*\)$/', $raw);

    // Currency symbols, letters, spaces and thousands separators all go. What
    // is left has to be a plain number or this is not money.
    $clean = (string) preg_replace('/[^0-9.\-]/', '', $raw);
    $clean = (string) preg_replace('/(?<=.)-/', '', $clean);

    if ($clean === '' || $clean === '-' || $clean === '.' || !is_numeric($clean)) {
        return null;
    }

    $value = (float) $clean;
    if ($negative && $value > 0) {
        $value = -$value;
    }

    return round($value, 2);
}

/* =====================================================================
 * 2. FINDING THE CUSTOMER, WHICH IS THE WHOLE PROBLEM
 * ===================================================================== */

/**
 * Work out which customer this row belongs to, writing nothing.
 *
 * THE LADDER, FIRST HIT WINS:
 *
 *   1. email exact          attach
 *   2. phone digits exact   attach
 *   3. name matches exactly ONE customer   attach, and say so
 *   4. name matches MORE THAN ONE          skip the row
 *   5. nothing matches                     new customer
 *
 * Steps 1 and 2 are what paintops_find_or_create_customer() already does, and
 * that is the app's own matcher, so this uses the same two tests in the same
 * order. It does NOT hand that function an empty email and phone, because it
 * would then create a fresh customer for every single job row and duplicate
 * the book the painter has just imported. That is the single most likely way
 * for this importer to be quietly useless.
 *
 * STEP 3 IS THE ONE REAL DEPARTURE FROM THE CUSTOMER IMPORTER, WHICH NEVER
 * MATCHES ON A NAME. It is necessary, because most job exports carry a client
 * name and nothing else about the client. It is safe only because of three
 * things together: exactly one match is required, the count is reported on the
 * preview before a single row is written, and the matched-by-name rows come
 * back as a CSV the painter can check against reality.
 *
 * STEP 4 SKIPS RATHER THAN PICKING. There is no "attach to the most recent"
 * option, because that is a guess wearing the costume of a choice. The skipped
 * file tells the painter to add an email or phone column, which is a fix they
 * can actually make.
 *
 * @return array{id:int,how:string,candidates:int}
 *         how is one of email, phone, name, none, ambiguous.
 */
function paintops_import_request_resolve_customer(array $mapped): array {
    global $wpdb;

    $out   = ['id' => 0, 'how' => 'none', 'candidates' => 0];
    $table = paintops_table('customers');
    if ($table === '') {
        return $out;
    }

    $email = sanitize_email((string) ($mapped['customer_email'] ?? ''));
    $phone = trim((string) ($mapped['customer_phone'] ?? ''));
    $first = trim((string) ($mapped['customer_first'] ?? ''));
    $last  = trim((string) ($mapped['customer_last'] ?? ''));

    if ($email !== '') {
        $hit = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE email = %s AND email != '' ORDER BY id ASC LIMIT 1", $table, $email));
        if ($hit > 0) {
            return ['id' => $hit, 'how' => 'email', 'candidates' => 1];
        }
    }

    if ($phone !== '') {
        $hit = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE phone = %s AND phone != '' ORDER BY id ASC LIMIT 1", $table, $phone));
        if ($hit > 0) {
            return ['id' => $hit, 'how' => 'phone', 'candidates' => 1];
        }

        $digits = function_exists('paintops_phone_digits') ? paintops_phone_digits($phone) : '';
        if ($digits !== '' && function_exists('paintops_customers_have_phone_digits') && paintops_customers_have_phone_digits()) {
            $hit = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM %i WHERE phone_digits = %s AND phone_digits != '' ORDER BY id ASC LIMIT 1", $table, $digits));
            if ($hit > 0) {
                return ['id' => $hit, 'how' => 'phone', 'candidates' => 1];
            }
        }
    }

    if ($first !== '' || $last !== '') {
        // LOWER() and TRIM() explicitly rather than trusting the collation: a
        // case-insensitive collation is the common case but utf8mb4_bin is not
        // impossible, and an import that behaves differently per host is worse
        // than one that is a little slower. This defeats the index, which is
        // fine for a one-off run over a few thousand customers.
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i
              WHERE LOWER(TRIM(first_name)) = %s AND LOWER(TRIM(last_name)) = %s
              ORDER BY id ASC LIMIT 5",
            $table,
            strtolower($first),
            strtolower($last)
        )));

        $found = count($ids);
        if ($found === 1) {
            return ['id' => $ids[0], 'how' => 'name', 'candidates' => 1];
        }
        if ($found > 1) {
            return ['id' => 0, 'how' => 'ambiguous', 'candidates' => $found];
        }
    }

    return $out;
}

/**
 * THE FLOOR. Is this row a record of work, or just a name?
 *
 * It has to name somebody, AND carry at least one of a title, a description,
 * an address or a total. A row that names a customer and says nothing else is
 * not a job, it is a second copy of the customer, and a hundred of those make
 * the jobs list worse rather than better.
 *
 * A rule about the finished mapped row, never about the source file's headers,
 * which is what lets it survive any spelling a painting app invents.
 */
function paintops_import_request_usable(array $mapped): bool {
    $named = (trim((string) ($mapped['customer_first'] ?? '')) !== ''
        || trim((string) ($mapped['customer_last'] ?? '')) !== ''
        || sanitize_email((string) ($mapped['customer_email'] ?? '')) !== ''
        || trim((string) ($mapped['customer_phone'] ?? '')) !== '');

    if (!$named) {
        return false;
    }

    return (trim((string) ($mapped['title'] ?? '')) !== ''
        || trim((string) ($mapped['description'] ?? '')) !== ''
        || trim((string) ($mapped['address'] ?? '')) !== ''
        || trim((string) ($mapped['total'] ?? '')) !== ''
        || trim((string) ($mapped['line_items'] ?? '')) !== '');
}

/**
 * Why a row is being skipped, in words a painter can act on.
 */
function paintops_import_request_skip_reason(array $mapped, array $resolved): string {
    if (($resolved['how'] ?? '') === 'ambiguous') {
        return 'More than one customer has this name, so we did not guess. Add an email or phone column for this row.';
    }

    $named = (trim((string) ($mapped['customer_first'] ?? '')) !== ''
        || trim((string) ($mapped['customer_last'] ?? '')) !== ''
        || sanitize_email((string) ($mapped['customer_email'] ?? '')) !== ''
        || trim((string) ($mapped['customer_phone'] ?? '')) !== '');

    if (!$named) {
        return 'No customer on this row.';
    }

    if (!paintops_import_request_usable($mapped)) {
        return 'Nothing to record. A job needs a title, a description, an address or a total.';
    }

    return 'Skipped.';
}

/**
 * The customer this row would create, in the shape the customer floor wants,
 * so a new customer made by the request importer clears the same bar as one
 * made by the customer importer.
 */
function paintops_import_request_customer_fields(array $mapped): array {
    return [
        'first_name' => (string) ($mapped['customer_first'] ?? ''),
        'last_name'  => (string) ($mapped['customer_last'] ?? ''),
        'email'      => (string) ($mapped['customer_email'] ?? ''),
        'phone'      => (string) ($mapped['customer_phone'] ?? ''),
        'address'    => (string) ($mapped['address'] ?? ''),
        'city'       => (string) ($mapped['city'] ?? ''),
        'state'      => (string) ($mapped['state'] ?? ''),
        'zip'        => (string) ($mapped['zip'] ?? ''),
        'notes'      => '',
    ];
}

/* =====================================================================
 * 3. THE PREVIEW AND THE RUN, OFF ONE SET OF RULES
 * ===================================================================== */

/**
 * What WOULD happen, writing nothing.
 *
 * Shares every decision with paintops_import_request_run() below, so the
 * numbers on the preview cannot drift from the numbers after the import. The
 * customer importer's preview and run are built the same way and for the same
 * reason.
 *
 * @return array{added:int,skipped:int,new_customers:int,by_name:int,
 *               ambiguous:int,quotes:int,unscheduled:int,bad_money:int,
 *               samples:array,skips:array,name_matches:array}
 */
function paintops_import_request_plan(array $rows, array $map, array $headers, bool $keep_extra, int $sample_limit = 3): array {
    $counts = [
        'added' => 0, 'skipped' => 0, 'new_customers' => 0, 'by_name' => 0,
        'ambiguous' => 0, 'quotes' => 0, 'unscheduled' => 0, 'bad_money' => 0,
        'samples' => [], 'skips' => [], 'name_matches' => [],
    ];

    // A plan cannot create customers, so a row whose customer does not exist
    // yet is counted against this set rather than the table. Two rows for the
    // same new customer must count as one new customer, or the preview
    // overstates what the import will do.
    $pending = [];

    foreach ($rows as $row) {
        $mapped = paintops_import_request_map_row((array) $row, $map, $headers, $keep_extra);

        if (!paintops_import_request_usable($mapped)) {
            $counts['skipped']++;
            if (count($counts['skips']) < 50) {
                $counts['skips'][] = ['row' => $mapped, 'why' => paintops_import_request_skip_reason($mapped, ['how' => 'none'])];
            }
            continue;
        }

        $resolved = paintops_import_request_resolve_customer($mapped);

        if ($resolved['how'] === 'ambiguous') {
            $counts['skipped']++;
            $counts['ambiguous']++;
            if (count($counts['skips']) < 50) {
                $counts['skips'][] = ['row' => $mapped, 'why' => paintops_import_request_skip_reason($mapped, $resolved)];
            }
            continue;
        }

        if ($resolved['how'] === 'name') {
            $counts['by_name']++;
            if (count($counts['name_matches']) < 200) {
                $counts['name_matches'][] = [
                    'name'        => trim($mapped['customer_first'] . ' ' . $mapped['customer_last']),
                    'title'       => paintops_import_request_title($mapped),
                    'customer_id' => $resolved['id'],
                ];
            }
        }

        if ($resolved['how'] === 'none') {
            $key = strtolower(trim($mapped['customer_first'] . '|' . $mapped['customer_last'] . '|'
                . $mapped['customer_email'] . '|' . $mapped['customer_phone']));
            if (!isset($pending[$key])) {
                $pending[$key] = true;
                $counts['new_customers']++;
            }
        }

        $date = paintops_import_parse_date((string) $mapped['date']);
        if (!$date['ok']) {
            $counts['unscheduled']++;
        }

        $money = paintops_import_parse_money((string) $mapped['total']);
        if ($money === null && trim((string) $mapped['total']) !== '') {
            $counts['bad_money']++;
        }
        if (paintops_import_request_has_quote($mapped)) {
            $counts['quotes']++;
        }

        $counts['added']++;

        if (count($counts['samples']) < $sample_limit) {
            $counts['samples'][] = [
                'customer' => trim($mapped['customer_first'] . ' ' . $mapped['customer_last']),
                'how'      => $resolved['how'],
                'title'    => paintops_import_request_title($mapped),
                'date'     => $date['ok'] ? sprintf('%04d-%02d-%02d', $date['y'], $date['m'], $date['d']) : '',
                'total'    => $money,
            ];
        }
    }

    return $counts;
}

/**
 * The title an imported request will carry.
 *
 * Never blank: a row with no title is listed by its address, and a row with
 * neither is listed as an imported request, which is at least honest. A blank
 * title in the jobs list is a row the painter cannot identify at all.
 */
function paintops_import_request_title(array $mapped): string {
    foreach (['title', 'address'] as $field) {
        $value = trim((string) ($mapped[$field] ?? ''));
        if ($value !== '') {
            return paintops_strcut($value, 180);
        }
    }

    return 'Imported request';
}

/**
 * Is there anything to put in a quote, or would this be a blank $0 estimate?
 *
 * A quote row is only created when the file actually carries money or line
 * items. Hanging an empty estimate on every imported request would put
 * hundreds of $0 quotes into the acceptance-rate math and the quote lists for
 * no benefit at all.
 */
function paintops_import_request_has_quote(array $mapped): bool {
    if (trim((string) ($mapped['line_items'] ?? '')) !== '') {
        return true;
    }

    return paintops_import_parse_money((string) ($mapped['total'] ?? '')) !== null;
}

/**
 * Do it. Same decisions as the plan, in the same order.
 *
 * @param string $mode One of paintops_import_request_modes().
 */
function paintops_import_request_run(array $rows, array $map, array $headers, bool $keep_extra, string $mode, string $filename): array {
    global $wpdb;

    $counts = [
        'added' => 0, 'skipped' => 0, 'new_customers' => 0, 'by_name' => 0,
        'ambiguous' => 0, 'quotes' => 0, 'unscheduled' => 0, 'bad_money' => 0,
        'import_id' => 0,
    ];

    $jobs      = paintops_table('jobs');
    $estimates = paintops_table('estimates');
    if ($jobs === '' || empty($rows)) {
        return $counts;
    }

    $modes = paintops_import_request_modes();
    $mode  = isset($modes[$mode]) ? $mode : 'history';
    // 'history' keeps these rows out of the acceptance rate and out of the
    // attention panel. See paintops_import_request_modes().
    $exclude = ($mode === 'history') ? 1 : 0;

    $import_id = paintops_import_open('requests', $filename, count($rows));
    if ($import_id <= 0) {
        return $counts;
    }
    $counts['import_id'] = $import_id;

    foreach ($rows as $row) {
        $mapped = paintops_import_request_map_row((array) $row, $map, $headers, $keep_extra);

        if (!paintops_import_request_usable($mapped)) {
            $counts['skipped']++;
            continue;
        }

        $resolved = paintops_import_request_resolve_customer($mapped);

        if ($resolved['how'] === 'ambiguous') {
            $counts['skipped']++;
            $counts['ambiguous']++;
            continue;
        }

        $customer_id = (int) $resolved['id'];

        if ($customer_id <= 0) {
            // Through paintops_create_customer(), the app's single insert site
            // for a customer row, never a $wpdb->insert() written here.
            $fields = paintops_import_request_customer_fields($mapped);
            $customer_id = function_exists('paintops_create_customer')
                ? (int) paintops_create_customer(
                    $fields['email'], $fields['first_name'], $fields['last_name'],
                    $fields['phone'], $fields['address'], $fields['city'],
                    $fields['zip'], $fields['state'])
                : 0;

            if ($customer_id <= 0) {
                $counts['skipped']++;
                continue;
            }
            $counts['new_customers']++;
        } elseif ($resolved['how'] === 'name') {
            $counts['by_name']++;
        }

        $job_id = paintops_import_request_insert_job($mapped, $customer_id, $import_id, $exclude);
        if ($job_id <= 0) {
            $counts['skipped']++;
            continue;
        }

        $date = paintops_import_parse_date((string) $mapped['date']);
        if (!$date['ok']) {
            $counts['unscheduled']++;
        }
        if (paintops_import_parse_money((string) $mapped['total']) === null && trim((string) $mapped['total']) !== '') {
            $counts['bad_money']++;
        }

        if ($estimates !== '' && paintops_import_request_has_quote($mapped)) {
            if (paintops_import_request_insert_quote($mapped, $job_id, $import_id) > 0) {
                $counts['quotes']++;
            }
        }

        $counts['added']++;
    }

    paintops_import_close($import_id, [
        'added'   => $counts['added'],
        'skipped' => $counts['skipped'],
        'matched' => $counts['by_name'],
        'filled'  => $counts['quotes'],
    ]);

    return $counts;
}

/**
 * Write the cs_jobs row.
 *
 * SET customer_id, NOT custId. They are two unrelated id columns on the same
 * row: customer_id is the foreign key to cs_customers.id, custId is a legacy
 * WordPress USER id written from the job form's own field. Their id spaces
 * overlap numerically, so the mix-up is silent. It shipped as a privacy bug in
 * 1.2.052 and was written again in the customer importer's undo. An imported
 * request has no WordPress user behind it, so custId stays 0.
 *
 * jobType 1 and isBid 0, ALWAYS. Nothing imports as a won job whatever the
 * source file's status column says, because jobType 2 feeds profit math,
 * invoicing and the completed-job reports. A painter marks a request won in
 * one click; nothing undoes a fabricated revenue figure. record_stage,
 * quote_type and job_status are deliberately not written, because the job save
 * does not write them either and their defaults already describe a request.
 */
function paintops_import_request_insert_job(array $mapped, int $customer_id, int $import_id, int $exclude): int {
    global $wpdb;

    $jobs = paintops_table('jobs');
    if ($jobs === '' || $customer_id <= 0) {
        return 0;
    }

    // Name, phone and email come from the CUSTOMER record so the job's own
    // denormalized copy agrees with the customer table. The ADDRESS prefers
    // the row, because a job's address is the job site and that is exactly
    // what a source file's address column means.
    $customer = paintops_import_request_customer_row($customer_id);

    $address = trim((string) $mapped['address']) !== '' ? $mapped['address'] : (string) ($customer['service_address'] ?? '');
    $city    = trim((string) $mapped['city'])    !== '' ? $mapped['city']    : (string) ($customer['city'] ?? '');
    $state   = trim((string) $mapped['state'])   !== '' ? $mapped['state']   : (string) ($customer['state'] ?? '');
    $zip     = trim((string) $mapped['zip'])     !== '' ? $mapped['zip']     : (string) ($customer['zip'] ?? '');

    $date = paintops_import_parse_date((string) $mapped['date']);
    $days = (int) preg_replace('/[^0-9]/', '', (string) $mapped['days']);

    $desc = trim((string) $mapped['description']);
    if ($desc === '' && trim((string) $mapped['line_items']) !== '') {
        $desc = (string) $mapped['line_items'];
    }

    $data = [
        'jobType'            => 1,
        'isBid'              => 0,
        'custId'             => 0,
        'customer_id'        => $customer_id,
        'custFirst'          => (string) ($customer['first_name'] ?? $mapped['customer_first']),
        'custLast'           => (string) ($customer['last_name'] ?? $mapped['customer_last']),
        'custEmail'          => (string) ($customer['email'] ?? $mapped['customer_email']),
        'custPhone'          => (string) ($customer['phone'] ?? $mapped['customer_phone']),
        'custServiceAddress' => $address,
        'custServiceCity'    => $city,
        'custServiceState'   => $state,
        // A zip is an identifier, never a number. %d turned Boston's 02134
        // into 2134 once already, in this same plugin.
        'custServiceZip'     => $zip,
        'jobTitle'           => paintops_import_request_title($mapped),
        'jobDesc'            => $desc,
        'master_notes'       => (string) $mapped['notes'],
        'reqWorkers'         => '',
        'reqDays'            => max(0, $days),
        'startDay'           => $date['d'],
        'startMonth'         => $date['m'],
        'startYear'          => $date['y'],
        'startTime'          => '',
        'exclude_from_reports' => $exclude,
        // The site default, not the column default (online card deposit):
        // an imported request on Free starts with no deposit, like one
        // typed in by hand (setup audit 1.2.092).
        'payment_plan'       => function_exists('paintops_default_payment_plan') ? paintops_default_payment_plan() : 'no_deposit',
        'addedBy'            => get_current_user_id(),
        'created_on'         => current_time('mysql'),
        // No updated_on: that column follows the DATABASE clock (DEFAULT
        // CURRENT_TIMESTAMP, read back through paintops_db_stamp_to_site_ts),
        // and writing site time into it put "Last Updated On" hours before
        // "Job Added On" on every imported request (audit 2026-10-13, P2-6).
        'company_id'         => 1,
        'import_id'          => $import_id,
    ];

    // Formats derived by walking the data's own key order, because
    // $wpdb->insert() matches a format array to a data array BY POSITION and
    // not by key. Hardcoding a second list in a different order is how
    // payment_plan, a string, previously got a %d and became 0.
    $int_fields = [
        'jobType', 'isBid', 'custId', 'customer_id', 'reqDays', 'startDay',
        'startMonth', 'startYear', 'exclude_from_reports', 'addedBy',
        'company_id', 'import_id',
    ];
    $formats = [];
    foreach (array_keys($data) as $key) {
        $formats[] = in_array($key, $int_fields, true) ? '%d' : '%s';
    }

    return $wpdb->insert($jobs, $data, $formats) ? (int) $wpdb->insert_id : 0;
}

/**
 * The customer row, as an array, for the denormalized copy on the job.
 */
function paintops_import_request_customer_row(int $customer_id): array {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '' || $customer_id <= 0) {
        return [];
    }

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $table, $customer_id), ARRAY_A);

    return is_array($row) ? $row : [];
}

/**
 * Write the cs_estimates row and point the job at it.
 *
 * estDetails is LONGTEXT RICH TEXT, which is the one place this plugin is
 * luckier than the rest of the industry. The universal complaint about
 * painting-software exports is that a quote's line items collapse into a
 * single prose cell; here that cell is exactly what the column wants, so a
 * Jobber or Housecall Pro line-items blob drops straight in.
 *
 * The five supplyDesc/supplyCost slots are deliberately left alone. A source
 * file's item count is arbitrary and silently losing item six would be worse
 * than prose that keeps all of them.
 */
function paintops_import_request_insert_quote(array $mapped, int $job_id, int $import_id): int {
    global $wpdb;

    $estimates = paintops_table('estimates');
    $jobs      = paintops_table('jobs');
    if ($estimates === '' || $job_id <= 0) {
        return 0;
    }

    $total = paintops_import_parse_money((string) $mapped['total']);
    $tax   = paintops_import_parse_money((string) $mapped['tax']);

    $details = trim((string) $mapped['line_items']);
    if ($details === '') {
        $details = trim((string) $mapped['description']);
    }
    // Printed later, so it is escaped on the way in as well as on the way out.
    $details = wp_kses_post($details);
    if ($details !== '') {
        $details = wpautop($details);
    }

    $data = [
        'jobID'      => $job_id,
        'quoteTitle' => paintops_import_request_title($mapped),
        'estDetails' => $details,
        'estTotal'   => max(0, round((float) ($total ?? 0), 2)),
        'estTax'     => max(0, round((float) ($tax ?? 0), 2)),
        'accepted'   => 0,
        'isBid'      => 0,
        'status'     => 'draft',
        'supplyDesc1' => '', 'supplyDesc2' => '', 'supplyDesc3' => '',
        'supplyDesc4' => '', 'supplyDesc5' => '',
        'createdOn'  => current_time('mysql'),
        'createdBy'  => get_current_user_id(),
        'company_id' => 1,
        'import_id'  => $import_id,
    ];

    $int_fields = ['jobID', 'accepted', 'isBid', 'createdBy', 'company_id', 'import_id'];
    $float_fields = ['estTotal', 'estTax'];
    $formats    = [];
    foreach (array_keys($data) as $key) {
        $formats[] = in_array($key, $int_fields, true) ? '%d' : (in_array($key, $float_fields, true) ? '%f' : '%s');
    }

    if (!$wpdb->insert($estimates, $data, $formats)) {
        return 0;
    }

    $est_id = (int) $wpdb->insert_id;
    if ($est_id > 0 && $jobs !== '') {
        $job_upd = ['estimateID' => $est_id];
        $job_fmt = ['%d'];
        // THE TAX STAMP (2026-09-29 audit, P2). The quote carried the CSV's
        // tax figure but the job's tax_rate stayed 0, so the quote printed
        // "Includes GST of $255" while Financials said tax 0. Derive the
        // rate the figures imply (tax over the pre-tax amount, four
        // decimals, same precision as the column) and stamp it with the
        // business's current label. A file with no tax stamps nothing.
        // MATCHED TO A CONFIGURED RATE WHEN ONE FITS (audit 2026-10-13,
        // decision 12a): the implied rate is compared with every offered
        // rate (within a quarter of a percent, which covers a rounded tax
        // figure on a small quote); a match stamps that rate's lines, so a
        // two-tax shop's import carries GST + PST and the year report files
        // each under its own name. No match stamps the implied rate as one
        // line under the business's first label, as before.
        $po_tax_f = (float) ($tax ?? 0); $po_tot_f = (float) ($total ?? 0);
        if ($po_tax_f > 0 && $po_tot_f > $po_tax_f) {
            $po_implied = round($po_tax_f / ($po_tot_f - $po_tax_f) * 100, 4);
            $po_match   = null;
            if (function_exists('paintops_tax_rates')) {
                foreach (paintops_tax_rates() as $po_rate) {
                    if (abs((float) $po_rate['percent'] - $po_implied) <= 0.25 && ($po_match === null || abs((float) $po_rate['percent'] - $po_implied) < abs((float) $po_match['percent'] - $po_implied))) {
                        $po_match = $po_rate;
                    }
                }
            }
            if ($po_match !== null) {
                $job_upd['tax_rate']   = (float) $po_match['percent'];
                $job_upd['tax_label']  = (string) $po_match['label'];
                $job_upd['tax2_rate']  = (float) ($po_match['percent2'] ?? 0);
                $job_upd['tax2_label'] = (float) ($po_match['percent2'] ?? 0) > 0 ? (string) ($po_match['label2'] ?? '') : '';
                $job_fmt[] = '%f'; $job_fmt[] = '%s'; $job_fmt[] = '%f'; $job_fmt[] = '%s';
            } else {
                $job_upd['tax_rate']  = $po_implied;
                $job_upd['tax_label'] = function_exists('paintops_tax_label') ? (string) paintops_tax_label() : 'Tax';
                $job_fmt[] = '%f'; $job_fmt[] = '%s';
            }
        }
        $job_upd['updated_on'] = paintops_db_now();
        $job_fmt[]             = '%s';
        $wpdb->update($jobs, $job_upd, ['id' => $job_id], $job_fmt, ['%d']);
    }

    return $est_id;
}

/* =====================================================================
 * 4. UNDO
 * ===================================================================== */

/**
 * Has anything happened to this job since it was imported?
 *
 * The keep rule for requests is stricter than the one for customers, because a
 * job accumulates real work fast and an undo that takes a morning's hours with
 * it is unforgivable. Any of these makes the job the painter's, not the
 * importer's:
 *
 *   worker hours, expenses, photos, payments, an invoice, a check-in, a logged
 *   communication, paint colors, a follow-up visit hanging off it, a quote
 *   somebody added by hand, or a jobType that is no longer 1 because the
 *   request was won.
 */
function paintops_import_job_is_touched(int $job_id): bool {
    global $wpdb;

    if ($job_id <= 0) {
        return false;
    }

    $jobs = paintops_table('jobs');
    if ($jobs !== '') {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT jobType, completed FROM %i WHERE id = %d LIMIT 1", $jobs, $job_id));
        if ($row && ((int) $row->jobType !== 1 || (int) $row->completed === 1)) {
            return true;
        }

        // A follow-up visit, which is itself a job row pointing back at this one.
        $kids = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE parent_job_id = %d", $jobs, $job_id));
        if ($kids > 0) {
            return true;
        }
    }

    foreach (['job_worker_hours', 'job_expenses', 'job_photos', 'job_payments',
              'job_invoices', 'job_checkins', 'comm_log', 'job_paint_colors'] as $slug) {
        $table = paintops_table($slug);
        if ($table === '' || !paintops_table_exists($table)) {
            continue;
        }
        $n = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE job_id = %d", $table, $job_id));
        if ($n > 0) {
            return true;
        }
    }

    // A quote the painter wrote themselves, as opposed to one this import
    // created. import_id is what tells them apart.
    $estimates = paintops_table('estimates');
    if ($estimates !== '') {
        $own = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE jobID = %d AND import_id = 0", $estimates, $job_id));
        if ($own > 0) {
            return true;
        }
    }

    return false;
}

/**
 * Undo one request import.
 *
 * Deletes through paintops_delete_job_deep(), which already handles the child
 * tables and the media files and is already idempotent for a follow-up removed
 * as a child of an earlier job.
 *
 * DOES NOT REMOVE CUSTOMERS, including ones this import created. A customer is
 * cleaned up by undoing the CUSTOMER import, which has its own keep rule, and
 * a customer left behind with no jobs is a harmless row while a customer
 * deleted out from under a job is an orphan.
 *
 * There is no start-fresh counterpart for requests. The customer version is
 * only defensible because it refuses to run while any job, quote or invoice
 * exists; here the rows being replaced ARE jobs, so no equivalent gate is
 * possible and Undo is the escape hatch.
 *
 * @return array{removed:int,kept:int}
 */
function paintops_import_requests_undo(int $import_id): array {
    global $wpdb;

    $out = ['removed' => 0, 'kept' => 0];

    $jobs    = paintops_table('jobs');
    $imports = paintops_table('imports');
    if ($jobs === '' || $imports === '' || $import_id <= 0) {
        return $out;
    }

    $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM %i WHERE import_id = %d ORDER BY id ASC", $jobs, $import_id)));

    foreach ($ids as $job_id) {
        if ($job_id <= 0) {
            continue;
        }

        if (paintops_import_job_is_touched($job_id)) {
            $out['kept']++;
            continue;
        }

        if (function_exists('paintops_delete_job_deep')) {
            paintops_delete_job_deep($job_id);
        } else {
            $wpdb->delete($jobs, ['id' => $job_id], ['%d']);
        }

        // The quote this import hung on the job, if paintops_delete_job_deep()
        // did not already take it.
        $estimates = paintops_table('estimates');
        if ($estimates !== '') {
            $wpdb->delete($estimates, ['jobID' => $job_id, 'import_id' => $import_id], ['%d', '%d']);
        }

        $out['removed']++;
    }

    $wpdb->update($imports, [
        'undone_at'    => current_time('mysql'),
        'undone_count' => $out['removed'],
        'undone_kept'  => $out['kept'],
    ], ['id' => $import_id], ['%s', '%d', '%d'], ['%d']);

    return $out;
}

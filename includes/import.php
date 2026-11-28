<?php
/**
 * Customer import, the engine.
 *
 * Reads a CSV a painter exported from somewhere else, lets them match their
 * columns to PaintClarity's fields, and writes customers. The screens live in
 * includes/import-screen.php; everything here is the record layer and can be
 * tested without a browser.
 *
 * FREE, DELIBERATELY. This is the tool that removes the reason not to try
 * PaintClarity, and a painter evaluating the plugin cannot evaluate it with an
 * empty customer list. Asking them to subscribe before they can bring their
 * own data in is asking them to buy before they can judge. So there is no
 * paintops_is_pro() gate anywhere in this file, and there is no
 * is__premium_only() block around it either, which means it survives the
 * Freemius strip into the free build. See claude/IMPORT-SPEC-CUSTOMERS.md.
 *
 * THE ONE RULE THE WHOLE THING TURNS ON:
 *
 *   A row imports when it has a name, plus at least one of email, phone or
 *   address.
 *
 * Checked on the MAPPED RESULT, never on which columns happen to exist in the
 * file. Nothing is a required column. cs_customers is NOT NULL DEFAULT '' on
 * every column, so the floor is a business rule and it belongs in exactly one
 * function (paintops_import_row_usable()) rather than scattered across the
 * mapping screen as per-column asterisks.
 *
 * Why the floor is shaped "one of these" and not "all of these": a painter
 * whose file has no email column at all is extremely common, because a great
 * many customers of a painting business give a phone number and nothing else.
 * Requiring email would make them either lose those customers or invent
 * addresses, and invented addresses poison the dedupe below AND bounce the
 * first time anyone emails from PaintClarity. A row with a name and an address
 * and no phone is a real customer: the painter knows them and has the number
 * in their own phone.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * 1. WHAT WE CAN TAKE
 * ===================================================================== */

/**
 * The fields a CSV column can be matched to.
 *
 * Order is the order the mapping screen shows them. 'full_name' is offered
 * alongside the split pair rather than instead of it, because three of the
 * four platforms worth importing from hand out a single combined name column
 * (Joist's "Client Name", Housecall Pro's "Customer", Jobber's "Full name")
 * and requiring a split pair would reject exactly the files we most want.
 */
function paintops_import_fields(): array {
    return [
        'full_name'  => 'Full name',
        'first_name' => 'First name',
        'last_name'  => 'Last name',
        'email'      => 'Email',
        'phone'      => 'Phone',
        'address'    => 'Street address',
        'city'       => 'City',
        'state'      => 'State',
        'zip'        => 'Zip',
        'notes'      => 'Notes',
    ];
}

/**
 * Header names seen in the wild, matched case and punctuation insensitively.
 *
 * Every entry is a real header from a real export documented in
 * claude/IMPORT-RESEARCH.md, not a guess. Extend it forever as real files
 * arrive; it is data, not logic, and adding to it cannot break anything.
 *
 * This is why there is no AI in the matching path. A lookup table is
 * deterministic, testable, free, works offline, and handles the large majority
 * of real files. Sending a painter's customer list to a third party to guess
 * at column names would contradict the whole pitch that their data stays in
 * their own database, and it is not even necessary: the header row alone
 * carries everything a guess needs.
 */
function paintops_import_synonyms(): array {
    return [
        'first_name' => ['first name', 'firstname', 'given name', 'first',
            'client first name', 'customer first name', 'fname'],
        'last_name'  => ['last name', 'lastname', 'family name', 'surname',
            'last', 'client last name', 'customer last name', 'lname'],
        'full_name'  => ['name', 'full name', 'client name', 'customer',
            'customer name', 'display name', 'contact name', 'client',
            'contact'],
        'email'      => ['email', 'email address', 'e mail', 'client email',
            'customer email', 'primary email', 'emails', 'email 1',
            'client email address'],
        'phone'      => ['phone', 'phone number', 'mobile phone', 'main phone',
            'home phone', 'work phone', 'cell', 'cell phone', 'telephone',
            'mobile number', 'customer mobile number', 'client phone',
            'mobile', 'client phone number', 'primary phone'],
        'address'    => ['address', 'street', 'street address', 'address 1',
            'street 1', 'service street', 'service address', 'property street',
            'address line 1', 'billing street', 'street line 1'],
        'city'       => ['city', 'town', 'service city', 'property city',
            'billing city'],
        'state'      => ['state', 'province', 'state province', 'region',
            'county', 'service state', 'service state province',
            'property state province', 'billing state', 'state or province'],
        'zip'        => ['zip', 'zip code', 'postal code', 'postcode',
            'zip postal code', 'service zip', 'property zip postal code',
            'billing zip', 'service zip postal code', 'postal'],
        'notes'      => ['notes', 'note', 'comments', 'comment', 'description',
            'customer notes', 'client notes', 'private notes', 'memo'],
    ];
}

/**
 * Flatten a header for comparison: lower case, punctuation to spaces, runs of
 * whitespace collapsed.
 *
 * So "Client Email Address", "client_email_address" and "CLIENT-EMAIL-ADDRESS"
 * all reduce to the same string and match the same synonym.
 */
function paintops_import_normalize_header(string $header): string {
    $header = strtolower(trim($header));
    // A BOM on the first header survives trim() because it is not whitespace.
    $header = str_replace("\xEF\xBB\xBF", '', $header);
    $header = preg_replace('/[^a-z0-9]+/', ' ', $header);

    return trim(preg_replace('/\s+/', ' ', (string) $header));
}

/**
 * Best guess at which field each column is, as column index => field key.
 *
 * FIRST MATCH WINS, AND THAT IS ON PURPOSE. A Jobber client export carries six
 * phone columns (Main, Home, Work, Mobile, Fax, Other). Guessing the first and
 * leaving the rest available in the dropdown is right; trying to merge them
 * into one value would invent data the painter never agreed to. Same for a
 * file with both a service and a billing address.
 *
 * $synonyms lets a second importer reuse this with its own vocabulary (the
 * request importer passes paintops_import_request_synonyms()). Passing null
 * keeps the customer behavior every existing caller relies on.
 */
function paintops_import_guess_map(array $headers, ?array $synonyms = null): array {
    $synonyms = ($synonyms === null) ? paintops_import_synonyms() : $synonyms;
    $guess    = [];
    $taken    = [];

    foreach ($headers as $i => $header) {
        $flat = paintops_import_normalize_header((string) $header);
        if ($flat === '') {
            continue;
        }
        foreach ($synonyms as $field => $names) {
            if (isset($taken[$field])) {
                continue;
            }
            if (in_array($flat, $names, true)) {
                $guess[(int) $i] = $field;
                $taken[$field]   = true;
                break;
            }
        }
    }

    // A file with a combined name AND a split pair: prefer the split pair,
    // because it is unambiguous and the split below is a guess. Housecall
    // Pro's export has all three (Customer, First Name, Last Name).
    //
    // Driven by the vocabulary's own field names rather than hardcoded ones,
    // so the request importer's customer_first/customer_last get the same
    // treatment as the customer importer's first_name/last_name.
    foreach ([['full_name', 'first_name', 'last_name'],
              ['customer_name', 'customer_first', 'customer_last']] as $trio) {
        list($combined, $first_f, $last_f) = $trio;
        if (in_array($first_f, $guess, true) || in_array($last_f, $guess, true)) {
            foreach ($guess as $i => $field) {
                if ($field === $combined) {
                    unset($guess[$i]);
                }
            }
        }
    }

    return $guess;
}

/* =====================================================================
 * 2. READING THE FILE
 *
 * Four unglamorous things break more CSV imports than anything else, and all
 * four are handled here rather than being discovered later as "the import
 * mangled my customer names".
 * ===================================================================== */

/**
 * Read a CSV into [headers, rows], or a WP_Error.
 *
 * @param string $path  A readable path. Never a URL, never user-supplied.
 * @param int    $limit Maximum data rows to return.
 */
function paintops_import_read_csv(string $path, int $limit = PAINTOPS_IMPORT_MAX_ROWS) {
    if ($path === '' || !is_readable($path)) {
        return new WP_Error('paintops_import_unreadable', 'That file could not be read. Please try uploading it again.');
    }

    $raw = file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temp file this request just received, not a remote fetch
    if ($raw === false || $raw === '') {
        return new WP_Error('paintops_import_empty', 'That file is empty.');
    }

    // 1. THE BYTE ORDER MARK. Excel writes one. Left in place, the first
    //    header reads "\xEF\xBB\xBFfirst_name" and matches nothing, so the
    //    painter sees every column unmatched and assumes the importer is
    //    broken.
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
        $raw = substr($raw, 3);
    }

    // 2. ENCODING. Excel on Windows commonly writes Windows-1252, not UTF-8.
    //    Stored unconverted, a customer named Nunez with an accent arrives as
    //    mojibake and stays that way forever. The painter will not report it,
    //    they will quietly stop trusting the feature.
    if (function_exists('mb_detect_encoding') && !mb_check_encoding($raw, 'UTF-8')) {
        $from = mb_detect_encoding($raw, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
        if ($from !== false && $from !== 'UTF-8') {
            $raw = mb_convert_encoding($raw, 'UTF-8', $from);
        } else {
            // Detection failed. Windows-1252 is the overwhelmingly likely
            // source for a spreadsheet export, and a wrong guess here is
            // still better than storing invalid UTF-8.
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
    }

    // 3. LINE ENDINGS. Old Excel for Mac writes a bare \r, which str_getcsv
    //    and fgetcsv both read as one enormous single line.
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);

    $lines = explode("\n", $raw);
    if (empty($lines)) {
        return new WP_Error('paintops_import_empty', 'That file is empty.');
    }

    // 4. DELIMITER. European Excel writes semicolons; some exports use tabs.
    $delim = paintops_import_sniff_delimiter($lines[0]);

    $headers = str_getcsv(array_shift($lines), $delim, '"', '\\'); // all four args: PHP 8.4 deprecates the escape default
    if (!is_array($headers)) {
        return new WP_Error('paintops_import_no_header', 'That file has no header row.');
    }
    foreach ($headers as $i => $h) {
        $headers[$i] = trim((string) $h);
    }

    // A file whose header row is a single unnamed column is almost always
    // something that is not a CSV at all.
    if (count(array_filter($headers, static function ($h) { return $h !== ''; })) < 1) {
        return new WP_Error('paintops_import_no_header', 'The first row of that file does not look like column names. The first row should be your column headings.');
    }

    $rows  = [];
    $count = 0;
    $width = count($headers);

    foreach ($lines as $line) {
        if (trim($line) === '') {
            continue;
        }
        if ($count >= $limit) {
            break;
        }
        $row = str_getcsv($line, $delim, '"', '\\');
        if (!is_array($row)) {
            continue;
        }
        // Pad or trim to the header width so a ragged row cannot shift every
        // value one column to the left for the rest of the file.
        if (count($row) < $width) {
            $row = array_pad($row, $width, '');
        } elseif (count($row) > $width) {
            $row = array_slice($row, 0, $width);
        }
        $rows[] = $row;
        $count++;
    }

    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Which delimiter this header line uses.
 *
 * Counts candidates OUTSIDE quotes, because a single comma-quoted header like
 * "Smith, John" would otherwise outvote the real semicolons.
 */
function paintops_import_sniff_delimiter(string $line): string {
    $candidates = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
    $in_quote   = false;
    $len        = strlen($line);

    for ($i = 0; $i < $len; $i++) {
        $ch = $line[$i];
        if ($ch === '"') {
            $in_quote = !$in_quote;
            continue;
        }
        if (!$in_quote && isset($candidates[$ch])) {
            $candidates[$ch]++;
        }
    }

    arsort($candidates);
    $best = array_key_first($candidates);

    return ($candidates[$best] > 0) ? (string) $best : ',';
}

/**
 * How many rows one file may carry.
 *
 * Generous, and split-friendly rather than silent. Jobber itself caps client
 * exports at 1,500 rows and emits several files, so painters coming from there
 * already expect to import in passes.
 */
if (!defined('PAINTOPS_IMPORT_MAX_ROWS')) {
    define('PAINTOPS_IMPORT_MAX_ROWS', 5000);
}

/* =====================================================================
 * 3. TURNING A ROW INTO A CUSTOMER
 * ===================================================================== */

/**
 * Split a combined name into [first, last].
 *
 * ON THE LAST SPACE, not the first: "Mary Jo Smith" is Mary Jo / Smith, where
 * a first-space split would give Mary / Jo Smith. A trailing surname is the
 * safer bet in every naming convention this plugin is likely to meet.
 *
 * "Smith, John" is detected by the comma and reversed, because that form is
 * common in older exports and getting it backwards puts the surname in the
 * greeting of every email the painter sends.
 *
 * The result is SHOWN on the mapping screen. Guessing is fine as long as the
 * guess is visible and the painter can switch to separate columns instead.
 */
function paintops_import_split_name(string $name): array {
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') {
        return ['', ''];
    }

    if (strpos($name, ',') !== false) {
        $parts = array_map('trim', explode(',', $name, 2));
        if ($parts[0] !== '' && isset($parts[1]) && $parts[1] !== '') {
            return [$parts[1], $parts[0]];
        }
    }

    $at = strrpos($name, ' ');
    if ($at === false) {
        // One word. Into last_name, because that is what the Customers list
        // sorts and searches on.
        return ['', $name];
    }

    return [trim(substr($name, 0, $at)), trim(substr($name, $at + 1))];
}

/**
 * Apply a mapping to one raw row and return the customer fields.
 *
 * @param array $row      Values, indexed by column position.
 * @param array $map      column index => field key.
 * @param array $headers  Used for the leftover-columns note.
 * @param bool  $keep_extra Append unmatched columns to the notes.
 */
function paintops_import_map_row(array $row, array $map, array $headers = [], bool $keep_extra = false): array {
    $out = array_fill_keys(array_keys(paintops_import_fields()), '');

    foreach ($map as $i => $field) {
        $i = (int) $i;
        if (!array_key_exists($i, $row) || !isset($out[$field])) {
            continue;
        }
        $value = trim((string) $row[$i]);
        if ($value === '') {
            continue;
        }
        $out[$field] = ($field === 'notes')
            ? sanitize_textarea_field($value)
            : sanitize_text_field($value);
    }

    // The combined name only fills what the split pair left empty, so a file
    // carrying both does not have its good data overwritten by a guess.
    if ($out['full_name'] !== '') {
        list($first, $last) = paintops_import_split_name($out['full_name']);
        if ($out['first_name'] === '') {
            $out['first_name'] = $first;
        }
        if ($out['last_name'] === '') {
            $out['last_name'] = $last;
        }
    }
    unset($out['full_name']);

    if ($out['state'] !== '' && function_exists('paintops_state_case')) {
        $out['state'] = paintops_state_case($out['state']);
    }

    // ANYTHING WE CANNOT HOLD GOES IN THE NOTES, not in the bin. Tags, lead
    // source, billing address, a second contact person: cs_customers has
    // nowhere for them, and dropping them silently would be the importer
    // quietly losing a painter's data. Appending them under a heading keeps
    // the data and adds no columns.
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
 * THE FLOOR. Is this a customer somebody could contact or find?
 *
 * A name, plus at least one of email, phone or address. One rule, one place.
 *
 * Deliberately permissive about WHICH contact detail: an address with no phone
 * is a real customer, because the address is the job site and the painter has
 * the number in their own phone. Deliberately strict about needing a name AND
 * something else: a row carrying a first name and nothing at all is not a
 * customer record, it is a fragment, and a hundred of them make the Customers
 * screen useless.
 */
function paintops_import_row_usable(array $mapped): bool {
    $has_name = (trim((string) ($mapped['first_name'] ?? '')) !== ''
        || trim((string) ($mapped['last_name'] ?? '')) !== '');

    if (!$has_name) {
        return false;
    }

    return (trim((string) ($mapped['email'] ?? '')) !== ''
        || trim((string) ($mapped['phone'] ?? '')) !== ''
        || trim((string) ($mapped['address'] ?? '')) !== '');
}

/**
 * Why a row was skipped, in words a painter can act on.
 */
function paintops_import_skip_reason(array $mapped): string {
    $has_name = (trim((string) ($mapped['first_name'] ?? '')) !== ''
        || trim((string) ($mapped['last_name'] ?? '')) !== '');

    if (!$has_name) {
        return 'no name';
    }

    return 'no email, phone or address';
}

/* =====================================================================
 * 4. MATCHING WHAT IS ALREADY HERE
 * ===================================================================== */

/**
 * The customer this row already is, or 0.
 *
 * EMAIL EXACT, OR PHONE DIGITS EXACT. NEVER NAME. Two different homeowners
 * called John Smith is an ordinary Tuesday for a painting business, and
 * merging them on a name match would silently join two people's job history.
 * That is the same rule paintops_lead_find_customer_matches() uses for quote
 * requests, and for the same reason.
 *
 * phone_digits is what makes the phone half work: "941-555-1234" and
 * "(941) 555-1234" are the same number, and comparing the raw strings would
 * miss it and create a duplicate.
 */
function paintops_import_find_existing(array $mapped): int {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '') {
        return 0;
    }

    $email = trim((string) ($mapped['email'] ?? ''));
    if ($email !== '' && is_email($email)) {
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i WHERE email = %s ORDER BY id ASC LIMIT 1", $table, $email));
        if ($id > 0) {
            return $id;
        }
    }

    if (function_exists('paintops_phone_digits')
        && function_exists('paintops_customers_have_phone_digits')
        && paintops_customers_have_phone_digits()) {
        $digits = paintops_phone_digits((string) ($mapped['phone'] ?? ''));
        if ($digits !== '') {
            $id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM %i WHERE phone_digits = %s AND phone_digits <> '' ORDER BY id ASC LIMIT 1",
                $table, $digits));
            if ($id > 0) {
                return $id;
            }
        }
    }

    return 0;
}

/**
 * What to do with a row that matches an existing customer.
 *
 * BOTH OF THESE ARE A MERGE. 'skip' merges by adding only what is new;
 * 'fill' merges by adding what is new AND completing blanks on what is
 * already there. There is deliberately no third "overwrite" mode: see
 * paintops_import_fill_blanks().
 */
function paintops_import_duplicate_modes(): array {
    return [
        'skip' => 'Leave my existing customers alone',
        'fill' => 'Fill in blanks only, and change nothing that already has a value',
    ];
}

/**
 * May this install be cleared out before an import?
 *
 * ONLY WHEN THERE IS NO REAL WORK TO LOSE. The case this exists for is a
 * painter who installs PaintClarity, makes a few test customers while they
 * poke around, and then wants their real list in without the test rows
 * sitting in it forever. That is a fair thing to want, and clearing a handful
 * of throwaway customers costs nothing.
 *
 * What it must never become is a button that destroys a working business. So
 * the test is not "are there few customers", it is "is there any WORK": one
 * job, one quote, one invoice, and the offer disappears. A customer record on
 * its own is replaceable, which is the whole premise of an importer. A job
 * with hours, expenses, photos and a signed quote against it is not.
 *
 * Checked again at the moment of deletion, never trusted from the form, because
 * a painter could leave this screen open, create a job in another tab, and come
 * back to a page still offering to wipe it.
 */
function paintops_import_can_start_fresh(): bool {
    global $wpdb;

    foreach (['jobs', 'estimates', 'job_invoices'] as $slug) {
        $table = paintops_table($slug);
        if ($table === '' || !paintops_table_exists($table)) {
            continue;
        }
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
        if ($n > 0) {
            return false;
        }
    }

    return true;
}

/**
 * How many customers a start-fresh import would remove.
 */
function paintops_import_start_fresh_count(): int {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '') {
        return 0;
    }

    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
}

/**
 * Clear the customer list so an import can start from nothing.
 *
 * Returns the number removed, or -1 when it refused.
 *
 * REFUSES rather than trusting its caller. The capability check, the form
 * nonce and the painter's ticked box all happen elsewhere; this function's job
 * is to make the destructive path impossible to reach by accident from
 * anywhere, including a future caller that forgets to look.
 */
function paintops_import_start_fresh(): int {
    global $wpdb;

    if (!paintops_import_can_start_fresh()) {
        return -1;
    }

    $table = paintops_table('customers');
    if ($table === '') {
        return -1;
    }

    $n = paintops_import_start_fresh_count();
    $wpdb->query($wpdb->prepare("DELETE FROM %i", $table));

    return $n;
}

/**
 * Fill empty fields on an existing customer. Returns true if anything changed.
 *
 * WRITES ONLY WHERE THE CURRENT VALUE IS EMPTY. There is deliberately no
 * "overwrite everything" mode anywhere in this file. A painter importing a
 * two-year-old export from their previous system would replace good current
 * data with stale data and not find out until they called a disconnected
 * number. An importer that can silently make a customer list worse is not
 * worth the convenience.
 */
function paintops_import_fill_blanks(int $customer_id, array $mapped): bool {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '' || $customer_id <= 0) {
        return false;
    }

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d", $table, $customer_id), ARRAY_A);
    if (!$row) {
        return false;
    }

    $cols = [
        'first_name'      => 'first_name',
        'last_name'       => 'last_name',
        'email'           => 'email',
        'phone'           => 'phone',
        'service_address' => 'address',
        'service_city'    => 'city',
        'service_state'   => 'state',
        'service_zip'     => 'zip',
    ];

    $data    = [];
    $formats = [];

    foreach ($cols as $col => $field) {
        $incoming = trim((string) ($mapped[$field] ?? ''));
        $current  = trim((string) ($row[$col] ?? ''));
        if ($incoming !== '' && $current === '') {
            $data[$col] = $incoming;
            $formats[]  = '%s';
        }
    }

    // A filled-in phone has to bring its digits with it or the next quote
    // request from that number will not find this customer.
    if (isset($data['phone'])
        && function_exists('paintops_phone_digits')
        && function_exists('paintops_customers_have_phone_digits')
        && paintops_customers_have_phone_digits()) {
        $data['phone_digits'] = paintops_phone_digits($data['phone']);
        $formats[]            = '%s';
    }

    // Notes append rather than fill, because a note is additive by nature and
    // an existing note is not a blank waiting to be completed.
    $incoming_notes = trim((string) ($mapped['notes'] ?? ''));
    if ($incoming_notes !== '') {
        $current_notes = trim((string) ($row['notes'] ?? ''));
        if ($current_notes === '') {
            $data['notes'] = $incoming_notes;
            $formats[]     = '%s';
        } elseif (strpos($current_notes, $incoming_notes) === false) {
            $data['notes'] = $current_notes . "\n\n" . $incoming_notes;
            $formats[]     = '%s';
        }
    }

    if (empty($data)) {
        return false;
    }

    return (false !== $wpdb->update($table, $data, ['id' => $customer_id], $formats, ['%d']));
}

/* =====================================================================
 * 5. THE RUN
 * ===================================================================== */

/**
 * Open an import and return its id.
 */
function paintops_import_open(string $kind, string $filename, int $rows_read): int {
    global $wpdb;

    $table = paintops_table('imports');
    if ($table === '' || !paintops_table_exists($table)) {
        return 0;
    }

    $ok = $wpdb->insert($table, [
        'kind'       => $kind,
        'filename'   => paintops_strcut(sanitize_file_name($filename), 191),
        'rows_read'  => max(0, $rows_read),
        'created_by' => get_current_user_id(),
        'created_at' => current_time('mysql'),
        'company_id' => 1,
    ], ['%s', '%s', '%d', '%d', '%s', '%d']);

    return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Write the counts once the run is done.
 */
function paintops_import_close(int $import_id, array $counts): void {
    global $wpdb;

    $table = paintops_table('imports');
    if ($table === '' || $import_id <= 0) {
        return;
    }

    $wpdb->update($table, [
        'rows_added'   => (int) ($counts['added'] ?? 0),
        'rows_skipped' => (int) ($counts['skipped'] ?? 0),
        'rows_matched' => (int) ($counts['matched'] ?? 0),
        'rows_filled'  => (int) ($counts['filled'] ?? 0),
    ], ['id' => $import_id], ['%d', '%d', '%d', '%d'], ['%d']);
}

/**
 * Walk the rows and report what WOULD happen, writing nothing.
 *
 * The preview screen and the import itself call this same function, so the
 * numbers a painter is shown cannot drift from the numbers they get. A dry run
 * computed by different code than the real run is a dry run that lies
 * eventually.
 *
 * @return array{added:int,skipped:int,matched:int,samples:array,skipped_rows:array}
 */
function paintops_import_plan(array $rows, array $map, array $headers, bool $keep_extra, int $sample_limit = 3): array {
    $out = [
        'added'        => 0,
        'skipped'      => 0,
        'matched'      => 0,
        'samples'      => [],
        'skipped_rows' => [],
    ];

    foreach ($rows as $n => $row) {
        $mapped = paintops_import_map_row((array) $row, $map, $headers, $keep_extra);

        if (!paintops_import_row_usable($mapped)) {
            $out['skipped']++;
            // Row number as the painter sees it in a spreadsheet: the header
            // is row 1, so the first data row is row 2.
            $out['skipped_rows'][] = [
                'line'   => ((int) $n) + 2,
                'name'   => trim($mapped['first_name'] . ' ' . $mapped['last_name']),
                'reason' => paintops_import_skip_reason($mapped),
                'raw'    => $row,
            ];
            continue;
        }

        if (paintops_import_find_existing($mapped) > 0) {
            $out['matched']++;
            continue;
        }

        $out['added']++;
        if (count($out['samples']) < $sample_limit) {
            $out['samples'][] = $mapped;
        }
    }

    return $out;
}

/**
 * Do it.
 *
 * @param string $on_duplicate 'skip' or 'fill'.
 * @return array{import_id:int,added:int,skipped:int,matched:int,filled:int}
 */
function paintops_import_run(array $rows, array $map, array $headers, bool $keep_extra, string $on_duplicate, string $filename): array {
    global $wpdb;

    $counts = ['import_id' => 0, 'added' => 0, 'skipped' => 0, 'matched' => 0, 'filled' => 0];

    if (!array_key_exists($on_duplicate, paintops_import_duplicate_modes())) {
        $on_duplicate = 'skip';
    }

    $import_id = paintops_import_open('customers', $filename, count($rows));
    if ($import_id <= 0) {
        return $counts;
    }
    $counts['import_id'] = $import_id;

    $table = paintops_table('customers');

    foreach ($rows as $row) {
        $mapped = paintops_import_map_row((array) $row, $map, $headers, $keep_extra);

        if (!paintops_import_row_usable($mapped)) {
            $counts['skipped']++;
            continue;
        }

        $existing = paintops_import_find_existing($mapped);
        if ($existing > 0) {
            $counts['matched']++;
            if ($on_duplicate === 'fill' && paintops_import_fill_blanks($existing, $mapped)) {
                $counts['filled']++;
            }
            continue;
        }

        // Through paintops_create_customer(), which is already the single
        // insert site for a customer record. A second $wpdb->insert() here
        // would drift from it the first time that function gains a column.
        $new_id = function_exists('paintops_create_customer')
            ? (int) paintops_create_customer(
                $mapped['email'],
                $mapped['first_name'],
                $mapped['last_name'],
                $mapped['phone'],
                $mapped['address'],
                $mapped['city'],
                $mapped['zip'],
                $mapped['state']
            )
            : 0;

        if ($new_id <= 0) {
            $counts['skipped']++;
            continue;
        }

        // The stamp, and the notes, which paintops_create_customer() does not
        // take. Separate update rather than a wider signature, so the shared
        // creator keeps the shape every other caller already relies on.
        $extra   = ['import_id' => $import_id];
        $formats = ['%d'];
        if (trim((string) $mapped['notes']) !== '') {
            $extra['notes'] = $mapped['notes'];
            $formats[]      = '%s';
        }
        $wpdb->update($table, $extra, ['id' => $new_id], $formats, ['%d']);

        $counts['added']++;
    }

    paintops_import_close($import_id, $counts);

    return $counts;
}

/* =====================================================================
 * 6. UNDO
 * ===================================================================== */

/**
 * Past imports, newest first.
 *
 * $kind MATTERS ONCE THERE IS MORE THAN ONE IMPORTER. Each section shows and
 * undoes only its own imports: a customer import listed under Import Jobs
 * would offer an Undo button that calls the wrong undo function, find nothing
 * with that import id, and report that it removed nothing. Passing '' returns
 * every kind, which is what a future combined view would want.
 */
function paintops_import_history(int $limit = 20, string $kind = 'customers'): array {
    global $wpdb;

    $table = paintops_table('imports');
    if ($table === '' || !paintops_table_exists($table)) {
        return [];
    }

    $limit = max(1, min(100, $limit));

    if ($kind === '') {
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i ORDER BY id DESC LIMIT %d", $table, $limit));
    }

    // Rows written before the kind column had more than one value carry
    // 'customers', which is its default, so nothing needs backfilling.
    return (array) $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE kind = %s ORDER BY id DESC LIMIT %d", $table, $kind, $limit));
}

/**
 * Undo one import.
 *
 * REMOVES ONLY CUSTOMERS NOTHING HAS ATTACHED TO. A customer who has since had
 * a job created against them is KEPT and reported, because an undo that
 * silently deletes a customer with work on the books is worse than no undo at
 * all: the painter loses real business records while believing they only
 * cancelled a bad import.
 *
 * There is no time limit. It is a foreign key check, not a transaction, so it
 * is just as safe a month later as a minute later.
 *
 * @return array{removed:int,kept:int}
 */
function paintops_import_undo(int $import_id): array {
    global $wpdb;

    $out = ['removed' => 0, 'kept' => 0];

    $table   = paintops_table('customers');
    $imports = paintops_table('imports');

    if ($table === '' || $imports === '' || $import_id <= 0) {
        return $out;
    }

    $ids = (array) $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM %i WHERE import_id = %d", $table, $import_id));

    foreach ($ids as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0) {
            continue;
        }

        // Through the shared helper, NEVER a query written here. cs_jobs
        // carries two unrelated id columns, customer_id (the real foreign key
        // to cs_customers.id) and custId (a legacy WordPress user id), and
        // this code read the wrong one at first. See the long note on
        // paintops_customer_job_ids() in includes/customers.php.
        $attached = 0;
        if (function_exists('paintops_customer_job_ids')) {
            $attached = count(paintops_customer_job_ids($cid));
        }

        // A quote request that was converted onto this customer counts too:
        // the lead is real history even when no job followed.
        if ($attached === 0 && function_exists('paintops_leads_table_ready') && paintops_leads_table_ready()) {
            $leads    = paintops_table('leads');
            $attached = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE customer_id = %d", $leads, $cid));
        }

        if ($attached > 0) {
            $out['kept']++;
            continue;
        }

        if ($wpdb->delete($table, ['id' => $cid], ['%d'])) {
            $out['removed']++;
        }
    }

    $wpdb->update($imports, [
        'undone_at'    => current_time('mysql'),
        'undone_count' => $out['removed'],
        'undone_kept'  => $out['kept'],
    ], ['id' => $import_id], ['%s', '%d', '%d'], ['%d']);

    return $out;
}

/**
 * Has this import already been undone?
 */
function paintops_import_is_undone($import): bool {
    return !empty($import->undone_at);
}

<?php
/**
 * THE PUBLIC QUOTE REQUEST FORM
 * =====================================================================
 * [paintops_quote_form] on the painter's own contact page. A homeowner
 * fills it in and a lead lands in cs_leads. That is the whole job.
 *
 * THIS IS THE ONLY PLACE IN PAINTCLARITY WHERE AN ANONYMOUS STRANGER
 * WRITES TO THE DATABASE, so everything here is built on that footing.
 * Every value is sanitized on the way in and escaped on the way out, the
 * insert goes through paintops_lead_insert() which trims to the column
 * widths and validates the status, and four separate checks decide
 * whether a submission looks automated.
 *
 * THE RULE THAT SHAPES ALL FOUR CHECKS: A FLAG IS NOT A REFUSAL. Not one
 * of them throws a submission away. They set the lead's status to 'spam'
 * with a reason and save it, and the visitor sees the same thank-you
 * either way. Two things follow from that, both deliberate:
 *
 *   A false positive costs the painter nothing but a glance at their
 *   Spam list. If a password manager, an assistive device or a fast
 *   typist ever trips a check, the request is sitting there to be
 *   recovered rather than gone with nobody the wiser. That is the only
 *   reason any of this is safe to put in front of real customers.
 *
 *   A true positive is not told it was caught. A bot that gets an error
 *   learns what to change. A bot that gets a thank-you learns nothing.
 *
 * THE FORM IS REGISTERED IN BOTH BUILDS. See the header of
 * lead-capture.php: a free user who has pasted the shortcode onto a live
 * contact page must not have "[paintops_quote_form]" printed to their
 * visitors. The shortcode always exists; what it renders depends on
 * paintops_lead_form_active().
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * 1. PROVING THE FORM CAME FROM THIS SITE
 * ===================================================================== */

/**
 * A signed timestamp, planted in the form and read back on submit.
 *
 * WHY NOT A WORDPRESS NONCE, WHICH IS THE HOUSE RULE EVERYWHERE ELSE IN
 * THIS PLUGIN. Because this form is different from every other form we
 * ship in two ways that break nonces specifically.
 *
 * First, the visitor is nobody. A nonce for a logged-out user is tied to
 * no session, so the CSRF property it normally provides is not there to
 * have. And the thing an attacker could forge is the creation of an
 * unprivileged row that the painter reads and may delete. The spam
 * checks are the real control here; a nonce would be theater.
 *
 * Second, and this is the one that would actually hurt: a nonce expires
 * after 24 hours, and a painter's contact page is exactly the kind of
 * page a caching plugin serves from disk for a week. Every real
 * submission would arrive carrying a dead nonce. A control that fails on
 * the honest case and does nothing for the dishonest one is worse than
 * no control.
 *
 * So instead: an HMAC over a timestamp, keyed on the site's own salt.
 * It proves the form was printed by this site, it does the time trap in
 * the same field, and it never expires, so caching cannot break it. A
 * replay just creates another lead, which is what the rate caps are for.
 */
function paintops_lead_stamp(): string {
    $t = (string) time();
    return $t . '.' . hash_hmac('sha256', 'paintops_lead|' . $t, wp_salt('nonce'));
}

/**
 * Read a stamp back.
 *
 * @return array{valid: bool, elapsed: int} elapsed is seconds since the
 *         form was printed, and is 0 on anything unreadable.
 */
function paintops_lead_stamp_check(string $raw): array {
    $fail = ['valid' => false, 'elapsed' => 0];

    $raw = trim($raw);
    if ($raw === '' || strpos($raw, '.') === false) {
        return $fail;
    }

    list($t, $sig) = explode('.', $raw, 2);
    if ($t === '' || !ctype_digit($t)) {
        return $fail;
    }

    $expect = hash_hmac('sha256', 'paintops_lead|' . $t, wp_salt('nonce'));
    if (!hash_equals($expect, $sig)) {
        return $fail;
    }

    // A clock that has moved backwards, or a stamp from the future,
    // reads as 0 elapsed rather than a negative number. Negative would
    // sail past the "faster than a person can type" check.
    $elapsed = time() - (int) $t;

    return ['valid' => true, 'elapsed' => max(0, $elapsed)];
}

/* =====================================================================
 * 2. WHO SENT IT
 * ===================================================================== */

/**
 * Cloudflare's own address ranges.
 *
 * Published by Cloudflare at cloudflare.com/ips and stable for years at a
 * time. Hardcoded rather than fetched, because a rate cap must not depend
 * on an outbound request at form-submit time, and being briefly out of
 * date here costs a Cloudflare site the per-visitor precision of its cap,
 * not the cap itself.
 *
 * Filterable for a site whose edge is somewhere else, or for the day the
 * list changes before the plugin does:
 *
 *   add_filter('paintops_lead_cloudflare_ranges', function ($r) {
 *       $r[] = '203.0.113.0/24';
 *       return $r;
 *   });
 */
function paintops_lead_cloudflare_ranges(): array {
    $ranges = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    $filtered = apply_filters('paintops_lead_cloudflare_ranges', $ranges);

    return is_array($filtered) ? $filtered : $ranges;
}

/**
 * Is this address inside this CIDR block?
 *
 * Works for IPv4 and IPv6 by comparing the packed bytes, which is the only
 * approach that does not need a 32-bit integer on one path and a string on
 * the other. A malformed address or block is false rather than an error:
 * the caller's next step is to fall back to REMOTE_ADDR, which is always
 * safe.
 */
function paintops_lead_ip_in_cidr(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) {
        return false;
    }

    list($net, $bits) = explode('/', $cidr, 2);

    $ip_packed  = @inet_pton(trim($ip));
    $net_packed = @inet_pton(trim($net));

    if ($ip_packed === false || $net_packed === false) {
        return false;
    }
    // An IPv4 address is never inside an IPv6 block, and the packed
    // lengths say so in one comparison.
    if (strlen($ip_packed) !== strlen($net_packed)) {
        return false;
    }

    $bits = (int) $bits;
    if ($bits < 0 || $bits > strlen($ip_packed) * 8) {
        return false;
    }

    $whole = intdiv($bits, 8);
    $rest  = $bits % 8;

    if ($whole > 0 && strncmp($ip_packed, $net_packed, $whole) !== 0) {
        return false;
    }
    if ($rest === 0) {
        return true;
    }

    $mask = chr((0xFF << (8 - $rest)) & 0xFF);

    return ($ip_packed[$whole] & $mask) === ($net_packed[$whole] & $mask);
}

/**
 * Did this request actually arrive through Cloudflare?
 *
 * The only trustworthy evidence is REMOTE_ADDR, which the web server
 * fills in from the socket and no client can influence. If that is one of
 * Cloudflare's addresses, the CF-Connecting-IP header came from
 * Cloudflare and can be read. If it is not, the header came from whoever
 * sent the request and is worth nothing.
 */
function paintops_lead_behind_cloudflare(): bool {
    static $behind = null;
    if ($behind !== null) {
        return $behind;
    }

    $behind = false;

    $remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- validated as an IP on the next line
    $remote = filter_var($remote, FILTER_VALIDATE_IP);
    if ($remote === false) {
        return $behind;
    }

    foreach (paintops_lead_cloudflare_ranges() as $cidr) {
        if (paintops_lead_ip_in_cidr((string) $remote, (string) $cidr)) {
            $behind = true;
            break;
        }
    }

    return $behind;
}

/**
 * The visitor's internet address, for the per-address flood cap.
 *
 * REMOTE_ADDR is the only value a web server can vouch for. Every
 * "real IP" header is just something the client typed, so trusting one
 * blindly would let anyone defeat the cap by sending a different fake
 * address each time.
 *
 * The exception is a site behind Cloudflare, which is a lot of small
 * business sites. There, REMOTE_ADDR is Cloudflare, so EVERY visitor
 * looks like the same address and the cap would flag the whole town
 * after the fifth request of the hour.
 *
 * SO CF-CONNECTING-IP IS READ ONLY WHEN REMOTE_ADDR IS CLOUDFLARE. Read
 * unconditionally, as it was, it let anyone on any site stamp their own
 * requests with an address they chose: the painter would see a
 * competitor's or their own office address on two hundred abusive
 * requests, in the screen, in the privacy export, and in whatever they
 * then reported it with. Nothing was injectable, because every printed
 * copy is escaped. It was falsifiable, which on a record a painter may
 * act on is bad enough.
 *
 * A site behind a different proxy can correct this in one line:
 *
 *   add_filter('paintops_lead_client_ip', function () {
 *       return $_SERVER['HTTP_X_REAL_IP'] ?? '';
 *   });
 *
 * Whatever comes back is validated as an IP before it is used or
 * stored, so a junk header cannot reach the database.
 */
function paintops_lead_client_ip(): string {
    $ip = '';

    // EACH CANDIDATE IS VALIDATED BEFORE IT IS ACCEPTED, not only at the
    // end. Validating once at the end meant a Cloudflare site sent a
    // header of junk lost the address altogether, including the
    // REMOTE_ADDR it could have fallen back to, and with it the flood cap.
    if (paintops_lead_behind_cloudflare() && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $cf = filter_var(trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']), FILTER_VALIDATE_IP); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- validated on this line
        if ($cf !== false) {
            $ip = (string) $cf;
        }
    }
    if ($ip === '' && !empty($_SERVER['REMOTE_ADDR'])) {
        $ip = (string) $_SERVER['REMOTE_ADDR']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- validated as an IP below
    }

    $ip = (string) apply_filters('paintops_lead_client_ip', $ip);

    $ip = filter_var(trim($ip), FILTER_VALIDATE_IP);

    return $ip === false ? '' : substr((string) $ip, 0, 45);
}

/**
 * How many requests this address has sent in the last hour.
 *
 * Counts flagged ones too, on purpose. Leave them out and a flood that
 * trips the cap stops being counted the moment it trips it, which resets
 * the cap and lets the next batch straight through.
 */
function paintops_lead_count_recent_by_ip(string $ip): int {
    global $wpdb;

    if ($ip === '' || !paintops_leads_table_ready()) {
        return 0;
    }

    $since = paintops_window_start('-1 hour');

    return (int) $wpdb->get_var($wpdb->prepare(
        // Rows the honeypot or the timing check already threw away are a
        // bot's, not this person's; counting them meant a fourth real
        // submission in the window landed in Spam with a "Thank you" and no
        // email to the owner (audit 2026-09-29).
        "SELECT COUNT(*) FROM %i WHERE submitted_ip = %s AND created_at >= %s AND NOT (status = 'spam' AND spam_reason IN ('honeypot', 'timing'))",
        paintops_table('leads'), $ip, $since));
}

/**
 * How many requests this email address has sent in the last day.
 */
function paintops_lead_count_recent_by_email(string $email): int {
    global $wpdb;

    if ($email === '' || !paintops_leads_table_ready()) {
        return 0;
    }

    $since = paintops_window_start('-1 day');

    return (int) $wpdb->get_var($wpdb->prepare(
        // Rows the honeypot or the timing check already threw away are a
        // bot's, not this person's; counting them meant a fourth real
        // submission in the window landed in Spam with a "Thank you" and no
        // email to the owner (audit 2026-09-29).
        "SELECT COUNT(*) FROM %i WHERE email = %s AND created_at >= %s AND NOT (status = 'spam' AND spam_reason IN ('honeypot', 'timing'))",
        paintops_table('leads'), $email, $since));
}

/* =====================================================================
 * 3. READING THE FORM
 * ===================================================================== */

/**
 * Is the address block's state field required when the block is?
 *
 * It is not, anywhere. The country config already tells us the label
 * varies from State to Province to County (Optional) to Region
 * (Optional), and in two of those it is genuinely optional to the post
 * office. A painter usually works one metro area and can find the house
 * from the street and the postal code, so making this the one field that
 * blocks a quote request would cost real leads to buy nothing. Street,
 * city and postal code are what a required address block asks for.
 */
function paintops_lead_address_required_parts(): array {
    return ['address', 'city', 'zip'];
}

/**
 * The address labels and examples for the business's country.
 *
 * Straight through to paintops_address_format(), which reads the country
 * off the company profile. A Canadian shop's form says Province and
 * Postal Code, a UK shop's says County and Postcode, and the New Request
 * form the lead converts into already reads the same helper, so the two
 * screens can never disagree about what to call a field.
 */
function paintops_lead_address_labels(): array {
    if (function_exists('paintops_address_format')) {
        return paintops_address_format();
    }

    return [
        'state_label' => 'State', 'state_maxlength' => 2, 'state_uppercase' => true,
        'zip_label' => 'Zip Code', 'example_city' => 'Columbus',
        'example_state' => 'OH', 'example_zip' => '43215',
    ];
}

/**
 * How a visitor may ask to be contacted.
 */
function paintops_lead_contact_choices(): array {
    return [
        'email' => 'Email',
        'phone' => 'Phone call',
        'text'  => 'Text message',
    ];
}

/**
 * Pull one POST field, unslashed and sanitized.
 *
 * phpcs is silenced across this function rather than at nine call sites:
 * the submission is checked as a whole by
 * paintops_lead_handle_submission(), which is the only caller, and every
 * value that leaves here has been through a sanitizer.
 */
function paintops_lead_post(string $key, string $kind = 'text'): string {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- a public form with no session; origin is proved by the signed stamp, see paintops_lead_stamp()
    if (!isset($_POST[$key])) {
        return '';
    }
    $raw = wp_unslash($_POST[$key]);
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    if (is_array($raw)) {
        return '';
    }

    $raw = (string) $raw;

    if ($kind === 'email') {
        return sanitize_email($raw);
    }
    if ($kind === 'textarea') {
        return trim(sanitize_textarea_field($raw));
    }

    return trim(sanitize_text_field($raw));
}

/**
 * Read and check everything the visitor typed.
 *
 * Returns the cleaned values, the field errors, and the owner's extra
 * answers keyed by the question as it was worded on the form. An empty
 * 'errors' means the submission is good enough to record; whether it is
 * flagged as junk is decided separately and afterwards.
 *
 * @return array{values: array, errors: array, custom: array}
 */
function paintops_lead_read_submission(): array {
    $s      = paintops_lead_settings();
    $addr   = paintops_lead_address_labels();
    $values = [];
    $errors = [];
    $custom = [];

    $mode = static function (string $field) use ($s): string {
        return (string) ($s['fields'][$field] ?? 'off');
    };

    /* ---- Name, always asked, always required ---------------------- */
    $values['first_name'] = paintops_lead_post('po_lead_first');
    $values['last_name']  = paintops_lead_post('po_lead_last');

    if ($values['first_name'] === '') {
        $errors['first_name'] = 'Please enter your first name.';
    }
    if ($values['last_name'] === '') {
        $errors['last_name'] = 'Please enter your last name.';
    }

    /* ---- Email ----------------------------------------------------- */
    if ($mode('email') !== 'off') {
        $values['email'] = paintops_lead_post('po_lead_email', 'email');

        if ($values['email'] === '' && $mode('email') === 'required') {
            $errors['email'] = 'Please enter your email address.';
        } elseif ($values['email'] !== '' && !is_email($values['email'])) {
            $errors['email'] = 'That email address does not look right. Please check it.';
        }
    }

    /* ---- Phone ----------------------------------------------------- */
    if ($mode('phone') !== 'off') {
        $values['phone'] = paintops_lead_post('po_lead_phone');

        if ($values['phone'] === '' && $mode('phone') === 'required') {
            $errors['phone'] = 'Please enter a phone number.';
        } elseif ($values['phone'] !== '' && paintops_phone_digits($values['phone']) === '') {
            // Judged with the SAME normalizer the row is written with, so
            // a number that passes here is always a number the customer
            // match can work with later.
            $errors['phone'] = 'That does not look like a phone number we can call.';
        }
    }

    /* ---- Address --------------------------------------------------- */
    if ($mode('address') !== 'off') {
        $values['address'] = paintops_lead_post('po_lead_address');
        $values['city']    = paintops_lead_post('po_lead_city');
        $values['state']   = paintops_lead_post('po_lead_state');
        $values['zip']     = paintops_lead_post('po_lead_zip');

        if (!empty($addr['state_uppercase']) && $values['state'] !== '') {
            $values['state'] = strtoupper($values['state']);
        }

        if ($mode('address') === 'required') {
            $labels = [
                'address' => 'the property address',
                'city'    => 'the city',
                'zip'     => strtolower((string) $addr['zip_label']),
            ];
            foreach (paintops_lead_address_required_parts() as $part) {
                if (($values[$part] ?? '') === '') {
                    $errors[$part] = 'Please enter ' . $labels[$part] . '.';
                }
            }
        }
    }

    /* ---- Type of work ---------------------------------------------- */
    if ($mode('category') !== 'off') {
        $cats  = function_exists('paintops_job_categories') ? paintops_job_categories() : [];
        $given = (int) paintops_lead_post('po_lead_category');

        // Only a key the shop actually has. A number typed into the POST
        // by hand would otherwise be stored and then print as a blank
        // category on the Leads screen forever.
        $values['category_id'] = isset($cats[$given]) ? $given : 0;

        if ($values['category_id'] === 0 && $mode('category') === 'required') {
            $errors['category_id'] = 'Please choose the type of work.';
        }
    }

    /* ---- How to reach them ------------------------------------------ */
    if ($mode('preferred_contact') !== 'off') {
        $given = paintops_lead_post('po_lead_contact');
        $values['preferred_contact'] = array_key_exists($given, paintops_lead_contact_choices()) ? $given : '';

        if ($values['preferred_contact'] === '' && $mode('preferred_contact') === 'required') {
            $errors['preferred_contact'] = 'Please choose how you would like to be reached.';
        }
    }

    /* ---- What they need done ---------------------------------------- */
    if ($mode('remarks') !== 'off') {
        $values['remarks'] = paintops_lead_post('po_lead_remarks', 'textarea');

        if ($values['remarks'] === '' && $mode('remarks') === 'required') {
            $errors['remarks'] = 'Please tell us a little about the work.';
        }
    }

    /* ---- The owner's own questions ----------------------------------- */
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see paintops_lead_post()
    $raw_custom = isset($_POST['po_lead_cf']) && is_array($_POST['po_lead_cf'])
        ? wp_unslash($_POST['po_lead_cf'])
        : [];

    foreach ($s['custom_fields'] as $field) {
        $key    = paintops_lead_custom_key($field['label']);
        $given  = $raw_custom[$key] ?? '';
        $given  = is_array($given) ? '' : (string) $given;

        if ($field['type'] === 'select') {
            $given = trim(sanitize_text_field($given));
            // Must be one of the choices the owner listed. Anything else
            // is a hand-built POST and is treated as no answer.
            if (!in_array($given, $field['options'], true)) {
                $given = '';
            }
        } elseif ($field['type'] === 'textarea') {
            $given = trim(sanitize_textarea_field($given));
        } else {
            $given = trim(sanitize_text_field($given));
        }

        $values['cf'][$key] = $given;

        if ($given === '' && !empty($field['required'])) {
            $errors['cf_' . $key] = 'Please answer: ' . $field['label'];
        }

        if ($given !== '') {
            // CAPPED PER ANSWER, not only as a whole. The answers are
            // JSON encoded and the encoded blob is cut to fit the column;
            // a blob cut mid-string does not decode, so one runaway
            // paragraph used to cost the painter every answer on the
            // request instead of the tail of that one. See
            // PAINTOPS_LEAD_ANSWER_MAX_BYTES.
            if (function_exists('paintops_lead_trim')
                && strlen($given) > PAINTOPS_LEAD_ANSWER_MAX_BYTES) {
                // The ellipsis says it was cut, so nobody reads a
                // sentence that stops mid-word as the whole answer.
                $given = paintops_lead_trim($given, PAINTOPS_LEAD_ANSWER_MAX_BYTES - 3) . '...';
            }

            // Stored under the question AS THE VISITOR READ IT, so the
            // answer still makes sense years later even if the owner has
            // since reworded or removed the question.
            $custom[$field['label']] = $given;
        }
    }

    return ['values' => $values, 'errors' => $errors, 'custom' => $custom];
}

/* =====================================================================
 * 3b. CLOUDFLARE TURNSTILE, WHEN THE PAINTER HAS SWITCHED IT ON
 * ===================================================================== */

/**
 * What Turnstile thinks of this submission.
 *
 * THREE ANSWERS, NOT TWO, AND THE THIRD IS THE ONE THAT MATTERS:
 *
 *   'ok'      it passed, or Turnstile is not switched on at all.
 *   'fail'    the token is missing or Cloudflare rejected it. FLAGGED,
 *             not refused: a privacy extension, a blocked script or a
 *             flaky connection can do this to a real homeowner, and the
 *             whole design of this feature is that a wrong guess about a
 *             person leaves their request recoverable.
 *   'ok'      ALSO when Cloudflare itself could not be reached. A failure
 *             of our own plumbing must never be charged to a visitor. The
 *             painter's site being unable to talk to Cloudflare is not
 *             evidence of anything about the person filling in the form.
 *
 * The timeout is short on purpose. This runs while a homeowner waits on a
 * submit button, and a slow verification that eventually succeeds is worse
 * for them than one that gives up and lets the request through.
 */
function paintops_lead_turnstile_verdict(): string {
    if (!paintops_lead_turnstile_on()) {
        return 'ok';
    }

    $token = paintops_lead_post('cf-turnstile-response');
    if ($token === '') {
        return 'fail';
    }

    $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'timeout' => 5,
        'body'    => [
            'secret'   => paintops_lead_settings()['turnstile_secret'],
            'response' => $token,
            'remoteip' => paintops_lead_client_ip(),
        ],
    ]);

    // Could not reach Cloudflare. Let it through, unflagged.
    if (is_wp_error($response)) {
        return 'ok';
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code < 200 || $code >= 300) {
        return 'ok';
    }

    $body = json_decode((string) wp_remote_retrieve_body($response), true);

    // An unreadable answer is our problem, not the visitor's.
    if (!is_array($body) || !array_key_exists('success', $body)) {
        return 'ok';
    }

    return !empty($body['success']) ? 'ok' : 'fail';
}

/* =====================================================================
 * 4. DECIDING WHETHER IT LOOKS AUTOMATED
 * ===================================================================== */

/**
 * The four checks, in order. Returns a spam reason or '' for clean.
 *
 * ORDER MATTERS ONLY FOR WHICH REASON GETS RECORDED, since any one of
 * them flags. The honeypot goes first because it is the one with almost
 * no chance of being wrong, so when it fires it is the most useful thing
 * to have written down.
 *
 * Every threshold is the owner's, read from settings, and each can be
 * switched off by itself.
 */
function paintops_lead_spam_check(string $email, string $ip): string {
    $s = paintops_lead_settings();

    /* ---- 1. The honeypot --------------------------------------------- */
    // A second description box, hidden by the stylesheet, that a person
    // never sees. Anything in it came from something reading the markup.
    // Limited to a TEXTAREA at Mike's direction and he is right: browser
    // and password-manager autofill goes after recognizable identity
    // fields (name, email, tel, street address, postal code) and leaves
    // free-text areas alone, so a hidden "address2" honeypot is the one
    // that flags real homeowners.
    if (paintops_lead_post('po_lead_message', 'textarea') !== '') {
        return 'honeypot';
    }

    /* ---- 2. The time trap -------------------------------------------- */
    // An unsigned submission never reaches here any more: the handler
    // refuses it outright (see paintops_lead_stamp_required()). The
    // fallback below stays because this function is callable on its own
    // and must not treat a missing stamp as clean.
    $stamp = paintops_lead_stamp_check(paintops_lead_post('po_lead_stamp'));

    if (!$stamp['valid']) {
        return 'timing';
    }

    if ($s['min_seconds'] > 0 && $stamp['elapsed'] < $s['min_seconds']) {
        return 'timing';
    }

    /* ---- 3. Cloudflare, when the painter has switched it on ---------- */
    // After the two free checks and before the caps: it is the only one
    // that costs an outbound request, so there is no reason to pay for it
    // on a submission the honeypot already answered.
    if (paintops_lead_turnstile_verdict() === 'fail') {
        return 'turnstile';
    }

    /* ---- 4. Too many from one connection ----------------------------- */
    if ($ip !== '' && paintops_lead_count_recent_by_ip($ip) >= $s['ip_cap']) {
        return 'ip_cap';
    }

    /* ---- 5. Too many from one email address -------------------------- */
    if ($email !== '' && paintops_lead_count_recent_by_email($email) >= $s['email_cap']) {
        return 'email_cap';
    }

    return '';
}

/* =====================================================================
 * 5. THE SUBMIT HANDLER
 * ===================================================================== */

/**
 * Carries the outcome of a submission from the init handler to the
 * shortcode that renders a moment later.
 *
 * A static rather than a global, and read-only unless something passes a
 * value, so only the handler can set it.
 *
 * Shape: ['state' => 'sent'|'errors', 'form' => int, 'errors' => [],
 *         'values' => [], 'message' => string]
 */
function paintops_lead_outcome(?array $set = null): array {
    static $outcome = [];

    if ($set !== null) {
        $outcome = $set;
    }

    return $outcome;
}

/**
 * Handle a quote request POST, early, before anything renders.
 *
 * Runs on init so the shortcode further down the page can show the
 * result in place. There is no redirect: a refresh is caught by
 * paintops_once_check() instead, which is the pattern the rest of this
 * plugin's public pages already use, and it keeps the visitor on the
 * contact page they were reading rather than bouncing them through a
 * query string a caching layer might swallow.
 */
function paintops_lead_handle_submission(): void {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- see paintops_lead_stamp() for why this form is signed rather than nonced
    if (empty($_POST['po_lead_submit'])) {
        return;
    }

    $form_id = max(1, (int) ($_POST['po_lead_form'] ?? 1));
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    // Not active means not accepting. Covers a lapsed license, a site
    // where the owner has switched the form off, and an upgrade where
    // the table has not been created yet. Silence is right: the form was
    // not rendered on this page either, so there is nothing to say.
    if (!paintops_lead_form_active()) {
        return;
    }

    // THE ORIGIN CHECK, AND IT IS THE ONE THING HERE THAT REFUSES.
    //
    // Every other check in this file flags and keeps, because every other
    // check can be wrong about a person. This one cannot. A submission
    // carrying no valid signed stamp was not printed by this site's form,
    // so it is a script posting straight at the URL, and refusing it
    // cannot cost a real quote request.
    //
    // Treating it as a spam signal instead was a mistake, and an expensive
    // one: it meant nothing at all was required to write a row, so one
    // stamp harvested from a cached page bought unlimited inserts and
    // unlimited outbound mail from the painter's own server. Measured at
    // 25 requests -> 25 rows -> 25 emails with nothing flagged.
    //
    // THE STAMP STILL NEVER EXPIRES. That is deliberate and stays: a
    // contact page is exactly what a caching plugin serves for a week, and
    // a short window would strand a visitor on a cached page where
    // reloading hands them the same stale value. Volume is the rate caps'
    // job, not this check's.
    if (!paintops_lead_stamp_check(paintops_lead_post('po_lead_stamp'))['valid']) {
        paintops_lead_outcome([
            'state'   => 'errors',
            'form'    => $form_id,
            'errors'  => [],
            'values'  => [],
            'message' => 'Sorry, we could not read that request. Please reload the page and try again, or call us instead.',
        ]);
        return;
    }

    $read = paintops_lead_read_submission();

    if (!empty($read['errors'])) {
        paintops_lead_outcome([
            'state'  => 'errors',
            'form'   => $form_id,
            'errors' => $read['errors'],
            'values' => $read['values'],
        ]);
        return;
    }

    // A refresh or a double click on the button. The first submission was
    // recorded, so show the thank-you again and write nothing. This is
    // checked AFTER validation on purpose: a visitor correcting a mistake
    // and resubmitting has the same once-token, and must not be told
    // their fixed request went through when it did not.
    if (function_exists('paintops_once_check') && !paintops_once_check()) {
        paintops_lead_outcome(['state' => 'sent', 'form' => $form_id]);
        return;
    }

    $ip     = paintops_lead_client_ip();
    $email  = (string) ($read['values']['email'] ?? '');
    $reason = paintops_lead_spam_check($email, $ip);

    $lead_id = paintops_lead_insert(array_merge($read['values'], [
        'status'        => ($reason === '') ? 'new' : 'spam',
        'spam_reason'   => $reason,
        'custom_fields' => $read['custom'],
        'source'        => 'form',
        'source_url'    => paintops_lead_current_url(),
        'submitted_ip'  => $ip,
    ]));

    // A failed insert is the one case the visitor has to hear about,
    // because their request genuinely did not arrive and telling them it
    // did would be the worst outcome of anything in this file.
    if ($lead_id <= 0) {
        paintops_lead_outcome([
            'state'   => 'errors',
            'form'    => $form_id,
            'errors'  => [],
            'values'  => $read['values'],
            'message' => 'Sorry, something went wrong saving your request. Please try again, or call us instead.',
        ]);
        return;
    }

    paintops_lead_notify($lead_id, $reason);

    paintops_lead_outcome(['state' => 'sent', 'form' => $form_id]);
}
// PRIORITY 20, NOT 5, and the reason is one request wide.
// paintops_maybe_install_or_upgrade() runs on init at the default 10, and
// it is what creates the leads table after a version bump. Handle the
// POST before it and the very first submission after an upgrade would
// find no table, be dropped by paintops_lead_form_active(), and be gone.
// Nothing here needs to be early: the page does not render until
// template_redirect, which is a long way after this.
add_action('init', 'paintops_lead_handle_submission', 20);

/**
 * The page the form was submitted from, for the record.
 *
 * Built from the request rather than taken from a form field, so it
 * cannot be set to anything by whoever is posting. Truncated to the
 * column width by paintops_lead_insert().
 */
function paintops_lead_current_url(): string {
    $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
    $path = sanitize_text_field($path);

    if ($path === '') {
        return home_url('/');
    }

    return esc_url_raw(home_url($path));
}

/* =====================================================================
 * 6. TELLING THE PAINTER
 * ===================================================================== */

/**
 * Email the owner that a request came in.
 *
 * Plain text, because it goes to a phone in a van as often as to a desk,
 * and because a painter forwarding it to their estimator should not be
 * forwarding a styled template.
 *
 * REPLY-TO IS THE HOMEOWNER when they gave an email address, so the
 * painter can answer by hitting reply. Built from the validated address
 * only, and newlines are stripped, because a Reply-To assembled out of
 * form input is where mail header injection lives.
 */
function paintops_lead_notify(int $lead_id, string $spam_reason = ''): bool {
    $s = paintops_lead_settings();

    // NOT THIS MODE'S JOB. 'daily' collects the day's requests and sends
    // one summary from the cron event (paintops_lead_digest_run()), and
    // 'off' means off. Checked first, before anything is read or counted.
    if (function_exists('paintops_lead_notify_mode') && paintops_lead_notify_mode() !== 'each') {
        return false;
    }

    // A flagged request stays quiet unless the owner asked to hear about
    // those too. The whole point of flagging is that they do not have to
    // deal with it now.
    if ($spam_reason !== '' && empty($s['notify_spam'])) {
        return false;
    }

    $lead = paintops_lead_get($lead_id);
    if (!$lead) {
        return false;
    }

    $to = paintops_lead_notify_address();
    if ($to === '') {
        return false;
    }

    // THE HOURLY MAIL BUDGET. Checked here, after the flagged-request
    // filter above, so junk that was never going to be emailed does not
    // spend any of it. The lead is already saved by the time this runs, so
    // a spent budget costs the painter nothing but a delay in being told.
    if (!paintops_lead_notify_budget_spend()) {
        paintops_lead_notify_budget_notice();
        return false;
    }

    $name = trim(($lead->first_name ?? '') . ' ' . ($lead->last_name ?? ''));
    if ($name === '') {
        $name = 'someone';
    }

    $subject = ($spam_reason !== '')
        ? 'Flagged quote request from ' . $name
        : 'New quote request from ' . $name;

    $lines = [];

    if ($spam_reason !== '') {
        $lines[] = 'This request was flagged as junk and is in your Spam list.';
        $lines[] = 'Reason: ' . paintops_lead_spam_reason_label($spam_reason);
        $lines[] = 'It has not been deleted. If it is a real customer, open it and';
        $lines[] = 'mark it as not spam.';
        $lines[] = '';
    }

    $lines[] = 'Name:  ' . $name;

    if (!empty($lead->email)) {
        $lines[] = 'Email: ' . $lead->email;
    }
    if (!empty($lead->phone)) {
        $lines[] = 'Phone: ' . $lead->phone;
    }

    $where = paintops_lead_address_line($lead);
    if ($where !== '') {
        $lines[] = 'Where: ' . $where;
    }

    if (!empty($lead->preferred_contact)) {
        $choices = paintops_lead_contact_choices();
        $lines[] = 'Prefers: ' . ($choices[$lead->preferred_contact] ?? $lead->preferred_contact);
    }

    $cat = paintops_lead_category_name($lead);
    if ($cat !== '') {
        $lines[] = 'Work:  ' . $cat;
    }

    $lines[] = 'When:  ' . paintops_lead_local_time($lead->created_at ?? '');

    if (!empty($lead->remarks)) {
        $lines[] = '';
        $lines[] = 'What they need done:';
        $lines[] = (string) $lead->remarks;
    }

    $answers = paintops_lead_custom_answers($lead);
    if (!empty($answers)) {
        $lines[] = '';
        foreach ($answers as $question => $answer) {
            $lines[] = $question . ' ' . $answer;
        }
    }

    $lines[] = '';
    $lines[] = 'Open it in PaintClarity:';
    $lines[] = function_exists('paintops_app_url')
        ? paintops_app_url(['leads' => 1, 'leadId' => $lead_id])
        : home_url('/');

    if (!empty($lead->source_url)) {
        $lines[] = '';
        $lines[] = 'Sent from: ' . $lead->source_url;
    }

    $headers = function_exists('paintops_mail_headers') ? paintops_mail_headers() : [];

    $reply = trim((string) ($lead->email ?? ''));
    if ($reply !== '' && is_email($reply)) {
        // Drop the plugin's own Reply-To and point it at the customer.
        // str_replace on the newlines is belt and braces over is_email():
        // a header built from form input is the classic injection site.
        $headers = array_values(array_filter($headers, static function ($h) {
            return stripos((string) $h, 'reply-to:') !== 0;
        }));
        $headers[] = 'Reply-To: ' . str_replace(["\r", "\n"], '', $reply);
    }

    return (bool) wp_mail($to, $subject, implode("\n", $lines), $headers);
}

/**
 * The lead's address on one line, in the order the country writes it.
 */
function paintops_lead_address_line($lead): string {
    $street = trim((string) ($lead->address ?? ''));
    $city   = trim((string) ($lead->city ?? ''));
    $state  = trim((string) ($lead->state ?? ''));
    $zip    = trim((string) ($lead->zip ?? ''));

    $tail = trim($state . ' ' . $zip);

    $parts = array_filter([$street, $city, $tail], static function ($p) {
        return $p !== '';
    });

    return implode(', ', $parts);
}

/**
 * The name of the category a lead chose, or ''.
 */
function paintops_lead_category_name($lead): string {
    $id = (int) ($lead->category_id ?? 0);
    if ($id <= 0 || !function_exists('paintops_job_categories')) {
        return '';
    }

    $cats = paintops_job_categories();

    return (string) ($cats[$id]['name'] ?? '');
}

/**
 * A stored timestamp printed in the site's own timezone and format.
 */
function paintops_lead_local_time(string $mysql): string {
    $mysql = trim($mysql);
    if ($mysql === '') {
        return '';
    }

    $ts = strtotime($mysql);
    if ($ts === false) {
        return $mysql;
    }

    return date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $ts);
}

/* =====================================================================
 * 7. THE SHORTCODE
 * ===================================================================== */

/**
 * [paintops_quote_form layout="vertical|horizontal"]
 *
 * REGISTERED IN BOTH BUILDS AND ON EVERY SITE, licensed or not. See the
 * file header. An unregistered shortcode prints as its own literal text,
 * and the one place that would happen is a painter's live contact page.
 */
add_shortcode('paintops_quote_form', 'paintops_lead_form_shortcode');

function paintops_lead_form_shortcode($atts = []): string {
    static $instance = 0;
    $instance++;

    $atts = shortcode_atts([
        'layout' => '',
        'title'  => '',
        'button' => '',
    ], is_array($atts) ? $atts : [], 'paintops_quote_form');

    // ONLY WHEN SOMETHING IS ACTUALLY PRINTED. The inactive path enqueues
    // the stylesheet itself, because the note it returns is styled and
    // needs it; a VISITOR on that same page is returned an empty string and
    // must not be charged a stylesheet for markup that is not there. This
    // used to sit above the early return, which fixed the unstyled note and
    // left every visitor to a free site's contact page downloading a
    // stylesheet for a form they were never shown.
    if (!paintops_lead_form_active()) {
        return paintops_lead_form_inactive_note();
    }

    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('lead-form');
    }

    $s = paintops_lead_settings();

    $layout = strtolower(trim((string) $atts['layout']));
    if ($layout !== 'vertical' && $layout !== 'horizontal') {
        $layout = $s['layout'];
    }

    $outcome = paintops_lead_outcome();
    $mine    = (!empty($outcome) && (int) ($outcome['form'] ?? 0) === $instance);

    // Cloudflare's widget script. Through the scripts API rather than an
    // inline tag so it is deduplicated when two forms share a page, and so
    // a theme that filters script output still sees it.
    if (paintops_lead_turnstile_on() && !wp_script_is('paintops-turnstile', 'enqueued')) {
        wp_enqueue_script(
            'paintops-turnstile',
            'https://challenges.cloudflare.com/turnstile/v0/api.js',
            [],
            null,
            ['strategy' => 'defer', 'in_footer' => false]
        );
    }

    // Sent, and it was this form on the page that sent it. The form is
    // replaced by the thank-you rather than printed under it: a form
    // still sitting there invites a second identical request from
    // someone who is not sure it worked.
    if ($mine && ($outcome['state'] ?? '') === 'sent') {
        $message = trim($s['success_message']);
        if ($message === '') {
            $message = paintops_lead_default_success_message();
        }

        return '<div class="paintops-lead-notice" role="status"><p>' . esc_html($message) . '</p></div>';
    }

    $errors = $mine ? (array) ($outcome['errors'] ?? []) : [];
    $values = $mine ? (array) ($outcome['values'] ?? []) : [];
    $note   = $mine ? (string) ($outcome['message'] ?? '') : '';

    return paintops_lead_render_form($instance, $layout, $atts, $values, $errors, $note);
}

/**
 * What the shortcode prints when the form is not accepting requests.
 *
 * NOTHING AT ALL for a visitor, in every case. A homeowner should never
 * see a licensing message on a painter's contact page, and a page with a
 * hole in it is better than one with an error in it.
 *
 * Someone who can edit the site gets one quiet line, because the silent
 * case is otherwise impossible to tell apart from a typo in the
 * shortcode, and they are the only person who can fix either.
 */
function paintops_lead_form_inactive_note(): string {
    if (!current_user_can('manage_options')) {
        // A visitor gets nothing at all, and is charged nothing for it.
        return '';
    }

    // Enqueued HERE rather than in the caller, so it follows the one return
    // path that prints something. The note emits .paintops-lead-notice, and
    // without this the one message that most needs to read as deliberate,
    // a site owner being told why their contact page looks empty, rendered
    // as two bare paragraphs.
    if (function_exists('paintops_enqueue_style')) {
        paintops_enqueue_style('lead-form');
    }

    if (!function_exists('paintops_is_pro') || !paintops_is_pro()) {
        $why = 'The quote request form is part of PaintClarity Pro. Visitors see nothing here.';
    } elseif (!paintops_leads_table_ready()) {
        $why = 'PaintClarity is still finishing an update. Open the app once and this form will appear. Visitors see nothing here in the meantime.';
    } else {
        $why = 'The quote request form is switched off under PaintClarity Settings. Visitors see nothing here.';
    }

    return '<div class="paintops-lead-notice is-error"><p>' . esc_html($why) . '</p>'
        . '<p>Only site administrators can see this message.</p></div>';
}

/**
 * Draw the form.
 *
 * Long, and flat on purpose. Every field is a few lines of the same
 * shape, and a clever loop over a field table would have to carry a
 * special case for the name pair, the address block, the category
 * select, the contact radios and the textarea, which is every field
 * there is.
 */
function paintops_lead_render_form(int $instance, string $layout, array $atts, array $values, array $errors, string $note): string {
    $s    = paintops_lead_settings();
    $addr = paintops_lead_address_labels();

    $mode = static function (string $field) use ($s): string {
        return (string) ($s['fields'][$field] ?? 'off');
    };

    // Every value printed back into the form has already been through a
    // sanitizer on the way in; esc_attr and esc_textarea here are the
    // second pass, and the one that matters.
    $val = static function (string $key) use ($values): string {
        $v = $values[$key] ?? '';
        return is_scalar($v) ? (string) $v : '';
    };

    $cfval = static function (string $key) use ($values): string {
        $v = $values['cf'][$key] ?? '';
        return is_scalar($v) ? (string) $v : '';
    };

    $id = static function (string $field) use ($instance): string {
        return 'po-lead-' . $instance . '-' . $field;
    };

    // One field: its label, its control, and its error if it has one.
    // Returns the row so the caller decides where it goes.
    $row = static function (string $field, string $label, string $control, string $required, string $hint = '', string $extra_class = '') use ($errors, $id): string {
        $has   = isset($errors[$field]);
        $class = 'paintops-lead-row' . ($extra_class !== '' ? ' ' . $extra_class : '') . ($has ? ' has-error' : '');

        $out  = '<div class="' . esc_attr($class) . '">';
        $out .= '<label class="paintops-lead-label" for="' . esc_attr($id($field)) . '">' . esc_html($label);
        if ($required === 'required') {
            $out .= '<span class="paintops-lead-req" aria-hidden="true">*</span>';
        }
        $out .= '</label>';
        $out .= $control;
        if ($hint !== '') {
            $out .= '<span class="paintops-lead-hint" id="' . esc_attr($id($field)) . '-hint">' . esc_html($hint) . '</span>';
        }
        if ($has) {
            $out .= '<span class="paintops-lead-error" id="' . esc_attr($id($field)) . '-error">' . esc_html($errors[$field]) . '</span>';
        }
        $out .= '</div>';

        return $out;
    };

    // The attributes every control shares: the error link for a screen
    // reader, and the required flag. aria-describedby points at the error
    // message so it is read out when focus lands in the field, which is
    // the difference between a form that tells someone what is wrong and
    // one that just turns red.
    $attrs = static function (string $field, string $required, bool $hint = false) use ($errors, $id): string {
        $out = '';
        if ($required === 'required') {
            $out .= ' required aria-required="true"';
        }
        $describe = [];
        if ($hint) {
            $describe[] = $id($field) . '-hint';
        }
        if (isset($errors[$field])) {
            $describe[] = $id($field) . '-error';
            $out .= ' aria-invalid="true"';
        }
        if (!empty($describe)) {
            $out .= ' aria-describedby="' . esc_attr(implode(' ', $describe)) . '"';
        }
        return $out;
    };

    $rows = '';

    /* ---- Name ------------------------------------------------------- */
    $rows .= '<div class="paintops-lead-pair">';
    $rows .= $row('first_name', 'First name', '<input type="text" class="paintops-lead-input"'
        . ' id="' . esc_attr($id('first_name')) . '" name="po_lead_first" autocomplete="given-name"'
        . ' value="' . esc_attr($val('first_name')) . '"' . $attrs('first_name', 'required') . '>', 'required');
    $rows .= $row('last_name', 'Last name', '<input type="text" class="paintops-lead-input"'
        . ' id="' . esc_attr($id('last_name')) . '" name="po_lead_last" autocomplete="family-name"'
        . ' value="' . esc_attr($val('last_name')) . '"' . $attrs('last_name', 'required') . '>', 'required');
    $rows .= '</div>';

    /* ---- Email ------------------------------------------------------ */
    if ($mode('email') !== 'off') {
        $rows .= $row('email', 'Email address', '<input type="email" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('email')) . '" name="po_lead_email" autocomplete="email"'
            . ' value="' . esc_attr($val('email')) . '"' . $attrs('email', $mode('email')) . '>', $mode('email'));
    }

    /* ---- Phone ------------------------------------------------------ */
    if ($mode('phone') !== 'off') {
        $rows .= $row('phone', 'Phone number', '<input type="tel" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('phone')) . '" name="po_lead_phone" autocomplete="tel"'
            . ' value="' . esc_attr($val('phone')) . '"' . $attrs('phone', $mode('phone')) . '>', $mode('phone'));
    }

    /* ---- Address ----------------------------------------------------- */
    if ($mode('address') !== 'off') {
        $req  = $mode('address');
        // State is never the field that blocks a request; see
        // paintops_lead_address_required_parts().
        $breq = ($req === 'required') ? 'required' : 'optional';

        $rows .= $row('address', 'Property address', '<input type="text" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('address')) . '" name="po_lead_address" autocomplete="street-address"'
            . ' value="' . esc_attr($val('address')) . '"' . $attrs('address', $breq) . '>', $breq);

        $state_attr = '';
        if ((int) $addr['state_maxlength'] > 0) {
            $state_attr = ' maxlength="' . (int) $addr['state_maxlength'] . '"';
        }

        $rows .= '<div class="paintops-lead-pair">';
        $rows .= $row('city', 'City', '<input type="text" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('city')) . '" name="po_lead_city" autocomplete="address-level2"'
            . ' placeholder="' . esc_attr((string) $addr['example_city']) . '"'
            . ' value="' . esc_attr($val('city')) . '"' . $attrs('city', $breq) . '>', $breq);
        // The label, the length and the example all come from the
        // business's country setting, so a Canadian shop's form says
        // Province and shows ON, not State and OH.
        $rows .= $row('state', (string) $addr['state_label'], '<input type="text" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('state')) . '" name="po_lead_state" autocomplete="address-level1"'
            . ' placeholder="' . esc_attr((string) $addr['example_state']) . '"' . $state_attr
            . ' value="' . esc_attr($val('state')) . '"' . $attrs('state', 'optional') . '>', 'optional', '', 'is-narrow');
        $rows .= $row('zip', (string) $addr['zip_label'], '<input type="text" class="paintops-lead-input"'
            . ' id="' . esc_attr($id('zip')) . '" name="po_lead_zip" autocomplete="postal-code"'
            . ' placeholder="' . esc_attr((string) $addr['example_zip']) . '"'
            . ' value="' . esc_attr($val('zip')) . '"' . $attrs('zip', $breq) . '>', $breq, '', 'is-narrow');
        $rows .= '</div>';
    }

    /* ---- Type of work ------------------------------------------------ */
    if ($mode('category') !== 'off') {
        $cats    = function_exists('paintops_job_categories') ? paintops_job_categories() : [];
        $chosen  = (int) $val('category_id');
        $control = '<select class="paintops-lead-select" id="' . esc_attr($id('category_id')) . '"'
            . ' name="po_lead_category"' . $attrs('category_id', $mode('category')) . '>';
        $control .= '<option value="0">Please choose</option>';
        foreach ($cats as $cat_id => $cat) {
            $control .= '<option value="' . esc_attr((string) (int) $cat_id) . '"'
                . selected($chosen, (int) $cat_id, false) . '>'
                . esc_html((string) ($cat['name'] ?? '')) . '</option>';
        }
        $control .= '</select>';

        $rows .= $row('category_id', 'Type of work', $control, $mode('category'));
    }

    /* ---- How to reach them -------------------------------------------- */
    if ($mode('preferred_contact') !== 'off') {
        $chosen  = $val('preferred_contact');
        $control = '<select class="paintops-lead-select" id="' . esc_attr($id('preferred_contact')) . '"'
            . ' name="po_lead_contact"' . $attrs('preferred_contact', $mode('preferred_contact')) . '>';
        $control .= '<option value="">No preference</option>';
        foreach (paintops_lead_contact_choices() as $ck => $cl) {
            $control .= '<option value="' . esc_attr($ck) . '"' . selected($chosen, $ck, false) . '>'
                . esc_html($cl) . '</option>';
        }
        $control .= '</select>';

        $rows .= $row('preferred_contact', 'How should we reach you?', $control, $mode('preferred_contact'));
    }

    /* ---- The owner's own questions -------------------------------------- */
    foreach ($s['custom_fields'] as $field) {
        $key   = paintops_lead_custom_key($field['label']);
        $ferr  = 'cf_' . $key;
        $freq  = !empty($field['required']) ? 'required' : 'optional';
        $given = $cfval($key);

        if ($field['type'] === 'select') {
            $control = '<select class="paintops-lead-select" id="' . esc_attr($id($ferr)) . '"'
                . ' name="po_lead_cf[' . esc_attr($key) . ']"' . $attrs($ferr, $freq) . '>';
            $control .= '<option value="">Please choose</option>';
            foreach ($field['options'] as $opt) {
                $control .= '<option value="' . esc_attr($opt) . '"' . selected($given, $opt, false) . '>'
                    . esc_html($opt) . '</option>';
            }
            $control .= '</select>';
        } elseif ($field['type'] === 'textarea') {
            $control = '<textarea class="paintops-lead-textarea" id="' . esc_attr($id($ferr)) . '"'
                . ' name="po_lead_cf[' . esc_attr($key) . ']" rows="4"' . $attrs($ferr, $freq) . '>'
                . esc_textarea($given) . '</textarea>';
        } else {
            $control = '<input type="text" class="paintops-lead-input" id="' . esc_attr($id($ferr)) . '"'
                . ' name="po_lead_cf[' . esc_attr($key) . ']" value="' . esc_attr($given) . '"'
                . $attrs($ferr, $freq) . '>';
        }

        $rows .= $row($ferr, $field['label'], $control, $freq, '', ($field['type'] === 'textarea') ? 'is-wide' : '');
    }

    /* ---- What they need done ------------------------------------------- */
    if ($mode('remarks') !== 'off') {
        $rows .= $row('remarks', 'What do you need done?', '<textarea class="paintops-lead-textarea"'
            . ' id="' . esc_attr($id('remarks')) . '" name="po_lead_remarks" rows="5"'
            . $attrs('remarks', $mode('remarks'), true) . '>' . esc_textarea($val('remarks')) . '</textarea>',
            $mode('remarks'), 'Rooms, rough sizes, inside or outside, anything you already know.', 'is-wide');
    }

    /* ---- Cloudflare Turnstile, when it is switched on -------------------- */
    // Rendered immediately above the button, which is where a visitor is
    // already looking. Cloudflare's own script draws the widget; for almost
    // everyone it resolves with nothing to click.
    $turnstile = '';
    if (paintops_lead_turnstile_on()) {
        $turnstile = '<div class="paintops-lead-row paintops-lead-turnstile is-wide">'
            . '<div class="cf-turnstile" data-sitekey="' . esc_attr($s['turnstile_site']) . '"></div>'
            . '</div>';
    }

    /* ---- The honeypot ---------------------------------------------------- */
    // A textarea and nothing else, per Mike, so browser autofill has
    // nothing here it recognizes. tabindex and aria-hidden keep keyboard
    // and screen reader users out of it, and the label is there for
    // anything that surfaces it regardless. autocomplete="off" is the
    // belt to that stylesheet's braces.
    //
    // THE INLINE STYLE IS NOT DECORATION, it is the fallback. The
    // stylesheet is what takes this off screen, and a caching or
    // optimization plugin that defers non-critical CSS would render a
    // visible textarea labelled "Leave this field empty" in the middle of
    // a painter's contact page. Inline, it is off screen from the first
    // paint whatever happens to the stylesheet. The stylesheet still
    // carries the same rules, with !important, so nothing else can pull it
    // back on screen either.
    $hp_style = 'position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;';

    $hp = '<div class="paintops-lead-hp" aria-hidden="true" style="' . esc_attr($hp_style) . '">'
        . '<label for="' . esc_attr($id('message')) . '">Leave this field empty</label>'
        . '<textarea id="' . esc_attr($id('message')) . '" name="po_lead_message" rows="2"'
        . ' tabindex="-1" autocomplete="off"></textarea>'
        . '</div>';

    /* ---- Assembly --------------------------------------------------------- */
    $title  = trim((string) $atts['title']);
    $button = trim((string) $atts['button']);
    if ($button === '') {
        $button = 'Request a Quote';
    }

    $once = wp_generate_password(20, false, false);

    $out = '';

    if ($note !== '') {
        $out .= '<div class="paintops-lead-notice is-error" role="alert"><p>' . esc_html($note) . '</p></div>';
    } elseif (!empty($errors)) {
        $out .= '<div class="paintops-lead-notice is-error" role="alert"><p>'
            . esc_html(count($errors) === 1
                ? 'One field needs a moment. It is marked below.'
                : 'A few fields need a moment. They are marked below.')
            . '</p></div>';
    }

    $out .= '<form class="paintops-lead-form' . ($layout === 'horizontal' ? ' is-horizontal' : '') . '"'
        . ' method="post" action="" novalidate>';

    if ($title !== '') {
        $out .= '<h3 class="paintops-lead-title">' . esc_html($title) . '</h3>';
    }

    $out .= '<input type="hidden" name="po_lead_submit" value="1">';
    $out .= '<input type="hidden" name="po_lead_form" value="' . esc_attr((string) $instance) . '">';
    $out .= '<input type="hidden" name="po_lead_stamp" value="' . esc_attr(paintops_lead_stamp()) . '">';
    $out .= '<input type="hidden" name="paintops_once" value="' . esc_attr($once) . '">';

    $out .= '<div class="paintops-lead-rows">';
    $out .= $rows;
    $out .= $turnstile;
    $out .= '<div class="paintops-lead-actions">';
    $out .= '<button type="submit" class="paintops-lead-button">' . esc_html($button) . '</button>';
    $out .= '</div>';
    $out .= '</div>';

    $out .= $hp;
    $out .= '</form>';

    return $out;
}

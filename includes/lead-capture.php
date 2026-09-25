<?php
/**
 * QUOTE REQUEST FORM AND LEADS (Pro)
 * =====================================================================
 * A painter's contact form usually does one thing: send an email. The
 * email gets buried, nobody remembers whether it was answered, and there
 * is no record of how many requests came in last month. This turns that
 * form into a record.
 *
 * A homeowner fills [paintops_quote_form] on the painter's own site and
 * the submission lands in cs_leads as a LEAD. The painter looks at it,
 * decides whether it is real, and converts it: Lead > Request. Converting
 * matches or creates the customer and hands the details to the New
 * Request form, so the pipeline that already exists picks it up from
 * there and nothing downstream had to learn a new state.
 *
 * WHY LEADS ARE NOT ROWS IN cs_jobs. See the CREATE TABLE comment in
 * paintops_install(). Short version: Business Checkup counts open work
 * with "jobType != 2 AND completed != 1 AND not_won != 1" in two places,
 * so an unscreened lead in cs_jobs would show up in the owner's "going
 * cold" list before a human had ever seen it. A lead is unverified public
 * input and it stays in its own table until someone vouches for it.
 *
 * THIS FILE LOADS IN BOTH BUILDS AND IS GATED AT RUNTIME. It is
 * deliberately NOT wrapped in is__premium_only(), because that block is
 * physically stripped from the free zip and the shortcode has to exist in
 * both. A free user who pastes [paintops_quote_form] onto their live
 * contact page must not get the literal text "[paintops_quote_form]"
 * printed to their visitors. Everything past the registration checks
 * paintops_is_pro() for itself.
 *
 * WHAT IS IN THIS FILE: the settings group, and the lead record layer
 * (write, read, status changes, phone normalizing). The public form and
 * its spam handling, the Leads screen, and Convert to Request are their
 * own concerns and sit in their own files.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * 1. THE LIFECYCLE
 * ===================================================================== */

/**
 * Every state a lead can be in, and what the painter sees it called.
 *
 * 'spam' IS A KEPT STATE, NOT A DELETE. This is the single most
 * important decision in the whole feature. A honeypot or a timing check
 * can be wrong: a password manager can fill a field it should not, an
 * assistive device can land in one, and a homeowner who pastes their
 * details can beat the clock. If a wrong guess threw the submission
 * away, the painter would lose a real job and never know it happened.
 * Flagging keeps the row where they can find it and un-flag it.
 */
function paintops_lead_statuses(): array {
    return [
        'new'       => 'New',
        'converted' => 'Converted',
        'dismissed' => 'Dismissed',
        'spam'      => 'Spam',
    ];
}

/**
 * Is this a status the code is allowed to write?
 *
 * Every status write goes through here, so a typo in a caller cannot put
 * a lead into a state no screen queries for, where it would be invisible
 * but still counted by SELECT COUNT(*).
 */
function paintops_lead_status_valid(string $status): bool {
    return array_key_exists($status, paintops_lead_statuses());
}

/**
 * Why a lead was flagged as spam, in plain words for the Leads screen.
 *
 * The painter gets told which check fired, because "our form thought you
 * were a robot" is not a reason anyone can act on, and because the two
 * automatic checks below are the ones most likely to be wrong.
 */
function paintops_lead_spam_reasons(): array {
    return [
        'honeypot'  => 'Filled in a field that is hidden from people',
        'timing'    => 'Submitted faster than a person can type',
        'ip_cap'    => 'Too many requests from the same internet address',
        'email_cap' => 'Too many requests from the same email address',
        'turnstile' => 'Did not pass the Cloudflare check',
        'manual'    => 'You marked it as spam',
    ];
}

/**
 * The printable reason, or '' when there is none on the row.
 */
function paintops_lead_spam_reason_label(string $reason): string {
    $all = paintops_lead_spam_reasons();
    return (string) ($all[$reason] ?? '');
}

/* =====================================================================
 * 2. THE TABLE
 * ===================================================================== */

/**
 * Is the leads table actually there?
 *
 * paintops_table() returns a name for any slug it knows whether or not
 * the table was ever created, so a "$t === ''" check only ever catches a
 * typo in the slug. It never catches an upgrade whose dbDelta did not
 * run, which is the case that matters on a real site. Every read and
 * write below goes through this instead.
 */
function paintops_leads_table_ready(): bool {
    // Memoized. Three nav renderers ask on every page of the app, and each
    // of them asked twice (once here, once through
    // paintops_leads_can_manage()), so an uncached answer was six identical
    // SHOW TABLES per page load. Same pattern as
    // paintops_evidence_table_ready() in receipt-evidence.php.
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('paintops_table_exists')) {
        // Not cached: the helper's file may simply not have loaded yet.
        return false;
    }

    $t     = paintops_table('leads');
    $ready = ($t !== '' && paintops_table_exists($t));

    return $ready;
}

/* =====================================================================
 * 3. SETTINGS
 * ===================================================================== */

/**
 * How many extra questions the owner may add to the form.
 *
 * A cap, not a limitation for its own sake. Each one is another field a
 * homeowner has to get past before the painter hears from them, and a
 * long form is the single most reliable way to reduce the number of
 * quote requests a business receives.
 */
if (!defined('PAINTOPS_LEAD_MAX_CUSTOM_FIELDS')) {
    define('PAINTOPS_LEAD_MAX_CUSTOM_FIELDS', 6);
}

/**
 * How long one answer to one of the owner's own questions may be.
 *
 * Six questions at this size, plus their labels, comes to well under the
 * 20,000 bytes the custom_fields column is cut to, which is the point:
 * ONE over-long answer used to make the whole JSON blob exceed that cut,
 * and a blob cut mid-string does not parse, so the painter lost every
 * answer on that request rather than the tail of one of them. A paragraph
 * question invites a long answer, so this is a real path and not a
 * theoretical one.
 */
if (!defined('PAINTOPS_LEAD_ANSWER_MAX_BYTES')) {
    define('PAINTOPS_LEAD_ANSWER_MAX_BYTES', 2500);
}

/**
 * How long one of the owner's question labels may be.
 *
 * The label is stored alongside every answer given to it, so an unbounded
 * one counts against the same blob.
 */
if (!defined('PAINTOPS_LEAD_LABEL_MAX_BYTES')) {
    define('PAINTOPS_LEAD_LABEL_MAX_BYTES', 120);
}

/**
 * The three states a built-in field can be in.
 *
 * 'off' leaves it out of the form entirely, 'optional' asks, 'required'
 * refuses the submission without it. Name is not in here: a request with
 * no name attached to it is not a lead, it is a mystery.
 */
function paintops_lead_field_modes(): array {
    return [
        'off'      => 'Do not ask',
        'optional' => 'Ask, but do not require',
        'required' => 'Require',
    ];
}

/**
 * The built-in fields the owner can turn on and off, in form order, with
 * the default mode for each and a note on why that default.
 */
function paintops_lead_builtin_fields(): array {
    return [
        'email' => [
            'label'   => 'Email address',
            'default' => 'optional',
        ],
        'phone' => [
            'label'   => 'Phone number',
            'default' => 'optional',
        ],
        'address' => [
            'label'   => 'Property address',
            'default' => 'optional',
        ],
        'category' => [
            'label'   => 'Type of work',
            'default' => 'optional',
        ],
        'preferred_contact' => [
            'label'   => 'How they prefer to be reached',
            'default' => 'off',
        ],
        'remarks' => [
            'label'   => 'What they need done',
            'default' => 'required',
        ],
    ];
}

/**
 * The settings, filled in with defaults and range-checked.
 *
 * Everything a screen or the form reads comes from here, so an option
 * row hand-edited to nonsense cannot reach the form. The three spam
 * numbers are clamped to ranges that keep the form usable: a minimum
 * fill time above 30 seconds or an hourly cap of zero would lock out
 * every real homeowner, and someone will eventually type one of those
 * in to "make it stricter".
 */
function paintops_lead_settings(): array {
    $saved = get_option('paintops_lead_settings', []);
    if (!is_array($saved)) {
        $saved = [];
    }

    $fields = [];
    foreach (paintops_lead_builtin_fields() as $key => $cfg) {
        $mode = (string) ($saved['fields'][$key] ?? $cfg['default']);
        if (!array_key_exists($mode, paintops_lead_field_modes())) {
            $mode = $cfg['default'];
        }
        $fields[$key] = $mode;
    }

    return [
        // Master switch. Off means the shortcode renders nothing to a
        // visitor, which is the right behavior for a shop that wants the
        // form down for a season without editing their contact page.
        'enabled'        => !empty($saved['enabled']) ? 1 : 0,

        // Which of the fixed fields to ask for.
        'fields'         => $fields,

        // The owner's own extra questions. See
        // paintops_lead_custom_fields() for the shape of each one.
        'custom_fields'  => paintops_lead_normalize_custom_fields($saved['custom_fields'] ?? []),

        // Default layout when the shortcode does not say. The shortcode
        // attribute wins, because one site can reasonably want the
        // stacked form on a contact page and the side by side one in a
        // footer or a menu panel.
        'layout'         => (($saved['layout'] ?? 'vertical') === 'horizontal') ? 'horizontal' : 'vertical',

        // Shown in place of the form after a successful submission.
        'success_message' => (string) ($saved['success_message'] ?? ''),

        // Where the "you have a new request" email goes. Blank means the
        // business email on the company profile, which is what almost
        // every site will want and means one less thing to fill in.
        'notify_email'   => (string) ($saved['notify_email'] ?? ''),

        // Whether a flagged submission also sends that email. Off by
        // default: the point of flagging is that the painter does not
        // have to look at it right now.
        'notify_spam'    => !empty($saved['notify_spam']) ? 1 : 0,
        // Defaults to 'each' so an install upgrading into this setting
        // keeps the behavior it already had.
        'notify_mode'    => array_key_exists((string) ($saved['notify_mode'] ?? ''), paintops_lead_notify_modes())
            ? (string) $saved['notify_mode']
            : 'each',

        // Seconds a real person needs to fill the form. Anything faster
        // is flagged, not refused. Kept deliberately low: a homeowner
        // pasting a saved address is quick, and the cost of guessing
        // wrong is a real request sitting in the spam list.
        'min_seconds'    => max(0, min(30, (int) ($saved['min_seconds'] ?? 3))),

        // Submissions per internet address per hour before the rest are
        // flagged. Above 1 on purpose: a couple sharing a house, or an
        // office behind one address, are one IP.
        'ip_cap'         => max(1, min(200, (int) ($saved['ip_cap'] ?? 5))),

        // Submissions per email address per day before the rest are
        // flagged. A homeowner who sends a second request the same day
        // because they forgot something is normal.
        'email_cap'      => max(1, min(200, (int) ($saved['email_cap'] ?? 3))),

        // Delete flagged leads after this many days. 0 keeps them
        // forever. A default rather than off, because this is a brand
        // new table with a public write path: a site that gets found by
        // a spam run would otherwise grow without the owner noticing,
        // and nothing that existed before this shipped is touched.
        'spam_days'      => max(0, min(3650, (int) ($saved['spam_days'] ?? 30))),

        // HOW MANY NOTIFICATION EMAILS AN HOUR, SITE-WIDE. The leads
        // themselves are never capped; this is only about mail.
        //
        // Rows in a table are cheap. A painter's outbound mail quota and
        // their sending domain's reputation are not, and that is what
        // actually gets a shared host to suspend an account. Past this
        // number the requests keep arriving and one short note says so;
        // the mail resumes on the next hour. 0 removes the cap.
        //
        // Twenty is far above any real day: a shop that genuinely takes
        // twenty quote requests in one hour has a different problem.
        'notify_cap'     => max(0, min(500, (int) ($saved['notify_cap'] ?? 20))),
        // The ceiling the hourly one cannot give: an hourly pause resets
        // every hour, so a form hit all day still sends cap x 24.
        'notify_day_cap' => max(0, min(2000, (int) ($saved['notify_day_cap'] ?? 60))),

        // CLOUDFLARE TURNSTILE, OFF UNLESS BOTH KEYS ARE FILLED IN.
        //
        // Deliberately not forced on. A painter whose form is quiet should
        // never have to open a Cloudflare account to take a quote request,
        // and most never will. This is the thing to reach for when a site
        // actually starts getting hit, which is why the settings text says
        // so rather than presenting it as a default.
        'turnstile_site'   => trim((string) ($saved['turnstile_site'] ?? '')),
        'turnstile_secret' => trim((string) ($saved['turnstile_secret'] ?? '')),
    ];
}

/**
 * Clean up a saved list of the owner's extra questions.
 *
 * Returns a list of ['label' => string, 'type' => string, 'required' =>
 * 0|1, 'options' => string[]]. A field with no label is dropped: it
 * would render as an input nobody can answer.
 *
 * The KEY a custom answer is stored under is derived from the label
 * (paintops_lead_custom_key()) and not stored, on purpose. It means
 * renaming "Square footage" to "Approximate square footage" starts a new
 * key rather than silently relabeling every answer already collected
 * under the old one.
 */
function paintops_lead_normalize_custom_fields($raw): array {
    if (!is_array($raw)) {
        return [];
    }

    $types = ['text' => 1, 'textarea' => 1, 'select' => 1];
    $out   = [];
    $seen  = [];

    foreach ($raw as $row) {
        if (count($out) >= PAINTOPS_LEAD_MAX_CUSTOM_FIELDS) {
            break;
        }
        if (!is_array($row)) {
            continue;
        }

        $label = trim(sanitize_text_field((string) ($row['label'] ?? '')));
        if ($label === '') {
            continue;
        }
        // Bounded because it is stored with every answer given to it.
        $label = paintops_lead_trim($label, PAINTOPS_LEAD_LABEL_MAX_BYTES);

        $type = (string) ($row['type'] ?? 'text');
        if (!isset($types[$type])) {
            $type = 'text';
        }

        $options = [];
        if ($type === 'select') {
            $src = $row['options'] ?? [];
            if (is_string($src)) {
                $src = preg_split('/\r\n|\r|\n/', $src);
            }
            foreach ((array) $src as $opt) {
                $opt = trim(sanitize_text_field((string) $opt));
                if ($opt !== '' && !in_array($opt, $options, true)) {
                    $options[] = $opt;
                }
                if (count($options) >= 25) {
                    break;
                }
            }
            // A dropdown with nothing in it is a dead control. Fall back
            // to a plain text box rather than render one.
            if (empty($options)) {
                $type = 'text';
            }
        }

        // NO TWO QUESTIONS MAY SHARE A STORAGE KEY. The key is derived
        // from the label and cut to 40 characters, so "How many rooms?"
        // and "How many rooms" reduce to the same one, and so do two
        // labels that only differ after the fortieth character. Left
        // alone, the browser posted one value under that shared key: both
        // questions showed the visitor's single answer, a REQUIRED second
        // question counted as answered because the first one had been, and
        // the painter read the same answer twice as if it had been given
        // twice. The later question is dropped, which is the honest
        // outcome: one working question instead of two broken ones.
        $key = paintops_lead_custom_key($label);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;

        $out[] = [
            'label'    => $label,
            'type'     => $type,
            'required' => !empty($row['required']) ? 1 : 0,
            'options'  => $options,
        ];
    }

    return $out;
}

/**
 * The storage key for one of the owner's extra questions.
 *
 * Derived from the label so nothing has to be migrated when a field is
 * added or removed, and prefixed so a custom answer can never collide
 * with one of the fixed column names when the two are read side by side.
 */
function paintops_lead_custom_key(string $label): string {
    $slug = sanitize_key(str_replace(' ', '_', strtolower(trim($label))));
    if ($slug === '') {
        $slug = substr(md5($label), 0, 12);
    }
    return 'x_' . substr($slug, 0, 40);
}

/**
 * The owner's extra questions, ready to render.
 */
function paintops_lead_custom_fields(): array {
    return paintops_lead_settings()['custom_fields'];
}

/**
 * The mode for one built-in field: 'off', 'optional' or 'required'.
 */
function paintops_lead_field_mode(string $field): string {
    $s = paintops_lead_settings();
    return (string) ($s['fields'][$field] ?? 'off');
}

/**
 * Is the quote request form switched on and licensed?
 *
 * The one question the shortcode, the submit handler and the Leads
 * screen all ask. Pro first, because an expired license should take the
 * public form down rather than keep collecting into a table nobody can
 * open.
 */
function paintops_lead_form_active(): bool {
    if (!function_exists('paintops_is_pro') || !paintops_is_pro()) {
        return false;
    }
    if (!paintops_leads_table_ready()) {
        return false;
    }
    return (bool) paintops_lead_settings()['enabled'];
}

/**
 * Is Turnstile switched on for this site?
 *
 * Both keys or neither. A half-filled pair is a painter mid-setup, and
 * rendering a widget with no secret would fail every visitor.
 */
function paintops_lead_turnstile_on(): bool {
    $s = paintops_lead_settings();
    return ($s['turnstile_site'] !== '' && $s['turnstile_secret'] !== '');
}

/**
 * Take one notification out of this hour's budget. False means the budget
 * is gone and this email must not be sent.
 *
 * A transient counter keyed on the clock hour, so it expires itself and
 * needs no table and no cleanup. Counting MAIL rather than rows is the
 * point: the rows are not what costs anything.
 */
function paintops_lead_notify_budget_spend(): bool {
    $s = paintops_lead_settings();

    $hour_cap = (int) $s['notify_cap'];
    $day_cap  = (int) $s['notify_day_cap'];

    // TWO BUCKETS, AND THE DAY ONE IS THE ONE THAT MATTERS TO A HOST. The
    // hourly bucket resets every hour, so on its own it allows the hourly
    // cap times twenty-four, which on a shared host with a few hundred
    // messages a day is enough to get an account suspended. The hourly one
    // stays because it is what stops a two-minute burst filling an inbox.
    $buckets = [];
    if ($hour_cap > 0) {
        // Two hours, not one: a transient that expires exactly on the hour
        // boundary it is counting would reset a few seconds early under
        // load.
        $buckets[] = ['paintops_lead_mail_' . gmdate('YmdH'), $hour_cap, 2 * HOUR_IN_SECONDS];
    }
    if ($day_cap > 0) {
        $buckets[] = ['paintops_lead_mail_day_' . gmdate('Ymd'), $day_cap, 2 * DAY_IN_SECONDS];
    }

    if (empty($buckets)) {
        return true;
    }

    // CHECKED BEFORE ANY OF THEM IS SPENT. Incrementing as it goes would
    // charge the hourly bucket for a message the daily bucket then
    // refuses, so an hour after a flood the count would still be wrong.
    foreach ($buckets as list($key, $cap, $unused)) {
        if ((int) get_transient($key) >= $cap) {
            return false;
        }
    }

    foreach ($buckets as list($key, $cap, $life)) {
        set_transient($key, ((int) get_transient($key)) + 1, $life);
    }

    return true;
}

/**
 * Send the one "there are more of these waiting" note, once per hour.
 *
 * Without it, hitting the cap looks exactly like the form having stopped
 * working, which is the worst thing a quiet inbox could mean to someone
 * whose livelihood arrives through it.
 */
function paintops_lead_notify_budget_notice(): void {
    // ONE NOTE PER PAUSE, not per hour of it. A day-long pause that kept
    // its hourly guard would send twenty-four notes about not sending
    // emails, which is the problem wearing a disguise.
    $day_cap  = (int) paintops_lead_settings()['notify_day_cap'];
    $paused_for_the_day = ($day_cap > 0
        && (int) get_transient('paintops_lead_mail_day_' . gmdate('Ymd')) >= $day_cap);

    $key = $paused_for_the_day
        ? 'paintops_lead_mail_notice_day_' . gmdate('Ymd')
        : 'paintops_lead_mail_notice_' . gmdate('YmdH');

    if (get_transient($key)) {
        return;
    }
    set_transient($key, 1, $paused_for_the_day ? 2 * DAY_IN_SECONDS : 2 * HOUR_IN_SECONDS);

    $to = paintops_lead_notify_address();
    if ($to === '') {
        return;
    }

    $s       = paintops_lead_settings();
    $hour    = (int) $s['notify_cap'];
    $day     = (int) $s['notify_day_cap'];
    $day_hit = ($day > 0 && (int) get_transient('paintops_lead_mail_day_' . gmdate('Ymd')) >= $day);

    $lines = $day_hit
        ? [
            'More than ' . $day . ' quote requests came in today, so PaintClarity has',
            'paused these notification emails until tomorrow.',
            '',
        ]
        : [
            'More than ' . $hour . ' quote requests came in within the hour, so PaintClarity',
            'has paused these notification emails until the next hour starts.',
            '',
        ];
    $lines = array_merge($lines, [
        'NOTHING HAS BEEN LOST. Every request is on your Leads screen as usual,',
        'including any the junk checks flagged. Only the emails are paused.',
        '',
        'If this was not a real rush of customers, your form is being hit. The',
        'Quote Request Form settings have the junk controls, and switching on',
        'Cloudflare Turnstile there will stop it.',
        '',
        function_exists('paintops_app_url') ? paintops_app_url(['leads' => 1]) : home_url('/'),
    ]);

    wp_mail($to, $day_hit ? 'Quote request emails paused for today' : 'Quote request emails paused for this hour', implode("\n", $lines),
        function_exists('paintops_mail_headers') ? paintops_mail_headers() : []);
}

/**
 * The three ways a painter can be told about a new quote request.
 *
 * 'each' is the default and was the only behavior before this existed, so
 * an install that has never seen this setting keeps working exactly as it
 * did.
 *
 * 'daily' exists for two reasons. Some painters would rather read their
 * requests with their coffee than be pinged through the day, and a great
 * many small business sites are on shared hosting with an outbound mail
 * allowance measured in the hundreds per day. The hourly pause below
 * protects a burst, but it resets every hour, so a form being hit all day
 * could still send hundreds of notes. One summary a day cannot.
 *
 * A summary is only sent on a day that had requests. Nobody needs an email
 * telling them nothing happened.
 */
function paintops_lead_notify_modes(): array {
    return [
        'each'  => 'Email me as each one arrives',
        'daily' => 'Email me once a day, as a summary',
        'off'   => 'Do not email me',
    ];
}

/**
 * The mode in force, always one of the three above.
 */
function paintops_lead_notify_mode(): string {
    $mode = (string) paintops_lead_settings()['notify_mode'];

    return array_key_exists($mode, paintops_lead_notify_modes()) ? $mode : 'each';
}

/**
 * Where the new-request notification goes.
 *
 * Same fallback chain the quote and invoice mailers use, so a site that
 * has filled in its business email anywhere has filled it in here.
 */
function paintops_lead_notify_address(): string {
    $s = paintops_lead_settings();
    $to = trim($s['notify_email']);

    if ($to !== '' && is_email($to)) {
        return $to;
    }

    $profile = function_exists('paintops_company_profile') ? paintops_company_profile() : [];
    $to = trim((string) ($profile['email'] ?? ''));
    if ($to !== '' && is_email($to)) {
        return $to;
    }

    return (string) get_option('admin_email');
}

/* =====================================================================
 * 4. THE RECORD
 * ===================================================================== */

/**
 * A phone number reduced to the digits that identify it.
 *
 * MOVED TO paintops.php AS paintops_phone_digits(). It started here,
 * for the lead form, and then the customer match and the customers table
 * needed the same answer, so it belongs with the shared helpers rather
 * than inside the lead feature. Nothing is left here but this note,
 * because a second implementation is how two things that must agree stop
 * agreeing.
 */

/**
 * The columns a lead row may have, with the $wpdb format for each.
 *
 * One list, used by the insert and by anything that updates. $wpdb
 * matches a format array POSITIONALLY, so building both the data and the
 * format from the same source is the only way to be sure a column and
 * its placeholder cannot drift apart. That drift once wrote a payment
 * plan string into a customer id column in this plugin.
 */
function paintops_lead_column_formats(): array {
    return [
        'status'            => '%s',
        'first_name'        => '%s',
        'last_name'         => '%s',
        'email'             => '%s',
        'phone'             => '%s',
        'phone_digits'      => '%s',
        'address'           => '%s',
        'city'              => '%s',
        'state'             => '%s',
        'zip'               => '%s',
        'category_id'       => '%d',
        'preferred_contact' => '%s',
        'remarks'           => '%s',
        'custom_fields'     => '%s',
        'source'            => '%s',
        'source_url'        => '%s',
        'submitted_ip'      => '%s',
        'spam_reason'       => '%s',
        'customer_id'       => '%d',
        'job_id'            => '%d',
        'handled_by'        => '%d',
        'handled_at'        => '%s',
        'created_at'        => '%s',
        'company_id'        => '%d',
    ];
}

/**
 * Split an array of column => value into the data and format arrays
 * $wpdb wants, in one pass so the two cannot fall out of step.
 *
 * Anything not in paintops_lead_column_formats() is dropped rather than
 * passed through, so a caller cannot write to a column that does not
 * exist and take the whole query down with it.
 *
 * @return array{0: array, 1: array}
 */
function paintops_lead_split_for_wpdb(array $pairs): array {
    $formats = paintops_lead_column_formats();
    $data    = [];
    $fmt     = [];

    foreach ($pairs as $col => $value) {
        if (!isset($formats[$col])) {
            continue;
        }
        $data[$col] = $value;
        $fmt[]      = $formats[$col];
    }

    return [$data, $fmt];
}

/**
 * Encode the owner's extra answers to fit the column WITHOUT ever cutting
 * the JSON.
 *
 * THE BUG THIS REPLACES. The blob used to be encoded and then cut to
 * 20,000 bytes like any other string. JSON cut part way through a string
 * is not JSON, so json_decode returned null and the reader handed back an
 * empty array: the painter saw none of the answers rather than most of
 * them. One long answer to one paragraph question was enough.
 *
 * Each answer is capped where it is read, so reaching the limit here
 * needs six long answers at once and is close to unreachable. It is still
 * handled, because the cost of being wrong is losing all of them: drop
 * whole answers off the end and re-encode until it fits, so whatever is
 * stored always decodes.
 */
function paintops_lead_encode_custom($custom): string {
    if (!is_array($custom)) {
        // Already encoded by a caller, or nothing. Trusted to fit, but
        // not allowed to exceed the column: an unparseable blob reads as
        // no answers either way, and an over-long one would be refused by
        // MySQL in strict mode and lose the entire request.
        $custom = (string) $custom;
        return strlen($custom) <= 20000 ? $custom : '';
    }

    if (empty($custom)) {
        return '';
    }

    $encoded = (string) wp_json_encode($custom);

    while (strlen($encoded) > 20000 && count($custom) > 1) {
        array_pop($custom);
        $encoded = (string) wp_json_encode($custom);
    }

    // One answer, on its own, still too long for the column. Cut the
    // ANSWER, not the encoding, so what is left parses.
    if (strlen($encoded) > 20000) {
        $label  = (string) array_key_first($custom);
        $room   = 20000 - strlen((string) wp_json_encode([$label => ''])) - 16;
        $answer = $room > 0 ? paintops_lead_trim((string) reset($custom), $room) . '...' : '';
        $encoded = $answer === '' ? '' : (string) wp_json_encode([$label => $answer]);
        if (strlen($encoded) > 20000) {
            $encoded = '';
        }
    }

    return $encoded;
}

/**
 * Write one lead. Returns the new id, or 0.
 *
 * TRUSTS NOTHING. Every value here came off a public form, so the
 * caller's job is to have sanitized it and this function's job is to
 * assume the caller forgot. Lengths are cut to what the columns hold
 * (MySQL in strict mode refuses an over-long value and the whole
 * submission would be lost), the status is validated, and the JSON is
 * encoded here rather than accepted as a string.
 *
 * @param array $lead Column values. Anything missing takes its default.
 */
function paintops_lead_insert(array $lead): int {
    global $wpdb;

    if (!paintops_leads_table_ready()) {
        return 0;
    }

    $status = (string) ($lead['status'] ?? 'new');
    if (!paintops_lead_status_valid($status)) {
        $status = 'new';
    }

    $custom = paintops_lead_encode_custom($lead['custom_fields'] ?? []);

    $phone = paintops_lead_trim((string) ($lead['phone'] ?? ''), 30);

    $pairs = [
        'status'            => $status,
        'first_name'        => paintops_lead_trim((string) ($lead['first_name'] ?? ''), 100),
        'last_name'         => paintops_lead_trim((string) ($lead['last_name'] ?? ''), 100),
        'email'             => paintops_lead_trim((string) ($lead['email'] ?? ''), 190),
        'phone'             => $phone,
        'phone_digits'      => paintops_phone_digits($phone),
        'address'           => paintops_lead_trim((string) ($lead['address'] ?? ''), 191),
        'city'              => paintops_lead_trim((string) ($lead['city'] ?? ''), 100),
        'state'             => paintops_lead_trim((string) ($lead['state'] ?? ''), 60),
        'zip'               => paintops_lead_trim((string) ($lead['zip'] ?? ''), 20),
        'category_id'       => max(0, (int) ($lead['category_id'] ?? 0)),
        'preferred_contact' => paintops_lead_trim((string) ($lead['preferred_contact'] ?? ''), 20),
        // TEXT holds 65,535 BYTES, and a multibyte character is several
        // of them. Cut well short of that rather than work out the exact
        // boundary: nobody describes a painting job in 20,000
        // characters, and a submission lost to a strict-mode refusal is
        // worse than a truncated one.
        'remarks'           => paintops_lead_trim((string) ($lead['remarks'] ?? ''), 20000),
        // Already sized by paintops_lead_encode_custom(). Not passed
        // through paintops_lead_trim() again: a byte cut on JSON is
        // exactly the bug that function's caller exists to avoid.
        'custom_fields'     => $custom,
        'source'            => paintops_lead_trim((string) ($lead['source'] ?? 'form'), 40),
        'source_url'        => paintops_lead_trim((string) ($lead['source_url'] ?? ''), 255),
        'submitted_ip'      => paintops_lead_trim((string) ($lead['submitted_ip'] ?? ''), 45),
        'spam_reason'       => paintops_lead_trim((string) ($lead['spam_reason'] ?? ''), 40),
        'customer_id'       => max(0, (int) ($lead['customer_id'] ?? 0)),
        'job_id'            => max(0, (int) ($lead['job_id'] ?? 0)),
        'handled_by'        => max(0, (int) ($lead['handled_by'] ?? 0)),
        'created_at'        => current_time('mysql'),
        'company_id'        => max(1, (int) ($lead['company_id'] ?? 1)),
    ];

    list($data, $fmt) = paintops_lead_split_for_wpdb($pairs);

    $ok = $wpdb->insert(paintops_table('leads'), $data, $fmt);

    // The nav badge memo is now wrong.
    paintops_lead_count_memo('flush');

    return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Cut a string to a byte length the column can hold, without splitting a
 * multibyte character in half.
 *
 * mb_strcut is the right function here and not mb_substr: the column
 * limit is in BYTES, and a form filled out in a language where every
 * character is three of them would pass a character count and still be
 * refused by MySQL.
 */
function paintops_lead_trim(string $value, int $max_bytes): string {
    $value = trim($value);
    if ($value === '' || $max_bytes <= 0) {
        return '';
    }

    if (strlen($value) <= $max_bytes) {
        return $value;
    }

    if (function_exists('mb_strcut')) {
        return trim((string) mb_strcut($value, 0, $max_bytes, 'UTF-8'));
    }

    // No mbstring. Cut, then drop any trailing bytes that are the start
    // of a character the cut removed the rest of, so the value is still
    // valid UTF-8 going into the database.
    $cut = substr($value, 0, $max_bytes);
    while ($cut !== '' && !preg_match('//u', $cut)) {
        $cut = substr($cut, 0, -1);
    }
    return trim($cut);
}

/**
 * One lead row, or null.
 */
function paintops_lead_get(int $id) {
    global $wpdb;

    if ($id <= 0 || !paintops_leads_table_ready()) {
        return null;
    }

    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('leads'), $id));

    return $row ?: null;
}

/**
 * The owner's extra answers on one lead, decoded, as label => answer.
 *
 * Decoded here rather than at every call site, and every value is forced
 * to a string: the JSON came off a public form, so an array or an object
 * nested inside it would otherwise reach a screen that expected text.
 */
function paintops_lead_custom_answers($lead): array {
    $raw = is_object($lead) ? ($lead->custom_fields ?? '') : (string) $lead;
    $raw = trim((string) $raw);
    if ($raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    $out = [];
    foreach ($decoded as $label => $value) {
        if (is_array($value) || is_object($value)) {
            continue;
        }
        $label = trim((string) $label);
        if ($label === '') {
            continue;
        }
        $out[$label] = (string) $value;
    }

    return $out;
}

/**
 * Move one lead to another status.
 *
 * Records WHO did it and WHEN, because "did anyone follow up on this?"
 * is the question the whole feature exists to answer, and because a
 * shop with more than one person in the app needs to know which of them
 * marked a request as spam.
 *
 * $extra may carry customer_id and job_id, which is how converting
 * records what the lead became.
 */
function paintops_lead_set_status(int $id, string $status, array $extra = []): bool {
    global $wpdb;

    if ($id <= 0 || !paintops_leads_table_ready() || !paintops_lead_status_valid($status)) {
        return false;
    }

    $pairs = [
        'status'     => $status,
        'handled_by' => get_current_user_id(),
        'handled_at' => current_time('mysql'),
    ];

    // Only meaningful on a flag. Cleared on any other move, so a lead
    // taken back out of spam does not keep showing why it was in there.
    if ($status === 'spam') {
        $reason = (string) ($extra['spam_reason'] ?? 'manual');
        $pairs['spam_reason'] = array_key_exists($reason, paintops_lead_spam_reasons()) ? $reason : 'manual';
    } else {
        $pairs['spam_reason'] = '';
    }

    if (isset($extra['customer_id'])) {
        $pairs['customer_id'] = max(0, (int) $extra['customer_id']);
    }
    if (isset($extra['job_id'])) {
        $pairs['job_id'] = max(0, (int) $extra['job_id']);
    }

    $table = paintops_table('leads');

    // THE ROW HAS TO STILL BE THERE. $wpdb->update() returns 0 both for a
    // row that did not change and for a row that does not exist, and
    // false !== 0 is true, so this reported success for a lead someone
    // else had just deleted and the screen said "Moved to spam" about
    // nothing. Checked rather than inferred from the return value,
    // because a same-second repeat of the same move legitimately changes
    // no columns.
    if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE id = %d", $table, $id)) !== 1) {
        return false;
    }

    list($data, $fmt) = paintops_lead_split_for_wpdb($pairs);

    $ok = (false !== $wpdb->update($table, $data, ['id' => $id], $fmt, ['%d']));

    // A move in or out of "new" changes the nav badge.
    paintops_lead_count_memo('flush');

    return $ok;
}

/**
 * Delete one lead for good.
 *
 * Only ever called from an explicit action on the Leads screen. Nothing
 * automatic deletes a lead except the flagged-lead retention window,
 * which the owner sets themselves.
 */
function paintops_lead_delete(int $id): bool {
    global $wpdb;

    if ($id <= 0 || !paintops_leads_table_ready()) {
        return false;
    }

    $ok = (bool) $wpdb->delete(paintops_table('leads'), ['id' => $id], ['%d']);

    paintops_lead_count_memo('flush');

    return $ok;
}

/**
 * How many leads are in each status, as status => count.
 *
 * Every status in paintops_lead_statuses() is present in the result even
 * at zero, so a caller can print a count without checking isset first.
 */
function paintops_lead_counts(): array {
    global $wpdb;

    $counts = array_fill_keys(array_keys(paintops_lead_statuses()), 0);

    if (!paintops_leads_table_ready()) {
        return $counts;
    }

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT status, COUNT(*) AS n FROM %i GROUP BY status", paintops_table('leads')));

    foreach ((array) $rows as $row) {
        $status = (string) ($row->status ?? '');
        if (isset($counts[$status])) {
            $counts[$status] = (int) $row->n;
        }
    }

    return $counts;
}

/**
 * How many leads nobody has looked at yet.
 *
 * The number that belongs on a badge. Kept as its own function so the
 * dashboard does not have to pull all four counts to print one.
 */
function paintops_lead_new_count(): int {
    global $wpdb;

    $memo = paintops_lead_count_memo();
    if ($memo !== null) {
        return $memo;
    }

    if (!paintops_leads_table_ready()) {
        return (int) paintops_lead_count_memo('set', 0);
    }

    return (int) paintops_lead_count_memo('set', (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM %i WHERE status = %s", paintops_table('leads'), 'new')));
}

/**
 * Per-request memo for the number above.
 *
 * The three nav renderers each ask for it on every page, which was three
 * identical COUNT(*) queries. It cannot be a plain static inside
 * paintops_lead_new_count(), because the number is allowed to change
 * partway through a request: the sidebar prints before the page body and
 * the bottom sheet prints after it, so a painter who dismisses a request
 * sees the old number at the top of the page and the new one at the
 * bottom. That is the behavior this memo has to preserve, so the writers
 * flush it.
 *
 * $op is 'get', 'set' (with $value) or 'flush'. Returns the memo, or null
 * when there is nothing memoized.
 */
function paintops_lead_count_memo(string $op = 'get', ?int $value = null): ?int {
    static $n = null;

    if ($op === 'flush') {
        $n = null;
    } elseif ($op === 'set') {
        $n = ($value === null) ? null : (int) $value;
    }

    return $n;
}

/* =====================================================================
 * 5. THE SETTINGS SCREEN
 * ===================================================================== */

/**
 * Save handler and renderer for the Quote Request Form section.
 *
 * Self-contained the same way the other premium sections on that page
 * are: it handles its own POST at the top and draws itself below, so
 * adding it to the settings page is one call. Pro only, and it says
 * nothing at all in the free build rather than showing a locked panel.
 */
function paintops_render_lead_settings_section(): void {
    if (!function_exists('paintops_is_pro') || !paintops_is_pro()) {
        return;
    }

    if (isset($_POST['paintops_save_lead_settings'])
        && check_admin_referer('paintops_save_lead_settings_action')
        && current_user_can('manage_options')) {
        paintops_save_lead_settings();
    }

    $s = paintops_lead_settings();

    $meta = $s['enabled'] ? 'On' : 'Off';
    if ($s['enabled']) {
        $new = paintops_lead_new_count();
        if ($new > 0) {
            $meta .= ', ' . (int) $new . ' new';
        }
        if (paintops_lead_turnstile_on()) {
            $meta .= ', Turnstile';
        }
    }

    echo wp_kses(
        '<details class="paintops-settings-section"><summary>Quote Request Form'
        . paintops_settings_summary_right(esc_html($meta))
        . '</summary><div class="paintops-settings-body">',
        paintops_kses_allowed_html(),
        paintops_kses_protocols()
    );

    echo '<p class="description">Put this on your contact page and a visitor asking for a quote becomes a record you can work, instead of an email you have to remember. Paste the shortcode below onto any page or in any widget.</p>';

    echo '<p><code>[paintops_quote_form]</code>'
        . ' &nbsp; <code>[paintops_quote_form layout="horizontal"]</code>'
        . '</p>';
    echo '<p class="description">The second one lays the fields out side by side, for a narrow strip on a contact page or a panel off a menu. Leave the layout off and it stacks, which is what you want in a sidebar or on a phone.</p>';

    echo '<form method="post">';
    paintops_nonce_field('paintops_save_lead_settings_action');

    /* ---- On or off ------------------------------------------------- */
    echo '<h3 style="margin:18px 0 6px;">The form</h3>';
    echo '<p><label><input type="checkbox" name="paintops_lead_enabled" value="1"' . checked($s['enabled'], 1, false) . '> <strong>Accept quote requests</strong></label></p>';
    echo '<p class="description">Turn this off and the form disappears from your site without you having to edit the page it is on. Requests already received are not affected.</p>';

    echo '<p><label><strong>Default layout</strong></label><br>';
    echo '<select name="paintops_lead_layout">';
    foreach (['vertical' => 'Stacked, one field per line', 'horizontal' => 'Side by side'] as $lk => $ll) {
        echo '<option value="' . esc_attr($lk) . '"' . selected($s['layout'], $lk, false) . '>' . esc_html($ll) . '</option>';
    }
    echo '</select></p>';
    echo '<p class="description">A layout typed into the shortcode wins over this.</p>';

    /* ---- Fields ---------------------------------------------------- */
    echo '<h3 style="margin:18px 0 6px;">What to ask for</h3>';
    echo '<p class="description">First and last name are always asked for and always required. Everything else is yours to set. Every field you add is one more thing between a homeowner and getting in touch, so ask for what you need to quote and leave the rest for the phone call.</p>';

    echo '<table class="form-table" role="presentation"><tbody>';
    foreach (paintops_lead_builtin_fields() as $key => $cfg) {
        $name = 'paintops_lead_field_' . $key;
        echo '<tr><th scope="row"><label for="' . esc_attr($name) . '">' . esc_html($cfg['label']) . '</label></th><td>';
        echo '<select id="' . esc_attr($name) . '" name="' . esc_attr($name) . '">';
        foreach (paintops_lead_field_modes() as $mk => $ml) {
            echo '<option value="' . esc_attr($mk) . '"' . selected($s['fields'][$key], $mk, false) . '>' . esc_html($ml) . '</option>';
        }
        echo '</select>';
        echo '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<div class="paintops-settings-info"><strong>Ask for the email address or the phone number, or both.</strong> If you turn both off, the form still takes the request, but you will have a name and a description of the work and no way to answer it. Turning both off is allowed because some shops take requests through a form and answer them at the door, but it is worth being sure that is you.</div>';

    /* ---- Custom fields --------------------------------------------- */
    echo '<h3 style="margin:18px 0 6px;">Your own questions</h3>';
    echo '<p class="description">Up to ' . (int) PAINTOPS_LEAD_MAX_CUSTOM_FIELDS . ' extra questions, asked after the ones above. Leave a label blank to remove that question. Renaming one starts collecting under the new name and leaves the answers you already have under the old one, so rename sparingly.</p>';

    echo '<table class="widefat striped" style="max-width:860px;margin-bottom:10px;"><thead><tr>';
    echo '<th style="width:38%;">Question</th><th style="width:20%;">Answer type</th><th style="width:12%;">Required</th><th>Choices, one per line</th>';
    echo '</tr></thead><tbody>';

    $rows = $s['custom_fields'];
    for ($i = 0; $i < PAINTOPS_LEAD_MAX_CUSTOM_FIELDS; $i++) {
        $row = $rows[$i] ?? ['label' => '', 'type' => 'text', 'required' => 0, 'options' => []];
        echo '<tr>';
        // EVERY ONE OF THESE FOUR IS INDEXED BY ROW, not left as a bare
        // []. A browser does not send an unchecked checkbox at all, so a
        // bare paintops_lead_cf_required[] arrives holding only the
        // checked rows, renumbered from zero, and reading it positionally
        // against the labels would mark the wrong questions required.
        echo '<td><input type="text" name="paintops_lead_cf_label[' . (int) $i . ']" value="' . esc_attr($row['label']) . '" style="width:100%;" placeholder="e.g. Roughly how many rooms?"></td>';
        echo '<td><select name="paintops_lead_cf_type[' . (int) $i . ']">';
        foreach (['text' => 'One line', 'textarea' => 'Paragraph', 'select' => 'Pick one'] as $tk => $tl) {
            echo '<option value="' . esc_attr($tk) . '"' . selected($row['type'], $tk, false) . '>' . esc_html($tl) . '</option>';
        }
        echo '</select></td>';
        echo '<td style="text-align:center;"><input type="checkbox" name="paintops_lead_cf_required[' . (int) $i . ']" value="1"' . checked(!empty($row['required']), true, false) . '></td>';
        echo '<td><textarea name="paintops_lead_cf_options[' . (int) $i . ']" rows="2" style="width:100%;" placeholder="One choice per line">' . esc_textarea(implode("\n", $row['options'])) . '</textarea></td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
    echo '<p class="description">Choices only apply to a Pick one question. A Pick one with no choices is asked as a plain one line question instead.</p>';

    /* ---- Notification ---------------------------------------------- */
    echo '<h3 style="margin:18px 0 6px;">Telling you about it</h3>';
    echo '<table class="form-table" role="presentation"><tbody>';

    echo '<tr><th scope="row">When to email you</th><td>';
    foreach (paintops_lead_notify_modes() as $mk => $mlabel) {
        echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="paintops_lead_notify_mode" value="' . esc_attr($mk) . '"'
            . checked($s['notify_mode'], $mk, false) . '> ' . esc_html($mlabel) . '</label>';
    }
    echo '<p class="description">Every request lands on your Leads screen either way, whichever of these you pick. This is only about the email.</p>';
    echo '<p class="description"><strong>As each one arrives</strong> is the right setting for most painters: calling a homeowner back the same day is most of what wins the job, and they have usually asked two or three other companies as well. <strong>Once a day</strong> suits a shop that would rather read them together, and it is the safer choice if your web host limits how much mail your site can send, because it is one message a day whatever happens. A summary is only sent on a day that had requests.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_notify_email">Send new requests to</label></th><td>';
    echo '<input type="email" id="paintops_lead_notify_email" name="paintops_lead_notify_email" value="' . esc_attr($s['notify_email']) . '" class="regular-text" placeholder="' . esc_attr(paintops_lead_notify_address()) . '">';
    echo '<p class="description">Leave this blank and it goes to your business email address. The shown address is where it goes right now.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Flagged requests</th><td>';
    echo '<label><input type="checkbox" name="paintops_lead_notify_spam" value="1"' . checked($s['notify_spam'], 1, false) . '> Email me about those too</label>';
    echo '<p class="description">Off is the right setting for almost everyone. Flagged requests are kept and you can look through them whenever you want. Turn this on for a week if you suspect the form is flagging real people, then turn it back off.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_success">What they see after sending</label></th><td>';
    echo '<input type="text" id="paintops_lead_success" name="paintops_lead_success" value="' . esc_attr($s['success_message']) . '" style="width:100%;max-width:560px;" placeholder="' . esc_attr(paintops_lead_default_success_message()) . '">';
    echo '<p class="description">Leave blank for the shown wording.</p>';
    echo '</td></tr>';

    echo '</tbody></table>';

    /* ---- Spam ------------------------------------------------------ */
    echo '<h3 style="margin:18px 0 6px;">Junk requests</h3>';
    echo '<div class="paintops-settings-info"><strong>Nothing here throws a request away.</strong> Every check below flags a request and keeps it, so if one of them is ever wrong about a real homeowner, their request is sitting in your Spam list rather than gone. That is why the defaults are gentle. The form also carries a field that is hidden from people and only a robot fills in, which needs no setting.</div>';

    echo '<table class="form-table" role="presentation"><tbody>';

    echo '<tr><th scope="row"><label for="paintops_lead_min_seconds">Flag anything sent within</label></th><td>';
    echo '<input type="number" min="0" max="30" step="1" id="paintops_lead_min_seconds" name="paintops_lead_min_seconds" value="' . esc_attr((string) $s['min_seconds']) . '" class="small-text"> seconds ';
    echo '<span class="description">(0 = do not check)</span>';
    echo '<p class="description">A robot fills a form instantly. A person cannot. Keep this low: someone pasting a saved address is quicker than you think, and there is no benefit to raising it.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_ip_cap">Flag after</label></th><td>';
    echo '<input type="number" min="1" max="200" step="1" id="paintops_lead_ip_cap" name="paintops_lead_ip_cap" value="' . esc_attr((string) $s['ip_cap']) . '" class="small-text"> requests an hour from one internet connection';
    echo '<p class="description">A household, or an office, is one connection, so a couple sending two requests is normal and this is not set to 1.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_email_cap">Flag after</label></th><td>';
    echo '<input type="number" min="1" max="200" step="1" id="paintops_lead_email_cap" name="paintops_lead_email_cap" value="' . esc_attr((string) $s['email_cap']) . '" class="small-text"> requests a day from one email address';
    echo '<p class="description">Someone who forgot to mention the garage and sends a second request is normal. Twenty in an afternoon is not.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_notify_cap">Pause the emails after</label></th><td>';
    echo '<input type="number" min="0" max="500" step="1" id="paintops_lead_notify_cap" name="paintops_lead_notify_cap" value="' . esc_attr((string) $s['notify_cap']) . '" class="small-text"> emails an hour ';
    echo '<span class="description">(0 = never pause)</span>';
    echo '<p class="description">Only the emails pause, never the requests. If your form is ever hit hard, this is what stops your web host\'s mail allowance being spent on it, which is the part that can get an account suspended. You get one short note saying the emails paused and everything is still on your Leads screen, and they start again on the next hour.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_notify_day_cap">And after</label></th><td>';
    echo '<input type="number" min="0" max="2000" step="1" id="paintops_lead_notify_day_cap" name="paintops_lead_notify_day_cap" value="' . esc_attr((string) $s['notify_day_cap']) . '" class="small-text"> emails a day ';
    echo '<span class="description">(0 = no daily limit)</span>';
    echo '<p class="description">The hourly pause above starts over every hour, so on its own it still allows that many emails twenty-four times over. This is the ceiling that does not reset until tomorrow, and it is the one that keeps a bad day from spending your host\'s whole mail allowance. Requests are never paused, only the emails. If you pick the once-a-day summary above, neither of these applies to it.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_spam_days">Delete flagged requests after</label></th><td>';
    echo '<input type="number" min="0" max="3650" step="1" id="paintops_lead_spam_days" name="paintops_lead_spam_days" value="' . esc_attr((string) $s['spam_days']) . '" class="small-text"> days ';
    echo '<span class="description">(0 = keep them until you delete them yourself)</span>';
    echo '<p class="description">Only flagged requests, and only ones this old. Nothing else is ever deleted on its own. Set this to 0 if you would rather look at every one before it goes, and clear the list yourself from the Leads screen.</p>';
    echo '</td></tr>';

    echo '</tbody></table>';

    /* ---- Turnstile ---------------------------------------------------- */
    echo '<h3 style="margin:18px 0 6px;">If the junk gets serious</h3>';
    echo '<div class="paintops-settings-info"><strong>Leave this alone unless you need it.</strong> The checks above handle ordinary junk and ask nothing of your customers. If your form ever starts getting hit properly, Cloudflare Turnstile is the thing that stops it. It is free, most visitors never see anything at all, and unlike the old "pick the traffic lights" boxes it does not make a homeowner prove they are a person before they can ask you for a price.</div>';

    echo '<p class="description">Sign in at <strong>dash.cloudflare.com</strong>, open Turnstile, add your website, and copy the two keys it gives you. Filling in both switches it on. Leaving either blank switches it off.</p>';

    echo '<table class="form-table" role="presentation"><tbody>';
    echo '<tr><th scope="row"><label for="paintops_lead_ts_site">Site key</label></th><td>';
    echo '<input type="text" id="paintops_lead_ts_site" name="paintops_lead_ts_site" value="' . esc_attr($s['turnstile_site']) . '" class="regular-text" autocomplete="off">';
    echo '<p class="description">This one is public. It goes in the page your visitors load.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="paintops_lead_ts_secret">Secret key</label></th><td>';
    echo '<input type="password" id="paintops_lead_ts_secret" name="paintops_lead_ts_secret" value="' . esc_attr($s['turnstile_secret']) . '" class="regular-text" autocomplete="off">';
    echo '<p class="description">Keep this one to yourself. Your site uses it to check each request with Cloudflare and it is never shown to a visitor.</p>';
    echo '</td></tr>';
    echo '</tbody></table>';

    echo '<div class="paintops-settings-info">' . esc_html(paintops_lead_turnstile_on()
        ? 'Turnstile is on. A request that does not pass is flagged and kept in your Spam list, the same as every other check here, so a customer whose browser blocks it is never simply lost. If Cloudflare cannot be reached at all, the request is let through untouched, because that is your site having a problem and not the customer.'
        : 'Turnstile is off. Fill in both keys above to switch it on.')
        . '</div>';

    echo '<p style="margin:0;"><button type="submit" name="paintops_save_lead_settings" value="1" class="button button-primary">Save Quote Request Settings</button></p>';
    echo '</form>';

    echo '</div></details>';
}

/**
 * The default wording a homeowner sees once their request has gone in.
 *
 * Written to answer the only question they have at that moment, which is
 * whether a person is going to get back to them.
 */
function paintops_lead_default_success_message(): string {
    return 'Thank you. Your request has been sent and we will be in touch shortly.';
}

/**
 * Read the settings form and store it.
 *
 * Called only from paintops_render_lead_settings_section(), which has
 * already checked the nonce and the capability. Kept separate so the
 * reading of one long form is not tangled up in the drawing of it.
 */
function paintops_save_lead_settings(): void {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller checked the nonce and the capability before calling this
    $fields = [];
    foreach (paintops_lead_builtin_fields() as $key => $cfg) {
        $raw = isset($_POST['paintops_lead_field_' . $key])
            ? sanitize_key(wp_unslash($_POST['paintops_lead_field_' . $key]))
            : $cfg['default'];
        $fields[$key] = array_key_exists($raw, paintops_lead_field_modes()) ? $raw : $cfg['default'];
    }

    // Each of the four arrays is keyed by the ROW NUMBER the input was
    // rendered with, so a row is read as a row. Read positionally
    // instead and the unchecked checkboxes a browser never sends would
    // shift every remaining Required box up onto the wrong question.
    // Rows are walked by index rather than by iterating one of the
    // arrays, because the checkbox array can be missing its early keys.
    $labels   = (array) ($_POST['paintops_lead_cf_label'] ?? []);
    $types    = (array) ($_POST['paintops_lead_cf_type'] ?? []);
    $options  = (array) ($_POST['paintops_lead_cf_options'] ?? []);
    $required = (array) ($_POST['paintops_lead_cf_required'] ?? []);

    $custom = [];
    for ($i = 0; $i < PAINTOPS_LEAD_MAX_CUSTOM_FIELDS; $i++) {
        $label = sanitize_text_field(wp_unslash((string) ($labels[$i] ?? '')));
        if (trim($label) === '') {
            continue;
        }
        $custom[] = [
            'label'    => $label,
            'type'     => sanitize_key(wp_unslash((string) ($types[$i] ?? 'text'))),
            'required' => !empty($required[$i]) ? 1 : 0,
            'options'  => sanitize_textarea_field(wp_unslash((string) ($options[$i] ?? ''))),
        ];
    }

    // Normalized before the write so the count can be compared: a
    // question dropped for a duplicate storage key would otherwise vanish
    // from the screen with no explanation, and the owner would type it
    // again.
    $custom_clean = paintops_lead_normalize_custom_fields($custom);
    $dropped      = count($custom) - count($custom_clean);

    $success = sanitize_text_field(wp_unslash((string) ($_POST['paintops_lead_success'] ?? '')));
    $notify  = sanitize_email(wp_unslash((string) ($_POST['paintops_lead_notify_email'] ?? '')));

    update_option('paintops_lead_settings', [
        'enabled'         => empty($_POST['paintops_lead_enabled']) ? 0 : 1,
        'fields'          => $fields,
        'custom_fields'   => $custom_clean,
        'layout'          => (sanitize_key(wp_unslash((string) ($_POST['paintops_lead_layout'] ?? 'vertical'))) === 'horizontal') ? 'horizontal' : 'vertical',
        'success_message' => $success,
        'notify_email'    => $notify,
        'notify_spam'     => empty($_POST['paintops_lead_notify_spam']) ? 0 : 1,
        'notify_mode'     => array_key_exists(
            sanitize_key(wp_unslash((string) ($_POST['paintops_lead_notify_mode'] ?? 'each'))),
            paintops_lead_notify_modes()
        ) ? sanitize_key(wp_unslash((string) $_POST['paintops_lead_notify_mode'])) : 'each',
        'min_seconds'     => max(0, min(30, (int) ($_POST['paintops_lead_min_seconds'] ?? 3))),
        'ip_cap'          => max(1, min(200, (int) ($_POST['paintops_lead_ip_cap'] ?? 5))),
        'email_cap'       => max(1, min(200, (int) ($_POST['paintops_lead_email_cap'] ?? 3))),
        'spam_days'       => max(0, min(3650, (int) ($_POST['paintops_lead_spam_days'] ?? 30))),
        'notify_cap'      => max(0, min(500, (int) ($_POST['paintops_lead_notify_cap'] ?? 20))),
        'notify_day_cap'  => max(0, min(2000, (int) ($_POST['paintops_lead_notify_day_cap'] ?? 60))),
        // Keys, not free text: Cloudflare issues them as a fixed alphabet,
        // and sanitize_text_field would happily store a pasted paragraph
        // that then fails every verification with no explanation.
        'turnstile_site'   => preg_replace('/[^A-Za-z0-9_\-]/', '', (string) wp_unslash($_POST['paintops_lead_ts_site'] ?? '')),
        'turnstile_secret' => preg_replace('/[^A-Za-z0-9_\-]/', '', (string) wp_unslash($_POST['paintops_lead_ts_secret'] ?? '')),
    ]);
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    echo '<div class="notice notice-success"><p>Quote request settings saved.</p></div>';

    if ($dropped > 0) {
        echo '<div class="notice notice-warning"><p>'
            . esc_html($dropped === 1
                ? 'One question was not kept, because its wording is too close to another one to store separately. Two questions need to differ in their first few words, not only in punctuation or at the end of a long label.'
                : $dropped . ' questions were not kept, because their wording is too close to another one to store separately. Two questions need to differ in their first few words, not only in punctuation or at the end of a long label.')
            . '</p></div>';
    }
}

/* =====================================================================
 * 6. HOUSEKEEPING
 * ===================================================================== */

/**
 * Daily housekeeping on the leads table. Two jobs.
 *
 * ONE: delete flagged leads past the owner's window. Only ever rows
 * whose status is 'spam'. A lead nobody has screened yet, a converted one
 * and a dismissed one are all records the owner may want, and nothing
 * automatic deletes any of them.
 *
 * TWO: clear the internet address on old requests, on the window the
 * Privacy section sets for visitor IPs generally.
 *
 * Hangs off the privacy retention event that already runs daily rather
 * than scheduling a second one, so there is one housekeeping pass in
 * this plugin and not two that can disagree about whether they ran.
 */
/**
 * How many requests one daily summary lists in full.
 *
 * Beyond this it says how many more there are and stops, because an email
 * nobody scrolls to the end of is not a summary. Every one of them is on
 * the Leads screen either way.
 */
if (!defined('PAINTOPS_LEAD_DIGEST_MAX')) {
    define('PAINTOPS_LEAD_DIGEST_MAX', 25);
}

/**
 * One line per request for the daily summary.
 *
 * Plain text, in the order they arrived, with the things a painter decides
 * from: who, how to reach them, where the house is, and the first words of
 * what they asked for.
 */
function paintops_lead_digest_line($lead): string {
    $name = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    if ($name === '') {
        $name = 'No name given';
    }

    $when = '';
    $ts   = strtotime((string) ($lead->created_at ?? ''));
    if ($ts !== false) {
        $when = date_i18n('D g:ia', $ts);
    }

    $line = '#' . (int) ($lead->id ?? 0) . '  ' . $name;
    if ($when !== '') {
        $line .= '  (' . $when . ')';
    }
    if ((string) ($lead->status ?? '') === 'spam') {
        $line .= '  [flagged as junk]';
    }
    $line .= "\n";

    $reach = [];
    if (!empty($lead->phone)) {
        $reach[] = (string) $lead->phone;
    }
    if (!empty($lead->email)) {
        $reach[] = (string) $lead->email;
    }
    if (!empty($reach)) {
        $line .= '    ' . implode('  |  ', $reach) . "\n";
    }

    $where = function_exists('paintops_lead_address_line') ? paintops_lead_address_line($lead) : '';
    if ($where !== '') {
        $line .= '    ' . $where . "\n";
    }

    $said = trim(wp_strip_all_tags((string) ($lead->remarks ?? '')));
    if ($said !== '') {
        // One line, so the summary stays scannable. The whole thing is on
        // the request's own page.
        $said = trim(preg_replace('/\s+/', ' ', $said));
        $line .= '    ' . wp_trim_words($said, 22, '...') . "\n";
    }

    return $line;
}

/**
 * Send the once-a-day summary of new quote requests.
 *
 * ONLY ON A DAY THAT HAD SOME. A daily email that says nothing came in is
 * an email a painter learns to delete unread, and then misses the one that
 * mattered.
 *
 * Runs off the daily cron event the plugin already schedules, rather than
 * adding a second one, and guards itself to once per site-local day so the
 * hour the event happens to sit at does not matter. WP cron only fires when
 * the site gets a visit anyway, so a precise hour was never available.
 *
 * The window is remembered rather than assumed to be twenty-four hours: a
 * site that gets no traffic for three days sends one summary covering all
 * three, instead of quietly losing two days of requests. It advances ONLY
 * on a summary that was actually accepted for sending, so a mail failure
 * rolls those requests into the next one.
 */
function paintops_lead_digest_run(): void {
    global $wpdb;

    if (paintops_lead_notify_mode() !== 'daily' || !paintops_leads_table_ready()) {
        return;
    }

    // PRO, CHECKED HERE RATHER THAN INHERITED. Every other entry point to
    // this feature runs with a logged-in painter and gates through
    // paintops_leads_can_manage(); this one runs on cron with nobody signed
    // in, so it asks directly. It matters on a site whose Pro plan lapsed:
    // the old requests are still in the table, and a summary of them would
    // keep arriving for a feature the painter no longer has.
    if (function_exists('paintops_is_pro') && !paintops_is_pro()) {
        return;
    }

    // Site-local, because "once a day" means the painter's day.
    $today = current_time('Ymd');
    if ((string) get_option('paintops_lead_digest_day', '') === $today) {
        return;
    }
    update_option('paintops_lead_digest_day', $today, false);

    $s     = paintops_lead_settings();
    $table = paintops_table('leads');

    // THE WINDOW IS AN ID, NOT A TIMESTAMP. created_at is a DATETIME, so it
    // has one second of resolution, and "everything newer than the last one
    // I sent" written as created_at > that value silently drops every
    // request that arrived in the same second as it. Two homeowners in one
    // second is unlikely; a form being hit is not, and losing requests out
    // of the only email a painter reads is the worst way to find out. The
    // id is an AUTO_INCREMENT, so it is exact.
    $after = get_option('paintops_lead_digest_after_id', null);

    if ($after === null) {
        // First summary on this site. Bound it to the last day, so a shop
        // that switches this on after a year does not get a summary of the
        // whole year. Anything older than that is already on their Leads
        // screen and has been for a day.
        $after = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(MAX(id), 0) FROM %i WHERE created_at <= %s",
            $table, paintops_window_start('-24 hours')));
        update_option('paintops_lead_digest_after_id', $after, false);
    }

    $after = (int) $after;

    // Flagged requests follow the same setting the per-request email uses.
    $statuses = empty($s['notify_spam']) ? ['new'] : ['new', 'spam'];
    $holes    = implode(',', array_fill(0, count($statuses), '%s'));

    $rows = (array) $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE id > %d AND status IN ({$holes})
         ORDER BY id ASC LIMIT %d",
        array_merge([$table, $after], $statuses, [PAINTOPS_LEAD_DIGEST_MAX + 1])));

    // Counted separately from the rows above, so "and 40 more" is the real
    // number and not the size of the LIMIT. The high-water mark comes from
    // the same full set for the same reason: it has to clear everything
    // this summary COUNTED, not just the twenty-five it listed, or a flood
    // would be re-announced every day until it drained.
    $tally = $wpdb->get_row($wpdb->prepare(
        "SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS newest FROM %i
         WHERE id > %d AND status IN ({$holes})",
        array_merge([$table, $after], $statuses)));

    $total  = (int) ($tally->n ?? 0);
    $newest = (int) ($tally->newest ?? 0);

    if ($total < 1) {
        // Nothing to say. The window is deliberately NOT advanced, so a
        // quiet Sunday's requests are still in Monday's summary.
        return;
    }

    $to = paintops_lead_notify_address();
    if ($to === '') {
        return;
    }

    $shown = array_slice($rows, 0, PAINTOPS_LEAD_DIGEST_MAX);

    $lines = [
        $total === 1
            ? 'One new quote request came in.'
            : $total . ' new quote requests came in.',
        '',
    ];

    foreach ($shown as $row) {
        $lines[] = paintops_lead_digest_line($row);
    }

    if ($total > count($shown)) {
        $lines[] = 'And ' . ($total - count($shown)) . ' more on your Leads screen.';
        $lines[] = '';
    }

    $lines[] = 'Open them here:';
    $lines[] = function_exists('paintops_app_url') ? paintops_app_url(['leads' => 1]) : home_url('/');

    $subject = ($total === 1)
        ? 'One new quote request'
        : $total . ' new quote requests';

    $sent = wp_mail($to, $subject, implode("\n", $lines),
        function_exists('paintops_mail_headers') ? paintops_mail_headers() : []);

    // The highest id this summary counted, not the table's current highest:
    // a request that arrives while the mail is being built belongs in the
    // next summary, not in neither.
    if ($sent && $newest > 0) {
        update_option('paintops_lead_digest_after_id', $newest, false);
    }
}
add_action('paintops_daily_notifications', 'paintops_lead_digest_run');

function paintops_lead_retention_run(): void {
    global $wpdb;

    if (!paintops_leads_table_ready()) {
        return;
    }

    $table = paintops_table('leads');

    $days = (int) paintops_lead_settings()['spam_days'];
    if ($days > 0) {
        $cutoff = paintops_window_start('-' . $days . ' days');

        $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE status = %s AND created_at < %s",
            $table, 'spam', $cutoff));
    }

    // The internet address a request came from, cleared on the owner's
    // own schedule. The number is the Privacy section's one IP control,
    // shared with quote signing rather than duplicated here, so a shop
    // sets it once. Off by default like its neighbors there.
    //
    // The flood cap is untouched by this: it only ever asks about the
    // last hour, and the shortest window this setting allows is a month.
    if (function_exists('paintops_privacy_settings')) {
        $ip_months = (int) (paintops_privacy_settings()['accept_ip_months'] ?? 0);
        if ($ip_months > 0) {
            $ip_cutoff = paintops_window_start('-' . $ip_months . ' months');

            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET submitted_ip = '' WHERE submitted_ip <> '' AND created_at < %s",
                $table, $ip_cutoff));
        }
    }
}
add_action('paintops_privacy_retention', 'paintops_lead_retention_run');

<?php
/**
 * LEAD TO REQUEST (Pro)
 * =====================================================================
 * The step that makes the quote request form worth having. A homeowner
 * filled in a form; this turns that into a request in the pipeline, with
 * the customer attached, without anybody retyping an address.
 *
 * THE FLOW, AND WHY IT HAS THE SHAPE IT HAS:
 *
 *   Convert to Request
 *     -> no customer looks like this person: straight to the New Request
 *        form, prefilled from the lead. One click, nothing to confirm.
 *     -> one or more customers look like this person: a confirm screen
 *        first. "Is this the same person?" with what we matched on and
 *        what differs, then Use this customer, or add a new one.
 *
 * Mike's brief asked for exactly that confirm step, and the reason it is
 * only shown when there IS something to confirm is that a screen which
 * always says "nothing matched, press continue" is a screen people stop
 * reading, and then it is there on the day it matters.
 *
 * NOTHING IS WRITTEN UNTIL THE REQUEST IS SAVED. The confirm screen is
 * links, not a form: choosing a customer only decides which URL the
 * painter lands on. The lead is marked converted at the other end, from
 * the job save, once there is a real job to point at. A painter who
 * starts a conversion and changes their mind has changed nothing.
 *
 * THE JOB ADDRESS IS THE ONE THE HOMEOWNER JUST GAVE, even when an
 * existing customer is attached. A customer's stored address is their
 * default, not a fact about this job; a repeat customer asking about a
 * rental they own is a normal thing to happen and the work is at the
 * address in the request. The confirm screen says so out loud when the
 * two differ, so it is never a surprise. Where the lead gave no address,
 * the customer's own fills in behind it.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =====================================================================
 * 1. FINDING THE PERSON
 * ===================================================================== */

/**
 * How many candidates to offer.
 *
 * A confirm screen listing fifteen people is not a confirmation, it is a
 * second search. If a number this common comes up, the painter is better
 * served by the Customers page.
 */
if (!defined('PAINTOPS_LEAD_MAX_MATCHES')) {
    define('PAINTOPS_LEAD_MAX_MATCHES', 5);
}

/**
 * Customers who look like the person behind this lead.
 *
 * TWO WAYS IN, AND ONLY TWO. The email, exactly. And the phone, compared
 * on its DIGITS through paintops_phone_digits(), which is what makes
 * "941-555-1234" and "(941) 555-1234" the same number.
 *
 * NOT ON NAME, and not on address, deliberately. Two Smiths on one
 * street is a real thing and a painter who is shown the wrong Smith and
 * presses a confirm button has just attached a job to someone else's
 * record. A match offered here has to be one the painter can check in a
 * glance, and an email address or a phone number is; "the name is also
 * Smith" is not.
 *
 * Each candidate carries WHY it matched, because "is this the same
 * person" is a different question when the answer rests on a shared
 * household phone than when it rests on their email address.
 *
 * @return array<int, array{customer: object, match_on: string}>
 */
function paintops_lead_find_customer_matches($lead): array {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '' || !$lead) {
        return [];
    }

    $found = [];
    $why   = [];

    $email = trim((string) ($lead->email ?? ''));
    if ($email !== '' && is_email($email)) {
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE email = %s ORDER BY id ASC LIMIT %d",
            $table, $email, PAINTOPS_LEAD_MAX_MATCHES));

        foreach ($rows as $row) {
            $found[(int) $row->id] = $row;
            $why[(int) $row->id]   = 'email';
        }
    }

    $digits = trim((string) ($lead->phone_digits ?? ''));
    if ($digits === '' && function_exists('paintops_phone_digits')) {
        // A lead written before phone_digits existed, or by something
        // other than the form. Work it out now rather than miss the match.
        $digits = paintops_phone_digits((string) ($lead->phone ?? ''));
    }

    if ($digits !== '' && function_exists('paintops_customers_have_phone_digits') && paintops_customers_have_phone_digits()) {
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE phone_digits = %s AND phone_digits <> '' ORDER BY id ASC LIMIT %d",
            $table, $digits, PAINTOPS_LEAD_MAX_MATCHES));

        foreach ($rows as $row) {
            $id = (int) $row->id;
            if (isset($found[$id])) {
                // Matched both ways. Worth saying: it is the strongest
                // answer the painter can get from this screen.
                $why[$id] = 'both';
                continue;
            }
            $found[$id] = $row;
            $why[$id]   = 'phone';
        }
    }

    $out = [];
    foreach ($found as $id => $row) {
        $out[] = ['customer' => $row, 'match_on' => $why[$id]];
        if (count($out) >= PAINTOPS_LEAD_MAX_MATCHES) {
            break;
        }
    }

    return $out;
}

/**
 * What matched, in words a painter can weigh.
 *
 * The phone wording carries its own caveat on purpose. A shared house or
 * office line matching is not the same level of evidence as an email
 * address matching, and the difference is the whole reason there is a
 * confirm step rather than an automatic link.
 */
function paintops_lead_match_reason(string $match_on): string {
    switch ($match_on) {
        case 'both':
            return 'Same email address and same phone number.';
        case 'phone':
            return 'Same phone number. Worth a look: a household or an office can share a line.';
        default:
            return 'Same email address.';
    }
}

/**
 * Where the Convert to Request action should go for this lead.
 *
 * The confirm screen when there is something to confirm, and straight to
 * the prefilled New Request form when there is not.
 */
/**
 * Per-request memo of which requests match a customer.
 *
 * Keyed by lead id, value true or false. Passing a map merges it in;
 * every call returns the whole map. A static inside
 * paintops_lead_has_customer_match() would do the same job but could not
 * be filled from the batch primer below, which is the whole point.
 */
function paintops_lead_match_memo(?array $set = null): array {
    static $map = [];

    if (is_array($set)) {
        // The new answers win, which matters when a row was asked about
        // one at a time before the page primed the rest.
        $map = $set + $map;
    }

    return $map;
}

/**
 * Work out, for a whole page of requests at once, which of them match a
 * customer the painter already has.
 *
 * WHY THIS EXISTS. paintops_lead_convert_url() needs one bit of
 * information per row: is there a match, so should the Actions menu point
 * at the confirm screen or straight at the new request form. It used to
 * get that bit by calling paintops_lead_find_customer_matches() per row,
 * which is two SELECT * queries each. A hundred requests on the Leads
 * page came to 207 queries, and 200 of them were to decide the target of
 * a link inside a menu that is closed until someone opens it.
 *
 * This asks the same two questions once for the page, and asks for the
 * matched VALUES rather than the customer rows, because a yes or no is
 * all the caller wants. A hundred rows now cost two queries. The
 * per-row function is untouched and is still what the confirm screen
 * uses, because that screen needs the customers themselves.
 *
 * Converted requests are skipped: nothing offers to convert them again,
 * so their answer is never read.
 */
function paintops_lead_prime_customer_matches(array $leads): void {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '' || empty($leads)) {
        return;
    }

    $emails = [];
    $digits = [];

    foreach ($leads as $lead) {
        $id = (int) ($lead->id ?? 0);
        if ($id <= 0) {
            continue;
        }
        if ((int) ($lead->job_id ?? 0) > 0) {
            continue;
        }

        $email = trim((string) ($lead->email ?? ''));
        if ($email !== '' && is_email($email)) {
            $emails[$id] = $email;
        }

        // Same fallback as the per-row matcher: a request written before
        // this column existed still has its phone.
        $d = trim((string) ($lead->phone_digits ?? ''));
        if ($d === '' && function_exists('paintops_phone_digits')) {
            $d = paintops_phone_digits((string) ($lead->phone ?? ''));
        }
        if ($d !== '') {
            $digits[$id] = $d;
        }
    }

    if (empty($emails) && empty($digits)) {
        return;
    }

    $have_email  = [];
    $have_digits = [];

    if (!empty($emails)) {
        $vals  = array_values(array_unique($emails));
        $holes = implode(',', array_fill(0, count($vals), '%s'));
        $rows  = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT email FROM %i WHERE email IN ({$holes})",
            array_merge([$table], $vals)));
        foreach ($rows as $row) {
            // Lower cased on both sides so the memo agrees with the
            // per-row matcher, whose comparison MySQL does under a
            // case-insensitive collation.
            $have_email[strtolower((string) $row)] = true;
        }
    }

    if (!empty($digits)
        && function_exists('paintops_customers_have_phone_digits')
        && paintops_customers_have_phone_digits()) {
        $vals  = array_values(array_unique($digits));
        $holes = implode(',', array_fill(0, count($vals), '%s'));
        $rows  = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT phone_digits FROM %i WHERE phone_digits <> '' AND phone_digits IN ({$holes})",
            array_merge([$table], $vals)));
        foreach ($rows as $row) {
            $have_digits[(string) $row] = true;
        }
    }

    $map = [];
    foreach ($leads as $lead) {
        $id = (int) ($lead->id ?? 0);
        if ($id <= 0 || (int) ($lead->job_id ?? 0) > 0) {
            continue;
        }

        $hit = (isset($emails[$id]) && isset($have_email[strtolower($emails[$id])]))
            || (isset($digits[$id]) && isset($have_digits[$digits[$id]]));

        $map[$id] = $hit;
    }

    paintops_lead_match_memo($map);
}

/**
 * Is there a customer this request might be? Yes or no, cheaply.
 *
 * Reads the page memo when the primer has run, and falls back to the
 * full per-row lookup when it has not, so a caller outside a list still
 * gets the right answer.
 */
function paintops_lead_has_customer_match($lead): bool {
    $id   = (int) ($lead->id ?? 0);
    $memo = paintops_lead_match_memo();

    if ($id > 0 && array_key_exists($id, $memo)) {
        return (bool) $memo[$id];
    }

    $answer = !empty(paintops_lead_find_customer_matches($lead));

    if ($id > 0) {
        paintops_lead_match_memo([$id => $answer]);
    }

    return $answer;
}

function paintops_lead_convert_url($lead): string {
    $id = (int) ($lead->id ?? 0);
    if ($id <= 0) {
        return paintops_admin_url(['leads' => 1]);
    }

    // Deliberately the yes/no form, not the full matcher: a row only needs
    // to know WHICH screen to point at. See
    // paintops_lead_prime_customer_matches().
    if (!paintops_lead_has_customer_match($lead)) {
        return paintops_admin_url(['newJob' => 1, 'fromLead' => $id]);
    }

    return paintops_admin_url(['leads' => 1, 'leadId' => $id, 'convert' => 1]);
}

/* =====================================================================
 * 2. THE CONFIRM SCREEN
 * ===================================================================== */

/**
 * One customer's address on a line, for comparing against the lead's.
 */
function paintops_lead_customer_address_line($customer): string {
    $parts = array_filter([
        trim((string) ($customer->service_address ?? '')),
        trim((string) ($customer->service_city ?? '')),
        trim(trim((string) ($customer->service_state ?? '')) . ' ' . trim((string) ($customer->service_zip ?? ''))),
    ], static function ($p) {
        return $p !== '';
    });

    return implode(', ', $parts);
}

/**
 * "Is this the same person?"
 */
function paintops_render_lead_convert(int $lead_id): string {
    if (!paintops_leads_can_manage()) {
        return paintops_render_leads_unavailable();
    }

    paintops_leads_styles();

    $lead = paintops_lead_get($lead_id);
    if (!$lead) {
        return '<div class="cs-financial-box"><p style="margin:0 0 10px;">That quote request is not here. It may have been deleted.</p>'
            . '<p style="margin:0;"><a href="' . esc_url(paintops_admin_url(['leads' => 1])) . '">Back to quote requests</a></p></div>';
    }

    // Already converted. Say where it went rather than let someone make a
    // second job out of the same request without noticing.
    // Same test as paintops_lead_mark_converted(): job_id, not status.
    if ((int) ($lead->job_id ?? 0) > 0) {
        $job_id = (int) ($lead->job_id ?? 0);
        $out  = '<div class="paintops-notice is-warning"><p><strong>This request has already been converted.</strong>';
        if ($job_id > 0) {
            $out .= ' It became <a href="' . esc_url(paintops_admin_url(['viewEid' => $job_id])) . '">request #' . (int) $job_id . '</a>.';
        }
        $out .= ' Converting it again would create a second request for the same job.</p></div>';
        $out .= '<p class="po-lead-more"><a href="' . esc_url(paintops_admin_url(['leads' => 1, 'leadId' => $lead_id])) . '">Back to the request</a></p>';
        return $out;
    }

    $matches = paintops_lead_find_customer_matches($lead);

    // Nothing to confirm. Reachable by a typed URL or a stale link, and
    // the right answer is to get on with it rather than show an empty
    // question.
    if (empty($matches)) {
        return '<div class="cs-financial-box"><p style="margin:0 0 10px;">No existing customer matches this request, so there is nothing to confirm.</p>'
            . '<p style="margin:0;"><a class="paintops-btn paintops-btn-primary" href="'
            . esc_url(paintops_admin_url(['newJob' => 1, 'fromLead' => $lead_id]))
            . '">Continue to the new request</a></p></div>';
    }

    $lead_name    = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    $lead_address = function_exists('paintops_lead_address_line') ? paintops_lead_address_line($lead) : '';

    $html  = '<div class="po-lead-convert cs-financial-box">';
    $html .= '<h2 class="po-lead-detail-name">Is this the same person?</h2>';
    $html .= '<p class="po-lead-convert-intro">'
        . esc_html($lead_name !== '' ? $lead_name : 'This request')
        . ' matches a customer you already have. Attaching the request to the right record keeps their history in one place. If it is not them, add them as a new customer instead.</p>';

    /* ---- What the homeowner sent ------------------------------------ */
    $html .= '<div class="po-lead-convert-card is-lead">';
    $html .= '<div class="po-lead-convert-card-head">The request</div>';
    $html .= paintops_lead_convert_facts([
        'Name'     => $lead_name,
        'Email'    => (string) ($lead->email ?? ''),
        'Phone'    => (string) ($lead->phone ?? ''),
        'Property' => $lead_address,
    ]);
    $html .= '</div>';

    /* ---- Who it might be --------------------------------------------- */
    foreach ($matches as $m) {
        $c       = $m['customer'];
        $cid     = (int) $c->id;
        $c_name  = trim((string) ($c->first_name ?? '') . ' ' . (string) ($c->last_name ?? ''));
        $c_addr  = paintops_lead_customer_address_line($c);

        $html .= '<div class="po-lead-convert-card">';
        $html .= '<div class="po-lead-convert-card-head">Customer #' . $cid . '</div>';
        $html .= '<p class="po-lead-convert-why">' . esc_html(paintops_lead_match_reason($m['match_on'])) . '</p>';
        $html .= paintops_lead_convert_facts([
            'Name'     => $c_name,
            'Email'    => (string) ($c->email ?? ''),
            'Phone'    => (string) ($c->phone ?? ''),
            'On file'  => $c_addr,
        ]);

        // The address the work is at, when it is not the one on file.
        // Said here rather than discovered on the job form, because a
        // painter who attaches a customer and then sees an address they
        // do not recognize will assume the plugin got it wrong.
        if ($lead_address !== '' && $c_addr !== '' && strcasecmp($lead_address, $c_addr) !== 0) {
            $html .= '<p class="po-lead-convert-note"><strong>The addresses are different.</strong> The request will use the address they just gave, '
                . esc_html($lead_address) . ', because that is where the work is. Their record keeps the address on file.</p>';
        }

        $html .= '<p class="po-lead-convert-go"><a class="paintops-btn paintops-btn-primary" href="'
            . esc_url(paintops_admin_url(['newJob' => 1, 'fromLead' => $lead_id, 'customerId' => $cid]))
            . '">Yes, this is them</a></p>';
        $html .= '</div>';
    }

    /* ---- Or not ------------------------------------------------------- */
    $html .= '<div class="po-lead-convert-foot">';
    $html .= '<a class="paintops-btn paintops-btn-secondary" href="'
        . esc_url(paintops_admin_url(['newJob' => 1, 'fromLead' => $lead_id, 'newCustomer' => 1]))
        . '">No, add them as a new customer</a>';
    $html .= ' <a class="po-lead-convert-cancel" href="' . esc_url(paintops_admin_url(['leads' => 1, 'leadId' => $lead_id])) . '">Cancel</a>';
    $html .= '</div>';

    $html .= '<p class="po-lead-more">Nothing is saved until you create the request, so you can back out of this at any point.</p>';
    $html .= '</div>';

    return $html;
}

/**
 * A small facts list for one side of the comparison.
 *
 * Blank values are printed as a dash rather than dropped, because on a
 * screen whose whole job is comparing two records side by side, a
 * missing row reads as "the same" and an empty one reads as "nothing
 * here", and only the second is true.
 */
function paintops_lead_convert_facts(array $pairs): string {
    $html = '<dl class="po-lead-facts">';

    foreach ($pairs as $label => $value) {
        $value = trim((string) $value);
        $html .= '<dt>' . esc_html((string) $label) . '</dt><dd>'
            . ($value !== '' ? esc_html($value) : '<span class="po-lead-none">Not given</span>')
            . '</dd>';
    }

    return $html . '</dl>';
}

/* =====================================================================
 * 3. FILLING IN THE REQUEST FORM
 * ===================================================================== */

/**
 * The values the New Request form should start with, from one lead.
 *
 * Returns only what the lead actually has, keyed by the job form's own
 * field names, so the caller can merge it over whatever it already had
 * without a special case per field. A key that is absent means the lead
 * said nothing about it, which is different from saying nothing.
 *
 * @return array<string, mixed>
 */
function paintops_lead_job_prefill(int $lead_id): array {
    $lead = paintops_lead_get($lead_id);

    if (!$lead || !paintops_leads_can_manage()) {
        return [];
    }

    $out = [];

    $map = [
        'first_name' => 'custFirst',
        'last_name'  => 'custLast',
        'email'      => 'custEmail',
        'phone'      => 'custPhone',
        'address'    => 'custServiceAddress',
        'city'       => 'custServiceCity',
        'state'      => 'custServiceState',
        'zip'        => 'custServiceZip',
    ];

    foreach ($map as $from => $to) {
        $value = trim((string) ($lead->$from ?? ''));
        if ($value !== '') {
            $out[$to] = $value;
        }
    }

    // Only a category the shop still has. A lead is kept for years and a
    // category can be deleted in between.
    $cat = (int) ($lead->category_id ?? 0);
    if ($cat > 0 && function_exists('paintops_job_categories')) {
        $cats = paintops_job_categories();
        if (isset($cats[$cat])) {
            $out['jobCat'] = $cat;
        }
    }

    $desc = paintops_lead_job_description($lead);
    if ($desc !== '') {
        $out['jobDesc'] = $desc;
    }

    return $out;
}

/**
 * The description of work, built from what the homeowner actually wrote.
 *
 * Their words first and unchanged, then the owner's own questions and the
 * answers, then a line saying where it came from and when. THE PAINTER
 * WILL REWRITE THIS before it goes on a quote, and that is the point: it
 * is the raw material, and the worst thing it could do is quietly drop a
 * detail the customer bothered to type.
 */
function paintops_lead_job_description($lead): string {
    $parts = [];

    $said = trim((string) ($lead->remarks ?? ''));
    if ($said !== '') {
        $parts[] = $said;
    }

    if (function_exists('paintops_lead_custom_answers')) {
        $lines = [];
        foreach (paintops_lead_custom_answers($lead) as $question => $answer) {
            $lines[] = trim((string) $question) . ' ' . trim((string) $answer);
        }
        if (!empty($lines)) {
            $parts[] = implode("\n", $lines);
        }
    }

    if (!empty($lead->preferred_contact) && function_exists('paintops_lead_contact_choices')) {
        $choices = paintops_lead_contact_choices();
        $pref    = (string) ($choices[$lead->preferred_contact] ?? '');
        if ($pref !== '') {
            $parts[] = 'Prefers to be reached by: ' . $pref;
        }
    }

    $when = function_exists('paintops_lead_local_time')
        ? paintops_lead_local_time((string) ($lead->created_at ?? ''))
        : '';
    $parts[] = 'From a quote request on your website' . ($when !== '' ? ', ' . $when : '') . '.';

    return trim(implode("\n\n", $parts));
}

/* =====================================================================
 * 4. CLOSING THE LOOP
 * ===================================================================== */

/**
 * Mark a lead converted, and record what it became.
 *
 * Called from the job save once there is a real job id, which is the only
 * moment this is true. Everything before it is a painter looking at a
 * form they might still abandon.
 *
 * REFUSES TO CONVERT THE SAME LEAD TWICE. A painter who uses the browser
 * back button after saving, changes a field and saves again gets a second
 * job, which is their business, but the lead keeps pointing at the first
 * one rather than silently re-pointing at the newest. The request became
 * that job; it did not become this one as well.
 *
 * Returns true only when this call is what converted it.
 */
function paintops_lead_mark_converted(int $lead_id, int $job_id, int $customer_id = 0): bool {
    if ($lead_id <= 0 || $job_id <= 0 || !paintops_leads_can_manage()) {
        return false;
    }

    $lead = paintops_lead_get($lead_id);
    if (!$lead) {
        return false;
    }

    // ON job_id ALONE, NOT ON THE STATUS. The status half of this guard was
    // clearable in two clicks: a converted lead was still offered "Mark as
    // spam", and from the spam list "Not spam, put it back" sent it to
    // 'new' with job_id untouched. It came back in the New tab, on the Jobs
    // page, in the nav badge, with the Convert action offered again and no
    // sign anywhere that it had already become a job. Converting again made
    // a second request for the same work and orphaned the first.
    //
    // A lead that points at a job HAS been converted, whatever its status
    // says, and that is the only fact this needs to read.
    if ((int) ($lead->job_id ?? 0) > 0) {
        return false;
    }

    return paintops_lead_set_status($lead_id, 'converted', [
        'job_id'      => $job_id,
        'customer_id' => $customer_id,
    ]);
}

/**
 * The line the job save banner adds when the request came from a lead.
 *
 * Says what happened to the lead as well as what happened to the job,
 * because the painter's next question after "did it save" is "is that
 * request off my list now".
 */
function paintops_lead_converted_banner(int $lead_id): string {
    $lead = paintops_lead_get($lead_id);

    if (!$lead) {
        return '';
    }

    $who = trim((string) ($lead->first_name ?? '') . ' ' . (string) ($lead->last_name ?? ''));
    $who = ($who !== '') ? $who : 'The quote request';

    return ' ' . esc_html($who) . '\'s quote request is now marked converted.';
}

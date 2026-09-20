<?php
/**
 * COMMUNICATIONS LOG (route ?jobComms=<job>)
 * =====================================================================
 * Every way this business talked to this customer about this job, in one
 * place, with an honest mark on each row saying how much it is worth.
 *
 * WHY (Mike 2026-09-17): "There are confirmed system messages, such as
 * send an email from the platform. There are also unconfirmed ways of
 * communicating: copy and paste into an email, SMS, and phone. All are
 * good ways to communicate, but no way to verify."
 *
 * WHAT WAS ALREADY HERE, because this is a front door on an existing
 * room rather than a new building. cs_comm_log and
 * paintops_log_communication() have been recording platform sends since
 * July, and nine places write to it. It surfaced in exactly one spot: a
 * collapsed drawer near the bottom of the job view that renders NOTHING
 * when empty, so on most jobs it was invisible. Hence "I don't remember
 * exactly, but it seems that there was some form of message logging, and
 * if it exists, I cannot find it." It existed. It had no door.
 *
 * THE THREE LEVELS OF CONFIDENCE are the point of the page, see
 * paintops_comm_confidence():
 *
 *   Sent by PaintClarity   the platform composed it and handed it to
 *                          wp_mail. SENT, note, not delivered and not
 *                          read; nothing here can know either.
 *   Link opened            a tel:/sms:/mailto: link was tapped. What
 *                          happened next is genuinely unknowable.
 *   Recorded by hand       a person says it happened.
 *
 * Before this the first two rendered as identical rows, which quietly
 * overstated the second. A log that cannot tell you how much a line is
 * worth is worse than no log, because it invites you to rely on it.
 *
 * WHO CAN DO WHAT (Mike's call):
 *   Staff            add, read the whole history, correct or remove
 *                    their own hand-written entries.
 *   Assigned worker  ADD ONLY. A painter who takes a call in the
 *                    driveway is often the only person who knows it
 *                    happened, so they can record it. They do not get
 *                    the history back, which keeps the existing rule
 *                    that customer-contact history is office
 *                    information and not field information.
 *
 * PLATFORM ROWS ARE IMMUTABLE. Not editable, not deletable, by anybody.
 * If a confirmed send could be rewritten afterwards then no row in the
 * table would mean anything and "confirmed" would be a label rather than
 * a fact. Hand-written rows can be corrected, and a corrected row says
 * so, with who and when.
 *
 * FREE, like the log it reads. Knowing who you spoke to is the core
 * loop, not a reporting feature.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.

/**
 * Can this person record a contact on this job?
 *
 * Staff anywhere; a worker only on a job they are actually on. The
 * per-job check is the same paintops_user_can_view_job() every other
 * worker-reachable route uses, so a worker cannot log against someone
 * else's job by editing the URL.
 */
function paintops_can_log_communication(int $job_id): bool {
    if (function_exists('paintops_user_can_manage') && paintops_user_can_manage()) {
        return true;
    }
    return $job_id > 0
        && function_exists('paintops_user_can_view_job')
        && paintops_user_can_view_job($job_id);
}

/** Reading the history is staff only. See the file header. */
function paintops_can_read_communications(): bool {
    return function_exists('paintops_user_can_manage') && paintops_user_can_manage();
}

/**
 * Add / edit / delete, on template_redirect priority 1.
 *
 * NOT inside the shortcode, and this is not a style preference. The app
 * canvas renders on template_redirect priority 5 and has already sent
 * output by the time any shortcode runs, so wp_safe_redirect() in there
 * cannot set a header and produces a truncated page with a "Cannot
 * modify header information" warning. That trap has now bitten this
 * project twice (the Complete pill, the Job Pulse date editor), and
 * unlike a date stamp, ADDING A LOG ENTRY IS NOT IDEMPOTENT: without
 * the redirect, one refresh would silently record the same phone call a
 * second time. Same shape as paintops_handle_complete_toggle().
 */
function paintops_handle_communication_post(): void {
    if (is_admin() || !function_exists('paintops_is_app_page_request') || !paintops_is_app_page_request()) {
        return;
    }
    $job_id = isset($_GET['jobComms']) ? (int) $_GET['jobComms'] : 0;
    if ($job_id <= 0) {
        return;
    }

    $back = function (string $notice) use ($job_id) {
        wp_safe_redirect(paintops_admin_url(['jobComms' => $job_id, 'commNotice' => $notice]));
        exit;
    };

    // ---- ADD
    if (!empty($_POST['paintops_add_comm'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_comm_nonce'] ?? ''))), 'paintops_add_comm_' . $job_id)) {
            return;
        }
        if (!paintops_can_log_communication($job_id)) {
            return;
        }
        $new_id = paintops_log_manual_communication([
            'job_id'      => $job_id,
            'comm_type'   => (string) wp_unslash($_POST['comm_type'] ?? ''),
            'direction'   => (string) wp_unslash($_POST['comm_direction'] ?? 'out'),
            'recipient'   => (string) wp_unslash($_POST['comm_with'] ?? ''),
            'subject'     => (string) wp_unslash($_POST['comm_subject'] ?? ''),
            'note'        => (string) wp_unslash($_POST['comm_note'] ?? ''),
            'occurred_at' => (string) wp_unslash($_POST['comm_when'] ?? ''),
        ]);
        $back($new_id > 0 ? 'added' : 'addfail');
    }

    // ---- EDIT and DELETE are staff only, and refuse platform rows in
    // the model layer as well as here. Two locks on the same door,
    // because this one matters.
    $edit_id = (int) ($_POST['paintops_comm_id'] ?? 0);
    if ($edit_id > 0 && (!empty($_POST['paintops_save_comm']) || !empty($_POST['paintops_delete_comm']))) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['paintops_comm_nonce'] ?? ''))), 'paintops_edit_comm_' . $edit_id)) {
            return;
        }
        if (!paintops_can_read_communications()) {
            return;
        }
        $row = paintops_get_communication($edit_id);
        // The row must belong to the job in the URL. Without this, a
        // valid nonce for one entry plus another job's id in the address
        // bar would edit a record the page is not even showing.
        if (!$row || (int) $row->job_id !== $job_id || (string) ($row->entry_source ?? 'system') !== 'manual') {
            $back('locked');
        }
        if (!empty($_POST['paintops_delete_comm'])) {
            $back(paintops_delete_manual_communication($edit_id) ? 'deleted' : 'locked');
        }
        $ok = paintops_update_manual_communication($edit_id, [
            'comm_type'   => (string) wp_unslash($_POST['comm_type'] ?? ''),
            'direction'   => (string) wp_unslash($_POST['comm_direction'] ?? 'out'),
            'recipient'   => (string) wp_unslash($_POST['comm_with'] ?? ''),
            'subject'     => (string) wp_unslash($_POST['comm_subject'] ?? ''),
            'note'        => (string) wp_unslash($_POST['comm_note'] ?? ''),
            'occurred_at' => (string) wp_unslash($_POST['comm_when'] ?? ''),
        ]);
        $back($ok ? 'saved' : 'locked');
    }
}
add_action('template_redirect', 'paintops_handle_communication_post', 1);

/** Notice text for the ?commNotice= the redirect above lands on. */
function paintops_comm_notice_html(): string {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the result of an action that verified its own nonce before redirecting here
    $key = isset($_GET['commNotice']) ? sanitize_key(wp_unslash($_GET['commNotice'])) : '';
    $map = [
        'added'   => ['is-success', 'Contact recorded.'],
        'saved'   => ['is-success', 'Entry updated.'],
        'deleted' => ['is-success', 'Entry removed.'],
        'addfail' => ['is-error',   'That entry could not be saved. Pick how you made contact and try again.'],
        'locked'  => ['is-error',   'That entry cannot be changed. Anything PaintClarity sent itself is a permanent record.'],
    ];
    if (!isset($map[$key])) {
        return '';
    }
    return '<div class="paintops-notice ' . esc_attr($map[$key][0]) . '" style="margin:0 0 14px;">' . esc_html($map[$key][1]) . '</div>';
}

/** Who wrote a row, as a name. */
function paintops_comm_actor(int $user_id): string {
    if ($user_id <= 0) {
        return 'the system';
    }
    if (function_exists('paintops_worker_display_label')) {
        $label = trim((string) paintops_worker_display_label($user_id));
        if ($label !== '') {
            return $label;
        }
    }
    $u = get_userdata($user_id);
    return $u ? (string) $u->display_name : ('User #' . $user_id);
}

/**
 * "Reach the customer": the outbound half of this page (Mike 2026-09-20).
 *
 * The page could tell you everything that had already happened and give you
 * a form to write down what you did next, but it had no way to actually DO
 * the next thing. You read that a quote had gone quiet and then left to find
 * the customer's number somewhere else.
 *
 * NOTHING HERE IS NEW MACHINERY. Every action is one that already exists
 * somewhere else in the app, brought to the place you are standing:
 *
 *   Call / Text / Email   the tel:, sms: and mailto: links the Job View
 *                         actions and the Not Won drawer already use,
 *                         carrying the same data-po-comm attributes, so a
 *                         tap logs itself into the History below through the
 *                         app-wide listener in app-nav.js. Tap Text, send
 *                         the message, come back, and the contact is already
 *                         written down.
 *   Email <Quote>         ?estimates=1&csaction=send&getEstId=<id>, the
 *                         same route the quote view's "Email Quote" uses.
 *   Send Follow-Up Email  ?followupCompose=<job>, the same route the alerts
 *                         card and the quote view use, behind the SAME gate
 *                         they apply: an estimate exists, it is not
 *                         accepted, it is at least a day old, and there is
 *                         an email address to send to.
 *   Text Follow-Up        the follow-up template rendered into an sms: body,
 *                         the same construction as the alerts card.
 *
 * The gates are copied deliberately rather than loosened. An action that
 * appears here but is refused where it lands is worse than one that is not
 * offered, and a second, kinder copy of a rule is how the two drift apart.
 */
function paintops_render_comm_reachout(object $row): string {
    $job_id = (int) $row->id;
    $phone  = preg_replace('/[^0-9+]/', '', (string) ($row->custPhone ?? ''));
    $email  = trim((string) ($row->custEmail ?? ''));

    // esc_attr(), not esc_url(), on the tel:/sms:/mailto: hrefs below:
    // esc_url()'s protocol allow-list has no "sms:", so it silently empties
    // a Text link, and the codebase already escapes this family of links
    // with esc_attr() (job-view.php, job-pipeline.php). Ordinary app routes
    // further down use esc_url() as usual. Every URL here is built by this
    // function from the record's own fields, never from raw request input,
    // and kses is handed paintops_kses_protocols(), which adds "sms" to
    // WordPress's list so the link survives the filter at the call site.
    $dat = function (string $kind, string $to) use ($job_id) {
        return ' data-po-comm="' . esc_attr($kind) . '" data-po-job="' . $job_id
             . '" data-po-recipient="' . esc_attr($to) . '" data-po-src="Message History"';
    };

    $links = [];
    if ($phone !== '') {
        $links[] = '<a class="po-reach-act" href="' . esc_attr('tel:' . $phone) . '"' . $dat('call', $phone) . '>Call</a>';
        $links[] = '<a class="po-reach-act" href="' . esc_attr('sms:' . $phone) . '"' . $dat('text', $phone) . '>Text</a>';
    }
    if ($email !== '') {
        $links[] = '<a class="po-reach-act" href="' . esc_attr('mailto:' . $email) . '"' . $dat('email', $email) . '>Email</a>';
    }

    // ---- the composed sends, each behind the gate its own route applies ----
    $sends   = [];
    $est     = function_exists('paintops_get_latest_estimate_for_job') ? paintops_get_latest_estimate_for_job($job_id) : null;
    $docWord = function_exists('paintops_quote_doc_word')
        ? paintops_quote_doc_word((int) ($row->isBid ?? 0), (string) ($row->quote_label ?? 'quote'))
        : 'Quote';

    if ($est && $email !== '') {
        $sends[] = '<a class="po-reach-act" href="' . esc_url(paintops_admin_url(['estimates' => 1, 'csaction' => 'send', 'getEstId' => (int) $est->estID])) . '">Email ' . esc_html($docWord) . '</a>';
    }

    // The follow-up gate, matching dashboard-alerts.php and the quote view:
    // a quote that is not accepted and has had at least a day to be read.
    // Following up the same afternoon you sent it is not a follow-up.
    $followup_ok = $est
        && empty($est->accepted)
        && !empty($est->createdOn)
        && strtotime((string) $est->createdOn) <= strtotime('-1 day', (int) current_time('timestamp'));

    if ($followup_ok && $email !== '') {
        $sends[] = '<a class="po-reach-act" href="' . esc_url(paintops_admin_url(['followupCompose' => $job_id])) . '">Send Follow-Up Email</a>';
    }
    if ($followup_ok && $phone !== ''
        && function_exists('paintops_followup_template')
        && function_exists('paintops_render_followup_placeholders')) {
        $tpl  = paintops_followup_template();
        $body = paintops_render_followup_placeholders((string) $tpl['sms_body'], $row, $est);
        $sends[] = '<a class="po-reach-act" href="' . esc_attr('sms:' . $phone . '?&body=' . rawurlencode($body)) . '"' . $dat('text', $phone) . '>Text Follow-Up</a>';
    }

    if (empty($links) && empty($sends)) {
        // No phone and no email: say so, and say where to fix it, rather
        // than rendering an empty strip that looks like a loading failure.
        return '<div class="cs-financial-box po-reach" style="margin:0 0 18px;">'
             . '<div class="po-reach-lab">Reach the customer</div>'
             . '<p class="po-comm-hint" style="margin:0;">No phone number or email address on this record yet. '
             . '<a href="' . esc_url(paintops_admin_url(['editEid' => $job_id])) . '">Add contact info</a> and these turn on.</p>'
             . '</div>';
    }

    $out  = '<div class="cs-financial-box po-reach" style="margin:0 0 18px;">';
    $out .= '<div class="po-reach-lab">Reach the customer</div>';
    $out .= '<div class="po-reach-row">' . implode('', $links) . implode('', $sends) . '</div>';
    $out .= '<p class="po-comm-hint" style="margin:8px 0 0;">Call, Text and Email open your own phone or mail app and log themselves below. The rest are composed by PaintClarity.</p>';
    $out .= '</div>';
    return $out;
}

/**
 * The page.
 *
 * Two audiences on one route: staff get the history plus the form, an
 * assigned worker gets the form and a line explaining why there is no
 * list. Splitting them into two routes would have meant two permission
 * surfaces to keep in step, which is how one of them eventually drifts.
 */
function paintops_render_job_communications(int $job_id): void {
    global $wpdb;

    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table('jobs'), $job_id));
    if (!$row) {
        echo '<p>That job could not be found.</p>';
        return;
    }
    if (!paintops_can_log_communication($job_id)) {
        echo '<p>You do not have permission to view this job\'s communications.</p>';
        return;
    }

    $can_read = paintops_can_read_communications();
    $cust     = trim(((string) $row->custFirst) . ' ' . ((string) $row->custLast));
    $types    = paintops_comm_manual_types();

    echo wp_kses(paintops_screen_title('Message History'), paintops_kses_allowed_html(), paintops_kses_protocols());
    if (function_exists('paintops_render_job_actions_bar')) {
        echo wp_kses(paintops_render_job_actions_bar($row, 'comms'), paintops_kses_allowed_html(), paintops_kses_protocols());
    }
    echo wp_kses(paintops_comm_notice_html(), paintops_kses_allowed_html(), paintops_kses_protocols());

    // Prefill "who with" from the customer's own details, so the common
    // case is one dropdown and a note.
    $default_with = '';
    if (!empty($row->custPhone)) { $default_with = (string) $row->custPhone; }
    elseif (!empty($row->custEmail)) { $default_with = (string) $row->custEmail; }

    // ---------------------------------------------------------------
    // Reach the customer
    // ---------------------------------------------------------------
    echo wp_kses(paintops_render_comm_reachout($row), paintops_kses_allowed_html(), paintops_kses_protocols());

    // ---------------------------------------------------------------
    // Record a contact
    // ---------------------------------------------------------------
    // FOLDED (Mike 2026-09-20). This form is six fields and it was the
    // first thing on the page, above the history, so the common errand,
    // reading what has already happened, started with a scroll past a form
    // nobody had asked for yet.
    //
    // It re-opens on ONE notice: addfail, where the entry did not save and
    // the person has to put it back in. After a SUCCESSFUL save the form
    // stays shut on purpose, because what they want to see then is the row
    // they just created, sitting in the History below.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: whether to leave the form open after a redirect
    $retry = (isset($_GET['commNotice']) && sanitize_key(wp_unslash($_GET['commNotice'])) === 'addfail');
    echo '<details class="po-comm-acc"' . ($retry ? ' open' : '') . '>';
    echo '<summary class="po-comm-accsum">Record a contact</summary>';
    echo '<div class="cs-financial-box" style="margin:0 0 18px;">';
    echo '<p class="po-comm-hint">For anything that happened outside PaintClarity: a call from your own phone, a text thread, an email you pasted into your mail app, a conversation on site. Saved as your own account of it, never as something the app confirmed.</p>';
    echo '<form method="post" class="po-comm-form">';
    paintops_nonce_field('paintops_add_comm_' . $job_id, 'paintops_comm_nonce');
    echo '<div class="po-comm-grid">';

    echo '<label class="po-comm-field"><span>How</span><select name="comm_type">';
    foreach ($types as $tk => $tl) {
        echo '<option value="' . esc_attr($tk) . '">' . esc_html($tl) . '</option>';
    }
    echo '</select></label>';

    echo '<label class="po-comm-field"><span>Which way</span><select name="comm_direction">'
        . '<option value="out">We contacted them</option>'
        . '<option value="in">They contacted us</option>'
        . '</select></label>';

    echo '<label class="po-comm-field"><span>When</span><input type="datetime-local" name="comm_when" value="' . esc_attr(date('Y-m-d\TH:i', (int) current_time('timestamp'))) . '"></label>';

    echo '<label class="po-comm-field"><span>Number or address</span><input type="text" name="comm_with" value="' . esc_attr($default_with) . '" placeholder="' . esc_attr($cust !== '' ? $cust : 'Customer') . '"></label>';

    echo '<label class="po-comm-field po-comm-field--wide"><span>What it was about</span><input type="text" name="comm_subject" placeholder="e.g. Confirmed the bedroom color"></label>';

    echo '<label class="po-comm-field po-comm-field--wide"><span>Notes</span><textarea name="comm_note" rows="3" placeholder="What was said, and anything agreed."></textarea></label>';

    echo '</div>';
    echo '<div class="po-comm-actions"><button type="submit" name="paintops_add_comm" value="1" class="paintops-btn paintops-btn-primary">Record it</button></div>';
    echo '</form>';
    echo '</div>';
    echo '</details>';

    if (!$can_read) {
        echo '<div class="cs-financial-box"><p style="margin:0;color:var(--po-text-muted,#667581);font-size:13px;">Anything you record here goes straight to the office. The full contact history for this customer is kept on the office side rather than in the field.</p></div>';
        return;
    }

    // ---------------------------------------------------------------
    // The history
    // ---------------------------------------------------------------
    $comms = paintops_get_job_communications($job_id, 0);

    echo '<div class="cs-financial-box">';
    echo '<h3 style="margin:0 0 4px;">History' . ($comms ? ' <span style="font-weight:400;color:var(--po-text-muted,#667581);font-size:14px;">(' . count($comms) . ')</span>' : '') . '</h3>';

    if (!$comms) {
        echo '<p style="margin:6px 0 0;color:var(--po-text-muted,#667581);font-size:13px;">Nothing logged for this job yet. Quotes, invoices, payment reminders and review requests sent from PaintClarity land here on their own; everything else goes in with the form above.</p></div>';
        return;
    }

    echo '<p style="margin:0 0 14px;color:var(--po-text-muted,#667581);font-size:13px;">Newest first, by when the contact happened. <strong>Sent by PaintClarity</strong> means this app composed it and handed it to your mail server: sent, not necessarily delivered and certainly not read, because nothing here can know either. Everything else is an account of what someone did, not proof of it.</p>';

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which row to open for editing
    $editing = isset($_GET['commEdit']) ? (int) $_GET['commEdit'] : 0;

    foreach ($comms as $c) {
        $conf     = paintops_comm_confidence($c);
        $when     = strtotime((string) ($c->occurred_at ?: $c->sent_at));
        $is_in    = ((string) ($c->direction ?? 'out') === 'in');
        $manual   = ((string) ($c->entry_source ?? 'system') === 'manual');
        echo '<div class="po-comm-row">';
        echo '<div class="po-comm-head">';
        echo '<strong>' . esc_html(paintops_comm_type_label((string) $c->comm_type)) . '</strong>';
        echo '<span class="po-comm-dir">' . esc_html($is_in ? 'from the customer' : 'to the customer') . '</span>';
        echo '<span class="po-comm-chip is-' . esc_attr($conf['key']) . '">' . esc_html($conf['label']) . '</span>';
        echo '<span class="po-comm-when">' . esc_html($when ? date('M j, Y g:i a', $when) : '') . '</span>';
        echo '</div>';

        if (trim((string) $c->recipient) !== '') {
            echo '<div class="po-comm-line">' . esc_html($is_in ? 'From ' : 'To ') . esc_html((string) $c->recipient) . '</div>';
        }
        if (trim((string) $c->subject) !== '') {
            echo '<div class="po-comm-line">' . esc_html((string) $c->subject) . '</div>';
        }
        if (trim((string) ($c->note ?? '')) !== '') {
            echo '<div class="po-comm-note">' . esc_html((string) $c->note) . '</div>';
        }

        $by = '';
        if ($manual) {
            $by = 'Recorded by ' . paintops_comm_actor((int) $c->sent_by);
            if (!empty($c->edited_at)) {
                // No name when edited_by is 0. That only happens if an
                // edit ever runs outside a logged-in request, and naming
                // "the system" there would be the one thing this page
                // must never say about a hand-written row.
                $by .= ', edited ' . date('M j, Y', (int) strtotime((string) $c->edited_at));
                if ((int) $c->edited_by > 0) {
                    $by .= ' by ' . paintops_comm_actor((int) $c->edited_by);
                }
            }
        } elseif ((int) $c->sent_by > 0) {
            $by = 'Sent by ' . paintops_comm_actor((int) $c->sent_by);
        }
        if ($by !== '') {
            echo '<div class="po-comm-by">' . esc_html($by) . '</div>';
        }

        if ($manual && $editing !== (int) $c->id) {
            echo '<div class="po-comm-by"><a href="' . esc_url(paintops_admin_url(['jobComms' => $job_id, 'commEdit' => (int) $c->id])) . '">Correct this entry</a></div>';
        }

        if ($manual && $editing === (int) $c->id) {
            echo '<form method="post" class="po-comm-form po-comm-edit">';
            paintops_nonce_field('paintops_edit_comm_' . (int) $c->id, 'paintops_comm_nonce');
            echo '<input type="hidden" name="paintops_comm_id" value="' . (int) $c->id . '">';
            echo '<div class="po-comm-grid">';
            echo '<label class="po-comm-field"><span>How</span><select name="comm_type">';
            foreach ($types as $tk => $tl) {
                echo '<option value="' . esc_attr($tk) . '"' . selected((string) $c->comm_type, $tk, false) . '>' . esc_html($tl) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="po-comm-field"><span>Which way</span><select name="comm_direction">'
                . '<option value="out"' . selected($is_in, false, false) . '>We contacted them</option>'
                . '<option value="in"' . selected($is_in, true, false) . '>They contacted us</option>'
                . '</select></label>';
            echo '<label class="po-comm-field"><span>When</span><input type="datetime-local" name="comm_when" value="' . esc_attr($when ? date('Y-m-d\TH:i', $when) : '') . '"></label>';
            echo '<label class="po-comm-field"><span>Number or address</span><input type="text" name="comm_with" value="' . esc_attr((string) $c->recipient) . '"></label>';
            echo '<label class="po-comm-field po-comm-field--wide"><span>What it was about</span><input type="text" name="comm_subject" value="' . esc_attr((string) $c->subject) . '"></label>';
            echo '<label class="po-comm-field po-comm-field--wide"><span>Notes</span><textarea name="comm_note" rows="3">' . esc_textarea((string) ($c->note ?? '')) . '</textarea></label>';
            echo '</div>';
            echo '<div class="po-comm-actions">';
            echo '<button type="submit" name="paintops_save_comm" value="1" class="paintops-btn paintops-btn-primary">Save correction</button>';
            echo '<a href="' . esc_url(paintops_admin_url(['jobComms' => $job_id])) . '">Cancel</a>';
            echo '<button type="submit" name="paintops_delete_comm" value="1" class="paintops-btn" style="margin-left:auto;" onclick="return confirm(\'Remove this entry from the log? This cannot be undone.\');">Remove entry</button>';
            echo '</div>';
            echo '</form>';
        }

        echo '</div>';
    }

    echo '</div>';
}

/**
 * The Communication section on the Jobs page (Mike 2026-09-19).
 *
 * Two halves:
 *  1. START A CONTACT. One select of everything you might reasonably
 *     contact someone about, open jobs and pending quotes together, and a
 *     button that opens that record's Message History, which is where the
 *     record-a-contact form already lives. The quote rows also offer "Mark
 *     declined", which is the contractor-side version of the decline a
 *     customer can already make from their own quote link.
 *  2. LAST CONTACT PER JOB. The most recent logged communication on each
 *     open record, newest first, with the same confidence wording the
 *     Message History page uses.
 *
 * Cost: two queries. The last-contact list picks MAX(id) per job rather
 * than the greatest occurred_at, so it is "the most recently ENTERED
 * record", which is deterministic and needs no self-join. The difference
 * only shows if someone back-dates a call they log today, and in that case
 * the row still displays its own real date.
 */
function paintops_render_jobs_comms_section(): string {
    global $wpdb;
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return '';
    }

    $jobs_t = paintops_table('jobs');
    $comm_t = paintops_table('comm_log');

    // Everything still live: open jobs and open quotes, newest first. The
    // join brings back each record's LATEST estimate and whether it was
    // accepted, which is what decides if "Mark quote declined" applies to it
    // (Mike 2026-09-20). Same MAX()-then-rejoin shape as the last-contact
    // query below, and the same "newest estimate wins" rule
    // paintops_get_latest_estimate_for_job() uses, so a re-quoted record is
    // judged on the quote that is actually out.
    $est_t   = paintops_table('estimates');
    $targets = $wpdb->get_results($wpdb->prepare(
        "SELECT j.id, j.jobTitle, j.custFirst, j.custLast, j.jobType,
                e.estID AS estID, e.accepted AS estAccepted
           FROM %i j
           LEFT JOIN (SELECT jobID, MAX(estID) AS mid FROM %i GROUP BY jobID) le
                  ON le.jobID = j.id
           LEFT JOIN %i e ON e.estID = le.mid
          WHERE j.completed = 0 AND COALESCE(j.not_won, 0) = 0
          ORDER BY j.id DESC
          LIMIT 200", $jobs_t, $est_t, $est_t)) ?: [];

    // Last logged contact per live record.
    $recent = $wpdb->get_results($wpdb->prepare(
        "SELECT c.job_id, c.comm_type, c.direction, c.entry_source, c.sent_at, c.occurred_at,
                j.jobTitle, j.custFirst, j.custLast, j.jobType
           FROM %i c
           INNER JOIN (SELECT job_id, MAX(id) AS mid FROM %i GROUP BY job_id) last
                   ON last.mid = c.id
           INNER JOIN %i j ON j.id = c.job_id
          WHERE j.completed = 0 AND COALESCE(j.not_won, 0) = 0
          ORDER BY COALESCE(c.occurred_at, c.sent_at) DESC
          LIMIT 8", $comm_t, $comm_t, $jobs_t)) ?: [];

    if (empty($targets) && empty($recent)) {
        return '';
    }

    $notice = get_transient('po_comm_notice_' . get_current_user_id());
    if ($notice) {
        delete_transient('po_comm_notice_' . get_current_user_id());
    }
    // An array from paintops_comms_set_notice(); a bare string can only be a
    // leftover from the previous build's format, so it reads as a success.
    $n_text = '';
    $n_tone = 'success';
    if (is_array($notice)) {
        $n_text = (string) ($notice['text'] ?? '');
        $n_tone = ((string) ($notice['tone'] ?? 'success') === 'error') ? 'error' : 'success';
    } elseif (is_string($notice)) {
        $n_text = $notice;
    }
    $notice = ($n_text !== '');

    // FOLDED, like Quotes Out and Needs Your Attention above it (Mike
    // 2026-09-20). It opens for one reason only: a notice from a contact
    // just started or a quote just declined, so the confirmation is not
    // hidden behind a closed summary. There is deliberately no "something
    // is wrong" auto-open rule the way Quotes Out has one; a contact log is
    // reference, not an alert, and a section that opens itself every load
    // is not an accordion.
    $c_meta = empty($recent)
        ? 'nothing logged yet'
        : (count($recent) === 1 ? 'last contact, 1 job' : 'last contact, ' . count($recent) . ' jobs');
    $html  = '<details class="po-jrows-acc"' . ($notice ? ' open' : '') . '>';
    $html .= '<summary class="po-jrows-accsum"><span class="po-jrows-label">Communication</span>'
           . '<span class="po-jrows-meta">' . esc_html($c_meta) . '</span></summary>';
    $html .= '<div class="po-jrows-card po-comms-sec">';

    if ($notice) {
        $html .= '<div class="paintops-notice is-' . esc_attr($n_tone) . '" style="margin:12px 16px 0;">' . esc_html($n_text) . '</div>';
    }

    // ---- start a contact ----
    $html .= '<form method="post" class="po-comms-start">';
    $html .= paintops_nonce_field('paintops_comms_start_action', 'paintops_comms_start_nonce', true, false);
    $html .= '<label for="poCommsPick">Start a contact</label>';
    $html .= '<select id="poCommsPick" name="po_comms_job">';
    $html .= '<option value="">Choose a job or pending quote</option>';
    // Sorted into the two groups in PHP rather than opened and closed as the
    // result set goes by. A single pass has to close the group it is in
    // before opening the next one, and the version of this that tracked
    // that with two booleans left an optgroup unclosed; browsers repair it
    // silently, which is exactly why it survived a look at the screen.
    // Jobs read first because that is what an owner is most often logging
    // against.
    $po_g_jobs   = [];
    $po_g_quotes = [];
    foreach ($targets as $t) {
        $who = trim((string) $t->custFirst . ' ' . (string) $t->custLast);
        $lab = '#' . (int) $t->id . ' ' . (trim((string) $t->jobTitle) !== '' ? (string) $t->jobTitle : 'Job')
             . ($who !== '' ? ', ' . $who : '');
        if ((int) $t->jobType === 1) {
            // Declinable means there is something to decline: a request with
            // a quote on it that the customer has not accepted. A request
            // nobody has priced yet has no quote to decline, and an accepted
            // one is a won deal, not a live offer.
            $declinable = (!empty($t->estID) && empty($t->estAccepted)) ? '1' : '0';
            $po_g_quotes[] = '<option value="' . (int) $t->id . '" data-po-quote="1" data-po-declinable="' . $declinable . '">' . esc_html($lab) . '</option>';
        } else {
            $po_g_jobs[] = '<option value="' . (int) $t->id . '" data-po-quote="0" data-po-declinable="0">' . esc_html($lab) . '</option>';
        }
    }
    if (!empty($po_g_jobs)) {
        $html .= '<optgroup label="Jobs">' . implode('', $po_g_jobs) . '</optgroup>';
    }
    if (!empty($po_g_quotes)) {
        $html .= '<optgroup label="Pending quotes">' . implode('', $po_g_quotes) . '</optgroup>';
    }
    $html .= '</select>';
    $html .= '<button type="submit" name="po_comms_open" value="1" class="paintops-btn paintops-btn-primary">Open messages</button>';
    // The decline is a real write, so it is confirmed and it posts. It is
    // HIDDEN and DISABLED until the picker lands on a record that actually
    // has an unaccepted quote (Mike 2026-09-20). Starting hidden is the
    // fail-safe direction: with JavaScript off it simply never appears, and
    // the handler below re-checks the same condition anyway, so the button
    // is a convenience and never the thing standing between a stray click
    // and a write.
    $html .= '<button type="submit" name="po_comms_decline" value="1" class="paintops-btn paintops-btn-secondary po-comms-decline" hidden disabled'
        . ' onclick="return confirm(\'Mark this quote declined? It moves out of Quotes Out and into Not Won, where Back to Request can bring it back.\');">Mark quote declined</button>';
    $html .= '</form>';

    // ---- last contact per job ----
    if (!empty($recent)) {
        $html .= paintops_jobs_rows_header('When', 'How we know', 'Record', false);
        foreach ($recent as $r) {
            $conf  = function_exists('paintops_comm_confidence') ? paintops_comm_confidence($r) : ['label' => '', 'key' => ''];
            $label = function_exists('paintops_comm_type_label') ? paintops_comm_type_label((string) $r->comm_type) : (string) $r->comm_type;
            $stamp = (string) ($r->occurred_at ?: $r->sent_at);
            $when  = $stamp !== '' ? paintops_comms_when_text($stamp) : '';
            $who   = trim((string) $r->custFirst . ' ' . (string) $r->custLast);
            $dot   = ($conf['key'] === 'confirmed') ? 'po-dot-green' : (($conf['key'] === 'opened') ? 'po-dot-blue' : 'po-dot-gray');
            $html .= '<div class="po-jrow">';
            $html .= '<div class="po-jrow-status"><span class="po-dot ' . esc_attr($dot) . '"></span>' . esc_html($label) . '</div>';
            $html .= '<div class="po-jrow-cell po-jrow-labeled po-jrow-when"><span class="po-jrow-clabel">When</span><span>' . esc_html($when) . '</span></div>';
            $html .= '<div class="po-jrow-main"><a class="po-jrow-title" href="' . esc_url(paintops_admin_url(['jobComms' => (int) $r->job_id])) . '">#' . (int) $r->job_id . ' &middot; ' . esc_html(trim((string) $r->jobTitle) !== '' ? (string) $r->jobTitle : 'Job') . '</a><span class="po-jrow-sub">' . esc_html($who) . '</span></div>';
            $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">Record</span><span>' . esc_html((int) $r->jobType === 1 ? 'Quote' : 'Job') . '</span></div>';
            $html .= '<div class="po-jrow-cell po-jrow-labeled"><span class="po-jrow-clabel">How we know</span><span>' . esc_html((string) $conf['label']) . '</span></div>';
            $html .= '<div class="po-jrow-actions"><a href="' . esc_url(paintops_admin_url(['jobComms' => (int) $r->job_id])) . '">History</a></div>';
            $html .= '</div>';
        }
    } else {
        $html .= '<div class="po-jrow po-jrow-empty">Nothing logged yet. Pick a job above and record a call, text or visit.</div>';
    }

    $html .= '</div></details>';

    // Through the scripts API rather than a <script> in the returned string:
    // this output is run through wp_kses() by its caller, and the allow-list
    // has no script element, so an inline tag here would be silently dropped.
    paintops_comms_decline_toggle_script();

    return $html;
}

/**
 * The one-shot notice the Communication section shows after a POST.
 *
 * Carries its TONE as well as its words. Four of the five things this
 * section can say are refusals, and they were all rendering in the green
 * success box, which told the person the opposite of what the sentence
 * said. Stored as an array; a bare string left over from a previous
 * request is still read as a success, so an in-flight transient from the
 * older build does not render as an empty box.
 */
function paintops_comms_set_notice(string $text, string $tone = 'success'): void {
    set_transient('po_comm_notice_' . get_current_user_id(), ['tone' => $tone, 'text' => $text], 60);
}

/**
 * Show "Mark quote declined" only while the picker is on a record that has
 * an unaccepted quote. Printed once per page, whatever calls it.
 *
 * It listens on the FORM rather than the select so it survives the select
 * being replaced, and it runs once on load so a browser that restored a
 * previous selection (back button, bfcache) does not leave the button in
 * the wrong state.
 */
function paintops_comms_decline_toggle_script(): void {
    static $done = false;
    if ($done || !function_exists('paintops_add_inline_script')) {
        return;
    }
    $done = true;
    paintops_add_inline_script(
        '(function(){' .
        'function sync(form){' .
          'var sel=form.querySelector("#poCommsPick");' .
          'var btn=form.querySelector(".po-comms-decline");' .
          'if(!sel||!btn){return;}' .
          'var opt=sel.options[sel.selectedIndex];' .
          'var ok=!!(opt&&opt.getAttribute("data-po-declinable")==="1");' .
          'btn.hidden=!ok;btn.disabled=!ok;' .
        '}' .
        'function init(){' .
          'var forms=document.querySelectorAll("form.po-comms-start");' .
          'for(var i=0;i<forms.length;i++){' .
            '(function(f){sync(f);f.addEventListener("change",function(e){' .
              'if(e.target&&e.target.id==="poCommsPick"){sync(f);}' .
            '});})(forms[i]);' .
          '}' .
        '}' .
        'if(document.readyState==="loading"){' .
          'document.addEventListener("DOMContentLoaded",init);' .
        '}else{init();}' .
        '})();'
    );
}

/** "Today 9:12 am", "Yesterday", or a short date. Site timezone and format. */
function paintops_comms_when_text(string $stamp): string {
    $ts = strtotime($stamp);
    if (!$ts) {
        return '';
    }
    $today = function_exists('paintops_today_local') ? paintops_today_local() : current_time('Y-m-d');
    $d     = wp_date('Y-m-d', $ts);
    $tfmt  = (string) get_option('time_format');
    $tfmt  = $tfmt !== '' ? $tfmt : 'g:i a';
    if ($d === $today) {
        return 'Today ' . wp_date($tfmt, $ts);
    }
    if ($d === wp_date('Y-m-d', strtotime($today . ' -1 day'))) {
        return 'Yesterday';
    }
    return wp_date('M j', $ts);
}

/**
 * The Communication section's two POSTs: open a record's messages, and the
 * contractor-side quote decline.
 *
 * THE DECLINE REUSES WHAT ALREADY EXISTS. cs_estimates has carried
 * declined_date and declined_reason since v1.0.105, written by the customer
 * decline flow in customer-payments.php. This writes the SAME two columns
 * so both paths agree, and additionally sets jobs.not_won = 1 (Mike's call,
 * 2026-09-19) so the quote leaves Quotes Out and lands in Not Won. The
 * customer-facing decline deliberately does NOT set not_won, because that
 * one has to stay live for a customer who changes their mind; this one is
 * the owner saying the lead is closed, which is a different statement.
 *
 * Reversible: Board view's Not Won drawer carries Back to Request and Mark
 * as Job for every not_won record (job-pipeline.php), so nothing here is a
 * one-way door.
 * Runs on template_redirect priority 1, the same pattern as
 * paintops_handle_communication_post(), so a redirect is still possible.
 */
function paintops_handle_jobs_comms_post(): void {
    if (!isset($_POST['po_comms_open']) && !isset($_POST['po_comms_decline'])) {
        return;
    }
    if (!function_exists('paintops_user_can_manage') || !paintops_user_can_manage()) {
        return;
    }
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['paintops_comms_start_nonce'] ?? '')), 'paintops_comms_start_action')) {
        return;
    }
    global $wpdb;
    $job_id = (int) ($_POST['po_comms_job'] ?? 0); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- cast to int
    if ($job_id <= 0) {
        paintops_comms_set_notice('Pick a job or quote first.', 'error');
        wp_safe_redirect(paintops_admin_url([]));
        exit;
    }

    if (isset($_POST['po_comms_open'])) {
        wp_safe_redirect(paintops_admin_url(['jobComms' => $job_id]));
        exit;
    }

    // Decline. Only a live REQUEST can be declined; a job that is already
    // won is not a quote any more, and saying so is better than silently
    // doing nothing.
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT id, jobType, completed, not_won FROM %i WHERE id = %d LIMIT 1",
        paintops_table('jobs'), $job_id));
    if (!$row || (int) $row->jobType !== 1 || (int) $row->completed === 1) {
        paintops_comms_set_notice('That record is not an open quote, so there is nothing to decline.', 'error');
        wp_safe_redirect(paintops_admin_url([]));
        exit;
    }

    // THE SAME TEST THE BUTTON USES, enforced here as well (Mike
    // 2026-09-20). The picker only reveals the button for a record with an
    // unaccepted quote, but a hidden control is a convenience, not a
    // permission: this POST can arrive from a stale page, a restored form,
    // or a hand-built request. A request nobody priced has no quote to
    // decline, and an accepted one is a won deal rather than a live offer,
    // so both are refused here rather than quietly written.
    $latest = function_exists('paintops_get_latest_estimate_for_job')
        ? paintops_get_latest_estimate_for_job($job_id)
        : null;
    if (!$latest) {
        paintops_comms_set_notice('Nothing has been priced on that request yet, so there is no quote to decline.', 'error');
        wp_safe_redirect(paintops_admin_url([]));
        exit;
    }
    if (!empty($latest->accepted)) {
        paintops_comms_set_notice('That quote was accepted, so it is not a live offer to decline. Mark it Not Won from the record itself if the work fell through.', 'error');
        wp_safe_redirect(paintops_admin_url([]));
        exit;
    }

    // declined_reason is deliberately NOT written here. The Not Won drawer
    // prints it as "Their reason:", which is the CUSTOMER's words from the
    // public decline form; a canned sentence of ours would sit in that slot
    // pretending to be theirs. And an existing declined_date is left alone:
    // if the customer already declined online, that is the real date this
    // went cold, and today's date would quietly overwrite it. This path
    // only fills the date in when nothing recorded one.
    // $latest is the row the guard above already fetched, so this writes to
    // the same estimate it judged rather than looking one up again and
    // risking a different answer.
    if (empty($latest->declined_date)) {
        $wpdb->update(
            paintops_table('estimates'),
            ['declined_date' => current_time('Y-m-d')],
            ['estID' => (int) $latest->estID],
            ['%s'],
            ['%d']
        );
    }
    $wpdb->update(paintops_table('jobs'), ['not_won' => 1], ['id' => $job_id, 'jobType' => 1], ['%d'], ['%d', '%d']);
    if (function_exists('paintops_clear_estimate_win_stamp')) {
        paintops_clear_estimate_win_stamp($job_id);
    }
    paintops_comms_set_notice(
        'Quote #' . $job_id . ' marked declined. It moved to Not Won. To bring it back, open Board view and use Back to Request in the Not Won drawer.');
    wp_safe_redirect(paintops_admin_url([]));
    exit;
}
add_action('template_redirect', 'paintops_handle_jobs_comms_post', 1);
add_action('admin_init', 'paintops_handle_jobs_comms_post', 1);

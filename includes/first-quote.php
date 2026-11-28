<?php
/**
 * First-quote ease-of-use helpers for 1.2.095 (items 1, 2 and 10).
 * Free and Pro. Plain words, no em dashes.
 */
if (!defined('ABSPATH')) {
    exit;
}

/**
 * A new or edited customer needs one name (first or last) plus a phone
 * number or an email. Returns a plain error, or '' when the row is ok.
 */
function paintops_customer_contact_error(string $first_name, string $last_name, string $phone, string $email): string {
    $has_name = (trim($first_name) !== '' || trim($last_name) !== '');
    $has_reach = (trim($phone) !== '' || trim($email) !== '');
    if ($has_name && $has_reach) {
        return '';
    }
    return 'Please add a name, and a phone number or an email, before saving.';
}

/**
 * Public business name for a customer-facing page or email. Uses the
 * company profile when it is set, otherwise the WordPress site title.
 */
function paintops_company_public_name(?array $company = null): string {
    if ($company === null && function_exists('paintops_company_profile')) {
        $company = paintops_company_profile();
    }
    $name = trim((string) ($company['name'] ?? ''));
    if ($name !== '') {
        return $name;
    }
    if (function_exists('get_bloginfo')) {
        return trim((string) get_bloginfo('name'));
    }
    return '';
}

function paintops_company_name_is_missing(?array $company = null): bool {
    if ($company === null && function_exists('paintops_company_profile')) {
        $company = paintops_company_profile();
    }
    return trim((string) ($company['name'] ?? '')) === '';
}

/**
 * Default subject for an email about a Quote, Estimate or Bid.
 * Title, then customer name, then the service address, then
 * "Your {quote} from {business name}". The painter can still edit it.
 */
function paintops_quote_email_subject(string $doc_word, $job = null, ?array $company = null): string {
    $doc_word = trim($doc_word) !== '' ? trim($doc_word) : 'Quote';
    $title = '';
    $customer = '';
    $address = '';
    if (is_object($job)) {
        $title = trim((string) ($job->jobTitle ?? ''));
        $customer = trim(trim((string) ($job->custFirst ?? '')) . ' ' . trim((string) ($job->custLast ?? '')));
        $address = trim((string) ($job->custServiceAddress ?? ''));
    } elseif (is_array($job)) {
        $title = trim((string) ($job['jobTitle'] ?? $job['title'] ?? ''));
        $customer = trim(trim((string) ($job['custFirst'] ?? '')) . ' ' . trim((string) ($job['custLast'] ?? '')));
        $address = trim((string) ($job['custServiceAddress'] ?? $job['address'] ?? ''));
    }
    if ($title !== '') {
        return $doc_word . ' For ' . $title;
    }
    if ($customer !== '') {
        return $doc_word . ' For ' . $customer;
    }
    if ($address !== '') {
        return $doc_word . ' For ' . $address;
    }
    $biz = paintops_company_public_name($company);
    if ($biz !== '') {
        return 'Your ' . strtolower($doc_word) . ' from ' . $biz;
    }
    return 'Your ' . strtolower($doc_word);
}

/**
 * Opening line of the quote email, without doubling "for ... for the work".
 */
function paintops_quote_email_intro(string $doc_word_lower, string $address = '', string $title = ''): string {
    $doc_word_lower = trim($doc_word_lower) !== '' ? trim($doc_word_lower) : 'quote';
    $address = trim($address);
    if ($address !== '') {
        return 'Here is your ' . $doc_word_lower . ' for the work at ' . $address . '.';
    }
    $title = trim($title);
    if ($title !== '') {
        return 'Here is your ' . $doc_word_lower . ' for ' . $title . '.';
    }
    return 'Here is your ' . $doc_word_lower . '.';
}

function paintops_quote_total_is_zero($total): bool {
    return round((float) $total, 2) <= 0;
}

function paintops_zero_total_block_message(string $doc_word = 'quote'): string {
    $w = trim($doc_word) !== '' ? strtolower(trim($doc_word)) : 'quote';
    return 'This ' . $w . ' is $0. Add your price first.';
}

function paintops_zero_total_confirm_prompt(string $doc_word = 'quote'): string {
    $w = trim($doc_word) !== '' ? strtolower(trim($doc_word)) : 'quote';
    return 'Save this ' . $w . ' as $0 anyway?';
}

function paintops_business_name_send_warning(): string {
    return 'Your business name is missing, so the customer\'s quote will not show it. Add it under Business, or send anyway.';
}

/**
 * Latest successful quote/estimate/bid email for this document, or null.
 */
function paintops_quote_last_send($job_id = 0, $estimate_id = 0): ?object {
    if (!function_exists('paintops_get_job_communications')) {
        return null;
    }
    $job_id = (int) $job_id;
    $estimate_id = (int) $estimate_id;
    if ($job_id <= 0) {
        return null;
    }
    foreach (paintops_get_job_communications($job_id, 100) as $row) {
        if ((string) ($row->comm_type ?? '') !== 'quote_email') {
            continue;
        }
        if ($estimate_id > 0 && (int) ($row->estimate_id ?? 0) !== $estimate_id && (int) ($row->estimate_id ?? 0) !== 0) {
            continue;
        }
        return $row;
    }
    return null;
}

function paintops_quote_sent_label($job_id = 0, $estimate_id = 0, string $doc_word = 'Quote'): string {
    $row = paintops_quote_last_send($job_id, $estimate_id);
    if (!$row) {
        return '';
    }
    $ts = 0;
    foreach (['occurred_at', 'sent_at', 'created_at'] as $k) {
        if (!empty($row->{$k})) {
            $raw = $row->{$k};
            $ts = is_numeric($raw) ? (int) $raw : (int) strtotime((string) $raw);
            if ($ts > 0) {
                break;
            }
        }
    }
    if ($ts <= 0) {
        return trim($doc_word) . ' sent';
    }
    if (function_exists('wp_date')) {
        $when = wp_date('M j \a\t g:i a', $ts);
    } else {
        $when = date('M j \a\t g:i a', $ts);
    }
    $doc = trim($doc_word) !== '' ? trim($doc_word) : 'Quote';
    return $doc . ' sent ' . $when;
}

/**
 * Names of default-on situational notes that will be pre-ticked on a new document.
 *
 * @return list<string>
 */
function paintops_default_on_note_names(array $clauses): array {
    $names = [];
    foreach ($clauses as $clause) {
        if (!empty($clause['default_on']) && !empty($clause['disclaimer'])) {
            $names[] = trim((string) ($clause['label'] ?? 'Note'));
        }
    }
    return array_values(array_filter($names, static function ($n) {
        return $n !== '';
    }));
}

function paintops_default_on_notes_notice(array $names): string {
    $names = array_values(array_filter(array_map('trim', $names)));
    $n = count($names);
    if ($n < 1) {
        return '';
    }
    $list = $n === 1 ? $names[0] : ($n === 2 ? $names[0] . ' and ' . $names[1] : implode(', ', array_slice($names, 0, -1)) . ', and ' . $names[$n - 1]);
    $count = (string) $n;
    return 'We added ' . $count . ' standard note' . ($n === 1 ? '' : 's') . ' (' . $list . '). Untick any you do not want.';
}

/**
 * Replay a POST as hidden fields, for the "$0 anyway" confirm form.
 * Skips nonces so a fresh one can be issued.
 */
function paintops_hidden_post_fields(array $post, string $prefix = ''): string {
    $skip = ['_wpnonce', '_wp_http_referer', 'paintops_estimate_nonce', 'paintops_zero_total_confirm', 'paintops_send_quote_email_nonce'];
    $html = '';
    foreach ($post as $k => $v) {
        if ($prefix === '' && in_array((string) $k, $skip, true)) {
            continue;
        }
        $name = $prefix === '' ? (string) $k : $prefix . '[' . $k . ']';
        if (is_array($v)) {
            $html .= paintops_hidden_post_fields($v, $name);
            continue;
        }
        $html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(wp_unslash((string) $v)) . '">';
    }
    return $html;
}


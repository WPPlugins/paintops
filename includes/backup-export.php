<?php
// Plugin Check / PHPCS: category-level exclusions with reasons (the same four as paintops.php, where this code lived until the 1.2.083 slimming pass).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- date() here is deliberately paired with current_time() timestamps: crews are scheduled on the site's local calendar day, and gmdate() would shift jobs across midnight UTC.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing and filter parameters (which screen/record to show); every state-changing handler verifies a nonce before writing.
/**
 * Included File: Backup & Data export (Business page)
 *
 * The owner/admin download of the PaintClarity records as a ZIP of CSVs
 * plus settings.json and a README: the help URL, the secret-option filter,
 * the CSV writers, the collector, the README text, the JSON stream and the
 * request handler (paintops_maybe_export_data on wp_loaded, admin_init and
 * template_redirect). The section banner below is the design note.
 *
 * Moved verbatim out of paintops.php in the 1.2.083 second slimming pass
 * (2026-10-20). Loaded from the main file right after includes/schema.php,
 * so every function here exists at the same moment it always did.
 */

if (!defined('ABSPATH')) {
    exit;
}

/* ================================================================== *
 *  Backup & Data export (Business page)
 *
 *  Owner/admin download of the PaintClarity RECORDS, a ZIP with one CSV
 *  per PaintClarity table plus a settings.json and a README. This is an
 *  export for the accountant / a spare off-site copy / moving sites,
 *  NOT a full backup: NO FILE of any kind is included. Photos, receipt
 *  images and supporting documents live in uploads/paintops-private/
 *  (older ones still in the media library until the Checkup card has
 *  moved them); the documents are listed in expense_files.csv without
 *  their contents. The README and the Business-page card say so
 *  and point to a real full-site backup guide. No import/restore is
 *  offered yet. Secrets (API keys, tokens) are never exported.
 * ================================================================== */

/**
 * Where the "how do I do a complete backup" link points. A page you
 * control so the advice can change without a code release; overridable
 * by the paintops_backup_help_url option or filter.
 */
function paintops_backup_help_url(): string {
    $default = 'https://paintclarity.com/backing-up-your-paintclarity-data/';
    $url = (string) get_option('paintops_backup_help_url', '');
    if ($url === '') { $url = $default; }
    return (string) apply_filters('paintops_backup_help_url', $url);
}

/**
 * True if an option name looks like it holds a secret we must never put
 * into an export (API keys, tokens, client secrets, webhook signing keys).
 */
function paintops_backup_is_secret_option(string $name): bool {
    $name_l = strtolower($name);
    foreach (['api_key', 'apikey', 'secret', 'token', 'password', 'signing', 'private_key'] as $needle) {
        if (strpos($name_l, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * NO FORMULAS (audit 2026-10-13; tab and CR added 1.2.090). A cell that
 * starts with =, +, -, @, a tab or a carriage return (a lead's remarks, a
 * note, a customer's name typed as "=HYPERLINK(...)") can run as a formula
 * when the export opens in Excel or Sheets. A leading apostrophe makes the
 * spreadsheet show it as text. Numbers are left alone, so "-500.00" still
 * sorts as a number. The browser-built vehicle log CSV applies the same
 * rule in assets/js/vehicle-log-csv.js; keep the two in step.
 */
function paintops_csv_safe_row(array $fields): array {
    foreach ($fields as $i => $v) {
        if (is_string($v) && $v !== '' && !is_numeric($v) && strpbrk($v[0], "=+-@\t\r") !== false) {
            $fields[$i] = "'" . $v;
        }
    }
    return $fields;
}

/**
 * Build a CSV string for one full table: a header row of column names
 * followed by every data row. Empty table still yields its header row so
 * the schema is visible. $table is a real table name from our own DB.
 */
/**
 * fputcsv() with the escape argument stated.
 *
 * PHP 8.4 deprecates calling fputcsv() without $escape, and the notice
 * is emitted INTO the stream, which for a download means the warning
 * text lands inside the .csv the user opens. Stating it silences that
 * and pins the behavior: '' (no backslash escaping) is both the value
 * PHP is moving to and the one that produces standards-clean CSV, and
 * it has been accepted since PHP 7.4, which is this plugin's floor.
 *
 * @param resource $handle
 */
function paintops_fputcsv($handle, array $fields): void {
    fputcsv($handle, paintops_csv_safe_row($fields), ',', '"', '');
}

function paintops_backup_table_csv(string $table): string {
    global $wpdb;

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory php://temp stream for fputcsv; WP_Filesystem has no streaming CSV writer.
    $fh = fopen('php://temp', 'r+');
    $rows = $wpdb->get_results( $wpdb->prepare("SELECT * FROM %i", $table), ARRAY_A );
    // The public quote and invoice tokens are the customer's private link;
    // the README promises secrets stay out, so they do (audit 2026-09-29).
    $drop = ['public_token'];

    if (!empty($rows)) {
        paintops_fputcsv($fh, array_values(array_diff(array_keys($rows[0]), $drop)));
        foreach ($rows as $row) {
            $out = [];
            foreach ($row as $col => $val) {
                if (in_array($col, $drop, true)) {
                    continue;
                }
                $out[] = ($val === null) ? '' : $val;
            }
            paintops_fputcsv($fh, $out);
        }
    } else {
        $cols = $wpdb->get_col( $wpdb->prepare("DESC %i", $table), 0 );
        if (!empty($cols)) {
            paintops_fputcsv($fh, array_values(array_diff($cols, $drop)));
        }
    }

    rewind($fh);
    $csv = stream_get_contents($fh);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://temp stream above.
    fclose($fh);
    return (string) $csv;
}

/**
 * painters.csv: who the user ids in worker_hours, expenses and check-ins
 * are. Without it an accountant could not map hours to a painter, a rate
 * or the subcontractor flag (audit 2026-09-29). No emails or logins: the
 * id, the name the app shows, the role, the current hourly rate and
 * whether they are a subcontractor.
 */
function paintops_backup_painters_csv(): string {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream for fputcsv
    $fh = fopen('php://temp', 'r+');
    paintops_fputcsv($fh, ['user_id', 'name', 'role', 'hourly_rate', 'is_subcontractor', 'phone']);
    $roles = [paintops_worker_role_slug(), 'administrator'];
    foreach (get_users(['role__in' => $roles, 'orderby' => 'ID', 'fields' => 'all']) as $u) {
        $nick = trim((string) get_user_meta($u->ID, 'paintops_worker_nickname', true));
        $name = $nick !== '' ? $nick : (string) $u->display_name;
        $role = in_array(paintops_worker_role_slug(), (array) $u->roles, true) ? 'painter' : 'staff';
        paintops_fputcsv($fh, [
            (int) $u->ID,
            $name,
            $role,
            (string) get_user_meta($u->ID, 'paintops_hourly_rate', true),
            get_user_meta($u->ID, 'paintops_is_subcontractor', true) ? 1 : 0,
            (string) get_user_meta($u->ID, 'paintops_worker_phone', true),
        ]);
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp
    return (string) $csv;
}

/**
 * Collect every PaintClarity table (discovered dynamically as the site's
 * cs_* tables, so new tables are captured automatically) as
 * [friendly_name => ['table' => full, 'rows' => count]] and the settings.
 */
function paintops_backup_collect(): array {
    global $wpdb;

    $prefix = $wpdb->prefix . 'cs_';
    $like   = $wpdb->esc_like($prefix) . '%';
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
    $tables = is_array($tables) ? $tables : [];

    $out = [];
    foreach ($tables as $full) {
        $name = $full;
        if (strpos($full, $wpdb->prefix) === 0) {
            $name = substr($full, strlen($wpdb->prefix)); // e.g. cs_jobs
        }
        $out[$name] = [
            'table' => $full,
            'rows'  => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $full)),
        ];
    }

    // Settings: every paintops_* option except anything that looks secret
    // and the noisy per-month AI usage counters/transients.
    $settings = [];
    $opt_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name, option_value FROM %i WHERE option_name LIKE %s",
        $wpdb->options,
        $wpdb->esc_like('paintops_') . '%'
    ), ARRAY_A);
    if (is_array($opt_rows)) {
        foreach ($opt_rows as $o) {
            $oname = (string) $o['option_name'];
            if (paintops_backup_is_secret_option($oname)) { continue; }
            if (strpos($oname, '_transient') !== false) { continue; }
            $settings[$oname] = maybe_unserialize($o['option_value']);
        }
    }

    return ['tables' => $out, 'settings' => $settings];
}

/**
 * README shipped inside the export so whoever opens it later understands
 * exactly what it is, and, crucially, what it is NOT.
 */
function paintops_backup_readme(array $manifest): string {
    $when = (string) ($manifest['exported_at'] ?? '');
    $site = (string) ($manifest['site_url'] ?? '');
    $ver  = (string) ($manifest['plugin_version'] ?? '');
    $help = paintops_backup_help_url();

    return
"PaintClarity Data Export\n"
. "====================\n\n"
. "Exported: {$when}\n"
. "Site: {$site}\n"
. "PaintClarity version: {$ver}\n\n"
. "WHAT THIS IS\n"
. "-----------\n"
. "A copy of your PaintClarity RECORDS: one CSV file per data table in the\n"
. "/data folder (jobs, customers, payments, expenses, worker hours,\n"
. "vehicle log, invoices, and so on), painters.csv (the people behind the\n"
. "user ids in the hours and expense files: name, role, hourly rate,\n"
. "subcontractor flag), plus settings.json with your PaintClarity\n"
. "settings. Great for handing your books to an accountant,\n"
. "keeping a spare off-site copy, or moving to a new site.\n\n"
. "WHAT THIS IS NOT (please read)\n"
. "------------------------------\n"
. "This is NOT a complete backup. Your job PHOTOS, your RECEIPT IMAGES,\n"
. "and the SUPPORTING DOCUMENTS attached to receipts are all files on\n"
. "your server, and no file is included here, only the records that\n"
. "reference them. expense_files.csv lists the supporting documents you\n"
. "have attached; the documents themselves are not in this ZIP.\n\n"
. "For a full backup that includes your photos AND can be restored, use a\n"
. "WordPress site-backup plugin (database + files). See:\n"
. "  {$help}\n\n"
. "Secrets (API keys, Stripe keys, and the private links customers use to\n"
. "open quotes and invoices) are deliberately left out of this export.\n\n"
. "There is no one-click re-import yet; these CSVs are for reference,\n"
. "your accountant, or a developer restoring data manually.\n";
}

/**
 * Stream a single JSON export, the fallback when the server has no
 * ZipArchive so the button always produces something usable.
 */
function paintops_backup_stream_json(array $collected, array $manifest): void {
    global $wpdb;

    $payload = [
        'manifest' => $manifest,
        'settings' => $collected['settings'],
        'tables'   => [],
    ];
    foreach ($collected['tables'] as $name => $info) {
        $payload['tables'][$name] = array_map(function ($r) { unset($r['public_token']); return $r; }, (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", $info['table']), ARRAY_A));
    }

    $filename = 'paintops-data-' . current_time('Y-m-d') . '.json';
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Intercept ?paintops_data_export=1 and stream the download. Owner/admin
 * only, nonce-protected. Runs early (before the theme) like the report
 * pages, and exits after sending the file.
 */
function paintops_maybe_export_data(): void {
    if (empty($_GET['paintops_data_export']) || !function_exists('wp_get_current_user')) {
        return;
    }
    $can = current_user_can('manage_options')
        || (function_exists('paintops_user_can_view_financials') && paintops_user_can_view_financials());
    if (!$can) {
        wp_die('You do not have permission to export PaintClarity data.');
    }
    $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
    if (!wp_verify_nonce($nonce, 'paintops_data_export')) {
        wp_die('This download link has expired. Please go back to the Business page and start the download again.');
    }

    $collected = paintops_backup_collect();

    $manifest = [
        'exported_at'    => current_time('mysql'),
        'site_url'       => home_url(),
        'plugin_version' => defined('PAINTOPS_VERSION') ? PAINTOPS_VERSION : '',
        'table_row_counts' => array_map(function ($t) { return (int) $t['rows']; }, $collected['tables']),
        'note'           => 'Records export only. Photo/receipt image files are not included, see README.txt.',
    ];

    // No ZipArchive on this host? Fall back to a single JSON so the
    // feature still works everywhere.
    if (!class_exists('ZipArchive')) {
        paintops_backup_stream_json($collected, $manifest);
        return; // (stream exits)
    }

    global $wpdb;
    $tmp = function_exists('wp_tempnam') ? wp_tempnam('paintops-export.zip') : tempnam(sys_get_temp_dir(), 'po_exp');
    if (!$tmp) {
        wp_die('Could not prepare the export file. Please try again.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        wp_delete_file($tmp);
        wp_die('Could not create the export archive. Please try again.');
    }

    foreach ($collected['tables'] as $name => $info) {
        $zip->addFromString('data/' . $name . '.csv', paintops_backup_table_csv($info['table']));
    }
    $zip->addFromString('data/painters.csv', paintops_backup_painters_csv());
    $zip->addFromString('settings.json', (string) wp_json_encode($collected['settings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $zip->addFromString('manifest.json', (string) wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $zip->addFromString('README.txt', paintops_backup_readme($manifest));
    $zip->close();

    $filename = 'paintops-data-' . current_time('Y-m-d') . '.zip';
    nocache_headers();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the just-built export ZIP to the browser; the temp file is deleted on the next line.
    readfile($tmp);
    wp_delete_file($tmp);
    exit;
}
add_action('wp_loaded', 'paintops_maybe_export_data', 1);
add_action('admin_init', 'paintops_maybe_export_data', 1);
add_action('template_redirect', 'paintops_maybe_export_data', 1);

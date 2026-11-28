<?php
/**
 * Customer import, the screens.
 *
 * Three steps under Settings, Import Customers. The engine is in
 * includes/import.php and knows nothing about HTML.
 *
 * WHERE THIS LIVES AND WHY IT IS NOT UNDER BUSINESS. The Business page is
 * entirely Pro: includes/business.php wraps its whole body in an
 * is__premium_only() block, so Freemius strips the page from the free build
 * and a free user sees only an upgrade teaser. This importer is free on
 * purpose, and a free feature behind a Pro page is a feature nobody it was
 * built for can reach. Settings renders in both builds, so it goes here.
 *
 * HOW THE FILE SURVIVES THREE SCREENS. Step 2 needs the headers, step 3 needs
 * every row, and re-uploading between steps would be a miserable way to treat
 * someone. So the upload is written to the plugin's PRIVATE directory, the one
 * paintops_private_dir() guards with .htaccess "Require all denied", under a
 * generated name the uploader has no influence over. A short-lived transient
 * maps a token to that file. It is deleted the moment the import finishes or
 * is abandoned, and a daily sweep clears anything orphaned by a closed tab.
 * It never touches wp-content/uploads/, which is a public URL.
 *
 * @package PaintClarity
 */

if (!defined('ABSPATH')) {
    exit;
}

/** How long a half-finished import waits before its file is swept. */
if (!defined('PAINTOPS_IMPORT_STASH_HOURS')) {
    define('PAINTOPS_IMPORT_STASH_HOURS', 2);
}

/* =====================================================================
 * THE STASH
 * ===================================================================== */

/**
 * Put an uploaded CSV somewhere safe and return its token.
 */
function paintops_import_stash(string $tmp_path, string $original): string {
    if (!function_exists('paintops_private_dir')) {
        return '';
    }
    $dir = paintops_private_dir();
    if ($dir === '') {
        return '';
    }

    // Generated, never derived from what they uploaded, so a crafted file
    // name cannot traverse or collide. Same rule as the receipt store.
    $token = wp_generate_password(24, false, false);
    $path  = trailingslashit($dir) . 'import-' . $token . '.csv';

    if (!@move_uploaded_file($tmp_path, $path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the failure is handled on the next line
        return '';
    }

    set_transient('paintops_import_' . $token, [
        'path'     => $path,
        'name'     => sanitize_file_name($original),
        'user'     => get_current_user_id(),
        'stamp'    => time(),
    ], PAINTOPS_IMPORT_STASH_HOURS * HOUR_IN_SECONDS);

    return $token;
}

/**
 * The stashed file for a token, or null.
 *
 * Checks the user as well as the token: a token is a bearer credential and
 * one administrator should not be able to resume another's upload by
 * guessing at a URL.
 */
function paintops_import_stash_get(string $token): ?array {
    $token = preg_replace('/[^A-Za-z0-9]/', '', $token);
    if ($token === '') {
        return null;
    }

    $stash = get_transient('paintops_import_' . $token);
    if (!is_array($stash) || empty($stash['path']) || !is_readable($stash['path'])) {
        return null;
    }
    if ((int) ($stash['user'] ?? 0) !== get_current_user_id()) {
        return null;
    }

    $stash['token'] = $token;

    return $stash;
}

/**
 * Delete a stashed file and forget the token.
 */
function paintops_import_stash_clear(string $token): void {
    $stash = paintops_import_stash_get($token);
    if ($stash && !empty($stash['path']) && is_file($stash['path'])) {
        wp_delete_file($stash['path']);
    }
    $token = preg_replace('/[^A-Za-z0-9]/', '', $token);
    if ($token !== '') {
        delete_transient('paintops_import_' . $token);
    }
}

/**
 * Sweep stashed files nobody came back for.
 *
 * A painter who uploads and then closes the tab leaves a CSV of real customer
 * names in the private directory. The transient expires on its own; the file
 * would not. Hooked to the daily event the plugin already schedules.
 */
function paintops_import_stash_sweep(): void {
    if (!function_exists('paintops_private_dir')) {
        return;
    }
    $dir = paintops_private_dir();
    if ($dir === '') {
        return;
    }

    $cutoff = time() - (PAINTOPS_IMPORT_STASH_HOURS * HOUR_IN_SECONDS);
    foreach ((array) glob(trailingslashit($dir) . 'import-*.csv') as $file) {
        if (is_file($file) && filemtime($file) < $cutoff) {
            wp_delete_file($file);
        }
    }
}
add_action('paintops_daily_notifications', 'paintops_import_stash_sweep');

/* =====================================================================
 * THE EXAMPLE FILE
 * ===================================================================== */

/**
 * The example CSV, served as a download.
 *
 * TWO ROWS, AND THE SECOND ONE HAS NO EMAIL. That blank cell teaches the rule
 * better than a paragraph about optional fields: a painter sees a row with a
 * missing address import fine and stops worrying about the gaps in their own
 * file.
 */
function paintops_import_example_csv(): string {
    $lines = [
        'first_name,last_name,email,phone,address,city,state,zip,notes',
        'Dana,Whitcomb,dana@example.com,941-555-0100,12 Oak St,Venice,FL,34285,Repeat customer',
        'Ray,Okafor,,305-555-1188,88 Palm Ave,Miami,FL,33101,',
    ];

    return implode("\n", $lines) . "\n";
}

/**
 * Send the example file, or the skipped rows, as a download.
 */
function paintops_import_handle_download(): void {
    if (!isset($_GET['paintops_import_dl'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the example file is static and carries nothing about this site
        return;
    }
    if (!paintops_user_can_manage()) {
        return;
    }

    $what = sanitize_key(wp_unslash($_GET['paintops_import_dl'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above

    if ($what === 'example') {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="paintclarity-customer-import-example.csv"');
        echo paintops_import_example_csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a static CSV body, not HTML
        exit;
    }

    if ($what === 'skipped') {
        check_admin_referer('paintops_import_skipped');
        $rows = get_transient('paintops_import_skipped_' . get_current_user_id());
        if (!is_array($rows)) {
            $rows = [];
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="paintclarity-rows-not-imported.csv"');
        $out = fopen('php://output', 'w');
        paintops_fputcsv($out, ['row_in_your_file', 'name', 'why_it_was_skipped']);
        foreach ($rows as $row) {
            paintops_fputcsv($out, [
                (int) ($row['line'] ?? 0),
                (string) ($row['name'] ?? ''),
                (string) ($row['reason'] ?? ''),
            ]);
        }
        fclose($out);
        exit;
    }
}
add_action('admin_init', 'paintops_import_handle_download');

/* =====================================================================
 * THE SECTION
 * ===================================================================== */

/**
 * Render the Import Customers section on the Settings page.
 *
 * One <details> block, three states inside it. Which state shows depends on
 * what came back from the last POST, so the whole thing works without a line
 * of JavaScript.
 */
/**
 * The shared table rules for both import sections, printed once.
 *
 * Only for the narrow width where the admin stylesheet turns table cells into
 * blocks. Stacked, each record reads fine as a name then its values, but the
 * header row is left orphaned above a column of bare data, which looks broken
 * rather than responsive.
 *
 * THE min-width OVERRIDE IS THE POINT OF THE SECOND RULE. These tables carry a
 * desktop min-width so they scroll sideways instead of crushing; once the rows
 * stack there is nothing to crush, and the min-width just pushes the text past
 * the edge of the screen where it reads as clipped rather than scrollable. A
 * painter looking at "More than one customer has this name, so we di" has been
 * told nothing useful.
 *
 * This is wp-admin, not the app canvas, so the design-system <style>
 * convention in PROJECT-NOTES does not apply here.
 */
function paintops_import_table_styles(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo '<style>
@media screen and (max-width:782px){
  .paintops-import-table thead{position:absolute;left:-9999px;}
  .paintops-import-table tbody tr{display:block;border-bottom:1px solid #dcdcde;padding:6px 0;}
  .paintops-import-table tbody tr:last-child{border-bottom:0;}
  .paintops-import-table{min-width:0 !important;max-width:100% !important;width:100%;}
  .paintops-import-table td{white-space:normal;word-break:break-word;}
}
</style>';
}

function paintops_render_import_settings_section(): void {
    if (!paintops_user_can_manage()) {
        return;
    }

    $step = paintops_import_current_step();

    $open = ($step !== 'start')
        || !empty($GLOBALS['paintops_import_error'])
        || !empty($GLOBALS['paintops_import_notice']);

    // Through the shared helper, not a hand-rolled span. Every other section
    // on this page right-aligns its state that way, and a bespoke span here
    // ran the state straight into the title with no gap.
    $meta = function_exists('paintops_settings_summary_right')
        ? paintops_settings_summary_right(esc_html(paintops_import_summary_state()))
        : '';

    echo '<details class="paintops-settings-section"' . ($open ? ' open' : '') . '>';
    echo wp_kses('<summary>Import Customers' . $meta . '</summary>', paintops_kses_allowed_html(), paintops_kses_protocols());
    echo '<div class="paintops-settings-body">';

    paintops_import_table_styles();

    if (!empty($GLOBALS['paintops_import_error'])) {
        echo '<div class="notice notice-error" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;">'
            . esc_html((string) $GLOBALS['paintops_import_error']) . '</p></div>';
    }
    if (!empty($GLOBALS['paintops_import_notice'])) {
        echo '<div class="notice notice-success" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;">'
            . esc_html((string) $GLOBALS['paintops_import_notice']) . '</p></div>';
    }

    switch ($step) {
        case 'map':
            paintops_import_render_map();
            break;
        case 'preview':
            paintops_import_render_preview();
            break;
        case 'done':
            paintops_import_render_done();
            break;
        default:
            paintops_import_render_start();
            break;
    }

    paintops_import_render_history();

    echo '</div></details>';
}

/**
 * Which of the three screens we are on.
 */
function paintops_import_current_step(): string {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- each branch's own handler checks the nonce before acting; this only decides what to draw
    if (!empty($GLOBALS['paintops_import_result'])) {
        return 'done';
    }
    if (!empty($GLOBALS['paintops_import_preview'])) {
        return 'preview';
    }
    if (!empty($GLOBALS['paintops_import_map'])) {
        return 'map';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    return 'start';
}

/**
 * The one-line state beside the section title.
 */
function paintops_import_summary_state(): string {
    global $wpdb;

    $table = paintops_table('customers');
    if ($table === '') {
        return '';
    }

    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE import_id > 0", $table));

    return ($n > 0) ? ($n . ' imported') : 'Bring in your customer list';
}

/* ---- Screen 1 ------------------------------------------------------- */

/**
 * Almost empty on purpose.
 *
 * The instinct on an import screen is to list every rule up front so nobody is
 * surprised. It reads as a wall of text, nobody reads it, and they are
 * surprised anyway. The preview at step 3 can say "60 of your rows have a name
 * and nothing else", which is a fact about their file rather than a rule to
 * memorize, so the explaining happens there and this screen stays short.
 */
function paintops_import_render_start(): void {
    $example = add_query_arg(['paintops_import_dl' => 'example'], admin_url('admin.php?page=paintops-settings'));

    echo '<p>Bring your customer list in from a spreadsheet, or from whatever you were using before. Your file does not have to look like ours, you match up the columns on the next screen.</p>';

    echo '<p><a class="button" href="' . esc_url($example) . '"><span class="dashicons dashicons-download" style="vertical-align:text-bottom;"></span> Download an example file</a></p>';

    echo '<form method="post" enctype="multipart/form-data" style="margin-top:14px;">';
    echo paintops_nonce_field('paintops_import_upload', 'paintops_import_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<p><input type="file" name="paintops_import_file" accept=".csv,text/csv" required> ';
    echo '<button type="submit" class="button button-primary" name="paintops_import_step" value="upload">Continue</button></p>';
    echo '</form>';

    echo '<p class="description">CSV files only, up to ' . esc_html(number_format_i18n(PAINTOPS_IMPORT_MAX_ROWS)) . ' rows at a time. Nothing is saved until you have seen exactly what will happen.</p>';
}

/* ---- Screen 2 ------------------------------------------------------- */

/**
 * Match your columns.
 *
 * Every dropdown shows the first few real values from that column beside it.
 * A wrong guess is then visible here rather than discovered at the end, which
 * matters most for the combined-name split: a painter can SEE that
 * "Smith Painting LLC" became first "Smith Painting" and last "LLC" and go
 * and pick their separate columns instead.
 */
function paintops_import_render_map(): void {
    $state = $GLOBALS['paintops_import_map'];

    $headers = (array) $state['headers'];
    $guess   = (array) $state['guess'];
    $samples = (array) $state['samples'];
    $token   = (string) $state['token'];
    $name    = (string) $state['name'];

    echo '<p><strong>' . esc_html($name) . '</strong> read. ' . esc_html(number_format_i18n((int) $state['rows'])) . ' rows, ' . esc_html(number_format_i18n(count($headers))) . ' columns.</p>';
    echo '<p>Tell us which of your columns is which. We have filled in the ones we recognized.</p>';

    echo '<form method="post">';
    echo paintops_nonce_field('paintops_import_map', 'paintops_import_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<input type="hidden" name="paintops_import_token" value="' . esc_attr($token) . '">';

    echo '<table class="form-table" role="presentation"><tbody>';

    foreach (paintops_import_fields() as $field => $label) {
        $chosen = array_search($field, $guess, true);
        $chosen = ($chosen === false) ? -1 : (int) $chosen;

        echo '<tr><th scope="row"><label for="paintops_import_f_' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td>';
        echo '<select id="paintops_import_f_' . esc_attr($field) . '" name="paintops_import_map[' . esc_attr($field) . ']">';
        echo '<option value="-1">Not in my file</option>';
        foreach ($headers as $i => $header) {
            $header = trim((string) $header);
            if ($header === '') {
                continue;
            }
            echo '<option value="' . (int) $i . '"' . selected($chosen, (int) $i, false) . '>' . esc_html($header) . '</option>';
        }
        echo '</select>';

        if ($chosen >= 0 && !empty($samples[$chosen])) {
            $shown = array_slice((array) $samples[$chosen], 0, 3);
            $shown = array_filter(array_map('trim', array_map('strval', $shown)));
            if (!empty($shown)) {
                echo '<p class="description" style="margin:4px 0 0;">Your values: ' . esc_html(implode(', ', $shown)) . '</p>';
            }
        }

        if ($field === 'full_name') {
            echo '<p class="description" style="margin:4px 0 0;">Use this if your file has one name column instead of two. We split on the last space, so "Mary Jo Smith" becomes Mary Jo and Smith.</p>';
        }

        echo '</td></tr>';
    }

    echo '</tbody></table>';

    echo '<p><label><input type="checkbox" name="paintops_import_keep_extra" value="1" checked> Keep the columns I did not match, in each customer\'s notes</label></p>';
    echo '<p class="description" style="margin-top:0;">Tags, lead source, a billing address, a second contact person: PaintClarity has nowhere to put those, so this keeps them with the customer instead of throwing them away.</p>';

    echo '<p style="margin-top:16px;"><button type="submit" class="button button-primary" name="paintops_import_step" value="preview">See what will happen</button> ';
    echo '<button type="submit" class="button" name="paintops_import_step" value="cancel">Start over</button></p>';
    echo '</form>';
}

/* ---- Screen 3 ------------------------------------------------------- */

/**
 * What will happen, in their numbers.
 *
 * This is where the honest warning belongs, because here it is a fact about
 * their own file and not a rule they have to hold in their head.
 */
function paintops_import_render_preview(): void {
    $state = $GLOBALS['paintops_import_preview'];

    $plan  = (array) $state['plan'];
    $token = (string) $state['token'];
    $name  = (string) $state['name'];

    $added   = (int) $plan['added'];
    $skipped = (int) $plan['skipped'];
    $matched = (int) $plan['matched'];
    $total   = $added + $skipped + $matched;

    echo '<p>' . esc_html(number_format_i18n($total)) . ' rows read from <strong>' . esc_html($name) . '</strong></p>';

    // Plain lines, not a table. Three numbers with a label each is not tabular
    // data, and on a phone the admin stylesheet stacks every table cell onto
    // its own row, which turned "3  will be added" into two lines and made the
    // most important thing on the page harder to read than it needs to be.
    echo '<ul class="paintops-import-counts" style="margin:0 0 14px;list-style:none;padding:0;">';
    echo '<li style="margin:0 0 4px;"><strong style="display:inline-block;min-width:3.5em;">' . esc_html(number_format_i18n($added)) . '</strong> will be added</li>';
    if ($matched > 0) {
        echo '<li style="margin:0 0 4px;"><strong style="display:inline-block;min-width:3.5em;">' . esc_html(number_format_i18n($matched)) . '</strong> match a customer you already have</li>';
    }
    if ($skipped > 0) {
        echo '<li style="margin:0 0 4px;"><strong style="display:inline-block;min-width:3.5em;">' . esc_html(number_format_i18n($skipped)) . '</strong> have a name and nothing else, and will be skipped</li>';
    }
    echo '</ul>';

    if (!empty($plan['samples'])) {
        echo '<p style="margin-bottom:4px;"><strong>The first few, as they will be saved:</strong></p>';
        // Wrapped so it SCROLLS on a narrow screen instead of stacking. The
        // admin stylesheet's stacking drops the header row, and a column of
        // bare values with no headings is worse than a sideways scroll.
        echo '<div style="overflow-x:auto;margin-bottom:14px;">';
        echo '<table class="widefat striped paintops-import-table" style="min-width:560px;max-width:720px;"><thead><tr>';
        echo '<th>Name</th><th>Email</th><th>Phone</th><th>Address</th>';
        echo '</tr></thead><tbody>';
        foreach ($plan['samples'] as $s) {
            echo '<tr>';
            echo '<td>' . esc_html(trim($s['first_name'] . ' ' . $s['last_name'])) . '</td>';
            echo '<td>' . esc_html($s['email']) . '</td>';
            echo '<td>' . esc_html($s['phone']) . '</td>';
            echo '<td>' . esc_html(trim($s['address'] . ' ' . $s['city'] . ' ' . $s['state'] . ' ' . $s['zip'])) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    if ($skipped > 0 && !empty($plan['skipped_rows'])) {
        echo '<p style="margin-bottom:4px;"><strong>Some of the rows that will be skipped:</strong></p>';
        echo '<div style="overflow-x:auto;margin-bottom:8px;">';
        echo '<table class="widefat striped paintops-import-table" style="min-width:420px;max-width:520px;"><tbody>';
        foreach (array_slice($plan['skipped_rows'], 0, 3) as $row) {
            echo '<tr><td style="width:90px;">row ' . (int) $row['line'] . '</td>';
            echo '<td>' . esc_html($row['name'] !== '' ? $row['name'] : '(no name)') . '</td>';
            echo '<td class="description">' . esc_html($row['reason']) . '</td></tr>';
        }
        echo '</tbody></table></div>';

        $dl = wp_nonce_url(
            add_query_arg(['paintops_import_dl' => 'skipped'], admin_url('admin.php?page=paintops-settings')),
            'paintops_import_skipped'
        );
        echo '<p><a class="button" href="' . esc_url($dl) . '">Download the ' . esc_html(number_format_i18n($skipped)) . ' skipped rows</a></p>';
        echo '<p class="description" style="margin-top:2px;">Fix them in your spreadsheet and import that file afterwards. Nothing is lost by importing the rest now.</p>';
    }

    echo '<form method="post" style="margin-top:16px;">';
    echo paintops_nonce_field('paintops_import_run', 'paintops_import_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
    echo '<input type="hidden" name="paintops_import_token" value="' . esc_attr($token) . '">';
    // INDEX => FIELD, which is the shape the engine uses. Written back out
    // as field => index because that is the shape the FORM uses, and
    // paintops_import_read_map_post() inverts it again on the way in. Getting
    // this backwards posted paintops_import_map[0]=0 for every column, which
    // read back as an empty mapping and lost the painter's choices silently
    // between the preview and the import.
    foreach ((array) $state['map'] as $index => $field) {
        echo '<input type="hidden" name="paintops_import_map[' . esc_attr($field) . ']" value="' . (int) $index . '">';
    }
    echo '<input type="hidden" name="paintops_import_keep_extra" value="' . (!empty($state['keep_extra']) ? '1' : '0') . '">';

    // START FRESH, offered only on an install with no work in it. See
    // paintops_import_can_start_fresh() for why the test is "is there any
    // job, quote or invoice" rather than "are there few customers".
    $existing = paintops_import_start_fresh_count();
    if ($existing > 0 && paintops_import_can_start_fresh()) {
        echo '<p style="margin:0 0 4px;"><strong>You have ' . esc_html(number_format_i18n($existing)) . ' customers already.</strong></p>';
        echo '<label style="display:block;margin:0 0 4px;"><input type="checkbox" name="paintops_import_fresh" value="1"> Delete them first and start from this file</label>';
        echo '<p class="description" style="margin:2px 0 12px;">For a new install with test entries in it. This is offered because you have no jobs, quotes or invoices yet, so there is no real work to lose. It stops being offered the moment you create your first job.</p>';
    } elseif ($existing > 0) {
        echo '<p class="description" style="margin:0 0 12px;">Your ' . esc_html(number_format_i18n($existing)) . ' existing customers are kept. This import adds to them.</p>';
    }

    if ($matched > 0) {
        echo '<p style="margin-bottom:4px;"><strong>For the ' . esc_html(number_format_i18n($matched)) . ' that already exist:</strong></p>';
        foreach (paintops_import_duplicate_modes() as $mode => $label) {
            echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="paintops_import_dupe" value="' . esc_attr($mode) . '"' . checked($mode, 'skip', false) . '> ' . esc_html($label) . '</label>';
        }
        echo '<p class="description" style="margin-top:2px;">There is no option to overwrite. An older export would replace good current details with out of date ones, and you would not find out until you called a disconnected number.</p>';
    }

    echo '<div class="paintops-notice is-warning" style="margin:16px 0;"><p><strong>Check the columns above before you import.</strong> A column matched to the wrong field puts the wrong data on your customer records. If that happens, Undo removes the whole import.</p></div>';

    if ($added > 0) {
        echo '<p><button type="submit" class="button button-primary" name="paintops_import_step" value="run">Import ' . esc_html(number_format_i18n($added)) . ' customers</button> ';
    } else {
        echo '<p><em>Nothing in this file would be added.</em> ';
    }
    echo '<button type="submit" class="button" name="paintops_import_step" value="cancel">Start over</button></p>';
    echo '</form>';
}

/* ---- After ---------------------------------------------------------- */

function paintops_import_render_done(): void {
    $r = (array) $GLOBALS['paintops_import_result'];

    echo '<div class="notice notice-success" style="margin:0 0 12px;padding:8px 12px;"><p style="margin:0;"><strong>' . esc_html(number_format_i18n((int) $r['added'])) . ' customers imported.</strong></p></div>';

    $lines = [];
    if ((int) ($r['wiped'] ?? 0) > 0) {
        $lines[] = number_format_i18n((int) $r['wiped']) . ' customers were removed first, because you chose to start from this file.';
    }
    if ((int) $r['filled'] > 0) {
        $lines[] = number_format_i18n((int) $r['filled']) . ' existing customers had blank details filled in.';
    } elseif ((int) $r['matched'] > 0) {
        $lines[] = number_format_i18n((int) $r['matched']) . ' rows matched customers you already had and were left alone.';
    }
    if ((int) $r['skipped'] > 0) {
        $lines[] = number_format_i18n((int) $r['skipped']) . ' rows were skipped.';
    }
    foreach ($lines as $line) {
        echo '<p class="description" style="margin:2px 0;">' . esc_html($line) . '</p>';
    }

    echo '<p style="margin-top:12px;"><a class="button" href="' . esc_url(paintops_app_url(['customers' => 1])) . '">Go to Customers</a></p>';
}

/* ---- Past imports --------------------------------------------------- */

/**
 * What has been imported, with Undo.
 *
 * No time limit on Undo. It is a foreign key check rather than a transaction,
 * so it is exactly as safe a month later as a minute later.
 */
function paintops_import_render_history(): void {
    $rows = paintops_import_history(10);
    if (empty($rows)) {
        return;
    }

    echo '<h3 style="margin:22px 0 6px;">Imports so far</h3>';
    echo '<div style="overflow-x:auto;">';
    echo '<table class="widefat striped paintops-import-table" style="min-width:520px;max-width:820px;"><thead><tr>';
    echo '<th>File</th><th>When</th><th>Added</th><th></th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $undone = paintops_import_is_undone($row);
        echo '<tr>';
        echo '<td>' . esc_html($row->filename !== '' ? $row->filename : 'Untitled') . '</td>';
        echo '<td>' . esc_html(paintops_fmt_date(strtotime((string) $row->created_at))) . '</td>';
        echo '<td>' . esc_html(number_format_i18n((int) $row->rows_added)) . '</td>';
        echo '<td>';
        if ($undone) {
            $note = number_format_i18n((int) $row->undone_count) . ' removed';
            if ((int) $row->undone_kept > 0) {
                $note .= ', ' . number_format_i18n((int) $row->undone_kept) . ' kept';
            }
            echo '<span class="description">Undone. ' . esc_html($note) . '</span>';
        } elseif ((int) $row->rows_added > 0) {
            echo '<form method="post" style="margin:0;" onsubmit="return confirm(' . esc_attr(wp_json_encode('Remove the ' . number_format_i18n((int) $row->rows_added) . ' customers this import added? Any that now have jobs will be kept.')) . ');">';
            echo paintops_nonce_field('paintops_import_undo', 'paintops_import_nonce', true, false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns escaped markup
            echo '<input type="hidden" name="paintops_import_id" value="' . (int) $row->id . '">';
            echo '<button type="submit" class="button button-small" name="paintops_import_step" value="undo">Undo</button>';
            echo '</form>';
        }
        echo '</td></tr>';
    }

    echo '</tbody></table></div>';
}

/* =====================================================================
 * THE HANDLER
 * ===================================================================== */

/**
 * Read the POST and set up whichever screen comes next.
 *
 * Runs before the Settings page draws anything, so a step can redirect or
 * change what renders. Every branch checks its own nonce and the capability
 * before it touches a file or the database.
 */
function paintops_import_handle_post(): void {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- every branch below checks its own nonce as its first act
    if (!isset($_POST['paintops_import_step'])) {
        return;
    }
    if (!paintops_user_can_manage()) {
        return;
    }

    $step = sanitize_key(wp_unslash($_POST['paintops_import_step']));
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    switch ($step) {
        case 'upload':
            paintops_import_do_upload();
            break;
        case 'preview':
            paintops_import_do_preview();
            break;
        case 'run':
            paintops_import_do_run();
            break;
        case 'undo':
            paintops_import_do_undo();
            break;
        case 'cancel':
            paintops_import_do_cancel();
            break;
    }
}
add_action('admin_init', 'paintops_import_handle_post', 20);

/**
 * Step 1: take the file, read it, and set up the mapping screen.
 */
function paintops_import_do_upload(): void {
    check_admin_referer('paintops_import_upload', 'paintops_import_nonce');

    if (empty($_FILES['paintops_import_file']) || !is_array($_FILES['paintops_import_file'])) {
        paintops_import_error('No file arrived. Please choose a CSV file and try again.');
        return;
    }

    $file = $_FILES['paintops_import_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the individual members are validated below and the path is never echoed

    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        paintops_import_error('That file did not finish uploading. Please try again.');
        return;
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        paintops_import_error('That upload could not be read.');
        return;
    }

    // The TYPE comes from wp_check_filetype(), never from the name, and the
    // real test is whether the parser below can make sense of it.
    $name  = (string) ($file['name'] ?? 'import.csv');
    $check = wp_check_filetype($name, ['csv' => 'text/csv', 'txt' => 'text/plain']);
    if (empty($check['ext'])) {
        paintops_import_error('That is not a CSV file. Most spreadsheet programs can save one with File, then Save As, then CSV.');
        return;
    }

    $read = paintops_import_read_csv((string) $file['tmp_name']);
    if (is_wp_error($read)) {
        paintops_import_error($read->get_error_message());
        return;
    }
    if (empty($read['rows'])) {
        paintops_import_error('That file has column headings but no rows under them.');
        return;
    }

    $token = paintops_import_stash((string) $file['tmp_name'], $name);
    if ($token === '') {
        paintops_import_error('That file could not be stored while you match the columns. Check that the plugin can write to its uploads folder.');
        return;
    }

    // Three real values per column for the mapping screen, so a wrong guess is
    // visible immediately instead of at the end.
    $samples = [];
    foreach ($read['headers'] as $i => $unused) {
        $vals = [];
        foreach (array_slice($read['rows'], 0, 8) as $row) {
            $v = isset($row[$i]) ? trim((string) $row[$i]) : '';
            if ($v !== '' && !in_array($v, $vals, true)) {
                $vals[] = $v;
            }
            if (count($vals) >= 3) {
                break;
            }
        }
        $samples[(int) $i] = $vals;
    }

    $GLOBALS['paintops_import_map'] = [
        'token'   => $token,
        'name'    => $name,
        'headers' => $read['headers'],
        'guess'   => paintops_import_guess_map($read['headers']),
        'samples' => $samples,
        'rows'    => count($read['rows']),
    ];
}

/**
 * Step 2: apply the mapping and work out what would happen.
 */
function paintops_import_do_preview(): void {
    check_admin_referer('paintops_import_map', 'paintops_import_nonce');

    $state = paintops_import_reload();
    if ($state === null) {
        return;
    }

    $map        = paintops_import_read_map_post();
    $keep_extra = !empty($_POST['paintops_import_keep_extra']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above

    if (empty($map)) {
        paintops_import_error('Please match at least one column before carrying on.');
        $GLOBALS['paintops_import_map'] = $state['map_screen'];
        return;
    }

    $plan = paintops_import_plan($state['rows'], $map, $state['headers'], $keep_extra);

    // The skipped rows go in a transient so the download link on the next
    // screen has something to hand back without re-reading the file.
    set_transient('paintops_import_skipped_' . get_current_user_id(), $plan['skipped_rows'], HOUR_IN_SECONDS);

    $GLOBALS['paintops_import_preview'] = [
        'token'      => $state['token'],
        'name'       => $state['name'],
        'map'        => $map,
        'keep_extra' => $keep_extra,
        'plan'       => $plan,
    ];
}

/**
 * Step 3: write it.
 */
function paintops_import_do_run(): void {
    check_admin_referer('paintops_import_run', 'paintops_import_nonce');

    $state = paintops_import_reload();
    if ($state === null) {
        return;
    }

    $map        = paintops_import_read_map_post();
    $keep_extra = !empty($_POST['paintops_import_keep_extra']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
    $dupe       = isset($_POST['paintops_import_dupe']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
        ? sanitize_key(wp_unslash($_POST['paintops_import_dupe']))
        : 'skip';

    if (empty($map)) {
        paintops_import_error('The column matching was lost. Please start again.');
        return;
    }

    // Ticked box, capability, nonce, AND the safety test run again right here.
    // The page could have been sitting open while a job was created in
    // another tab, and paintops_import_start_fresh() refuses in that case
    // rather than taking the form's word for it.
    $wiped = 0;
    if (!empty($_POST['paintops_import_fresh'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
        $n = paintops_import_start_fresh();
        if ($n < 0) {
            paintops_import_error('Your customers were left alone. There are now jobs, quotes or invoices on this site, so starting from an empty list is no longer offered. The import below did not run; please look at it again.');
            return;
        }
        $wiped = $n;
    }

    $result = paintops_import_run($state['rows'], $map, $state['headers'], $keep_extra, $dupe, $state['name']);
    $result['wiped'] = $wiped;

    // The file has done its job. It goes now rather than waiting for the
    // sweep, because it holds real customer names.
    paintops_import_stash_clear($state['token']);
    delete_transient('paintops_import_skipped_' . get_current_user_id());

    $GLOBALS['paintops_import_result'] = $result;
}

/**
 * Undo.
 */
function paintops_import_do_undo(): void {
    check_admin_referer('paintops_import_undo', 'paintops_import_nonce');

    $id = isset($_POST['paintops_import_id']) ? (int) $_POST['paintops_import_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
    if ($id <= 0) {
        return;
    }

    $out = paintops_import_undo($id);

    $msg = number_format_i18n((int) $out['removed']) . ' imported customers removed.';
    if ((int) $out['kept'] > 0) {
        $msg .= ' ' . number_format_i18n((int) $out['kept']) . ' were kept because they now have jobs or quote requests attached.';
    }
    $GLOBALS['paintops_import_notice'] = $msg;
}

/**
 * Start over.
 */
function paintops_import_do_cancel(): void {
    // Either nonce is acceptable here: both Start over buttons abandon the
    // same upload, and the only thing this does is delete the painter's own
    // half-finished file.
    if (!wp_verify_nonce(paintops_import_posted_nonce(), 'paintops_import_map')
        && !wp_verify_nonce(paintops_import_posted_nonce(), 'paintops_import_run')) {
        return;
    }

    $token = isset($_POST['paintops_import_token']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the lines above
        ? sanitize_text_field(wp_unslash($_POST['paintops_import_token']))
        : '';

    if ($token !== '') {
        paintops_import_stash_clear($token);
    }
    delete_transient('paintops_import_skipped_' . get_current_user_id());
}

/* ---- Handler helpers ------------------------------------------------ */

function paintops_import_posted_nonce(): string {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this IS the nonce reader
    return isset($_POST['paintops_import_nonce']) ? sanitize_text_field(wp_unslash($_POST['paintops_import_nonce'])) : '';
}

/**
 * Re-read the stashed file for a step that needs its rows.
 *
 * Re-read rather than carried in the session, so the rows the import writes
 * are the rows in the painter's actual file and not a copy that could have
 * been tampered with on the way through a form.
 */
function paintops_import_reload(): ?array {
    $token = isset($_POST['paintops_import_token']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce
        ? sanitize_text_field(wp_unslash($_POST['paintops_import_token']))
        : '';

    $stash = paintops_import_stash_get($token);
    if ($stash === null) {
        paintops_import_error('That upload has expired. Please choose your file again.');
        return null;
    }

    $read = paintops_import_read_csv((string) $stash['path']);
    if (is_wp_error($read)) {
        paintops_import_error($read->get_error_message());
        return null;
    }

    return [
        'token'   => $stash['token'],
        'name'    => (string) $stash['name'],
        'headers' => $read['headers'],
        'rows'    => $read['rows'],
    ];
}

/**
 * The posted mapping as column index => field, dropping anything unset.
 *
 * INVERTED ON PURPOSE. The form posts field => column because that is the
 * shape of the screen, one row per PaintClarity field. The engine wants
 * column => field because it walks the row. Inverting here means two fields
 * cannot claim the same column, which is the one thing a painter could do on
 * that screen that would quietly write the same value twice.
 */
function paintops_import_read_map_post(): array {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce
    $raw = isset($_POST['paintops_import_map']) && is_array($_POST['paintops_import_map'])
        ? wp_unslash($_POST['paintops_import_map'])
        : [];

    $fields = paintops_import_fields();
    $map    = [];

    foreach ($raw as $field => $index) {
        $field = sanitize_key($field);
        $index = (int) $index;
        if ($index < 0 || !isset($fields[$field])) {
            continue;
        }
        // First field wins a contested column. The alternative, letting the
        // last one win, would silently discard the choice nearer the top of
        // the screen, which is the one they made first.
        if (isset($map[$index])) {
            continue;
        }
        $map[$index] = $field;
    }

    return $map;
}

/**
 * Show a problem on the next render.
 */
function paintops_import_error(string $message): void {
    $GLOBALS['paintops_import_error'] = $message;
}

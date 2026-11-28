<?php
/*
Included File: Resource Links
Description: Allows admins to post external resource links for PaintClarity.
Version: 1.0.2
Author: PaintClarity
*/

if (!defined('ABSPATH')) {
    exit;
}

function paintops_register_resource_post_type() {
    $args = [
        'labels' => [
            'name' => 'Resources',
            'singular_name' => 'Resource',
            'add_new_item' => 'Add New Resource',
            'edit_item' => 'Edit Resource'
        ],
        'public' => false,
        'show_ui' => true,
        'show_in_menu' => false,
        'capability_type' => 'post',
        'capabilities' => [
            'create_posts' => 'manage_options',
        ],
        'map_meta_cap' => true,
        'supports' => ['title'],
    ];
    register_post_type('paintops_resource', $args);
}
add_action('init', 'paintops_register_resource_post_type');

function paintops_add_meta_boxes() {
    add_meta_box('paintops_resource_url', 'Resource URL', 'paintops_url_meta_box', 'paintops_resource', 'normal', 'default');
}
add_action('add_meta_boxes', 'paintops_add_meta_boxes');

function paintops_url_meta_box($post) {
    paintops_nonce_field('paintops_save_resource_url', 'paintops_resource_nonce');
    $value = get_post_meta($post->ID, '_paintops_resource_url', true);
    echo '<input type="url" name="rl_url" style="width:100%" value="' . esc_attr($value) . '" aria-label="Resource URL" required />';
}

function paintops_save_meta_box_data($post_id) {
    if (!isset($_POST['paintops_resource_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['paintops_resource_nonce'])), 'paintops_save_resource_url')) {
        return;
    }

    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }

    if (!current_user_can('edit_post', $post_id)) {
        return;
    }

    if (array_key_exists('rl_url', $_POST)) {
        update_post_meta($post_id, '_paintops_resource_url', esc_url_raw(wp_unslash($_POST['rl_url'])));
    }
}
add_action('save_post_paintops_resource', 'paintops_save_meta_box_data');

/**
 * If a resource URL points at a YouTube or Vimeo video, return the
 * matching embeddable player URL so it can be dropped straight into an
 * <iframe>. Returns '' for anything else (a PDF, a supplier's site,
 * etc.), which just keeps behaving as a plain link.
 */
function paintops_get_embed_url(string $url): string {
    $url = trim($url);

    if ($url === '') {
        return '';
    }

    if (
        preg_match('~youtube\.com/watch\?v=([A-Za-z0-9_-]{6,})~i', $url, $m) ||
        preg_match('~youtube\.com/shorts/([A-Za-z0-9_-]{6,})~i', $url, $m) ||
        preg_match('~youtube\.com/embed/([A-Za-z0-9_-]{6,})~i', $url, $m) ||
        preg_match('~youtu\.be/([A-Za-z0-9_-]{6,})~i', $url, $m)
    ) {
        return 'https://www.youtube.com/embed/' . $m[1];
    }

    if (preg_match('~vimeo\.com/(?:video/)?(\d+)~i', $url, $m)) {
        return 'https://player.vimeo.com/video/' . $m[1];
    }

    return '';
}

/**
 * Seed a starter set of Resources so painters (especially new ones)
 * aren't looking at an empty list on day one. Runs once per site,
 * gated by the paintops_resources_seeded option, checked before this
 * even runs, and every seeded row is a normal paintops_resource post, so
 * it's just as editable or deletable as anything a user adds
 * themselves. If someone deletes one, it will not come back.
 *
 * Called from paintops_install() (see paintops.php), which itself
 * re-runs on every version bump via paintops_maybe_install_or_upgrade(),
 * so this reaches already-active sites too, not just fresh installs.
 */
function paintops_seed_default_resources(): void {
    if (get_option('paintops_resources_seeded')) {
        return;
    }

    $defaults = [
        ['title' => 'Best Way To Paint Doors With Sprayer', 'url' => 'https://www.youtube.com/watch?v=WuowOng-mZs'],
        ['title' => '3 Ways to Fix ANY Sized Drywall Hole', 'url' => 'https://www.youtube.com/watch?v=WWkNq_TGmhw'],
        ['title' => '5 Rules That Make or Break Painters', 'url' => 'https://www.youtube.com/watch?v=XLKxntL_0GQ'],
        ['title' => 'Multiple Useful Drywall Tips', 'url' => 'https://www.youtube.com/@vancouvercarpenter'],
        ['title' => '10 Steps Painting A Room FAST and EASY', 'url' => 'https://www.youtube.com/watch?v=Fz1hobau6IM'],
        ['title' => '12 Mistakes That Lose Sales', 'url' => 'https://www.youtube.com/watch?v=89zMhoNU880'],
        ['title' => 'OSHA: Chemicals and Other Hazards in Painting', 'url' => 'https://www.osha.gov/sites/default/files/2019-04/Chemicals_in_Painting_Materials.pdf'],
        ['title' => 'Getting the Most out of PaintClarity', 'url' => 'https://paintclarity.com/getting-the-most-out-of-paintclarity/'],
        ['title' => 'PaintClarity Recommended Tools & Supplies (may include affiliate links)', 'url' => 'https://paintclarity.com/paint-tools-supplies/'],
        ['title' => 'PaintClarity Software Tutorial', 'url' => 'https://paintclarity.com/tutorial/'],
    ];

    foreach ($defaults as $item) {
        $post_id = wp_insert_post([
            'post_title'  => $item['title'],
            'post_type'   => 'paintops_resource',
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
        ]);

        if ($post_id && !is_wp_error($post_id)) {
            update_post_meta($post_id, '_paintops_resource_url', esc_url_raw($item['url']));
        }
    }

    update_option('paintops_resources_seeded', 1);
}

/**
 * One-time cleanup of the "12 Mistakes That Loose Sales" seed typo
 * (Mike 2026-09-14).
 *
 * The seed array above has said "Lose" for a while, so a NEW install has
 * only ever had the correct title (verified on a clean install: 10 seeded
 * resources, correct spelling). But paintops_seed_default_resources() is
 * gated by the paintops_resources_seeded option and never re-runs, so a
 * site seeded BEFORE the array was corrected still carries the misspelled
 * row, and a site that somehow seeded twice carries both.
 *
 * This is deliberately narrow. It only ever touches a paintops_resource
 * whose title is EXACTLY the old misspelling, so a resource the owner
 * added or renamed themselves is never in scope:
 *   - if a correctly spelled row already exists, the misspelled one is
 *     moved to TRASH, not force-deleted, so it is recoverable;
 *   - otherwise the title is corrected in place, which keeps the post id,
 *     its URL meta and its position in the list.
 *
 * Runs once per site, gated by paintops_resources_typo_fixed, from
 * paintops_install(), which re-runs on every version bump.
 */
function paintops_fix_resource_title_typo(): void {
    if (get_option('paintops_resources_typo_fixed')) {
        return;
    }

    $wrong   = '12 Mistakes That Loose Sales';
    $correct = '12 Mistakes That Lose Sales';

    $all = get_posts([
        'post_type'        => 'paintops_resource',
        'post_status'      => 'any',
        'numberposts'      => -1,
        'suppress_filters' => false,
    ]);

    $bad = [];
    $has_correct = false;
    foreach ($all as $post) {
        $title = trim((string) $post->post_title);
        if ($title === $wrong) {
            $bad[] = $post;
        } elseif ($title === $correct && $post->post_status !== 'trash') {
            $has_correct = true;
        }
    }

    foreach ($bad as $post) {
        if ($has_correct) {
            wp_trash_post($post->ID);
        } else {
            wp_update_post(['ID' => $post->ID, 'post_title' => $correct]);
            // Only the FIRST one is promoted to the correct title; if a site
            // somehow holds several, the rest are duplicates of it.
            $has_correct = true;
        }
    }

    update_option('paintops_resources_typo_fixed', 1);
}

/**
 * One-time repair of the two seeded Resource links that still pointed at
 * pre-rename URLs (Mike 2026-09-21, found by checking ?resources=1 on a
 * fresh install).
 *
 * Both 404'd. paintclarity.com/paintops-tutorial/ and
 * paintclarity.com/getting-the-most-out-of-paintops/ were written before
 * the PaintOps to PaintClarity rename and were never updated, so every
 * site seeded since has carried two dead links on the crew's Resources
 * page. The seed array above is now correct, but
 * paintops_seed_default_resources() is gated by paintops_resources_seeded
 * and never re-runs, so an existing site would keep the dead ones forever.
 *
 * DELIBERATELY NARROW, same principle as the typo fix above: a row is
 * only touched when its stored URL is EXACTLY the old dead one. If the
 * owner edited that link themselves, pointed it somewhere else, or
 * deleted the row, nothing here applies to them. The title is left alone
 * in every case; only the URL meta moves.
 *
 * Runs once per site, gated by paintops_resource_urls_fixed, from
 * paintops_install(), which re-runs on every version bump.
 */
function paintops_fix_resource_stale_urls(): void {
    if (get_option('paintops_resource_urls_fixed')) {
        return;
    }

    $moves = [
        'https://paintclarity.com/paintops-tutorial/'
            => 'https://paintclarity.com/tutorial/',
        'https://paintclarity.com/getting-the-most-out-of-paintops/'
            => 'https://paintclarity.com/getting-the-most-out-of-paintclarity/',
    ];

    $all = get_posts([
        'post_type'        => 'paintops_resource',
        'post_status'      => 'any',
        'numberposts'      => -1,
        'suppress_filters' => false,
    ]);

    foreach ($all as $post) {
        $url = trim((string) get_post_meta($post->ID, '_paintops_resource_url', true));
        if ($url !== '' && isset($moves[$url])) {
            update_post_meta($post->ID, '_paintops_resource_url', esc_url_raw($moves[$url]));
        }
    }

    update_option('paintops_resource_urls_fixed', 1);
}

/**
 * One-time rebrand of existing resource-link titles from "PaintOps" to
 * "PaintClarity" (Mike 2026-09-12). New installs already seed PaintClarity
 * titles (see the defaults above); this catches sites whose resource links
 * were seeded before the rebrand, so an owner upgrading into 1.0.298+ has the
 * old "PaintOps ..." names cleaned up for them. Runs once per site (gated by
 * the paintops_resources_rebranded option) from paintops_install(), which
 * re-runs on every version bump. Only the post title is touched; the URLs keep
 * their existing path slugs, and any resource whose title a user set without
 * "PaintOps" in it is left alone.
 */
function paintops_rebrand_resource_titles(): void {
    if (get_option('paintops_resources_rebranded')) {
        return;
    }

    $ids = get_posts([
        'post_type'        => 'paintops_resource',
        'post_status'      => 'any',
        'numberposts'      => -1,
        'fields'           => 'ids',
        'suppress_filters' => true,
    ]);

    foreach ((array) $ids as $pid) {
        $title = (string) get_the_title((int) $pid);
        if ($title !== '' && strpos($title, 'PaintOps') !== false) {
            wp_update_post([
                'ID'         => (int) $pid,
                'post_title' => str_replace('PaintOps', 'PaintClarity', $title),
            ]);
        }
    }

    update_option('paintops_resources_rebranded', 1);
}

function paintops_display_resources() {
    paintops_resource_assets();
    if (isset($_POST['rl_submit_url']) && current_user_can('manage_options')
        && (!function_exists('paintops_once_check') || paintops_once_check())) { // a resent form added the link twice (2026-10-26)
        check_admin_referer('paintops_add_resource', 'paintops_resource_form_nonce');

        $title = isset($_POST['rl_title']) ? sanitize_text_field(wp_unslash($_POST['rl_title'])) : '';
        $url = isset($_POST['rl_url']) ? esc_url_raw(wp_unslash($_POST['rl_url'])) : '';

        if ($title && $url) {
            $post_id = wp_insert_post([
                'post_title' => $title,
                'post_type' => 'paintops_resource',
                'post_status' => 'publish',
                'post_author' => get_current_user_id(),
            ]);

            if ($post_id && !is_wp_error($post_id)) {
                update_post_meta($post_id, '_paintops_resource_url', $url);
                echo '<div class="notice notice-success"><p>Resource added.</p></div>';
            }
        }
    }

    // Read-only display filters for the public resources list (a search
    // box and two sort links, like any WP search form). They change what
    // is SHOWN, never any state, and orderby/order are reduced to fixed
    // whitelists directly below; a nonce would only break bookmarked and
    // shared filter URLs. The state-changing branch above DOES verify its
    // nonce (check_admin_referer) plus manage_options before writing.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $search_term = isset($_GET['rl_search']) ? sanitize_text_field(wp_unslash($_GET['rl_search'])) : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $orderby = isset($_GET['rl_orderby']) ? sanitize_key(wp_unslash($_GET['rl_orderby'])) : 'date';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $order = isset($_GET['rl_order']) ? strtoupper(sanitize_key(wp_unslash($_GET['rl_order']))) : 'DESC';

    if (!in_array($orderby, ['date', 'title'], true)) {
        $orderby = 'date';
    }

    if (!in_array($order, ['ASC', 'DESC'], true)) {
        $order = 'DESC';
    }

    $output = '';

    if (current_user_can('manage_options')) {
        $output .= '<button type="button" onclick="document.getElementById(\'rl-admin-form\').classList.toggle(\'hidden\');" class="paintops-btn paintops-btn-primary" style="margin-top:20px;margin-bottom:10px;">+ New Resource</button>';
        $output .= '<div id="rl-admin-form" class="hidden rl-admin-form-card"><form method="POST">';
        $output .= paintops_nonce_field('paintops_add_resource', 'paintops_resource_form_nonce', true, false);
        $output .= function_exists('paintops_once_field') ? paintops_once_field() : ''; // one render, one save (2026-10-26)
        $output .= '<input type="text" name="rl_title" placeholder="Title" aria-label="Resource title" required />';
        $output .= '<input type="url" name="rl_url" placeholder="https://example.com" aria-label="Resource URL" required />';
        $output .= '<button type="submit" class="paintops-btn paintops-btn-primary" name="rl_submit_url" style="margin-top:6px;">Add Resource</button>';
        $output .= '</form></div>';
    }

    // AI resource suggestions, admin only, Pro + AI configured. Suggests
    // learning resources tailored to the shop's job history; every link is
    // a live search we build (no dead/hallucinated URLs), and admins can
    // save any pick as a permanent Resource.
    if (current_user_can('manage_options')
        && function_exists('paintops_ai_ready') && paintops_ai_ready()) {

        $rl_ai_cfg = wp_json_encode([
            'ajax'     => admin_url('admin-ajax.php'),
            'genNonce' => wp_create_nonce('paintops_ai_resource_suggestions'),
        ]);

        ob_start();
        ?>
var genBtn=document.getElementById('rl-ai-generate');
if(!genBtn){return;}
var panel=document.getElementById('rl-ai-panel');
var listEl=document.getElementById('rl-ai-list');
var statusEl=document.getElementById('rl-ai-status');
var loaded=false;
function esc(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;}
var TYPE_LABELS={video:'Video',training:'Training',certification:'Certification',documentation:'Documentation',safety:'Safety'};
function render(items){
  listEl.innerHTML='';
  var order=['video','training','certification','documentation','safety'];
  var groups={};
  items.forEach(function(it){(groups[it.type]=groups[it.type]||[]).push(it);});
  order.forEach(function(t){
    var arr=groups[t];if(!arr||!arr.length){return;}
    var h=document.createElement('h4');h.className='rl-ai-group';h.textContent=TYPE_LABELS[t]||t;listEl.appendChild(h);
    arr.forEach(function(it){
      var card=document.createElement('div');card.className='rl-ai-card';
      var isVid=(t==='video');
      var primaryUrl=isVid?it.youtube_url:it.web_url;
      var primaryLabel=isVid?'▶ Search YouTube':'🔍 Search the web';
      var altUrl=isVid?it.web_url:it.youtube_url;
      var altLabel=isVid?'Web search':'YouTube';
      var src=it.source?(' <span class="rl-ai-src">'+esc(it.source)+'</span>'):'';
      card.innerHTML='<div class="rl-ai-card-h"><span class="rl-ai-badge rl-ai-badge-'+esc(t)+'">'+esc(TYPE_LABELS[t]||t)+'</span> <strong>'+esc(it.title)+'</strong>'+src+'</div>'+
        '<p class="rl-ai-why">'+esc(it.why)+'</p>'+
        '<div class="rl-ai-actions">'+
          '<a class="paintops-btn paintops-btn-secondary rl-ai-mini" target="_blank" rel="noopener" href="'+esc(primaryUrl)+'">'+primaryLabel+'</a>'+
          '<a class="rl-ai-altlink" target="_blank" rel="noopener" href="'+esc(altUrl)+'">'+altLabel+'</a>'+
        '</div>';
      listEl.appendChild(card);
    });
  });
}
function load(){
  loaded=true;statusEl.textContent='Reading your job history and thinking… up to 30s.';statusEl.className='rl-ai-status busy';listEl.innerHTML='';genBtn.disabled=true;
  var fd=new FormData();fd.append('action','paintops_ai_resource_suggestions');fd.append('nonce',CFG.genNonce);
  fetch(CFG.ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(res){
    genBtn.disabled=false;
    if(!res||!res.success){loaded=false;statusEl.className='rl-ai-status err';statusEl.textContent=(res&&res.data&&res.data.message)||'Something went wrong.';return;}
    var items=(res.data&&res.data.suggestions)||[];
    if(!items.length){loaded=false;statusEl.className='rl-ai-status err';statusEl.textContent='No suggestions came back. Try again.';return;}
    statusEl.className='rl-ai-status';statusEl.textContent='Based on your job categories and recent job titles. Reopen and it stays; use the button again for a fresh set.';
    render(items);
  }).catch(function(){genBtn.disabled=false;loaded=false;statusEl.className='rl-ai-status err';statusEl.textContent='Could not reach the server.';});
}
genBtn.addEventListener('click',function(){
  var isOpen=!panel.classList.contains('hidden');
  if(isOpen&&loaded){load();return;}
  panel.classList.remove('hidden');
  if(!loaded){load();}
});
        <?php
        $rl_ai_js = (string) ob_get_clean();

        $output .= '<div class="rl-ai-suggest-wrap">';
        $output .= '<button type="button" id="rl-ai-generate" class="paintops-btn paintops-btn-secondary" style="margin-top:20px;margin-bottom:6px;">&#10024; Get Suggestions from AI</button>';
        $output .= '<div id="rl-ai-panel" class="rl-ai-panel hidden">';
        $output .= '<p class="rl-ai-intro">Learning resources tailored to your job history: technique videos, training &amp; certifications, and safety/manufacturer docs. Each link opens a live search (never a dead URL). Found a good one? Add it with <strong>+ New Resource</strong> above so your crew can see it.</p>';
        $output .= '<div id="rl-ai-status" class="rl-ai-status"></div>';
        $output .= '<div id="rl-ai-list" class="rl-ai-list"></div>';
        $output .= '</div></div>';

        // Dynamic (nonce + ajax URL config) JS, routed through the
        // scripts API instead of a printed <script> tag; prints with the
        // footer scripts, which is fine since it only wires up click
        // handlers on the markup appended to $output above.
        paintops_add_inline_script('(function(){var CFG=' . $rl_ai_cfg . ';' . $rl_ai_js . '})();');
    }

    $head = $output; // everything above the search toolbar (the add button, the AI box)
    $output .= '<form method="GET" class="rl-toolbar">';

    if (is_admin()) {
        $output .= '<input type="hidden" name="page" value="' . esc_attr(isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : 'paintops-resources') . '" />';
    } else {
        $output .= '<input type="hidden" name="resources" value="1" />';
        // On plain permalinks the app page is ?page_id=N, and a GET form
        // replaces the whole query string, so Sort used to land on the
        // front page (found by a reviewer 2026-10-19). Carry the page.
        $rl_page_id = function_exists('paintops_get_app_page_id') ? (int) paintops_get_app_page_id() : 0;
        if ($rl_page_id > 0 && (string) get_option('permalink_structure') === '') {
            $output .= '<input type="hidden" name="page_id" value="' . (int) $rl_page_id . '" />';
        }
    }

    $output .= '<input type="text" name="rl_search" value="' . esc_attr($search_term) . '" placeholder="' . esc_attr__('Search resources...', 'paintops') . '" aria-label="' . esc_attr__('Search resources', 'paintops') . '" />';
    $output .= '<select name="rl_orderby" aria-label="' . esc_attr__('Sort by', 'paintops') . '">';
    $output .= '<option value="date"' . selected($orderby, 'date', false) . '>' . esc_html__('Date', 'paintops') . '</option>';
    $output .= '<option value="title"' . selected($orderby, 'title', false) . '>' . esc_html__('Title', 'paintops') . '</option>';
    $output .= '</select>';
    $output .= '<select name="rl_order" aria-label="' . esc_attr__('Sort direction', 'paintops') . '">';
    $output .= '<option value="DESC"' . selected($order, 'DESC', false) . '>' . esc_html__('Descending', 'paintops') . '</option>';
    $output .= '<option value="ASC"' . selected($order, 'ASC', false) . '>' . esc_html__('Ascending', 'paintops') . '</option>';
    $output .= '</select>';
    $output .= '<button type="submit" class="button">' . esc_html__('Sort', 'paintops') . '</button>';
    $output .= '</form>';

    $args = [
        'post_type' => 'paintops_resource',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'orderby' => $orderby,
        'order' => $order,
    ];

    if (!empty($search_term)) {
        $args['s'] = $search_term;
    }

    $query = new WP_Query($args);

    if (!$query->have_posts()) {
        if ($search_term === '') {
            // Nothing to search yet: no search box, no sort menus, one plain
            // sentence (ease-of-use pass, 1.2.084).
            return $head . '<p class="po-empty-note">' . esc_html__('Nothing here yet. The office can add links and videos for the crew.', 'paintops') . '</p>';
        }
        return $output . '<p>' . esc_html__('No resources found.', 'paintops') . '</p>';
    }

    $output .= '<ul class="rl-resource-list">';
    while ($query->have_posts()) {
        $query->the_post();
        $post_id = get_the_ID();
        $url = esc_url(get_post_meta($post_id, '_paintops_resource_url', true));
        $title = esc_html(get_the_title());
        $embed_url = paintops_get_embed_url($url);

        $embed_id = 'rl-embed-' . (int) $post_id;

        $output .= '<li>';

        // A video has its own "Play here" button to indicate it opens
        // inline, anything else (a supplier site, a PDF, etc.) gets a
        // plain link icon instead, so it is clear at a glance it just
        // opens the link.
        if ($embed_url === '') {
            $output .= '<span class="rl-link-icon" aria-hidden="true">&#128279;</span> ';
        }

        $output .= "<a href='{$url}' target='_blank' rel='noopener'>{$title}</a>";

        if ($embed_url !== '') {
            $output .= '<div class="rl-resource-meta">';
            $output .= "<button type='button' class='button button-small rl-play-toggle' data-target='{$embed_id}' data-play='" . esc_attr__('Play here', 'paintops') . "' data-hide='" . esc_attr__('Hide player', 'paintops') . "'>&#9654; " . esc_html__('Play here', 'paintops') . "</button>";
            $output .= '</div>';
        }

        if ($embed_url !== '') {
            // No <iframe> is written here at all, just the URL, stashed
            // on the wrapper. The JS below creates a fresh <iframe> only
            // when "Play here" is clicked. An iframe with loading="lazy"
            // that starts out display:none (the .hidden class) never gets
            // picked up by the browser's lazy-load check, so it just sits
            // there forever the first time you open a second video,
            // building the <iframe> on click sidesteps that entirely.
            $output .= "<div id='{$embed_id}' class='rl-embed-wrap hidden' data-embed-src='" . esc_url($embed_url) . "'></div>";
        }

        $output .= '</li>';
    }
    $output .= '</ul>';
    wp_reset_postdata();

    return $output;
}
add_shortcode('paintops_resources', 'paintops_display_resources');

/**
 * The resource list's stylesheet and "Play here" click handler
 * (assets/css/resource-links.css, assets/js/resource-links.js).
 *
 * ONLY WHERE A LIST RENDERS (Mike 2026-10-03). These used to hang on
 * wp_head / wp_footer and admin_head / admin_footer unconditionally, so
 * every page of the site, and every wp-admin screen, loaded the two files
 * whether or not a resource list was on it (seen on an unrelated page of
 * creditwww.com). They are now enqueued from paintops_display_resources()
 * itself, which is the shortcode handler and the app's Resources page, so
 * they ship exactly where the markup they serve is. Late enqueues are
 * fine: the helpers register on demand and WordPress prints late styles
 * and scripts with the footer. The click handler is event-delegated on
 * document, so one copy serves any number of lists on a page, and repeat
 * enqueues are no-ops.
 */
function paintops_resource_assets(): void {
    paintops_enqueue_style('resource-links');
    paintops_enqueue_script('resource-links');
}

function paintops_add_custom_columns($columns) {
    $columns['rl_url'] = 'URL';
    $columns['author'] = 'Posted By';
    $columns['date'] = 'Date Posted';
    return $columns;
}
add_filter('manage_paintops_resource_posts_columns', 'paintops_add_custom_columns');

function paintops_custom_column_content($column, $post_id) {
    if ($column === 'rl_url') {
        $url = get_post_meta($post_id, '_paintops_resource_url', true);
        echo wp_kses($url ? '<a href="' . esc_url($url) . '" target="_blank">' . esc_html($url) . '</a>' : '-', paintops_kses_allowed_html(), paintops_kses_protocols());
    }
}
add_action('manage_paintops_resource_posts_custom_column', 'paintops_custom_column_content', 10, 2);

function paintops_sortable_columns($columns) {
    $columns['rl_url'] = 'rl_url';
    return $columns;
}
add_filter('manage_edit-paintops_resource_sortable_columns', 'paintops_sortable_columns');

function paintops_orderby_custom_column($query) {
    if (!is_admin() || !$query->is_main_query()) {
        return;
    }
    if ($query->get('orderby') === 'rl_url') {
        $query->set('meta_key', '_paintops_resource_url');
        $query->set('orderby', 'meta_value');
    }
}
add_action('pre_get_posts', 'paintops_orderby_custom_column');

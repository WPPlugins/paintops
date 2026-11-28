<?php

// Plugin Check / PHPCS: category-level exclusions with reasons.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
/**
 * PaintClarity AI Visualizer (Pro).
 *
 * The other half of the Color Visualizer. The Manual tab (color-visualizer.php)
 * is free and entirely local: the painter selects a surface and the browser
 * recolors it. This tab sends the photo and a description of the paint job to
 * the site's OWN OpenAI image model and gets back a repainted photograph, with
 * the model working out where the body, trim, door and so on are.
 *
 * WHAT LEAVES THE SITE, AND WHEN. Nothing, until the painter presses Render.
 * Then the photo, the color list and the painter's own notes go to OpenAI
 * under the key the site owner entered in Settings > AI, billed to that
 * owner's OpenAI account, and the finished image comes back to this server.
 * The Manual tab's promise (no pixel leaves the browser) is untouched: it
 * is a different tab with different code, and the readme says which is which.
 *
 * COLORS ARE FACTS, NAMES ARE NOMINATIVE (research 2026-09-28). The catalog
 * in assets/data/paint-colors.json carries brand, name, code and hex for
 * Sherwin-Williams and Benjamin Moore as plain data from two public
 * compilations, never fetched from the brand sites (their terms forbid
 * automated collection and commercial reuse of site content). Brand names
 * appear as plain text only, never as logos, and the sheet carries the
 * "colors are approximate, trademarks belong to their owners, not affiliated"
 * line. Keep it that way.
 *
 * THE INSTRUCTIONS BOX IS THE FEATURE (Mike 2026-09-28). On the tool this
 * was modelled on, the body color was chosen for you and there was no way
 * to say "and the stone wall too, in Alabaster". Here the color slots give
 * the model the structured part and the painter's free text goes into the
 * prompt verbatim after it, with any catalog color named in the text having
 * its hex appended, so the model is never guessing what a paint name looks
 * like.
 *
 * FREE BUILD. This file ships in the free build with only the teaser below
 * the first premium marker; everything that can talk to OpenAI is inside
 * the is__premium_only() block and is physically stripped. The JS is in the
 * @fs_premium_only delete list in paintops.php, and its enqueue sits inside
 * the block for that reason.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * The tab strip both tabs share. Lives here rather than in
 * color-visualizer.php so that file keeps its "entirely local" header true.
 *
 * $active is 'ai' or 'manual'. The AI tab is first and default (Mike
 * 2026-09-28: "the main tab AI visualizer"). ?job= is carried across so a
 * painter who arrived from a job stays attached to it on either tab.
 */
/**
 * The job's photos as a strip both Visualizer tabs can show (2026-10-01):
 * id, thumbnail url, full-size url and a caption a person can tell apart.
 * The caption is the photo's note when it has one, else its role (before,
 * after) and the day it was taken or uploaded, with a short count so two
 * photos from the same minute never read the same. Capped at twelve,
 * newest first, photos only (not receipts), and only when the viewer may
 * see the job.
 *
 * @return array<int, array{id:int, url:string, full_url:string, caption:string}>
 */
function paintops_visualizer_job_photo_strip(  int $job_id  ) : array {
    if ( $job_id <= 0 || !function_exists( 'paintops_get_job_photos' ) ) {
        return [];
    }
    if ( function_exists( 'paintops_user_can_view_job' ) && !paintops_user_can_view_job( $job_id ) ) {
        return [];
    }
    $out = [];
    $n = 0;
    foreach ( paintops_get_job_photos( $job_id, 'photo' ) as $p ) {
        if ( !empty( $p['is_pdf'] ) || empty( $p['url'] ) ) {
            continue;
        }
        $n++;
        $out[] = [
            'id'       => (int) $p['id'],
            'url'      => (string) $p['url'],
            'full_url' => (string) ($p['full_url'] ?? $p['url']),
            'caption'  => paintops_job_photo_caption( $p, $n ),
        ];
        if ( count( $out ) >= 12 ) {
            break;
        }
    }
    return $out;
}

/**
 * One line that tells a photo apart from its neighbours. Used by both
 * Visualizer strips and by the before/after chooser on Notes & Photos.
 *
 * @param array<string, mixed> $p a row from paintops_get_job_photos()
 */
function paintops_job_photo_caption(  array $p, int $ordinal = 0  ) : string {
    $note = trim( (string) ($p['notes'] ?? '') );
    if ( $note !== '' ) {
        return ( mb_strlen( $note ) > 40 ? mb_substr( $note, 0, 38 ) . '...' : $note );
    }
    $role = (string) ($p['photo_role'] ?? '');
    $lead = ( $role === 'before' ? 'Before' : (( $role === 'after' ? 'After' : 'Photo' )) );
    if ( $ordinal > 0 ) {
        $lead .= ' ' . $ordinal;
    }
    $when = (string) ($p['taken_at'] ?? '');
    if ( $when === '' || $when === '0000-00-00 00:00:00' ) {
        $when = (string) ($p['uploaded_at'] ?? '');
    }
    $ts = ( $when !== '' ? strtotime( $when ) : false );
    if ( $ts ) {
        $lead .= ', ' . (( function_exists( 'paintops_fmt_date' ) ? paintops_fmt_date( $ts ) : gmdate( 'M j', $ts ) )) . ' ' . gmdate( 'g:i a', $ts );
    }
    return $lead;
}

function paintops_render_visualizer_tabs(  string $active  ) : void {
    $job_id = ( isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0 );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing arg
    $base = [
        'visualizer' => 1,
    ];
    if ( $job_id > 0 ) {
        $base['job'] = $job_id;
    }
    // The AI tab link names its tab explicitly: on a Free site a bare
    // ?visualizer=1 opens Manual (color-visualizer.php), so this link is the
    // one way to the AI tab there. Pro is unaffected either way.
    $ai_url = paintops_admin_url( $base + [
        'tab' => 'ai',
    ] );
    $manual_url = paintops_admin_url( $base + [
        'tab' => 'manual',
    ] );
    $pro_sup = ( function_exists( 'paintops_pro_code_present' ) ? '' : ' <sup class="po-vis-pro-sup">Pro</sup>' );
    // Arrived from a job: the job's actions bar sits above the tabs, the same
    // strip every other job sub-page carries, so there is a way back and the
    // rest of the job is one tap away (Mike 2026-09-29: "provide a link to
    // the job and job actions menu, as there is none").
    if ( $job_id > 0 && function_exists( 'paintops_render_job_actions_bar' ) && function_exists( 'paintops_user_can_view_job' ) && paintops_user_can_view_job( $job_id ) ) {
        global $wpdb;
        $vis_job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
        if ( $vis_job ) {
            echo wp_kses( paintops_render_job_actions_bar( $vis_job, 'visualizer' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
        }
    }
    ?>
    <nav class="po-vis-tabs no-print" aria-label="Visualizer tools">
        <a class="po-vis-tab<?php 
    echo ( $active === 'ai' ? ' is-active' : '' );
    ?>" href="<?php 
    echo esc_url( $ai_url );
    ?>"<?php 
    echo ( $active === 'ai' ? ' aria-current="page"' : '' );
    ?>>AI Visualizer<?php 
    echo wp_kses( $pro_sup, [
        'sup' => [
            'class' => true,
        ],
    ] );
    ?></a>
        <a class="po-vis-tab<?php 
    echo ( $active === 'manual' ? ' is-active' : '' );
    ?>" href="<?php 
    echo esc_url( $manual_url );
    ?>"<?php 
    echo ( $active === 'manual' ? ' aria-current="page"' : '' );
    ?>>Manual</a>
    </nav>
    <?php 
}

/**
 * The AI tab. Called by paintops_render_color_visualizer() when ?tab= is
 * not 'manual'. The staff check has already happened there.
 */
function paintops_render_ai_visualizer_tab() : void {
    paintops_enqueue_app_style();
    paintops_enqueue_style( 'ai-visualizer' );
    paintops_render_visualizer_tabs( 'ai' );
    // The free build stops here. paintops_pro_code_present() is defined in
    // pro-services.php, which Freemius deletes from the free zip, so its
    // absence is the free build's signature. Same landing pattern as the
    // Vehicle Log: a real page that says what the feature does.
    if ( !function_exists( 'paintops_pro_code_present' ) ) {
        if ( function_exists( 'paintops_render_upgrade_notice' ) ) {
            paintops_render_upgrade_notice( 'AI Visualizer', 'Upload a photo of the house or room, pick the paint colors by brand and name, add a note like "paint the stone wall too", and get back a realistic repainted photo to show the customer. Runs on your own OpenAI key, a few cents per render.' );
        }
        echo '<p class="po-vis-teaser-note">The Manual tab is free and works entirely in your browser.</p>';
        return;
    }
    if ( function_exists( 'paintops_render_ai_visualizer_body' ) ) {
        paintops_render_ai_visualizer_body();
    }
}

// end paintops_fs()->is__premium_only()
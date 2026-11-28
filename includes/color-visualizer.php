<?php

if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * PaintClarity Color Visualizer.
 *
 * A painter loads a customer's photo, selects a surface, and turns a color
 * wheel until the wall is the color they are proposing. The recolor keeps
 * the photo's own shading, grain and texture, so a stucco elevation still
 * looks like stucco and a shadow under the eave stays a shadow.
 *
 * THIS IS THE MANUAL TAB. The AI tab (includes/ai-visualizer.php, Pro) is a
 * different tool that DOES send the photo to OpenAI; it is a separate file
 * so the sentence below stays true of this one.
 *
 * ENTIRELY FREE, AND ENTIRELY LOCAL. Every part of this page runs in the
 * browser on the painter's own machine: the three selection tools, the
 * wheel, the hex and product-code fields, hold-to-compare, the PNG
 * download and the print output. No pixel of a customer's photo leaves
 * the browser and there is no network call of any kind.
 *
 * THERE WAS AN AI SURFACE FINDER HERE AND IT IS GONE (Mike, 2026-09-15).
 * It posted the photo to the site's own OpenAI key and got back one point
 * per paintable surface. It worked, but it was not accurate enough to be
 * worth the round trip: it kept seeding the driveway and the floor, and
 * once the selection tools got good enough to use quickly by hand there
 * was nothing left for it to save. Removed rather than left switched off,
 * along with its AJAX endpoint, its usage bucket and its Settings cap.
 * Do not add it back without a real accuracy test against job photos.
 */
/**
 * The surface types offered in the picker, and the selection mode each one
 * usually wants. One table, so adding a material later is a row rather
 * than a button, a handler and a place to forget to set the mode.
 *
 * "similar" means every matching area in the photo, connected or not, and
 * it is for surfaces a mortar joint or a cabinet gap genuinely cuts into
 * separate pieces: a connected fill from one brick face stops dead at the
 * mortar and gets one brick out of two hundred.
 *
 * SIDING WAS ON THIS LIST AND IS NOT ANY MORE (2026-09-15). The lap
 * shadows in the drawn test sample were hard black lines, so a fill would
 * not cross them and "similar" looked necessary. On real photographs the
 * boards run continuously into each other and a connected fill crosses
 * them fine, while "similar" reached out and grabbed the tree canopy, the
 * drop cloths and half the lawn. Measured on three of Mike's own job
 * photos: connected gave 1 to 3 regions, similar gave 183 to 1,177.
 */
function paintops_visualizer_surface_types() : array {
    return [
        'Exterior stucco' => 'connected',
        'Siding'          => 'connected',
        'Brick'           => 'similar',
        'Concrete block'  => 'similar',
        'Interior wall'   => 'connected',
        'Ceiling'         => 'connected',
        'Trim and fascia' => 'connected',
        'Front door'      => 'connected',
        'Cabinets'        => 'similar',
    ];
}

/**
 * Who the printed sheet is for.
 *
 * The Visualizer is a standalone tool: a painter can open it with no job in
 * sight and drop a photo on it. So the job is OPTIONAL. Arriving with
 * ?visualizer=1&job=12 prefills the line from the real record; otherwise the
 * painter types whatever the customer should see, and an empty value simply
 * leaves the line off the sheet rather than printing a blank label.
 *
 * Returns ['for' => string, 'addr' => string].
 */
function paintops_visualizer_sheet_subject() : array {
    $out = [
        'for'  => '',
        'addr' => '',
    ];
    $job_id = ( isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0 );
    if ( $job_id <= 0 ) {
        return $out;
    }
    // The route is a query arg anyone can type, so the job is only read
    // after the same permission check the job view itself applies.
    //
    // FAIL CLOSED. The usual function_exists() guard in this codebase reads
    // "if the helper is there, use it", which on a missing helper lets the
    // read through UNCHECKED. That is the wrong direction for a check whose
    // whole job is to stop one. No helper, no job.
    if ( !function_exists( 'paintops_user_can_view_job' ) || !function_exists( 'paintops_table' ) ) {
        return $out;
    }
    if ( !paintops_user_can_view_job( $job_id ) ) {
        return $out;
    }
    global $wpdb;
    $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", paintops_table( 'jobs' ), $job_id ) );
    if ( !$job ) {
        return $out;
    }
    $out['for'] = trim( (string) ($job->custFirst ?? '') . ' ' . (string) ($job->custLast ?? '') );
    $addr = trim( (string) ($job->custServiceAddress ?? '') . ', ' . (string) ($job->custServiceCity ?? '') . ' ' . (string) ($job->custServiceState ?? '') . ' ' . (string) ($job->custServiceZip ?? '') );
    $out['addr'] = (string) preg_replace( '/\\s+/', ' ', trim( $addr, ', ' ) );
    return $out;
}

function paintops_render_color_visualizer() : void {
    // The nav only offers this to staff, but the route is a plain query
    // arg anyone can type, so the check belongs here rather than at the
    // one call site. A painter typing the URL gets a sentence, not a
    // half-rendered tool.
    if ( function_exists( 'paintops_user_can_manage' ) && !paintops_user_can_manage() ) {
        echo '<p>The ' . esc_html( paintops_spelling( 'Color', 'Colour' ) ) . ' Visualizer is available to office staff on this site.</p>';
        return;
    }
    // TWO TABS SINCE 2026-09-29 (Mike: "the main tab AI visualizer"). The AI
    // tab lives in includes/ai-visualizer.php so this file's promise above,
    // no network call, no pixel leaving the browser, stays true of THIS tab.
    // ?tab=manual is the local tool below; anything else is the AI tab.
    $tab = ( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing arg
    // FREE LANDS ON MANUAL (Mike 2026-10-02): without Pro the AI tab is an
    // upgrade notice, and every Visualizer link (sidebar, app bar, job view,
    // job form) used to open on it. On a Free site a missing or unknown tab
    // now means the tool that works; the AI tab stays reachable through its
    // own tab link (?tab=ai), so the upgrade pitch still exists.
    $is_pro_site = false;
    if ( $tab === '' && !$is_pro_site ) {
        $tab = 'manual';
    }
    if ( $tab !== 'manual' && function_exists( 'paintops_render_ai_visualizer_tab' ) ) {
        paintops_render_ai_visualizer_tab();
        return;
    }
    paintops_enqueue_app_style();
    paintops_enqueue_script( 'color-visualizer' );
    if ( function_exists( 'paintops_render_visualizer_tabs' ) ) {
        paintops_enqueue_style( 'ai-visualizer' );
        paintops_render_visualizer_tabs( 'manual' );
    }
    // THE SAME JOB-PHOTO STRIP THE AI TAB HAS (2026-10-01, Codex: on job #46
    // the AI tab offered the job's photos as thumbnails and this tab made
    // the same original be uploaded again). Same helper, same cap, same
    // caption; the click loads the full-size file into the canvas through
    // the same setImage() path a chosen file takes. Only the viewer's own
    // jobs (paintops_user_can_view_job, checked by the caller that gives
    // us $job_id here).
    $po_vis_job_id = ( isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0 );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing arg
    $po_vis_photos = ( $po_vis_job_id > 0 && function_exists( 'paintops_visualizer_job_photo_strip' ) ? paintops_visualizer_job_photo_strip( $po_vis_job_id ) : [] );
    $company = ( function_exists( 'paintops_company_profile' ) ? paintops_company_profile() : [] );
    $biz_name = ( trim( (string) ($company['name'] ?? '') ) !== '' ? (string) $company['name'] : (string) get_bloginfo( 'name' ) );
    $biz_line = implode( "  ·  ", array_filter( [trim( (string) ($company['address1'] ?? '') ), trim( (string) ($company['address2'] ?? '') ), trim( (string) ($company['phone'] ?? '') )], static function ( $v ) {
        return $v !== '';
    } ) );
    $subject = paintops_visualizer_sheet_subject();
    ?>
    <div class="po-vis" id="poVis">

        <?php 
    // THE SHEET HEADER. Hidden on screen, shown only in print: the
    // painter is looking at the app and does not need their own
    // letterhead on it, but the customer's copy is a document and
    // needs to say whose it is. Same company profile the quotes and
    // invoices read, so a logo change reaches all of them at once.
    ?>
        <div class="po-vis-sheet" aria-hidden="true">
            <div class="po-vis-sheet-biz">
                <?php 
    if ( !empty( $company['logo'] ) ) {
        ?>
                    <img class="po-vis-sheet-logo" src="<?php 
        echo esc_url( (string) $company['logo'] );
        ?>" alt="">
                <?php 
    }
    ?>
                <div class="po-vis-sheet-name"><?php 
    echo esc_html( $biz_name );
    ?></div>
                <?php 
    if ( $biz_line !== '' ) {
        ?>
                    <div class="po-vis-sheet-contact"><?php 
        echo esc_html( $biz_line );
        ?></div>
                <?php 
    }
    ?>
            </div>
            <div class="po-vis-sheet-meta">
                <div class="po-vis-sheet-title">Color Proposal</div>
                <div class="po-vis-sheet-date"><?php 
    echo esc_html( wp_date( (string) get_option( 'date_format' ) ) );
    ?></div>
                <?php 
    // filled from the job when there is one, and kept in step
    // with the painter's own field by the script
    ?>
                <div class="po-vis-sheet-forwrap"<?php 
    echo ( $subject['for'] === '' ? ' hidden' : '' );
    ?> id="poVisSheetForWrap">
                    <span class="po-vis-sheet-lab">Prepared for</span>
                    <span class="po-vis-sheet-for" id="poVisSheetFor"><?php 
    echo esc_html( $subject['for'] );
    ?></span>
                    <?php 
    if ( $subject['addr'] !== '' ) {
        ?>
                        <span class="po-vis-sheet-addr"><?php 
        echo esc_html( $subject['addr'] );
        ?></span>
                    <?php 
    }
    ?>
                </div>
            </div>
        </div>

        <div class="po-vis-bar no-print">
            <?php 
    // ONE LOAD CONTROL ON SCREEN AT A TIME (Mike 2026-09-20: the
    // toolbar button and the empty area's "Choose a Photo" were
    // both offering the same thing at the same time).
    //
    // While the stage is EMPTY the stage itself is the control,
    // so this starts hidden. Once a photo is in, the stage
    // becomes the painting surface and this comes back as
    // "Change photo", which is what it actually does at that
    // point. color-visualizer.js flips it in setImage().
    //
    // hidden= alone is not enough: .paintops-btn sets its own
    // display, and an author display beats the UA sheet's
    // [hidden]. The rule in paintops-app.css is what makes this
    // work, so do not remove it thinking it is redundant.
    ?>
            <button id="poVisLoad" class="paintops-btn paintops-btn-primary" type="button" hidden>Change photo</button>
            <input id="poVisFile" type="file" accept="image/*" class="po-vis-hidden" aria-label="Choose a photo">
            <?php 
    // A SECOND INPUT, FOR THE CAMERA (Mike 2026-09-20: "is it
    // possible to take a picture instead of hd storage only").
    // capture="environment" opens the rear camera straight away
    // on a phone. It has to be its OWN input: putting capture on
    // the one above would take the photo library away from
    // everyone, which is the opposite trade. On a desktop the
    // attribute is ignored and this would just open a file
    // dialog, so the control that triggers it is hidden there by
    // CSS rather than by sniffing the browser.
    ?>
            <input id="poVisCamera" type="file" accept="image/*" capture="environment" class="po-vis-hidden" aria-label="Take a photo">
            <span class="po-vis-gap"></span>
            <button id="poVisCompare" class="paintops-btn" type="button" title="Press and hold to see the original">Hold to compare</button>
            <button id="poVisUndo" class="paintops-btn" type="button" disabled>Undo</button>
        </div>

        <div class="po-vis-grid">

            <div class="po-vis-stagewrap">
                <div class="po-vis-stage is-empty" id="poVisStage">
                    <canvas id="poVisView" width="900" height="620" tabindex="0"
                            aria-label="The photo. Select the surface you want to paint."></canvas>
                    <div class="po-vis-band" id="poVisBand" hidden></div>
                    <?php 
    // THE EMPTY STAGE IS THE BUTTON (Mike 2026-09-20:
    // "this is where I want to click each time,
    // especially on mobile"). It is the biggest, most
    // obvious thing on the screen and it was inert, so
    // every load meant travelling back up to a small
    // button in the toolbar. Clicking anywhere in the
    // empty area now opens the photo library, and the
    // two buttons inside make the choice explicit and
    // keyboard reachable. It also accepts a dragged
    // file on a desktop.
    //
    // The toolbar button stays: once a photo IS loaded
    // the stage is the painting surface, not a file
    // picker, so there has to be another way to swap.
    ?>
                    <div class="po-vis-placeholder" id="poVisDrop">
                        <span class="po-vis-drop-inner">
                            <?php 
    // No decorative icon here. The first attempt used
    // a dashicon and it rendered as a missing-glyph
    // box on the front end, and an empty state does
    // not need a picture of a picture to be
    // understood. Words and two buttons.
    ?>
                            <span class="po-vis-drop-lead">Load a photo of the house or the room to get started.</span>
                            <span class="po-vis-drop-btns">
                                <button type="button" id="poVisDropCam" class="paintops-btn paintops-btn-primary po-vis-cam"><span class="dashicons dashicons-camera" aria-hidden="true" style="vertical-align:text-bottom;margin-right:6px;"></span>Take a Photo</button>
                                <button type="button" id="poVisDropPick" class="paintops-btn">Choose a Photo</button>
                            </span>
                            <span class="po-vis-drop-hint">or drop one here</span>
                        </span>
                    </div>
                </div>
                <div class="po-vis-stagenote" id="poVisNote">No photo loaded</div>
                <?php 
    if ( $po_vis_photos ) {
        ?>
                    <div class="po-aiv-jobphotos no-print">
                        <div class="po-aiv-lab">Or use a photo already on this job</div>
                        <div class="po-aiv-thumbs" id="poVisThumbs">
                            <?php 
        foreach ( $po_vis_photos as $p ) {
            ?>
                                <button type="button" class="po-aiv-thumb" data-photo-id="<?php 
            echo esc_attr( (string) $p['id'] );
            ?>" data-url="<?php 
            echo esc_url( $p['full_url'] );
            ?>" data-caption="<?php 
            echo esc_attr( $p['caption'] );
            ?>" title="<?php 
            echo esc_attr( $p['caption'] );
            ?>" aria-label="<?php 
            echo esc_attr( 'Use this job photo: ' . $p['caption'] );
            ?>">
                                    <img loading="lazy" decoding="async" src="<?php 
            echo esc_url( $p['url'] );
            ?>" alt="">
                                    <span class="po-aiv-thumb-cap"><?php 
            echo esc_html( $p['caption'] );
            ?></span>
                                </button>
                            <?php 
        }
        ?>
                        </div>
                    </div>
                <?php 
    }
    ?>
                <?php 
    // TOLERANCE LIVES UNDER THE PHOTO (Mike 2026-09-19), moved out
    // of the Surface panel in the rail. It is dragged over and
    // over while cutting a surface out, and on a phone the rail
    // stacks BELOW the photo, so in the rail it meant dragging
    // a slider you could not see the effect of without
    // scrolling back up. Directly under the canvas the painter
    // sees the selection change as they drag, on any width.
    // ONLY the tolerance moved: the rest of Surface stayed in
    // the rail so the area under the photo does not turn into
    // a second control panel.
    //
    // MOVED AGAIN 2026-09-20 (Mike: "still too far down"),
    // from below the blue hint to directly below the file
    // name. The hint is read once; the tolerance is dragged
    // all day, so the control you touch repeatedly now sits
    // closest to the picture it changes. Its mobile `order`
    // in paintops-app.css was swapped with the hint's to
    // match, or the two would disagree below 900px.
    //
    // Keep the row and the input ADJACENT SIBLINGS. The
    // disabled styling is `.po-vis-row.is-off + input[type=range]`,
    // which breaks the moment anything is inserted between them.
    ?>
                <div class="po-vis-panel po-vis-panel-tol no-print" id="poVisTolPanel">
                    <div class="po-vis-row" id="poVisTolRow">
                        <span class="po-vis-lab">Selection tolerance</span>
                        <span class="po-vis-val" id="poVisTolVal">32</span>
                    </div>
                    <input id="poVisTol" type="range" min="1" max="90" value="32" aria-label="Selection tolerance">
                </div>
                <?php 
    // WHAT THE NEXT TAP DOES (2026-10-01, Codex: the selection
    // correction controls were not clear). Adding to a surface
    // was Shift-click and taking away was Alt-drag, which are
    // invisible, and a phone has neither key. This control
    // says it on screen and works by touch; the modifier keys
    // still work and still win when held. Hidden until a
    // surface exists, since there is nothing to add to or
    // take away from before then.
    ?>
                <div class="po-vis-panel po-vis-panel-brush no-print" id="poVisBrushPanel" hidden>
                    <div class="po-vis-row"><span class="po-vis-lab" id="poVisBrushLab">Next tap on the photo</span></div>
                    <div class="po-vis-seg po-vis-seg-3" role="radiogroup" aria-labelledby="poVisBrushLab">
                        <button type="button" class="po-vis-segbtn is-on" id="poVisBrushNew" role="radio" aria-checked="true" title="Start a new surface">New surface</button>
                        <button type="button" class="po-vis-segbtn" id="poVisBrushAdd" role="radio" aria-checked="false" title="Add the tapped area to the selected surface (same as Shift)">Add to it</button>
                        <button type="button" class="po-vis-segbtn" id="poVisBrushCut" role="radio" aria-checked="false" title="Take the tapped area out of the selected surface (same as Alt)">Take away</button>
                    </div>
                    <div class="po-vis-brushnote" id="poVisBrushNote">Spread too far onto the floor or the bedding? Choose Take away, then tap the part that should not be painted. Missed a patch? Choose Add to it and tap the patch. Undo reverses the last step.</div>
                </div>
                <div class="po-vis-hint no-print" id="poVisHint">
                    <b>Load a photo to start.</b> Then select the surface you want to paint, and turn the
                    wheel until it is the color you are proposing.
                </div>

                <?php 
    // Under the photo on purpose, not in the rail: this is the
    // color list the customer reads next to the render, and it
    // is the only panel the print sheet carries.
    ?>
                <div class="po-vis-panel po-vis-panel-list">
                    <h3 class="po-vis-h"><span class="po-vis-h-screen">Surfaces in this render</span><span class="po-vis-h-sheet">Proposed colors</span></h3>

                    <?php 
    // Lives with the panel it affects rather than in the
    // right rail, because this panel IS what prints. The
    // field itself never prints; its value is echoed into
    // the sheet header above.
    ?>
                    <div class="po-vis-forrow no-print">
                        <label for="poVisFor">Prepared for</label>
                        <input id="poVisFor" type="text" maxlength="120"
                               value="<?php 
    echo esc_attr( $subject['for'] );
    ?>"
                               placeholder="Customer or job name, prints on the sheet">
                    </div>
                    <div class="po-vis-list" id="poVisList">
                        <p class="po-vis-empty">Nothing selected yet.</p>
                    </div>
                    <?php 
    // PRINTS on purpose. The render leaves here next to a quote
    // and a screen color is not a color match, so the caveat has
    // to be on the sheet the customer keeps. Never add no-print.
    ?>
                    <p class="po-vis-disclaimer">Colors shown are a screen approximation, not a color match. Screens, photo lighting, sheen and the surface itself all change how a color reads, so confirm with a physical sample or a test patch before the paint is ordered.</p>

                    <div class="po-vis-actions no-print">
                        <button id="poVisPrint" class="paintops-btn" type="button">Print / PDF</button>
                        <button id="poVisPng" class="paintops-btn" type="button">Download PNG</button>
                    </div>
                </div>
            </div>

            <div class="po-vis-side">

                <?php 
    // The wheel itself stays a collapsed disclosure inside this
    // panel: 236px is the tallest thing in the rail, and with
    // Color first an always-open wheel would push Surface off
    // the fold on a laptop. Collapsed, both panels fit
    // together, and the swatch plus hex field are enough to
    // work with until someone wants to pick a new color.
    ?>
                <div class="po-vis-panel no-print">
                    <h3 class="po-vis-h">Color</h3>

                    <?php 
    // THE WHEEL IS A DISCLOSURE, NOT A PANEL (Mike 2026-09-15).
    // It is 236px of the tallest thing in the rail and it is
    // touched once per surface, while the tolerance right
    // above it gets dragged over and over. Collapsed, both
    // panels fit above the fold together. A disclosure and
    // not a floating popover on purpose: nothing to position,
    // nothing to dismiss, and it behaves the same at 400px.
    // Surface sits above Color, so opening this pushes
    // nothing the painter is using out of the way.
    ?>
                    <div class="po-vis-colorbar">
                        <button type="button" class="po-vis-swatchbtn" id="poVisWheelToggle"
                                aria-expanded="false" aria-controls="poVisWheelBox">
                            <span class="po-vis-swatch" id="poVisSwatch"></span>
                            <span class="po-vis-swatchcap">Wheel</span>
                            <span class="po-vis-caret" aria-hidden="true"></span>
                        </button>
                        <div class="po-vis-hexfield">
                            <label for="poVisHex">Hex</label>
                            <input id="poVisHex" type="text" value="#B8A88F" spellcheck="false" autocomplete="off">
                        </div>
                    </div>

                    <div class="po-vis-wheelbox" id="poVisWheelBox" hidden>
                        <div class="po-vis-wheelwrap">
                            <canvas id="poVisWheel" width="236" height="236"
                                    aria-label="Color wheel. Hue around the edge, saturation toward the center."></canvas>
                            <div id="poVisWheelDot"></div>
                        </div>

                        <div class="po-vis-row">
                            <span class="po-vis-lab">Lightness</span>
                            <span class="po-vis-val" id="poVisLightVal">62%</span>
                        </div>
                        <input id="poVisLight" type="range" min="4" max="96" value="62" aria-label="Lightness">
                    </div>

                    <label for="poVisProduct">Paint color code <?php 
    echo wp_kses( paintops_tooltip( 'Whatever the customer should see on the quote: a Sherwin-Williams or Benjamin Moore number, a name, or your own shorthand. It prints with the render.' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></label>
                    <input id="poVisProduct" type="text" placeholder="Paint code or name, e.g. SW 6244" autocomplete="off">
                </div>

                <?php 
    // COLOR NOW SITS ABOVE SURFACE (Mike 2026-09-19). This used to
    // be the other way round, and the old note here argued for
    // it on the grounds that tolerance got dragged constantly
    // while the wheel was touched once per surface, so Color's
    // tall panel must not push tolerance below the fold.
    //
    // That argument is dead because tolerance is no longer in
    // this rail at all; it moved under the photo. What is left
    // in Surface is set once and left alone, while colors get
    // changed over and over when a painter is trying options on
    // a customer. So the thing touched most is now nearest the
    // top, which is what the old note was really asking for.
    //
    // If these are ever reordered again, the question to ask is
    // which panel the painter actually touches most, not which
    // one is shorter.
    ?>
                <div class="po-vis-panel no-print">
                    <h3 class="po-vis-h">Surface</h3>
                    <label for="poVisType">What is this</label>
                    <?php 
    // data-mode is how the surface map reaches the browser.
    // It USED TO NOT: this list was built with array_keys()
    // and the mode each type needs was thrown away, so
    // picking Brick changed nothing but the label. Carrying
    // it on the option keeps the script free of an inline
    // config blob, which is the shape this file is meant
    // to have. (2026-09-15)
    ?>
                    <select id="poVisType">
                        <?php 
    foreach ( paintops_visualizer_surface_types() as $type => $mode ) {
        ?>
                            <option value="<?php 
        echo esc_attr( $type );
        ?>" data-mode="<?php 
        echo esc_attr( $mode );
        ?>"><?php 
        echo esc_html( $type );
        ?></option>
                        <?php 
    }
    ?>
                    </select>

                    <?php 
    // The note is a tooltip rather than a permanent line because it
    // changes with the mode and is read once, not kept. setMode()
    // in color-visualizer.js writes to poVisModeNote.
    ?>
                    <label id="poVisModeLab">How you select it <?php 
    echo wp_kses( paintops_tooltip( 'One continuous surface, stopping at any edge. Right for stucco, siding and a wall plane. With a surface selected, dragging the tolerance re-cuts it straight away.', 'poVisModeNote' ), paintops_kses_allowed_html(), paintops_kses_protocols() );
    ?></label>
                    <div class="po-vis-seg po-vis-seg-3" role="radiogroup" aria-labelledby="poVisModeLab">
                        <button type="button" class="po-vis-segbtn is-on" id="poVisModeConnected" role="radio" aria-checked="true">Connected</button>
                        <button type="button" class="po-vis-segbtn" id="poVisModeSimilar" role="radio" aria-checked="false">Similar color</button>
                        <button type="button" class="po-vis-segbtn" id="poVisModeRect" role="radio" aria-checked="false">Box</button>
                    </div>

                    <div class="po-vis-row po-vis-row-gap">
                        <span class="po-vis-lab">Texture carried through</span>
                        <span class="po-vis-val" id="poVisTexVal">100%</span>
                    </div>
                    <input id="poVisTex" type="range" min="0" max="160" value="100"
                           aria-label="How much of the original shading and texture carries through">
                </div>

            </div>
        </div>
    </div>
    <?php 
}

<?php
if (!defined('ABSPATH')) exit;

/**
 * PaintClarity Color Visualizer.
 *
 * A painter loads a customer's photo, selects a surface, and turns a color
 * wheel until the wall is the color they are proposing. The recolor keeps
 * the photo's own shading, grain and texture, so a stucco elevation still
 * looks like stucco and a shadow under the eave stays a shadow.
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
function paintops_visualizer_surface_types(): array {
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

function paintops_render_color_visualizer(): void {
    // The nav only offers this to staff, but the route is a plain query
    // arg anyone can type, so the check belongs here rather than at the
    // one call site. A painter typing the URL gets a sentence, not a
    // half-rendered tool.
    if (function_exists('paintops_user_can_manage') && !paintops_user_can_manage()) {
        echo '<p>The Color Visualizer is available to office staff on this site.</p>';
        return;
    }

    paintops_enqueue_app_style();
    paintops_enqueue_script('color-visualizer');
    ?>
    <div class="po-vis" id="poVis">

        <div class="po-vis-bar no-print">
            <button id="poVisLoad" class="paintops-btn paintops-btn-primary" type="button">Load a photo</button>
            <input id="poVisFile" type="file" accept="image/*" class="po-vis-hidden" aria-label="Choose a photo">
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
                    <p class="po-vis-placeholder">Load a photo of the house or the room to get started.</p>
                </div>
                <div class="po-vis-stagenote" id="poVisNote">No photo loaded</div>
                <div class="po-vis-hint no-print" id="poVisHint">
                    <b>Load a photo to start.</b> Then select the surface you want to paint, and turn the
                    wheel until it is the color you are proposing.
                </div>

                <?php // Under the photo on purpose, not in the rail: this is the
                      // color list the customer reads next to the render, and it
                      // is the only panel the print sheet carries. ?>
                <div class="po-vis-panel po-vis-panel-list">
                    <h3 class="po-vis-h">Surfaces in this render</h3>
                    <div class="po-vis-list" id="poVisList">
                        <p class="po-vis-empty">Nothing selected yet.</p>
                    </div>
                    <div class="po-vis-actions no-print">
                        <button id="poVisPrint" class="paintops-btn" type="button">Print / PDF</button>
                        <button id="poVisPng" class="paintops-btn" type="button">Download PNG</button>
                    </div>
                </div>
            </div>

            <div class="po-vis-side">

                <div class="po-vis-panel no-print">
                    <h3 class="po-vis-h">Color</h3>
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

                    <div class="po-vis-hexrow">
                        <div class="po-vis-swatch" id="poVisSwatch"></div>
                        <div class="po-vis-hexfield">
                            <label for="poVisHex">Hex</label>
                            <input id="poVisHex" type="text" value="#B8A88F" spellcheck="false" autocomplete="off">
                        </div>
                    </div>

                    <label for="poVisProduct">Paint color code <?php echo wp_kses(paintops_tooltip('Whatever the customer should see on the quote: a Sherwin-Williams or Benjamin Moore number, a name, or your own shorthand. It prints with the render.'), paintops_kses_allowed_html(), paintops_kses_protocols()); ?></label>
                    <input id="poVisProduct" type="text" placeholder="SW 7008 Alabaster" autocomplete="off">
                </div>

                <?php // Back in the rail (Mike 2026-09-15). These sat under the
                      // photo for one release and he preferred them here. ?>
                <div class="po-vis-panel no-print">
                    <h3 class="po-vis-h">Surface</h3>
                    <label for="poVisType">What is this</label>
                    <select id="poVisType">
                        <?php foreach (array_keys(paintops_visualizer_surface_types()) as $type) : ?>
                            <option value="<?php echo esc_attr($type); ?>"><?php echo esc_html($type); ?></option>
                        <?php endforeach; ?>
                    </select>

                    <?php // The note is a tooltip rather than a permanent line because it
                          // changes with the mode and is read once, not kept. setMode()
                          // in color-visualizer.js writes to poVisModeNote. ?>
                    <label id="poVisModeLab">How you select it <?php echo wp_kses(paintops_tooltip('One continuous surface, stopping at any edge. Right for stucco, siding and a wall plane. With a surface selected, dragging the tolerance re-cuts it straight away.', 'poVisModeNote'), paintops_kses_allowed_html(), paintops_kses_protocols()); ?></label>
                    <div class="po-vis-seg po-vis-seg-3" role="radiogroup" aria-labelledby="poVisModeLab">
                        <button type="button" class="po-vis-segbtn is-on" id="poVisModeConnected" role="radio" aria-checked="true">Connected</button>
                        <button type="button" class="po-vis-segbtn" id="poVisModeSimilar" role="radio" aria-checked="false">Similar color</button>
                        <button type="button" class="po-vis-segbtn" id="poVisModeRect" role="radio" aria-checked="false">Box</button>
                    </div>

                    <div class="po-vis-row" id="poVisTolRow">
                        <span class="po-vis-lab">Selection tolerance</span>
                        <span class="po-vis-val" id="poVisTolVal">32</span>
                    </div>
                    <input id="poVisTol" type="range" min="4" max="90" value="32" aria-label="Selection tolerance">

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

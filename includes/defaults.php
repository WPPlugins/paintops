<?php
// Plugin Check / PHPCS: category-level exclusions with reasons.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PaintClarity keeps its records in its own custom tables (built by paintops_table()); $wpdb is the supported API for plugin-owned tables, there is no core CRUD alternative, and results are request-scoped.
/**
 * PaintClarity - Default content data
 *
 * The shipped defaults for company profile, job categories and the category
 * template library, scope terms and situational clauses, price list, pricing
 * rules, address formats, calendar holidays and job classifications. Pure
 * data functions, no hooks, no premium code. Moved out of paintops.php on
 * 2026-09-29 (it was 1.2.060 and about 13 KB from the Freemius printer limit;
 * see PROJECT-NOTES.md, Releasing). Function bodies are byte-identical to
 * where they came from. Required at top level from paintops.php right after
 * the constants, before schema.php, because paintops_seed_default_options()
 * reads these during activation.
 */
if (!defined('ABSPATH')) { exit; }

/**
 * Default company profile, job categories, and pricing rules.
 *
 * These were previously hardcoded throughout includes/manage-jobs.php and
 * includes/estimates.php as "Coastal Standard FL" specific values. They now
 * live in options (editable under PaintClarity > Business) so any painting
 * business can configure their own identity and pricing without touching
 * code. The values below are the exact original hardcoded values, used both
 * as the one-time migration seed (so the live site's output doesn't change)
 * and as a fallback if an option is ever missing.
 */
function paintops_default_company_profile(): array {
    // Identity fields ship BLANK so a brand-new install never prints
    // another business's name/address/logo on a quote. The settings form
    // shows placeholder hints (e.g. "Your Company Name") so it's obvious
    // what to fill in. Existing installs are unaffected: the seed only
    // writes this option when it's still null, and every already-active
    // site had it written once with its real values back when the option
    // was introduced. (These used to default to Coastal Standard FL's
    // details, which was correct only for that one original business.)
    return [
        'name'     => '',
        'address1' => '',
        'address2' => '',
        'phone'    => '',
        'email'    => '',
        'website'  => '',
        'logo'     => '',
        // Drives paintops_address_format(), which State/Zip labels and
        // input rules show on the job/customer forms. Defaults to 'US'
        // so nothing changes for existing installs until someone actually
        // picks a different country under Company Profile.
        'country'  => 'US',
        // Drives paintops_currency_code()/paintops_currency_symbol(),
        // what actually gets charged via Stripe Checkout, and (eventually)
        // what symbol shows next to amounts throughout the app. Defaults
        // to 'USD' for the same reason 'country' defaults to 'US': every
        // existing install keeps behaving exactly as it did before this
        // setting existed, until someone picks something else.
        'currency' => 'USD',
        // Drives paintops_uses_metric(), whether the built-in Paint
        // Calculator's fields/defaults show in feet/sq ft or meters/sq
        // meters, and whether the Price List's Unit dropdown leads with
        // linear ft/sq ft or linear meter/sq meter. Defaults to 'imperial'
        // for the same reason 'country' defaults to 'US': every existing
        // install keeps behaving exactly as it did before this setting
        // existed, until someone picks something else.
        'units'    => 'imperial',
    ];
}

function paintops_default_job_categories(): array {
    // Neutral starter placeholder. Ships generic so a new install isn't
    // pre-loaded with one shop's hand-picked video list; the owner adds
    // their own crew references under PaintClarity > Business > Job Categories.
    // Generic color-confirmation note (no region-specific wording).
    $paint_quote_note = "All paint colors must be selected and confirmed by the homeowner. We recommend applying a sample to an inconspicuous area first to confirm the color looks right in the space's lighting before the full application.";

    return [
        1 => [
            'name'                => 'Residential Painting',
            'email_phrase'        => 'painting quote for your home',
            'standards'           => "Work areas will be professionally maintained and managed throughout the project, with attention to cleanliness and safety. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly. Any leftover paint or related materials will be left with the customer or removed, based on prior agreement.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'cabinet_trim', 'labor_days'],
            'resource_title'      => '',
            'resource_links'      => '',
            'quote_note'          => $paint_quote_note,
            'default_quote_title' => '',
            'supply_hints'        => [
                'i.e. 3 painters on-site',
                'i.e. 3 Gallons SW Exterior Primer',
                'i.e. Stucco Patch',
                'i.e. 12 Tubes Caulking',
                'i.e. 7 Gallons SW Emerald Interior Paint',
            ],
            // Pre-populated so a painter gets a useful checklist on their
            // very first quote, without having to add one of the more
            // specific templates below first. 'applies_to' ties each item
            // to the Interior/Exterior checkboxes on the job form (see
            // paintops_normalize_job_category()) so the checklist shown on
            // the New/Edit Quote screen only offers what's actually
            // relevant to that job.
            'scope_components' => [
                1 => ['label' => 'Walls',            'text' => 'Repaint all specified interior walls with primer as needed and two finish coats.', 'applies_to' => 'interior'],
                2 => ['label' => 'Ceilings',          'text' => 'Repaint ceilings in specified areas with a flat finish, one coat over existing color or two coats for a color change.', 'applies_to' => 'interior'],
                3 => ['label' => 'Doors',             'text' => 'Repaint interior doors, both sides, including door edges.', 'applies_to' => 'interior'],
                4 => ['label' => 'Trim',              'text' => 'Repaint trim throughout the specified areas, caulked and sanded as needed.', 'applies_to' => 'interior'],
                5 => ['label' => 'Baseboard Caulking', 'text' => 'Caulk baseboards to the wall as needed. Caulk will be applied to the top joint only, not the floor gap.', 'applies_to' => 'interior'],
                6 => ['label' => 'Crown Molding',      'text' => 'Repaint crown molding throughout the specified areas.', 'applies_to' => 'interior'],
                7 => ['label' => 'Cabinets',           'text' => 'Repaint cabinet doors, drawer fronts, and face frames. Cabinet interiors and hardware are not included unless listed separately.', 'applies_to' => 'interior'],
                8 => ['label' => 'Stucco',             'text' => 'Repaint all accessible exterior stucco surfaces. Minor crack patching is included; larger structural cracks are billed separately.', 'applies_to' => 'exterior'],
                9 => ['label' => 'Siding',             'text' => 'Repaint all accessible exterior siding, including visible seams and edges.', 'applies_to' => 'exterior'],
                10 => ['label' => 'Soffits & Fascia',   'text' => 'Repaint soffits and fascia boards along the roofline.', 'applies_to' => 'exterior'],
                11 => ['label' => 'Front Door',         'text' => 'Repaint front entry door, both sides, including frame and threshold trim.', 'applies_to' => 'exterior'],
                12 => ['label' => 'Garage Door',        'text' => 'Repaint garage door exterior face, excluding hardware and tracks.', 'applies_to' => 'exterior'],
                13 => ['label' => 'Gates & Fencing',    'text' => 'Repaint gates and attached fencing visible from the street-facing elevation.', 'applies_to' => 'exterior'],
            ],
        ],
        2 => [
            'name'                => 'Commercial Painting',
            'email_phrase'        => '',
            'standards'           => "Work areas will be professionally maintained and managed throughout the project, with attention to cleanliness and safety. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly. Any leftover paint or related materials will be left at the jobsite or location, based on prior agreement.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'labor_days'],
            'resource_title'      => '',
            'resource_links'      => '',
            'quote_note'          => $paint_quote_note,
            'default_quote_title' => '',
            'supply_hints'        => [
                'i.e. 3 painters on-site',
                'i.e. 3 Gallons SW Exterior Primer',
                'i.e. Stucco Patch',
                'i.e. 12 Tubes Caulking',
                'i.e. 7 Gallons SW Emerald Interior Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Office Interiors',      'text' => 'Repaint office interior walls, two coats over existing color, during after-hours or scheduled off-peak times.', 'applies_to' => 'interior'],
                2 => ['label' => 'Storefront',             'text' => 'Repaint storefront exterior facade, including trim and entry doors, coordinated with business hours to minimize disruption.', 'applies_to' => 'exterior'],
                3 => ['label' => 'Utility Room',           'text' => 'Repaint utility/mechanical rooms with a durable, easy-clean finish.', 'applies_to' => 'interior'],
                4 => ['label' => 'Restrooms',              'text' => 'Repaint restroom walls with a moisture-resistant, scrubbable finish.', 'applies_to' => 'interior'],
                5 => ['label' => 'Common Areas / Hallways', 'text' => 'Repaint common areas and hallways, coordinated to maintain a clear path of travel during work hours.', 'applies_to' => 'interior'],
                6 => ['label' => 'Ceilings',                'text' => 'Repaint drop or drywall ceilings in specified areas with a flat finish.', 'applies_to' => 'interior'],
                7 => ['label' => 'Doors & Frames',          'text' => 'Repaint interior doors and frames throughout the specified suite(s).', 'applies_to' => 'interior'],
            ],
        ],
    ];
}

/**
 * Optional job-category templates.
 *
 * These are NOT loaded into new installs by default, they used to be
 * (as categories 3-7: Fence, Handyman, Home Watch, Storm Prep, Home
 * Maintenance), left over from Coastal Standard FL's original painting +
 * home-services business. A dedicated painting shop never sees them
 * unless they choose to. A small painter who also does other work can
 * add any of these from Business Settings with one click, fully
 * pre-filled with standards/resource tips/supply hints, instead of
 * typing a category from scratch.
 *
 * Keyed by a stable slug rather than a numeric ID, a numeric category
 * ID is only assigned once a template is actually added to a business's
 * live category list (see the "Add from Template" handler below).
 */
function paintops_category_template_library(): array {
    return [
        'fence' => [
            'name'                => 'Fence',
            'email_phrase'        => '',
            'standards'           => "Areas will be maintained and managed professionally while conducting fence work (considering the work environment). All waste, including excess fence materials and packaging will be removed or recycled, and the areas cleaned of this material. Excess eligible materials such as hardware or paint will either be left with the customer or removed depending on the prior agreement.",
            'calculators'         => ['deck_fence_stain', 'labor_days'],
            'resource_title'      => '',
            'resource_links'      => '',
            'quote_note'          => '',
            'default_quote_title' => 'Full privacy fence installation',
            'supply_hints'        => [
                'i.e. 3 workers on-site',
                'i.e. 300 fence panels',
                'i.e. 24 4X4s and post caps',
                'i.e. 48 bags of 50lb concrete',
                'i.e. PT approved screws',
            ],
        ],
        'handyman' => [
            'name'         => 'Handyman Services',
            'email_phrase' => '',
            'standards'    => "Work areas will be kept clean, organized, and safe throughout the project. All debris, packaging, and excess materials will be removed or recycled responsibly. Usable leftover materials such as hardware or parts will be left with the customer or disposed of, depending on prior agreement.",
            'calculators'  => ['labor_days'],
            'supply_hints' => [
                'i.e. 2 workers on-site',
                'i.e. Drywall patch compound',
                'i.e. Misc hardware (screws, anchors, brackets)',
                'i.e. Lumber/trim replacement',
                'i.e. Hardware store run (fasteners, adhesive)',
            ],
        ],

        // WHY EACH CATEGORY SHIPS MORE THAN ONE CALCULATOR (2026-09-22).
        // The category screen has been a multi-select checkbox list for a
        // while, but every shipped category still named exactly ONE
        // calculator, so a new install opened the New Quote screen with a
        // single tool and four unused ones sitting unchecked in Business
        // Settings where nobody looks. Fence named NONE despite the
        // Deck/Fence calculator existing for it, and Handyman named none
        // either. Each category now ships the tools an estimator in that
        // trade actually reaches for:
        //   paint_sqft        prices labor+materials as one per-sqft rate
        //   paint_materials   how many gallons to actually buy
        //   cabinet_trim      doors/drawers/boxes per unit, trim per foot
        //   labor_days        crew days and cost from area, before a crew exists
        //   deck_fence_stain  deck by area, fence by length x height
        // Residential and Interior Repaint get cabinet_trim because those
        // quotes routinely include doors and cabinets (Residential even
        // ships a "Cabinets" scope component). Exterior Repaint gets
        // deck_fence_stain because an exterior job so often picks up a
        // deck or a fence.
        //
        // LABOR DAYS IS ON EVERY CATEGORY (Mike, 2026-09-22), not just the
        // commercial and new-construction ones. It is where the production
        // rate lives, and that rate is now a setting the owner keeps per
        // category (see paintops_category_production_rate()) with the
        // measured evidence on its own screen (Production Rates). A tool
        // that only appears on some categories leaves the rest quoting
        // from memory, so it belongs everywhere.
        //
        // THIS CHANGES NEW INSTALLS ONLY. Saved categories are left alone:
        // an unchecked box is a legitimate choice and re-checking it under
        // someone would be worse than leaving their toolbox as they set it.
        //
        // The five templates below are more specific slices of painting
        // work than the broad "Residential Painting"/"Commercial
        // Painting" categories a new install starts with. Each one's
        // real value is its 'scope_components' checklist, a punch
        // list of common line items for that kind of job. Checking one
        // on the New/Edit Quote screen inserts its 'text' into the
        // Description of Work, while the short 'label' is all that
        // shows in the checklist itself (see paintops_normalize_job_category()).
        // Every label/text pair is fully editable after the template is
        // added, these are just a starting point so a painter isn't
        // staring at a blank list.
        'repaint_interior' => [
            'name'                => 'Interior Repaint',
            'email_phrase'        => 'interior repaint quote for your home',
            'standards'           => "Work areas will be professionally maintained and managed throughout the project, with attention to cleanliness and safety. Furniture and flooring in active work areas will be covered or protected. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'cabinet_trim', 'labor_days'],
            'default_quote_title' => 'Interior Repaint',
            'supply_hints'        => [
                'i.e. 2 painters on-site',
                'i.e. 5 Gallons SW Interior Primer',
                'i.e. Drywall patch compound',
                'i.e. 10 Tubes Caulking',
                'i.e. 8 Gallons SW Emerald Interior Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Walls',              'text' => 'Repaint all specified interior walls with primer as needed and two finish coats.', 'applies_to' => 'interior'],
                2 => ['label' => 'Ceilings',            'text' => 'Repaint ceilings in specified areas with a flat finish, one coat over existing color or two coats for a color change.', 'applies_to' => 'interior'],
                3 => ['label' => 'Doors',               'text' => 'Repaint interior doors, both sides, including door edges.', 'applies_to' => 'interior'],
                4 => ['label' => 'Trim',                'text' => 'Repaint trim throughout the specified areas, caulked and sanded as needed.', 'applies_to' => 'interior'],
                5 => ['label' => 'Baseboards',           'text' => 'Repaint baseboards throughout the specified areas, caulked to the wall as needed. Caulk will be applied to the top joint only, not the floor gap.', 'applies_to' => 'interior'],
                6 => ['label' => 'Crown Molding',        'text' => 'Repaint crown molding throughout the specified areas.', 'applies_to' => 'interior'],
                7 => ['label' => 'Cabinets',             'text' => 'Repaint cabinet doors, drawer fronts, and face frames. Cabinet interiors and hardware are not included unless listed separately.', 'applies_to' => 'interior'],
                8 => ['label' => 'Staining',              'text' => 'Apply stain and topcoat to specified wood surfaces, matching the sample approved by the customer.', 'applies_to' => 'interior'],
            ],
        ],
        'repaint_exterior' => [
            'name'                => 'Exterior Repaint',
            'email_phrase'        => 'exterior repaint quote for your home',
            'standards'           => "Work areas will be professionally maintained and managed throughout the project, with attention to cleanliness and safety. Landscaping and walkways near work areas will be protected during prep and painting. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'deck_fence_stain', 'labor_days'],
            'default_quote_title' => 'Exterior Repaint',
            'supply_hints'        => [
                'i.e. 2 painters on-site',
                'i.e. 5 Gallons SW Exterior Primer',
                'i.e. Stucco Patch',
                'i.e. 10 Tubes Caulking',
                'i.e. 8 Gallons SW Exterior Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Stucco',              'text' => 'Repaint all accessible exterior stucco surfaces. Minor crack patching is included; larger structural cracks are billed separately.', 'applies_to' => 'exterior'],
                2 => ['label' => 'Siding',               'text' => 'Repaint all accessible exterior siding, including visible seams and edges.', 'applies_to' => 'exterior'],
                3 => ['label' => 'Brick',                'text' => 'Paint or seal exterior brick surfaces as specified, using a breathable masonry-grade coating.', 'applies_to' => 'exterior'],
                4 => ['label' => 'Gates & Fencing',       'text' => "Repaint gates and attached fencing visible from the street-facing elevation.", 'applies_to' => 'exterior'],
                5 => ['label' => 'Soffits & Fascia',      'text' => 'Repaint soffits and fascia boards along the roofline.', 'applies_to' => 'exterior'],
                6 => ['label' => 'Shutters & Trim',       'text' => 'Repaint shutters and exterior trim, removed and re-hung if needed for full coverage.', 'applies_to' => 'exterior'],
                7 => ['label' => 'Front Door',           'text' => 'Repaint front entry door, both sides, including frame and threshold trim.', 'applies_to' => 'exterior'],
                8 => ['label' => 'Garage Door',          'text' => 'Repaint garage door exterior face, excluding hardware and tracks.', 'applies_to' => 'exterior'],
            ],
        ],
        'new_construction_interior' => [
            'name'                => 'New Construction - Interior',
            'email_phrase'        => 'new construction interior painting quote',
            'standards'           => "Work is scheduled and coordinated with the builder/GC's timeline. Surfaces are prepped and inspected prior to painting to confirm they're finish-ready. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'labor_days'],
            'default_quote_title' => 'New Construction Interior Painting',
            'supply_hints'        => [
                'i.e. 3 painters on-site',
                'i.e. 10 Gallons PVA Primer',
                'i.e. Drywall patch compound',
                'i.e. 20 Tubes Caulking',
                'i.e. 12 Gallons Interior Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Caulk',                'text' => 'Caulk all interior joints, gaps, and nail holes prior to priming as needed for a finish-ready surface.', 'applies_to' => 'interior'],
                2 => ['label' => 'PVA Primer',            'text' => 'Apply one coat of PVA primer to all new drywall surfaces prior to finish coats.', 'applies_to' => 'interior'],
                3 => ['label' => 'Ceilings',              'text' => 'Apply flat finish paint to all ceilings, one coat over primer.', 'applies_to' => 'interior'],
                4 => ['label' => 'Baseboards',            'text' => 'Prime and paint baseboards throughout, caulked to the wall prior to the finish coat.', 'applies_to' => 'interior'],
                5 => ['label' => 'Trim',                  'text' => 'Prime and paint door/window casing and trim throughout.', 'applies_to' => 'interior'],
                6 => ['label' => 'Doors',                 'text' => 'Prime and paint all interior doors, both sides and edges, prior to hardware installation.', 'applies_to' => 'interior'],
                7 => ['label' => 'Walls',                 'text' => 'Apply two finish coats of paint to all interior walls per the approved color schedule.', 'applies_to' => 'interior'],
            ],
        ],
        'new_construction_exterior' => [
            'name'                => 'New Construction - Exterior',
            'email_phrase'        => 'new construction exterior painting quote',
            'standards'           => "Work is scheduled and coordinated with the builder/GC's timeline and is weather-dependent. Surfaces are prepped and inspected prior to painting to confirm they're finish-ready. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'labor_days'],
            'default_quote_title' => 'New Construction Exterior Painting',
            'supply_hints'        => [
                'i.e. 3 painters on-site',
                'i.e. 10 Gallons Exterior Primer',
                'i.e. Stucco Patch',
                'i.e. 20 Tubes Caulking',
                'i.e. 12 Gallons Exterior Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Caulk Windows & Doors', 'text' => 'Caulk windows and doors as needed. Caulk will be applied to inner joints only.', 'applies_to' => 'exterior'],
                2 => ['label' => 'Primer',                'text' => 'Apply one coat of exterior-grade primer to all bare/new exterior surfaces.', 'applies_to' => 'exterior'],
                3 => ['label' => 'Paint',                  'text' => 'Apply two finish coats of exterior paint per the approved color schedule.', 'applies_to' => 'exterior'],
                4 => ['label' => 'Soffits & Fascia',       'text' => 'Prime and paint soffits and fascia boards along the full roofline.', 'applies_to' => 'exterior'],
                5 => ['label' => 'Roof Eaves',             'text' => 'Prime and paint exposed roof eaves and rafter tails as accessible.', 'applies_to' => 'exterior'],
                6 => ['label' => 'Garage Door',            'text' => 'Prime and paint garage door exterior face prior to final walkthrough.', 'applies_to' => 'exterior'],
                7 => ['label' => 'Exterior Doors',         'text' => 'Prime and paint all exterior doors, both sides, including frames and thresholds.', 'applies_to' => 'exterior'],
            ],
        ],
        'commercial' => [
            'name'                => 'Commercial Repaint',
            'email_phrase'        => 'commercial painting quote',
            'standards'           => "Work is scheduled around business hours to minimize disruption to operations, tenants, or customers, per prior agreement. Work areas will be professionally maintained and managed throughout the project. All waste, including excess paint, materials, and packaging, will be cleaned up and either recycled or disposed of properly.",
            'calculators'         => ['paint_sqft', 'paint_materials', 'labor_days'],
            'default_quote_title' => 'Commercial Repaint',
            'supply_hints'        => [
                'i.e. 3 painters on-site',
                'i.e. 5 Gallons Commercial-Grade Primer',
                'i.e. Drywall patch compound',
                'i.e. 10 Tubes Caulking',
                'i.e. 10 Gallons Commercial-Grade Paint',
            ],
            'scope_components' => [
                1 => ['label' => 'Office Interiors',        'text' => 'Repaint office interior walls, two coats over existing color, during after-hours or scheduled off-peak times.', 'applies_to' => 'interior'],
                2 => ['label' => 'Storefront',               'text' => 'Repaint storefront exterior facade, including trim and entry doors, coordinated with business hours to minimize disruption.', 'applies_to' => 'exterior'],
                3 => ['label' => 'Utility Room',              'text' => 'Repaint utility/mechanical rooms with a durable, easy-clean finish.', 'applies_to' => 'interior'],
                4 => ['label' => 'Restrooms',                 'text' => 'Repaint restroom walls with a moisture-resistant, scrubbable finish.', 'applies_to' => 'interior'],
                5 => ['label' => 'Common Areas / Hallways',   'text' => 'Repaint common areas and hallways, coordinated to maintain a clear path of travel during work hours.', 'applies_to' => 'interior'],
                6 => ['label' => 'Ceilings',                  'text' => 'Repaint drop or drywall ceilings in specified areas with a flat finish.', 'applies_to' => 'interior'],
                7 => ['label' => 'Doors & Frames',            'text' => 'Repaint interior doors and frames throughout the specified suite(s).', 'applies_to' => 'interior'],
            ],
        ],
    ];
}

/**
 * Fill in the trade-agnostic-layer fields (calculator, resource tips,
 * quote note, supply hints, default quote title) with safe empty
 * defaults for any category that doesn't define them, keeps every
 * caller safe against undefined-index notices whether the category
 * came from defaults, a saved option, or a category a user just added
 * by hand in the Business Settings screen.
 */
function paintops_normalize_job_category(array $category): array {
    // Back-compat: categories saved before a category could have more
    // than one calculator have a single 'calculator' string instead of
    // a 'calculators' array. Upgrade in place here (not a separate DB
    // migration script) so every caller only ever has to deal with
    // 'calculators' as an array, whether the data underneath is old or
    // new, same normalize-on-read pattern already used elsewhere in
    // this function (supply_hints, scope_components, etc.).
    if (empty($category['calculators']) && !empty($category['calculator'])) {
        $category['calculators'] = [(string) $category['calculator']];
    }
    unset($category['calculator']);

    $category = array_merge([
        'name'                => '',
        'email_phrase'        => '',
        'standards'           => '',
        'calculators'         => [],
        // This category's own production rate (area per painter per day,
        // stored in sq ft), or 0 meaning "use the business figure from
        // Pricing Rules". An interior repaint and a new-construction
        // exterior are genuinely different paces, and a shop that knows
        // the difference should be able to say so once instead of
        // retyping it on every quote. Set by hand; see
        // paintops_category_production_rate().
        'production_rate'     => 0,
        'resource_title'      => '',
        'resource_links'      => '',
        'quote_note'          => '',
        'default_quote_title' => '',
        'desc_template'       => '',
        'supply_hints'        => ['', '', '', '', ''],
        'scope_components'    => [],
    ], $category);

    // Each component is a checklist item offered on the New/Edit Quote
    // screen for this category: a short 'label' for the checkbox itself,
    // and a separately-editable 'text' snippet inserted into the
    // Description of Work when checked. Split into two fields (rather
    // than reusing the label as the inserted text) because a painter
    // wants the checklist to read like a punch list ("Caulk windows &
    // doors") while the text that actually lands in the customer-facing
    // quote needs to be a fuller, specific sentence ("Caulk windows and
    // doors as needed. Caulk will be applied to inner joints only.").
    // Normalized here (not just at read time in Business Settings) so
    // every caller, the settings page, the quote form, an import, a
    // hand-added category, gets the same safe shape regardless of
    // where the array came from.
    $normalized_components = [];
    foreach ((array) $category['scope_components'] as $comp_id => $comp) {
        if (!is_array($comp)) {
            continue;
        }
        // 'applies_to' lets a component be scoped to interior or exterior
        // work (see the Interior/Exterior checkboxes on the job form and
        // the filtering in estimates.php), e.g. "Baseboards" should only
        // turn up on an interior job, "Stucco" only on an exterior one.
        // Defaults to 'both' so components created before this field
        // existed (or entered without touching the selector) keep showing
        // up exactly as they always have, rather than quietly vanishing.
        $applies_to = (string) ($comp['applies_to'] ?? 'both');
        if (!in_array($applies_to, ['interior', 'exterior', 'both'], true)) {
            $applies_to = 'both';
        }
        $normalized_components[$comp_id] = [
            'label'      => (string) ($comp['label'] ?? ''),
            'text'       => (string) ($comp['text'] ?? ''),
            'applies_to' => $applies_to,
        ];
    }
    $category['scope_components'] = $normalized_components;

    return $category;
}

/**
 * Starter library of "scope creep" terms, words that, in plain English,
 * feel obvious to the person who wrote the quote but are genuinely
 * ambiguous to the customer reading it (e.g. "caulk baseboards" reads to
 * a homeowner as "caulk everywhere a baseboard touches something," which
 * can include the floor gap, work Mike never intended to include).
 * Each entry pairs a term to watch for with suggested disclaimer wording
 * a user can insert into a quote's Exclusions field with one click.
 * Purely a starting point, fully editable from Business Settings.
 */
function paintops_default_scope_terms(): array {
    return [
        1  => ['term' => 'caulk',          'disclaimer' => "Caulking includes wall-to-trim and trim-to-trim joints only. Does not include baseboard-to-floor gaps, tub/tile caulking, or exterior siding joints unless listed separately."],
        2  => ['term' => 'patch',          'disclaimer' => "Patching covers minor surface imperfections and nail holes up to 2 inches. Larger repairs, water damage, or structural drywall work are billed separately."],
        3  => ['term' => 'pressure wash',   'disclaimer' => "Pressure washing covers accessible exterior surfaces at ground level. Does not include second-story reach, roof, or gutters unless listed separately."],
        4  => ['term' => 'trim',           'disclaimer' => "Trim work refers to painting existing trim as-is. Does not include repairing or replacing damaged or rotted trim."],
        5  => ['term' => 'ceiling',        'disclaimer' => "Ceiling painting does not include popcorn texture removal, repair, or smoothing unless listed separately."],
        6  => ['term' => 'wallpaper',      'disclaimer' => "Wallpaper removal is billed per the condition found on-site. Wall repair after removal (skim coat, sanding) is billed separately if needed."],
        7  => ['term' => 'cabinet',        'disclaimer' => "Cabinet painting covers doors, drawer fronts, and face frames only. Does not include cabinet interiors, shelving, or hardware replacement unless listed separately."],
        8  => ['term' => 'stain',          'disclaimer' => "Staining does not include wood repair, replacement of damaged boards, or pressure washing unless listed separately."],
        9  => ['term' => 'color change',   'disclaimer' => "One color per area as specified. Additional color changes requested after work begins may incur an added charge."],
        10 => ['term' => 'touch-up',       'disclaimer' => "Touch-ups are included for 7 days after project completion, limited to issues from our workmanship, not new damage."],
        11 => ['term' => 'move furniture', 'disclaimer' => "We move light furniture away from walls. Heavy furniture, electronics, and wall art removal/rehanging are the customer's responsibility unless listed separately."],
        12 => ['term' => 'mildew',         'disclaimer' => "Treatment covers surface mildew only. Active mold growth requires remediation by a licensed specialist before painting begins."],
        13 => ['term' => 'stucco',         'disclaimer' => "Stucco patch repair covers minor cracks and small areas only; texture and color match may vary slightly from surrounding stucco. Large cracks, structural repair, or full re-stucco sections are billed separately."],
        14 => ['term' => 'crack',          'disclaimer' => "Crack repair covers hairline surface cracks only. Cracks indicating structural movement or foundation settling are excluded and may require a specialist referral."],
        15 => ['term' => 'peeling',        'disclaimer' => "Removal of peeling paint is limited to loose material found during prep. Heavy peeling caused by moisture intrusion or substrate failure may require additional repair not included in this scope."],
        16 => ['term' => 'lead',           'disclaimer' => "Homes built before 1978 may contain lead-based paint. Per EPA RRP rules, lead-safe work practices apply and may involve additional containment, testing, and disposal costs not included unless listed separately."],
        17 => ['term' => 'sheen',          'disclaimer' => "Sheen will be matched as closely as possible to the product line specified. Slight variation may occur due to surface texture, lighting, or differences in the previous coating, and is not treated as a defect."],
    ];
}

/**
 * Starter library of "situational" clauses, unlike the scope terms
 * above, these aren't triggered by matching specific wording in the Job
 * Description. They apply (or don't) based on the situation of the job
 * itself, so they're offered as an always-available checklist instead of
 * a text scan. Any clause with default_on = true is pre-filled into the
 * Exclusions field automatically on every new job, for
 * businesses that always want a given clause included, so staff don't
 * have to remember to check it every time.
 */
function paintops_default_scope_situational(): array {
    return [
        1 => ['label' => 'Pets',                    'disclaimer' => "Customer is responsible for securing pets during work hours. We are not liable for pets that escape, are stressed, or ingest paint/materials if left unsecured in work areas.", 'default_on' => true],
        2 => ['label' => 'Other trades on site',    'disclaimer' => "If other trades are working in the same area during our scheduled time, delays or added costs may result from scheduling conflicts or protecting completed work. Damage caused by other trades to our completed work is not covered.", 'default_on' => true],
        3 => ['label' => 'Children/others present', 'disclaimer' => "For safety, we ask that children and non-essential household members stay out of active work areas during painting hours.", 'default_on' => false],
        4 => ['label' => 'Weather (exterior work)', 'disclaimer' => "Exterior work is weather-dependent. Rain, high wind, or temperatures outside the paint manufacturer's application range may delay the schedule at no additional cost.", 'default_on' => false],
        5 => ['label' => 'Property access',         'disclaimer' => "Customer will provide clear access to all work areas (gate codes, keys, alarm instructions) by the scheduled start time. Delays caused by lack of access may push back the completion date.", 'default_on' => false],
        6 => ['label' => 'HOA approval',             'disclaimer' => "Customer is responsible for obtaining any required HOA or community approval for color/work prior to the scheduled start date. Delays or rework caused by pending or denied HOA approval are not covered.", 'default_on' => false],
        7 => ['label' => 'Parking on site',          'disclaimer' => "Customer will provide reasonably close parking for crew vehicles and equipment during work hours. Paid parking, permits, or citations resulting from lack of available parking are the customer's responsibility.", 'default_on' => false],
    ];
}

/**
 * Starter Price List, a plain reference sheet (NOT another calculator;
 * Mike specifically wants to stay lightweight here), seeded from US
 * national-average painting cost research (mid-2026, various contractor
 * cost-guide sources) so there's something useful on day one. These are
 * deliberately rough, single numbers picked from the middle of a wide
 * published range, actual cost of living/labor rates vary a lot by
 * region, so every entry is meant to be recalibrated to a business's own
 * market from Business Settings, not treated as gospel. Each entry notes
 * the published range it was drawn from, so a user can judge for
 * themselves whether their market runs high or low against it.
 */
function paintops_default_price_list(): array {
    return [
        1  => ['label' => 'Baseboards',                       'unit' => 'linear_ft', 'price' => 2.50,  'note' => 'US avg range ~$1-$5/linear ft'],
        2  => ['label' => 'Crown Molding',                    'unit' => 'linear_ft', 'price' => 2.50,  'note' => 'US avg range ~$1-$5/linear ft'],
        3  => ['label' => 'Fence (Picket/Standard)',          'unit' => 'linear_ft', 'price' => 3.50,  'note' => 'US avg range ~$2-$5/linear ft'],
        4  => ['label' => 'Fence (Privacy)',                  'unit' => 'linear_ft', 'price' => 7.00,  'note' => 'US avg range ~$4-$10/linear ft'],
        5  => ['label' => 'Kitchen Cabinets',                 'unit' => 'linear_ft', 'price' => 50.00, 'note' => 'US avg range ~$30-$70/linear ft'],
        6  => ['label' => 'Exterior House Painting',          'unit' => 'sqft',      'price' => 3.00,  'note' => 'US avg range ~$1.50-$4.50/sqft of wall area'],
        7  => ['label' => 'Interior Walls',                   'unit' => 'sqft',      'price' => 3.50,  'note' => 'US avg range ~$2-$6/sqft'],
        8  => ['label' => 'Ceiling',                          'unit' => 'sqft',      'price' => 2.00,  'note' => 'US avg range ~$0.50-$5/sqft'],
        9  => ['label' => 'Interior Door (incl. frame)',      'unit' => 'flat',      'price' => 110,   'note' => 'US avg range ~$75-$150 each'],
        10 => ['label' => 'Exterior/Entry Door',              'unit' => 'flat',      'price' => 200,   'note' => 'US avg range ~$125-$225 each'],
        11 => ['label' => 'Bedroom, 10x12 (walls only)',      'unit' => 'flat',      'price' => 500,   'note' => 'US avg range ~$300-$750'],
        12 => ['label' => 'Bathroom, Half Bath',              'unit' => 'flat',      'price' => 275,   'note' => 'US avg range ~$150-$400'],
        13 => ['label' => 'Bathroom, Primary/Full',           'unit' => 'flat',      'price' => 700,   'note' => 'US avg range ~$350-$1,500'],
        14 => ['label' => 'Living Room (avg size, w/ trim)',  'unit' => 'flat',      'price' => 700,   'note' => 'US avg range ~$600-$800'],
    ];
}

function paintops_default_pricing_rules(): array {
    return [
        'labor_rate_per_day'    => 500,
        'markup_percent'        => 20,
        'deposit_high_threshold' => 4000,
        'deposit_high_percent'  => 30,
        'deposit_mid_threshold' => 1000,
        'deposit_mid_percent'   => 35,
        'card_fee_percent'      => 3.0,
        // Whether that fee is ACTUALLY added to a card payment. Off by
        // default, and deliberately so: before this existed the fee was
        // disclosed on every quote and then never charged, which is the
        // worse of the two mismatches to leave in place, but silently
        // starting to surcharge live customers on an upgrade would be
        // worse still. With it off nothing is charged AND nothing is
        // disclosed, so the quote stops promising a fee the checkout
        // never collects. With it on, the fee rides as its own line on
        // the Stripe page and the quote says so. Surcharging is capped or
        // banned in some places and on debit cards, which is the owner's
        // call to make, not this plugin's. See paintops_card_fee_on().
        'card_fee_charge'       => 0,
        // Hourly Earnings Goal: what the owner wants the business to
        // clear, per hour worked, after materials and payroll. Job Pulse
        // (includes/job-pulse.php) turns this into an hour budget for a
        // job ("at your goal this job supports 38 hours") and grades the
        // finished job's profit-per-hour against it. Deliberately a
        // GOAL, not a cost: the small owner who paints alongside the
        // crew is usually unpaid in the labor figures, so profit-per-hour
        // is the number that tells them whether the day was worth
        // working. Nothing else in the plugin reads it, and a site that
        // never touches it just sees the default.
        'hourly_earnings_goal'  => 50,
        // Length of a standard work day, used ONLY to turn a day count
        // into an hours figure for comparison against logged hours. It
        // never touches pay, which always comes from real logged hours.
        // Was a bare 8 in two places (Job Pulse and Estimate vs Actual);
        // a shop that runs ten hour days had every derived hours figure
        // quietly wrong.
        'workday_hours'         => 8,
        // THE SHOP'S PRODUCTION RATE: how much area one painter covers in
        // one work day, IN SQ FT, on every install (a metric site types
        // and reads sq meters; see paintops_area_to_storage()). This is
        // the business average, and a job category can override it under
        // Business > Job Categories > Advanced.
        //
        // IT IS SET BY HAND AND IT IS THE AUTHORITY. PaintClarity measures
        // a rate from finished work too, on the Production Rates page, but
        // it never quietly swaps that figure in here. Rain, access, lifts,
        // a crew of four sprayers in a warehouse: the owner knows why a
        // month ran the way it did and the arithmetic does not. So the
        // measured number is evidence to read, and this one is what the
        // Labor Days calculator loads. (Mike, 2026-09-21: "Populating and
        // automatically trusting the data would not be good.")
        //
        // 300 sq ft per painter-day is the long-standing book figure the
        // Labor Days calculator carried hardcoded before this setting
        // existed, so an install that never touches it behaves as it did.
        'production_rate'       => 300,
        // Tax on the work: a rate added to the quote total, off by
        // default (0%) so nothing changes for anyone who doesn't set
        // one. 'tax_label' is free text rather than a fixed US-vs-not-US
        // switch, because the same mechanic goes by different names
        // everywhere: sales tax in South Dakota, gross receipts tax in
        // New Mexico, VAT in Germany, GST/HST in Canada. They all mean
        // the same thing here (a percentage charged on top of the job
        // and collected on someone else's behalf), and which term
        // applies is the owner's to say, not this plugin's to guess.
        // The default is the neutral word. See paintops_calc_tax_amount().
        'tax_label'              => 'Tax',
        'tax_percent'            => 0,
        // Additional named tax rates, for a shop that works across more
        // than one taxing jurisdiction (a contractor near a state or
        // county line). Each entry is ['label' => 'Los Angeles County',
        // 'percent' => 9.5]. 'tax_percent' above stays the DEFAULT rate;
        // this list is what the per-job tax picker offers alongside it.
        // Empty by default, so a one-jurisdiction shop never sees a
        // picker at all, just the plain "Has X% tax" checkbox.
        'tax_rates'              => [],
        // Whether a NEW job starts out tagged as taxable. Off by default
        // (Florida: painting services aren't taxed). The upgrade
        // routine turns it ON for any site that already had a non-zero
        // 'tax_percent', so an install that was taxing every quote keeps
        // taxing every new quote. See paintops_migrate_job_tax_tags().
        'tax_default_on'         => 0,
    ];
}

function paintops_address_format_options(): array {
        return [
            'US' => [
                'label'           => 'United States',
                'state_label'     => 'State',
                'state_maxlength' => 2,
                'state_uppercase' => true,
                'zip_label'       => 'Zip Code',
                'example_city'    => 'Columbus',
                'example_state'   => 'OH',
                'example_zip'     => '43215',
            ],
            'CA' => [
                'label'           => 'Canada',
                'state_label'     => 'Province',
                'state_maxlength' => 2,
                'state_uppercase' => true,
                'zip_label'       => 'Postal Code',
                'example_city'    => 'Toronto',
                'example_state'   => 'ON',
                'example_zip'     => 'M5V 2T6',
            ],
            'GB' => [
                'label'           => 'United Kingdom',
                'state_label'     => 'County (Optional)',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                'zip_label'       => 'Postcode',
                'example_city'    => 'London',
                'example_state'   => '',
                'example_zip'     => 'SW1A 1AA',
            ],
            'AU' => [
                'label'           => 'Australia',
                'state_label'     => 'State',
                // NSW/VIC/QLD/WA/SA/TAS/ACT/NT run up to 3 letters, unlike
                // US/CA, a hard 2-char cap would clip half of these.
                'state_maxlength' => 0,
                'state_uppercase' => true,
                'zip_label'       => 'Postcode',
                'example_city'    => 'Sydney',
                'example_state'   => 'NSW',
                'example_zip'     => '2000',
            ],
            'NZ' => [
                'label'           => 'New Zealand',
                // NZ addresses don't really use a state/province code,
                // Suburb, City, and the postcode do the job. Kept as a
                // free, optional field rather than dropped entirely, in
                // case a rural-delivery address wants it.
                'state_label'     => 'Region (Optional)',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                'zip_label'       => 'Postcode',
                'example_city'    => 'Auckland',
                'example_state'   => '',
                'example_zip'     => '1010',
            ],
            'IE' => [
                'label'           => 'Ireland',
                'state_label'     => 'County (Optional)',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                // Eircode, not a numeric zip, 7-character alphanumeric
                // (e.g. "D02 AF30"), routes to the individual address.
                'zip_label'       => 'Eircode',
                'example_city'    => 'Dublin',
                'example_state'   => '',
                'example_zip'     => 'D02 AF30',
            ],
            'ZA' => [
                'label'           => 'South Africa',
                'state_label'     => 'Province (Optional)',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                'zip_label'       => 'Postal Code',
                'example_city'    => 'Cape Town',
                'example_state'   => 'Western Cape',
                'example_zip'     => '8001',
            ],
            'DE' => [
                'label'           => 'Germany',
                // German addresses (Straße, PLZ, Ort) don't include the
                // Bundesland (federal state) at all, it's implied by the
                // postal code/city, not written on the envelope. Left in
                // as an optional free field rather than removed outright,
                // same treatment as County/Region above.
                'state_label'     => 'State / Bundesland (Optional)',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                'zip_label'       => 'Postal Code (PLZ)',
                'example_city'    => 'Berlin',
                'example_state'   => '',
                'example_zip'     => '10115',
            ],
            'OTHER' => [
                'label'           => 'Other / International',
                'state_label'     => 'State / Province / Region',
                'state_maxlength' => 0,
                'state_uppercase' => false,
                'zip_label'       => 'Zip / Postal Code',
                'example_city'    => 'City',
                'example_state'   => 'State/Province',
                'example_zip'     => 'Postal Code',
            ],
        ];
    }

/**
 * The popular holidays seeded into the Calendar Holidays list until an
 * admin first customizes it. All fixed dates; labels go through
 * paintops_spelling() so they track the business's country (Company Profile
 * > Country), these four read the same in US and UK English.
 */
function paintops_default_calendar_holidays(): array {
    return [
        ['type' => 'fixed', 'month' => 12, 'day' => 24, 'label' => paintops_spelling('Christmas Eve', 'Christmas Eve')],
        ['type' => 'fixed', 'month' => 12, 'day' => 25, 'label' => paintops_spelling('Christmas Day', 'Christmas Day')],
        ['type' => 'fixed', 'month' => 12, 'day' => 31, 'label' => paintops_spelling("New Year's Eve", "New Year's Eve")],
        ['type' => 'fixed', 'month' => 1,  'day' => 1,  'label' => paintops_spelling("New Year's Day", "New Year's Day")],
    ];
}

/**
 * Starter Job Classifications, a second, independent axis from Job
 * Category (which describes the trade/type of work). This describes
 * the nature of how the job came about (a routine repaint vs. new
 * construction vs. a referral channel vs. storm/insurance work), used
 * for the profit-by-classification breakdown on the Profits page.
 *
 * IDs 1-5 match the values every existing job in the field already has
 * saved in its jobClass column (this used to be a hardcoded array in
 * paintops_get_job_class_name()), changing what those IDs mean, or their
 * order, would silently relabel every job ever entered. New entries
 * always get the next free ID instead.
 */
function paintops_default_job_classifications(): array {
    return [
        1 => 'Repaint',
        2 => 'New Construction',
        3 => 'Realtor',
        4 => 'Specialty or Small Project',
        5 => 'Other',
        6 => 'Property Management/HOA',
        7 => 'Insurance/Storm Restoration',
    ];
}

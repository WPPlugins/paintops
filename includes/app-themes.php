<?php
/**
 * PaintClarity - App Theme Library
 *
 * Lets an Administrator pick the app's whole look (PaintClarity > Settings >
 * Appearance) from a small library of templates instead of everything
 * being hardwired to the original steel-blue-on-white. The mechanics:
 * every color/radius the app's stylesheet (includes/job-style.php) and
 * the nav bar (paintops_render_app_nav() in manage-jobs.php) use now
 * reads a --po-* CSS custom property, each with the original value as
 * its var() fallback. A theme is just a named set of values for those
 * properties, plus an optional blob of extra CSS for looks the
 * variables alone can't express (e.g. Dark re-coloring the status
 * badges, Industrial squaring things off).
 *
 * "Classic" is the original look, kept pixel-identical: its accent is
 * defined as var(--nv-primary-accent, #4682B4), so a WP theme that set
 * that variable keeps working exactly as before. Site-wide by design
 * (one admin-chosen theme for the whole crew, Mike's call); a
 * per-user override could be layered on later by swapping which theme
 * paintops_app_theme() returns.
 *
 * Third-party/custom themes can be added with the paintops_app_themes
 * filter, same registry pattern as paintops_calculators in
 * trade-calculators.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The theme registry. Each entry: 'label', 'description' (shown on the
 * Appearance picker), 'vars' (CSS custom properties, see
 * includes/job-style.php for where each is consumed), and 'css' (extra
 * theme-specific rules appended after the variable block).
 */
function paintops_app_themes(): array {
    $themes = [

        'classic' => [
            'label'       => 'Classic',
            'description' => 'The original PaintClarity look, steel blue on white, rounded cards.',
            'vars'        => [
                // Deliberately defined via --nv-primary-accent so a WP
                // theme that already customizes the accent keeps working.
                '--po-accent'          => 'var(--nv-primary-accent, #437bab)', // 4.51:1 both ways (was #4682B4, 4.11)
                '--po-accent-soft'     => 'rgba(70,130,180,0.08)',
                '--po-accent-line'     => 'rgba(70,130,180,0.3)',
                '--po-heading'         => '#2f5aae',
                '--po-text'            => '#333',
                '--po-text-muted'      => '#666',
                '--po-text-soft'       => '#707783', // 4.51:1 on white (was #808792, 3.62)
                '--po-card-bg'         => '#fff',
                '--po-card-border'     => '#ddd',
                '--po-card-shadow'     => '0 1px 2px rgba(0,0,0,.04)',
                '--po-card-header-bg'  => 'rgba(220,219,197,0.16)',
                '--po-tile-bg'         => '#fafbfc',
                '--po-tile-border'     => '#e6e6e6',
                '--po-line'            => '#eee',
                '--po-hover'           => '#f5f7fa',
                '--po-input-border'    => '#ccc',
                '--po-btn2-bg'         => '#fff',
                '--po-positive'        => '#1e7e34',
                '--po-negative'        => '#c0392b',
                '--po-radius'          => '12px',
                '--po-radius-sm'       => '10px',
                '--po-radius-xs'       => '8px',
                '--po-radius-pill'     => '20px',
                '--po-nav-bg'          => 'var(--nv-primary-accent, #4682B4)',
                '--po-nav-active'      => '#B8AF7B',
                '--po-on-today'        => '#2b2819',
                '--po-menu-bg'         => '#fff',
                '--po-menu-border'     => '#ddd',
                '--po-menu-text'       => '#333',
                '--po-menu-hover'      => '#f2f2f2',
                '--po-tooltip-bg'      => '#ccd6e4',
                '--po-on-tooltip'      => '#1f2d3d',
                '--po-tooltip-panel'   => '#23282d',
            ],
            'css'         => '',
        ],

        'dark' => [
            'label'       => 'Dark',
            'is_dark'     => true,
            'description' => 'Near-black background with high-contrast text, easy on the eyes, great on phones at a job site.',
            'vars'        => [
                // A medium blue tuned to satisfy BOTH uses at once: light
                // enough to read as link/accent text on the dark page
                // (~4.8:1 on the card bg, passes AA for normal text) AND
                // dark enough that WHITE button text on an accent-filled
                // button clears AA for large/bold button labels (~3.2:1).
                // The previous lighter #6ea8dc read well as text but left
                // white-on-accent buttons (Save, Add Quote, etc.) at only
                // ~2.5:1. Don't lighten this back past ~#5a9bd8 without
                // re-checking button contrast.
                '--po-accent'          => '#4f93d6',
                // A dark theme cannot satisfy both sides with one accent: for
                // a link to clear 4.5:1 on the near-black card the accent must
                // be LIGHT, and for white button text to clear 4.5:1 it must
                // be DARK. There is no colour that does both (the two
                // requirements are Lx >= 0.25 and Lx <= 0.18). So the accent
                // stays light for links, 4.88:1 on the card, and the button
                // flips its INK instead: near-black on the accent is 5.71:1.
                '--po-on-accent'       => '#0f1419',
                // AI buttons (.paintops-btn-ai): translucent steel field +
                // lightened text on the dark card (contrast-checked ~7:1).
                '--po-ai-bg'           => 'rgba(79,147,214,0.12)',
                '--po-ai-bg-hover'     => 'rgba(79,147,214,0.2)',
                '--po-ai-text'         => '#9cc4e8',
                '--po-ai-border'       => 'rgba(79,147,214,0.35)',
                '--po-accent-soft'     => 'rgba(110,168,220,0.12)',
                '--po-accent-line'     => 'rgba(110,168,220,0.35)',
                '--po-heading'         => '#9cc3e8',
                '--po-text'            => '#e2e6ea',
                '--po-text-muted'      => '#9aa4af',
                '--po-text-soft'       => '#8b96a3',
                '--po-card-bg'         => '#1d232b',
                '--po-card-border'     => '#333c47',
                '--po-card-shadow'     => '0 1px 3px rgba(0,0,0,.5)',
                '--po-card-header-bg'  => 'rgba(110,168,220,0.08)',
                '--po-tile-bg'         => '#171c22',
                '--po-tile-border'     => '#2c343e',
                '--po-line'            => '#2c343e',
                '--po-hover'           => '#242c35',
                '--po-input-border'    => '#3a444f',
                '--po-btn2-bg'         => '#1d232b',
                '--po-positive'        => '#4ec06d',
                '--po-negative'        => '#ff7a6b',
                '--po-radius'          => '12px',
                '--po-radius-sm'       => '10px',
                '--po-radius-xs'       => '8px',
                '--po-radius-pill'     => '20px',
                // The rail was #34567a, a mid slate blue that read as the one
                // LIGHT element in a near-black theme (Mike 2026-09-14: "the
                // dark theme nav menu is not dark"). Every other theme's rail
                // is the darkest structural surface on the page: seaside
                // #293241, sunset #14213d, industrial #2b2f33. Dark now
                // matches that relationship. Sits just above the body
                // (#14181d) so the rail reads as its own chrome surface, and
                // the nav ink measures 10.77:1 with the marker at 8.45:1.
                '--po-nav-bg'          => '#1b212a',
                '--po-nav-active'      => '#8f8551',
                '--po-on-today'        => '#161409',
                '--po-menu-bg'         => '#1d232b',
                '--po-menu-border'     => '#333c47',
                '--po-menu-text'       => '#dfe4e9',
                '--po-menu-hover'      => '#2a323c',
                '--po-tooltip-bg'      => '#3a444f',
                '--po-on-tooltip'      => '#e8ecf0',
                '--po-tooltip-panel'   => '#0d1117',
            ],
            // The variables cover everything job-style.php draws, but the
            // app also carries a lot of small INLINE styles (gray helper
            // text, white-ish badges) written for a light page. CSS can't
            // beat an inline style without !important, so the attribute-
            // substring overrides below retarget the handful of inline
            // colors used everywhere (grep "#777" etc. across includes/ to
            // see them). Hacky but contained, and only Dark needs it,
            // since the other themes keep light surfaces.
            'css'         => '
body, body.paintops-app-canvas { background: #14181d; color: #e2e6ea; }
.paintops-app-root { padding: 16px; border-radius: 10px; }
h1, h2, h3, h4 { color: #e2e6ea; }
a { color: #4f93d6; }
[style*="color:#777"], [style*="color:#555"], [style*="color:#888"], [style*="color:#666"], [style*="color: #777"], [style*="color: #555"] { color: #9aa4af !important; }
[style*="color:#b00"] { color: #ff7a6b !important; }
[style*="color:green"] { color: #4ec06d !important; }
[style*="background:#eee"], [style*="background:#f1f1f1"], [style*="background:#fafafa"], [style*="background:#f5f5f5"], [style*="background:#f9f9f9"] { background: #242c35 !important; color: #cfd6dd !important; }
[style*="background:#dff0d8"], [style*="background:#d7f5d7"] { background: #1f3d28 !important; color: #7ddc95 !important; }
[style*="border:1px solid #ddd"], [style*="border:1px solid #eee"], [style*="border-bottom:1px solid #eee"] { border-color: #333c47 !important; }
.job-badge-quote     { background: #2a323c; color: #aab4bf; }
.job-badge-estimate  { background: #1e2c3d; color: #8fbbe8; }
.job-badge-bid       { background: #3a2f18; color: #e0b463; }
.job-badge-job       { background: #1f3d28; color: #7ddc95; }
.job-badge-complete-yes { background: #1f3d28; color: #7ddc95; }
.job-badge-complete-no  { background: #43221e; color: #ff9c90; }
.job-badge-muted     { background: #2a323c; color: #9aa4af; }
.job-form select { background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 12 8\'%3E%3Cpath fill=\'%23aab4bf\' d=\'M1 1l5 5 5-5\'/%3E%3C/svg%3E"); }
.job-form input, .job-form select, .job-form textarea,
.paintops-email-quote-box input[type="email"], .paintops-email-quote-box input[type="text"], .paintops-email-quote-box textarea,
input[type="text"], input[type="email"], input[type="date"], input[type="number"], select, textarea { background-color: #12161b !important; color: #e2e6ea !important; }
',
        ],

        'industrial' => [
            'label'       => 'Industrial',
            'description' => 'Concrete grays, gunmetal menus, slate-blue accent, squared-off corners.',
            'vars'        => [
                // Petrol teal accent (replaced the original safety-orange,
                // which failed contrast on the light-gray surfaces, only
                // ~2.8:1 as link text, ~3.1:1 behind white button text).
                // Teal clears both (~4.9:1 on the card bg, ~5.4:1 behind
                // white) and reads brighter/livelier than the slate it
                // replaced, while still suiting the concrete/steel look.
                // accent-soft/line are teal tints so the primary stat tile
                // / table headers match.
                '--po-accent'          => '#0e7490',
                '--po-accent-soft'     => 'rgba(14,116,144,0.10)',
                '--po-accent-line'     => 'rgba(14,116,144,0.40)',
                '--po-heading'         => '#0e7490',
                '--po-text'            => '#212529',
                '--po-text-muted'      => '#5f6368',
                '--po-text-soft'       => '#6b7175', // 4.50:1 on #f4f4f5 (was #80868b, 3.35)
                '--po-card-bg'         => '#f4f4f5',
                '--po-card-border'     => '#9aa0a6',
                '--po-card-shadow'     => 'none',
                '--po-card-header-bg'  => '#e4e6e8',
                '--po-tile-bg'         => '#e9eaec',
                '--po-tile-border'     => '#b8bdc3',
                '--po-line'            => '#cfd3d7',
                '--po-hover'           => '#e4e6e8',
                '--po-input-border'    => '#9aa0a6',
                '--po-btn2-bg'         => '#f4f4f5',
                '--po-positive'        => '#2e7d32',
                '--po-negative'        => '#c62828',
                '--po-radius'          => '2px',
                '--po-radius-sm'       => '2px',
                '--po-radius-xs'       => '2px',
                '--po-radius-pill'     => '4px',
                '--po-nav-bg'          => '#2b2f33',
                // The teal accent works directly as the active nav pill:
                // its distinctly cyan hue reads as "highlighted" against the
                // neutral gunmetal pills (plus ~2.5:1 luminance), and white
                // label text stays readable (~5.4:1). (The slate accent
                // needed a separate lighter tint here because it was too
                // close in both hue and value to the gunmetal.)
                '--po-nav-active'      => '#0e7490',
                '--po-on-today'        => '#ffffff',
                '--po-menu-bg'         => '#33383d',
                '--po-menu-border'     => '#1f2327',
                '--po-menu-text'       => '#e8eaed',
                '--po-menu-hover'      => '#40464c',
                '--po-tooltip-bg'      => '#9aa0a6',
                '--po-on-tooltip'      => '#16181a',
                '--po-tooltip-panel'   => '#1f2327',
            ],
            'css'         => '
body, body.paintops-app-canvas { background: #e9eaec; }
.cs-financial-box, .job-card, .paintops-email-quote-box, .cs-rank-card { border-width: 2px; }
.job-form-section { letter-spacing: 1px; border-left-width: 6px; }
h1.job-title, .job-card .job-title { text-transform: uppercase; letter-spacing: 0.5px; }
.job-badge { border-radius: 2px; }
/* Square the corners that use hardcoded radii (Resources cards, Job Board
   columns/cards, job search box) so they match the squared Industrial look. */
.rl-toolbar, .rl-admin-form-card, .rl-resource-list li, .rl-ai-panel, .rl-ai-card, .rl-embed-wrap iframe,
.rl-toolbar input, .rl-toolbar select,
.paintops-pipeline-column, .paintops-pipeline-card, .paintops-jobsearch-box, .paintops-jobsearch-box input { border-radius: 2px !important; }
',
        ],

        'sunset' => [
            'label'       => 'Retro',
            'description' => 'Bold navy & amber, deep-navy anchor with a warm amber pop on clean gray and white. (Palette: coolors 000000 / 14213d / fca311 / e5e5e5 / ffffff.)',
            'vars'        => [
                // Deep navy (#14213D): the anchor for links/buttons/nav bar.
                // White labels on it read at ~15:1, so it doubles as accent
                // and nav color. accent-soft/line are AMBER tints so the
                // palette's warm pop shows on the primary stat tile / headers.
                '--po-accent'          => '#14213d',
                '--po-accent-soft'     => 'rgba(252,163,17,0.16)',
                '--po-accent-line'     => 'rgba(252,163,17,0.40)',
                '--po-heading'         => '#14213d',
                '--po-text'            => '#1f2430',
                '--po-text-muted'      => '#5a6070',
                '--po-text-soft'       => '#717683', // 4.54:1 on white (was #8b909b, 3.20)
                '--po-card-bg'         => '#ffffff',
                '--po-card-border'     => '#e0e0e0',
                '--po-card-shadow'     => '0 1px 3px rgba(0,0,0,.08)',
                // Warm amber-tinted card headers (a soft tint of #FCA311); a
                // navy heading on it reads at high contrast.
                '--po-card-header-bg'  => '#fdeccb',
                '--po-tile-bg'         => '#f6f6f6',
                '--po-tile-border'     => '#e5e5e5',
                '--po-line'            => '#e5e5e5',
                '--po-hover'           => '#fbf2db',
                '--po-input-border'    => '#cccccc',
                '--po-btn2-bg'         => '#ffffff',
                '--po-positive'        => '#1e7e34',
                '--po-negative'        => '#c0392b',
                '--po-radius'          => '12px',
                '--po-radius-sm'       => '10px',
                '--po-radius-xs'       => '8px',
                '--po-radius-pill'     => '18px',
                '--po-nav-bg'          => '#14213d',
                // Black active pill (white label = 21:1), a bold retro anchor.
                '--po-nav-active'      => '#000000',
                '--po-on-today'        => '#ffffff',
                '--po-menu-bg'         => '#ffffff',
                '--po-menu-border'     => '#e0e0e0',
                '--po-menu-text'       => '#1f2430',
                '--po-menu-hover'      => '#fbf2db',
                // Full amber (#FCA311) tooltip bubble, the palette pop; navy
                // panel text on it reads at high contrast.
                '--po-tooltip-bg'      => '#fca311',
                '--po-on-tooltip'      => '#3d2a00',
                '--po-tooltip-panel'   => '#14213d',
            ],
            'css'         => '
body, body.paintops-app-canvas { background: #ededed; }
',
        ],

        'seaside' => [
            'label'       => 'Seaside',
            'description' => 'Coastal navy & coral, steel-navy accent and nav, a coral active pill, sea-foam headers, sky-blue tints on clean white. (Palette: coolors 3d5a80 / 98c1d9 / e0fbfc / ee6c4d / 293241.)',
            'vars'        => [
                // Steel navy (#3D5A80) is the workhorse accent: 7.06:1 as
                // text on white and behind white button/nav labels, so it
                // drives links, buttons and the nav bar. Coral is the pop
                // (see nav-active + css below), used only where it can carry
                // DARK text, as a button/label color with white text it is
                // just 3.05:1 and would fail AA.
                '--po-accent'          => '#3D5A80',
                '--po-accent-soft'     => 'rgba(61,90,128,0.10)',
                '--po-accent-line'     => 'rgba(61,90,128,0.30)',
                '--po-heading'         => '#293241',
                '--po-text'            => '#2b3440',
                // (2026-07-19, Mike round 3) The lightened muted/soft inks
                // were too faint on Seaside surfaces, both now equal the
                // main ink, effectively REMOVING the fade on this theme
                // (his words: remove these completely). Other themes keep
                // their own values.
                '--po-text-muted'      => '#5b6673',
                '--po-text-soft'       => '#6b7684',
                '--po-card-bg'         => '#ffffff',
                '--po-card-border'     => '#d7e3ec',
                '--po-card-shadow'     => '0 1px 3px rgba(41,50,65,.06)',
                // Sea-foam header: the palette's pale cyan. navy heading on
                // it = 11.9:1.
                '--po-card-header-bg'  => '#e0fbfc',
                '--po-tile-bg'         => '#f2fbfd',
                '--po-tile-border'     => '#d3e6ec',
                '--po-line'            => '#e6f1f5',
                '--po-hover'           => '#eef7fb',
                '--po-input-border'    => '#b6cdda',
                '--po-btn2-bg'         => '#ffffff',
                '--po-positive'        => '#1e7e34',
                '--po-negative'        => '#c0392b',
                // (2026-09-13 visual pass) Were 12/10/8/20. A 12px card
                // corner reads consumer; business software sits at 4-6px,
                // which is what makes a panel look like a record rather
                // than a widget. The pill radius stays for status chips,
                // where a full round IS the convention.
                '--po-radius'          => '6px',
                '--po-radius-sm'       => '5px',
                '--po-radius-xs'       => '4px',
                '--po-radius-pill'     => '20px',
                // Structural navy. The rail, the phone bar and the classic
                // app bar all read this. #293241 is the palette's deep
                // charcoal navy; the steel blue #3D5A80 stays as --po-accent,
                // i.e. reserved for things you can act on.
                '--po-nav-bg'          => '#293241',
                // Coral (#EE6C4D) active pill, the signature coastal pop.
                // The nav normally puts WHITE text on the active pill, but
                // white-on-coral is only 3.05:1; the css block below flips
                // the active label to dark navy (#1a2330 on coral = 5.19:1).
                '--po-nav-active'      => '#EE6C4D',
                '--po-on-today'        => '#2e130d',
                '--po-menu-bg'         => '#ffffff',
                '--po-menu-border'     => '#d7e3ec',
                '--po-menu-text'       => '#2b3440',
                '--po-menu-hover'      => '#eef7fb',
                '--po-tooltip-bg'      => '#98C1D9',
                '--po-on-tooltip'      => '#15242e',
                '--po-tooltip-panel'   => '#293241',
            ],
            // (2026-07-19) The old coral-active-pill contrast override was
            // removed with the retired pills nav; the unified app bar marks
            // the active item with accent-colored TEXT on the card surface.
            // Follow-up (Mike, same day): coral as the ACTIVE color on the
            // wide-screen top bar read weak, so the active item uses the
            // palette charcoal #293241 instead (his spec). Desktop bar
            // only (.pab-*); the phone bottom bar keeps the accent. The
            // body-prefixed selector outguns the bar's own
            // 3-class !important rule, which prints later in the document.
            'css'         => '
body, body.paintops-app-canvas { background: #eef1f5; }
body .paintops-appbar .pab-item.is-active { background: #f2fbfd !important; color: #293241 !important; }
:root { --po-app-bg: #eef1f5; }
',
        ],

    ];

    return (array) apply_filters('paintops_app_themes', $themes);
}

/**
 * One-time move for sites sitting on a theme retired in 1.1.001.
 *
 * Three themes were cut after a measured contrast audit (see the notes for
 * the full table):
 *
 *   modern -> classic   Effectively a duplicate: the same steel blue on the
 *                       same white, differing by a couple of points of hue
 *                       and 2px of corner radius. Nothing is lost.
 *   mist   -> seaside   The quietest of the light themes and the worst
 *                       offender on soft text (2.65:1); seaside is the same
 *                       cool register and measured clean throughout.
 *   fresh  -> dark      Overlapped dark's role and carried the worst number
 *                       in the audit: white on its gold accent at 1.61:1,
 *                       and muted text at 1.00:1 in wp-admin, which is the
 *                       same colour as the background it sat on. Fixing it
 *                       would have meant replacing the gold, at which point
 *                       it is no longer Fresh.
 *
 * paintops_app_theme() already falls back to seaside for an unknown slug, so
 * nothing breaks without this. The migration exists so the SETTINGS SCREEN
 * shows an accurate selection and so each site lands on the nearest survivor
 * rather than all three collapsing onto the default.
 *
 * Gated by its own option: a site that later picks a different theme keeps
 * it through every future update.
 */
function paintops_migrate_retired_themes(): void {
    if (get_option('paintops_themes_retired_1_1_001')) {
        return;
    }

    $moves = [
        'modern' => 'classic',
        'mist'   => 'seaside',
        'fresh'  => 'dark',
    ];

    $current = (string) get_option('paintops_app_theme', '');
    if (isset($moves[$current])) {
        update_option('paintops_app_theme', $moves[$current]);
    }

    update_option('paintops_themes_retired_1_1_001', 1);
}

/**
 * The active theme's key, validated against the registry so a stale
 * option value (e.g. a filter-added theme later removed) falls back to
 * Classic instead of emitting an empty variable block.
 */
function paintops_app_theme(): string {
    $theme = (string) get_option('paintops_app_theme', 'seaside');
    $themes = paintops_app_themes();
    return isset($themes[$theme]) ? $theme : 'seaside';
}

/**
 * The active theme's CSS: the :root variable set plus the theme's extra
 * rules. Returned as RAW CSS with no <style> wrapper, job-style.php
 * echoes it at the very END of its own stylesheet, inside its
 * (historically never-closed) <style> element, which is exactly what
 * makes a theme's extra rules land later in the cascade than the base
 * rules and win. Do not add <style> tags here: an opener emitted inside
 * an already-open style element is swallowed as invalid CSS text.
 * Returns the Classic block at minimum, so callers never need a
 * fallback.
 */
/**
 * The theme tokens that are safe to emit inside wp-admin.
 *
 * WHY THIS LIST EXISTS. The app stylesheet, and the theme tokens with it,
 * load on PaintClarity's own wp-admin screens as well as the front-end app
 * (see paintops_enqueue_app_assets_early()). In the app the theme owns the
 * whole surface, so light text on a near-black card is exactly right. In
 * wp-admin it does not: WordPress paints its own white panels and #f0f0f1
 * page, and a dark theme's --po-text landed on them at 1.25:1. The Fresh
 * theme's muted text measured 1.00:1, the same colour as the background it
 * sat on, which is invisible rather than merely hard to read.
 *
 * The rule is now simple and structural: A THEME STYLES THE APP, NOT THE
 * WORDPRESS ADMIN. SHAPE ONLY carries through. No colour token of any kind
 * does, so every admin screen reads identically whichever theme is chosen
 * and no future theme can reintroduce the whole class of bug. Everything
 * omitted falls back to the light default baked into paintops-app.css's own
 * var() fallbacks.
 *
 * --po-positive and --po-negative were in this list on the first pass and
 * were removed: they LOOK like neutral status tokens but they are tuned to
 * the theme's own surface. Dark's pair (#4ec06d, #ff7a6b) is built for a
 * near-black card and measures 2.31:1 and 2.55:1 on wp-admin's white, so
 * allowing them through would have re-created in miniature exactly the bug
 * this list exists to prevent. If a token names a colour, it does not belong
 * here.
 */
function paintops_admin_safe_theme_vars(): array {
    return ['--po-radius', '--po-radius-sm', '--po-radius-xs'];
}

/**
 * @param bool $admin True to emit only the admin-safe subset above.
 */
function paintops_app_theme_css(bool $admin = false): string {
    $themes = paintops_app_themes();
    $theme = $themes[paintops_app_theme()];

    /*
     * SAME RULE AS THE ADMIN CASE, SECOND SURFACE. A dark theme may only
     * paint a page PaintClarity actually owns.
     *
     * In the sidebar shell the plugin renders its own document, so its
     * `body { background: #14181d }` wins and the whole surface is dark. In
     * the CLASSIC layout the app renders inside the WordPress theme's
     * template, that theme's stylesheet loads later and its white body wins,
     * and the page ends up with the dark theme's LIGHT TEXT on WHITE: the
     * screen title measured 1.62:1, and the body carries no PaintClarity
     * class and no wrapper to scope around.
     *
     * Forcing the body with !important was the obvious fix and is worse: on
     * the app page the site's own header and footer would then sit on
     * near-black with their own dark text. Trading an unreadable app for an
     * unreadable header is not a fix.
     *
     * So a dark theme degrades to shape-only outside the shell, exactly as
     * it does in wp-admin, and the light defaults in paintops-app.css carry
     * the page. Someone on classic + Dark gets a readable light app instead
     * of a broken dark one. This is a long-standing bug, not new in 1.1.001.
     */
    // Since the 1.2.064 build the classic layout wraps the app in
    // .paintops-app-root (paintops.php, the shortcode), so a dark theme has
    // a surface of its own to paint there too and is no longer shape-only
    // outside the shell (Mike 2026-09-29: "apply to both layouts"). Its
    // rules are SCOPED to that wrapper in the classic layout, see below,
    // so the theme's own header and footer keep their light text.
    $owns_page = !$admin;

    $shape_only = $admin;
    $in_canvas  = !$admin && !empty($GLOBALS['paintops_canvas_active']);

    $safe = $shape_only ? paintops_admin_safe_theme_vars() : null;

    $out = "\n/* PaintClarity theme: " . esc_html(paintops_app_theme())
        . ($shape_only ? ' (shape-only subset)' : '')
        . " (PaintClarity > Settings > Appearance) */\n:root {\n";
    foreach ((array) ($theme['vars'] ?? []) as $name => $value) {
        if ($safe !== null && !in_array($name, $safe, true)) {
            continue;
        }
        // Var names come from the registry (code or a dev's filter), not
        // user input, but sanitize anyway since this is raw CSS output.
        $name = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $name);
        $value = str_replace(['<', '>', '{', '}'], '', (string) $value);
        $out .= "    {$name}: {$value};\n";
    }
    $out .= "}\n";

    // The per-theme extra rules paint navs, headers and panels, all of which
    // are app furniture that does not exist in wp-admin. Skipped there for
    // the same reason as the colour tokens above.
    $extra = $shape_only ? '' : trim((string) ($theme['css'] ?? ''));
    if ($extra !== '' && !empty($theme['is_dark']) && !$in_canvas) {
        // Classic layout: every dark rule is prefixed with the wrapper so
        // nothing leaks into the WordPress theme's chrome. body rules become
        // the wrapper's own background.
        $extra = paintops_scope_theme_css($extra, '.paintops-app-root');
    }
    if ($extra !== '') {
        $out .= $extra . "\n";
    }

    return $out;
}

/**
 * Prefix every selector of a flat stylesheet with $scope. A selector that
 * names body becomes the scope itself. The per-theme css blocks are simple
 * flat rules with no nesting or at-rules, which is all this handles.
 */
function paintops_scope_theme_css(string $css, string $scope): string {
    $out = '';
    foreach (explode('}', $css) as $block) {
        if (strpos($block, '{') === false) {
            continue;
        }
        [$sel, $body] = explode('{', $block, 2);
        $parts = [];
        foreach (explode(',', $sel) as $one) {
            $one = trim($one);
            if ($one === '') {
                continue;
            }
            if (preg_match('/^body(\.[a-z0-9_-]+)*$/i', $one)) {
                $parts[] = $scope;
            } else {
                $parts[] = $scope . ' ' . $one;
            }
        }
        if ($parts) {
            $out .= implode(', ', $parts) . ' {' . $body . "}\n";
        }
    }
    return $out;
}

<?php
/**
 * PaintClarity design system loader.
 *
 * The base stylesheet used to be authored inline here as one long open
 * style tag; it now ships as a static file (assets/css/paintops-app.css)
 * and goes through the WordPress styles API (wp.org review, 2026-07-27).
 * The active app theme's variable values and extra rules (see
 * includes/app-themes.php) attach as inline CSS on the same handle, so
 * they still print after the base rules and win the cascade exactly as
 * before. This file stays require-able from the router at every render
 * site; repeat calls no-op once the handle is enqueued.
 */

if (!defined('ABSPATH')) {
    exit;
}

paintops_enqueue_app_style();

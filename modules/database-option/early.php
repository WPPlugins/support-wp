<?php

if(!defined('ABSPATH')) { exit; }

// Entry point of option sampling and priming: included by the shared
// mu-plugin loader (wp-content/mu-plugins/000-support-wp.php) before all
// regular plugins, or by SUPPORT_WP_DATABASE_OPTION when the loader is missing.
if(defined('SUPPORT_WP_OPTIONS_EARLY'))
{
	return;
}

define('SUPPORT_WP_OPTIONS_EARLY', true);

require_once __DIR__.'/collector.php';

// early: still among the mu-plugins, before any regular plugin
SUPPORT_WP_OPTION_COLLECTOR::boot(!did_action('muplugins_loaded'));

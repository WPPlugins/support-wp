<?php

if(!defined('ABSPATH')) { exit; }

// Entry point of the PHP fatal error capture: included by the mu-plugin
// loader (wp-content/mu-plugins/000-support-wp-errors.php) before all
// regular plugins, or by SUPPORT_WP_ERRORS itself when the loader is missing.
if(defined('SUPPORT_WP_ERRORS_EARLY'))
{
	return;
}

define('SUPPORT_WP_ERRORS_EARLY', true);

require_once __DIR__.'/capture.php';

SUPPORT_WP_ERRORS_CAPTURE::register();

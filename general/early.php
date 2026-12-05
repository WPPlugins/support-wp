<?php

if(!defined('ABSPATH')) { exit; }

// Entry point of the mu-plugin loader (see SUPPORT_WP_EARLY_LOADER): loads
// the parts written into the loader, before all regular plugins.
(function() {
	$features = defined('SUPPORT_WP_EARLY_FEATURES') ? explode(',', (string) SUPPORT_WP_EARLY_FEATURES) : [];
	$modules = dirname(__DIR__).'/modules';

	if(in_array('errors', $features, true))
	{
		require_once $modules.'/errors/early.php';
	}

	if(in_array('options', $features, true))
	{
		require_once $modules.'/database-option/early.php';
	}
})();

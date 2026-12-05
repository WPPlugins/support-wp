<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Generic lazy loader for the settings / network settings tabs.
 *
 * Instead of rendering every tab on each page load (and forcing every module to
 * aggregate its data), the tab panels are rendered as empty placeholders and
 * their content is pulled in via admin-ajax.php when the tab becomes visible.
 *
 * The JSON response shape ({ item, data }) matches the existing
 * data-support-wp-ajax-load contract used by the dashboard widgets.
 *
 * Settings tabs register themselves via the 'support_wp_settings_tab_groups'
 * filter (single site, value = settings_fields() group) resp.
 * 'support_wp_multisite_settings_tab_groups' (multisite, value = nonce action).
 * The loader then wraps that tab's output in the appropriate <form>.
 */
class SUPPORT_WP_TABS
{
	public function __construct()
	{
		add_action('wp_ajax_support_wp_load_tab', [$this, 'wp_ajax_support_wp_load_tab']);
	}

	function wp_ajax_support_wp_load_tab()
	{
		$tab = isset($_POST['tab']) ? sanitize_key($_POST['tab']) : '';
		$context = (isset($_POST['context']) && $_POST['context'] === 'multisite') ? 'multisite' : 'single';

		$tabs_filter = $context === 'multisite' ? 'support_wp_multisite_tabs' : 'support_wp_tabs';
		$tabs = apply_filters($tabs_filter, []);

		$valid_nonce = isset($_POST['_support_wp_nonce'])
			&& wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_support_wp_nonce'])), 'support_wp_load_tab');

		// network tabs are super admin only (site admins also have manage_options)
		$capability = $context === 'multisite' ? 'manage_network_options' : 'manage_options';

		if(!$valid_nonce || !current_user_can($capability) || !is_array($tabs) || !isset($tabs[$tab]))
		{
			wp_die(wp_json_encode([
				'item' => $tab !== '' ? '#support-wp-tab-'.$tab : '',
				'data' => '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This section could not be loaded. Please reload the page.', 'support-wp').'</div>',
			]));
		}

		self::apply_page_request_context();

		wp_die(wp_json_encode([
			'item' => '#support-wp-tab-'.$tab,
			'data' => self::render_tab($tab, $context),
		]));
	}

	/**
	 * The tab markup is fetched through admin-ajax.php, so $_GET and
	 * $_SERVER['REQUEST_URI'] describe the ajax endpoint rather than the
	 * settings page the user is looking at. Re-apply the originating page's
	 * query args (table filters, pagination, sorting) and request URI so the
	 * tab renders the requested state and add_query_arg() calls inside it
	 * point back at the settings page.
	 */
	static function apply_page_request_context()
	{
		$query = isset($_POST['support_wp_page_query']) ? wp_unslash($_POST['support_wp_page_query']) : '';
		$path = isset($_POST['support_wp_page_path']) ? wp_unslash($_POST['support_wp_page_path']) : '';

		$parsed = [];
		if(is_string($query) && $query !== '')
		{
			parse_str($query, $parsed);
		}
		if(!is_array($parsed)) { $parsed = []; }

		// transport / ajax params must not leak into the rendered tab
		unset($parsed['action'], $parsed['_support_wp_nonce'], $parsed['context'], $parsed['support_wp_page_query'], $parsed['support_wp_page_path']);

		// keep the superglobals slashed, the way wp_magic_quotes() leaves them
		foreach($parsed as $key => $value)
		{
			$_GET[$key] = wp_slash($value);
			$_REQUEST[$key] = wp_slash($value);
		}

		// only keep an admin-relative path, e.g. /wp-admin/tools.php
		$path = preg_replace('#[^A-Za-z0-9_\-./]#', '', (string) $path);
		if($path !== '' && strpos($path, '..') === false)
		{
			$rebuilt_query = http_build_query($parsed);
			$_SERVER['REQUEST_URI'] = '/'.ltrim($path, '/').($rebuilt_query !== '' ? '?'.$rebuilt_query : '');
		}
	}

	/**
	 * Renders a single tab's content, wrapped in its settings <form> when the
	 * tab has registered a settings group / nonce.
	 */
	static function render_tab($tab, $context)
	{
		global $supportWpHelper;

		$groups_filter = $context === 'multisite' ? 'support_wp_multisite_settings_tab_groups' : 'support_wp_settings_tab_groups';
		$groups = apply_filters($groups_filter, []);
		$has_form = is_array($groups) && isset($groups[$tab]) && $groups[$tab] !== '';

		$hook = $context === 'multisite'
			? 'support_wp_multisite_settings_tab_'.$tab
			: 'support_wp_settings_tab_'.$tab;

		ob_start();

		// result block stashed by a modal's submit step (modal_finish())
		echo $supportWpHelper->modal_take_pending_notice($tab);

		if($has_form && $context === 'multisite')
		{
			$supportWpHelper->multisite_settings_tab_form_open($groups[$tab], $tab);
			do_action($hook);
			$supportWpHelper->multisite_settings_tab_form_close($tab);
		}
		else if($has_form)
		{
			$supportWpHelper->settings_tab_form_open($groups[$tab], $tab);
			do_action($hook);
			$supportWpHelper->settings_tab_form_close($tab);
		}
		else
		{
			do_action($hook);
		}

		return ob_get_clean();
	}
}

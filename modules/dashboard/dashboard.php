<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_DASHBOARD
{
	public function __construct()
	{
		add_action('admin_menu', [$this, 'add_dashboard_menu_item']);

		// settings tab (top-level entry, no group)
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 2);
		add_action('support_wp_settings_tab_statistics', [$this, 'support_wp_settings_tab_statistics']);

		add_filter('support_wp_deprecated_options', [$this, 'support_wp_deprecated_options']);
	}

	// Hexowatch is no longer used (visual checks run in WP Supra)
	function support_wp_deprecated_options($options)
	{
		foreach(['id', 'url', 'token', 'last_action_at'] as $key)
		{
			$options[] = 'support_wp_hexowatch_'.$key;
		}

		return $options;
	}

	function add_dashboard_menu_item()
	{
		add_submenu_page(
			'index.php', // Parent slug (Dashboard)
			__('Analytics & Reports', 'support-wp'), // Page title
			__('Analytics & Reports', 'support-wp'), // Menu title
			'manage_options', // Capability
			'support_wp_dashboard', // Menu slug
			[$this, 'display_dashboard_page'], // Callback function
			1 // Position
		);
	}

	function support_wp_tabs($tabs)
	{
		$tabs['statistics'] = esc_html__('Statistics', 'support-wp');
		return $tabs;
	}

	function display_dashboard_page()
	{
		wp_enqueue_script('support-wp-settings');

		echo '<div class="wrap">';
			echo '<h1>'.esc_html__('Analytics & Reports', 'support-wp').'</h1>';
			$this->render_widgets();
		echo '</div>';
	}

	function support_wp_settings_tab_statistics()
	{
		// no page title: the tab bar of the services comes first (each service has its own title)
		echo '<div class="support-wp-settings">';
			$this->render_widgets();
		echo '</div>';
	}

	/**
	 * Widgets of every connected service, one tab each (a service that is not
	 * connected prints nothing and gets no tab), or a notice when none is connected.
	 * The services register through the filter support_wp_dashboard_sections.
	 */
	private function render_widgets()
	{
		$sections = apply_filters('support_wp_dashboard_sections', []);
		$sections = is_array($sections) ? $sections : [];
		uasort($sections, function($a, $b) { return ($a['order'] ?? 10) <=> ($b['order'] ?? 10); });

		$panes = [];
		foreach($sections as $id => $section)
		{
			if(!isset($section['callback']) || !is_callable($section['callback'])) { continue; }
			ob_start();
				call_user_func($section['callback']);
			$html = ob_get_clean();
			if(trim($html) !== '') { $panes[sanitize_key((string) $id)] = ['label' => (string) ($section['label'] ?? $id), 'html' => $html]; }
		}

		if(count($panes) === 0)
		{
			echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('No service is connected yet. Matomo, Pulsetic, Cloudflare and Emailit are set up in WP Supra.', 'support-wp').'</div>';
			return;
		}

		echo '<div data-support-wp-panes>';
			// a tab bar only with more than one service; settings.js switches the panes
			if(count($panes) > 1)
			{
				echo '<nav class="support-wp-subtabs is-visible">';
					$first = true;
					foreach($panes as $id => $pane)
					{
						echo '<a href="#" role="button" class="'.($first ? 'tab-active' : '').'" data-support-wp-pane="'.esc_attr($id).'">'.esc_html($pane['label']).'</a>';
						$first = false;
					}
				echo '</nav>';
			}

			$first = true;
			foreach($panes as $id => $pane)
			{
				echo '<div class="support-wp-pane'.($first ? ' is-active' : '').'" data-support-wp-pane-id="'.esc_attr($id).'">';
					// the widgets escape their own output
					echo $pane['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</div>';
				$first = false;
			}
		echo '</div>';
	}
}

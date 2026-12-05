<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_INIT
{
	function __construct()
	{
		// translation
		add_action('init', [$this, 'load_textdomain']);
		
		// enqueue scripts
		add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);
		add_action('wp_enqueue_scripts', [$this, 'frontend_enqueue_scripts']);
		
		// add menu to settings
		add_action('admin_menu', [$this, 'admin_menu']);
		
		// add network admin menu
		add_action('network_admin_menu', [$this, 'network_admin_menu']);

		// default grouping of the settings tab menu (collapsible groups)
		add_filter('support_wp_tab_groups', [$this, 'default_tab_groups']);
		add_filter('support_wp_multisite_tab_groups', [$this, 'default_multisite_tab_groups']);
		
		// menu to topbar
		add_action('admin_bar_menu', [$this, 'admin_bar_menu'], 125);
		
		// add hint to footer
		add_action('admin_footer_text', [$this, 'admin_footer_text']);
		
		// hide all notices on plugin edit (like wp-rocket notices etc.)
		// runs on in_admin_header (right before admin_notices fires) instead of init,
		// so notices that plugins only register later (e.g. Eventin on admin_head)
		// are removed as well
		add_action('in_admin_header', [$this, 'hide_admin_notices'], 99999);
		
		// add extra link to plugins page
		add_action('plugin_action_links_support-wp/support-wp.php', [$this, 'add_action_links']);
		add_action('network_admin_plugin_action_links_support-wp/support-wp.php', [$this, 'multisite_add_action_links']);
	}
	
    // Loads the language files and normalizes the locale.
    public function load_textdomain()
	{
        $domain = 'support-wp';
        $locale = is_admin() && function_exists('get_user_locale') ? get_user_locale() : get_locale();

        $locale = $this->normalize_locale($locale);
        $mofile = $domain.'-'.$locale.'.mo';

        $global_path = WP_LANG_DIR.'/plugins/'.$mofile;
        if(file_exists($global_path))
		{
            load_textdomain($domain, $global_path);
        }

        $plugin_path = SUPPORT_WP_DIR.'/languages/'.$mofile;
        if(file_exists($plugin_path))
		{
            load_textdomain($domain, $plugin_path);
        }
    }

    private function normalize_locale($locale)
	{
        $map = [
            'de_' => 'de_DE'
        ];

        foreach($map as $prefix => $target)
		{
            if(strpos($locale, $prefix) === 0)
			{
                return $target;
            }
        }

        return $locale;
    }
	
	function admin_enqueue_scripts()
	{
		// version with the file time: a changed file reaches the browser also without a new plugin version
		wp_enqueue_style('support-wp-general', esc_url(SUPPORT_WP_URL).'/assets/css/general.css', false, esc_attr(SUPPORT_WP_VERSION.'.'.(int) @filemtime(SUPPORT_WP_DIR.'/assets/css/general.css')));
		
		wp_register_script('support-wp-chartjs', esc_url(SUPPORT_WP_URL).'/assets/js/chart.bundle.min.js', false, '4.4.1', true);
		wp_register_script('support-wp-settings', esc_url(SUPPORT_WP_URL).'/assets/js/settings.js', ['support-wp-chartjs'], esc_attr(SUPPORT_WP_VERSION.'.'.(int) @filemtime(SUPPORT_WP_DIR.'/assets/js/settings.js')), true);
		wp_add_inline_script('support-wp-settings', 'const supportWpSettings = '.wp_json_encode([
			'unsavedText' => esc_html__('unsaved', 'support-wp'),
			'copiedText' => esc_html__('Copied', 'support-wp'),
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'ajaxNonce' => wp_create_nonce('support_wp_action_textchange_discovery'),
			'unsavedConfirmText' => esc_html__('You have unsaved changes. Discard them and switch tab?', 'support-wp'),
			'tabErrorText' => esc_html__('This section could not be loaded. Please reload the page.', 'support-wp'),
			'closeText' => esc_html__('Close', 'support-wp'),
		]), 'before');
	}

	function frontend_enqueue_scripts()
	{
		if(is_user_logged_in())
		{
        	wp_enqueue_style('frontend-logged-in', esc_url(SUPPORT_WP_URL).'/assets/css/frontend-logged-in.css', false, esc_attr(SUPPORT_WP_VERSION));
		}
	}
	
	function admin_menu()
	{
		add_management_page(
			esc_html__('Maintenance & Support Utilities', 'support-wp'),
			esc_html__('Maintenance & Support Utilities', 'support-wp'),
			'manage_options',
			'support_wp',
			[$this, 'support_wp_settings']
		);
	}
	
	function support_wp_settings()
	{
		wp_enqueue_script('support-wp-settings');

		echo '<div class="wrap">';
		
			echo '<div class="support-wp-settings-head">';
				echo '<div class="support-wp-settings-hero">';
					echo '<div class="support-wp-settings-hero-inner">';
						echo '<a href="'.esc_url(admin_url().'tools.php?page=support_wp').'">';
							echo '<img src="'.esc_url(SUPPORT_WP_URL).'/assets/images/wp_supra_logo_weiss.webp" alt="'.esc_html__('WP Supra', 'support-wp').'">';
						echo '</a>';
					echo '</div>';
				echo '</div>';
				echo '<div class="support-wp-settings-links">';
					echo '<ul>';
						echo '<li>'.esc_html__('Learn more:', 'support-wp').'</li>';
						echo '<li><a href="https://wpsupra.com" target="_blank">'.esc_html__('WP Supra', 'support-wp').'</a></li>';
						echo '<li><a href="https://pr24.ch" target="_blank">'.esc_html__('PR24 Ltd.', 'support-wp').'</a></li>';
					echo '</ul>';
				echo '</div>';
			echo '</div>';
			
			// empty h2 because wordpress notices are placed directly under the first h2 element
			echo '<h2 style="display:none;"></h2>';

			// "Settings saved." notice after a redirect from options.php
			settings_errors();

			// actions
			do_action('support_wp_action');

			$tabs = apply_filters('support_wp_tabs', []);
			if(isset($tabs) && is_array($tabs) && count($tabs) > 0)
			{
				$requested_tab = isset($_REQUEST['tab']) ? sanitize_key(wp_unslash($_REQUEST['tab'])) : '';
				$initial_tab = isset($tabs[$requested_tab]) ? $requested_tab : '';
				$tab_nonce = wp_create_nonce('support_wp_load_tab');

				$groups = apply_filters('support_wp_tab_groups', []);

				echo '<div class="support-wp-tabs"'.($initial_tab !== '' ? ' data-support-wp-initial-tab="'.esc_attr($initial_tab).'"' : '').'>';
					echo '<ul class="support-wp-tabs-menu">';
						$this->render_tabs_menu($tabs, is_array($groups) ? $groups : []);
					echo '</ul>';

					echo '<div class="support-wp-tabs-content">';
						$this->render_subtab_bars($tabs, is_array($groups) ? $groups : []);
						foreach($tabs as $tab_key => $tab_name)
						{
							$tab_attributes = wp_json_encode([
								'action' => 'support_wp_load_tab',
								'context' => 'single',
								'tab' => $tab_key,
								'_support_wp_nonce' => $tab_nonce,
							]);

							echo '<div class="support-wp-tabs-item" id="support-wp-tab-'.esc_attr($tab_key).'" data-support-wp-ajax-load data-support-wp-attributes=\''.esc_attr($tab_attributes).'\'>';
								echo '<div class="support-wp-spinner-inline"></div>';
							echo '</div>';
						}
					echo '</div>';
				echo '</div>';
			}
		echo '</div>';
	}
	
	function network_admin_menu()
	{
		add_menu_page(
			esc_html__('Maintenance & Support Utilities', 'support-wp'),
			esc_html__('Maintenance & Support Utilities', 'support-wp'),
			'manage_options',
			'support_wp_multisite',
			[$this, 'support_wp_multisite_settings'],
			'dashicons-admin-settings',
			25
		);
	}
	
	function support_wp_multisite_settings()
	{
		wp_enqueue_script('support-wp-settings');
		
		echo '<div class="wrap">';
		
			echo '<div class="support-wp-settings-head">';
				echo '<div class="support-wp-settings-hero">';
					echo '<div class="support-wp-settings-hero-inner">';
						echo '<a href="'.esc_url(admin_url().'tools.php?page=support_wp').'">';
							echo '<img src="'.esc_url(SUPPORT_WP_URL).'/assets/images/wp_supra_logo_weiss.webp" alt="'.esc_html__('WP Supra', 'support-wp').'">';
						echo '</a>';
					echo '</div>';
				echo '</div>';
				echo '<div class="support-wp-settings-links">';
					echo '<ul>';
						echo '<li>'.esc_html__('Learn more:', 'support-wp').'</li>';
						echo '<li><a href="https://wpsupra.com" target="_blank">'.esc_html__('WP Supra', 'support-wp').'</a></li>';
						echo '<li><a href="https://pr24.ch" target="_blank">'.esc_html__('PR24 Ltd.', 'support-wp').'</a></li>';
					echo '</ul>';
				echo '</div>';
			echo '</div>';
			
			// empty h2 because wordpress notices are placed directly under the first h2 element
			echo '<h2 style="display:none;"></h2>';

			// actions (also processes the settings save handlers and echoes their notices)
			do_action('support_wp_multisite_action');

			$tabs = apply_filters('support_wp_multisite_tabs', []);
			if(isset($tabs) && is_array($tabs) && count($tabs) > 0)
			{
				$requested_tab = '';
				if(isset($_POST['support_wp_saved_tab'])) { $requested_tab = sanitize_key(wp_unslash($_POST['support_wp_saved_tab'])); }
				else if(isset($_REQUEST['tab'])) { $requested_tab = sanitize_key(wp_unslash($_REQUEST['tab'])); }
				$initial_tab = isset($tabs[$requested_tab]) ? $requested_tab : '';
				$tab_nonce = wp_create_nonce('support_wp_load_tab');

				$groups = apply_filters('support_wp_multisite_tab_groups', []);

				echo '<div class="support-wp-tabs"'.($initial_tab !== '' ? ' data-support-wp-initial-tab="'.esc_attr($initial_tab).'"' : '').'>';
					echo '<ul class="support-wp-tabs-menu">';
						$this->render_tabs_menu($tabs, is_array($groups) ? $groups : []);
					echo '</ul>';

					echo '<div class="support-wp-tabs-content">';
						$this->render_subtab_bars($tabs, is_array($groups) ? $groups : []);
						foreach($tabs as $tab_key => $tab_name)
						{
							$tab_attributes = wp_json_encode([
								'action' => 'support_wp_load_tab',
								'context' => 'multisite',
								'tab' => $tab_key,
								'_support_wp_nonce' => $tab_nonce,
							]);

							echo '<div class="support-wp-tabs-item" id="support-wp-tab-'.esc_attr($tab_key).'" data-support-wp-ajax-load data-support-wp-attributes=\''.esc_attr($tab_attributes).'\'>';
								echo '<div class="support-wp-spinner-inline"></div>';
							echo '</div>';
						}
					echo '</div>';
				echo '</div>';
			}
		echo '</div>';
	}
	
	/**
	 * Default grouping of the single-site settings tab menu (also the sites of a multisite,
	 * which only have part of these tabs: tabs that do not exist and empty groups are left out).
	 *
	 * Structure: [ group_id => [ 'label' => (string), 'icon' => (dashicon), 'tabs' => [ tab_key, ... ] ] ].
	 * Groups render as collapsible sections; tab keys not listed in any group
	 * stay as plain top-level entries above the groups ("Notes & Hints",
	 * "Statistics"). An entry of 'tabs' can itself be a set of tabs
	 * ([ id => [ 'label' => ..., 'tabs' => [...] ] ]): one menu entry, its tabs
	 * as a tab bar above the content (see render_subtab_bars()).
	 */
	function default_tab_groups($groups)
	{
		$groups['maintenance'] = [
			'label' => esc_html__('Maintenance', 'support-wp'),
			'icon' => 'dashicons-update',
			'tabs' => ['updates', 'plugins', 'mail', 'cronjob'],
		];
		$groups['performance'] = [
			'label' => esc_html__('Performance', 'support-wp'),
			'icon' => 'dashicons-performance',
			'tabs' => [
				'performance_cache' => [
					'label' => esc_html__('Cache', 'support-wp'),
					'tabs' => ['cache', 'cache_php', 'cache_object', 'cache_http'],
				],
				'performance_database' => [
					'label' => esc_html__('Database', 'support-wp'),
					'tabs' => ['database', 'database_cleanup', 'database_tables'],
				],
				'media',
				'tweaks',
			],
		];
		$groups['tools'] = [
			'label' => esc_html__('Tools', 'support-wp'),
			'icon' => 'dashicons-admin-tools',
			'tabs' => ['maintenance_mode', 'temp_login', 'staging', 'textchanges', 'notice_hider', 'storage_usage'],
		];
		$groups['analysis'] = [
			'label' => esc_html__('Analysis', 'support-wp'),
			'icon' => 'dashicons-search',
			'tabs' => [
				'system_info',
				'analysis_log' => [
					'label' => esc_html__('Log', 'support-wp'),
					'tabs' => ['log', 'log_debug', 'log_errors'],
				],
				'analysis_database' => [
					'label' => esc_html__('Database analysis', 'support-wp'),
					'tabs' => ['database_option', 'database_meta', 'database_queries'],
				],
				'analysis_requests' => [
					'label' => esc_html__('Request analysis', 'support-wp'),
					'tabs' => ['database_ajax', 'database_restapi', 'database_http'],
				],
			],
		];

		return $groups;
	}

	/**
	 * Default grouping of the network (multisite) settings tab menu: the same groups,
	 * with the network-wide tabs.
	 */
	function default_multisite_tab_groups($groups)
	{
		$groups['maintenance'] = [
			'label' => esc_html__('Maintenance', 'support-wp'),
			'icon' => 'dashicons-update',
			'tabs' => ['updates', 'plugins', 'mail', 'cronjob'],
		];
		$groups['performance'] = [
			'label' => esc_html__('Performance', 'support-wp'),
			'icon' => 'dashicons-performance',
			'tabs' => [
				'performance_cache' => [
					'label' => esc_html__('Cache', 'support-wp'),
					'tabs' => ['cache', 'cache_php', 'cache_object', 'cache_http'],
				],
				'performance_database' => [
					'label' => esc_html__('Database', 'support-wp'),
					'tabs' => ['database', 'database_cleanup', 'database_tables'],
				],
				'media',
				'tweaks',
			],
		];
		$groups['tools'] = [
			'label' => esc_html__('Tools', 'support-wp'),
			'icon' => 'dashicons-admin-tools',
			'tabs' => ['connect', 'matomo', 'notice_hider', 'storage_usage'],
		];
		$groups['analysis'] = [
			'label' => esc_html__('Analysis', 'support-wp'),
			'icon' => 'dashicons-search',
			'tabs' => [
				'system_info',
				'analysis_log' => [
					'label' => esc_html__('Log', 'support-wp'),
					'tabs' => ['log', 'log_debug', 'log_errors'],
				],
			],
		];

		return $groups;
	}

	// Icons of the top-level entries that are not in a group (WordPress dashicons, no extra stylesheet)
	const TAB_ICONS = [
		'notes' => 'dashicons-sticky',
		'statistics' => 'dashicons-chart-area',
	];

	/**
	 * The entries of a group that exist: tab key => label for a tab,
	 * set id => [ 'label', 'tabs' => [ key => label ] ] for a set of tabs.
	 */
	private function group_entries($group, $tabs)
	{
		$entries = [];
		$group_tabs = (isset($group['tabs']) && is_array($group['tabs'])) ? $group['tabs'] : [];
		foreach($group_tabs as $id => $entry)
		{
			if(is_array($entry))
			{
				$set = [];
				$set_tabs = (isset($entry['tabs']) && is_array($entry['tabs'])) ? $entry['tabs'] : [];
				foreach($set_tabs as $key)
				{
					if(isset($tabs[$key])) { $set[$key] = $tabs[$key]; }
				}
				if(count($set) > 0)
				{
					$entries[sanitize_key((string) $id)] = ['label' => isset($entry['label']) ? (string) $entry['label'] : (string) $id, 'tabs' => $set];
				}
			}
			else if(isset($tabs[$entry]))
			{
				$entries[$entry] = $tabs[$entry];
			}
		}
		return $entries;
	}

	private function menu_icon($icon)
	{
		return $icon ? '<span class="support-wp-tabs-icon dashicons '.esc_attr($icon).'" aria-hidden="true"></span>' : '';
	}

	/**
	 * Render the settings tab menu, splitting the flat $tabs list into the
	 * collapsible groups defined via the *_tab_groups filters. Ungrouped tabs
	 * are printed first as plain entries; empty groups are skipped.
	 */
	private function render_tabs_menu($tabs, $groups)
	{
		// collect every tab key that belongs to a group (also inside a set of tabs)
		$grouped_keys = [];
		foreach($groups as $group)
		{
			foreach($this->group_entries($group, $tabs) as $key => $entry)
			{
				if(is_array($entry)) { foreach(array_keys($entry['tabs']) as $set_key) { $grouped_keys[$set_key] = true; } }
				else { $grouped_keys[$key] = true; }
			}
		}

		// ungrouped tabs stay as plain top-level entries
		foreach($tabs as $tab_key => $tab_name)
		{
			if(isset($grouped_keys[$tab_key])) { continue; }
			$icon = self::TAB_ICONS[$tab_key] ?? '';
			echo '<li class="support-wp-tabs-menu-item"><a href="#support-wp-tab-'.esc_attr($tab_key).'"><span class="support-wp-tabs-label">'.$this->menu_icon($icon).esc_html($tab_name).'</span></a></li>';
		}

		// grouped tabs
		$first_group = true;
		foreach($groups as $group_id => $group)
		{
			$group_id = sanitize_key((string) $group_id);
			$group_label = isset($group['label']) ? (string) $group['label'] : $group_id;
			$entries = $this->group_entries($group, $tabs);
			if(count($entries) === 0) { continue; }

			$panel_id = 'support-wp-tabs-group-'.$group_id;

			echo '<li class="support-wp-tabs-group'.($first_group ? ' support-wp-tabs-group-first' : '').'" data-support-wp-group="'.esc_attr($group_id).'">';
				echo '<button type="button" class="support-wp-tabs-group-toggle" aria-expanded="false" aria-controls="'.esc_attr($panel_id).'">';
					echo '<span class="support-wp-tabs-group-label">'.$this->menu_icon($group['icon'] ?? '').esc_html($group_label).'</span>';
					echo '<span class="support-wp-tabs-group-arrow" aria-hidden="true"></span>';
				echo '</button>';
				echo '<ul class="support-wp-tabs-group-items" id="'.esc_attr($panel_id).'">';
					foreach($entries as $key => $entry)
					{
						if(is_array($entry))
						{
							// a set of tabs: one entry, opens its first tab; the others through the tab bar
							$first = array_key_first($entry['tabs']);
							echo '<li class="support-wp-tabs-menu-item"><a href="#support-wp-tab-'.esc_attr($first).'" data-support-wp-subtabs="'.esc_attr(implode(' ', array_keys($entry['tabs']))).'">'.esc_html($entry['label']).'</a></li>';
						}
						else
						{
							echo '<li class="support-wp-tabs-menu-item"><a href="#support-wp-tab-'.esc_attr($key).'">'.esc_html($entry).'</a></li>';
						}
					}
				echo '</ul>';
			echo '</li>';
			$first_group = false;
		}
	}

	/**
	 * The tab bars of the sets of tabs (e.g. "Database analysis"), above the
	 * content; settings.js shows the one whose tab is open.
	 */
	private function render_subtab_bars($tabs, $groups)
	{
		foreach($groups as $group)
		{
			foreach($this->group_entries($group, $tabs) as $entry)
			{
				if(!is_array($entry) || count($entry['tabs']) < 2) { continue; }
				echo '<nav class="support-wp-subtabs" data-support-wp-subtabs="'.esc_attr(implode(' ', array_keys($entry['tabs']))).'" aria-label="'.esc_attr($entry['label']).'">';
					foreach($entry['tabs'] as $key => $label)
					{
						echo '<a href="#support-wp-tab-'.esc_attr($key).'">'.esc_html($label).'</a>';
					}
				echo '</nav>';
			}
		}
	}

	function admin_bar_menu($wp_admin_bar)
	{
		if(current_user_can('manage_options'))
		{
			global $supportWpHelper;

			$nodes = [];
			$nodes = apply_filters('support_wp_admin_bar_nodes_before', $nodes);
			$main_node_title_has_warning = apply_filters('support_wp_admin_bar_main_node_title_has_warning', false);

			$main_node_title = '';
			if($main_node_title_has_warning) { $main_node_title .= ' <span class="ab-icon support-wp-icon-alert"></span>'; }
			else { $main_node_title .= '<span class="ab-icon support-wp-icon"></span>'; }
			$main_node_title .= '<span class="ab-label">'.esc_html__('Maintenance & Support', 'support-wp').'</span>';

			$nodes[] = [
				'id' => 'support_wp',
				'title' => $main_node_title,
				'href' => admin_url().'tools.php?page=support_wp',
				'parent' => false,
			];

			$nodes = apply_filters('support_wp_admin_bar_nodes_after', $nodes);

			// Multisite Network Settings
			if(is_multisite() && is_super_admin())
			{
				$nodes[] = [
					'id' => 'support_wp_settings',
					'title' => esc_html__('Site Settings', 'support-wp'),
					'href' => admin_url().'tools.php?page=support_wp',
					'parent' => 'support_wp',
				];
				
				$nodes[] = [
					'id' => 'support_wp_multisite',
					'title' => esc_html__('Network Settings', 'support-wp'),
					'href' => admin_url().'network/admin.php?page=support_wp_multisite',
					'parent' => 'support_wp'
				];
			}
			else
			{
				$nodes[] = [
					'id' => 'support_wp_settings',
					'title' => esc_html__('Settings', 'support-wp'),
					'href' => admin_url().'tools.php?page=support_wp',
					'parent' => 'support_wp',
				];
			}

			// Contact WP Supra
			$nodes[] = [
				'id' => 'support_wp_contact',
				'title' => esc_html__('Contact WP Supra', 'support-wp'),
				'href' => 'https://wpsupra.com/contact/',
				'parent' => 'support_wp',
				'meta' => ['target' => '_blank'],
			];

			// Add nodes to admin bar
			foreach($nodes as $node)
			{
				// Entferne parent = false
				if(empty($node['parent'])) { unset($node['parent']); }
				$wp_admin_bar->add_node($node);
			}

			// Static Node for performance stats
			if(current_user_can('manage_options') && !class_exists('\QueryMonitor'))
			{
				$support_wp_adminbar_show_stats = get_option('support_wp_adminbar_show_stats');
				if($support_wp_adminbar_show_stats === 'yes')
				{
					$wp_admin_bar->add_node([
						'id' => 'support_wp_1',
						'title' => esc_html(get_num_queries().'Q / '.timer_stop().'s / '.$supportWpHelper->bsize(memory_get_usage())),
						'href' => admin_url().'tools.php?page=support_wp',
					]);
				}
			}
		}
	}
	
	function admin_footer_text($footer)
	{
		if(current_user_can('manage_options'))
		{
			$footer .= ' <span style="font-style: italic;">';
				$footer .= sprintf(esc_html__('WP maintenance by %1$s, a service provided by %2$s.', 'support-wp'),
					'<a href="https://support-wp.ch" target="_blank">'.esc_html__('WP Supra', 'support-wp').'</a>',
					'<a href="https://pr24.ch" target="_blank">'.esc_html__('PR24 Ltd.', 'support-wp').'</a>'
				);
			$footer .= '</span>';
			return $footer;
		}
	}
	
	function hide_admin_notices()
	{
		global $pagenow;

		// WordPress.Security.NonceVerification.Recommended	: Nonce verification not necessary here, the verification takes place at a higher level
		if($pagenow === 'tools.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'support_wp'))
		{
			remove_all_actions('admin_notices');
		}
	}
	
	function add_action_links($links)
	{
		$links[] = '<a href="'.admin_url().'tools.php?page=support_wp">'.esc_html__( 'Settings', 'support-wp').'</a>';	
		
		return $links;
	}
	
	function multisite_add_action_links($links)
	{
		$links[] = '<a href="'.admin_url().'network/admin.php?page=support_wp_multisite">'.esc_html__( 'Network Settings', 'support-wp').'</a>';	
		
		return $links;
	}
}

<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_UPDATES
{
	private string $url = '';
	private array $disabled_plugin_updates = ['populated' => 'no', 'results' => []];
	private array $disabled_theme_updates = ['populated' => 'no', 'results' => []];
	private array $optimised_plugins = ['populated' => 'no', 'results' => []];
	private array $major_plugins = ['populated' => 'no', 'results' => []];
	private array $unknown_update_plugins = ['populated' => 'no', 'results' => []];
	private array $plugin_snapshot = ['populated' => 'no', 'data' => null];

	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }
			
		if(is_multisite())
		{
			// add options & settings (multisite does not support via register_settings)
			add_filter('support_wp_multisite_options', [$this, 'support_wp_options']);
			add_action('support_wp_multisite_action', [$this, 'support_wp_multisite_action_settings_save']);

			// add tabs
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 3);
			add_action('support_wp_multisite_settings_tab_updates', [$this, 'support_wp_settings_tab_updates'], 1);
			add_action('support_wp_multisite_settings_tab_plugins', [$this, 'support_wp_settings_tab_plugins'], 1);
			add_filter('support_wp_multisite_settings_tab_groups', function($groups) { $groups['updates'] = 'support_wp_multisite_save_updates'; return $groups; });
		}
		else
		{
			// add options & settings
			add_action('admin_init', [$this, 'admin_init_register_settings']);
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// add tabs
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 8);
			add_action('support_wp_settings_tab_updates', [$this, 'support_wp_settings_tab_updates'], 1);
			add_action('support_wp_settings_tab_plugins', [$this, 'support_wp_settings_tab_plugins'], 1);
			add_filter('support_wp_settings_tab_groups', function($groups) { $groups['updates'] = 'support_wp_settings_updates'; return $groups; });
		}

		// update / plugin actions run as ajax modals (single + multisite; tables are network-wide)
		add_action('wp_ajax_support_wp_updates_force_check', [$this, 'wp_ajax_support_wp_updates_force_check']);
		add_action('wp_ajax_support_wp_updates_download_plugin_info', [$this, 'wp_ajax_support_wp_updates_download_plugin_info']);
		add_action('wp_ajax_support_wp_updates_reinstall_plugin', [$this, 'wp_ajax_support_wp_updates_reinstall_plugin']);
		add_action('wp_ajax_support_wp_updates_disable_plugin', [$this, 'wp_ajax_support_wp_updates_disable_plugin']);
		add_action('wp_ajax_support_wp_updates_enable_plugin', [$this, 'wp_ajax_support_wp_updates_enable_plugin']);
		add_action('wp_ajax_support_wp_updates_disable_theme', [$this, 'wp_ajax_support_wp_updates_disable_theme']);
		add_action('wp_ajax_support_wp_updates_enable_theme', [$this, 'wp_ajax_support_wp_updates_enable_theme']);
		add_action('wp_ajax_support_wp_updates_mark_major', [$this, 'wp_ajax_support_wp_updates_mark_major']);
		add_action('wp_ajax_support_wp_updates_unmark_major', [$this, 'wp_ajax_support_wp_updates_unmark_major']);
		add_action('wp_ajax_support_wp_plugin_snapshot_create', [$this, 'wp_ajax_support_wp_plugin_snapshot_create']);
		add_action('wp_ajax_support_wp_plugin_snapshot_delete', [$this, 'wp_ajax_support_wp_plugin_snapshot_delete']);

		// the actions fired by cron
		add_action('support_wp_download_plugins_information_from_repository', [$this, 'download_plugins_information_from_repository']);
		add_action('support_wp_check_plugin_integrity', [$this, 'check_plugin_integrity']);

		// register the interval used by the plugin integrity check
		add_filter('cron_schedules', [$this, 'support_wp_cron_schedules']);

		// apply the settings for automatic updating
		add_action('plugins_loaded', [$this, 'enable_disable_auto_update']);
		
		// apply the settings to either disable the core updates or not
		add_filter('pre_site_transient_update_core', [$this, 'disable_core_updates']);
		
		// disable theme and plugin updates
		add_filter('http_request_args', [$this, 'prevent_plugin_update_check'], 10, 2);
		add_filter('site_transient_update_plugins', [$this, 'disable_plugin_update_display'], 1001, 1); // requires higher priority than standard 10 to hide certain pro plugins
		add_filter('http_request_args', [$this, 'prevent_theme_update_check'], 10, 2);
		add_filter('site_transient_update_themes', [$this, 'disable_theme_update_display'], 1001, 1); // requires higher priority than standard 10 to hide certain pro themes
		add_action('update_option_support_wp_disable_core_updates', [$this, 'push_core_update_disabled_change'], 10, 3);

		// disable all plugin / theme updates at once (same short-circuit approach as core)
		add_filter('pre_site_transient_update_plugins', [$this, 'disable_all_plugin_updates']);
		add_filter('pre_site_transient_update_themes', [$this, 'disable_all_theme_updates']);
		add_action('update_option_support_wp_disable_all_plugin_updates', [$this, 'push_all_plugin_updates_disabled_change'], 10, 3);
		add_action('update_option_support_wp_disable_all_theme_updates', [$this, 'push_all_theme_updates_disabled_change'], 10, 3);
		
		// core notices
		add_action('admin_notices', [$this, 'disable_support_wp_core_notice']);
		add_action('network_admin_notices', [$this, 'disable_support_wp_core_notice']);
		
		// plugin notices
		add_action('admin_notices', [$this, 'disable_support_wp_update_notice']);
		add_action('network_admin_notices', [$this, 'disable_support_wp_update_notice']);
		
		// theme notices
		add_action('admin_notices', [$this, 'disable_support_wp_theme_notice']);
		add_action('network_admin_notices', [$this, 'disable_support_wp_theme_notice']);
		
		// major plugin notices
		add_action('admin_notices', [$this, 'support_wp_major_plugins_notice']);
		add_action('network_admin_notices', [$this, 'support_wp_major_plugins_notice']);

		// notices for inactive plugins whose own update mechanism can't register while they stay inactive
		add_action('admin_notices', [$this, 'support_wp_unknown_update_plugins_notice']);
		add_action('network_admin_notices', [$this, 'support_wp_unknown_update_plugins_notice']);

		// plugin snapshot notice on the core plugins.php overview (single-site only for now)
		add_action('admin_notices', [$this, 'support_wp_plugin_snapshot_notice']);

		// add notices to plugins table row
		add_filter('plugin_row_meta', [$this, 'show_additional_notice'], 99, 2);

		// hide wordpress core update notices
		add_action('admin_head', [$this, 'disable_core_major_update_notice']);
		
		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_updates', 'support_wp_auto_updates_plugins');
		register_setting('support_wp_settings_updates', 'support_wp_auto_updates_themes');
		register_setting('support_wp_settings_updates', 'support_wp_auto_updates_translations');
		register_setting('support_wp_settings_updates', 'support_wp_auto_updates_core_minor');
		register_setting('support_wp_settings_updates', 'support_wp_auto_updates_core_major');
		register_setting('support_wp_settings_updates', 'support_wp_disable_core_updates');
		register_setting('support_wp_settings_updates', 'support_wp_disable_all_plugin_updates');
		register_setting('support_wp_settings_updates', 'support_wp_disable_all_theme_updates');
	}

	function support_wp_options($options)
	{
		$options['support_wp_auto_updates_plugins'] = 'no';
		$options['support_wp_auto_updates_themes'] = 'no';
		$options['support_wp_auto_updates_translations'] = 'yes';
		$options['support_wp_auto_updates_core_minor'] = 'yes';
		$options['support_wp_auto_updates_core_major'] = 'no';
		$options['support_wp_disable_core_updates'] = 'no';
		$options['support_wp_disable_all_plugin_updates'] = 'no';
		$options['support_wp_disable_all_theme_updates'] = 'no';
		$options['_support_wp_action_download_plugins_information_from_repository'] = '';
		
		return $options;
	}
	
	function support_wp_multisite_action_settings_save()
    {
        if(isset($_REQUEST['page']) && $_REQUEST['page'] === 'support_wp_multisite')
        {
            if(isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
            {
				if(current_user_can('manage_network_options') && isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_multisite_save_updates'))
				{
					global $supportWpHelper;

					$support_wp_auto_updates_plugins = isset($_POST['support_wp_auto_updates_plugins']) && $_POST['support_wp_auto_updates_plugins'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_auto_updates_plugins', $support_wp_auto_updates_plugins);

					$support_wp_auto_updates_themes = isset($_POST['support_wp_auto_updates_themes']) && $_POST['support_wp_auto_updates_themes'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_auto_updates_themes', $support_wp_auto_updates_themes);

					$support_wp_auto_updates_translations = isset($_POST['support_wp_auto_updates_translations']) && $_POST['support_wp_auto_updates_translations'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_auto_updates_translations', $support_wp_auto_updates_translations);

					$support_wp_auto_updates_core_minor = isset($_POST['support_wp_auto_updates_core_minor']) && $_POST['support_wp_auto_updates_core_minor'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_auto_updates_core_minor', $support_wp_auto_updates_core_minor);

					$support_wp_auto_updates_core_major = isset($_POST['support_wp_auto_updates_core_major']) && $_POST['support_wp_auto_updates_core_major'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_auto_updates_core_major', $support_wp_auto_updates_core_major);
					
					$previous_support_wp_disable_core_updates = get_site_option('support_wp_disable_core_updates', 'no');
					$support_wp_disable_core_updates = isset($_POST['support_wp_disable_core_updates']) && $_POST['support_wp_disable_core_updates'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_disable_core_updates', $support_wp_disable_core_updates);
					if($previous_support_wp_disable_core_updates !== $support_wp_disable_core_updates)
					{
						$this->push_core_update_disabled_change($previous_support_wp_disable_core_updates, $support_wp_disable_core_updates);
					}

					$previous_support_wp_disable_all_plugin_updates = get_site_option('support_wp_disable_all_plugin_updates', 'no');
					$support_wp_disable_all_plugin_updates = isset($_POST['support_wp_disable_all_plugin_updates']) && $_POST['support_wp_disable_all_plugin_updates'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_disable_all_plugin_updates', $support_wp_disable_all_plugin_updates);
					if($previous_support_wp_disable_all_plugin_updates !== $support_wp_disable_all_plugin_updates)
					{
						$this->push_all_plugin_updates_disabled_change($previous_support_wp_disable_all_plugin_updates, $support_wp_disable_all_plugin_updates);
					}

					$previous_support_wp_disable_all_theme_updates = get_site_option('support_wp_disable_all_theme_updates', 'no');
					$support_wp_disable_all_theme_updates = isset($_POST['support_wp_disable_all_theme_updates']) && $_POST['support_wp_disable_all_theme_updates'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_disable_all_theme_updates', $support_wp_disable_all_theme_updates);
					if($previous_support_wp_disable_all_theme_updates !== $support_wp_disable_all_theme_updates)
					{
						$this->push_all_theme_updates_disabled_change($previous_support_wp_disable_all_theme_updates, $support_wp_disable_all_theme_updates);
					}

					if($supportWpHelper->success_message === 'no')
					{
						$supportWpHelper->success_message = 'yes';
						echo '<div class="notice notice-success"><p>'.esc_html__('The settings have been saved.', 'support-wp').'</p></div>';
					}
				}
            }
        }
    }
	
	function support_wp_tabs($tabs)
	{
		$tabs['updates'] = esc_html__('Updates', 'support-wp');
		$tabs['plugins'] = esc_html__('Plugins', 'support-wp');

		return $tabs;
	}
	
	function support_wp_settings_tab_updates()
	{
		global $wpdb, $wp_version, $supportWpHelper;

		$support_wp_auto_updates_plugins = get_site_option('support_wp_auto_updates_plugins');
		$support_wp_auto_updates_themes = get_site_option('support_wp_auto_updates_themes');
		$support_wp_auto_updates_translations = get_site_option('support_wp_auto_updates_translations');
		$support_wp_auto_updates_core_minor = get_site_option('support_wp_auto_updates_core_minor');
		$support_wp_auto_updates_core_major = get_site_option('support_wp_auto_updates_core_major');
		$support_wp_disable_core_updates = get_site_option('support_wp_disable_core_updates');
		$support_wp_disable_all_plugin_updates = get_site_option('support_wp_disable_all_plugin_updates');
		$support_wp_disable_all_theme_updates = get_site_option('support_wp_disable_all_theme_updates');

		$gmt_offset = get_option('gmt_offset');
		$gmt_offset_seconds = $gmt_offset*3600;
		
		echo '<div class="support-wp-settings">';		
			echo '<h2>'.esc_html__('Updates', 'support-wp').'</h2>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Automatic updates', 'support-wp').'</h3>';

				if(defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED === true)
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('The constant %1$s is set in the file %2$s and may override the following settings.', 'support-wp'),
							'<code>'.esc_html__('define( \'AUTOMATIC_UPDATER_DISABLED\', true );', 'support-wp').'</code>',
							'<code>'.esc_html__('wp-config.php', 'support-wp').'</code>',
						);
					echo '</div>';
				}
				
				if(defined('WP_AUTO_UPDATE_CORE') && (WP_AUTO_UPDATE_CORE === true || WP_AUTO_UPDATE_CORE === 'minor'))
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('The constant %1$s is set in the file %2$s and may override the following settings.', 'support-wp'),
							'<code>'.esc_html__('define( \'WP_AUTO_UPDATE_CORE\', true );', 'support-wp').'</code>',
							'<code>'.esc_html__('wp-config.php', 'support-wp').'</code>',
						);
					echo '</div>';
				}
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Event', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Schedule', 'support-wp').'</strong></th>';
							echo '<th><strong>'.sprintf(esc_html__('Next run (UTC+%s)', 'support-wp'), esc_attr($gmt_offset)).'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td><input type="checkbox" id="support_wp_auto_updates_plugins" name="support_wp_auto_updates_plugins" value="yes" '.checked('yes', $support_wp_auto_updates_plugins, false).'> <label class="support-wp-label" for="support_wp_auto_updates_plugins">'.esc_html__('Automatically update plugins?', 'support-wp').'</label></td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($support_wp_auto_updates_plugins === 'yes' ? 'yes-alt' : 'marker').'"></span> '.($support_wp_auto_updates_plugins === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.($support_wp_auto_updates_plugins === 'yes' ? esc_attr(wp_get_schedule('wp_update_plugins')) : '&dash;').'</td>';
							echo '<td>'.($support_wp_auto_updates_plugins === 'yes' ? esc_attr(date_i18n('j. F Y - H:i', wp_next_scheduled('wp_update_plugins') + $gmt_offset_seconds)) : '&dash;').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td><input type="checkbox" id="support_wp_auto_updates_themes" name="support_wp_auto_updates_themes" value="yes" '.checked('yes', $support_wp_auto_updates_themes, false).'> <label class="support-wp-label" for="support_wp_auto_updates_themes">'.esc_html__('Automatically update themes?', 'support-wp').'</label></td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($support_wp_auto_updates_themes === 'yes' ? 'yes-alt' : 'marker').'"></span> '.($support_wp_auto_updates_themes === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.($support_wp_auto_updates_themes === 'yes' ? esc_attr(wp_get_schedule('wp_update_themes')) : '&dash;').'</td>';
							echo '<td>'.($support_wp_auto_updates_themes === 'yes' ? esc_attr(date_i18n('j. F Y - H:i', wp_next_scheduled('wp_update_themes') + $gmt_offset_seconds)) : '&dash;').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td><input type="checkbox" id="support_wp_auto_updates_translations" name="support_wp_auto_updates_translations" value="yes" '.checked('yes', $support_wp_auto_updates_translations, false).'> <label class="support-wp-label" for="support_wp_auto_updates_translations">'.esc_html__('Automatically update translation files?', 'support-wp').'</label></td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($support_wp_auto_updates_translations === 'yes' ? 'yes-alt' : 'marker').'"></span> '.($support_wp_auto_updates_translations === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.($support_wp_auto_updates_translations === 'yes' ? esc_attr(wp_get_schedule('wp_version_check')) : '&dash;').'</td>';
							echo '<td>'.($support_wp_auto_updates_translations === 'yes' ? esc_attr(date_i18n('j. F Y - H:i', wp_next_scheduled('wp_version_check') + $gmt_offset_seconds)) : '&dash;').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td><input type="checkbox" id="support_wp_auto_updates_core_minor" name="support_wp_auto_updates_core_minor" value="yes" '.checked('yes', $support_wp_auto_updates_core_minor, false).'> <label class="support-wp-label" for="support_wp_auto_updates_core_minor">'.esc_html__('Automatically install minor updates for WordPress Core? (6.0.0 > 6.0.1)', 'support-wp').'</label></td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($support_wp_auto_updates_core_minor === 'yes' ? 'yes-alt' : 'marker').'"></span> '.($support_wp_auto_updates_core_minor === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.($support_wp_auto_updates_core_minor === 'yes' ? esc_attr(wp_get_schedule('wp_version_check')) : '&dash;').'</td>';
							echo '<td>'.($support_wp_auto_updates_core_minor === 'yes' ? esc_attr(date_i18n('j. F Y - H:i', wp_next_scheduled('wp_version_check') + $gmt_offset_seconds)) : '&dash;').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td><input type="checkbox" id="support_wp_auto_updates_core_major" name="support_wp_auto_updates_core_major" value="yes" '.checked('yes', $support_wp_auto_updates_core_major, false).'> <label class="support-wp-label" for="support_wp_auto_updates_core_major">'.esc_html__('Automatically install major updates for WordPress Core? (6.0.0 > 6.1.0)', 'support-wp').'</label></td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($support_wp_auto_updates_core_major === 'yes' ? 'yes-alt' : 'marker').'"></span> '.($support_wp_auto_updates_core_major === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.($support_wp_auto_updates_core_major === 'yes' ? esc_attr(wp_get_schedule('wp_version_check')) : '&dash;').'</td>';
							echo '<td>'.($support_wp_auto_updates_core_major === 'yes' ? esc_attr(date_i18n('j. F Y - H:i', wp_next_scheduled('wp_version_check') + $gmt_offset_seconds)) : '&dash;').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Disable All Updates', 'support-wp').'</h3>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_disable_core_updates">'.esc_html__('Disable WordPress Core Updates', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_disable_core_updates" name="support_wp_disable_core_updates" value="yes" '.checked('yes', $support_wp_disable_core_updates, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enabling this option prevents WordPress from checking for new core updates and displaying the corresponding notifications in the admin dashboard.', 'support-wp').'</span></div>';
				echo '</div>';
				
				if($support_wp_disable_core_updates === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo esc_html__('Updates for the WordPress core are disabled.', 'support-wp');
					echo '</div>';
				}

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_disable_all_plugin_updates">'.esc_html__('Disable all plugin updates', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_disable_all_plugin_updates" name="support_wp_disable_all_plugin_updates" value="yes" '.checked('yes', $support_wp_disable_all_plugin_updates, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enabling this option prevents update information for any plugin from being requested or displayed, regardless of the list below.', 'support-wp').'</span></div>';
				echo '</div>';

				if($support_wp_disable_all_plugin_updates === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo esc_html__('Updates for all plugins are disabled.', 'support-wp');
					echo '</div>';
				}

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_disable_all_theme_updates">'.esc_html__('Disable all theme updates', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_disable_all_theme_updates" name="support_wp_disable_all_theme_updates" value="yes" '.checked('yes', $support_wp_disable_all_theme_updates, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enabling this option prevents update information for any theme from being requested or displayed, regardless of the list below.', 'support-wp').'</span></div>';
				echo '</div>';

				if($support_wp_disable_all_theme_updates === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo esc_html__('Updates for all themes are disabled.', 'support-wp');
					echo '</div>';
				}
				
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Disable certain plugin updates', 'support-wp').'</h3>';

				if(isset($this->disabled_plugin_updates['populated']) && $this->disabled_plugin_updates['populated'] === 'no')
				{
					$this->disabled_plugin_updates['populated'] = 'yes';
					$this->disabled_plugin_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
						$wpdb->base_prefix.'support_wp_auto_updates_plugins'
					]), OBJECT);
				}
				
				if(isset($this->disabled_plugin_updates['results']) && is_array($this->disabled_plugin_updates['results']) && count($this->disabled_plugin_updates['results']) > 0)
				{
					$all_plugins = get_plugins();
					foreach($this->disabled_plugin_updates['results'] as $disabled_plugin_update)
					{
						$plugin_name = esc_html__('Disabled plugin', 'support-wp');
						$plugin_slug = $disabled_plugin_update->slug;

						if(array_key_exists($disabled_plugin_update->slug, $all_plugins))
						{
							$plugin_name = $all_plugins[$disabled_plugin_update->slug]['Name'];
						}

						echo '<div class="support-wp-notice support-wp-notice-error support-wp-notice-row">';

							echo '<div class="support-wp-notice-row-text">';
								echo '<strong>'.esc_html($plugin_name).'</strong>';
								if(strlen($disabled_plugin_update->note) > 0)
								{
									echo '<span class="support-wp-description">'.esc_html($disabled_plugin_update->note).'</span>';
								}
							echo '</div>';

							echo '<div class="support-wp-notice-row-icons">';

								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr($plugin_slug).'">';
									echo '<span class="dashicons dashicons-tag" aria-hidden="true"></span>';
								echo '</span>';

								$user_created = get_user_by('id', $disabled_plugin_update->user_id_created);
								$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('Deleted user', 'support-wp');
								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Added on %1$s by %2$s', 'support-wp'), date_i18n('j. F Y - H:i', strtotime($disabled_plugin_update->time_created)), $user_login_name)).'">';
									echo '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>';
								echo '</span>';

							echo '</div>';

							echo '<div class="support-wp-notice-row-buttons">';
								$supportWpHelper->modal_trigger_button(esc_html__('Enable plugin update', 'support-wp'), 'support_wp_updates_enable_plugin', 'support_wp_updates_enable_plugin', 'button button-secondary', ['support_wp_auto_updates_plugins_id' => (string) $disabled_plugin_update->id]);
							echo '</div>';

						echo '</div>';
					}
				}
			
				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Disable plugin update', 'support-wp'), 'support_wp_updates_disable_plugin', 'support_wp_updates_disable_plugin');
				echo '</p>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Disable certain theme updates', 'support-wp').'</h3>';

				if(isset($this->disabled_theme_updates['populated']) && $this->disabled_theme_updates['populated'] === 'no')
				{
					$this->disabled_theme_updates['populated'] = 'yes';
					$this->disabled_theme_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
						$wpdb->base_prefix.'support_wp_auto_updates_themes'
					]), OBJECT);
				}
				
				if(isset($this->disabled_theme_updates['results']) && is_array($this->disabled_theme_updates['results']) && count($this->disabled_theme_updates['results']) > 0)
				{
					$all_themes = wp_get_themes();
					foreach($this->disabled_theme_updates['results'] as $disabled_theme_update)
					{
						$theme_name = esc_html__('Deactivated theme', 'support-wp');
						$theme_slug = $disabled_theme_update->slug;

						if(array_key_exists($disabled_theme_update->slug, $all_themes))
						{
							$theme_name = $all_themes[$disabled_theme_update->slug]['Name'];
						}

						echo '<div class="support-wp-notice support-wp-notice-error support-wp-notice-row">';

							echo '<div class="support-wp-notice-row-text">';
								echo '<strong>'.esc_html($theme_name).'</strong>';
								if(strlen($disabled_theme_update->note) > 0)
								{
									echo '<span class="support-wp-description">'.esc_html($disabled_theme_update->note).'</span>';
								}
							echo '</div>';

							echo '<div class="support-wp-notice-row-icons">';

								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr($theme_slug).'">';
									echo '<span class="dashicons dashicons-tag" aria-hidden="true"></span>';
								echo '</span>';

								$user_created = get_user_by('id', $disabled_theme_update->user_id_created);
								$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('Deleted user', 'support-wp');
								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Added on %1$s by %2$s', 'support-wp'), date_i18n('j. F Y - H:i', strtotime($disabled_theme_update->time_created)), $user_login_name)).'">';
									echo '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>';
								echo '</span>';

							echo '</div>';

							echo '<div class="support-wp-notice-row-buttons">';
								$supportWpHelper->modal_trigger_button(esc_html__('Enable theme update', 'support-wp'), 'support_wp_updates_enable_theme', 'support_wp_updates_enable_theme', 'button button-secondary', ['support_wp_auto_updates_themes_id' => (string) $disabled_theme_update->id]);
							echo '</div>';

						echo '</div>';
					}
				}
			
				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Disable theme update', 'support-wp'), 'support_wp_updates_disable_theme', 'support_wp_updates_disable_theme');
				echo '</p>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Force update check', 'support-wp').'</h3>';

				$last_update_check_core = get_site_transient('update_core');
				if(isset($last_update_check_core->last_checked))
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.sprintf(esc_html__('The last time updates for the core were checked for was on %s.', 'support-wp'), esc_attr(date_i18n('j. F Y - H:i', $last_update_check_core->last_checked + $gmt_offset_seconds))).'</div>';
				}
				
				$last_update_check_plugins = get_site_transient('update_plugins');
				if(isset($last_update_check_plugins->last_checked))
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.sprintf(esc_html__('Plugin updates were last checked for on %s.', 'support-wp'), esc_attr(date_i18n('j. F Y - H:i', $last_update_check_plugins->last_checked + $gmt_offset_seconds))).'</div>';
				}
				
				$last_update_check_themes = get_site_transient('update_themes');
				if(isset($last_update_check_themes->last_checked))
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.sprintf(esc_html__('Themes were last checked for updates on %s.', 'support-wp'), esc_attr(date_i18n('j. F Y - H:i', $last_update_check_themes->last_checked + $gmt_offset_seconds))).'</div>';
				}

				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Check for updates now', 'support-wp'), 'support_wp_updates_force_check', 'support_wp_updates_force_check');
				echo '</p>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Updates for language files', 'support-wp').'</h3>';
			
				$translation_updates = wp_get_translation_updates();
				if(isset($translation_updates) && is_array($translation_updates) && count($translation_updates) > 0)
				{
					require_once rtrim(ABSPATH, '/').'/wp-admin/includes/translation-install.php';
					$available_translations = wp_get_available_translations();
					$all_plugins = get_plugins();
				
					echo '<table class="widefat striped rounded">';
						echo '<thead>';
							echo '<tr>';
								echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Translation', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							foreach($translation_updates as $available_update)
							{
								$type = $available_update->type;
								$language = $available_update->language;
								$slug = $available_update->slug;

								if(isset($available_translations[$language]))
								{
									$language = $available_translations[ $language ]['native_name'];
								}
								
								$name = '';

								if('plugin' === $type)
								{
									foreach($all_plugins as $plugin)
									{
										if($slug === $plugin['TextDomain'])
										{
											$name = $plugin['Title'];
											break;
										}
									}
								}
								else if('theme' === $type)
								{
									$name = wp_get_theme($slug)->get('Name');
								}
								
								echo '<tr>';
									echo '<td>'.esc_html(ucfirst($type)).'</td>';
									echo '<td>';
										echo esc_html($language);
										if(!empty($name)) { echo '<br>'.esc_html($name); }
									echo '</td>';
								echo '</tr>';
							}
						echo '</tbody>';
					echo '</table>';
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('There are no updates available for language files.', 'support-wp').'</div>';	
				}
				
			echo '</div>';
			
		echo '</div>';
	}

	function support_wp_settings_tab_plugins()
	{
		global $wpdb, $wp_version, $supportWpHelper;

		$gmt_offset = get_option('gmt_offset');
		$gmt_offset_seconds = $gmt_offset*3600;

		echo '<div class="support-wp-settings">';
			echo '<h2>'.esc_html__('Plugins', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Major plugins', 'support-wp').'</h3>';
				echo '<p class="support-wp-description">'.esc_html__('Major plugins require special attention during updates. Please review the changelog carefully before updating, as changes may affect functionality, compatibility, integrations, or customizations.', 'support-wp').'</p>';

				if(isset($this->major_plugins['populated']) && $this->major_plugins['populated'] === 'no')
				{
					$this->major_plugins['populated'] = 'yes';
					$this->major_plugins['results'] = $wpdb->get_results($wpdb->prepare(
						"SELECT * FROM %i ORDER BY time_created DESC",
						[
							$wpdb->base_prefix.'support_wp_major_plugins'
						]
					), OBJECT);
				}

				if(isset($this->major_plugins['results']) && is_array($this->major_plugins['results']) && count($this->major_plugins['results']) > 0)
				{
					$all_plugins = get_plugins();

					foreach($this->major_plugins['results'] as $major_plugin)
					{
						$plugin_name = esc_html__('Major plugin', 'support-wp');
						$plugin_slug = $major_plugin->slug;

						if(array_key_exists($major_plugin->slug, $all_plugins))
						{
							$plugin_name = $all_plugins[$major_plugin->slug]['Name'];
						}

						echo '<div class="support-wp-notice support-wp-notice-warning support-wp-notice-row">';

							echo '<div class="support-wp-notice-row-text">';
								echo '<strong>'.esc_html($plugin_name).'</strong>';
								if(strlen($major_plugin->note) > 0)
								{
									echo '<span class="support-wp-description">'.esc_html($major_plugin->note).'</span>';
								}
							echo '</div>';

							echo '<div class="support-wp-notice-row-icons">';

								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr($plugin_slug).'">';
									echo '<span class="dashicons dashicons-tag" aria-hidden="true"></span>';
								echo '</span>';

								$user_created = get_user_by('id', $major_plugin->user_id_created);
								$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('Deleted user', 'support-wp');
								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Added on %1$s by %2$s', 'support-wp'), date_i18n('j. F Y - H:i', strtotime($major_plugin->time_created)), $user_login_name)).'">';
									echo '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>';
								echo '</span>';

							echo '</div>';

							echo '<div class="support-wp-notice-row-buttons">';
								$supportWpHelper->modal_trigger_button(esc_html__('Unmark as major', 'support-wp'), 'support_wp_updates_unmark_major', 'support_wp_updates_unmark_major', 'button button-secondary', ['support_wp_major_plugins_id' => (string) $major_plugin->id]);
							echo '</div>';

						echo '</div>';
					}
				}

				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Mark major plugin', 'support-wp'), 'support_wp_updates_mark_major', 'support_wp_updates_mark_major');
				echo '</p>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Plugins with unknown update status', 'support-wp').'</h3>';
				echo '<p class="support-wp-description">'.esc_html__('Some plugins use their own update mechanism instead of the WordPress.org repository. As a result, update information may not always be available in WordPress and updates might need to be installed manually.', 'support-wp').'</p>';

				$unknown_update_plugins = $this->get_unknown_update_plugins();

				$_support_wp_action_download_plugins_information_from_repository = get_site_option('_support_wp_action_download_plugins_information_from_repository');
				if(empty($_support_wp_action_download_plugins_information_from_repository))
				{
					echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Plugins without any repository information yet (never fetched, see "Overview of installed plugins" below) cannot be reliably checked here - some inactive plugins that are missing from wordpress.org may not show up below until you run "Update information now" at least once.', 'support-wp').'</div>';
				}

				if(is_array($unknown_update_plugins) && count($unknown_update_plugins) > 0)
				{
					foreach($unknown_update_plugins as $plugin_file => $unknown_update_plugin)
					{
						echo '<div class="support-wp-notice support-wp-notice-error support-wp-notice-row">';

							echo '<div class="support-wp-notice-row-text">';
								echo '<strong>'.esc_html($unknown_update_plugin['name']).'</strong>';
								if($unknown_update_plugin['reason'] === 'update_uri')
								{
									echo '<span class="support-wp-description">'.sprintf(esc_html__('Update URI host: %s', 'support-wp'), esc_html($unknown_update_plugin['repo_host'])).'</span>';
								}
								else
								{
									echo '<span class="support-wp-description">'.esc_html__('Not found in the WordPress.org plugin repository', 'support-wp').'</span>';
								}
							echo '</div>';

							echo '<div class="support-wp-notice-row-icons">';
								echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr($unknown_update_plugin['slug']).'">';
									echo '<span class="dashicons dashicons-tag" aria-hidden="true"></span>';
								echo '</span>';
							echo '</div>';

						echo '</div>';
					}
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('There are currently no inactive plugins with an unrecognised update mechanism.', 'support-wp').'</div>';
				}

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Plugin snapshot', 'support-wp').'</h3>';
				echo '<p class="support-wp-description">'.esc_html__('Remembers which plugins are currently active or inactive. Once taken, the plugins overview (Plugins > Installed Plugins) marks every plugin whose activation status has since changed, so you always know what still needs to be switched back on after deactivating everything for troubleshooting.', 'support-wp').'</p>';

				$plugin_snapshot = $this->get_plugin_snapshot();

				if(is_array($plugin_snapshot))
				{
					$user_created = get_user_by('id', $plugin_snapshot['user_id_created']);
					$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('Deleted user', 'support-wp');

					echo '<div class="support-wp-notice support-wp-notice-info">'.sprintf(esc_html__('Snapshot taken on %1$s by %2$s.', 'support-wp'),
						esc_html(date_i18n('j. F Y - H:i', $plugin_snapshot['time_created'] + $gmt_offset_seconds)),
						esc_html($user_login_name)
					).'</div>';

					echo '<p>';
						$supportWpHelper->modal_trigger_button(esc_html__('Update snapshot', 'support-wp'), 'support_wp_plugin_snapshot_create', 'support_wp_plugin_snapshot_create');
						echo ' ';
						$supportWpHelper->modal_trigger_button(esc_html__('Delete snapshot', 'support-wp'), 'support_wp_plugin_snapshot_delete', 'support_wp_plugin_snapshot_delete');
					echo '</p>';
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('No snapshot has been taken yet.', 'support-wp').'</div>';

					echo '<p>';
						$supportWpHelper->modal_trigger_button(esc_html__('Take snapshot', 'support-wp'), 'support_wp_plugin_snapshot_create', 'support_wp_plugin_snapshot_create');
					echo '</p>';
				}
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Reinstall plugin', 'support-wp').'</h3>';
				echo '<p class="support-wp-description">'.esc_html__('Downloads the currently installed version fresh from WordPress.org and overwrites the plugin\'s files. Useful for fixing missing or corrupted files without changing the version. Settings stored in the database are not affected.', 'support-wp').'</p>';

				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Reinstall plugin', 'support-wp'), 'support_wp_updates_reinstall_plugin', 'support_wp_updates_reinstall_plugin');
				echo '</p>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Overview of installed plugins', 'support-wp').'</h3>';

				$_support_wp_action_download_plugins_information_from_repository = get_site_option('_support_wp_action_download_plugins_information_from_repository');
				echo '<p>';
					$supportWpHelper->modal_trigger_button(
						sprintf(esc_html__('Update information now (Last updated: %s)', 'support-wp'),
							(!empty($_support_wp_action_download_plugins_information_from_repository) ? esc_attr(date_i18n('d.m.Y - H:i', $_support_wp_action_download_plugins_information_from_repository + $gmt_offset_seconds)) : esc_html__('niemals', 'support-wp'))
						),
						'support_wp_updates_download_plugin_info', 'support_wp_updates_download_plugin_info'
					);
				echo '</p>';

				$wp_latest = $this->check_core_updates();
				if(version_compare($wp_version, $wp_latest, '<'))
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('A WordPress update to version %s is available.', 'support-wp'), esc_attr($wp_latest));
					echo '</div>';
				}

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Repository', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Enabled', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Installed version', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Auto Updates', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Last updated', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Tested up to WP version', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Rating', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';

						$plugins = get_plugins();
						if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
						{
							// prevent unnecessary database queries per run
							$this->populate_optimised_plugins($plugins);

							// prepare table rows
							foreach($plugins as $key => $plugin)
							{
								// WordPress.Security.EscapeOutput.OutputNotEscaped: Already escaped inside render function
								$slug = $this->get_plugin_slug($key);
								echo $this->render_table_row($slug);
							}
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';

		echo '</div>';
	}

	
	function support_wp_cron_schedules($schedules)
	{
		if(!isset($schedules['support_wp_six_hours']))
		{
			$schedules['support_wp_six_hours'] = [
				'interval' => 6 * HOUR_IN_SECONDS,
				'display' => esc_html__('Every 6 hours', 'support-wp'),
			];
		}

		return $schedules;
	}

	function check_plugin_integrity()
	{
		// validate_active_plugins() lives in the same core file WordPress itself uses on wp-admin/plugins.php:
		// for every active plugin it checks whether the folder and the main plugin file still exist and are
		// readable, and deactivates the plugin (silently, no notice) if not. Reusing it here means we run the
		// exact same check WordPress would eventually run anyway, just proactively instead of waiting for
		// someone to open the plugins page.
		if(!function_exists('validate_active_plugins'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/plugin.php';
		}

		$invalid = validate_active_plugins();
		if(isset($invalid) && is_array($invalid) && count($invalid) > 0)
		{
			foreach($invalid as $plugin_file => $error)
			{
				if(is_wp_error($error))
				{
					// let other modules (e.g. mail) react to a plugin having been deactivated by this check
					do_action('support_wp_plugin_deactivated_by_integrity_check', $plugin_file, $error);
				}
			}
		}
	}

	function download_plugins_information_from_repository()
	{
		global $wpdb, $supportWpHelper;
	
		// Check if plugins_api() function exists.
		if(!function_exists('plugins_api'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/plugin-install.php';
		}
		
		// delete all existing entries
		$wpdb->query($wpdb->prepare("DELETE FROM %i",[
			$wpdb->base_prefix.'support_wp_info_plugins'
		]), OBJECT);

		// reset auto increment
		$wpdb->query($wpdb->prepare("ALTER TABLE %i AUTO_INCREMENT = 1",[
			$wpdb->base_prefix.'support_wp_info_plugins'
		]), OBJECT);

		$plugins = get_plugins();
		foreach($plugins as $key => $plugin)
		{
			$slug = $this->get_plugin_slug($key);
			if(!empty($slug))
			{
				$report = [];
				$auto_updates = get_option('auto_update_plugins', []);

				// Check wordpress.org only if "Update URI" plugin header is not set or set to wordpress.org.
				$parsed_repo_url = wp_parse_url($plugin['UpdateURI']);
				$repo_host = isset($parsed_repo_url['host']) ? $parsed_repo_url['host'] : null;
				if(empty($repo_host) || strtolower($repo_host) === 'w.org' || strtolower($repo_host) === 'wordpress.org')
				{
					$returned_object = plugins_api('plugin_information', [
						'slug'   => $slug,
						'fields' => [
							'description' => false,
							'sections' => false,
							'tags' => false,
							'version' => true,
							'tested' => true,
							'requires' => true,
							'requires_php' => true,
							'compatibility' => true,
							'author' => true,
						],
					]);
					
					// Add the repo info to the report.
					if(isset($returned_object))
					{
						if(!is_wp_error($returned_object))
						{
							$report['repo_info'] = maybe_unserialize($returned_object);
						}
						else
						{
							// Store the error code and message in the report.
							$report['repo_error_code'] = $returned_object->get_error_code();
							$report['repo_error_message'] = $returned_object->get_error_message();
							// Because the plugin is not found in the wordpress.org repo, check if it exists in SVN.
							$report['exists_in_svn'] = $this->check_exists_in_svn($slug);
						}
					}
				}

				$wpdb->insert($wpdb->base_prefix.'support_wp_info_plugins', [
					'slug' => $slug,
					'name' => (isset($plugin['Name']) ? preg_replace('/\s+/u', ' ', $plugin['Name']) : ''),
					'path' => (isset($key) ? $key : ''),
					'uri' => (isset($plugin['PluginURI']) ? $plugin['PluginURI'] : ''),
					'author' => (isset($plugin['Author']) ? $plugin['Author'] : ''),
					'author_uri' => (isset($plugin['AuthorURI']) ? $plugin['AuthorURI'] : ''),
					'repository' => (isset($plugin['UpdateURI']) ? $plugin['UpdateURI'] :  ''),
					'activated' => ((isset($key) && is_plugin_active($key)) ? 'yes' : 'no'),
					'version_installed' => (isset($plugin['Version']) ? $plugin['Version'] : ''),
					'version_latest' => (isset($report['repo_info']->version) ? $report['repo_info']->version : ''),
					'requires_wp' => (isset($report['repo_info']->requires) ? $report['repo_info']->requires : ''),
					'requires_php' => (isset($report['repo_info']->requires_php) ? $report['repo_info']->requires_php : ''),
					'auto_update' => (in_array($key, $auto_updates) ? 'yes' : 'no'),
					'last_updated' => (isset($report['repo_info']->last_updated) ? $report['repo_info']->last_updated : ''),
					'tested_up_to' => (isset($report['repo_info']->tested) ? $report['repo_info']->tested : ''),
					'rating' => (isset($report['repo_info']->rating) ? $report['repo_info']->rating : ''),
					'repo_error_code' => (isset($report['repo_error_code']) ? $report['repo_error_code'] : ''),
					'repo_error_message' => (isset($report['repo_error_message']) ? $report['repo_error_message'] : ''),
					'exists_in_svn' => ((isset($report['exists_in_svn']) && $report['exists_in_svn'] === true) ? 'yes' : 'no'),
				]);

				update_site_option('_support_wp_action_download_plugins_information_from_repository', time());
				$supportWpHelper->wp_cache_delete('support-wp-optimised-info-plugins');
			}
		}
	}
	
	private function populate_optimised_plugins()
	{
		// Early exit if already populated
		if(isset($this->optimised_plugins['populated']) && $this->optimised_plugins['populated'] === 'yes') { return; }
		
		// Use previously defined global values
		global $wpdb, $supportWpHelper;
		
		// Try and retrieve from the cache.
		$optimised_plugins_from_cache = $supportWpHelper->wp_cache_get('support-wp-optimised-info-plugins');
		if(is_array($optimised_plugins_from_cache))
		{
			$this->optimised_plugins = $optimised_plugins_from_cache;
			return;
		}

		// add empty array to prevent fatal error on access $this->optimised_plugins later
		$this->optimised_plugins['populated'] = 'yes';
		$this->optimised_plugins['results'] = [];
		
		// Fetch from the database and optimize
		$plugins = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", [
			$wpdb->base_prefix.'support_wp_info_plugins'
		]));

		if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
		{
			foreach($plugins as $plugin)
			{
				$this->optimised_plugins['results'][$plugin->slug] = [
					'slug' => $plugin->slug,
					'name' => $plugin->name,
					'path' => $plugin->path,
					'uri' => $plugin->uri,
					'author' => $plugin->author,
					'author_uri' => $plugin->author_uri,
					'repository' => $plugin->repository,
					'activated' => $plugin->activated,
					'version_installed' => $plugin->version_installed,
					'version_latest' => $plugin->version_latest,
					'requires_wp' => $plugin->requires_wp,
					'requires_php' => $plugin->requires_php,
					'auto_update' => $plugin->auto_update,
					'last_updated' => $plugin->last_updated,
					'tested_up_to' => $plugin->tested_up_to,
					'rating' => $plugin->rating,
					'repo_error_code' => $plugin->repo_error_code,
					'repo_error_message' => $plugin->repo_error_message,
					'exists_in_svn' => $plugin->exists_in_svn,
				];
			}
		}
		
		$supportWpHelper->wp_cache_set('support-wp-optimised-info-plugins', $this->optimised_plugins);
	}

	/* ============================================================
	 * Update / plugin actions – rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_updates_force_check()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_force_check', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			delete_site_transient('update_core');
			wp_version_check();

			delete_site_transient('update_plugins');
			wp_update_plugins();

			delete_site_transient('update_themes');
			wp_update_themes();

			echo '<h2>'.esc_html__('Force update check', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The search for updates has been completed.', 'support-wp').'</div>';
			echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Plugins or themes that are not included in the WordPress repository or use their own update mechanism were not checked for updates.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
		}

		echo '<h2>'.esc_html__('Force update check', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This asks WordPress.org for the latest versions of core, plugins and themes right now.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_updates_force_check', 'support_wp_updates_force_check');
		$supportWpHelper->modal_form_buttons(esc_html__('Check for updates now', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_download_plugin_info()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_download_plugin_info', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$this->download_plugins_information_from_repository();

			echo '<h2>'.esc_html__('Overview of installed plugins', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The information about the plugins has been updated.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		echo '<h2>'.esc_html__('Overview of installed plugins', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This re-fetches repository details (latest version, tested up to, ratings) for every installed plugin from WordPress.org. It can take a while.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_updates_download_plugin_info', 'support_wp_updates_download_plugin_info');
		$supportWpHelper->modal_form_buttons(esc_html__('Update information now', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_reinstall_plugin()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_reinstall_plugin', true);

		ob_start();

		$plugins = get_plugins();

		if($supportWpHelper->modal_is_submit())
		{
			$plugin_file = isset($_REQUEST['support_wp_reinstall_plugin_file']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_reinstall_plugin_file'])) : '';

			if($plugin_file === '' || !isset($plugins[$plugin_file]))
			{
				echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This plugin could not be found.', 'support-wp').'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
			}

			$plugin_name = $plugins[$plugin_file]['Name'];
			$slug = $this->get_plugin_slug($plugin_file);

			// only plugins hosted on wordpress.org can be reinstalled from a download link this way
			if(empty($slug) || !$this->is_wordpress_org_plugin($plugins[$plugin_file]['UpdateURI']))
			{
				echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('"%s" is not hosted on WordPress.org and cannot be reinstalled this way.', 'support-wp'), esc_html($plugin_name)).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
			}

			if(!function_exists('plugins_api'))
			{
				require_once rtrim(ABSPATH, '/').'/wp-admin/includes/plugin-install.php';
			}

			$info = plugins_api('plugin_information', [
				'slug' => $slug,
				'fields' => ['sections' => false],
			]);

			if(is_wp_error($info) || empty($info->download_link))
			{
				echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The current version of "%s" could not be found on WordPress.org.', 'support-wp'), esc_html($plugin_name)).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
			}

			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';

			// installing/overwriting plugin files needs direct filesystem access; without it
			// WP_Upgrader would try to render a credentials form, which cannot work inside this AJAX modal
			if(get_filesystem_method() !== 'direct')
			{
				echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This site has no direct filesystem access, so plugins cannot be reinstalled from here. Please reinstall the plugin manually via (S)FTP or the hosting file manager.', 'support-wp').'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
			}

			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/misc.php';
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/class-wp-upgrader.php';
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/class-plugin-upgrader.php';
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/class-wp-ajax-upgrader-skin.php';

			$skin = new WP_Ajax_Upgrader_Skin();
			$upgrader = new Plugin_Upgrader($skin);

			// 'overwrite_package' is the same core option used for "Replace current with uploaded"
			// when uploading a zip of an already installed plugin: it deletes the existing plugin
			// folder first, then installs the fresh download, and restores the activation state
			$result = $upgrader->install($info->download_link, [
				'overwrite_package' => true,
			]);

			echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';

			if(is_wp_error($result))
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($result->get_error_message()).'</div>';
			}
			else if($skin->get_errors()->has_errors())
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($skin->get_errors()->get_error_message()).'</div>';
			}
			else if($result !== true)
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The plugin could not be reinstalled.', 'support-wp').'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('"%s" has been reinstalled from WordPress.org.', 'support-wp'), esc_html($plugin_name)).'</div>';
			}

			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		echo '<h2>'.esc_html__('Reinstall plugin', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('Downloads the currently installed version fresh from WordPress.org and overwrites the plugin\'s files. Settings stored in the database are not affected. Only plugins hosted on WordPress.org can be reinstalled this way.', 'support-wp').'</p>';

		$supportWpHelper->modal_form_open('support_wp_updates_reinstall_plugin', 'support_wp_updates_reinstall_plugin');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_reinstall_plugin_file">'.esc_html__('Plugin', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_reinstall_plugin_file" name="support_wp_reinstall_plugin_file">';
						if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
						{
							foreach($plugins as $file => $plugin)
							{
								if(!$this->is_wordpress_org_plugin($plugin['UpdateURI'])) { continue; }
								echo '<option value="'.esc_attr($file).'">'.esc_html($plugin['Name']).'</option>';
							}
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the plugin to reinstall. Only plugins hosted on WordPress.org are listed.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Reinstall', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_disable_plugin()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_disable_plugin', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$slug = isset($_REQUEST['support_wp_auto_updates_plugins_slug']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_plugins_slug'])) : '';
			$note = isset($_REQUEST['support_wp_auto_updates_plugins_note']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_plugins_note'])) : '';

			$wpdb->insert($wpdb->base_prefix.'support_wp_auto_updates_plugins', [
				'slug' => $slug,
				'note' => $note,
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);

			$this->push_plugin_update_disabled_change($slug);

			echo '<h2>'.esc_html__('Disable plugin update', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Updates for the plugin "%s" will be ignored in the future.', 'support-wp'), esc_attr($slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
		}

		$plugins = get_plugins();

		echo '<h2>'.esc_html__('Disable plugin update', 'support-wp').'</h2>';
		$supportWpHelper->modal_form_open('support_wp_updates_disable_plugin', 'support_wp_updates_disable_plugin');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_auto_updates_plugins_slug">'.esc_html__('Plugin', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_auto_updates_plugins_slug" name="support_wp_auto_updates_plugins_slug">';
						if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
						{
							foreach($plugins as $slug => $plugin)
							{
								echo '<option value="'.esc_attr($slug).'">'.esc_html($plugin['Name']).'</option>';
							}
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the plugin for which you no longer want updates to be performed.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_auto_updates_plugins_note">'.esc_html__('Note', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_auto_updates_plugins_note" name="support_wp_auto_updates_plugins_note"></textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Add a note explaining why the update for this plugin has been disabled.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Disable', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_enable_plugin()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_enable_plugin', true);

		$id = isset($_REQUEST['support_wp_auto_updates_plugins_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_plugins_id'])) : '';

		$plugin = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->base_prefix.'support_wp_auto_updates_plugins',
			$id
		]), OBJECT);

		ob_start();

		if(is_null($plugin))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Note not available.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->delete($wpdb->base_prefix.'support_wp_auto_updates_plugins', [
				'id' => $id
			]);
			$this->push_plugin_update_disabled_change($plugin->slug);

			echo '<h2>'.sprintf(esc_html__('Are you sure you want to reactivate updates for the plugin "%s"?', 'support-wp'), esc_attr($plugin->slug)).'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Updates for the plugin "%s" have been reactivated.', 'support-wp'), esc_attr($plugin->slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to reactivate updates for the plugin "%s"?', 'support-wp'), esc_attr($plugin->slug)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($plugin->note).'</p>';
		$supportWpHelper->modal_form_open('support_wp_updates_enable_plugin', 'support_wp_updates_enable_plugin', [
			'support_wp_auto_updates_plugins_id' => $id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Reactivate', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_disable_theme()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_disable_theme', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$slug = isset($_REQUEST['support_wp_auto_updates_themes_slug']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_themes_slug'])) : '';
			$note = isset($_REQUEST['support_wp_auto_updates_themes_note']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_themes_note'])) : '';

			$wpdb->insert($wpdb->base_prefix.'support_wp_auto_updates_themes', [
				'slug' => $slug,
				'note' => $note,
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);

			$this->push_theme_update_disabled_change($slug);

			echo '<h2>'.esc_html__('Disable Theme Update', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Updates for the theme "%s" will be ignored in the future.', 'support-wp'), esc_attr($slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
		}

		$themes = wp_get_themes();

		echo '<h2>'.esc_html__('Disable Theme Update', 'support-wp').'</h2>';
		$supportWpHelper->modal_form_open('support_wp_updates_disable_theme', 'support_wp_updates_disable_theme');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_auto_updates_themes_slug">'.esc_html__('Theme', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_auto_updates_themes_slug" name="support_wp_auto_updates_themes_slug">';
						if(isset($themes) && is_array($themes) && count($themes) > 0)
						{
							foreach($themes as $slug => $theme)
							{
								echo '<option value="'.esc_attr($slug).'">'.esc_html($theme['Name']).'</option>';
							}
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the theme for which you no longer want updates to be performed.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_auto_updates_themes_note">'.esc_html__('Note', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_auto_updates_themes_note" name="support_wp_auto_updates_themes_note"></textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Add a note explaining why the update for this theme has been disabled.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Disable', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_enable_theme()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_enable_theme', true);

		$id = isset($_REQUEST['support_wp_auto_updates_themes_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_auto_updates_themes_id'])) : '';

		$theme = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->base_prefix.'support_wp_auto_updates_themes',
			$id
		]), OBJECT);

		ob_start();

		if(is_null($theme))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Note not available.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->delete($wpdb->base_prefix.'support_wp_auto_updates_themes', [
				'id' => $id
			]);
			$this->push_theme_update_disabled_change($theme->slug);

			echo '<h2>'.sprintf(esc_html__('Are you sure you want to reactivate updates for the theme "%s"?', 'support-wp'), esc_attr($theme->slug)).'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Updates for the theme "%s" have been reactivated.', 'support-wp'), esc_attr($theme->slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-updates');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to reactivate updates for the theme "%s"?', 'support-wp'), esc_attr($theme->slug)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($theme->note).'</p>';
		$supportWpHelper->modal_form_open('support_wp_updates_enable_theme', 'support_wp_updates_enable_theme', [
			'support_wp_auto_updates_themes_id' => $id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Reactivate', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_mark_major()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_mark_major', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$slug = isset($_REQUEST['support_wp_major_plugins_slug']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_major_plugins_slug'])) : '';
			$note = isset($_REQUEST['support_wp_major_plugins_note']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_major_plugins_note'])) : '';

			$wpdb->insert($wpdb->base_prefix.'support_wp_major_plugins', [
				'slug' => $slug,
				'note' => $note,
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);

			$this->push_plugin_update_disabled_change($slug);

			echo '<h2>'.esc_html__('Mark plugin as major', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The plugin "%s" will be marked as major.', 'support-wp'), esc_attr($slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		$plugins = get_plugins();

		echo '<h2>'.esc_html__('Mark plugin as major', 'support-wp').'</h2>';
		$supportWpHelper->modal_form_open('support_wp_updates_mark_major', 'support_wp_updates_mark_major');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_major_plugins_slug">'.esc_html__('Plugin', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_major_plugins_slug" name="support_wp_major_plugins_slug">';
						if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
						{
							foreach($plugins as $slug => $plugin)
							{
								echo '<option value="'.esc_attr($slug).'">'.esc_html($plugin['Name']).'</option>';
							}
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the plugin which you want to mark as major.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_major_plugins_note">'.esc_html__('Note', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_major_plugins_note" name="support_wp_major_plugins_note"></textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Add a note explaining why the plugin has been marked as major.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Mark as major', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_updates_unmark_major()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_updates_unmark_major', true);

		$id = isset($_REQUEST['support_wp_major_plugins_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_major_plugins_id'])) : '';

		$plugin = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->base_prefix.'support_wp_major_plugins',
			$id
		]), OBJECT);

		ob_start();

		if(is_null($plugin))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Note not available.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->delete($wpdb->base_prefix.'support_wp_major_plugins', [
				'id' => $id
			]);
			$this->push_plugin_update_disabled_change($plugin->slug);

			echo '<h2>'.sprintf(esc_html__('Are you sure you want to unmark the plugin "%s"?', 'support-wp'), esc_attr($plugin->slug)).'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The plugin "%s" has been unmarked.', 'support-wp'), esc_attr($plugin->slug)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to unmark the plugin "%s"?', 'support-wp'), esc_attr($plugin->slug)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($plugin->note).'</p>';
		$supportWpHelper->modal_form_open('support_wp_updates_unmark_major', 'support_wp_updates_unmark_major', [
			'support_wp_major_plugins_id' => $id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Unmark as major', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_plugin_snapshot_create()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_plugin_snapshot_create', true);

		$existing_snapshot = $this->get_plugin_snapshot();

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$plugins_status = [];
			$plugins = get_plugins();
			if(isset($plugins) && is_array($plugins))
			{
				foreach($plugins as $plugin_file => $plugin)
				{
					$plugins_status[$plugin_file] = is_plugin_active($plugin_file) ? 'active' : 'inactive';
				}
			}

			update_site_option('support_wp_plugin_snapshot', [
				'time_created' => time(),
				'user_id_created' => get_current_user_id(),
				'plugins' => $plugins_status,
			]);

			echo '<h2>'.esc_html__('Take snapshot', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The snapshot has been saved. The plugins overview will now mark every plugin whose status has changed since.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		echo '<h2>'.esc_html__('Take snapshot', 'support-wp').'</h2>';
		if(is_array($existing_snapshot))
		{
			echo '<p>'.esc_html__('This replaces the existing snapshot with the current activation status of all plugins.', 'support-wp').'</p>';
		}
		else
		{
			echo '<p>'.esc_html__('This remembers the current activation status of all installed plugins.', 'support-wp').'</p>';
		}
		$supportWpHelper->modal_form_open('support_wp_plugin_snapshot_create', 'support_wp_plugin_snapshot_create');
		$supportWpHelper->modal_form_buttons(esc_html__('Take snapshot', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_plugin_snapshot_delete()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_plugin_snapshot_delete', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			delete_site_option('support_wp_plugin_snapshot');

			echo '<h2>'.esc_html__('Delete snapshot', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The snapshot has been deleted.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-plugins');
		}

		echo '<h2>'.esc_html__('Delete snapshot', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('Are you sure you want to delete the plugin snapshot?', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_plugin_snapshot_delete', 'support_wp_plugin_snapshot_delete');
		$supportWpHelper->modal_form_buttons(esc_html__('Delete snapshot', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function enable_disable_auto_update()
	{
		$support_wp_auto_updates_plugins = get_site_option('support_wp_auto_updates_plugins');
		$support_wp_auto_updates_themes = get_site_option('support_wp_auto_updates_themes');
		$support_wp_auto_updates_translations = get_site_option('support_wp_auto_updates_translations');
		$support_wp_auto_updates_core_minor = get_site_option('support_wp_auto_updates_core_minor');
		$support_wp_auto_updates_core_major = get_site_option('support_wp_auto_updates_core_major');

		if($support_wp_auto_updates_plugins === 'yes') { add_filter('auto_update_plugin', '__return_true'); }
		else { add_filter('auto_update_plugin', '__return_false'); }
		
		if($support_wp_auto_updates_themes === 'yes') { add_filter('auto_update_theme', '__return_true'); }
		else { add_filter('auto_update_theme', '__return_false'); }
		
		if($support_wp_auto_updates_translations === 'yes') { add_filter('auto_update_translation', '__return_true'); }
		else { add_filter('auto_update_translation', '__return_false'); }
		
		if($support_wp_auto_updates_core_minor === 'yes') { add_filter('allow_minor_auto_core_updates', '__return_true'); }
		else { add_filter('allow_minor_auto_core_updates', '__return_false'); }
		
		if($support_wp_auto_updates_core_major === 'yes') { add_filter('allow_major_auto_core_updates', '__return_true'); }
		else { add_filter('allow_major_auto_core_updates', '__return_false'); }
	}

	function push_plugin_update_disabled_change($plugin_file)
	{
		if(class_exists('SUPPORT_WP_REST'))
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'software_changed',
				'plugin',
				SUPPORT_WP_REST::get_plugin_inventory_item($plugin_file)
			);
		}
	}

	function push_theme_update_disabled_change($theme_slug)
	{
		if(class_exists('SUPPORT_WP_REST'))
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'software_changed',
				'theme',
				SUPPORT_WP_REST::get_theme_inventory_item($theme_slug)
			);
		}
	}

	function push_core_update_disabled_change($old_value, $value, $option = '')
	{
		if($old_value === $value || !class_exists('SUPPORT_WP_REST'))
		{
			return;
		}

		SUPPORT_WP_REST::push_software_inventory_event(
			'software_changed',
			'core',
			SUPPORT_WP_REST::get_core_inventory_item()
		);
	}

	function push_all_plugin_updates_disabled_change($old_value, $value, $option = '')
	{
		if($old_value === $value || !class_exists('SUPPORT_WP_REST'))
		{
			return;
		}

		$plugins = get_plugins();
		foreach($plugins as $plugin_file => $plugin)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'software_changed',
				'plugin',
				SUPPORT_WP_REST::get_plugin_inventory_item($plugin_file)
			);
		}
	}

	function push_all_theme_updates_disabled_change($old_value, $value, $option = '')
	{
		if($old_value === $value || !class_exists('SUPPORT_WP_REST'))
		{
			return;
		}

		$themes = wp_get_themes();
		foreach($themes as $theme_slug => $theme)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'software_changed',
				'theme',
				SUPPORT_WP_REST::get_theme_inventory_item($theme_slug)
			);
		}
	}

	function disable_core_updates($transient)
	{
		$support_wp_disable_core_updates = get_site_option('support_wp_disable_core_updates');
		if($support_wp_disable_core_updates === 'yes')
		{
			global $wp_version;

			$trabsient_core_updates_disabled = new stdClass();
			$trabsient_core_updates_disabled->last_checked = time();
			$trabsient_core_updates_disabled->version_checked = $wp_version;
			$trabsient_core_updates_disabled->updates = [];

			return $trabsient_core_updates_disabled;
		}

		return $transient;
	}

	function disable_all_plugin_updates($transient)
	{
		$support_wp_disable_all_plugin_updates = get_site_option('support_wp_disable_all_plugin_updates');
		if($support_wp_disable_all_plugin_updates === 'yes')
		{
			$transient_plugin_updates_disabled = new stdClass();
			$transient_plugin_updates_disabled->last_checked = time();
			$transient_plugin_updates_disabled->checked = [];
			$transient_plugin_updates_disabled->response = [];
			$transient_plugin_updates_disabled->no_update = [];

			return $transient_plugin_updates_disabled;
		}

		return $transient;
	}

	function disable_all_theme_updates($transient)
	{
		$support_wp_disable_all_theme_updates = get_site_option('support_wp_disable_all_theme_updates');
		if($support_wp_disable_all_theme_updates === 'yes')
		{
			$transient_theme_updates_disabled = new stdClass();
			$transient_theme_updates_disabled->last_checked = time();
			$transient_theme_updates_disabled->checked = [];
			$transient_theme_updates_disabled->response = [];
			$transient_theme_updates_disabled->no_update = [];

			return $transient_theme_updates_disabled;
		}

		return $transient;
	}

	function prevent_plugin_update_check($request, $url)
	{
		if(strpos($url, 'https://api.wordpress.org/plugins/update-check/1.1/') === 0)
		{
			global $wpdb;

			if(isset($this->disabled_plugin_updates['populated']) && $this->disabled_plugin_updates['populated'] === 'no')
			{
				$this->disabled_plugin_updates['populated'] = 'yes';
				$this->disabled_plugin_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					$wpdb->base_prefix.'support_wp_auto_updates_plugins'
				]), OBJECT);
			}
			
			if(isset($this->disabled_plugin_updates['results']) && is_array($this->disabled_plugin_updates['results']) && count($this->disabled_plugin_updates['results']) > 0)
			{
				$plugins = json_decode($request['body']['plugins'], true);
				foreach($this->disabled_plugin_updates['results'] as $disabled_plugin_update)
				{
					if(array_key_exists($disabled_plugin_update->slug, $plugins['plugins']))
					{
						unset($plugins['plugins'][$disabled_plugin_update->slug]);
					}
				}
				$request['body']['plugins'] = wp_json_encode($plugins);
			}
		}
		
		return $request;
	}
	
	function disable_plugin_update_display($value)
	{
		global $wpdb;
		
		if(isset($this->disabled_plugin_updates['populated']) && $this->disabled_plugin_updates['populated'] === 'no')
		{
			$this->disabled_plugin_updates['populated'] = 'yes';
			$this->disabled_plugin_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
				$wpdb->base_prefix.'support_wp_auto_updates_plugins'
			]), OBJECT);
		}
		
		if(isset($this->disabled_plugin_updates['results']) && is_array($this->disabled_plugin_updates['results']) && count($this->disabled_plugin_updates['results']) > 0)
		{
			foreach($this->disabled_plugin_updates['results']  as $disabled_plugin_update)
			{
				if(isset($value->response[$disabled_plugin_update->slug]))
				{
					unset($value->response[$disabled_plugin_update->slug]);
				}		
			}
		}
		
		return $value;
	}
	
	function prevent_theme_update_check($request, $url)
	{
		if(strpos($url, 'https://api.wordpress.org/themes/update-check/1.1/') === 0)
		{
			global $wpdb;
			
			if(isset($this->disabled_theme_updates['populated']) && $this->disabled_theme_updates['populated'] === 'no')
			{
				$this->disabled_theme_updates['populated'] = 'yes';
				$this->disabled_theme_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					 $wpdb->base_prefix.'support_wp_auto_updates_themes'
				]), OBJECT);
			}
			
			if(isset($this->disabled_theme_updates['results']) && is_array($this->disabled_theme_updates['results']) && count($this->disabled_theme_updates['results']) > 0)
			{
				$themes = json_decode($request['body']['themes'], true);
				foreach($this->disabled_theme_updates['results'] as $disabled_theme_update)
				{
					if(array_key_exists($disabled_theme_update->slug, $themes['themes']))
					{
						unset($themes['themes'][$disabled_theme_update->slug]);
					}
				}
				$request['body']['themes'] = wp_json_encode($themes);
			}
		}
		
		return $request;
	}
	
	function disable_theme_update_display($value)
	{
		global $wpdb;
		
		if(isset($this->disabled_theme_updates['populated']) && $this->disabled_theme_updates['populated'] === 'no')
		{
			$this->disabled_theme_updates['populated'] = 'yes';
			$this->disabled_theme_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
				 $wpdb->base_prefix.'support_wp_auto_updates_themes'
			]), OBJECT);
		}
		
		if(isset($this->disabled_theme_updates['results']) && is_array($this->disabled_theme_updates['results']) && count($this->disabled_theme_updates['results']) > 0)
		{
			foreach($this->disabled_theme_updates['results'] as $disabled_theme_update)
			{
				if(isset($value->response[$disabled_theme_update->slug]))
				{
					unset($value->response[$disabled_theme_update->slug]);
				}		
			}
		}
		
		return $value;
	}
	
	function disable_core_major_update_notice()
	{
		$support_wp_auto_updates_core_major = get_site_option('support_wp_auto_updates_core_major');
		if($support_wp_auto_updates_core_major === 'yes')
		{
			remove_action('admin_notices', 'update_nag');
			remove_action('network_admin_notices', 'maintenance_nag');
		}
	}
	
	function show_additional_notice($meta, $plugin_file)
	{
		global $wpdb;
	
		$disabled_plugin_updates = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE slug=%s",[
			$wpdb->base_prefix.'support_wp_auto_updates_plugins',
			$plugin_file
		]), OBJECT);
		
		if(isset($disabled_plugin_updates) && is_numeric($disabled_plugin_updates->id))
		{
			$meta = array_merge([
				'support_wp_auto_updates_plugins' => '<a href="'.$this->url.'#_support-wp-tab-updates" class="support-wp-tag support-wp-tag-red">'.esc_html__('Updates disabled', 'support-wp').'</a>'
			], $meta);
		}

		$major_plugins = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE slug=%s",[
			$wpdb->base_prefix.'support_wp_major_plugins',
			$plugin_file
		]), OBJECT);
		
		if(isset($major_plugins) && is_numeric($major_plugins->id))
		{
			$meta = array_merge([
				'support_wp_major_plugins' => '<a href="'.$this->url.'#_support-wp-tab-plugins" class="support-wp-tag support-wp-tag-orange">'.esc_html__('Major plugin', 'support-wp').'</a>'
			], $meta);
		}

		$unknown_update_plugins = $this->get_unknown_update_plugins();
		if(isset($unknown_update_plugins[$plugin_file]))
		{
			$meta = array_merge([
				'support_wp_unknown_update' => '<a href="'.$this->url.'#_support-wp-tab-plugins" class="support-wp-tag support-wp-tag-red">'.esc_html__('Update status unknown', 'support-wp').'</a>'
			], $meta);
		}

		$plugin_snapshot = $this->get_plugin_snapshot();
		if(is_array($plugin_snapshot) && isset($plugin_snapshot['plugins'][$plugin_file]))
		{
			$status_now = is_plugin_active($plugin_file) ? 'active' : 'inactive';
			$status_snapshot = $plugin_snapshot['plugins'][$plugin_file];

			if($status_snapshot === 'active' && $status_now === 'inactive')
			{
				$meta = array_merge([
					'support_wp_plugin_snapshot' => '<a href="'.$this->url.'#_support-wp-tab-plugins" class="support-wp-tag support-wp-tag-blue">'.esc_html__('Was active at snapshot', 'support-wp').'</a>'
				], $meta);
			}
			else if($status_snapshot === 'inactive' && $status_now === 'active')
			{
				$meta = array_merge([
					'support_wp_plugin_snapshot' => '<a href="'.$this->url.'#_support-wp-tab-plugins" class="support-wp-tag support-wp-tag-blue">'.esc_html__('Was inactive at snapshot', 'support-wp').'</a>'
				], $meta);
			}
		}

		return $meta;
	}
	
	function disable_support_wp_core_notice()
	{
		global $pagenow;
		
		if($pagenow === 'update-core.php' || $pagenow === 'themes.php')
		{
			$support_wp_disable_core_updates = get_site_option('support_wp_disable_core_updates');
			if($support_wp_disable_core_updates === 'yes')
			{
				echo '<div class="notice notice-error">';
					echo '<p><strong>'.esc_html__('Core updates disabled', 'support-wp').'</strong></p>';
					echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-updates').'" class="button">'.esc_html__('Manage updates', 'support-wp').'</a></p>';
				echo '</div>';
			}
		}
	}
	
	function disable_support_wp_theme_notice()
	{
		global $pagenow;
		
		if($pagenow === 'update-core.php' || $pagenow === 'themes.php')
		{
			global $wpdb;

			if(isset($this->disabled_theme_updates['populated']) && $this->disabled_theme_updates['populated'] === 'no')
			{
				$this->disabled_theme_updates['populated'] = 'yes';
				$this->disabled_theme_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					$wpdb->base_prefix.'support_wp_auto_updates_themes'
				]), OBJECT);
			}
			
			if(isset($this->disabled_theme_updates['results']) && is_array($this->disabled_theme_updates['results']) && count($this->disabled_theme_updates['results']) > 0)
			{
				echo '<div class="notice notice-error">';
					echo '<p><strong>'.esc_html__('Theme updates disabled', 'support-wp').'</strong></p>';
					echo '<ul>';
						foreach($this->disabled_theme_updates['results'] as $disabled_theme_update)
						{
							echo '<li>'.esc_html($disabled_theme_update->slug).'</li>';
						}
					echo '</ul>';
					echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-updates').'" class="button">'.esc_html__('Manage updates', 'support-wp').'</a></p>';
				echo '</div>';
			}
		}
	}
	
	function disable_support_wp_update_notice()
	{
		global $pagenow;
		
		if($pagenow === 'update-core.php' || $pagenow === 'plugins.php')
		{
			global $wpdb;

			if(isset($this->disabled_plugin_updates['populated']) && $this->disabled_plugin_updates['populated'] === 'no')
			{
				$this->disabled_plugin_updates['populated'] = 'yes';
				$this->disabled_plugin_updates['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					$wpdb->base_prefix.'support_wp_auto_updates_plugins'
				]), OBJECT);
			}
			
			if(isset($this->disabled_plugin_updates['results']) && is_array($this->disabled_plugin_updates['results']) && count($this->disabled_plugin_updates['results']) > 0)
			{
				echo '<div class="notice notice-error">';
					echo '<p><strong>'.esc_html__('Plugin updates disabled', 'support-wp').'</strong></p>';
					echo '<ul>';
						foreach($this->disabled_plugin_updates['results'] as $disabled_plugin_update)
						{
							echo '<li>'.esc_html($disabled_plugin_update->slug).'</li>';
						}
					echo '</ul>';
					echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-updates').'" class="button">'.esc_html__('Manage updates', 'support-wp').'</a></p>';
				echo '</div>';
			}
		}
	}

	function support_wp_major_plugins_notice()
	{
		global $pagenow;
		
		if($pagenow === 'update-core.php' || $pagenow === 'plugins.php')
		{
			global $wpdb;

			if(isset($this->major_plugins['populated']) && $this->major_plugins['populated'] === 'no')
			{
				$this->major_plugins['populated'] = 'yes';
				$this->major_plugins['results'] = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					$wpdb->base_prefix.'support_wp_major_plugins'
				]), OBJECT);
			}
			
			if(isset($this->major_plugins['results']) && is_array($this->major_plugins['results']) && count($this->major_plugins['results']) > 0)
			{
				echo '<div class="notice notice-error">';
					echo '<p><strong>'.esc_html__('Major plugins', 'support-wp').'</strong></p>';
					echo '<ul>';
						foreach($this->major_plugins['results'] as $major_plugin)
						{
							echo '<li>'.esc_html($major_plugin->slug).'</li>';
						}
					echo '</ul>';
					echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-plugins').'" class="button">'.esc_html__('Manage major plugins', 'support-wp').'</a></p>';
				echo '</div>';
			}
		}
	}

	function support_wp_unknown_update_plugins_notice()
	{
		global $pagenow;

		if($pagenow === 'update-core.php' || $pagenow === 'plugins.php')
		{
			$unknown_update_plugins = $this->get_unknown_update_plugins();

			if(is_array($unknown_update_plugins) && count($unknown_update_plugins) > 0)
			{
				echo '<div class="notice notice-error">';
					echo '<p><strong>'.esc_html__('Plugins with unknown update status', 'support-wp').'</strong></p>';
					echo '<p>'.esc_html__('These plugins are inactive and use their own update mechanism instead of the WordPress.org repository, so WordPress cannot check them for updates while they stay inactive.', 'support-wp').'</p>';
					echo '<ul>';
						foreach($unknown_update_plugins as $unknown_update_plugin)
						{
							echo '<li>'.esc_html($unknown_update_plugin['name']).'</li>';
						}
					echo '</ul>';
					echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-plugins').'" class="button">'.esc_html__('Show overview', 'support-wp').'</a></p>';
				echo '</div>';
			}
		}
	}

	function support_wp_plugin_snapshot_notice()
	{
		global $pagenow;

		if($pagenow !== 'plugins.php' || is_network_admin()) { return; }

		$plugin_snapshot = $this->get_plugin_snapshot();
		if(!is_array($plugin_snapshot)) { return; }

		$gmt_offset = get_option('gmt_offset');
		$gmt_offset_seconds = $gmt_offset*3600;

		$user_created = get_user_by('id', $plugin_snapshot['user_id_created']);
		$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('Deleted user', 'support-wp');

		echo '<div class="notice notice-info">';
			echo '<p><strong>'.esc_html__('Plugin snapshot', 'support-wp').'</strong></p>';
			echo '<p>'.sprintf(esc_html__('Taken on %1$s by %2$s. Plugins whose activation status has since changed are marked below.', 'support-wp'),
				esc_html(date_i18n('j. F Y - H:i', $plugin_snapshot['time_created'] + $gmt_offset_seconds)),
				esc_html($user_login_name)
			).'</p>';
			echo '<p><a href="'.esc_url($this->url.'#_support-wp-tab-plugins').'" class="button">'.esc_html__('Open settings', 'support-wp').'</a></p>';
		echo '</div>';
	}

	private function get_unknown_update_plugins()
	{
		// Early exit if already populated for this request.
		if(isset($this->unknown_update_plugins['populated']) && $this->unknown_update_plugins['populated'] === 'yes')
		{
			return $this->unknown_update_plugins['results'];
		}

		$this->unknown_update_plugins['populated'] = 'yes';
		$this->unknown_update_plugins['results'] = [];

		// Use the wordpress.org lookup results gathered by download_plugins_information_from_repository()
		// (run daily via cron, or manually via "Update information now") to tell whether a plugin without
		// an explicit "Update URI" header genuinely exists on wordpress.org or not.
		$this->populate_optimised_plugins();

		$plugins = get_plugins();
		if(isset($plugins) && is_array($plugins) && count($plugins) > 0)
		{
			foreach($plugins as $key => $plugin)
			{
				// only plugins that are inactive everywhere are affected - once a plugin is loaded
				// (site-active or network-active), its own update-checker hooks register normally
				if(is_plugin_active($key) || is_plugin_active_for_network($key)) { continue; }

				$slug = $this->get_plugin_slug($key);

				// A plugin declaring a custom "Update URI" away from wordpress.org uses its own
				// (vendor) update mechanism, which never runs while the plugin is inactive.
				$parsed_repo_url = wp_parse_url($plugin['UpdateURI']);
				$repo_host = isset($parsed_repo_url['host']) ? $parsed_repo_url['host'] : null;

				if(!empty($repo_host) && strtolower($repo_host) !== 'w.org' && strtolower($repo_host) !== 'wordpress.org')
				{
					$this->unknown_update_plugins['results'][$key] = [
						'slug' => $slug,
						'name' => $plugin['Name'],
						'reason' => 'update_uri',
						'repo_host' => $repo_host,
					];
					continue;
				}

				// No (or a wordpress.org) "Update URI" header declared - a lot of premium plugins
				// simply never added this header, which does NOT mean they are actually hosted on
				// wordpress.org. Fall back to the repository lookup already stored for the "Overview
				// of installed plugins" table: if wordpress.org reported the plugin as not found
				// there, it can only ever be updated through its own (currently inactive) mechanism.
				if(isset($this->optimised_plugins['results'][$slug]) && $this->optimised_plugins['results'][$slug]['repo_error_code'] === 'plugins_api_failed')
				{
					$this->unknown_update_plugins['results'][$key] = [
						'slug' => $slug,
						'name' => $plugin['Name'],
						'reason' => 'not_in_repo',
						'repo_host' => '',
					];
				}
			}
		}

		return $this->unknown_update_plugins['results'];
	}

	// Returns the stored snapshot (['time_created', 'user_id_created', 'plugins' => [plugin_file => 'active'|'inactive']])
	// or null if none was taken yet. Cached per request.
	private function get_plugin_snapshot()
	{
		if(isset($this->plugin_snapshot['populated']) && $this->plugin_snapshot['populated'] === 'yes')
		{
			return $this->plugin_snapshot['data'];
		}

		$this->plugin_snapshot['populated'] = 'yes';

		$snapshot = get_site_option('support_wp_plugin_snapshot');
		$this->plugin_snapshot['data'] = (is_array($snapshot) && isset($snapshot['plugins']) && is_array($snapshot['plugins'])) ? $snapshot : null;

		return $this->plugin_snapshot['data'];
	}

	private function check_core_updates()
	{
		global $wp_version;
		$update = get_preferred_from_update_core();
		
		// Bail out of no valid response, or false.
		if(!$update || false === $update)
		{
			return $wp_version;
		}
		
		// If latest, return current version number.
		if('latest' === $update->response)
		{
			return $wp_version;
		}
		
		// Return the preferred update's version number.
		return $update->version;
	}
	
	private function get_plugin_slug($file)
	{
		if(strpos($file, '/') !== false) { $parts = explode('/', $file); }
		else { $parts = explode('.', $file); }

		return sanitize_title($parts[0]);
	}

	// Same "is this checked against wordpress.org" logic used when downloading repository
	// information and rendering the plugins overview: no Update URI header (or one explicitly
	// pointing at w.org/wordpress.org) means the plugin is expected to come from the .org repo.
	private function is_wordpress_org_plugin($update_uri)
	{
		$parsed_repo_url = wp_parse_url($update_uri);
		$repo_host = isset($parsed_repo_url['host']) ? $parsed_repo_url['host'] : null;

		return empty($repo_host) || strtolower($repo_host) === 'w.org' || strtolower($repo_host) === 'wordpress.org';
	}
	
	private function check_exists_in_svn($slug)
	{
		// Attempt to load the plugin's SVN repo page.
		$response = wp_remote_request('https://plugins.svn.wordpress.org/'.rawurlencode($slug).'/', [
			'method' => 'GET',
			'timeout' => 15
		]);
		
		// If the return value was a WP_Error, assume the answer is no.
		if(!is_wp_error($response))
		{
			// If the returned HTTP code is 200, the page was found, so return true.
			$response_code = wp_remote_retrieve_response_code($response);
			if('200' == $response_code) { return true; }
		}
		
		// In all other cases, assume the plugin was not found.
		return false;
	}
	
	private function render_table_row($slug)
	{
		global $wp_version;
		
		$html = '';
		if(isset($this->optimised_plugins['results'][$slug]))
		{
			$plugin = $this->optimised_plugins['results'][$slug];
			
			// Start the new table row.
			$html .= '<tr class="plugin-report-row-'.esc_attr($plugin['slug']).'">';
			
				// Author
				$author_html = '';
				if(empty($plugin['author_uri']))
				{
					$author_html .= sprintf(esc_html__('Author: %s', 'support-wp'),
						esc_html($plugin['author'])
					);
				}
				else
				{
					$author_html .= sprintf(esc_html__('Author: %s', 'support-wp'),
						'<a href="'.esc_url($plugin['author_uri']).'" target="_blank">'.esc_html($plugin['author']).'</a>'
					);
				}
			
				// Name
				if(empty($plugin['uri']))
				{
					$html .= '<td>';
						$html .= '<strong>'.esc_html($plugin['name']).'</strong>';
						$html .= '<span class="support-wp-description">';
							$html .= $author_html;
							$html .= ', '.sprintf(esc_html__('Slug: %s', 'support-wp'),
								esc_html($plugin['slug'])
							);
						$html.= '</span>';
					$html .= '</td>';
				}
				else
				{
					$html .= '<td>';
						$html .= '<a href="'.esc_url($plugin['uri']).'" target="_blank"><strong>'.esc_html($plugin['name']).'</strong></a>';
						$html .= '<span class="support-wp-description">';
							$html .= $author_html;
							$html .= ', '.sprintf(esc_html__('Slug: %s', 'support-wp'),
								esc_html($plugin['slug'])
							);
						$html.= '</span>';
					$html .= '</td>';
				}
				
				// Repository
				// Parse the UpdateURI's value to get the host.
				$parsed_repo_url = wp_parse_url($plugin['repository']);

				// If the URI is valid, extract the host, otherwise we'll use the header value.
				$repo_host = isset($parsed_repo_url['host']) ? $parsed_repo_url['host'] : $plugin['repository'];

				// Check if the plugin is supposed to be hosted on wp.org.
				if(empty($repo_host) || strtolower($repo_host) === 'w.org' || strtolower($repo_host) === 'wordpress.org')
				{
					// Plugin should be available on wp.org, check if we got a 'not found' error.
					if($plugin['repo_error_code'] === 'plugins_api_failed')
					{
						// Plugin is not available in the wp.org repo.
						if($plugin['exists_in_svn'] === 'yes')
						{
							$html .= '<td class="support-wp-risk-high">'.esc_html__('Plugin closed', 'support-wp').'</td>';
						}
						else
						{
							$html .= '<td class="support-wp-risk-high">'.esc_html__('Plugin not found', 'support-wp').'</td>';
						}
					}
					else
					{
						// Plugin is available on wp.org.
						$html .= '<td class="support-wp-risk-medium">wordpress.org</td>';
					}
				}
				else
				{
					if($parsed_repo_url && isset($parsed_repo_url['host']))
					{
						// Update URI is a valid URL, display the host.
						$html .= '<td class="support-wp-risk-medium">'.esc_html($repo_host).'</td>';
					}
					else
					{
						// Some other value (like 'false'), so assume updates are disabled.
						$html .= '<td class="support-wp-risk-medium">'.esc_html__('Updates disabled', 'support-wp').'</td>';
					}
				}
				
				// Activated
				if(is_plugin_active($plugin['path']))
				{
					$html .= '<td class="support-wp-risk-medium support-wp-nowrap"><span class="dashicons dashicons-yes-alt"></span> '.esc_html__('Enabled', 'support-wp').'</td>';
				}
				else if(is_plugin_active_for_network($plugin['path']))
				{
					$html .= '<td class="support-wp-risk-medium support-wp-nowrap"><span class="dashicons dashicons-yes-alt"></span> '.esc_html__('Enabled (network-wide)', 'support-wp').'</td>';
				}
				else
				{
					$html .= '<td class="support-wp-risk-medium support-wp-nowrap"><span class="dashicons dashicons-marker"></span> '.esc_html__('Disabled', 'support-wp').'</td>';
				}
				
				// Version
				if(!empty($plugin['version_latest']))
				{
					if($plugin['version_installed'] !== $plugin['version_latest'])
					{
						// Installed / available version.
						$html .= '<td class="support-wp-risk-high">';
							$html .= $plugin['version_installed'];

							// Any platform upgrades needed?
							$needs_php_upgrade = !empty($plugin['requires_php']) ? version_compare(phpversion(), esc_html($plugin['requires_php']), '<') : false;
							$needs_wp_upgrade  = !empty($plugin['requires_wp']) ? version_compare($wp_version, esc_html($plugin['requires_wp']), '<') : false;
							
							// Create the additional message.
							if($needs_wp_upgrade && $needs_php_upgrade)
							{
								$html .= ' <span class="pr-additional-info">'.sprintf(esc_html__('(%1$s available, requires WP %2$s and PHP %3$s)', 'support-wp'), 
									esc_html($plugin['version_latest']),
									esc_html($plugin['requires_wp']),
									esc_html($plugin['requires_php'])
								).'</span>';
							}
							elseif($needs_wp_upgrade)
							{
								$html .= ' <span class="pr-additional-info">'.sprintf(esc_html__('(%1$s available, requires WP %2$s)', 'support-wp'),
									esc_html($plugin['version_latest']),
									esc_html($plugin['requires_wp'])
								).'</span>';
							}
							elseif($needs_php_upgrade)
							{
								$html .= ' <span class="pr-additional-info">'.sprintf(esc_html__('(%1$s available, requires PHP %2$s)', 'support-wp'),
									esc_html($plugin['version_latest']),
									esc_html($plugin['requires_php'])
								).'</span>';
							}
							else
							{
								$html .= ' <span class="pr-additional-info">'.sprintf(esc_html__('(%s available)', 'support-wp'),
									esc_html($plugin['version_latest'])
								).'</span>';
							}
						$html .= '</td>';
					}
					else
					{
						$html .= '<td class="support-wp-risk-medium">'.esc_html($plugin['version_installed']).'</td>';
					}
				}
				else
				{
					$html .= '<td class="support-wp-risk-medium">'.esc_html($plugin['version_installed']).'</td>';
				}
				
				// Auto-update
				if($plugin['auto_update'] === 'yes')
				{
					$html .= '<td class="support-wp-risk-medium support-wp-nowrap"><span class="dashicons dashicons-yes-alt"></span> '.esc_html__('Enabled', 'support-wp').'</td>';
				}
				else
				{
					$html .= '<td class="support-wp-risk-medium support-wp-nowrap"><span class="dashicons dashicons-marker"></span> '.esc_html__('Disabled', 'support-wp').'</td>';		
				}
				
				// Last updates
				if(empty($plugin['last_updated']))
				{
					$html .= '<td class="support-wp-risk-medium">'.esc_html__('No data available', 'support-wp').'</td>';
				}
				else
				{
					try
					{	
						$time_update = new DateTime($plugin['last_updated']);
						$time_diff = human_time_diff($time_update->getTimestamp(), current_time('timestamp'));
						$html .= '<td class="support-wp-risk-medium">'.esc_html($time_diff).'</td>';
					}
					catch (Exception $e)
					{
						$html .= '<td class="support-wp-risk-medium">'.esc_html__('Invalid date format', 'support-wp').'</td>';
					}
				}
				
				// Tested up to
				if(empty($plugin['last_updated']))
				{
					$html .= '<td class="support-wp-risk-medium">'.esc_html__('No data available', 'support-wp').'</td>';
				}
				else
				{
					$html .= '<td class="support-wp-risk-medium">'.esc_html($plugin['tested_up_to']).'</td>';
				}
				
				// Overall user rating
				if(empty($plugin['last_updated']))
				{
					$html .= '<td class="support-wp-risk-medium">'.esc_html__('No data available', 'support-wp').'</td>';
				}
				else
				{
					$value_text = ((intval($plugin['rating']) > 0) ? $plugin['rating'].'%' : esc_html__('No data available', 'support-wp'));
					$html .= '<td class="support-wp-risk-medium">'.esc_html($value_text).'</td>';
				}
			
			$html .= '</tr>';
		}
		else
		{
			// Start the new table row.
			$html .= '<tr class="plugin-report-row-'.esc_attr($slug).'">';
				$html .= '<td colspan="1" class="support-wp-risk-high">'.esc_html($slug).'</td>';
				$html .= '<td colspan="7" class="support-wp-risk-high">'.esc_html__('For more information, please refresh first.' ,'support-wp').'</td>';
			$html .= '</tr>';
		}
		
		return $html;
	}
	
	function support_wp_activate()
	{
		global $wpdb;
		
		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';
		
		$table_auto_updates_plugins = $wpdb->base_prefix.'support_wp_auto_updates_plugins';
		$charset_collate_plugins = $wpdb->get_charset_collate();

		$sql_plugins = "CREATE TABLE `$table_auto_updates_plugins` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`slug` varchar(256) NOT NULL,
			`note` text NOT NULL,
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_plugins;";
		
		dbDelta($sql_plugins);
		
		$table_auto_updates_themes = $wpdb->base_prefix.'support_wp_auto_updates_themes';
		$charset_collate_themes = $wpdb->get_charset_collate();

		$sql_themes = "CREATE TABLE `$table_auto_updates_themes` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`slug` varchar(256) NOT NULL,
			`note` text NOT NULL,
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_themes;";
		
		dbDelta($sql_themes);
		
		$table_name_info_plugins = $wpdb->base_prefix.'support_wp_info_plugins';
		$charset_collate_info_plugins = $wpdb->get_charset_collate();

		$sql_info_plugins = "CREATE TABLE `$table_name_info_plugins` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`slug` varchar(256) NOT NULL,
			`name` varchar(256) NOT NULL,
			`path` varchar(256) NOT NULL,
			`uri` varchar(256) NOT NULL,
			`author` varchar(256) NOT NULL,
			`author_uri` varchar(256) NOT NULL,
			`repository` varchar(256) NOT NULL,
			`activated` varchar(256) NOT NULL,
			`version_installed` varchar(256) NOT NULL,
			`version_latest` varchar(256) NOT NULL,
			`requires_wp` varchar(256) NOT NULL,
			`requires_php` varchar(256) NOT NULL,
			`auto_update` varchar(256) NOT NULL,
			`last_updated` varchar(256) NOT NULL,
			`tested_up_to` varchar(256) NOT NULL,
			`rating` varchar(256) NOT NULL,
			`repo_error_code` varchar(256) NOT NULL,
			`repo_error_message` varchar(256) NOT NULL,
			`exists_in_svn` varchar(256) NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_info_plugins;";
		
		dbDelta($sql_info_plugins);

		$table_major_plugins = $wpdb->base_prefix.'support_wp_major_plugins';
		$charset_collate_major_plugins = $wpdb->get_charset_collate();

		$sql_major_plugins = "CREATE TABLE `$table_major_plugins` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`slug` varchar(256) NOT NULL,
			`note` text NOT NULL,
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_major_plugins;";

		dbDelta($sql_major_plugins);
		
		if(!wp_next_scheduled('support_wp_download_plugins_information_from_repository'))
		{
			wp_schedule_event(time(), 'daily', 'support_wp_download_plugins_information_from_repository');
		}

		if(!wp_next_scheduled('support_wp_check_plugin_integrity'))
		{
			wp_schedule_event(time(), 'support_wp_six_hours', 'support_wp_check_plugin_integrity');
		}
	}

	function support_wp_deactivate()
	{
		wp_clear_scheduled_hook('support_wp_download_plugins_information_from_repository');
		wp_clear_scheduled_hook('support_wp_check_plugin_integrity');
	}

	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_auto_updates_plugins'
		]));

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_auto_updates_themes'
		]));

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_info_plugins'
		]));

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_major_plugins'
		]));

		delete_site_option('support_wp_plugin_snapshot');

		wp_clear_scheduled_hook('support_wp_download_plugins_information_from_repository');
		wp_clear_scheduled_hook('support_wp_check_plugin_integrity');
	}
}

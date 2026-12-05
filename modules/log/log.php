<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_LOG
{
	private string $url = '';

	// on-demand parsing of debug.log for the "Log analysis" table below reads
	// at most the configured size limit (see get_log_max_size_mb()) - the
	// same window debug.log itself is trimmed to, so nothing relevant is
	// ever missed, while still guarding against an oversized read.
	private const LOG_PARSE_MAX_LINE_BYTES = 8192; // guard against pathologically long single lines

	// debug mode with error output to visitors (WP_DEBUG_DISPLAY defaults to true)
	public static function is_debug_display_enabled(): bool
	{
		return (defined('WP_DEBUG') && WP_DEBUG === true) && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY === true);
	}

	// debug mode with error output to debug.log
	public static function is_debug_log_enabled(): bool
	{
		return (defined('WP_DEBUG') && WP_DEBUG === true) && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG && !in_array(strtolower((string) WP_DEBUG_LOG), ['false', '0'], true);
	}

	// Where WordPress writes debug.log, same rules as wp_debug_mode(): WP_DEBUG_LOG can be true
	// (WP_CONTENT_DIR/debug.log) or a path of its own
	public static function debug_log_path(): string
	{
		$default = rtrim(WP_CONTENT_DIR, '/\\').'/debug.log';
		if(!defined('WP_DEBUG_LOG') || !is_string(WP_DEBUG_LOG)) { return $default; }

		return in_array(strtolower(WP_DEBUG_LOG), ['true', '1', 'false', '0', ''], true) ? $default : WP_DEBUG_LOG;
	}

	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 11);
			add_action('support_wp_multisite_settings_tab_log', [$this, 'support_wp_settings_tab_log'], 1);
			add_action('support_wp_multisite_settings_tab_log_debug', [$this, 'support_wp_settings_tab_log_debug'], 1);
			add_action('support_wp_multisite_settings_tab_log_errors', [$this, 'support_wp_settings_tab_log_errors'], 1);

		}
		else
		{
			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 15);
			add_action('support_wp_settings_tab_log', [$this, 'support_wp_settings_tab_log'], 1);
			add_action('support_wp_settings_tab_log_debug', [$this, 'support_wp_settings_tab_log_debug'], 1);
			add_action('support_wp_settings_tab_log_errors', [$this, 'support_wp_settings_tab_log_errors'], 1);

			// the size limit is a plain setting, saved the same way as every
			// other tab's inline fields (Save Changes button, options.php).
			// Scoped to just that one field (not the whole tab, see
			// support_wp_settings_tab_log()) since the tab also has its own
			// GET-based search form for the log table below, and forms cannot
			// be nested.
			add_action('admin_init', [$this, 'admin_init_register_settings']);
		}

		// default option value for the daily size limit (see support_wp_options())
		add_filter('support_wp_options', [$this, 'support_wp_options']);

		// empty debug.log / toggle debug constants run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_log_delete_debug_log', [$this, 'wp_ajax_support_wp_log_delete_debug_log']);
		add_action('wp_ajax_support_wp_log_update_wp_config', [$this, 'wp_ajax_support_wp_log_update_wp_config']);

		// the action fired by cron - trims debug.log down to the configured size once a day
		add_action('support_wp_clear_log_files', [$this, 'support_wp_clear_log_files']);

		// migrate an already scheduled weekly event (from before debug.log was
		// trimmed instead of fully deleted) to the new daily schedule
		$scheduled = wp_get_scheduled_event('support_wp_clear_log_files');
		if($scheduled && $scheduled->schedule !== 'daily')
		{
			wp_clear_scheduled_hook('support_wp_clear_log_files');
			wp_schedule_event(time(), 'daily', 'support_wp_clear_log_files');
		}

		// hint to topbar
		if(self::is_debug_display_enabled())
		{
			add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);
		}

		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}

	function support_wp_tabs($tabs)
	{
		// Three tabs, shown as one menu entry with a tab bar (see default_tab_groups())
		$tabs['log'] = esc_html__('Settings', 'support-wp');
		$tabs['log_debug'] = 'debug.log';
		// the recorded PHP & JS errors (SUPPORT_WP_ERRORS)
		if(has_action('support_wp_settings_tab_log_after')) { $tabs['log_errors'] = esc_html__('PHP & JavaScript errors', 'support-wp'); }

		return $tabs;
	}

	function support_wp_options($options)
	{
		$options['support_wp_log_max_size_mb'] = 50;

		return $options;
	}

	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_log', 'support_wp_log_max_size_mb');
	}

	private function get_log_max_size_mb()
	{
		return max(1, (int) get_option('support_wp_log_max_size_mb', 50));
	}

	private function get_log_max_size_bytes()
	{
		return $this->get_log_max_size_mb() * 1024 * 1024;
	}

	// Prints the Enable/Disable modal trigger for a wp-config.php debug constant.
	private function log_constant_toggle_button($constant)
	{
		global $supportWpHelper;

		$is_on = defined($constant) && constant($constant) === true;

		$supportWpHelper->modal_trigger_button(
			$is_on ? esc_html__('Disable', 'support-wp') : esc_html__('Enable', 'support-wp'),
			'support_wp_log_update_wp_config', 'support_wp_log_update_wp_config',
			'button button-secondary',
			['constant' => $constant, 'value' => $is_on ? 'false' : 'true']
		);
	}

	function support_wp_settings_tab_log()
	{
		global $supportWpHelper;

		// Load file system, if not yet loaded
		if(!function_exists('WP_Filesystem'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';
		}

		// Reinitialize to prevent a fatal error in multisite
		WP_Filesystem();

		// Read global after the file system has been reinitialized
		global $wp_filesystem;

		$wp_config_path = rtrim(ABSPATH, '/').'/wp-config.php';

		$debug_log_path = self::debug_log_path();

		$next_scheduled_support_wp_clear_log_files = wp_next_scheduled('support_wp_clear_log_files');
		$gmt_offset = get_option('gmt_offset');
		$gmt_offset_seconds = $gmt_offset*3600;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Log', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Debug mode', 'support-wp').'</h3>';

				if(self::is_debug_display_enabled())
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('Debug mode is enabled. Any error messages will be displayed to visitors on the website. Debug mode can be disabled in the configuration file under %s.', 'support-wp'),
							'<code>'.esc_url($wp_config_path).'</code>'
						);
					echo '</div>';
				}
				else if(self::is_debug_log_enabled())
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('Debug mode is partially activated. All error messages are logged in the log file at %1$s. Debug mode can be deactivated in the configuration file at %2$s.', 'support-wp'),
							'<code>'.esc_url($debug_log_path).'</code>',
							'<code>'.esc_url($wp_config_path).'</code>'
						);
					echo '</div>';
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-info">';
						echo sprintf(esc_html__('Debug mode is not enabled or no error message output is currently configured. Debug mode can be enabled in the configuration file under %s.', 'support-wp'),
							'<code>'.esc_url($wp_config_path).'</code>'
						);
					echo '</div>';
				}

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Constant', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_DEBUG', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('WP_DEBUG') && WP_DEBUG === true ? 'yes-alt' : 'marker').'"></span> '.(defined('WP_DEBUG') && WP_DEBUG === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The constant %s is useful for displaying errors and warnings during development. When set to true, PHP error messages and notices are output, which help to identify and fix problems in the code.', 'support-wp'),
									'<code>'.esc_html__('WP_DEBUG', 'support-wp').'</code>'
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('WP_DEBUG');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_DEBUG_DISPLAY', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY === true ? 'yes-alt' : 'marker').'"></span> '.(defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The constant %1$s controls whether debugging messages are displayed directly on the website. If %2$s is set to true and %3$s is also set to true, error messages and warnings are displayed on the website.', 'support-wp'),
									'<code>'.esc_html__('WP_DEBUG_DISPLAY', 'support-wp').'</code>',
									'<code>'.esc_html__('WP_DEBUG', 'support-wp').'</code>',
									'<code>'.esc_html__('WP_DEBUG_DISPLAY', 'support-wp').'</code>'
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('WP_DEBUG_DISPLAY');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_DEBUG_LOG', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('WP_DEBUG_LOG') && WP_DEBUG_LOG === true ? 'yes-alt' : 'marker').'"></span> '.(defined('WP_DEBUG_LOG') && WP_DEBUG_LOG === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The constant %1$s determines whether debugging messages are written to a log file. If %2$s is set to true and %3$s is also set to true, all error messages and warnings are written to the file %4$s in the directory %5$s.', 'support-wp'),
									'<code>'.esc_html__('WP_DEBUG_DISPLAY', 'support-wp').'</code>',
									'<code>'.esc_html__('WP_DEBUG', 'support-wp').'</code>',
									'<code>'.esc_html__('WP_DEBUG_DISPLAY', 'support-wp').'</code>',
									'<code>'.esc_html__('debug.log', 'support-wp').'</code>',
									'<code>'.esc_html__('wp-content', 'support-wp').'</code>',
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('WP_DEBUG_LOG');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Debugging', 'support-wp').'</h3>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Constant', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('SCRIPT_DEBUG', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('SCRIPT_DEBUG') && SCRIPT_DEBUG === true ? 'yes-alt' : 'marker').'"></span> '.(defined('SCRIPT_DEBUG') && SCRIPT_DEBUG === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The constant %1$s is used to load unminimized versions of JavaScript and CSS files. If %2$s is set to true, the unminimized (i.e., more detailed and easier to read) versions of these files are loaded.', 'support-wp'),
									'<code>'.esc_html__('SCRIPT_DEBUG', 'support-wp').'</code>',
									'<code>'.esc_html__('SCRIPT_DEBUG', 'support-wp').'</code>'
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('SCRIPT_DEBUG');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('SAVEQUERIES', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('SAVEQUERIES') && SAVEQUERIES === true ? 'yes-alt' : 'marker').'"></span> '.(defined('SAVEQUERIES') && SAVEQUERIES === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The constant %1$s in WordPress is used to store SQL queries. If %2$s is set to true, all database queries are stored in an array that is accessible via the global variable $wpdb->queries. This is particularly useful for analyzing database queries and identifying performance issues. However, note that this can affect the performance of the website and should therefore only be used in a development environment.', 'support-wp'),
									'<code>'.esc_html__('SAVEQUERIES', 'support-wp').'</code>',
									'<code>'.esc_html__('SAVEQUERIES', 'support-wp').'</code>'
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('SAVEQUERIES');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Database', 'support-wp').'</h3>';

				if(defined('WP_ALLOW_REPAIR') && WP_ALLOW_REPAIR === true)
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo sprintf(esc_html__('Repair mode for the database is enabled. Actions can be performed here %s. The constant should be disabled after the repair is complete.', 'support-wp'),
							'<a href="'.esc_url(site_url('/wp-admin/maint/repair.php')).'" target="_blank">'.esc_url(site_url('/wp-admin/maint/repair.php')).'</a>'
						);
					echo '</div>';
				}

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Constant', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_ALLOW_REPAIR', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('WP_ALLOW_REPAIR') && WP_ALLOW_REPAIR === true ? 'yes-alt' : 'marker').'"></span> '.(defined('WP_ALLOW_REPAIR') && WP_ALLOW_REPAIR === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The %1$s constant in WordPress allows you to repair the database without logging in. If %2$s is set to true, you can visit the %3$s page to fix database issues. This feature is useful for repairing damaged tables and restoring database integrity. Note: This page is publicly accessible, so the constant should only be enabled temporarily.', 'support-wp'),
									'<code>'.esc_html__('WP_ALLOW_REPAIR', 'support-wp').'</code>',
									'<code>'.esc_html__('WP_ALLOW_REPAIR', 'support-wp').'</code>',
									'<code>'.esc_html__('wp-admin/maint/repair.php', 'support-wp').'</code>'
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$this->log_constant_toggle_button('WP_ALLOW_REPAIR');
								echo '</div>';
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			if(class_exists('WooCommerce'))
			{
				echo '<div class="support-wp-settings-section">';
					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WooCommerce', 'support-wp').'</h3>';

					echo '<div class="support-wp-notice support-wp-notice-info">';
						echo sprintf(esc_html__('WooCommerce is installed and provides a convenient display of the log files. To view the log files, you can use the debug log at %s.', 'support-wp'),
							'<a href="'.esc_url(get_admin_url().'admin.php?page=wc-status&tab=logs').'">WooCommerce > Status > Logs</a>',
						);
					echo '</div>';

				echo '</div>';
			}

		echo '</div>';
	}

	// Tab debug.log: its size limit, emptying it and the analysis of its entries
	function support_wp_settings_tab_log_debug()
	{
		global $supportWpHelper;

		$debug_log_path = self::debug_log_path();
		$next_scheduled_support_wp_clear_log_files = wp_next_scheduled('support_wp_clear_log_files');
		$gmt_offset_seconds = get_option('gmt_offset') * 3600;

		echo '<div class="support-wp-settings">';

			echo '<h2>debug.log</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('debug.log', 'support-wp').'</h3>';

				if($next_scheduled_support_wp_clear_log_files)
				{
					echo '<div class="support-wp-notice support-wp-notice-info">'.sprintf(esc_html__('That %1$s does not grow indefinitely, it is automatically trimmed to the size set below once a day via the cron job %2$s (the oldest entries are cut off, nothing is backed up). The next scheduled run is: %3$s.', 'support-wp'),
						'<code>debug.log</code>',
						'<code>support_wp_clear_log_files</code>',
						'<code>'.esc_html(date_i18n('d.m.Y - H:i', ($next_scheduled_support_wp_clear_log_files + $gmt_offset_seconds))).'</code>'
					).'</div>';
				}

				if(!is_multisite())
				{
					// its own small form (not the whole tab, see the constructor) -
					// the log table above already has a GET search form and forms
					// cannot be nested
					$supportWpHelper->settings_tab_form_open('support_wp_settings_log', 'log_debug');
						echo '<div class="support-wp-settings-item">';
							echo '<div class="support-wp-settings-item-label">';
								echo '<label for="support_wp_log_max_size_mb">'.esc_html__('Maximum size (MB)', 'support-wp').'</label>';
							echo '</div>';
							echo '<div class="support-wp-settings-item-input">';
								echo '<input type="number" min="1" step="1" id="support_wp_log_max_size_mb" name="support_wp_log_max_size_mb" value="'.esc_attr($this->get_log_max_size_mb()).'">';
							echo '</div>';
							echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('debug.log is trimmed to this size once a day; the most recent entries are kept, older ones are cut off.', 'support-wp').'</span></div>';
						echo '</div>';
					$supportWpHelper->settings_tab_form_close('log_debug');
				}
				else
				{
					echo '<p class="support-wp-description">'.sprintf(esc_html__('Maximum size: %d MB (change on the main site).', 'support-wp'), esc_html($this->get_log_max_size_mb())).'</p>';
				}

				if(file_exists($debug_log_path))
				{
					echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
						$supportWpHelper->modal_trigger_button(sprintf(esc_html__('%s empty', 'support-wp'), 'debug.log'), 'support_wp_log_delete_debug_log', 'support_wp_log_delete_debug_log');
					echo '</div>';
				}

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('debug.log analysis', 'support-wp').'</h3>';

				if(file_exists($debug_log_path))
				{
					echo '<p>'.sprintf(esc_html__('Reads the last %s of debug.log and groups the errors found by type, file and message so they can be searched, filtered and sorted. This is computed live on every page load and is not stored anywhere.', 'support-wp'), esc_html(size_format($this->get_log_max_size_bytes()))).'</p>';

					$this->render_log_entries_table([
						'entries' => $this->get_debug_log_entries($debug_log_path),
						'hash' => '#support-wp-tab-log_debug',
						'per_page' => 25,
						'columns' => [
							'level' => __('Level', 'support-wp'),
							'message' => __('Message', 'support-wp'),
							'file' => __('File', 'support-wp'),
							'line' => __('Line', 'support-wp'),
							'count' => __('Count', 'support-wp'),
							'first_seen' => __('First seen', 'support-wp'),
							'last_seen' => __('Last seen', 'support-wp'),
						],
						'default_orderby' => 'last_seen',
						'default_order' => 'DESC',
						'sortable' => ['level', 'file', 'line', 'count', 'first_seen', 'last_seen'],
						'filters' => [
							'level' => [
								'' => __('All', 'support-wp'),
								'Fatal error' => __('Fatal error', 'support-wp'),
								'Parse error' => __('Parse error', 'support-wp'),
								'Warning' => __('Warning', 'support-wp'),
								'Notice' => __('Notice', 'support-wp'),
								'Deprecated' => __('Deprecated', 'support-wp'),
								'Unknown' => __('Unknown', 'support-wp'),
							],
						],
						'search_columns' => ['message', 'file'],
						'render_cb' => function($row, $field) {
							switch($field) {
								case 'level': {
									$cls = 'support-wp-tag';
									if(in_array($row['level'], ['Fatal error', 'Parse error'], true)) { $cls = 'support-wp-tag support-wp-tag-red'; }
									elseif($row['level'] === 'Warning') { $cls = 'support-wp-tag support-wp-tag-orange'; }
									return '<span class="'.$cls.'">'.esc_html($row['level']).'</span>';
								}
								case 'message': {
									$full = (string) $row['message'];
									$short = mb_strlen($full) > 150 ? mb_substr($full, 0, 150).'…' : $full;
									return '<span title="'.esc_attr($full).'">'.esc_html($short).'</span>';
								}
								case 'file': {
									return $row['file'] !== '' ? '<code>'.esc_html($row['file']).'</code>' : '';
								}
								case 'count': {
									return '<span class="support-wp-tag">'.esc_html($row['count']).'</span>';
								}
								case 'first_seen':
								case 'last_seen': {
									return $row[$field] ? esc_html(date_i18n('d.m.Y H:i:s', $row[$field])) : '';
								}
								default: {
									return esc_html($row[$field]);
								}
							}
						},
						'param_prefix' => 'qa_log',
					]);
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-warning">';
						echo sprintf(esc_html__('Please enable the debug log first so that log data can be collected. Once log entries are available, the log will be displayed here and can be viewed and filtered. No log file was found at this time: %s', 'support-wp'),
							'<code>'.esc_url($debug_log_path).'</code>'
						);
					echo '</div>';
				}

			echo '</div>';

		echo '</div>';
	}

	// Tab PHP & JavaScript errors: rendered by SUPPORT_WP_ERRORS, which reuses render_log_entries_table()
	function support_wp_settings_tab_log_errors()
	{
		do_action('support_wp_settings_tab_log_after', $this);
	}

	/* ============================================================
	 * Log actions – rendered as ajax modals (single + multisite)
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_log_delete_debug_log()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_log_delete_debug_log', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$this->delete_debug_log();

			echo '<h2>debug.log</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The debug.log file has been emptied.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-log_debug');
		}

		echo '<h2>debug.log</h2>';
		echo '<p>'.esc_html__('The current debug.log is deleted permanently. No backup is made.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_log_delete_debug_log', 'support_wp_log_delete_debug_log');
		$supportWpHelper->modal_form_buttons(sprintf(esc_html__('%s empty', 'support-wp'), 'debug.log'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_log_update_wp_config()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_log_update_wp_config', true);

		$constant = isset($_REQUEST['constant']) ? sanitize_text_field(wp_unslash($_REQUEST['constant'])) : '';
		$value = isset($_REQUEST['value']) ? sanitize_text_field(wp_unslash($_REQUEST['value'])) : '';

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$status = $supportWpHelper->put_into_wp_config($constant, $value);

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant
			sleep(3);

			echo '<h2>'.esc_html($constant).'</h2>';
			if($status === 'success')
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The wp-config.php file has been updated.', 'support-wp').'</div>';
			}
			else
			{
				echo $supportWpHelper->wp_config_error_notice();
			}
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-log');
		}

		echo '<h2>'.esc_html($constant).'</h2>';
		echo '<p>'.sprintf(esc_html__('This sets the constant %1$s to %2$s in %3$s.', 'support-wp'), '<code>'.esc_html($constant).'</code>', '<code>'.esc_html($value).'</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_log_update_wp_config', 'support_wp_log_update_wp_config', [
			'constant' => $constant,
			'value' => $value,
		]);
		$supportWpHelper->modal_form_buttons(($value === 'true') ? esc_html__('Enable', 'support-wp') : esc_html__('Disable', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function support_wp_clear_log_files()
	{
		$this->trim_debug_log();
	}

	function admin_bar_menu($nodes)
	{
		add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
		$nodes[] = [
			'id' => 'support_wp_log',
			'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.__('Debug mode active', 'support-wp'),
			'href' => admin_url().'tools.php?page=support_wp#_support-wp-tab-log',
			'parent' => 'support_wp'
		];
		return $nodes;
	}

	// Manual "empty debug.log" action: deletes the file entirely, no backup.
	private function delete_debug_log()
	{
		$debug_log_path = self::debug_log_path();
		if(file_exists($debug_log_path))
		{
			wp_delete_file($debug_log_path);
		}
	}

	// Daily cron action: keeps debug.log itself alive, but cuts it down to the
	// configured size limit - the oldest lines are dropped, the most recent
	// ones (the tail of the file) are kept. No backup is made; this is meant
	// to run unattended and often, unlike the manual "empty" action above.
	private function trim_debug_log()
	{
		$debug_log_path = self::debug_log_path();

		if(!file_exists($debug_log_path) || !is_readable($debug_log_path) || !is_writable($debug_log_path))
		{
			return;
		}

		$max_bytes = $this->get_log_max_size_bytes();
		$size = filesize($debug_log_path);

		if($size <= $max_bytes) { return; }

		$handle = fopen($debug_log_path, 'r');
		if(!$handle) { return; }

		// seek to the cut point and drop the (likely partial) line straddling it,
		// so the kept content always starts on a clean log entry
		fseek($handle, $size - $max_bytes);
		fgets($handle);

		$tmp_path = $debug_log_path.'.tmp';
		$tmp = fopen($tmp_path, 'w');
		if(!$tmp) { fclose($handle); return; }

		stream_copy_to_stream($handle, $tmp);

		fclose($handle);
		fclose($tmp);

		// swap the trimmed copy in - delete first so this also works on
		// filesystems (Windows) that refuse to rename over an existing file
		wp_delete_file($debug_log_path);
		rename($tmp_path, $debug_log_path);
	}

	/* ============================================================
	 * Log analysis: parses debug.log on demand (nothing is persisted) and
	 * groups the entries found by level+file+line+message so the table
	 * below can be searched, filtered, sorted and paginated - same look and
	 * behaviour as the render_table() used e.g. in Option Analytics, but
	 * working over a plain PHP array instead of a database table.
	 * ============================================================ */

	// Reads at most the last get_log_max_size_bytes() of debug.log (the same
	// window it is trimmed to, see trim_debug_log()) and groups its entries.
	// Returns a list of ['level','message','file','line','count','first_seen','last_seen'].
	private function get_debug_log_entries($debug_log_path)
	{
		if(!file_exists($debug_log_path) || !is_readable($debug_log_path))
		{
			return [];
		}

		$handle = fopen($debug_log_path, 'r');
		if(!$handle) { return []; }

		$size = filesize($debug_log_path);
		$read_from = max(0, $size - $this->get_log_max_size_bytes());
		fseek($handle, $read_from);

		// if we didn't start at the very beginning of the file, the first
		// line is likely a partial one - drop it
		if($read_from > 0) { fgets($handle); }

		$entries = [];
		$pending = null;

		while(!feof($handle))
		{
			$line = fgets($handle, self::LOG_PARSE_MAX_LINE_BYTES);
			if($line === false) { break; }

			$line = rtrim($line, "\r\n");
			if($line === '') { continue; }

			// a new entry starts with "[<date>] <level>: <message>" - anything
			// else (stack trace lines etc.) is a continuation of the previous
			// entry and is ignored for grouping purposes
			if(preg_match('/^\[([^\]]+)\]\s*(?:PHP\s+)?(Fatal error|Parse error|Warning|Notice|Deprecated)?:?\s*(.*)$/', $line, $m))
			{
				if($pending !== null) { $this->collect_log_entry($entries, $pending); }

				$rest = $m[3];
				$file = '';
				$entry_line = 0;

				// "<message> in /path/to/file.php on line 42" or "...:42"
				if(preg_match('/^(.*?)\s+in\s+(.+?\.php)(?:\s+on\s+line\s+(\d+)|:(\d+))?$/s', $rest, $fm))
				{
					$rest = trim($fm[1]);
					$file = $fm[2];
					$entry_line = (int) ($fm[3] !== '' ? $fm[3] : $fm[4]);
				}

				$pending = [
					'level' => $m[2] !== '' ? $m[2] : 'Unknown',
					'message' => mb_substr($rest, 0, 2000),
					'file' => $file,
					'line' => $entry_line,
					'timestamp' => strtotime($m[1]),
				];
			}
		}

		if($pending !== null) { $this->collect_log_entry($entries, $pending); }

		fclose($handle);

		return array_values($entries);
	}

	private function collect_log_entry(&$entries, $pending)
	{
		$hash = md5($pending['level'].'|'.$pending['file'].'|'.$pending['line'].'|'.$pending['message']);

		if(!isset($entries[$hash]))
		{
			$entries[$hash] = [
				'level' => $pending['level'],
				'message' => $pending['message'],
				'file' => $pending['file'],
				'line' => $pending['line'],
				'count' => 0,
				'first_seen' => $pending['timestamp'],
				'last_seen' => $pending['timestamp'],
			];
		}

		$entries[$hash]['count']++;
		// lines are read in file order, so the last one wins for both timestamps
		if($pending['timestamp']) { $entries[$hash]['last_seen'] = $pending['timestamp']; }
		if($pending['timestamp'] && (!$entries[$hash]['first_seen'] || $pending['timestamp'] < $entries[$hash]['first_seen']))
		{
			$entries[$hash]['first_seen'] = $pending['timestamp'];
		}
	}

	private function sort_log_entries($rows, $orderby, $order)
	{
		usort($rows, function($a, $b) use ($orderby, $order) {
			$va = $a[$orderby] ?? '';
			$vb = $b[$orderby] ?? '';

			$cmp = is_numeric($va) && is_numeric($vb) ? ($va <=> $vb) : strcasecmp((string) $va, (string) $vb);

			return $order === 'ASC' ? $cmp : -$cmp;
		});

		return $rows;
	}

	public function render_log_entries_table($args)
	{
		$prefix = $args['param_prefix'];
		$param_page = $prefix.'_page';
		$param_ord = $prefix.'_ord';
		$param_dir = $prefix.'_dir';
		$param_filter_prefix = $prefix.'_flt_';
		$param_search = $prefix.'_srch';

		$rows = $args['entries'];

		// filters: exact match against one of the announced (whitelisted) values
		foreach($args['filters'] as $filter_key => $options)
		{
			$param = $param_filter_prefix.$filter_key;
			if(!empty($_GET[$param]))
			{
				$filter_value = sanitize_text_field(wp_unslash($_GET[$param]));
				if(array_key_exists($filter_value, $options))
				{
					$rows = array_filter($rows, function($row) use ($filter_key, $filter_value) {
						return ($row[$filter_key] ?? '') === $filter_value;
					});
				}
			}
		}

		// free text search across the announced columns
		$search = isset($_GET[$param_search]) ? sanitize_text_field(wp_unslash($_GET[$param_search])) : '';
		if($search !== '' && !empty($args['search_columns']))
		{
			$columns_to_search = $args['search_columns'];
			$rows = array_filter($rows, function($row) use ($search, $columns_to_search) {
				foreach($columns_to_search as $column)
				{
					if(mb_stripos((string) ($row[$column] ?? ''), $search) !== false) { return true; }
				}
				return false;
			});
		}

		$rows = array_values($rows);

		// sorting
		$orderby = $_GET[$param_ord] ?? $args['default_orderby'];
		if(!in_array($orderby, $args['sortable'], true)) { $orderby = $args['default_orderby']; }

		$order = strtoupper($_GET[$param_dir] ?? $args['default_order']);
		$order = ($order === 'ASC') ? 'ASC' : 'DESC';

		$rows = $this->sort_log_entries($rows, $orderby, $order);

		// pagination
		$per_page = $args['per_page'];
		$total_rows = count($rows);
		$total_pages = $total_rows > 0 ? (int) ceil($total_rows / $per_page) : 1;
		$current_page = isset($_GET[$param_page]) ? max(1, min($total_pages, intval($_GET[$param_page]))) : 1;
		$offset = ($current_page - 1) * $per_page;
		$page_rows = array_slice($rows, $offset, $per_page);

		// search box - a plain GET form, no JS; preserves the active filter(s)
		// so a new search doesn't silently drop them
		echo '<form method="get" class="support-wp-search">';
			echo '<input type="hidden" name="page" value="support_wp">';
			foreach($args['filters'] as $filter_key => $options)
			{
				$param = $param_filter_prefix.$filter_key;
				if(!empty($_GET[$param]))
				{
					echo '<input type="hidden" name="'.esc_attr($param).'" value="'.esc_attr(sanitize_text_field(wp_unslash($_GET[$param]))).'">';
				}
			}
			echo '<input type="search" name="'.esc_attr($param_search).'" value="'.esc_attr($search).'" placeholder="'.esc_attr__('Search message or file…', 'support-wp').'" data-support-wp-no-unsaved>';
			echo '<button type="submit" class="button">'.esc_html__('Search', 'support-wp').'</button>';
			if($search !== '')
			{
				echo '<a class="button button-secondary" href="'.esc_url(remove_query_arg($param_search).$args['hash']).'">'.esc_html__('Reset', 'support-wp').'</a>';
			}
		echo '</form>';

		if(!empty($args['filters']))
		{
			echo '<div class="support-wp-filters">';
				foreach($args['filters'] as $filter_key => $options)
				{
					$param = $param_filter_prefix.$filter_key;
					$current = $_GET[$param] ?? '';

					foreach($options as $value => $label)
					{
						$url = add_query_arg($param, $value).$args['hash'];
						$class = ($current === $value) ? 'button button-primary' : 'button';
						echo '<a href="'.esc_url($url).'" class="'.$class.'">'.esc_html($label).'</a>';
					}
				}
			echo '</div>';
		}

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:50px"><strong>#</strong></th>';
					foreach($args['columns'] as $field => $label)
					{
						echo '<th>';
							if(!empty($args['sortable']) && in_array($field, $args['sortable'], true))
							{
								$next = ($orderby === $field && $order === 'ASC') ? 'DESC' : 'ASC';
								$url = add_query_arg([$param_ord => $field, $param_dir => $next]).$args['hash'];
								echo '<a href="'.esc_url($url).'">';
									echo '<strong>'.esc_html($label).'</strong>';
								echo '</a>';
							}
							else
							{
								echo '<strong>'.esc_html($label).'</strong>';
							}
						echo '</th>';
					}
				echo '</tr>';
			echo '</thead>';
			echo '<tbody>';
				if(!empty($page_rows))
				{
					$i = $offset + 1;
					foreach($page_rows as $row)
					{
						echo '<tr>';
							echo '<td>'.esc_html($i).'</td>';
							foreach($args['columns'] as $field => $label)
							{
								echo '<td>'.$args['render_cb']($row, $field).'</td>';
							}
						echo '</tr>';
						$i++;
					}
				}
				else
				{
					echo '<tr>';
						echo '<td colspan="'.(count($args['columns']) + 1).'">'.esc_html__('No data available.', 'support-wp').'</td>';
					echo '</tr>';
				}
			echo '</tbody>';
		echo '</table>';

		if($total_pages > 1)
		{
			echo '<div class="tablenav bottom">';

				echo '<div class="alignleft actions bulkactions"></div>';
				echo '<div class="alignleft actions"></div>';
				echo '<div class="tablenav-pages">';

					echo '<span class="displaying-num">'.intval($total_rows).' items</span>';
					echo '<span class="pagination-links">';

						if($current_page > 1)
						{
							echo '<a class="first-page button" href="'.esc_url(add_query_arg([$param_page => 1]).$args['hash']).'"><span class="screen-reader-text">First page</span><span aria-hidden="true">«</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>&nbsp;';
						}

						if($current_page > 1)
						{
							$prev = $current_page - 1;
							echo '<a class="prev-page button" href="'.esc_url(add_query_arg([$param_page => $prev]).$args['hash']).'"><span class="screen-reader-text">Previous page</span><span aria-hidden="true">‹</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>&nbsp;';
						}

						echo '<span class="screen-reader-text">Current Page&nbsp;</span>';
						echo '<span id="table-paging" class="paging-input">';
							echo '<span class="tablenav-paging-text">'.$current_page.' of <span class="total-pages">'.$total_pages.'</span></span>';
						echo '</span>&nbsp;';

						if($current_page < $total_pages)
						{
							$next = $current_page + 1;
							echo '<a class="next-page button" href="'.esc_url(add_query_arg([$param_page => $next]).$args['hash']).'"><span class="screen-reader-text">Next page</span><span aria-hidden="true">›</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>&nbsp;';
						}

						if($current_page < $total_pages)
						{
							echo '<a class="last-page button" href="'.esc_url(add_query_arg([$param_page => $total_pages]).$args['hash']).'"><span class="screen-reader-text">Last page</span><span aria-hidden="true">»</span></a>';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>';
						}

					echo '</span>';
				echo '</div>';

				echo '<br class="clear">';
			echo '</div>';
		}
	}

	function support_wp_activate()
	{
		wp_clear_scheduled_hook('support_wp_clear_log_files');
		wp_schedule_event(time(), 'daily', 'support_wp_clear_log_files');
	}

	function support_wp_deactivate()
	{
		wp_clear_scheduled_hook('support_wp_clear_log_files');
	}

	function support_wp_uninstall()
	{
		wp_clear_scheduled_hook('support_wp_clear_log_files');

		delete_option('support_wp_log_max_size_mb');
	}
}
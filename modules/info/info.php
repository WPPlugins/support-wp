<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_INFO
{
	private string $url = '';
	
	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 10);
			add_action('support_wp_multisite_settings_tab_system_info', [$this, 'support_wp_settings_tab_system_info'], 1);
		}
		else
		{
			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 14);
			add_action('support_wp_settings_tab_system_info', [$this, 'support_wp_settings_tab_system_info'], 1);
		}

		// memory limit constants run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_info_update_wp_config', [$this, 'wp_ajax_support_wp_info_update_wp_config']);
	}
	
	function support_wp_tabs($tabs)
	{
		$tabs['system_info'] = esc_html__('System Info', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_system_info()
	{
		global $wpdb, $supportWpHelper, $wp_version;
		
		$all_plugins = get_plugins();
		$active_plugins = apply_filters('active_plugins', get_option('active_plugins'));
		$inactive_plugins = array_diff(array_keys($all_plugins), $active_plugins);
		
		$network_active = array_keys((array) get_site_option('active_sitewide_plugins', []));

		$active_plugins_count = count($active_plugins);
		$inactive_plugins_count = count($inactive_plugins);

		$current_theme = wp_get_theme();
		$current_theme_name = strtolower($current_theme->get('Name'));

		$parent_theme = $current_theme->parent() ? $current_theme->parent()->get('Name') : $current_theme->get('Name');
		$child_theme = $current_theme->parent() ? $current_theme->get('Name') : __('No child theme active', 'support-wp');

		$load_average = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
		$cpu_cores = $this->cpu_cores();
		$cpu_model = $this->cpu_model();

		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('System Info', 'support-wp').'</h2>';

			// Maintenance audit export (wpsupra/audit-export.php)
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Maintenance audit export', 'support-wp').'</h3>';
				echo '<p>'.esc_html__('Exports everything WP Supra needs for a maintenance audit as a JSON file: software and its sources, signs of modified plugins and themes, custom code, content and editing activity, WooCommerce, security, performance and storage. Load time, SEO and privacy are checked from outside by the Website Check of WP Supra. No passwords, keys or personal data of users.', 'support-wp').'</p>';
				echo '<p>';
					echo '<a href="'.esc_url(SUPPORT_WP_AUDIT_EXPORT::download_url(false)).'" class="button button-primary">'.esc_html__('Export audit (JSON)', 'support-wp').'</a> ';
					echo '<a href="'.esc_url(SUPPORT_WP_AUDIT_EXPORT::download_url(true)).'" class="button button-secondary">'.esc_html__('Export with deep checks', 'support-wp').'</a>';
				echo '</p>';
				echo '<p class="description">'.esc_html__('Deep checks compare core and wordpress.org plugins with their checksums, ask wordpress.org for the plugin status and measure the folder sizes. They take up to half a minute.', 'support-wp').'</p>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('PHP Version', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('PHP Version', 'support-wp').'</td>';
							echo '<td>';
								echo esc_html(phpversion());
							echo '</td>';
							echo '<td>';
								echo sprintf(esc_html__('An overview of the PHP versions supported by WordPress is described in the following article: %s.', 'support-wp'),
									'<a href="https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/" target="_blank">'.esc_html__('PHP compatibility and WordPress versions', 'support-wp')
								);
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('PHP configuration', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('memory_limit', 'support-wp').'</td>';
							echo '<td>';
								if(ini_get('memory_limit'))
								{
									$memory_limit_bytes = $supportWpHelper->memory_limit_in_bytes(ini_get('memory_limit'), 128, 256);
									echo '<span class="'.esc_attr($memory_limit_bytes['class']).'">'.esc_html(ini_get('memory_limit')).'</span>';
								}
								else
								{
									echo '<span class="support-wp-tag">'.esc_html__('Unknown', 'support-wp').'</span>';
								}
							echo '</td>';
							echo '<td>'.esc_html__('The memory_limit option in PHP sets the maximum amount of memory a script can use. If you do not want to have a memory limit, set this directive to -1.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('max_execution_time', 'support-wp').'</td>';
							echo '<td><span class="support-wp-tag">'.esc_html(ini_get('max_execution_time')).'</span></td>';
							echo '<td>'.esc_html__('The max_execution_time option in PHP sets the maximum execution time for a script. By default, this time is 30 seconds or the value defined in the php.ini file under max_execution_time. If this time is exceeded, it will result in an error in the script.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('max_input_vars', 'support-wp').'</td>';
							echo '<td><span class="support-wp-tag">'.esc_html(ini_get('max_input_vars')).'</span></td>';
							echo '<td>'.esc_html__('The max_input_vars directive in PHP sets the maximum number of input variables that a script can process. It affects both GET and POST variables and helps to ensure security and prevent overloads.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('post_max_size', 'support-wp').'</td>';
							echo '<td><span class="support-wp-tag">'.esc_html(ini_get('post_max_size')).'</span></td>';
							echo '<td>'.esc_html__('The post_max_size directive in PHP specifies the maximum size of POST data that a script can process. This setting also affects file uploads. To upload larger files, this value should be greater than the value of upload_max_filesize.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('upload_max_filesize', 'support-wp').'</td>';
							echo '<td><span class="support-wp-tag">'.esc_html(ini_get('upload_max_filesize')).'</span></td>';
							echo '<td>'.esc_html__('The upload_max_filesize directive in PHP sets the maximum size for uploaded files. If you want to upload larger files, this value should be greater than the value of post_max_size.', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Server environment', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Server', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($_SERVER['SERVER_SOFTWARE']).'</td>';
							echo '<td></td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('SAPI', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_attr(php_sapi_name()).'</td>';
							echo '<td>'.esc_html__('SAPI is an interface between the web server and the PHP interpreter. PHP can be executed in various SAPI modes. These include CGI, FastCGI, php-fpm, mod_php, php-cgi, and CLI.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('MySQL', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($wpdb->db_server_info()).'</td>';
							echo '<td>'.esc_html__('MySQL is a relational database management system. WordPress uses MySQL as its backend database to efficiently organize and retrieve content.', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('CPU', 'support-wp').'</h3>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';

						echo '<tr>';
							echo '<td>'.esc_html__('CPU Model', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">';
								if($cpu_model !== false)
								{
									echo esc_html($cpu_model);
								}
								else
								{
									echo '<span class="support-wp-tag">'.esc_html__('Not available', 'support-wp').'</span>';
								}
							echo '</td>';
							echo '<td>';
								if($cpu_model !== false)
								{
									echo esc_html__('The processor model reported by the server.', 'support-wp');
								}
								else
								{
									echo esc_html__('This host does not expose the CPU model to PHP — many hosts restrict this for security reasons.', 'support-wp');
								}
							echo '</td>';
						echo '</tr>';

						echo '<tr>';
							echo '<td>'.esc_html__('CPU Cores', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">';
								if($cpu_cores !== false)
								{
									echo esc_html($cpu_cores);
								}
								else
								{
									echo '<span class="support-wp-tag">'.esc_html__('Not available', 'support-wp').'</span>';
								}
							echo '</td>';
							echo '<td>';
								if($cpu_cores !== false)
								{
									echo esc_html__('The number of CPU cores reported by the server, used to calculate the load percentages below. On virtualized or containerized hosting, this may not exactly match the CPU quota actually assigned to this account.', 'support-wp');
								}
								else
								{
									echo esc_html__('This host does not expose the number of CPU cores to PHP, so the load values below cannot be shown as a percentage.', 'support-wp');
								}
							echo '</td>';
						echo '</tr>';

						if($load_average !== false)
						{
							$load_rows = [
								['label' => __('1 minute', 'support-wp'), 'value' => $load_average[0]],
								['label' => __('5 minutes', 'support-wp'), 'value' => $load_average[1]],
								['label' => __('15 minutes', 'support-wp'), 'value' => $load_average[2]],
							];

							foreach($load_rows as $index => $load_row)
							{
								echo '<tr>';
									echo '<td>'.esc_html($load_row['label']).'</td>';
									echo '<td class="support-wp-nowrap">';
										echo esc_html(sprintf('%.2f', $load_row['value']));
										if($cpu_cores !== false)
										{
											echo '&nbsp; '.$this->load_average_bar($load_row['value'], $cpu_cores);
										}
									echo '</td>';
									echo '<td>';
										if($index === 0)
										{
											echo esc_html__('The average number of processes using or waiting for CPU time. The value has no fixed maximum of 1: full utilization is reached once the value equals the number of CPU cores – e.g. 3.0 on a 3-core server, or 16.0 on a 16-core server.', 'support-wp');
											if($cpu_cores !== false)
											{
												echo ' '.esc_html(sprintf(
													/* translators: %d: number of CPU cores */
													__('This server appears to have %d CPU core(s); the bars show total demand relative to that (100%% ≈ all cores fully utilized). This is an approximation, not an exact per-core utilization measurement: load average also counts processes waiting for disk I/O, which do not actually use the CPU.', 'support-wp'),
													$cpu_cores
												));
											}
											else
											{
												echo ' '.esc_html__('The number of CPU cores could not be detected on this server, so no percentage could be calculated. Compare the raw numbers to the actual core count instead: a load close to or above the core count means the server is overloaded.', 'support-wp');
											}
										}
										else if($index === 1)
										{
											echo esc_html__('A medium-term average that smooths out short spikes only visible in the 1-minute value.', 'support-wp');
										}
										else if($index === 2)
										{
											echo esc_html__('Compare to the 1-minute value: higher means load is currently rising, lower means a spike is subsiding.', 'support-wp');
										}
									echo '</td>';
								echo '</tr>';
							}
						}
						else
						{
							echo '<tr>';
								echo '<td>'.esc_html__('Load Average', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="support-wp-tag">'.esc_html__('Not available', 'support-wp').'</span></td>';
								echo '<td>'.esc_html__('Not available on Windows or on some restricted hosts.', 'support-wp').'</td>';
							echo '</tr>';
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WordPress', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('WordPress Version', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_attr($wp_version).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('An overview of WordPress publications is described in the following article: %s.', 'support-wp'),
									'<a href="https://wordpress.org/news/category/releases/" target="_blank">'.esc_html__('WordPress Versions', 'support-wp')
								);
							echo '</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Installation path', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html(ABSPATH).'</td>';
							echo '<td>'.esc_html__('Displays the root folder of WordPress where WordPress is installed.', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WordPress configuration', 'support-wp').'</h3>';
				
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
							echo '<td>'.esc_html__('WP_MEMORY_LIMIT', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">';
								if(defined('WP_MEMORY_LIMIT'))
								{
									$memory_limit_bytes = $supportWpHelper->memory_limit_in_bytes(WP_MEMORY_LIMIT, 256, 512);
									echo '<span class="'.esc_attr($memory_limit_bytes['class']).'">'.esc_html(WP_MEMORY_LIMIT).'</span>';
								}
								else
								{
									echo '<span class="support-wp-tag>'.esc_html__('Unknown', 'support-wp').'</span>';
								}
							echo '<td>';
								echo sprintf(esc_html__('The %1$s defines the maximum memory that WordPress can use for PHP code. A value of %2$s is sufficient for simple websites, but for WooCommerce, a value of %3$s should be entered. Add the constant %5$s to the %4$s file.', 'support-wp'),
									'<code>'.esc_html__('WP_MEMORY_LIMIT', 'support-wp').'</code>',
									'<code>'.esc_html__('512M', 'support-wp').'</code>',
									'<code>'.esc_html__('1024M', 'support-wp').'</code>',
									'<code>'.esc_html__('wp-config.php', 'support-wp').'</code>',
									'<code>'.esc_html__('define( \'WP_MEMORY_LIMIT\', \'512M\' ); // Added by PR24', 'support-wp').'</code>',
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$supportWpHelper->modal_trigger_button(esc_html__('512M', 'support-wp'), 'support_wp_info_update_wp_config', 'support_wp_info_update_wp_config', 'button button-secondary', ['constant' => 'WP_MEMORY_LIMIT', 'value' => '512M']);
									$supportWpHelper->modal_trigger_button(esc_html__('1024M', 'support-wp'), 'support_wp_info_update_wp_config', 'support_wp_info_update_wp_config', 'button button-secondary', ['constant' => 'WP_MEMORY_LIMIT', 'value' => '1024M']);
								echo '</div>';
							echo '</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_MAX_MEMORY_LIMIT', 'support-wp').'</td>';
							echo '<td>';
								if(defined('WP_MAX_MEMORY_LIMIT'))
								{
									$memory_limit_bytes = $supportWpHelper->memory_limit_in_bytes(WP_MAX_MEMORY_LIMIT, 512, 1024);
									echo '<span class="'.esc_attr($memory_limit_bytes['class']).'">'.esc_html(WP_MAX_MEMORY_LIMIT).'</span>';
								}
								else
								{
									echo '<span class="support-wp-tag">'.esc_html__('Unknown', 'support-wp').'</span>';
								}
							echo '</td>';
							echo '<td>';
								echo sprintf(esc_html__('%1$s is an additional setting that applies to logged-in users in the WordPress backend. A value of %2$s is sufficient for simple websites, but for WooCommerce, a value of %3$s must be entered. Add the constant %5$s to the %4$s file.', 'support-wp'),
									'<code>'.esc_html__('WP_MAX_MEMORY_LIMIT', 'support-wp').'</code>',
									'<code>'.esc_html__('1024M', 'support-wp').'</code>',
									'<code>'.esc_html__('2048M', 'support-wp').'</code>',
									'<code>'.esc_html__('wp-config.php', 'support-wp').'</code>',
									'<code>'.esc_html__('define( \'WP_MAX_MEMORY_LIMIT\', \'1024M\' ); // Added by PR24', 'support-wp').'</code>',
								);
							echo '</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$supportWpHelper->modal_trigger_button(esc_html__('1024M', 'support-wp'), 'support_wp_info_update_wp_config', 'support_wp_info_update_wp_config', 'button button-secondary', ['constant' => 'WP_MAX_MEMORY_LIMIT', 'value' => '1024M']);
									$supportWpHelper->modal_trigger_button(esc_html__('2048M', 'support-wp'), 'support_wp_info_update_wp_config', 'support_wp_info_update_wp_config', 'button button-secondary', ['constant' => 'WP_MAX_MEMORY_LIMIT', 'value' => '2048M']);
								echo '</div>';
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Active theme', 'support-wp').'</h3>';
			
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Parent Theme', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($parent_theme).'</td>';
							echo '<td></td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Child Theme', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($child_theme).'</td>';
							echo '<td></td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Number of plugins', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Count', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Active plugins', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($active_plugins_count).'</td>';
							echo '<td></td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Inactive plugins', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.esc_html($inactive_plugins_count).'</td>';
							echo '<td></td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			$post_types = get_post_types(['public' => true], 'objects');
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Number of contents', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Post Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Count', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						foreach ($post_types as $type => $obj)
						{
							$count = wp_count_posts($type)->publish;
							echo '<tr>';
								echo '<td>'.esc_html($obj->labels->singular_name).'</td>';
								echo '<td class="support-wp-nowrap">'.esc_html($count).'</td>';
								echo '<td></td>';
							echo '</tr>';
						}
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			$woocommerce_active = in_array('woocommerce/woocommerce.php', $active_plugins) || ($network_active && is_plugin_active_for_network('woocommerce/woocommerce.php'));
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Major plugins', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('WooCommerce', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.($woocommerce_active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
							echo '<td></td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			if(class_exists('WooCommerce'))
			{
				$woocommerce_custom_orders_table_enabled = get_option('woocommerce_custom_orders_table_enabled');

				$now = current_time('timestamp');
				$start_this_month = date('Y-m-01 00:00:00', $now);
				$start_last_month = date('Y-m-01 00:00:00', strtotime('-1 month', $now));
				$end_last_month   = date('Y-m-t 23:59:59', strtotime('-1 month', $now));
				$start_this_year  = date('Y-01-01 00:00:00', $now);
				$start_last_year  = date('Y-01-01 00:00:00', strtotime('-1 year', $now));
				$end_last_year    = date('Y-12-31 23:59:59', strtotime('-1 year', $now));

				$revenue_this_month = $this->af_get_revenue_cached($start_this_month, date('Y-m-d H:i:s', $now), 'this_month');
				$revenue_last_month = $this->af_get_revenue_cached($start_last_month, $end_last_month, 'last_month');
				$revenue_this_year  = $this->af_get_revenue_cached($start_this_year, date('Y-m-d H:i:s', $now), 'this_year');
				$revenue_last_year  = $this->af_get_revenue_cached($start_last_year, $end_last_year, 'last_year');

				echo '<div class="support-wp-settings-section">';
					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WooCommerce', 'support-wp').'</h3>';

					echo '<table class="widefat striped rounded">';
						echo '<thead>';
							echo '<tr>';
								echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
								echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							echo '<tr>';
								echo '<td>'.esc_html__('Data storage for orders', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(isset($woocommerce_custom_orders_table_enabled) && $woocommerce_custom_orders_table_enabled === 'yes' ? 'yes-alt' : 'marker').'"></span> '.(isset($woocommerce_custom_orders_table_enabled) && $woocommerce_custom_orders_table_enabled === 'yes' ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
								echo '<td>'.esc_html__('Since version 3.0, WooCommerce has offered powerful storage for orders. This new storage table reduces the total number of database queries for inserting orders by 80%, significantly improving WooCommerce\'s performance.', 'support-wp').'</td>';
							echo '</tr>';
							echo '<tr>';
								echo '<td>'.esc_html__('Sales this month', 'support-wp').'</td>';
								echo '<td >'.wc_price($revenue_this_month).'</td>';
								echo '<td></td>';
							echo '</tr>';
							echo '<tr>';
								echo '<td>'.esc_html__('Sales last month', 'support-wp').'</td>';
								echo '<td >'.wc_price($revenue_last_month).'</td>';
								echo '<td></td>';
							echo '</tr>';
							echo '<tr>';
								echo '<td>'.esc_html__('Sales this year', 'support-wp').'</td>';
								echo '<td >'.wc_price($revenue_this_year).'</td>';
								echo '<td></td>';
							echo '</tr>';
							echo '<tr>';
								echo '<td>'.esc_html__('Sales last year', 'support-wp').'</td>';
								echo '<td >'.wc_price($revenue_last_year).'</td>';
								echo '<td></td>';
							echo '</tr>';
						echo '</tbody>';
					echo '</table>';
				echo '</div>';
			}

			// Multilingual plugins
			$wpml_active = in_array('sitepress-multilingual-cms/sitepress.php', $active_plugins);
			$translatepress_active = in_array('translatepress-multilingual/index.php', $active_plugins);
			$polylang_active = in_array('polylang/polylang.php', $active_plugins);
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Multilingual plugins', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('WPML', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.($wpml_active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
							echo '<td></td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('TranslatePress', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.($translatepress_active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
							echo '<td></td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Polylang', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap">'.($polylang_active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
							echo '<td></td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			// Page Builder
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Popular page builder plugins', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';

						foreach(SUPPORT_WP_AUDIT::PAGE_BUILDER_PLUGINS as $name => $slug)
						{
							$active = in_array($slug, $active_plugins) || ($network_active && is_plugin_active_for_network($slug));
							echo '<tr>';
								echo '<td>'.esc_html($name).'</td>';
								echo '<td class="support-wp-nowrap">'.($active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
								echo '<td></td>';
							echo '</tr>';
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Popular page builder themes', 'support-wp').'</h3>';
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';

						// Also as parent of the active child theme
						$theme_folders = [strtolower($current_theme->get_template()), strtolower($current_theme->get_stylesheet()), $current_theme_name];

						foreach (SUPPORT_WP_AUDIT::PAGE_BUILDER_THEMES as $name => $theme_slug)
						{
							$active = in_array($theme_slug, $theme_folders, true);
							echo '<tr>';
								echo '<td>'.esc_html($name).'</td>';
								echo '<td class="support-wp-nowrap">'.($active ? '<span class="support-wp-tag support-wp-tag-green">'.__('active', 'support-wp').'</span>' : '<span class="support-wp-tag">'.__('inactive', 'support-wp').'</span>').'</td>';
								echo '<td></td>';
							echo '</tr>';
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';

		echo '</div>';
	}
	
	function wp_ajax_support_wp_info_update_wp_config()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_info_update_wp_config', true);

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
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-system_info');
		}

		echo '<h2>'.esc_html($constant).'</h2>';
		echo '<p>'.sprintf(esc_html__('This sets the constant %1$s to %2$s in %3$s.', 'support-wp'), '<code>'.esc_html($constant).'</code>', '<code>'.esc_html($value).'</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_info_update_wp_config', 'support_wp_info_update_wp_config', [
			'constant' => $constant,
			'value' => $value,
		]);
		$supportWpHelper->modal_form_buttons(sprintf(esc_html__('Set %s', 'support-wp'), $value));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/**
	 * Reads /proc/cpuinfo once per request (plain file read, no shell_exec).
	 * Blocked by open_basedir on many shared hosts, so this can simply come
	 * back false — callers need to handle that gracefully.
	 */
	private function cpuinfo_contents()
	{
		static $contents = null;

		if($contents === null)
		{
			$contents = @is_readable('/proc/cpuinfo') ? @file_get_contents('/proc/cpuinfo') : false;
		}

		return $contents;
	}

	/**
	 * Best-effort CPU core count without shell_exec (rarely disabled on
	 * shared hosting, but still not guaranteed to be available everywhere).
	 * Returns false when it cannot be determined.
	 */
	function cpu_cores()
	{
		// Windows sets this environment variable itself, no shell access needed.
		$env_cores = getenv('NUMBER_OF_PROCESSORS');
		if($env_cores !== false && (int) $env_cores > 0)
		{
			return (int) $env_cores;
		}

		// Linux/Unix: count "processor" entries in /proc/cpuinfo.
		$cpuinfo = $this->cpuinfo_contents();
		if($cpuinfo !== false)
		{
			$count = substr_count($cpuinfo, "\nprocessor\t:");
			if($count > 0) { return $count; }
		}

		return false;
	}

	/**
	 * Best-effort CPU model name, same availability caveats as cpu_cores().
	 * Returns false when it cannot be determined.
	 */
	function cpu_model()
	{
		// Windows sets this environment variable itself, no shell access needed.
		$env_model = getenv('PROCESSOR_IDENTIFIER');
		if($env_model !== false && trim($env_model) !== '')
		{
			return trim($env_model);
		}

		// Linux/Unix: read the "model name" field from /proc/cpuinfo.
		$cpuinfo = $this->cpuinfo_contents();
		if($cpuinfo !== false && preg_match('/^model name\s*:\s*(.+)$/mi', $cpuinfo, $matches))
		{
			return trim($matches[1]);
		}

		return false;
	}

	function load_average_bar($load, $cores)
	{
		if(!$cores) { return ''; }

		$percent = (int) round(min(100, ($load / $cores) * 100));

		$color = '#3858e9';
		if($percent >= 90) { $color = '#DC3232'; }
		else if($percent >= 70) { $color = '#F56E28'; }

		$bar  = '<span style="display:inline-block;width:90px;height:8px;background:#e0e0e0;border-radius:4px;overflow:hidden;vertical-align:middle;">';
		$bar .= '<span style="display:block;height:100%;width:'.esc_attr(max(1, $percent)).'%;background:'.esc_attr($color).';"></span>';
		$bar .= '</span> '.esc_html($percent).'%';

		return $bar;
	}

	// Same query as the maintenance audit of the panel; 0 without the analytics table
	function af_sum_revenue_from_stats($start, $end)
	{
		return (float) (SUPPORT_WP_AUDIT::revenue($start, $end) ?? 0);
	}

	function af_get_revenue_cached($start, $end, $key)
	{
		$transient_key = 'af_rev_'.md5($key);
		$cached = get_transient($transient_key);
		if($cached !== false)
		{
			return (float) $cached;
		}
		$value = $this->af_sum_revenue_from_stats($start, $end);
		set_transient($transient_key, $value, 15 * MINUTE_IN_SECONDS);
		return $value;
	}
}
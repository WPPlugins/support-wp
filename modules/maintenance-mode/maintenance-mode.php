<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Maintenance mode: puts the site behind a "closed for maintenance" gate for
 * everyone except an allow-listed IP address.
 *
 * Toggled via the SUPPORT_WP_MAINTENANCE_MODE constant in wp-config.php (see
 * SUPPORT_WP_HELPER::put_into_wp_config()) so it keeps working even if the
 * database becomes unreachable. While active, a warning node is added to the
 * admin bar for every logged-in admin, on every page.
 */
class SUPPORT_WP_MAINTENANCE_MODE
{
	public function __construct()
	{
		// add options & settings
		add_filter('support_wp_options', [$this, 'support_wp_options']);

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 13);
		add_action('support_wp_settings_tab_maintenance_mode', [$this, 'support_wp_settings_tab_maintenance_mode'], 1);

		// toggle runs as an ajax modal (see SUPPORT_WP_HELPER::modal_*)
		if(!is_multisite())
		{
			add_action('wp_ajax_support_wp_maintenance_mode_toggle', [$this, 'wp_ajax_support_wp_maintenance_mode_toggle']);
		}

		// hint to topbar
		if(defined('SUPPORT_WP_MAINTENANCE_MODE') && SUPPORT_WP_MAINTENANCE_MODE === true)
		{
			add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);
		}

		// maintenance mode gate
		add_action('init', [$this, 'support_wp_maintenance_gate'], 0);
	}

	function support_wp_options($options)
	{
		$options['support_wp_maintenance_mode_ip_address'] = '';

		return $options;
	}

	function support_wp_tabs($tabs)
	{
		if(!is_network_admin())
		{
			$tabs['maintenance_mode'] = esc_html__('Maintenance mode', 'support-wp');
		}

		return $tabs;
	}

	function support_wp_settings_tab_maintenance_mode()
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Maintenance mode', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('When Maintenance Mode is enabled, only users from approved IP addresses can access the website. All other visitors will see the maintenance screen, ensuring that no new orders, form submissions, registrations, or similar activities can occur during maintenance.', 'support-wp').'</p>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_admin_email_address">'.esc_html__('Maintenance mode', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					$supportWpHelper->modal_trigger_button(esc_html__('Toggle maintenance mode', 'support-wp'), 'support_wp_maintenance_mode_toggle', 'support_wp_maintenance_mode_toggle');
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('Inserts the constant %1$s with the value %2$s into the file %3$s to activate maintenance mode. It can be terminated manually by removing the constant or setting it to %4$s.', 'support-wp'), '<code>SUPPORT_WP_MAINTENANCE_MODE</code>', '<code>true</code>', '<code>wp-config.php</code>', '<code>false</code>').'</span></div>';
			echo '</div>';

		echo '</div>';
	}

	function wp_ajax_support_wp_maintenance_mode_toggle()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_maintenance_mode_toggle');

		$is_enabled = defined('SUPPORT_WP_MAINTENANCE_MODE') && SUPPORT_WP_MAINTENANCE_MODE === true;

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$status = isset($_REQUEST['support_wp_maintenance_mode_status']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_maintenance_mode_status'])) : '';
			$ip_raw = isset($_REQUEST['support_wp_maintenance_mode_ip_address']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_maintenance_mode_ip_address'])) : '';

			$done = false;
			if($status === 'enabled')
			{
				// comma-separated list – validate each IP individually, silently drop anything invalid
				$candidate_ips = array_unique(array_filter(array_map('trim', explode(',', $ip_raw))));
				$valid_ips = array_values(array_filter($candidate_ips, function($ip) { return filter_var($ip, FILTER_VALIDATE_IP) !== false; }));

				if(!empty($valid_ips))
				{
					update_option('support_wp_maintenance_mode_ip_address', implode(',', $valid_ips));
					$done = $supportWpHelper->put_into_wp_config('SUPPORT_WP_MAINTENANCE_MODE', 'true');
				}
			}
			else if($status === 'disabled')
			{
				update_option('support_wp_maintenance_mode_ip_address', '');
				$done = $supportWpHelper->put_into_wp_config('SUPPORT_WP_MAINTENANCE_MODE', 'false');
			}

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant
			sleep(3);

			echo '<h2>'.esc_html__('Maintenance mode', 'support-wp').'</h2>';
			if($done === 'success' || $done === true)
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The maintenance mode has been successfully toggled.', 'support-wp').'</div>';
			}
			else
			{
				echo $supportWpHelper->wp_config_error_notice();
			}
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-maintenance_mode');
		}

		if($is_enabled)
		{
			echo '<h2>'.esc_html__('Deactivate maintenance mode', 'support-wp').'</h2>';
			$supportWpHelper->modal_form_open('support_wp_maintenance_mode_toggle', 'support_wp_maintenance_mode_toggle', [
				'support_wp_maintenance_mode_status' => 'disabled',
			]);
			$supportWpHelper->modal_form_buttons(esc_html__('Deactivate maintenance mode', 'support-wp'));
		}
		else
		{
			$remote_addr = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
			$existing_ips = get_option('support_wp_maintenance_mode_ip_address', '');
			$prefill_ips = $existing_ips !== '' ? $existing_ips : $remote_addr;

			echo '<h2>'.esc_html__('Enable maintenance mode', 'support-wp').'</h2>';
			$supportWpHelper->modal_form_open('support_wp_maintenance_mode_toggle', 'support_wp_maintenance_mode_toggle', [
				'support_wp_maintenance_mode_status' => 'enabled',
			]);

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_maintenance_mode_ip_address">'.esc_html__('Allowed IP Addresses', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="text" id="support_wp_maintenance_mode_ip_address" name="support_wp_maintenance_mode_ip_address" value="'.esc_attr($prefill_ips).'" class="large-text" placeholder="'.esc_attr__('e.g. 123.4.5.6, 123.4.5.7', 'support-wp').'" required>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('Enter one or more comma-separated IP addresses that should continue to have access to the website. Access is blocked for all others. Maintenance mode can be deactivated by deleting the constant %1$s in the file %2$s or setting it to %3$s.', 'support-wp'), '<code>SUPPORT_WP_MAINTENANCE_MODE</code>', '<code>wp-config.php</code>', '<code>false</code>').'</span></div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('Your IP address is: %1$s', 'support-wp'), '<code>'.esc_html($remote_addr).'</code>').'</span></div>';
				echo '</div>';

			$supportWpHelper->modal_form_buttons(esc_html__('Enable maintenance mode', 'support-wp'));
		}

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function admin_bar_menu($nodes)
	{
		add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
		$nodes[] = [
			'id' => 'support_wp_maintenance_mode',
			'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.__('Maintenance mode active', 'support-wp'),
			'href' => admin_url().'tools.php?page=support_wp#_support-wp-tab-maintenance_mode',
			'parent' => 'support_wp'
		];
		return $nodes;
	}

	function support_wp_maintenance_gate()
	{
		// Only active if the constant is set and true
		if(!defined('SUPPORT_WP_MAINTENANCE_MODE') || SUPPORT_WP_MAINTENANCE_MODE !== true) { return; }

		// Continue to allow WP-CLI & Cron
		if((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) { return; }

		// Determine real client IP (Cloudflare -> X-Forwarded-For -> REMOTE_ADDR)
		// Support Cloudflare and reverse proxies so maintenance mode IP allowlists continue to work with the real visitor IP instead of the proxy IP.
		//
		// Note: If the origin server is directly accessible, a malicious client may spoof these headers and bypass the maintenance allowlist.
		// In that case, the impact is limited to accessing the site while maintenance mode is active.
		$client_ip = '';
		if(!empty($_SERVER['HTTP_CF_CONNECTING_IP']))
		{
			$client_ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
		}
		else if(!empty($_SERVER['HTTP_X_FORWARDED_FOR']))
		{
			$ips = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
			if(!empty($ips[0]))
			{
				$client_ip = $ips[0];
			}
		}
		else
		{
			$client_ip = $_SERVER['REMOTE_ADDR'] ?? '';
		}

		// Read permitted IP(s) from option (single IP or comma-separated list)
		$raw = get_option('support_wp_maintenance_mode_ip_address', '');
		$allowed_ips = [];
		if(is_string($raw) && $raw !== '')
		{
			$allowed_ips = array_filter(array_map('trim', explode(',', $raw)));
		}

		// If client IP is allowed, let everything through
		if($client_ip !== '' && !empty($allowed_ips) && in_array($client_ip, $allowed_ips, true)) { return; }

		// 503: search engines come back later and page caches do not keep the maintenance page
		if(!headers_sent())
		{
			status_header(503);
			header('Retry-After: 600');
			nocache_headers();
		}

		// Loading maintenance.php: wp-content/maintenance.php
		$maintenance_file = WP_CONTENT_DIR.'/maintenance.php';
		if(file_exists($maintenance_file) && is_readable($maintenance_file))
		{
			include $maintenance_file;
		}
		else
		{
			// Fallback
			$locale = function_exists('get_locale') ? get_locale() : 'en_US';
			$lang = strtolower(str_replace('_', '-', $locale));

			echo '<!doctype html>';
			echo '<html lang="'.esc_attr($lang).'">';
				echo '<head>';
					echo '<meta charset="utf-8">';
					echo '<title>'.esc_html__('Maintenance', 'support-wp').'</title>';
					echo '<meta name="robots" content="noindex">';
					echo '<style>body{font-family:system-ui;max-width:680px;margin:6rem auto;padding:0 1rem;line-height:1.6}</style>';
				echo '</head>';
				echo '<body>';
					echo '<h1>'.esc_html__('The website is temporarily under maintenance', 'support-wp').'</h1>';
					echo '<p>'.esc_html__('Our website is currently undergoing maintenance and enhancements. Please check back soon for an even better experience.', 'support-wp').'</p>';
				echo '</body>';
			echo '</html>';
		}

		exit;
	}
}

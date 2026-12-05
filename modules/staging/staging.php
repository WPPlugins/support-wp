<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Staging & development tab:
 *
 * - Website mode (live, dev, staging; see SUPPORT_WP_SITE_MODE): WP Supra runs
 *   fewer checks for dev and staging websites. Switched here or in WP Supra,
 *   the newer change wins.
 * - Staging tasks: a one-click helper that prepares a copied/cloned site for
 *   safe use as a staging environment - disabling caching/backup plugins,
 *   blocking search engines, silencing outgoing email, and clearing the
 *   credentials of connected monitoring services so a staging copy can never be
 *   mistaken for, or interfere with, the live site. It sets the mode to staging,
 *   which WP Supra takes over once the copy is connected.
 *
 * The staging tasks are single-site only: a Multisite install manages plugins
 * and monitoring services network-wide. The tab is not shown in the network admin.
 */
class SUPPORT_WP_STAGING
{
	public function __construct()
	{
		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 14);
		add_action('support_wp_settings_tab_staging', [$this, 'support_wp_settings_tab_staging'], 1);

		// run as ajax modals (see SUPPORT_WP_HELPER::modal_*)
		add_action('wp_ajax_support_wp_site_mode', [$this, 'wp_ajax_support_wp_site_mode']);
		if(!is_multisite())
		{
			add_action('wp_ajax_support_wp_staging_tasks', [$this, 'wp_ajax_support_wp_staging_tasks']);
		}
	}

	function support_wp_tabs($tabs)
	{
		if(!is_network_admin())
		{
			$tabs['staging'] = esc_html__('Staging & Development', 'support-wp');
		}

		return $tabs;
	}

	function support_wp_settings_tab_staging()
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Website mode', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('While a website is built (Development) or tested as a copy of the production website (Staging), WP Supra runs fewer checks: no speed, visual, uptime, statistics, mail delivery, plugin hint or update checks, and the PHP and JS error capture is switched off. Defender keeps running, and so do backups in the mode Development. The mode can also be switched in WP Supra.', 'support-wp').'</p>';

			$state = SUPPORT_WP_SITE_MODE::get();

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<span class="support-wp-label">'.esc_html__('Current mode', 'support-wp').'</span>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<strong>'.esc_html(SUPPORT_WP_SITE_MODE::label($state['mode'])).'</strong>';
					if($state['changed_at'])
					{
						$by = $state['changed_by'] === 'panel' ? 'WP Supra' : (string) $state['changed_by'];
						echo ' <span class="support-wp-description">'.esc_html(sprintf(__('since %1$s, by %2$s', 'support-wp'), wp_date(get_option('date_format').' '.get_option('time_format'), strtotime($state['changed_at'])), $by)).'</span>';
					}
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">';
					if(!SUPPORT_WP_SITE_MODE::is_connected())
					{
						esc_html_e('Not connected to WP Supra: the mode applies on this website only.', 'support-wp');
					}
					elseif($state['synced'])
					{
						esc_html_e('WP Supra has the same mode.', 'support-wp');
					}
					else
					{
						esc_html_e('WP Supra has not taken over the last change yet; it does so with the next sync.', 'support-wp');
					}
				echo '</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<span class="support-wp-label">'.esc_html__('Switch mode', 'support-wp').'</span>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
						foreach(SUPPORT_WP_SITE_MODE::MODES as $mode)
						{
							if($mode === $state['mode'])
							{
								continue;
							}
							$label = sprintf(__('Switch to %s', 'support-wp'), SUPPORT_WP_SITE_MODE::label($mode));
							$supportWpHelper->modal_trigger_button($label, 'support_wp_site_mode', 'support_wp_site_mode', 'button button-secondary', ['mode' => $mode]);
						}
					echo '</div>';
				echo '</div>';
			echo '</div>';

			if(!is_multisite())
			{
				echo '<h2>'.esc_html__('Staging environment', 'support-wp').'</h2>';
				echo '<p class="support-wp-description">'.esc_html__('Staging Environment mode prepares WordPress for use as a staging site and applies recommended staging-related settings. A manual review is still required to verify that no live APIs, integrations, emails, webhooks, or other external services are active.', 'support-wp').'</p>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_staging_environment_tasks">'.esc_html__('Configure settings for staging', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
							$supportWpHelper->modal_trigger_button(esc_html__('Perform staging tasks', 'support-wp'), 'support_wp_staging_tasks', 'support_wp_staging_tasks');
						echo '</div>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('The color scheme is set to "Sunrise," search engines are prevented from indexing this website, WP Rocket, LiteSpeed Cache, and UpdraftPlus are disabled, FluentSMTP is set to simulate emails (no real sending), the connections to Matomo and Pulsetic are removed, and WP-Cron is set to false in %s.', 'support-wp'), '<code>wp-config.php</code>').' '.esc_html__('The connection to WP Supra is removed as well.', 'support-wp').' '.esc_html__('The website mode is set to Staging.', 'support-wp').'</span></div>';
				echo '</div>';
			}

		echo '</div>';
	}

	// Options offered when switching from $from to $to, with their label
	private function mode_options(string $from, string $to): array
	{
		$quiet = $to !== 'live';
		$options = [
			'noindex' => $quiet ? __('Discourage search engines from indexing', 'support-wp') : __('Allow search engines to index', 'support-wp'),
			'mailSimulation' => $quiet ? __('Simulate emails (FluentSMTP)', 'support-wp') : __('Stop simulating emails (FluentSMTP)', 'support-wp'),
			'environmentType' => sprintf(__('Set WP_ENVIRONMENT_TYPE to "%s"', 'support-wp'), SUPPORT_WP_SITE_MODE::ENVIRONMENT_TYPES[$to]),
			'colorScheme' => $quiet ? __('Admin color scheme "Sunrise"', 'support-wp') : __('Reset the admin color scheme', 'support-wp'),
		];
		if($from === 'staging' && $to !== 'staging')
		{
			$options['updraftplus'] = __('Activate UpdraftPlus again', 'support-wp');
		}

		return $options;
	}

	function wp_ajax_support_wp_site_mode()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_site_mode');

		$to = isset($_REQUEST['mode']) ? sanitize_key(wp_unslash($_REQUEST['mode'])) : '';
		if(!SUPPORT_WP_SITE_MODE::is_mode($to))
		{
			$supportWpHelper->modal_die('<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This action could not be completed. Please reload the page and try again.', 'support-wp').'</div>');
		}

		$from = SUPPORT_WP_SITE_MODE::mode();
		$options = $this->mode_options($from, $to);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			// the checkbox values are the option keys in lower case (sanitize_key)
			$requested = isset($_REQUEST['apply']) && is_array($_REQUEST['apply']) ? array_map('sanitize_key', wp_unslash($_REQUEST['apply'])) : [];
			$apply = [];
			foreach(array_keys($options) as $option)
			{
				$apply[$option] = in_array(strtolower($option), $requested, true);
			}

			$user = wp_get_current_user();
			$result = SUPPORT_WP_SITE_MODE::change_locally($to, $apply, $user->user_login);

			$failed = [];
			foreach($result['applied'] as $option => $state)
			{
				if(strpos($state, 'failed') === 0)
				{
					$failed[] = ($options[$option] ?? $option).' ('.$state.')';
				}
			}

			echo '<div class="support-wp-notice support-wp-notice-'.(empty($failed) ? 'success' : 'warning').'">';
				echo '<p><strong>'.esc_html(sprintf(__('The website mode is now "%s".', 'support-wp'), SUPPORT_WP_SITE_MODE::label($to))).'</strong></p>';
				if(!$result['connected'])
				{
					echo '<p>'.esc_html__('Not connected to WP Supra: the mode applies on this website only.', 'support-wp').'</p>';
				}
				elseif($result['pushed'])
				{
					echo '<p>'.esc_html__('WP Supra has taken over the mode.', 'support-wp').'</p>';
				}
				else
				{
					echo '<p>'.esc_html__('WP Supra could not be reached. It takes over the mode with the next sync.', 'support-wp').'</p>';
				}
				foreach($failed as $item)
				{
					echo '<p>'.esc_html(sprintf(__('Failed: %s', 'support-wp'), $item)).'</p>';
				}
			echo '</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-staging');
		}

		echo '<h2>'.esc_html(sprintf(__('Switch to %s', 'support-wp'), SUPPORT_WP_SITE_MODE::label($to))).'</h2>';
		if($to === 'live')
		{
			echo '<p>'.esc_html__('WP Supra runs all checks again, switches the PHP and JS error capture on, links Matomo and creates a new Pulsetic monitor.', 'support-wp').'</p>';
		}
		elseif($from === 'live')
		{
			echo '<p>'.esc_html__('WP Supra runs fewer checks, switches the PHP and JS error capture off, unlinks Matomo (its statistics stay) and unlinks and deletes the Pulsetic monitor.', 'support-wp').'</p>';
		}
		$supportWpHelper->modal_form_open('support_wp_site_mode', 'support_wp_site_mode', ['mode' => $to]);
			echo '<p><strong>'.esc_html__('On this website', 'support-wp').'</strong></p>';
			foreach($options as $option => $label)
			{
				$id = 'support_wp_site_mode_'.strtolower($option);
				echo '<p><label for="'.esc_attr($id).'"><input type="checkbox" id="'.esc_attr($id).'" name="apply[]" value="'.esc_attr(strtolower($option)).'" checked> '.esc_html($label).'</label></p>';
			}
		$supportWpHelper->modal_form_buttons(__('Switch mode', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_staging_tasks()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_staging_tasks');

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			require_once ABSPATH.'wp-admin/includes/plugin.php';
			$plugins = [
				'wp-rocket/wp-rocket.php',
				'litespeed-cache/litespeed-cache.php',
				'updraftplus/updraftplus.php',
			];
			deactivate_plugins($plugins, true, null);

			update_option('blog_public', '0');

			$settings = get_option('fluentmail-settings', []);
			if(!is_array($settings)) { $settings = []; }
			if(!isset($settings['misc']) || !is_array($settings['misc'])) { $settings['misc'] = []; }
			$settings['misc']['simulate_emails'] = 'yes';
			update_option('fluentmail-settings', $settings);

			update_option('support_wp_matomo_host', '');
			update_option('support_wp_matomo_url', '');
			update_option('support_wp_matomo_id', '');

			update_option('support_wp_pulsetic_id', '');
			update_option('support_wp_pulsetic_url', '');

			// the copy is a staging website; WP Supra takes the mode over once the copy is connected
			$user = wp_get_current_user();
			SUPPORT_WP_SITE_MODE::change('staging', gmdate('c'), $user->user_login, false, ['environmentType' => true]);

			// a cloned site must not keep the live site's WP Supra connection
			SUPPORT_WP_AUTH::forget();

			if(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)
			{
				$supportWpHelper->put_into_wp_config('DISABLE_WP_CRON', 'false');
			}

			$user_id = get_current_user_id();
			if($user_id)
			{
				update_user_meta($user_id, 'admin_color', 'sunrise');
			}

			echo '<h2>'.esc_html__('Staging environment', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success"><p><strong>'.esc_html__('Staging action completed.', 'support-wp').'</strong></p><p>'.esc_html__('Plugins have been disabled (if active). FluentSMTP is not sending emails (simulation active). Matomo and Pulsetic have been disabled for this website.', 'support-wp').'</p><p>'.esc_html__('The connection to WP Supra has been removed.', 'support-wp').' '.esc_html__('The website mode is set to Staging.', 'support-wp').'</p></div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-staging');
		}

		echo '<h2>'.esc_html__('Are you sure?', 'support-wp').'</h2>';
		echo '<p>'.sprintf(esc_html__('The color scheme is set to "Sunrise," search engines are prevented from indexing this website, WP Rocket, LiteSpeed Cache, and UpdraftPlus are disabled, FluentSMTP is set to simulate emails (no real sending), the connections to Matomo and Pulsetic are removed, and WP-Cron is set to false in %s.', 'support-wp'), '<code>wp-config.php</code>').' '.esc_html__('The connection to WP Supra is removed as well.', 'support-wp').' '.esc_html__('The website mode is set to Staging.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_staging_tasks', 'support_wp_staging_tasks');
		$supportWpHelper->modal_form_buttons(esc_html__('Yes, confirm', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}
}

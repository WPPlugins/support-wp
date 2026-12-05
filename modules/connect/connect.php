<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_CONNECT
{
	public function __construct()
	{
		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 2);
			add_action('support_wp_multisite_settings_tab_connect', [$this, 'support_wp_settings_tab_connect'], 1);
		}
		else
		{
			// add tab (add to existing tab notes)
			add_action('support_wp_settings_tab_notes', [$this, 'support_wp_settings_tab_connect'], 1);
		}

		// "add JWT encryption key to wp-config.php" runs as an ajax modal (no full page reload)
		add_action('wp_ajax_support_wp_connect_update_wp_config', [$this, 'wp_ajax_support_wp_connect_update_wp_config']);

		// "disconnect from WP Supra" runs as an ajax modal
		add_action('wp_ajax_support_wp_connect_disconnect', [$this, 'wp_ajax_support_wp_connect_disconnect']);

		// Fired by SUPPORT_WP_SETUP::activate() on both plugin activation and plugin update
		add_action('support_wp_activate', [$this, 'support_wp_maybe_generate_jwt_encryption_key']);
	}

	function support_wp_maybe_generate_jwt_encryption_key($network_wide = false)
	{
		// Never overwrites an existing key, rotating it would invalidate already-issued JWTs
		SUPPORT_WP_AUTH::ensure_encryption_key();
	}
	
	function support_wp_tabs($tabs)
	{
		$tabs['connect'] = esc_html__('Connect', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_connect()
	{
		global $supportWpHelper;

		$connection = SUPPORT_WP_AUTH::get_connection();

		echo '<div class="support-wp-settings">';
			
			echo '<h2>'.esc_html__('WP Supra Connection', 'support-wp').'</h2>';
			
			if(!empty($connection))
			{
        		echo '<div class="support-wp-notice support-wp-notice-success">';
					echo '<strong>'.esc_html__('This site is connected to WP Supra', 'support-wp').'</strong><br>';
					echo '<span class="support-wp-description">'.esc_html__('Your site is successfully connected to WP Supra and can be controlled via the WP Supra panel.', 'support-wp').'</span>';
					echo '<p class="support-wp-description" style="display:flex;flex-wrap:wrap;gap:8px;">';
						echo '<a class="button button-secondary" href="'.esc_url('https://panel.wpsupra.com/').'" target="_blank" rel="noopener noreferrer">'.esc_html__('Open WP Supra Panel', 'support-wp').'</a>';
						$supportWpHelper->modal_trigger_button(esc_html__('Disconnect from WP Supra', 'support-wp'), 'support_wp_connect_disconnect', 'support_wp_connect_disconnect', 'button button-secondary');
					echo '</p>';
				echo '</div>';

				$this->moved_notice();
    		}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">';
					echo '<strong>'.esc_html__('This site is not connected to WP Supra', 'support-wp').'</strong><br>';
					echo '<span class="support-wp-description">'.sprintf(esc_html__('We recommend connecting to WP Supra to manage your site centrally. Not sure yet? We would be happy to arrange a %1$s with one of our team members. If you are already a customer, %2$s to WP Supra to connect your website.', 'support-wp'), '<a href="'.esc_url('https://wpsupra.com/get-started/').'" target="_blank" rel="noopener noreferrer">'.__('consultation', 'support-wp').'</a>', '<a href="'.esc_url('https://panel.wpsupra.com/').'" target="_blank" rel="noopener noreferrer">'.__('log in', 'support-wp').'</a>').'</span>';
					echo '<span class="support-wp-description"><a href="'.esc_url('https://wpsupra.com/sign-up/').'" target="_blank" rel="noopener noreferrer">'.esc_html__('Sign up for a free account', 'support-wp').'</a></span>';
				echo '</div>';
			}

			$this->encryption_key_notice();

		echo '</div>';
	}

	function wp_ajax_support_wp_connect_update_wp_config()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_connect_update_wp_config', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$status = $supportWpHelper->put_into_wp_config('WPSUPRA_JWT_ENCRYPTION_KEY', wp_generate_password(64, true, true));

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant
			sleep(3);

			echo '<h2>'.esc_html__('WP Supra JWT encryption key', 'support-wp').'</h2>';
			if($status === 'success')
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The WP Supra JWT encryption key has been added to wp-config.php.', 'support-wp').'</div>';
			}
			else
			{
				echo $supportWpHelper->wp_config_error_notice(__('The WP Supra JWT encryption key could not be added to wp-config.php, try manually.', 'support-wp'));
			}
			$supportWpHelper->modal_finish(ob_get_clean(), $this->settings_anchor());
		}

		echo '<h2>'.esc_html__('WP Supra JWT encryption key is missing', 'support-wp').'</h2>';
		echo '<p class="support-wp-description">'.sprintf(esc_html__('Please add the %1$s constant to %2$s. WP Supra uses this stable key for JWT secret encryption.', 'support-wp'), '<code>WPSUPRA_JWT_ENCRYPTION_KEY</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_connect_update_wp_config', 'support_wp_connect_update_wp_config');
		$supportWpHelper->modal_form_buttons(esc_html__('Add encryption key to wp-config.php', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_connect_disconnect()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_connect_disconnect', true);

		// Only offer the revoke while the gateway's application password exists
		$novamira_available = SUPPORT_WP_NOVAMIRA::is_connected();

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			echo '<h2>'.esc_html__('Disconnect from WP Supra', 'support-wp').'</h2>';

			if(!SUPPORT_WP_AUTH::site_is_connected())
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This site is not connected to WP Supra', 'support-wp').'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), $this->settings_anchor());
			}

			$revoke_novamira = $novamira_available && isset($_POST['revoke_novamira']) && $_POST['revoke_novamira'] === 'yes';

			// Order matters: the Novamira revoke finds its user and the app
			// notification its secret through the connection option, so both
			// run before the option is deleted.
			$novamira_revoked = false;
			if($revoke_novamira)
			{
				$result = SUPPORT_WP_NOVAMIRA::disconnect();
				$novamira_revoked = !empty($result['revoked']);
			}

			// A moved or copied site does not reach the app (SUPPORT_WP_AUTH::app_jwt()):
			// a copy must not disconnect the website it was copied from
			$moved = SUPPORT_WP_AUTH::site_moved() && !SUPPORT_WP_AUTH::check_moved_site(true);
			$app_notified = !$moved && SUPPORT_WP_REST::push_site_disconnect(wp_get_current_user(), $novamira_revoked);

			SUPPORT_WP_AUTH::forget();

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The site has been disconnected from WP Supra.', 'support-wp').'</div>';

			if($revoke_novamira)
			{
				if($novamira_revoked)
				{
					echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The Novamira access has been revoked.', 'support-wp').'</div>';
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('No Novamira access was found that could be revoked.', 'support-wp').'</div>';
				}
			}

			if($moved)
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Only this copy was disconnected: the website in WP Supra stays connected.', 'support-wp').'</div>';
			}
			elseif(!$app_notified)
			{
				echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('WP Supra could not be notified. Please also remove the website in the WP Supra panel.', 'support-wp').'</div>';
			}

			$supportWpHelper->modal_finish(ob_get_clean(), $this->settings_anchor());
		}

		echo '<h2>'.esc_html__('Disconnect from WP Supra', 'support-wp').'</h2>';
		echo '<p class="support-wp-description">'.esc_html__('The site can no longer be managed via the WP Supra panel. To use WP Supra again, the site must be reconnected from the panel.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_connect_disconnect', 'support_wp_connect_disconnect');
			if($novamira_available)
			{
				echo '<p><label><input type="checkbox" name="revoke_novamira" value="yes"> '.esc_html__('Also revoke the Novamira access (application password)', 'support-wp').'</label></p>';
			}
		$supportWpHelper->modal_form_buttons(esc_html__('Disconnect', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// The site runs under another URL than when it was connected: moved or a copy
	// (SUPPORT_WP_AUTH::site_moved()). Asks the app again, at most every 15 minutes.
	private function moved_notice()
	{
		if(SUPPORT_WP_AUTH::check_moved_site())
		{
			return;
		}

		$state = SUPPORT_WP_AUTH::moved_check_state();
		$app_site = !empty($state['app_url']) ? $state['app_url'] : SUPPORT_WP_AUTH::connected_home_url();

		echo '<div class="support-wp-notice support-wp-notice-warning">';
			echo '<strong>'.esc_html__('This site runs under another URL than in WP Supra', 'support-wp').'</strong><br>';
			echo '<p class="support-wp-description">'.sprintf(esc_html__('WP Supra has this website under %1$s, it now runs under %2$s. Until this is settled, WP Supra receives no data from this site.', 'support-wp'), '<code>'.esc_html($app_site).'</code>', '<code>'.esc_html(SUPPORT_WP_AUTH::site_home()).'</code>').'</p>';
			echo '<p class="support-wp-description">'.esc_html__('Moved the website (migration, new domain)? Take over the new URL on the website in the WP Supra panel. Is this a copy (e.g. staging)? Disconnect it here, the original website stays connected.', 'support-wp').'</p>';
			if(!empty($state) && empty($state['reached']))
			{
				echo '<p class="support-wp-description">'.esc_html__('WP Supra could not be reached, it is asked again later.', 'support-wp').'</p>';
			}
		echo '</div>';
	}

	private function encryption_key_notice()
	{
		global $supportWpHelper;

		if(defined('WPSUPRA_JWT_ENCRYPTION_KEY') && trim((string) WPSUPRA_JWT_ENCRYPTION_KEY) !== '')
		{
			return;
		}

		echo '<div class="support-wp-notice support-wp-notice-warning">';
			echo '<strong>'.esc_html__('WP Supra JWT encryption key is missing', 'support-wp').'</strong><br>';
			echo '<p class="support-wp-description">'.sprintf(esc_html__('Please add the %1$s constant to %2$s. WP Supra uses this stable key for JWT secret encryption.', 'support-wp'), '<code>WPSUPRA_JWT_ENCRYPTION_KEY</code>', '<code>wp-config.php</code>').'</p>';
			echo '<p class="support-wp-description">';
				$supportWpHelper->modal_trigger_button(esc_html__('Add encryption key to wp-config.php', 'support-wp'), 'support_wp_connect_update_wp_config', 'support_wp_connect_update_wp_config', 'button button-secondary');
			echo '</p>';
		echo '</div>';
	}

	private function settings_anchor()
	{
		return is_multisite() ? '#support-wp-tab-connect' : '#support-wp-tab-notes';
	}
}

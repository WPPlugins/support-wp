<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_MAIL
{
	private string $url = '';
	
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
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 4);
			add_action('support_wp_multisite_settings_tab_mail', [$this, 'support_wp_settings_tab_mail'], 1);
			add_filter('support_wp_multisite_settings_tab_groups', function($groups) { $groups['mail'] = 'support_wp_multisite_save_mail'; return $groups; });
		}
		else
		{
			// add options & settings
			add_action('admin_init', [$this, 'admin_init_register_settings']);
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// add tabs
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 9);
			add_action('support_wp_settings_tab_mail', [$this, 'support_wp_settings_tab_mail'], 1);
			add_filter('support_wp_settings_tab_groups', function($groups) { $groups['mail'] = 'support_wp_settings_mail'; return $groups; });
		}

		// "change admin email" (single-site only, guarded inside the handler) and "delete paused email"
		// (single + multisite) run as ajax modals
		add_action('wp_ajax_support_wp_mail_change_admin_email', [$this, 'wp_ajax_support_wp_mail_change_admin_email']);
		add_action('wp_ajax_support_wp_mail_delete_sent_email', [$this, 'wp_ajax_support_wp_mail_delete_sent_email']);

		// register api endpoint
		add_action('rest_api_init', [$this, 'rest_api_init_sent_email_message_body']);
		
		// do the stuff
		add_action('wp_admin_notice', [$this, 'filter_validate_active_plugins_notice'], 10, 2);
		add_action('support_wp_plugin_deactivated_by_integrity_check', [$this, 'plugin_deactivated_by_integrity_check_notice'], 10, 2);
		add_filter('recovery_mode_email', [$this, 'recovery_mode_email_change']);
		add_filter('recovery_mode_email_rate_limit', [$this, 'recovery_mode_email_rate_limit_change']);
		add_filter('auto_core_update_email', [$this, 'auto_core_and_plugin_theme_update_email_change']);
		add_filter('auto_plugin_theme_update_email', [$this, 'auto_core_and_plugin_theme_update_email_change']);
		add_filter('set_user_role', [$this, 'notify_admin_on_update_user_role'], 10, 2);
		add_action('profile_update', [$this, 'profile_update_super_admin'], 10, 3);
		add_action('profile_update', [$this, 'profile_update_password_change'], 10, 3);
		add_filter('wp_password_change_notification_email', [$this, 'password_reset_update_password_change'], 10, 3);
		
		// capture emails sent
		add_filter('pre_wp_mail', [$this, 'capture_sent_emails'], 10, 2);
		
		// multisite activation handling
		add_action('wpmu_new_blog', [$this, 'support_wp_activate_on_create_blog']);
		add_filter('wpmu_drop_tables', [$this, 'support_wp_uninstall_on_delete_blog']);
		
		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_address');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_recovery_mode');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_recovery_mode_rate_limit');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_plugin_deactivated_by_error');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_pause_emails');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_auto_plugin_theme_update');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_new_user_notification_email');
		register_setting('support_wp_settings_mail', 'support_wp_admin_email_user_password_change');
		register_setting('support_wp_settings_mail', 'support_wp_admin_disable_password_change_notification');
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_admin_email_address'] = '';
		$options['support_wp_admin_email_recovery_mode'] = 'yes';
		$options['support_wp_admin_email_recovery_mode_rate_limit'] = '14400';
		$options['support_wp_admin_email_plugin_deactivated_by_error'] = 'yes';
		$options['support_wp_admin_email_pause_emails'] = 'yes';
		$options['support_wp_admin_email_auto_plugin_theme_update'] = 'yes';
		$options['support_wp_admin_email_new_user_notification_email'] = 'yes';
		$options['support_wp_admin_email_user_password_change'] = 'yes';
		$options['support_wp_admin_disable_password_change_notification'] = 'no';
		
		return $options;
	}
	
	function support_wp_multisite_action_settings_save()
    {
        if(isset($_REQUEST['page']) && $_REQUEST['page'] === 'support_wp_multisite')
        {
            if(isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
            {
				if(current_user_can('manage_network_options') && isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_multisite_save_mail'))
				{
					global $supportWpHelper;

					$support_wp_admin_email_address = isset($_POST['support_wp_admin_email_address']) ? sanitize_email($_POST['support_wp_admin_email_address']) : '';
					update_site_option('support_wp_admin_email_address', $support_wp_admin_email_address);

					$support_wp_admin_email_recovery_mode = isset($_POST['support_wp_admin_email_recovery_mode']) && $_POST['support_wp_admin_email_recovery_mode'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_recovery_mode', $support_wp_admin_email_recovery_mode);

					$support_wp_admin_email_recovery_mode_rate_limit = isset($_POST['support_wp_admin_email_recovery_mode_rate_limit']) ? sanitize_text_field($_POST['support_wp_admin_email_recovery_mode_rate_limit']) : '';
					update_site_option('support_wp_admin_email_recovery_mode_rate_limit', $support_wp_admin_email_recovery_mode_rate_limit);

					$support_wp_admin_email_plugin_deactivated_by_error = isset($_POST['support_wp_admin_email_plugin_deactivated_by_error']) && $_POST['support_wp_admin_email_plugin_deactivated_by_error'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_plugin_deactivated_by_error', $support_wp_admin_email_plugin_deactivated_by_error);
					
					$support_wp_admin_email_pause_emails = isset($_POST['support_wp_admin_email_pause_emails']) && $_POST['support_wp_admin_email_pause_emails'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_pause_emails', $support_wp_admin_email_pause_emails);

					$support_wp_admin_email_auto_plugin_theme_update = isset($_POST['support_wp_admin_email_auto_plugin_theme_update']) && $_POST['support_wp_admin_email_auto_plugin_theme_update'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_auto_plugin_theme_update', $support_wp_admin_email_auto_plugin_theme_update);

					$support_wp_admin_email_new_user_notification_email = isset($_POST['support_wp_admin_email_new_user_notification_email']) && $_POST['support_wp_admin_email_new_user_notification_email'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_new_user_notification_email', $support_wp_admin_email_new_user_notification_email);

					$support_wp_admin_email_user_password_change = isset($_POST['support_wp_admin_email_user_password_change']) && $_POST['support_wp_admin_email_user_password_change'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_email_user_password_change', $support_wp_admin_email_user_password_change);
					
					$support_wp_admin_disable_password_change_notification = isset($_POST['support_wp_admin_disable_password_change_notification']) && $_POST['support_wp_admin_disable_password_change_notification'] === 'yes' ? 'yes' : 'no';
					update_site_option('support_wp_admin_disable_password_change_notification', $support_wp_admin_disable_password_change_notification);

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
		$tabs['mail'] = esc_html__('Mail', 'support-wp');
		return $tabs;
	}
	
	function support_wp_settings_tab_mail()
	{
		global $supportWpHelper, $wpdb;
		
		$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
		$support_wp_admin_email_recovery_mode = get_site_option('support_wp_admin_email_recovery_mode');
		$support_wp_admin_email_recovery_mode_rate_limit = get_site_option('support_wp_admin_email_recovery_mode_rate_limit');
		$support_wp_admin_email_plugin_deactivated_by_error = get_site_option('support_wp_admin_email_plugin_deactivated_by_error');
		$support_wp_admin_email_pause_emails = get_site_option('support_wp_admin_email_pause_emails');
		$support_wp_admin_email_auto_plugin_theme_update = get_site_option('support_wp_admin_email_auto_plugin_theme_update');
		$support_wp_admin_email_new_user_notification_email = get_site_option('support_wp_admin_email_new_user_notification_email');
		$support_wp_admin_email_user_password_change = get_site_option('support_wp_admin_email_user_password_change');
		$support_wp_admin_disable_password_change_notification = get_site_option('support_wp_admin_disable_password_change_notification');

		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Mail', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_admin_email_address">'.esc_html__('Email recipient', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="email" id="support_wp_admin_email_address" name="support_wp_admin_email_address" value="'.esc_attr($support_wp_admin_email_address).'">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter a valid email address here to which the following notifications will be redirected or to which additional notifications will be sent.', 'support-wp').'</span></div>';
			echo '</div>';

			if(!is_multisite())
			{
				echo '<div class="support-wp-settings-section">';

					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Change administrator email address', 'support-wp').'</h3>';

					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_change_admin_email_address">'.esc_html__('Administrator Email Address', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							$supportWpHelper->modal_trigger_button(esc_html__('Change administrator email address', 'support-wp'), 'support_wp_mail_change_admin_email', 'support_wp_mail_change_admin_email');
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Changes the administrator email address in the database without confirmation.', 'support-wp').'</span></div>';
					echo '</div>';

				echo '</div>';
			}

			echo '<div class="support-wp-settings-section">';
			
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Forward emails', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_recovery_mode">'.esc_html__('If technical problems occur on the website (recovery mode)', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_recovery_mode" name="support_wp_admin_email_recovery_mode" value="yes" '.checked('yes', $support_wp_admin_email_recovery_mode, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Send the so-called "Recovery Mode" emails to the above address instead of the administrator email address.', 'support-wp').'</span></div>';
				echo '</div>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_recovery_mode_rate_limit">'.esc_html__('Time interval for sending new emails in recovery mode', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="number" id="support_wp_admin_email_recovery_mode_rate_limit" name="support_wp_admin_email_recovery_mode_rate_limit" value="'.esc_attr($support_wp_admin_email_recovery_mode_rate_limit).'">';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('The time interval in seconds between sending new emails in recovery mode. The WordPress default is 1 day. Our default is every 4 hours.', 'support-wp').'</span></div>';
				echo '</div>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_auto_plugin_theme_update">'.esc_html__('When automatic updates of plugins, themes, or core have been performed', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_auto_plugin_theme_update" name="support_wp_admin_email_auto_plugin_theme_update" value="yes" '.checked('yes', $support_wp_admin_email_auto_plugin_theme_update, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Email notifications informing you about updates to Core, plugins, or themes will be sent to the above address instead of the administrator email address.', 'support-wp').'</span></div>';
				echo '</div>';
			
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Additional emails', 'support-wp').'</h3>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_plugin_deactivated_by_error">'.esc_html__('If a plugin has been deactivated due to an error', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_plugin_deactivated_by_error" name="support_wp_admin_email_plugin_deactivated_by_error" value="yes" '.checked('yes', $support_wp_admin_email_plugin_deactivated_by_error, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Send an email to the above address if a plugin has been deactivated due to an error. This is detected in two ways: reactively when someone calls up the page "wp-admin/plugins.php," and proactively via an automatic file integrity check that runs every 6 hours.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_new_user_notification_email">'.esc_html__('When a user is assigned the role of administrator or super administrator', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_new_user_notification_email" name="support_wp_admin_email_new_user_notification_email" value="yes" '.checked('yes', $support_wp_admin_email_new_user_notification_email, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Send an email to the above address when a new administrator is registered or when a user is assigned the administrator role.', 'support-wp').'</span></div>';
				echo '</div>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_user_password_change">'.esc_html__('When the password is reset for a user with the role of administrator or super admin', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_user_password_change" name="support_wp_admin_email_user_password_change" value="yes" '.checked('yes', $support_wp_admin_email_user_password_change, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Send an email to the above address if the password is reset for a user with the "manage_options" capability via the dashboard or the "Forgot password" function.', 'support-wp').'</span></div>';
				echo '</div>';
				
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Disable emails', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_disable_password_change_notification">'.esc_html__('Disable email notification for "Password changed" to the administrator email address?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_disable_password_change_notification" name="support_wp_admin_disable_password_change_notification" value="yes" '.checked('yes', $support_wp_admin_disable_password_change_notification, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('The "Password changed" email is a notification from WordPress Core. It is sent to administrators when a WordPress user changes their password. The content of the email says something like "Password changed for user: XYZ." Info: The additional emails defined above will continue to be sent.', 'support-wp').'</span></div>';
				echo '</div>';

			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Pausing sent emails', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_email_pause_emails">'.esc_html__('Enable email pausing', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_email_pause_emails" name="support_wp_admin_email_pause_emails" value="yes" '.checked('yes', $support_wp_admin_email_pause_emails, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enables all rules for pausing emails. When enabled, emails containing information about new events from WP Defender will only be delivered weekly or at other intervals. If no new events are registered, this plugin will pause the delivery of email notifications from WP Defender.', 'support-wp').'</span></div>';
				echo '</div>';
				
				$sent_emails = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
					$wpdb->prefix.'support_wp_sent_emails'
				]));
				
				if($support_wp_admin_email_pause_emails === 'yes')
				{
					if(isset($sent_emails) && is_array($sent_emails) && count($sent_emails) > 0)
					{
						echo '<table class="widefat striped rounded">';
							echo '<thead>';
								echo '<tr>';
									echo '<th style="width:350px"><strong>'.esc_html__('Subject', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Pause', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Blocked emails', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Created', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Last updated', 'support-wp').'</strong></th>';
									echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
								echo '</tr>';
							echo '</thead>';
							echo '<tbody>';
								foreach($sent_emails as $sent_email)
								{
									echo '<tr>';
										echo '<td>'.esc_html($sent_email->subject).'</td>';
										echo '<td class="support-wp-nowrap">';
											$overdue_timestamp = strtotime($sent_email->time_created) + $sent_email->pause_in_seconds;
											$now_timestamp = time() + (get_option('gmt_offset') * 3600);
											echo '<span class="dashicons dashicons-'.(($now_timestamp < $overdue_timestamp) ? 'yes-alt' : 'marker').'"></span> '.(($now_timestamp < $overdue_timestamp) ? esc_html__('Pause active', 'support-wp') : esc_html__('Pause expired', 'support-wp'));
										echo '</td>';
										echo '<td>'.esc_html(SUPPORT_WP_HELPER::seconds_readable($sent_email->pause_in_seconds)).'</td>';
										echo '<td>'.esc_html($sent_email->number_of_paused_attempts).'</td>';
										echo '<td>'.esc_html(date_i18n('j. F Y - H:i', strtotime($sent_email->time_created))).'</td>';
										echo '<td>'.esc_html(date_i18n('j. F Y - H:i', strtotime($sent_email->time_updated))).'</td>';
										echo '<td>';
											echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
												echo '<a href="#" class="button button-secondary" data-toggle-email-details>'.esc_html__('Show details', 'support-wp').'</a>';
												$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_mail_delete_sent_email', 'support_wp_mail_delete_sent_email', 'button button-secondary', ['support_wp_sent_mail_id' => (string) $sent_email->id]);
											echo '</div>';
										echo '</td>';
									echo '</tr>';
									echo '<tr style="display:none;">';
										echo '<td colspan="7">';
											$url = wp_nonce_url(rtrim(get_rest_url(), '/').'/support-wp/v1/sent_email_message_body/'.esc_attr($sent_email->id), 'wp_rest', '_wpnonce');
											echo '<iframe src="'.esc_url($url).'" sandbox="" referrerpolicy="no-referrer" style="width:100%; height:400px"></iframe>';
										echo '</td>';
									echo '</tr>';
								}
							echo '</tbody>';
						echo '</table>';
					}
					else
					{
						echo '<p>'.esc_html__('No sent emails have been registered yet.', 'support-wp').'</p>';
					}
				}
			
			echo '</div>';
			
		echo '</div>';
	}

	function rest_api_init_sent_email_message_body()
	{
		register_rest_route('support-wp/v1', '/sent_email_message_body/(?P<id>\\d+)', [
			'methods' => 'GET',
			'callback' => [$this, 'sent_email_message_body_callback'],
			'permission_callback' => function () {
				return current_user_can('manage_options');
			},
		]);
	}
	
	function sent_email_message_body_callback($data)
	{
		global $wpdb;
		
		$id = $data['id'];
		
		$sent_email = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->prefix.'support_wp_sent_emails',
			$id
		]));
		
		header('Content-Type: text/html; charset=utf-8');
		header('Content-Security-Policy: sandbox; default-src \'none\'; img-src * data:; style-src \'unsafe-inline\' *; font-src * data:');
		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: no-referrer');
		
		if($sent_email)
		{
			// WordPress.Security.EscapeOutput.OutputNotEscaped	: Intentionally not sanitized, as the content of the e-mail should be output exactly as it was
			echo $sent_email->message;
		}
		
		exit();
	}
	
	/* ============================================================
	 * Ajax modals (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_mail_delete_sent_email()
	{
		global $supportWpHelper, $wpdb;
		$supportWpHelper->modal_guard('support_wp_mail_delete_sent_email', true);

		$support_wp_sent_mail_id = isset($_REQUEST['support_wp_sent_mail_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_sent_mail_id'])) : '';

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->delete($wpdb->prefix.'support_wp_sent_emails', [
				'id' => $support_wp_sent_mail_id
			]);

			echo '<h2>'.esc_html__('Delete', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The entry for pausing the email with ID #%s has been deleted.', 'support-wp'), esc_attr($support_wp_sent_mail_id)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-mail');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the entry #%s?', 'support-wp'), esc_attr($support_wp_sent_mail_id)).'</h2>';
		$supportWpHelper->modal_form_open('support_wp_mail_delete_sent_email', 'support_wp_mail_delete_sent_email', [
			'support_wp_sent_mail_id' => $support_wp_sent_mail_id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_mail_change_admin_email()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_mail_change_admin_email', true);

		if(is_multisite())
		{
			$supportWpHelper->modal_die('<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This action is not available on multisite.', 'support-wp').'</div>');
		}

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			echo '<h2>'.esc_html__('Change administrator email address', 'support-wp').'</h2>';

			$new_email = isset($_REQUEST['support_wp_admin_email']) ? sanitize_email(wp_unslash($_REQUEST['support_wp_admin_email'])) : '';
			if(is_email($new_email))
			{
				// Suppress the "your admin-email has changed" notification mail to the old address for this request
				add_filter('send_site_admin_email_change_email', '__return_false');

				// change the email directly
				update_option('admin_email', $new_email);

				// Remove pending change and hash
				delete_option('new_admin_email');
				delete_option('adminhash');

				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Admin email has been successfully updated to %s.', 'support-wp'), esc_attr($new_email)).'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Please enter a valid email address.', 'support-wp').'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-mail');
		}

		$admin_email = get_option('admin_email');

		echo '<h2>'.esc_html__('Change administrator email address', 'support-wp').'</h2>';

		$supportWpHelper->modal_form_open('support_wp_mail_change_admin_email', 'support_wp_mail_change_admin_email');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_admin_email">'.esc_html__('New admin email address', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="email" id="support_wp_admin_email" name="support_wp_admin_email" value="'.esc_attr($admin_email).'" class="regular-text" required>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter the new email address for the administrator here.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Change email', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function recovery_mode_email_change($email)
	{
		$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
		$support_wp_admin_email_recovery_mode = get_site_option('support_wp_admin_email_recovery_mode');
		if($support_wp_admin_email_recovery_mode === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
		{
			$email['to'] = $support_wp_admin_email_address;
		}
		
		return $email;
	}
	
	function recovery_mode_email_rate_limit_change()
	{
		return get_site_option('support_wp_admin_email_recovery_mode_rate_limit');
	}
	
	function filter_validate_active_plugins_notice($message, $args)
	{
		$matches = '';
		$pattern = str_replace(['%1$s','%2$s'], ['([^ ]+)', '([^ ]+)'], esc_html__('The plugin %1$s has been deactivated due to an error: %2$s', 'support-wp'));
		if(preg_match('/'.$pattern.'/', $message, $matches))
		{
			$support_wp_admin_email_plugin_deactivated_by_error = get_site_option('support_wp_admin_email_plugin_deactivated_by_error');
			if($support_wp_admin_email_plugin_deactivated_by_error === 'yes')
			{
				$plugin_name = wp_strip_all_tags($matches[1]);
				$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
				if(filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
				{
					$site_url = get_bloginfo('wpurl');
					
					$subject = sprintf(esc_html__('Plugin %1$s disabled on %2$s', 'support-wp'),
						$plugin_name,
						$site_url
					);
					
					$content_html = '<h1>'.$subject.'</h1>';
					$content_html .= '<p>'.sprintf(esc_html__('The plugin %2$s has been disabled on the website %1$s due to an error.', 'support-wp'),
						'<a href="'.esc_url($site_url).'">'.esc_html($site_url).'</a>',
						$plugin_name
					).'</p>';
					$content_html .= wp_strip_all_tags($message);
					
					wp_mail($support_wp_admin_email_address, $subject, $content_html, [
						'Content-Type: text/html; charset=UTF-8'
					]);
				}
			}
		}
	}
	
	function plugin_deactivated_by_integrity_check_notice($plugin_file, $error)
	{
		$support_wp_admin_email_plugin_deactivated_by_error = get_site_option('support_wp_admin_email_plugin_deactivated_by_error');
		if($support_wp_admin_email_plugin_deactivated_by_error === 'yes')
		{
			$plugin_name = wp_strip_all_tags($plugin_file);
			$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
			if(filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
			{
				$site_url = get_bloginfo('wpurl');

				$subject = sprintf(esc_html__('Plugin %1$s disabled on %2$s', 'support-wp'),
					$plugin_name,
					$site_url
				);

				$content_html = '<h1>'.$subject.'</h1>';
				$content_html .= '<p>'.sprintf(esc_html__('The plugin %2$s has been disabled on the website %1$s. Our automatic file integrity check, which runs every 6 hours, found that its folder or main plugin file is missing or unreadable – typically the result of a plugin update that did not complete correctly.', 'support-wp'),
					'<a href="'.esc_url($site_url).'">'.esc_html($site_url).'</a>',
					$plugin_name
				).'</p>';
				$content_html .= '<p>'.esc_html($error->get_error_message()).'</p>';

				wp_mail($support_wp_admin_email_address, $subject, $content_html, [
					'Content-Type: text/html; charset=UTF-8'
				]);
			}
		}
	}

	function auto_core_and_plugin_theme_update_email_change($email)
	{
		$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
		$support_wp_admin_email_recovery_mode = get_site_option('support_wp_admin_email_recovery_mode');
		if($support_wp_admin_email_recovery_mode === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
		{
			$email['to'] = $support_wp_admin_email_address;
		}
		
		return $email;
	}
	
	function notify_admin_on_update_user_role($user_id, $new_role)
	{
		if($new_role === 'administrator')
		{
			$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
			$support_wp_admin_email_new_user_notification_email = get_site_option('support_wp_admin_email_new_user_notification_email');
			if($support_wp_admin_email_new_user_notification_email === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
				{
				$site_url = get_bloginfo('wpurl');
				$user_info = get_userdata($user_id);
				
				$subject = sprintf(esc_html__('Administrator %1$s on %2$s', 'support-wp'),
					$user_info->display_name,
					$site_url
				);
				
				$user_name_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->display_name).'</a>';
				$user_email_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->user_email).'</a>';
				$content_html = '<h1>'.$subject.'</h1>';
				$content_html .= '<p>'.sprintf(esc_html__('On the website %1$s, the user %2$s (%3$s) was assigned the role of administrator.', 'support-wp'),
					'<a href="'.esc_url($site_url).'">'.esc_url($site_url).'</a>',
					$user_name_link, $user_email_link
				).'</p>';
				
				wp_mail($support_wp_admin_email_address, $subject, $content_html, [
					'Content-Type: text/html; charset=UTF-8'
				]);
			}
		}
	}
	
	function profile_update_super_admin($user_id, $oldUserData, $newUserData)
	{
		if(isset($_POST['super_admin']) && $_POST['super_admin'] === 'on')
		{
			$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
			$support_wp_admin_email_new_user_notification_email = get_site_option('support_wp_admin_email_new_user_notification_email');
			if($support_wp_admin_email_new_user_notification_email === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
			{
				$site_url = get_bloginfo('wpurl');
				$user_info = get_userdata($user_id);

				$subject = sprintf(esc_html__('Super admin %1$s on %2$s', 'support-wp'),
					$user_info->display_name, $site_url
				);
				
                $user_name_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->display_name).'</a>';
				$user_email_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->user_email).'</a>';
				$content_html = '<h1>'.$subject.'</h1>';
				$content_html .= '<p>'.sprintf(esc_html__('On the website %1$s, the user %2$s (%3$s) has been assigned the role of super administrator.', 'support-wp'),
					'<a href="'.esc_url($site_url).'">'.esc_url($site_url).'</a>',
                    $user_name_link, $user_email_link
				).'</p>';

				wp_mail($support_wp_admin_email_address, $subject, $content_html.'</pre>', [
					'Content-Type: text/html; charset=UTF-8'
				]);
			}
		}
	}
	
	function profile_update_password_change($user_id, $oldUserData, $newUserData)
	{
		if(isset($_POST['pass1']) && $_POST['pass1'] !== '')
		{
			if(user_can($user_id, 'manage_options'))
			{
				$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
				$support_wp_admin_email_user_password_change = get_site_option('support_wp_admin_email_user_password_change');
				if($support_wp_admin_email_user_password_change === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
				{
					$site_url = get_bloginfo('wpurl');
					$user_info = get_userdata($user_id);

					$subject = sprintf(esc_html__('Password changed for %1$s to %2$s', 'support-wp'),
						$user_info->display_name,
						$site_url
					);

                    $user_name_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->display_name).'</a>';
				    $user_email_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->user_email).'</a>';
					$content_html = '<h1>'.$subject.'</h1>';
					$content_html .= '<p>'.sprintf(esc_html__('The password for user %2$s (%3$s) with the role Administrator or Super Admin was changed on the website %1$s.', 'support-wp'),
						'<a href="'.esc_url($site_url).'">'.esc_url($site_url).'</a>',
                        $user_name_link, $user_email_link
					).'</p>';

					wp_mail($support_wp_admin_email_address, $subject, $content_html, [
						'Content-Type: text/html; charset=UTF-8'
					]);
				}
			}
		}
	}
	
	function password_reset_update_password_change($email, $user_info, $blogname)
	{
		// does not affect if option to disable password change emails is checked
		if(user_can($user_info->ID, 'manage_options'))
		{
			$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
			$support_wp_admin_email_user_password_change = get_site_option('support_wp_admin_email_user_password_change');
			if($support_wp_admin_email_user_password_change === 'yes' && filter_var($support_wp_admin_email_address, FILTER_VALIDATE_EMAIL))
			{
				$site_url = get_bloginfo('wpurl');
				$subject = sprintf(esc_html__('Password changed for %1$s to %2$s', 'support-wp'),
					$user_info->display_name,
					$site_url
				);
				
                $user_name_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->display_name).'</a>';
				$user_email_link = '<a href="'.esc_url(admin_url().'tools.php?user-edit.php?user_id='.$user_info->ID).'">'.esc_html($user_info->user_email).'</a>';
				$content_html = '<h1>'.$subject.'</h1>';
				$content_html .= '<p>'.sprintf(esc_html__('The password for user %2$s (%3$s) with the role Administrator or Super Admin was changed on the website %1$s.', 'support-wp'),
					'<a href="'.esc_url($site_url).'">'.esc_url($site_url).'</a>',
					$user_name_link, $user_email_link
				).'</p>';

				wp_mail($support_wp_admin_email_address, $subject, $content_html, [
					'Content-Type: text/html; charset=UTF-8'
				]);
			}
		}
		
		// if disable password change emails is checked
		$support_wp_admin_disable_password_change_notification = get_site_option('support_wp_admin_disable_password_change_notification');
		if(isset($support_wp_admin_disable_password_change_notification) && $support_wp_admin_disable_password_change_notification === 'yes')
		{
			$email['to'] = ''; //empty the TO: part, will fail to send
		}
		
		return $email;
	}
	
	function capture_sent_emails($result, $args)
	{
		$support_wp_admin_email_pause_emails = get_site_option('support_wp_admin_email_pause_emails');
		if($support_wp_admin_email_pause_emails === 'yes')
		{
			global $wpdb;

			// Capture if one of the following rules applies
			// if the title is the same, the rules with additional message_pattern should be first in the array
			$patterns = [
				'wp-defender-1' => [
					'pattern_title' => 'Malware Scan of %s is complete. %s issue(s) found.',
					'message_pattern' => 'check_for_wordpress_vulnerability',
					'pause_in_seconds' => 60*24*60*60,
					'equal_message' => 'yes',
				],
				'wp-defender-2' => [
					'pattern_title' => 'Malware Scan of %s is complete. %s issue(s) found.',
					'pause_in_seconds' => 7*24*60*60,
					'equal_message' => 'yes'
				]
			];

			// pause only once, even if multiple patterns match
			$paused = false;
			
			// Iterate all patterns
			foreach($patterns as $key => $data)
			{
				// pause only once, even if multiple patterns match
				if($paused === true) { break; }
				
				// Escape special characters in the pattern
				$escapedPattern = preg_quote($data['pattern_title'], '/');

				// Replace %s with actual values
				$regex = str_replace('%s', '(.*?)', $escapedPattern);

				// Check if the subject matches the pattern_title
				$pattern_title_exists = false;
				if(preg_match("/$regex/", $args['subject'], $matches))
				{
					$pattern_title_exists = true;
				}
				
				$message_pattern_exists = false;
				if(isset($data['message_pattern']))
				{
					if($data['message_pattern'] === 'check_for_wordpress_vulnerability')
					{
						if(class_exists('DOMDocument'))
						{
							$dom = new DOMDocument;
							libxml_use_internal_errors(true); // Suppress libxml errors
							$dom->loadHTML($args['message']); // Load the HTML content
							libxml_clear_errors(); // Clear any errors that were collected

							$xpath = new DOMXPath($dom);
							$rows = $xpath->query('//table[@class="reports-list"]/tbody/tr');

							if(count($rows) === 1)
							{
								foreach($rows as $row)
								{
									$cells = $xpath->query('td', $row);
									$containsWordPressCore = false;
									$containsVulnerabilityFound = false;

									foreach($cells as $cell)
									{
										if(strpos($cell->textContent, 'WordPress Core') !== false)
										{
											$containsWordPressCore = true;
										}
										if(preg_match('/Vulnerability found in \d+\.\d+(\.\d+)?/', $cell->textContent))
										{
											$containsVulnerabilityFound = true;
										}
									}

									if($containsWordPressCore && $containsVulnerabilityFound)
									{
										$message_pattern_exists = true;
									}
								}
							}
						}
					}
				}

				// check for pause by pattern array rules
				$do_pause = false;
				if(!isset($data['message_pattern']) && $pattern_title_exists === true) { $do_pause = true; }
				if(isset($data['message_pattern']) && $pattern_title_exists === true && $message_pattern_exists === true) { $do_pause = true; }

				if($do_pause === true)
				{
					// the custom table
					$table_name = $wpdb->prefix.'support_wp_sent_emails';

					// Delete obsolete entries
					$adjusted_timestamp = (time() - $data['pause_in_seconds']) + (get_option('gmt_offset') * 3600);
					$wpdb->query($wpdb->prepare(
						"DELETE FROM %i WHERE subject=%s AND time_created < %s",
						$table_name,
						$args['subject'],
						gmdate('Y-m-d H:i:s', $adjusted_timestamp)
					));

					// Get existing entry
					$exists = false;
					if($data['equal_message'] === 'yes')
					{
						$exists = $wpdb->get_row($wpdb->prepare(
							"SELECT * FROM %i WHERE subject = %s AND message = %s",
							$table_name,
							$args['subject'],
							$args['message'],
						));
					}
					else
					{
						$exists = $wpdb->get_row($wpdb->prepare(
							"SELECT * FROM %i WHERE subject = %s",
							$table_name,
							$args['subject']
						));
					}
					
					if(!$exists)
					{
						// Insert new entry if not already exists
						$wpdb->insert($table_name, [
							'subject' => $args['subject'],
							'message' => $args['message'],
							'pause_in_seconds' => $data['pause_in_seconds'],
							'number_of_paused_attempts' => '0',
							'time_created' => current_time('mysql'),
							'time_updated' => current_time('mysql'),
						]);
					}
					else
					{
						// Update existing entry
						$wpdb->update($table_name, [
							'number_of_paused_attempts' => $exists->number_of_paused_attempts + 1,
							'time_updated' => current_time('mysql'),
						],
						[
							'id' => $exists->id
						]);
						
						// set to false to do not send the email
						$result = false;
					}
					
					// pause only once, even if multiple patterns match
					$paused = true;
				}
			}
		}
		
		return $result;
	}
	
	function support_wp_activate_on_create_blog($blog_id)
	{
		if(is_plugin_active_for_network('support-wp/support-wp.php'))
		{
			switch_to_blog($blog_id);
			$this->create_tables();
			restore_current_blog();
		}
	}
	
	function support_wp_uninstall_on_delete_blog($tables)
	{
		global $wpdb;
		
		$tables[] = $wpdb->prefix.'support_wp_sent_emails';
		
		return $tables;
	}
	
	function support_wp_activate($network_wide)
	{
		global $wpdb;
		
		if(is_multisite() && $network_wide)
		{
			$blog_ids = $wpdb->get_col($wpdb->prepare("SELECT blog_id FROM %i", [
				$wpdb->blogs
			]));
			
			foreach($blog_ids as $blog_id)
			{
				switch_to_blog($blog_id);
				$this->create_tables();
				restore_current_blog();
			}
		}
		else
		{
			$this->create_tables();
		}	
	}
	
	function create_tables()
	{
		global $wpdb;
		
		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';
		
		$table_name = $wpdb->prefix.'support_wp_sent_emails';
		$charset_collate = $wpdb->get_charset_collate();
		
		$sql = "CREATE TABLE `$table_name` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`subject` text NOT NULL,
			`message` text NOT NULL,
			`pause_in_seconds` varchar(254) NOT NULL,
			`number_of_paused_attempts` varchar(254) NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate;";
		
		dbDelta($sql);
	}
	
	function support_wp_uninstall()
	{
		global $wpdb;
		
		if(is_multisite())
		{
			$blog_ids = $wpdb->get_col($wpdb->prepare("SELECT blog_id FROM %i", [
				$wpdb->blogs
			]));
			
			foreach($blog_ids as $blog_id)
			{
				switch_to_blog($blog_id);
				$this->delete_tables();
				restore_current_blog();
			}
		}
		else
		{
			$this->delete_tables();
		}
	}
	
	function delete_tables()
	{
		global $wpdb;
		
		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->prefix.'support_wp_sent_emails'
		]));
	}
}
<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_CRONJOB
{
	const WPSUPRA_CRON_OPTION = 'support_wp_wpsupra_cron';
	const DISABLE_WP_CRON_LINE = 'define( \'DISABLE_WP_CRON\', true ); // Added by PR24';

	private string $url = '';
	private string $tab = '';
	
	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		$this->tab = '#_support-wp-tab-cronjob';
		if(is_multisite())
		{
			$this->url = admin_url().'network/admin.php?page=support_wp_multisite';
		}
		
		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 6);
			add_action('support_wp_multisite_settings_tab_cronjob', [$this, 'support_wp_settings_tab_cronjob'], 1);
		}
		else
		{
			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 7);
			add_action('support_wp_settings_tab_cronjob', [$this, 'support_wp_settings_tab_cronjob'], 1);
		}

		// edit / delete cron event and the DISABLE_WP_CRON toggle run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_cronjob_edit_hook', [$this, 'wp_ajax_support_wp_cronjob_edit_hook']);
		add_action('wp_ajax_support_wp_cronjob_delete_hook', [$this, 'wp_ajax_support_wp_cronjob_delete_hook']);
		add_action('wp_ajax_support_wp_cronjob_bulk_delete_hooks', [$this, 'wp_ajax_support_wp_cronjob_bulk_delete_hooks']);
		add_action('wp_ajax_support_wp_cronjob_update_wp_config', [$this, 'wp_ajax_support_wp_cronjob_update_wp_config']);
		
		// the actions fired by cron
		add_action('support_wp_cron_monitor_execution', [$this, 'support_wp_cron_monitor_execution']);
		
		// hint to topbar
		add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);
		
		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);

		add_filter('support_wp_deprecated_options', [$this, 'support_wp_deprecated_options']);
	}

	// Cron-Job.org is no longer used (replaced by the WP Supra cron)
	function support_wp_deprecated_options($options)
	{
		foreach(['id', 'url', 'token', 'last_action_at'] as $key)
		{
			$options[] = 'support_wp_cronjoborg_'.$key;
		}

		return $options;
	}

	function support_wp_tabs($tabs)
	{
		$tabs['cronjob'] = esc_html__('Cron-Job', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_cronjob()
	{
		global $wp_filter, $supportWpHelper;
		
		$cron_path = rtrim(ABSPATH, '/').'/wp-cron.php';
		$cron_log_path = rtrim(ABSPATH, '/').'/wp-content/cron.log';
		
		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Cron-Job', 'support-wp').'</h2>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Server-side cron job', 'support-wp').'</h3>';
								
				$wpsupra_cron = self::get_wpsupra_cron();

				if($wpsupra_cron['enabled'])
				{
					if(self::is_disable_wp_cron_set() || is_multisite())
					{
						echo '<div class="support-wp-notice support-wp-notice-success">';
							echo sprintf(esc_html__('WP Supra runs the cron job every %1$s minutes by calling %2$s. It is switched on and off in the WP Supra panel.', 'support-wp'),
								esc_html((string) $wpsupra_cron['interval']),
								'<code>wp-cron.php</code>',
							);
						echo '</div>';
					}
					else
					{
						echo '<div class="support-wp-notice support-wp-notice-warning">';
							echo sprintf(esc_html__('WP Supra runs the cron job every %1$s minutes, but %2$s could not be set in wp-config.php. Add the following line to wp-config.php, or replace the existing definition of %3$s:', 'support-wp'),
								esc_html((string) $wpsupra_cron['interval']),
								'<code>DISABLE_WP_CRON</code>',
								'<code>DISABLE_WP_CRON</code>',
							);
							echo '<code style="display:block;margin-top:6px;white-space:pre-wrap;word-break:break-all;user-select:all;">'.esc_html(self::DISABLE_WP_CRON_LINE).'</code>';
						echo '</div>';
					}
				}
				elseif(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true)
				{
					echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('The WordPress cron job is currently disabled. To ensure scheduled tasks continue to run, you need to set up either a server-side cron job or the WP Supra cron.', 'support-wp').'</div>';
				}
				else
				{
					if(is_multisite())
					{
						echo '<div class="support-wp-notice support-wp-notice-error">';
							echo sprintf(esc_html__('It is not recommended to enable the %s constant in a multisite environment. If it is enabled, you must ensure that the cron job is executed for all sites in the network. A special shell script can be used for this purpose to coordinate the cron jobs across the entire network.', 'support-wp'),
								'<code>'.esc_html('define( \'DISABLE_WP_CRON\', true ); // Added by PR24').'</code>',
							);
						echo '</div>';
					}
					else
					{
						echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Website performance can be improved by a cron job that runs independently of page views. Switch on the WP Supra cron in the WP Supra panel, or set up a server-side cron job, so that scheduled tasks are executed reliably.', 'support-wp').'</div>';
					}
				}
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Constant', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Action', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('DISABLE_WP_CRON', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.((defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true) ? 'yes-alt' : 'marker').'"></span> '.((defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true) ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>';
								echo sprintf(esc_html__('The WordPress cron job should be replaced by a server-side cron job. Disable the cron job built into WordPress by adding the constant %1$s in the file %2$s and create a server-side cron job such as: %3$s. The server-side cron job should be executed at least every 5 minutes.', 'support-wp'),
									'<code>'.esc_html('define( \'DISABLE_WP_CRON\', true ); // Added by PR24').'</code>',
									'<code>'.esc_html('wp-config.php').'</code>',
									'<code>'.esc_html('php -q '.$cron_path.' >> '.$cron_log_path.' 2>&1').'</code>',
								);
							echo '</td>';
							echo '<td>';
								if(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true) {
									$supportWpHelper->modal_trigger_button(esc_html__('Disable', 'support-wp'), 'support_wp_cronjob_update_wp_config', 'support_wp_cronjob_update_wp_config', 'button button-secondary', ['constant' => 'DISABLE_WP_CRON', 'value' => 'false']);
								} else {
									$supportWpHelper->modal_trigger_button(esc_html__('Enable', 'support-wp'), 'support_wp_cronjob_update_wp_config', 'support_wp_cronjob_update_wp_config', 'button button-secondary', ['constant' => 'DISABLE_WP_CRON', 'value' => 'true']);
								}
							echo '</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Registered tasks', 'support-wp').'</h3>';
				
				echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('Tasks scheduled to run at specific times can be delayed by the server-side cron job if it is not executed at the same frequency. As a result, scheduled tasks may become overdue and be executed late.', 'support-wp').'</div>';
				
				$cron_options = get_option('cron');
				if(isset($cron_options) && is_array($cron_options) && count($cron_options) > 0)
				{
					$gmt_offset = get_option('gmt_offset');
					$gmt_offset_seconds = $gmt_offset*3600;

					echo '<div class="support-wp-settings-buttons">';
						$supportWpHelper->modal_bulk_trigger_button(esc_html__('Delete selected', 'support-wp'), 'support_wp_cronjob_bulk_delete_hooks', 'support_wp_cronjob_bulk_delete_hooks', '#support-wp-cronjob-tasks-table', 'support_wp_schedule_hooks');
					echo '</div>';

					echo '<table class="widefat striped rounded" id="support-wp-cronjob-tasks-table">';
						echo '<thead>';
							echo '<tr>';
								echo '<th style="width:32px"><input type="checkbox" data-support-wp-bulk-select-all="#support-wp-cronjob-tasks-table"></th>';
								echo '<th style="width:350px"><strong>'.esc_html__('Task', 'support-wp').'</strong></th>';
								echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Callback', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Schedule', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Repetition', 'support-wp').'</strong></th>';
								echo '<th><strong>'.sprintf(esc_html__('Next run (UTC+%s)', 'support-wp'), esc_attr($gmt_offset)).'</strong></th>';
								echo '<th><strong>'.esc_html__('Action', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							foreach($cron_options as $timestamp => $cron_events)
							{
								if(is_array($cron_events))
								{
									foreach($cron_events as $hook => $events)
									{
										echo '<tr>';
											echo '<td><input type="checkbox" data-support-wp-bulk-checkbox value="'.esc_attr($hook).'"></td>';
											echo '<td>'.esc_html($hook).'</td>';
											echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(($timestamp < time()) ? 'marker' : 'yes-alt').'"></span> '.($timestamp < time() ? esc_html__('Overdue', 'support-wp') : esc_html__('Planned', 'support-wp')).'</td>';
											echo '<td>';					
												if(isset($wp_filter[$hook]))
												{
													$actions = [];
													foreach($wp_filter[$hook] as $priority => $callbacks)
													{
														foreach($callbacks as $callback)
														{
															$actions[] = [
																'priority' => $priority,
																'callback' => $supportWpHelper->populate_callback($callback),
															];
														}
													}

													if(isset($actions) && is_array($actions) && count($actions) > 0)
													{
														foreach($actions as $action)
														{
															echo esc_html($action['callback']['name']).'<br>';
														}
													}
												}
												else
												{
													echo '<span class="dashicons dashicons-marker"></span> '.esc_html__('No callback (orphaned)', 'support-wp');
												}
											echo '</td>';
											echo '<td>';
												foreach($events as $schedule)
												{
													if(isset($schedule['interval']))
													{
														$table_size_formatted_class = 'support-wp-tag';
														if($schedule['interval'] < 60)
														{
															$table_size_formatted_class = 'support-wp-tag support-wp-tag-red';
														}
														else if($schedule['interval'] < 3600)
														{
															$table_size_formatted_class = 'support-wp-tag support-wp-tag-orange';
														}

														echo '<span class="'.esc_attr($table_size_formatted_class).'">'.esc_html($supportWpHelper->interval($schedule['interval'])).'</span>';
													}
													else
													{
														echo '<span class="support-wp-tag">'.esc_html__('One-time', 'support-wp').'</span>';
													}
												}
											echo '</td>';
											echo '<td>';
												foreach($events as $schedule)
												{
													if(isset($schedule['schedule']))
													{
														echo esc_html($schedule['schedule']);
													}
												}
											echo '</td>';
											echo '<td>'.esc_html(date_i18n('d.m.Y - H:i', ($timestamp + $gmt_offset_seconds))).'</td>';
											echo '<td>';
												echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
													$supportWpHelper->modal_trigger_button(esc_html__('Edit', 'support-wp'), 'support_wp_cronjob_edit_hook', 'support_wp_cronjob_edit_hook', 'button button-secondary', ['support_wp_schedule_hook' => (string) $hook]);
													$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_cronjob_delete_hook', 'support_wp_cronjob_delete_hook', 'button button-secondary', ['support_wp_schedule_hook' => (string) $hook]);
												echo '</div>';
											echo '</td>';
										echo '</tr>';
									}
								}
							}
						echo '</tbody>';
					echo '</table>';
				}
				
			echo '</div>';
			
		echo '</div>';
	}

	/* ============================================================
	 * Edit / delete cron event + DISABLE_WP_CRON toggle – ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	private function tab_refresh_selector()
	{
		return str_replace('#_', '#', $this->tab);
	}

	function wp_ajax_support_wp_cronjob_edit_hook()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cronjob_edit_hook', true);

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_cronjob_edit_hook();
			$supportWpHelper->modal_finish(ob_get_clean(), $this->tab_refresh_selector());
		}

		$this->render_cronjob_edit_hook_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_cronjob_delete_hook()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cronjob_delete_hook', true);

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_cronjob_delete_hook();
			$supportWpHelper->modal_finish(ob_get_clean(), $this->tab_refresh_selector());
		}

		$this->render_cronjob_delete_hook_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_cronjob_bulk_delete_hooks()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cronjob_bulk_delete_hooks', true);

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_cronjob_bulk_delete_hooks();
			$supportWpHelper->modal_finish(ob_get_clean(), $this->tab_refresh_selector());
		}

		$this->render_cronjob_bulk_delete_hooks_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_cronjob_update_wp_config()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cronjob_update_wp_config', true);

		$constant = isset($_REQUEST['constant']) ? sanitize_text_field(wp_unslash($_REQUEST['constant'])) : '';
		$value = isset($_REQUEST['value']) ? sanitize_text_field(wp_unslash($_REQUEST['value'])) : '';

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$status = $supportWpHelper->put_into_wp_config($constant, $value);

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant
			sleep(3);

			echo '<h2>'.esc_html__('DISABLE_WP_CRON', 'support-wp').'</h2>';
			if($status === 'success')
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The wp-config.php file has been updated.', 'support-wp').'</div>';
			}
			else
			{
				echo $supportWpHelper->wp_config_error_notice();
			}
			$supportWpHelper->modal_finish(ob_get_clean(), $this->tab_refresh_selector());
		}

		echo '<h2>'.esc_html__('DISABLE_WP_CRON', 'support-wp').'</h2>';
		echo '<p>'.sprintf(esc_html__('This sets the constant %1$s to %2$s in %3$s.', 'support-wp'), '<code>'.esc_html($constant).'</code>', '<code>'.esc_html($value).'</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_cronjob_update_wp_config', 'support_wp_cronjob_update_wp_config', [
			'constant' => $constant,
			'value' => $value,
		]);
		$supportWpHelper->modal_form_buttons(($value === 'true') ? esc_html__('Enable', 'support-wp') : esc_html__('Disable', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function render_cronjob_edit_hook_form()
	{
		global $supportWpHelper;

		$support_wp_schedule_hook = isset($_REQUEST['support_wp_schedule_hook']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_schedule_hook'])) : '';

		$crons = $this->get_crons();
		if(!array_key_exists($support_wp_schedule_hook, $crons))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The event does not exist.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Edit event "%s"', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</h2>';
		if($crons[$support_wp_schedule_hook]['count'] > 1)
		{
			echo '<p class="support-wp-description">';
				echo sprintf(esc_html__('There are %1$s events of type "%2$s." It is not possible to update events with the same name individually. If you continue, all events with the same name will be deleted and a single new event will be created.', 'support-wp'),
					esc_attr($crons[$support_wp_schedule_hook]['count']),
					esc_attr($support_wp_schedule_hook)
				);
			echo '</p>';
		}

		$supportWpHelper->modal_form_open('support_wp_cronjob_edit_hook', 'support_wp_cronjob_edit_hook', [
			'support_wp_schedule_hook' => $support_wp_schedule_hook,
		]);

			$schedules = wp_get_schedules();
			if(isset($schedules) && is_array($schedules) && count($schedules) > 0)
			{
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_cronjob_schedule">'.esc_html__('Repetition', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<select id="support_wp_cronjob_schedule" name="support_wp_cronjob_schedule">';
							foreach($schedules as $schedule_name => $schedule_data)
							{
								echo '<option value="'.esc_attr($schedule_name).'" '.selected($crons[$support_wp_schedule_hook]['schedule'], $schedule_name, false).'>'.esc_html($schedule_name.' ('.$schedule_data['display'].')').'</option>';
							}
						echo '</select>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"></div>';
				echo '</div>';
			}

		$supportWpHelper->modal_form_buttons(esc_html__('Edit', 'support-wp'));
	}

	private function process_cronjob_edit_hook()
	{
		global $supportWpHelper;

		$support_wp_schedule_hook = isset($_REQUEST['support_wp_schedule_hook']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_schedule_hook'])) : '';
		$support_wp_cronjob_schedule = isset($_REQUEST['support_wp_cronjob_schedule']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_cronjob_schedule'])) : '';

		$crons = $this->get_crons();

		echo '<h2>'.sprintf(esc_html__('Edit event "%s"', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</h2>';

		if(!array_key_exists($support_wp_schedule_hook, $crons))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The event does not exist.', 'support-wp').'</div>';
			return;
		}

		// reschedule the event
		if(wp_next_scheduled($support_wp_schedule_hook))
		{
			if($crons[$support_wp_schedule_hook]['count'] > 1)
			{
				// remove multiple existing events
				wp_clear_scheduled_hook($support_wp_schedule_hook);

				// schedule a single new event
				wp_schedule_event(time(), $support_wp_cronjob_schedule, $support_wp_schedule_hook);
			}
			else
			{
				// reschedule the single existing event
				wp_reschedule_event(time(), $support_wp_cronjob_schedule, $support_wp_schedule_hook);
			}
		}

		echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The event "%s" has been updated.', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</div>';

	}

	private function render_cronjob_delete_hook_form()
	{
		global $supportWpHelper;

		$support_wp_schedule_hook = isset($_REQUEST['support_wp_schedule_hook']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_schedule_hook'])) : '';

		$crons = $this->get_crons();
		if(!array_key_exists($support_wp_schedule_hook, $crons))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The event does not exist.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the event "%s"?', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</h2>';
		if($crons[$support_wp_schedule_hook]['count'] > 1)
		{
			echo '<p class="support-wp-description">';
				echo sprintf(esc_html__('All %1$s events of type "%2$s" will be deleted! To reduce to 1 event instead of deleting all of them, you can perform the "Edit" action.', 'support-wp'),
					esc_attr($crons[$support_wp_schedule_hook]['count']),
					esc_attr($support_wp_schedule_hook)
				);
			echo '</p>';
		}

		$supportWpHelper->modal_form_open('support_wp_cronjob_delete_hook', 'support_wp_cronjob_delete_hook', [
			'support_wp_schedule_hook' => $support_wp_schedule_hook,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));
	}

	private function process_cronjob_delete_hook()
	{
		global $supportWpHelper;

		$support_wp_schedule_hook = isset($_REQUEST['support_wp_schedule_hook']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_schedule_hook'])) : '';

		$crons = $this->get_crons();

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the event "%s"?', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</h2>';

		if(!array_key_exists($support_wp_schedule_hook, $crons))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The event does not exist.', 'support-wp').'</div>';
			return;
		}

		// remove all events of the hook, including those scheduled with arguments
		// (wp_next_scheduled/wp_clear_scheduled_hook without args only find the ones without)
		wp_unschedule_hook($support_wp_schedule_hook);

		echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The event "%s" has been deleted.', 'support-wp'), esc_attr($support_wp_schedule_hook)).'</div>';

	}

	private function render_cronjob_bulk_delete_hooks_form()
	{
		global $supportWpHelper;

		$crons = $this->get_crons();
		$support_wp_schedule_hooks = array_values(array_intersect($supportWpHelper->modal_bulk_request_values('support_wp_schedule_hooks'), array_keys($crons)));

		if(empty($support_wp_schedule_hooks))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('No tasks were selected.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete %s selected tasks?', 'support-wp'), count($support_wp_schedule_hooks)).'</h2>';
		echo '<ul class="support-wp-description">';
			foreach($support_wp_schedule_hooks as $support_wp_schedule_hook)
			{
				echo '<li>'.esc_html($support_wp_schedule_hook).(($crons[$support_wp_schedule_hook]['count'] > 1) ? ' '.sprintf(esc_html__('(%s events)', 'support-wp'), esc_html($crons[$support_wp_schedule_hook]['count'])) : '').'</li>';
			}
		echo '</ul>';

		$supportWpHelper->modal_form_open('support_wp_cronjob_bulk_delete_hooks', 'support_wp_cronjob_bulk_delete_hooks', [
			'support_wp_schedule_hooks' => $support_wp_schedule_hooks,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));
	}

	private function process_cronjob_bulk_delete_hooks()
	{
		global $supportWpHelper;

		$crons = $this->get_crons();
		$support_wp_schedule_hooks = array_values(array_intersect($supportWpHelper->modal_bulk_request_values('support_wp_schedule_hooks'), array_keys($crons)));

		echo '<h2>'.esc_html__('Delete selected tasks', 'support-wp').'</h2>';

		if(empty($support_wp_schedule_hooks))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('No tasks were selected.', 'support-wp').'</div>';
			return;
		}

		$deleted = 0;
		foreach($support_wp_schedule_hooks as $support_wp_schedule_hook)
		{
			// all events of the hook, including those scheduled with arguments
			if(wp_unschedule_hook($support_wp_schedule_hook))
			{
				$deleted++;
			}
		}

		echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('%s tasks have been deleted.', 'support-wp'), $deleted).'</div>';
	}

	function support_wp_cron_monitor_execution()
	{
		// cronjob execution monitoring
	}
	
	function admin_bar_menu($nodes)
	{
		// on multisite, show only in network admin
		if(is_network_admin() || !is_multisite())
		{
			if(!wp_next_scheduled('support_wp_cron_monitor_execution'))
			{
				add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
				$nodes[] = [
					'id' => 'support_wp_cronjob_not_scheduled',
					'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.__('The cron job required for monitoring is not available.', 'support-wp'),
					'href' => esc_url($this->url.$this->tab),
					'parent' => 'support_wp'
				];
			}
			else
			{
				$gmt_offset = get_option('gmt_offset');
				$gmt_offset_seconds = $gmt_offset*3600;

				$now_timestamp = time() + $gmt_offset_seconds;
				$support_wp_cron_monitor_execution = wp_next_scheduled('support_wp_cron_monitor_execution') + $gmt_offset_seconds;
				$support_wp_cron_monitor_execution_future = $support_wp_cron_monitor_execution + 5400;

				if($now_timestamp > $support_wp_cron_monitor_execution_future)
				{
					add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
					$nodes[] = [
						'id' => 'support_wp_cronjob_overdue',
						'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.sprintf(esc_html__('The cron job is overdue; it should be executed at %s.', 'support-wp'), date_i18n('d.m.Y - H:i', $support_wp_cron_monitor_execution)),
						'href' => esc_url($this->url.$this->tab),
						'parent' => 'support_wp'
					];
				}
			}
		}
		return $nodes;
	}
	
	private function get_crons()
	{
		$cron_hooks = [];
		$cron_options = get_option('cron');
		if(isset($cron_options) && is_array($cron_options) && $cron_options > 0)
		{
			foreach($cron_options as $timestamp => $cron_events)
			{
				if(is_array($cron_events))
				{
					foreach($cron_events as $hook => $events)
					{
						foreach($events as $schedule)
						{
							$count = 1;
							if(isset($cron_hooks[$hook]))
							{
								$count = $cron_hooks[$hook]['count'] + 1;
							}

							$cron_hooks[$hook] = [
								'count' => $count,
								'schedule' => $schedule['schedule']
							];

						}
					}
				}
			}
		}
		
		return $cron_hooks;
	}
	
	function support_wp_activate()
	{
		if(!wp_next_scheduled('support_wp_cron_monitor_execution'))
		{
			wp_schedule_event(time(), 'hourly', 'support_wp_cron_monitor_execution');
		}
	}
	
	function support_wp_deactivate()
	{
		wp_clear_scheduled_hook('support_wp_cron_monitor_execution');
	}
	
	function support_wp_uninstall()
	{
		wp_clear_scheduled_hook('support_wp_cron_monitor_execution');
	}

	/* ============================================================
	 * WP Supra cron: the WP Supra panel calls wp-cron.php every 1, 5 or
	 * 15 minutes and switches it on and off via REST (site/wp-cron).
	 * While it is on, DISABLE_WP_CRON is set in wp-config.php (not on
	 * multisite: the panel only calls the main site).
	 * ============================================================ */

	public static function is_disable_wp_cron_set(): bool
	{
		return defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true;
	}

	public static function get_wpsupra_cron(): array
	{
		$state = get_option(self::WPSUPRA_CRON_OPTION);

		return wp_parse_args(is_array($state) ? $state : [], [
			'enabled' => false,
			'interval' => null,
			// DISABLE_WP_CRON was already set before WP Supra took over: kept when switching off
			'kept_constant' => false,
			// switching off could not remove DISABLE_WP_CRON from wp-config.php
			'remove_failed' => false,
		]);
	}

	/**
	 * wp_config: success / error (file not writable, see manual) / unchanged
	 * (constant already set) / not_found (defined outside wp-config.php)
	 * / skipped (multisite, or nothing to do).
	 */
	public static function set_wpsupra_cron(bool $enabled, ?int $interval = null): array
	{
		global $supportWpHelper;

		$state = self::get_wpsupra_cron();
		$constant_set = self::is_disable_wp_cron_set();
		$wp_config = 'skipped';

		if($enabled)
		{
			if(!$state['enabled'])
			{
				$state['kept_constant'] = $constant_set;
			}

			$state['enabled'] = true;
			$state['interval'] = $interval;
			$state['remove_failed'] = false;

			if(!is_multisite())
			{
				$wp_config = $constant_set ? 'unchanged' : $supportWpHelper->put_into_wp_config('DISABLE_WP_CRON', 'true');
			}
		}
		else
		{
			$remove = ($state['enabled'] && !$state['kept_constant']) || $state['remove_failed'];

			if(!is_multisite() && $remove && $constant_set)
			{
				$wp_config = $supportWpHelper->remove_from_wp_config('DISABLE_WP_CRON');
			}

			$state = [
				'enabled' => false,
				'interval' => null,
				'kept_constant' => false,
				'remove_failed' => $wp_config === 'error',
			];
		}

		update_option(self::WPSUPRA_CRON_OPTION, $state, false);

		$manual = $wp_config === 'error' ? $supportWpHelper->get_wp_config_manual() : [];

		return [
			'wpsupra_cron' => $state['enabled'],
			'interval' => $state['interval'],
			'multisite' => is_multisite(),
			'wp_config' => $wp_config,
			'manual' => !empty($manual) ? ['action' => $manual['action'], 'lines' => $manual['lines']] : null,
		];
	}
}
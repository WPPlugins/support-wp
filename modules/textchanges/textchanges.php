<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_TEXTCHANGES
{
	private array $optimised_replacements = ['populated' => 'no', 'results' => []];
	private array $optimised_discovery = ['populated' => 'no', 'results' => []];
	private bool $discovery_active = false;
	
	public function __construct()
	{
		// add options & settings
		add_action('admin_init', [$this, 'admin_init_register_settings']);
		add_filter('support_wp_options', [$this, 'support_wp_options']);
		
		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 3);
		add_action('support_wp_settings_tab_textchanges', [$this, 'support_wp_settings_tab_textchanges'], 1);
		add_filter('support_wp_settings_tab_groups', function($groups) { $groups['textchanges'] = 'support_wp_settings_textchanges'; return $groups; });
		
		// add / edit / delete text change and "clear discovery" run as ajax modals
		add_action('wp_ajax_support_wp_textchange_add_update', [$this, 'wp_ajax_support_wp_textchange_add_update']);
		add_action('wp_ajax_support_wp_textchange_delete', [$this, 'wp_ajax_support_wp_textchange_delete']);
		add_action('wp_ajax_support_wp_textchange_clear_discovery', [$this, 'wp_ajax_support_wp_textchange_clear_discovery']);

		// register ajax actions
		add_action('wp_ajax_support_wp_action_textchange_discovery', [$this, 'wp_ajax_support_wp_action_textchange_discovery']);
		
		// prevent unnecessary database queries per request
		$this->populate_optimised_replacements();
		
		// prevent unnecessary filters gettext
		if(isset($this->optimised_replacements['results']))
		{
			$textdomains = array_keys($this->optimised_replacements['results']);
			foreach($textdomains as $textdomain)
			{
				add_filter('gettext_'.$textdomain, [$this, 'gettext'], 10, 3);
				add_filter('ngettext_'.$textdomain, [$this, 'ngettext'], 10, 5);
				add_filter('gettext_with_context_'.$textdomain, [$this, 'gettext_with_context'], 10, 4);
				add_filter('ngettext_with_context_'.$textdomain, [$this, 'ngettext_with_context'], 10, 6);
			}
		}
		
		// discovery is active
		$this->discovery_active = (get_option('support_wp_textchanges_discovery') === 'yes');
		if($this->discovery_active)
		{
			// prevent unnecessary database queries per request
			$this->populate_optimised_discovery();
			
			// hint to topbar
			add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);
			add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
			
			// discovery of all domains
			add_filter('gettext', [$this, 'gettext'], 10, 3);
			add_filter('ngettext', [$this, 'ngettext'], 10, 5);
			add_filter('gettext_with_context', [$this, 'gettext_with_context'], 10, 4);
			add_filter('ngettext_with_context', [$this, 'ngettext_with_context'], 10, 6);
		}
		
		// multisite activation handling
		add_action('wpmu_new_blog', [$this, 'support_wp_activate_on_create_blog']);
		add_filter('wpmu_drop_tables', [$this, 'support_wp_uninstall_on_delete_blog']);
		
		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_textchanges', 'support_wp_textchanges_discovery');
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_textchanges_discovery'] = 'no';
		
		return $options;
	}
	
	function support_wp_tabs($tabs)
	{
		$tabs['textchanges'] = esc_html__('Text changes', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_textchanges()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_textchanges_discovery = get_option('support_wp_textchanges_discovery');

		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Text changes', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('When a full translation solution is not required, Text Changes provides a lightweight alternative for translating, replacing, or overriding specific text strings. It is ideal for targeted wording changes without the overhead of a translation plugin.', 'support-wp').'</p>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('String Discovery', 'support-wp').'</h3>';
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_textchanges_discovery">'.esc_html__('Enable String Discovery?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_textchanges_discovery" name="support_wp_textchanges_discovery" value="yes" '.checked('yes', $support_wp_textchanges_discovery, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Activate the "String Discovery" function and navigate through the relevant parts of your website so the tool can detect and register all translatable texts. Please keep in mind that "String Discovery" processes large amounts of data very quickly, so it should only be enabled during the discovery phase. The process becomes faster over time, but the first requests may take several seconds to several minutes.', 'support-wp').'</span></div>';
				echo '</div>';

				// warning
				if($support_wp_textchanges_discovery === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('String Discovery is currently enabled. All WordPress translations are being registered, which consumes a lot of resources. Please disable this feature once you have found the text you are looking for and have finished translating it.', 'support-wp').'</div>';
				}
				
				// info notice
				$textchange_discovery_strings_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", [
					$wpdb->prefix.'support_wp_textchanges_discovery'
				]));
				
				echo '<div class="support-wp-notice support-wp-notice-info">';
					echo '<p>'.sprintf(esc_html__('%s translatable texts have already been registered. Activate String Discovery to register additional texts. Registered texts are displayed as suggestions in Autocomplete when new text changes are recorded. Otherwise, they have no further function.', 'support-wp'), esc_attr($textchange_discovery_strings_count)).'</p>';
					echo '<p>';
						$supportWpHelper->modal_trigger_button(esc_html__('Clear', 'support-wp'), 'support_wp_textchange_clear_discovery', 'support_wp_textchange_clear_discovery');
					echo '</p>';
				echo '</div>';
				
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Manage text changes', 'support-wp').'</h3>';
			
				echo '<p>';
					$supportWpHelper->modal_trigger_button(esc_html__('Add text change', 'support-wp'), 'support_wp_textchange_add_update', 'support_wp_textchange_add_update');
				echo '</p>';
				
				$textchanges = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY original_string ASC", [
					$wpdb->prefix.'support_wp_textchanges'
				]));
				
				if(isset($textchanges) && is_array($textchanges) && count($textchanges) > 0)
				{
					echo '<table class="widefat striped rounded">';
						echo '<thead>';
							echo '<tr>';
								echo '<th><strong>'.esc_html__('Originaltext', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Replacement text', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Text Domain', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Affected language', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Added on', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Added by', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							foreach($textchanges as $textchange)
							{
								$user_created = get_user_by('id', $textchange->user_id_created);
								$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('deleted user', 'support-wp');

								echo '<tr>';
									echo '<td>'.htmlspecialchars($textchange->original_string).'</td>';
									echo '<td>'.htmlspecialchars($textchange->replacement_string).'</td>';
									echo '<td>'.esc_html($textchange->text_domain).'</td>';
									echo '<td>';
										if(isset($textchange->language) && strlen($textchange->language) > 0)
										{
											echo esc_html($textchange->language);
										}
										else
										{
											echo esc_html__('All', 'support-wp');
										}
									echo '</td>';
									echo '<td>'.esc_html(date_i18n('j. F Y - H:i', strtotime($textchange->time_created))).'</td>';
									echo '<td>'.esc_html($user_login_name).'</td>';
									echo '<td>';
										echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
											$supportWpHelper->modal_trigger_button(esc_html__('Edit', 'support-wp'), 'support_wp_textchange_add_update', 'support_wp_textchange_add_update', 'button button-secondary', ['support_wp_textchange_id' => (string) $textchange->id]);
											$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_textchange_delete', 'support_wp_textchange_delete', 'button button-secondary', ['support_wp_textchange_id' => (string) $textchange->id]);
										echo '</div>';
									echo '</td>';
								echo '</tr>';
							}
						echo '</tbody>';
					echo '</table>';
				}
				else
				{
					echo '<p>'.esc_html__('No text changes have been added yet.', 'support-wp').'</p>';
				}
			
			echo '</div>';

		echo '</div>';
	}

	/* ============================================================
	 * Add / edit / delete text change + clear discovery – ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_textchange_add_update()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_textchange_add_update');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_textchange_add_update();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-textchanges');
		}

		$this->render_textchange_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_textchange_delete()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_textchange_delete');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_textchange_delete();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-textchanges');
		}

		$this->render_textchange_delete_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_textchange_clear_discovery()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_textchange_clear_discovery');

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->query($wpdb->prepare("DELETE FROM %i", [
				$wpdb->prefix.'support_wp_textchanges_discovery'
			]));

			echo '<h2>'.esc_html__('String Discovery', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('String Discovery has been emptied.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-textchanges');
		}

		echo '<h2>'.esc_html__('String Discovery', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This deletes all registered translatable texts. They are only used as autocomplete suggestions and can be collected again by enabling String Discovery.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_textchange_clear_discovery', 'support_wp_textchange_clear_discovery');
		$supportWpHelper->modal_form_buttons(esc_html__('Clear', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function process_textchange_add_update()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_textchange_id = isset($_REQUEST['support_wp_textchange_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_id'])) : '';

		$support_wp_textchange_original_string = isset($_REQUEST['support_wp_textchange_original_string']) ? SUPPORT_WP_HELPER::remove_disallowed_tags(wp_unslash($_REQUEST['support_wp_textchange_original_string'])) : '';
		$support_wp_textchange_text_domain = isset($_REQUEST['support_wp_textchange_text_domain']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_text_domain'])) : '';
		$support_wp_textchange_text_context = isset($_REQUEST['support_wp_textchange_text_context']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_text_context'])) : '';
		$support_wp_textchange_replacement_string = isset($_REQUEST['support_wp_textchange_replacement_string']) ? SUPPORT_WP_HELPER::remove_disallowed_tags(wp_unslash($_REQUEST['support_wp_textchange_replacement_string'])) : '';
		$support_wp_textchange_language = isset($_REQUEST['support_wp_textchange_language']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_language'])) : '';

		if(is_numeric($support_wp_textchange_id))
		{
			echo '<h2>'.esc_html__('Edit text change', 'support-wp').'</h2>';

			$textchange = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$wpdb->prefix.'support_wp_textchanges',
				$support_wp_textchange_id
			]), OBJECT);

			if(!is_null($textchange))
			{
				$wpdb->update($wpdb->prefix.'support_wp_textchanges', [
					'original_string' => $support_wp_textchange_original_string,
					'text_domain' => wp_unslash($support_wp_textchange_text_domain),
					'text_context' => wp_unslash($support_wp_textchange_text_context),
					'replacement_string' => $support_wp_textchange_replacement_string,
					'language' => wp_unslash($support_wp_textchange_language),
					'user_id_updated' => get_current_user_id(),
					'time_updated' => current_time('mysql')
				], [
					'id' => $support_wp_textchange_id
				]);
			}

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Text change has been successfully updated.', 'support-wp').'</div>';
		}
		else
		{
			echo '<h2>'.esc_html__('Add text change', 'support-wp').'</h2>';

			$wpdb->insert($wpdb->prefix.'support_wp_textchanges', [
				'original_string' => $support_wp_textchange_original_string,
				'text_domain' => wp_unslash($support_wp_textchange_text_domain),
				'text_context' => wp_unslash($support_wp_textchange_text_context),
				'replacement_string' => $support_wp_textchange_replacement_string,
				'language' => wp_unslash($support_wp_textchange_language),
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Text change successfully added.', 'support-wp').'</div>';
		}

		$supportWpHelper->wp_cache_delete('support-wp-optimised-textchanges-replacements');

	}

	private function render_textchange_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_textchange_id = isset($_REQUEST['support_wp_textchange_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_id'])) : '';

		$support_wp_textchange_title = esc_html__('Add text change', 'support-wp');
		$support_wp_textchange_button_text = esc_html__('Add', 'support-wp');
		$support_wp_textchange_original_string = '';
		$support_wp_textchange_text_domain = '';
		$support_wp_textchange_text_context = '';
		$support_wp_textchange_replacement_string = '';
		$support_wp_textchange_language = '';

		if(is_numeric($support_wp_textchange_id))
		{
			$textchange = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$wpdb->prefix.'support_wp_textchanges',
				$support_wp_textchange_id
			]), OBJECT);

			if(!is_null($textchange))
			{
				$support_wp_textchange_title = esc_html__('Edit text change', 'support-wp');
				$support_wp_textchange_button_text = esc_html__('Save', 'support-wp');
				$support_wp_textchange_original_string = $textchange->original_string;
				$support_wp_textchange_text_domain = $textchange->text_domain;
				$support_wp_textchange_text_context = $textchange->text_context;
				$support_wp_textchange_replacement_string = $textchange->replacement_string;
				$support_wp_textchange_language = $textchange->language;
			}
		}

		echo '<h2>'.esc_html($support_wp_textchange_title).'</h2>';

		$supportWpHelper->modal_form_open('support_wp_textchange_add_update', 'support_wp_textchange_add_update', [
			'support_wp_textchange_id' => $support_wp_textchange_id,
		]);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_textchange_original_string">'.esc_html__('Originaltext', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_textchange_original_string" name="support_wp_textchange_original_string">'.esc_textarea($support_wp_textchange_original_string).'</textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter part of the string you want to replace to get suggestions.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div id="support_wp_textchange_string_discovery" class="support-wp-settings-suggestions"></div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_textchange_text_domain">'.esc_html__('Text Domain', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="text" id="support_wp_textchange_text_domain" name="support_wp_textchange_text_domain" value="'.esc_attr($support_wp_textchange_text_domain).'">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter the text domain of the plugin/theme. If you selected a suggestion above, it will already have been filled in if necessary.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_textchange_text_context">'.esc_html__('Text Context', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="text" id="support_wp_textchange_text_context" name="support_wp_textchange_text_context" value="'.esc_attr($support_wp_textchange_text_context).'">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter the context of the string. If you selected a suggestion above, it has already been filled in if necessary.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_textchange_replacement_string">'.esc_html__('Replacement text', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_textchange_replacement_string" name="support_wp_textchange_replacement_string">'.esc_textarea($support_wp_textchange_replacement_string).'</textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter your replacement string.', 'support-wp').'</span></div>';
			echo '</div>';

			if(class_exists('SitePress'))
			{
				global $sitepress;

				if(is_callable([$sitepress, 'get_active_languages']))
				{
					$languages = wp_list_pluck($sitepress->get_active_languages(), 'default_locale');

					if(isset($languages) && is_array($languages) && count($languages) > 0)
					{
						echo '<div class="support-wp-settings-item">';
							echo '<div class="support-wp-settings-item-label">';
								echo '<label class="support-wp-label" for="support_wp_textchange_language">'.esc_html__('Affected language', 'support-wp').'</label>';
							echo '</div>';
							echo '<div class="support-wp-settings-item-input">';
								echo '<select id="support_wp_textchange_language" name="support_wp_textchange_language">';
								echo '<option value="" '.selected($support_wp_textchange_language, '', false).'>'.esc_html__('All', 'support-wp').'</option>';
									foreach($languages as $iso6391_region)
									{
										echo '<option value="'.esc_attr($iso6391_region).'" '.selected($support_wp_textchange_language, $iso6391_region, false).'>'.esc_html($iso6391_region).'</option>';
									}
								echo '</select>';
							echo '</div>';
							echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the language into which you want to translate.', 'support-wp').'</span></div>';
						echo '</div>';
					}
				}
			}

			if(function_exists('trp_get_languages'))
			{
				$languages = trp_get_languages();

				if(isset($languages) && is_array($languages) && count($languages) > 0)
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_textchange_language">'.esc_html__('Affected language', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<select id="support_wp_textchange_language" name="support_wp_textchange_language">';
							echo '<option value="" '.selected($support_wp_textchange_language, '', false).'>'.esc_html__('All', 'support-wp').'</option>';
								foreach($languages as $lang_code => $lang_data)
								{
									echo '<option value="'.esc_attr($lang_code).'" '.selected($support_wp_textchange_language, $lang_code, false).'>'.esc_html($lang_code).'</option>';
								}
							echo '</select>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Select the language into which you want to translate.', 'support-wp').'</span></div>';
					echo '</div>';
				}
			}

		$supportWpHelper->modal_form_buttons($support_wp_textchange_button_text);
	}

	private function render_textchange_delete_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_textchange_id = isset($_REQUEST['support_wp_textchange_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_id'])) : '';

		$textchange = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->prefix.'support_wp_textchanges',
			$support_wp_textchange_id
		]), OBJECT);

		if(is_null($textchange))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('No text changes.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the text change #%s?', 'support-wp'), esc_attr($support_wp_textchange_id)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($textchange->replacement_string).'</p>';

		$supportWpHelper->modal_form_open('support_wp_textchange_delete', 'support_wp_textchange_delete', [
			'support_wp_textchange_id' => $support_wp_textchange_id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));
	}

	private function process_textchange_delete()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_textchange_id = isset($_REQUEST['support_wp_textchange_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_textchange_id'])) : '';

		$textchange = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$wpdb->prefix.'support_wp_textchanges',
			$support_wp_textchange_id
		]), OBJECT);

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the text change #%s?', 'support-wp'), esc_attr($support_wp_textchange_id)).'</h2>';

		if(is_null($textchange))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('No text changes.', 'support-wp').'</div>';
		}
		else
		{
			$wpdb->delete($wpdb->prefix.'support_wp_textchanges', [
				'id' => $support_wp_textchange_id
			]);

			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Text change #%s has been deleted', 'support-wp'), esc_attr($support_wp_textchange_id)).'</div>';
		}

		$supportWpHelper->wp_cache_delete('support-wp-optimised-textchanges-replacements');

	}

	function wp_ajax_support_wp_action_textchange_discovery()
	{
		if(current_user_can('manage_options') && isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_action_textchange_discovery'))
		{
			global $wpdb;
			
			$searchstring = isset($_REQUEST['searchstring']) ? sanitize_text_field($_REQUEST['searchstring']) : '';

			$table      = $wpdb->prefix.'support_wp_textchanges_discovery';
			$likeAll    = '%'.$searchstring.'%';
			$likePrefix = $searchstring.'%';

			// exact matches first, then prefix matches, then alphabetically
			$sql = "
				SELECT *
				FROM {$table}
				WHERE original_string   LIKE %s
				OR translated_string LIKE %s
				ORDER BY (original_string = %s) DESC, (original_string LIKE %s) DESC, original_string ASC
			";

			$results = $wpdb->get_results(
				$wpdb->prepare($sql, $likeAll, $likeAll, $searchstring, $likePrefix),
				OBJECT
			);

			$data = '';
			if(!is_null($results) && is_array($results) && count($results) > 0)
			{
				foreach($results as $result)
				{
					$data_item = '';
					if(!empty($result->translated_string) && $result->translated_string !== $result->original_string) { $data_item .= ' '.sprintf(esc_html__('(Translated. Original text: %s)', 'support-wp'), htmlspecialchars($result->translated_string)); }
					if(!empty($result->text_context) && $result->text_context !== 'default') { $data_item .= ' '.sprintf(esc_html__('(Context: %s)', 'support-wp'), htmlspecialchars($result->text_context)); }
					if(!empty($result->text_domain) && $result->text_domain !== 'default') { $data_item .= ' '.sprintf(esc_html__('(Domain: %s)', 'support-wp'), htmlspecialchars($result->text_domain)); }
					$data .= '<p><a href="#" data-support-wp-textchange-string-discovery-item data-support-wp-textchange-string-discovery-item-original-text="'.htmlspecialchars($result->original_string).'" data-support-wp-textchange-string-discovery-item-text-domain="'.htmlspecialchars($result->text_domain).'" data-support-wp-textchange-string-discovery-item-text-context="'.htmlspecialchars($result->text_context).'"><strong>'.htmlspecialchars($result->original_string).'</strong>'.esc_html($data_item).'</a></p>';
				}
			}
			else
			{
				$data = '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('No results found. Please first activate String Discovery and then click on the website where the text is displayed to register the string. Alternatively, you can also insert the translation manually without String Discovery.', 'support-wp').'</div>';
			}

			wp_die(wp_json_encode([
				'item' => '#support_wp_textchange_string_discovery',
				'data' => $data
			]));
		}
	}
	
	function admin_bar_menu($nodes)
	{
		global $wpdb;
			
		$textchange_discovery_strings_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", [
			$wpdb->prefix.'support_wp_textchanges_discovery'
		]));
		
		add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
		$nodes[] = [
			'id' => 'support_wp_string_discovery',
			'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.sprintf(esc_html__('String Discovery active (%d Strings)', 'support-wp'), esc_attr($textchange_discovery_strings_count)),
			'href' => admin_url().'tools.php?page=support_wp#_support-wp-tab-textchanges',
			'parent' => 'support_wp'
		];
		return $nodes;
	}
	
	function gettext($translated_string, $original_string, $text_domain)
	{
		$text_domain = empty($text_domain) ? 'default' : $text_domain;
		return $this->do_textchanges($translated_string, $original_string, 'default', $text_domain);
	}
	
	function ngettext($translated_string, $single_string, $plural_string, $number, $text_domain)
	{
		$original_string = $single_string;
		if(!is_null($number) && $number !== 1) { $original_string = $plural_string; }
		
		$text_domain = empty($text_domain) ? 'default' : $text_domain;
		return $this->do_textchanges($translated_string, $original_string, 'default', $text_domain);
	}
	
	function gettext_with_context($translated_string, $original_string, $text_context, $text_domain)
	{
		$text_context = empty($text_context) ? 'default' : $text_context;
		$text_domain = empty($text_domain) ? 'default' : $text_domain;
		return $this->do_textchanges($translated_string, $original_string, $text_context, $text_domain);
	}
	
	function ngettext_with_context($translated_string, $single_string, $plural_string, $number, $text_context, $text_domain)
	{
		$original_string = $single_string;
		if(!is_null($number) && $number !== 1) { $original_string = $plural_string; }
		
		$text_context = empty($text_context) ? 'default' : $text_context;
		$text_domain = empty($text_domain) ? 'default' : $text_domain;
		return $this->do_textchanges($translated_string, $original_string, $text_context, $text_domain);
	}
	
	private function populate_optimised_replacements()
	{
		// Early exit if already populated
		if(isset($this->optimised_replacements['populated']) && $this->optimised_replacements['populated'] === 'yes') { return; }
		
		// Use previously defined global values
		global $wpdb, $supportWpHelper;
		
		// do not populte on plugin activation (plugin_sandbox_scrape)
		// because the global $supportWpHelper is not accessible on plugin activation
		// we can cancel here, because we do not need this on activation
		if(!($supportWpHelper instanceof SUPPORT_WP_HELPER)) { return; }
		
		// Try and retrieve from the cache.
		$optimised_replacements_from_cache = $supportWpHelper->wp_cache_get('support-wp-optimised-textchanges-replacements');
		if(is_array($optimised_replacements_from_cache))
		{
			$this->optimised_replacements = $optimised_replacements_from_cache;
			return;
		}

		// add empty array to prevent fatal error on access $this->optimised_replacements later
		$this->optimised_replacements['populated'] = 'yes';
		$this->optimised_replacements['results'] = [];
		
		// Fetch from the database and optimize
		$textchanges = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
			$wpdb->prefix.'support_wp_textchanges'
		]), OBJECT);
		
		if(isset($textchanges) && is_array($textchanges) && count($textchanges) > 0)
		{
			foreach($textchanges as $textchange)
			{
				if(strlen($textchange->original_string) > 0)
				{
					$value_text_domain = empty($textchange->text_domain) ? 'default' : $textchange->text_domain;
					$value_text_context = empty($textchange->text_context) ? 'default' : $textchange->text_context;
					$value_language = empty($textchange->language) ? 'default' : $textchange->language;

					$this->optimised_replacements['results'][$value_text_domain][$textchange->original_string][$value_text_context][$value_language] = $textchange->replacement_string;
				}
			}
		}
		
		$supportWpHelper->wp_cache_set('support-wp-optimised-textchanges-replacements', $this->optimised_replacements);
	}
	
	private function populate_optimised_discovery()
	{
		if(isset($this->optimised_discovery['populated']) && $this->optimised_discovery['populated'] === 'yes') { return; }
		
		global $wpdb;
		
		// add empty array to prevent fatal error on access $this->optimised_discovery later
		$this->optimised_discovery['populated'] = 'yes';
		$this->optimised_discovery['results'] = [];
		
		// Fetch from the database and optimize
		$textchanges = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", [
			$wpdb->prefix.'support_wp_textchanges_discovery'
		]), OBJECT);
		
		if(isset($textchanges) && is_array($textchanges) && count($textchanges) > 0)
		{
			foreach($textchanges as $textchange)
			{
				if(strlen($textchange->original_string) > 0)
				{
					$this->optimised_discovery['results'][$textchange->text_domain][$textchange->original_string][$textchange->text_context] = $textchange->original_string;
				}
			}
		}
	}

	private function do_textchanges($translated_string, $original_string, $text_context, $text_domain)
	{
		// Fast path: this runs for every string of a filtered text domain (10'000+ times per request).
		// Without discovery, return at once unless a replacement exists for exactly this string,
		// so get_locale() and get_option() (each with its own filter chain) are not called per string.
		if(!$this->discovery_active && !isset($this->optimised_replacements['results'][$text_domain][$original_string][$text_context]))
		{
			return $translated_string;
		}
		
		// enable discovery
		if($this->discovery_active)
		{
			global $wpdb;
					
			// For performance reasons, the populated array is checked first before the existence in the database is checked
			if(!isset($this->optimised_discovery['results'][$text_domain][$original_string][$text_context]))
			{
				// Check the database for registered strings and insert them if they are not yet present
				$exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE original_string=%s AND text_domain=%s AND text_context=%s AND translated_string=%s",[
					$wpdb->prefix.'support_wp_textchanges_discovery',
					$original_string,
					$text_domain,
					$text_context,
					$translated_string
				]), OBJECT);

				if(is_null($exists))
				{
					$wpdb->insert($wpdb->prefix.'support_wp_textchanges_discovery', [
						'original_string' => $original_string,
						'text_domain' => $text_domain,
						'text_context' => $text_context,
						'translated_string' => $translated_string,
						'original_string_lowercase' => mb_strtolower($original_string, 'UTF-8'),
						'translated_string_lowercase' => mb_strtolower($translated_string, 'UTF-8')
					]);
				}
			}
		}
		
		// for multilanguage purposes (only reached when a replacement may apply or discovery is active)
		$current_language = get_locale();
		
		// Check the given domain, for the current language
		if(isset($this->optimised_replacements['results'][$text_domain][$original_string][$text_context][$current_language]))
		{
			return $this->optimised_replacements['results'][$text_domain][$original_string][$text_context][$current_language];
		}
		
		// Check the given domain, for 'any' language.
		if(isset($this->optimised_replacements['results'][$text_domain][$original_string][$text_context]['default']))
		{
			return $this->optimised_replacements['results'][$text_domain][$original_string][$text_context]['default'];
		}
		
		// Return default translation
		return $translated_string;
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
		
		$tables[] = $wpdb->prefix.'support_wp_textchanges';
		$tables[] = $wpdb->prefix.'support_wp_textchanges_discovery';
		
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
		
		$table_name_textchanges = $wpdb->prefix.'support_wp_textchanges';
		$charset_collate_textchanges = $wpdb->get_charset_collate();

		$sql_textchanges = "CREATE TABLE `$table_name_textchanges` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`original_string` text NOT NULL,
			`text_domain` varchar(256) NOT NULL,
			`text_context` varchar(256) NOT NULL,
			`replacement_string` text NOT NULL,
			`language` varchar(32) NOT NULL,
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_textchanges;";
		
		dbDelta($sql_textchanges);
		
		$table_name_textchanges_discovery = $wpdb->prefix.'support_wp_textchanges_discovery';
		$charset_collate_textchanges_discovery = $wpdb->get_charset_collate();

		$sql_textchanges_discovery = "CREATE TABLE `$table_name_textchanges_discovery` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`original_string` text NOT NULL,
			`text_domain` varchar(256) NOT NULL,
			`text_context` varchar(256) NOT NULL,
			`translated_string` text NOT NULL,
			`original_string_lowercase` text NOT NULL,
			`translated_string_lowercase` text NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_textchanges_discovery;";
		
		dbDelta($sql_textchanges_discovery);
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
			$wpdb->prefix.'support_wp_textchanges'
		]));
		
		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->prefix.'support_wp_textchanges_discovery'
		]));
	}
}
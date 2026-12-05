<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Hides admin notices based on their (plain text) content.
 *
 * WordPress admin notices have no reliable, unique identifier – plugins simply
 * echo a <div class="notice ..."> during the admin_notices (or related) hooks.
 * The only thing we can match against is the text the notice displays, so this
 * module buffers the output of those hooks, isolates each top-level notice
 * <div>, strips its HTML to get plain text (wp_strip_all_tags()) and compares
 * that against the configured rules (contains / begins with / equals). A
 * matching notice is removed from the buffered output before it reaches the
 * browser.
 *
 * Rules can optionally be restricted to a single admin page (matched against
 * $pagenow and, if present, $_GET['page']) and are managed per site. On a
 * Multisite install, a second, network-wide set of rules can additionally be
 * managed from the network admin settings page; those rules are applied on
 * every site in the network in addition to that site's own rules.
 */
class SUPPORT_WP_NOTICE_HIDER
{
	private string $table_name = '';
	private array $active_rules = ['populated' => 'no', 'results' => []];

	private array $match_types = ['contains', 'begins_with', 'equals'];
	private array $notice_classes = ['notice', 'updated', 'error', 'update-nag'];

	private static ?SUPPORT_WP_NOTICE_HIDER $instance = null;

	public function __construct()
	{
		global $wpdb;

		self::$instance = $this;

		// the settings page url
		$this->table_name = $wpdb->prefix.'support_wp_notice_hider';
		if(is_multisite() && is_network_admin()) { $this->table_name = $wpdb->base_prefix.'support_wp_notice_hider_network'; }

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 2);
		add_action('support_wp_settings_tab_notice_hider', [$this, 'support_wp_settings_tab_notice_hider'], 1);

		// add multisite tab
		add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 3);
		add_action('support_wp_multisite_settings_tab_notice_hider', [$this, 'support_wp_settings_tab_multisite_notice_hider'], 1);

		// add / edit / delete rule run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_notice_hider_add_update', [$this, 'wp_ajax_support_wp_notice_hider_add_update']);
		add_action('wp_ajax_support_wp_notice_hider_delete', [$this, 'wp_ajax_support_wp_notice_hider_delete']);

		// prevent unnecessary database queries per request
		$this->populate_active_rules();

		// only buffer admin notices when there is actually something to hide
		if(!empty($this->active_rules['results']))
		{
			foreach(['admin_notices', 'network_admin_notices', 'user_admin_notices', 'all_admin_notices'] as $hook)
			{
				add_action($hook, [$this, 'buffer_start'], -99999);
				add_action($hook, [$this, 'buffer_end'], 99999);
			}
		}

		// multisite activation handling
		add_action('wpmu_new_blog', [$this, 'support_wp_activate_on_create_blog']);
		add_filter('wpmu_drop_tables', [$this, 'support_wp_uninstall_on_delete_blog']);

		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}

	function support_wp_tabs($tabs)
	{
		$tabs['notice_hider'] = esc_html__('Hide Notices', 'support-wp');
		return $tabs;
	}

	function support_wp_settings_tab_notice_hider()
	{
		global $wpdb, $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Hide Notices', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('Register recurring admin notices that should be permanently hidden. Hidden notices will no longer be displayed in the WordPress administration area, reducing distractions and unnecessary clutter.', 'support-wp').'</p>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_notice_hider_add_update">'.esc_html__('Hide Notices', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					$supportWpHelper->modal_trigger_button(esc_html__('Add rule', 'support-wp'), 'support_wp_notice_hider_add_update', 'support_wp_notice_hider_add_update');
				echo '</div>';
			echo '</div>';

			$rules = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
				$wpdb->prefix.'support_wp_notice_hider'
			]), OBJECT);

			$this->render_rules_table($rules);			

		echo '</div>';
	}

	function support_wp_settings_tab_multisite_notice_hider()
	{
		global $wpdb, $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Hide Notices Network-wide', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('These rules are applied on every website in this network, in addition to the rules a website has configured for itself.', 'support-wp').'</p>';

			$rules = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY time_created DESC", [
				$wpdb->base_prefix.'support_wp_notice_hider_network'
			]), OBJECT);

			$this->render_rules_table($rules);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_notice_hider_add_update">'.esc_html__('Hide Notices', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					$supportWpHelper->modal_trigger_button(esc_html__('Add rule', 'support-wp'), 'support_wp_notice_hider_add_update', 'support_wp_notice_hider_add_update');
				echo '</div>';
			echo '</div>';

		echo '</div>';
	}

	private function render_rules_table($rules)
	{
		global $supportWpHelper;

		if(isset($rules) && is_array($rules) && count($rules) > 0)
		{
			echo '<table class="widefat striped rounded">';
				echo '<thead>';
					echo '<tr>';
						echo '<th><strong>'.esc_html__('Text', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Match type', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Page', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Added on', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Added by', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
					echo '</tr>';
				echo '</thead>';
				echo '<tbody>';
					foreach($rules as $rule)
					{
						$user_created = get_user_by('id', $rule->user_id_created);
						$user_login_name = isset($user_created->user_login) ? $user_created->user_login : esc_html__('deleted user', 'support-wp');

						echo '<tr>';
							echo '<td title="'.esc_attr($rule->match_text).'">'.esc_html(wp_trim_words($rule->match_text, 12)).'</td>';
							echo '<td>'.esc_html($this->match_type_label($rule->match_type)).'</td>';
							echo '<td>'.($rule->page !== '' ? esc_html($rule->page) : esc_html__('All pages', 'support-wp')).'</td>';
							echo '<td>'.esc_html(date_i18n('j. F Y - H:i', strtotime($rule->time_created))).'</td>';
							echo '<td>'.esc_html($user_login_name).'</td>';
							echo '<td>';
								echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
									$supportWpHelper->modal_trigger_button(esc_html__('Edit', 'support-wp'), 'support_wp_notice_hider_add_update', 'support_wp_notice_hider_add_update', 'button button-secondary', ['support_wp_notice_hider_id' => (string) $rule->id]);
									$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_notice_hider_delete', 'support_wp_notice_hider_delete', 'button button-secondary', ['support_wp_notice_hider_id' => (string) $rule->id]);
								echo '</div>';
							echo '</td>';
						echo '</tr>';
					}
				echo '</tbody>';
			echo '</table>';
		}
		else
		{
			echo '<p>'.esc_html__('No rules have been added yet.', 'support-wp').'</p>';
		}
	}

	private function match_type_label($match_type)
	{
		switch($match_type)
		{
			case 'begins_with': return esc_html__('Begins with', 'support-wp');
			case 'equals': return esc_html__('Equals', 'support-wp');
			case 'contains':
			default: return esc_html__('Contains', 'support-wp');
		}
	}

	/* ============================================================
	 * Add / edit / delete rule – rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_notice_hider_add_update()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_notice_hider_add_update');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_rule_add_update();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-notice_hider');
		}

		$this->render_rule_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_notice_hider_delete()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_notice_hider_delete');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_rule_delete();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-notice_hider');
		}

		$this->render_rule_delete_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	// Accepts a full admin URL, an admin-relative path, or a bare pagenow value
	// (e.g. "https://example.com/wp-admin/plugins.php", "wp-admin/plugins.php",
	// "network/plugins.php" or just "plugins.php") and normalises it down to the
	// "plugins.php" / "admin.php?page=woocommerce" form built by
	// current_page_identifier(), which only ever looks at $pagenow and the
	// "page" query argument. Any other query arguments (tab, section, ...) are
	// dropped so a pasted URL still matches.
	private function normalise_page($page)
	{
		$page = trim($page);
		if($page === '') { return ''; }

		$page = preg_replace('#^[a-z][a-z0-9+.\-]*://[^/]+#i', '', $page);
		$page = ltrim($page, '/');
		$page = preg_replace('#^wp-admin/#i', '', $page);
		$page = preg_replace('#^network/#i', '', $page);
		$page = strtok($page, '#'); // drop a URL fragment, if any

		$parts = explode('?', $page, 2);
		$identifier = $parts[0];

		if(isset($parts[1]))
		{
			parse_str($parts[1], $query_args);
			if(!empty($query_args['page']) && is_string($query_args['page']))
			{
				$identifier .= '?page='.sanitize_text_field($query_args['page']);
			}
		}

		return $identifier;
	}

	private function process_rule_add_update()
	{
		global $wpdb;

		$support_wp_notice_hider_id = isset($_REQUEST['support_wp_notice_hider_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_id'])) : '';

		$support_wp_notice_hider_match_text = isset($_REQUEST['support_wp_notice_hider_match_text']) ? sanitize_textarea_field(wp_unslash($_REQUEST['support_wp_notice_hider_match_text'])) : '';
		$support_wp_notice_hider_match_type = isset($_REQUEST['support_wp_notice_hider_match_type']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_match_type'])) : 'contains';
		$support_wp_notice_hider_page = isset($_REQUEST['support_wp_notice_hider_page']) ? $this->normalise_page(sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_page']))) : '';

		if(!in_array($support_wp_notice_hider_match_type, $this->match_types, true)) { $support_wp_notice_hider_match_type = 'contains'; }

		if(is_numeric($support_wp_notice_hider_id))
		{
			echo '<h2>'.esc_html__('Edit rule', 'support-wp').'</h2>';

			$rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$this->table_name,
				$support_wp_notice_hider_id
			]), OBJECT);

			if(!is_null($rule))
			{
				$wpdb->update($this->table_name, [
					'match_text' => $support_wp_notice_hider_match_text,
					'match_type' => $support_wp_notice_hider_match_type,
					'page' => $support_wp_notice_hider_page,
					'user_id_updated' => get_current_user_id(),
					'time_updated' => current_time('mysql')
				], [
					'id' => $support_wp_notice_hider_id
				]);
			}

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Rule has been successfully updated.', 'support-wp').'</div>';
		}
		else
		{
			echo '<h2>'.esc_html__('Add rule', 'support-wp').'</h2>';

			$wpdb->insert($this->table_name, [
				'match_text' => $support_wp_notice_hider_match_text,
				'match_type' => $support_wp_notice_hider_match_type,
				'page' => $support_wp_notice_hider_page,
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Rule successfully added.', 'support-wp').'</div>';
		}

		$this->clear_active_rules_cache();
	}

	private function render_rule_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_notice_hider_id = isset($_REQUEST['support_wp_notice_hider_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_id'])) : '';

		$support_wp_notice_hider_title = esc_html__('Add rule', 'support-wp');
		$support_wp_notice_hider_button_text = esc_html__('Add', 'support-wp');
		$support_wp_notice_hider_match_text = '';
		$support_wp_notice_hider_match_type = 'contains';
		$support_wp_notice_hider_page = '';

		if(is_numeric($support_wp_notice_hider_id))
		{
			$rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$this->table_name,
				$support_wp_notice_hider_id
			]), OBJECT);

			if(!is_null($rule))
			{
				$support_wp_notice_hider_title = esc_html__('Edit rule', 'support-wp');
				$support_wp_notice_hider_button_text = esc_html__('Save', 'support-wp');
				$support_wp_notice_hider_match_text = $rule->match_text;
				$support_wp_notice_hider_match_type = $rule->match_type;
				$support_wp_notice_hider_page = $rule->page;
			}
		}

		echo '<h2>'.esc_html($support_wp_notice_hider_title).'</h2>';

		$supportWpHelper->modal_form_open('support_wp_notice_hider_add_update', 'support_wp_notice_hider_add_update', [
			'support_wp_notice_hider_id' => $support_wp_notice_hider_id,
		]);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_notice_hider_match_text">'.esc_html__('Text', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_notice_hider_match_text" name="support_wp_notice_hider_match_text" required>'.esc_textarea($support_wp_notice_hider_match_text).'</textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('The text of the notice to hide. If the notice contains HTML formatting (bold text, links, icons, etc.), only its plain text (with HTML tags removed) is compared against this rule. Matching ignores upper/lower case.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_notice_hider_match_type">'.esc_html__('Match type', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_notice_hider_match_type" name="support_wp_notice_hider_match_type">';
						echo '<option value="contains" '.selected($support_wp_notice_hider_match_type, 'contains', false).'>'.esc_html__('Contains', 'support-wp').'</option>';
						echo '<option value="begins_with" '.selected($support_wp_notice_hider_match_type, 'begins_with', false).'>'.esc_html__('Begins with', 'support-wp').'</option>';
						echo '<option value="equals" '.selected($support_wp_notice_hider_match_type, 'equals', false).'>'.esc_html__('Equals', 'support-wp').'</option>';
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Choose how the text above should be compared against a notice.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_notice_hider_page">'.esc_html__('Page', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="text" id="support_wp_notice_hider_page" name="support_wp_notice_hider_page" value="'.esc_attr($support_wp_notice_hider_page).'" placeholder="'.esc_attr__('e.g. plugins.php or admin.php?page=woocommerce', 'support-wp').'">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Optional. Restricts this rule to one admin page. You can paste the page\'s address bar URL directly. Leave empty to hide the notice everywhere.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons($support_wp_notice_hider_button_text);
	}

	private function render_rule_delete_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_notice_hider_id = isset($_REQUEST['support_wp_notice_hider_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_id'])) : '';

		$rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$this->table_name,
			$support_wp_notice_hider_id
		]), OBJECT);

		if(is_null($rule))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Rule not available.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete rule #%s?', 'support-wp'), esc_attr($support_wp_notice_hider_id)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($rule->match_text).'</p>';

		$supportWpHelper->modal_form_open('support_wp_notice_hider_delete', 'support_wp_notice_hider_delete', [
			'support_wp_notice_hider_id' => $support_wp_notice_hider_id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));
	}

	private function process_rule_delete()
	{
		global $wpdb;

		$support_wp_notice_hider_id = isset($_REQUEST['support_wp_notice_hider_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_notice_hider_id'])) : '';

		$rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$this->table_name,
			$support_wp_notice_hider_id
		]), OBJECT);

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete rule #%s?', 'support-wp'), esc_attr($support_wp_notice_hider_id)).'</h2>';

		if(is_null($rule))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Rule not available.', 'support-wp').'</div>';
		}
		else
		{
			$wpdb->delete($this->table_name, [
				'id' => $support_wp_notice_hider_id
			]);

			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Rule #%s has been deleted', 'support-wp'), esc_attr($support_wp_notice_hider_id)).'</div>';
		}

		$this->clear_active_rules_cache();
	}

	/* ============================================================
	 * Hiding engine
	 * ============================================================ */

	private function populate_active_rules()
	{
		if(isset($this->active_rules['populated']) && $this->active_rules['populated'] === 'yes') { return; }

		global $wpdb, $supportWpHelper;

		// do not populate on plugin activation (plugin_sandbox_scrape)
		// because the global $supportWpHelper is not accessible on plugin activation
		// we can cancel here, because we do not need this on activation
		if(!($supportWpHelper instanceof SUPPORT_WP_HELPER)) { return; }

		$cached = $supportWpHelper->wp_cache_get('support-wp-optimised-notice-hider-rules');
		if(is_array($cached))
		{
			$this->active_rules = $cached;
			return;
		}

		$this->active_rules['populated'] = 'yes';
		$this->active_rules['results'] = [];

		// site rules only apply while browsing this site's own admin pages,
		// not the shared network admin screens
		if(!is_network_admin())
		{
			$site_rules = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", [
				$wpdb->prefix.'support_wp_notice_hider'
			]), OBJECT);

			if(is_array($site_rules)) { $this->active_rules['results'] = array_merge($this->active_rules['results'], $site_rules); }
		}

		// network rules apply everywhere in the network, in addition to site rules
		if(is_multisite())
		{
			$network_rules = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", [
				$wpdb->base_prefix.'support_wp_notice_hider_network'
			]), OBJECT);

			if(is_array($network_rules)) { $this->active_rules['results'] = array_merge($this->active_rules['results'], $network_rules); }
		}

		$supportWpHelper->wp_cache_set('support-wp-optimised-notice-hider-rules', $this->active_rules);
	}

	private function clear_active_rules_cache()
	{
		global $supportWpHelper;
		$supportWpHelper->wp_cache_delete('support-wp-optimised-notice-hider-rules');
	}

	private function current_page_identifier()
	{
		global $pagenow;

		$identifier = (string) $pagenow;
		if(!empty($_GET['page']) && is_string($_GET['page']))
		{
			$identifier .= '?page='.sanitize_text_field(wp_unslash($_GET['page']));
		}

		return $identifier;
	}

	public function buffer_start()
	{
		ob_start();
	}

	public function buffer_end()
	{
		$html = ob_get_clean();
		echo $this->filter_notice_buffer((string) $html);
	}

	// Isolates every <div> in $html by tracking nesting depth via a stack (so
	// notices containing their own nested markup are captured whole), checks
	// the ones that look like a WordPress admin notice against the configured
	// rules, and strips out the ones that match.
	//
	// Notice divs are NOT assumed to sit at the top level: some plugins (most
	// notably WooCommerce, on its own admin/embedded pages) wrap the entire
	// admin_notices output in their own non-notice container div, e.g.
	// <div class="woocommerce-layout__notice-list-hide">...<div class="notice">
	// ...</div>...</div>. So every opening <div> is checked for the notice
	// classes, regardless of how deep it is nested; ranges that end up nested
	// inside one another (e.g. a matched notice containing its own nested
	// "notice"-classed markup) are merged before removal.
	private function filter_notice_buffer($html)
	{
		if($html === '' || empty($this->active_rules['results']) || strpos($html, '<div') === false) { return $html; }

		if(!preg_match_all('/<div\b[^>]*>|<\/div>/i', $html, $matches, PREG_OFFSET_CAPTURE)) { return $html; }

		$current_page = $this->current_page_identifier();
		$stack = [];
		$remove_ranges = [];

		foreach($matches[0] as $tag)
		{
			$tag_text = $tag[0];
			$tag_offset = $tag[1];
			$is_closing = (strtolower(substr($tag_text, 0, 2)) === '</');

			if(!$is_closing)
			{
				$marked = false;

				if(preg_match('/class\s*=\s*(["\'])(.*?)\1/i', $tag_text, $class_match))
				{
					$classes = preg_split('/\s+/', trim($class_match[2]));
					$marked = !empty(array_intersect($classes, $this->notice_classes));
				}

				$stack[] = ['start' => $tag_offset, 'marked' => $marked];
			}
			else
			{
				if(empty($stack)) { continue; }

				$entry = array_pop($stack);
				$block_end = $tag_offset + strlen($tag_text);

				if($entry['marked'])
				{
					$block = substr($html, $entry['start'], $block_end - $entry['start']);
					$text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($block)));

					if($text !== '' && $this->notice_matches_rules($text, $current_page))
					{
						$remove_ranges[] = [$entry['start'], $block_end];
					}
				}
			}
		}

		if(empty($remove_ranges)) { return $html; }

		// sort and merge overlapping/nested ranges so a matched notice that
		// contains another matched notice is not counted (and removed) twice
		usort($remove_ranges, function($a, $b) { return $a[0] <=> $b[0]; });

		$merged = [];
		foreach($remove_ranges as $range)
		{
			if(!empty($merged) && $range[0] <= $merged[count($merged) - 1][1])
			{
				$merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $range[1]);
			}
			else
			{
				$merged[] = $range;
			}
		}

		$result = '';
		$cursor = 0;
		foreach($merged as $range)
		{
			$result .= substr($html, $cursor, $range[0] - $cursor);
			$cursor = $range[1];
		}
		$result .= substr($html, $cursor);

		return $result;
	}

	// Whether a rule hides a notice with this text on the current admin page (for the admin
	// notices sent to WP Supra)
	public static function hides_text($text)
	{
		if(!self::$instance) { return false; }

		self::$instance->populate_active_rules();
		if(empty(self::$instance->active_rules['results'])) { return false; }

		return self::$instance->notice_matches_rules((string) $text, self::$instance->current_page_identifier());
	}

	private function notice_matches_rules($text, $current_page)
	{
		foreach($this->active_rules['results'] as $rule)
		{
			if($rule->page !== '' && $rule->page !== $current_page) { continue; }

			$needle = trim($rule->match_text);
			if($needle === '') { continue; }

			switch($rule->match_type)
			{
				case 'equals':
					if(mb_strtolower($text) === mb_strtolower($needle)) { return true; }
					break;
				case 'begins_with':
					if(mb_stripos($text, $needle) === 0) { return true; }
					break;
				case 'contains':
				default:
					if(mb_stripos($text, $needle) !== false) { return true; }
					break;
			}
		}

		return false;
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

		$tables[] = $wpdb->prefix.'support_wp_notice_hider';

		return $tables;
	}

	function support_wp_activate($network_wide)
	{
		global $wpdb;

		if(is_multisite() && $network_wide)
		{
			$this->create_network_tables();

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

		$table_name = $wpdb->prefix.'support_wp_notice_hider';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `$table_name` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`match_text` text NOT NULL,
			`match_type` varchar(20) NOT NULL DEFAULT 'contains',
			`page` varchar(191) NOT NULL DEFAULT '',
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate;";

		dbDelta($sql);
	}

	function create_network_tables()
	{
		global $wpdb;

		require_once ABSPATH.'wp-admin/includes/upgrade.php';

		$table_name = $wpdb->base_prefix.'support_wp_notice_hider_network';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `$table_name` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`match_text` text NOT NULL,
			`match_type` varchar(20) NOT NULL DEFAULT 'contains',
			`page` varchar(191) NOT NULL DEFAULT '',
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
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
			$this->delete_network_tables();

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
			$wpdb->prefix.'support_wp_notice_hider'
		]));
	}

	function delete_network_tables()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_notice_hider_network'
		]));
	}
}

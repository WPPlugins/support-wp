<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_NOTES
{
	private string $url = '';
	private string $table_name = '';

	public function __construct()
	{
		global $wpdb;

		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite() && is_network_admin()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		$this->table_name = $wpdb->prefix.'support_wp_notes';
		if(is_multisite() && is_network_admin()) { $this->table_name = $wpdb->base_prefix.'support_wp_multisite_notes'; }

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 1);
		add_action('support_wp_settings_tab_notes', [$this, 'support_wp_settings_tab_notes'], 2);
	
		// add multisite tab
		add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 2);
		add_action('support_wp_multisite_settings_tab_notes', [$this, 'support_wp_settings_tab_multisite_notes'], 1);

		// add / edit / delete note run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_note_add_update', [$this, 'wp_ajax_support_wp_note_add_update']);
		add_action('wp_ajax_support_wp_note_delete', [$this, 'wp_ajax_support_wp_note_delete']);

		// show notices
		add_action('admin_notices', [$this, 'admin_notices']);
		
		// show on admin update
		if(isset($_GET['support_wp']) && $_GET['support_wp'] === 'show_notices')
		{
			add_action('admin_notices', [$this, 'support_wp_show_notices']);
			add_action('network_admin_notices', [$this, 'support_wp_show_notices']);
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
		$tabs['notes'] = esc_html__('Notes & Hints', 'support-wp');
		return $tabs;
	}
	
	function support_wp_settings_tab_notes()
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Notes', 'support-wp').'</h2>';

			$this->show_all_notices(false);

			$supportWpHelper->modal_trigger_button(esc_html__('Add note', 'support-wp'), 'support_wp_note_add_update', 'support_wp_note_add_update');

		echo '</div>';
	}

	function support_wp_settings_tab_multisite_notes()
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Multisite Notes', 'support-wp').'</h2>';

			$this->show_all_notices(true);

			$supportWpHelper->modal_trigger_button(esc_html__('Add note', 'support-wp'), 'support_wp_note_add_update', 'support_wp_note_add_update');

		echo '</div>';
	}

	/* ============================================================
	 * Add / edit / delete note – rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_note_add_update()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_note_add_update');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_note_add_update();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-notes');
		}

		$this->render_note_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_note_delete()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_note_delete');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_note_delete();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-notes');
		}

		$this->render_note_delete_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function process_note_add_update()
	{
		global $wpdb;

		$support_wp_note_id = isset($_REQUEST['support_wp_note_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_id'])) : '';

		$support_wp_note = isset($_REQUEST['support_wp_note']) ? wp_kses_data(wp_unslash($_REQUEST['support_wp_note'])) : '';
		$support_wp_note_status = isset($_REQUEST['support_wp_note_status']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_status'])) : '';
		$support_wp_note_suppress = isset($_REQUEST['support_wp_note_suppress']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_suppress'])) : '';
		$support_wp_note_position = isset($_REQUEST['support_wp_note_position']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_position'])) : '';
		$support_wp_note_user_id = isset($_REQUEST['support_wp_note_user_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_user_id'])) : '';

		if(is_numeric($support_wp_note_id))
		{
			echo '<h2>'.esc_html__('Edit note', 'support-wp').'</h2>';

			$note = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$this->table_name,
				$support_wp_note_id
			]), OBJECT);

			if(!is_null($note))
			{
				$wpdb->update($this->table_name, [
					'note' => $support_wp_note,
					'status' => $support_wp_note_status,
					'suppress' => $support_wp_note_suppress,
					'position' => $support_wp_note_position,
					'user_id' => $support_wp_note_user_id,
					'user_id_updated' => get_current_user_id(),
					'time_updated' => current_time('mysql')
				], [
					'id' => $support_wp_note_id
				]);
				if(class_exists('SUPPORT_WP_REST')) { SUPPORT_WP_REST::push_site_notes(); }
			}

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Note has been successfully updated.', 'support-wp').'</div>';
		}
		else
		{
			echo '<h2>'.esc_html__('Add note', 'support-wp').'</h2>';

			$wpdb->insert($this->table_name, [
				'note' => $support_wp_note,
				'status' => $support_wp_note_status,
				'suppress' => $support_wp_note_suppress,
				'position' => $support_wp_note_position,
				'user_id' => $support_wp_note_user_id,
				'user_id_created' => get_current_user_id(),
				'time_created' => current_time('mysql')
			]);
			if(class_exists('SUPPORT_WP_REST')) { SUPPORT_WP_REST::push_site_notes(); }

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Note successfully added.', 'support-wp').'</div>';
		}
	}

	private function render_note_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_note_id = isset($_REQUEST['support_wp_note_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_id'])) : '';

		$support_wp_note_title = esc_html__('Add note', 'support-wp');
		$support_wp_note_button_text = esc_html__('Add', 'support-wp');
		$support_wp_note = '';
		$support_wp_note_status = 'default';
		// pre-select the suppress option when opened via a hint's "Hide" link (see SUPPORT_WP_HINTS)
		$support_wp_note_suppress = isset($_REQUEST['support_wp_note_suppress']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_suppress'])) : 'none';
		$support_wp_note_position = 'none';
		$support_wp_note_user_id = '0';

		if(is_numeric($support_wp_note_id))
		{
			$note = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
				$this->table_name,
				$support_wp_note_id
			]), OBJECT);

			if(!is_null($note))
			{
				$support_wp_note_title = esc_html__('Edit note', 'support-wp');
				$support_wp_note_button_text = esc_html__('Save', 'support-wp');
				$support_wp_note = $note->note;
				$support_wp_note_status = $note->status;
				$support_wp_note_suppress = $note->suppress;
				$support_wp_note_position = $note->position;
				$support_wp_note_user_id = $note->user_id;
			}
		}

		echo '<h2>'.esc_html($support_wp_note_title).'</h2>';

		$supportWpHelper->modal_form_open('support_wp_note_add_update', 'support_wp_note_add_update', [
			'support_wp_note_id' => $support_wp_note_id,
		]);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_note">'.esc_html__('Note', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<textarea id="support_wp_note" name="support_wp_note">'.esc_textarea($support_wp_note).'</textarea>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description"></span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_note_status">'.esc_html__('Status', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_note_status" name="support_wp_note_status">';
						echo '<option value="default" '.selected($support_wp_note_status, 'default', false).'>'.esc_html__('Default (gray)', 'support-wp').'</option>';
						echo '<option value="info" '.selected($support_wp_note_status, 'info', false).'>'.esc_html__('Information (blue)', 'support-wp').'</option>';
						echo '<option value="success" '.selected($support_wp_note_status, 'success', false).'>'.esc_html__('Successful (green)', 'support-wp').'</option>';
						echo '<option value="warning" '.selected($support_wp_note_status, 'warning', false).'>'.esc_html__('Warning (orange)', 'support-wp').'</option>';
						echo '<option value="error" '.selected($support_wp_note_status, 'error', false).'>'.esc_html__('Error (red)', 'support-wp').'</option>';
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('What color should the note be marked in the WordPress administration area? A visual aid can be useful for highlighting important notes.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_note_suppress">'.esc_html__('Suppress', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_note_suppress" name="support_wp_note_suppress">';
						echo '<option value="none" '.selected($support_wp_note_suppress, 'none', false).'>'.esc_html__('Suppress no hints', 'support-wp').'</option>';
						foreach(SUPPORT_WP_HINTS::get_labels() as $hint_id => $hint_label)
						{
							echo '<option value="'.esc_attr($hint_id).'" '.selected($support_wp_note_suppress, $hint_id, false).'>'.esc_html($hint_label).'</option>';
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Choose if you want to suppress a hint on the overview page, and which one.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_note_position">'.esc_html__('Position', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_note_position" name="support_wp_note_position">';
						echo '<option value="none" '.selected($support_wp_note_position, 'none', false).'>'.esc_html__('No additional display', 'support-wp').'</option>';
						echo '<optgroup label="'.esc_attr__('Updates', 'support-wp').'">';
							echo '<option value="update-plugins" '.selected($support_wp_note_position, 'update-plugins', false).'>'.esc_html__('Plugins', 'support-wp').'</option>';
							echo '<option value="update-themes" '.selected($support_wp_note_position, 'update-themes', false).'>'.esc_html__('Themes', 'support-wp').'</option>';
						echo '</optgroup>';
						echo '<optgroup label="'.esc_attr__('WooCommerce', 'support-wp').'">';
							echo '<option value="woocommerce-settings-general" '.selected($support_wp_note_position, 'woocommerce-settings-general', false).'>'.esc_html__('Settings > General', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-products" '.selected($support_wp_note_position, 'woocommerce-settings-products', false).'>'.esc_html__('Settings > Products', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-products-inventory" '.selected($support_wp_note_position, 'woocommerce-settings-products-inventory', false).'>'.esc_html__('Settings > Products > Inventory', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-products-downloadable" '.selected($support_wp_note_position, 'woocommerce-settings-products-downloadable', false).'>'.esc_html__('Settings > Products > Downloadable Products', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-products-download_urls" '.selected($support_wp_note_position, 'woocommerce-settings-products-download_urls', false).'>'.esc_html__('Settings > Products > Approved download directories', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-products-advanced" '.selected($support_wp_note_position, 'woocommerce-settings-products-advanced', false).'>'.esc_html__('Settings > Products > Advanced', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-shipping" '.selected($support_wp_note_position, 'woocommerce-settings-shipping', false).'>'.esc_html__('Settings > Shipping', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-shipping-options" '.selected($support_wp_note_position, 'woocommerce-settings-shipping-options', false).'>'.esc_html__('Settings > Shipping > Shipping settings', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-shipping-classes" '.selected($support_wp_note_position, 'woocommerce-settings-shipping-classes', false).'>'.esc_html__('Settings > Shipping > Classes', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-checkout" '.selected($support_wp_note_position, 'woocommerce-settings-checkout', false).'>'.esc_html__('Settings > Payments', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-account" '.selected($support_wp_note_position, 'woocommerce-settings-account', false).'>'.esc_html__('Settings > Accounts & Privacy', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-email" '.selected($support_wp_note_position, 'woocommerce-settings-email', false).'>'.esc_html__('Settings > Emails', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-integration" '.selected($support_wp_note_position, 'woocommerce-settings-integration', false).'>'.esc_html__('Settings > Integration', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-advanced" '.selected($support_wp_note_position, 'woocommerce-settings-advanced', false).'>'.esc_html__('Settings > Advanced', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-advanced-keys" '.selected($support_wp_note_position, 'woocommerce-settings-advanced-keys', false).'>'.esc_html__('Settings > Advanced > REST API', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-advanced-webhooks" '.selected($support_wp_note_position, 'woocommerce-settings-advanced-webhooks', false).'>'.esc_html__('Settings > Advanced > Webhooks', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-advanced-woocommerce_com" '.selected($support_wp_note_position, 'woocommerce-settings-advanced-woocommerce_com', false).'>'.esc_html__('Settings > Advanced > Woo.com', 'support-wp').'</option>';
							echo '<option value="woocommerce-settings-advanced-features" '.selected($support_wp_note_position, 'woocommerce-settings-advanced-features', false).'>'.esc_html__('Settings > Advanced > Features', 'support-wp').'</option>';
						echo '</optgroup>';
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Where would you like to display the note in the WordPress administration area? This allows important notes to be displayed in the right places.', 'support-wp').'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_note_user_id">'.esc_html__('User', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					$users = get_users([
						'role__in' => ['administrator', 'editor']
					]);
					echo '<select id="support_wp_note_user_id" name="support_wp_note_user_id">';
						echo '<option value="0" '.selected($support_wp_note_user_id, 'all', false).'>'.esc_html__('No restriction', 'support-wp').'</option>';
						if(isset($users) && is_array($users) && count($users) > 0)
						{
							foreach($users as $user)
							{
								echo '<option value="'.esc_attr($user->ID).'" '.selected($support_wp_note_user_id, $user->ID, false).'>'.esc_html($user->user_login).'</option>';
							}
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Would you like to restrict the display of additional notes to a specific user? Please note that even without additional restrictions, only users with the manage_options permission can see notes.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons($support_wp_note_button_text);
	}

	private function render_note_delete_form()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_note_id = isset($_REQUEST['support_wp_note_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_id'])) : '';

		$note = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$this->table_name,
			$support_wp_note_id
		]), OBJECT);

		if(is_null($note))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Note not available.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete note #%s?', 'support-wp'), esc_attr($support_wp_note_id)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html($note->note).'</p>';

		$supportWpHelper->modal_form_open('support_wp_note_delete', 'support_wp_note_delete', [
			'support_wp_note_id' => $support_wp_note_id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));
	}

	private function process_note_delete()
	{
		global $wpdb, $supportWpHelper;

		$support_wp_note_id = isset($_REQUEST['support_wp_note_id']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_note_id'])) : '';

		$note = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", [
			$this->table_name,
			$support_wp_note_id
		]), OBJECT);

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete note #%s?', 'support-wp'), esc_attr($support_wp_note_id)).'</h2>';

		if(is_null($note))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Note not available.', 'support-wp').'</div>';
		}
		else
		{
			$wpdb->update($this->table_name, [
				'user_id_updated' => get_current_user_id(),
				'time_updated' => current_time('mysql'),
				'is_deleted' => 'yes'
			], [
				'id' => $support_wp_note_id
			]);
			if(class_exists('SUPPORT_WP_REST')) { SUPPORT_WP_REST::push_site_notes(); }

			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Note #%s has been deleted', 'support-wp'), esc_attr($support_wp_note_id)).'</div>';
		}

	}

	function admin_notices()
	{
		if(current_user_can('manage_options') || current_user_can('manage_network_options'))
		{
			global $wpdb, $pagenow;

			$notes = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE is_deleted='no' ORDER BY time_created DESC", [
				$this->table_name
			]), OBJECT);

			if(isset($notes) && is_array($notes) && count($notes) > 0)
			{
				foreach($notes as $note)
				{
					// User restriction
					if(intval($note->user_id) === 0 || (intval($note->user_id) === get_current_user_id()))
					{
						// Plugins Update
						if($note->position === 'update-plugins' && ($pagenow === 'plugins.php' || $pagenow === 'update-core.php'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// Themes Update
						else if($note->position === 'update-themes' && ($pagenow === 'themes.php' || $pagenow === 'update-core.php'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce General
						else if($note->position === 'woocommerce-settings-general' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (!isset($_REQUEST['tab']) || empty($_REQUEST['tab'])) && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-general' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) & $_REQUEST['tab'] === 'general') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Products
						else if($note->position === 'woocommerce-settings-products' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'products') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-products-inventory' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'products') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'inventory'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-products-downloadable' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'products') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'downloadable'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-products-download_urls' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'products') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'download_urls'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-products-advanced' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'products') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'advanced'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Shipping
						else if($note->position === 'woocommerce-settings-shipping' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'shipping') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-shipping-options' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'shipping') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'options'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-shipping-classes' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'shipping') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'classes'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Checkout
						else if($note->position === 'woocommerce-settings-checkout' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'checkout') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Account
						else if($note->position === 'woocommerce-settings-account' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'account') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Email
						else if($note->position === 'woocommerce-settings-email' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'email') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Integration
						else if($note->position === 'woocommerce-settings-integration' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'integration') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						// WooCommerce Advanced
						else if($note->position === 'woocommerce-settings-advanced' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'advanced') && (!isset($_REQUEST['section']) || empty($_REQUEST['section'])))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-advanced-keys' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'advanced') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'keys'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-advanced-webhooks' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'advanced') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'webhooks'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-advanced-woocommerce_com' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'advanced') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'woocommerce_com'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
						else if($note->position === 'woocommerce-settings-advanced-features' && $pagenow === 'admin.php' && (isset($_REQUEST['page']) && $_REQUEST['page'] === 'wc-settings') && (isset($_REQUEST['tab']) && $_REQUEST['tab'] === 'advanced') && (isset($_REQUEST['section']) && $_REQUEST['section'] === 'features'))
						{
							$this->render_note_row($note, 'notice notice-'.esc_attr($note->status).' support-wp-notice-row', false);
						}
					}
				}
			}
		}
	}
	
	function support_wp_show_notices()
	{
		global $pagenow;
		
		if($pagenow === 'update-core.php')
		{
			echo '<div class="wrap">';
				echo '<h1>'.esc_html__('Notes', 'support-wp').'</h1>';
				$this->show_all_notices();
			echo '</div>';
		}
	}
	
	/**
	 * Renders a single note as a compact, single-line row with hover icons for details.
	 * Used both for the "Notes & Hints" list and for notes shown at an additional position.
	 */
	private function render_note_row($note, $notice_classes, $show_buttons = true)
	{
		global $supportWpHelper;

		echo '<div class="'.esc_attr($notice_classes).'">';

			echo '<div class="support-wp-notice-row-text" title="'.esc_attr($note->note).'">'.esc_html($note->note).'</div>';

			echo '<div class="support-wp-notice-row-icons">';

				if($note->position !== 'none')
				{
					echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Output at the following position: %s', 'support-wp'), $note->position)).'">';
						echo '<span class="dashicons dashicons-location-alt" aria-hidden="true"></span>';
					echo '</span>';
				}

				if($note->suppress !== 'none')
				{
					echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Suppresses the following hints: %s', 'support-wp'), $note->suppress)).'">';
						echo '<span class="dashicons dashicons-hidden" aria-hidden="true"></span>';
					echo '</span>';
				}

				$user_created = get_user_by('id', $note->user_id_created);
				$user_login_name_created = isset($user_created->user_login) ? $user_created->user_login : esc_html__('deleted user', 'support-wp');
				echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Added on %1$s by %2$s', 'support-wp'), date_i18n('j. F Y - H:i', strtotime($note->time_created)), $user_login_name_created)).'">';
					echo '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>';
				echo '</span>';

				if(intval($note->user_id_updated) > 0)
				{
					$user_updated = get_user_by('id', $note->user_id_updated);
					$user_login_name_updated = isset($user_updated->user_login) ? $user_updated->user_login : esc_html__('deleted user', 'support-wp');
					echo '<span class="support-wp-notice-icon" tabindex="0" aria-label="'.esc_attr(sprintf(esc_html__('Last updated on %1$s by %2$s', 'support-wp'), date_i18n('j. F Y - H:i', strtotime($note->time_updated)), $user_login_name_updated)).'">';
						echo '<span class="dashicons dashicons-update" aria-hidden="true"></span>';
					echo '</span>';
				}

			echo '</div>';

			if($show_buttons)
			{
				echo '<div class="support-wp-notice-row-buttons">';
					$supportWpHelper->modal_trigger_button(esc_html__('Edit note', 'support-wp'), 'support_wp_note_add_update', 'support_wp_note_add_update', 'button button-secondary', ['support_wp_note_id' => (string) $note->id]);
					$supportWpHelper->modal_trigger_button(esc_html__('Delete note', 'support-wp'), 'support_wp_note_delete', 'support_wp_note_delete', 'button button-secondary', ['support_wp_note_id' => (string) $note->id]);
				echo '</div>';
			}
			else
			{
				echo '<div class="support-wp-notice-row-buttons">';
					echo '<a href="'.esc_url($this->url.'#support-wp-tab-notes').'" class="button button-secondary">'.esc_html__('Manage notices', 'support-wp').'</a>';
				echo '</div>';
			}

		echo '</div>';
	}

	private function show_all_notices($network = false)
	{
		global $wpdb;

		$notes = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE is_deleted='no' ORDER BY time_created DESC", [
			$this->table_name
		]), OBJECT);

		if(isset($notes) && is_array($notes) && count($notes) > 0)
		{
			foreach($notes as $note)
			{
				$this->render_note_row($note, 'support-wp-notice support-wp-notice-'.esc_attr($note->status).' support-wp-notice-row', true);
			}
		}
		else
		{
			echo '<p>'.esc_html__('No notes have been made yet.', 'support-wp').'</p>';
		}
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
		
		$tables[] = $wpdb->prefix.'support_wp_notes';
		
		return $tables;
	}
	
	function support_wp_activate($network_wide)
	{
		global $wpdb;
		
		if(is_multisite() && $network_wide)
		{
			$this->create_multisite_tables();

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
		
		$table_name = $wpdb->prefix.'support_wp_notes';
		$charset_collate = $wpdb->get_charset_collate();
		
		$sql = "CREATE TABLE `$table_name` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`note` text NOT NULL,
			`status` varchar(256) NOT NULL,
			`suppress` varchar(256) NOT NULL,
			`position` varchar(256) NOT NULL,
			`user_id` int(11) DEFAULT 0 NOT NULL,
			`user_id_created` int(11) DEFAULT 0 NOT NULL,
			`user_id_updated` int(11) DEFAULT 0 NOT NULL,
			`time_created` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`time_updated` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`is_deleted` varchar(3) DEFAULT 'no' NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate;";
		
		dbDelta($sql);
	}

	function create_multisite_tables()
	{
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name = $wpdb->base_prefix.'support_wp_multisite_notes';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id int(11) NOT NULL AUTO_INCREMENT,
			note text NOT NULL,
			status varchar(256) NOT NULL,
			suppress varchar(256) NOT NULL,
			position varchar(256) NOT NULL,
			user_id int(11) DEFAULT 0 NOT NULL,
			user_id_created int(11) DEFAULT 0 NOT NULL,
			user_id_updated int(11) DEFAULT 0 NOT NULL,
			time_created datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			time_updated datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			is_deleted varchar(3) DEFAULT 'no' NOT NULL,
			PRIMARY KEY(id)
		) $charset_collate;";

		dbDelta($sql);
	}
	
	function support_wp_uninstall()
	{
		global $wpdb;
		
		if(is_multisite())
		{
			$this->delete_multisite_tables();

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
			$wpdb->prefix.'support_wp_notes'
		]));
	}

	function delete_multisite_tables()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_multisite_notes'
		]));
	}
}

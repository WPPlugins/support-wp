<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Temporary Login: creates a self-contained, dedicated administrator account
 * (never an existing one) with its own auto-login link, so support staff or an
 * external developer can be given quick access without sharing real credentials.
 *
 * - The link itself is the only secret: get_temp_login_url() is built from the
 *   user id plus a random token stored in user_meta (support_wp_temp_login_token).
 *   Anyone who has it is logged in as that account, no password involved -
 *   share it like you would a password.
 * - Not single-use on purpose: the same link keeps working until it expires or
 *   is revoked, so it can be reused across a support session.
 * - Every temp account is flagged via the support_wp_temp_login user_meta key;
 *   only users carrying that flag are ever listed, extended, revoked or swept
 *   up by the cleanup cron - real accounts are never touched by this module.
 */
class SUPPORT_WP_TEMP_LOGIN
{
	const VALIDITY_OPTIONS = [3, 5, 7, 14];
	const CLEANUP_HOOK = 'support_wp_temp_login_cleanup';

	public function __construct()
	{
		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 5);
		add_action('support_wp_settings_tab_temp_login', [$this, 'support_wp_settings_tab_temp_login']);

		// create / extend / revoke run as ajax modals
		add_action('wp_ajax_support_wp_temp_login_create', [$this, 'wp_ajax_support_wp_temp_login_create']);
		add_action('wp_ajax_support_wp_temp_login_extend', [$this, 'wp_ajax_support_wp_temp_login_extend']);
		add_action('wp_ajax_support_wp_temp_login_revoke', [$this, 'wp_ajax_support_wp_temp_login_revoke']);

		// expired accounts are removed by cron, links are never invalidated early
		add_action(self::CLEANUP_HOOK, [$this, 'cleanup_expired']);

		// schedule / unschedule the cleanup, and sweep on uninstall
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}

	function support_wp_tabs($tabs)
	{
		$tabs['temp_login'] = esc_html__('Temporary Login', 'support-wp');

		return $tabs;
	}

	function support_wp_settings_tab_temp_login()
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Temporary Login', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('Temporary Admin User creates a time-limited administrator account that can be shared with external support providers for troubleshooting purposes. The account expires automatically and is removed once the configured access period has ended.', 'support-wp').'</p>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_temp_login_create">'.esc_html__('Temporary Login', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					$supportWpHelper->modal_trigger_button(esc_html__('Create temporary login', 'support-wp'), 'support_wp_temp_login_create', 'support_wp_temp_login_create');
				echo '</div>';
			echo '</div>';

			echo '<div style="margin-top:16px;">';
				$this->render_temp_login_list();
			echo '</div>';

		echo '</div>';
	}

	private function render_temp_login_list()
	{
		$users = $this->get_temp_login_users();

		if(count($users) === 0)
		{
			echo '<p>'.esc_html__('No temporary logins have been created yet.', 'support-wp').'</p>';
			return;
		}

		foreach($users as $user)
		{
			$this->render_temp_login_row($user);
		}
	}

	private function render_temp_login_row($user)
	{
		global $supportWpHelper;

		$token = (string) get_user_meta($user->ID, 'support_wp_temp_login_token', true);
		$created = (int) get_user_meta($user->ID, 'support_wp_temp_login_created', true);
		$expires = (int) get_user_meta($user->ID, 'support_wp_temp_login_expires', true);
		$created_by = (int) get_user_meta($user->ID, 'support_wp_temp_login_created_by', true);

		$creator = $created_by > 0 ? get_user_by('id', $created_by) : false;
		$creator_name = $creator ? $creator->user_login : esc_html__('deleted user', 'support-wp');

		$is_expired = $expires > 0 && time() > $expires;
		$link = SUPPORT_WP_REST::get_temp_login_url($user->ID, $token);
		$field_id = 'support_wp_temp_login_link_'.$user->ID;

		echo '<div class="support-wp-notice support-wp-notice-'.($is_expired ? 'warning' : 'default').' support-wp-notice-row" style="display:block;">';

			echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">';
				echo '<strong>'.esc_html($user->user_login).'</strong>';
				echo '<span class="support-wp-description">';
					echo sprintf(esc_html__('Created on %1$s by %2$s', 'support-wp'), esc_html(date_i18n('j. F Y - H:i', $created)), esc_html($creator_name));
					echo ' &middot; ';
					if($is_expired)
					{
						echo '<strong>'.esc_html__('Expired, will be removed automatically', 'support-wp').'</strong>';
					}
					else
					{
						echo sprintf(esc_html__('Valid until %s', 'support-wp'), esc_html(date_i18n('j. F Y - H:i', $expires)));
					}
				echo '</span>';
			echo '</div>';

			echo '<div style="margin-top:8px;">';
				echo '<input type="text" id="'.esc_attr($field_id).'" value="'.esc_attr($link).'" class="large-text" readonly>';
			echo '</div>';

			echo '<div class="support-wp-notice-row-buttons" style="margin-top:8px;">';
				echo '<button type="button" class="button button-secondary" data-support-wp-copy="#'.esc_attr($field_id).'">'.esc_html__('Copy link', 'support-wp').'</button>';
				$supportWpHelper->modal_trigger_button(esc_html__('Extend', 'support-wp'), 'support_wp_temp_login_extend', 'support_wp_temp_login_extend', 'button button-secondary', ['support_wp_temp_login_user_id' => (string) $user->ID]);
				$supportWpHelper->modal_trigger_button(esc_html__('Revoke', 'support-wp'), 'support_wp_temp_login_revoke', 'support_wp_temp_login_revoke', 'button button-secondary', ['support_wp_temp_login_user_id' => (string) $user->ID]);
			echo '</div>';

		echo '</div>';
	}

	/* ============================================================
	 * Create / extend / revoke - rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_temp_login_create()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_temp_login_create');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_temp_login_create();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-temp_login');
		}

		$this->render_temp_login_create_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_temp_login_extend()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_temp_login_extend');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_temp_login_extend();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-temp_login');
		}

		$this->render_temp_login_extend_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_temp_login_revoke()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_temp_login_revoke');

		ob_start();
		if($supportWpHelper->modal_is_submit())
		{
			$this->process_temp_login_revoke();
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-temp_login');
		}

		$this->render_temp_login_revoke_form();
		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function render_temp_login_create_form()
	{
		global $supportWpHelper;

		echo '<h2>'.esc_html__('Create temporary login', 'support-wp').'</h2>';
		echo '<p class="support-wp-description">'.esc_html__('This creates a new administrator account with its own auto-login link. The link needs no password and logs the visitor in directly - treat it like a password and only share it with people you trust.', 'support-wp').'</p>';

		$supportWpHelper->modal_form_open('support_wp_temp_login_create', 'support_wp_temp_login_create');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_temp_login_validity">'.esc_html__('Valid for', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_temp_login_validity" name="support_wp_temp_login_validity">';
						foreach(self::VALIDITY_OPTIONS as $days)
						{
							echo '<option value="'.esc_attr($days).'" '.selected($days, 7, false).'>'.sprintf(esc_html__('%d days', 'support-wp'), $days).'</option>';
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('After this period the account is removed automatically.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Create', 'support-wp'));
	}

	private function process_temp_login_create()
	{
		$days = isset($_REQUEST['support_wp_temp_login_validity']) ? (int) $_REQUEST['support_wp_temp_login_validity'] : 7;
		if(!in_array($days, self::VALIDITY_OPTIONS, true)) { $days = 7; }

		echo '<h2>'.esc_html__('Temporary login created', 'support-wp').'</h2>';

		$login = $this->generate_unique_login();

		// a strong random password is set even though the link itself never uses it,
		// so the account cannot be reached through the normal login form either
		$user_id = wp_insert_user([
			'user_login' => $login,
			'user_pass' => wp_generate_password(64, true, true),
			// example.com is reserved for documentation (RFC 2606) and never delivers
			// mail, so "lost password" on this account can never be abused
			'user_email' => $login.'@example.com',
			'display_name' => sprintf(esc_html__('Temporary Access (%s)', 'support-wp'), date_i18n('j. F Y')),
			'role' => 'administrator',
		]);

		if(is_wp_error($user_id))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($user_id->get_error_message()).'</div>';
			return;
		}

		$token = wp_generate_password(48, false, false);
		$now = time();

		update_user_meta($user_id, 'support_wp_temp_login', '1');
		update_user_meta($user_id, 'support_wp_temp_login_token', $token);
		update_user_meta($user_id, 'support_wp_temp_login_created', $now);
		update_user_meta($user_id, 'support_wp_temp_login_expires', $now + ($days * DAY_IN_SECONDS));
		update_user_meta($user_id, 'support_wp_temp_login_created_by', get_current_user_id());

		echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The temporary administrator account has been created. Copy its link from the list below.', 'support-wp').'</div>';
	}

	private function render_temp_login_extend_form()
	{
		global $supportWpHelper;

		$user_id = isset($_REQUEST['support_wp_temp_login_user_id']) ? (int) $_REQUEST['support_wp_temp_login_user_id'] : 0;
		$user = $this->get_temp_login_user($user_id);

		if(!$user)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This temporary login no longer exists.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Extend %s', 'support-wp'), esc_html($user->user_login)).'</h2>';

		$supportWpHelper->modal_form_open('support_wp_temp_login_extend', 'support_wp_temp_login_extend', [
			'support_wp_temp_login_user_id' => (string) $user_id,
		]);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_temp_login_extend_by">'.esc_html__('Extend by', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<select id="support_wp_temp_login_extend_by" name="support_wp_temp_login_extend_by">';
						foreach(self::VALIDITY_OPTIONS as $days)
						{
							echo '<option value="'.esc_attr($days).'" '.selected($days, 7, false).'>'.sprintf(esc_html__('%d days', 'support-wp'), $days).'</option>';
						}
					echo '</select>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Added on top of the current expiry (or from now, if it already expired). The link itself does not change.', 'support-wp').'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Extend', 'support-wp'));
	}

	private function process_temp_login_extend()
	{
		$user_id = isset($_REQUEST['support_wp_temp_login_user_id']) ? (int) $_REQUEST['support_wp_temp_login_user_id'] : 0;
		$days = isset($_REQUEST['support_wp_temp_login_extend_by']) ? (int) $_REQUEST['support_wp_temp_login_extend_by'] : 7;
		if(!in_array($days, self::VALIDITY_OPTIONS, true)) { $days = 7; }

		$user = $this->get_temp_login_user($user_id);

		echo '<h2>'.esc_html__('Extend temporary login', 'support-wp').'</h2>';

		if(!$user)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This temporary login no longer exists.', 'support-wp').'</div>';
			return;
		}

		$current_expires = (int) get_user_meta($user_id, 'support_wp_temp_login_expires', true);
		$base = max($current_expires, time());
		update_user_meta($user_id, 'support_wp_temp_login_expires', $base + ($days * DAY_IN_SECONDS));

		echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('%s has been extended.', 'support-wp'), esc_html($user->user_login)).'</div>';
	}

	private function render_temp_login_revoke_form()
	{
		global $supportWpHelper;

		$user_id = isset($_REQUEST['support_wp_temp_login_user_id']) ? (int) $_REQUEST['support_wp_temp_login_user_id'] : 0;
		$user = $this->get_temp_login_user($user_id);

		if(!$user)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This temporary login no longer exists.', 'support-wp').'</div>';
			return;
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to revoke %s?', 'support-wp'), esc_html($user->user_login)).'</h2>';
		echo '<p class="support-wp-description">'.esc_html__('The account and its login link are deleted immediately and cannot be restored. Any content it created is kept and reassigned to whoever created this temporary login (or to you, if that account no longer exists).', 'support-wp').'</p>';

		$supportWpHelper->modal_form_open('support_wp_temp_login_revoke', 'support_wp_temp_login_revoke', [
			'support_wp_temp_login_user_id' => (string) $user_id,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Revoke', 'support-wp'));
	}

	private function process_temp_login_revoke()
	{
		$user_id = isset($_REQUEST['support_wp_temp_login_user_id']) ? (int) $_REQUEST['support_wp_temp_login_user_id'] : 0;
		$user = $this->get_temp_login_user($user_id);

		echo '<h2>'.esc_html__('Revoke temporary login', 'support-wp').'</h2>';

		if(!$user)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This temporary login no longer exists.', 'support-wp').'</div>';
			return;
		}

		$this->delete_temp_login_user($user_id, $this->get_temp_login_reassign_target($user_id, true));

		echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('%s has been revoked. Any content it created has been kept and reassigned.', 'support-wp'), esc_html($user->user_login)).'</div>';
	}

	/* ============================================================
	 * Shared lookups
	 * ============================================================ */

	// Only ever returns a user actually flagged by this module, so extend/revoke
	// (and the cleanup cron) can never reach a real, unrelated account.
	private function get_temp_login_user($user_id)
	{
		if($user_id <= 0) { return null; }

		$user = get_user_by('id', $user_id);
		if(!$user) { return null; }

		if(get_user_meta($user_id, 'support_wp_temp_login', true) !== '1') { return null; }

		return $user;
	}

	private function get_temp_login_users()
	{
		$users = get_users([
			'meta_key' => 'support_wp_temp_login',
			'meta_value' => '1',
			'orderby' => 'ID',
			'order' => 'DESC',
		]);

		return is_array($users) ? $users : [];
	}

	private function generate_unique_login()
	{
		do
		{
			$login = 'temp-admin-'.substr(bin2hex(random_bytes(4)), 0, 8);
		}
		while(username_exists($login));

		return $login;
	}

	// Removes a temp login account for good. On multisite wp_delete_user()
	// only removes the account from this site: the network account and its
	// (network wide) user meta would survive, so the login link would keep
	// working. Drop the login meta and delete the network account once it no
	// longer belongs to any site.
	private function delete_temp_login_user($user_id, $reassign)
	{
		require_once ABSPATH.'wp-admin/includes/user.php';

		wp_delete_user($user_id, $reassign);

		if(is_multisite() && get_user_by('id', $user_id))
		{
			delete_user_meta($user_id, 'support_wp_temp_login');
			delete_user_meta($user_id, 'support_wp_temp_login_token');
			delete_user_meta($user_id, 'support_wp_temp_login_expires');
			delete_user_meta($user_id, 'support_wp_temp_login_created_by');

			if(empty(get_blogs_of_user($user_id)))
			{
				require_once ABSPATH.'wp-admin/includes/ms.php';
				wpmu_delete_user($user_id);
			}
		}
	}

	// wp_delete_user($id) with no second argument deletes every post and
	// attachment (files included) authored by that user instead of just
	// removing the account - a temp login that was used to upload media or
	// write a post would take that content down with it. Passing an explicit
	// reassign target (even 0) always takes the "reassign authorship" branch
	// in core instead, so content survives the account being revoked/expired.
	private function get_temp_login_reassign_target($temp_user_id, $prefer_current_user = false)
	{
		$created_by = (int) get_user_meta($temp_user_id, 'support_wp_temp_login_created_by', true);
		if($created_by > 0 && $created_by !== (int) $temp_user_id && get_user_by('id', $created_by))
		{
			return $created_by;
		}

		if($prefer_current_user)
		{
			$current = get_current_user_id();
			if($current > 0 && $current !== (int) $temp_user_id)
			{
				return $current;
			}
		}

		// last resort: any other real administrator, never another temp login account
		$exclude = wp_list_pluck($this->get_temp_login_users(), 'ID');
		$exclude[] = $temp_user_id;

		$admins = get_users([
			'role' => 'administrator',
			'exclude' => $exclude,
			'number' => 1,
			'orderby' => 'ID',
			'order' => 'ASC',
			'fields' => 'ID',
		]);

		return !empty($admins) ? (int) $admins[0] : 0;
	}

	/* ============================================================
	 * Cleanup cron: expired links are never invalidated on the spot,
	 * a twice-daily sweep removes the accounts once they are past
	 * their expiry instead.
	 * ============================================================ */

	function cleanup_expired()
	{
		$users = get_users([
			'meta_key' => 'support_wp_temp_login',
			'meta_value' => '1',
			'fields' => 'ID',
		]);

		if(!is_array($users) || count($users) === 0) { return; }

		$now = time();
		foreach($users as $user_id)
		{
			$expires = (int) get_user_meta($user_id, 'support_wp_temp_login_expires', true);
			if($expires > 0 && $now > $expires)
			{
				$this->delete_temp_login_user($user_id, $this->get_temp_login_reassign_target($user_id, false));
			}
		}
	}

	function support_wp_activate($network_wide)
	{
		if(!wp_next_scheduled(self::CLEANUP_HOOK))
		{
			wp_schedule_event(time(), 'twicedaily', self::CLEANUP_HOOK);
		}
	}

	function support_wp_deactivate($network_wide)
	{
		wp_clear_scheduled_hook(self::CLEANUP_HOOK);
	}

	function support_wp_uninstall()
	{
		$this->revoke_all();

		wp_clear_scheduled_hook(self::CLEANUP_HOOK);
	}

	// The temp login accounts for the preview of "remove our access" in the panel's maintenance flows
	public function list_logins()
	{
		$list = [];

		foreach($this->get_temp_login_users() as $user)
		{
			$list[] = [
				'id' => (int) $user->ID,
				'login' => $user->user_login,
				'expires' => (int) get_user_meta($user->ID, 'support_wp_temp_login_expires', true),
			];
		}

		return $list;
	}

	// Removes the given temp login accounts, the others stay; returns how many were removed
	public function revoke_ids(array $ids)
	{
		$ids = array_map('intval', $ids);
		$removed = 0;

		foreach($this->get_temp_login_users() as $user)
		{
			if(!in_array((int) $user->ID, $ids, true))
			{
				continue;
			}

			$this->delete_temp_login_user($user->ID, $this->get_temp_login_reassign_target($user->ID, true));
			$removed++;
		}

		return $removed;
	}

	// Removes every temp login account (uninstall); returns how many were removed
	public function revoke_all()
	{
		$users = $this->get_temp_login_users();

		foreach($users as $user)
		{
			$this->delete_temp_login_user($user->ID, $this->get_temp_login_reassign_target($user->ID, true));
		}

		return count($users);
	}
}

<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Emailit: the website sends with FluentSMTP over Emailit's SMTP relay. WP Supra reads the
 * delivery with its own key and stores a summary (emails per status of the last days, DNS state
 * of the sending domains); the plugin shows that summary on the statistics page and keeps no
 * Emailit key. Recipients and subjects stay in WP Supra.
 */
class SUPPORT_WP_EMAILIT
{
	const DELIVERED = ['delivered', 'loaded', 'clicked'];
	const NOT_DELIVERED = ['bounced', 'failed', 'rejected', 'held', 'complained'];

	public function __construct()
	{
		// register dashboard widgets
		// a tab of Statistics (SUPPORT_WP_DASHBOARD::render_widgets())
		add_filter('support_wp_dashboard_sections', function($sections) { $sections['emailit'] = ['label' => esc_html__('Emails', 'support-wp'), 'callback' => [$this, 'add_dashboard_widgets'], 'order' => 6]; return $sections; });

		// register ajax actions for dashboard widgets
		add_action('wp_ajax_support_wp_dashboard_widget_emailit_delivery', [$this, 'wp_ajax_support_wp_dashboard_widget_emailit_delivery']);
		add_action('wp_ajax_support_wp_dashboard_widget_emailit_domains', [$this, 'wp_ajax_support_wp_dashboard_widget_emailit_domains']);
	}

	// FluentSMTP is active and one of its connections goes over Emailit
	static function is_emailit_enabled()
	{
		require_once ABSPATH.'wp-admin/includes/plugin.php';
		if(!is_plugin_active('fluent-smtp/fluent-smtp.php')) { return false; }

		$settings = get_option('fluentmail-settings');
		foreach((array) (is_array($settings) ? ($settings['connections'] ?? []) : []) as $connection)
		{
			$provider_settings = is_array($connection['provider_settings'] ?? null) ? $connection['provider_settings'] : [];
			if(stripos((string) ($provider_settings['host'] ?? ''), 'emailit') !== false || stripos((string) ($provider_settings['provider'] ?? ''), 'emailit') !== false)
			{
				return true;
			}
		}

		return false;
	}

	function add_dashboard_widgets()
	{
		if(current_user_can('manage_options') && self::is_emailit_enabled())
		{
			echo '<h2>'.esc_html__('Emailit', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-2">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget('delivery');
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget('domains');
				echo '</div>';
			echo '</div>';
		}
	}

	private function support_wp_dashboard_widget($widget)
	{
		$action = 'support_wp_dashboard_widget_emailit_'.$widget;

		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-emailit-'.esc_attr($widget).'-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "'.esc_attr($action).'", "_support_wp_nonce": "'.esc_attr(wp_create_nonce($action)).'" }\'>';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}

	function wp_ajax_support_wp_dashboard_widget_emailit_delivery()
	{
		$this->ajax_widget('delivery');
	}

	function wp_ajax_support_wp_dashboard_widget_emailit_domains()
	{
		$this->ajax_widget('domains');
	}

	private function ajax_widget($widget)
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_emailit_'.$widget))
				{
					$stats = SUPPORT_WP_MONITORING::get_app_stats('emailit');
					if($widget === 'delivery') { self::render_delivery($stats); }
					else { self::render_domains($stats); }
				}
				$data = ob_get_contents();
			ob_end_clean();

			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-emailit-'.$widget.'-result',
				'data' => $data
			]));
		}
	}

	private static function render_delivery($stats)
	{
		global $supportWpHelper;

		$days = is_array($stats) && isset($stats['windowDays']) ? (int) $stats['windowDays'] : 7;

		echo '<p class="support-wp-widget-title">'.esc_html__('Emailit / Email delivery', 'support-wp').'</p>';
		echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('Emails of the last %s days', 'support-wp'), esc_html($days)).'</p>';

		if(is_wp_error($stats))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($stats->get_error_message()).'</div>';
			return;
		}

		if(!empty($stats['error']))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($stats['error']).'</div>';
		}

		if(($stats['status'] ?? '') === 'no_domain')
		{
			echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('The sending domain is not set up in Emailit.', 'support-wp').'</div>';
			return;
		}

		$counts = is_array($stats['counts'] ?? null) ? $stats['counts'] : [];
		$sum = function($statuses) use ($counts)
		{
			$total = 0;
			foreach($statuses as $status) { $total += (int) ($counts[$status] ?? 0); }
			return $total;
		};
		$total = (int) ($stats['total'] ?? 0);

		echo '<div class="support-wp-chart">';
			echo '<div class="support-wp-chart-widget">
				<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize($total)).(!empty($stats['truncated']) ? '+' : '').'</span></div>
				<p class="support-wp-chart-widget-description">'.esc_html__('Emails sent', 'support-wp').'</p>
			</div>';
			echo '<div class="support-wp-chart-widget">
				<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize($sum(self::DELIVERED))).'</span></div>
				<p class="support-wp-chart-widget-description">'.esc_html__('Delivered', 'support-wp').'</p>
			</div>';
			echo '<div class="support-wp-chart-widget">
				<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize($sum(self::NOT_DELIVERED))).'</span></div>
				<p class="support-wp-chart-widget-description">'.esc_html__('Not delivered', 'support-wp').'</p>
			</div>';
		echo '</div>';

		if(count($counts) > 0)
		{
			arsort($counts);
			echo '<table class="support-wp-table striped">';
				echo '<tr>';
					echo '<th>'.esc_html__('Status', 'support-wp').'</th>';
					echo '<th style="width:30%; text-align:right;">'.esc_html__('Emails', 'support-wp').'</th>';
				echo '</tr>';
				foreach($counts as $status => $count)
				{
					echo '<tr>';
						echo '<td>'.esc_html(ucfirst((string) $status)).'</td>';
						echo '<td style="text-align:right;">'.esc_html(number_format_i18n((int) $count)).'</td>';
					echo '</tr>';
				}
			echo '</table>';
		}
		else
		{
			echo '<p>'.esc_html__('No emails were sent in this period.', 'support-wp').'</p>';
		}

		if(!empty($stats['lastEmailAt']))
		{
			echo '<p class="support-wp-description">'.sprintf(esc_html__('Last email: %s', 'support-wp'), esc_html(wp_date(get_option('date_format').' '.get_option('time_format'), strtotime($stats['lastEmailAt'])))).'</p>';
		}
	}

	private static function render_domains($stats)
	{
		echo '<p class="support-wp-widget-title">'.esc_html__('Emailit / Sending domains', 'support-wp').'</p>';
		echo '<p class="support-wp-widget-description">'.esc_html__('Verification and DNS records of the sending domains', 'support-wp').'</p>';

		if(is_wp_error($stats))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($stats->get_error_message()).'</div>';
			return;
		}

		$domains = is_array($stats['domains'] ?? null) ? $stats['domains'] : [];
		if(count($domains) === 0)
		{
			echo '<p>'.esc_html__('No sending domain found.', 'support-wp').'</p>';
			return;
		}

		$state = function($value)
		{
			if($value === 'ok') { return esc_html__('OK', 'support-wp'); }
			if($value === 'missing') { return esc_html__('Missing', 'support-wp'); }
			if($value === 'invalid') { return esc_html__('Invalid', 'support-wp'); }
			return '–';
		};

		echo '<table class="support-wp-table striped">';
			echo '<tr>';
				echo '<th>'.esc_html__('Domain', 'support-wp').'</th>';
				echo '<th>'.esc_html__('Verified', 'support-wp').'</th>';
				echo '<th>SPF</th>';
				echo '<th>DKIM</th>';
				echo '<th>DMARC</th>';
			echo '</tr>';
			foreach($domains as $domain)
			{
				$verified = empty($domain['found'])
					? esc_html__('Not in Emailit', 'support-wp')
					: (($domain['verificationStatus'] ?? '') === 'verified' ? esc_html__('Yes', 'support-wp') : esc_html__('No', 'support-wp'));

				echo '<tr>';
					echo '<td>'.esc_html($domain['name'] ?? '').'</td>';
					echo '<td>'.esc_html($verified).'</td>';
					echo '<td>'.esc_html($state($domain['spf'] ?? null)).'</td>';
					echo '<td>'.esc_html($state($domain['dkim'] ?? null)).'</td>';
					echo '<td>'.esc_html($state($domain['dmarc'] ?? null)).'</td>';
				echo '</tr>';
			}
		echo '</table>';
	}
}

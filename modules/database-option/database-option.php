<?php

if(!defined('ABSPATH')) { exit; }

require_once __DIR__.'/collector.php';
require_once __DIR__.'/analyzer.php';

/**
 * Option Analytics: which options are read how often, which are missing,
 * which are autoloaded without being used - always on, from a small sample
 * of the requests (SUPPORT_WP_OPTION_COLLECTOR), evaluated weekly
 * (SUPPORT_WP_OPTION_ANALYZER). In mode 'prime' the often read options are
 * loaded early with one query instead of one query each.
 *
 * The module only recommends autoload changes, it never changes options.
 * Single sites only (WordPress 6.6+). The Supra Panel gets the report as
 * inventory section "options" and can switch the mode.
 */
class SUPPORT_WP_DATABASE_OPTION
{
	private const LEGACY_TABLE = 'support_wp_info_database_option';
	private const TAB_HASH = '#support-wp-tab-database_option';

	public function __construct()
	{
		// former options of the expensive full capture (until version 153)
		add_filter('support_wp_deprecated_options', [$this, 'deprecated_options']);

		// create or delete the table, the state and the cron event
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);

		if(is_multisite())
		{
			return;
		}

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 12);
		add_action('support_wp_settings_tab_database_option', [$this, 'support_wp_settings_tab_database_option'], 1);

		// actions as ajax modals
		add_action('wp_ajax_support_wp_options_mode', [$this, 'wp_ajax_support_wp_options_mode']);
		add_action('wp_ajax_support_wp_options_analyze', [$this, 'wp_ajax_support_wp_options_analyze']);
		add_action('wp_ajax_support_wp_options_clear', [$this, 'wp_ajax_support_wp_options_clear']);

		if(!SUPPORT_WP_OPTION_COLLECTOR::is_supported())
		{
			return;
		}

		// sampling and priming are a part of the shared mu-plugin loader
		add_filter('support_wp_early_features', [$this, 'early_features']);

		// fallback without the loader: from here on
		if(self::is_collecting() && !defined('SUPPORT_WP_OPTIONS_EARLY'))
		{
			require_once __DIR__.'/early.php';
		}

		// weekly analysis
		add_action(SUPPORT_WP_OPTION_ANALYZER::CRON_HOOK, [SUPPORT_WP_OPTION_ANALYZER::class, 'run_cron']);
		add_action('init', [self::class, 'schedule']);
	}

	function deprecated_options($options)
	{
		$options[] = 'support_wp_query_analytics_option';
		$options[] = 'support_wp_query_analytics_option_start';
		$options[] = 'support_wp_query_analytics_option_end';

		return $options;
	}

	function early_features($features)
	{
		if(self::is_collecting())
		{
			$features[] = 'options';
		}

		return $features;
	}

	public static function schedule()
	{
		$scheduled = wp_next_scheduled(SUPPORT_WP_OPTION_ANALYZER::CRON_HOOK);

		if(self::is_collecting() && !$scheduled)
		{
			// the first analysis after a day, so the sampling divisors adapt early
			wp_schedule_event(time() + DAY_IN_SECONDS, 'weekly', SUPPORT_WP_OPTION_ANALYZER::CRON_HOOK);
		}
		elseif(!self::is_collecting() && $scheduled)
		{
			wp_clear_scheduled_hook(SUPPORT_WP_OPTION_ANALYZER::CRON_HOOK);
		}
	}

	/* ============================================================
	 * State
	 * ============================================================ */

	public static function is_collecting()
	{
		return SUPPORT_WP_OPTION_COLLECTOR::is_supported() && SUPPORT_WP_OPTION_COLLECTOR::effective_mode() !== 'off';
	}

	// The stored mode: auto, collect, prime or off
	public static function get_mode()
	{
		$state = SUPPORT_WP_OPTION_COLLECTOR::get_state();

		return isset($state['mode']) && in_array($state['mode'], SUPPORT_WP_OPTION_COLLECTOR::MODES, true) ? $state['mode'] : 'auto';
	}

	public static function set_mode($mode)
	{
		if(!in_array($mode, SUPPORT_WP_OPTION_COLLECTOR::MODES, true) || !SUPPORT_WP_OPTION_COLLECTOR::is_supported())
		{
			return false;
		}

		$state = self::initial_state(SUPPORT_WP_OPTION_COLLECTOR::get_state());
		$state['mode'] = $mode;
		SUPPORT_WP_OPTION_ANALYZER::save_state($state);

		SUPPORT_WP_EARLY_LOADER::sync();

		self::schedule();

		// priming needs its lists: build them now instead of waiting for the weekly run
		if(SUPPORT_WP_OPTION_COLLECTOR::effective_mode($state) === 'prime' && empty($state['prime']))
		{
			SUPPORT_WP_OPTION_ANALYZER::run();
		}

		return true;
	}

	// Deletes the collected usage and the priming lists; sampling starts anew
	public static function clear()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DELETE FROM %i", [SUPPORT_WP_OPTION_ANALYZER::table()]));

		$state = self::initial_state(SUPPORT_WP_OPTION_COLLECTOR::get_state());
		$state['prime'] = [];
		$state['since'] = time();
		unset($state['analyzed_at']);
		SUPPORT_WP_OPTION_ANALYZER::save_state($state);

		delete_option(SUPPORT_WP_OPTION_ANALYZER::REPORT_OPTION);
	}

	private static function initial_state(array $state)
	{
		return array_merge([
			'mode' => 'auto',
			'divisor' => SUPPORT_WP_OPTION_COLLECTOR::DEFAULT_DIVISORS,
			'prime' => [],
			'since' => time(),
		], $state);
	}

	/**
	 * Why sampling/priming does not run: 'multisite', 'wordpress_version',
	 * 'constant' (SUPPORT_WP_OPTIONS_OFF), 'mode' (switched off) or ''.
	 */
	public static function inactive_reason()
	{
		if(is_multisite()) { return 'multisite'; }
		if(!SUPPORT_WP_OPTION_COLLECTOR::is_supported()) { return 'wordpress_version'; }
		if(defined('SUPPORT_WP_OPTIONS_OFF') && SUPPORT_WP_OPTIONS_OFF) { return 'constant'; }
		if(SUPPORT_WP_OPTION_COLLECTOR::effective_mode() === 'off') { return 'mode'; }

		return '';
	}

	public static function get_status()
	{
		$state = SUPPORT_WP_OPTION_COLLECTOR::get_state();
		$effective = SUPPORT_WP_OPTION_COLLECTOR::effective_mode($state);
		$object_cache = (bool) wp_using_ext_object_cache();
		$prime = isset($state['prime']) && is_array($state['prime']) ? $state['prime'] : [];

		$divisors = [];
		foreach(SUPPORT_WP_OPTION_COLLECTOR::CONTEXTS as $context)
		{
			$divisors[$context] = SUPPORT_WP_OPTION_COLLECTOR::divisor($state, $context);
		}

		return [
			'supported' => SUPPORT_WP_OPTION_COLLECTOR::is_supported(),
			'inactive_reason' => self::inactive_reason(),
			'mode' => self::get_mode(),
			'default_mode' => SUPPORT_WP_OPTION_COLLECTOR::DEFAULT_MODE,
			'effective_mode' => $effective,
			'collecting' => self::is_collecting(),
			'priming' => self::is_collecting() && $effective === 'prime' && !$object_cache && !empty($prime),
			'object_cache' => $object_cache,
			'early_loader' => SUPPORT_WP_EARLY_LOADER::is_active('options'),
			'divisor' => $divisors,
			'prime_names' => array_map('count', $prime),
			'since' => isset($state['since']) ? gmdate('c', (int) $state['since']) : null,
			'analyzed_at' => isset($state['analyzed_at']) ? gmdate('c', (int) $state['analyzed_at']) : null,
		];
	}

	// Inventory section "options" of the Supra Panel: the state and the last weekly report
	public static function get_inventory()
	{
		$report = get_option(SUPPORT_WP_OPTION_ANALYZER::REPORT_OPTION);

		return array_merge(self::get_status(), [
			'generated_at' => gmdate('c'),
			'report' => is_array($report) ? $report : null,
		]);
	}

	/* ============================================================
	 * Tab
	 * ============================================================ */

	function support_wp_tabs($tabs)
	{
		$tabs['database_option'] = esc_html__('Option Analytics', 'support-wp');

		return $tabs;
	}

	private static function mode_labels()
	{
		return [
			'auto' => sprintf(__('Default (currently: %s)', 'support-wp'), self::mode_label(SUPPORT_WP_OPTION_COLLECTOR::DEFAULT_MODE)),
			'collect' => self::mode_label('collect'),
			'prime' => self::mode_label('prime'),
			'off' => self::mode_label('off'),
		];
	}

	private static function mode_label($mode)
	{
		switch($mode)
		{
			case 'collect': return __('Collect and recommend', 'support-wp');
			case 'prime': return __('Collect, recommend and prime', 'support-wp');
			case 'off': return __('Off', 'support-wp');
		}

		return (string) $mode;
	}

	private static function context_labels()
	{
		return [
			'frontend' => __('Frontend', 'support-wp'),
			'admin' => __('Admin', 'support-wp'),
			'ajax' => __('AJAX', 'support-wp'),
			'rest' => __('REST API', 'support-wp'),
			'cron' => __('Cron', 'support-wp'),
		];
	}

	private static function category_labels()
	{
		return [
			'missing' => __('Queried but missing', 'support-wp'),
			'frequent_noautoload' => __('Frequently used but not autoloaded', 'support-wp'),
			'rarely_autoload' => __('Rarely used but autoloaded', 'support-wp'),
			'autoload_large' => __('Large autoload', 'support-wp'),
			'autoload_large_often' => __('Large autoload (often)', 'support-wp'),
			'autoload_large_rarely' => __('Large autoload (rarely)', 'support-wp'),
			'autoload_unused' => __('Unused but autoloaded', 'support-wp'),
			'transient_autoload' => __('Autoloaded transients', 'support-wp'),
		];
	}

	function support_wp_settings_tab_database_option()
	{
		global $supportWpHelper;

		$status = self::get_status();
		$report = get_option(SUPPORT_WP_OPTION_ANALYZER::REPORT_OPTION);
		$report = is_array($report) ? $report : null;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Option Analytics', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Option sampling and priming', 'support-wp').'</h3>';

				echo '<p>'.esc_html__('A small sample of the page loads records which WordPress options are read. Once a week the samples are evaluated: options that are read often but not autoloaded, and options that are queried but do not exist, are loaded together with a single database query at the start of each page load (priming) instead of one query each. Autoload changes are only recommended, options are never changed.', 'support-wp').'</p>';

				switch($status['inactive_reason'])
				{
					case 'wordpress_version': {
						echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Option sampling requires WordPress 6.6 or newer.', 'support-wp').'</div>';
						break;
					}
					case 'constant': {
						echo '<div class="support-wp-notice support-wp-notice-warning">'.sprintf(esc_html__('Option sampling is switched off by the constant %s.', 'support-wp'), '<code>SUPPORT_WP_OPTIONS_OFF</code>').'</div>';
						break;
					}
					case 'mode': {
						echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('Option sampling is switched off.', 'support-wp').'</div>';
						break;
					}
				}

				if($status['supported'])
				{
					$this->render_status($status);

					echo '<div class="support-wp-settings-buttons" style="margin-bottom:0;">';
						$supportWpHelper->modal_trigger_button(esc_html__('Change mode', 'support-wp'), 'support_wp_options_mode', 'support_wp_options_mode');
						if($status['collecting'])
						{
							$supportWpHelper->modal_trigger_button(esc_html__('Analyze now', 'support-wp'), 'support_wp_options_analyze', 'support_wp_options_analyze');
						}
						$supportWpHelper->modal_trigger_button(esc_html__('Delete collected data', 'support-wp'), 'support_wp_options_clear', 'support_wp_options_clear');
					echo '</div>';
				}
			echo '</div>';

			if($status['supported'] && $report)
			{
				$this->render_report($report);
			}

			if($status['supported'])
			{
				echo '<div class="support-wp-settings-section">';
					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Options usage', 'support-wp').'</h3>';
					echo '<p>'.sprintf(esc_html__('Share of the sampled page loads of the last %d days that read the option, per context. Rates are shown once a context has at least %d samples. Autoloaded options from 1 KB are listed even when they were never read.', 'support-wp'), SUPPORT_WP_OPTION_ANALYZER::WINDOW_DAYS, SUPPORT_WP_OPTION_ANALYZER::MIN_SAMPLES_RATE).'</p>';

					$this->render_usage_table($status);
				echo '</div>';
			}

		echo '</div>';
	}

	private function render_status(array $status)
	{
		$contexts = self::context_labels();
		$mode_labels = self::mode_labels();

		echo '<table class="widefat striped rounded">';
			echo '<tbody>';
				echo '<tr><td style="width:240px"><strong>'.esc_html__('Mode', 'support-wp').'</strong></td><td>'.esc_html($mode_labels[$status['mode']] ?? $status['mode']).'</td></tr>';

				echo '<tr><td><strong>'.esc_html__('Early loading', 'support-wp').'</strong></td><td>';
					if($status['early_loader'])
					{
						echo '<span class="support-wp-tag support-wp-tag-green">'.esc_html__('Active', 'support-wp').'</span> ';
						echo sprintf(esc_html__('%s runs before all other plugins.', 'support-wp'), '<code>mu-plugins/'.esc_html(SUPPORT_WP_EARLY_LOADER::FILE).'</code>');
					}
					elseif($status['collecting'])
					{
						echo '<span class="support-wp-tag support-wp-tag-orange">'.esc_html__('Not active', 'support-wp').'</span> ';
						echo sprintf(esc_html__('The loader %s could not be created (managed hosting, missing write permissions or an existing file of the same name). Options read by plugins loaded before this one are neither sampled nor primed.', 'support-wp'), '<code>mu-plugins/'.esc_html(SUPPORT_WP_EARLY_LOADER::FILE).'</code>');
					}
					else
					{
						echo '–';
					}
				echo '</td></tr>';

				echo '<tr><td><strong>'.esc_html__('Persistent object cache', 'support-wp').'</strong></td><td>';
					echo $status['object_cache']
						? esc_html__('Yes – options are cached already, priming is skipped.', 'support-wp')
						: esc_html__('No', 'support-wp');
				echo '</td></tr>';

				echo '<tr><td><strong>'.esc_html__('Priming', 'support-wp').'</strong></td><td>';
					if($status['priming'])
					{
						$lists = [];
						foreach($status['prime_names'] as $context => $count)
						{
							$lists[] = esc_html(($contexts[$context] ?? $context).': '.$count);
						}
						echo '<span class="support-wp-tag support-wp-tag-green">'.esc_html__('Active', 'support-wp').'</span> '.implode(', ', $lists);
					}
					elseif($status['effective_mode'] === 'prime' && !$status['object_cache'])
					{
						echo esc_html__('Waiting for enough samples.', 'support-wp');
					}
					else
					{
						echo esc_html__('Inactive', 'support-wp');
					}
				echo '</td></tr>';

				echo '<tr><td><strong>'.esc_html__('Sampling', 'support-wp').'</strong></td><td>';
					$rates = [];
					foreach($status['divisor'] as $context => $divisor)
					{
						$rates[] = esc_html(sprintf(__('%1$s 1 of %2$d', 'support-wp'), $contexts[$context] ?? $context, $divisor));
					}
					echo implode(', ', $rates);
				echo '</td></tr>';

				echo '<tr><td><strong>'.esc_html__('Collecting since', 'support-wp').'</strong></td><td>'.esc_html($status['since'] ? wp_date('d.m.Y H:i', strtotime($status['since'])) : '–').'</td></tr>';
				echo '<tr><td><strong>'.esc_html__('Last analysis', 'support-wp').'</strong></td><td>'.esc_html($status['analyzed_at'] ? wp_date('d.m.Y H:i', strtotime($status['analyzed_at'])) : esc_html__('Not yet', 'support-wp')).'</td></tr>';
			echo '</tbody>';
		echo '</table>';
	}

	private function render_report(array $report)
	{
		$contexts = self::context_labels();

		echo '<div class="support-wp-settings-section">';
			echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Result of the last analysis', 'support-wp').'</h3>';

			if(!empty($report['autoload']))
			{
				$class = !empty($report['autoload']['over_budget']) ? 'support-wp-notice-warning' : 'support-wp-notice-info';
				echo '<div class="support-wp-notice '.esc_attr($class).'">'.sprintf(esc_html__('%1$d autoloaded options with together %2$s are loaded on every page load (recommended: below %3$s).', 'support-wp'),
					(int) $report['autoload']['count'],
					esc_html(size_format((int) $report['autoload']['bytes'], 1)),
					esc_html(size_format((int) $report['autoload']['budget']))
				).'</div>';
			}

			if(empty($report['early']))
			{
				echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('Some samples were taken without the early loader, options read by plugins loaded before this one are missing in them.', 'support-wp').'</div>';
			}

			echo '<table class="widefat striped rounded">';
				echo '<thead><tr>';
					echo '<th><strong>'.esc_html__('Context', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Samples', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Page loads per day (estimated)', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Queries per page load', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Time per page load', 'support-wp').'</strong></th>';
				echo '</tr></thead>';
				echo '<tbody>';
					foreach($contexts as $context => $label)
					{
						$samples = (int) ($report['samples'][$context] ?? 0);
						if($samples === 0) { continue; }

						$groups = $report['benefit'][$context] ?? [];
						$per_day = $report['requests_per_day'][$context] ?? null;

						echo '<tr>';
							echo '<td>'.esc_html($label).'</td>';
							echo '<td>'.esc_html($samples).'</td>';
							echo '<td>'.esc_html($per_day === null ? '–' : number_format_i18n($per_day)).'</td>';
							echo '<td>'.$this->benefit_cell($groups, 'avg_queries', '').'</td>';
							echo '<td>'.$this->benefit_cell($groups, 'avg_time_ms', ' ms').'</td>';
						echo '</tr>';
					}
				echo '</tbody>';
			echo '</table>';
			echo '<p class="support-wp-description">'.esc_html__('With priming, one in ten sampled page loads runs without it (control group); the comparison shows the benefit.', 'support-wp').'</p>';
		echo '</div>';
	}

	// "12.3" without priming data, "8.1 (without priming: 31.0)" with a control group
	private function benefit_cell(array $groups, $key, $unit)
	{
		if(isset($groups['primed']))
		{
			$out = esc_html(number_format_i18n($groups['primed'][$key], 1).$unit);
			if(isset($groups['control']))
			{
				$out .= ' <span class="support-wp-description">('.esc_html(sprintf(__('without priming: %s', 'support-wp'), number_format_i18n($groups['control'][$key], 1).$unit)).')</span>';
			}
			return $out;
		}

		if(isset($groups['none']))
		{
			return esc_html(number_format_i18n($groups['none'][$key], 1).$unit);
		}

		return '–';
	}

	private function render_usage_table(array $status)
	{
		$analysis = SUPPORT_WP_OPTION_ANALYZER::analyze();
		$state = SUPPORT_WP_OPTION_COLLECTOR::get_state();

		$primed = [];
		foreach((isset($state['prime']) && is_array($state['prime']) ? $state['prime'] : []) as $names)
		{
			foreach((array) $names as $name)
			{
				$primed[$name] = true;
			}
		}

		$rows = [];
		foreach($analysis['options'] as $option)
		{
			$others = 0.0;
			foreach(['admin', 'ajax', 'rest', 'cron'] as $context)
			{
				$others = max($others, (float) ($option['rates'][$context] ?? 0));
			}

			$rows[] = [
				'option_name' => $option['name'],
				'frontend' => $option['rates']['frontend'] ?? -1,
				'others' => $others,
				'rates' => $option['rates'],
				'size' => $option['size'],
				'autoload' => $option['autoload'],
				'found_status' => $option['exists'] ? ($option['status'] === 'short' ? 'short' : 'found') : 'missing',
				'classification' => $option['classification'],
				'primed' => isset($primed[$option['name']]) ? 1 : 0,
				'last_seen' => $option['last_seen'],
			];
		}

		$contexts = self::context_labels();
		$categories = self::category_labels();

		$this->render_table([
			'rows' => $rows,
			'hash' => self::TAB_HASH,
			'per_page' => 50,
			'columns' => [
				'option_name' => __('Option Name', 'support-wp'),
				'frontend' => __('Frontend', 'support-wp'),
				'others' => __('Other contexts', 'support-wp'),
				'size' => __('Size', 'support-wp'),
				'autoload' => __('Autoload', 'support-wp'),
				'found_status' => __('Status', 'support-wp'),
				'primed' => __('Primed', 'support-wp'),
				'classification' => __('Recommendation', 'support-wp'),
				'last_seen' => __('Last seen', 'support-wp'),
			],
			'default_orderby' => 'frontend',
			'default_order' => 'DESC',
			'sortable' => ['option_name', 'frontend', 'others', 'size', 'autoload', 'found_status', 'primed', 'last_seen'],
			'filters' => [
				'classification' => array_merge(['' => __('All', 'support-wp')], $categories),
			],
			'render_cb' => function($row, $field) use ($contexts, $categories) {
				switch($field)
				{
					case 'option_name': {
						return '<code>'.esc_html($row['option_name']).'</code>';
					}
					case 'frontend': {
						return $row['frontend'] < 0 ? '–' : $this->format_rate($row['frontend']);
					}
					case 'others': {
						$tags = [];
						foreach(['admin', 'ajax', 'rest', 'cron'] as $context)
						{
							$rate = $row['rates'][$context] ?? null;
							if($rate !== null && $rate > 0)
							{
								$tags[] = '<span class="support-wp-tag">'.esc_html($contexts[$context].' '.number_format_i18n($rate, 1).' %').'</span>';
							}
						}
						return implode(' ', $tags);
					}
					case 'size': {
						return $row['found_status'] === 'missing' ? '' : $this->format_and_classify_size($row['size']);
					}
					case 'autoload': {
						return $row['autoload'] !== '' ? '<span class="support-wp-tag">'.esc_html($row['autoload']).'</span>' : '';
					}
					case 'found_status': {
						if($row['found_status'] === 'missing') { return '<span class="support-wp-tag support-wp-tag-red">'.esc_html__('Missing', 'support-wp').'</span>'; }
						if($row['found_status'] === 'short') { return '<span class="support-wp-tag" title="'.esc_attr__('Answered by a filter of another plugin, not read from the database.', 'support-wp').'">'.esc_html__('Filtered', 'support-wp').'</span>'; }
						return '<span class="support-wp-tag support-wp-tag-green">'.esc_html__('Found', 'support-wp').'</span>';
					}
					case 'primed': {
						return $row['primed'] ? '<span class="support-wp-tag support-wp-tag-green">'.esc_html__('Yes', 'support-wp').'</span>' : '';
					}
					case 'classification': {
						return $this->classification_tag($row['classification'], $categories);
					}
					case 'last_seen': {
						return $row['last_seen'] !== '' ? esc_html(wp_date('d.m.Y H:i', strtotime($row['last_seen'].' UTC'))) : '';
					}
				}

				return esc_html((string) $row[$field]);
			},
			'param_prefix' => 'qa_a',
		]);
	}

	private function format_rate($rate)
	{
		$class = 'support-wp-tag';
		if($rate >= SUPPORT_WP_OPTION_ANALYZER::RATE_HIGH) { $class .= ' support-wp-tag-green'; }

		return '<span class="'.esc_attr($class).'">'.esc_html(number_format_i18n($rate, 1).' %').'</span>';
	}

	private function classification_tag($classification, array $labels)
	{
		if($classification === '') { return ''; }

		$hints = [
			'missing' => __('Queried but missing; primed together with the others once it is read often enough', 'support-wp'),
			'frequent_noautoload' => __('Frequently read, autoload disabled; primed', 'support-wp'),
			'rarely_autoload' => __('Rarely used but autoload enabled; consider disabling autoload', 'support-wp'),
			'autoload_large' => __('Large autoloaded option', 'support-wp'),
			'autoload_large_often' => __('Autoload enabled, very large option, often used', 'support-wp'),
			'autoload_large_rarely' => __('Large option, rarely used; autoload may be unnecessary', 'support-wp'),
			'autoload_unused' => __('Not read in any sample but autoloaded; consider disabling autoload', 'support-wp'),
			'transient_autoload' => __('Autoload transient, should usually be avoided', 'support-wp'),
		];

		$class = in_array($classification, ['missing', 'frequent_noautoload'], true) ? 'support-wp-tag' : 'support-wp-tag support-wp-tag-orange';

		return '<span class="'.esc_attr($class).'" title="'.esc_attr($labels[$classification] ?? '').'">'.esc_html($hints[$classification] ?? $classification).'</span>';
	}

	private function sort_link($column, $orderby, $order, $hash, $param_ord, $param_dir)
	{
		$next = ($orderby === $column && $order === 'ASC') ? 'DESC' : 'ASC';

		return add_query_arg([
			$param_ord => $column,
			$param_dir => $next
		]).$hash;
	}

	// Filters, sorts and pages the rows in PHP (they come from the analysis, not from one table)
	private function render_table($args)
	{
		$prefix = $args['param_prefix'];
		$param_page = $prefix.'_page';
		$param_ord = $prefix.'_ord';
		$param_dir = $prefix.'_dir';
		$param_filter_prefix = $prefix.'_flt_';

		$rows = $args['rows'];

		foreach($args['filters'] as $filter_key => $options)
		{
			$param = $param_filter_prefix.$filter_key;
			$value = isset($_GET[$param]) ? sanitize_text_field(wp_unslash($_GET[$param])) : '';
			if($value !== '' && array_key_exists($value, $options))
			{
				$rows = array_filter($rows, function($row) use ($filter_key, $value) {
					return (string) $row[$filter_key] === $value;
				});
			}
		}

		$orderby = isset($_GET[$param_ord]) ? sanitize_key(wp_unslash($_GET[$param_ord])) : $args['default_orderby'];
		if(!in_array($orderby, $args['sortable'], true)) { $orderby = $args['default_orderby']; }

		$order = strtoupper(isset($_GET[$param_dir]) ? sanitize_key(wp_unslash($_GET[$param_dir])) : $args['default_order']);
		$order = ($order === 'ASC') ? 'ASC' : 'DESC';

		usort($rows, function($a, $b) use ($orderby, $order) {
			$cmp = is_string($a[$orderby]) ? strnatcasecmp($a[$orderby], $b[$orderby]) : ($a[$orderby] <=> $b[$orderby]);
			if($cmp === 0) { $cmp = strnatcasecmp($a['option_name'], $b['option_name']); return $cmp; }
			return $order === 'ASC' ? $cmp : -$cmp;
		});

		$per_page = $args['per_page'];
		$total_rows = count($rows);
		$total_pages = $total_rows > 0 ? (int) ceil($total_rows / $per_page) : 1;
		$current_page = isset($_GET[$param_page]) ? max(1, min($total_pages, intval($_GET[$param_page]))) : 1;
		$offset = ($current_page - 1) * $per_page;
		$page_rows = array_slice($rows, $offset, $per_page);

		if(!empty($args['filters']))
		{
			echo '<div class="support-wp-filters">';
				foreach($args['filters'] as $filter_key => $options)
				{
					$param = $param_filter_prefix.$filter_key;
					$current = isset($_GET[$param]) ? sanitize_text_field(wp_unslash($_GET[$param])) : '';

					foreach($options as $value => $label)
					{
						$url = add_query_arg([$param => $value, $param_page => 1]).$args['hash'];
						$class = ($current === (string) $value) ? 'button button-primary' : 'button';
						echo '<a href="'.esc_url($url).'" class="'.esc_attr($class).'">'.esc_html($label).'</a>';
					}
				}
			echo '</div>';
		}

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:50px"><strong>#</strong></th>';
					foreach($args['columns'] as $field => $label)
					{
						echo '<th>';
							if(in_array($field, $args['sortable'], true))
							{
								echo '<a href="'.esc_url($this->sort_link($field, $orderby, $order, $args['hash'], $param_ord, $param_dir)).'"><strong>'.esc_html($label).'</strong></a>';
							}
							else
							{
								echo '<strong>'.esc_html($label).'</strong>';
							}
						echo '</th>';
					}
				echo '</tr>';
			echo '</thead>';
			echo '<tbody>';
				if(!empty($page_rows))
				{
					$i = $offset + 1;
					foreach($page_rows as $row)
					{
						echo '<tr>';
							echo '<td>'.esc_html($i).'</td>';
							foreach($args['columns'] as $field => $label)
							{
								echo '<td>'.$args['render_cb']($row, $field).'</td>';
							}
						echo '</tr>';
						$i++;
					}
				}
				else
				{
					echo '<tr><td colspan="'.(count($args['columns']) + 1).'">'.esc_html__('No data available.', 'support-wp').'</td></tr>';
				}
			echo '</tbody>';
		echo '</table>';

		if($total_pages > 1)
		{
			echo '<div class="tablenav bottom">';
				echo '<div class="tablenav-pages">';
					echo '<span class="displaying-num">'.intval($total_rows).' items</span>';
					echo '<span class="pagination-links">';

						$links = [
							['first-page', 1, '«', $current_page > 1],
							['prev-page', $current_page - 1, '‹', $current_page > 1],
						];
						foreach($links as [$class, $page, $symbol, $enabled])
						{
							echo $enabled
								? '<a class="'.esc_attr($class).' button" href="'.esc_url(add_query_arg([$param_page => $page]).$args['hash']).'"><span aria-hidden="true">'.$symbol.'</span></a>&nbsp;'
								: '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">'.$symbol.'</span>&nbsp;';
						}

						echo '<span class="paging-input"><span class="tablenav-paging-text">'.esc_html($current_page).' of <span class="total-pages">'.esc_html($total_pages).'</span></span></span>&nbsp;';

						$links = [
							['next-page', $current_page + 1, '›', $current_page < $total_pages],
							['last-page', $total_pages, '»', $current_page < $total_pages],
						];
						foreach($links as [$class, $page, $symbol, $enabled])
						{
							echo $enabled
								? '<a class="'.esc_attr($class).' button" href="'.esc_url(add_query_arg([$param_page => $page]).$args['hash']).'"><span aria-hidden="true">'.$symbol.'</span></a>&nbsp;'
								: '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">'.$symbol.'</span>&nbsp;';
						}

					echo '</span>';
				echo '</div>';
				echo '<br class="clear">';
			echo '</div>';
		}
	}

	private function format_and_classify_size($bytes)
	{
		$formatted = size_format((int) $bytes, 1);
		if($formatted === false) { $formatted = '0 B'; }

		if($bytes < 1024)
		{
			return '<span class="support-wp-tag">'.esc_html($formatted).'</span>';
		}
		if($bytes < 10 * 1024)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.esc_html($formatted).'</span>';
		}

		return '<span class="support-wp-tag support-wp-tag-red">'.esc_html($formatted).'</span>';
	}

	/* ============================================================
	 * Modals
	 * ============================================================ */

	function wp_ajax_support_wp_options_mode()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_options_mode');

		ob_start();

		echo '<h2>'.esc_html__('Option Analytics', 'support-wp').'</h2>';

		if($supportWpHelper->modal_is_submit())
		{
			$mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';

			if(self::set_mode($mode))
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Mode changed to "%s".', 'support-wp'), esc_html(self::mode_labels()[$mode])).'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The mode could not be changed.', 'support-wp').'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), self::TAB_HASH);
		}

		$descriptions = [
			'auto' => __('Follows the default of the plugin version; changes with future versions.', 'support-wp'),
			'collect' => __('Samples option usage and shows recommendations. Nothing is loaded differently.', 'support-wp'),
			'prime' => __('Additionally loads often read and missing options with one query at the start of each page load.', 'support-wp'),
			'off' => __('No sampling, no priming.', 'support-wp'),
		];

		$current = self::get_mode();

		$supportWpHelper->modal_form_open('support_wp_options_mode', 'support_wp_options_mode');
			foreach(self::mode_labels() as $mode => $label)
			{
				echo '<p><label><input type="radio" name="mode" value="'.esc_attr($mode).'" '.checked($current, $mode, false).'> <strong>'.esc_html($label).'</strong></label><br><span class="support-wp-description">'.esc_html($descriptions[$mode]).'</span></p>';
			}
		$supportWpHelper->modal_form_buttons(esc_html__('Save Changes', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_options_analyze()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_options_analyze');

		ob_start();

		echo '<h2>'.esc_html__('Option Analytics', 'support-wp').'</h2>';

		if($supportWpHelper->modal_is_submit())
		{
			$report = SUPPORT_WP_OPTION_ANALYZER::run();

			if($report)
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The samples have been analyzed, the priming lists are updated.', 'support-wp').'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The analysis could not be run.', 'support-wp').'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), self::TAB_HASH);
		}

		echo '<p>'.esc_html__('Evaluates the samples now instead of with the next weekly run: updates the priming lists, the sampling rates and the report for WP Supra.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_options_analyze', 'support_wp_options_analyze');
		$supportWpHelper->modal_form_buttons(esc_html__('Analyze now', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_options_clear()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_options_clear');

		ob_start();

		echo '<h2>'.esc_html__('Option Analytics', 'support-wp').'</h2>';

		if($supportWpHelper->modal_is_submit())
		{
			self::clear();

			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The collected data has been deleted, sampling starts anew.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), self::TAB_HASH);
		}

		echo '<p>'.esc_html__('Deletes all samples, the report and the priming lists. Sampling continues and priming resumes after the next analysis with enough samples. Useful after major changes such as switching plugins or the theme.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_options_clear', 'support_wp_options_clear');
		$supportWpHelper->modal_form_buttons(esc_html__('Delete collected data', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/* ============================================================
	 * Setup
	 * ============================================================ */

	function support_wp_activate()
	{
		global $wpdb;

		// the table of the former full capture
		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [$wpdb->base_prefix.self::LEGACY_TABLE]));

		if(is_multisite())
		{
			return;
		}

		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';

		$table = SUPPORT_WP_OPTION_ANALYZER::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `$table` (
			`week` int(11) NOT NULL,
			`context` varchar(10) NOT NULL,
			`option_name` varchar(".SUPPORT_WP_OPTION_COLLECTOR::MAX_NAME_LENGTH.") NOT NULL,
			`hits` int(11) DEFAULT 0 NOT NULL,
			`status` varchar(10) DEFAULT '' NOT NULL,
			`early` tinyint(1) DEFAULT 1 NOT NULL,
			`queries_sum` bigint(20) DEFAULT 0 NOT NULL,
			`time_ms_sum` bigint(20) DEFAULT 0 NOT NULL,
			`mem_kb_sum` bigint(20) DEFAULT 0 NOT NULL,
			`last_seen` datetime NOT NULL,
			PRIMARY KEY (`week`, `context`, `option_name`)
		) $charset_collate;";

		dbDelta($sql);

		// the state is read on every request: it must exist (a missing option costs a query) and stay autoloaded
		if(SUPPORT_WP_OPTION_COLLECTOR::is_supported())
		{
			SUPPORT_WP_OPTION_ANALYZER::save_state(self::initial_state(SUPPORT_WP_OPTION_COLLECTOR::get_state()));
		}

		// the shared loader is written by SUPPORT_WP_EARLY_LOADER (support_wp_activate, priority 20)
	}

	function support_wp_deactivate()
	{
		wp_clear_scheduled_hook(SUPPORT_WP_OPTION_ANALYZER::CRON_HOOK);
	}

	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [SUPPORT_WP_OPTION_ANALYZER::table()]));
		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [$wpdb->base_prefix.self::LEGACY_TABLE]));

		delete_option(SUPPORT_WP_OPTION_COLLECTOR::STATE_OPTION);
		delete_option(SUPPORT_WP_OPTION_ANALYZER::REPORT_OPTION);
	}
}

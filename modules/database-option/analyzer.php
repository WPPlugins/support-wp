<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Evaluates the sampled option usage (see SUPPORT_WP_OPTION_COLLECTOR):
 * usage rate per context (share of the sampled requests that read an
 * option), size and autoload flag from the options table, a classification
 * as a recommendation, and the priming lists. Never changes options itself.
 *
 * run() is called weekly by WP-Cron (and on demand from the settings tab or
 * the panel): it stores the priming lists and the adjusted sampling divisors
 * in the state option and a summary for the panel in the report option.
 */
final class SUPPORT_WP_OPTION_ANALYZER
{
	public const CRON_HOOK = 'support_wp_options_weekly';
	public const REPORT_OPTION = 'support_wp_options_report';

	public const WINDOW_DAYS = 14;
	private const KEEP_DAYS = 21;

	// minimum samples of a context before its rates count
	public const MIN_SAMPLES_RATE = 30;
	public const MIN_SAMPLES_PRIME = 100;
	public const MIN_SAMPLES_UNUSED = 300;

	// usage rates in percent of the sampled requests of a context
	public const RATE_HIGH = 30;
	public const RATE_LOW = 5;

	public const PRIME_MISSING_RATE = 5;
	public const PRIME_FOUND_RATE = 10;
	public const PRIME_MAX_SIZE = 20480;
	public const PRIME_MAX_BYTES = 262144;
	public const PRIME_MAX_NAMES = 600;

	public const SIZE_LARGE = 51200;
	// autoloaded options from this size on are listed even when never read
	public const LIST_MIN_SIZE = 1024;
	// total of all autoloaded options, below the 1 MB item limit of object caches
	public const AUTOLOAD_BUDGET = 819200;

	private const TARGET_SAMPLES_PER_DAY = 150;
	private const REPORT_TOP = 20;

	public const CATEGORIES = [
		'missing',
		'frequent_noautoload',
		'rarely_autoload',
		'autoload_large',
		'autoload_large_often',
		'autoload_large_rarely',
		'autoload_unused',
		'transient_autoload',
	];

	public static function table()
	{
		global $wpdb;

		return $wpdb->prefix.SUPPORT_WP_OPTION_COLLECTOR::TABLE;
	}

	/**
	 * The usage of the last WINDOW_DAYS:
	 * - samples: sampled requests per context
	 * - metrics: per context and group (none/primed/control) requests and sums of queries, time, memory
	 * - options: per option name its hits and rates per context, status, size, autoload and classification
	 * - autoload: count and bytes of all autoloaded options
	 */
	public static function analyze()
	{
		global $wpdb;

		$table = self::table();
		$from_week = (int) gmdate('oW', time() - self::WINDOW_DAYS * DAY_IN_SECONDS);
		$autoload_values = wp_autoload_values_to_autoload();

		$samples = array_fill_keys(SUPPORT_WP_OPTION_COLLECTOR::CONTEXTS, 0);
		$metrics = [];
		$early = true;

		$summary_in = implode(',', array_fill(0, count(SUPPORT_WP_OPTION_COLLECTOR::SUMMARY_ROWS), '%s'));

		$summary = $wpdb->get_results($wpdb->prepare(
			"SELECT context, option_name, SUM(hits) AS hits, MIN(early) AS early, SUM(queries_sum) AS queries, SUM(time_ms_sum) AS time_ms, SUM(mem_kb_sum) AS mem_kb
			FROM %i WHERE week >= %d AND option_name IN ($summary_in) GROUP BY context, option_name",
			array_merge([$table, $from_week], SUPPORT_WP_OPTION_COLLECTOR::SUMMARY_ROWS)
		), ARRAY_A);

		foreach(is_array($summary) ? $summary : [] as $row)
		{
			$context = (string) $row['context'];
			if(!isset($samples[$context])) { continue; }

			$samples[$context] += (int) $row['hits'];
			$early = $early && (int) $row['early'] === 1;

			$group = $row['option_name'] === SUPPORT_WP_OPTION_COLLECTOR::ROW_PRIMED ? 'primed' : ($row['option_name'] === SUPPORT_WP_OPTION_COLLECTOR::ROW_CONTROL ? 'control' : 'none');
			$metrics[$context][$group] = [
				'requests' => (int) $row['hits'],
				'queries' => (int) $row['queries'],
				'time_ms' => (int) $row['time_ms'],
				'mem_kb' => (int) $row['mem_kb'],
			];
		}

		// usage per option and context
		$options = [];

		$usage = $wpdb->get_results($wpdb->prepare(
			"SELECT week, context, option_name, hits, status, last_seen FROM %i WHERE week >= %d AND option_name NOT IN ($summary_in) ORDER BY week ASC",
			array_merge([$table, $from_week], SUPPORT_WP_OPTION_COLLECTOR::SUMMARY_ROWS)
		), ARRAY_A);

		foreach(is_array($usage) ? $usage : [] as $row)
		{
			$name = (string) $row['option_name'];
			$context = (string) $row['context'];
			if(!isset($samples[$context])) { continue; }

			if(!isset($options[$name]))
			{
				$options[$name] = self::empty_option($name);
			}

			$options[$name]['hits'][$context] += (int) $row['hits'];
			// ordered by week: the latest status wins
			$options[$name]['status'] = (string) $row['status'];
			if($row['last_seen'] > $options[$name]['last_seen'])
			{
				$options[$name]['last_seen'] = (string) $row['last_seen'];
			}
		}

		// size and autoload flag of the options read
		$stored = [];
		foreach(array_chunk(array_keys($options), 500) as $chunk)
		{
			$in = implode(',', array_fill(0, count($chunk), '%s'));
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT option_name, autoload, LENGTH(option_value) AS size FROM %i WHERE option_name IN ($in)",
				array_merge([$wpdb->options], $chunk)
			), ARRAY_A);

			foreach(is_array($rows) ? $rows : [] as $row)
			{
				$stored[strtolower((string) $row['option_name'])] = $row;
			}
		}

		// autoloaded options of some size, also when they were never read
		$autoload_in = implode(',', array_fill(0, count($autoload_values), '%s'));

		$large = $wpdb->get_results($wpdb->prepare(
			"SELECT option_name, autoload, LENGTH(option_value) AS size FROM %i WHERE autoload IN ($autoload_in) AND LENGTH(option_value) >= %d",
			array_merge([$wpdb->options], $autoload_values, [self::LIST_MIN_SIZE])
		), ARRAY_A);

		foreach(is_array($large) ? $large : [] as $row)
		{
			$name = (string) $row['option_name'];
			$stored[strtolower($name)] = $row;

			if(!isset($options[$name]))
			{
				$options[$name] = self::empty_option($name);
			}
		}

		$totals = $wpdb->get_row($wpdb->prepare(
			"SELECT COUNT(*) AS count, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM %i WHERE autoload IN ($autoload_in)",
			array_merge([$wpdb->options], $autoload_values)
		), ARRAY_A);

		$total_samples = array_sum($samples);

		foreach($options as $name => &$option)
		{
			$row = $stored[strtolower($name)] ?? null;

			$option['exists'] = $row !== null;
			$option['autoload'] = $row !== null ? (string) $row['autoload'] : '';
			$option['is_autoload'] = $row !== null && in_array($option['autoload'], $autoload_values, true);
			$option['size'] = $row !== null ? (int) $row['size'] : 0;

			foreach($samples as $context => $count)
			{
				$option['rates'][$context] = $count >= self::MIN_SAMPLES_RATE ? round($option['hits'][$context] / $count * 100, 1) : null;
			}

			$rates = array_filter($option['rates'], 'is_float');
			$option['max_rate'] = empty($rates) ? null : max($rates);
			$option['total_hits'] = array_sum($option['hits']);
			$option['classification'] = self::classify($option, $total_samples);
		}
		unset($option);

		return [
			'from_week' => $from_week,
			'samples' => $samples,
			'early' => $early,
			'metrics' => $metrics,
			'options' => $options,
			'autoload' => [
				'count' => (int) ($totals['count'] ?? 0),
				'bytes' => (int) ($totals['bytes'] ?? 0),
			],
		];
	}

	private static function empty_option($name)
	{
		return [
			'name' => $name,
			'hits' => array_fill_keys(SUPPORT_WP_OPTION_COLLECTOR::CONTEXTS, 0),
			'rates' => array_fill_keys(SUPPORT_WP_OPTION_COLLECTOR::CONTEXTS, null),
			'status' => '',
			'last_seen' => '',
		];
	}

	private static function is_transient($name)
	{
		return str_starts_with($name, '_transient_') || str_starts_with($name, '_site_transient_');
	}

	// One category of CATEGORIES, or '' when there is nothing to recommend
	private static function classify(array $option, $total_samples)
	{
		// answered by a pre_option_* filter of another plugin
		if($option['status'] === 'short')
		{
			return '';
		}

		if(!$option['exists'])
		{
			return $option['total_hits'] > 0 ? 'missing' : '';
		}

		$auto = $option['is_autoload'];

		if($auto && self::is_transient($option['name']))
		{
			return 'transient_autoload';
		}

		if($option['max_rate'] === null)
		{
			return '';
		}

		$unused = $option['total_hits'] === 0 && $total_samples >= self::MIN_SAMPLES_UNUSED;

		if($auto && $option['size'] >= self::SIZE_LARGE)
		{
			if($option['max_rate'] >= self::RATE_HIGH) { return 'autoload_large_often'; }
			if($option['max_rate'] < self::RATE_LOW && ($option['total_hits'] > 0 || $unused)) { return 'autoload_large_rarely'; }
			return 'autoload_large';
		}

		if($auto && $unused)
		{
			return 'autoload_unused';
		}

		if($auto && $option['total_hits'] > 0 && $option['max_rate'] < self::RATE_LOW)
		{
			return 'rarely_autoload';
		}

		$frontend = $option['rates']['frontend'];
		if(!$auto && $frontend !== null && $frontend >= self::RATE_HIGH)
		{
			return 'frequent_noautoload';
		}

		return '';
	}

	/**
	 * Option names to prime per context: missing options read in at least
	 * PRIME_MISSING_RATE % and stored, not autoloaded ones up to
	 * PRIME_MAX_SIZE read in at least PRIME_FOUND_RATE % of the sampled
	 * requests; the most used first, limited by PRIME_MAX_NAMES/PRIME_MAX_BYTES.
	 */
	public static function prime_lists(array $analysis)
	{
		$lists = [];

		foreach($analysis['samples'] as $context => $count)
		{
			if($count < self::MIN_SAMPLES_PRIME) { continue; }

			$candidates = [];
			foreach($analysis['options'] as $option)
			{
				// numeric option names became integer array keys, the name itself stays a string
				$name = $option['name'];
				$rate = $option['rates'][$context];
				if($rate === null || $option['status'] === 'short' || self::is_transient($name)) { continue; }

				if(!$option['exists'] && $rate >= self::PRIME_MISSING_RATE)
				{
					$candidates[] = [$name, $rate, 0];
				}
				elseif($option['exists'] && !$option['is_autoload'] && $option['size'] <= self::PRIME_MAX_SIZE && $rate >= self::PRIME_FOUND_RATE)
				{
					$candidates[] = [$name, $rate, $option['size']];
				}
			}

			usort($candidates, function($a, $b) { return $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]); });

			$names = [];
			$bytes = 0;
			foreach($candidates as [$name, $rate, $size])
			{
				if(count($names) >= self::PRIME_MAX_NAMES || $bytes + $size > self::PRIME_MAX_BYTES) { break; }

				$names[] = $name;
				$bytes += $size;
			}

			if(!empty($names))
			{
				$lists[$context] = $names;
			}
		}

		return $lists;
	}

	public static function run_cron()
	{
		self::run();
	}

	/**
	 * Analyzes, stores the priming lists and the new sampling divisors,
	 * writes the report and removes old usage rows. Returns the report.
	 */
	public static function run()
	{
		global $wpdb;

		if(!SUPPORT_WP_OPTION_COLLECTOR::is_supported())
		{
			return null;
		}

		$analysis = self::analyze();
		$state = SUPPORT_WP_OPTION_COLLECTOR::get_state();
		$now = time();

		$since = isset($state['since']) ? (int) $state['since'] : $now;
		$days = max(0.0, min((float) self::WINDOW_DAYS, ($now - $since) / DAY_IN_SECONDS));

		// sampling divisor per context: about TARGET_SAMPLES_PER_DAY samples a day
		$divisors = [];
		$per_day = [];
		foreach(SUPPORT_WP_OPTION_COLLECTOR::CONTEXTS as $context)
		{
			$divisor = SUPPORT_WP_OPTION_COLLECTOR::divisor($state, $context);
			$divisors[$context] = $divisor;
			$per_day[$context] = null;

			if($days >= 1 && $analysis['samples'][$context] > 0)
			{
				$per_day[$context] = (int) round($analysis['samples'][$context] * $divisor / $days);
				$divisors[$context] = max(1, min(SUPPORT_WP_OPTION_COLLECTOR::DIVISOR_MAX, (int) round($per_day[$context] / self::TARGET_SAMPLES_PER_DAY)));
			}
		}

		$prime = self::prime_lists($analysis);

		$state['divisor'] = $divisors;
		$state['prime'] = $prime;
		$state['since'] = $since;
		$state['analyzed_at'] = $now;
		self::save_state($state);

		$report = self::build_report($analysis, $prime, $divisors, $per_day, $days);
		update_option(self::REPORT_OPTION, $report, false);

		$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE week < %d", [self::table(), (int) gmdate('oW', $now - self::KEEP_DAYS * DAY_IN_SECONDS)]));

		do_action('support_wp_options_analyzed', $report);

		return $report;
	}

	// The state is read on every request, so it stays autoloaded
	public static function save_state(array $state)
	{
		if(get_option(SUPPORT_WP_OPTION_COLLECTOR::STATE_OPTION) === false)
		{
			add_option(SUPPORT_WP_OPTION_COLLECTOR::STATE_OPTION, $state, '', true);
		}
		else
		{
			update_option(SUPPORT_WP_OPTION_COLLECTOR::STATE_OPTION, $state, true);
		}
	}

	private static function build_report(array $analysis, array $prime, array $divisors, array $per_day, $days)
	{
		$benefit = [];
		foreach($analysis['metrics'] as $context => $groups)
		{
			foreach($groups as $group => $sums)
			{
				$requests = max(1, $sums['requests']);
				$benefit[$context][$group] = [
					'requests' => $sums['requests'],
					'avg_queries' => round($sums['queries'] / $requests, 1),
					'avg_time_ms' => round($sums['time_ms'] / $requests, 1),
					'avg_mem_kb' => (int) round($sums['mem_kb'] / $requests),
				];
			}
		}

		$prime_info = [];
		foreach($prime as $context => $names)
		{
			$bytes = 0;
			$missing = 0;
			foreach($names as $name)
			{
				$bytes += $analysis['options'][$name]['size'] ?? 0;
				$missing += empty($analysis['options'][$name]['exists']) ? 1 : 0;
			}
			$prime_info[$context] = ['names' => count($names), 'missing' => $missing, 'bytes' => $bytes];
		}

		$counts = array_fill_keys(self::CATEGORIES, 0);
		$top = array_fill_keys(self::CATEGORIES, []);
		foreach($analysis['options'] as $option)
		{
			if($option['classification'] === '') { continue; }

			$counts[$option['classification']]++;
			$top[$option['classification']][] = $option;
		}

		foreach($top as $category => $list)
		{
			usort($list, function($a, $b) use ($category) {
				if($category === 'missing') { return ($b['max_rate'] ?? 0) <=> ($a['max_rate'] ?? 0); }
				if($category === 'frequent_noautoload') { return ($b['rates']['frontend'] ?? 0) <=> ($a['rates']['frontend'] ?? 0); }
				return $b['size'] <=> $a['size'];
			});

			$top[$category] = array_map(function($option) {
				return [
					'name' => $option['name'],
					'size' => $option['size'],
					'autoload' => $option['autoload'],
					'rates' => $option['rates'],
				];
			}, array_slice($list, 0, self::REPORT_TOP));
		}

		return [
			'analyzed_at' => gmdate('c'),
			'window_days' => round($days, 1),
			'samples' => $analysis['samples'],
			'early' => $analysis['early'],
			'divisor' => $divisors,
			'requests_per_day' => $per_day,
			'benefit' => $benefit,
			'autoload' => [
				'count' => $analysis['autoload']['count'],
				'bytes' => $analysis['autoload']['bytes'],
				'budget' => self::AUTOLOAD_BUDGET,
				'over_budget' => $analysis['autoload']['bytes'] > self::AUTOLOAD_BUDGET,
			],
			'prime' => $prime_info,
			'counts' => $counts,
			'top' => $top,
		];
	}
}

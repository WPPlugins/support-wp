<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Lean option usage sampling and option priming. Runs before all regular
 * plugins (loaded by the shared mu-plugin loader, see
 * SUPPORT_WP_EARLY_LOADER) or, without the loader, when support-wp itself is
 * loaded. Must not depend on the rest of the plugin.
 *
 * Sampling: only one of `divisor` requests per context is observed. For
 * those, the filter 'pre_option' (WP 6.1+) notes every option name read
 * through get_option(); at shutdown a single upsert adds them to the usage
 * table, together with one summary row per request (queries, time, memory).
 * Whether an option is missing, autoloaded or loaded on demand is taken
 * from the runtime cache, not from extra queries. All other requests only
 * pay for one mt_rand().
 *
 * Priming: in mode 'prime' the option names the weekly analysis found to
 * be read often (but not autoloaded) or missing are loaded with one query
 * via wp_prime_option_caches(). Skipped with a persistent object cache,
 * where these options are cached already. One in ten sampled requests runs
 * without priming (control group), so the benefit can be measured.
 *
 * Neither part changes stored data: get_option() returns the same values.
 */
final class SUPPORT_WP_OPTION_COLLECTOR
{
	public const STATE_OPTION = 'support_wp_options_state';

	// 'auto' follows this default: priming starts by itself once the first analysis found enough samples
	public const DEFAULT_MODE = 'prime';
	public const MODES = ['auto', 'collect', 'prime', 'off'];

	public const CONTEXTS = ['frontend', 'admin', 'ajax', 'rest', 'cron'];
	public const DEFAULT_DIVISORS = ['frontend' => 10, 'admin' => 3, 'ajax' => 10, 'rest' => 5, 'cron' => 3];
	public const DIVISOR_MAX = 200;

	// Summary rows of the usage table (one per sampled request):
	// '' = no priming possible, ':primed' = primed, ':control' = primed mode but left out
	public const ROW_NONE = '';
	public const ROW_PRIMED = ':primed';
	public const ROW_CONTROL = ':control';
	public const SUMMARY_ROWS = [self::ROW_NONE, self::ROW_PRIMED, self::ROW_CONTROL];

	public const TABLE = 'support_wp_option_usage';
	public const MAX_NAME_LENGTH = 180;

	private const CONTROL_DIVISOR = 10;
	private const MAX_NAMES = 3000;
	private const INSERT_CHUNK = 500;

	private static bool $booted = false;
	private static bool $early = false;
	private static string $context = '';
	private static string $group = self::ROW_NONE;
	private static array $seen = [];

	/**
	 * $early: called by the mu-plugin loader (true) or when support-wp is
	 * loaded (false: options read by earlier plugins are missed).
	 */
	public static function boot($early)
	{
		if(self::$booted) { return; }
		self::$booted = true;

		if(!self::is_supported() || (defined('WP_CLI') && WP_CLI) || wp_installing())
		{
			return;
		}

		$state = self::get_state();
		$mode = self::effective_mode($state);
		if($mode === 'off')
		{
			return;
		}

		$context = self::context();
		if($context === '')
		{
			return;
		}

		$divisor = self::divisor($state, $context);
		$sampled = $divisor <= 1 || mt_rand(1, $divisor) === 1;

		if($mode === 'prime' && !wp_using_ext_object_cache())
		{
			$names = isset($state['prime'][$context]) && is_array($state['prime'][$context]) ? $state['prime'][$context] : [];
			if(!empty($names))
			{
				if($sampled && !(defined('SUPPORT_WP_OPTIONS_NO_CONTROL') && SUPPORT_WP_OPTIONS_NO_CONTROL) && mt_rand(1, self::CONTROL_DIVISOR) === 1)
				{
					self::$group = self::ROW_CONTROL;
				}
				else
				{
					wp_prime_option_caches($names);
					self::$group = self::ROW_PRIMED;
				}
			}
		}

		if(!$sampled)
		{
			return;
		}

		self::$early = (bool) $early;
		self::$context = $context;

		add_filter('pre_option', [self::class, 'hit'], PHP_INT_MAX, 2);
		add_action('shutdown', [self::class, 'flush'], PHP_INT_MAX);
	}

	// WordPress version with wp_prime_option_caches() and the on/off/auto autoload values; single sites only
	public static function is_supported()
	{
		global $wp_version;

		return !is_multisite()
			&& function_exists('wp_prime_option_caches')
			&& isset($wp_version) && version_compare($wp_version, '6.6', '>=');
	}

	public static function get_state()
	{
		$state = get_option(self::STATE_OPTION);

		return is_array($state) ? $state : [];
	}

	public static function effective_mode($state = null)
	{
		if(defined('SUPPORT_WP_OPTIONS_OFF') && SUPPORT_WP_OPTIONS_OFF)
		{
			return 'off';
		}

		$state = is_array($state) ? $state : self::get_state();
		$mode = isset($state['mode']) && in_array($state['mode'], self::MODES, true) ? $state['mode'] : 'auto';

		return $mode === 'auto' ? self::DEFAULT_MODE : $mode;
	}

	public static function divisor($state, $context)
	{
		$divisor = isset($state['divisor'][$context]) ? (int) $state['divisor'][$context] : (self::DEFAULT_DIVISORS[$context] ?? 10);

		return max(1, min(self::DIVISOR_MAX, $divisor));
	}

	// frontend, admin, ajax, rest or cron; '' for requests that are not sampled
	public static function context()
	{
		if(defined('DOING_CRON') && DOING_CRON) { return 'cron'; }
		if(defined('DOING_AJAX') && DOING_AJAX) { return 'ajax'; }
		if(defined('REST_REQUEST') && REST_REQUEST) { return 'rest'; }

		// REST_REQUEST is only defined once the request is parsed
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		if(str_contains($uri, '/wp-json/') || str_contains($uri, 'rest_route=')) { return 'rest'; }

		if(defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) { return ''; }
		if(is_admin()) { return 'admin'; }

		return 'frontend';
	}

	public static function hit($pre, $option)
	{
		$option = (string) $option;

		if(isset(self::$seen[$option]))
		{
			// one that was short-circuited once still counts as read from the database when it is not the next time
			if($pre === false) { self::$seen[$option] = 'db'; }
			return $pre;
		}

		// longer names do not fit the usage table (index length on old MySQL versions)
		if($option === '' || $option[0] === ':' || strlen($option) > self::MAX_NAME_LENGTH || str_starts_with($option, '_transient_') || str_starts_with($option, '_site_transient_'))
		{
			return $pre;
		}

		if(count(self::$seen) < self::MAX_NAMES)
		{
			// another plugin answered the option itself (pre_option_* filter): never read from the database
			self::$seen[$option] = $pre === false ? 'db' : 'short';
		}

		return $pre;
	}

	public static function flush()
	{
		global $wpdb;

		remove_filter('pre_option', [self::class, 'hit'], PHP_INT_MAX);

		if(self::$context === '' || !isset($wpdb))
		{
			return;
		}

		try
		{
			$notoptions = wp_cache_get('notoptions', 'options');
			$notoptions = is_array($notoptions) ? $notoptions : [];
			$alloptions = wp_cache_get('alloptions', 'options');
			$alloptions = is_array($alloptions) ? $alloptions : [];

			$week = (int) gmdate('oW');
			$now = gmdate('Y-m-d H:i:s');
			$early = self::$early ? 1 : 0;

			$rows = [];

			// summary row of this request
			$rows[] = [self::$group, 1, '', (int) get_num_queries(), (int) round(timer_float() * 1000), (int) round(memory_get_peak_usage() / 1024)];

			foreach(self::$seen as $option => $source)
			{
				if($source === 'short') { $status = 'short'; }
				elseif(isset($notoptions[$option])) { $status = 'missing'; }
				elseif(array_key_exists($option, $alloptions)) { $status = 'autoload'; }
				else { $status = 'loaded'; }

				$rows[] = [$option, 1, $status, 0, 0, 0];
			}

			$table = $wpdb->prefix.self::TABLE;
			$suppress = $wpdb->suppress_errors(true);

			foreach(array_chunk($rows, self::INSERT_CHUNK) as $chunk)
			{
				$values = [];
				foreach($chunk as $row)
				{
					$values[] = $wpdb->prepare('(%d, %s, %s, %d, %s, %d, %d, %d, %d, %s)', $week, self::$context, $row[0], $row[1], $row[2], $early, $row[3], $row[4], $row[5], $now);
				}

				$wpdb->query("INSERT INTO `{$table}` (week, context, option_name, hits, status, early, queries_sum, time_ms_sum, mem_kb_sum, last_seen) VALUES "
					.implode(',', $values)
					." ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits), status = VALUES(status), early = LEAST(early, VALUES(early)),"
					." queries_sum = queries_sum + VALUES(queries_sum), time_ms_sum = time_ms_sum + VALUES(time_ms_sum),"
					." mem_kb_sum = mem_kb_sum + VALUES(mem_kb_sum), last_seen = VALUES(last_seen)");
			}

			$wpdb->suppress_errors($suppress);
		}
		catch(Throwable $e)
		{
			// sampling must never break a request
		}
	}
}

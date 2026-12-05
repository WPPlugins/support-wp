<?php

if(!defined('ABSPATH')) { exit; }

require_once __DIR__.'/capture.php';

/**
 * Error tracking: PHP fatal errors and JavaScript errors (frontend and admin)
 * are aggregated per fingerprint in their own table, with the plugin/theme
 * that caused them, the stack trace and the code around it. The Supra Panel
 * pulls them as inventory section "errors" (see SUPPORT_WP_REST::get_site_errors()),
 * the Log tab lists them.
 *
 * PHP fatals are caught by a shutdown function (capture.php). To also catch
 * fatals while plugins are loaded, a small mu-plugin loader includes it
 * before all regular plugins; without the loader the module registers it
 * itself, which covers everything from support-wp onwards.
 */
class SUPPORT_WP_ERRORS
{
	private const TABLE = 'support_wp_errors';

	private const MAX_FINGERPRINTS = 500;
	private const RETENTION_DAYS = 30;
	private const INVENTORY_LIMIT = 100;

	private const JS_MAX_BODY_BYTES = 16384;
	private const JS_MAX_STACK_BYTES = 8192;
	private const JS_RATE_LIMIT = 30;
	private const JS_RATE_LIMIT_SITE = 300;
	private const JS_RATE_WINDOW = 600;

	public function __construct()
	{
		// default options (switched on); network-wide on a multisite
		if(is_multisite())
		{
			add_filter('support_wp_multisite_options', [$this, 'support_wp_options']);
		}
		else
		{
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// its own settings group: the Log tab already has a form for
			// support_wp_settings_log, and options.php resets every option of a
			// group that is missing in the submitted form
			add_action('admin_init', [$this, 'admin_init_register_settings']);
		}

		// the PHP fatal capture is a part of the shared mu-plugin loader
		add_filter('support_wp_early_features', [$this, 'early_features']);

		// install or remove the mu-plugin loader when the PHP switch changes
		add_action('add_option_support_wp_errors_php', [$this, 'sync_loader']);
		add_action('update_option_support_wp_errors_php', [$this, 'sync_loader']);
		add_action('add_site_option_support_wp_errors_php', [$this, 'sync_loader']);
		add_action('update_site_option_support_wp_errors_php', [$this, 'sync_loader']);

		// fallback without the loader: catch fatals from here on
		if(self::is_enabled('php') && !defined('SUPPORT_WP_ERRORS_EARLY'))
		{
			require_once __DIR__.'/early.php';
		}

		// fatals that happened before the module was loaded
		add_action('init', [$this, 'import_spool'], 1);

		if(self::is_enabled('js'))
		{
			add_action('wp_head', [$this, 'print_js_collector'], 1);
			add_action('admin_head', [$this, 'print_js_collector'], 1);
		}

		// tab PHP & JavaScript errors of the log (SUPPORT_WP_LOG::support_wp_settings_tab_log_errors())
		add_action('support_wp_settings_tab_log_after', [$this, 'render_log_section']);

		// detail and clear actions as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_errors_details', [$this, 'wp_ajax_support_wp_errors_details']);
		add_action('wp_ajax_support_wp_errors_clear', [$this, 'wp_ajax_support_wp_errors_clear']);

		// daily cleanup, together with the debug.log trimming
		add_action('support_wp_clear_log_files', [$this, 'cleanup']);

		// create or delete the table and the loader
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}

	function support_wp_options($options)
	{
		$options['support_wp_errors_php'] = 'yes';
		$options['support_wp_errors_js'] = 'yes';

		return $options;
	}

	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_log_errors', 'support_wp_errors_php');
		register_setting('support_wp_settings_log_errors', 'support_wp_errors_js');
	}

	// $kind 'php' or 'js'; a missing option counts as on (the default)
	public static function is_enabled($kind)
	{
		$option = 'support_wp_errors_'.$kind;
		$value = is_multisite() ? get_site_option($option, 'yes') : get_option($option, 'yes');

		return $value === 'yes';
	}

	public static function set_enabled($kind, $enabled)
	{
		$option = 'support_wp_errors_'.$kind;
		$value = $enabled ? 'yes' : 'no';

		if(is_multisite())
		{
			update_site_option($option, $value);
		}
		else
		{
			update_option($option, $value, false);
		}

		// the option hooks do not fire when the value did not change
		if($kind === 'php')
		{
			self::sync_loader();
		}
	}

	private static function table()
	{
		global $wpdb;

		return $wpdb->base_prefix.self::TABLE;
	}

	/* ============================================================
	 * Recording
	 * ============================================================ */

	/**
	 * Stores one error: a new fingerprint is inserted with its trace and code
	 * context, a known one only counts up. $raw comes from capture.php or the
	 * JS endpoint: kind, level, message, frames (file, line, col, function),
	 * code_context, context, url, time. Returns false if the database is not
	 * usable, so the caller can spool the error instead.
	 */
	public static function record(array $raw)
	{
		global $wpdb;

		if(!isset($wpdb) || !is_object($wpdb) || !function_exists('wp_normalize_path'))
		{
			return false;
		}

		try
		{
			$kind = ($raw['kind'] ?? '') === 'js' ? 'js' : 'php';
			$frames = array_slice(array_values(array_filter((array) ($raw['frames'] ?? []), 'is_array')), 0, SUPPORT_WP_ERRORS_CAPTURE::MAX_FRAMES);
			if(empty($frames))
			{
				$frames = [['file' => '', 'line' => 0, 'col' => 0, 'function' => '']];
			}

			// the first frame in a plugin, mu-plugin or theme caused it, not the
			// core function it called (wpdb, apply_filters, jQuery, ...)
			$culprit = $frames[0];
			$source = null;
			foreach($frames as $frame)
			{
				$frame_source = SUPPORT_WP_HELPER::get_source_for_file((string) ($frame['file'] ?? ''));
				if(in_array($frame_source['type'], ['plugin', 'mu-plugin', 'theme'], true))
				{
					$culprit = $frame;
					$source = $frame_source;
					break;
				}
			}
			if($source === null)
			{
				$source = SUPPORT_WP_HELPER::get_source_for_file((string) ($frames[0]['file'] ?? ''));
			}

			$message = mb_substr((string) ($raw['message'] ?? ''), 0, 2000);
			$file = self::relative_path((string) ($frames[0]['file'] ?? ''));
			$line = (int) ($frames[0]['line'] ?? 0);
			$col = (int) ($frames[0]['col'] ?? 0);

			// the table is shared by all sites of a multisite
			$fingerprint = sha1(implode('|', [
				get_current_blog_id(),
				$kind,
				self::normalize_message($message),
				self::relative_path((string) ($culprit['file'] ?? '')),
				(int) ($culprit['line'] ?? 0),
				// minified JS: everything is on line 1
				$kind === 'js' ? (int) ($culprit['col'] ?? 0) : 0,
			]));

			$trace = array_map(function($frame) {
				return [
					'file' => self::relative_path((string) ($frame['file'] ?? '')),
					'line' => (int) ($frame['line'] ?? 0),
					'col' => (int) ($frame['col'] ?? 0),
					'function' => mb_substr((string) ($frame['function'] ?? ''), 0, 255),
				];
			}, $frames);

			$code_context = array_map(function($context) {
				$context['file'] = self::relative_path((string) ($context['file'] ?? ''));
				return $context;
			}, array_values(array_filter((array) ($raw['code_context'] ?? []), 'is_array')));

			$context = in_array($raw['context'] ?? '', ['frontend', 'admin', 'ajax', 'rest', 'cron', 'cli'], true) ? $raw['context'] : 'frontend';
			$url = mb_substr((string) ($raw['url'] ?? ''), 0, 255);
			$time = gmdate('Y-m-d H:i:s', !empty($raw['time']) ? (int) $raw['time'] : time());

			// caused by a page check of a safe update run; only named then, so the
			// recording keeps working until dbDelta has added the column
			$check = !empty($raw['check']);
			$check_count = $check ? ', check_count = check_count + 1' : '';

			$table = self::table();
			$suppress = $wpdb->suppress_errors(true);

			$exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE fingerprint = %s", [$table, $fingerprint]));
			if($wpdb->last_error !== '')
			{
				$wpdb->suppress_errors($suppress);
				return false;
			}

			if($exists)
			{
				$result = $wpdb->query($wpdb->prepare(
					"UPDATE %i SET count = count + 1".$check_count.", last_seen = GREATEST(last_seen, %s), last_url = %s WHERE id = %d",
					[$table, $time, $url, (int) $exists]
				));
			}
			else
			{
				// full: only known errors are still counted
				$total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", [$table]));
				if($total >= self::MAX_FINGERPRINTS)
				{
					$wpdb->suppress_errors($suppress);
					return true;
				}

				// atomic upsert - the same error may hit several requests at once
				$result = $wpdb->query($wpdb->prepare(
					"INSERT INTO %i (blog_id, fingerprint, kind, level, message, file, line, col, source_type, source_slug, source_name, source_version, context, url, last_url, trace, code_context, count".($check ? ', check_count' : '').", first_seen, last_seen)
					 VALUES (%d, %s, %s, %s, %s, %s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, 1".($check ? ', 1' : '').", %s, %s)
					 ON DUPLICATE KEY UPDATE count = count + 1".$check_count.", last_seen = GREATEST(last_seen, VALUES(last_seen)), last_url = VALUES(last_url)",
					[
						$table,
						get_current_blog_id(),
						$fingerprint,
						$kind,
						mb_substr((string) ($raw['level'] ?? ''), 0, 40),
						$message,
						mb_substr($file, 0, 255),
						$line,
						$col,
						$source['type'],
						mb_substr($source['slug'], 0, 191),
						mb_substr($source['name'], 0, 191),
						mb_substr($source['version'], 0, 40),
						$context,
						$url,
						$url,
						wp_json_encode($trace),
						wp_json_encode($code_context),
						$time,
						$time,
					]
				));
			}

			$wpdb->suppress_errors($suppress);

			return $result !== false;
		}
		catch(Throwable $e)
		{
			return false;
		}
	}

	// Numbers, hex values and quoted paths vary between occurrences of the same error
	private static function normalize_message($message)
	{
		$message = preg_replace('/(["\'])(?:\/|[a-z]:[\\\\\/])[^"\']*\1/i', '"PATH"', $message);
		$message = preg_replace('/0x[0-9a-f]+/i', '0x?', (string) $message);
		$message = preg_replace('/\d+/', 'N', (string) $message);

		return (string) $message;
	}

	// Paths relative to the WordPress root; URLs (unmapped JS files) stay as they are
	private static function relative_path($path)
	{
		$path = SUPPORT_WP_ERRORS_CAPTURE::normalize_path($path);
		$root = rtrim(SUPPORT_WP_ERRORS_CAPTURE::normalize_path(ABSPATH), '/').'/';

		return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
	}

	function import_spool()
	{
		$path = SUPPORT_WP_ERRORS_CAPTURE::spool_path();
		if($path === '' || !is_file($path))
		{
			return;
		}

		// claim the file first, so parallel requests do not import it twice
		$claimed = $path.'.'.wp_generate_password(8, false).'.importing';
		if(!@rename($path, $claimed))
		{
			return;
		}

		$lines = @file($claimed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		wp_delete_file($claimed);

		if(!is_array($lines))
		{
			return;
		}

		foreach($lines as $line)
		{
			$raw = json_decode($line, true);
			if(!is_array($raw)) { continue; }

			if(!self::record($raw))
			{
				// the database is still not usable: back into the spool
				SUPPORT_WP_ERRORS_CAPTURE::spool($raw);
			}
		}
	}

	function cleanup()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE last_seen < %s", [
			self::table(),
			gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS),
		]));
	}

	// null deletes every error of this site
	public static function clear($fingerprints = null)
	{
		global $wpdb;

		$table = self::table();

		if($fingerprints === null)
		{
			return (int) $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE blog_id = %d", [$table, get_current_blog_id()]));
		}

		$fingerprints = array_values(array_filter(array_map('strval', (array) $fingerprints), function($fingerprint) {
			return (bool) preg_match('/^[0-9a-f]{40}$/', $fingerprint);
		}));

		if(empty($fingerprints))
		{
			return 0;
		}

		$placeholders = implode(',', array_fill(0, count($fingerprints), '%s'));

		return (int) $wpdb->query($wpdb->prepare(
			"DELETE FROM %i WHERE blog_id = %d AND fingerprint IN ($placeholders)",
			array_merge([$table, get_current_blog_id()], $fingerprints)
		));
	}

	/* ============================================================
	 * JavaScript errors
	 * ============================================================ */

	// Inline in <head> at priority 1, so it is in place before any other script runs
	function print_js_collector()
	{
		static $printed = false;
		if($printed) { return; }
		$printed = true;

		// minified copy, printed on every page; falls back to the source if it is missing
		$script = @file_get_contents(SUPPORT_WP_DIR.'/assets/js/error-collector.min.js');
		if(!is_string($script) || $script === '')
		{
			$script = @file_get_contents(SUPPORT_WP_DIR.'/assets/js/error-collector.js');
		}

		if(!is_string($script) || $script === '')
		{
			return;
		}

		$config = [
			'endpoint' => self::get_js_endpoint_url(),
			'context' => is_admin() ? 'admin' : 'frontend',
		];

		wp_print_inline_script_tag('window.supportWpErrors = '.wp_json_encode($config).";\n".$script, ['id' => 'support-wp-error-collector']);
	}

	// Avoid rest_url() so it keeps working even if pretty permalinks are broken
	public static function get_js_endpoint_url()
	{
		return add_query_arg(['rest_route' => '/support-wp/v1/errors/js'], trailingslashit((string) get_option('home')));
	}

	/**
	 * Public endpoint the collector posts to (sendBeacon, text/plain). Always
	 * answers 204 - it is open to everyone, so it reveals nothing and every
	 * check fails silently.
	 */
	public static function rest_js_error(WP_REST_Request $request)
	{
		$response = new WP_REST_Response(null, 204);

		if(!self::is_enabled('js'))
		{
			return $response;
		}

		$body = (string) $request->get_body();
		if($body === '' || strlen($body) > self::JS_MAX_BODY_BYTES)
		{
			return $response;
		}

		// per client and for the whole site; the IP itself is never stored
		$rate_key = 'support_wp_errors_js_'.substr(hash_hmac('sha256', self::client_ip(), wp_salt('nonce')), 0, 24);
		$rate_count = (int) get_transient($rate_key);
		$site_count = (int) get_transient('support_wp_errors_js_site');
		if($rate_count >= self::JS_RATE_LIMIT || $site_count >= self::JS_RATE_LIMIT_SITE)
		{
			return $response;
		}
		set_transient($rate_key, $rate_count + 1, self::JS_RATE_WINDOW);
		set_transient('support_wp_errors_js_site', $site_count + 1, self::JS_RATE_WINDOW);

		$data = json_decode($body, true);
		if(!is_array($data))
		{
			return $response;
		}

		$message = trim(mb_substr((string) ($data['message'] ?? ''), 0, 1000));
		$filename = (string) ($data['filename'] ?? '');
		$stack = substr((string) ($data['stack'] ?? ''), 0, self::JS_MAX_STACK_BYTES);

		if($message === '' || preg_match('/^Script error\.?$/i', $message))
		{
			return $response;
		}

		$frames = self::parse_js_stack($stack);
		if(empty($frames) && $filename !== '')
		{
			$frames[] = [
				'url' => $filename,
				'line' => (int) ($data['lineno'] ?? 0),
				'col' => (int) ($data['colno'] ?? 0),
				'function' => '',
			];
		}

		// only errors of this website's own scripts (or inline scripts of its pages)
		$own = false;
		foreach($frames as $index => $frame)
		{
			if(!self::is_own_url($frame['url']))
			{
				continue;
			}

			$own = true;
			$path = self::url_to_path($frame['url']);
			$frames[$index]['file'] = $path !== '' ? $path : self::strip_url_query($frame['url']);
		}

		if(!$own)
		{
			return $response;
		}

		$frames = array_values(array_filter($frames, function($frame) { return isset($frame['file']); }));
		$frames = array_map(function($frame) {
			unset($frame['url']);
			return $frame;
		}, $frames);

		self::record([
			'kind' => 'js',
			'level' => mb_substr(sanitize_text_field((string) ($data['type'] ?? 'Error')), 0, 40),
			'message' => $message,
			'frames' => $frames,
			'code_context' => SUPPORT_WP_ERRORS_CAPTURE::frames_code_context($frames),
			'context' => ($data['context'] ?? '') === 'admin' ? 'admin' : 'frontend',
			'url' => mb_substr((string) strtok((string) ($data['page'] ?? ''), '?#'), 0, 255),
			'time' => time(),
			'check' => SUPPORT_WP_ERRORS_CAPTURE::is_update_check(),
		]);

		return $response;
	}

	// Behind Cloudflare or another proxy REMOTE_ADDR is the proxy, a different
	// one per request. The forwarded headers can be forged, which only buys
	// more per-client buckets - the site-wide limit still applies.
	private static function client_ip()
	{
		foreach(['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $header)
		{
			if(!empty($_SERVER[$header]))
			{
				return trim(explode(',', (string) $_SERVER[$header])[0]);
			}
		}

		return '';
	}

	// Chrome/Edge "    at fn (https://x/a.js:1:2)" or "    at https://x/a.js:1:2",
	// Firefox/Safari "fn@https://x/a.js:1:2"
	private static function parse_js_stack($stack)
	{
		$frames = [];

		foreach(preg_split('/\R/', $stack) as $line)
		{
			if(count($frames) >= SUPPORT_WP_ERRORS_CAPTURE::MAX_FRAMES) { break; }

			$line = trim($line);

			if(preg_match('/^at\s+(?:(.*?)\s+\()?((?:https?|file):\/\/[^\s)]+?):(\d+):(\d+)\)?$/', $line, $m)
				|| preg_match('/^(.*?)@((?:https?|file):\/\/[^\s]+?):(\d+):(\d+)$/', $line, $m))
			{
				$frames[] = [
					'url' => $m[2],
					'line' => (int) $m[3],
					'col' => (int) $m[4],
					'function' => mb_substr((string) $m[1], 0, 255),
				];
			}
		}

		return $frames;
	}

	private static function is_own_url($url)
	{
		$host = wp_parse_url((string) $url, PHP_URL_HOST);
		if(!is_string($host) || $host === '')
		{
			return false;
		}

		foreach([get_option('home'), get_option('siteurl')] as $base)
		{
			if(strcasecmp($host, (string) wp_parse_url((string) $base, PHP_URL_HOST)) === 0)
			{
				return true;
			}
		}

		return false;
	}

	// Script URL -> file of this installation (wp-content, wp-includes, wp-admin), else ''
	private static function url_to_path($url)
	{
		$path = (string) wp_parse_url((string) $url, PHP_URL_PATH);
		if($path === '' || !preg_match('/\.js$/i', $path))
		{
			return '';
		}

		$map = [
			content_url('/') => WP_CONTENT_DIR,
			includes_url('/') => ABSPATH.WPINC,
			admin_url('/') => ABSPATH.'wp-admin',
		];

		foreach($map as $base_url => $dir)
		{
			$base_path = trailingslashit((string) wp_parse_url($base_url, PHP_URL_PATH));
			if(!str_starts_with($path, $base_path))
			{
				continue;
			}

			$relative = rawurldecode(substr($path, strlen($base_path)));
			if(str_contains($relative, '..'))
			{
				return '';
			}

			return SUPPORT_WP_ERRORS_CAPTURE::normalize_path(trailingslashit($dir).$relative);
		}

		return '';
	}

	private static function strip_url_query($url)
	{
		return mb_substr((string) strtok((string) $url, '?#'), 0, 255);
	}

	/* ============================================================
	 * Supra Panel
	 * ============================================================ */

	public static function get_inventory()
	{
		global $wpdb;

		$table = self::table();
		$blog_id = get_current_blog_id();

		$total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE blog_id = %d", [$table, $blog_id]));
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM %i WHERE blog_id = %d ORDER BY last_seen DESC LIMIT %d",
			[$table, $blog_id, self::INVENTORY_LIMIT]
		), ARRAY_A);

		return [
			'generated_at' => gmdate('c'),
			'php_enabled' => self::is_enabled('php'),
			'js_enabled' => self::is_enabled('js'),
			'early_capture' => self::is_loader_active(),
			'total' => $total,
			'entries' => array_map([self::class, 'format_entry'], is_array($rows) ? $rows : []),
		];
	}

	private static function format_entry(array $row)
	{
		$trace = json_decode((string) $row['trace'], true);
		$code_context = json_decode((string) $row['code_context'], true);

		return [
			'fingerprint' => $row['fingerprint'],
			'kind' => $row['kind'],
			'level' => $row['level'],
			'message' => $row['message'],
			'file' => $row['file'],
			'line' => (int) $row['line'],
			'col' => (int) $row['col'],
			'source' => [
				'type' => $row['source_type'],
				'slug' => $row['source_slug'],
				'name' => $row['source_name'],
				'version' => $row['source_version'],
			],
			'context' => $row['context'],
			'url' => $row['url'],
			'last_url' => $row['last_url'],
			'count' => (int) $row['count'],
			// how often the page checks of safe update runs caused it (null before the column exists)
			'check_count' => isset($row['check_count']) ? (int) $row['check_count'] : null,
			'first_seen' => gmdate('c', strtotime($row['first_seen'].' UTC')),
			'last_seen' => gmdate('c', strtotime($row['last_seen'].' UTC')),
			'trace' => is_array($trace) ? $trace : [],
			'code_context' => is_array($code_context) ? $code_context : [],
		];
	}

	/* ============================================================
	 * mu-plugin loader
	 * ============================================================ */

	// The PHP fatal capture is loaded by the shared loader (SUPPORT_WP_EARLY_LOADER)
	function early_features($features)
	{
		if(self::is_enabled('php'))
		{
			$features[] = 'errors';
		}

		return $features;
	}

	// The loader of this request ran and included the error capture
	public static function is_loader_active()
	{
		return SUPPORT_WP_EARLY_LOADER::is_active('errors');
	}

	public static function sync_loader()
	{
		return SUPPORT_WP_EARLY_LOADER::sync();
	}

	// Returns '' on success, otherwise the reason why the loader is missing
	public static function install_loader()
	{
		return SUPPORT_WP_EARLY_LOADER::sync();
	}

	/* ============================================================
	 * Log tab
	 * ============================================================ */

	function render_log_section($log)
	{
		global $wpdb, $supportWpHelper;

		$table = self::table();
		$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE blog_id = %d", [$table, get_current_blog_id()]), ARRAY_A);
		$rows = is_array($rows) ? $rows : [];

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('PHP & JavaScript errors', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Error tracking', 'support-wp').'</h3>';

				echo '<p>'.sprintf(esc_html__('PHP fatal errors and JavaScript errors (frontend and admin) are recorded independently of debug.log and grouped per error, with the plugin or theme that caused it, the stack trace and the code around it. They are kept for %d days and can be retrieved by WP Supra. No IP addresses or query strings are stored.', 'support-wp'), self::RETENTION_DAYS).'</p>';

				if(self::is_enabled('php'))
				{
					if(self::is_loader_active())
					{
						echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('Early capture is active: %s catches PHP fatal errors before all other plugins are loaded.', 'support-wp'), '<code>mu-plugins/'.esc_html(SUPPORT_WP_EARLY_LOADER::FILE).'</code>').'</div>';
					}
					else
					{
						echo '<div class="support-wp-notice support-wp-notice-warning">'.sprintf(esc_html__('Early capture is not active, the loader %s could not be created (managed hosting, missing write permissions or an existing file of the same name). PHP fatal errors are only caught from this plugin onwards; errors while loading plugins that are loaded earlier are missed.', 'support-wp'), '<code>mu-plugins/'.esc_html(SUPPORT_WP_EARLY_LOADER::FILE).'</code>').'</div>';
					}
				}

				if(!is_multisite())
				{
					$supportWpHelper->settings_tab_form_open('support_wp_settings_log_errors', 'log_errors');
						foreach(['php' => __('Record PHP fatal errors?', 'support-wp'), 'js' => __('Record JavaScript errors?', 'support-wp')] as $kind => $label)
						{
							$option = 'support_wp_errors_'.$kind;
							echo '<div class="support-wp-settings-item">';
								echo '<div class="support-wp-settings-item-label">';
									echo '<label class="support-wp-label" for="'.esc_attr($option).'">'.esc_html($label).'</label>';
								echo '</div>';
								echo '<div class="support-wp-settings-item-input">';
									echo '<input type="hidden" name="'.esc_attr($option).'" value="no">';
									echo '<input type="checkbox" id="'.esc_attr($option).'" name="'.esc_attr($option).'" value="yes" '.checked(true, self::is_enabled($kind), false).'>';
								echo '</div>';
							echo '</div>';
						}
					$supportWpHelper->settings_tab_form_close('log_errors');
				}
				else
				{
					echo '<p class="support-wp-description">'.sprintf(esc_html__('PHP fatal errors: %1$s, JavaScript errors: %2$s (network-wide, can be switched in WP Supra).', 'support-wp'),
						self::is_enabled('php') ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp'),
						self::is_enabled('js') ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')
					).'</p>';
				}

				if(!empty($rows))
				{
					echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
						$supportWpHelper->modal_trigger_button(esc_html__('Delete all errors', 'support-wp'), 'support_wp_errors_clear', 'support_wp_errors_clear');
					echo '</div>';
				}
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Recorded errors', 'support-wp').'</h3>';

				$entries = array_map(function($row) {
					return [
						'id' => (int) $row['id'],
						'kind' => $row['kind'] === 'js' ? 'JS' : 'PHP',
						'level' => (string) $row['level'],
						'message' => (string) $row['message'],
						'source' => self::source_label($row),
						'context' => (string) $row['context'],
						'count' => (int) $row['count'],
						'first_seen' => (int) strtotime($row['first_seen'].' UTC'),
						'last_seen' => (int) strtotime($row['last_seen'].' UTC'),
						'details' => '',
					];
				}, $rows);

				$log->render_log_entries_table([
					'entries' => $entries,
					'hash' => '#support-wp-tab-log_errors',
					'per_page' => 25,
					'columns' => [
						'kind' => __('Type', 'support-wp'),
						'message' => __('Message', 'support-wp'),
						'source' => __('Source', 'support-wp'),
						'context' => __('Context', 'support-wp'),
						'count' => __('Count', 'support-wp'),
						'first_seen' => __('First seen', 'support-wp'),
						'last_seen' => __('Last seen', 'support-wp'),
						'details' => __('Actions', 'support-wp'),
					],
					'default_orderby' => 'last_seen',
					'default_order' => 'DESC',
					'sortable' => ['kind', 'source', 'context', 'count', 'first_seen', 'last_seen'],
					'filters' => [
						'kind' => [
							'' => __('All', 'support-wp'),
							'PHP' => 'PHP',
							'JS' => 'JavaScript',
						],
					],
					'search_columns' => ['message', 'source'],
					'render_cb' => function($row, $field) use ($supportWpHelper) {
						switch($field) {
							case 'kind': {
								$cls = $row['kind'] === 'PHP' ? 'support-wp-tag support-wp-tag-red' : 'support-wp-tag support-wp-tag-orange';
								return '<span class="'.$cls.'" title="'.esc_attr($row['level']).'">'.esc_html($row['kind']).'</span>';
							}
							case 'message': {
								$full = $row['message'];
								$short = mb_strlen($full) > 150 ? mb_substr($full, 0, 150).'…' : $full;
								return '<span title="'.esc_attr($full).'">'.esc_html($short).'</span>';
							}
							case 'count': {
								return '<span class="support-wp-tag">'.esc_html($row['count']).'</span>';
							}
							case 'first_seen':
							case 'last_seen': {
								return $row[$field] ? esc_html(wp_date('d.m.Y H:i:s', $row[$field])) : '';
							}
							case 'details': {
								ob_start();
								$supportWpHelper->modal_trigger_button(esc_html__('Details', 'support-wp'), 'support_wp_errors_details', 'support_wp_errors_details', 'button button-secondary', ['id' => $row['id']], true);
								return ob_get_clean();
							}
							default: {
								return esc_html($row[$field]);
							}
						}
					},
					'param_prefix' => 'qa_errors',
				]);
			echo '</div>';

		echo '</div>';
	}

	private static function source_label(array $row)
	{
		$name = $row['source_name'] !== '' ? $row['source_name'] : $row['source_slug'];

		switch($row['source_type']) {
			case 'plugin': $label = sprintf(__('Plugin %s', 'support-wp'), $name); break;
			case 'mu-plugin': $label = sprintf(__('MU plugin %s', 'support-wp'), $name); break;
			case 'theme': $label = sprintf(__('Theme %s', 'support-wp'), $name); break;
			case 'core': $label = 'WordPress'; break;
			default: $label = $name !== '' ? $name : __('Unknown', 'support-wp');
		}

		return $row['source_version'] !== '' ? $label.' '.$row['source_version'] : $label;
	}

	/* ============================================================
	 * Modals (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_errors_details()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_errors_details');

		$id = isset($_REQUEST['id']) ? (int) $_REQUEST['id'] : 0;
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d AND blog_id = %d", [self::table(), $id, get_current_blog_id()]), ARRAY_A);

		ob_start();

		if(!$row)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This error no longer exists.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$entry = self::format_entry($row);

		echo '<h2>'.esc_html($entry['kind'] === 'js' ? 'JavaScript' : 'PHP').' – '.esc_html($entry['level']).'</h2>';
		echo '<p><code style="white-space:pre-wrap;word-break:break-word;">'.esc_html($entry['message']).'</code></p>';

		echo '<table class="widefat striped rounded">';
			echo '<tbody>';
				$details = [
					__('Source', 'support-wp') => self::source_label($row),
					__('File', 'support-wp') => $entry['file'].($entry['line'] ? ':'.$entry['line'] : '').($entry['col'] ? ':'.$entry['col'] : ''),
					__('Context', 'support-wp') => $entry['context'],
					__('First URL', 'support-wp') => $entry['url'],
					__('Last URL', 'support-wp') => $entry['last_url'],
					__('Count', 'support-wp') => $entry['count'],
					__('First seen', 'support-wp') => wp_date('d.m.Y H:i:s', strtotime($entry['first_seen'])),
					__('Last seen', 'support-wp') => wp_date('d.m.Y H:i:s', strtotime($entry['last_seen'])),
				];
				foreach($details as $label => $value)
				{
					echo '<tr><td style="width:150px"><strong>'.esc_html($label).'</strong></td><td>'.esc_html($value).'</td></tr>';
				}
			echo '</tbody>';
		echo '</table>';

		if(!empty($entry['trace']))
		{
			echo '<h3>'.esc_html__('Stack trace', 'support-wp').'</h3>';
			echo '<pre style="white-space:pre-wrap;word-break:break-all;">';
				foreach($entry['trace'] as $index => $frame)
				{
					echo esc_html('#'.$index.' '.$frame['file'].($frame['line'] ? ':'.$frame['line'] : '').($frame['col'] ? ':'.$frame['col'] : '').($frame['function'] !== '' ? '  '.$frame['function'] : ''))."\n";
				}
			echo '</pre>';
		}

		foreach($entry['code_context'] as $context)
		{
			echo '<h3><code>'.esc_html($context['file'].':'.$context['line']).'</code></h3>';
			echo '<pre style="white-space:pre;overflow-x:auto;">';
				foreach((array) $context['lines'] as $offset => $text)
				{
					$number = (int) $context['start'] + $offset;
					$is_error_line = $number === (int) $context['line'];
					$prefix = !empty($context['col_start']) ? sprintf(__('col %d', 'support-wp'), (int) $context['col_start']) : str_pad((string) $number, 5, ' ', STR_PAD_LEFT);

					echo ($is_error_line ? '<strong>' : '').esc_html($prefix.($is_error_line ? ' > ' : '   ').$text).($is_error_line ? '</strong>' : '')."\n";
				}
			echo '</pre>';
		}

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_errors_clear()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_errors_clear');

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			self::clear();

			echo '<h2>'.esc_html__('PHP & JavaScript errors', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('All recorded errors have been deleted.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-log_errors');
		}

		echo '<h2>'.esc_html__('PHP & JavaScript errors', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('All recorded errors of this website are deleted permanently. Errors that occur again are recorded anew.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_errors_clear', 'support_wp_errors_clear');
		$supportWpHelper->modal_form_buttons(esc_html__('Delete all errors', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/* ============================================================
	 * Setup
	 * ============================================================ */

	function support_wp_activate()
	{
		global $wpdb;

		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';

		$table = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `$table` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`blog_id` bigint(20) DEFAULT 1 NOT NULL,
			`fingerprint` char(40) NOT NULL,
			`kind` varchar(10) NOT NULL,
			`level` varchar(40) DEFAULT '' NOT NULL,
			`message` text NOT NULL,
			`file` varchar(255) DEFAULT '' NOT NULL,
			`line` int(11) DEFAULT 0 NOT NULL,
			`col` int(11) DEFAULT 0 NOT NULL,
			`source_type` varchar(20) DEFAULT '' NOT NULL,
			`source_slug` varchar(191) DEFAULT '' NOT NULL,
			`source_name` varchar(191) DEFAULT '' NOT NULL,
			`source_version` varchar(40) DEFAULT '' NOT NULL,
			`context` varchar(20) DEFAULT '' NOT NULL,
			`url` varchar(255) DEFAULT '' NOT NULL,
			`last_url` varchar(255) DEFAULT '' NOT NULL,
			`trace` longtext NOT NULL,
			`code_context` longtext NOT NULL,
			`count` int(11) DEFAULT 0 NOT NULL,
			`check_count` int(11) DEFAULT 0 NOT NULL,
			`first_seen` datetime NOT NULL,
			`last_seen` datetime NOT NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `fingerprint` (`fingerprint`),
			KEY `blog_last_seen` (`blog_id`, `last_seen`)
		) $charset_collate;";

		dbDelta($sql);

		// the shared loader is written by SUPPORT_WP_EARLY_LOADER (support_wp_activate, priority 20)
	}

	function support_wp_deactivate()
	{
		// the shared loader is removed by SUPPORT_WP_EARLY_LOADER
	}

	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [self::table()]));

		$spool = SUPPORT_WP_ERRORS_CAPTURE::spool_path();
		if($spool !== '' && is_file($spool))
		{
			wp_delete_file($spool);
		}

		delete_site_option('support_wp_errors_php');
		delete_site_option('support_wp_errors_js');
	}
}

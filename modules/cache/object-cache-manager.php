<?php

if(!defined('ABSPATH')) { exit; }

require_once __DIR__.'/cache-config.php';

/**
 * Switches the object cache drop-in of this plugin (modules/cache/object-cache.php) on and off.
 *
 * Switching on writes a small wp-content/object-cache.php: the detected backend as constants plus a
 * require of the drop-in inside the plugin. So plugin updates reach the drop-in without rewriting the
 * file, wp-config.php is never touched, and if the plugin folder is gone the stub loads nothing and
 * WordPress falls back to its own cache (no fatal error).
 *
 * A file that is not ours (another cache plugin, the host) is never overwritten or removed.
 */
final class SUPPORT_WP_OBJECT_CACHE_MANAGER
{
	public const MARKER = 'support-wp object cache';
	private const LATENCY_WARN = 0.5; // ms per single get, above this the cache may be slower than the database

	public static function register_hooks()
	{
		// plugin activation and updates (see support_wp_plugin_updated): keep the stub's paths and sizes current,
		// in the admin as well for files replaced without a version change (FTP, deployments)
		add_action('support_wp_activate', [self::class, 'resync'], 20);
		add_action('admin_init', [self::class, 'resync']);
		add_action('support_wp_deactivate', [self::class, 'disable']);
		add_action('support_wp_uninstall', [self::class, 'disable']);
	}

	public static function path()
	{
		return rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/').'/object-cache.php';
	}

	private static function dropin_source()
	{
		return rtrim(str_replace('\\', '/', SUPPORT_WP_DIR), '/').'/modules/cache/object-cache.php';
	}

	private static function config_source()
	{
		return rtrim(str_replace('\\', '/', SUPPORT_WP_DIR), '/').'/modules/cache/cache-config.php';
	}

	/** Writes $content to $path without a moment in which another request could load a half written file */
	private static function write_atomic($path, $content)
	{
		$tmp = $path.'.tmp-'.bin2hex(random_bytes(4));
		if(@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $path))
		{
			@unlink($tmp);
			return false;
		}
		if(function_exists('opcache_invalidate'))
		{
			@opcache_invalidate($path, true);
		}
		return true;
	}

	/** 'ours', 'foreign' or 'none' */
	public static function file_state()
	{
		$path = self::path();
		if(!is_file($path))
		{
			return 'none';
		}

		return str_contains((string) @file_get_contents($path), self::MARKER) ? 'ours' : 'foreign';
	}

	/** Config written into our stub, null when it is not ours */
	public static function current_config()
	{
		if(self::file_state() !== 'ours')
		{
			return null;
		}

		$content = (string) @file_get_contents(self::path());
		if(!preg_match('/^\/\/ config: (\{.*\})$/m', $content, $match))
		{
			return null;
		}

		$config = json_decode($match[1], true);

		return is_array($config) ? $config : null;
	}

	/** The drop-in of this plugin is loaded in this request */
	public static function is_running()
	{
		return isset($GLOBALS['wp_object_cache']) && $GLOBALS['wp_object_cache'] instanceof SUPPORT_WP_Object_Cache;
	}

	/**
	 * Tests the servers of every backend (the one configured in wp-config.php, otherwise the local defaults, see
	 * SUPPORT_WP_CACHE_CONFIG) with a real write, read and delete and measures the latency of single reads.
	 * Nothing is left on the server.
	 *
	 * @return array[] backend => ['available', 'ok', 'host', 'port', 'source', 'label', 'candidate', 'latency' (ms per get), 'error']
	 */
	public static function detect()
	{
		$results = [];

		foreach(['redis', 'memcached'] as $backend)
		{
			$candidates = SUPPORT_WP_CACHE_CONFIG::candidates($backend);
			$first = $candidates[0];

			$results[$backend] = [
				'available' => $backend === 'redis' ? class_exists('Redis') : class_exists('Memcached'),
				'ok' => false,
				'host' => $first['host'],
				'port' => $first['port'],
				'source' => $first['source'],
				'label' => SUPPORT_WP_CACHE_CONFIG::describe($first),
				'candidate' => $first,
				'latency' => null,
				'error' => '',
			];

			if(!$results[$backend]['available'])
			{
				$results[$backend]['error'] = $backend === 'redis' ? 'PHP extension redis not loaded' : 'PHP extension memcached not loaded';
				continue;
			}

			$first_error = '';
			foreach($candidates as $candidate)
			{
				$test = self::test_server($candidate);
				if($test['ok'] || $first_error === '')
				{
					// keep the result of the first (configured) server when nothing works: its error is the useful one
					$results[$backend] = array_merge($results[$backend], $test, [
						'host' => $candidate['host'],
						'port' => $candidate['port'],
						'source' => $candidate['source'],
						'label' => SUPPORT_WP_CACHE_CONFIG::describe($candidate),
						'candidate' => $candidate,
					]);
					$first_error = $test['error'] !== '' ? $test['error'] : $first_error;
				}
				if($test['ok'])
				{
					break;
				}
			}
		}

		return $results;
	}

	/** The best working backend from detect(), null when none works */
	public static function best(array $results)
	{
		$best = null;
		foreach($results as $backend => $result)
		{
			if($result['ok'] && ($best === null || $result['latency'] < $results[$best]['latency']))
			{
				$best = $backend;
			}
		}

		return $best;
	}

	public static function latency_warning($latency)
	{
		return $latency !== null && $latency > self::LATENCY_WARN;
	}

	/** Real write/read/delete test of one candidate (see SUPPORT_WP_CACHE_CONFIG): ['ok', 'latency', 'error'] */
	public static function test_server(array $candidate)
	{
		$result = ['ok' => false, 'latency' => null, 'error' => ''];
		$backend = $candidate['backend'];
		// key prefix the server may require (e.g. Redis ACL user per site that may only use "site_123_*")
		$key = $candidate['key_prefix'].'swp-detect-'.bin2hex(random_bytes(8));
		$value = bin2hex(random_bytes(16));

		try
		{
			if($backend === 'redis')
			{
				$client = SUPPORT_WP_CACHE_CONFIG::connect_redis($candidate, 0.5);
				$ok = $client->set($key, $value, ['EX' => 60]);
			}
			else
			{
				$client = SUPPORT_WP_CACHE_CONFIG::connect_memcached($candidate, 0.5);
				$ok = $client->set($key, $value, 60);
			}

			if(!$ok || $client->get($key) !== $value)
			{
				throw new Exception('write/read test failed');
			}

			// the other commands the drop-in needs (add and delete), the server may refuse some for an ACL user
			$add = $backend === 'redis' ? $client->set($key, $value, ['NX', 'EX' => 60]) : $client->add($key, $value, 60);
			$deleted = $backend === 'redis' ? $client->del($key) : $client->delete($key);
			if($add || ($backend === 'redis' && $client->getLastError()) || !$deleted || $client->get($key) !== false)
			{
				throw new Exception('add/delete test failed'.($backend === 'redis' && $client->getLastError() ? ': '.$client->getLastError() : ''));
			}
			$backend === 'redis' ? $client->set($key, $value, ['EX' => 60]) : $client->set($key, $value, 60);

			// median of single reads, the cost WordPress pays for every cache lookup
			$times = [];
			for($i = 0; $i < 25; $i++)
			{
				$start = hrtime(true);
				$client->get($key);
				$times[] = (hrtime(true) - $start) / 1e6;
			}
			sort($times);

			$backend === 'redis' ? $client->del($key) : $client->delete($key);

			$result['ok'] = true;
			$result['latency'] = round($times[(int) (count($times) / 2)], 3);
		}
		catch(Throwable $e)
		{
			$result['error'] = $e->getMessage();
		}

		return $result;
	}

	/**
	 * Writes the stub for $backend. Returns '' on success, otherwise 'foreign_file', 'not_writable'
	 * or 'missing_dropin'.
	 */
	public static function enable($backend, array $candidate)
	{
		if(!in_array($backend, ['redis', 'memcached'], true) || ($candidate['backend'] ?? '') !== $backend)
		{
			return 'invalid';
		}

		if(self::file_state() === 'foreign')
		{
			return 'foreign_file';
		}

		if(!is_file(self::dropin_source()))
		{
			return 'missing_dropin';
		}

		$path = self::path();
		// only backend and server, never secrets: those stay in wp-config.php (SUPPORT_WP_CACHE_*, take precedence)
		$content = self::content(['backend' => $backend, 'host' => (string) $candidate['host'], 'port' => (int) $candidate['port']]);

		// discard whatever an earlier activation left on the server (the namespace changes on the next connect)
		self::mark_flush();

		if(!is_writable(dirname($path)) || !self::write_atomic($path, $content))
		{
			return 'not_writable';
		}

		return '';
	}

	public static function disable()
	{
		if(self::file_state() === 'ours')
		{
			// before deleting: the path of a deleted file can no longer be resolved
			if(function_exists('opcache_invalidate'))
			{
				@opcache_invalidate(self::path(), true);
			}
			wp_delete_file(self::path());
		}
	}

	/** Rewrites our stub when the plugin moved (paths), its files changed (sizes) or the stub format changed */
	public static function resync()
	{
		$config = self::current_config();
		if($config === null || empty($config['backend']))
		{
			return;
		}

		$content = self::content($config);
		if((string) @file_get_contents(self::path()) !== $content && is_writable(dirname(self::path())))
		{
			self::write_atomic(self::path(), $content);
		}
	}

	/** Same flag file the drop-in uses: on the next connect it switches to a fresh namespace */
	public static function mark_flush()
	{
		$flag = SUPPORT_WP_CACHE_CONFIG::flag_file();
		@file_put_contents($flag, bin2hex(random_bytes(6)), LOCK_EX);
		@touch($flag, time() - 60); // no backoff, only the namespace change
	}

	private static function content(array $config)
	{
		$config = [
			'backend' => (string) $config['backend'],
			'host' => (string) $config['host'],
			'port' => (int) $config['port'],
		];

		// The stub as it is written, the {{...}} placeholders are filled in below (values via var_export)
		$template = <<<'PHP'
<?php
/**
 * Plugin Name: Support WP Object Cache
 * Description: Persistent object cache ({{BACKEND_NAME}}) of Maintenance & Support Utilities. Managed by the plugin ({{MARKER}}), switched off in its Cache tab or when the plugin is deactivated.
 */

defined('ABSPATH') || exit;

// config: {{CONFIG_JSON}}
// constants in wp-config.php take precedence
defined('SUPPORT_WP_CACHE_BACKEND') || define('SUPPORT_WP_CACHE_BACKEND', {{BACKEND}});
defined('SUPPORT_WP_CACHE_HOST') || define('SUPPORT_WP_CACHE_HOST', {{HOST}});
defined('SUPPORT_WP_CACHE_PORT') || define('SUPPORT_WP_CACHE_PORT', {{PORT}});

// Only complete files of the plugin (a plugin update replaces them one after the other, the plugin rewrites
// the sizes afterwards). Otherwise WordPress uses its own cache, and as this request writes to the database
// only, the cache is discarded on the next connect.
if(@filesize({{CONFIG_FILE}}) === {{CONFIG_SIZE}}
	&& @filesize({{DROPIN_FILE}}) === {{DROPIN_SIZE}})
{
	require_once {{CONFIG_FILE}};
	require_once {{DROPIN_FILE}};
}
else
{
	// same file as SUPPORT_WP_CACHE_CONFIG::flag_file(), which is not loaded here
	register_shutdown_function(function()
	{
		$flag = is_writable(WP_CONTENT_DIR) ? WP_CONTENT_DIR.'/.object-cache-flush' : rtrim(sys_get_temp_dir(), '/\\').'/object-cache-flush-'.md5(ABSPATH);
		if(!is_file($flag) && @file_put_contents($flag, bin2hex(random_bytes(6))))
		{
			@touch($flag, time() - 60);
		}
	});
}

PHP;

		return strtr($template, [
			'{{BACKEND_NAME}}' => preg_replace('/[^a-z]/', '', $config['backend']),
			'{{MARKER}}' => self::MARKER,
			'{{CONFIG_JSON}}' => wp_json_encode($config, JSON_HEX_TAG), // < and > escaped: a closing PHP tag would end the comment
			'{{BACKEND}}' => var_export($config['backend'], true),
			'{{HOST}}' => var_export($config['host'], true),
			'{{PORT}}' => var_export($config['port'], true),
			'{{CONFIG_FILE}}' => var_export(self::config_source(), true),
			'{{CONFIG_SIZE}}' => (int) @filesize(self::config_source()),
			'{{DROPIN_FILE}}' => var_export(self::dropin_source(), true),
			'{{DROPIN_SIZE}}' => (int) @filesize(self::dropin_source()),
		]);
	}
}

SUPPORT_WP_OBJECT_CACHE_MANAGER::register_hooks();

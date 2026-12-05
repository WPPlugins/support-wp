<?php
/**
 * Connection settings of the Support WP Object Cache for Redis and Memcached.
 *
 * Only the own constants in wp-config.php count (written by the plugin, Cache tab > Object cache > Connection):
 *
 *   SUPPORT_WP_CACHE_BACKEND     'redis' or 'memcached'
 *   SUPPORT_WP_CACHE_HOST        host name, IP or path of a unix socket
 *   SUPPORT_WP_CACHE_PORT        default 6379 (Redis) / 11211 (Memcached)
 *   SUPPORT_WP_CACHE_USERNAME    Redis ACL user / Memcached SASL user
 *   SUPPORT_WP_CACHE_PASSWORD    Redis password / Memcached SASL password
 *   SUPPORT_WP_CACHE_DATABASE    Redis database number
 *   SUPPORT_WP_CACHE_TLS         Redis over TLS
 *   SUPPORT_WP_CACHE_KEY_PREFIX  prefix the server requires for every key (e.g. a Redis ACL user that may
 *                                only use "site_123_*")
 *
 * Without a configured host the usual local servers are tried: localhost, 127.0.0.1 (in this order, some hosts
 * only answer on localhost) and the common unix sockets.
 *
 * Used by the drop-in (loaded before WordPress plugins, so no WordPress functions here), the detection and the
 * status display. A candidate is an array: backend, source ('wp-config' or 'default'), host, port, socket, tls,
 * username, password, database, key_prefix.
 */

if(!class_exists('SUPPORT_WP_CACHE_CONFIG')):

final class SUPPORT_WP_CACHE_CONFIG
{
	const REDIS_PORT = 6379;
	const MEMCACHED_PORT = 11211;

	/** Constants written by the plugin, in the order they are written */
	const CONSTANTS = [
		'SUPPORT_WP_CACHE_BACKEND',
		'SUPPORT_WP_CACHE_HOST',
		'SUPPORT_WP_CACHE_PORT',
		'SUPPORT_WP_CACHE_USERNAME',
		'SUPPORT_WP_CACHE_PASSWORD',
		'SUPPORT_WP_CACHE_DATABASE',
		'SUPPORT_WP_CACHE_TLS',
		'SUPPORT_WP_CACHE_KEY_PREFIX',
	];

	/** Servers to try for $backend: the configured one, otherwise the usual local servers */
	public static function candidates($backend)
	{
		$configured = self::configured($backend);

		return $configured !== null ? [$configured] : self::defaults($backend);
	}

	/** The usual local servers for $backend: localhost, 127.0.0.1 and the common unix sockets */
	public static function defaults($backend)
	{
		$port = $backend === 'redis' ? self::REDIS_PORT : self::MEMCACHED_PORT;
		$sockets = $backend === 'redis'
			? ['/var/run/redis/redis.sock', '/run/redis/redis-server.sock', '/var/run/redis/redis-server.sock', '/tmp/redis.sock']
			: ['/var/run/memcached/memcached.sock', '/run/memcached/memcached.sock', '/tmp/memcached.sock'];

		$list = [
			self::candidate($backend, 'default', 'localhost', $port),
			self::candidate($backend, 'default', '127.0.0.1', $port),
		];
		foreach($sockets as $socket)
		{
			if(@file_exists($socket))
			{
				$list[] = self::candidate($backend, 'default', $socket, 0);
			}
		}

		return $list;
	}

	/** Settings the drop-in connects with: the configured server, otherwise the first local default */
	public static function runtime($backend)
	{
		return self::candidates($backend)[0] ?? null;
	}

	/** The server configured in wp-config.php for $backend (SUPPORT_WP_CACHE_HOST), null when none */
	public static function configured($backend)
	{
		if(!defined('SUPPORT_WP_CACHE_HOST') || (defined('SUPPORT_WP_CACHE_BACKEND') && SUPPORT_WP_CACHE_BACKEND !== $backend))
		{
			return null;
		}

		return self::candidate($backend, 'wp-config', (string) SUPPORT_WP_CACHE_HOST, defined('SUPPORT_WP_CACHE_PORT') ? SUPPORT_WP_CACHE_PORT : ($backend === 'redis' ? self::REDIS_PORT : self::MEMCACHED_PORT), [
			'tls' => defined('SUPPORT_WP_CACHE_TLS') && SUPPORT_WP_CACHE_TLS,
			'username' => defined('SUPPORT_WP_CACHE_USERNAME') ? SUPPORT_WP_CACHE_USERNAME : null,
			'password' => defined('SUPPORT_WP_CACHE_PASSWORD') ? SUPPORT_WP_CACHE_PASSWORD : null,
			'database' => defined('SUPPORT_WP_CACHE_DATABASE') ? SUPPORT_WP_CACHE_DATABASE : 0,
			'key_prefix' => defined('SUPPORT_WP_CACHE_KEY_PREFIX') ? SUPPORT_WP_CACHE_KEY_PREFIX : '',
		]);
	}

	/** Candidate from form values (connection test before they are written to wp-config.php) */
	public static function from_values($backend, array $values)
	{
		return self::candidate($backend, 'wp-config', (string) ($values['host'] ?? ''), $values['port'] ?? ($backend === 'redis' ? self::REDIS_PORT : self::MEMCACHED_PORT), $values);
	}

	/* ------------------------------------------------------------------ */
	/* Connections                                                         */
	/* ------------------------------------------------------------------ */

	/** Connected and authenticated Redis client for $c, throws on failure */
	public static function connect_redis(array $c, $timeout = 0.5)
	{
		if(!class_exists('Redis'))
		{
			throw new Exception('PHP extension redis not loaded');
		}

		$redis = new Redis();
		$host = $c['socket'] ? $c['host'] : ($c['tls'] ? 'tls://'.$c['host'] : $c['host']);
		if(!@$redis->connect($host, $c['socket'] ? 0 : (int) $c['port'], $timeout, null, 0, $timeout))
		{
			throw new Exception('connection failed');
		}

		$auth = self::redis_auth($c);
		if($auth !== null && !@$redis->auth($auth))
		{
			throw new Exception('authentication failed');
		}

		if((int) $c['database'] > 0 && !@$redis->select((int) $c['database']))
		{
			throw new Exception('database '.(int) $c['database'].' not selectable');
		}

		return $redis;
	}

	/** Memcached client for $c (with SASL when a user is configured), throws on failure */
	public static function connect_memcached(array $c, $timeout = 0.5)
	{
		if(!class_exists('Memcached'))
		{
			throw new Exception('PHP extension memcached not loaded');
		}

		$m = new Memcached();
		$m->setOption(Memcached::OPT_CONNECT_TIMEOUT, (int) ($timeout * 1000));
		$m->setOption(Memcached::OPT_POLL_TIMEOUT, (int) ($timeout * 1000));
		$m->setOption(Memcached::OPT_SEND_TIMEOUT, (int) ($timeout * 1000000));
		$m->setOption(Memcached::OPT_RECV_TIMEOUT, (int) ($timeout * 1000000));
		$m->setOption(Memcached::OPT_COMPRESSION, false);
		$m->setOption(Memcached::OPT_TCP_NODELAY, true);

		if(!self::is_empty($c['username']))
		{
			if(!method_exists($m, 'setSaslAuthData'))
			{
				throw new Exception('memcached SASL not supported by the PHP extension');
			}
			$m->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
			$m->setSaslAuthData((string) $c['username'], (string) $c['password']);
		}

		if(!$m->addServer($c['host'], $c['socket'] ? 0 : (int) $c['port']))
		{
			throw new Exception('addServer failed');
		}

		return $m;
	}

	/** Argument for Redis::auth(): null, password or [user, password] */
	public static function redis_auth(array $c)
	{
		if(self::is_empty($c['password']))
		{
			return null;
		}

		return self::is_empty($c['username']) ? (string) $c['password'] : [(string) $c['username'], (string) $c['password']];
	}

	/**
	 * Flag file for outages and pending flushes (see the drop-in). The stub written by the manager repeats this
	 * expression, keep both the same.
	 */
	public static function flag_file()
	{
		return is_writable(WP_CONTENT_DIR) ? WP_CONTENT_DIR.'/.object-cache-flush' : rtrim(sys_get_temp_dir(), '/\\').'/object-cache-flush-'.md5(ABSPATH);
	}

	/** "Redis redis:6379" without secrets */
	public static function describe(array $c)
	{
		$server = $c['socket'] ? $c['host'] : $c['host'].':'.$c['port'];
		return ($c['backend'] === 'redis' ? 'Redis' : 'Memcached').' '.($c['tls'] ? 'tls://' : '').$server;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function candidate($backend, $source, $host, $port, array $extra = [])
	{
		$host = trim((string) $host);
		$host = preg_replace('#^unix:(//)?#i', '', $host);
		$socket = $host !== '' && $host[0] === '/';

		return [
			'backend' => $backend,
			'source' => $source,
			'host' => $host,
			'port' => $socket ? 0 : (int) $port,
			'socket' => $socket,
			'tls' => !empty($extra['tls']),
			'username' => self::is_empty($extra['username'] ?? null) ? null : (string) $extra['username'],
			'password' => self::is_empty($extra['password'] ?? null) ? null : (string) $extra['password'],
			'database' => (int) ($extra['database'] ?? 0),
			'key_prefix' => preg_replace('/[\s\x00-\x1f\x7f]/', '', (string) ($extra['key_prefix'] ?? '')),
		];
	}

	private static function is_empty($value)
	{
		return $value === null || $value === '' || $value === false || $value === [];
	}
}

endif;

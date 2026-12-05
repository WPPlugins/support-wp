<?php
/**
 * Plugin Name: Support WP Object Cache
 * Description: Schlanker persistenter Object Cache für Memcached oder Redis (Drop-in von Maintenance & Support Utilities).
 * Version: 2.0.0
 * Author: WP Supra
 *
 * Eingeschaltet und eingerichtet wird der Cache im Plugin (Leistung > Cache > Objekt-Cache). Der Stub in
 * wp-content/object-cache.php (object-cache-manager.php) lädt diese Datei. Verbindungsdaten stehen als
 * Konstanten in wp-config.php, siehe cache-config.php:
 *
 *   SUPPORT_WP_CACHE_BACKEND, _HOST, _PORT, _USERNAME, _PASSWORD, _DATABASE, _TLS, _KEY_PREFIX
 *   define('SUPPORT_WP_CACHE_DISABLED', true);   // Notschalter: WordPress nutzt seinen eigenen Cache
 *
 * Grundsätze, in dieser Reihenfolge:
 * 1. Lieber ein Miss als ein veralteter Wert. Erreicht eine Änderung den Server nicht, wird der Cache dieser
 *    Website verworfen (Namespace-Wechsel): sofort, wenn der Server noch antwortet, sonst beim nächsten
 *    Verbinden (Flag-Datei). Auch jeder Request, der ohne diesen Cache läuft, merkt das Verwerfen vor.
 * 2. Ein Problem des Servers bricht nie die Seite. Pro Request höchstens ein Verbindungsversuch, danach nur
 *    noch der Laufzeit-Cache, und 15 s lang kein neuer Versuch.
 * 3. Verwerfen betrifft nur diese Website, nie andere auf demselben Server (kein FLUSHDB, kein flush_all).
 * 4. Sammel-Einträge (alloptions, notoptions) werden nie mit einer veralteten Kopie überschrieben.
 * 5. Geteilte Server: Schlüsselnamen sind HMACs, Werte AES-256-GCM, an ihren Schlüssel gebunden.
 *    Fremde Einträge gelten als Miss.
 *    Bewusst akzeptierte Grenze: php-memcached deserialisiert einen Wert nach den Flags seines Schreibers,
 *    noch bevor wir ihn sehen. Wer einen Memcached-Server ohne SASL mitbenutzt, könnte so Objekte
 *    einschleusen (gilt für alle Memcached-Plugins). Abhilfe wäre ein eigener Client mit dem Textprotokoll.
 * 6. Jeder Eintrag läuft nach höchstens einem Tag ab, Werte über ~900 KB werden nicht gespeichert.
 */

defined('ABSPATH') || exit;

if(!class_exists('SUPPORT_WP_CACHE_CONFIG') && is_file(__DIR__.'/cache-config.php'))
{
	require_once __DIR__.'/cache-config.php';
}

/*
 * Klassen und Funktionen nur, wenn alles Nötige da ist. Sonst lädt WordPress seinen eigenen Cache.
 * Die Deklarationen stehen im if-Block: PHP deklariert sie auf oberster Ebene schon beim Kompilieren.
 */
if(!(defined('SUPPORT_WP_CACHE_DISABLED') && SUPPORT_WP_CACHE_DISABLED)
	&& class_exists('SUPPORT_WP_CACHE_CONFIG')
	&& defined('SUPPORT_WP_CACHE_BACKEND')
	&& (SUPPORT_WP_CACHE_BACKEND === 'memcached' ? class_exists('Memcached') : (SUPPORT_WP_CACHE_BACKEND === 'redis' && class_exists('Redis')))
	&& function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)
	&& defined('AUTH_KEY') && strlen(AUTH_KEY) >= 32)
:

/** Der Server hat geantwortet, aber den Befehl abgelehnt (Wert zu gross, Speicher voll, keine Berechtigung ...) */
final class SUPPORT_WP_Cache_Refused extends Exception {}

final class SUPPORT_WP_Object_Cache
{
	const MAX_SIZE = 900000;      // grösster gespeicherter Wert in Bytes (Memcached-Standardgrenze 1 MB)
	const COMPRESS_FROM = 100000; // ab dieser Grösse wird komprimiert
	const MAX_TTL = 86400;        // längste Lebensdauer eines Eintrags in Sekunden
	const TIMEOUT = 0.5;          // Verbindungs- und Lese-Timeout in Sekunden
	const BACKOFF = 15;           // Sekunden ohne Verbindungsversuch nach einem Fehler
	const NS_RECHECK = 1.0;       // nach so vielen Sekunden prüft ein laufender Request, ob inzwischen verworfen wurde
	const MARGIN = 0.25;          // Sekunden Spielraum für die Uhren mehrerer Webserver

	/**
	 * Sammel-Einträge: WordPress liest sie, ändert einen Teil und schreibt sie ganz zurück. Zwei gleichzeitige
	 * Requests überschreiben sich so gegenseitig mit alten Kopien (z.B. active_plugins: Plugin aktiviert,
	 * Liste zeigt es als inaktiv). Regel (aggregate_write): Ein Schreibzugriff, der nur ergänzt, darf auf den
	 * Server, wenn seit dem eigenen Lesen niemand geändert hat. Jeder andere setzt eine Änderungsmarke und löscht.
	 */
	const AGGREGATES = ['options' => ['alloptions' => true, 'notoptions' => true]];

	/** Laufzeit-Cache dieses Requests: [group][key] => value (Name wie im Core, manche Plugins lesen ihn) */
	public $cache = [];
	public $cache_hits = 0;
	public $cache_misses = 0;

	/** Schlüssel, die in diesem Request auf dem Server fehlten: [group][key] => true */
	private $missing = [];

	/** Sammel-Einträge: Zeitpunkt, zu dem der Laufzeit-Wert vom Server gelesen wurde: [group][key] => microtime */
	private $read_at = [];

	private $backend;
	private $server;           // Verbindungsdaten (SUPPORT_WP_CACHE_CONFIG::runtime)
	private $client = null;
	private $connected = null; // null = noch nicht versucht
	private $mget = true;      // false = MGET für den ACL-Benutzer gesperrt, einzelne GET in einer Pipeline
	private $acl_prefix;       // Präfix, das der Server für jeden Schlüssel verlangt (z.B. Redis-ACL "site_123_")
	private $ns = '';
	private $ns_checked = 0.0;
	private $flag_file;
	private $logged = false;
	private $global_groups = [];
	private $non_persistent_groups = [];
	private $multisite;
	private $blog_prefix;
	private $enc_key;
	private $mac_key;

	public function __construct()
	{
		global $table_prefix;

		$this->backend = SUPPORT_WP_CACHE_BACKEND;
		$this->server = SUPPORT_WP_CACHE_CONFIG::runtime($this->backend);
		$this->acl_prefix = $this->server ? (string) $this->server['key_prefix'] : '';

		// Die Website eindeutig, auch eine Kopie mit derselben wp-config.php (Staging) teilt nie den Cache.
		// Wird AUTH_KEY erneuert, ist der alte Cache nicht mehr lesbar (wie geleert).
		$site = implode('|', [defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '', defined('DB_NAME') ? DB_NAME : '', $table_prefix, ABSPATH]);
		$this->enc_key = hash_hmac('sha256', 'support-wp-object-cache-enc|'.$site, AUTH_KEY, true);
		$this->mac_key = hash_hmac('sha256', 'support-wp-object-cache-key|'.$site, AUTH_KEY, true);

		$this->flag_file = SUPPORT_WP_CACHE_CONFIG::flag_file();
		$this->multisite = function_exists('is_multisite') && is_multisite();
		$this->blog_prefix = $this->multisite ? get_current_blog_id().':' : '';
	}

	/* ------------------------------------------------------------------ */
	/* Verbindung und Namespace                                            */
	/* ------------------------------------------------------------------ */

	/** Verbindet beim ersten Bedarf, prüft danach regelmässig den Namespace. false = Server nicht nutzbar. */
	private function usable()
	{
		if($this->connected === null)
		{
			$this->connect();
		}
		elseif($this->connected && microtime(true) - $this->ns_checked > self::NS_RECHECK)
		{
			try
			{
				$this->load_ns(false);
			}
			catch(Throwable $e)
			{
				$this->fail($e);
			}
		}
		return $this->connected;
	}

	private function connect()
	{
		$this->connected = false;

		// nach einem Fehler kurz in Ruhe lassen
		$flag_time = @filemtime($this->flag_file);
		if($flag_time !== false && $flag_time > time() - self::BACKOFF)
		{
			return;
		}

		try
		{
			if(!$this->server)
			{
				throw new Exception('no server configured');
			}
			$this->client = $this->backend === 'memcached'
				? SUPPORT_WP_CACHE_CONFIG::connect_memcached($this->server, self::TIMEOUT)
				: SUPPORT_WP_CACHE_CONFIG::connect_redis($this->server, self::TIMEOUT);
			if($this->backend === 'redis')
			{
				$this->client->clearLastError(); // ab hier zeigt getLastError() nur Fehler eigener Befehle
			}
			$this->load_ns(true);
			$this->connected = true;
		}
		catch(Throwable $e)
		{
			$this->fail($e);
		}
	}

	private function ns_key()
	{
		return $this->acl_prefix.'swp:'.substr(hash_hmac('sha256', 'ns', $this->mac_key), 0, 40);
	}

	private function ns_write($ns)
	{
		$this->raw_set($this->ns_key(), $this->seal('ns:'.$ns, $this->ns_key()), 0);
	}

	/** @return string|null null = fehlt, ungültig oder manipuliert */
	private function ns_read()
	{
		$raw = $this->raw_get($this->ns_key());
		$plain = $raw === null ? null : $this->open($raw, $this->ns_key());
		$ns = ($plain !== null && strpos($plain, 'ns:') === 0) ? substr($plain, 3) : null;
		return ($ns !== null && preg_match('/^f?[a-f0-9]{6,40}$/', $ns)) ? $ns : null;
	}

	private static function new_ns()
	{
		return dechex(time()).bin2hex(random_bytes(3));
	}

	private function load_ns($first)
	{
		$ns = $this->ns_read();

		if($first && ($flag_time = @filemtime($this->flag_file)) !== false)
		{
			// Ausfall oder ausstehendes Verwerfen. Alle Requests leiten aus dem Token denselben Namespace ab,
			// damit sich gleichzeitig startende nicht in verschiedene schreiben. Erst löschen, dann wechseln:
			// wer die Datei danach neu anlegt, bekommt sicher einen weiteren Wechsel.
			$token = preg_replace('/[^a-f0-9]/', '', (string) @file_get_contents($this->flag_file));
			@unlink($this->flag_file);
			$bumped = 'f'.($token !== '' ? substr($token, 0, 39) : dechex($flag_time));
			if($ns !== $bumped)
			{
				$this->ns_write($bumped);
				$ns = $bumped;
			}
		}

		if($ns === null)
		{
			// fehlt (neu oder verdrängt) oder ungültig: bei Gleichzeitigkeit gewinnt der erste
			$new = self::new_ns();
			$ns = $this->raw_add($this->ns_key(), $this->seal('ns:'.$new, $this->ns_key()), 0) ? $new : $this->ns_read();
			if($ns === null)
			{
				$this->ns_write($new); // vorhanden, aber ungültig oder manipuliert
				$ns = $new;
			}
		}

		if($this->ns !== '' && $ns !== $this->ns)
		{
			// inzwischen verworfen: nichts Persistentes aus dem alten Stand weiterverwenden
			$this->cache = array_intersect_key($this->cache, $this->non_persistent_groups);
			$this->missing = [];
			$this->read_at = [];
		}

		$this->ns = $ns;
		$this->ns_checked = microtime(true);
	}

	/**
	 * Server für den Rest des Requests nicht mehr nutzen, 15 s Pause für folgende Requests, beim nächsten
	 * Verbinden verwerfen (Schreibzugriffe könnten verloren sein). Hat der Server geantwortet, sofort verwerfen:
	 * die Flag-Datei gilt nur für diesen Webserver und ist vielleicht nicht beschreibbar. Bei einem
	 * Verbindungsfehler nicht, das kostete einen zweiten Timeout.
	 */
	private function fail(Throwable $e)
	{
		$client = $this->client;
		$this->connected = false;
		$this->client = null;
		$this->mark_flush(time());

		if(!$this->logged)
		{
			$this->logged = true;
			error_log('Support WP Object Cache ('.$this->backend.'): '.$e->getMessage().', cache paused for '.self::BACKOFF.' s');
		}

		if($client !== null && $this->ns !== '' && self::refused($e))
		{
			try
			{
				$this->client = $client;
				$this->ns_write(self::new_ns());
			}
			catch(Throwable $e)
			{
				// dann sorgt die Flag-Datei dafür
			}
			$this->client = null;
		}
	}

	/** Flag-Datei mit neuem Token, die mtime steuert die Pause */
	private function mark_flush($mtime)
	{
		@file_put_contents($this->flag_file, bin2hex(random_bytes(6)), LOCK_EX);
		@touch($this->flag_file, $mtime);
	}

	/**
	 * Ein Schreibzugriff, der den Server nicht erreicht (nicht verbunden): die DB ist schon geändert, also beim
	 * nächsten Verbinden verwerfen. Existiert die Datei, ist ihr Verwerfen noch nicht gelaufen (es löscht sie
	 * zuerst) und deckt diese Änderung mit ab.
	 */
	private function missed_write()
	{
		if(!is_file($this->flag_file))
		{
			$this->mark_flush(time() - self::BACKOFF);
		}
	}

	/** Hat der Server selbst den Befehl abgelehnt (statt Verbindungs- oder Zeitproblem)? */
	private static function refused(Throwable $e)
	{
		// phpredis meldet Fehlerantworten teils als Ausnahme mit dem Fehlercode des Servers (NOPERM, OOM, ...)
		return $e instanceof SUPPORT_WP_Cache_Refused || ($e instanceof RedisException && preg_match('/^[A-Z]{2,}\b/', $e->getMessage()));
	}

	/**
	 * Schreibfehler: Hat der Server nur diesen Wert abgelehnt (zu gross, Speicher voll), den alten Wert
	 * löschen und weitermachen, statt den ganzen Cache zu verwerfen. Sonst fail().
	 */
	private function write_failed(Throwable $e, array $server_keys)
	{
		if(self::refused($e))
		{
			try
			{
				$this->raw_delete($server_keys);
				return;
			}
			catch(Throwable $e)
			{
			}
		}
		$this->fail($e);
	}

	/* ------------------------------------------------------------------ */
	/* Rohzugriffe (werfen bei jedem Fehler)                               */
	/* ------------------------------------------------------------------ */

	private function check_memcached(array $allowed = [])
	{
		$code = $this->client->getResultCode();
		if($code === Memcached::RES_SUCCESS || $code === Memcached::RES_NOTFOUND || in_array($code, $allowed, true))
		{
			return;
		}
		// vom Server abgelehnt; alles andere gilt als Verbindungsproblem
		$refused = [Memcached::RES_E2BIG, Memcached::RES_NOTSTORED, Memcached::RES_SERVER_ERROR, Memcached::RES_CLIENT_ERROR, Memcached::RES_BAD_KEY_PROVIDED];
		$message = 'memcached '.$code.' '.$this->client->getResultMessage();
		throw in_array($code, $refused, true) ? new SUPPORT_WP_Cache_Refused($message) : new Exception($message);
	}

	/**
	 * Redis meldet Fehlerantworten (NOPERM, OOM, READONLY ...) oft nur über getLastError() und false, und false
	 * heisst sonst auch "fehlt" (GET) oder "existiert schon" (SET NX). Darum nach jedem Befehl prüfen.
	 */
	private function check_redis()
	{
		$error = $this->client->getLastError();
		if($error !== null && $error !== '')
		{
			$this->client->clearLastError();
			throw new SUPPORT_WP_Cache_Refused('redis '.$error);
		}
	}

	/** @return string|null null = nicht vorhanden */
	private function raw_get($key)
	{
		$value = $this->client->get($key);
		$this->backend === 'memcached' ? $this->check_memcached() : $this->check_redis();
		return is_string($value) ? $value : null;
	}

	/** @return array key => string, nur gefundene */
	private function raw_get_multi(array $keys)
	{
		if($this->backend === 'memcached')
		{
			$values = $this->client->getMulti($keys);
			$this->check_memcached();
			return is_array($values) ? array_filter($values, 'is_string') : [];
		}

		// MGET ist schneller, manche Hoster sperren es aber für den ACL-Benutzer (z.B. FlyWP):
		// dann einzelne GET in einer Pipeline, für den Rest des Requests
		$values = false;
		if($this->mget)
		{
			$noperm = false;
			try
			{
				$values = $this->client->mget($keys);
			}
			catch(RedisException $e)
			{
				// je nach phpredis-Version als Ausnahme statt über getLastError()
				if(stripos($e->getMessage(), 'NOPERM') === false)
				{
					throw $e;
				}
				$noperm = true;
			}
			if($noperm || (!is_array($values) && stripos((string) $this->client->getLastError(), 'NOPERM') !== false))
			{
				$this->client->clearLastError();
				$this->mget = false;
			}
		}
		if(!$this->mget)
		{
			$pipe = $this->client->multi(Redis::PIPELINE);
			foreach($keys as $key)
			{
				$pipe->get($key);
			}
			$values = $pipe->exec();
		}
		$this->check_redis();
		if(!is_array($values))
		{
			throw new Exception('mget');
		}

		$found = [];
		foreach(array_values($keys) as $i => $key)
		{
			if(isset($values[$i]) && is_string($values[$i]))
			{
				$found[$key] = $values[$i];
			}
		}
		return $found;
	}

	private function raw_set($key, $value, $ttl)
	{
		if($this->backend === 'memcached')
		{
			if(!$this->client->set($key, $value, $ttl))
			{
				$this->check_memcached();
				throw new SUPPORT_WP_Cache_Refused('set');
			}
			return;
		}

		$ok = $ttl > 0 ? $this->client->set($key, $value, ['EX' => $ttl]) : $this->client->set($key, $value);
		$this->check_redis();
		if(!$ok)
		{
			throw new SUPPORT_WP_Cache_Refused('set');
		}
	}

	/** @param array $items key => string, gleiche Lebensdauer */
	private function raw_set_multi(array $items, $ttl)
	{
		if($this->backend === 'memcached')
		{
			if(!$this->client->setMulti($items, $ttl))
			{
				$this->check_memcached();
				throw new SUPPORT_WP_Cache_Refused('setMulti');
			}
			return;
		}

		$pipe = $this->client->multi(Redis::PIPELINE);
		foreach($items as $key => $value)
		{
			$pipe->set($key, $value, ['EX' => $ttl]);
		}
		$results = $pipe->exec();
		$this->check_redis();
		if(!is_array($results) || in_array(false, $results, true))
		{
			throw new SUPPORT_WP_Cache_Refused('pipeline set');
		}
	}

	/** @return bool false = Schlüssel existiert schon */
	private function raw_add($key, $value, $ttl)
	{
		if($this->backend === 'memcached')
		{
			$ok = $this->client->add($key, $value, $ttl);
			$this->check_memcached([Memcached::RES_NOTSTORED, Memcached::RES_DATA_EXISTS]);
			return (bool) $ok;
		}

		$ok = $this->client->set($key, $value, $ttl > 0 ? ['NX', 'EX' => $ttl] : ['NX']);
		$this->check_redis();
		return (bool) $ok;
	}

	/**
	 * @param array $items key => string, gleiche Lebensdauer
	 * @return array key => bool (false = existiert schon)
	 */
	private function raw_add_multi(array $items, $ttl)
	{
		if($this->backend === 'memcached')
		{
			$result = [];
			foreach($items as $key => $value)
			{
				$result[$key] = $this->raw_add($key, $value, $ttl);
			}
			return $result;
		}

		$pipe = $this->client->multi(Redis::PIPELINE);
		foreach($items as $key => $value)
		{
			$pipe->set($key, $value, ['NX', 'EX' => $ttl]);
		}
		$results = $pipe->exec();
		$this->check_redis();
		if(!is_array($results) || count($results) !== count($items))
		{
			throw new Exception('pipeline add');
		}
		return array_combine(array_keys($items), array_map('boolval', $results));
	}

	/** @return int Anzahl gelöschter Schlüssel */
	private function raw_delete(array $keys)
	{
		if($this->backend === 'memcached')
		{
			// pro Schlüssel true oder ein Fehlercode, "nicht gefunden" ist kein Fehler
			$results = $this->client->deleteMulti($keys);
			if(!is_array($results))
			{
				throw new Exception('deleteMulti');
			}
			$deleted = 0;
			foreach($results as $res)
			{
				if($res === true)
				{
					$deleted++;
				}
				elseif($res !== Memcached::RES_NOTFOUND)
				{
					throw new Exception('memcached delete '.$res);
				}
			}
			return $deleted;
		}

		$deleted = $this->client->del($keys);
		$this->check_redis();
		if($deleted === false)
		{
			throw new Exception('del');
		}
		return (int) $deleted;
	}

	/* ------------------------------------------------------------------ */
	/* Schlüssel und Werte                                                 */
	/* ------------------------------------------------------------------ */

	private function valid_key($key)
	{
		return is_int($key) || (is_string($key) && trim($key) !== '');
	}

	private function group($group)
	{
		return (is_string($group) && $group !== '') ? $group : 'default';
	}

	/** Schlüssel im Laufzeit-Cache (mit Blog-Präfix bei Multisite) */
	private function local_key($key, $group)
	{
		return ($this->multisite && !isset($this->global_groups[$group]) ? $this->blog_prefix : '').$key;
	}

	/** Schlüssel auf dem Server: nicht erratbar, keiner Website zuordenbar, feste Länge */
	private function server_key($local, $group)
	{
		return $this->acl_prefix.'swp:'.substr(hash_hmac('sha256', $this->ns.'|'.rawurlencode($group).'|'.$local, $this->mac_key), 0, 40);
	}

	private function persistent($group)
	{
		return !isset($this->non_persistent_groups[$group]);
	}

	private function ttl($expire)
	{
		$expire = (int) $expire;
		return ($expire <= 0 || $expire > self::MAX_TTL) ? self::MAX_TTL : $expire;
	}

	private function in_runtime($group, $local)
	{
		return isset($this->cache[$group]) && array_key_exists($local, $this->cache[$group]);
	}

	private function remember($group, $local, $value)
	{
		$this->cache[$group][$local] = $value;
		unset($this->missing[$group][$local]);
	}

	private function copy($value)
	{
		return is_object($value) ? clone $value : $value;
	}

	/** AES-256-GCM, der Server-Schlüssel ist als AAD gebunden (Werte lassen sich nicht zwischen Schlüsseln vertauschen) */
	private function seal($plain, $server_key)
	{
		$iv = random_bytes(12);
		$tag = '';
		$cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->enc_key, OPENSSL_RAW_DATA, $iv, $tag, $server_key, 16);
		if($cipher === false)
		{
			throw new Exception('encrypt');
		}
		return 'e'.$iv.$tag.$cipher;
	}

	/** @return string|null null = ungültig oder manipuliert */
	private function open($raw, $server_key)
	{
		if(!is_string($raw) || strlen($raw) < 29 || $raw[0] !== 'e')
		{
			return null;
		}
		$plain = openssl_decrypt(substr($raw, 29), 'aes-256-gcm', $this->enc_key, OPENSSL_RAW_DATA, substr($raw, 1, 12), substr($raw, 13, 16), $server_key);
		return is_string($plain) ? $plain : null;
	}

	/** @return string|null null = nicht speicherbar (zu gross, nicht serialisierbar) */
	private function encode($value, $server_key)
	{
		try
		{
			$data = serialize($value);
			$data = (strlen($data) >= self::COMPRESS_FROM && function_exists('gzcompress')) ? 'z'.gzcompress($data, 3) : 's'.$data;
			$data = $this->seal($data, $server_key);
		}
		catch(Throwable $e)
		{
			return null;
		}
		return strlen($data) <= self::MAX_SIZE ? $data : null;
	}

	/** @return array [bool found, mixed value] */
	private function decode($raw, $server_key)
	{
		$raw = $this->open($raw, $server_key);
		if($raw === null)
		{
			return [false, false];
		}

		$data = substr($raw, 1);
		if($raw[0] === 'z')
		{
			$data = @gzuncompress($data);
		}
		elseif($raw[0] !== 's')
		{
			return [false, false];
		}

		if(!is_string($data))
		{
			return [false, false];
		}
		if($data === 'b:0;')
		{
			return [true, false];
		}

		try
		{
			$value = @unserialize($data);
		}
		catch(Throwable $e)
		{
			return [false, false];
		}

		// Klasse (noch) nicht geladen: lieber neu erzeugen lassen als ein unbrauchbares Objekt liefern
		return ($value === false || $value instanceof __PHP_Incomplete_Class) ? [false, false] : [true, $value];
	}

	/* ------------------------------------------------------------------ */
	/* Sammel-Einträge                                                     */
	/* ------------------------------------------------------------------ */

	private function is_aggregate($key, $group)
	{
		return is_string($key) && isset(self::AGGREGATES[$group][$key]);
	}

	/** Server-Schlüssel der Änderungsmarke (Zeitpunkt der letzten Änderung) */
	private function mark_key($local, $group)
	{
		return $this->server_key("\x01changed:".$local, $group);
	}

	/** $new enthält $old unverändert und ergänzt höchstens */
	private static function grows($old, $new)
	{
		if(!is_array($old) || !is_array($new))
		{
			return false;
		}
		foreach($old as $k => $v)
		{
			if(!array_key_exists($k, $new) || $new[$k] !== $v)
			{
				return false;
			}
		}
		return true;
	}

	/** Seit dem Lesen dieses Requests (mit Spielraum) keine Änderung durch andere? Ohne eigenes Lesen nein. */
	private function unchanged_since_read($local, $group)
	{
		$since = $this->read_at[$group][$local] ?? null;
		if($since === null)
		{
			return false;
		}
		$mark_key = $this->mark_key($local, $group);
		$raw = $this->raw_get($mark_key);
		if($raw === null)
		{
			return true;
		}
		list($ok, $changed) = $this->decode($raw, $mark_key);
		return $ok && is_numeric($changed) && (float) $changed < $since - self::MARGIN;
	}

	/**
	 * Schreibt einen Sammel-Eintrag (set oder add) nach der Regel bei AGGREGATES. Nur nach usable() aufrufen.
	 * @return bool für add: false = existiert schon auf dem Server
	 */
	private function aggregate_write($local, $group, $data, $add)
	{
		$server_key = $this->server_key($local, $group);

		// Stand, auf dem $data aufbaut: der Laufzeit-Wert, oder leer, wenn der Server ihn beim Lesen nicht hatte
		if($add || (!$this->in_runtime($group, $local) && isset($this->missing[$group][$local], $this->read_at[$group][$local])))
		{
			$old = [];
		}
		else
		{
			$old = $this->in_runtime($group, $local) ? $this->cache[$group][$local] : null;
		}
		$raw = self::grows($old, $data) ? $this->encode($data, $server_key) : null;

		if($raw === null)
		{
			// ändert, entfernt oder nicht speicherbar: Marke setzen, dann löschen
			try
			{
				$mark_key = $this->mark_key($local, $group);
				$this->raw_set($mark_key, $this->encode(sprintf('%.6F', microtime(true)), $mark_key), self::MAX_TTL);
				$this->raw_delete([$server_key]);
			}
			catch(Throwable $e)
			{
				// ohne Marke könnte ein anderer seine alte Kopie zurückschreiben: alles verwerfen
				$this->fail($e);
			}
			return true;
		}

		try
		{
			if(!$this->unchanged_since_read($local, $group))
			{
				return true; // nur für diesen Request
			}

			if($add)
			{
				$stored = $this->raw_add($server_key, $raw, self::MAX_TTL);
			}
			else
			{
				$this->raw_set($server_key, $raw, self::MAX_TTL);
				$stored = true;
			}

			// gleichzeitig geändert, während wir schrieben: wieder weg damit
			if($stored && !$this->unchanged_since_read($local, $group))
			{
				$this->raw_delete([$server_key]);
			}
			return $stored;
		}
		catch(Throwable $e)
		{
			$this->write_failed($e, [$server_key]);
			return true;
		}
	}

	/** Sammel-Einträge aus einem Mehrfach-Aufruf einzeln behandeln, liefert deren Ergebnisse */
	private function split_aggregates(array &$items, $group, $by_key, callable $single)
	{
		$result = [];
		if(isset(self::AGGREGATES[$group]))
		{
			foreach($items as $i => $item)
			{
				$key = $by_key ? $i : $item;
				if($this->is_aggregate($key, $group))
				{
					$result[$key] = $single($key, $item);
					unset($items[$i]);
				}
			}
		}
		return $result;
	}

	/* ------------------------------------------------------------------ */
	/* API                                                                 */
	/* ------------------------------------------------------------------ */

	public function get($key, $group = 'default', $force = false, &$found = null)
	{
		$found = false;
		if(!$this->valid_key($key))
		{
			return false;
		}

		$group = $this->group($group);
		$local = $this->local_key($key, $group);
		$server = $this->persistent($group) && $this->usable();

		// $force wirkt nur, wenn es einen Server gibt, von dem neu gelesen werden kann. Nicht bei Sammel-Einträgen:
		// WordPress liest alloptions vor jedem update_option erzwungen, das wäre nach dem eigenen Verwerfen jedes
		// Mal eine volle DB-Abfrage. Ihre Schreibregel (aggregate_write) braucht das frische Lesen nicht.
		if((!$force || !$server || $this->is_aggregate($key, $group)) && $this->in_runtime($group, $local))
		{
			$found = true;
			$this->cache_hits++;
			return $this->copy($this->cache[$group][$local]);
		}

		if(!$server || (!$force && isset($this->missing[$group][$local])))
		{
			$this->cache_misses++;
			return false;
		}

		$server_key = $this->server_key($local, $group);
		try
		{
			$raw = $this->raw_get($server_key);
		}
		catch(Throwable $e)
		{
			$this->fail($e);
			$this->cache_misses++;
			return false;
		}

		if($this->is_aggregate($key, $group))
		{
			$this->read_at[$group][$local] = microtime(true); // vor der DB-Abfrage des Aufrufers bei einem Miss
		}

		if($raw !== null)
		{
			list($ok, $value) = $this->decode($raw, $server_key);
			if($ok)
			{
				$found = true;
				$this->cache_hits++;
				$this->remember($group, $local, $value);
				return $this->copy($value);
			}
		}

		$this->missing[$group][$local] = true;
		$this->cache_misses++;
		return false;
	}

	public function get_multiple($keys, $group = 'default', $force = false)
	{
		$group = $this->group($group);
		$keys = (array) $keys;
		$result = $this->split_aggregates($keys, $group, false, function($key) use($group, $force) { return $this->get($key, $group, $force); });
		$server = $this->persistent($group) && $this->usable();
		$fetch = [];

		foreach($keys as $key)
		{
			$result[$key] = false;
			if(!$this->valid_key($key))
			{
				continue;
			}

			$local = $this->local_key($key, $group);
			if((!$force || !$server) && $this->in_runtime($group, $local))
			{
				$this->cache_hits++;
				$result[$key] = $this->copy($this->cache[$group][$local]);
				continue;
			}

			if(!$server || (!$force && isset($this->missing[$group][$local])))
			{
				$this->cache_misses++;
				continue;
			}

			$fetch[$this->server_key($local, $group)] = [$key, $local];
		}

		if(!$fetch)
		{
			return $result;
		}

		try
		{
			$raws = $this->raw_get_multi(array_keys($fetch));
		}
		catch(Throwable $e)
		{
			$this->fail($e);
			$this->cache_misses += count($fetch);
			return $result;
		}

		foreach($fetch as $server_key => list($key, $local))
		{
			if(isset($raws[$server_key]))
			{
				list($ok, $value) = $this->decode($raws[$server_key], $server_key);
				if($ok)
				{
					$this->cache_hits++;
					$this->remember($group, $local, $value);
					$result[$key] = $this->copy($value);
					continue;
				}
			}
			$this->missing[$group][$local] = true;
			$this->cache_misses++;
		}

		return $result;
	}

	public function set($key, $data, $group = 'default', $expire = 0)
	{
		if(!$this->valid_key($key))
		{
			return false;
		}

		$group = $this->group($group);
		$local = $this->local_key($key, $group);

		if($this->persistent($group))
		{
			if(!$this->usable())
			{
				$this->missed_write();
			}
			elseif($this->is_aggregate($key, $group))
			{
				$this->aggregate_write($local, $group, $data, false);
			}
			else
			{
				$server_key = $this->server_key($local, $group);
				$raw = $this->encode($data, $server_key);
				try
				{
					// nicht speicherbar: einen alten Wert sicher entfernen
					$raw === null ? $this->raw_delete([$server_key]) : $this->raw_set($server_key, $raw, $this->ttl($expire));
				}
				catch(Throwable $e)
				{
					$this->write_failed($e, [$server_key]);
				}
			}
		}

		// nach usable(), das bei einem Namespace-Wechsel den Laufzeit-Cache leert
		$this->remember($group, $local, $this->copy($data));
		return true;
	}

	public function set_multiple(array $data, $group = 'default', $expire = 0)
	{
		$group = $this->group($group);
		$result = $this->split_aggregates($data, $group, true, function($key, $value) use($group, $expire) { return $this->set($key, $value, $group, $expire); });
		$items = [];
		$too_big = [];
		$locals = [];

		$server = $this->persistent($group) && $this->usable();
		if(!$server && $this->persistent($group) && $data)
		{
			$this->missed_write();
		}

		foreach($data as $key => $value)
		{
			$result[$key] = $this->valid_key($key);
			if(!$result[$key])
			{
				continue;
			}

			$local = $this->local_key($key, $group);
			$locals[$local] = $value;

			if($server)
			{
				$server_key = $this->server_key($local, $group);
				$raw = $this->encode($value, $server_key);
				if($raw === null)
				{
					$too_big[] = $server_key;
				}
				else
				{
					$items[$server_key] = $raw;
				}
			}
		}

		if($items || $too_big)
		{
			try
			{
				if($too_big)
				{
					$this->raw_delete($too_big);
				}
				if($items)
				{
					$this->raw_set_multi($items, $this->ttl($expire));
				}
			}
			catch(Throwable $e)
			{
				$this->write_failed($e, array_merge($too_big, array_keys($items)));
			}
		}

		foreach($locals as $local => $value)
		{
			$this->remember($group, $local, $this->copy($value));
		}

		return $result;
	}

	public function add($key, $data, $group = 'default', $expire = 0)
	{
		if(!$this->valid_key($key) || (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()))
		{
			return false;
		}

		$group = $this->group($group);
		$local = $this->local_key($key, $group);

		// add füllt nur aus der DB, ändert nichts: ohne Server nichts vorzumerken
		$server = $this->persistent($group) && $this->usable();
		if($this->in_runtime($group, $local))
		{
			return false;
		}

		if(!$server)
		{
			// nur Laufzeit-Cache
		}
		elseif($this->is_aggregate($key, $group))
		{
			if(!$this->aggregate_write($local, $group, $data, true))
			{
				return false;
			}
		}
		else
		{
			$server_key = $this->server_key($local, $group);
			$raw = $this->encode($data, $server_key);
			if($raw !== null)
			{
				try
				{
					if(!$this->raw_add($server_key, $raw, $this->ttl($expire)))
					{
						return false;
					}
				}
				catch(Throwable $e)
				{
					$this->write_failed($e, [$server_key]);
				}
			}
			else
			{
				// nicht speicherbar: nur hinzufügen, wenn der Server den Schlüssel nicht kennt
				$found = false;
				$this->get($key, $group, true, $found);
				if($found)
				{
					return false;
				}
			}
		}

		$this->remember($group, $local, $this->copy($data));
		return true;
	}

	public function add_multiple(array $data, $group = 'default', $expire = 0)
	{
		$group = $this->group($group);
		$result = $this->split_aggregates($data, $group, true, function($key, $value) use($group, $expire) { return $this->add($key, $value, $group, $expire); });

		// ohne Server, bei ausgesetztem Hinzufügen oder für Memcached (kein Mehrfach-add) einzeln
		if($this->backend !== 'redis' || !$this->persistent($group) || !$this->usable() || (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()))
		{
			foreach($data as $key => $value)
			{
				$result[$key] = $this->add($key, $value, $group, $expire);
			}
			return $result;
		}

		$items = [];
		$map = [];
		foreach($data as $key => $value)
		{
			$result[$key] = false;
			if(!$this->valid_key($key))
			{
				continue;
			}

			$local = $this->local_key($key, $group);
			if($this->in_runtime($group, $local))
			{
				continue;
			}

			$server_key = $this->server_key($local, $group);
			$raw = $this->encode($value, $server_key);
			if($raw === null)
			{
				$result[$key] = $this->add($key, $value, $group, $expire);
				continue;
			}

			$items[$server_key] = $raw;
			$map[$server_key] = [$key, $local, $value];
		}

		if(!$items)
		{
			return $result;
		}

		try
		{
			$added = $this->raw_add_multi($items, $this->ttl($expire));
		}
		catch(Throwable $e)
		{
			$this->write_failed($e, array_keys($items));
			$added = array_fill_keys(array_keys($items), true);
		}

		foreach($map as $server_key => list($key, $local, $value))
		{
			if(!empty($added[$server_key]))
			{
				$this->remember($group, $local, $this->copy($value));
				$result[$key] = true;
			}
		}

		return $result;
	}

	public function replace($key, $data, $group = 'default', $expire = 0)
	{
		$found = false;
		$this->get($key, $group, false, $found);
		return $found ? $this->set($key, $data, $group, $expire) : false;
	}

	public function delete($key, $group = 'default')
	{
		if(!$this->valid_key($key))
		{
			return false;
		}

		$group = $this->group($group);
		$local = $this->local_key($key, $group);
		$deleted = $this->in_runtime($group, $local);
		unset($this->cache[$group][$local]);

		if($this->persistent($group))
		{
			if(!$this->usable())
			{
				$this->missed_write();
			}
			elseif($this->is_aggregate($key, $group))
			{
				$this->aggregate_write($local, $group, null, false); // null ergänzt nie: Marke und löschen
				unset($this->cache[$group][$local]);
				$this->missing[$group][$local] = true;
				$deleted = true;
			}
			else
			{
				try
				{
					$deleted = $this->raw_delete([$this->server_key($local, $group)]) > 0 || $deleted;
					$this->missing[$group][$local] = true;
				}
				catch(Throwable $e)
				{
					$this->fail($e);
				}
			}
		}

		return $deleted;
	}

	public function delete_multiple(array $keys, $group = 'default')
	{
		$group = $this->group($group);
		$result = $this->split_aggregates($keys, $group, false, function($key) use($group) { return $this->delete($key, $group); });
		$locals = [];

		foreach($keys as $key)
		{
			$result[$key] = $this->valid_key($key);
			if($result[$key])
			{
				$local = $this->local_key($key, $group);
				unset($this->cache[$group][$local]);
				$locals[] = $local;
			}
		}

		if($locals && $this->persistent($group))
		{
			if(!$this->usable())
			{
				$this->missed_write();
				return $result;
			}

			// Server-Schlüssel erst nach usable(), weil sie den Namespace enthalten
			$server_keys = [];
			foreach($locals as $local)
			{
				$server_keys[] = $this->server_key($local, $group);
			}

			try
			{
				$this->raw_delete($server_keys);
				foreach($locals as $local)
				{
					$this->missing[$group][$local] = true;
				}
			}
			catch(Throwable $e)
			{
				$this->fail($e);
			}
		}

		return $result;
	}

	/** Nicht atomar und ohne die bisherige Lebensdauer (wie bei jedem Cache ohne INCR-Recht): nur für Zähler, die das vertragen */
	public function incr($key, $offset = 1, $group = 'default')
	{
		$found = false;
		$value = $this->get($key, $group, false, $found);
		if(!$found)
		{
			return false;
		}

		$value = max(0, (is_numeric($value) ? (int) $value : 0) + (int) $offset);
		$this->set($key, $value, $group);
		return $value;
	}

	public function decr($key, $offset = 1, $group = 'default')
	{
		return $this->incr($key, -(int) $offset, $group);
	}

	/** Leert den Cache dieser Website (Namespace-Wechsel, andere Websites auf dem Server bleiben unberührt) */
	public function flush()
	{
		$this->cache = [];
		$this->missing = [];
		$this->read_at = [];

		if($this->usable())
		{
			try
			{
				$this->ns = self::new_ns();
				$this->ns_write($this->ns);
				$this->ns_checked = microtime(true);
			}
			catch(Throwable $e)
			{
				$this->fail($e); // merkt das Verwerfen vor
			}
			return true;
		}

		$this->missed_write();
		return is_file($this->flag_file);
	}

	public function flush_runtime()
	{
		$this->cache = [];
		$this->missing = [];
		$this->read_at = [];
		return true;
	}

	public function add_global_groups($groups)
	{
		foreach((array) $groups as $group)
		{
			$this->global_groups[$group] = true;
		}
	}

	public function add_non_persistent_groups($groups)
	{
		foreach((array) $groups as $group)
		{
			$this->non_persistent_groups[$group] = true;
		}
	}

	public function switch_to_blog($blog_id)
	{
		$this->blog_prefix = $this->multisite ? (int) $blog_id.':' : '';
	}

	/** Status für Admin-Anzeigen und Debugging */
	public function info()
	{
		$this->usable();

		return [
			'backend' => $this->backend,
			'server' => $this->server ? SUPPORT_WP_CACHE_CONFIG::describe($this->server) : '',
			'source' => $this->server ? $this->server['source'] : '',
			'connected' => (bool) $this->connected,
			'namespace' => $this->ns,
			'max_ttl' => self::MAX_TTL,
			'encrypted' => true,
			'hits' => $this->cache_hits,
			'misses' => $this->cache_misses,
		];
	}

	public function stats()
	{
		$info = $this->info();
		echo '<p><strong>Object Cache:</strong> '.esc_html($info['backend']).' '.($info['connected'] ? 'verbunden' : 'nicht verbunden').'<br>';
		echo '<strong>Hits:</strong> '.(int) $info['hits'].' <strong>Misses:</strong> '.(int) $info['misses'].'</p>';
	}
}

// wie bei anderen Drop-ins: Code, der WP_Object_Cache erwartet, findet ihn
class_exists('WP_Object_Cache', false) || class_alias('SUPPORT_WP_Object_Cache', 'WP_Object_Cache');

/* ---------------------------------------------------------------------- */
/* WordPress Object Cache API                                              */
/* ---------------------------------------------------------------------- */

function wp_cache_init()
{
	$GLOBALS['wp_object_cache'] = new SUPPORT_WP_Object_Cache();
}

function wp_cache_add($key, $data, $group = '', $expire = 0)
{
	return $GLOBALS['wp_object_cache']->add($key, $data, $group, (int) $expire);
}

function wp_cache_add_multiple(array $data, $group = '', $expire = 0)
{
	return $GLOBALS['wp_object_cache']->add_multiple($data, $group, (int) $expire);
}

function wp_cache_replace($key, $data, $group = '', $expire = 0)
{
	return $GLOBALS['wp_object_cache']->replace($key, $data, $group, (int) $expire);
}

function wp_cache_set($key, $data, $group = '', $expire = 0)
{
	return $GLOBALS['wp_object_cache']->set($key, $data, $group, (int) $expire);
}

function wp_cache_set_multiple(array $data, $group = '', $expire = 0)
{
	return $GLOBALS['wp_object_cache']->set_multiple($data, $group, (int) $expire);
}

function wp_cache_get($key, $group = '', $force = false, &$found = null)
{
	return $GLOBALS['wp_object_cache']->get($key, $group, $force, $found);
}

function wp_cache_get_multiple($keys, $group = '', $force = false)
{
	return $GLOBALS['wp_object_cache']->get_multiple($keys, $group, $force);
}

function wp_cache_delete($key, $group = '')
{
	return $GLOBALS['wp_object_cache']->delete($key, $group);
}

function wp_cache_delete_multiple(array $keys, $group = '')
{
	return $GLOBALS['wp_object_cache']->delete_multiple($keys, $group);
}

function wp_cache_incr($key, $offset = 1, $group = '')
{
	return $GLOBALS['wp_object_cache']->incr($key, $offset, $group);
}

function wp_cache_decr($key, $offset = 1, $group = '')
{
	return $GLOBALS['wp_object_cache']->decr($key, $offset, $group);
}

function wp_cache_flush()
{
	return $GLOBALS['wp_object_cache']->flush();
}

function wp_cache_flush_runtime()
{
	return $GLOBALS['wp_object_cache']->flush_runtime();
}

function wp_cache_flush_group($group)
{
	// nicht unterstützt (wp_cache_supports('flush_group') ist false), Aufrufer weichen auf wp_cache_flush aus
	return false;
}

function wp_cache_supports($feature)
{
	return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime'], true);
}

function wp_cache_close()
{
	return true;
}

function wp_cache_add_global_groups($groups)
{
	$GLOBALS['wp_object_cache']->add_global_groups($groups);
}

function wp_cache_add_non_persistent_groups($groups)
{
	$GLOBALS['wp_object_cache']->add_non_persistent_groups($groups);
}

function wp_cache_switch_to_blog($blog_id)
{
	$GLOBALS['wp_object_cache']->switch_to_blog($blog_id);
}

function wp_cache_reset()
{
	_deprecated_function(__FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()');
	return false;
}

else:

/*
 * Eingerichtet, aber in diesem Request nicht nutzbar (Notschalter, fehlende Erweiterung z.B. in WP-CLI, kurzer
 * AUTH_KEY ...): WordPress nutzt seinen eigenen Cache, Änderungen gehen nur in die DB. Am Ende das Verwerfen
 * vormerken, sonst lägen nach dem Wiedereinschalten veraltete Werte bereit. Gleicher Ausdruck wie
 * SUPPORT_WP_CACHE_CONFIG::flag_file(), das hier fehlen kann.
 */
if(defined('SUPPORT_WP_CACHE_BACKEND'))
{
	register_shutdown_function(function()
	{
		$flag = is_writable(WP_CONTENT_DIR) ? WP_CONTENT_DIR.'/.object-cache-flush' : rtrim(sys_get_temp_dir(), '/\\').'/object-cache-flush-'.md5(ABSPATH);
		if(!is_file($flag) && @file_put_contents($flag, bin2hex(random_bytes(6))))
		{
			@touch($flag, time() - 60);
		}
	});
}

endif;

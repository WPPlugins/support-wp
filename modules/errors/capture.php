<?php

if(!defined('ABSPATH')) { exit; }

/**
 * PHP fatal error capture without dependencies on the rest of the plugin:
 * it is loaded by the mu-plugin loader (see early.php) before any regular
 * plugin, so it must also work when support-wp itself is never loaded
 * because an earlier plugin dies while being included.
 *
 * A fatal is handed to SUPPORT_WP_ERRORS::record() when the module is
 * loaded, otherwise it is appended to a spool file that the module imports
 * on the next normal request.
 */
final class SUPPORT_WP_ERRORS_CAPTURE
{
	public const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	public const SPOOL_FILE = 'support-wp-errors-spool.php';
	public const SPOOL_HEADER = "<?php exit; ?>\n";
	public const SPOOL_MAX_BYTES = 262144;

	public const MAX_FRAMES = 20;
	public const MAX_CONTEXT_FRAMES = 4;
	private const CONTEXT_LINES = 5;
	private const CONTEXT_LINE_CHARS = 300;
	private const MINIFIED_LINE_CHARS = 500;
	private const MINIFIED_CONTEXT_CHARS = 80;
	private const MAX_SOURCE_BYTES = 5242880;

	private static bool $registered = false;
	private static bool $handled = false;

	public static function register()
	{
		if(self::$registered) { return; }
		self::$registered = true;

		register_shutdown_function([self::class, 'shutdown']);
	}

	public static function shutdown()
	{
		if(self::$handled) { return; }
		self::$handled = true;

		try
		{
			$error = error_get_last();
			if(!is_array($error) || !($error['type'] & self::FATAL_TYPES))
			{
				return;
			}

			$raw = self::build_php_error($error);

			if(class_exists('SUPPORT_WP_ERRORS', false) && SUPPORT_WP_ERRORS::record($raw))
			{
				return;
			}

			self::spool($raw);
		}
		catch(Throwable $e)
		{
			// the handler must never add an error of its own
		}
	}

	// error_get_last() -> the raw entry record() expects. Uncaught exceptions
	// arrive as E_ERROR with the stack trace as text in the message:
	// "Uncaught Error: ... in /a.php:12\nStack trace:\n#0 /b.php(34): fn()\n#1 {main}\n  thrown"
	private static function build_php_error(array $error)
	{
		$message = (string) $error['message'];
		$trace_text = '';

		$pos = strpos($message, "\nStack trace:");
		if($pos !== false)
		{
			$trace_text = substr($message, $pos + strlen("\nStack trace:"));
			$message = substr($message, 0, $pos);
		}

		// the location is stored separately: drop " in <file>:<line>" or
		// " in <file> on line <line>" (paths may contain spaces)
		$message = trim($message);
		foreach([' in '.$error['file'].':'.$error['line'], ' in '.$error['file'].' on line '.$error['line']] as $suffix)
		{
			if(str_ends_with($message, $suffix))
			{
				$message = rtrim(substr($message, 0, -strlen($suffix)));
				break;
			}
		}

		$frames = [[
			'file' => self::normalize_path((string) $error['file']),
			'line' => (int) $error['line'],
			'col' => 0,
			'function' => '',
		]];

		foreach(preg_split('/\R/', $trace_text) as $line)
		{
			if(count($frames) >= self::MAX_FRAMES) { break; }

			// "#0 /path/file.php(123): Class->method()" - arguments are already
			// stripped by zend.exception_ignore_args or shortened by PHP, and are
			// dropped here in any case
			if(preg_match('/^#\d+\s+(.+?)\((\d+)\):\s+(.+)$/', trim($line), $m))
			{
				$frames[] = [
					'file' => self::normalize_path($m[1]),
					'line' => (int) $m[2],
					'col' => 0,
					'function' => (string) preg_replace('/\(.*\)$/s', '()', $m[3]),
				];
			}
		}

		return [
			'kind' => 'php',
			'level' => self::level_name((int) $error['type']),
			'message' => mb_substr($message, 0, 2000),
			'frames' => $frames,
			'code_context' => self::frames_code_context($frames),
			'context' => self::request_context(),
			'url' => self::request_path(),
			'time' => time(),
			'check' => self::is_update_check(),
		];
	}

	/**
	 * Whether this request is a page check of a running safe update: it
	 * carries the cookie with the check token of the run that holds the lock
	 * (SUPPORT_WP_SAFE_UPDATES). Reads the lock option directly, because the
	 * class may not be loaded yet when an earlier plugin dies.
	 */
	public static function is_update_check()
	{
		try
		{
			$cookie = $_COOKIE['swp_run'] ?? null;
			if(!is_string($cookie) || $cookie === '' || !function_exists('get_site_option'))
			{
				return false;
			}

			$lock = get_site_option('support_wp_safe_updates_lock');
			$token = is_array($lock) ? ($lock['check_token'] ?? null) : null;

			return is_string($token)
				&& $token !== ''
				&& (int) ($lock['expires_at'] ?? 0) > time()
				&& hash_equals($token, $cookie);
		}
		catch(Throwable $e)
		{
			return false;
		}
	}

	// Code around the error and the first frames that lie in plugins, mu-plugins or themes
	public static function frames_code_context(array $frames)
	{
		$contexts = [];
		$content_dir = defined('WP_CONTENT_DIR') ? self::normalize_path(WP_CONTENT_DIR).'/' : '';

		foreach($frames as $index => $frame)
		{
			if(count($contexts) >= self::MAX_CONTEXT_FRAMES) { break; }

			$file = (string) ($frame['file'] ?? '');
			if($index > 0 && ($content_dir === '' || !str_starts_with($file, $content_dir)))
			{
				continue;
			}

			$context = self::code_context($file, (int) ($frame['line'] ?? 0), (int) ($frame['col'] ?? 0));
			if($context !== null)
			{
				$contexts[] = $context;
			}
		}

		return $contexts;
	}

	// ±CONTEXT_LINES lines around $line, or for minified code (one very long
	// line) ±MINIFIED_CONTEXT_CHARS characters around the column
	public static function code_context($file, $line, $col = 0)
	{
		if($line < 1 || !self::is_readable_source($file))
		{
			return null;
		}

		try
		{
			$handle = new SplFileObject($file, 'r');
			$handle->seek($line - 1);
			if($handle->eof() && $handle->key() < $line - 1)
			{
				return null;
			}

			$error_line = rtrim((string) $handle->current(), "\r\n");

			if(strlen($error_line) > self::MINIFIED_LINE_CHARS)
			{
				$start_col = max(0, $col - 1 - self::MINIFIED_CONTEXT_CHARS);

				return [
					'file' => $file,
					'line' => $line,
					'start' => $line,
					'col_start' => $start_col + 1,
					'lines' => [self::utf8(substr($error_line, $start_col, 2 * self::MINIFIED_CONTEXT_CHARS))],
				];
			}

			$start = max(1, $line - self::CONTEXT_LINES);
			$lines = [];

			$handle->seek($start - 1);
			while(!$handle->eof() && $handle->key() < $line + self::CONTEXT_LINES)
			{
				$text = rtrim((string) $handle->current(), "\r\n");
				$lines[] = self::utf8(strlen($text) > self::CONTEXT_LINE_CHARS ? substr($text, 0, self::CONTEXT_LINE_CHARS).'…' : $text);
				$handle->next();
			}

			return [
				'file' => $file,
				'line' => $line,
				'start' => $start,
				'col_start' => 0,
				'lines' => $lines,
			];
		}
		catch(Throwable $e)
		{
			return null;
		}
	}

	// Only .php/.js files of this WordPress, never wp-config.php (credentials, salts)
	private static function is_readable_source($file)
	{
		if($file === '' || !preg_match('/\.(php|js)$/i', $file))
		{
			return false;
		}

		if(strtolower(basename($file)) === 'wp-config.php')
		{
			return false;
		}

		$real = realpath($file);
		if($real === false || !is_file($real) || !is_readable($real) || filesize($real) > self::MAX_SOURCE_BYTES)
		{
			return false;
		}

		$real = self::normalize_path($real);
		foreach([ABSPATH, defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ''] as $root)
		{
			if($root === '') { continue; }

			$root_real = realpath($root);
			if($root_real !== false && str_starts_with($real, rtrim(self::normalize_path($root_real), '/').'/'))
			{
				return true;
			}
		}

		return false;
	}

	public static function spool(array $raw)
	{
		$path = self::spool_path();
		if($path === '') { return; }

		$size = is_file($path) ? (int) filesize($path) : 0;
		if($size > self::SPOOL_MAX_BYTES) { return; }

		$line = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if(!is_string($line)) { return; }

		// a .php file starting with exit, so the spool cannot be read over the web
		$content = ($size === 0 ? self::SPOOL_HEADER : '').$line."\n";

		@file_put_contents($path, $content, FILE_APPEND | LOCK_EX);
	}

	public static function spool_path()
	{
		return defined('WP_CONTENT_DIR') ? rtrim(self::normalize_path(WP_CONTENT_DIR), '/').'/'.self::SPOOL_FILE : '';
	}

	public static function request_context()
	{
		if(defined('WP_CLI') && WP_CLI) { return 'cli'; }
		if(defined('DOING_CRON') && DOING_CRON) { return 'cron'; }
		if(defined('DOING_AJAX') && DOING_AJAX) { return 'ajax'; }
		if(defined('REST_REQUEST') && REST_REQUEST) { return 'rest'; }

		// REST_REQUEST is only defined once the request is parsed - a fatal while
		// loading plugins on a REST request is recognized by its URL
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		if(str_contains($uri, '/wp-json/') || str_contains($uri, 'rest_route=')) { return 'rest'; }

		if(function_exists('is_admin') && is_admin()) { return 'admin'; }

		return 'frontend';
	}

	// The request path without query string (may contain tokens or personal data)
	public static function request_path()
	{
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path = (string) strtok($uri, '?#');

		return mb_substr(self::utf8($path), 0, 255);
	}

	public static function normalize_path($path)
	{
		$path = str_replace('\\', '/', (string) $path);

		return (string) preg_replace('|(?<=.)/+|', '/', $path);
	}

	private static function level_name($type)
	{
		$names = [
			E_ERROR => 'E_ERROR',
			E_PARSE => 'E_PARSE',
			E_CORE_ERROR => 'E_CORE_ERROR',
			E_COMPILE_ERROR => 'E_COMPILE_ERROR',
			E_USER_ERROR => 'E_USER_ERROR',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
		];

		return $names[$type] ?? 'E_UNKNOWN';
	}

	private static function utf8($text)
	{
		$text = (string) $text;

		return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
	}
}

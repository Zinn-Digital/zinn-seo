<?php
/**
 * After an update PHP uses the new files at once, all of them.
 *
 * PHP keeps compiled files in memory (OPcache) and looks at each file on its own whether it
 * changed, at most once in `opcache.revalidate_freq` seconds (60 on many hosts). WordPress tells
 * that memory about an update made on its own screens; an update made by WP-CLI, a hosting panel
 * or a copied folder runs in another process, which cannot reach the web server's memory. For up
 * to that long one request may then run a new file beside an old one, and a call to something the
 * old one lacks ends the page with a 500 (seen on /llms.txt, 26 December 2026).
 *
 * So every request compares the main file's date (one look at the disk) with the date this server
 * used last, and forgets its compiled copies when they differ, before it reads anything else.
 *
 * What that cannot reach — a host that forbids forgetting, or a request that meets the folder half
 * copied — ends in stepping aside: for this ONE request the site runs without the plugin, and the
 * log says so. Only while the files are fresh (recent()): an error that is still there a minute
 * later belongs to the version itself and stays visible, as does one during activation or
 * WordPress's own check after an automatic update.
 *
 * Meanwhile WordPress's own "discourage search engines" works as always (it is not ours), a staging
 * copy keeps its noindex (keep_out()), no setting or content is touched, and the next admin page
 * says once that it happened.
 *
 * The main file calls refresh(), unsure(), watch() and step_aside() by these names, bootstrap.php
 * old_start(), and after an update they may meet this file of the version before: never rename or
 * remove one of them.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnSEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The compiled copies of this plugin's files in the web server's memory.
 */
final class Code_Cache {

	/** Autoloaded option: server name => date of the main file it used last. */
	public const OPTION = 'zseo_code_dates';

	/** Autoloaded option: when a request last ran without the plugin (deleted once an admin was told). */
	public const PAUSED = 'zseo_update_pause';

	/** Actions on which the rest of the plugin starts, page by page. */
	private const STARTING = array(
		'init',
		'widgets_init',
		'wp_loaded',
		'admin_menu',
		'network_admin_menu',
		'admin_init',
		'current_screen',
		'admin_enqueue_scripts',
		'admin_bar_menu',
		'admin_notices',
		'rest_api_init',
		'parse_request',
		'send_headers',
		'wp',
		'template_redirect',
		'wp_enqueue_scripts',
		'wp_head',
		'wp_footer',
	);

	/**
	 * Callbacks already guarded in this request, by object id.
	 *
	 * @var array<int, \Closure>
	 */
	private static array $guarded = array();

	/** Servers remembered; the oldest entry leaves first. */
	private const SERVERS = 50;

	/** Seconds an update may take to copy its files, on top of PHP's own interval. */
	private const COPYING = 60;

	/**
	 * Forget the compiled copies when the files are not the ones used last.
	 *
	 * @param string $main The plugin's main file.
	 * @return bool True when they were forgotten.
	 */
	public static function refresh( string $main ): bool {
		// WP-CLI has a memory of its own: the web server's copies are still to be forgotten.
		if ( 'cli' === PHP_SAPI || ! self::reachable() ) {
			return false;
		}
		$date   = (int) @filemtime( $main ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file is being replaced: next request.
		$server = zinn_seo_can_call( 'gethostname' ) ? (string) gethostname() : '';
		$known  = get_option( self::OPTION, array() );
		$next   = self::noted( is_array( $known ) ? $known : array(), $server, $date );
		// Noted first: where nothing can be stored, this must not run on every request.
		if ( null === $next || ! update_option( self::OPTION, $next, true ) ) {
			// Another request may have noted the date while files were still being copied, or be
			// forgetting them right now: while they are fresh, each request drops what is outdated.
			if ( filter_var( ini_get( 'opcache.validate_timestamps' ), FILTER_VALIDATE_BOOLEAN ) && self::recent( array( $main, dirname( $main ) ), self::COPYING ) ) {
				foreach ( self::files( dirname( $main ) ) as $file ) {
					opcache_invalidate( $file, false );
				}
			}
			return false;
		}
		foreach ( self::files( dirname( $main ) ) as $file ) {
			opcache_invalidate( $file, true );
		}

		return true;
	}

	/**
	 * The dates with this server's new one, or null when nothing changed. Pure.
	 *
	 * @param array<array-key, mixed> $known  Server => date.
	 * @param string                  $server This server.
	 * @param int                     $date   The main file's date; 0 when it could not be read.
	 * @return array<array-key, mixed>|null
	 */
	public static function noted( array $known, string $server, int $date ): ?array {
		if ( $date <= 0 || ( $known[ $server ] ?? null ) === $date ) {
			return null;
		}
		unset( $known[ $server ] );
		$known[ $server ] = $date;

		return array_slice( $known, -self::SERVERS, null, true );
	}

	/**
	 * Every PHP file under a folder.
	 *
	 * @param string $dir Folder.
	 * @return array<int, string>
	 */
	public static function files( string $dir ): array {
		$out = array();
		try {
			$all = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $all as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$out[] = $file->getPathname();
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			// A folder vanished under us (the update is still running): what was found is forgotten.
			return $out;
		}

		return $out;
	}

	/**
	 * The files were just replaced and this host forbids forgetting the compiled copies: until PHP
	 * has looked at every file again, old and new ones may run together. The caller returns.
	 *
	 * @param string $main The plugin's main file.
	 * @return bool True when this request goes on without the plugin.
	 */
	public static function unsure( string $main ): bool {
		if ( 'cli' === PHP_SAPI || ! self::enabled() || self::reachable() || self::checking() || ! self::recent( array( $main, dirname( $main ) ), 2 ) ) {
			return false;
		}
		self::leave( 'PHP may still hold files of the version before' );

		return true;
	}

	/**
	 * The main file in memory is one from before this class existed (it did not load it): forget
	 * the compiled copies, so that the next request runs the new one. The caller returns.
	 *
	 * @param string $main The plugin's main file.
	 * @return bool True when this request goes on without the plugin.
	 */
	public static function old_start( string $main ): bool {
		if ( 'cli' === PHP_SAPI || self::checking() || ! self::recent( array( $main, dirname( $main ), __FILE__ ), self::COPYING ) ) {
			return false;
		}
		self::refresh( $main );
		self::leave( 'PHP still held the main file of the version before' );

		return true;
	}

	/**
	 * While the files are fresh, an Error in our start also steps aside: on `plugins_loaded`, and
	 * on the later actions where a page's own parts start.
	 *
	 * @param string $main The plugin's main file.
	 * @return void
	 */
	public static function watch( string $main ): void {
		if ( ! self::recent( array( $main, dirname( $main ) ), self::COPYING ) ) {
			return;
		}
		self::guard( array( 'plugins_loaded' ) );
		$rest                                    = static function (): void {
			self::guard( self::STARTING );
		};
		self::$guarded[ spl_object_id( $rest ) ] = $rest;
		// Each of these adds callbacks for the later ones.
		foreach ( array( 'plugins_loaded', 'init', 'admin_init' ) as $tag ) {
			add_action( $tag, $rest, PHP_INT_MAX, 0 );
		}
	}

	/**
	 * Wrap our callbacks on these actions. Actions only (what they return is not used), and none
	 * that our own code takes off again.
	 *
	 * @param array<int, string> $tags Actions.
	 * @return void
	 */
	private static function guard( array $tags ): void {
		foreach ( $tags as $tag ) {
			if ( doing_action( $tag ) ) {
				continue;
			}
			foreach ( self::hooked( $tag ) as list( $hook, , $call, $priority, $count ) ) {
				if ( $call instanceof \Closure && isset( self::$guarded[ spl_object_id( $call ) ] ) ) {
					continue;
				}
				$safe                                    = static function ( ...$args ) use ( $call ): void {
					try {
						call_user_func_array( $call, $args );
					} catch ( \Error $e ) {
						self::step_aside( $e );
					}
				};
				self::$guarded[ spl_object_id( $safe ) ] = $safe;
				$hook->remove_filter( $tag, $call, $priority );
				$hook->add_filter( $tag, $safe, $priority, $count );
			}
		}
	}

	/**
	 * An Error while the plugin starts. Files just replaced: this request goes on without the
	 * plugin. Otherwise the Error is a fault of this version and is thrown again, unchanged.
	 *
	 * @param \Error $e The error.
	 * @return void
	 * @throws \Error The same one, when no update explains it.
	 */
	public static function step_aside( \Error $e ): void {
		$dir   = dirname( __DIR__ );
		$files = array( $dir, $e->getFile() );
		foreach ( get_included_files() as $file ) {
			if ( 0 === strpos( $file, $dir . DIRECTORY_SEPARATOR ) ) {
				$files[] = $file;
			}
		}
		clearstatcache();
		if ( self::checking() || ! self::recent( $files, self::COPYING ) ) {
			throw $e;
		}
		foreach ( array_keys( $GLOBALS['wp_filter'] ) as $tag ) {
			foreach ( self::hooked( (string) $tag ) as list( $hook, $name, $call, $priority ) ) {
				$hook->remove_filter( $name, $call, $priority );
			}
		}
		self::leave( $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
	}

	/**
	 * This request goes on without the plugin: say so in the log and, later, once to an admin; and
	 * leave the scheduled tasks for the next request (WordPress would tick ours off with nobody
	 * there to do them).
	 *
	 * @param string $why Reason, for the log.
	 * @return void
	 */
	private static function leave( string $why ): void {
		add_filter( 'pre_get_ready_cron_jobs', '__return_empty_array' );
		// Head::take_over_canonical() may already have taken WordPress's own link off.
		if ( ! has_action( 'wp_head', 'rel_canonical' ) ) {
			add_action( 'wp_head', 'rel_canonical' );
		}
		self::keep_out();
		if ( zinn_seo_can_call( 'error_log' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the site owner's only way to see it; at most during the minutes after an update.
			error_log( 'Zinn® SEO: its files were replaced a moment ago (update), so this one request ran without the plugin. Nothing to do unless this line keeps coming back. Reason: ' . $why );
		}
		if ( ! self::paused() ) {
			update_option( self::PAUSED, time(), true );
		}
	}

	/**
	 * A staging copy stays out of the search engines in a request without the plugin too: the same
	 * decision as Staging::reason(), from the stored settings and one pure function.
	 *
	 * @return void
	 */
	private static function keep_out(): void {
		$set  = get_option( 'zseo_settings' );
		$set  = is_array( $set ) ? $set : array();
		$mode = $set['staging_mode'] ?? 'auto';
		if ( 'off' === $mode ) {
			return;
		}
		if ( 'on' !== $mode ) {
			$hosts = $set['staging_hosts'] ?? '';
			try {
				if ( ! class_exists( Robots\Staging::class, false ) ) {
					require_once __DIR__ . '/modules/robots/class-staging.php';
				}
				if ( '' === Robots\Staging::detect( (string) wp_parse_url( home_url(), PHP_URL_HOST ), wp_get_environment_type(), is_string( $hosts ) ? $hosts : '' ) ) {
					return;
				}
			} catch ( \Error $e ) {
				// That file belongs to the other version too: WordPress's own setting still holds.
				return;
			}
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots', 99 );
		add_action(
			'send_headers',
			static function (): void {
				if ( ! headers_sent() ) {
					header( 'X-Robots-Tag: noindex, nofollow', false );
				}
			}
		);
	}

	/**
	 * Is there a pause nobody was told about yet? No query: the option is autoloaded.
	 *
	 * @return bool
	 */
	private static function paused(): bool {
		return isset( wp_load_alloptions()[ self::PAUSED ] );
	}

	/**
	 * After a pause: one notice, once, to who may update plugins.
	 *
	 * @return void
	 */
	public static function tell(): void {
		if ( self::paused() ) {
			add_action( 'admin_notices', array( self::class, 'notice' ) );
		}
	}

	/**
	 * The notice itself.
	 *
	 * @return void
	 */
	public static function notice(): void {
		if ( ! current_user_can( 'update_plugins' ) || ! delete_option( self::PAUSED ) ) {
			return;
		}
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Zinn® SEO was just updated. While its files were being replaced, a few pages were shown without its SEO data for up to a minute. It is running again and nothing was lost.', 'zinn-seo' ) . '</p></div>';
	}

	/**
	 * Our own callbacks on a hook (not the licensing SDK's: other plugins may be using it too).
	 *
	 * @param string $tag Hook.
	 * @return array<int, array{0: \WP_Hook, 1: string, 2: callable, 3: int, 4: int}>
	 */
	private static function hooked( string $tag ): array {
		$hook = $GLOBALS['wp_filter'][ $tag ] ?? null;
		$out  = array();
		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : array() as $priority => $calls ) {
			foreach ( $calls as $one ) {
				$call = $one['function'];
				if ( $call instanceof \Closure ) {
					$ours = 0 === strpos( (string) ( new \ReflectionFunction( $call ) )->getFileName(), __DIR__ . DIRECTORY_SEPARATOR );
				} else {
					$name = is_array( $call ) ? $call[0] : $call;
					$name = is_object( $name ) ? get_class( $name ) : (string) $name;
					$ours = 0 === strpos( ltrim( $name, '\\' ), __NAMESPACE__ . '\\' );
				}
				if ( $ours ) {
					$out[] = array( $hook, $tag, $call, (int) $priority, (int) ( $one['accepted_args'] ?? 1 ) );
				}
			}
		}

		return $out;
	}

	/**
	 * Was one of these written so lately that old and new files may still run together?
	 *
	 * @param array<int, string> $paths Files or folders.
	 * @param int                $more  Seconds on top of PHP's own interval.
	 * @return bool
	 */
	private static function recent( array $paths, int $more ): bool {
		$window = max( 2, (int) ini_get( 'opcache.revalidate_freq' ) ) + $more;
		foreach ( $paths as $path ) {
			// The second date also moves when a copy keeps the first one.
			$last = max( (int) @filemtime( $path ), (int) @filectime( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file may vanish during the update.
			if ( abs( time() - $last ) < $window ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is someone asking whether this version works at all (activation; WordPress's own request
	 * after an automatic update)? Then nothing is held back.
	 *
	 * @return bool
	 */
	private static function checking(): bool {
		return defined( 'WP_SANDBOX_SCRAPING' ) || isset( $_REQUEST['wp_scrape_key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only whether it is there.
	}

	/**
	 * Does PHP keep compiled files?
	 *
	 * @return bool
	 */
	private static function enabled(): bool {
		return filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * May this request tell PHP to forget a compiled file?
	 *
	 * @return bool
	 */
	private static function reachable(): bool {
		if ( ! zinn_seo_can_call( 'opcache_invalidate' ) || ! self::enabled() ) {
			return false;
		}
		// The same test as WordPress's wp_opcache_invalidate(), which is not loaded this early.
		$only   = (string) ini_get( 'opcache.restrict_api' );
		$script = isset( $_SERVER['SCRIPT_FILENAME'] ) ? (string) realpath( $_SERVER['SCRIPT_FILENAME'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the server's own path, only compared.

		return '' === $only || 0 === stripos( $script, $only );
	}
}

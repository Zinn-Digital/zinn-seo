<?php
/**
 * The time limit on a switch from another SEO plugin.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnSEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * While the pages are checked after a switch (Import\Switcher), the other plugin is off and
 * nothing is proven yet. The check itself puts that plugin back when it fails, but a host can end
 * the check in ways it never notices: the process is killed, or its next request never comes. So
 * the other plugin's files and a time are written down BEFORE it goes off, every sign of life
 * moves the time on, and the first request of ANY kind after it (a visitor's page is enough; no
 * one has to open wp-admin) puts the plugin back in WordPress's own list. Only that list is
 * written: nothing of the other plugin is loaded, so nothing can end the request there. The
 * caches and the copied values follow in a scheduled event (Switcher::finish()).
 */
final class Switch_Guard {

	/** The scheduled event that ends the move once the other plugin is back. */
	public const EVENT = 'zseo_import_guard_finish';

	/** Seconds a step may go without a sign of life (one page may take two tries of 20 s). */
	public const STEP_SECONDS = 300;

	/** Seconds until the next step must have begun (the jobs' own watchdog runs every 15 minutes). */
	public const NEXT_SECONDS = 1200;

	/** Seconds until the end of the move is asked for again. */
	private const AGAIN_SECONDS = 60;

	/**
	 * Start the clock: these plugins are about to go off.
	 *
	 * @param array<int, string> $files Plugin files.
	 * @return void
	 */
	public static function arm( array $files ): void {
		self::write( time() + self::STEP_SECONDS, array_values( array_map( 'strval', $files ) ) );
	}

	/**
	 * A sign of life: move the time on, when the clock runs.
	 *
	 * @param int $seconds From now.
	 * @return void
	 */
	public static function renew( int $seconds = self::STEP_SECONDS ): void {
		$guard = self::get();
		// At most one write per ten seconds for the same limit.
		if ( array() !== $guard['files'] && abs( time() + $seconds - $guard['until'] ) >= 10 ) {
			self::write( time() + $seconds, $guard['files'] );
		}
	}

	/**
	 * Stop the clock: the switch is proven, or the move is being undone.
	 *
	 * @return void
	 */
	public static function disarm(): void {
		if ( array() !== self::get()['files'] ) {
			update_option( Plugin::SWITCH_GUARD, array(), true );
			wp_clear_scheduled_hook( self::EVENT );
		}
	}

	/**
	 * On every request while the clock runs: past the time, the other plugin goes back on.
	 *
	 * @return void
	 */
	public static function check(): void {
		$guard = self::get();
		if ( array() === $guard['files'] || time() < $guard['until'] ) {
			return;
		}
		if ( ! self::unproven() ) {
			self::disarm(); // The switch ended well, and its request ended before it said so here.
			return;
		}
		self::put_back( $guard['files'] );
		self::write( time() + self::AGAIN_SECONDS, $guard['files'] );
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time(), self::EVENT );
		}
	}

	/**
	 * This plugin is being switched off in the middle of the check: the other one goes back on,
	 * or the site would be left with neither. After WordPress wrote its list, which it does last.
	 *
	 * @return void
	 */
	public static function on_deactivate(): void {
		$files = self::get()['files'];
		if ( array() === $files || ! self::unproven() ) {
			return;
		}
		add_action(
			'shutdown',
			static function () use ( $files ): void {
				self::put_back( $files );
			}
		);
	}

	/**
	 * Put plugins back in the list of active plugins, as they were.
	 *
	 * @param array<int, string> $files Plugin files.
	 * @return void
	 */
	public static function put_back( array $files ): void {
		$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$add    = array();
		foreach ( $files as $file ) {
			if ( ! in_array( $file, $active, true ) && file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				$add[] = $file;
			}
		}
		if ( array() !== $add ) {
			$active = array_merge( $active, $add );
			sort( $active );
			// wporg-justified: puts back only plugins that ran until this plugin's own switch, after that switch failed; runs at shutdown or on the next request, where nobody is signed in.
			update_option( 'active_plugins', $active );
		}
	}

	/**
	 * Is a switch begun and not yet proven, or rolled back and its undo not yet begun?
	 *
	 * @return bool
	 */
	private static function unproven(): bool {
		$state = get_option( 'zseo_import', array() );

		return is_array( $state ) && ( is_array( $state['switching'] ?? null ) || isset( $state['rollback'] ) );
	}

	/**
	 * The clock.
	 *
	 * @return array{until: int, files: array<int, string>}
	 */
	private static function get(): array {
		$guard = get_option( Plugin::SWITCH_GUARD, array() );
		$guard = is_array( $guard ) ? $guard : array();

		return array(
			'until' => (int) ( $guard['until'] ?? 0 ),
			'files' => array_map( 'strval', (array) ( $guard['files'] ?? array() ) ),
		);
	}

	/**
	 * Store the clock, with the options WordPress reads in one go.
	 *
	 * @param int                $until Time.
	 * @param array<int, string> $files Plugin files.
	 * @return void
	 */
	private static function write( int $until, array $files ): void {
		update_option(
			Plugin::SWITCH_GUARD,
			array(
				'until' => $until,
				'files' => $files,
			),
			true
		);
	}
}

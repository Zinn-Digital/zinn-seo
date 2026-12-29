<?php
/**
 * What has to be put right once after an update of this plugin.
 *
 * WordPress has no hook that runs the NEW version's code after an update, so the first request in
 * wp-admin, on the schedule or from the command line does it: never a visitor's page.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types=1 );

namespace ZinnDigital\ZinnSEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Once per version, small steps only.
 */
final class Upkeep {

	/** The version whose steps are done here. */
	public const OPTION = 'zseo_upkeep';

	/**
	 * Hook it. Called on every request that is not a visitor's page.
	 *
	 * @param string $context admin, rest, cli or cron.
	 * @return void
	 */
	public static function boot( string $context ): void {
		if ( 'rest' !== $context ) {
			add_action( 'init', array( self::class, 'run' ), 99 ); // After the modules are there.
		}
		if ( 'admin' === $context ) {
			// By its path: the class map does not hand it out while the import module is switched off.
			require_once ZINN_SEO_DIR . 'includes/modules/import/class-default-hours.php';
			Import\Default_Hours::boot();
		}
	}

	/**
	 * The steps, once for this version. Each can run again without harm, so the version is noted
	 * last: a request that is ended half way does not lose the rest.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( ZINN_SEO_VERSION === get_option( self::OPTION, '' ) ) {
			return;
		}
		Quiet_Folder::sweep();
		Modules::load( 'import' ); // Its classes, also where the module is switched off.
		Import\Default_Hours::settle();
		update_option( 'zseo_redirects_owed', 1, true ); // Redirects\Index::OWED; stays while that module is off.
		/**
		 * The first request after this plugin was updated. Pro converts its older backups here, also
		 * where its site care and update guard are switched off.
		 */
		do_action( 'zinn_seo_updated_here' );
		update_option( self::OPTION, ZINN_SEO_VERSION, false );
	}
}

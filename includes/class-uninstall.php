<?php
/**
 * Uninstall: remove every row this plugin created, unless the owner chose to keep it (zs-158).
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnSEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything this plugin stores is named so it can be found again: options `zseo_*`, meta keys
 * `_zseo_*` (posts, terms, users), tables `{prefix}zseo_*`, cron hooks `zseo_*`, the two roles.
 * `wp/plugins.json` lists the same families under `db_state`, and the real-WordPress harness
 * (`zinn_seo.sh uninstall`) counts them after deleting the plugin: 0 rows, or the run fails.
 *
 * On multisite every site of the network is cleaned, because each site keeps its own copy.
 */
final class Uninstall {

	/**
	 * Run (from the licensing SDK's `after_uninstall`).
	 *
	 * @return void
	 */
	public static function run(): void {
		self::unhook_updater();
		if ( self::other_edition_installed( WP_PLUGIN_DIR ) ) { // wporg-justified: the plugin folder is only read here, to find the other edition; nothing is written into it.
			self::remove_pro_files( WP_PLUGIN_DIR );
			return;
		}
		delete_site_transient( 'zseo_rollback_releases' ); // A copy of what is on offer: kept once, for the whole install.
		if ( is_multisite() ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::clean_site();
				restore_current_blog();
			}
			foreach ( array( 'zseo_network', 'zseo_network_sitemaps', 'zseo_rollback_last' ) as $option ) {
				delete_site_option( $option );
			}
			return;
		}
		self::clean_site();
	}

	/**
	 * Whether another edition (free or Pro) is still installed next to this one, switched on or not.
	 * The editions share their settings and content, so only the last one removed may clean up.
	 *
	 * The folder name does not matter, and the files are read from disk: WordPress caches its list
	 * of plugins while it deletes several at once.
	 *
	 * @param string $plugins_dir The site's plugin directory.
	 * @return bool
	 */
	public static function other_edition_installed( string $plugins_dir ): bool {
		return count( (array) glob( $plugins_dir . '/*/zinn-seo.php' ) ) > 1;
	}

	/**
	 * When Pro is the edition being deleted and free stays: remove what only Pro runs, which is its
	 * must-use loader, its staging folder and its test copies of the database. Settings and content
	 * stay. When free is deleted, or a second copy of Pro stays, nothing happens.
	 *
	 * The class running here may be the free plugin's, so Pro's file is looked up where Pro lies.
	 *
	 * @param string $plugins_dir The site's plugin directory.
	 * @return void
	 */
	public static function remove_pro_files( string $plugins_dir ): void {
		$pro = (array) glob( $plugins_dir . '/*/includes/pro__premium_only/class-pro-files.php' );
		if ( 1 !== count( $pro ) ) {
			return;
		}
		$file = (string) $pro[0];
		if ( ! doing_action( 'uninstall_' . basename( dirname( $file, 3 ) ) . '/zinn-seo.php' ) ) {
			return;
		}
		require_once $file;
		Pro\Pro_Files::uninstall();
		if ( ! is_multisite() ) {
			self::drop_copies();
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::drop_copies();
			restore_current_blog();
		}
	}

	/**
	 * Drop the Update Guard's test copies of the database this site still knows of (Pro, zs-775).
	 *
	 * @return void
	 */
	private static function drop_copies(): void {
		global $wpdb;
		$copies = get_option( 'zseo_guard_copies', array() );
		foreach ( array_keys( is_array( $copies ) ? $copies : array() ) as $prefix ) {
			if ( 1 === preg_match( '/^zg[a-z0-9]{6}_$/', (string) $prefix ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the names of the plugin's own temporary copies; there is no API for it.
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( (string) $prefix ) . '%' ) ) as $table ) {
					$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', (string) $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseSchemaChange -- the plugin's own temporary copy of the database.
				}
			}
		}
		delete_option( 'zseo_guard_copies' );
	}

	/**
	 * Clean the current site, honouring its "keep data" choice.
	 *
	 * @return void
	 */
	public static function clean_site(): void {
		Settings::flush(); // On a network each site has settings of its own: never those of the site before.
		$settings = get_option( Settings::OPTION, array() );
		if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
			return;
		}
		// A site connected to a Zinn® account tells Zinn® to retire its token before the token
		// is deleted here, so no working credential for the account outlives the plugin.
		$connection = __DIR__ . '/modules/connect/class-connection.php';
		if ( is_array( get_option( 'zseo_connect' ) ) && is_readable( $connection ) ) {
			require_once __DIR__ . '/modules/connect/class-client.php';
			require_once $connection;
			AdminKit\Crypto::forget(); // Its key too: with the first site's key no other site's token can be read, and it would stay valid.
			\ZinnDigital\ZinnSEO\Connect\Connection::disconnect();
		}
		// The Update Guard's test copies (Pro, zs-775), while the list of them is still there.
		self::drop_copies();
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall removes whole key families; there is no API for a LIKE delete and nothing to cache.
		// The files Pro keeps outside uploads (its staging folder, must-use loader, fast-redirects
		// file) are removed by Pro itself: the free plugin never touches those folders (R003).
		$pro_files = __DIR__ . '/pro__premium_only/class-pro-files.php';
		if ( is_readable( $pro_files ) ) {
			require_once $pro_files;
			Pro\Pro_Files::uninstall();
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'zseo_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_zseo_' ) . '%', $wpdb->esc_like( '_transient_timeout_zseo_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Meta::PREFIX ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Meta::PREFIX ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( Meta::PREFIX ) . '%', $wpdb->esc_like( $wpdb->get_blog_prefix() . 'zseo_' ) . '%' ) );
		// This product's own licensing-SDK cache (the shared SDK options belong to every Freemius plugin).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'fs_cache_41086' ) );
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'zseo_' ) . '%' ) );
		foreach ( (array) $tables as $table ) {
			$table = (string) $table;
			if ( 1 === preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseSchemaChange -- uninstall drops the plugin's own tables.
			}
		}
		// phpcs:enable

		// The locations a business with branches made and the SEO tasks (Pro): this plugin's own
		// content types, so
		// its pages go with it — a batch at a time, however many there are.
		// ⛔ By keyset (`ID > $after`), never "the first 200 again": a page another plugin refuses
		// to delete (a `pre_delete_post` filter) would be selected again for ever, and deleting
		// the plugin would never end.
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the type is not registered during uninstall, so no query API lists it.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s, %s) AND ID > %d ORDER BY ID ASC LIMIT %d", 'zseo_location', 'zseo_task', $after, 200 ) ) );
			$got = count( $ids );
			foreach ( $ids as $id ) {
				$after = $id;
				wp_delete_post( $id, true );
			}
		} while ( 200 === $got );

		$crons = _get_cron_array();
		foreach ( (array) $crons as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'zseo_' ) || 'zinn_seo_pro_rank_sync' === $hook ) {
					wp_clear_scheduled_hook( (string) $hook );
				}
			}
		}
		Capabilities::remove_roles();
		self::remove_files();
		self::remove_backups();
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'zseo' );
		}
	}

	/**
	 * Stop this plugin's licensing-SDK updater from running later in this request.
	 *
	 * ⛔ Measured 2026-10-09 (zinn_seo_p1.sh, WP-CLI `plugin uninstall` on a site with Arabic
	 * installed): WordPress includes the plugin to run its uninstall, deletes its files, and WP-CLI
	 * then saves the plugin-update list — which runs the SDK's `pre_set_site_transient_update_*`
	 * filter from the now-deleted plugin, which requires a file that no longer exists: a PHP fatal
	 * after a successful uninstall. Only callbacks of THIS plugin's SDK instance are removed.
	 *
	 * @return void
	 */
	public static function unhook_updater(): void {
		global $wp_filter;
		if ( ! function_exists( 'zinn_seo_fs' ) || ! class_exists( 'FS_Plugin_Updater' ) || ! is_array( $wp_filter ) ) {
			return;
		}
		$ours = zinn_seo_fs();
		try {
			$property = new \ReflectionProperty( 'FS_Plugin_Updater', '_fs' );
		} catch ( \ReflectionException $e ) {
			return;
		}
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions -- needed below PHP 8.1, a no-op after.
		}
		foreach ( $wp_filter as $hook => $handlers ) {
			if ( ! $handlers instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $handlers->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'] ?? null;
					if ( is_array( $fn ) && isset( $fn[0] ) && $fn[0] instanceof \FS_Plugin_Updater && $property->getValue( $fn[0] ) === $ours ) {
						remove_filter( (string) $hook, $fn, (int) $priority );
					}
				}
			}
		}
	}

	/**
	 * The backups the server rules editor (`wp-content/zseo-rules-<hash>/`) and the version
	 * rollback (`wp-content/zseo-rollback-<hash>/`) keep (zs-716, zs-718).
	 *
	 * @return void
	 */
	public static function remove_backups(): void {
		$dirs = array_merge(
			(array) glob( trailingslashit( WP_CONTENT_DIR ) . 'zseo-rules-*', GLOB_ONLYDIR ),
			(array) glob( trailingslashit( WP_CONTENT_DIR ) . 'zseo-rollback-*', GLOB_ONLYDIR )
		);
		foreach ( $dirs as $dir ) {
			if ( is_string( $dir ) && 1 === preg_match( '#/(zseo-rules|zseo-rollback)-[a-f0-9]{12}$#', $dir ) ) {
				self::remove_tree( $dir );
			}
		}
		// Site care's backups of the changes it made (Pro, zs-772..776). The code fixes it switched
		// on stay: they are the site's code now, and removing them could stop the site.
		$uploads = wp_get_upload_dir();
		foreach ( (array) glob( trailingslashit( (string) $uploads['basedir'] ) . 'zinn-seo-care-*', GLOB_ONLYDIR ) as $dir ) {
			if ( is_string( $dir ) && 1 === preg_match( '#/zinn-seo-care-[a-z0-9]{20}$#', $dir ) ) {
				self::remove_tree( $dir );
			}
		}
	}

	/**
	 * Delete a folder of ours and everything in it.
	 *
	 * @param string $dir Folder.
	 * @return void
	 */
	public static function remove_tree( string $dir ): void {
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( ! is_string( $name ) || '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::remove_tree( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own, now empty, folder.
	}

	/**
	 * The plugin's own files under uploads: generated social cards (`zd-og/<post>-<hash>.jpg`),
	 * spreadsheets waiting to be imported (`zd-private/<token>.csv`), the sitemap files
	 * (`zd-private/sm/g<id>/*.xml`), the llms.txt and Markdown caches, and the blocks' stylesheet
	 * copies (`zd-css/<hash>.css`). Only names of the
	 * plugin's own shape are deleted, never anything else a folder may hold.
	 *
	 * @return void
	 */
	public static function remove_files(): void {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( (string) $uploads['basedir'] );
		// Deepest first, so each folder is empty by the time it is checked.
		$shapes = array(
			'zd-og'           => '/^\d+-[a-f0-9]{8}\.jpg$/',
			'zd-private/llms' => '/^[a-z0-9-]+\.txt(\.tmp)?$/',
			'zd-private/md'   => '/^\d+-[a-f0-9]{8}\.md(\.tmp)?$/',
			// The SEO blocks' stylesheet copies (only used above the inline limit).
			'zd-css'          => '/^[a-f0-9]{12}\.css$/',
		);
		// No-trace mode keeps the blocks' stylesheets and the social cards in folders of the site's
		// own prefix (zs-747): `c<hash>-css`, `c<hash>-og`.
		if ( 1 === preg_match( '/^[a-z0-9]{6}$/', (string) Settings::get( 'notrace_hash', '' ) ) ) {
			$own                     = Notrace::prefix( 'zd' );
			$shapes[ $own . '-og' ]  = '/^\d+-[a-f0-9]{8}\.jpg$/';
			$shapes[ $own . '-css' ] = '/^[a-f0-9]{12}\.css$/';
		}
		// Sitemap generations: `zd-private/sm/g<8>/<name>.xml`.
		if ( is_dir( $base . 'zd-private/sm' ) ) {
			foreach ( (array) scandir( $base . 'zd-private/sm' ) as $gen ) {
				if ( is_string( $gen ) && 1 === preg_match( '/^g[a-z0-9]{8}$/', $gen ) ) {
					$shapes[ 'zd-private/sm/' . $gen ] = '/^[a-z0-9-]+\.(xml|tmp)$/';
				}
			}
			$shapes['zd-private/sm'] = '/^$/';
		}
		// The redirect index: `zd-private/rd/<shard>.json`, `regex.json`.
		$shapes['zd-private/rd'] = '/^(([a-f0-9]{3}|regex)\.json(\.[A-Za-z0-9]{6}\.tmp)?|index\.(php|html))$/';
		$shapes['zd-private']    = '/^([a-z0-9]{32}\.csv|index\.(php|html)|\.htaccess)$/';
		// The Pro `.htaccess` block (between its own markers only).
		$htaccess = ABSPATH . '.htaccess';
		if ( is_readable( $htaccess ) && is_writable( $htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- the site's own .htaccess.
			$body = (string) file_get_contents( $htaccess ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- see above.
			$kept = (string) preg_replace( '/# BEGIN ZD redirects\R.*?# END ZD redirects\R*/s', '', $body );
			if ( $kept !== $body ) {
				file_put_contents( $htaccess, $kept ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- see above.
			}
		}
		foreach ( $shapes as $dir => $shape ) {
			if ( ! is_dir( $base . $dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $base . $dir ) as $name ) {
				if ( is_string( $name ) && 1 === preg_match( $shape, $name ) ) {
					wp_delete_file( $base . $dir . '/' . $name );
				}
			}
			if ( array( '.', '..' ) === array_values( (array) scandir( $base . $dir ) ) ) {
				rmdir( $base . $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own, now empty, folder.
			}
		}
	}
}

<?php
/**
 * Our folders in uploads: no file that could run, not even an empty index.php.
 *
 * Security scanners (and many hosts) report any script written into uploads, and they are right
 * to. An empty index.html stops a folder listing just as well.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types=1 );

namespace ZinnDigital\ZinnSEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- small files in our own folders, written in requests without WP_Filesystem.

/**
 * Close a folder of ours, and take away the index.php earlier versions wrote.
 */
final class Quiet_Folder {

	/** What earlier versions wrote as index.php; anything else is not ours and stays. */
	private const OLD = "<?php\n// Silence.\n";

	/**
	 * Write index.html and remove our old index.php.
	 *
	 * @param string $dir An existing folder of ours.
	 * @return bool Is there an index.html now?
	 */
	public static function close( string $dir ): bool {
		$dir = rtrim( $dir, '/' );
		if ( ! is_file( $dir . '/index.html' ) && false === @file_put_contents( $dir . '/index.html', '' ) ) {
			return false;
		}
		if ( is_file( $dir . '/index.php' ) && self::OLD === @file_get_contents( $dir . '/index.php', false, null, 0, 64 ) ) {
			@unlink( $dir . '/index.php' );
		}

		return true;
	}

	/**
	 * The folders earlier versions made (cheap: a few file checks).
	 *
	 * @return void
	 */
	public static function sweep(): void {
		$uploads = wp_get_upload_dir();
		$private = rtrim( (string) $uploads['basedir'], '/' ) . '/zd-private';
		foreach ( array( $private, $private . '/rd' ) as $dir ) {
			if ( is_file( $dir . '/index.php' ) ) {
				self::close( $dir );
			}
		}
	}
}

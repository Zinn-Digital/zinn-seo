<?php
/**
 * Opening hours nobody typed, published by a move from Rank Math made with an earlier version.
 *
 * Rank Math's installer stores 09:00-17:00 for all seven days on every site, and neither shows nor
 * prints them for an organisation that is not a local business. Up to 1.0.6 a move copied them and
 * this plugin then published them.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types=1 );

namespace ZinnDigital\ZinnSEO\Import;

use ZinnDigital\ZinnSEO\Capabilities;
use ZinnDigital\ZinnSEO\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Take back what is certainly the installer's; ask about what may be the owner's.
 */
final class Default_Hours {

	/** What was done here: `removed`, `ask`, or '' once the person has read it. */
	public const OPTION = 'zseo_default_hours';

	/** The dismiss action. */
	public const DISMISS = 'zseo_default_hours_read';

	/** What Rank Math's installer stores, in our form. */
	public const HOURS = "Mo 09:00-17:00\nTu 09:00-17:00\nWe 09:00-17:00\nTh 09:00-17:00\nFr 09:00-17:00\nSa 09:00-17:00\nSu 09:00-17:00";

	/**
	 * Hook the notice.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'read' ) );
	}

	/**
	 * What to do with the hours a site publishes now. Pure, for the tests.
	 *
	 * `removed` needs all of it: a move from Rank Math wrote these hours, they are still exactly the
	 * installer's, and the kind of organisation is one Rank Math offers no hours for, so nobody saw
	 * or typed them there. The kind is the one the move wrote and the one set here now: a person who
	 * chose a local business here since then had these hours on the same screen. The same hours of a local business may be real: `ask`. So may hours whose
	 * origin is not recorded, on a site that has Rank Math's settings. Anything else is not touched.
	 *
	 * @param string               $hours Our `local_hours` now.
	 * @param array<string, mixed> $state The stored state of the move.
	 * @param string               $type  Our `local_type` now.
	 * @param bool                 $known Whether Rank Math's settings are on this site.
	 * @return string removed, ask or ''.
	 */
	public static function verdict( string $hours, array $state, string $type, bool $known ): string {
		if ( trim( str_replace( "\r", '', $hours ) ) !== self::HOURS ) {
			return '';
		}
		$wrote = is_array( $state['settings']['written'] ?? null ) ? $state['settings']['written'] : array();
		if ( 'rankmath' !== ( $state['source'] ?? '' ) || 0 !== (int) ( $state['undone'] ?? 0 ) || ( $wrote['local_hours'] ?? null ) !== $hours ) {
			return $known ? 'ask' : '';
		}

		$asked = Sources\Rank_Math::shows_hours( (string) ( $wrote['local_type'] ?? '' ) ) || Sources\Rank_Math::shows_hours( $type );

		return $asked ? 'ask' : 'removed';
	}

	/**
	 * Do it, once per update.
	 *
	 * @return void
	 */
	public static function settle(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return; // Done here before: hours typed since then are the person's.
		}
		$hours = (string) Settings::get( 'local_hours', '' );
		$state = Import::state();
		$do    = self::verdict( $hours, $state, (string) Settings::get( 'local_type', '' ), is_array( get_option( 'rank-math-options-titles' ) ) );
		// Noted first: a second request at the same moment then leaves it alone.
		update_option( self::OPTION, $do, false );
		if ( 'removed' === $do ) {
			// What stood there before the move comes back; that is empty unless a person typed it.
			$before = $state['settings']['before']['local_hours'] ?? '';
			if ( is_wp_error( Settings::save( array( 'local_hours' => is_string( $before ) ? $before : '' ), 'import' ) ) ) {
				update_option( self::OPTION, 'ask', false ); // Still published: say that instead.
			}
		}
	}

	/**
	 * Say it in wp-admin until it is read.
	 *
	 * @return void
	 */
	public static function notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$did = get_option( self::OPTION, '' );
		if ( 'removed' === $did ) {
			$text = __( 'Zinn® SEO no longer publishes the opening hours 09:00 to 17:00 for all seven days. They came from the first settings of Rank Math, not from you. If they are right for your business, enter them again.', 'zinn-seo' );
		} elseif ( 'ask' === $did ) {
			$text = __( 'Zinn® SEO publishes the opening hours 09:00 to 17:00 for all seven days. Rank Math fills these in by itself, so they may not be yours. Please check them, and change or empty them if they are wrong.', 'zinn-seo' );
		} else {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p><p><a href="%s">%s</a> &nbsp; <a href="%s">%s</a></p></div>',
			esc_html( $text ),
			esc_url( admin_url( 'admin.php?page=zinn-seo&view=works' ) ),
			esc_html__( 'Local business', 'zinn-seo' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ),
			esc_html__( 'Dismiss', 'zinn-seo' )
		);
	}

	/**
	 * The person has read it.
	 *
	 * @return void
	 */
	public static function read(): void {
		check_admin_referer( self::DISMISS );
		if ( current_user_can( Capabilities::MANAGE ) ) {
			update_option( self::OPTION, '', false );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}

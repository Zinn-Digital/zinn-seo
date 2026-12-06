<?php
/**
 * The Zinn SEO Pro weekly rank-check allowance (P5-066): the site reports its licence ids to
 * Zinn® once a day, Zinn® checks them with the licence vendor itself, and the rank screen shows
 * how many of this week's included checks are left.
 *
 * Only ids leave the site, never a plan name: the allowance follows what the vendor says about
 * the licence, so editing this file cannot raise it. A site with no licence sends nothing.
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnSEO\Tools;

use ZinnDigital\ZinnSEO\AdminKit\Kit;
use ZinnDigital\ZinnSEO\Connect\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Report the licence, keep the answer, word it for the rank screen.
 */
final class Pro_Rank {

	/** The last answer from Zinn®. */
	public const OPTION = 'zinn_seo_pro_rank';

	/** The daily report. */
	public const CRON = 'zinn_seo_pro_rank_sync';

	/**
	 * Hook the daily report, and report at once when the licence changes.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::CRON, array( self::class, 'sync' ) );
		add_action( 'zinn_seo_disconnected', static fn() => delete_option( self::OPTION ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
		$fs = Kit::fs();
		if ( is_object( $fs ) && method_exists( $fs, 'add_action' ) ) {
			$fs->add_action( 'after_license_change', array( self::class, 'sync' ) );
		}
	}

	/**
	 * The licence ids the vendor SDK holds for this install, or null when there is no licence.
	 *
	 * @param object|null $fs The SDK instance.
	 * @return array{freemius_install_id: string, freemius_license_id: string}|null
	 */
	public static function ids( ?object $fs ): ?array {
		if ( null === $fs ) {
			return null;
		}
		$site    = method_exists( $fs, 'get_site' ) ? $fs->get_site() : null;
		$licence = method_exists( $fs, '_get_license' ) ? $fs->_get_license() : null;
		$install = is_object( $site ) && isset( $site->id ) ? (string) $site->id : '';
		$licid   = is_object( $licence ) && isset( $licence->id ) ? (string) $licence->id : '';
		if ( ! ctype_digit( $install ) || ! ctype_digit( $licid ) ) {
			return null;
		}

		return array(
			'freemius_install_id' => $install,
			'freemius_license_id' => $licid,
		);
	}

	/**
	 * Report the licence to Zinn® and keep the answer. With no licence the kept answer goes:
	 * Zinn® stops the allowance by itself when no report arrives for a day.
	 *
	 * @return array<string, mixed> The view {@see view()} returns.
	 */
	public static function sync(): array {
		$ids = self::ids( Kit::fs() );
		if ( null === $ids || ! Connection::connected() ) {
			delete_option( self::OPTION );
			return self::view();
		}
		$result = Connection::call( 'POST', '/v1/seo-connection/pro-licence', $ids );
		if ( $result['ok'] ) {
			update_option( self::OPTION, self::clean( (array) $result['body'] ), false );
		}

		return self::view();
	}

	/**
	 * Keep only what the screen shows, typed.
	 *
	 * @param array<string, mixed> $body The API's answer.
	 * @return array<string, mixed>
	 */
	public static function clean( array $body ): array {
		return array(
			'verified'         => ! empty( $body['verified'] ),
			'reason'           => sanitize_key( (string) ( $body['reason'] ?? '' ) ),
			'plan'             => sanitize_key( (string) ( $body['plan'] ?? '' ) ),
			'trial'            => ! empty( $body['trial'] ),
			'weekly_allowance' => max( 0, (int) ( $body['weekly_allowance'] ?? 0 ) ),
			'used'             => max( 0, (int) ( $body['used'] ?? 0 ) ),
			'remaining'        => max( 0, (int) ( $body['remaining'] ?? 0 ) ),
			'week_start'       => sanitize_text_field( (string) ( $body['week_start'] ?? '' ) ),
		);
	}

	/**
	 * What the rank screen shows: the kept answer, plus the refusal in words.
	 *
	 * @return array<string, mixed>
	 */
	public static function view(): array {
		$kept = get_option( self::OPTION );
		if ( ! is_array( $kept ) ) {
			return array(
				'weekly_allowance' => 0,
				'remaining'        => 0,
				'trial'            => false,
				'reason'           => '',
				'message'          => '',
			);
		}
		$view            = self::clean( $kept );
		$view['message'] = self::reason_text( $view['reason'], $view['trial'] );

		return $view;
	}

	/**
	 * Why a licence gives no included checks, in words.
	 *
	 * @param string $reason The API's code.
	 * @param bool   $trial  The licence is a trial.
	 * @return string
	 */
	public static function reason_text( string $reason, bool $trial ): string {
		if ( '' === $reason ) {
			return $trial ? __( 'A trial does not include weekly rank checks: they start when the plan is paid. Until then each check is paid from credit.', 'zinn-seo' ) : '';
		}
		switch ( $reason ) {
			case 'licence_other_site':
				return __( 'This licence belongs to another site, so this site has no included rank checks. Each check is paid from credit.', 'zinn-seo' );
			case 'licence_expired':
			case 'licence_cancelled':
				return __( 'The Pro licence has ended, so the included weekly rank checks have stopped. Renew it to get them back; until then each check is paid from credit.', 'zinn-seo' );
			case 'vendor_error':
			case 'vendor_unreachable':
			case 'no_credentials':
				return __( 'Zinn® could not check the licence just now and will try again within a day. Rank checks keep working; any not covered are paid from credit.', 'zinn-seo' );
			default:
				return __( 'Zinn® could not confirm a Pro licence for this site, so it has no included rank checks. Each check is paid from credit.', 'zinn-seo' );
		}
	}
}

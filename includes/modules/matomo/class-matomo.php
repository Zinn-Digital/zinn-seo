<?php
/**
 * Matomo ecommerce events for WooCommerce and Easy Digital Downloads (zs-786, rival SEOPress 10.5).
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnSEO\Matomo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ⚖️ The owner's "Fast, no frontend load ... and no blaot" ruling keeps tracking scripts out of
 * Zinn SEO (catalogue 17, "Excluded"): we never ADD a Matomo tracker. This module only tells the
 * site's OWN Matomo tag (the Matomo plugin, Matomo Tag Manager or a pasted snippet) what a shop
 * page is about, the same way the 404 monitor tells the site's own GA4 tag about a missing page
 * (zs-093). It is OFF on every site, and while it is off this file is never read (zs-715). On:
 *
 *  - a product page (WooCommerce product, EDD download) or a product category: one small inline
 *    script FIRST in the head, `setEcommerceView`, so the site's own `trackPageView` that follows
 *    carries the product (Matomo reads the view only when it comes before the page view);
 *  - the basket and checkout: the items and `trackEcommerceCartUpdate` with the basket's total;
 *  - the order-received page (WooCommerce) or purchase confirmation (EDD): `clearEcommerceCart`,
 *    every item, then `trackEcommerceOrder` with the order number, total, subtotal, tax, shipping
 *    and discount, ONCE per order (an order is marked as sent, so a reload does not send it again).
 *
 * Nothing is loaded: every call goes into `window._paq`, Matomo's own queue, so with no Matomo on
 * the page nothing is sent anywhere, and the site's Matomo consent settings apply to these calls
 * too. Product and category pages are the same for every visitor, so a full-page cache is safe;
 * the basket, checkout and order pages are never cached by the shop plugins.
 */
final class Matomo {

	/** Order meta that marks an order as already sent to Matomo. */
	public const SENT_META = '_zinn_seo_matomo_sent';

	/** Matomo accepts at most five categories per product. */
	public const MAX_CATEGORIES = 5;

	/**
	 * Front-end hooks.
	 *
	 * @return void
	 */
	public static function boot_front(): void {
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
		add_action( 'wp_footer', array( self::class, 'footer' ), 20 );
	}

	/**
	 * Whether this response is a page a visitor sees (not a feed, an embed, JSON or an AMP page).
	 *
	 * @return bool
	 */
	public static function applies(): bool {
		if ( is_admin() || is_feed() || is_embed() || ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) ) {
			return false;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return false;
		}

		/**
		 * Filters whether Matomo ecommerce events are printed on this page.
		 *
		 * @param bool $applies True on an ordinary front-end page.
		 */
		return (bool) apply_filters( 'zinn_seo_matomo_applies', true );
	}

	/**
	 * In the head, first: the product or category being viewed.
	 *
	 * @return void
	 */
	public static function head(): void {
		if ( ! self::applies() ) {
			return;
		}
		$view = self::view();
		if ( array() === $view ) {
			return;
		}
		self::print_calls( array( $view ) );
	}

	/**
	 * In the footer: the basket, or the order just placed.
	 *
	 * @return void
	 */
	public static function footer(): void {
		if ( ! self::applies() ) {
			return;
		}
		$order = self::woo_order();
		if ( array() === $order ) {
			$order = self::edd_order();
		}
		if ( array() !== $order ) {
			self::print_calls( $order['calls'] );
			call_user_func( $order['mark'] );
			return;
		}
		$cart = self::cart();
		if ( array() !== $cart ) {
			self::print_calls( $cart );
		}
	}

	/**
	 * Print a list of Matomo calls as one inline script that pushes them into `window._paq`.
	 *
	 * @param array<int, array<int, mixed>> $calls Each call: the method name, then its arguments.
	 * @return void
	 */
	public static function print_calls( array $calls ): void {
		if ( array() === $calls ) {
			return;
		}
		wp_print_inline_script_tag(
			'(function(c){var q=window._paq=window._paq||[];for(var i=0;i<c.length;i++){q.push(c[i]);}})(' . wp_json_encode( array_values( $calls ) ) . ');',
			array( 'id' => 'site-matomo-ecommerce' )
		);
	}

	/**
	 * The `setEcommerceView` call for this page, or none.
	 *
	 * @return array<int, mixed>
	 */
	public static function view(): array {
		if ( function_exists( 'is_product' ) && function_exists( 'wc_get_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product instanceof \WC_Product ) {
				return array(
					'setEcommerceView',
					self::sku( (string) $product->get_sku(), $product->get_id() ),
					self::text( $product->get_name() ),
					self::categories( $product->get_id(), 'product_cat' ),
					self::money( $product->get_price() ),
				);
			}
		}
		if ( function_exists( 'is_product_category' ) && is_product_category() ) {
			return self::category_view();
		}
		if ( function_exists( 'edd_get_download_price' ) && is_singular( 'download' ) ) {
			return self::download_view( (int) get_queried_object_id() );
		}
		if ( function_exists( 'edd_get_download_price' ) && is_tax( 'download_category' ) ) {
			return self::category_view();
		}
		return array();
	}

	/**
	 * The `setEcommerceView` call for an Easy Digital Downloads download.
	 *
	 * @param int $id Download ID.
	 * @return array<int, mixed>
	 */
	public static function download_view( int $id ): array {
		return array(
			'setEcommerceView',
			self::sku( function_exists( 'edd_get_download_sku' ) ? (string) edd_get_download_sku( $id ) : '', $id ),
			self::text( get_the_title( $id ) ),
			self::categories( $id, 'download_category' ),
			self::money( self::edd_price( $id ) ),
		);
	}

	/**
	 * A category page: Matomo's category view (no product, the category name).
	 *
	 * @return array<int, mixed>
	 */
	private static function category_view(): array {
		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return array();
		}
		return array( 'setEcommerceView', false, false, self::text( $term->name ) );
	}

	/**
	 * The basket's items and `trackEcommerceCartUpdate`, on the basket or checkout page.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	public static function cart(): array {
		if ( function_exists( 'WC' ) && function_exists( 'is_cart' ) && ( is_cart() || ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) ) ) ) {
			$cart = WC()->cart;
			if ( null === $cart || $cart->is_empty() ) {
				return array();
			}
			$calls = array( array( 'clearEcommerceCart' ) );
			foreach ( $cart->get_cart() as $line ) {
				$product = $line['data'] ?? null;
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				$parent  = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
				$calls[] = array(
					'addEcommerceItem',
					self::sku( (string) $product->get_sku(), $product->get_id() ),
					self::text( $product->get_name() ),
					self::categories( $parent, 'product_cat' ),
					self::money( $product->get_price() ),
					max( 1, (int) ( $line['quantity'] ?? 1 ) ),
				);
			}
			$calls[] = array( 'trackEcommerceCartUpdate', self::money( $cart->get_total( 'edit' ) ) );
			return $calls;
		}
		if ( function_exists( 'edd_is_checkout' ) && function_exists( 'edd_get_cart_contents' ) && edd_is_checkout() ) {
			$items = (array) edd_get_cart_contents();
			if ( array() === $items ) {
				return array();
			}
			$calls = array( array( 'clearEcommerceCart' ) );
			foreach ( $items as $item ) {
				$id      = (int) ( $item['id'] ?? 0 );
				$options = (array) ( $item['options'] ?? array() );
				$price   = function_exists( 'edd_get_cart_item_price' ) ? edd_get_cart_item_price( $id, $options ) : self::edd_price( $id );
				$calls[] = array(
					'addEcommerceItem',
					self::sku( function_exists( 'edd_get_download_sku' ) ? (string) edd_get_download_sku( $id ) : '', $id ),
					self::text( get_the_title( $id ) ),
					self::categories( $id, 'download_category' ),
					self::money( $price ),
					max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				);
			}
			$total   = function_exists( 'edd_get_cart_total' ) ? edd_get_cart_total() : 0;
			$calls[] = array( 'trackEcommerceCartUpdate', self::money( $total ) );
			return $calls;
		}
		return array();
	}

	/**
	 * The WooCommerce order on its order-received page, once.
	 *
	 * @return array{calls?: array<int, array<int, mixed>>, mark?: callable}
	 */
	public static function woo_order(): array {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! function_exists( 'wc_get_order' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return array();
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key in the address IS the proof WooCommerce uses on this page.
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! $order instanceof \WC_Order || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return array();
		}
		if ( $order->get_meta( self::SENT_META ) || $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			return array();
		}
		$calls = array( array( 'clearEcommerceCart' ) );
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$qty     = max( 1, (int) $item->get_quantity() );
			$id      = $product instanceof \WC_Product ? $product->get_id() : (int) $item->get_product_id();
			$parent  = (int) $item->get_product_id();
			$calls[] = array(
				'addEcommerceItem',
				self::sku( $product instanceof \WC_Product ? (string) $product->get_sku() : '', $id ),
				self::text( $item->get_name() ),
				self::categories( $parent, 'product_cat' ),
				self::money( wc_format_decimal( (float) $item->get_subtotal() / $qty, wc_get_price_decimals() ) ),
				$qty,
			);
		}
		$calls[] = array(
			'trackEcommerceOrder',
			(string) $order->get_order_number(),
			self::money( $order->get_total() ),
			self::money( $order->get_subtotal() ),
			self::money( $order->get_total_tax() ),
			self::money( $order->get_shipping_total() ),
			self::money( $order->get_discount_total() ),
		);
		return array(
			'calls' => $calls,
			'mark'  => static function () use ( $order ): void {
				$order->update_meta_data( self::SENT_META, (string) time() );
				$order->save_meta_data();
			},
		);
	}

	/**
	 * The Easy Digital Downloads order on its purchase confirmation page, once (EDD 3 orders).
	 *
	 * @return array{calls?: array<int, array<int, mixed>>, mark?: callable}
	 */
	public static function edd_order(): array {
		if ( ! function_exists( 'edd_is_success_page' ) || ! function_exists( 'edd_get_purchase_session' ) || ! function_exists( 'edd_get_order_by' ) || ! edd_is_success_page() ) {
			return array();
		}
		$session = edd_get_purchase_session();
		$key     = is_array( $session ) ? (string) ( $session['purchase_key'] ?? '' ) : '';
		$order   = '' !== $key ? edd_get_order_by( 'payment_key', $key ) : false;
		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return array();
		}
		$order_id = (int) $order->id;
		if ( function_exists( 'edd_get_order_meta' ) && edd_get_order_meta( $order_id, self::SENT_META, true ) ) {
			return array();
		}
		if ( in_array( (string) ( $order->status ?? '' ), array( 'failed', 'abandoned', 'revoked' ), true ) ) {
			return array();
		}
		$calls = array( array( 'clearEcommerceCart' ) );
		foreach ( (array) ( $order->items ?? array() ) as $item ) {
			$id      = (int) ( $item->product_id ?? 0 );
			$qty     = max( 1, (int) ( $item->quantity ?? 1 ) );
			$calls[] = array(
				'addEcommerceItem',
				self::sku( function_exists( 'edd_get_download_sku' ) ? (string) edd_get_download_sku( $id ) : '', $id ),
				self::text( (string) ( $item->product_name ?? get_the_title( $id ) ) ),
				self::categories( $id, 'download_category' ),
				self::money( (float) ( $item->subtotal ?? 0 ) / $qty ),
				$qty,
			);
		}
		$calls[] = array(
			'trackEcommerceOrder',
			(string) ( $order->order_number ?? '' ) !== '' ? (string) $order->order_number : (string) $order_id,
			self::money( $order->total ?? 0 ),
			self::money( $order->subtotal ?? 0 ),
			self::money( $order->tax ?? 0 ),
			false,
			self::money( $order->discount ?? 0 ),
		);
		return array(
			'calls' => $calls,
			'mark'  => static function () use ( $order_id ): void {
				if ( function_exists( 'edd_update_order_meta' ) ) {
					edd_update_order_meta( $order_id, self::SENT_META, (string) time() );
				}
			},
		);
	}

	/**
	 * A download's price: its own, or the lowest of its variable prices.
	 *
	 * @param int $id Download ID.
	 * @return mixed
	 */
	private static function edd_price( int $id ) {
		if ( function_exists( 'edd_has_variable_prices' ) && function_exists( 'edd_get_lowest_price_option' ) && edd_has_variable_prices( $id ) ) {
			return edd_get_lowest_price_option( $id );
		}
		return edd_get_download_price( $id );
	}

	/**
	 * The product's SKU, or its ID when it has none (Matomo needs one to tell products apart).
	 *
	 * @param string $sku SKU.
	 * @param int    $id  Product ID.
	 * @return string
	 */
	public static function sku( string $sku, int $id ): string {
		$sku = trim( $sku );
		return '' !== $sku ? self::text( $sku ) : (string) $id;
	}

	/**
	 * Up to five category names of a product.
	 *
	 * @param int    $id       Product ID.
	 * @param string $taxonomy Category taxonomy.
	 * @return array<int, string>
	 */
	public static function categories( int $id, string $taxonomy ): array {
		$names = wp_get_post_terms( $id, $taxonomy, array( 'fields' => 'names' ) );
		if ( ! is_array( $names ) ) {
			return array();
		}
		return array_values( array_map( array( self::class, 'text' ), array_slice( $names, 0, self::MAX_CATEGORIES ) ) );
	}

	/**
	 * Plain text for Matomo: no tags, no entities, at most 200 characters.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function text( $value ): string {
		$text = trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200 ) : substr( $text, 0, 200 );
	}

	/**
	 * An amount as a decimal number for Matomo (never negative; a missing price is 0).
	 *
	 * @param mixed $value The amount as the shop plugin gives it.
	 * @return float
	 */
	public static function money( $value ): float {
		$amount = is_numeric( $value ) ? (float) $value : 0.0;
		return max( 0.0, round( $amount, 4 ) );
	}
}

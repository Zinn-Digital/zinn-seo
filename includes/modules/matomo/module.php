<?php
/**
 * Module: Matomo ecommerce events for WooCommerce and Easy Digital Downloads — off until switched on (zs-786).
 *
 * @package ZinnDigital\ZinnSEO
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'id'          => 'matomo',
	'name'        => static fn() => __( 'Matomo ecommerce', 'zinn-seo' ),
	'description' => static fn() => __( 'Tell the Matomo tag already on your site about your shop: products and categories viewed, basket changes and each order with its total, tax, shipping and discount, for WooCommerce and Easy Digital Downloads. Nothing is loaded and no tracker is added: with no Matomo on the page, nothing is sent. Off by default: while it is off, nothing is added to your pages.', 'zinn-seo' ),
	'tier'        => 'free',
	'area'        => 'integrations',
	'default'     => false,
	'features'    => array( 'zs-786' ),
	'files'       => array( 'class-matomo.php' ),
	'contexts'    => array( 'front' ),
	// Product pages carry the product view: switching it empties page caches.
	'page_cache'  => true,
	'boot'        => static function (): void {
		\ZinnDigital\ZinnSEO\Matomo\Matomo::boot_front();
	},
);

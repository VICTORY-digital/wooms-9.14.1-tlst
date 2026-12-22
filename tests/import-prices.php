<?php
/** Disposable local WC shop and real Action Scheduler. Optionally pass the TLST alert adapter. */
$alerts = $argv[1] ?? '';
require __DIR__ . '/catalog-stand.php';

global $wpdb;
$products = WooMS\Products\HOOK_NAME;
$folder = wp_generate_uuid4();
$folder_meta = [ 'type' => 'productfolder', 'href' => WooMS\get_api_url( 'entity/productfolder/' . $folder ) ];
$prices = static fn( $regular, $sale ) => [
	[ 'value' => 5300, 'priceType' => [ 'name' => 'Закупка' ] ],
	[ 'value' => $regular, 'priceType' => [ 'name' => 'Опт' ] ],
	[ 'value' => $sale, 'priceType' => [ 'name' => 'Распродажа' ] ],
];
$product_row = static function ( $name, $variants, $prices ) use ( $folder_meta ) {
	$uuid = wp_generate_uuid4();
	return [
		'id' => $uuid, 'name' => $name, 'archived' => false, 'updated' => '2026-01-01', 'variantsCount' => $variants,
		'meta' => wooms_fixture_meta( 'product', $uuid ),
		'productFolder' => [ 'meta' => $folder_meta ], 'salePrices' => $prices,
	];
};
$rows = [
	'productfolder' => [ [ 'id' => $folder, 'name' => 'Folder', 'archived' => false, 'updated' => '2026-01-01', 'meta' => $folder_meta ] ],
	'currency' => [ [ 'id' => wp_generate_uuid4(), 'isoCode' => 'RUB', 'rate' => 1 ] ],
	'product' => [], 'variant' => [],
];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$rows ) {
	$entity = basename( rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) );
	if ( ! isset( $rows[ $entity ] ) || 'GET' !== $args['method'] ) {
		return new WP_Error( 'unexpected_fixture_request' );
	}
	return [
		'headers' => [], 'response' => [ 'code' => 200 ],
		'body' => wp_json_encode( wooms_fixture_page( $url, $rows[ $entity ] ) ),
	];
}, PHP_INT_MAX, 3 );

$lookup = static fn( $id ) => $wpdb->get_row( $wpdb->prepare(
	"SELECT min_price, max_price FROM $wpdb->wc_product_meta_lookup WHERE product_id = %d", $id
) );
$run = static function () use ( $products, $hook, $pending, $execute ) {
	as_schedule_single_action( time(), $products, [], 'WooMS' );
	$ok = true;
	foreach ( [ $products, $hook ] as $walker ) {
		for ( $i = 0; $i < 8 && ( $jobs = $pending( $walker ) ); ++$i ) {
			$ok = 'complete' === $execute( $jobs[0] ) && $ok;
		}
	}
	WC_Post_Data::do_deferred_product_sync();
	return $ok && ! $pending( $products ) && ! $pending( $hook )
		&& WooMS\ProductVariable::is_current_run( get_option( 'wooms_variations_completed' ) );
};

$wpdb->query( 'START TRANSACTION' );
try {
	WooMS\set_config( 'wooms_attributes_sync_enabled', 1 );
	update_option( 'wooms_price_id', 'Опт' );
	update_option( 'wooms_price_sale_name', 'Распродажа' );
	update_option( 'woomss_variations_sync_enabled', 1 );
	$sale = $product_row( 'Discount', 0, $prices( 9900, 7500 ) );
	$zero = $product_row( 'Kept price', 0, $prices( 0, 0 ) );
	$parent = $product_row( 'Variable', 1, $prices( 9900, 0 ) );
	$rows['product'] = [ $sale, $parent ];
	$existing = new WC_Product_Simple();
	$existing->set_props( [ 'name' => $zero['name'], 'regular_price' => '71' ] );
	$existing->update_meta_data( 'wooms_id', $zero['id'] );
	$existing->save();
	$child_uuid = wp_generate_uuid4();
	$rows['variant'][] = [ 'salePrices' => $prices( 9900, 7500 ) ] + $variant_row( $child_uuid, $parent['id'] );

	for ( $pass = 1; $pass <= 2; ++$pass ) {
		$expected_sale = $pass === 1 ? '75' : '';
		$expected_price = $pass === 1 ? 75.0 : 99.0;
		$check( $run(), "price import $pass completes Products and variations" );
		foreach ( [ 'product' => $sale['id'], 'variant' => $child_uuid ] as $entity => $uuid ) {
			$id = WooMS\Helper::get_product_id_by_uuid( $uuid );
			$item = $id ? wc_get_product( $id ) : false;
			$indexed = $id ? $lookup( $id ) : null;
			$check( $item && '99' === $item->get_regular_price() && $expected_sale === $item->get_sale_price()
				&& $expected_price === (float) $item->get_price() && $item->is_purchasable()
				&& $indexed && $expected_price === (float) $indexed->min_price && $expected_price === (float) $indexed->max_price,
				"B1 $entity sale and lookup on import $pass" );
		}
		$check( ! $issues && ! $deliveries, "B1 sale import $pass has no incident" );
		$rows['product'][0]['salePrices'] = $prices( 9900, 0 );
		$rows['variant'][0]['salePrices'] = $prices( 9900, 0 );
	}

	$new = $product_row( 'New item with zero price', 0, $prices( 0, 0 ) );
	$rows['product'][] = $zero;
	$rows['product'][] = $new;
	$rows['variant'][0]['salePrices'] = $prices( 0, 0 );
	for ( $pass = 1; $pass <= 2; ++$pass ) {
		$check( $run(), "B2 zero regular-price import $pass completes" );
		foreach ( [ $zero['id'] => '71', $child_uuid => '99' ] as $uuid => $expected ) {
			$id = WooMS\Helper::get_product_id_by_uuid( $uuid );
			$item = $id ? wc_get_product( $id ) : false;
			$check( $item && $expected === $item->get_regular_price() && $expected === $item->get_price()
				&& (float) $expected === (float) ( $lookup( $id )->min_price ?? 0 ), "B2 preserves price $expected on import $pass" );
		}
		$id = WooMS\Helper::get_product_id_by_uuid( $new['id'] );
		$item = $id ? wc_get_product( $id ) : false;
		$check( $item && '' === $item->get_regular_price() && '' === $item->get_price() && ! $item->is_purchasable()
			&& [] === get_post_meta( $id, '_price' ), "B2 new item cannot be purchased on import $pass" );
		$check( $signal( 'api_product_zero_price' ) && 3 === $issues[0]['context']['count'], "B2 exactly one signal through zero-price import $pass" );
	}
	$rows['product'][2]['salePrices'] = $rows['product'][3]['salePrices'] = $rows['variant'][0]['salePrices'] = $prices( 8300, 0 );
	$check( $run(), 'B2 filled prices complete the recovery import' );
	foreach ( [ $zero['id'], $new['id'], $child_uuid ] as $uuid ) {
		$id = WooMS\Helper::get_product_id_by_uuid( $uuid );
		$item = $id ? wc_get_product( $id ) : false;
		$check( $item && '83' === $item->get_price() && $item->is_purchasable(), 'B2 filled price restores the item' );
	}
	$check( $signal(), 'B2 recovery emits no extra notice' );
	$rows['product'][0]['salePrices'] = $prices( 0, 6200 );
	$rows['variant'][0]['salePrices'] = $prices( 0, 6200 );
	$reset();
	$check( $run() && $signal( 'api_product_zero_price' ), 'B2 changed set after recovery reports once' );
	foreach ( [ $sale['id'], $child_uuid ] as $uuid ) {
		$item = wc_get_product( WooMS\Helper::get_product_id_by_uuid( $uuid ) );
		$check( '62' === $item->get_price() && $item->get_regular_price() > 62, 'B1 positive sale uses preserved regular' );
	}
	$rows['product'][0]['salePrices'] = $rows['variant'][0]['salePrices'] = [ $prices( 0, 0 )[2] ];
	$reset();
	$check( $run() && ! $issues, 'B1 missing regular with zero sale finishes quietly' );
	foreach ( [ $sale['id'], $child_uuid ] as $uuid ) {
		$item = wc_get_product( WooMS\Helper::get_product_id_by_uuid( $uuid ) );
		$check( '' === $item->get_sale_price() && $item->get_regular_price() === $item->get_price(), 'B1 zero sale cleared without regular field' );
	}
	$point = [ 'salePrices' => $prices( 0, 0 ) ] + $sale;
	for ( $i = 0; $i < 2; ++$i ) do_action( 'wooms_product_data_item', $point );
	$check( $signal( 'api_product_zero_price' ), 'B2 one notice for repeated point import' );
	$reset();
	$rows['variant'][0]['salePrices'] = $prices( 0, 0 );
	$single = 'wooms_product_single_update_schedule';
	$ok = true;
	for ( $i = 0; $i < 4; ++$i ) {
		$job = as_schedule_single_action( time(), $single, [ WooMS\Helper::get_product_id_by_uuid( $parent['id'] ) ], 'WooMS' );
		$ok = 'complete' === $execute( $job ) && $ok;
	}
	$item = wc_get_product( WooMS\Helper::get_product_id_by_uuid( $child_uuid ) );
	$check( $ok && '83' === $item->get_price() && $signal( 'api_product_zero_price' ), 'B2 point variations keep price and report once' );

} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

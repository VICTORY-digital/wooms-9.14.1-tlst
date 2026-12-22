<?php
/** Disposable local WC shop. Change the provider's list between AS actions. */
use WooMS\Products;
use WooMS\ProductVariable;

$alerts = $argv[1] ?? '';
require __DIR__ . '/catalog-stand.php';
global $wpdb;
$products = Products\HOOK_NAME;
$folder = wp_generate_uuid4();
$rows = [
	'productfolder' => [ [ 'id' => $folder, 'name' => 'Folder', 'archived' => false, 'updated' => '2026-01-01' ] ],
	'currency' => [ [ 'id' => wp_generate_uuid4(), 'isoCode' => 'RUB', 'rate' => 1 ] ],
];
add_filter( 'wooms_variant_iteration_size', static fn() => 1 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$rows, &$change, &$calls ) {
	$entity = basename( wp_parse_url( $url, PHP_URL_PATH ) );
	$calls[] = $entity;
	if ( ! isset( $rows[ $entity ] ) ) return new WP_Error( 'unexpected_request' );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$offset = (int) ( $query['offset'] ?? 0 );
	$items = $rows[ $entity ];
	if ( $entity === $change && ! $offset ) array_pop( $items );
	if ( 'shrink' === $change && 'variant' === $entity && $offset >= 2 ) $items = array_slice( $items, 0, 1 );
	if ( 'shift' === $change && 'variant' === $entity && $offset ) array_unshift( $items, $items[0] );
	return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( wooms_fixture_page( $url, $items ) ) ];
}, PHP_INT_MAX, 3 );

function scheduleDeleteTrashProductsAfterMain() { ++$GLOBALS['main_cleanup']; }
function scheduleDeleteTrashProductsAfterVariations() { ++$GLOBALS['variant_cleanup']; }
add_action( 'wooms_main_walker_finish', 'scheduleDeleteTrashProductsAfterMain' );
add_action( 'wooms_wakler_variations_finish', 'scheduleDeleteTrashProductsAfterVariations' );

$wpdb->query( 'START TRANSACTION' );
try {
	WooMS\set_config( 'wooms_attributes_sync_enabled', 1 );
	update_option( 'wooms_batch_size', 1 );
	update_option( 'woomss_variations_sync_enabled', 1 );
	WooMS\set_config( 'walker_cron_enabled', 0 );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Fixture' );
	$parent->update_meta_data( 'wooms_id', $parent_uuid = wp_generate_uuid4() );
	$parent_id = $parent->save();
	$stale = $new_variant( $parent_id, wp_generate_uuid4(), 'old' )->save();
	for ( $i = 0; $i < 3; ++$i ) {
		$id = wp_generate_uuid4();
		$simple = new WC_Product_Simple();
		$simple->set_name( "Item $i" );
		$simple->update_meta_data( 'wooms_id', $id );
		$ids['product'][] = $simple->save();
		$rows['product'][] = [
			'id' => $id, 'name' => "Item $i", 'updated' => '2026-01-01', 'variantsCount' => 0,
			'meta' => wooms_fixture_meta( 'product', $id ),
			'productFolder' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/productfolder/' . $folder ) ] ],
			'salePrices' => [ [ 'value' => 9900, 'priceType' => [ 'name' => 'test' ] ] ],
		];
		$ids['variant'][] = $new_variant( $parent_id, $uuid = wp_generate_uuid4(), 'old' )->save();
		$rows['variant'][] = $variant_row( $uuid, $parent_uuid );
	}
	foreach ( [ 'product', 'variant', 'shift', 'shrink', 'stable' ] as $change ) {
		foreach ( array_merge( ...array_values( $ids ) ) as $id ) {
			$item = wc_get_product( $id );
			$item->set_regular_price( '10' );
			$item->save();
		}
		$reset();
		$main_cleanup = $variant_cleanup = 0;
		$ok = true;
		$jobs = [];
		as_schedule_single_action( time(), $products, [], 'WooMS' );
		foreach ( [ $products, $hook ] as $walker ) {
			for ( $i = 0; $i < 8 && ( $next = $pending( $walker ) ); ++$i ) {
				$jobs[ $walker ] = $next[0];
				$ok = 'complete' === $execute( $next[0] ) && $ok;
			}
		}
		$prices = static fn( $group ) => array_map( static fn( $id ) => wc_get_product( $id )->get_regular_price(), $ids[ $group ] );
		$check( $ok && isset( $jobs[ $hook ] ) && [ '99', '99', '99' ] === $prices( 'product' )
			&& ( 'shrink' === $change ? [ '99', '99', '10' ] : [ '99', '99', '99' ] ) === $prices( 'variant' ), "M1 $change processes all returned rows" );
		$check( ( 'product' === $change ? 0 : 1 ) === $main_cleanup
			&& ( 'stable' === $change ? 1 : 0 ) === $variant_cleanup, "M1 $change cleanup follows completeness" );
		if ( 'stable' === $change ) {
			$check( ProductVariable::is_current_run( get_option( 'wooms_variations_completed' ) ) && ! $issues, 'M1 stable next run restores eligibility' );
			continue;
		}
		$calls = [];
		$execute( as_schedule_single_action( time(), $hider, [], 'WooMS' ) );
		$check( ! get_option( 'wooms_variations_completed' ) && ! $calls && ! $issues && ! $deliveries
			&& 7 === wc_get_product( $stale )->get_stock_quantity(), "M1 $change no hiding or alert" );
		foreach ( $jobs as $job ) $wpdb->update( $wpdb->actionscheduler_actions, [ 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 1900 ) ], [ 'action_id' => $job ] );
		do_action( 'wooms_monitoring' );
		$check( ! $pending( $products ) && ! $pending( $hook ) && ! $issues, "M1 $change watchdog leaves finished run alone" );
	}
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

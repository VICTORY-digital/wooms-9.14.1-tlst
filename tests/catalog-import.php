<?php
/** Disposable, empty, network-isolated local WP with HPOS, TLST A and real Action Scheduler. */
use WooMS\{ProductSingleSync, ProductVariable, Products, VariationsHider};
use Automattic\WooCommerce\Utilities\OrderUtil;

if ( PHP_SAPI !== 'cli' || getenv( 'WOOMS_DISPOSABLE' ) !== '1' ) exit( 1 );
require __DIR__ . '/catalog-stand.php';
if ( ! DISABLE_WP_CRON || ! OrderUtil::custom_orders_table_usage_is_enabled()
	|| ! defined( 'TLST_WOOMS_DELETE_PRODUCTS_HOOK' ) || defined( 'TLST_WOOMS_CLEANUP_DELETE' ) ) {
	throw new RuntimeException( 'Requires local HPOS with TLST preview and WP-Cron disabled.' );
}

global $wpdb;
WooMS\set_config( 'wooms_attributes_sync_enabled', 1 );
WooMS\set_config( 'walker_cron_enabled', 0 );
update_option( 'wooms_batch_size', 20 );
update_option( 'woomss_variations_sync_enabled', 1 );
update_option( 'woomss_stock_sync_enabled', 1 );
update_option( 'wooms_product_hiding_disable', 1 );
delete_option( 'wooms_price_id' );
update_option( 'wooms_price_sale_name', 'Sale' );

$folder = wp_generate_uuid4();
$folder_meta = wooms_fixture_meta( 'productfolder', $folder );
$currency = [ 'id' => wp_generate_uuid4(), 'isoCode' => 'RUB', 'rate' => 1 ];
$currency['meta'] = wooms_fixture_meta( 'currency', $currency['id'] );
$price_type = wp_generate_uuid4();
$price = [
	'value' => 9900.0, 'currency' => [ 'meta' => $currency['meta'] ],
	'priceType' => [
		'id' => $price_type, 'name' => 'Test',
		'meta' => [ 'href' => WooMS\get_api_url( 'context/companysettings/pricetype/' . $price_type ) ],
	],
];
$common = [ 'archived' => false, 'updated' => '2026-01-01 10:00:00.000', 'salePrices' => [ $price ] ];
$rows = [
	'currency' => [ $currency ], 'images' => [],
	'productfolder' => [ [ 'id' => $folder, 'meta' => $folder_meta, 'name' => 'Folder' ] + $common ],
	'product' => [], 'variant' => [],
];
$exact = in_array( '--exact', $argv, true );
$parents = $stock = [];
for ( $i = 0; $i < 72; ++$i ) {
	$id = wp_generate_uuid4();
	$count = $i < ( $exact ? 66 : 67 ) ? 3 : 2;
	$rows['product'][] = [
		'id' => $id, 'name' => "Product $i", 'variantsCount' => $count, 'meta' => wooms_fixture_meta( 'product', $id ),
		'productFolder' => [ 'meta' => $folder_meta ],
	] + $common;
	for ( $j = 0; $j < $count; ++$j ) {
		$child = wp_generate_uuid4();
		$parents[ $child ] = $id;
		$rows['variant'][] = [
			'id' => $child, 'name' => "Variant $i $j", 'meta' => wooms_fixture_meta( 'variant', $child ),
			'product' => [ 'meta' => wooms_fixture_meta( 'product', $id ) ],
			'characteristics' => [ [ 'name' => 'Size', 'value' => (string) ( 40 + $j ) ] ],
		] + $common;
	}
}
foreach ( array_merge( $rows['product'], $rows['variant'] ) as $row ) {
	$stock[ $row['id'] ] = $row + [ 'stock' => 5.0, 'quantity' => 5.0, 'reserve' => 0, 'inTransit' => 0 ];
}
// The linked child is still available in WC, but no longer appears in any catalog page.
$removed = null;
$missing_requests = 0;
if ( in_array( '--missing', $argv, true ) ) {
	$local = new WC_Product_Variable();
	$local->set_name( 'Existing variable' );
	$local->update_meta_data( 'wooms_id', $rows['product'][0]['id'] );
	$removed = wp_generate_uuid4();
	$removed_id = $new_variant( $local->save(), $removed, 'old' )->save();
	$check( wc_get_product( $removed_id )->is_in_stock(), 'missing child initially in stock' );
}

function check_fixture_query( $href, $expected ) {
	parse_str( wp_parse_url( $href, PHP_URL_QUERY ) ?? '', $query );
	$keys = array_keys( $query );
	sort( $keys );
	sort( $expected );
	if ( $keys !== $expected ) throw new RuntimeException( 'Unexpected query keys' );
}

$observed = json_decode( file_get_contents( __DIR__ . '/data/catalog-r11.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( $exact ) {
	$observed['variant']['size'] = 210;
	$observed['variant']['pages'][6] = [ 180, 30, true, true ];
	$observed['variant']['pages'][7] = [ 210, 0, true, false ];
	array_pop( $observed['variant']['pages'] );
}
$total = $observed['variant']['size'];
$pages = $unknown = $errors = [];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $rows, $stock, $observed, $exact, &$pages, &$unknown, $removed, &$missing_requests ) {
	if ( $removed && 'GET' === $args['method'] && WooMS\get_api_url( "entity/variant/$removed" ) === $url ) {
		++$missing_requests;
		[ $code, $body, $headers ] = wooms_fixture_not_found( 'variant', $removed );
		return [ 'headers' => $headers, 'response' => [ 'code' => $code ], 'body' => wp_json_encode( $body ) ];
	}
	$entity = basename( wp_parse_url( $url, PHP_URL_PATH ) );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	if ( 'assortment' === $entity ) {
		preg_match_all( '/(?:^|;)id=([0-9a-f-]+)/', $query['filter'], $matches );
		$items = array_values( array_intersect_key( $stock, array_flip( $matches[1] ) ) );
	} elseif ( isset( $rows[ $entity ] ) ) {
		$items = $rows[ $entity ];
	} else {
		$unknown[] = $entity;
		return new WP_Error( 'unexpected_request' );
	}
	$page = wooms_fixture_page( $url, $items );
	// Synthetic boundary case. The API may still advertise a next link on the last full page.
	if ( $exact && 'variant' === $entity && 180 === $page['meta']['offset'] ) {
		$page['meta']['nextHref'] = add_query_arg( 'offset', 210, $url );
	}
	if ( isset( $observed[ $entity ] ) ) {
		$meta = $page['meta'];
		$pages[ $entity ][] = [ $meta['offset'], count( $page['rows'] ), isset( $meta['previousHref'] ), isset( $meta['nextHref'] ) ];
		$form = $observed[ $entity ];
		if ( $meta['size'] !== $form['size'] || $meta['limit'] !== $form['limit'] ) {
			throw new RuntimeException( 'Unexpected catalog boundaries' );
		}
		check_fixture_query( $meta['href'], $form['pageQuery'] );
		foreach ( $page['rows'] as $row ) {
			check_fixture_query( $row['meta']['href'], $form['rowQuery'] );
			if ( 'product' === $entity ) {
				check_fixture_query( $row['productFolder']['meta']['href'], $form['folderQuery'] );
			} else {
				check_fixture_query( $row['product']['meta']['href'], $form['parentQuery'] );
			}
			foreach ( $form['fields'] as $field => $type ) {
				if ( gettype( $row[ $field ] ?? null ) !== $type ) throw new RuntimeException( "Unexpected $field type" );
			}
		}
	}
	return [ 'headers' => [], 'response' => [ 'code' => 200 ],
		'body' => wp_json_encode( $page, JSON_PRESERVE_ZERO_FRACTION ) ];
}, PHP_INT_MAX, 3 );
add_action( 'action_scheduler_failed_execution', static function ( $id, $error ) use ( &$errors ) {
	$errors[ $id ] = $error->getMessage();
}, 10, 2 );

$runner = ActionScheduler_QueueRunner::instance();
as_schedule_single_action( time(), Products\HOOK_NAME, [], 'WooMS' );
$as = $wpdb->actionscheduler_actions;
$queue = " WHERE status='pending' AND claim_id=0 AND (hook LIKE 'wooms_%' OR hook='tlst_wooms_delete_old_products_batch')
	AND hook NOT IN ('wooms_monitoring','wooms_check_orders_for_update_to_moysklad')";
for ( $round = 0; $round < 80; ++$round ) {
	VariationsHider::add_schedule_hook();
	if ( ! $wpdb->get_var( "SELECT COUNT(*) FROM $as $queue" ) ) break;
	// Only advance the scheduled time of catalog tasks. The runner owns claims and completion.
	$wpdb->query( "UPDATE $as SET scheduled_date_gmt=UTC_TIMESTAMP()-INTERVAL 1 SECOND $queue" );
	$runner->run( 'catalog integration test' );
	if ( $errors ) break;
}
WC_Post_Data::do_deferred_product_sync();
$check( $round < 80 && ! $errors && ! $unknown && ! $issues, 'queue drained without errors or unknown HTTP' );
$check( $observed['product']['pages'] === ( $pages['product'] ?? [] ), '72 products including the empty end page' );
$check( $observed['variant']['pages'] === ( $pages['variant'] ?? [] ), "$total variants including the empty end page" );
$run = get_option( 'wooms_variations_completed' );
$check( Products\get_state( 'finish' ) && ProductVariable::is_current_run( $run ), 'current session complete' );
$completed = static fn( $name ) => as_get_scheduled_actions( [ 'hook' => $name, 'status' => 'complete', 'per_page' => -1 ] );
$cleanup = array_values( $completed( TLST_WOOMS_DELETE_PRODUCTS_HOOK ) );
$check( count( $cleanup ) === 1 && false === ( $cleanup[0]->get_args()[0]['apply'] ?? null ), 'one TLST preview' );
$check( count( $completed( $hider ) ) === 1, 'one completed hider' );
$links = $wpdb->get_results( "SELECT p.ID,p.post_parent,m.meta_value uuid FROM $wpdb->posts p JOIN $wpdb->postmeta m
	ON p.ID=m.post_id AND m.meta_key='wooms_id' WHERE p.post_status='publish' AND p.post_type IN ('product','product_variation')", OBJECT_K );
if ( $removed ) {
	$child = wc_get_product( $removed_id );
	$check( 1 === $missing_requests && $child && ! $child->is_in_stock() && 0 === $child->get_stock_quantity()
		&& 'outofstock' === $child->get_stock_status(), 'one direct GET with 404/1021 hides the missing child' );
	unset( $links[ $removed_id ] );
}
$check( count( $links ) === 72 + $total && count( array_unique( wp_list_pluck( $links, 'uuid' ) ) ) === 72 + $total, 'unique catalog links' );
$matched = 0;
foreach ( $links as $link ) {
	if ( ! isset( $parents[ $link->uuid ] ) ) continue;
	$child = wc_get_product( $link->ID );
	if ( $parents[ $link->uuid ] === ( $links[ $link->post_parent ]->uuid ?? null )
		&& $child->is_purchasable() && 99.0 === (float) $child->get_price() && 5 === $child->get_stock_quantity()
		&& $run['session_id'] === $child->get_meta( 'wooms_session_id' ) ) ++$matched;
}
$check( $total === $matched, 'all parents, prices, stocks and session marks' );
// The same product is not expanded on the assortment row, even with expand on the request.
$first = $rows['product'][0]['id'];
$point_url = WooMS\request_url( ProductSingleSync::product_url( $first ) );
$single = wooms_fixture_page( $point_url, [ $stock[ $first ] + [ 'attributes' => [] ] ] );
check_fixture_query( $single['meta']['href'], $observed['single_product']['pageQuery'] );
$point = ProductSingleSync::product_row( $single, $first );
check_fixture_query( $point['meta']['href'], $observed['single_product']['rowQuery'] );
$check( $single['meta']['limit'] === $observed['single_product']['limit']
	&& false === WooMS\CatalogPages::validate_row( 'product', $point ), 'single product assortment' );
$query = [ 'limit' => 20, 'offset' => 0 ];
$point_url = WooMS\request_url( ProductSingleSync::variants_url( $first, $query ) );
$variants = wooms_fixture_page( $point_url, array_slice( $rows['variant'], 0, 3 ) );
check_fixture_query( $variants['meta']['href'], $observed['single_variants']['pageQuery'] );
$check( $observed['single_variants']['size'] === count( WooMS\CatalogPages::accept(
	'variant', $first, $query, $variants, $failure, $point_url, false, 'single'
) ), 'single variation page matches its parent' );

if ( $failures ) echo wp_json_encode( [ $errors, array_column( $issues, 'code' ), array_map( 'count', $pages ), $matched ] ), PHP_EOL;
exit( $failures ? 1 : 0 );

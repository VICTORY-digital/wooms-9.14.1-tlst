<?php
/**
 * Run on an empty local WP install with WooCommerce, WooMS and real Action Scheduler.
 * Pass the root of an unmodified TLST 031cc3f archive as the first argument.
 */
use WooMS\ProductGrouped;
use WooMS\ProductVariable;

$theme_root_fixture = $argv[1] ?? '';
if ( ! $theme_root_fixture || ! is_file( $theme_root_fixture . '/funcs/moy-sklad-fixes.php' ) ) {
	throw new RuntimeException( 'Pass an unmodified TLST theme archive.' );
}
$alerts = $theme_root_fixture . '/funcs/wooms-alerts.php';
require __DIR__ . '/catalog-stand.php';
require $theme_root_fixture . '/funcs/wooFunctions.php';
require $theme_root_fixture . '/funcs/wooProducts.php';
require $theme_root_fixture . '/funcs/moy-sklad-fixes.php';

$catalog = $rows = [];
$cleanup_calls = 0;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$rows, &$catalog, &$cleanup_calls ) {
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$limit = (int) ( $query['limit'] ?? 0 );
	$path = wp_parse_url( $url, PHP_URL_PATH );
	if ( str_ends_with( $path, '/entity/variant' ) && 30 === $limit ) {
		$items = $rows;
	} elseif ( 100 === $limit && isset( $catalog[ basename( $path ) ] ) ) {
		++$cleanup_calls;
		$items = $catalog[ basename( $path ) ];
	} else {
		return new WP_Error( 'unexpected_request' );
	}
	$body = wooms_fixture_page( $url, $items );
	return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $body ) ];
}, PHP_INT_MAX, 3 );

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	update_option( 'wooms_products_bundle_enable', 1 );
	$session = '20261221040506';
	WooMS\Products\set_state( [ 'session_id' => $session ] );

	$color_id = wc_create_attribute( [ 'name' => 'Color', 'slug' => 'color' ] );
	if ( is_wp_error( $color_id ) ) {
		throw new RuntimeException( 'Cannot create color test attribute.' );
	}
	register_taxonomy( 'pa_color', [ 'product' ] );
	$folder = wp_generate_uuid4();
	$gender = wp_insert_term( 'Test men', 'product_cat' );
	update_term_meta( $gender['term_id'], 'wooms_id', TLST_GENDER_CATEGORY_PREFIX . 'male-' . $folder );

	$parents = [];
	$catalog = [ 'product' => [], 'variant' => [] ];
	foreach ( [ 'black', 'white' ] as $color ) {
		$term = wp_insert_term( ucfirst( $color ), 'pa_color' );
		$color_attribute = new WC_Product_Attribute();
		$color_attribute->set_id( $color_id );
		$color_attribute->set_name( 'pa_color' );
		$color_attribute->set_options( [ $term['term_id'] ] );
		$color_attribute->set_variation( true );
		$gender_attribute = new WC_Product_Attribute();
		$gender_attribute->set_name( 'Пол' );
		$gender_attribute->set_options( [ 'Мужской' ] );

		$uuid = wp_generate_uuid4();
		$product = new WC_Product_Variable();
		$product->set_name( 'Test model ' . $color );
		$product->set_attributes( [ $color_attribute, $gender_attribute ] );
		$product->update_meta_data( 'wooms_id', $uuid );
		$product->update_meta_data( 'wooms_session_id', $session );
		$product->update_meta_data( 'wooms_data_api', wp_json_encode( [
			'id' => $uuid,
			'productFolder' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/productfolder/' . $folder ) ] ],
		] ) );
		$id = $product->save();
		$parents[ $color ] = $id;
		$catalog['product'][] = [ 'id' => $uuid, 'meta' => [ 'type' => 'product' ] ];

		$variant_uuid = wp_generate_uuid4();
		$variation = $new_variant( $id, $variant_uuid, $session );
		$variation->set_attributes( [ 'pa_color' => $color ] );
		$variation->set_sale_price( '8' );
		$variation->save();
		$catalog['variant'][] = $variant_row( $variant_uuid, $uuid );
		update_post_meta( $id, '_discount_percentage', -1 );
	}
	WC_Post_Data::do_deferred_product_sync();

	set_transient( 'wooms_variations_image_sync_finish_timestamp', time(), HOUR_IN_SECONDS );
	ProductGrouped::set_state( 'count', 17 );
	ProductGrouped::set_state( 'end_timestamp', time() );
	$rows = [ $catalog['variant'][1] ];
	$rows[0]['product']['meta']['href'] = WooMS\get_api_url( 'entity/product/' . wp_generate_uuid4() );
	ProductVariable::reset_after_main_walker_finish();
	$first = $execute( $pending( $hook )[0] ?? 0 );
	$last = $execute( $pending( $hook )[0] ?? 0 );

	$check( 'complete' === $first && 'failed' === $last && ! get_option( 'wooms_variations_completed' )
		&& $signal( 'api_variations_incomplete' ), 'row failure is reported once, first page complete and terminal page failed' );
	$check( ! $pending( TLST_WOOMS_DELETE_PRODUCTS_HOOK ) && 0 === $cleanup_calls, 'row failure cannot start TLST cleanup' );
	$linked = array_values( $parents );
	sort( $linked );
	foreach ( $parents as $id ) {
		$actual = tlst_product_color_ids( $id );
		sort( $actual );
		$check( $linked === $actual, '031cc3f recalculates link-product' );
		$check( 20.0 === (float) get_post_meta( $id, '_discount_percentage', true ), '031cc3f recalculates discounts' );
		$check( has_term( (int) $gender['term_id'], 'product_cat', $id ), '031cc3f assigns gender category' );
	}
	$check( false === get_transient( 'wooms_variations_image_sync_finish_timestamp' ), 'variation images restart' );
	$check( 0 === ProductGrouped::get_state()['count'] && $pending( ProductGrouped::$walker_hook_name ), 'bundles restart' );

	$issues = $deliveries = [];
	$rows = [];
	ProductVariable::reset_after_main_walker_finish();
	$job = $pending( $hook )[0] ?? 0;
	$late_failure = static function ( $action_id ) use ( $job ) {
		if ( (int) $action_id === (int) $job ) {
			throw new RuntimeException( 'Late failure after the final import callback' );
		}
	};
	add_action( 'action_scheduler_completed_action', $late_failure, PHP_INT_MAX );
	try {
		$status = $execute( $job );
	} finally {
		remove_action( 'action_scheduler_completed_action', $late_failure, PHP_INT_MAX );
	}
	$check( 'failed' === $status && ! get_option( 'wooms_variations_completed' )
		&& ! $pending( TLST_WOOMS_DELETE_PRODUCTS_HOOK ) && $signal( 'api_variations_incomplete' ),
		'late failure revokes completion and cleanup' );
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

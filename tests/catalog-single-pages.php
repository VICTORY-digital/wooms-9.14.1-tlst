<?php
/** Two marked products must both leave the single-update queue, including the final empty page. */
use WooMS\ProductSingleSync;

require __DIR__ . '/catalog-stand.php';
global $wpdb;
$single = 'wooms_product_single_update_schedule';
$short = in_array( '--limit-three', $argv, true );
$parents = $children = $pages = $visited = $previous = [];
$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	as_unschedule_all_actions( $single );
	delete_transient( ProductSingleSync::$state_key );
	delete_transient( 'wooms_single_failed' );
	for ( $i = 0; $i < 2; ++$i ) {
		$id = wp_generate_uuid4();
		$product = new WC_Product_Variable();
		$product->set_name( "Single $i" );
		$product->update_meta_data( 'wooms_id', $id );
		$product->update_meta_data( 'wooms_need_update_variations', 1 );
		$parents[ $id ] = $product->save();
		for ( $j = 0; $j < 3; ++$j ) {
			$uuid = wp_generate_uuid4();
			$children[ $id ][] = $new_variant( $parents[ $id ], $uuid, 'old' )->save();
			$pages[ $id ][] = $variant_row( $uuid, $id );
		}
	}
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $pages, $short, &$visited, &$previous ) {
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		preg_match( '/(?:^|;)productid=([a-f0-9-]+)/', $query['filter'] ?? '', $match );
		$id = $match[1] ?? '';
		if ( ! isset( $pages[ $id ] ) ) return new WP_Error( 'unexpected_request' );
		$page = wooms_fixture_page( $url, $pages[ $id ] );
		$visited[ $id ][] = [ $page['meta']['offset'], $page['meta']['limit'] ];
		if ( isset( $page['meta']['previousHref'] ) ) {
			if ( $short ) {
				$page['meta']['previousHref'] = add_query_arg( 'limit', 3, $page['meta']['previousHref'] );
			}
			parse_str( wp_parse_url( $page['meta']['previousHref'], PHP_URL_QUERY ), $link );
			$previous[ $id ] = [ $link['offset'], $link['limit'] ];
		}
		return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $page ) ];
	}, PHP_INT_MAX, 3 );

	for ( $i = 0; $i < 4; ++$i ) {
		ProductSingleSync::add_schedule_hook();
		$job = $pending( $single )[0] ?? 0;
		if ( ! $job || 'complete' !== $execute( $job ) ) break;
	}
	foreach ( $parents as $id => $parent ) {
		$check( [ [ 0, 20 ], [ 3, 20 ] ] === ( $visited[ $id ] ?? null )
			&& [ '0', $short ? '3' : '17' ] === ( $previous[ $id ] ?? null ), 'short final page has a shorter previous link' );
		$prices = array_map( static fn( $child ) => (float) wc_get_product( $child )->get_price(), $children[ $id ] );
		$check( [ 99.0, 99.0, 99.0 ] === $prices && ! metadata_exists( 'post', $parent, 'wooms_need_update_variations' ),
			'prices updated and single marker cleared' );
	}
	$check( ! $issues && ! get_transient( 'wooms_single_failed' ) && ! $pending( $single ), 'no signal or paused single import' );
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

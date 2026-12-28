<?php
/** Verify variation image metadata requests through the scheduled import. */
use WooMS\Products;
use WooMS\ProductVariable;

require __DIR__ . '/catalog-stand.php';
global $wpdb;

$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	Products\set_state( [ 'session_id' => '20261228101300' ] );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Fixture parent' );
	$parent->update_meta_data( 'wooms_id', $parent_uuid = wp_generate_uuid4() );
	$parent->save();

	$attachment = wp_insert_attachment( [ 'post_title' => 'Existing photo', 'post_mime_type' => 'image/jpeg' ] );
	$download = WooMS\get_api_url( 'download/fixture' );
	$queued = wp_json_encode( [ 'filename' => 'old.jpg', 'meta' => [ 'downloadHref' => WooMS\get_api_url( 'download/old-fixture' ) ] ] );
	update_post_meta( $attachment, 'wooms_url', $download );

	$rows = $ids = $by_url = [];
	$cases = [ 'empty', 'positive', 'matching', 'missing', 'string_zero', 'invalid', 'expanded', 'offset', 'other_url' ];
	foreach ( $cases as $case ) {
		$uuid = wp_generate_uuid4();
		$path = "entity/variant/$uuid/images";
		$url = WooMS\get_api_url( 'other_url' === $case ? "$path?limit=1" : $path );
		$meta = [ 'href' => $url, 'type' => 'image', 'size' => 0, 'offset' => 0, 'limit' => 1000 ];
		$row = $variant_row( $uuid, $parent_uuid );
		if ( in_array( $case, [ 'positive', 'matching' ], true ) ) $meta['size'] = 1;
		if ( 'missing' === $case ) unset( $meta['size'] );
		if ( 'string_zero' === $case ) $meta['size'] = '0';
		if ( 'invalid' === $case ) $meta['size'] = false;
		if ( 'offset' === $case ) $meta['offset'] = 1;
		$row['images']['meta'] = $meta;
		if ( 'expanded' === $case ) $row['images']['rows'] = [ [ 'filename' => 'embedded.jpg' ] ];
		$by_url[ $url ] = $case;
		$rows[] = $row;

		$variation = $new_variant( $parent->get_id(), $uuid, 'old' );
		if ( in_array( $case, [ 'empty', 'matching' ], true ) ) $variation->set_image_id( $attachment );
		if ( 'empty' === $case ) $variation->update_meta_data( 'wooms_miniature', $queued );
		$ids[ $case ] = $variation->save();
	}

	$responses = [];
	$image_gets = [];
	$new_download = '';
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $by_url, &$rows, $download, &$new_download, &$image_gets, &$responses ) {
		if ( isset( $by_url[ $url ] ) ) {
			$case = $by_url[ $url ];
			$image_gets[] = $case;
			$items = in_array( $case, [ 'empty', 'matching' ], true ) ? [] : [
				[ 'filename' => 'fixture.jpg', 'meta' => [ 'downloadHref' => $download ] ],
			];
			if ( 'matching' === $case ) {
				$items[] = [ 'filename' => 'existing.jpg', 'meta' => [ 'downloadHref' => $download ] ];
			}
			if ( 'empty' === $case && $new_download ) {
				$items[] = [ 'filename' => 'next.jpg', 'meta' => [ 'downloadHref' => $new_download ] ];
			}
			$data = $responses[ $case ] = [ 'meta' => [ 'type' => 'image', 'size' => count( $items ) ], 'rows' => $items ];
		} elseif ( 'variant' === basename( wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			$data = wooms_fixture_page( $url, $rows );
		} else {
			return new WP_Error( 'unexpected_request' );
		}
		return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $data ) ];
	}, PHP_INT_MAX, 3 );

	$run = static function () use ( $hook, $pending, $execute, $check ) {
		ProductVariable::reset_after_main_walker_finish();
		for ( $i = 0; $i < 2; ++$i ) {
			$check( 'complete' === $execute( $pending( $hook )[0] ?? 0 ), 'scheduled page completed' );
		}
		$check( ! $pending( $hook ) && get_option( 'wooms_variations_completed' ), 'catalog completed once' );
	};

	$run();
	$check( array_slice( $cases, 1 ) === $image_gets, 'only confirmed empty image collection avoids GET' );
	$empty = wc_get_product( $ids['empty'] );
	$check( $attachment === $empty->get_image_id() && $queued === $empty->get_meta( 'wooms_miniature' ),
		'empty collection preserves old attachment and pending image metadata' );
	$matching = wc_get_product( $ids['matching'] );
	$check( '' === $matching->get_meta( 'wooms_miniature' ) && $attachment === $matching->get_image_id(),
		'matching existing thumbnail is not requeued' );
	foreach ( array_diff( $cases, [ 'empty', 'matching' ] ) as $case ) {
		$meta = json_decode( wc_get_product( $ids[ $case ] )->get_meta( 'wooms_miniature' ), true );
		$check( $download === ( $meta['meta']['downloadHref'] ?? null ), "image task populated for $case" );
	}

	$new_download = WooMS\get_api_url( 'download/next-fixture' );
	$rows[0]['images']['meta']['size'] = 1;
	$image_gets = [];
	$run();
	$updated = wc_get_product( $ids['empty'] );
	$meta = json_decode( $updated->get_meta( 'wooms_miniature' ), true );
	$check( $cases === $image_gets && $new_download === ( $meta['meta']['downloadHref'] ?? null )
		&& $attachment === $updated->get_image_id(), 'next import queues newly published photo and keeps current attachment until download' );
	$new_download = '';
	$rows[0]['images']['meta']['size'] = 0;

	$received = [];
	$observer = static function ( $variation, $row, $parent_id, $image ) use ( &$received ) {
		$received[] = $image;
		return $variation;
	};
	add_filter( 'wooms_variation_save', $observer, 25, 4 );
	$image_gets = $responses = [];
	$run();
	remove_filter( 'wooms_variation_save', $observer, 25 );
	$check( $cases === $image_gets && array_values( $responses ) === $received, 'four-argument filter gets unmodified API responses' );

	// A callback early in the save filter may register a later listener during the same invocation.
	$install_observer = static function ( $value ) use ( $observer ) {
		add_filter( 'wooms_variation_save', $observer, 25, 4 );
		return $value;
	};
	add_filter( 'wooms_variation_save', $install_observer, 5, 1 );
	$image_gets = $responses = $received = [];
	$run();
	remove_filter( 'wooms_variation_save', $install_observer, 5 );
	remove_filter( 'wooms_variation_save', $observer, 25 );
	$check( $cases === $image_gets && array_values( $responses ) === $received, 'dynamically installed observer gets the API response from the first row' );

	// A nested price hook can register a listener after the metadata request decision.
	add_filter( 'wooms_product_price', $install_observer, 5, 1 );
	$image_gets = $responses = $received = [];
	$run();
	remove_filter( 'wooms_product_price', $install_observer, 5 );
	remove_filter( 'wooms_variation_save', $observer, 25 );
	$check( array_slice( $cases, 1 ) === $image_gets
		&& array_merge( [ $rows[0]['images'] + [ 'rows' => [] ] ], array_values( $responses ) ) === $received,
		'nested observer receives the empty collection from the page, then the original GET responses' );
	$check( ! $issues, 'no import incidents' );
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

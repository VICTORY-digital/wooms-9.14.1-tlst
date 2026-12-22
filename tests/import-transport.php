<?php
/** Disposable local WC shop and real Action Scheduler, optional TLST notification adapter. */
use WooMS\Products;
use WooMS\ProductVariable;

$alerts = $argv[1] ?? '';
require __DIR__ . '/catalog-stand.php';
global $wpdb;
$products = Products\HOOK_NAME;
$store = ActionScheduler::store();
$folder = wp_generate_uuid4();
$rows = [ 'productfolder' => [ [ 'id' => $folder, 'name' => 'Folder', 'archived' => false, 'updated' => '2026-01-01' ] ],
	'currency' => [ [ 'id' => wp_generate_uuid4(), 'isoCode' => 'RUB', 'rate' => 1 ] ] ];
$age = static function ( $job, $seconds ) use ( $wpdb ) {
	$wpdb->update( $wpdb->actionscheduler_actions, [ 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ], [ 'action_id' => $job ] );
};
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$rows, &$error, &$offsets, &$retry_after ) {
	$type = basename( wp_parse_url( $url, PHP_URL_PATH ) );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$offset = (int) ( $query['offset'] ?? 0 );
	$result = [ 'headers' => [], 'response' => [ 'code' => 200 ] ];
	if ( in_array( $type, [ 'variant', 'product' ], true ) ) {
		$offsets[] = $offset;
		if ( 'timeout' === $error ) return new WP_Error( 'http_request_failed', 'Timeout' );
		if ( 'invalid' === $error ) return $result + [ 'body' => '{"meta":{"size":0},"rows":false}' ];
		if ( $error ) {
			$result['response']['code'] = $error;
			$result['headers'] = is_array( $retry_after ) ? $retry_after : [ 'retry-after' => $retry_after ?? '15' ];
			return $result + [ 'body' => '{"errors":[{"code":5000}]}' ];
		}
	}
	$data = $rows[ $type ] ?? [];
	return $result + [ 'body' => wp_json_encode( wooms_fixture_page( $url, $data ) ) ];
}, PHP_INT_MAX, 3 );

$wpdb->query( 'START TRANSACTION' );
try {
	WooMS\set_config( 'wooms_attributes_sync_enabled', 1 );
	update_option( 'wooms_batch_size', 1 );
	update_option( 'woomss_variations_sync_enabled', 1 );
	WooMS\set_config( 'walker_cron_timer', 3 );
	foreach ( [ 0, 1 ] as $i ) {
		$id = wp_generate_uuid4();
		$product = new WC_Product_Simple();
		$product->set_name( "Price $i" );
		$product->set_regular_price( '10' );
		$product->update_meta_data( 'wooms_id', $id );
		$ids[] = $product->save();
		$rows['product'][] = [
			'id' => $id, 'name' => "Price $i", 'updated' => '2026-01-01', 'variantsCount' => 0,
			'meta' => wooms_fixture_meta( 'product', $id ),
			'productFolder' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/productfolder/' . $folder ) ] ],
			'salePrices' => [ [ 'value' => 9900, 'priceType' => [ 'name' => 'test' ] ] ],
		];
	}
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Test' );
	$parent->update_meta_data( 'wooms_id', $parent_uuid = wp_generate_uuid4() );
	$child = $new_variant( $parent->save(), $uuid = wp_generate_uuid4(), 'old' )->save();
	$rows['variant'] = [ $variant_row( $uuid, $parent_uuid ) ];

	foreach ( [
		[ $products, 0, 503, true ], [ $products, 1, 503, true ], [ $hook, 0, 503, true ],
		[ $products, 0, 'timeout', false ], [ $products, 1, 503, false ], [ $hook, 0, 429, false ],
	] as [ $target, $offset, $failure, $enabled ] ) {
		$variant = $target === $hook;
		$case = "$target offset $offset $failure cron " . (int) $enabled;
		as_unschedule_all_actions( $products );
		ProductVariable::set_wait();
		WooMS\set_config( 'walker_cron_enabled', (int) $enabled );
		Products\set_state( [ 'session_id' => wp_generate_uuid4(), 'end_timestamp' => time() - 14400 ] );
		$item = wc_get_product( $variant ? $child : $ids[ $offset ] );
		$item->set_regular_price( '10' );
		$item->save();
		$reset();
		$error = null;
		$offsets = [];
		if ( $variant ) {
			ProductVariable::reset_after_main_walker_finish();
		} elseif ( $enabled ) {
			do_action( 'wooms_monitoring' );
		} else {
			as_schedule_single_action( time(), $products, [], 'WooMS' );
		}
		if ( $offset ) $execute( $pending( $target )[0] ?? 0 );
		$job = $pending( $target )[0] ?? 0;
		$error = $failure;
		$status = $execute( $job );
		$error = null;
		$run = $variant ? get_option( 'wooms_variations_run_id' ) : Products\get_session_id();
		$check( 'failed' === $status && $signal() && (int) get_option( 'wooms_rejected_' . $target ) !== (int) $job, "$case transient" );
		$age( $job, 60 );
		do_action( 'wooms_monitoring' );
		$jobs = $pending( $target );
		$retry = $jobs[0] ?? 0;
		$args = $retry ? $store->fetch_action( $retry )->get_args()[0] ?? [] : [];
		$check( 1 === count( $jobs ) && $store->get_date( $retry )->getTimestamp() <= time() + 1
			&& $offset === ( $args['query_arg']['offset'] ?? 0 ) && $run === ( $args['run']['run_id'] ?? $args['session_id'] ?? null ),
			"$case same page due at one minute" );
		for ( $i = 0; $i < 4 && $pending( $target ); ++$i ) $execute( $pending( $target )[0] );
		$check( 99.0 === (float) wc_get_product( $item->get_id() )->get_regular_price() && $signal()
			&& $offsets === ( $offset ? [ 0, 1, 1, 2 ] : ( $variant ? [ 0, 0, 1 ] : [ 0, 0, 1, 2 ] ) )
			&& ( $variant ? $run === ( get_option( 'wooms_variations_completed' )['run_id'] ?? null ) : Products\get_state( 'finish' ) ),
			"$case updates price once recovered" );
	}
	foreach ( [ $products, $hook ] as $target ) {
		as_unschedule_all_actions( $products );
		ProductVariable::set_wait();
		Products\set_state( [ 'session_id' => wp_generate_uuid4() ] );
		$reset();
		$error = 503;
		$offsets = [];
		if ( $target === $products ) {
			as_schedule_single_action( time(), $products, [], 'WooMS' );
		} else {
			ProductVariable::reset_after_main_walker_finish();
		}
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$job = $pending( $target )[0] ?? 0;
			if ( ! $job ) break;
			$execute( $job );
			$age( $job, 200 );
			do_action( 'wooms_monitoring' );
		}
		do_action( 'wooms_monitoring' );
		$check( [ 0, 0, 0 ] === $offsets && ! $pending( $target ) && ! ProductVariable::is_current_run( get_option( 'wooms_variations_completed' ) )
			&& [ 'api_request_failed', 'api_import_incomplete' ] === array_column( $issues, 'code' ),
			"$target permanent 503 reports the original error and final exhaustion only" );
	}

	$reset();
	$error = 429;
	$retry_after = '300';
	ProductVariable::reset_after_main_walker_finish();
	$job = $pending( $hook )[0];
	$execute( $job );
	$age( $job, 60 );
	do_action( 'wooms_monitoring' );
	$retry = $pending( $hook )[0] ?? 0;
	$check( $retry && $store->get_date( $retry )->getTimestamp() >= time() + 238 && $signal(), 'honour long Retry-After' );
	ProductVariable::set_wait();
	$reset();
	$error = 'invalid';
	$job = as_schedule_single_action( time(), $products, [], 'WooMS' );
	$execute( $job );
	$age( $job, 1900 );
	do_action( 'wooms_monitoring' );
	$check( $signal() && ! $pending( $products ) && (int) get_option( 'wooms_rejected_' . $products ) === (int) $job,
		'200 with invalid rows remains a data rejection' );
	foreach ( [ '-1', 'invalid', '120.5', '1e6' ] as $bad ) {
		$response = [ 'response' => [ 'code' => 429 ], 'headers' => [ 'retry-after' => $bad ] ];
		$check( 0 === WooMS\MoySkladApiRequest::page_retry_after( $response ), "R8-1 invalid hint $bad uses normal backoff" );
	}

	foreach ( [
		'HTTP date within window' => [ 'retry-after', gmdate( 'D, d M Y H:i:s', time() + 180 ) . ' GMT', 180 ],
		'HTTP date outside window' => [ 'retry-after', gmdate( 'D, d M Y H:i:s', time() + 600 ) . ' GMT', null ],
		'fractional Lognex milliseconds' => [ 'x-lognex-reset', '150000.5', 151 ],
		'fractional delay over limit' => [ 'x-lognex-retry-after', '300000.1', null ],
	] as $case => [ $header, $value, $expected ] ) {
		$response = [ 'response' => [ 'code' => 429 ], 'headers' => [ $header => $value ] ];
		$delay = WooMS\MoySkladApiRequest::page_retry_after( $response );
		$check( $expected === $delay || ( 180 === $expected && 179 === $delay ), "m1 $case" );
	}

	foreach ( [ '-1', 'invalid' ] as $retry_after ) {
		$reset();
		$error = 429;
		ProductVariable::reset_after_main_walker_finish();
		$job = $pending( $hook )[0];
		$execute( $job );
		$last = $store->get_date( $job )->getTimestamp();
		do_action( 'wooms_monitoring' );
		$retry = $pending( $hook )[0] ?? 0;
		$check( $retry && $last + 60 === $store->get_date( $retry )->getTimestamp() && $signal(),
			"R8-1 $retry_after schedules the regular one-minute retry" );
		ProductVariable::set_wait();
	}

	WooMS\set_config( 'walker_cron_enabled', 1 );
	foreach ( [ $products, $hook ] as $target ) {
		foreach ( [
			'Unix ms' => [ 'retry-after' => '15', 'x-lognex-reset' => (string) ( ( time() + 15 ) * 1000 ) ],
			'one year' => [ 'retry-after' => '31536000' ],
		] as $case => $headers ) {
			as_unschedule_all_actions( $products );
			ProductVariable::set_wait();
			Products\set_state( [ 'session_id' => wp_generate_uuid4(), 'end_timestamp' => time() - 14400 ] );
			$item = wc_get_product( $target === $products ? $ids[1] : $child );
			$item->set_regular_price( '10' );
			$item->save();
			$reset();
			$error = null;
			if ( $target === $products ) {
				do_action( 'wooms_monitoring' );
				$execute( $pending( $products )[0] ?? 0 );
			} else {
				ProductVariable::reset_after_main_walker_finish();
			}
			$job = $pending( $target )[0] ?? 0;
			$error = 429;
			$retry_after = $headers;
			$status = $execute( $job );
			$error = null;
			$age( $job, 60 );
			do_action( 'wooms_monitoring' );
			$check( 'failed' === $status && ! $pending( $products ) && ! $pending( $hook ) && $signal( 'api_import_incomplete' ),
				"R8-1 $target $case releases queue with one final" );
			$age( $job, 11000 );
			do_action( 'wooms_monitoring' );
			$start = $pending( $products )[0] ?? 0;
			$fresh = $start && ! $store->fetch_action( $start )->get_args() && $store->get_date( $start )->getTimestamp() <= time();
			if ( $fresh ) {
				foreach ( [ $products, $hook ] as $walker ) {
					for ( $i = 0; $i < 4 && $pending( $walker ); ++$i ) $execute( $pending( $walker )[0] );
				}
			}
			$check( $fresh && 99.0 === (float) wc_get_product( $item->get_id() )->get_regular_price()
				&& ProductVariable::is_current_run( get_option( 'wooms_variations_completed' ) ) && $signal( 'api_import_incomplete' ),
				"R8-1 $target $case next scheduled import restores price" );
		}
	}

} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

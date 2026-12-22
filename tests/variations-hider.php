<?php
/**
 * Run on a disposable local WP installation with WooMS and WooCommerce:
 * php wp-content/plugins/wooms-tlst/tests/variations-hider.php
 */
use WooMS\ProductVariable;
use WooMS\VariationsHider;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once __DIR__ . '/data/catalog-r11.php';

function check_hider( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

function run_hider_action( $hook, $id = null, $expected = 'complete' ) {
	$id = $id ?? as_schedule_single_action( time(), $hook, [], 'WooMS' );
	check_hider( $id > 0, "Missing action: $hook" );
	ActionScheduler_QueueRunner::instance()->process_action( $id, 'variations-hider-test' );
	check_hider( ActionScheduler::store()->get_status( $id ) === $expected, "Failed action: $hook #$id" );
}

function next_variation_action() {
	$ids = as_get_scheduled_actions( [
		'hook' => ProductVariable::$walker_hook_name,
		'status' => 'pending',
		'per_page' => 1,
	], 'ids' );
	return $ids[0] ?? 0;
}

check_hider( 'local' === wp_get_environment_type() && ! wp_using_ext_object_cache(), 'Requires isolated local WP' );
check_hider( ! get_posts( [ 'post_type' => 'product_variation', 'post_status' => 'any', 'numberposts' => 1 ] ), 'Requires empty variation catalog' );
check_hider( ! next_variation_action() && ! as_has_scheduled_action( WooMS\Products\HOOK_NAME ), 'Requires idle import queue' );

add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$response ) {
	if ( preg_match( '~/variant/[0-9a-f-]+$~D', $url ) ) {
		[ $code, $body, $headers ] = wooms_fixture_not_found( 'variant', basename( $url ) );
		return [ 'headers' => $headers, 'response' => [ 'code' => $code ], 'body' => wp_json_encode( $body ) ];
	}
	return $response ?? new WP_Error( 'unexpected_request' );
}, PHP_INT_MAX, 3 );
add_filter( 'wp_redirect', static function () {
	throw new LogicException( 'test redirect' ); // Stop before Products::stop_manually exits PHP.
} );
$issues = [];
add_action( 'wooms_integration_issue', static function ( $issue ) use ( &$issues ) {
	$issues[] = $issue;
} );
$saves = [];
add_action( 'woocommerce_before_product_object_save', static function ( $product ) use ( &$saves ) {
	if ( $product->is_type( 'variation' ) ) {
		$saves[] = $product->get_id();
	}
} );
$batch = static function ( $body, $status = 200, $id = null, $expected = 'complete' ) use ( &$response ) {
	$response = [ 'headers' => [], 'response' => [ 'code' => $status ], 'body' => wp_json_encode( $body ) ];
	if ( null === $id ) {
		ProductVariable::reset_after_main_walker_finish();
		$id = next_variation_action();
	}
	run_hider_action( ProductVariable::$walker_hook_name, $id, $expected );
};
$hide = static function ( $expected = [], $action_id = null ) use ( &$saves ) {
	$saves = [];
	$version = WC_Cache_Helper::get_transient_version( 'product' );
	$flushes = did_action( 'woocommerce_delete_product_transients' );
	run_hider_action( 'wooms_cron_variations_hiding', $action_id );
	for ( $i = 0; $i < 16; ++$i ) {
		$pending = as_get_scheduled_actions( [ 'hook' => 'wooms_cron_variations_hiding', 'status' => 'pending' ], 'ids' );
		if ( ! $pending ) {
			break;
		}
		run_hider_action( 'wooms_cron_variations_hiding', $pending[0] );
	}
	sort( $saves );
	sort( $expected );
	check_hider( $saves === $expected, 'Unexpected variation saves: ' . count( $saves ) . ', expected ' . count( $expected ) );
	if ( ! $expected ) {
		check_hider( $version === WC_Cache_Helper::get_transient_version( 'product' ), 'Cache version changed' );
		check_hider( $flushes === did_action( 'woocommerce_delete_product_transients' ), 'Transients flushed' );
	}
};

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	delete_transient( 'wooms_variations_hiding_pause' );
	$session = '20261221040506';
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Test' );
	$parent_uuid = wp_generate_uuid4();
	$parent->update_meta_data( 'wooms_id', $parent_uuid );
	$parent->save();
	$ids = [];
	for ( $i = 0; $i < 213; $i++ ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $parent->get_id() );
		$v->set_regular_price( '10' );
		$v->set_manage_stock( 0 === $i % 2 );
		$v->set_stock_quantity( 7 );
		$v->update_meta_data( 'wooms_id', $uuids[ $i ] = wp_generate_uuid4() );
		$v->update_meta_data( 'wooms_session_id', $i ? $session : 'old' );
		$ids[] = $v->save();
	}
	$row = [
		'meta' => [ 'type' => 'variant', 'href' => WooMS\get_api_url( 'entity/variant/' . $uuids[212] ) ], 'id' => $uuids[212], 'name' => 'Test',
		'product' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/product/' . $parent_uuid ) ] ], 'characteristics' => [],
		'salePrices' => [ [ 'value' => 1000, 'priceType' => [ 'name' => 'test' ] ] ],
	];
	$end = [ 'rows' => [], 'meta' => [ 'size' => 0 ] ];
	$last = [ 'rows' => [], 'meta' => [ 'size' => 1 ] ];
	WooMS\Products\set_state( [] );
	$hide();
	echo "PASS no session\n";
	WooMS\Products\set_state( [ 'session_id' => $session ] );
	$hide();
	VariationsHider::add_schedule_hook();
	check_hider( ! as_has_scheduled_action( 'wooms_cron_variations_hiding' ), 'Scheduled without completion' );
	$batch( $end, 200, as_schedule_single_action( time(), ProductVariable::$walker_hook_name, [], 'WooMS' ) );
	$hide();
	$batch( $end );
	WooMS\Products\set_state( 'session_id', 'other' );
	$hide();
	WooMS\Products\set_state( [ 'session_id' => $session ] );
	echo "PASS legacy job and session mismatch\n";

	$batch( [ 'rows' => [ $row ], 'meta' => [ 'size' => 1 ] ] );
	$next = next_variation_action();
	check_hider( $next > 0, 'No continuation' );
	$args = ActionScheduler::store()->fetch_action( $next )->get_args();
	ActionScheduler::store()->cancel_action( $next );
	$hide();
	echo "PASS interrupted restart in same session\n";

	foreach ( [ 'woomss_tool_actions_wooms_import_variations_manual_stop', 'woomss_tool_actions_wooms_products_stop_import' ] as $hook ) {
		$batch( $end );
		try {
			do_action( $hook );
		} catch ( LogicException $e ) {
			check_hider( 'test redirect' === $e->getMessage(), $e->getMessage() );
		}
		$hide();
		if ( next_variation_action() ) {
			$batch( $end, 200, next_variation_action() );
			$hide();
		}
		WooMS\Products\set_state( [ 'session_id' => $session ] );
		$batch( $end, 200, as_schedule_single_action( time(), ProductVariable::$walker_hook_name, $args, 'WooMS' ) );
		$hide();
		echo "PASS $hook + late continuation\n";
	}
	foreach ( [ [ $end, 500 ], [ [ 'rows' => false ], 200 ], [ $end + [ 'errors' => [ [ 'code' => 1 ] ] ], 200 ] ] as [ $body, $status ] ) {
		$batch( $end );
		$finishes = did_action( 'wooms_wakler_variations_finish' );
		$batch( $body, $status, null, 'failed' );
		check_hider( did_action( 'wooms_wakler_variations_finish' ) === $finishes, 'Invalid response triggered finish' );
		$hide();
	}
	$orphan = $row;
	$orphan['product']['meta']['href'] = WooMS\get_api_url( 'entity/product/' . wp_generate_uuid4() );
	$batch( [ 'rows' => [ $orphan ], 'meta' => [ 'size' => 1 ] ] );
	$batch( $last, 200, next_variation_action(), 'failed' );
	$hide();

	$finishes = did_action( 'wooms_wakler_variations_finish' );
	$batch( [ 'rows' => [ $row ], 'meta' => [ 'size' => 2 ] ] );
	$before = count( $issues );
	$batch( $last, 200, next_variation_action() );
	check_hider( did_action( 'wooms_wakler_variations_finish' ) === $finishes + 1 && count( $issues ) === $before, 'Changed size must finish quietly' );
	check_hider( ! get_option( 'wooms_variations_completed' ), 'Incomplete import marked as completed' );
	$hide();
	echo "PASS shrinking list finishes without hiding\n";

	$fail = static function () { throw new RuntimeException( 'test row error' ); };
	add_filter( 'wooms_variation_save', $fail );
	$batch( [ 'rows' => [ $row ], 'meta' => [ 'size' => 1 ] ] );
	remove_filter( 'wooms_variation_save', $fail );
	$batch( $last, 200, next_variation_action(), 'failed' );
	$hide();
	echo "PASS HTTP, invalid rows, API and row errors\n";

	ProductVariable::reset_after_main_walker_finish();
	$first = next_variation_action();
	$first_args = ActionScheduler::store()->fetch_action( $first )->get_args();
	ProductVariable::set_wait();
	$batch( $end, 200, as_schedule_single_action( time(), ProductVariable::$walker_hook_name, $first_args, 'WooMS' ) );
	$hide();
	echo "PASS stopped first action\n";

	update_post_meta( $ids[0], 'wooms_session_id', $session );
	set_transient( 'wooms_variations_hiding_pause', 1, HOUR_IN_SECONDS );
	$batch( [ 'rows' => [ $row ], 'meta' => [ 'size' => 1 ] ] );
	$batch( $last, 200, next_variation_action() );
	check_hider( ! get_transient( 'wooms_variations_hiding_pause' ), 'Pause not cleared' );
	VariationsHider::add_schedule_hook();
	VariationsHider::add_schedule_hook();
	$scheduled = as_get_scheduled_actions( [ 'hook' => 'wooms_cron_variations_hiding', 'status' => 'pending' ], 'ids' );
	check_hider( 1 === count( $scheduled ), 'Expected one scheduled hider' );
	$hide( [], $scheduled[0] );
	VariationsHider::add_schedule_hook();
	check_hider( ! as_has_scheduled_action( 'wooms_cron_variations_hiding' ), 'Scheduled during pause' );
	check_hider( get_transient( 'wooms_variations_hiding_pause' ), 'Missing pause' );
	echo "PASS successful multi-page finish, 0 stale, no saves or cache flushes\n";
	foreach ( [ 1, 21, 41, 42, 43 ] as $count ) {
		$stale = array_slice( $ids, 0, $count );
		foreach ( $stale as $i => $id ) {
			$v = wc_get_product( $id );
			$v->update_meta_data( 'wooms_session_id', 'old' );
			$v->set_stock_quantity( 7 );
			$v->set_stock_status( 'instock' );
			$v->save();
		}
		$hide(); // still paused
		delete_transient( 'wooms_variations_hiding_pause' );
		$issues = [];
		$hide( $count > 42 ? [] : $stale );
		if ( $count > 42 ) {
			check_hider( count( $issues ) === 1 && 'api_variations_hiding_threshold' === $issues[0]['code']
				&& 'error' === $issues[0]['level'] && 'wooms-integration' === $issues[0]['log_source'], 'Missing threshold incident' );
		} else {
			foreach ( $stale as $i => $id ) {
				$v = wc_get_product( $id );
				check_hider( 'outofstock' === $v->get_stock_status() && ( $i % 2 || 0 === $v->get_stock_quantity() ), "Still available: $id" );
			}
			delete_transient( 'wooms_variations_hiding_pause' );
			$hide();
		}
		check_hider( get_transient( 'wooms_variations_hiding_pause' ), 'Missing pause' );
		echo "PASS $count stale\n";
	}
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}

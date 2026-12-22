<?php
/** Disposable local AS. Run in a separate empty shop, without an outer transaction. */
use WooMS\Products;
use WooMS\ProductVariable;

$worker = isset( $argv[1] );
require __DIR__ . '/catalog-stand.php';
global $wpdb;
$products = Products\HOOK_NAME;
$store = ActionScheduler::store();
$watch = static function () { do_action( 'wooms_monitoring' ); };
if ( $worker ) {
	add_filter( 'pre_http_request', static fn() => [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => '{"meta":{"size":0},"rows":[]}' ], PHP_INT_MAX );
	if ( 'monitor' === $argv[1] ) {
		$watch();
		echo count( $issues );
	} else {
		add_action( 'updated_option', static function ( $key ) {
			if ( 'wooms_variations_run_id' === $key ) {
				echo "published\n";
				flush();
				fgets( STDIN );
			}
		} );
		if ( 'manual' === $argv[1] ) ProductVariable::start_manually();
		else $execute( (int) $argv[2] );
	}
	exit;
}
$spawn = static function ( ...$args ) {
	$p = proc_open( [ PHP_BINARY, __FILE__, ...$args ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], STDERR ], $pipes );
	stream_set_timeout( $pipes[1], 12 );
	return [ $p, $pipes ];
};
$age = static function ( $id ) use ( $wpdb ) {
	$wpdb->update( $wpdb->actionscheduler_actions, [ 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 1900 ) ], [ 'action_id' => $id ] );
};
$begin = static function () use ( $products, &$issues ) {
	as_unschedule_all_actions( $products );
	ProductVariable::set_wait();
	$session = wp_generate_uuid4();
	Products\set_state( [ 'session_id' => $session ] );
	$issues = [];
	return [ 'session_id' => $session, 'query_arg' => [ 'offset' => 0, 'limit' => 2 ], 'rows_in_bunch' => 0 ];
};
$failed = static function ( $args ) use ( $products, $store, $age ) {
	$id = as_schedule_single_action( time(), $products, [ $args ], 'WooMS' );
	$store->mark_failure( $id );
	$age( $id );
	return $id;
};
$args = $begin();
$failed( $args );
$watch();
$first = $pending( $products )[0] ?? 0;
if ( $first ) $store->mark_complete( $first );
$args['query_arg']['offset'] = 2;
$failed( $args );
$watch();
$next = $pending( $products );
$retry = $next ? $store->fetch_action( $next[0] )->get_args()[0] : [];
$check( $first && 1 === count( $issues ) && 2 === ( $retry['query_arg']['offset'] ?? null )
	&& 1 === $retry['interruption_attempt'], 'N6 same run resumes another page without a second alert' );

$failed( $begin() );
add_filter( 'pre_as_schedule_single_action', '__return_zero' );
$watch();
remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
$watch();
$check( 1 === count( $issues ) && 1 === count( $pending( $products ) ), 'N6 enqueue refusal leaves a bounded retry' );

$id = $failed( $begin() );
add_filter( 'pre_as_schedule_single_action', '__return_zero' );
do_action( 'action_scheduler_failed_action', $id, 300 );
remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
$watch();
$next = $pending( $products );
$retry = $next ? $store->fetch_action( $next[0] )->get_args()[0] : [];
$check( 1 === count( $issues ) && 2 === ( $retry['interruption_attempt'] ?? null ),
	'N6 timeout and watchdog share the page budget and alert' );

$failed( $begin() );
$attempts = 0;
$deny = static function ( $pre, $time, $hook, $args ) use ( &$attempts ) {
	++$attempts;
	return isset( $args[0]['interruption_attempt'] ) ? 0 : $pre;
};
WooMS\set_config( 'walker_cron_enabled', 1 );
WooMS\set_config( 'walker_cron_timer', 3 );
add_filter( 'pre_as_schedule_single_action', $deny, 10, 4 );
for ( $i = 0; $i < 4; ++$i ) $watch();
remove_filter( 'pre_as_schedule_single_action', $deny );
WooMS\set_config( 'walker_cron_enabled', 0 );
$check( 2 === $attempts && 1 === count( $issues ) && ! $pending( $products ), 'N6 permanent refusal has a two-attempt budget' );

$page = $begin();
for ( $attempt = 0; $attempt <= 2; ++$attempt ) {
	$failed( [ 'interruption_attempt' => $attempt ] + $page );
	$watch();
	foreach ( $pending( $products ) as $retry ) $store->cancel_action( $retry );
}
$watch();
$check( [ 'api_import_interrupted', 'api_import_incomplete' ] === array_column( $issues, 'code' )
	&& ! $pending( $products ), 'watchdog reports final exhaustion after the initial alert' );

foreach ( [ 'first', 'last' ] as $refusal ) {
	$failed( $begin() );
	if ( 'first' === $refusal ) {
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$watch();
		remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
	}
	$watch();
	$job = $pending( $products )[0] ?? 0;
	$early = array_column( $issues, 'code' );
	$check( $job && ! in_array( 'api_import_incomplete', $early, true ), "R8-2 $refusal refusal has no premature final" );
	if ( ! $job ) continue;
	$store->mark_failure( $job );
	$age( $job );
	if ( 'last' === $refusal ) add_filter( 'pre_as_schedule_single_action', '__return_zero' );
	$watch();
	remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
	for ( $i = 0; $i < 5; ++$i ) $watch();
	$final = array_values( array_filter( $issues, static fn( $issue ) => 'api_import_incomplete' === $issue['code'] ) );
	$check( 1 === count( $final ) && (int) $job === $final[0]['context']['action_id'] && ! $pending( $products ),
		"R8-2 $refusal refusal has exactly one final at exhaustion" );
}

// The store can return 0 when another worker has already queued the last retry.
$failed( [ 'interruption_attempt' => 1 ] + $begin() );
$winner = static function ( $pre, $time, $hook, $args, $group ) use ( &$winner ) {
	remove_filter( 'pre_as_schedule_single_action', $winner );
	as_schedule_single_action( $time, $hook, $args, $group, true );
	return $pre;
};
add_filter( 'pre_as_schedule_single_action', $winner, 10, 5 );
$watch();
remove_filter( 'pre_as_schedule_single_action', $winner );
$check( count( $pending( $products ) ) === 1 && ! in_array( 'api_import_incomplete', array_column( $issues, 'code' ), true ),
	'R8-2 concurrent pending retry is not exhaustion' );

$failed( $begin() );
$other = null;
$race = static function ( $result, $time, $name ) use ( $products, $spawn, &$other ) {
	if ( $name === $products ) {
		[ $p, $pipes ] = $spawn( 'monitor' );
		fclose( $pipes[0] );
		$other = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		proc_close( $p );
	}
	return $result;
};
add_filter( 'pre_as_schedule_single_action', $race, 10, 3 );
$watch();
remove_filter( 'pre_as_schedule_single_action', $race );
$check( '0' === $other && [ 'api_import_interrupted' ] === array_column( $issues, 'code' )
	&& 1 === count( $pending( $products ) ), 'N7 competing monitors make one decision' );

add_filter( 'pre_http_request', static fn() => [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => '{"rows":[]}' ], PHP_INT_MAX );
foreach ( [ $products, $hook ] as $target ) {
	$args = $begin();
	if ( $hook === $target ) {
		ProductVariable::reset_after_main_walker_finish();
		$id = $pending( $hook )[0];
	} else {
		$id = as_schedule_single_action( time(), $products, [ $args ], 'WooMS' );
	}
	$status = $execute( $id );
	$age( $id );
	WooMS\set_config( 'walker_cron_enabled', 1 );
	WooMS\set_config( 'walker_cron_timer', 3 );
	$watch();
	$check( 'failed' === $status && 1 === count( $issues ) && ! $pending( $target ) && ! $pending( $products ), "Opus N2 rejected $target stays terminal" );
	WooMS\set_config( 'walker_cron_enabled', 0 );
}
foreach ( [ 'automatic', 'manual' ] as $mode ) {
	$args = $begin();
	$id = as_schedule_single_action( time(), $products, [ $args ], 'WooMS' );
	update_option( 'wooms_variations_run_id', wp_generate_uuid4() );
	[ $p, $pipes ] = $spawn( $mode, $id );
	$ready = fgets( $pipes[1] );
	proc_terminate( $p, 9 );
	fclose( $pipes[0] );
	fclose( $pipes[1] );
	proc_close( $p );
	wp_cache_flush();
	$run = get_option( 'wooms_variations_run_id' );
	$store->mark_failure( $id );
	WooMS\ImportRecovery::claim( $id );
	$watch();
	$check( "published\n" === $ready && ! $pending( $hook ) && ! $issues, "N5 $mode start has a grace period" );
	$age( $id );
	if ( 'manual' === $mode ) update_option( 'wooms_manual_variations_start', [ $run, time() - 1900 ], false );
	$watch();
	$next = $pending( $hook );
	$state = $next ? $store->fetch_action( $next[0] )->get_args()[0] : [];
	$check( 1 === count( $issues ) && 1 === count( $next ) && $run === ( $state['run']['run_id'] ?? null )
		&& 1 === $state['page'], "N5 $mode resumes the published first page" );
}
exit( $failures ? 1 : 0 );

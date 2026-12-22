<?php
/** Disposable local shop. Kill only the PHP process started by this test, then run the real AS cleaner. */
use WooMS\ProductVariable;
use WooMS\Products;

$barriers = [ 'claim' => 'query', 'worker' => 'wooms_variation_id', 'slow' => 'pre_http_request', 'complete' => 'action_scheduler_completed_action' ];
$worker = isset( $barriers[ $argv[1] ?? '' ] );
require __DIR__ . '/catalog-stand.php';
if ( ! DISABLE_WP_CRON ) throw new RuntimeException( 'Disable WP-Cron on the disposable shop.' );
global $wpdb;
$store = ActionScheduler::store();
$runner = ActionScheduler_QueueRunner::instance();
$session = '20261221101300';
$parent_uuid = '11223344-2222-4333-8444-555555555555';
$uuid = static fn( $i ) => sprintf( '12345678-2222-4333-8444-%012d', $i );
$offsets = [];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$offsets, $uuid, $parent_uuid, $variant_row ) {
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
	$offset = (int) ( $query['offset'] ?? 0 );
	$offsets[] = $offset;
	$rows = array_map( static fn( $i ) => $variant_row( $uuid( $i ), $parent_uuid ), range( 0, 3 ) );
	$data = wooms_fixture_page( $url, $rows );
	return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $data ) ];
}, PHP_INT_MAX, 3 );
add_filter( 'wooms_variant_iteration_size', static function () { return 2; } );

if ( $worker ) {
	$claim = 'claim' === $argv[1];
	add_filter( $barriers[ $argv[1] ], static function ( $value ) use ( $claim ) {
		if ( $claim && ( ! str_starts_with( $value, 'DELETE' ) || ! str_contains( $value, 'interrupted' ) ) ) return $value;
		echo "waiting\n";
		flush();
		fgets( STDIN );
		return $value;
	}, 'complete' === $argv[1] ? 1 : PHP_INT_MAX );
	if ( $claim ) {
		do_action( 'action_scheduler_failed_action', (int) $argv[2], 300 );
	} else {
		$runner->process_action( (int) $argv[2], 'test-worker' );
	}
	exit;
}
$spawn = static function ( $mode, $job, $kill = true ) {
	$proc = proc_open( [ PHP_BINARY, __FILE__, $mode, $job ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], STDERR ], $pipes );
	stream_set_timeout( $pipes[1], 15 );
	$ready = fgets( $pipes[1] );
	if ( $kill ) {
		proc_terminate( $proc, 9 );
	} else {
		ActionScheduler::store()->mark_failure( $job );
		do_action( 'action_scheduler_failed_action', $job, 300 );
	}
	fclose( $pipes[0] );
	fclose( $pipes[1] );
	proc_close( $proc );
	wp_cache_flush();
	if ( "waiting\n" !== $ready ) throw new RuntimeException( 'Worker did not reach barrier' );
};
$messages = [];
if ( isset( $argv[1] ) ) {
	function tlst_send_telegram_message( $text, ...$args ) {
		$GLOBALS['messages'][] = $text;
		return true;
	}
	require $argv[1] . '/funcs/critical-alerts.php';
	require $argv[1] . '/funcs/wooms-alerts.php';
}
update_option( 'woomss_variations_sync_enabled', 1 );
Products\set_state( [ 'session_id' => $session ] );
$parent = new WC_Product_Variable();
$parent->set_name( 'Test' );
$parent->update_meta_data( 'wooms_id', $parent_uuid );
$parent->save();
foreach ( range( 0, 3 ) as $i ) {
	$ids[] = $new_variant( $parent->get_id(), $uuid( $i ), 'old' )->save();
}
ProductVariable::reset_after_main_walker_finish();
$run = get_option( 'wooms_variations_run_id' );
$runner->process_action( $pending( $hook )[0], 'kill-test' );
$job = (int) $pending( $hook )[0];
$spawn( 'worker', $job );
$check( 'in-progress' === $store->get_status( $job )
	&& 99 === (int) wc_get_product( $ids[2] )->get_price() && 10 === (int) wc_get_product( $ids[3] )->get_price()
	&& ! get_option( 'wooms_variations_completed' ), 'worker killed after first row on page two' );

// Age this fixture only. Do not wait five minutes or change the global failure period.
$wpdb->update( $wpdb->actionscheduler_actions, [ 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 301 ) ], [ 'action_id' => $job ] );
( new ActionScheduler_QueueCleaner( $store ) )->mark_failures( 300 );
$next = $pending( $hook );
$check( 'failed' === $store->get_status( $job ) && 1 === count( $next ) && 1 === count( $issues )
	&& $job === $issues[0]['context']['action_id'] && $run === $issues[0]['context']['run_id']
	&& 2 === $issues[0]['context']['offset'] && 'timeout' === $issues[0]['context']['phase'], 'timeout has one incident and one retry at offset two' );
do_action( 'action_scheduler_unexpected_shutdown', $job, [] );
$check( 1 === count( $issues ) && $next === $pending( $hook ), 'two failure hooks cannot duplicate the decision' );
if ( isset( $argv[1] ) ) {
	foreach ( _get_cron_array() as $timestamp => $hooks ) {
		foreach ( $hooks[ TLST_WOOMS_ALERT_HOOK ] ?? [] as $event ) {
			wp_unschedule_event( $timestamp, TLST_WOOMS_ALERT_HOOK, $event['args'] );
			do_action_ref_array( TLST_WOOMS_ALERT_HOOK, $event['args'] );
		}
	}
	$check( 1 === count( $messages ) && str_contains( $messages[0], $issues[0]['event_id'] )
		&& str_contains( $messages[0], $run ) && str_contains( $messages[0], "#$job" ), 'one timeout delivered via WP-Cron' );
}
$runner->process_action( $next[0], 'retry' );
$runner->process_action( $pending( $hook )[0] ?? 0, 'retry' );
$check( [ 0, 2, 4 ] === $offsets && ! $pending( $hook ) && 1 === count( $issues )
	&& $run === ( get_option( 'wooms_variations_completed' )['run_id'] ?? null ), 'same run finishes once without duplicate IDs' );
foreach ( $ids as $i => $id ) {
	$check( $session === get_post_meta( $id, 'wooms_session_id', true ) && 99 === (int) wc_get_product( $id )->get_price()
		&& $uuid( $i ) === get_post_meta( $id, 'wooms_id', true ), "preserved variation $i" );
}

$issues = [];
ProductVariable::reset_after_main_walker_finish();
$job = $pending( $hook )[0];
update_post_meta( $ids[0], 'wooms_session_id', 'old' );
$spawn( 'slow', $job, false );
$check( 1 === count( $issues ) && 1 === count( $pending( $hook ) )
	&& 'old' === get_post_meta( $ids[0], 'wooms_session_id', true ), 'timed-out live worker cannot write or fork the chain' );
$runner->process_action( $pending( $hook )[0] );
$runner->process_action( $pending( $hook )[0] );
$job = $pending( $hook )[0];
$stop = static function () { throw new RuntimeException( 'simulate loss after validation' ); };
add_action( 'action_scheduler_after_execute', $stop );
$runner->process_action( $job );
remove_action( 'action_scheduler_after_execute', $stop );
do_action( 'action_scheduler_failed_action', $job, 300 );
$runner->process_action( $pending( $hook )[0] ?? 0 );
$check( ! $pending( $hook ) && get_option( 'wooms_variations_completed' ), 'last page can replay after validation' );

$issues = [];
ProductVariable::reset_after_main_walker_finish();
$job = (int) $pending( $hook )[0];
$store->mark_failure( $job );
WooMS\IntegrationDiagnostics::track_action( $job );
WooMS\IntegrationDiagnostics::variation_request( $store->fetch_action( $job )->get_args()[0] );
do_action( 'action_scheduler_unexpected_shutdown', $job, [] );
WooMS\IntegrationDiagnostics::variation_request( null );
WooMS\IntegrationDiagnostics::clear_action( $job );
$check( 1 === count( $issues ) && 'shutdown' === $issues[0]['context']['phase']
	&& 1 === count( $pending( $hook ) ), 'fatal shutdown inside HTTP is not a stale API response' );
$store->cancel_action( $pending( $hook )[0] );

foreach ( [ Products\HOOK_NAME, $hook ] as $target ) {
	$issues = [];
	$state = [ 'query_arg' => [ 'offset' => 0, 'limit' => 2 ] ];
	if ( $target === $hook ) {
		ProductVariable::reset_after_main_walker_finish();
	} else {
		delete_option( 'wooms_variations_completed' );
		$state['session_id'] = $session;
		as_schedule_single_action( time(), $target, [ $state ], 'WooMS' );
	}
	for ( $i = 0; $i < 3; $i++ ) {
		$id = (int) $pending( $target )[0];
		$store->mark_failure( $id );
		do_action( 'action_scheduler_unexpected_shutdown', $id, [] );
		do_action( 'action_scheduler_failed_action', $id, 300 );
		$check( count( $issues ) === $i + 1 && count( $pending( $target ) ) === ( $i < 2 ? 1 : 0 )
			&& 'shutdown' === $issues[ $i ]['context']['phase'] && ! get_option( 'wooms_variations_completed' ), "$target shutdown attempt $i" );
	}
	$check( 'api_import_incomplete' === $issues[2]['code'], 'exhaustion signalled' );
}
// The first Products action has no arguments. Recover only its own persisted session.
$issues = [];
$first = as_schedule_single_action( time(), Products\HOOK_NAME, [], 'WooMS' );
Products\set_state( [ 'session_id' => $session, 'start_action_id' => $first, 'start_limit' => 20 ] );
$store->mark_failure( $first );
do_action( 'action_scheduler_failed_action', $first, 300 );
$retry = $pending( Products\HOOK_NAME )[0] ?? 0;
$args = $store->fetch_action( $retry )->get_args()[0] ?? [];
$check( $retry && $session === $args['session_id'] && $args['query_arg'] === [ 'offset' => 0, 'limit' => 20 ]
	&& 1 === count( $issues ) && $session === $issues[0]['context']['run_id'], 'first Products page retains session and page size' );
$store->cancel_action( $retry );
$issues = [];
foreach ( [ 'tlst', 'tlst-catalog' ] as $group ) {
	$id = as_schedule_single_action( time(), $hook, [], $group );
	$store->mark_failure( $id );
	do_action( 'action_scheduler_failed_action', $id, 300 );
}
$check( ! $issues && ! $pending( $hook ), 'non-WooMS groups ignored' );

foreach ( [ 'wooms_cron_variations_hiding', 'wooms_product_single_update_schedule' ] as $target ) {
	$issues = [];
	$id = as_schedule_single_action( time(), $target, [], 'WooMS' );
	$store->mark_failure( $id );
	do_action( 'action_scheduler_failed_action', $id, 300 );
	do_action( 'action_scheduler_unexpected_shutdown', $id, [] );
	$check( 1 === count( $issues ), "one incident for $target" );
}
ProductVariable::reset_after_main_walker_finish();
foreach ( [ 0, 2, 4 ] as $offset ) {
	$job = $pending( $hook )[0];
	$spawn( 'complete', $job );
	$check( 'complete' === $store->get_status( $job ) && ( 4 === $offset
		? (bool) get_option( 'wooms_variations_completed' ) : 1 === count( $pending( $hook ) ) ),
		"SIGKILL in completed_action at offset $offset" );
}
// A failed INSERT is not proof of ownership. A later hook can still complete the decision.
$issues = [];
$first = as_schedule_single_action( time(), Products\HOOK_NAME, [], 'WooMS' );
Products\set_state( [ 'session_id' => $session, 'start_action_id' => $first, 'start_limit' => 20 ] );
$store->mark_failure( $first );
$deny = static fn( $sql ) => str_starts_with( $sql, 'INSERT IGNORE' ) && str_contains( $sql, 'wooms_interrupted_action_' )
	? 'SELECT wooms_bad_claim' : $sql;
$prev = $wpdb->suppress_errors();
add_filter( 'query', $deny );
do_action( 'action_scheduler_failed_action', $first, 300 );
do_action( 'action_scheduler_unexpected_shutdown', $first, [] );
remove_filter( 'query', $deny );
$wpdb->suppress_errors( $prev );
$check( ! $pending( Products\HOOK_NAME ) && 1 === count( $issues ), 'claim SQL error does not start a competing retry' );
do_action( 'action_scheduler_failed_action', $first, 300 );
$check( 1 === count( $pending( Products\HOOK_NAME ) ), 'failed claim remains recoverable' );
as_unschedule_all_actions( Products\HOOK_NAME );

foreach ( [ Products\HOOK_NAME, $hook ] as $target ) {
	$issues = [];
	$variant = $target === $hook;
	$session = $variant ? '20261221101312' : '20261221101311';
	Products\set_state( [ 'session_id' => $session ] );
	$state = [ 'query_arg' => [ 'offset' => 2, 'limit' => 2 ], 'session_id' => $session ];
	delete_option( 'wooms_variations_completed' );
	if ( $variant ) {
		ProductVariable::reset_after_main_walker_finish();
		$run = get_option( 'wooms_variations_run_id' );
		$runner->process_action( $pending( $hook )[0] );
		$job = $pending( $hook )[0];
		$state = $store->fetch_action( $job )->get_args()[0];
	} else {
		ProductVariable::set_wait();
		$job = as_schedule_single_action( time(), $target, [ $state ], 'WooMS' );
	}
	$store->mark_failure( $job );
	$spawn( 'claim', $job );
	do_action( 'wooms_monitoring' );
	$check( ! $issues && ! $pending( $target ), "$target watchdog ignores fresh failure" );
	$wpdb->update( $wpdb->actionscheduler_actions, [ 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 1900 ) ], [ 'action_id' => $job ] );
	if ( $variant ) {
		update_option( 'wooms_variations_completed', $state['run'] );
	} else {
		Products\set_state( 'stop_manual', 1 );
	}
	do_action( 'wooms_monitoring' );
	$check( ! $issues && ! $pending( $target ), "$target watchdog ignores stopped or completed run" );
	Products\set_state( [ 'session_id' => $session ] );
	delete_option( 'wooms_variations_completed' );
	if ( ! $variant ) Products\set_state( 'finish', 'listener interrupted' );
	$running = as_schedule_single_action( time(), $target, [ $state ], 'WooMS' );
	$store->log_execution( $running );
	do_action( 'wooms_monitoring' );
	$check( ! $issues && ! $pending( $target ), "$target watchdog respects active worker" );
	$store->cancel_action( $running );
	do_action( 'wooms_monitoring' );
	$next = $pending( $target );
	$args = $next ? $store->fetch_action( $next[0] )->get_args()[0] : [];
	$check( count( $next ) === 1 && 2 === ( $args['query_arg']['offset'] ?? null ) && 1 === ( $args['interruption_attempt'] ?? null )
		&& 1 === count( $issues ) && 'watchdog' === $issues[0]['context']['phase'], "$target watchdog retries abandoned offset once" );
	do_action( 'wooms_monitoring' );
	$check( $pending( $target ) === $next && 1 === count( $issues ), "$target watchdog respects pending action" );
	if ( $variant && $next ) {
		$runner->process_action( $next[0] );
		$runner->process_action( $pending( $hook )[0] ?? 0 );
		$check( $run === ( get_option( 'wooms_variations_completed' )['run_id'] ?? null )
			&& $session === get_post_meta( $ids[3], 'wooms_session_id', true ), 'watchdog retry completes original run' );
	} elseif ( $next ) {
		$store->cancel_action( $next[0] );
	}
	do_action( 'wooms_monitoring' );
	$check( ! $pending( $target ) && 1 === count( $issues ), "$target watchdog deduplicates stalled run" );
}
exit( $failures ? 1 : 0 );

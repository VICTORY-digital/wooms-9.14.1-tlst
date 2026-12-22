<?php
/** Disposable, empty local WP and real AS. Child PHP processes share the DB, without an outer transaction. */
use WooMS\Products;
use WooMS\ProductSingleSync;
use WooMS\ProductVariable;
use WooMS\VariationsHider;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() || ! DISABLE_WP_CRON ) {
	throw new RuntimeException( 'Requires isolated local WP.' );
}

global $wpdb;
$mode = $argv[1] ?? '';
$hider = 'wooms_cron_variations_hiding';
$full = ProductVariable::$walker_hook_name;
$single = 'wooms_product_single_update_schedule';
$pause = 'wooms_variations_hiding_pause';
$jobs = static fn( $hook ) => as_get_scheduled_actions( [ 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ], 'ids' );
$execute = static function ( $hook, $args = [] ) {
	$id = as_schedule_single_action( time(), $hook, $args, 'WooMS' );
	ActionScheduler_QueueRunner::instance()->process_action( $id, 'variations-writers-test' );
	return ActionScheduler::store()->get_status( $id );
};
$failures = $calls = 0;
$check = static function ( $ok, $case ) use ( &$failures ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $case . "\n";
	$failures += (int) ! $ok;
};
$meta = static fn( $type, $id ) => [ 'type' => $type, 'href' => WooMS\get_api_url( "entity/$type/$id" ) ];

if ( 'lookup' === $mode ) {
	$wpdb->query( 'START TRANSACTION' );
	if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM $wpdb->wc_product_meta_lookup WHERE product_id = %d FOR UPDATE", $argv[2] ) ) ) exit( 2 );
	echo "locked\n";
	fgets( STDIN );
	$wpdb->query( 'ROLLBACK' );
	exit;
}
if ( 'hold' === $mode ) {
	$key = 'wooms_variation_' . strtolower( $argv[2] );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $key ) ) ) {
		exit( 2 );
	}
	echo "locked\n";
	fgets( STDIN );
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	exit;
}
if ( 'schedule' === $mode ) {
	VariationsHider::add_schedule_hook();
	exit( 1 !== count( $jobs( $hider ) ) ? 2 : 0 );
}
if ( in_array( $mode, [ 'single', 'full' ], true ) ) {
	$parent_id = (int) $argv[2];
	$row = [
		'id' => $argv[3], 'meta' => $meta( 'variant', $argv[3] ), 'name' => 'Restored fixture',
		'product' => [ 'meta' => $meta( 'product', get_post_meta( $parent_id, 'wooms_id', true ) ) ],
		'archived' => false, 'characteristics' => [], 'salePrices' => [ [ 'value' => 9900, 'priceType' => [ 'name' => 'Fixture' ] ] ],
	];
	$image_calls = 0;
	$image_locked = false;
	$image_href = WooMS\get_api_url( 'entity/variant/' . $argv[3] . '/images' );
	if ( ( $argv[4] ?? '' ) === 'wait' ) {
		$row['images']['meta']['href'] = $image_href;
	}
	add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( $image_href, $row, $wpdb, &$image_calls, &$image_locked ) {
		$data = [ 'rows' => [ $row ], 'meta' => [ 'size' => 1 ] ];
		if ( $image_href === $url ) {
			++$image_calls;
			$image_locked = (bool) $wpdb->get_var( $wpdb->prepare(
				'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', 'wooms_variation_' . strtolower( $row['id'] )
			) );
			$data = [ 'rows' => [] ];
		}
		return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $data ) ];
	}, PHP_INT_MAX, 3 );
	// Model an active import with a valid stock response. Keep WooMS's normal save path.
	add_filter( 'wooms_variation_update', static function ( $variation ) {
		$variation->set_stock_quantity( 7 );
		return $variation;
	}, PHP_INT_MAX );
	if ( ( $argv[4] ?? '' ) === 'wait' ) {
		// Targeted import also takes the creation/lookup lock before the save lock.
		$attempt = 'single' === $mode ? 2 : 1;
		add_filter( 'query', static function ( $sql ) use ( &$attempt, $argv ) {
			if ( str_starts_with( $sql, 'SELECT GET_LOCK(' ) && str_contains( $sql, $argv[3] ) && 0 === --$attempt ) {
				// Prime the reader's own cache before the hider writes.
				get_post_meta( (int) $argv[5], '_stock', true );
				echo "ready\n";
				flush();
				fgets( STDIN );
			}
			return $sql;
		} );
	}
	$run = [ 'run_id' => get_option( 'wooms_variations_run_id' ), 'session_id' => Products\get_session_id() ];
	echo "status=" . ( 'full' === $mode ? $execute( $full, [ [ 'run' => $run ] ] ) : $execute( $single, [ $parent_id ] ) ) . "\n";
	if ( ( $argv[4] ?? '' ) === 'wait' ) {
		echo "image_calls=$image_calls image_locked=" . (int) $image_locked . "\n";
	}
	exit;
}

if ( get_posts( [ 'post_type' => [ 'product', 'product_variation' ], 'post_status' => 'any', 'numberposts' => 1 ] ) ) {
	throw new RuntimeException( 'Requires an empty shop.' );
}

$spawn = static function ( ...$arguments ) {
	$process = proc_open( [ PHP_BINARY, __FILE__, ...$arguments ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], STDERR ], $pipes );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'PHP worker failed to start.' );
	}
	stream_set_timeout( $pipes[1], 15 );
	return [ $process, $pipes ];
};
$join = static function ( $worker ) {
	[ $process, $pipes ] = $worker;
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	if ( proc_close( $process ) !== 0 ) {
		throw new RuntimeException( 'PHP worker failed.' );
	}
	return $output;
};

$session = '20261221010101';
$uuid = wp_generate_uuid4();
update_option( 'woomss_variations_sync_enabled', 1 );
update_option( 'woomss_stock_sync_enabled', 1 );
Products\set_state( [ 'session_id' => $session ] );
$parent = new WC_Product_Variable();
$parent->set_name( 'Concurrent writer fixture' );
$parent->update_meta_data( 'wooms_id', wp_generate_uuid4() );
$parent_id = (string) $parent->save();
$v = new WC_Product_Variation();
$v->set_parent_id( (int) $parent_id );
$v->set_regular_price( '10' );
$v->update_meta_data( 'wooms_id', $uuid );
$id = $v->save();

$reset = static function () use ( $id, $session, $hider, $full, $single, $pause, &$issues ) {
	wp_cache_flush(); // Children have their own WC and metadata caches.
	foreach ( [ $hider, $full, $single ] as $hook ) {
		as_unschedule_all_actions( $hook );
	}
	delete_transient( $pause );
	delete_transient( ProductSingleSync::$state_key );
	delete_transient( 'wooms_single_failed' );
	$run = [ 'session_id' => $session, 'run_id' => wp_generate_uuid4() ];
	update_option( 'wooms_variations_run_id', $run['run_id'] );
	update_option( 'wooms_variations_completed', $run );
	$v = wc_get_product( $id );
	$v->set_regular_price( '10' );
	$v->set_manage_stock( true );
	$v->set_stock_quantity( 7 );
	$v->set_stock_status( 'instock' );
	$v->update_meta_data( 'wooms_session_id', 'old' );
	$v->save();
	$issues = [];
};
$snapshot = static function () use ( $wpdb, $id ) {
	// Bypass object/meta caches populated before the child changed the variation.
	return array_map( static fn( $row ) => $row->meta_value, $wpdb->get_results( $wpdb->prepare(
		"SELECT meta_key, meta_value FROM $wpdb->postmeta
		 WHERE post_id = %d AND meta_key IN ('_stock','_stock_status','wooms_session_id','_regular_price')", $id
	), OBJECT_K ) );
};

add_action( 'wooms_integration_issue', static function ( $issue ) use ( &$issues ) { $issues[] = $issue; } );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $uuid, $meta, &$calls ) {
	if ( $url !== $meta( 'variant', $uuid )['href'] ) {
		return new WP_Error( 'unexpected_request' );
	}
	++$calls;
	return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [
		'id' => $uuid, 'meta' => $meta( 'variant', $uuid ), 'archived' => true,
	] ) ];
}, PHP_INT_MAX, 3 );

foreach ( [ 'single', 'full' ] as $writer ) {
	$reset();
	$control = $join( $spawn( $writer, $parent_id, $uuid ) );
	$stored = $snapshot();
	$check( str_contains( $control, 'status=complete' ) && $session === $stored['wooms_session_id']
		&& '99' === $stored['_regular_price'] && '7' === $stored['_stock'], "B2 $writer control writes when UUID is free" );
	$reset();
	$first = static function ( $sql ) use ( $writer, $parent_id, $uuid, $spawn, $join ) {
		if ( str_contains( $sql, 'GET_LOCK' ) && str_contains( $sql, $uuid ) ) {
			$join( $spawn( $writer, $parent_id, $uuid ) );
		}
		return $sql;
	};
	add_filter( 'query', $first );
	$execute( $hider );
	remove_filter( 'query', $first );
	$stored = $snapshot();
	$check( $session === $stored['wooms_session_id'] && '7' === $stored['_stock'] && 'instock' === $stored['_stock_status'],
		"B2 $writer fresh marker before lock stops hiding" );
	$reset();
	$at_write = false;
	$racer = static function ( $result, $post_id, $key ) use ( $writer, $id, $parent_id, $uuid, $spawn, $join, &$at_write ) {
		if ( ! $at_write && $post_id === $id && '_stock' === $key ) {
			$at_write = true;
			$join( $spawn( $writer, $parent_id, $uuid ) );
		}
		return $result;
	};
	add_filter( 'update_post_metadata', $racer, 10, 3 );
	try {
		$execute( $hider );
	} finally {
		remove_filter( 'update_post_metadata', $racer, 10 );
	}
	$stored = $snapshot();
	$check( $at_write && 'old' === $stored['wooms_session_id'] && '10' === $stored['_regular_price']
		&& '0' === $stored['_stock'] && 'outofstock' === $stored['_stock_status'], "B2 $writer cannot write while hider holds UUID" );
	$reset();
	$worker = $spawn( $writer, $parent_id, $uuid, 'wait', (string) $id );
	$waiting = false;
	$released = false;
	$before_stock_write = static function ( $result, $post_id, $key ) use ( $wpdb, $id, $uuid, $worker, &$waiting, &$released ) {
		if ( $released || $post_id !== $id || '_stock' !== $key ) {
			return $result;
		}
		$released = true;
		fwrite( $worker[1][0], "\n" );
		fflush( $worker[1][0] );
		$deadline = microtime( true ) + 0.3;
		do {
			foreach ( $wpdb->get_results( 'SHOW FULL PROCESSLIST' ) as $process ) {
				if ( str_starts_with( $process->Info ?? '', 'SELECT GET_LOCK(' ) && str_contains( $process->Info, $uuid ) ) {
					$waiting = true;
					return $result;
				}
			}
			usleep( 1000 );
		} while ( microtime( true ) < $deadline );
		return $result;
	};
	add_filter( 'update_post_metadata', $before_stock_write, 10, 3 );
	try {
		if ( "ready\n" !== fgets( $worker[1][1] ) ) throw new RuntimeException( 'UUID writer did not reach the lock.' );
		$hide_status = $execute( $hider );
	} finally {
		remove_filter( 'update_post_metadata', $before_stock_write, 10 );
		$import_result = $join( $worker );
	}
	$stored = $snapshot();
	$index = $wpdb->get_row( $wpdb->prepare(
		"SELECT stock_quantity, stock_status FROM $wpdb->wc_product_meta_lookup WHERE product_id = %d", $id
	) );
	$check( $waiting && 'complete' === $hide_status && str_contains( $import_result, 'status=complete' )
		&& $session === $stored['wooms_session_id'] && '99' === $stored['_regular_price']
		&& '7' === $stored['_stock'] && 'instock' === $stored['_stock_status']
		&& $index && 7.0 === (float) $index->stock_quantity && 'instock' === $index->stock_status,
		"N2 $writer restores availability after waiting for the hider" );
	$check( str_contains( $import_result, 'image_calls=1 image_locked=0' ), "N2 $writer fetches image metadata outside the UUID lock" );

}

$reset();
$holder = $spawn( 'hold', $uuid );
try {
	if ( "locked\n" !== fgets( $holder[1][1] ) ) throw new RuntimeException( 'UUID holder did not start.' );
	$before = $snapshot();
	foreach ( [ 'single', 'full' ] as $writer ) {
		$join( $spawn( $writer, $parent_id, $uuid ) );
		$check( $before === $snapshot(), "B2 held UUID stops $writer" );
	}
	$execute( $hider );
	$check( $before === $snapshot(), 'B2 held UUID stops hider' );
} finally {
	$join( $holder );
}

$reset();
$lookup = $wpdb->wc_product_meta_lookup;
$holder = $spawn( 'lookup', $id );
if ( "locked\n" !== fgets( $holder[1][1] ) ) throw new RuntimeException( 'Lookup holder did not start.' );
$lost = false;
$release = static function ( $sql ) use ( $wpdb, &$holder, $join, &$lost ) {
	if ( $holder && str_contains( $wpdb->last_error, 'Lock wait timeout' ) ) {
		$lost = true;
		$join( $holder );
		$holder = null;
	}
	return $sql;
};
$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
$prev = $wpdb->suppress_errors();
add_filter( 'query', $release );
try {
	$execute( $hider );
} finally {
	remove_filter( 'query', $release );
	if ( $holder ) $join( $holder );
	$wpdb->suppress_errors( $prev );
}
$stored = $snapshot();
$index = $wpdb->get_row( $wpdb->prepare( "SELECT stock_quantity, stock_status FROM $lookup WHERE product_id = %d", $id ) );
$check( $lost && '0' === $stored['_stock'] && $stored['_stock_status'] === $index->stock_status
	&& is_numeric( $index->stock_quantity ) && 0.0 === (float) $index->stock_quantity
	&& [ 'api_variations_lookup_repaired' ] === array_column( $issues, 'code' ), 'F9 timed out REPLACE repaired with one incident' );

$reset();
$scheduled = false;
$schedule_race = static function ( $pre, $time, $hook ) use ( $hider, $join, $spawn, &$scheduled ) {
	if ( ! $scheduled && $hook === $hider ) {
		$scheduled = true;
		$join( $spawn( 'schedule' ) );
	}
	return $pre; // Real AS uniqueness decides the outcome in the parent.
};
add_filter( 'pre_as_schedule_single_action', $schedule_race, 10, 3 );
try {
	VariationsHider::add_schedule_hook();
} finally {
	remove_filter( 'pre_as_schedule_single_action', $schedule_race, 10 );
}
$pending = $jobs( $hider );
$check( $scheduled && 1 === count( $pending ) && ! $issues && ! get_transient( $pause ), 'M2 concurrent enqueue succeeds without pausing' );
$calls = 0;
if ( $pending ) ActionScheduler_QueueRunner::instance()->process_action( reset( $pending ), 'variations-writers-test' );
$check( 1 === $calls && '0' === $snapshot()['_stock'], 'M2 scheduled job runs after concurrent enqueue' );

$reset();
$new_uuid = wp_generate_uuid4();
$created = false;
$race_create = static function ( $sql ) use ( $new_uuid, $parent_id, $spawn, $join, &$created ) {
	if ( ! $created && str_contains( $sql, 'GET_LOCK' ) && str_contains( $sql, $new_uuid ) ) {
		$created = true;
		$join( $spawn( 'single', $parent_id, $new_uuid ) );
	}
	return $sql;
};
add_filter( 'query', $race_create );
ProductVariable::add_variation( (int) $parent_id, [ 'id' => $new_uuid ] );
remove_filter( 'query', $race_create );
$check( $created && 1 === (int) $wpdb->get_var( $wpdb->prepare(
	"SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'wooms_id' AND meta_value = %s", $new_uuid
) ), 'concurrent creation reuses the linked variation' );

exit( $failures ? 1 : 0 );

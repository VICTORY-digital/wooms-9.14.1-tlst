<?php
/** Disposable WordPress with WooCommerce and real AS. Optional case: archive, children, finish, existing or prices. */
require __DIR__ . '/catalog-stand.php';
$hook = WooMS\Products\HOOK_NAME;
$case = $argv[1] ?? '';
if ( ! in_array( $case, [ '', 'archive', 'children', 'finish', 'existing', 'prices' ], true ) ) {
	throw new InvalidArgumentException( 'Unknown Products test case.' );
}
$store = ActionScheduler::store();
$run = static fn( $name, $args = [] ) => $execute( as_schedule_single_action( time(), $name, $args, 'WooMS' ) );
$next_job = static fn( $name ) => $pending( $name )[0] ?? 0;
$page = static function ( $limit = 1 ) {
	$session = wp_generate_uuid4();
	WooMS\Products\set_state( [ 'session_id' => $session ] );
	return [ 'session_id' => $session, 'query_arg' => [ 'offset' => 0, 'limit' => $limit ], 'rows_in_bunch' => 0 ];
};
$reply = static function ( array $rows, int $size, int $offset = 0, int $limit = 1 ) use ( &$body, &$issues, &$requests ) {
	$body = [ 'rows' => $rows, 'meta' => compact( 'size', 'offset', 'limit' ) ];
	$issues = [];
	$requests = 0;
};
$issues = $body = [];
$requests = 0;
add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( &$body, &$requests ) {
	++$requests;
	return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( is_callable( $body ) ? $body( $url ) : $body ) ];
}, PHP_INT_MAX, 3 );

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	update_option( 'woomss_stock_sync_enabled', 1 );
	$product_row = static function () {
		$id = wp_generate_uuid4();
		return [ 'id' => $id, 'name' => 'WooMS safety test', 'updated' => '2026-01-01', 'variantsCount' => 1,
			'meta' => [ 'type' => 'product', 'href' => WooMS\get_api_url( 'entity/product/' . $id ) ] ];
	};
	$row = $product_row();
	$product = new WC_Product_Variable();
	$product->set_name( $row['name'] );
	foreach ( [ 'wooms_id' => $row['id'], 'wooms_session_id' => 'old', 'wooms_meta' => $row['meta'], 'wooms_need_update_variations' => 1 ] as $key => $value ) {
		$product->update_meta_data( $key, $value );
	}
	$id = $product->save();
	$uuid = wp_generate_uuid4();
	$child = $new_variant( $id, $uuid )->save();
	$item = $variant_row( $uuid, $row['id'] );

	if ( ! $case || 'existing' === $case ) {
		update_option( 'wooms_product_hiding_disable', 0 );
		WooMS\ProductsHider\add_task_for_hide();
		$old_hook = WooMS\ProductsHider\HOOK_NAME;
		$check( ! $next_job( $old_hook ), 'old option cannot arm the parent hider' );
		$check( 'complete' === $run( $old_hook ) && 'publish' === get_post_status( $id ) && ! $requests, 'legacy parent hider does not unpublish' );

		$deny_state = static fn( $value, $old ) => $old;
		$finish = did_action( 'wooms_main_walker_finish' );
		foreach ( [ 'session write', 'early empty page', 'state SQL', 'final state' ] as $reason ) {
			$args = $page();
			$reply( [], 'early empty page' === $reason ? 1 : 0 );
			$inject = static fn( $sql ) => str_starts_with( $sql, 'SELECT option_value FROM' ) && str_contains( $sql, 'wooms_products_walker_state' )
				? 'SELECT wooms_test_missing_column' : $sql;
			$deny = in_array( $reason, [ 'session write', 'final state' ], true );
			$db = 'state SQL' === $reason;
			if ( $deny ) add_filter( 'pre_update_option_wooms_products_walker_state', $deny_state, 10, 2 );
			if ( $db ) add_filter( 'query', $inject );
			$suppressed = $wpdb->suppress_errors( $db );
			try {
				$status = $run( $hook, 'session write' === $reason ? [] : [ $args ] );
			} finally {
				remove_filter( 'pre_update_option_wooms_products_walker_state', $deny_state );
				remove_filter( 'query', $inject );
				$wpdb->suppress_errors( $suppressed );
			}
			$check( 'failed' === $status && 1 === count( $issues ) && $finish === did_action( 'wooms_main_walker_finish' )
				&& ! WooMS\Products\get_state( 'end_timestamp' ) && ( 'session write' !== $reason || 0 === $requests ), "$reason fails once without finish" );
		}

		$args = $page();
		add_filter( 'wooms_skip_product_import', '__return_true' );
		$reply( [ $row ], 2 );
		$check( 'complete' === $run( $hook, [ $args ] ), 'first Products page accepted' );
		$reply( [ $row ], 2, 1 );
		$check( 'failed' === $execute( $next_job( $hook ) ) && $finish === did_action( 'wooms_main_walker_finish' )
			&& 1 === count( $issues ), 'repeated UUID cannot finish Products' );
		remove_filter( 'wooms_skip_product_import', '__return_true' );

		$single = 'wooms_product_single_update_schedule';
		foreach ( [ 'empty' => [], 'archive' => [ [ 'archived' => true ] + $item ], 'foreign' => [ $variant_row( $uuid, wp_generate_uuid4() ) ] ] as $why => $bad ) {
			delete_transient( 'wooms_single_failed' );
			$reply( $bad, 1, 0, 20 );
			$check( 'failed' === $run( $single, [ $id ] ) && '1' === get_post_meta( $id, 'wooms_need_update_variations', true )
				&& get_transient( 'wooms_single_failed' ) && 1 === count( $issues ), "single $why retains marker and pauses" );
		}
		$reply( [ $item ], 2, 0, 20 );
		$check( 'complete' === $run( $single, [ $id ] ), 'single page accepted' );
		$reply( [ $item ], 2, 1, 20 );
		$check( 'failed' === $run( $single, [ $id ] ) && 1 === count( $issues )
			&& '1' === get_post_meta( $id, 'wooms_need_update_variations', true ), 'single duplicate retains marker' );
	}

	if ( ! $case || 'prices' === $case ) {
		$products = [];
		$price_rows = [];
		for ( $i = 0; $i < 2; ++$i ) {
			$price_rows[ $i ] = [ 'variantsCount' => 0 ] + $product_row();
			$simple = new WC_Product_Simple();
			$simple->set_name( 'Price fixture' );
			$simple->set_regular_price( '10' );
			$simple->update_meta_data( 'wooms_id', $price_rows[ $i ]['id'] );
			$products[] = $simple->save();
		}
		$price_type = static function ( $name ) {
			$uuid = wp_generate_uuid4();
			return [ 'id' => $uuid, 'name' => $name, 'meta' => [
				'href' => WooMS\get_api_url( 'context/companysettings/pricetype/' . $uuid ),
			] ];
		};
		$selected = [ 'value' => 9900, 'priceType' => $price_type( 'test' ) ];
		$other = [ 'value' => 8800, 'priceType' => $price_type( 'other' ) ];
		$bad_id = [ 'id' => [ 'bad' ] ] + $other['priceType'];
		$bad_href = [ 'meta' => [ 'href' => [ 'bad' ] ] ] + $other['priceType'];
		$renamed_selected = [ 'id' => [ 'bad' ], 'name' => 'other' ] + $selected['priceType'];
		$old_categories = get_option( 'woomss_categories_sync_enabled' );
		$old_price_type = get_option( 'wooms_price_id' );
		update_option( 'woomss_categories_sync_enabled', 1 );
		update_option( 'wooms_price_id', 'test' );
		foreach ( [
			'foreign malformed id' => [ [ 'priceType' => $bad_id ] + $other, true ],
			'foreign malformed href' => [ [ 'priceType' => $bad_href ] + $other, true ],
			'foreign malformed amount' => [ [ 'value' => [ 'bad' ] ] + $other, true ],
			'same UUID recovered from href' => [ [ 'priceType' => $renamed_selected ] + $other, false ],
			'contradictory selected identity' => [ [ 'priceType' => [ 'meta' => $other['priceType']['meta'] ] + $selected['priceType'] ] + $selected, false ],
			'unusable selected identity' => [ [ 'priceType' => [ 'id' => [], 'name' => 'test', 'meta' => [ 'href' => [] ] ] ] + $selected, false ],
			'malformed amount of selected type' => [ [ 'value' => [ 'bad' ] ] + $selected, false ],
		] as $label => [ $extra, $accepted ] ) {
			foreach ( $products as $product_id ) {
				$simple = wc_get_product( $product_id );
				$simple->set_regular_price( '10' );
				$simple->save();
			}
			$price_rows[0]['salePrices'] = [ $selected ];
			$price_rows[1]['salePrices'] = [ $selected, $extra ];
			$reply( $price_rows, 2, 0, 2 );
			$status = $run( $hook, [ $page( 2 ) ] );
			$pending_id = $next_job( $hook );
			$expected_price = $accepted ? '99' : '10';
			$check( ( $accepted ? 'complete' : 'failed' ) === $status
				&& ( $accepted ? ! $issues && $pending_id : $signal( 'api_catalog_failed' ) && ! $pending_id )
				&& [ $expected_price, $expected_price ] === array_map(
					static fn( $id ) => wc_get_product( $id )->get_regular_price(), $products
				), "B2 $label" );
			if ( $pending_id ) {
				$store->cancel_action( $pending_id );
			}
		}
		$throw = static function () { throw new TypeError( 'Synthetic price field error' ); };
		$price_rows[1]['salePrices'] = [ $selected ];
		$reply( $price_rows, 2, 0, 2 );
		add_filter( 'pre_option_wooms_price_id', $throw );
		try {
			$status = $run( $hook, [ $page( 2 ) ] );
		} finally {
			remove_filter( 'pre_option_wooms_price_id', $throw );
		}
		$check( 'failed' === $status && $signal( 'api_catalog_failed' ) && 'pagination' === $issues[0]['context']['phase']
			&& (int) get_option( 'wooms_rejected_' . $hook ) === $issues[0]['context']['action_id'],
			'B2 TypeError reaches the page handler once' );
		update_option( 'wooms_price_id', $old_price_type );
		update_option( 'woomss_categories_sync_enabled', $old_categories );
	}

	if ( ! $case || 'archive' === $case ) {
		$archive = [ 'archived' => true ] + $row;
		$unrelated = $product_row();
		$reply( [ $unrelated, $archive ], 2, 0, 2 );
		$check( 'failed' === $run( $hook, [ $page( 2 ) ] ) && 1 === count( $issues ) && 1 === $requests
			&& 'publish' === get_post_status( $id ) && $id === wp_get_post_parent_id( $child )
			&& ! WooMS\Helper::get_product_id_by_uuid( $unrelated['id'] ), 'archive in archived=false rejects the full Products page' );

		$point_hook = 'wooms_test_single_product_archive';
		add_action( $point_hook, [ WooMS\ProductSingleSync::class, 'sync' ] );
		$source = $row['meta']['href'];
		$body = static fn( $url ) => $url === $source ? $archive : [ 'rows' => [ $archive ] ];
		$issues = [];
		$check( 'complete' === $run( $point_hook, [ $id ] ) && 'publish' === get_post_status( $id )
			&& $id === wp_get_post_parent_id( $child ) && 7 === wc_get_product( $child )->get_stock_quantity()
			&& ! get_post_meta( $id, '_wooms_archived_uuid', true ) && 1 === count( $issues ),
			'F3 archive keeps parent and child without archive marker' );

		$issues = [];
		$run( $point_hook, [ $id ] );
		$check( ! $issues && 'publish' === get_post_status( $id ), 'unchanged archive set is not reported twice' );

		$reply( [], 0 );
		$check( 'complete' === $run( $hook, [ $page() ] ), 'empty filtered catalog can finish between archive reports' );
		WooMS\ProductVariable::set_wait();
		$body = static fn( $url ) => $url === $source ? $archive : [ 'rows' => [ $archive ] ];
		$run( $point_hook, [ $id ] );
		$check( ! $issues, 'm1-r5 filtered catalog does not reset point archive fingerprint' );

		$variants = WooMS\ProductVariable::$walker_hook_name;
		WooMS\ProductVariable::reset_after_main_walker_finish();
		$reply( [ $item ], 1, 0, (int) apply_filters( 'wooms_variant_iteration_size', 30 ) );
		$first = $execute( $next_job( $variants ) );
		$reply( [], 1, 1, (int) apply_filters( 'wooms_variant_iteration_size', 30 ) );
		$check( 'complete' === $first && 'complete' === $execute( $next_job( $variants ) ) && get_option( 'wooms_variations_completed' )
			&& ! $issues, 'F10 archive report does not break the next variant import' );
	}

	if ( ! $case || 'children' === $case ) {
		foreach ( [ null, '0', 0 ] as $count ) {
			$input = $row;
			unset( $input['variantsCount'] );
			if ( $count !== null ) $input['variantsCount'] = $count;
			$reply( [ $input ], 1 );
			$status = $run( $hook, [ $page() ] );
			if ( $count === 0 ) {
				$body = [ 'rows' => [], 'meta' => [ 'size' => 1, 'offset' => 1, 'limit' => 1 ] ];
				$execute( $next_job( $hook ) );
			}
			$check( ( $count === 0 ? 'complete' : 'failed' ) === $status && 'variable' === wc_get_product( $id )->get_type()
				&& $id === wp_get_post_parent_id( $child ) && 1 === count( $issues ), 'F1 missing or zero variants count preserves children ' . var_export( $count, true ) );
		}

		$issues = [];
		$point = [ 'variantsCount' => 0 ] + $row;
		WooMS\Products\product_update( $point );
		$notice = array_column( $issues, 'code' );
		$reply( [], 0 );
		$run( $hook, [ $page() ] );
		WooMS\ProductVariable::set_wait();
		WooMS\Products\product_update( $point );
		$check( [ 'api_product_children' ] === $notice && ! $issues, 'Opus N3 full catalog preserves point children fingerprint' );
		$input = [ 'variantsCount' => 0, 'productFolder' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/productfolder/' . wp_generate_uuid4() ) ] ] ] + $product_row();
		$empty_parent = new WC_Product_Variable();
		$empty_parent->set_name( 'Variable without children' );
		$empty_parent->update_meta_data( 'wooms_id', $input['id'] );
		$parent_id = $empty_parent->save();
		$before = get_post_meta( $parent_id, 'wooms_session_id', true );
		$reply( [ $input ], 1 );
		$status = $run( $hook, [ $page() ] );
		$body = [ 'rows' => [], 'meta' => [ 'size' => 1, 'offset' => 1, 'limit' => 1 ] ];
		$execute( $next_job( $hook ) );
		$check( 'complete' === $status && 'variable' === wc_get_product( $parent_id )->get_type()
			&& $before === get_post_meta( $parent_id, 'wooms_session_id', true ) && 1 === count( $issues ),
			'B1 zero variants count cannot downgrade a parent even without children' );
		foreach ( [ 1, 0 ] as $enabled ) {
			update_option( 'woomss_variations_sync_enabled', $enabled );
			$check( $empty_parent === WooMS\ProductVariable::update_product( $empty_parent, $input ),
				"B1 product filter preserves variable with sync setting $enabled" );
		}

	}

	if ( ! $case || 'finish' === $case ) {
		$old = $page();
		$new = [ 'session_id' => wp_generate_uuid4() ] + $old;
		$next = null;
		$switch = static function () use ( $hook, $new, &$next ) {
			if ( $next === null ) {
				WooMS\Products\set_state( [ 'session_id' => $new['session_id'] ] );
				$next = as_schedule_single_action( time(), $hook, [ $new ], 'WooMS' );
			}
		};
		$finish = did_action( 'wooms_main_walker_finish' );
		$reply( [], 0 );
		add_action( 'wooms_logger', $switch );
		$run( $hook, [ $old ] );
		remove_action( 'wooms_logger', $switch );
		$check( $next && 'pending' === $store->get_status( $next )
			&& $finish === did_action( 'wooms_main_walker_finish' ) && ! WooMS\Products\get_state( 'end_timestamp' ),
			'F8 old final page cannot finish or cancel a newer session' );

		if ( $next && 'pending' === $store->get_status( $next ) ) $store->cancel_action( $next );
		foreach ( [ 'finish', 'skipped' ] as $key ) {
			$old = $page();
			$new = [ 'session_id' => wp_generate_uuid4() ] + $old;
			$next = null;
			$switch = static function ( $value ) use ( $wpdb, $key, $hook, $new, &$next ) {
				if ( $next === null && isset( $value[ $key ] ) ) {
					$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $new ) ],
						[ 'option_name' => WooMS\Products\HOOK_NAME . '_state' ] );
					$next = as_schedule_single_action( time(), $hook, [ $new ], 'WooMS' );
				}
				return $value;
			};
			$finish = did_action( 'wooms_main_walker_finish' );
			$reply( 'finish' === $key ? [] : [ [ 'variantsCount' => 0 ] + $row ], 'finish' === $key ? 0 : 1 );
			add_filter( 'pre_update_option_wooms_products_walker_state', $switch );
			try {
				$run( $hook, [ $old ] );
			} finally {
				remove_filter( 'pre_update_option_wooms_products_walker_state', $switch );
			}
			$check( $next && 'pending' === $store->get_status( $next ) && WooMS\Products\current_page( $new )
				&& ! WooMS\Products\current_page( $old ) && $finish === did_action( 'wooms_main_walker_finish' )
				&& ! $issues, "M1 old $key write cannot reclaim a newer session" );
			if ( $next && 'pending' === $store->get_status( $next ) ) $store->cancel_action( $next );
		}

	}
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( (bool) $failures ? 1 : 0 );

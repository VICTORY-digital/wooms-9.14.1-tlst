<?php
/**
 * Disposable empty shop only. Pass TLST wooms-alerts.php and optionally moy-sklad-fixes.php or --review.
 */
use WooMS\ProductVariable;
use WooMS\VariationsHider;

$alerts = $argv[1] ?? '';
require __DIR__ . '/catalog-stand.php';

$hide = static fn() => $execute( as_schedule_single_action( time(), $hider, [], 'WooMS' ) );
$page = static function ( $rows, $size, $status = 200, $meta = [] ) use ( $execute, $pending, $hook, &$response ) {
	$response = [ $status, [ 'meta' => $meta + [ 'size' => $size ], 'rows' => $rows ] ];
	return $execute( $pending( $hook )[0] ?? 0 );
};
$entity_meta = static fn( $type, $id = '' ) => [ 'type' => $type, 'href' => WooMS\get_api_url( "entity/$type" . ( $id ? "/$id" : '' ) ) ];
$empty_filtered = [ 'meta' => $entity_meta( 'variant' ) + [ 'size' => 0, 'offset' => 0, 'limit' => 1 ], 'rows' => [] ];
$missing = [ 404, 'missing' ];
$remote = [];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$calls, &$remote, &$response, &$during_http ) {
	$headers = [];
	$calls[] = $url;
	if ( $during_http ) {
		$callback = $during_http;
		$during_http = null;
		$callback();
	}
	if ( str_ends_with( $url, 'entity/productfolder' ) ) {
		return [ 'headers' => [], 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'rows' => [
			[ 'id' => wp_generate_uuid4(), 'name' => 'Test category', 'archived' => false, 'updated' => '2026-01-01' ],
		] ] ) ];
	}
	if ( preg_match( '~/entity/(product|variant)/([0-9a-f-]+)$~D', $url, $match ) ) {
		[ , $type, $id ] = $match;
		$reply = $remote[ $id ] ?? [ 200, [ 'id' => $id, 'meta' => [ 'type' => $type, 'href' => $url ], 'archived' => false ] ];
		[ $status, $body, $headers ] = $reply + [ 2 => [] ];
		if ( 404 === $status && 'missing' === $body ) {
			[ $status, $body, $headers ] = wooms_fixture_not_found( $type, $id );
		}
	} else {
		[ $status, $body ] = is_callable( $response ) ? $response( $url ) : $response;
	}
	return [ 'headers' => $headers, 'response' => [ 'code' => $status ], 'body' => wp_json_encode( $body ) ];
}, PHP_INT_MAX, 3 );
add_filter( 'wp_redirect', static function () { throw new LogicException( 'redirect' ); } );

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	update_option( 'woomss_variations_sync_enabled', 1 );
	update_option( 'woomss_stock_sync_enabled', 1 );
	$session = '20261221040506';
	WooMS\Products\set_state( [ 'session_id' => $session ] );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Test' );
	$parent_uuid = wp_generate_uuid4();
	$parent->update_meta_data( 'wooms_id', $parent_uuid );
	$parent->update_meta_data( 'wooms_session_id', $session );
	$parent->save();
	$ids = $uuids = $rows = [];
	$create = static function () use ( &$ids, &$uuids, &$rows, $parent, $parent_uuid, $session, $variant_row, $new_variant ) {
		$uuid = wp_generate_uuid4();
		$ids[] = $new_variant( $parent->get_id(), $uuid, $session )->save();
		$uuids[] = $uuid;
		$rows[] = $variant_row( $uuid, $parent_uuid );
	};
	for ( $i = 0; $i < 5; ++$i ) {
		$create();
	}
	$stock = static function ( $index, $qty = 7, $old = true, $policy = 'no' ) use ( &$ids, $session ) {
		$v = wc_get_product( $ids[ $index ] );
		$v->set_manage_stock( true );
		$v->set_stock_quantity( $qty );
		$v->set_backorders( $policy );
		$v->update_meta_data( 'wooms_session_id', $old ? 'old' : $session );
		$v->save();
	};
	$available = static function ( $index ) use ( &$ids ) {
		$v = wc_get_product( $ids[ $index ] );
		return $v && $v->is_in_stock() && 7 === $v->get_stock_quantity();
	};
	$start = static function () use ( $hook, $reset ) {
		as_unschedule_all_actions( $hook );
		$reset();
		ProductVariable::reset_after_main_walker_finish();
	};
	$complete = static function () use ( $start, $page, $reset ) {
		$start();
		$page( [], 0 );
		$reset();
	};
	$price = static fn( $id ) => wc_get_product( $id )->get_regular_price();
	$reset_prices = static function ( $ids ) {
		foreach ( $ids as $id ) {
			$variation = wc_get_product( $id );
			$variation->set_regular_price( '10' );
			$variation->save();
		}
	};
	if ( '--review' === ( $argv[2] ?? '' ) ) {
		// Check parent options across pages and the unmodified per-row filter contract.
		foreach ( [ false, true ] as $filtered ) {
			$seen = [];
			$filter = static function ( $attrs, $row ) use ( &$seen ) {
				$seen[] = count( $row['characteristics'] );
				return $attrs;
			};
			if ( $filtered ) add_filter( 'wooms_product_attributes', $filter, 10, 2 );
			$start();
			$sizes = $filtered ? [ 'L', 'XL' ] : [ 'S', 'M' ];
			$batch = array_slice( $rows, 0, 2 );
			foreach ( $sizes as $i => $size ) $batch[ $i ]['characteristics'][] = [ 'name' => 'Length', 'value' => $size ];
			$page( $batch, 2 );
			remove_filter( 'wooms_product_attributes', $filter );
			$options = wc_get_product( $parent->get_id() )->get_attributes()['length']->get_options();
			$check( ! $issues && $options === ( $filtered ? [ 'S', 'M', 'L', 'XL' ] : $sizes )
				&& $seen === ( $filtered ? [ 1, 1 ] : [] ) && wc_get_product( $ids[1] )->get_attribute( 'length' ) === $sizes[1],
				'parent and child attributes ' . ( $filtered ? 'with filters' : 'batched' ) );
		}
		$start();
		$batch = array_slice( $rows, 0, 2 );
		$batch[0]['characteristics'][] = [ 'name' => 'Size', 'value' => 'S' ];
		$batch[1]['characteristics'][] = [ 'name' => 'size', 'value' => 'M' ];
		$page( $batch, 2 );
		$page( [], 2 );
		WC_Post_Data::do_deferred_product_sync();
		$product = wc_get_product( $parent->get_id() );
		$choices = $product->get_variation_attributes();
		$label = isset( $choices['Size'] ) ? 'Size' : 'size';
		ob_start();
		wc_dropdown_variation_attribute_options( [ 'product' => $product, 'attribute' => $label, 'options' => $choices[ $label ] ?? [] ] );
		$html = ob_get_clean();
		$check( ! $issues && str_contains( $html, 'value="S"' ) && str_contains( $html, 'value="M"' ),
			'N4 case aliases expose both sizes in the WC form' );
		$reset_prices( $ids );
		$start();
		$page( [ $rows[0], [ 'characteristics' => false ] + $rows[1] ], 2 );
		$check( '99' === $price( $ids[0] ) && '10' === $price( $ids[1] ) && $signal(),
			'bad characteristics do not block healthy siblings' );
		$base = WooMS\get_api_url( 'entity/variant' );
		$bad_href = $rows[1];
		$bad_href['meta']['href'] = $rows[0]['meta']['href'];
		$bad_price = $rows[1];
		$bad_price['salePrices'][0]['value'] = 'bad';
		$bad_later_price = $rows[1];
		$bad_later_price['salePrices'][] = $bad_price['salePrices'][0];
		$price_type_id = wp_generate_uuid4();
		$conflict = $rows[1];
		$conflict['salePrices'][0]['priceType'] += [
			'id' => $price_type_id,
			'meta' => [ 'href' => WooMS\get_api_url( 'context/companysettings/pricetype/' . $price_type_id ) ],
		];
		array_unshift( $conflict['salePrices'], [ 'value' => 0 ] + $conflict['salePrices'][0] );
		$identity_conflicts = [];
		foreach ( [ 'id', 'meta' ] as $identity ) {
			$selected = $conflict['salePrices'][0];
			$other = [ 'value' => 9900, 'priceType' => [ $identity => $selected['priceType'][ $identity ] ] ];
			foreach ( [ 'renamed', 'unnamed' ] as $label ) {
				if ( 'renamed' === $label ) {
					$other['priceType']['name'] = 'another name';
				} else {
					unset( $other['priceType']['name'] );
				}
				$case = 'meta' === $identity ? 'href' : 'id';
				$identity_conflicts["same $case, $label type after selected"] = [ [ 'salePrices' => [ $selected, $other ] ] + $rows[1], [] ];
				$identity_conflicts["same $case, $label type before selected"] = [ [ 'salePrices' => [ $other, $selected ] ] + $rows[1], [] ];
			}
		}
		unset( $selected['priceType']['meta'] );
		$identity_conflicts['ID matching unnamed href'] = [ [ 'salePrices' => [ $selected, $other ] ] + $rows[1], [] ];
		update_option( 'wooms_price_id', 'test' );
		foreach ( [
			'foreign row href' => [ $bad_href, [] ],
			'conflicting prices of the selected type' => [ $conflict, [] ],
			'nonnumeric price' => [ $bad_price, [] ],
			'nonnumeric price after a valid price' => [ $bad_later_price, [] ],
			'wrong echoed offset' => [ $rows[1], [ 'href' => $base . '?offset=999' ] ],
			'wrong echoed limit' => [ $rows[1], [ 'href' => $base . '?limit=1' ] ],
			'wrong echoed archived' => [ $rows[1], [ 'href' => $base . '?filter=archived%3Dtrue' ] ],
			'duplicate echoed offset' => [ $rows[1], [ 'href' => $base . '?offset=999&offset=0' ] ],
			'duplicate echoed limit' => [ $rows[1], [ 'href' => $base . '?limit=1&limit=30' ] ],
			'duplicate echoed archived' => [ $rows[1], [ 'href' => $base . '?archived=true&archived=false' ] ],
			'duplicate echoed filter' => [ $rows[1], [ 'href' => $base . '?filter=archived%3Dtrue&filter=archived%3Dfalse' ] ],
			'encoded duplicate current offset' => [ $rows[1], [ 'href' => $base . '?%6Fffset=2&offset=0' ] ],
		] + $identity_conflicts as $case => [ $item, $meta ] ) {
			$reset_prices( $ids );
			$start();
			$status = $page( [ $rows[0], $item ], 3, 200, $meta );
			$check( 'failed' === $status && $signal() && ! $pending( $hook )
				&& '10' === $price( $ids[0] )
				&& '10' === $price( $ids[1] ), "$case rejects entire page" );
		}
		$reset_prices( $ids );
		$zero = $rows[0];
		$zero['salePrices'][0]['value'] = 0;
		$no_prices = $rows[1];
		unset( $no_prices['salePrices'] );
		$other_type = $rows[2];
		$other_type['salePrices'][0]['priceType']['name'] = 'other';
		$start();
		$status = $page( [ $zero, $no_prices, $other_type ], 3 );
		$finish = $page( [], 3 );
		$check( 'complete' === $status && 'complete' === $finish && $signal( 'api_product_zero_price' )
			&& '10' === $price( $ids[0] )
			&& '10' === $price( $ids[1] )
			&& '10' === $price( $ids[2] ),
			'zero and missing prices preserve prior values, only zero alerts' );
		$same_price = $rows[1];
		$same_price['salePrices'][] = [ 'value' => '9900.0' ] + $same_price['salePrices'][0];
		$start();
		$status = $page( [ $same_price ], 1 );
		$check( 'complete' === $status && ! $issues && '99' === $price( $ids[1] ), 'identical prices of the selected type are accepted' );
		delete_option( 'wooms_price_id' );

		$stock( 0 );
		$complete();
		foreach ( [
			'1021 authentication failure' => wooms_fixture_not_found( 'variant', $uuids[0], [ 'error' => 'Доступ запрещён: неверная аутентификация' ] ),
			'1021 foreign curly type' => wooms_fixture_not_found( 'variant', $uuids[0], [
				'error' => "Объект с типом ‘product’ и идентификатором ‘$uuids[0]’ не найден",
			] ),
			'1021 wrong type' => wooms_fixture_not_found( 'product', $uuids[0] ),
			'1021 wrong UUID' => wooms_fixture_not_found( 'variant', $uuids[1] ),
		] as $name => $bad ) {
			$stock( 0 );
			$reset();
			$remote[ $uuids[0] ] = $bad;
			$check( 'failed' === $hide() && $available( 0 ) && $signal() && ! empty( $issues[0]['context']['reason'] ), $name );
		}
		$stock( 0 );
		$reset();
		$wrong_filter = static function ( $url ) {
			parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
			return 1 === (int) $query['limit'] ? add_query_arg( 'filter', 'archived=false;code=excluded', $url ) : $url;
		};
		$response = [ 200, $empty_filtered ];
		add_filter( 'wooms_url_get_variants', $wrong_filter );
		$hide();
		remove_filter( 'wooms_url_get_variants', $wrong_filter );
		$check( $available( 0 ) && $signal(), 'limit-dependent filter cannot authorize hiding' );
		$remote[ $uuids[0] ] = $missing;
		$guard = static function ( $product ) use ( $ids, $session ) {
			if ( $product->get_id() === $ids[0] ) {
				update_post_meta( $ids[0], 'wooms_session_id', $session );
			}
		};
		$reset();
		add_action( 'woocommerce_before_product_object_save', $guard );
		$hide();
		remove_action( 'woocommerce_before_product_object_save', $guard );
		$check( $available( 0 ) && 1 === count( $calls ), 'fresh marker during final save prevents hiding' );


		$start();
		$page( [], 0 );
		$stock( 0 );
		$stock( 1 );
		$stock( 2 );
		add_post_meta( $ids[1], 'wooms_id', $uuids[1] );
		update_post_meta( $ids[2], 'wooms_id', 'malformed' );
		$reset();
		$hide();
		$check( ! $available( 0 ) && $available( 1 ) && $available( 2 ) && $signal() && 1 === count( $calls )
			&& ! empty( $issues[0]['context']['reason'] ), 'bad links isolated before HTTP' );
		$reset();
		$hide();
		$check( ! $issues && ! $calls, 'unchanged invalid links do not alert again' );
		update_post_meta( $ids[3], 'wooms_id', 'another-malformed-link' );
		$stock( 3 );
		$reset();
		$hide();
		$check( $signal() && ! $calls, 'changed invalid-link set alerts again' );
		update_post_meta( $ids[3], 'wooms_id', $uuids[3] );
		$stock( 3, 7, false );
		delete_post_meta( $ids[1], 'wooms_id' );
		add_post_meta( $ids[1], 'wooms_id', $uuids[1] );
		update_post_meta( $ids[2], 'wooms_id', $uuids[2] );
		$stock( 1, 7, false );
		$stock( 2, 7, false );
		$stock( 0 );
		delete_post_meta( $ids[0], 'wooms_session_id' );
		$reset();
		$hide();
		$check( ! $available( 0 ) && 1 === count( $calls ) && $signal(), 'absent marker still needs direct evidence' );

		$stock( 0 );
		$start();
		$page( [], 0 );
		$remote = [];
		$reset();
		$hide();
		$first_notice = $signal( 'api_variations_present' );
		$reset();
		$hide();
		$check( $first_notice && ! $issues && $available( 0 ), 'unchanged present set deduplicated' );

		$stock( 0 );
		$stock( 1 );
		$complete();
		$remote[ $uuids[0] ] = $remote[ $uuids[1] ] = $missing;
		$expire = static fn( $pre, $args, $url ) => str_ends_with( $url, $uuids[1] ) ? new WP_Error( 'wooms_presence_budget' ) : $pre;
		$defer = static function () use ( $expire, $hide, $pending, $hider ) {
			add_filter( 'pre_http_request', $expire, PHP_INT_MAX, 3 );
			$hide();
			remove_filter( 'pre_http_request', $expire, PHP_INT_MAX );
			return $pending( $hider );
		};
		$next = $defer();
		$check( 1 === count( $next ) && $available( 0 ) && $available( 1 ) && ! $issues, 'budget defers before any write' );
		$calls = [];
		unset( $remote[ $uuids[0] ] ); // Restored between the two AS actions.
		delete_option( 'wooms_variations_present_set' );
		$execute( $next[0] ?? 0 );
		foreach ( $pending( $hider ) as $continuation ) {
			$execute( $continuation );
		}
		$check( 2 === count( $calls ) && $available( 0 ) && ! $available( 1 ) && $signal( 'api_variations_present' ),
			'resume rechecks restored UUID before writing' );
		$remote[ $uuids[0] ] = $missing;
		$stock( 0 );
		$stock( 1 );
		$reset();
		$next = $defer();
		delete_transient( 'wooms_variations_evidence' );
		$check( 'failed' === $execute( $next[0] ?? 0 ) && $available( 0 ) && $available( 1 )
			&& $signal() && 'wooms_evidence_expired' === $issues[0]['context']['reason'], 'lost continuation reported' );
		$stock( 0 );
		$stock( 1, 7, false );
		$remote = [];
		$start();
		delete_post_meta( $ids[0], 'wooms_session_id' );
		$deny_marker = static function ( $ok, $id, $key ) {
			return 'wooms_session_id' === $key ? false : $ok;
		};
		add_filter( 'add_post_metadata', $deny_marker, 10, 3 );
		$page( [ $rows[0] ], 1 );
		remove_filter( 'add_post_metadata', $deny_marker, 10 );
		$page( [], 1 );
		$check( ! get_option( 'wooms_variations_completed' ) && $signal() && ! get_post_meta( $ids[0], 'wooms_session_id', true ), 'failed marker insert' );

		$start();
		$page( [ $rows[0] ], 2 );
		$page( [ $rows[0] ], 2 );
		$page( [], 2 );
		$check( ! get_option( 'wooms_variations_completed' ) && $signal(), 'repeated variation ID on second page' );

		foreach ( [ 'legacy conflict', 'multiple owners' ] as $case ) {
			$start();
			$new = wp_generate_uuid4();
			$item = $rows[3];
			$item['id'] = $new;
			$item['meta']['href'] = WooMS\get_api_url( 'entity/variant/' . $new );
			if ( 'legacy conflict' === $case ) {
				add_post_meta( $ids[3], 'wooms_id_' . $new, 1 );
			} else {
				update_post_meta( $ids[3], 'wooms_id', $new );
				update_post_meta( $ids[4], 'wooms_id', $new );
			}
			$page( [ $item ], 1 );
			$page( [], 1 );
			$check( ! get_option( 'wooms_variations_completed' ) && $signal()
				&& 10 === (int) wc_get_product( $ids[3] )->get_price() && 10 === (int) wc_get_product( $ids[4] )->get_price(), $case );
			delete_post_meta( $ids[3], 'wooms_id_' . $new );
			foreach ( [ 3, 4 ] as $i ) {
				update_post_meta( $ids[ $i ], 'wooms_id', $uuids[ $i ] );
			}
		}
		$reset();
		$explode = static function ( $pre, $time, $name ) use ( $hook ) {
			if ( $name === $hook ) {
				throw new LogicException( 'injected AS failure' );
			}
			return $pre;
		};
		add_filter( 'pre_as_schedule_single_action', $explode, 10, 3 );
		ob_start();
		ProductVariable::start_manually();
		$notice = ob_get_clean();
		remove_filter( 'pre_as_schedule_single_action', $explode, 10 );
		$check( $signal() && str_contains( $notice, 'notice-error' ), 'scheduler exception is handled in admin' );

		foreach ( [ 'uppercase', 'legacy' ] as $case ) {
			$start();
			if ( 'legacy' === $case ) {
				delete_post_meta( $ids[2], 'wooms_id' );
				add_post_meta( $ids[2], 'wooms_id_' . $uuids[2], 1 );
			} else {
				update_post_meta( $ids[2], 'wooms_id', strtoupper( $uuids[2] ) );
			}
			$page( [ $rows[2] ], 1 );
			$check( 'complete' === $page( [], 1 ) && get_option( 'wooms_variations_completed' ) && ! $issues, "$case link retained" );
		}

		$reset();
		update_option( 'wooms_enable_webhooks', 1 );
		$order = wc_create_order();
		$order_uuid = wp_generate_uuid4();
		$order->update_meta_data( 'wooms_id', $order_uuid );
		$order->save();
		// Simulate a later independent webhook, not the callback of our own WC save.
		$order->delete_meta_data( 'lock_callback_update' );
		$order->save_meta_data();
		$response = [ 503, [ 'errors' => [ [ 'code' => 5000 ] ] ] ];
		$webhook = 'wooms_process_order_webhook';
		$id = as_schedule_single_action( time(), $webhook, [ $order->get_id(), $order_uuid, wp_generate_uuid4(), 0 ], 'WooMS' );
		$check( 'failed' === $execute( $id ) && 1 === count( $pending( $webhook ) ) && $signal( 'webhook_retry_scheduled' )
			&& 503 === ( $issues[0]['context']['http_status'] ?? null ), 'one notification for webhook 503 and retry' );

	} elseif ( empty( $argv[2] ) ) {
		$complete();
		foreach ( ['query', 'pre_as_schedule_single_action'] as $tag ) {
			$attempts = 0;
			$fault = static function ( $value, $time = null, $name = null ) use ( $hider, &$attempts ) {
				if ( $name === $hider ) {
					++$attempts;
					return 0;
				}
				if ( $name === null && str_starts_with( ltrim( $value ), 'SELECT' ) && str_contains( $value, $hider ) ) {
					++$attempts;
					throw new RuntimeException( 'injected AS store exception' );
				}
				return $value;
			};
			add_filter( $tag, $fault, 10, 3 );
			$error = null;
			try {
				VariationsHider::add_schedule_hook();
				VariationsHider::add_schedule_hook();
			} catch ( RuntimeException $error ) {
			} finally {
				remove_filter( $tag, $fault );
			}
			$check( ! $error && 1 === $attempts && $signal(), "hider init $tag failure is bounded" );
			$reset();
		}

		$stock( 0 );
		$start();
		$drop = static function ( $value, $mid, $new, $key ) {
			return 'wooms_session_id' === $key ? false : $value;
		};
		add_filter( 'update_post_metadata_by_mid', $drop, 10, 4 );
		$page( [ $rows[0] ], 1 );
		remove_filter( 'update_post_metadata_by_mid', $drop, 10 );
		$page( [], 1 );
		$hide();
		$check( 'old' === get_post_meta( $ids[0], 'wooms_session_id', true ) && 99 === (int) wc_get_product( $ids[0] )->get_price()
			&& $available( 0 ) && $signal(), 'successful save with lost session marker' );

		$complete();
		$late = static function () { throw new RuntimeException( 'injected save failure' ); };

		$remote[ $uuids[0] ] = $missing;
		$remote[ $uuids[1] ] = [ 503, [] ];
		$stock( 0 );
		$stock( 1 );
		$reset();
		$status = $hide();
		$check( 'failed' === $status && $available( 0 ) && $available( 1 ) && $signal() && get_transient( $pause ),
			'second lookup fails before first save' );

		$remote[ $uuids[1] ] = [ 200, [ 'id' => $uuids[1], 'meta' => $entity_meta( 'variant', $uuids[1] ), 'archived' => true ] ];
		$stock( 0 );
		$stock( 1 );
		$reset();
		$status = $hide();
		$check( 'complete' === $status && ! wc_get_product( $ids[0] )->is_in_stock() && ! wc_get_product( $ids[1] )->is_in_stock()
			&& 2 === count( $calls ) && ! $issues, 'not found and archived' );

		$stock( 0 );
		$stock( 1 );
		$reset();
		unset( $remote[ $uuids[1] ] );
		$hide();
		$check( ! wc_get_product( $ids[0] )->is_in_stock() && $available( 1 ) && $signal( 'api_variations_present' ),
			'only absent member of mixed response is hidden' );

		$stock( 0 );
		$stock( 1, 7, false );
		$reset();
		$during_http = static function () use ( $ids ) {
			update_post_meta( $ids[0], 'wooms_id', wp_generate_uuid4() );
		};
		$hide();
		$check( $available( 0 ), 'changed link cannot inherit evidence' );
		update_post_meta( $ids[0], 'wooms_id', $uuids[0] );

		$reset();
		$remote = [];
		$filter = static function ( $filters ) { $filters[] = 'name~example'; return $filters; };
		add_filter( 'wooms_url_get_variants_filter', $filter );
		$complete();
		$response = [ 200, $empty_filtered ];
		$hide();
		remove_filter( 'wooms_url_get_variants_filter', $filter );
		$check( ! wc_get_product( $ids[0] )->is_in_stock() && 2 === count( $calls ) && ! $issues, 'filtered out by exact ID' );
		$remote[ $uuids[0] ] = $missing;
		$remote[ $uuids[1] ] = $missing;
		$stock( 0 );
		$stock( 1, 0, true, 'yes' );
		$reset();
		$status = $hide();
		$check( 'failed' === $status && $available( 0 ) && $signal() && 'yes' === wc_get_product( $ids[1] )->get_backorders(), 'backorders block the entire pass' );

		$stock( 1, 7, false );
		foreach ( [
			'woocommerce_before_product_object_save' => $late,
			'update_post_metadata' => static function ( $ok, $id, $key ) {
				return '_stock_status' === $key ? false : $ok;
			},
		] as $tag => $fault ) {
			$stock( 0 );
			$reset();
			add_filter( $tag, $fault, 10, 3 );
			$status = $hide();
			remove_filter( $tag, $fault );
			VariationsHider::add_schedule_hook();
			$check( 'failed' === $status && $signal() && ! $pending( $hider )
				&& ( $issues[0]['context']['variation_id'] ?? 0 ) === $ids[0], "save failure through $tag" );
		}

		$create();
		foreach ( $ids as $i => $id ) {
			$stock( $i, $i < 5 ? 0 : 7 );
		}
		$remote[ $uuids[5] ] = $missing;
		$reset();
		$hide();
		$check( 1 === count( $calls ) && ! $available( 5 ) && ! $issues, 'five hidden do not consume transition limit' );

		$stock( 0, 7, false );
		$stock( 1, 7, false );
		$start();
		foreach ( $ids as $i => $id ) {
			$stock( $i );
		}
		$remote = [ $uuids[5] => $missing ];
		$page( [], 0 );
		$reset();
		$hide();
		$check( ! $available( 5 ) && $available( 0 ) && 6 === count( $calls ) && $signal( 'api_variations_present' ),
			'five present plus one absent only use one transition' );

		$start();
		$during_http = static function () {
			ProductVariable::set_wait();
			WooMS\Products\set_state( 'session_id', 'other' );
		};
		$page( [ $rows[3] ], 1 );
		$during_http = null;
		$check( 10 === (int) wc_get_product( $ids[3] )->get_price() && ! $issues && ! $pending( $hook ), 'run change in HTTP' );
		WooMS\Products\set_state( 'session_id', $session );

		$start();
		$attempts = 0;
		$once = static function ( $pre, $time, $name ) use ( $hook, &$attempts ) {
			return $hook === $name && 1 === ++$attempts ? 0 : $pre;
		};
		add_filter( 'pre_as_schedule_single_action', $once, 10, 3 );
		add_filter( 'wooms_variation_save', $late );
		$page( [ $rows[0] ], 2 );
		remove_filter( 'wooms_variation_save', $late );
		remove_filter( 'pre_as_schedule_single_action', $once, 10 );
		$check( 2 === $attempts && 1 === count( $pending( $hook ) )
			&& [ 'api_variations_incomplete', 'api_variations_queue_failed' ] === array_column( $issues, 'code' ),
			'row failure does not suppress enqueue failure' );
		$page( [ $rows[1] ], 2 );
		$failed = $page( [], 2 );
		$check( 'failed' === $failed && 99 === (int) wc_get_product( $ids[1] )->get_price()
			&& ! get_option( 'wooms_variations_completed' ) && 2 === count( $issues ),
			'row save failure permits the next page without a successful finish' );

		$start();
		$failed_delete = static fn( $sql ) => str_starts_with( $sql, 'DELETE' ) && str_contains( $sql, 'wooms_variations_run_id' )
			? "DELETE FROM $wpdb->options WHERE 1=0" : $sql;
		add_filter( 'query', $failed_delete );
		$during_http = [ ProductVariable::class, 'set_wait' ];
		$status = $page( [ $rows[3] ], 1 );
		remove_filter( 'query', $failed_delete );
		$check( 'failed' === $status && 10 === (int) wc_get_product( $ids[3] )->get_price()
			&& $signal() && 'stop' === $issues[0]['context']['phase'], 'failed run invalidation' );
		$start();
		$response = [ 200, [ 'rows' => [] ] ];
		$job = $pending( $hook )[0];
		$check( 'failed' === $execute( $job ) && $signal( 'api_variations_incomplete' ) && ! get_option( 'wooms_variations_completed' )
			&& (int) $job === $issues[0]['context']['action_id'], 'missing meta, one incident with action ID' );

		foreach ( [ 'start', 'continue', 'permanent' ] as $case ) {
			if ( 'start' !== $case ) {
				$start();
			}
			$attempts = 0;
			$reject = static function ( $pre, $time, $name ) use ( $case, $hook, &$attempts ) {
				if ( $hook === $name && ( 1 === ++$attempts || 'permanent' === $case ) ) {
					return 0;
				}
				return $pre;
			};
			add_filter( 'pre_as_schedule_single_action', $reject, 10, 3 );
			if ( 'start' === $case ) {
				$start();
			} else {
				$status = $page( [ $rows[0] ], 1 );
			}
			remove_filter( 'pre_as_schedule_single_action', $reject, 10 );
			$ok = 'permanent' === $case ? 'failed' === $status && ! $pending( $hook ) : 1 === count( $pending( $hook ) );
			if ( $ok && 'permanent' !== $case ) {
				$ok = 'complete' === $page( [], 'start' === $case ? 0 : 1 ) && get_option( 'wooms_variations_completed' );
			}
			$check( $ok && 2 === $attempts && $signal( 'api_variations_queue_failed' )
				&& ( 'start' === $case ? 1 : 2 ) === $issues[0]['context']['page'], "enqueue $case" );
		}

		$reset();
		$products = WooMS\Products\HOOK_NAME;
		$during_http = static function () use ( $products ) {
			WooMS\Products\set_state( 'session_id', 'next' );
			do_action( 'wooms_main_walker_started' );
			as_schedule_single_action( time(), $products, [ [ 'session_id' => 'next' ] ], 'WooMS' );
		};
		$response = [ 200, [ 'meta' => [ 'size' => 0 ], 'rows' => [] ] ];
		$job = as_schedule_single_action( time(), $products, [ [
			'session_id' => $session, 'query_arg' => [ 'offset' => 1, 'limit' => 1 ],
		] ], 'WooMS' );
		$execute( $job );
		$during_http = null;
		$check( 1 === count( $pending( $products ) ) && ! $pending( $hook ), 'late Products cannot finish newer session' );
		as_unschedule_all_actions( $products );
		as_unschedule_all_actions( $hook );

		WooMS\Products\set_state( [ 'session_id' => null, 'stop_manual' => 1 ] );
		$reset();
		try {
			do_action( 'woomss_tool_actions_wooms_import_variations_manual_start' );
		} catch ( LogicException $redirect ) {
			$check( 'redirect' === $redirect->getMessage(), 'manual start redirects' );
		}
		$finish = did_action( 'wooms_wakler_variations_finish' );
		$page( [ $rows[2] ], 1 );
		$page( [], 1 );
		$check( 99 === (int) wc_get_product( $ids[2] )->get_price() && ! get_option( 'wooms_variations_completed' )
			&& $finish === did_action( 'wooms_wakler_variations_finish' ) && ! $issues, 'manual import after Products stop, no cleanup' );

	} else {
		$products = WooMS\Products\HOOK_NAME;
		define( 'TLST_WOOMS_CLEANUP_DELETE', true );
		require $argv[2];
		// Isolate the cleanup worker. The unmodified 031cc3f subscribers run in variations-finish.php.
		foreach ( [ 'get_similar_products_by_title', 'recalculate_all_discounts_and_custom_fields' ] as $callback ) {
			remove_action( 'wooms_wakler_variations_finish', $callback );
		}
		foreach ( [ 'wooms_wakler_variations_finish', 'wooms_main_walker_finish' ] as $event ) {
			remove_action( $event, 'syncTlstGenderProductCategories', 50 );
		}
		$probe = new WC_Product_Simple();
		$target = wp_generate_uuid4();
		$probe->set_name( 'Cleanup candidate' );
		$probe->update_meta_data( 'wooms_id', $target );
		$probe->update_meta_data( 'wooms_meta', [ 'type' => 'product', 'href' => WooMS\get_api_url( 'entity/product/' . $target ) ] );
		$probe->update_meta_data( 'wooms_session_id', 'old' );
		$probe_id = $probe->save();
		$filter = static function ( $filters ) { $filters[] = 'name~example'; return $filters; };
		add_filter( 'wooms_url_get_products_filters', $filter );
		foreach ( [ 'forbidden 1021', 'variant 1021', 'present' ] as $case ) {
			WooMS\Products\set_state( [ 'session_id' => $session ] );
			$reset();
			$text = $case === 'forbidden 1021' ? 'Доступ запрещён: неверная аутентификация'
				: "Объект с типом ‘variant’ и идентификатором ‘{$target}’ не найден";
			$remote = $case === 'present' ? [] : [ $target => wooms_fixture_not_found( 'product', $target, [ 'error' => $text ] ) ];
			$response = static function ( $url ) use ( $target, $entity_meta ) {
				parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$entity = basename( wp_parse_url( $url, PHP_URL_PATH ) );
				$limit = (int) $query['limit'];
				$items = $limit === 1 ? [ [
					'id' => $target, 'archived' => false, 'meta' => $entity_meta( 'product', $target ),
				] ] : [];
				return [ 200, [ 'meta' => $entity_meta( $entity ) + [ 'size' => count( $items ), 'offset' => 0, 'limit' => $limit ], 'rows' => $items ] ];
			};
			$source = as_schedule_single_action( time(), $products, [ [
				'session_id' => $session, 'query_arg' => [ 'offset' => 0, 'limit' => 20 ],
			] ], 'WooMS' );
			$execute( $source );
			$execute( $pending( $hook )[0] ?? 0 );
			do_action( 'action_scheduler_after_process_queue' );
			$jobs = $pending( TLST_WOOMS_DELETE_PRODUCTS_HOOK );
			$execute( $jobs[0] ?? 0 );
			$check( count( $jobs ) === 1 && get_post( $probe_id ) && $signal( 'present' === $case ? 'api_cleanup_present' : 'api_cleanup_failed' )
				&& count( $ids ) === count( array_filter( array_map( 'get_post', $ids ) ) ), "theme cleanup: $case" );
		}
		remove_filter( 'wooms_url_get_products_filters', $filter );
	}
} finally {
	WC_Post_Data::do_deferred_product_sync();
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

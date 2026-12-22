<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

class VariationsHider {
	private const HOOK = 'wooms_cron_variations_hiding';
	private const PAUSE = 'wooms_variations_hiding_pause';
	private const CHECKPOINT = 'wooms_variations_evidence';

	public static function init() {
		add_action( self::HOOK, [ __CLASS__, 'walker' ] );
		add_action( 'wooms_wakler_variations_finish', [ __CLASS__, 'reset_after_finish_parent_walker' ] );
		add_action( 'init', [ __CLASS__, 'add_schedule_hook' ] );
	}

	public static function get_session() {
		return Products\get_session_id() ?: false;
	}

	private static function completed_run( $resume = false ) {
		if ( ! ProductVariable::is_enable() || ! self::get_session() || ( ! $resume && get_transient( self::PAUSE ) )
			|| get_transient( 'wooms_start_timestamp' ) || get_transient( 'wooms_variant_start_timestamp' ) ) {
			return false;
		}
		$run = get_option( 'wooms_variations_completed' );
		return ProductVariable::is_current_run( $run ) ? $run : false;
	}

	public static function add_schedule_hook() {
		$run = self::completed_run();
		if ( ! $run ) return;
		try {
			if ( as_has_scheduled_action( self::HOOK )
				|| as_schedule_single_action( time() + 60, self::HOOK, [], 'WooMS', true )
				|| as_has_scheduled_action( self::HOOK ) ) return;
		} catch ( \Throwable $error ) {
			// A store exception follows the same pause and notification path as a refused enqueue.
		}
		set_transient( self::PAUSE, 1, HOUR_IN_SECONDS );
		IntegrationDiagnostics::hiding_failure( [ 'run_id' => $run['run_id'], 'phase' => 'enqueue' ] );
	}

	public static function reset_after_finish_parent_walker() {
		delete_transient( self::PAUSE );
	}

	private static function pause() {
		if ( ! set_transient( self::PAUSE, 1, HOUR_IN_SECONDS ) && ! get_transient( self::PAUSE ) ) {
			throw new \RuntimeException( 'wooms_hider_pause_failed' );
		}
	}

	/** Read identity, marker and availability from the database, before the provider request. */
	private static function links( $id = 0 ) {
		global $wpdb;
		$one = $id ? $wpdb->prepare( ' AND p.ID = %d', $id ) : '';
		$rows = $wpdb->get_results(
			"SELECT p.ID, MAX(link.meta_value) AS uuid, COUNT(DISTINCT link.meta_id) AS links,
			        MAX(CASE WHEN m.meta_key = 'wooms_session_id' THEN m.meta_value END) AS marker,
			        COUNT(DISTINCT CASE WHEN m.meta_key = 'wooms_session_id' THEN m.meta_id END) AS markers,
			        MAX(CASE WHEN m.meta_key = '_stock_status' THEN m.meta_value END) AS stock_status,
			        MAX(CASE WHEN m.meta_key = '_manage_stock' THEN m.meta_value END) AS managed,
			        MAX(CASE WHEN m.meta_key = '_stock' THEN m.meta_value END) AS qty
			 FROM $wpdb->postmeta link JOIN $wpdb->posts p ON p.ID = link.post_id
			 LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID
			 AND m.meta_key IN ('wooms_session_id','_stock_status','_manage_stock','_stock')
			 WHERE link.meta_key = 'wooms_id' AND p.post_type = 'product_variation'
			 AND p.post_status = 'publish' $one GROUP BY p.ID ORDER BY p.ID",
			OBJECT_K
		);
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'wooms_link_read_failed' );
		}
		return $rows;
	}

	private static function candidates( $run, $report = true ) {
		$linked = self::links();
		$owners = array_count_values( array_map( 'strtolower', wp_list_pluck( $linked, 'uuid' ) ) );
		$stale = $invalid = [];
		foreach ( $linked as $id => $row ) {
			if ( 1 !== (int) $row->links || ! wp_is_uuid( $row->uuid ) || $owners[ strtolower( $row->uuid ) ] > 1 || $row->markers > 1 ) {
				$invalid['wooms_invalid_link'][] = $id;
				continue;
			}
			if ( $row->marker === $run['session_id'] || ( 'outofstock' === $row->stock_status
				&& ( 'yes' !== $row->managed || '0' === $row->qty ) ) ) {
				continue;
			}
			if ( ! $row->markers ) {
				$invalid['wooms_missing_marker'][] = $id;
			}
			$stale[ $id ] = [ 'uuid' => $row->uuid, 'marker' => $row->marker, 'status' => $row->stock_status ];
		}
		if ( $report ) {
			foreach ( [ 'wooms_invalid_link', 'wooms_missing_marker' ] as $reason ) {
				IntegrationDiagnostics::stable_issue( $reason, $invalid[ $reason ] ?? [], [ 'run_id' => $run['run_id'] ] );
			}
		}
		return [ count( $linked ), $stale ];
	}

	public static function walker( $token = '' ) {
		$run = self::completed_run( (bool) $token );
		if ( ! $run || ( $token && ( $token['run_id'] ?? null ) !== $run['run_id'] ) ) {
			return;
		}
		$context = [ 'run_id' => $run['run_id'], 'phase' => 'selection', 'count' => 0 ];
		try {
			if ( ! $token ) {
				self::pause();
			}
			[ $total, $stale ] = self::candidates( $run, ! $token );
			$context['expected'] = count( $stale );
			$limit = max( 5, intdiv( $total, 5 ) );
			$context['total'] = $total;
			if ( $stale ) {
				$context['phase'] = 'lookup';
				if ( ! self::verify_group( $run, $stale, $limit, $token, $context ) ) {
					return;
				}
			} else {
				IntegrationDiagnostics::stable_issue( 'present', [] );
			}
			do_action( 'wooms_logger', __CLASS__, sprintf(
				'Скрытие вариаций завершено. Сессия %s, кандидатов %d из %d, изменено %d.',
				$run['session_id'], count( $stale ), $total, $context['count']
			) );
		} catch ( \Throwable $error ) {
			$context['reason'] = preg_match( '/^wooms_[a-z0-9_]{1,60}$/D', $error->getMessage() )
				? $error->getMessage() : 'wooms_hiding_' . $context['phase'];
			IntegrationDiagnostics::hiding_failure( $context );
			throw new \RuntimeException( 'WooMS variation hiding failed: ' . $context['phase'], 0, $error );
		}
	}

	/** A continuation can skip known live IDs, never authorize a stock change. */
	private static function verify_group( $run, $stale, $limit, $token, &$context ) {
		$filter = catalog_url( 'variant', [ 'offset' => 0, 'limit' => 1 ] );
		$key = static function ( $links ) use ( $run, $filter ) {
			return hash( 'sha256', serialize( [ $run, $links, $filter ] ) );
		};
		$state = $token ? get_transient( self::CHECKPOINT ) : [
			'key' => $key( $stale ), 'present' => [], 'cursor' => 0, 'size' => 8, 'retries' => 0,
		];
		if ( ! $state || ! isset( $state['cursor'] ) ) {
			throw new \RuntimeException( 'wooms_evidence_expired' );
		}
		if ( ( $token && $token['id'] !== $state['token'] ) || $state['key'] !== $key( $stale ) ) {
			return false;
		}
		// Above the threshold, first count real transitions without writing. Once
		// the remaining upper bound is safe, fetch each write group afresh.
		$remaining = array_diff_key( $stale, $state['present'] );
		$screen = count( $remaining ) > $limit;
		$group = array_slice( $screen ? $stale : $remaining, $screen ? $state['cursor'] : 0, $state['size'], true );
		$result = absent_in_moysklad( 'variant', array_column( $group, 'uuid' ) );
		if ( is_wp_error( $result ) ) {
			$context['http_status'] = $result->get_error_data()['http_status'] ?? null;
			if ( 'wooms_presence_budget' !== $result->get_error_code() || ++$state['retries'] > 4 ) {
				throw new \RuntimeException( $result->get_error_code() );
			}
			$state['size'] = max( 1, intdiv( $state['size'], 2 ) );
		} else {
			if ( $filter !== catalog_url( 'variant', [ 'offset' => 0, 'limit' => 1 ] )
				|| ! ProductVariable::is_current_run( $run, true, true )
				|| $stale !== self::candidates( $run, false )[1] ) {
				do_action( 'wooms_logger', __CLASS__, 'После проверки изменились связи, фильтр или сессия. Скрытие пропущено.' );
				return false;
			}
			if ( in_array( 'filtered_out', $result['absent'], true )
				&& ( $run['predicate'] ?? null ) !== hash( 'sha256', serialize( CatalogPages::predicate( request_url( $filter ) ) ) ) ) {
				throw new \RuntimeException( 'wooms_filter_changed' );
			}
			foreach ( $group as $id => $link ) {
				if ( in_array( $link['uuid'], $result['present'], true ) ) {
					$state['present'][ $id ] = $link['uuid'];
				}
			}
			if ( $screen ) {
				$state['cursor'] += count( $group );
				$confirmed = $state['cursor'] - count( $state['present'] );
				if ( $confirmed > $limit ) {
					IntegrationDiagnostics::record_variations_hiding_threshold( $confirmed, $context['total'], $limit );
					return false;
				}
			}
			if ( count( $stale ) - count( $state['present'] ) <= $limit ) {
				self::hide_absent( $group, $result['absent'], $run, $context );
				$stale = array_diff_key( $stale, array_diff_key( $group, $state['present'] ) );
				if ( ! array_diff_key( $stale, $state['present'] ) ) {
					if ( $token ) {
						delete_transient( self::CHECKPOINT );
					}
					IntegrationDiagnostics::stable_issue( 'present', $state['present'], $context );
					return true;
				}
			}
		}
		$context['phase'] = 'enqueue';
		$state['key'] = $key( $stale );
		$state['token'] = wp_generate_uuid4();
		if ( ! set_transient( self::CHECKPOINT, $state, 120 )
			|| ! as_schedule_single_action( time() + 3, self::HOOK, [ [ 'id' => $state['token'], 'run_id' => $run['run_id'] ] ], 'WooMS' ) ) {
			throw new \RuntimeException( 'wooms_evidence_resume_failed' );
		}
		return false;
	}

	private static function hide_absent( $stale, $absent, $run, &$context ) {
		$changes = [];
		$context['phase'] = 'policy';
		foreach ( $stale as $id => $link ) {
			if ( ! isset( $absent[ $link['uuid'] ] ) ) {
				continue;
			}
			$context['variation_id'] = $id;
			$variation = wc_get_product( $id );
			if ( ! $variation instanceof \WC_Product_Variation ) {
				throw new \RuntimeException( 'wooms_variation_missing' );
			}
			if ( $variation->get_manage_stock( 'edit' ) ) {
				$variation->set_stock_quantity( 0 );
			}
			$variation->set_stock_status( 'outofstock' );
			$variation->validate_props();
			if ( 'outofstock' !== $variation->get_stock_status( 'edit' ) ) {
				throw new \RuntimeException( 'wooms_variation_policy' );
			}
			$changes[ $id ] = $variation;
		}

		$context['phase'] = 'save';
		foreach ( $changes as $id => $variation ) {
			$context['variation_id'] = $id;
			$link = $stale[ $id ];
			$guard = static function ( $product ) use ( $id, $link ) {
				$current = self::links( $id )[ $id ] ?? null;
				if ( ! $current || 1 !== (int) $current->links || $current->markers > 1
					|| $current->uuid !== $link['uuid'] || $current->marker !== $link['marker'] || $current->stock_status !== $link['status']
					|| $product->get_id() !== $id || 'publish' !== $product->get_status( 'edit' )
					|| $product->get_meta( 'wooms_id' ) !== $link['uuid'] ) {
					throw new \RuntimeException( 'wooms_variation_link_changed' );
				}
			};
			ProductVariable::with_variation_lock( $link['uuid'], static function () use ( $variation, $run, $guard, $id, $context ) {
				if ( ! ProductVariable::save_in_run( $variation, $run, $guard ) ) {
					throw new \RuntimeException( 'wooms_stock_write_failed' );
				}
				self::verify_stock( $id, $context );
			} );
			++$context['count'];
			do_action( 'wooms_logger', __CLASS__, sprintf( 'Скрытие вариации %d (%s)', $id, $absent[ $link['uuid'] ] ) );
		}
	}
	private static function verify_stock( $id, $context ) {
		global $wpdb;
		$row = self::links( $id )[ $id ] ?? null;
		$managed = $row && 'yes' === $row->managed;
		if ( ! $row || 'outofstock' !== $row->stock_status || ( $managed && '0' !== $row->qty ) ) {
			throw new \RuntimeException( 'wooms_stock_write_failed' );
		}
		$sql = $wpdb->prepare( "SELECT product_id FROM $wpdb->wc_product_meta_lookup
			WHERE product_id = %d AND stock_status = %s AND stock_quantity " . ( $managed ? '= 0' : 'IS NULL' ), $id, $row->stock_status );
		if ( $wpdb->get_var( $sql ) ) return;
		if ( $wpdb->last_error ) throw new \RuntimeException( 'wooms_lookup_read_failed' );

		// WC caches the attempted REPLACE even when the database rejected it.
		$store = new class extends \WC_Product_Variation_Data_Store_CPT {
			public function rebuild( $id ) {
				wp_cache_delete( 'lookup_table', 'object_' . $id );
				$this->update_lookup_table( $id, 'wc_product_meta_lookup' );
			}
		};
		$store->rebuild( $id );
		if ( ! $wpdb->get_var( $sql ) ) throw new \RuntimeException( 'wooms_lookup_repair_failed' );
		IntegrationDiagnostics::lookup_repaired( $context );
	}

}

VariationsHider::init();

<?php

namespace WooMS;

use function WooMS\request;

// Exit if accessed directly
defined( 'ABSPATH' ) || exit;

/**
 * Import variants from MoySklad
 */
class ProductVariable {

	/**
	 * Save state in DB
	 *
	 * @var string
	 */
	public static $state_transient_key = 'wooms_variables_walker_state';

	/**
	 * Hookd and key for ActionSheduler
	 *
	 * @var string
	 */
	public static $walker_hook_name = 'wooms_variables_walker_batch';

	private static $transition = [];

	public static function init() {
		add_action( 'action_scheduler_failed_execution', [ __CLASS__, 'discard_batch' ] );

		add_action( 'wooms_variables_walker_batch', [__CLASS__, 'walker'] );

		add_filter( 'wooms_product_update', array( __CLASS__, 'update_product' ), 20, 2 );

		add_filter( 'wooms_variation_save', array( __CLASS__, 'save_attributes_for_variation' ), 10, 3 );

		//Other
		add_action( 'admin_init', array( __CLASS__, 'add_settings' ), 150 );
		add_action( 'woomss_tool_actions_wooms_import_variations_manual_start', array( __CLASS__, 'start_manually' ) );
		add_action( 'woomss_tool_actions_wooms_import_variations_manual_stop', array( __CLASS__, 'stop_manually' ) );
		add_action( 'wooms_main_walker_finish', array( __CLASS__, 'reset_after_main_walker_finish' ) );
		add_action( 'wooms_main_walker_started', array( __CLASS__, 'set_wait' ) );

		add_action( 'wooms_tools_sections', array( __CLASS__, 'display_state' ), 15 );

		add_action( 'woocommerce_variation_header', array( __CLASS__, 'variation_sync_id' ), 10 );
	}


	// A manual restart can reuse the same product session. Bind even the first AS job
	// to this run so a late callback cannot undo a stop or authorize a newer session.
	private static function schedule_start( $timestamp, $manual = false ) {
		$run = [
			'session_id' => self::get_session_id(),
			'run_id'     => wp_generate_uuid4(),
		];
		if ( $manual ) {
			update_option( 'wooms_manual_variations_start', [ $run['run_id'], time() ], false );
		}
		if ( ! update_option( 'wooms_variations_run_id', $run['run_id'], true ) ) {
			IntegrationDiagnostics::variation_failure( [ 'run' => $run ], 'start', IntegrationDiagnostics::current_action_id() );
			throw new \RuntimeException( 'Cannot start WooMS variation import.' );
		}
		delete_option( 'wooms_variations_completed' );
		self::schedule_page( $timestamp, [ 'run' => $run, 'page' => 1 ], IntegrationDiagnostics::current_action_id() );
	}

	private static function schedule_page( $timestamp, $state, $action_id ) {
		$id = as_schedule_single_action( $timestamp, self::$walker_hook_name, [ $state ], 'WooMS' );
		if ( ! $id ) {
			IntegrationDiagnostics::variation_failure( $state, 'enqueue', $action_id );
			if ( ! self::is_current_run( $state['run'], true ) ) {
				return 0;
			}
			$id = as_schedule_single_action( max( $timestamp, time() + MINUTE_IN_SECONDS ), self::$walker_hook_name, [ $state ], 'WooMS' );
			if ( ! $id ) {
				throw new \RuntimeException( 'Cannot schedule WooMS variation page.' );
			}
		}
		return $id;
	}

	public static function is_current_run( $run, $fresh = false, $completed = false, $action_id = null ) {
		if ( empty( $run['run_id'] ) || ! array_key_exists( 'session_id', $run ) ) {
			return false;
		}
		if ( ! $fresh ) {
			return $run['run_id'] === get_option( 'wooms_variations_run_id' ) && $run['session_id'] === self::get_session_id();
		}
		global $wpdb;
		$interrupted = ImportRecovery::PREFIX . ( $action_id ?? IntegrationDiagnostics::current_action_id() );
		$options = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM $wpdb->options
			 WHERE option_name IN ('wooms_variations_run_id', 'wooms_products_walker_state', 'wooms_variations_completed', %s)",
			$interrupted
		), OBJECT_K );
		if ( isset( $options[ $interrupted ] ) ) {
			return false;
		}
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Cannot read WooMS variation import state.' );
		}
		$products = maybe_unserialize( $options['wooms_products_walker_state']->option_value ?? [] );
		return ( ! $completed || ( empty( $products['stop_manual'] )
			&& $run === maybe_unserialize( $options['wooms_variations_completed']->option_value ?? '' ) ) )
			&& $run['run_id'] === ( $options['wooms_variations_run_id']->option_value ?? null )
			&& $run['session_id'] === ( $products['session_id'] ?? null );
	}

	public static function remember_cleanup( $id ) {
		if ( 'tlst_wooms_delete_old_products_batch' === \ActionScheduler::store()->fetch_action( $id )->get_hook() ) {
			self::$transition['cleanup'] = $id;
		}
	}

	public static function discard_batch( $action_id ) {
		if ( ( self::$transition['action_id'] ?? null ) !== (int) $action_id ) {
			return;
		}
		$batch = self::$transition;
		self::$transition = [];
		foreach ( [ 'next', 'cleanup' ] as $key ) {
			if ( ! empty( $batch[ $key ] ) && 'pending' === \ActionScheduler::store()->get_status( $batch[ $key ] ) ) {
				\ActionScheduler::store()->cancel_action( $batch[ $key ] );
			}
		}
		if ( isset( $batch['completed'] ) && self::is_current_run( $batch['completed'], true, true, 0 ) ) {
			delete_option( 'wooms_variations_completed' );
		}
	}

	/**
	 * Walker for data variant product from MoySklad
	 */
	public static function walker( $state = [] ) {
		$run = $state['run'] ?? [];
		$action_id = IntegrationDiagnostics::current_action_id();
		$phase = 'request';
		$timing = null;
		$outcome = 'complete';

		try {
			if ( ! self::is_current_run( $run, true ) ) {
				return self::skip_stale_batch();
			}
			if ( empty( $state['query_arg'] ) ) {
				$state['count'] = 0;
				$state['query_arg'] = [
					'offset' => 0,
					'limit' => (int) apply_filters( 'wooms_variant_iteration_size', 30 ),
				];
			}

			if ( $action_id ) {
				$timing = new VariationBatchTiming( $action_id, $state );
			}
			$url = catalog_url( 'variant', $state['query_arg'] );
			do_action( 'wooms_logger', __CLASS__, sprintf( 'Вариации. Отправлен запрос: %s', $url ), $state );
			IntegrationDiagnostics::variation_request( $state );
			try {
				$data = request( $url, [], 'GET', true );
			} finally {
				IntegrationDiagnostics::variation_request( null );
			}

			if ( ! self::is_current_run( $run, true ) ) {
				$outcome = 'stale';
				return self::skip_stale_batch();
			}
			$phase = 'pagination';
			$timing?->enter( 'pagination' );
			$offset = $state['query_arg']['offset'];
			$failure = [];
			$rows = CatalogPages::accept( 'variant', $run['run_id'], $state['query_arg'], $data, $failure, $url, ! empty( $state['interruption_attempt'] ), null, $summary );
			$run['predicate'] = hash( 'sha256', serialize( CatalogPages::predicate( request_url( $url ) ) ) );
			$received = count( $data['rows'] );
			if ( $timing ) {
				$timing->received = $received;
			}
			$state['expected'] = $data['meta']['size'];
			if ( ! $received ) {
				$phase = 'processing';
				$timing?->enter( 'finish' );
				$changed = $summary['changed'] || Products\get_state( 'catalog_changed' );
				$complete = $state['count'] === $offset && empty( $state['row_failure'] );
				if ( $action_id && ! empty( $run['session_id'] ) && self::is_current_run( $run, true ) ) {
					self::$transition = [ 'action_id' => $action_id ];
					// Run the finish while AS still monitors PHP. A late exception can revoke its effects.
					add_action( 'action_scheduler_stored_action', [ __CLASS__, 'remember_cleanup' ] );
					try {
						self::walker_finish( $complete && ! $changed );
					} finally {
						remove_action( 'action_scheduler_stored_action', [ __CLASS__, 'remember_cleanup' ] );
					}
					if ( $complete && self::is_current_run( $run, true ) ) {
						$zero = $summary['zero_prices'];
						if ( Products\get_state( 'zero_prices' ) ) {
							$zero = array_merge( $zero, CatalogPages::product_zero_prices( $run['session_id'] ) );
						}
						IntegrationDiagnostics::stable_issue( 'zero_price', $zero, [ 'run_id' => $run['run_id'] ] );
						if ( $changed ) {
							ImportRecovery::catalog_changed( $run, $action_id );
							return true;
						}
						if ( ! update_option( 'wooms_variations_completed', $run, true ) && get_option( 'wooms_variations_completed' ) !== $run ) {
							throw new \RuntimeException( 'Cannot confirm WooMS variation import.' );
						}
						self::$transition['completed'] = $run;
					}
				}
				if ( ! $complete ) {
					if ( ! empty( $state['row_failure'] ) ) IntegrationDiagnostics::mark_action_reported();
					throw new \RuntimeException( 'WooMS variation import has failed rows.' );
				}
				return true;
			}

			$phase = 'processing';
			$timing?->enter( 'processing' );
			$count_before = $state['count'];
			$state['count'] += self::process_batch_rows( $rows, $run, $failure, $timing ) + ( $summary['shifted'] ?? 0 );
			if ( ! self::is_current_run( $run, true ) ) {
				$outcome = 'stale';
				return self::skip_stale_batch();
			}
			if ( $state['count'] - $count_before < $received ) {
				$outcome = 'row_failure';
				$state['row_failure'] = true;
				IntegrationDiagnostics::variation_failure( $state + $failure, $phase, $action_id );
			}
			$state['query_arg']['offset'] += $received;
			$timing?->enter( 'batch_end' );
			do_action( 'wooms_variations_batch_end' );

			if ( $action_id && self::is_current_run( $run, true ) ) {
				$timing?->enter( 'enqueue' );
				unset( $state['interruption_attempt'], $state['transport_retry'] );
				$state['page'] = ( $state['page'] ?? 1 ) + 1;
				self::$transition = [ 'action_id' => $action_id, 'next' => self::schedule_page( time(), $state, $action_id ) ];
			}
			return true;
		} catch ( \Throwable $error ) {
			$outcome = 'failed';
			if ( 'pagination' === $phase || ( ! empty( $state['row_failure'] ) && 0 === ( $received ?? null ) ) ) {
				ImportRecovery::page_failed( self::$walker_hook_name, IntegrationDiagnostics::page_retry_after() );
			}
			$state['reason'] = IntegrationDiagnostics::catalog_reason( $error, $state['reason'] ?? null );
			IntegrationDiagnostics::variation_failure( $state, $phase, $action_id );
			throw new \RuntimeException( 'WooMS variation import failed: ' . $phase, 0, $error );
		} finally {
			$timing?->finish( $outcome );
		}
	}

	private static function skip_stale_batch() {
		wc_get_logger()->info( 'Пропущено устаревшее или остановленное задание вариаций.', [
			'source' => IntegrationDiagnostics::LOG_SOURCE,
			'action_id' => IntegrationDiagnostics::current_action_id(),
		] );
		return false;
	}

	public static function process_rows( $rows, $run = null, &$failure = [] ) {
		return self::process_batch_rows( $rows, $run, $failure, null );
	}

	private static function process_batch_rows( $rows, $run, &$failure, ?VariationBatchTiming $timing ) {
		$links = self::batch_links( $rows );
		$count = 0;
		$saved = $updates = $options = [];
		// With custom attribute filters, preserve their per-row input and order.
		$batch = ! has_filter( 'wooms_product_attributes' ) && ! has_filter( 'wooms_product_attribute_save_values' );
		foreach ( $rows as $row ) {
			$uuid = $row['id'] ?? null;
			$href = $row['product']['meta']['href'] ?? null;
			if ( ( $row['meta']['type'] ?? null ) !== 'variant' || ! is_string( $uuid ) || ! $uuid || ! is_string( $href ) || ! $href ) {
				$failure = $failure ?: [ 'reason' => 'wooms_variant_invalid' ];
				continue;
			}
			$id = strtolower( $uuid );
			$parent = strtolower( Helper::product_uuid( $href ) );
			$product_id = $links[ $parent ]['product'] ?? 0;
			$variation_id = $links[ $id ]['children'][ $product_id ] ?? 0;
			if ( ! empty( $links[ $id ]['conflict'] ) || ! empty( $links[ $parent ]['conflict'] )
				|| ( ! $variation_id && isset( $links[ $id ] ) ) ) {
				$failure = $failure ?: [ 'reason' => 'wooms_link_conflict', 'row_uuid' => $id ];
				continue;
			}
			if ( ! $product_id || ! empty( $row['archived'] ) ) {
				if ( ! isset( $links[ $id ] ) ) {
					++$count;
				} else {
					$failure = $failure ?: [ 'reason' => 'wooms_variant_skipped', 'row_uuid' => $id ];
				}
				continue;
			}
			$items = $row['characteristics'] ?? [];
			if ( ! is_array( $items ) || array_filter( $items, static fn( $item ) =>
				! is_string( $item['name'] ?? null ) || ! is_scalar( $item['value'] ?? null ) ) ) {
				$failure = $failure ?: [ 'reason' => 'wooms_variant_attributes_invalid', 'row_uuid' => $id ];
				continue;
			}
			$updates[] = [ $row, $id, $product_id, $variation_id ];
			if ( $batch ) {
				$options[ $product_id ][] = $items;
			}
		}
		foreach ( $updates as [ $row, $id, $product_id, $variation_id ] ) {
			try {
				$attributes = isset( $options[ $product_id ] ) ? array_merge( ...$options[ $product_id ] ) : null;
				$result = self::write_variation( $row, $run, $product_id, $variation_id, $batch ? ( $attributes ?? false ) : null, $timing );
				unset( $options[ $product_id ] );
				if ( $result ) {
					$saved[ $result[1] ] = $id;
					++$count;
					if ( $timing ) {
						++$timing->saved_unverified;
					}
				}
			} catch ( \Throwable $error ) {
				if ( null !== $run && ! self::is_current_run( $run, true ) ) {
					return $count;
				}
				$failure = $failure ?: [ 'reason' => 'wooms_variant_save_failed', 'row_uuid' => $id, 'variation_id' => $variation_id ];
			}
		}
		if ( $saved && ! empty( $run['session_id'] ) ) {
			$count -= self::unconfirmed_links( $saved, $run['session_id'], $failure );
		}
		return $count;
	}

	/** WC can return a product ID even when a metadata INSERT or UPDATE was rejected. */
	private static function unconfirmed_links( $saved, $session, &$failure ) {
		global $wpdb;
		$ids = implode( ',', array_map( 'intval', array_keys( $saved ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_key, meta_value FROM $wpdb->postmeta
			 WHERE post_id IN ($ids) AND (meta_key IN ('wooms_id','wooms_session_id') OR meta_key LIKE %s)",
			$wpdb->esc_like( 'wooms_id_' ) . '%'
		) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'wooms_link_read_failed' );
		}
		$stored = [];
		foreach ( $rows as $row ) {
			if ( str_starts_with( $row->meta_key, 'wooms_id_' ) ) {
				$stored[ $row->post_id ]['legacy'][] = strtolower( substr( $row->meta_key, strlen( 'wooms_id_' ) ) );
			} else {
				$stored[ $row->post_id ][ $row->meta_key ][] = 'wooms_id' === $row->meta_key ? strtolower( $row->meta_value ) : $row->meta_value;
			}
		}
		$missing = 0;
		foreach ( $saved as $id => $uuid ) {
			if ( [ $uuid ] !== ( $stored[ $id ]['wooms_id'] ?? $stored[ $id ]['legacy'] ?? [] )
				|| [ (string) $session ] !== ( $stored[ $id ]['wooms_session_id'] ?? [] ) ) {
				++$missing;
				$failure = $failure ?: [ 'reason' => 'wooms_variant_metadata_failed', 'variation_id' => $id, 'row_uuid' => $uuid ];
			}
		}
		return $missing;
	}

	private static function batch_links( $rows ) {
		global $wpdb;
		$ids = [];
		foreach ( $rows as $row ) {
			if ( is_string( $row['id'] ?? null ) && is_string( $row['product']['meta']['href'] ?? null ) ) {
				$ids[] = $row['id'];
				$ids[] = Helper::product_uuid( $row['product']['meta']['href'] );
			}
		}
		if ( ! $ids ) {
			return [];
		}
		$ids = array_values( array_unique( $ids ) );
		$keys = array_map( static function ( $id ) { return 'wooms_id_' . $id; }, $ids );
		$slots = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$matches = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_parent, p.post_type, m.meta_key, m.meta_value, main.meta_value AS canonical, main.meta_id
			 FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id
			 LEFT JOIN $wpdb->postmeta main ON main.post_id = p.ID AND main.meta_key = 'wooms_id'
			 WHERE (m.meta_key IN ($slots) OR (m.meta_key = 'wooms_id' AND m.meta_value IN ($slots)))
			 AND p.post_type IN ('product', 'product_variation') AND p.post_status = 'publish'",
			array_merge( $keys, $ids )
		) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Cannot read WooMS catalog links.' );
		}
		$links = [];
		foreach ( $matches as $match ) {
			$legacy = 'wooms_id' !== $match->meta_key;
			$id = strtolower( $legacy ? substr( $match->meta_key, strlen( 'wooms_id_' ) ) : $match->meta_value );
			if ( ( null !== $match->canonical && strtolower( $match->canonical ) !== $id )
				|| ( isset( $links[ $id ]['owner'] ) && $links[ $id ]['owner'] !== [ $match->ID, $match->meta_id ] ) ) {
				$links[ $id ]['conflict'] = true;
				continue;
			}
			$links[ $id ]['owner'] = [ $match->ID, $match->meta_id ];
			if ( 'product_variation' === $match->post_type ) {
				$links[ $id ]['children'][ $match->post_parent ] = (int) $match->ID;
			} else {
				$links[ $id ]['product'] = (int) $match->ID;
			}
		}
		return $links;
	}

	/**
	 * If started main walker - set wait
	 */
	public static function set_wait() {
		global $wpdb;
		delete_option( 'wooms_variations_run_id' );
		if ( $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'wooms_variations_run_id'" ) || $wpdb->last_error ) {
			IntegrationDiagnostics::variation_failure( [], 'stop', IntegrationDiagnostics::current_action_id() );
			throw new \RuntimeException( 'Cannot stop WooMS variation import.' );
		}
		as_unschedule_all_actions( self::$walker_hook_name );

	}


	/**
	 * Resetting state after completing the main walker
	 * And restart schedules for sync variations
	 */
	public static function reset_after_main_walker_finish() {
		if ( Products\get_state( 'stop_manual' ) ) {
			self::set_wait();
			return;
		}
		self::schedule_start( time() );
	}


	/** Serialize only the local variation write, never the provider lookup. */
	public static function with_variation_lock( $uuid, $write ) {
		global $wpdb;
		$key = 'wooms_variation_' . strtolower( $uuid );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 1)', $key ) ) ) {
			throw new \RuntimeException( 'wooms_variation_lock_failed' );
		}
		try {
			return $write();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	/** Check at the last WC hook before persistence, after image HTTP and other save callbacks. */
	public static function save_in_run( $product, $run, $check = null ) {
		if ( null === $run ) {
			return $product->save();
		}
		$guard = static function ( $saving ) use ( $product, $run, $check ) {
			if ( $saving === $product && ! self::is_current_run( $run, true, null !== $check ) ) {
				throw new \RuntimeException( 'wooms_run_changed' );
			}
			if ( $saving === $product && $check ) {
				$check( $saving );
			}
		};
		add_action( 'woocommerce_before_product_object_save', $guard, PHP_INT_MAX );
		try {
			return $product->save();
		} finally {
			remove_action( 'woocommerce_before_product_object_save', $guard, PHP_INT_MAX );
		}
	}

	/**
	 * Set attributes for variables
	 */
	public static function set_product_attributes_for_variation( $product_id, $data_api, $run = null ) {
		$product = wc_get_product( $product_id );

		$attributes = $product->get_attributes( 'edit' );
		$values = $names = [];
		foreach ( $data_api['characteristics'] as $item ) {
			$label = $item['name'];
			$id = self::get_attribute_id_by_label( $label );
			$key = $id ? wc_attribute_taxonomy_name_by_id( $id ) : sanitize_title( $label );
			if ( ! isset( $values[ $key ] ) ) {
				$name = $id ? $key : $label;
				$names[ $key ] = [ $id, $name ];
				if ( $id ) unset( $attributes[ sanitize_title( $label ) ] );
				$current = $product->get_attribute( $name );
				$values[ $key ] = $current === '' ? [] : array_map( 'trim', explode( $id ? ', ' : ' | ', $current ) );
			}
			$values[ $key ][] = $item['value'];
			$values[ $key ] = apply_filters( 'wooms_product_attribute_save_values', $values[ $key ], $product, $item );
		}
		foreach ( $values as $key => $items ) {
			[ $id, $name ] = $names[ $key ];
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( (int) $id );
			$attribute->set_name( $name );
			$attribute->set_options( array_unique( $items ) );
			$attribute->set_visible( false );
			$attribute->set_variation( true );
			$attributes[ $key ] = $attribute;
		}

		$attributes = apply_filters( 'wooms_product_attributes', $attributes, $data_api, $product );

		$product->set_attributes( $attributes );
		if ( ! $product->get_changes() && ! $values && ! has_filter( 'wooms_product_attributes' ) ) {
			return;
		}

		self::save_in_run( $product, $run );

		do_action(
			'wooms_logger',
			__CLASS__,
			sprintf(
				'Сохранены атрибуты для продукта: %s (%s)',
				$product->get_name(),
				$product_id
			),
			$attributes
		);
	}


	/**
	 * Set attributes and value for variation
	 *
	 * @param $variation_id
	 * @param $characteristics
	 */
	public static function save_attributes_for_variation( \WC_Product_Variation $variation, $data_api, $product_id ) {
		$variant_data = $data_api;

		$variation_id = $variation->get_id();
		$parent_id = $variation->get_parent_id();

		$characteristics = $variant_data['characteristics'];

		$attributes = array();

		foreach ( $characteristics as $key => $characteristic ) {
			$attribute_label = $characteristic["name"];
			$attribute_slug = sanitize_title( $attribute_label );

			if ( $attribute_taxonomy_id = self::get_attribute_id_by_label( $attribute_label ) ) {
				$taxonomy_name = wc_attribute_taxonomy_name_by_id( $attribute_taxonomy_id );
				if ( isset( $attributes[ $attribute_slug ] ) ) {
					unset( $attributes[ $attribute_slug ] );
				}

				$attribute_value = $characteristic['value'];

				$term = get_term_by( 'name', $attribute_value, $taxonomy_name );

				if ( $term && ! is_wp_error( $term ) ) {
					$attribute_value = $term->slug;
				} else {
					$attribute_value = sanitize_title( $attribute_value );
				}

				$attributes[ $taxonomy_name ] = $attribute_value;
			} else {
				$attributes[ $attribute_slug ] = $characteristic['value'];
			}
		}

		$attributes = apply_filters( 'wooms_variation_attributes', $attributes, $data_api, $variation );

		$variation->set_attributes( $attributes );

		Helper::log('Сохранены атрибуты для вариации', __CLASS__, [
			'name' => $variation->get_name(),
			'variation_id' => $variation_id,
			'product_id' => $product_id,
			'attributes' => $attributes,
		]);

		return $variation;
	}


	/**
	 * Installation of variations for variable product
	 */
	public static function update_variation( $row, $run = null, $product_id = null, $variation_id = null, $attributes = null ) {
		return self::write_variation( $row, $run, $product_id, $variation_id, $attributes, null );
	}

	private static function write_variation( $row, $run, $product_id, $variation_id, $attributes, ?VariationBatchTiming $timing ) {
		if ( empty( $row ) ) {
			throw new \Error('$row empty');
		}

		if ( ! empty( $row['archived'] ) ) {
			return;
		}

		if(empty($row['product']['meta']['href'])){
			throw new \Error('empty $row[product][meta][href]');
		}

		$product_href = $row['product']['meta']['href'];
		$product_id = $product_id ?? Helper::get_product_id_by_uuid( $product_href );
		$product_parent = $product_id ? wc_get_product( $product_id ) : false;

		if(empty($product_parent)){
			/**
			 * так бывает
			 * мы получаем вариации всей пачкой и для каких то может не быть базового продукта
			 * чаще всего это не ошибка, но может быть и она
			 */
			Helper::log('Нет базового продукта для вариации', __CLASS__, $row);
			return;
		}

		if ( ! $product_parent->is_type( 'variable' ) ) {
			$product_parent = new \WC_Product_Variable( $product_parent );
			self::save_in_run( $product_parent, $run );

			Helper::log(sprintf( 'Снова сохранили продукт как вариативный %s', $product_id ), __CLASS__);
		}

		if ( false !== $attributes ) {
			$data = null === $attributes ? $row : [ 'characteristics' => $attributes ] + $row;
			self::set_product_attributes_for_variation( $product_id, $data, $run );
		}

		if ( ! $variation_id ) {
			$variation_id = self::add_variation( $product_id, $row, $run );
		}

		if ( ! $variation_id ) {
			throw new \RuntimeException( 'Cannot create WooMS variation.' );
		}
		$image_href = $row['images']['meta']['href'] ?? '';
		$image = null;
		if ( $image_href && ! ProductVariableImage::needs_metadata_request( $row, $image_href ) ) {
			// A listener added during the save receives the empty collection as seen on this page.
			$image = $row['images'] + [ 'rows' => [] ];
		} elseif ( $image_href ) {
			$timing?->enter( 'image_request' );
			try {
				$image = request( $image_href );
			} finally {
				$timing?->enter( 'processing' );
			}
		}
		$variation = self::with_variation_lock( $row['id'], static function () use ( $variation_id, $row, $run, $product_id, $image ) {
			global $wpdb;
			// A single fresh snapshot for WP stock properties and WC's ID-based custom metadata.
			$raw = $wpdb->get_results( $wpdb->prepare(
				"SELECT meta_id, meta_key, meta_value FROM $wpdb->postmeta WHERE post_id = %d ORDER BY meta_id", $variation_id
			) );
			if ( $wpdb->last_error || ! $raw ) throw new \RuntimeException( 'wooms_variation_meta_read_failed' );
			$meta = [];
			foreach ( $raw as $item ) {
				$meta[ $item->meta_key ][] = $item->meta_value;
			}
			wp_cache_set( $variation_id, $meta, 'post_meta' );
			$variation = new \WC_Product_Variation( $variation_id );
			$variation->init_meta_data( $variation->get_data_store()->filter_raw_meta_data( $variation, $raw ) );
			$variation->set_name( $row['name'] );
			$variation->set_stock_status( 'instock' );

			$session_id = null === $run ? self::get_session_id() : $run['session_id'];
			if ( $session_id ) {
				$variation->update_meta_data( 'wooms_session_id', $session_id );
			}

			$variation = apply_filters( 'wooms_variation_save', $variation, $row, $product_id, $image );
			$variation = apply_filters( 'wooms_variation_update', $variation, $row, $product_id );
			if ( ! self::save_in_run( $variation, $run ) ) {
				throw new \RuntimeException( 'Cannot save WooMS variation.' );
			}
			return $variation;
		} );
		$variation_id = $variation->get_id();

		do_action(
			'wooms_logger',
			__CLASS__,
			sprintf(
				'Сохранена вариация: %s (%s), для продукта %s (%s)',
				$variation->get_name(),
				$variation_id,
				$product_parent->get_name(),
				$product_id
			)
		);

		do_action( 'wooms_variation_id', $variation_id, $row );


		/**
		 * deprecated
		 */
		do_action( 'wooms_product_variant', $product_id, $row );

		return [ $product_id, $variation_id ];
	}


	/**
	 * Get product variant ID
	 *
	 * @param $uuid
	 */
	public static function get_product_id_by_uuid( $uuid ) {
		$uuid = Helper::product_uuid( $uuid );
		$posts = get_posts( 'post_type=product&meta_key=wooms_id&meta_value=' . $uuid );
		if ( empty( $posts[0]->ID ) ) {
			return false;
		}

		return $posts[0]->ID;
	}

	public static function get_session_id() {
		return \WooMS\Products\get_session_id();
	}


	/**
	 * Get product parent ID
	 */
	public static function get_variation_by_wooms_id( $parent_id, $id ) {
		$posts = get_posts(
			array(
				'post_type' => 'product_variation',
				'post_parent' => $parent_id,
				'cache_results' => false,
				'meta_key' => 'wooms_id',
				'meta_value' => $id,
			)
		);

		if ( empty( $posts ) ) {
			return false;
		}

		return $posts[0]->ID;
	}


	/**
	 * Add variables from product
	 */
	public static function add_variation( $product_id, $value, $run = null ) {
		$variation = new \WC_Product_Variation();
		$id = self::with_variation_lock( $value['id'], static function () use ( $variation, $product_id, $value, $run ) {
			// A concurrent full or targeted import may have created it after batch_links().
			$existing = self::get_variation_by_wooms_id( $product_id, $value['id'] );
			if ( $existing ) return $existing;
			$variation->set_parent_id( absint( $product_id ) );
			$variation->set_status( 'publish' );
			$variation->set_stock_status( 'instock' );
			$variation->update_meta_data( 'wooms_id', $value['id'] );
			return self::save_in_run( $variation, $run );
		} );
		if ( $variation->get_id() ) do_action( 'wooms_add_variation', $id, $product_id, $value );
		return $id;
	}


	/**
	 * Start import manually
	 */
	public static function start_manually() {
		if ( ! IntegrationDiagnostics::manual_catalog_action( 'variant', 'manual_start', static function () {
			self::schedule_start( time() + 5, true );
		} ) ) {
			echo '<div class="notice notice-error"><p>Не удалось запустить импорт вариаций. Проверьте журнал WooMS.</p></div>';
			return;
		}
		wp_redirect( admin_url( 'admin.php?page=moysklad' ) );
	}


	/**
	 * Stopping walker imports from MoySklad
	 */
	public static function walker_finish( $complete = true ) {
		Products\dispatch_finish( 'wooms_wakler_variations_finish', 'scheduleDeleteTrashProductsAfterVariations', $complete );

		do_action(
			'wooms_logger',
			__CLASS__,
			'Вариации. Обработчик финишировал'
		);

		return true;
	}

	/**
	 * Stop import manually
	 */
	public static function stop_manually() {
		if ( ! IntegrationDiagnostics::manual_catalog_action( 'variant', 'manual_stop', [ __CLASS__, 'set_wait' ] ) ) {
			echo '<div class="notice notice-error"><p>Не удалось остановить импорт вариаций. Проверьте журнал WooMS.</p></div>';
			return;
		}

		wp_redirect( admin_url( 'admin.php?page=moysklad' ) );
	}

	/**
	 * Get attribute id by label
	 * or false
	 */
	public static function get_attribute_id_by_label( $label = '' ) {
		if ( empty( $label ) ) {
			return false;
		}

		$attr_taxonomies = wc_get_attribute_taxonomies();
		if ( empty( $attr_taxonomies ) ) {
			return false;
		}

		if ( ! is_array( $attr_taxonomies ) ) {
			return false;
		}

		foreach ( $attr_taxonomies as $attr ) {
			if ( $attr->attribute_label == $label ) {
				return (int) $attr->attribute_id;
			}
		}

		return false;
	}

	public static function display_state() {

		if ( ! self::is_enable() ) {
			return;
		}

		echo '<h2>Вариации и Модификации</h2>';

		if ( as_next_scheduled_action( self::$walker_hook_name ) ) {
			printf(
				'<a href="%s" class="button button-secondary">Остановить синхронизацию вариативных продуктов</a>',
				add_query_arg( 'a', 'wooms_import_variations_manual_stop', admin_url( 'admin.php?page=moysklad' ) )
			);
		} else {
			printf(
				'<a href="%s" class="button button-primary">Запустить синхронизацию вариативных продуктов</a>',
				add_query_arg( 'a', 'wooms_import_variations_manual_start', admin_url( 'admin.php?page=moysklad' ) )
			);
		}

		$strings = [];

		if ( as_next_scheduled_action( self::$walker_hook_name ) ) {
			$strings[] = sprintf( '<strong>Статус:</strong> %s', 'Выполняется очередями в фоне' );

		} else {
			$strings[] = sprintf( '<strong>Статус:</strong> %s', 'Завершено' );
			$strings[] = sprintf( 'Последняя успешная синхронизация: %s', Helper::get_timestamp_last_job_by_hook( self::$walker_hook_name ) ) ?? 'Нет данных';
		}

		$strings[] = sprintf( 'Очередь задач: <a href="%s">открыть</a>', admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=wooms_variables_walker_batch&orderby=schedule&order=desc' ) );

		$strings[] = sprintf( 'Журнал обработки: <a href="%s">открыть</a>', admin_url( 'admin.php?page=wc-status&tab=logs&source=WooMS-ProductVariable' ) );

		?>
		<div>
			<?php
			foreach ( $strings as $string ) {
				printf( '<p>%s</p>', $string );
			}
			?>
		</div>
		<?php
	}


	/**
	 * Settings import variations
	 */
	public static function add_settings() {
		$option_name = 'woomss_variations_sync_enabled';
		register_setting( 'mss-settings', $option_name );
		add_settings_field(
			$id = $option_name,
			$title = 'Вариации и модификации',
			$callback = function ($args) {
				printf( '<input type="checkbox" name="%s" value="1" %s />', $args['name'], checked( 1, $args['value'], false ) );
				printf( '<p><strong>%s</strong></p>', 'Синхронизация модификаций продуктов из МойСклад на Сайт' );
			},
			$page = 'mss-settings',
			$section = 'wooms_products_and_attributes',
			$args = [
				'name' => $option_name,
				'value' => get_option( $option_name ),
			]
		);
	}


	/**
	 * Получаем данные таксономии по id глобального артибута
	 */
	public static function get_attribute_taxonomy_by_id( $id = 0 ) {

		if ( empty( $id ) ) {
			return false;
		}

		$taxonomy = null;
		$attribute_taxonomies = wc_get_attribute_taxonomies();

		foreach ( $attribute_taxonomies as $key => $tax ) {
			if ( $id == $tax->attribute_id ) {
				$taxonomy = $tax;
				$taxonomy->slug = 'pa_' . $tax->attribute_name;

				break;
			}
		}

		return $taxonomy;
	}


	/**
	 * checking is enable
	 */
	public static function is_enable() {
		if ( empty( get_option( 'woomss_variations_sync_enabled' ) ) ) {
			return false;
		}

		return true;
	}


	/**
	 * Update product from source data
	 */
	public static function update_product( $product, $data_api ) {
		$count = $data_api['variantsCount'] ?? null;
		if ( self::is_enable() && is_int( $count ) && $count > 0 && ! $product->is_type( 'variable' ) ) {
			return new \WC_Product_Variable( $product );
		}
		return $product;
	}

	/**
	 * show wooms_id for variation in admin
	 */
	public static function variation_sync_id( $variation ) {
		$wooms_id = get_post_meta( $variation->ID, 'wooms_id', true );
		if ( $wooms_id ) {
			echo 'wooms_id: ' . $wooms_id;
		}
	}
}

ProductVariable::init();

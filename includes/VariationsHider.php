<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

class VariationsHider {

	private const HOOK = 'wooms_cron_variations_hiding';
	private const PAUSE = 'wooms_variations_hiding_pause';

	public static function init() {
		add_action( self::HOOK, [ __CLASS__, 'walker' ] );
		add_action( 'wooms_wakler_variations_finish', [ __CLASS__, 'reset_after_finish_parent_walker' ] );
		add_action( 'init', [ __CLASS__, 'add_schedule_hook' ] );
	}

	public static function get_session() {
		return Products\get_session_id() ?: false;
	}

	private static function completed_run() {
		if ( ! ProductVariable::is_enable() || ! self::get_session() || get_transient( self::PAUSE )
			|| get_transient( 'wooms_start_timestamp' ) || get_transient( 'wooms_variant_start_timestamp' ) ) {
			return false;
		}

		$run = get_option( 'wooms_variations_completed' );
		return ProductVariable::is_current_run( $run ) ? $run : false;
	}

	public static function add_schedule_hook() {
		if ( self::completed_run() && ! as_has_scheduled_action( self::HOOK ) ) {
			as_schedule_single_action( time() + 60, self::HOOK, [], 'WooMS', true );
		}
	}

	public static function reset_after_finish_parent_walker() {
		delete_transient( self::PAUSE );
	}

	public static function walker() {
		$run = self::completed_run();
		if ( ! $run ) {
			return;
		}

		$args = [
			'post_type'   => 'product_variation',
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields'      => 'ids',
			'orderby'     => 'none',
			'meta_query'  => [
				[ 'key' => 'wooms_id', 'compare' => 'EXISTS' ],
			],
		];
		$total = count( get_posts( $args ) );
		$limit = max( 5, intdiv( $total, 5 ) );
		$args['meta_query'][] = [
			'key'     => 'wooms_session_id',
			'value'   => $run['session_id'],
			'compare' => '!=',
		];
		$stale = get_posts( $args );

		// Check the entire selection before the first stock change.
		if ( count( $stale ) > $limit ) {
			IntegrationDiagnostics::record_variations_hiding_threshold( count( $stale ), $total, $limit );
			set_transient( self::PAUSE, 1, HOUR_IN_SECONDS );
			return;
		}

		$changed = 0;
		foreach ( $stale as $id ) {
			$variation = wc_get_product( $id );
			if ( ! $variation instanceof \WC_Product_Variation ) {
				continue;
			}

			if ( $variation->get_manage_stock( 'edit' ) ) {
				if ( 0 === $variation->get_stock_quantity( 'edit' ) ) {
					continue;
				}
				$variation->set_stock_quantity( 0 );
			} else {
				if ( 'outofstock' === $variation->get_stock_status( 'edit' ) ) {
					continue;
				}
				$variation->set_stock_status( 'outofstock' );
			}
			if ( ! ProductVariable::is_current_run( $run ) ) {
				return;
			}
			$variation->save();
			$changed++;
			do_action( 'wooms_logger', __CLASS__, sprintf( 'Скрытие вариации: %d', $id ) );
		}

		set_transient( self::PAUSE, 1, HOUR_IN_SECONDS );
		do_action( 'wooms_logger', __CLASS__, sprintf(
			'Скрытие вариаций завершено. Сессия %s, устарело %d из %d, изменено %d.',
			$run['session_id'], count( $stale ), $total, $changed
		) );
	}
}

VariationsHider::init();

<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

/** Recover only interrupted catalog pages. Ordinary execution errors have their own diagnostics. */
final class ImportRecovery {
	const PREFIX = 'wooms_interrupted_action_';
	private const DELAYS = [ 60, 180 ];

	public static function claim( $action_id ) {
		global $wpdb;
		// The cleaner and the fatal monitor can run in different PHP processes.
		$prefix = self::PREFIX;
		$claimed = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %d, 'off')",
			$prefix . (int) $action_id, time()
		) );
		if ( false === $claimed ) {
			IntegrationDiagnostics::claim_failed( $action_id );
		} elseif ( $claimed ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM $wpdb->options WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( $prefix ) . '%', time() - 30 * DAY_IN_SECONDS
			) );
		}
		return $claimed;
	}

	public static function page_failed( $hook, $retry_after ) {
		$id = IntegrationDiagnostics::current_action_id();
		if ( ! $id ) return;
		if ( null === $retry_after ) {
			update_option( 'wooms_rejected_' . $hook, $id, false );
		} else {
			update_option( 'wooms_transport_' . $hook, [ $id, $retry_after ], false );
		}
	}

	/** A moving catalog finished normally, but must not authorize hiding or a watchdog replay. */
	public static function catalog_changed( $run, $id ) {
		update_option( 'wooms_watchdog_' . ProductVariable::$walker_hook_name, [
			'run' => $run['run_id'], 'id' => $id, 'done' => true, 'at' => time(),
		], false );
		wc_get_logger()->info( 'Во время импорта изменился размер каталога МойСклад. Скрытие пропущено.', [
			'source' => IntegrationDiagnostics::LOG_SOURCE, 'run_id' => $run['run_id'], 'action_id' => $id,
		] );
	}

	private static function last_page( $hook ) {
		return (int) ( as_get_scheduled_actions( [
			'hook' => $hook, 'group' => 'WooMS', 'status' => [ 'failed', 'complete' ],
			'orderby' => 'action_id', 'order' => 'DESC', 'per_page' => 1,
		], 'ids' )[0] ?? 0 );
	}

	public static function watch( $interval = 12 * HOUR_IN_SECONDS ) {
		global $wpdb;
		$run = get_option( 'wooms_variations_run_id' );
		if ( $run && $run === ( get_option( 'wooms_variations_completed' )['run_id'] ?? null ) ) return false;
		$key = 'wooms_watchdog_' . $wpdb->prefix;
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) );
		if ( null === $lock ) throw new \RuntimeException( 'Cannot lock WooMS watchdog.' );
		if ( ! $lock ) return true;
		try {
			return self::resume_stalled( $interval );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	private static function resume_stalled( $interval ) {
		if ( as_has_scheduled_action( Products\HOOK_NAME, null, 'WooMS' )
			|| as_has_scheduled_action( ProductVariable::$walker_hook_name, null, 'WooMS' ) ) return true;
		$products = Products\get_state();
		$session = $products['session_id'] ?? null;
		$variation = get_option( 'wooms_variations_run_id' );
		$stopped = ! $session || ! empty( $products['stop_manual'] );
		if ( ! $variation && $stopped ) return false;
		$hook = $variation ? ProductVariable::$walker_hook_name : Products\HOOK_NAME;
		$run = $variation ?: $session;
		$store = \ActionScheduler::store();
		$id = self::last_page( $hook );
		$args = $id ? ( $store->fetch_action( $id )->get_args()[0] ?? [] ) : [];
		$owner = $variation ? ( $args['run']['run_id'] ?? null ) : ( $args['session_id'] ?? null );
		if ( ! $variation && ! $args && $id && (int) ( $products['start_action_id'] ?? 0 ) === $id ) $owner = $session;

		if ( $variation && $owner !== $run ) {
			// The run was published, but its first action was never stored.
			$manual = get_option( 'wooms_manual_variations_start' );
			$id = 0;
			if ( ( $manual[0] ?? null ) === $run ) {
				$last = $manual[1];
			} else {
				$parent = self::last_page( Products\HOOK_NAME );
				if ( ! $parent || empty( $products['finish'] ) || $stopped ) return false;
				$last = $store->get_date( $parent )->getTimestamp();
			}
			$args = [ 'run' => [ 'run_id' => $run, 'session_id' => $session ], 'page' => 1 ];
		} else {
			if ( ! $id || $owner !== $run ) return false;
			if ( ( $stopped || ( ! $variation && ! empty( $products['finish'] ) ) ) && 'complete' === $store->get_status( $id ) ) return false;
			$last = $store->get_date( $id )->getTimestamp();
			if ( (int) get_option( 'wooms_rejected_' . $hook ) === $id ) {
				// Skip recovery and allow the next regular import only at its configured interval.
				return $last > time() - $interval;
			}
		}
		$failure = get_option( 'wooms_transport_' . $hook );
		$transport = $id && ( $failure[0] ?? null ) === $id;
		// Older workers could persist a timestamp as a relative delay.
		if ( $transport && $failure[1] > MoySkladApiRequest::MAX_PAGE_DELAY ) return $last > time() - $interval;
		if ( ! $transport && $last > time() - 30 * MINUTE_IN_SECONDS ) return true;
		// The long-running AS worker can have cached a previous watchdog's decision.
		global $wpdb;
		$decision = maybe_unserialize( $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'wooms_watchdog_' . $hook
		) ) );
		if ( $wpdb->last_error ) throw new \RuntimeException( 'Cannot read WooMS watchdog decision.' );
		if ( ( $decision['run'] ?? null ) !== $run ) $decision = [];
		if ( ( $decision['id'] ?? null ) === $id && $decision['done'] ) {
			return $decision['at'] > time() - $interval;
		}
		if ( ! $id || false !== self::claim( $id ) ) {
			if ( $transport ) {
				$decision['failed_at'] = $last;
				$decision['retry_after'] = $failure[1];
			}
			self::interrupted( $id, $hook, $args, $transport ? 'transport' : 'watchdog', 0, $decision );
		}
		return true;
	}

	public static function interrupted( $action_id, $hook, $state, $phase, $timeout, $decision = [] ) {
		global $wpdb;
		$variant = ProductVariable::$walker_hook_name === $hook;
		$attempt = (int) ( $state['interruption_attempt'] ?? 0 );
		if ( ( $decision['id'] ?? null ) === $action_id ) $attempt = $decision['attempt'];
		$retry = 0;
		$reason = 'wooms_import_interrupted';

		$run = $variant ? ( $state['run']['run_id'] ?? '' ) : ( $state['session_id'] ?? '' );
		try {
			$products = maybe_unserialize( $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM $wpdb->options WHERE option_name = %s", Products\HOOK_NAME . '_state'
			) ) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'Cannot read catalog session.' );
			}
			// The initial Products action has no arguments. Only its own saved session is eligible.
			if ( ! $variant && ! $state && (int) ( $products['start_action_id'] ?? 0 ) === (int) $action_id ) {
				$run = $products['session_id'];
				$state = [
					'session_id' => $run, 'rows_in_bunch' => 0, 'restart_first' => true,
					'query_arg' => [ 'offset' => 0, 'limit' => $products['start_limit'] ],
				];
			}
			$current = $variant ? ProductVariable::is_current_run( $state['run'] ?? [], true, false, 0 )
				: ( $run && empty( $products['stop_manual'] ) && $run === ( $products['session_id'] ?? null ) );
			if ( ! $current || as_has_scheduled_action( $hook, null, 'WooMS' ) ) {
				$reason = 'wooms_import_superseded';
			} elseif ( isset( self::DELAYS[ $attempt ] ) ) {
				$state['interruption_attempt'] = $attempt + 1;
				$due = time() + self::DELAYS[ $attempt ];
				if ( 'transport' === $phase ) {
					$state['transport_retry'] = true;
					$due = max( time(), $decision['failed_at'] + max( self::DELAYS[ $attempt ], $decision['retry_after'] ) );
				}
				$retry = as_schedule_single_action( $due, $hook, [ $state ], 'WooMS', true );
				if ( ! $retry ) {
					// A concurrent unique enqueue can win between the queue check and INSERT.
					if ( as_has_scheduled_action( $hook, [ $state ], 'WooMS' ) ) return;
					$reason = 'wooms_import_retry_failed';
				}
			} else {
				$reason = 'wooms_import_exhausted';
				if ( ! $variant ) {
					// Monitoring uses this timestamp to wait for the next configured interval.
					Products\save_import_state( [ 'end_timestamp' => time() ] + $products, maybe_serialize( $products ) );
				}
			}
		} catch ( \Throwable $error ) {
			$reason = 'wooms_import_retry_failed';
		}
		$exhausted = 'wooms_import_exhausted' === $reason ||
			( 'wooms_import_retry_failed' === $reason && ! isset( self::DELAYS[ $attempt + 1 ] ) );
		$notify = $exhausted || ( 'wooms_import_retry_failed' !== $reason && 'transport' !== $phase && empty( $decision['notified'] ) );
		IntegrationDiagnostics::import_interrupted( [
			'action_id' => (int) $action_id, 'phase' => $phase, 'reason' => $reason, 'run_id' => $run,
			'api_resource' => $variant ? 'entity/variant' : 'entity/product',
			'offset' => (int) ( $state['query_arg']['offset'] ?? 0 ), 'attempt' => $attempt,
			'retry_action_id' => (int) $retry, 'timeout_seconds' => (int) $timeout,
		], $notify, $exhausted );
		if ( in_array( $phase, [ 'watchdog', 'transport' ], true ) || in_array( $reason, [ 'wooms_import_exhausted', 'wooms_import_retry_failed' ], true ) ) {
			update_option( 'wooms_watchdog_' . $hook, [
				'run' => $run, 'id' => (int) $action_id, 'attempt' => $attempt + 1, 'at' => time(),
				'done' => $retry || $exhausted, 'notified' => $notify || ! empty( $decision['notified'] ),
			], false );
		}
	}
}

<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

/** Stage timings for a scheduled variation page. At most one progress record survives a hard stop. */
final class VariationBatchTiming {
	private const SLOW_MS = 10000;

	public $received = 0;
	public $saved_unverified = 0;

	private $context;
	private $started;
	private $stage_started;
	private $stage = 'request';
	private $durations = [];
	private $image_requests = 0;
	private $checkpoint = false;

	public function __construct( $action_id, $state ) {
		$this->started = $this->stage_started = hrtime( true );
		$this->context = [
			'action_id' => (int) $action_id,
			'offset' => (int) ( $state['query_arg']['offset'] ?? 0 ),
			'limit' => (int) ( $state['query_arg']['limit'] ?? 0 ),
			'attempt' => (int) ( $state['interruption_attempt'] ?? 0 ),
		];
	}

	public function enter( $stage ) {
		$now = hrtime( true );
		$this->record_duration( $now );
		$this->stage = $stage;
		$this->stage_started = $now;
		if ( 'image_request' === $stage ) {
			++$this->image_requests;
		}
		if ( ! $this->checkpoint && ( $now - $this->started ) / 1e6 >= self::SLOW_MS ) {
			$this->checkpoint = true;
			$this->log( 'progress', $now );
		}
	}

	public function finish( $outcome ) {
		$now = hrtime( true );
		if ( ( $now - $this->started ) / 1e6 < self::SLOW_MS ) {
			return;
		}
		$this->record_duration( $now );
		$this->log( $outcome, $now );
	}

	private function record_duration( $now ) {
		$this->durations[ $this->stage ] = ( $this->durations[ $this->stage ] ?? 0 ) + ( $now - $this->stage_started );
	}

	private function log( $outcome, $now ) {
		try {
			wc_get_logger()->info( 'МойСклад: время этапов пачки вариаций.', [
				'source' => IntegrationDiagnostics::LOG_SOURCE,
				'code' => 'variation_batch_timing',
				'outcome' => $outcome,
				'stage' => $this->stage,
				'elapsed_ms' => (int) round( ( $now - $this->started ) / 1e6 ),
				'stage_ms' => array_map( static fn( $ns ) => (int) round( $ns / 1e6 ), $this->durations ),
				'rows_received' => $this->received,
				'rows_saved_unverified' => $this->saved_unverified,
				'image_requests_started' => $this->image_requests,
			] + $this->context );
		} catch ( \Throwable $error ) {
			error_log( 'WooMS integration diagnostics: variation_batch_timing_failed' );
		}
	}
}

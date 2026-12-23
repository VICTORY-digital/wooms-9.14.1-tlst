<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

/** Ночная сверка остатков с МойСклад: только сравнивает и сообщает. */
final class StockReconciliation {
	const STATE = 'wooms_stock_reconciliation';

	public static function init() {
		add_action( 'wooms_monitoring', [ __CLASS__, 'tick' ], 20, 0 );
	}

	/** Ежеминутный тик: первое чтение после 02:00 по времени сайта, не около автообновлений в 04:15. */
	public static function tick( ?int $now = null ) {
		$now = $now ?? time();
		$time = wp_date( 'H:i', $now );
		if ( ! ProductStocks::is_enable() || $time < '02:00' || ( $time >= '04:00' && $time < '04:45' ) ) {
			return;
		}
		$state = get_option( self::STATE ) ?: [];
		$today = wp_date( 'Y-m-d', $now );
		if ( empty( $state['open'] ) ) {
			if ( ( $state['date'] ?? '' ) === $today ) {
				return;
			}
			$state = [ 'date' => $today, 'open' => true, 'since' => $now ];
			self::store( $state );
		}
		try {
			self::advance( $state, $now );
		} catch ( \Throwable $error ) {
			update_option( self::STATE, [ 'open' => false ] + $state, false );
			$reason = 'wooms_stock_busy' === $error->getMessage() ? 'импорт не закончился за 8 часов.' : 'ошибка чтения данных сайта.';
			IntegrationDiagnostics::stock_issue( 'api_stock_incomplete', 'Сверка остатков не выполнена: ' . $reason );
		}
	}

	/** Первое чтение берёт всё, второе — разошедшееся и непрочитанное после следующего импорта. */
	private static function advance( $state, $now ) {
		$age = $now - $state['since'];
		$run = get_option( 'wooms_variations_completed' )['run_id'] ?? '';
		// До нового полного импорта сайт законно отстаёт от правок в МойСклад.
		if ( isset( $state['left'] ) && $age < 4 * HOUR_IN_SECONDS && in_array( $run, [ '', $state['run'] ], true ) ) {
			return;
		}
		foreach ( [ Products\HOOK_NAME, ProductVariable::$walker_hook_name, ProductStocks::$walker_hook_name ] as $hook ) {
			if ( ! as_has_scheduled_action( $hook, null, 'WooMS' ) ) {
				continue;
			}
			if ( $age >= 8 * HOUR_IN_SECONDS ) {
				throw new \RuntimeException( 'wooms_stock_busy' );
			}
			return;
		}
		$first = ! isset( $state['left'] );
		if ( $first ) {
			$state = [ 'left' => self::catalog(), 'diff' => [], 'run' => $run ] + $state;
			$state['total'] = count( $state['left'] );
			// Обрыв чтения не начнёт его заново: всё останется непрочитанным.
			self::store( $state );
		}
		[ $diff, $unread ] = self::compare( $state['left'] );
		$confirmed = array_intersect_key( $diff, $state['diff'] );
		$state['open'] = $first && ( $diff || $unread );
		self::store( [ 'left' => array_intersect_key( $state['left'], $diff + $unread ), 'diff' => $diff ] + $state );
		if ( ! $state['open'] ) {
			self::report( $state['total'], $confirmed, $unread + array_diff_key( $diff, $confirmed ) );
		}
	}

	private static function store( $state ) {
		if ( ! update_option( self::STATE, $state, false ) && get_option( self::STATE ) !== $state ) {
			throw new \RuntimeException( 'wooms_stock_state_failed' );
		}
	}

	/** @return array uuid опубликованных позиций по ID */
	private static function catalog() {
		global $wpdb;
		$ids = wc_get_products( [ 'type' => [ 'simple', 'variation' ], 'status' => 'publish', 'limit' => -1, 'return' => 'ids' ] );
		// Сбой выборки тоже возвращает пустой список; без ошибки SQL сверять просто нечего.
		if ( ! $ids && $wpdb->last_error ) {
			throw new \RuntimeException( 'wooms_stock_read_failed' );
		}
		$sites = array_filter( $ids ? ProductStocks::site_rows( $ids ) : [], static fn( $site ) => in_array( $site->parent_status, [ null, 'publish' ], true ) );
		$links = array_column( $sites, 'uuid', 'ID' );
		$linked = array_filter( $links );
		$message = sprintf( 'Сверка остатков: позиций %d, без связи с МойСклад %d.', count( $links ), count( $links ) - count( $linked ) );
		wc_get_logger()->info( $message, [ 'source' => IntegrationDiagnostics::LOG_SOURCE ] );
		return $linked;
	}

	/** @return array [ расхождения id => [сайт, МойСклад, продаётся нулевой], непрочитанные id => true ] */
	private static function compare( $links ) {
		$diff = $unread = [];
		$stop = microtime( true ) + MINUTE_IN_SECONDS;
		foreach ( array_chunk( $links, 20, true ) as $chunk ) {
			$rows = microtime( true ) < $stop ? ProductStocks::fetch_rows( array_values( $chunk ) ) : null;
			foreach ( ProductStocks::site_rows( array_keys( $chunk ) ) as $id => $site ) {
				$on_sale = 'instock' === $site->stock_status;
				$row = $rows[ $chunk[ $id ] ] ?? null;
				if ( ! $row ) {
					// Строки нет в годном ответе, и на сайте товар не продаётся: сходится.
					if ( null === $rows || $on_sale ) {
						$unread[ $id ] = true;
					}
					continue;
				}
				$stock = ProductStocks::stock_from_row( $row );
				$expected = $stock > (int) get_option( 'woocommerce_notify_no_stock_amount' );
				if ( (int) $site->stock !== $stock || $on_sale !== $expected ) {
					$diff[ $id ] = [ (int) $site->stock, $stock, $on_sale && ! $stock ];
				}
			}
		}
		return [ $diff, $unread ];
	}

	/** Сначала все счётчики, потом до трёх ID на группу: тема обрезает длинный текст с конца. */
	private static function report( $total, $diff, $unread ) {
		$zero = array_filter( $diff, static fn( $pair ) => $pair[2] );
		$groups = [ 'На сайте есть, в МойСклад ноль' => $zero, 'Другие расхождения' => array_diff_key( $diff, $zero ), 'Не проверено' => $unread ];
		$text = sprintf( 'Остатки: проверено %d из %d.', $total - count( $unread ), $total );
		$lists = '';
		foreach ( array_filter( $groups ) as $title => $group ) {
			$text .= sprintf( ' %s: %d.', $title, count( $group ) );
			foreach ( array_slice( $group, 0, 3, true ) as $id => $pair ) {
				if ( array_key_first( $zero ) === $id ) {
					// Название из базы: get_the_title заменяет дефисы и кавычки HTML-кодами.
					$lists .= ' ' . wp_html_excerpt( get_post_field( 'post_title', $id, 'raw' ), 40, '…' );
				}
				$lists .= " #$id" . ( is_array( $pair ) ? " (сайт $pair[0], МойСклад $pair[1])" : '' ) . ',';
			}
		}
		$text .= rtrim( $lists, ',' );
		wc_get_logger()->info( $text, [ 'source' => IntegrationDiagnostics::LOG_SOURCE, 'diff' => $diff, 'unread' => array_keys( $unread ) ] );
		if ( $diff || $unread ) {
			IntegrationDiagnostics::stock_issue( $diff ? 'api_stock_mismatch' : 'api_stock_incomplete', $text );
		}
	}
}

StockReconciliation::init();

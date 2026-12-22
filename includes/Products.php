<?php

namespace WooMS\Products;

use function Testeroid\ddcli;
use Error, Throwable, WC_Product, WooMS\Helper;

defined( 'ABSPATH' ) || exit;

const HOOK_NAME = 'wooms_products_walker';

/**
 * Привязываем ручную синхронизацию к основному движку обновления
 * @todo - это под вопросом - надо ли? возможно лучше перенести в класс ProductSingleSync, чтобы не перегружать основной процесс синхронизации продуктов
 */
add_action( 'wooms_product_data_item', __NAMESPACE__ . '\\product_update' );

add_action( HOOK_NAME, __NAMESPACE__ . '\\walker' );

add_action( 'admin_init', __NAMESPACE__ . '\\add_settings', 50 );

add_action( 'wooms_tools_sections', __NAMESPACE__ . '\\render_ui', 9 );
add_action( 'woomss_tool_actions_wooms_products_start_import', __NAMESPACE__ . '\\start_manually' );
add_action( 'woomss_tool_actions_wooms_products_stop_import', __NAMESPACE__ . '\\stop_manually' );

add_action( 'add_meta_boxes', function () {
	add_meta_box( 'wooms_product', 'МойСклад', __NAMESPACE__ . '\\display_metabox_for_product', 'product', 'side', 'low' );
} );


/**
 * main walker for start sync
 */
function walker( $args = [] ) {

	if ( empty( $args ) ) {

		$now = date( "YmdHis" );

		$limit = (int) get_option( 'wooms_batch_size', 20 );
		save_import_state( [
			'session_id' => $now, 'start_action_id' => \WooMS\IntegrationDiagnostics::current_action_id(), 'start_limit' => $limit,
		] + array_diff_key( get_state(), [ 'stop_manual' => true, 'finish' => true, 'skipped' => true, 'catalog_changed' => true, 'zero_prices' => true ] ) );

		$args = [
			'session_id' => get_state( 'session_id' ),
			'query_arg' => [
				'offset' => 0,
				'limit' => $limit,
			],
			'rows_in_bunch' => 0,
			'timestamp' => $now,
			'end_timestamp' => 0,
		];

		do_action( 'wooms_main_walker_started' );
		do_action( 'wooms_logger', __NAMESPACE__, 'Старт основного волкера: ' . $now );

	}

	if ( ! empty( $args['restart_first'] ) ) {
		if ( ! current_page( $args ) ) {
			return false;
		}
		do_action( 'wooms_main_walker_started' );
		unset( $args['restart_first'] );
	}
	$query = $args['query_arg'];
	$url = \WooMS\catalog_url( 'product', $query );
	$data = \WooMS\IntegrationDiagnostics::catalog_request( $url, $args );

	// A late last page must not cancel a newer Products chain or trigger its cleanup.
	if ( ! current_page( $args ) ) {
		return false;
	}

	try {
		$failure = [];
		$rows = \WooMS\CatalogPages::accept( 'product', $args['session_id'], $query, $data, $failure, $url, ! empty( $args['interruption_attempt'] ), null, $summary );
	} catch ( \Throwable $error ) {
		\WooMS\ImportRecovery::page_failed( HOOK_NAME, \WooMS\IntegrationDiagnostics::page_retry_after() );
		\WooMS\IntegrationDiagnostics::catalog_failure( 'product', 'pagination', \WooMS\IntegrationDiagnostics::catalog_reason( $error, 'wooms_product_page_invalid' ), [ 'offset' => $query['offset'] ] );
		throw $error;
	}

	do_action( 'wooms_logger', __NAMESPACE__, sprintf( 'Отправлен запрос %s', $url ) );

	if ( empty( $data['rows'] ) ) {
		return walker_finish( $args, $summary ) ? [ 'result' => 'finish' ] : false;
	}

	do_action( 'wooms_walker_start_iteration', $data );

	$skipped = process_rows( $rows, $args );
	$state = current_state( $args, $expected );
	if ( false === $state ) {
		return false;
	}
	if ( $skipped ) {
		foreach ( $skipped as $reason => $ids ) {
			$state['skipped'][ $reason ] = array_values( array_unique( array_merge( $state['skipped'][ $reason ] ?? [], $ids ) ) );
		}
		if ( ! save_import_state( $state, $expected ) ) {
			return false;
		}
	}

	$args['rows_in_bunch'] += count( $data['rows'] );
	$args['query_arg']['offset'] += count( $data['rows'] );

	unset( $args['interruption_attempt'], $args['transport_retry'] );
	schedule_page( [ $args ] );

	do_action( 'wooms_products_batch_end' );

	return [
		'result' => 'restart',
		'args_next_iteration' => $args,
	];

}

function current_state( $args, &$expected = null ) {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare(
		"SELECT option_value FROM $wpdb->options WHERE option_name = %s
		 AND NOT EXISTS (SELECT 1 FROM $wpdb->options WHERE option_name = %s)",
		HOOK_NAME . '_state', \WooMS\ImportRecovery::PREFIX . \WooMS\IntegrationDiagnostics::current_action_id()
	) );
	if ( $wpdb->last_error ) {
		\WooMS\IntegrationDiagnostics::catalog_failure( 'product', 'state', 'wooms_products_state_read_failed', [
			'offset' => $args['query_arg']['offset'] ?? 0,
		] );
		throw new \RuntimeException( 'Cannot read WooMS product import state.' );
	}
	$expected = $value;
	$state = maybe_unserialize( $value );
	return ! empty( $args['session_id'] ) && $args['session_id'] === ( $state['session_id'] ?? null ) && empty( $state['stop_manual'] ) ? $state : false;
}

function current_page( $args ) {
	return false !== current_state( $args );
}

function schedule_page( $args = [] ) {
	$id = as_schedule_single_action( time(), HOOK_NAME, $args, 'WooMS' );
	if ( ! $id ) {
		\WooMS\IntegrationDiagnostics::product_queue_failed( $args[0]['query_arg']['offset'] ?? 0 );
		$id = as_schedule_single_action( time() + MINUTE_IN_SECONDS, HOOK_NAME, $args, 'WooMS' );
		if ( ! $id ) {
			throw new \RuntimeException( 'Cannot schedule WooMS product import.' );
		}
	}
	return $id;
}

function process_rows( $rows = [], $page = null ) {
	$skipped = [];
	foreach ( $rows as $row ) {
		if ( true === ( $row['archived'] ?? false ) ) {
			$skipped['archive'][] = $row['id'];
			continue;
		}
		if ( apply_filters( 'wooms_skip_product_import', false, $row ) || 'variant' === $row['meta']['type'] ) {
			continue;
		}
		$data = apply_filters( 'wooms_product_data', [], $row );
		product_update( $row, $data, $page, $skipped );
	}
	if ( null === $page ) {
		foreach ( $skipped as $reason => $ids ) {
			\WooMS\IntegrationDiagnostics::stable_issue( $reason, $ids );
		}
	}
	return $skipped;
}

/**
 * Start manually actions
 */
function start_manually() {
	manual_action( 'manual_start', static function () {
		if ( ! set_state( [] ) && get_state() !== [] ) {
			throw new \RuntimeException( 'Cannot reset WooMS product import state.' );
		}
		do_action( 'wooms_products_sync_manual_start' );
		schedule_page();
	} );
}

function stop_manually() {
	manual_action( 'manual_stop', static function () {
		$before = get_state();
		$jobs = as_get_scheduled_actions( [
			'hook' => HOOK_NAME, 'group' => 'WooMS', 'status' => 'pending', 'per_page' => -1,
		], 'ids' );
		if ( ! empty( $before['session_id'] ) && ! current_page( $before ) ) {
			return;
		}
		\WooMS\ProductVariable::set_wait();
		$expected = null;
		if ( ! empty( $before['session_id'] ) ) {
			$before = current_state( $before, $expected );
			if ( false === $before ) {
				return;
			}
		}
		$stopped = [
			'stop_manual' => 1,
			'timestamp' => 0,
			'end_timestamp' => time(),
			'session_id' => null,
		] + $before;
		if ( ! save_import_state( $stopped, $expected ) ) {
			return;
		}
		// Cancel only jobs observed before the stop and owned by this session.
		foreach ( $jobs as $id ) {
			$args = \ActionScheduler::store()->fetch_action( $id )->get_args();
			if ( ( $args[0]['session_id'] ?? null ) === ( $before['session_id'] ?? null ) || ! $args ) {
				\ActionScheduler::store()->cancel_action( $id );
			}
		}
	} );
	exit;
}

function manual_action( $phase, $callback ) {
	$url = admin_url( 'admin.php?page=moysklad' );
	if ( ! \WooMS\IntegrationDiagnostics::manual_catalog_action( 'product', $phase, $callback ) ) {
		$url = add_query_arg( 'wooms_products_error', $phase, $url );
	}
	wp_redirect( $url );
}

function get_session_id() {
	return get_state( 'session_id' );
}


function add_product( $data_source ) {

	if ( ! apply_filters( 'wooms_add_product', true, $data_source ) ) {
		return false;
	}

	$product = new \WC_Product_Simple();

	$product->set_name( wp_filter_post_kses( $data_source['name'] ) );

	$product->update_meta_data( 'wooms_id', $data_source['id'] );

	$product->update_meta_data( 'wooms_meta', $data_source['meta'] );

	$product->update_meta_data( 'wooms_updated', $data_source['updated'] );

	if ( isset( $data_source['article'] ) ) {
		$product->set_sku( $data_source['article'] );
	}

	$product_id = $product->save();

	return $product_id;
}


/**
 * @return WC_Product | bool
 */
function product_update( array $row, array $data = [], $page = null, &$skipped = null ) {

	if ( null === $page ) {
		try {
			$type = $row['meta']['type'] ?? null;
			if ( ! in_array( $type, [ 'product', 'bundle', 'service' ], true ) ) {
				throw new \RuntimeException( 'Invalid WooMS product type.' );
			}
			$zero_price = \WooMS\CatalogPages::validate_row( $type, $row );
		} catch ( \Throwable $error ) {
			\WooMS\IntegrationDiagnostics::catalog_failure( 'product', 'processing', \WooMS\IntegrationDiagnostics::catalog_reason( $error, 'wooms_product_row_invalid' ) );
			return false;
		}
	}
	if ( true === ( $row['archived'] ?? false ) ) {
		skip_product( 'archive', $row['id'], $skipped );
		return false;
	}

	if ( null === $page ) {
		\WooMS\IntegrationDiagnostics::stable_issue( 'zero_price', $zero_price ? [ $row['id'] ] : [], [], 'point_product' );
	}
	$product_id = Helper::get_product_id_by_uuid( $row['id'] );

	if ( empty( $product_id ) && ! empty( $row['article'] ) ) {
		$product_id = wc_get_product_id_by_sku( $row['article'] );
	}

	//попытка получить id по другим параметрам
	if ( empty( $product_id ) ) {
		$product_id = apply_filters( 'wooms_get_product_id', $product_id, $row );
	}

	//создаем продукт, если не нашли
	if ( empty( intval( $product_id ) ) ) {
		if ( $page && ! current_page( $page ) ) {
			return false;
		}
		$product_id = add_product( $row );
	}


	if ( empty( intval( $product_id ) ) ) {
		Helper::log_error('Ошибка определения и добавления ИД продукта', __NAMESPACE__, $row);

		return false;
	}

	$product = wc_get_product( $product_id );
	$was_variable = $product->is_type( 'variable' );
	if ( $was_variable && ( $row['variantsCount'] ?? null ) === 0 ) {
		skip_product( 'children', $row['id'], $skipped );
		return false;
	}

	/**
	 * rename vars
	 */
	$data_api = $row;


	//save data of source
	if ( apply_filters( 'wooms_logger_enable', false ) ) {
		$product->update_meta_data( 'wooms_data_api', json_encode( $data_api, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	} else {
		$product->delete_meta_data( 'wooms_data_api' );
	}

	$data_of_source = $data_api;

	//Set session id for product
	if ( $session_id = $page['session_id'] ?? get_state( 'session_id' ) ) {
		$product->update_meta_data( 'wooms_session_id', $session_id );
	}

	$product->update_meta_data( 'wooms_updated_timestamp', date( "Y-m-d H:i:s" ) );
	$product->update_meta_data( 'wooms_updated_from_api', $data_api['updated'] );

	//update title
	if ( isset( $data_api['name'] ) and $data_api['name'] != $product->get_title() ) {
		if ( ! empty( get_option( 'wooms_replace_title' ) ) ) {
			$product->set_name( $data_api['name'] );
		}
	}

	$product_description = isset( $data_of_source['description'] ) ? $data_of_source['description'] : '';
	//update description
	if ( apply_filters( 'wooms_added_description', true, $product_description ) ) {

		if ( $product_description && ! empty( get_option( 'wooms_replace_description' ) ) ) {

			if ( get_option( 'wooms_short_description' ) ) {
				$product->set_short_description( $product_description );
			} else {
				$product->set_description( $product_description );
			}
		} else {

			if ( empty( $product->get_description() ) ) {

				if ( get_option( 'wooms_short_description' ) ) {
					$product->set_short_description( $product_description );
				} else {
					$product->set_description( $product_description );
				}
			}
		}
	}

	$product->update_meta_data( 'wooms_id', $data_api['id'] );
	$product->update_meta_data( 'wooms_id_' . $data_api['id'], 1 );

	/**
	 * reset state product
	 *
	 * @issue https://github.com/wpcraft-ru/wooms/issues/302
	 */
	$product->set_catalog_visibility( 'visible' );
	$product->set_status( 'publish' );

	$product = apply_filters( 'wooms_product_update', $product, $row, $data );
	if ( $was_variable && ! $product->is_type( 'variable' ) ) {
		skip_product( 'children', $row['id'], $skipped );
		return false;
	}

	if ( $page && ! current_page( $page ) ) {
		return false;
	}
	$product_id = $product->save();

	Helper::log(sprintf( 'Продукт: %s (%s) сохранен', $product->get_title(), $product_id ), __NAMESPACE__);

	return $product_id;

}




function skip_product( $reason, $uuid, &$skipped ) {
	if ( null === $skipped ) {
		\WooMS\IntegrationDiagnostics::stable_issue( $reason, [ $uuid ] );
	} else {
		$skipped[ $reason ][] = $uuid;
	}
}

/** A page may only replace the exact import state it read. */
function save_import_state( array $state, ?string $expected = null ): bool {
	global $wpdb;
	$key = HOOK_NAME . '_state';
	if ( null === $expected ) {
		if ( set_state( $state ) || get_state() === $state ) {
			return true;
		}
	} else {
		$old = maybe_unserialize( $expected );
		$value = apply_filters( "pre_update_option_{$key}", $state, $old, $key );
		$value = apply_filters( 'pre_update_option', $value, $key, $old );
		if ( $value !== $old ) {
			do_action( 'update_option', $key, $old, $value );
			$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
				maybe_serialize( $value ), $key, $expected
			) );
			if ( 1 === $updated ) {
				wp_cache_delete( $key, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$missing = wp_cache_get( 'notoptions', 'options' );
				if ( isset( $missing[ $key ] ) ) {
					unset( $missing[ $key ] );
					wp_cache_set( 'notoptions', $missing, 'options' );
				}
				do_action( "update_option_{$key}", $old, $value, $key );
				do_action( 'updated_option', $key, $old, $value );
				return true;
			}
		}

		$actual = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $key ) );
		if ( ! $wpdb->last_error ) {
			if ( $expected !== $actual ) {
				return false;
			}
			if ( maybe_unserialize( $actual ) === $state ) {
				return true;
			}
		}
	}
	\WooMS\IntegrationDiagnostics::catalog_failure( 'product', 'state', 'wooms_products_state_write_failed' );
	throw new \RuntimeException( 'Cannot save WooMS product import state.' );
}

// Keep TLST's non-destructive finish listeners, including those checking current_action().
function dispatch_finish( $hook, $cleanup, $complete ) {
	$priority = $complete ? false : has_action( $hook, $cleanup );
	if ( false !== $priority ) {
		remove_action( $hook, $cleanup, $priority );
	}
	try {
		do_action( $hook );
	} finally {
		if ( false !== $priority ) {
			add_action( $hook, $cleanup, $priority );
		}
	}
}

function walker_finish( $args, $summary = [] ) {
	$state = current_state( $args, $expected );
	if ( false === $state ) {
		return false;
	}

	$state['catalog_changed'] = ! empty( $summary['changed'] );
	$state['zero_prices'] = ! empty( $summary['zero_prices'] );
	if ( ! save_import_state( [ 'finish' => date( 'Y-m-d H:i:s' ), 'end_timestamp' => time() ] + $state, $expected ) ) {
		return false;
	}
	if ( function_exists( 'wp_prime_option_caches' ) ) {
		wp_prime_option_caches( [ 'wooms_notice_archive_products_walker', 'wooms_notice_children_products_walker', 'wooms_notice_zero_price' ] );
	}
	foreach ( [ 'archive', 'children' ] as $reason ) {
		\WooMS\IntegrationDiagnostics::stable_issue( $reason, $state['skipped'][ $reason ] ?? [], [
			'api_resource' => 'entity/product', 'run_id' => $args['session_id'],
		], 'products_walker' );
	}
	if ( ! current_page( $args ) ) {
		return false;
	}
	dispatch_finish( 'wooms_main_walker_finish', 'scheduleDeleteTrashProductsAfterMain', ! $state['catalog_changed'] );

	do_action( 'wooms_recount_terms' );
	// Preserve the journal until the variation finish can report both sets together.
	if ( ! $state['zero_prices'] ) {
		\WooMS\CatalogPages::finish( 'product', $args['session_id'] );
	}

	do_action( 'wooms_logger', __NAMESPACE__, sprintf( 'Основной обработчик продуктов завершил работу: %s', date( 'Y-m-d H:i:s' ) ) );

	return true;
}


function add_settings() {

	$option_name = 'wooms_batch_size';
	register_setting( 'mss-settings', $option_name );
	add_settings_field(
		$id = $option_name,
		$title = 'Количество элементов в пачке',
		$callback = function ($args) {

			printf(
				'<input type="number" name="%s" value="%s"  />',
				$args['key'],
				$args['value']
			);
			printf(
				'<p>%s</p>',
				'Опция позволяет ускорять обмен данными, но может приводить к перегрузке сервера и связанным с этим ошибкам'
			);
			printf(
				'<p>%s</p>',
				'Подробнее: <a href="https://github.com/wpcraft-ru/wooms/issues/295">https://github.com/wpcraft-ru/wooms/issues/295</a>'
			);
		},
		$page = 'mss-settings',
		$section = 'wooms_products_and_attributes',
		$args = [
			'key' => $option_name,
			'value' => get_option( $option_name, 20 ),
		]
	);

	$option_name = 'wooms_short_description';
	register_setting( 'mss-settings', $option_name );
	add_settings_field(
		$id = $option_name,
		$title = 'Использовать краткое описание продуктов вместо полного',
		$callback = function ($args) {

			printf(
				'<input type="checkbox" name="%s" value="1" %s />',
				$args['key'],
				checked( 1, $args['value'], false )
			);

			printf(
				'<p>%s</p>',
				'Подробнее: <a href="https://github.com/wpcraft-ru/wooms/issues/347">https://github.com/wpcraft-ru/wooms/issues/347</a>'
			);
		},
		$page = 'mss-settings',
		$section = 'wooms_products_and_attributes',
		$args = [
			'key' => $option_name,
			'value' => get_option( $option_name, 20 ),
		]
	);

	do_action( 'wooms_add_settings' );
}

function get_product_id_by_uuid( $uuid ) {
	$args = [
		'post_type' => [ 'product' ],
		'post_status' => 'any',
		'meta_key' => 'wooms_id',
		'meta_value' => $uuid,
	];
	$posts = get_posts( $args );

	if ( empty( $posts[0]->ID ) ) {
		return false;
	} else {
		return $posts[0]->ID;
	}
}

function walker_started() {

	$batch_size = get_option( 'wooms_batch_size', 20 );
	$query_arg_default = [
		'offset' => 0,
		'limit' => apply_filters( 'wooms_iteration_size', $batch_size ),
	];
	// set_state('query_arg', );

	$now = date( "YmdHis" );
	$state = [
		'count' => 0,
		'session_id' => $now,
		'timestamp' => $now,
		'query_arg' => $query_arg_default,
	];

	save_import_state( $state );

	do_action( 'wooms_main_walker_started' );
	do_action( 'wooms_logger', __NAMESPACE__, 'Старт основного волкера: ' . $now );
}


function render_ui() {
	if ( isset( $_GET['wooms_products_error'] ) ) {
		echo '<div class="notice notice-error"><p>Не удалось запустить или остановить импорт товаров. Подробности в журнале WooMS.</p></div>';
	}
	printf( '<h2>%s</h2>', 'Каталог и базовые продукты' );

	$strings = [];
	if ( as_next_scheduled_action( HOOK_NAME ) ) {
		printf( '<a href="%s" class="button button-secondary">Остановить синхронизацию</a>', add_query_arg( 'a', 'wooms_products_stop_import', admin_url( 'admin.php?page=moysklad' ) ) );
		$strings[] = sprintf( 'Статус: <strong>%s</strong>', 'синхронизация в процессе' );
		$strings[] = do_shortcode( '[wooms_loader_icon]' );

	} else {
		$strings[] = sprintf( 'Статус: %s', 'Завершено' );
		$strings[] = sprintf( 'Последняя успешная синхронизация: %s', Helper::get_timestamp_last_job_by_hook( HOOK_NAME ) ) ?? 'Нет данных';
		printf(
			'<a href="%s" class="button button-primary">Запустить синхронизацию продуктов вручную</a>',
			add_query_arg( 'a', 'wooms_products_start_import', admin_url( 'admin.php?page=moysklad' ) )
		);

	}
	$strings[] = sprintf( 'Очередь задач: <a href="%s">открыть</a>', admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=wooms_products_walker&orderby=schedule&order=desc' ) );


	foreach ( $strings as $string ) {
		printf( '<p>%s</p>', $string );
	}

	do_action( 'wooms_products_display_state' );
}


function get_state( $key = '' ) {
	$option_key = HOOK_NAME . '_state';
	$value = get_option( $option_key, [] );
	if ( ! is_array( $value ) ) {
		$value = [];
	}
	if ( empty( $key ) ) {
		return $value ?? [];
	}

	return $value[ $key ] ?? null;
}

function set_state( $key, $value = null ) {
	$option_key = HOOK_NAME . '_state';
	if ( empty( $value ) && is_array( $key ) ) {
		return update_option( $option_key, $key );
	}

	$state = get_option( $option_key, [] );
	if ( ! is_array( $state ) ) {
		$state = [];
	}
	$state[ $key ] = $value;
	return update_option( $option_key, $state );
}

/**
 * Meta box in product
 */
function display_metabox_for_product() {
	$post = get_post();
	$box_data = '';
	$data_id = get_post_meta( $post->ID, 'wooms_id', true );
	$data_meta = get_post_meta( $post->ID, 'wooms_meta', true );
	$data_updated = get_post_meta( $post->ID, 'wooms_updated', true );
	$wooms_updated_timestamp = get_post_meta( $post->ID, 'wooms_updated_timestamp', true );
	if ( $data_id ) {
		printf( '<div>ID товара в МойСклад: <div><strong>%s</strong></div></div>', $data_id );
	} else {
		echo '<p>Товар еще не синхронизирован с МойСклад.</p> <p>Ссылка на товар отсутствует</p>';
	}

	if ( $data_meta ) {
		printf( '<p><a href="%s" target="_blank">Посмотреть товар в МойСклад</a></p>', $data_meta['uuidHref'] );
	}

	if ( $data_updated ) {
		printf( '<div>Дата последнего обновления товара в МойСклад: <strong>%s</strong></div>', $data_updated );
	}

	if ( $wooms_updated_timestamp ) {
		printf( '<div>Дата последнего обновления из API МойСклад: <strong>%s</strong></div>', $wooms_updated_timestamp );
	}

	do_action( 'wooms_display_product_metabox', $post->ID );
}

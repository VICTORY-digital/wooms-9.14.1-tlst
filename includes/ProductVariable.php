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

	private static $pending_batches = [];

	public static function init() {
		add_action( 'action_scheduler_completed_action', [ __CLASS__, 'confirm_batch' ] );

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
	private static function schedule_start( $timestamp ) {
		$run = [
			'session_id' => self::get_session_id(),
			'run_id'     => wp_generate_uuid4(),
		];
		update_option( 'wooms_variations_run_id', $run['run_id'], true );
		delete_option( 'wooms_variations_completed' );
		as_schedule_single_action( $timestamp, self::$walker_hook_name, [ [ 'run' => $run ] ], 'WooMS' );
	}

	public static function is_current_run( $run ) {
		return ! empty( $run['run_id'] ) && $run['run_id'] === get_option( 'wooms_variations_run_id' )
			&& $run['session_id'] === self::get_session_id();
	}

	// AS can fail after walker() returns. Advance the chain only after mark_complete().
	public static function confirm_batch( $action_id ) {
		if ( ! isset( self::$pending_batches[ $action_id ] ) ) {
			return;
		}

		$batch = self::$pending_batches[ $action_id ];
		unset( self::$pending_batches[ $action_id ] );
		if ( ! self::is_current_run( $batch['run'] ) ) {
			return;
		}

		if ( isset( $batch['next'] ) ) {
			as_schedule_single_action( time(), self::$walker_hook_name, [ $batch['next'] ], 'WooMS' );
		} elseif ( ! empty( $batch['run']['session_id'] ) ) {
			update_option( 'wooms_variations_completed', $batch['run'], true );
		}
	}

	/**
	 * Walker for data variant product from MoySklad
	 */
	public static function walker( $state = [] ) {

		if ( isset( $state['run'] ) && ! self::is_current_run( $state['run'] ) ) {
			return false;
		}

		if ( empty( $state['query_arg'] ) ) {
			$state += [
				'timestamp' => date( "YmdHis" ),
				'end_timestamp' => 0,
				'count' => 0,
				'query_arg' => [
					'offset' => 0,
					'limit' => apply_filters( 'wooms_variant_iteration_size', 30 ),
				]
			];
		}

		/**
		 * issue https://github.com/wpcraft-ru/wooms/issues/296
		 */
		$url = 'entity/variant';

		$url = add_query_arg( $state['query_arg'], $url );

		$filters = [
			'archived=false'
		];

		$filters = apply_filters( 'wooms_url_get_variants_filter', $filters );

		$url = add_query_arg( 'filter', implode( ';', $filters ), $url );

		$url = apply_filters( 'wooms_url_get_variants', $url );

		try {

			do_action(
				'wooms_logger',
				__CLASS__,
				sprintf( 'Вариации. Отправлен запрос: %s', $url ),
				$state
			);

			$data = request( $url, [], 'GET', true );
			if ( ! empty( $data['errors'] ) || ! is_array( $data['rows'] ?? null ) ) {
				throw new \RuntimeException( $data['errors'][0]['error'] ?? 'Invalid MoySklad variation list response.' );
			}

			$action_id = IntegrationDiagnostics::current_action_id();
			$state['expected'] = max( $state['expected'] ?? 0, (int) ( $data['meta']['size'] ?? 0 ) );
			if ( empty( $data['rows'] ) ) {
				self::walker_finish();
				if ( $state['expected'] > $state['query_arg']['offset'] ) {
					IntegrationDiagnostics::record_incomplete_variations( $state['query_arg']['offset'], $state['expected'] );
					return true;
				}
				// Pagination advances over every row, including any that failed to import.
				if ( $action_id && isset( $state['run'] ) && $state['count'] === $state['query_arg']['offset'] ) {
					self::$pending_batches[ $action_id ] = [ 'run' => $state['run'] ];
				}
				return true;
			}

			$i = self::process_rows( $data['rows'] );

			$state['count'] += $i;
			$state['query_arg']['offset'] += count( $data['rows'] );


			do_action( 'wooms_variations_batch_end' );

			if ( $action_id && isset( $state['run'] ) ) {
				self::$pending_batches[ $action_id ] = [ 'run' => $state['run'], 'next' => $state ];
			} else {
				// Pre-upgrade jobs can finish importing, but cannot authorize hiding.
				as_schedule_single_action( time(), self::$walker_hook_name, [ $state ], 'WooMS' );
			}

			return true;
		} catch (\Exception $e) {

			Helper::log_error( $e->getMessage(), __CLASS__  );
			return false;
		}
	}

	/**
	 * process rows from api
	 */
	public static function process_rows( $rows ) {

		$i = 0;
		foreach ( $rows as $key => $row ) {

			try {
				if ( ( $row['meta']['type'] ?? null ) !== 'variant' || empty( $row['id'] ) ) {
					continue;
				}

				// Missing parents are normal outside the local catalog. Never count a
				// linked variation as imported if we could not update it.
				if ( self::update_variation( $row ) || ! Helper::get_product_id_by_uuid( $row['id'] ) ) {
					$i++;
				}

			} catch (\Exception $e) {
				Helper::log_error( $e->getMessage(), __CLASS__  );
				continue;
			}

		}

		return $i;
	}

	/**
	 * If started main walker - set wait
	 */
	public static function set_wait() {
		delete_option( 'wooms_variations_run_id' );
		as_unschedule_all_actions( self::$walker_hook_name );

	}


	/**
	 * Resetting state after completing the main walker
	 * And restart schedules for sync variations
	 */
	public static function reset_after_main_walker_finish() {
		self::schedule_start( time() );
	}


	/**
	 * Set attributes for variables
	 */
	public static function set_product_attributes_for_variation( $product_id, $data_api ) {
		$product = wc_get_product( $product_id );

		$ms_attributes = [];
		foreach ( $data_api['characteristics'] as $key => $characteristic ) {

			$attribute_label = $characteristic["name"];

			$ms_attributes[ $attribute_label ] = [
				'name' => $characteristic["name"],
				'values' => [],
			];
		}

		$values = array();
		foreach ( $data_api['characteristics'] as $key => $characteristic ) {
			$attribute_label = $characteristic["name"];

			if ( $attribute_taxonomy_id = self::get_attribute_id_by_label( $characteristic['name'] ) ) {
				$taxonomy_name = wc_attribute_taxonomy_name_by_id( (int) $attribute_taxonomy_id );
				$current_values = $product->get_attribute( $taxonomy_name );

				if ( $current_values ) {
					$current_values = explode( ', ', $current_values );
					$current_values = array_map( 'trim', $current_values );
				}
			} else {
				$current_values = $product->get_attribute( $characteristic['name'] );
				$current_values = explode( ' | ', $current_values );
			}

			if ( empty( $current_values ) ) {
				$values[] = $characteristic['value'];
			} else {
				$values = $current_values;
				$values[] = $characteristic['value'];
			}

			$values = apply_filters(
				'wooms_product_attribute_save_values',
				$values,
				$product,
				$characteristic
			);
			$ms_attributes[ $attribute_label ]['values'] = $values;
		}

		/**
		 * check unique for values
		 */
		foreach ( $ms_attributes as $key => $value ) {
			$ms_attributes[ $key ]['values'] = array_unique( $value['values'] );
		}

		$attributes = $product->get_attributes( 'edit' );

		if ( empty( $attributes ) ) {
			$attributes = array();
		}

		foreach ( $ms_attributes as $key => $value ) {
			$attribute_taxonomy_id = self::get_attribute_id_by_label( $value['name'] );
			$attribute_slug = sanitize_title( $value['name'] );

			if ( empty( $attribute_taxonomy_id ) ) {
				$attribute_object = new \WC_Product_Attribute();
				$attribute_object->set_name( $value['name'] );
				$attribute_object->set_options( $value['values'] );
				$attribute_object->set_position( 0 );
				$attribute_object->set_visible( 0 );
				$attribute_object->set_variation( 1 );
				$attributes[ $attribute_slug ] = $attribute_object;
			} else {
				//Очищаем индивидуальный атрибут с таким именем если есть
				if ( isset( $attributes[ $attribute_slug ] ) ) {
					unset( $attributes[ $attribute_slug ] );
				}
				$taxonomy_name = wc_attribute_taxonomy_name_by_id( (int) $attribute_taxonomy_id );
				$attribute_object = new \WC_Product_Attribute();
				$attribute_object->set_id( $attribute_taxonomy_id );
				$attribute_object->set_name( $taxonomy_name );
				$attribute_object->set_options( $value['values'] );
				$attribute_object->set_position( 0 );
				$attribute_object->set_visible( 0 );
				$attribute_object->set_variation( 1 );
				$attributes[ $taxonomy_name ] = $attribute_object;
			}
		}

		$attributes = apply_filters( 'wooms_product_attributes', $attributes, $data_api, $product );

		$product->set_attributes( $attributes );

		$product->save();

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
	public static function update_variation( $row ) {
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
		$product_id = Helper::get_product_id_by_uuid( $product_href );
		$product_parent = wc_get_product( $product_id );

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
			$product_parent->save();

			Helper::log(sprintf( 'Снова сохранили продукт как вариативный %s', $product_id ), __CLASS__);
		}

		if ( empty( $product_id ) ) {

			/**
			 * придумать подход при котором вариации будут фильтроваться с учетом уже доступных продуктов на сайте
			 * до этого момента, эта ошибка будет возникать постоянно
			 */
			do_action(
				'wooms_logger_error',
				__CLASS__,
				sprintf( 'Ошибка получения product_id для url %s', $product_href ),
				$row
			);

			return null;
		}

		//добавление атрибутов к основному продукту с пометкой для вариаций
		self::set_product_attributes_for_variation( $product_id, $row );

		if ( ! $variation_id = self::get_variation_by_wooms_id( $product_id, $row['id'] ) ) {
			$variation_id = self::add_variation( $product_id, $row );
		}

		$variation = wc_get_product( $variation_id );
		$variation->set_name( $row['name'] );

		$variation->set_stock_status( 'instock' );

		if ( ! empty( $row["salePrices"][0]['value'] ) ) {
			$price = $row["salePrices"][0]['value'];
		} else {
			$price = 0;
		}

		$price = floatval( $price ) / 100;
		$variation->set_price( $price );
		$variation->set_regular_price( $price );

		do_action(
			'wooms_logger',
			__CLASS__,
			sprintf( 'Цена %s сохранена (для вариации %s продукта %s)', $price, $variation_id, $product_id )
		);


		if ( $session_id = self::get_session_id() ) {
			$variation->update_meta_data( 'wooms_session_id', $session_id );
		}

		$variation = apply_filters( 'wooms_variation_save', $variation, $row, $product_id );
		$variation = apply_filters( 'wooms_variation_update', $variation, $row, $product_id );

		$variation_id = $variation->save();

		if(empty(intval($variation_id))){
			throw new \Error('$variation_id not intager');
		}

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
		if ( strpos( $uuid, 'http' ) !== false ) {
			$uuid = str_replace( 'https://online.moysklad.ru/api/remap/1.1/entity/product/', '', $uuid );
			$uuid = str_replace( 'https://online.moysklad.ru/api/remap/1.2/entity/product/', '', $uuid );
			$uuid = str_replace( 'https://api.moysklad.ru/api/remap/1.2/entity/product/', '', $uuid );
		}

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
	public static function add_variation( $product_id, $value ) {
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( absint( $product_id ) );
		$variation->set_status( 'publish' );
		$variation->set_stock_status( 'instock' );
		$r = $variation->save();

		$variation_id = $variation->get_id();
		if ( empty( $variation_id ) ) {
			return false;
		}

		update_post_meta( $variation_id, 'wooms_id', $value['id'] );

		do_action( 'wooms_add_variation', $variation_id, $product_id, $value );

		return $variation_id;
	}


	/**
	 * Start import manually
	 */
	public static function start_manually() {
		self::schedule_start( time() + 5 );
		wp_redirect( admin_url( 'admin.php?page=moysklad' ) );
	}


	/**
	 * Stopping walker imports from MoySklad
	 */
	public static function walker_finish() {


		do_action( 'wooms_wakler_variations_finish' );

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
		self::set_wait();
		self::walker_finish();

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
		$item = $data_api;

		if ( ! self::is_enable() ) {
			if ( $product->is_type( 'variable' ) ) {
				$product = new \WC_Product_Simple( $product );
			}

			return $product;
		}

		if ( empty( $item['variantsCount'] ) ) {
			if ( $product->is_type( 'variable' ) ) {
				$product = new \WC_Product_Simple( $product );
			}

			return $product;
		}

		$product_id = $product->get_id();

		if ( ! $product->is_type( 'variable' ) ) {
			$product = new \WC_Product_Variable( $product );

			do_action(
				'wooms_logger',
				__CLASS__,
				sprintf( 'Продукт изменен как вариативный %s', $product_id )
			);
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

<?php

namespace WooMS;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Опция которая позволяет синхронизировать продукт по отдельности
 */
class ProductSingleSync
{

  public static $state_key = 'wooms_product_single_sync_state';

  /**
   * The Init
   */
  public static function init()
  {
    add_action('wooms_display_product_metabox', array(__CLASS__, 'display_checkbox'));
    add_action('woocommerce_update_product', array(__CLASS__, 'product_save'), 100);

    add_action('wooms_product_single_update_schedule', array(__CLASS__, 'update_variations'));

    add_action('init', [__CLASS__, 'add_schedule_hook']);
  }


  public static function is_wait()
  {
    if (self::get_state('end_timestamp')) {
      return true;
    }

    return false;
  }


  /**
   * Cron task restart
   */
  public static function add_schedule_hook()
  {
    if (self::is_wait() || get_transient('wooms_single_failed')) {
      return;
    }

    $hook = 'wooms_product_single_update_schedule';
    IntegrationDiagnostics::ensure_scheduled($hook,
      static fn() => as_schedule_single_action(time() + 30, $hook, self::get_state(), 'WooMS'));
  }


  /**
   * get_state
   */
  public static function get_state($key = '')
  {
    if (!$state = get_transient(self::$state_key)) {
      $state = [];
    }

    if (empty($key)) {
      return $state;
    }

    if (isset($state[$key])) {
      return $state[$key];
    } else {
      return null;
    }
  }


  /**
   * set_state
   */
  public static function set_state($key = '', $value = '')
  {

    $state = get_transient(self::$state_key);

    if (is_array($state)) {
      $state[$key] = $value;
    } else {
      $state = [
        $key => $value
      ];
    }

    set_transient(self::$state_key, $state);

    return $state;
  }


  /**
   * update_variations
   */
  public static function update_variations($product_id = 0)
  {
    if (empty($product_id)) {
      $product_id = self::get_state('product_id');
    }

    if (empty($product_id)) {
      $product_id = self::get_update_variations_product_id();
    }

    if (empty($product_id)) {
      return false;
    }

    $product = wc_get_product($product_id);
    $wooms_id = $product ? $product->get_meta('wooms_id', true) : null;
    if (!is_string($wooms_id) || !wp_is_uuid($wooms_id)) {
      IntegrationDiagnostics::catalog_failure('variant', 'processing', 'wooms_single_product_link_invalid', ['post_id' => (int) $product_id]);
      throw new \RuntimeException('Invalid WooMS single product link.');
    }

    $url_args = array(
      'limit'  => 20,
      'offset' => 0,
    );

    if ($offset = self::get_state('offset')) {
      $url_args['offset'] = $offset;
    }

    $url = self::variants_url($wooms_id, $url_args);

    do_action(
      'wooms_logger',
      __CLASS__,
      sprintf('API запрос на вариации: %s (продукт ID %s)', $url, $product_id)
    );

    $data_api = IntegrationDiagnostics::catalog_request($url);
    $offset = (int) $url_args['offset'];
    $failure = [];
    try {
      $rows = CatalogPages::accept('variant', $wooms_id, $url_args, $data_api, $failure, $url, false, 'single', $summary);
      if ($failure) {
        throw new \RuntimeException('Incomplete single variation page.');
      }
    } catch (\Throwable $error) {
      self::set_state('offset', 0);
      set_transient('wooms_single_failed', 1, HOUR_IN_SECONDS);
      IntegrationDiagnostics::catalog_failure('variant', 'pagination', IntegrationDiagnostics::catalog_reason($error, 'wooms_single_variation_page_invalid'), ['post_id' => (int) $product_id, 'offset' => $offset]);
      throw $error;
    }

    if (!$rows) {
      IntegrationDiagnostics::stable_issue('zero_price', $summary['zero_prices'], ['api_resource' => 'entity/variant'], 'point_variant');
      CatalogPages::finish('single', $wooms_id);
      $product->delete_meta_data('wooms_need_update_variations');
      $product->save();
      self::set_state('product_id', 0);
      self::set_state('offset', 0);
      return true;
    }

    foreach ($rows as $item) {
      if (!ProductVariable::update_variation($item)) {
        self::set_state('offset', 0);
        IntegrationDiagnostics::catalog_failure('variant', 'processing', 'wooms_single_variation_save_failed', ['post_id' => (int) $product_id, 'offset' => $offset]);
        throw new \RuntimeException('WooMS single variation update failed.');
      }
    }

    self::set_state('offset', $offset + count($rows));

    return true;
  }


  /**
   * Find the product that need to be updated
   */
  public static function get_update_variations_product_id()
  {

    $args = [
      'post_type'      => 'product',
      'post_status'      => 'any',
      'posts_per_page' => 1,
      'meta_query'     => [
        [
          'key'     => 'wooms_need_update_variations',
          'compare' => 'EXISTS',
        ],
      ],
    ];

    $posts = get_posts($args);

    if (empty($posts)) {
      self::set_state('product_id', 0);
      self::set_state('end_timestamp', time());
      return false;
    }

    if (isset($posts[0]->ID)) {
      $product_id = $posts[0]->ID;
      self::set_state('product_id', $product_id);

      return $product_id;
    }

    return false;
  }


  /**
   * save
   */
  public static function product_save($product_id)
  {
    if (!isset($_REQUEST['wooms_product_single_sync'])) {
      return;
    }


    if (!empty($_REQUEST['wooms_product_single_sync'])) {

      remove_action('woocommerce_update_product', array(__CLASS__, 'product_save'), 100);

      self::sync($product_id);
      self::set_state('end_timestamp', 0);

      add_action('woocommerce_update_product', array(__CLASS__, 'product_save'), 100);
    }
  }

  public static function variants_url($uuid, array $query)
  {
    return add_query_arg($query, 'entity/variant/?filter=archived=false;productid=' . $uuid);
  }

  public static function product_url($uuid)
  {
    $url = 'entity/assortment?filter=id=' . $uuid;

    // Расширяем атрибуты для получения имен справочников
    if ( \WooMS\ProductAttributes::is_enabled() ) {
      $url = add_query_arg( 'expand', 'attributes', $url );
    }

    return $url;
  }

  public static function product_row($data, $uuid)
  {
    $row = $data['rows'][0] ?? null;
    if (!empty($data['errors']) || !is_array($data['rows'] ?? null) || count($data['rows']) !== 1 || ($row['id'] ?? null) !== $uuid
        || (array_key_exists('archived', $row) && !is_bool($row['archived']))) {
      return false;
    }
    return $row;
  }

  /**
   * sync
   */
  public static function sync($product_id = '')
  {
    if (empty($product_id)) {
      return false;
    }

    $product = wc_get_product($product_id);
    if ( ! $product ) {
      return false;
    }

    $uuid = $product->get_meta('wooms_id', true);
    if (empty($uuid)) {
      do_action('wooms_logger', __CLASS__, 'Ошибка: UUID не найден для товара ' . $product_id);
      return false;
    }

    $url = self::product_url($uuid);
    $data = IntegrationDiagnostics::catalog_request($url);
    $row = self::product_row($data, $uuid);
    if (!$row) {
      IntegrationDiagnostics::catalog_failure('product', 'pagination', 'wooms_single_product_page_invalid', ['post_id' => (int) $product_id]);
      return false;
    }

    do_action('wooms_product_data_item', $row);

    if (true === ($row['archived'] ?? false) || empty($row['variantsCount'])) {
      return false;
    }

    // Пересоздаем объект, чтобы подтянуть изменения, сделанные в do_action (например, даты)
    $product = wc_get_product($product_id);
    $product->update_meta_data('wooms_need_update_variations', 1);

    $product->save();

    return true;
  }


  /**
   * display_checkbox
   */
  public static function display_checkbox($product_id = '')
  {

    $product = wc_get_product($product_id);
    $need_update_variations = $product->get_meta('wooms_need_update_variations', true);
    echo '<hr/>';
    if (empty($need_update_variations)) {
      printf(
        '<input id="wooms-product-single-sync" type="checkbox" name="wooms_product_single_sync"> <label for="wooms-product-single-sync">%s</label>',
        'Синхронизировать отдельно'
      );
    } else {
      printf('<p>%s</p>', 'Вариации ждут очереди на обновление');
    }

    printf(
      '<p><a href="%s">%s</a></p>',
      admin_url('admin.php?page=wc-status&tab=action-scheduler&s=wooms_product_single_update_schedule&orderby=schedule&order=desc'),
      'Открыть очередь задач'
    );
  }
}

ProductSingleSync::init();

<?php

namespace WooMS;

use function WooMS\request;


/**
 * Send statuses from moysklad.ru to WooCommerce
 */
class OrderUpdateFromMoySklad
{

    /**
     * этот хук является ключем для ActionSheduler и для метаполя, по которому определяются заказы для обновления.
     */
    public static $hook_order_update_from_moysklad = 'wooms_order_update_from_moysklad';
    public static $hook_process_webhook = 'wooms_process_order_webhook';
    public static $hook_dispatch_webhook_batch = 'wooms_dispatch_order_webhook_batch';
    public static $state_key = 'wooms_order_update_from_moysklad_state';
    private static $webhook_secret_option = 'wooms_webhook_secret';
    private static $webhook_replay_prefix = 'wooms_webhook_replay_';
    private static $webhook_rate_prefix = 'wooms_webhook_rate_';
    // Leave room below the Action Scheduler DB store's 8000-byte JSON args limit.
    private const WEBHOOK_BATCH_ARGS_BUDGET = 7000;
    private static $webhook_started_at;
    private static ?\WeakMap $webhook_timings = null;
    private const WEBHOOK_RESPONSE_LIMIT_MS = 1500;

    /**
     * The init
     */
    public static function init()
    {
        self::$webhook_started_at = microtime(true);
        // add_action('init', function () {
        //     if (!isset($_GET['dd'])) {
        //         return;
        //     }

        //     self::update_order_from_moysklad(23690);

        //     die("ddd");
        // });

        add_action(self::$hook_order_update_from_moysklad, array(__CLASS__, 'process_order_update'));

        add_action('rest_api_init', array(__CLASS__, 'add_route'));
        add_filter('rest_post_dispatch', array(__CLASS__, 'log_webhook_response'), PHP_INT_MAX, 3);
        add_action(self::$hook_process_webhook, array(__CLASS__, 'process_order_webhook'), 10, 4);
        add_action(self::$hook_dispatch_webhook_batch, array(__CLASS__, 'dispatch_order_webhook_batch'), 10, 3);

        add_action('init', array(__CLASS__, 'add_schedule_hook'));

        add_action('wooms_check_orders_for_sync_from_moysklad', array(__CLASS__, 'batch_handler'));


        add_action('admin_init', array(__CLASS__, 'add_settings'), 100);

        add_filter('wooms_update_order_from_moysklad', array(__CLASS__, 'update_order_status'), 11, 3);
        add_filter('wooms_update_order_from_moysklad', array(__CLASS__, 'update_order_items'), 15, 3);

        add_filter('wooms_skip_order_update', array(__CLASS__, 'skip_order_update_from_site'), 10, 2);

        add_action('woocommerce_before_order_object_save', array(__CLASS__, 'lock_callback_update'));
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', array(__CLASS__, 'map_webhook_order_query'), 10, 2);
    }


    public static function lock_callback_update($order)
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        //если стоит задача на апдейт из МойСклад, то пропускаем
        $marker = self::get_order_meta($order->get_id(), self::$hook_order_update_from_moysklad);
        if ($marker && (!is_array($marker) || 'failed' !== ($marker['status'] ?? ''))) {
            return;
        }

        $order->update_meta_data('lock_callback_update', 1);
    }


    /**
     * update_order_status
     *
     * use hook wooms_update_order_from_moysklad
     *
     * @param \WC_Order $order
     *
     * @return \WC_Order - order object
     */
    public static function update_order_status($order, $data_api, $snapshot = null)
    {
        if (!self::is_enable()) {
            return $order;
        }

        $state_name = is_array($snapshot) && array_key_exists('state_name', $snapshot)
            ? $snapshot['state_name'] : self::fetch_order_status($data_api);
        if (null === $state_name) {
            return $order;
        }

        $statuses_match_default = array(
            'wc-pending' => 'Новый',
            'wc-processing' => 'Подтвержден',
            'wc-on-hold' => 'Новый',
            'wc-completed' => 'Отгружен',
            'wc-cancelled' => 'Отменен',
            'wc-refunded' => 'Возврат',
            'wc-failed' => 'Не удался',
        );

        $statuses_match = get_option('wooms_order_statuses_from_moysklad', $statuses_match_default);

        foreach ($statuses_match as $status_key => $status_name) {

            if ($status_name == $state_name && $order->get_status() != $status_key) {
                $order->set_status($status_key, sprintf('Выбран статус через МойСклад: "%s"', $status_name));
            }
        }

        return $order;
    }

    /**
     * update_order_items
     *
     * @param \WC_Order $order
     *
     * @return \WC_Order - order object
     */
    public static function update_order_items($order, $data_api, $snapshot = null)
    {
        $items = is_array($snapshot) && array_key_exists('items', $snapshot)
            ? $snapshot['items'] : self::fetch_order_items($data_api);
        if (null === $items) {
            return $order;
        }
        $data_api_wooms_id_array = [];
        foreach ($items as $item) {
            $row = $item['row'];
            $product_uuid = $item['uuid'];
            $data_api_wooms_id_array[] = $product_uuid;

            if ($item_id = self::get_order_item_id_by_wooms_id($product_uuid, $order)) {
                $line_item = new \WC_Order_Item_Product($item_id);
            } else {
                $line_item = new \WC_Order_Item_Product();
            }

            $line_item->set_product($item['product']);
            $line_item->set_order_id($order->get_id());
            $line_item->set_quantity($row['quantity']);

            $total = floatval($row['quantity'] * $row['price'] / 100);

            $discount = $row['discount'] ?? 0;

            if (empty($discount)) {
                $line_item->set_total($total);
            } else {
                $total_with_discont = $total - ($total * $discount / 100);
                $line_item->set_total($total_with_discont);
            }

            $line_item->set_subtotal($total);

            $line_item->update_meta_data('wooms_id', $product_uuid);
            $line_item->set_total_tax(0);

            // if(!empty($row['vat'])){

            //     $tax = $row['vat'];

            //     if(empty($total_with_discont)){
            //         $tax_total = $tax * $total;
            //     } else {
            //         $tax_total = $tax * $total_with_discont;
            //     }

            //     $line_item->set_tax_class(strval($tax));
            //     $line_item->set_total_tax($tax_total);
            // }

            if (!$line_item->save()) {
                throw new \RuntimeException('Could not save an updated order line');
            }

            // $items = $order->get_items();
        }


        //delete old line items
        foreach ($order->get_items('line_item') as $line_item) {

            if ($wooms_id = self::get_wooms_id_from_line_item($line_item)) {

                if (!in_array($wooms_id, $data_api_wooms_id_array)) {
                    $order->remove_item($line_item->get_id());
                }
            }
        }


        // $order->calculate_totals();
        // $order->save();

        return $order;
    }

    /** Fetch all provider inputs before filters can persist any order changes. */
    private static function fetch_order_status(array $data)
    {
        if (!self::is_enable() || !isset($data['state'])) {
            return null;
        }
        $href = $data['state']['meta']['href'] ?? null;
        if (!is_string($href) || false === MoySkladApiUrl::normalize($href)) {
            throw new \RuntimeException('Invalid MoySklad order state address');
        }
        $state = request($href);
        if (!is_array($state) || !empty($state['errors']) || !is_string($state['name'] ?? null) || '' === $state['name']) {
            throw new \RuntimeException('MoySklad order state request failed');
        }
        return $state['name'];
    }

    /** Resolve and validate every position and local product before the first line write. */
    private static function fetch_order_items(array $data)
    {
        if (!isset($data['positions'])) {
            return null;
        }
        $href = $data['positions']['meta']['href'] ?? null;
        if (!is_string($href) || false === MoySkladApiUrl::normalize($href)) {
            throw new \RuntimeException('Invalid MoySklad order positions address');
        }
        $rows = array();
        $seen = array();
        $size = null;
        $path = wp_parse_url(MoySkladApiUrl::normalize($href), PHP_URL_PATH);
        while ($href) {
            $url = MoySkladApiUrl::normalize($href);
            if (false === $url || isset($seen[$url]) || wp_parse_url($url, PHP_URL_PATH) !== $path) {
                throw new \RuntimeException('Invalid MoySklad positions pagination');
            }
            $seen[$url] = true;
            $page = request($url);
            if (!is_array($page) || !empty($page['errors']) || !is_array($page['rows'] ?? null)
                || ($page['rows'] && array_keys($page['rows']) !== range(0, count($page['rows']) - 1))) {
                throw new \RuntimeException('MoySklad order positions request failed');
            }
            if (isset($page['meta']['size'])) {
                if (!is_numeric($page['meta']['size']) || (float) $page['meta']['size'] !== (float) (int) $page['meta']['size']
                    || $page['meta']['size'] < 0 || ($size !== null && $size !== (int) $page['meta']['size'])) {
                    throw new \RuntimeException('MoySklad positions changed during pagination');
                }
                $size = (int) $page['meta']['size'];
            }
            if (isset($page['meta']['offset']) && (int) $page['meta']['offset'] !== count($rows)) {
                throw new \RuntimeException('Incomplete MoySklad order positions');
            }
            $rows = array_merge($rows, $page['rows']);
            $href = $page['meta']['nextHref'] ?? '';
            if (($size !== null && count($rows) > $size) || ($href && (!is_string($href) || !$page['rows'] || $size === null || count($rows) >= $size))) {
                throw new \RuntimeException('Invalid MoySklad positions pagination');
            }
        }
        if ($size !== null && $size !== count($rows)) {
            throw new \RuntimeException('Incomplete MoySklad order positions');
        }
        $shipment = self::get_shipment_product_href();
        if (get_option('wooms_order_shipment_item_code') && !$shipment) {
            throw new \RuntimeException('MoySklad shipment service request failed');
        }
        $shipment = $shipment ? MoySkladApiUrl::normalize($shipment) : false;
        $items = array();
        foreach ($rows as $row) {
            $href = $row['assortment']['meta']['href'] ?? null;
            $url = MoySkladApiUrl::normalize($href);
            if (false === $url) {
                throw new \RuntimeException('Invalid MoySklad order assortment address');
            }
            if ($shipment && $url === $shipment) {
                continue;
            }
            foreach (array('quantity', 'price') as $field) {
                if (!is_numeric($row[$field] ?? null) || !is_finite((float) $row[$field])) {
                    throw new \RuntimeException('Invalid MoySklad order position ' . $field);
                }
            }
            if (isset($row['discount']) && (!is_numeric($row['discount']) || !is_finite((float) $row['discount']))) {
                throw new \RuntimeException('Invalid MoySklad order position discount');
            }
            $uuid = basename(wp_parse_url($url, PHP_URL_PATH));
            $product = wc_get_product(wooms_get_product_id_by_uuid($uuid));
            if (!$product instanceof \WC_Product) {
                throw new \RuntimeException('MoySklad order position is not linked to a local product: ' . $uuid);
            }
            $items[] = array('uuid' => $uuid, 'row' => $row, 'product' => $product);
        }
        return $items;
    }

    /**
     * get item_id from order and wooms_id
     *
     * @param string $wooms_uuid
     * @param \WC_Order $order
     */
    public static function get_order_item_id_by_wooms_id($wooms_uuid, $order)
    {
        if (empty($wooms_uuid)) {
            return false;
        }

        $line_items = $order->get_items('line_item');

        foreach ($line_items as $line_item) {

            $wooms_id = self::get_wooms_id_from_line_item($line_item);

            if ($wooms_id == $wooms_uuid) {
                return $line_item->get_id();
            }
        }

        return false;
    }


    /**
     * Get wooms id from line item
     *
     * @param \WC_Order_Item_Product $line_item
     */
    public static function get_wooms_id_from_line_item($line_item)
    {
        $wooms_id = $line_item->get_meta('wooms_id', true);
        if (empty($wooms_id)) {

            $product_id = $line_item->get_variation_id();
            if (empty($product_id)) {
                $product_id = $line_item->get_product_id();
            }
            $wooms_id = get_post_meta($product_id, 'wooms_id', true);
        }

        if (empty($wooms_id)) {
            return false;
        }

        return $wooms_id;
    }


    /**
     * Skip order update from site, if exist task to update from MoySklad
     *
     * @param bool $skip
     * @param \WC_Order $order
     *
     * @return bool - skip or no
     */
    public static function skip_order_update_from_site($skip, $order)
    {
        if (!self::is_enable()) {
            return $skip;
        }

        $task_exist = self::get_order_meta($order->get_id(), self::$hook_order_update_from_moysklad);

        if ($task_exist && (!is_array($task_exist) || 'failed' !== ($task_exist['status'] ?? ''))) {
            return true;
        }

        return $skip;
    }


    public static function get_shipment_product_href()
    {
        if ($href = get_transient('wooms_shipment_href')) {
            return $href;
        }

        if (!$code = get_option('wooms_order_shipment_item_code')) {
            return false;
        }

        $url_api = sprintf('entity/service?filter=code=%s', $code);

        $data = request($url_api);

        if (empty($data['rows'][0]['meta']['href'])) {
            return false;
        }

        $href = $data['rows'][0]['meta']['href'];
        set_transient('wooms_shipment_href', $href, 60);

        return $href;
    }


    public static function batch_handler()
    {

        if (!self::is_enable()) {
            return;
        }

        $order_ids = self::query_webhook_order_ids(array(array(
            'key' => self::$hook_order_update_from_moysklad,
            'compare' => 'EXISTS',
        )));


        $has_pending = false;
        foreach (array_chunk($order_ids, 100) as $chunk) {
            foreach ($chunk as $order_id) {
                $context = self::get_order_update_context($order_id, true);
                if (!$context || 'pending' !== $context['status']) {
                    continue;
                }
                $has_pending = true;
                try {
                    self::enqueue_webhook_action(self::$hook_order_update_from_moysklad, self::get_order_update_action_args($order_id, $context));
                } catch (\Throwable $exception) {
                    do_action('wooms_logger_error', __CLASS__, 'Не удалось сохранить задачу обновления заказа МойСклад', array(
                        'phase' => 'final_enqueue', 'order_id' => $order_id, 'request_id' => $context['request_id'],
                        'generation' => $context['generation'], 'error' => $exception->getMessage(),
                    ));
                }
            }
        }
        self::set_state('is_wait', $has_pending ? 0 : 1);
    }

    /**
     * Map this plugin's metadata constraints to the legacy order query.
     *
     * @internal
     * @param array $query WordPress query arguments.
     * @param array $query_vars WooCommerce order query arguments.
     * @return array
     */
    public static function map_webhook_order_query($query, $query_vars)
    {
        if (isset($query_vars['wooms_webhook_meta_query'])) {
            $query['meta_query'][] = $query_vars['wooms_webhook_meta_query'];
        }
        return $query;
    }

    private static function query_webhook_order_ids(array $meta_query, $limit = -1)
    {
        $args = array('type' => 'shop_order', 'status' => 'any', 'return' => 'ids',
            'limit' => $limit, 'orderby' => 'ID', 'order' => 'ASC', 'cache_results' => false);
        $hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $args[$hpos ? 'meta_query' : 'wooms_webhook_meta_query'] = $meta_query;
        return array_map('intval', wc_get_orders($args));
    }

    /** Refresh a separate object so a cached caller keeps its unsaved metadata. */
    private static function get_fresh_order($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return false;
        }
        $order = clone $order;
        $order->read_meta_data(true);
        return $order;
    }

    private static function get_order_meta($order_id, $key)
    {
        $order = self::get_fresh_order($order_id);
        return $order ? $order->get_meta($key, true, 'edit') : '';
    }

    /**
     * Compare and change authoritative metadata under a shared order lease.
     * Null deletes the key. A superseded value returns false; storage failure throws.
     * No provider request or explicit order save belongs in this critical section.
     *
     * @return bool
     */
    private static function change_order_meta($order_id, $key, $expected, $next)
    {
        $lock = OrderWebhookLock::acquire('order-state:' . $order_id);
        if (is_wp_error($lock)) {
            throw new \RuntimeException($lock->get_error_message());
        }
        try {
            $order = self::get_fresh_order($order_id);
            if (!$order || $order->get_meta($key, true, 'edit') !== $expected) {
                return false;
            }
            self::require_webhook_lock($lock);
            if (null === $next) {
                $order->delete_meta_data($key);
            } else {
                $order->update_meta_data($key, $next);
            }
            // HPOS may otherwise trigger a full order save, including outbound hooks.
            $meta_only = static function () { return false; };
            add_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', $meta_only, PHP_INT_MAX);
            try {
                $order->save_meta_data();
            } finally {
                remove_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', $meta_only, PHP_INT_MAX);
            }
            $order->read_meta_data(true);
            if ($order->get_meta($key, true, 'edit') !== (null === $next ? '' : $next)) {
                throw new \RuntimeException('WooCommerce order metadata could not be persisted');
            }
            return true;
        } finally {
            self::release_webhook_lock($lock, array('order_id' => $order_id, 'meta_key' => $key));
        }
    }

    /** Adopt pre-upgrade scalar markers once, preserving newer notification generations. */
    private static function get_order_update_context($order_id, $adopt_legacy = false)
    {
        $marker = self::get_order_meta($order_id, self::$hook_order_update_from_moysklad);
        if ($adopt_legacy && $marker && !is_array($marker)) {
            $uuid = strtolower((string) self::get_order_meta($order_id, 'wooms_id'));
            if (!$uuid) {
                self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $marker, null);
                return false;
            }
            $context = array('request_id' => 'legacy-' . wp_generate_uuid4(), 'order_uuid' => $uuid,
                'generation' => wp_generate_uuid4(), 'status' => 'pending');
            self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $marker, $context);
            $marker = self::get_order_meta($order_id, self::$hook_order_update_from_moysklad);
        }
        if (!is_array($marker) || empty($marker['request_id']) || empty($marker['order_uuid']) || empty($marker['generation'])
            || !in_array($marker['status'] ?? '', array('pending', 'failed'), true)) {
            return false;
        }
        return $marker;
    }

    private static function get_order_update_action_args($order_id, array $context)
    {
        return array('data' => array('post_id' => $order_id, 'request_id' => $context['request_id'],
            'order_uuid' => $context['order_uuid'], 'generation' => $context['generation'], 'attempt' => 0));
    }

    /** The legacy AS hook receives one nested data argument, including its persisted attempt. */
    public static function process_order_update($args)
    {
        if (!is_array($args) || empty($args['post_id'])) {
            return;
        }
        $order_id = (int) $args['post_id'];
        $context = self::get_order_update_context($order_id);
        if (empty($args['generation'])) {
            // Old scheduled actions only initiate adoption; they must not execute a newer generation.
            if (!$context && ($context = self::get_order_update_context($order_id, true))) {
                self::enqueue_webhook_action(self::$hook_order_update_from_moysklad, self::get_order_update_action_args($order_id, $context));
            }
            return;
        }
        if (!$context || $context['generation'] !== $args['generation'] || $context['request_id'] !== ($args['request_id'] ?? '')
            || $context['order_uuid'] !== ($args['order_uuid'] ?? '')) {
            return;
        }
        $attempt = $args['attempt'] ?? 0;
        try {
            if ('failed' === $context['status']) {
                $active = $context;
                $active['status'] = 'pending';
                if (!self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $context, $active)) {
                    throw new \RuntimeException('Could not resume the failed order update');
                }
                $context = $active;
            }
            if (!self::is_enable()) {
                throw new \RuntimeException('Order updates from MoySklad are disabled');
            }
            self::update_order_from_moysklad($order_id, $context);
            // A webhook received during the provider request owns a different marker and keeps its work.
            self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $context, null);
        } catch (\Throwable $exception) {
            $log = array('phase' => 'final_update', 'order_id' => $order_id, 'request_id' => $context['request_id'],
                'order_uuid' => $context['order_uuid'], 'generation' => $context['generation'], 'attempt' => $attempt,
                'error' => $exception->getMessage());
            if (self::get_order_meta($order_id, self::$hook_order_update_from_moysklad) !== $context) {
                $log['superseded'] = true;
                do_action('wooms_logger_error', __CLASS__, 'Ошибка устаревшей задачи обновления заказа МойСклад', $log);
                throw $exception;
            }
            $retry = OrderWebhookRetries::schedule_final_retry($args, $attempt);
            $next = $context;
            $next['status'] = is_wp_error($retry) ? 'failed' : 'pending';
            if (!self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $context, $next)) {
                $log['marker_error'] = 'Could not persist the terminal update state';
            }
            self::report_webhook_failure($exception, $retry, $log);
        }
    }

    /**
     * update_order_from_moysklad
     */
    public static function update_order_from_moysklad($order_id = 0, $context = null)
    {
        if (empty($order_id)) {
            return false;
        }

        $order_id = intval($order_id);
        if (!$order = self::get_fresh_order($order_id)) {
            return false;
        }

        $wooms_id = strtolower((string) $order->get_meta('wooms_id', true));
        if (!$wooms_id || ($context && $context['order_uuid'] !== $wooms_id)) {
            return false;
        }

        $url_api = sprintf('entity/customerorder/%s', $wooms_id);

        $data = request($url_api);
        if (!is_array($data) || !empty($data['errors']) || !is_string($data['id'] ?? null)
            || strtolower($data['id']) !== $wooms_id || !is_numeric($data['sum'] ?? null) || !is_finite((float) $data['sum'])) {
            throw new \RuntimeException('Invalid MoySklad customer order response');
        }
        $snapshot = array();
        if (false !== has_filter('wooms_update_order_from_moysklad', array(__CLASS__, 'update_order_status'))) {
            $snapshot['state_name'] = self::fetch_order_status($data);
        }
        if (false !== has_filter('wooms_update_order_from_moysklad', array(__CLASS__, 'update_order_items'))) {
            $snapshot['items'] = self::fetch_order_items($data);
        }
        if (strtolower((string) self::get_order_meta($order_id, 'wooms_id')) !== $wooms_id
            || ($context && self::get_order_meta($order_id, self::$hook_order_update_from_moysklad) !== $context)) {
            return false;
        }
        $order = apply_filters('wooms_update_order_from_moysklad', $order, $data, $snapshot);
        if (!$order instanceof \WC_Order || $order->get_id() !== $order_id) {
            throw new \RuntimeException('Order update filter did not return the expected WooCommerce order');
        }
        self::persist_order_changes($order);
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            throw new \RuntimeException('Updated WooCommerce order could not be reloaded');
        }
        self::persist_order_changes($order);
        self::persist_order_changes($order, true);

        $sum = number_format($data['sum'] / 100, 2, '.', '');
        if ($sum != $order->get_total()) {
            do_action(
                'wooms_logger_error',
                __CLASS__,
                sprintf('Ошибка в сумме Заказа после обновления данных из МойСклад (сумма МС %s, сумма на сайте %s)', $sum, $order->get_total())
            );
        }

        do_action('wooms_update_order_from_moysklad_after_save', $order, $data);

        do_action(
            'wooms_logger',
            __CLASS__,
            sprintf('Заказ обновился данными из МойСклад (id %s, номер %s)', $order->get_id(), $order->get_order_number())
        );

        return $order_id;
    }

    /**
     * WC_Order::save() can swallow an Exception and still return its ID.
     * Observe the public save lifecycle to detect that failure, including saves
     * inside calculate_totals(), without replacing the data store or logger.
     * A custom store silently dropping writes without an exception is outside
     * this signal's contract; this is not transactional verification.
     */
    private static function persist_order_changes($order, $calculate = false)
    {
        $started = 0;
        $completed = 0;
        $before = static function ($candidate) use ($order, &$started) {
            if ($candidate === $order) { $started++; }
        };
        $after = static function ($candidate) use ($order, &$completed) {
            if ($candidate === $order) { $completed++; }
        };
        add_action('woocommerce_before_order_object_save', $before, PHP_INT_MIN);
        add_action('woocommerce_after_order_object_save', $after, PHP_INT_MAX);
        try {
            $result = $calculate ? $order->calculate_totals() : $order->save();
            if (!$started || $started !== $completed || ($calculate ? false === $result : $result !== $order->get_id())) {
                throw new \RuntimeException('WooCommerce order save did not complete');
            }
        } finally {
            remove_action('woocommerce_before_order_object_save', $before, PHP_INT_MIN);
            remove_action('woocommerce_after_order_object_save', $after, PHP_INT_MAX);
        }
    }


    /**
     * Setup schedule
     *
     * @return mixed
     */
    public static function add_schedule_hook()
    {
        if (self::is_wait()) {
            as_unschedule_all_actions('wooms_check_orders_for_sync_from_moysklad');
            return;
        }

        if (!self::is_enable()) {
            as_unschedule_all_actions('wooms_check_orders_for_sync_from_moysklad');
            return;
        }

        if (false == as_next_scheduled_action('wooms_check_orders_for_sync_from_moysklad')) {
            as_schedule_recurring_action(time(), MINUTE_IN_SECONDS, 'wooms_check_orders_for_sync_from_moysklad', [], 'WooMS');
        }
    }


    /**
     * check wait state
     */
    public static function is_wait()
    {

        if (self::get_state('is_wait')) {
            return true;
        }

        return false;
    }


    /**
     * get state data
     */
    public static function get_state($key = '')
    {
        if (!$state = get_option(self::$state_key)) {
            $state = [];
            update_option(self::$state_key, $state);
        }

        if (empty($key)) {
            return $state;
        }

        if (empty($state[$key])) {
            return null;
        }

        return $state[$key];
    }

    /**
     * set state data
     */
    public static function set_state($key, $value)
    {

        if (!$state = get_option(self::$state_key)) {
            $state = [];
        }

        if (is_array($state)) {
            $state[$key] = $value;
        } else {
            $state = [];
            $state[$key] = $value;
        }

        update_option(self::$state_key, $state);
    }


    /**
     * Enable webhooks from MoySklad
     */
    public static function display_wooms_enable_webhooks()
    {
        $option = 'wooms_enable_webhooks';
        printf('<input type="checkbox" name="%s" value="1" %s />', $option, checked(1, get_option($option), false));

        printf(
            '<p><small>%s</small></p>',
            'Передатчик статусов из Мой Склад может работать только с 1 сайтом и только на платных тарифах сервиса Мой склад. Если вы используете платные тарифы, включите данную опцию.'
        );

        self::get_status_order_webhook();
    }

    /**
     * get_status_order_webhook
     */
    public static function get_status_order_webhook()
    {

        $check    = self::check_webhooks_and_try_fix();
        $url      = 'entity/webhook?limit=50';
        $data     = request($url);

        $webhooks = array();

        if (!empty($data['rows'])) {
            foreach ($data['rows'] as $row) {
                if (self::is_protected_webhook_url($row['url'])) {
                    $webhooks[$row['id']] = array(
                        'entityType' => $row['entityType'],
                        'url'        => $row['url'],
                        'method'     => $row['method'],
                        'enabled'    => $row['enabled'],
                        'action'     => $row['action'],
                    );
                }
            }
        }

        if (empty(get_option('wooms_enable_webhooks'))) {
            if (empty($webhooks)) {
                echo "Хук на стороне МойСклад отключен в соответствии с настройкой";
            } else {
                echo "Что то пошло не так. Хук на стороне МойСклад остался включен в нарушении настроек.";
            }
        } else {
            if (empty($webhooks)) {
                echo "Что то пошло не так. Хук на стороне МойСклад отключен в нарушении настройки. Попробуйте отключить и включить снова. Если не поможет - обратитесь в техподдержку.";
            } else {
                echo "Хук на стороне МойСклад добавлен в соответствии с настройки";
            }
        }
        echo '<p><small>Ссылка для приема данных из системы МойСклад защищена персональным ключом.</small></p>';

        if (!empty($data["errors"][0]["error"])) {
            $msg = $data["errors"][0]["error"];
            printf('<p><strong>%s</strong></p>', $msg);
        }
    }

    /**
     * Check isset hook and fix if not isset
     *
     * @return bool
     */
    public static function check_webhooks_and_try_fix()
    {

        $url  = 'entity/webhook';
        $data = request($url);

        $webhooks = array();

        if (!empty($data['rows'])) {

            foreach ($data['rows'] as $row) {
                if ('customerorder' !== $row['entityType'] || 'UPDATE' !== $row['action']) {
                    continue;
                }

                $webhooks[$row['id']] = array(
                    'entityType' => $row['entityType'],
                    'url'        => $row['url'],
                    'method'     => $row['method'],
                    'enabled'    => $row['enabled'],
                    'action'     => $row['action'],
                );
            }
        }


        //Проверка на включение опции и наличия хуков
        if (empty(get_option('wooms_enable_webhooks'))) {

            if (empty($webhooks)) {
                return true;
            } else {
                //пытаемся удалить лишний хук
                foreach ($webhooks as $id => $value) {
                    $url   = 'entity/webhook/' . $id;
                    $check = request($url, null, 'DELETE');
                }

                return false;
            }
        } else {

            $webhook_url = self::get_webhook_url();

            //Если нужного вебхука нет - создаем новый
            if (empty($webhooks)) {
                // создаем веб хук в МойСклад
                $data   = array(
                    'url'        => $webhook_url,
                    'action'     => "UPDATE",
                    "entityType" => "customerorder",
                );
                $result = request($url, $data);

                if (empty($result)) {
                    return false;
                } else {
                    return true;
                }
            } else {
                foreach ($webhooks as $id => $webhook) {
                    if (self::is_protected_webhook_url($webhook['url']) && !empty($webhook['enabled'])) {
                        return true;
                    }

                    $result = request(
                        'entity/webhook/' . $id,
                        array(
                            'url'        => $webhook_url,
                            'action'     => 'UPDATE',
                            'entityType' => 'customerorder',
                            'enabled'    => true,
                        ),
                        'PUT'
                    );

                    return !empty($result);
                }
            }
        }
    }


    /**
     * Match statuses from Site to MoySkald
     */
    public static function display_wooms_order_statuses_from_moysklad()
    {

        $option_key = 'wooms_order_statuses_from_moysklad';

        $statuses = wc_get_order_statuses();
        if (empty($statuses) or !is_array($statuses)) {
            printf(
                '<p>%s</p>',
                __('Что то пошло не так, сообщите о проблеме в тех поддержку', 'wooms')
            );
            return;
        }

        printf(
            '<p>%s</p>',
            __('Нужно написать какие статусы указывать в МойСклад, при смене статуса Заказов на Сайте, названия должны совпадать со статусами в МойСклад.', 'wooms')
        );

        $option_value = get_option($option_key);
        if (empty($option_value)) {
            $option_value = array();
        }

        foreach ($statuses as $status_key => $status_name) {

            if (empty($option_value[$status_key])) {
                switch ($status_key) {
                    case 'wc-pending':
                        $option_value[$status_key] = 'Новый';
                        break;

                    case 'wc-processing':
                        $option_value[$status_key] = 'Подтвержден';
                        break;

                    case 'wc-on-hold':
                        $option_value[$status_key] = 'Новый';
                        break;

                    case 'wc-completed':
                        $option_value[$status_key] = 'Отгружен';
                        break;

                    case 'wc-cancelled':
                        $option_value[$status_key] = 'Отменен';
                        break;

                    case 'wc-refunded':
                        $option_value[$status_key] = 'Возврат';
                        break;

                    case 'wc-failed':
                        $option_value[$status_key] = 'Не удался';
                        break;

                    default:
                        $option_value[$status_key] = 'Новый';
                        break;
                }
            }


            printf(
                '<p><input type="text" name="%s[%s]" value="%s" /> > %s (%s)</p>',
                $option_key,
                $status_key,
                $option_value[$status_key],
                $status_name,
                $status_key
            );
        }
    }


    /**
     * Add endpoint /wp-json/wooms/v1/order-update/
     */
    public static function add_route()
    {
        register_rest_route('wooms/v1', '/order-update/', array(
            'methods'  => \WP_REST_Server::EDITABLE,
            'callback' => array(__CLASS__, 'get_data_order_from_moysklad'),
            'permission_callback' => array(__CLASS__, 'authorize_webhook'),
        ));
    }

    /**
     * Record the prepared REST response, including permission and validation failures.
     * PHP time includes bootstrap where REQUEST_TIME_FLOAT is available; it does
     * not measure proxy/network latency or prove delivery within the provider deadline.
     * Logging must not replace an already prepared response.
     */
    public static function log_webhook_response($response, $server, $request)
    {
        if ('/wooms/v1/order-update' !== rtrim($request->get_route(), '/')) {
            return $response;
        }
        $php_start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $has_php_start = is_numeric($php_start) && is_finite((float) $php_start) && $php_start > 0;
        $started = $has_php_start ? (float) $php_start : self::$webhook_started_at;
        $observed_at = hrtime(true);
        $elapsed = round(max(0, (microtime(true) - $started) * 1000), 2);
        $status = $response->get_status();
        $success = in_array($status, array(200, 204), true);
        $events_count = null;
        $body = (string) $request->get_body();
        if (strlen($body) <= 65536) {
            $data = json_decode($body, true);
            $events_count = is_array($data['events'] ?? null) ? count($data['events']) : null;
        }
        $request_id = self::get_webhook_request_id($request);
        $context = array(
            'phase' => 'http_response',
            'request_id' => false === $request_id ? null : $request_id,
            'http_status' => $status,
            'php_duration_ms' => $elapsed,
            'timing_source' => $has_php_start ? 'php_request_start' : 'plugin_start',
            'timing_boundary' => 'prepared_rest_response',
            'events_count' => $events_count,
            'provider_acceptable_status' => $success,
            'slow' => $elapsed >= self::WEBHOOK_RESPONSE_LIMIT_MS,
        );
        $timing = self::$webhook_timings[$request] ?? null;
        if ($timing) {
            unset(self::$webhook_timings[$request]);
            if ($context['slow']) {
                $stages = (array) $timing;
                $stages['before_permission'] = max(0, ($stages['permission_started_at'] - $started) * 1000);
                $last_callback_finished = $stages['handler_finished_at'] ?? $stages['permission_finished_at'];
                $stages['after_callback_until_response'] = ($observed_at - $last_callback_finished) / 1e6;
                unset($stages['permission_started_at'], $stages['permission_finished_at'], $stages['handler_finished_at']);
                $stages['other_before_response'] = max(0, $elapsed - array_sum($stages));
                $context['timing_ms'] = array_map(static fn ($ms) => round($ms, 2), $stages);
            }
        }
        try {
            do_action(
                $success && !$context['slow'] ? 'wooms_logger' : 'wooms_logger_error',
                __CLASS__,
                sprintf('Подготовлен ответ на веб-хук МойСклад: HTTP %d, PHP %.2f мс', $status, $elapsed),
                $context
            );
        } catch (\Throwable $exception) {
            // The logging extension failed; retain safe diagnostics in PHP's log and keep the response.
            try {
                error_log('WooMS: webhook response logging failed: ' . wp_json_encode($context));
            } catch (\Throwable $logging_error) {
                // Both logging channels failed; diagnostics must not replace the business response.
                return $response;
            }
        }
        return $response;
    }

    /**
     * Return the authenticated webhook URL registered in MoySklad.
     *
     * @return string
     */
    public static function get_webhook_url()
    {
        return add_query_arg('key', self::get_webhook_secret(), rest_url('/wooms/v1/order-update/'));
    }

    /**
     * Authenticate and validate request limits without reserving work during REST permission checks.
     *
     * @param \WP_REST_Request $request REST request.
     * @return true|\WP_Error
     */
    public static function authorize_webhook($request)
    {
        self::$webhook_timings ??= new \WeakMap();
        // WordPress may check permissions again when preparing the Allow header.
        if (isset(self::$webhook_timings[$request])) {
            return self::check_webhook_permission($request);
        }
        $timing = (object) array('permission_started_at' => microtime(true));
        self::$webhook_timings[$request] = $timing;
        $started = hrtime(true);
        try {
            return self::check_webhook_permission($request);
        } finally {
            $timing->permission_finished_at = hrtime(true);
            $timing->permission = ($timing->permission_finished_at - $started) / 1e6;
        }
    }

    private static function check_webhook_permission($request)
    {
        $params = $request->get_query_params();
        $key = is_string($params['key'] ?? null) ? $params['key'] : '';

        if ('' === $key || !hash_equals(self::get_webhook_secret(), $key)) {
            return new \WP_Error(
                'wooms_webhook_unauthorized',
                'Webhook authentication failed.',
                array('status' => 401)
            );
        }

        if (!self::is_enable()) {
            return new \WP_Error(
                'wooms_webhook_disabled',
                'Webhook processing is disabled.',
                array('status' => 503)
            );
        }

        if (65536 < strlen($request->get_body())) {
            return new \WP_Error(
                'wooms_webhook_too_large',
                'Webhook payload is too large.',
                array('status' => 413)
            );
        }

        $request_id = self::get_webhook_request_id($request);
        if (false === $request_id) {
            return new \WP_Error(
                'wooms_webhook_invalid_request_id',
                'A valid MoySklad requestId is required.',
                array('status' => 400)
            );
        }

        return true;
    }

    /**
     * Get or create the secret embedded in the provider-side webhook URL.
     *
     * @return string
     */
    private static function get_webhook_secret()
    {
        $secret = get_option(self::$webhook_secret_option, '');
        if (is_string($secret) && 32 <= strlen($secret)) {
            return $secret;
        }

        $secret = wp_generate_password(48, false, false);
        if (!add_option(self::$webhook_secret_option, $secret, '', 'no')) {
            $stored_secret = get_option(self::$webhook_secret_option, '');
            if (is_string($stored_secret) && 32 <= strlen($stored_secret)) {
                return $stored_secret;
            }

            update_option(self::$webhook_secret_option, $secret, false);
        }

        return $secret;
    }

    /**
     * Check whether a provider webhook uses the current authenticated URL.
     *
     * @param string $url Provider webhook URL.
     * @return bool
     */
    private static function is_protected_webhook_url($url)
    {
        return is_string($url) && hash_equals(self::get_webhook_url(), $url);
    }

    /**
     * Validate the provider-generated event identifier.
     *
     * @param \WP_REST_Request $request REST request.
     * @return string|false
     */
    private static function get_webhook_request_id($request)
    {
        $params = $request->get_query_params();
        $request_id = $params['requestId'] ?? '';

        if (!is_string($request_id) || !preg_match('/\A[A-Za-z0-9._-]{8,128}\z/', $request_id)) {
            return false;
        }

        return $request_id;
    }

    /**
     * Build a non-sensitive transient key for replay tracking.
     *
     * @param string $request_id Provider event identifier.
     * @return string
     */
    private static function get_webhook_replay_key($request_id)
    {
        return self::$webhook_replay_prefix . hash('sha256', $request_id);
    }

    /** Re-read database-backed transients after ownership may have changed in another request. */
    private static function is_webhook_processed($request_id)
    {
        if (false === $request_id) {
            return false;
        }
        $key = self::get_webhook_replay_key($request_id);
        if (!wp_using_ext_object_cache()) {
            wp_cache_delete('_transient_' . $key, 'options');
            wp_cache_delete('_transient_timeout_' . $key, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        return 'processed' === get_transient($key);
    }

    /**
     * Keep a replay marker after successful processing.
     *
     * @param \WP_REST_Request $request REST request.
     * @return void
     */
    private static function mark_webhook_processed($request, $lock)
    {
        self::require_webhook_lock($lock);
        $request_id = self::get_webhook_request_id($request);
        if (false !== $request_id) {
            $key = self::get_webhook_replay_key($request_id);
            if (!set_transient($key, 'processed', DAY_IN_SECONDS) && 'processed' !== get_transient($key)) {
                throw new \RuntimeException('Webhook acknowledgement could not be persisted');
            }
        }
    }

    private static function require_webhook_lock($lock)
    {
        $result = $lock->renew();
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
    }

    private static function release_webhook_lock($lock, array $context)
    {
        $result = $lock->release();
        if (is_wp_error($result)) {
            do_action('wooms_logger_error', __CLASS__, 'Не удалось освободить блокировку веб-хука', array_merge($context, array(
                'phase' => 'release',
                'error_code' => $result->get_error_code(),
            )));
        }
    }

    /**
     * Get data from MoySkald and start update order
     *
     * @param $data_request
     *
     * @return void|WP_REST_Response
     */
    public static function get_data_order_from_moysklad($data_request)
    {
        $timing = self::$webhook_timings[$data_request] ?? new \stdClass();
        try {
            return self::receive_webhook($data_request, $timing);
        } finally {
            $timing->handler_finished_at = hrtime(true);
        }
    }

    private static function receive_webhook($data_request, \stdClass $timing)
    {
        $started = hrtime(true);
        $request_id = self::get_webhook_request_id($data_request);
        $data = json_decode($data_request->get_body(), true);
        $events = is_array($data) ? ($data['events'] ?? null) : null;
        if (!is_array($events) || empty($events) || array_keys($events) !== range(0, count($events) - 1)) {
            $timing->payload_validation = (hrtime(true) - $started) / 1e6;
            return new \WP_REST_Response(array('error' => 'Invalid webhook payload'), 400);
        }
        $order_uuids = array();
        foreach ($events as $event) {
            $path = MoySkladApiUrl::get_customer_order_path($event['meta']['href'] ?? null);
            if (false === $path) {
                $timing->payload_validation = (hrtime(true) - $started) / 1e6;
                do_action('wooms_logger_error', __CLASS__, 'Отклонен webhook с небезопасным адресом заказа МойСклад');
                return new \WP_REST_Response(array('error' => 'Invalid webhook payload'), 400);
            }
            $order_uuids[] = basename($path);
        }
        $order_uuids = array_values(array_unique($order_uuids));
        $timing->payload_validation = (hrtime(true) - $started) / 1e6;
        $started = hrtime(true);
        $processed = self::is_webhook_processed($request_id);
        $timing->initial_replay_check = (hrtime(true) - $started) / 1e6;
        if ($processed) {
            return new \WP_REST_Response(null, 204);
        }
        $started = hrtime(true);
        $lock = OrderWebhookLock::acquire('request:' . $request_id);
        $timing->claim = (hrtime(true) - $started) / 1e6;
        if (is_wp_error($lock)) {
            do_action('wooms_logger_error', __CLASS__, 'Веб-хук временно не принят в обработку', array(
                'phase' => 'claim', 'request_id' => $request_id, 'error_code' => $lock->get_error_code(),
            ));
            return new \WP_REST_Response(array('error' => $lock->get_error_message()), $lock->get_error_data()['status']);
        }
        $after_claim_started = hrtime(true);
        try {
            // A competing owner may have completed between our first read and acquisition.
            if (self::is_webhook_processed($request_id)) {
                return new \WP_REST_Response(null, 204);
            }
            if (!self::is_enable()) {
                return new \WP_REST_Response(array('error' => 'Webhook processing is disabled'), 503);
            }
            $rate_key = self::$webhook_rate_prefix . gmdate('YmdHi');
            $request_count = (int) get_transient($rate_key);
            if (120 <= $request_count) {
                return new \WP_REST_Response(array('error' => 'Webhook rate limit exceeded'), 429);
            }
            set_transient($rate_key, $request_count + 1, 2 * MINUTE_IN_SECONDS);
            $timing->after_claim_before_receive = (hrtime(true) - $after_claim_started) / 1e6;
            $started = hrtime(true);
            do_action('wooms_logger', __CLASS__, sprintf('Прилетел веб-хук %s', $request_id), $data);
            $timing->receive_log = (hrtime(true) - $started) / 1e6;
            self::require_webhook_lock($lock);
            $response = self::handle_webhook_orders($order_uuids, $request_id, $timing);
            if (in_array($response->get_status(), array(200, 204), true)) {
                $started = hrtime(true);
                self::mark_webhook_processed($data_request, $lock);
                $timing->acknowledge = (hrtime(true) - $started) / 1e6;
            }
            return $response;
        } catch (\Throwable $exception) {
            $timing->after_claim_before_receive ??= (hrtime(true) - $after_claim_started) / 1e6;
            do_action('wooms_logger_error', __CLASS__, 'Ошибка приёма веб-хука МойСклад', array(
                'phase' => 'receive', 'request_id' => $request_id, 'error' => $exception->getMessage(),
            ));
            return new \WP_REST_Response(array('error' => 'Webhook could not be accepted'), 503);
        } finally {
            $started = hrtime(true);
            $timing->after_claim_before_receive ??= ($started - $after_claim_started) / 1e6;
            self::release_webhook_lock($lock, array('request_id' => $request_id));
            $timing->release = (hrtime(true) - $started) / 1e6;
        }
    }

    private static function handle_webhook_orders(array $order_uuids, $request_id, \stdClass $timing)
    {
        if (count($order_uuids) > 1) {
            return self::enqueue_webhook_request(
                self::$hook_dispatch_webhook_batch,
                self::get_webhook_batch_args($request_id, $order_uuids),
                $timing
            );
        }
        $order_uuid = $order_uuids[0];
        $started = hrtime(true);
        $order_id = self::find_webhook_order_id($order_uuid);
        $timing->order_lookup = (hrtime(true) - $started) / 1e6;
        if (!$order_id) {
            do_action('wooms_logger', __CLASS__, sprintf('Веб-хук %s пропущен: заказ МойСклад %s не связан с заказом сайта', $request_id, $order_uuid));
            return new \WP_REST_Response(null, 204);
        }
        $callback_lock = self::get_order_meta($order_id, 'lock_callback_update');
        if ($callback_lock) {
            self::change_order_meta($order_id, 'lock_callback_update', $callback_lock, null);
            return new \WP_REST_Response(array('success' => 'Order update is already locked'), 200);
        }
        return self::enqueue_webhook_request(
            self::$hook_process_webhook,
            array(self::get_webhook_order_args($order_id, $order_uuid, $request_id)),
            $timing
        );
    }

    /** Acknowledge a notification only after all of its initial actions were persisted. */
    private static function enqueue_webhook_request($hook, array $action_args, \stdClass $timing)
    {
        $started = hrtime(true);
        $action_ids = array();
        $args = $action_args[0];
        $request_id = $args['request_id'];
        try {
            foreach ($action_args as $args) {
                $action_ids[] = self::enqueue_webhook_action($hook, $args);
            }
        } catch (\Throwable $exception) {
            $timing->enqueue = (hrtime(true) - $started) / 1e6;
            do_action(
                'wooms_logger_error',
                __CLASS__,
                sprintf('Веб-хук %s не поставлен в фоновую очередь', $request_id),
                array_merge($args, array('phase' => 'enqueue', 'error' => $exception->getMessage(), 'accepted_action_ids' => $action_ids))
            );
            return new \WP_REST_Response(array('error' => 'Webhook could not be queued'), 503);
        }
        $timing->enqueue = (hrtime(true) - $started) / 1e6;

        do_action(
            'wooms_logger',
            __CLASS__,
            sprintf('Веб-хук %s принят в фоновую очередь: задачи %s', $request_id, implode(', ', $action_ids))
        );
        return new \WP_REST_Response(null, 204);
    }

    /** Keep chunk planning stable across provider retries, independent of local order state. */
    private static function get_webhook_batch_args($request_id, array $order_uuids)
    {
        $actions = array();
        // Include attempt from the start: retries 0..3 have the same serialized size.
        $args = array('request_id' => $request_id, 'order_uuids' => array(), 'attempt' => 0);
        foreach ($order_uuids as $order_uuid) {
            $args['order_uuids'][] = $order_uuid;
            if (strlen(wp_json_encode($args)) > self::WEBHOOK_BATCH_ARGS_BUDGET) {
                array_pop($args['order_uuids']);
                $actions[] = $args;
                $args['order_uuids'] = array($order_uuid);
            }
        }
        $actions[] = $args;
        return $actions;
    }

    /** Resolve ambiguous inserts before retrying; sequential replays can reuse retained AS records. */
    private static function enqueue_webhook_action($hook, array $args)
    {
        $resource = 'action:' . hash('sha256', wp_json_encode(array($hook, $args, 'WooMS')));
        $lock = OrderWebhookLock::acquire($resource);
        if (is_wp_error($lock)) {
            if ('wooms_webhook_busy' === $lock->get_error_code()) {
                $accepted_id = self::find_accepted_webhook_action($hook, $args);
                if ($accepted_id) {
                    return $accepted_id;
                }
            }
            throw new \RuntimeException($lock->get_error_message());
        }
        try {
            return self::enqueue_locked_webhook_action($hook, $args, $lock);
        } finally {
            self::release_webhook_lock($lock, array('request_id' => $args['request_id'] ?? $args['data']['request_id'] ?? '', 'hook' => $hook));
        }
    }

    private static function enqueue_locked_webhook_action($hook, array $args, $lock)
    {
        $accepted_id = self::find_accepted_webhook_action($hook, $args);
        if ($accepted_id) {
            return $accepted_id;
        }

        $action_id = 0;
        $queue_error = 'Action Scheduler did not return a persisted action ID';
        self::require_webhook_lock($lock);
        try {
            $action_id = as_enqueue_async_action($hook, $args, 'WooMS');
        } catch (\Throwable $exception) {
            $queue_error = $exception->getMessage();
        }
        if (is_int($action_id) && $action_id > 0) {
            return $action_id;
        }
        $accepted_id = self::find_accepted_webhook_action($hook, $args);
        if ($accepted_id) {
            return $accepted_id;
        }
        throw new \RuntimeException($queue_error);
    }

    private static function find_webhook_order_id($order_uuid)
    {
        $orders = self::query_webhook_order_ids(array(array('key' => 'wooms_id', 'value' => $order_uuid)), 1);
        return empty($orders) ? 0 : reset($orders);
    }

    private static function get_webhook_order_args($order_id, $order_uuid, $request_id)
    {
        return array('order_id' => $order_id, 'order_uuid' => $order_uuid, 'request_id' => $request_id);
    }

    /**
     * Fan out a validated notification without delaying the provider's HTTP response.
     *
     * @internal
     * @param string $request_id Provider notification ID.
     * @param string[] $order_uuids Distinct validated MoySklad order UUIDs.
     * @param int $attempt Persisted dispatcher retry number, initially zero.
     */
    public static function dispatch_order_webhook_batch($request_id, $order_uuids, $attempt = 0)
    {
        $remaining = array_values($order_uuids);
        try {
            while ($remaining) {
                $order_uuid = $remaining[0];
                $order_id = self::find_webhook_order_id($order_uuid);
                if ($order_id) {
                    $args = self::get_webhook_order_args($order_id, $order_uuid, $request_id);
                    self::enqueue_webhook_action(self::$hook_process_webhook, $args);
                }
                // Callback locks belong to the child worker, so dispatcher retries cannot consume them twice.
                array_shift($remaining);
            }
        } catch (\Throwable $exception) {
            $retry = OrderWebhookRetries::schedule_batch_retry($request_id, $remaining, $attempt);
            self::report_webhook_failure($exception, $retry, array(
                'phase' => 'dispatch',
                'request_id' => $request_id,
                'order_uuids' => $remaining,
                'attempt' => $attempt,
                'error' => $exception->getMessage(),
            ));
        }
    }

    /** Include finished actions so sequential replays do not enqueue accepted work again. */
    private static function find_accepted_webhook_action($hook, array $args)
    {
        $ids = as_get_scheduled_actions(array(
            'hook' => $hook,
            'args' => $args,
            'group' => 'WooMS',
            'status' => array(
                \ActionScheduler_Store::STATUS_PENDING,
                \ActionScheduler_Store::STATUS_RUNNING,
                \ActionScheduler_Store::STATUS_COMPLETE,
                \ActionScheduler_Store::STATUS_FAILED,
                \ActionScheduler_Store::STATUS_CANCELED,
            ),
            'per_page' => 1,
        ), 'ids');
        return empty($ids) ? 0 : (int) reset($ids);
    }

    /**
     * Process a queued webhook and persist a bounded retry when the attempt fails.
     *
     * @internal
     * @param int $order_id Local order ID.
     * @param string $order_uuid Validated MoySklad order UUID.
     * @param string $request_id Provider notification ID.
     * @param int $attempt Zero for the initial attempt, otherwise the persisted retry number.
     * @return void
     */
    public static function process_order_webhook($order_id, $order_uuid, $request_id, $attempt = 0)
    {
        try {
            self::prepare_webhook_order_update($order_id, $order_uuid, $request_id, $attempt);
        } catch (\Throwable $exception) {
            $retry = OrderWebhookRetries::schedule_retry($order_id, $order_uuid, $request_id, $attempt);
            $context = array(
                'phase' => 'processing',
                'request_id' => $request_id,
                'order_id' => $order_id,
                'order_uuid' => $order_uuid,
                'attempt' => $attempt,
                'error' => $exception->getMessage(),
            );
            self::report_webhook_failure($exception, $retry, $context);
        }
    }

    /** Report the retry decision and leave the source action failed in Action Scheduler. */
    private static function report_webhook_failure($exception, $retry, array $context)
    {
        $request_id = $context['request_id'];
        $attempt = $context['attempt'];
        if (is_wp_error($retry)) {
            $context['retry_error_code'] = $retry->get_error_code();
            $context['retry_error'] = $retry->get_error_message();
            $message = 'wooms_webhook_retries_exhausted' === $retry->get_error_code()
                ? sprintf('Веб-хук %s: попытки обработки исчерпаны', $request_id)
                : sprintf('Веб-хук %s: не удалось назначить повтор (%s)', $request_id, $retry->get_error_message());
        } else {
            $context['retry_action_id'] = $retry;
            $context['next_attempt'] = $attempt + 1;
            $message = sprintf('Веб-хук %s: ошибка попытки %d, назначен повтор %d (задача %d)', $request_id, $attempt + 1, $attempt + 1, $retry);
        }
        do_action('wooms_logger_error', __CLASS__, $message, $context);

        throw new \RuntimeException($message . ': ' . $exception->getMessage(), 0, $exception);
    }

    /**
     * Fetch webhook order data and hand off to the existing order synchronization queue.
     */
    private static function prepare_webhook_order_update($order_id, $order_uuid, $request_id, $attempt = 0)
    {
        if (!self::is_enable()) {
            throw new \RuntimeException('Webhook processing is disabled');
        }

        if (!self::can_process_webhook_order($order_id, $order_uuid)) {
            return;
        }
        $pending = self::get_order_update_context($order_id);
        if ($attempt > 0 && $pending && $pending['request_id'] !== $request_id) {
            return;
        }

        $data_order = IntegrationDiagnostics::webhook_request('entity/customerorder/' . $order_uuid);
        if (empty($data_order['id']) || strtolower((string) $data_order['id']) !== $order_uuid) {
            throw new \RuntimeException('MoySklad order request failed for webhook ' . $request_id);
        }

        // The order may have been deleted or relinked while the provider request was running.
        if (!self::can_process_webhook_order($order_id, $order_uuid)) {
            return;
        }

        $marker = self::get_order_meta($order_id, self::$hook_order_update_from_moysklad);
        $pending = self::get_order_update_context($order_id);
        if ($attempt > 0 && $pending && $pending['request_id'] !== $request_id) {
            return;
        }
        $context = $pending && $pending['request_id'] === $request_id && $pending['order_uuid'] === $order_uuid
            ? $pending : array('request_id' => $request_id, 'order_uuid' => $order_uuid,
                'generation' => wp_generate_uuid4(), 'status' => 'pending');
        if (!self::change_order_meta($order_id, self::$hook_order_update_from_moysklad, $marker, $context)) {
            throw new \RuntimeException('Order could not be queued for webhook ' . $request_id);
        }
        self::set_state('is_wait', 0);

        do_action(
            'wooms_logger',
            __CLASS__,
            sprintf('Заказ %s поставлен в очередь на обновление из МойСклад (веб-хук %s)', $order_id, $request_id)
        );
        do_action('wooms_order_update_from_moysklad_action', $order_id, $data_order, $order_uuid);
        // The scanner is a migration/repair fallback; its global wait flag must not own new work.
        if ('pending' === $context['status'] && self::get_order_meta($order_id, self::$hook_order_update_from_moysklad) === $context) {
            self::enqueue_webhook_action(self::$hook_order_update_from_moysklad, self::get_order_update_action_args($order_id, $context));
        }
    }

    /**
     * Check that the queued order still belongs to this webhook and consume callback locks.
     */
    private static function can_process_webhook_order($order_id, $order_uuid)
    {
        if (strtolower((string) self::get_order_meta($order_id, 'wooms_id')) !== $order_uuid) {
            return false;
        }
        $callback_lock = self::get_order_meta($order_id, 'lock_callback_update');
        if ($callback_lock) {
            self::change_order_meta($order_id, 'lock_callback_update', $callback_lock, null);
            return false;
        }
        return true;
    }

    /**
     * is_enable
     */
    public static function is_enable()
    {
        if (get_option('wooms_enable_webhooks')) {
            return true;
        }

        return false;
    }

    /**
     * Setting
     */
    public static function add_settings()
    {

        register_setting('mss-settings', 'wooms_enable_webhooks');
        add_settings_field(
            $id = 'wooms_enable_webhooks',
            $title = 'Передатчик Статуса и данных по Заказу:<br/> МойСклад > Сайт',
            $callback = array(__CLASS__, 'display_wooms_enable_webhooks'),
            $page = 'mss-settings',
            $section = 'wooms_section_orders'
        );

        if (get_option('wooms_enable_webhooks')) {
            register_setting('mss-settings', 'wooms_order_statuses_from_moysklad');
            add_settings_field(
                $id = 'wooms_order_statuses_from_moysklad',
                $title = 'Связь статусов:<br/> от МойСклад на Сайт',
                $callback = array(__CLASS__, 'display_wooms_order_statuses_from_moysklad',),
                $page = 'mss-settings',
                $section = 'wooms_section_orders'
            );
        }
    }
}

OrderUpdateFromMoySklad::init();

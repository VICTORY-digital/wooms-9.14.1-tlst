<?php

namespace WooMS;

defined('ABSPATH') || exit;

/** Safe operational diagnostics, independent of optional verbose WooMS logging. */
final class IntegrationDiagnostics
{
    const LOG_SOURCE = 'wooms-integration';

    private static $reporting = false;
    private static $variation_request;
    private static $manual_reported = null;
    private static $catalog_read;
    private static $catalog_http_reported = false;
    private static $page_retry_after;
    private static $webhook_read = false;
    private static $stock_read = false;
    private static $order_http;
    private static $webhook_http = array();
    private static $current_action_id = 0;
    private static $reported_actions = array();
    private static $webhook_hooks = array(
        'wooms_process_order_webhook', 'wooms_dispatch_order_webhook_batch', 'wooms_order_update_from_moysklad',
    );

    public static function init()
    {
        add_action('wooms_logger_error', array(__CLASS__, 'record_webhook_error'), 5, 3);
        add_action('action_scheduler_before_execute', array(__CLASS__, 'track_action'), 0);
        add_action('action_scheduler_after_execute', array(__CLASS__, 'clear_action'), PHP_INT_MAX);
        add_action('action_scheduler_execution_ignored', array(__CLASS__, 'clear_action'), PHP_INT_MAX);
        add_action('action_scheduler_failed_validation', array(__CLASS__, 'clear_action'), PHP_INT_MAX);
        add_action('action_scheduler_canceled_corrupted_action', array(__CLASS__, 'clear_action'), PHP_INT_MAX);
        add_action('action_scheduler_failed_execution', array(__CLASS__, 'record_action_failure'), 5);
        add_action('action_scheduler_failed_action', array(__CLASS__, 'record_action_timeout'), 5, 2);
        add_action('action_scheduler_unexpected_shutdown', array(__CLASS__, 'record_action_shutdown'), 5);
    }

    /** Observe a completed request without changing the caller's response or making another request. */
    public static function record_api_response($url, $response, $data = null)
    {
        $context = self::api_context($url);
        if (self::$catalog_read !== null || self::$variation_request) {
            self::$page_retry_after = MoySkladApiRequest::page_retry_after($response);
        }
        if (is_wp_error($response)) {
            self::report('api_transport_failed', 'МойСклад: не удалось выполнить запрос к API.', $context);
            return;
        }

        $context['http_status'] = (int) wp_remote_retrieve_response_code($response);
        if (429 === $context['http_status'] && (self::$catalog_read || self::$variation_request) && self::$page_retry_after === null) {
            self::report('api_import_incomplete', 'МойСклад: импорт не завершён. Задержка 429 превышает окно восстановления.',
                $context + ['reason' => 'wooms_retry_after_exceeded']);
            return;
        }
        $codes = array();
        foreach (is_array($data['errors'] ?? null) ? $data['errors'] : array() as $error) {
            if (is_numeric($error['code'] ?? null)) { $codes[] = (int) $error['code']; }
            if (count($codes) >= 10) { break; }
        }
        $context['provider_error_codes'] = $codes;
        if (401 === $context['http_status'] || in_array(1056, $codes, true)) {
            self::report('api_authentication_failed', 'МойСклад: API отклонил авторизацию. Проверьте доступы интеграции.', $context);
        } elseif (403 === $context['http_status']) {
            self::report('api_access_denied', 'МойСклад: API отказал в доступе к ресурсу.', $context);
        } elseif ($context['http_status'] >= 400 || !empty($data['errors'])) {
            self::report('api_request_failed', 'МойСклад: запрос к API завершился ошибкой.', $context);
        } elseif (204 !== $context['http_status'] && !is_array($data)) {
            self::report('api_invalid_response', 'МойСклад: API вернул пустой или некорректный JSON-ответ.', $context);
        }
    }

    /** A recoverable rejection belongs in the journal, without sending a premature failure alert. */
    public static function record_api_retry($url, $attempt, $delay_ms)
    {
        self::report('api_rate_limit_retry', 'МойСклад: запрос ограничен по частоте, выполняется повтор после паузы.',
            self::api_context($url) + array('http_status' => 429, 'attempt' => $attempt, 'retry_delay_ms' => $delay_ms),
            'warning', false);
    }

    public static function record_api_recovered($url, $attempt, $status)
    {
        self::report('api_rate_limit_recovered', 'МойСклад: повторный запрос после ограничения частоты выполнен.',
            self::api_context($url) + array('http_status' => $status, 'attempt' => $attempt), 'info', false);
    }

    public static function variation_request($state)
    {
        if ($state !== null) self::$page_retry_after = null;
        self::$variation_request = $state;
    }

    /** Do not let a handled admin failure also reach the site's fatal error adapter. */
    public static function manual_catalog_action($entity, $phase, $callback)
    {
        self::$manual_reported = false;
        try {
            $callback();
            return true;
        } catch (\Throwable $error) {
            if (!self::$manual_reported) {
                self::catalog_failure($entity, $phase, 'wooms_manual_action_failed');
            }
            return false;
        } finally {
            self::$manual_reported = null;
        }
    }

    public static function page_retry_after()
    {
        return self::$page_retry_after;
    }

    public static function catalog_request($url, $state = [])
    {
        self::$page_retry_after = null;
        self::$catalog_read = $state;
        self::$catalog_http_reported = false;
        try {
            return request($url, [], 'GET', true);
        } finally {
            self::$catalog_read = null;
        }
    }

    public static function catalog_reason(\Throwable $error, $fallback)
    {
        $reason = $error->getMessage();
        return preg_match('/^wooms_(?:page|link|row|price|variants|archive)_[a-z_]+$/D', $reason) ? $reason : $fallback;
    }

    public static function catalog_failure($entity, $phase, $reason, $context = array())
    {
        if ('pagination' === $phase && self::$catalog_http_reported) {
            self::$catalog_http_reported = false;
            return;
        }
        self::mark_action_reported();
        if (isset($context['post_id'])) {
            $context['product_id'] = $context['post_id'];
            unset($context['post_id']); // The theme displays post_id as an order.
        }
        $context += array('api_resource' => 'entity/' . $entity, 'phase' => $phase, 'reason' => $reason);
        self::report('api_catalog_failed', sprintf('МойСклад: сбой каталога на этапе %s (%s).', $phase, $reason), $context);
    }

    /** Report HTTP failure and retry together. */
    public static function webhook_request($url)
    {
        self::$webhook_read = true;
        self::$webhook_http = array();
        try {
            return request($url, [], 'GET', true);
        } finally {
            self::$webhook_read = false;
        }
    }

    /** Retries and the final result are reported by the stock worker itself: HTTP failures stay in the journal. */
    public static function stock_request($url)
    {
        self::$stock_read = true;
        try {
            return request($url, [], 'GET', true);
        } finally {
            self::$stock_read = false;
        }
    }

    /** Итог сообщает отправка заказа одним сообщением: сбой запроса остаётся в журнале. @return array [ответ, сбой|false] */
    public static function order_request($path, $data, $type)
    {
        self::$order_http = false;
        try {
            return array(request($path, $data, $type), self::$order_http);
        } finally {
            self::$order_http = null;
        }
    }

    /** Код свой у каждого заказа: сообщения о разных заказах не сливаются. */
    public static function order_issue($order_id, $message, $code = 'api_order_not_sent_', $notify = true)
    {
        self::report($code . $order_id, $message, array('order_id' => $order_id), $notify ? 'error' : 'warning', $notify);
    }

    public static function stock_issue($code, $message, $notify = true)
    {
        self::report($code, $message, [], $notify ? 'error' : 'warning', $notify);
    }

    private static function variation_context($state, $phase, $action_id)
    {
        return array(
            'action_id' => (int) $action_id, 'phase' => $phase, 'api_resource' => 'entity/variant',
            'run_id' => $state['run']['run_id'] ?? '', 'page' => $state['page'] ?? 1,
            'offset' => $state['query_arg']['offset'] ?? 0, 'count' => $state['count'] ?? 0,
            'expected' => $state['expected'] ?? null,
            'reason' => is_string($state['reason'] ?? null) && preg_match('/^wooms_[a-z0-9_]{1,60}$/D', $state['reason'])
                ? $state['reason'] : 'wooms_variation_' . $phase,
            'row_uuid' => $state['row_uuid'] ?? null, 'row_index' => $state['row_index'] ?? null, 'variation_id' => $state['variation_id'] ?? null,
        );
    }

    public static function variation_failure($state, $phase, $action_id = 0)
    {
        if ('enqueue' !== $phase && $action_id && isset(self::$reported_actions[$action_id])) { return; }
        if ($action_id) { self::$reported_actions[$action_id] = true; }
        $context = self::variation_context($state, $phase, $action_id);
        if ('enqueue' === $phase) {
            self::report('api_variations_queue_failed', sprintf(
                'МойСклад: не удалось поставить страницу %d вариаций в очередь.', $context['page']
            ), $context);
        } else {
            self::report('api_variations_incomplete', sprintf(
                'МойСклад: сбой импорта вариаций на этапе %s, страница %d, обработано %d (%s).',
                $phase, $context['page'], $context['count'], $context['reason']
            ), $context);
        }
    }

    public static function stable_issue($name, $ids, $context = [], $scope = '')
    {
        $keys = [
            'present' => 'wooms_variations_present_set',
            'wooms_invalid_link' => 'wooms_notice_invalid_link',
            'wooms_missing_marker' => 'wooms_notice_missing_marker',
        ];
        if (isset($keys[$name]) && function_exists('wp_prime_option_caches')) wp_prime_option_caches(array_values($keys));
        $key = ($keys[$name] ?? 'wooms_notice_' . $name) . ($scope === '' ? '' : '_' . $scope);
        $ids = array_unique($ids);
        sort($ids);
        $fingerprint = $ids ? hash('sha256', implode(',', $ids)) : false;
        if (get_option($key) === $fingerprint) return;
        if (!$ids) {
            delete_option($key);
            return;
        }
        $messages = [
            'archive' => 'Пропущены архивные товары',
            'zero_price' => 'Не заполнена основная цена. Прежняя цена сохранена, новые позиции без цены',
            'children' => 'Пропущены вариативные товары, переданные как простые',
            'wooms_missing_marker' => 'Нет метки сессии вариации',
            'wooms_invalid_link' => 'Проверьте связи вариаций',
        ];
        $product = !isset($keys[$name]);
        $context += ['api_resource' => $product ? 'entity/product' : 'entity/variant', 'count' => count($ids)];
        if ($name === 'present') {
            self::report('api_variations_present', sprintf(
                'МойСклад: обход не коснулся %d существующих позиций. Их остатки сохранены.', count($ids)
            ), $context);
        } else {
            $context += ['phase' => 'selection', 'reason' => $product ? 'wooms_' . $name : $name];
            if (!$product) $context['variation_id'] = $ids[0];
            self::report($product ? 'api_product_' . $name : 'api_variations_links_invalid',
                sprintf('МойСклад: %s (%d). ID: %s.', $messages[$name], count($ids), implode(', ', array_slice($ids, 0, 5))), $context);
        }
        update_option($key, $fingerprint, false);
    }

    /** Isolate storefront init from AS failures. */
    public static function ensure_scheduled($hook, $schedule)
    {
        $key = 'wooms_schedule_failure_' . $hook;
        $last = (int) get_option($key);
        if ($last > time() - MINUTE_IN_SECONDS) return;
        try {
            if (as_has_scheduled_action($hook) || $schedule()) {
                if ($last) delete_option($key);
                return;
            }
        } catch (\Throwable $error) {
            // Handle like a rejected enqueue.
        }
        update_option($key, time(), false);
        if (!$last) self::report('api_catalog_queue_failed', 'МойСклад: недоступна очередь ' . $hook, ['phase' => 'enqueue']);
    }

    public static function lookup_repaired($context)
    {
        self::report('api_variations_lookup_repaired', 'МойСклад: восстановлен индекс остатков вариации #' . $context['variation_id'],
            $context + ['api_resource' => 'entity/variant']);
    }

    public static function hiding_failure($context)
    {
        self::mark_action_reported();
        $messages = array(
            'enqueue' => 'Не удалось назначить скрытие вариаций.',
            'selection' => 'Не удалось подготовить выборку вариаций.',
            'lookup' => 'Не удалось проверить наличие вариаций в МойСклад. Изменений нет.',
            'policy' => 'Не удалось подготовить скрытие. Проверьте остатки и предзаказы.',
            'save' => 'Не удалось сохранить недоступность вариации.',
            'scheduler' => 'Задание скрытия завершилось ошибкой.',
        );
        $context['reason'] = $context['reason'] ?? 'wooms_hiding_' . $context['phase'];
        self::report('api_variations_hiding_failed', sprintf(
            'МойСклад: %s Изменено %d (%s).', $messages[$context['phase']], $context['count'] ?? 0, $context['reason']
        ), $context + array('api_resource' => 'entity/variant'));
    }

    public static function product_queue_failed($offset)
    {
        self::mark_action_reported();
        self::report('api_products_queue_failed', 'МойСклад: не удалось назначить импорт товаров.',
            array('api_resource' => 'entity/product', 'phase' => 'enqueue', 'offset' => $offset));
    }

    public static function record_variations_hiding_threshold($stale, $total, $limit)
    {
        self::report('api_variations_hiding_threshold', sprintf(
            'МойСклад: скрытие вариаций отменено. Устарело %d из %d, допустимо до %d.',
            $stale, $total, $limit
        ), array('api_resource' => 'entity/variant'));
    }

    private static function api_context($url)
    {
        $context = array();
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/api/remap/1\.2/([a-z]+/[a-z]+)(?:/|$)#', $path, $matches)) {
            $context['api_resource'] = $matches[1];
        }
        return $context;
    }

    /** Reuse structured failure decisions already produced by the webhook workers. */
    public static function record_webhook_error($source, $title = '', $context = array())
    {
        if (OrderUpdateFromMoySklad::class !== $source || !is_array($context) || !empty($context['superseded'])) {
            return;
        }
        $phase = $context['phase'] ?? '';
        if (isset($context['retry_error_code']) || isset($context['retry_action_id'])) {
            $context += self::$webhook_http;
            self::$webhook_http = array();
        }
        if (isset($context['retry_error_code'])) {
            $exhausted = 'wooms_webhook_retries_exhausted' === $context['retry_error_code'];
            self::report($exhausted ? 'webhook_retries_exhausted' : 'webhook_retry_queue_failed',
                $exhausted ? 'МойСклад: попытки обработки вебхука исчерпаны.' : 'МойСклад: не удалось поставить повтор вебхука в очередь.',
                $context);
            self::mark_action_reported();
        } elseif (isset($context['retry_action_id'])) {
            self::report('webhook_retry_scheduled', 'МойСклад: обработка вебхука завершилась ошибкой, назначен повтор.', $context, 'warning');
            self::mark_action_reported();
        } elseif (in_array($phase, array('enqueue', 'final_enqueue'), true)) {
            self::report('webhook_queue_failed', 'МойСклад: не удалось сохранить задачу обработки вебхука.', $context);
        } elseif ('release' === $phase) {
            self::report('webhook_lock_failed', 'МойСклад: не удалось освободить блокировку вебхука.', $context);
        } elseif ('http_response' === $phase && ($context['http_status'] ?? 0) >= 500) {
            self::report('webhook_response_failed', 'МойСклад: обработчик вебхука вернул ошибку сервера.', $context);
        } elseif ('http_response' === $phase && !empty($context['slow'])) {
            self::report('webhook_response_slow', 'МойСклад: превышено допустимое PHP-время ответа на вебхук.', $context, 'warning');
        }
    }

    public static function current_action_id()
    {
        return self::$current_action_id;
    }

    public static function track_action($action_id)
    {
        self::$catalog_http_reported = false;
        self::$webhook_http = array();
        self::$current_action_id = (int) $action_id;
        unset(self::$reported_actions[(int) $action_id]);
    }

    public static function clear_action($action_id)
    {
        unset(self::$reported_actions[(int) $action_id]);
        if ((int) $action_id === self::$current_action_id) { self::$current_action_id = 0; }
    }

    public static function record_action_failure($action_id)
    {
        try {
            // A worker already logged its precise retry decision for this execution.
            if (!isset(self::$reported_actions[(int) $action_id])) {
                self::record_action_issue($action_id, 'webhook_action_failed', 'МойСклад: фоновая задача завершилась необработанной ошибкой.');
            }
        } finally {
            self::clear_action($action_id);
        }
    }

    public static function claim_failed($id)
    {
        if ((int) get_option('wooms_claim_failed') === (int) $id) return;
        self::report('api_import_claim_failed', 'МойСклад: не удалось зафиксировать остановку задания #' . (int) $id . '. Повтор отложен.',
            ['action_id' => (int) $id, 'phase' => 'scheduler']);
        update_option('wooms_claim_failed', (int) $id, false);
    }

    public static function import_interrupted($context, $notify = true, $exhausted = false)
    {
        $retry = $context['retry_action_id'];
        $run = (string) $context['run_id'];
        $run = wp_is_uuid($run) || preg_match('/^[0-9]{14}$/D', $run) ? $run : '—';
        $message = sprintf('МойСклад: %s, %s, запуск %s, offset %d. ',
            ['timeout' => 'таймаут', 'shutdown' => 'аварийная остановка', 'watchdog' => 'обход без движения более 30 минут', 'transport' => 'сбой связи'][$context['phase']],
            $context['action_id'] ? 'задача #' . $context['action_id'] : 'первая страница вариаций', $run, $context['offset']);
        $message .= $retry ? sprintf('Назначен повтор #%d.', $retry)
            : ($exhausted ? 'Импорт не завершён. Попытки исчерпаны.' : 'Повтор не назначен.');
        self::report($exhausted ? 'api_import_incomplete' : 'api_import_interrupted', $message, $context, 'error', $notify);
    }

    public static function record_action_timeout($action_id, $timeout = 0)
    {
        self::record_action_issue($action_id, 'webhook_action_timed_out', 'МойСклад: превышено время выполнения фоновой задачи.', array('timeout_seconds' => $timeout));
    }

    public static function record_action_shutdown($action_id)
    {
        self::record_action_issue($action_id, 'webhook_action_shutdown', 'МойСклад: выполнение фоновой задачи прервано фатальной ошибкой.');
    }

    public static function mark_action_reported()
    {
        if (self::$current_action_id) { self::$reported_actions[self::$current_action_id] = true; }
    }

    private static function record_action_issue($action_id, $code, $message, array $context = array())
    {
        try {
            $action = \ActionScheduler::store()->fetch_action($action_id);
            $hook = $action->get_hook();
            if ('WooMS' !== $action->get_group()) return;
            if (in_array($code, ['webhook_action_timed_out', 'webhook_action_shutdown'], true) &&
                in_array($hook, array_merge(self::$webhook_hooks, ['wooms_products_walker', 'wooms_variables_walker_batch',
                    'wooms_product_single_update_schedule', 'wooms_cron_variations_hiding', 'wooms_monitoring', 'wooms_assortment_sync']), true)) {
                if (!ImportRecovery::claim($action_id)) return;
                if (in_array($hook, ['wooms_products_walker', 'wooms_variables_walker_batch'], true)) {
                    ImportRecovery::interrupted($action_id, $hook, $action->get_args()[0] ?? [], 'webhook_action_timed_out' === $code ? 'timeout' : 'shutdown',
                        $context['timeout_seconds'] ?? 0);
                    return;
                }
            }
            if (in_array($hook, array('wooms_monitoring', 'wooms_products_walker', 'wooms_product_single_update_schedule'), true)) {
                self::catalog_failure('product', 'scheduler', 'wooms_catalog_action_failed', array('action_id' => (int) $action_id));
                return;
            }
            if ('wooms_variables_walker_batch' === $hook) {
                self::variation_failure($action->get_args()[0] ?? array(), 'scheduler', $action_id);
                return;
            }
            if ('wooms_cron_variations_hiding' === $hook) {
                self::hiding_failure(array('phase' => 'scheduler', 'action_id' => $action_id));
                return;
            }
            if ('wooms_assortment_sync' === $hook) {
                $retry = ProductStocks::resume($action->get_args()[0] ?? []);
                // The site's own fatal observer reports a PHP shutdown.
                $next = $retry ? 'Повтор в течение 5 минут.' : 'Продолжит следующий импорт.';
                $text = sprintf('Остатки: задание #%d прервано. %s', $action_id, $next);
                self::stock_issue('api_stock_action_failed', $text, 'webhook_action_shutdown' !== $code);
                return;
            }
            if (!in_array($hook, self::$webhook_hooks, true)) {
                return;
            }
            $args = $action->get_args();
            $args = isset($args['data']) && is_array($args['data']) ? $args['data'] : $args;
            $context += array('action_id' => (int) $action_id, 'hook' => $action->get_hook());
            self::report($code, $message, $context + $args);
        } catch (\Throwable $exception) {
            // Fetching an unrelated/corrupt action must not disrupt the scheduler's failure handling.
            self::fallback_log('scheduler_diagnostics_failed');
        }
    }

    /** Only approved fields cross the logging/notification boundary; never copy exception text or API bodies. */
    private static function safe_context(array $context)
    {
        $safe = array();
        foreach (array('order_id', 'post_id', 'action_id', 'attempt', 'next_attempt', 'retry_action_id', 'http_status', 'timeout_seconds', 'retry_delay_ms') as $key) {
            if (isset($context[$key]) && is_numeric($context[$key]) && $context[$key] >= 0) { $safe[$key] = (int) $context[$key]; }
        }
        foreach (array('request_id', 'order_uuid', 'generation') as $key) {
            if (isset($context[$key]) && is_string($context[$key]) && preg_match('/^[a-zA-Z0-9._-]{8,128}$/D', $context[$key])) {
                $safe[$key] = $context[$key];
            }
        }
        if (in_array($context['hook'] ?? '', self::$webhook_hooks, true)) { $safe['hook'] = $context['hook']; }
        if (in_array($context['phase'] ?? '', array('processing', 'dispatch', 'final_update', 'enqueue', 'final_enqueue', 'release', 'http_response'), true)) {
            $safe['phase'] = $context['phase'];
        }
        if (is_string($context['reason'] ?? null) && preg_match('/^(?:wooms|api)_[a-z0-9_]{1,60}$/D', $context['reason'])) {
            $safe['reason'] = $context['reason'];
        }
        if (is_string($context['row_uuid'] ?? null) && wp_is_uuid($context['row_uuid'])) {
            $safe['row_uuid'] = $context['row_uuid'];
        }
        if (in_array($context['api_resource'] ?? '', array('entity/product', 'entity/variant'), true)) {
            if (is_string($context['run_id'] ?? null) && (wp_is_uuid($context['run_id']) || preg_match('/^[0-9]{14}$/D', $context['run_id']))) {
                $safe['run_id'] = $context['run_id'];
            }
            foreach (array('page', 'offset', 'count', 'expected', 'variation_id', 'product_id', 'row_index') as $key) {
                if (isset($context[$key]) && is_int($context[$key]) && $context[$key] >= 0) { $safe[$key] = $context[$key]; }
            }
            if (in_array($context['phase'] ?? '', array('request', 'pagination', 'scheduler', 'start', 'stop', 'selection', 'lookup', 'policy', 'save', 'state', 'archive', 'manual_start', 'manual_stop', 'timeout', 'shutdown', 'watchdog', 'transport'), true)) {
                $safe['phase'] = $context['phase'];
            }
        }
        if (isset($context['api_resource']) && is_string($context['api_resource']) && preg_match('#^[a-z]+/[a-z]+$#D', $context['api_resource'])) {
            $safe['api_resource'] = $context['api_resource'];
        }
        if (isset($context['provider_error_codes']) && is_array($context['provider_error_codes'])) {
            $safe['provider_error_codes'] = array_slice(array_values(array_filter($context['provider_error_codes'], 'is_int')), 0, 10);
        }
        if (isset($context['php_duration_ms']) && is_numeric($context['php_duration_ms'])) {
            $safe['php_duration_ms'] = max(0, (float) $context['php_duration_ms']);
        }
        if (in_array($context['retry_error_code'] ?? '', array('wooms_webhook_retries_exhausted', 'wooms_webhook_retry_queue_failed', 'wooms_webhook_invalid_attempt'), true)) {
            $safe['retry_error_code'] = $context['retry_error_code'];
        }
        return $safe;
    }

    private static function webhook_response_timing_context(array $context): array
    {
        if ('http_response' !== ($context['phase'] ?? '') || true !== ($context['slow'] ?? false)
            || !is_array($context['timing_ms'] ?? null)) {
            return array();
        }
        $timing = array();
        foreach (array(
            'before_permission', 'permission', 'payload_validation', 'initial_replay_check', 'claim',
            'after_claim_before_receive', 'receive_log', 'order_lookup', 'enqueue', 'acknowledge', 'release',
            'after_callback_until_response', 'other_before_response',
        ) as $stage) {
            $ms = $context['timing_ms'][$stage] ?? null;
            if ((is_int($ms) || is_float($ms)) && is_finite($ms) && $ms >= 0) {
                $timing[$stage] = $ms;
            }
        }
        return $timing ? array('timing_ms' => $timing) : array();
    }

    private static function report($code, $message, array $context, $level = 'error', $notify = true)
    {
        if (self::$reporting) { return; }
        $notify = $notify && !self::$stock_read;
        if ($notify && null !== self::$order_http) {
            self::$order_http = $context + array('reason' => $code);
            $notify = false;
        }
        if ($notify && self::$webhook_read && 'entity/customerorder' === ($context['api_resource'] ?? '')) {
            self::$webhook_http = $context + array('reason' => $code);
            $notify = false;
        }
        if ($notify && self::$catalog_read !== null && 0 === strpos($code, 'api_')) {
            if (self::$catalog_read) {
                $context += ['run_id' => self::$catalog_read['session_id'], 'phase' => 'request',
                    'offset' => self::$catalog_read['query_arg']['offset'] ?? 0];
            }
            self::$catalog_http_reported = true;
            self::mark_action_reported();
        }
        if ($notify && self::$variation_request && !isset($context['phase']) && 'entity/variant' === ($context['api_resource'] ?? '')) {
            if (!ProductVariable::is_current_run(self::$variation_request['run'], true)) { return; }
            $context += self::variation_context(self::$variation_request, 'request', self::$current_action_id);
            self::mark_action_reported();
        }
        if (self::$page_retry_after !== null && (!empty(self::$catalog_read['transport_retry']) || !empty(self::$variation_request['transport_retry']))) {
            $notify = false; // The first HTTP failure already notified this page.
        }
        if ($notify && null !== self::$manual_reported && in_array($code, array(
            'api_products_queue_failed', 'api_variations_queue_failed', 'api_variations_incomplete', 'api_catalog_failed'
        ), true)) {
            self::$manual_reported = true;
        }
        self::$reporting = true;
        try {
            $issue = array('event_id' => wp_generate_uuid4(), 'code' => $code, 'message' => $message, 'level' => $level,
                'occurred_at' => gmdate('c'), 'context' => self::safe_context($context), 'log_source' => self::LOG_SOURCE,
                'log_url' => add_query_arg(array('page' => 'wc-status', 'tab' => 'logs', 'source' => self::LOG_SOURCE), admin_url('admin.php')));
            if (self::$current_action_id && !isset($issue['context']['action_id'])) { $issue['context']['action_id'] = self::$current_action_id; }
            $log_context = $issue['context'] + self::webhook_response_timing_context($context);
            try {
                wc_get_logger()->log($level, $message, array('source' => self::LOG_SOURCE, 'event_id' => $issue['event_id'], 'code' => $code) + $log_context);
            } catch (\Throwable $exception) {
                self::fallback_log(wp_json_encode(array_replace($issue, array('context' => $log_context))));
            }
            if (!$notify) { return; }
            /**
             * Safe incident for notification adapters. Enqueue delivery here; do not block the provider's request.
             *
             * @param array $issue Event ID, stable code, safe message/context and WooCommerce admin log URL.
             *
             * @since 9.15
             */
            try {
                do_action('wooms_integration_issue', $issue);
            } catch (\Throwable $exception) {
                self::fallback_log('integration_issue_listener_failed ' . $issue['event_id']);
            }
        } catch (\Throwable $exception) {
            self::fallback_log('integration_diagnostics_failed ' . $code);
        } finally {
            self::$reporting = false;
        }
    }

    private static function fallback_log($message)
    {
        try {
            error_log('WooMS integration diagnostics: ' . $message);
        } catch (\Throwable $exception) {
            // Both diagnostic sinks failed; preserve the original business operation.
        }
    }
}

IntegrationDiagnostics::init();

<?php

namespace WooMS;

defined('ABSPATH') || exit;

/** Создание заказа в МойСклад: попытка на месте, затем повторы через Action Scheduler. От двойников защищают поиск по externalCode и syncId. */
final class OrderSender
{
    const HOOK = 'wooms_order_send_retry';
    /** Причина последнего отказа. */
    const ERROR = '_wooms_send_error';
    /** След: запрос на создание уходил. Пишется до запроса, поэтому переживает убитый процесс. При любом значении перед созданием ищем. */
    const TRACE = '_wooms_send_trace';
    /** Значение следа, когда заказа в МойСклад нет: создавали только контрагента или на заказ пришёл отказ. Иначе — отпечаток позиций. */
    private const NO_ORDER = 'no_order';
    /** Паузы до попыток 1–5 и до закрывающего задания. Каждая длиннее аренды (300 с): прошлый запрос уже завершён. */
    private const PAUSES = [360, 900, 1800, 3600, 7200, 360];
    /** Предел попытки внутри оформления и по кнопке; с меньшим остатком, чем MIN_POST, ничего не создаём. Секунды. */
    private const INLINE_LIMIT = 20;
    private const MIN_POST = 5;
    private const LATER = 'Когда МойСклад заработает, откройте заказ и нажмите «Отправить».';
    private const FIX = 'Исправьте это, откройте заказ и нажмите «Отправить».';
    /** Причина => [что случилось, что сделать]. */
    private const TEXTS = [
        'network' => ['МойСклад не отвечает', self::LATER],
        'positions' => ['товар не связан с МойСклад', self::FIX],
        'organization' => ['в МойСклад нет юрлица', self::FIX],
        'deleted' => ['заказ лежит в корзине МойСклад', 'Восстановите его там, откройте заказ на сайте и нажмите «Отправить».'],
        'internal' => ['ошибка на сайте', 'Сообщите разработчику.'],
    ];

    private static $lock;
    private static $deadline;
    private static $posted;

    public static function init()
    {
        add_action(self::HOOK, [__CLASS__, 'retry'], 10, 2);
        add_action('admin_post_wooms_send_order', [__CLASS__, 'handle_button']);
        add_action('add_meta_boxes', fn() => add_meta_box('metabox_order', 'МойСклад', [__CLASS__, 'metabox'],
            wc_get_page_screen_id('shop-order'), 'side', 'low'));
        add_filter('http_request_args', [__CLASS__, 'limit_timeout'], 10, 2);
    }

    /** Один и тот же ключ у всех попыток заказа: в externalCode по нему ищем, по syncId МойСклад сам узнаёт повтор. */
    private static function key($entity, $order)
    {
        $hash = md5("wooms|$entity|" . $order->get_id() . '|' . $order->get_order_key());
        return vsprintf('%s%s-%s-5%.3s-a%.3s-%s%s%s', str_split($hash, 4));
    }

    /** @return bool|null заказ есть в МойСклад; null — прошлая попытка ещё не закрыта */
    public static function send($order, $attempt = 0)
    {
        $id = $order->get_id();
        $lock = OrderWebhookLock::acquire('order-send:' . $id);
        if (is_wp_error($lock)) {
            return 'wooms_webhook_busy' === $lock->get_error_code() ? null : self::fail($order, 'internal', false);
        }
        self::$lock = $lock;
        self::$posted = false;
        self::$deadline = $attempt ? null : microtime(true) + self::INLINE_LIMIT;
        $planned = false;
        try {
            if (!self::meta($order, 'wooms_id')) {
                // Следующая попытка ставится до запроса: обрыв процесса её не теряет.
                $planned = self::plan($id, $attempt);
                if (!self::recover($order)) {
                    Orders::send_order($id, $order);
                }
            }
            self::unplan($id);
            $lock->release();
            return true;
        } catch (\Throwable $error) {
            $known = $error instanceof OrderSendError;
            if (!$known) {
                $place = get_class($error) . ', ' . str_replace(ABSPATH, '', $error->getFile()) . ':' . $error->getLine();
                wc_get_logger()->error("Отправка заказа: $place", ['source' => IntegrationDiagnostics::LOG_SOURCE, 'order_id' => $id]);
            }
            if ('customerorder' === self::$posted && $known && !$error->getCode()) {
                self::store($order, self::TRACE, self::NO_ORDER);
            }
            $retry = $planned && (!$known || $error->getCode());
            if (!$retry) {
                self::unplan($id);
            }
            // Запрос на создание мог ещё выполняться в МойСклад: тогда аренда остаётся до срока.
            if (!$retry || !self::$posted) {
                $lock->release();
            }
            return self::fail($order, $known ? $error->getMessage() : 'internal', $retry);
        } finally {
            self::$lock = self::$deadline = null;
        }
    }

    /** Прошлая попытка могла создать заказ: ищем его по ключу, затем в корзине. Нет ответа — исключение, создания не будет. */
    private static function recover($order)
    {
        $trace = self::meta($order, self::TRACE);
        if (!$trace) {
            return false;
        }
        if ($found = self::find('customerorder', $order, 'isDeleted=false')) {
            if ($trace !== self::fingerprint($order)) {
                IntegrationDiagnostics::order_issue($order->get_id(),
                    'Заказ попал в МойСклад до правки на сайте. Сверьте товары и сумму, исправьте в МойСклад.', 'api_order_changed_');
            }
            Orders::link_order($order, $found);
            return true;
        }
        if (self::find('customerorder', $order, 'isDeleted=true')) {
            throw new OrderSendError('deleted');
        }
        return false;
    }

    private static function find($entity, $order, $filter)
    {
        $key = self::key($entity, $order);
        $rows = self::call("entity/$entity?filter=externalCode=$key;$filter")['rows'] ?? null;
        // Чужая строка значит, что фильтр не сработал: такому ответу верить нельзя.
        if (!is_array($rows) || array_diff(array_map(fn($row) => $row['externalCode'] ?? '', $rows), [$key])) {
            throw new OrderSendError('network', 1);
        }
        return $rows[0] ?? null;
    }

    private static function fingerprint($order)
    {
        return md5(wp_json_encode(Orders::add_positions([], $order->get_id(), $order)));
    }

    /** Создание с ключом от двойников. */
    public static function create($entity, $order, $data)
    {
        $data['syncId'] = $data['externalCode'] = self::key($entity, $order);
        if (!self::$lock) {
            return request("entity/$entity", $data, 'POST');
        }
        // Заказ уже искал recover().
        if ('counterparty' === $entity && self::meta($order, self::TRACE) && $found = self::find($entity, $order, 'archived=true;archived=false')) {
            return $found;
        }
        if ((self::$deadline && self::$deadline - microtime(true) < self::MIN_POST) || true !== self::$lock->renew()) {
            throw new OrderSendError('network', 1);
        }
        self::store($order, self::TRACE, 'customerorder' === $entity ? self::fingerprint($order) : (self::meta($order, self::TRACE) ?: self::NO_ORDER));
        self::$posted = $entity;
        return self::call("entity/$entity", $data, 'POST');
    }

    /** Запрос, без ответа на который создавать заказ нельзя. Вне отправки — обычный запрос. */
    public static function call($path, $data = [], $type = 'GET')
    {
        if (!self::$lock) {
            return request($path, $data, $type);
        }
        [$result, $failure] = IntegrationDiagnostics::order_request($path, $data, $type);
        if (!$failure) {
            return $result;
        }
        $status = $failure['http_status'] ?? 0;
        $refused = $status >= 400 && $status < 500 && 408 !== $status && 429 !== $status;
        throw new OrderSendError($refused ? 'http_' . $status : 'network', (int) !$refused);
    }

    public static function limit_timeout($args, $url)
    {
        if (self::$deadline && 0 === strpos($url, get_api_url(''))) {
            $args['timeout'] = max(1, min($args['timeout'], self::$deadline - microtime(true)));
        }
        return $args;
    }

    public static function retry($order_id, $attempt)
    {
        $order = wc_get_order($order_id);
        if (!$order || self::meta($order, 'wooms_id') || (!$order->is_paid() && !self::maybe_created($order))) {
            return;
        }
        if (!$order->is_paid()) {
            IntegrationDiagnostics::order_issue($order_id, 'Заказ на сайте отменён или остановлен, но мог попасть в МойСклад.'
                . ' Найдите его там по ссылке на заказ в комментарии и отмените.');
        } elseif ($attempt >= count(self::PAUSES)) {
            self::fail($order, self::meta($order, self::ERROR) ?: 'internal', false);
        } elseif (null === self::send($order, $attempt)) {
            self::plan($order_id, $attempt - 1); // Заказ держит кнопка: она могла рассчитывать на это задание.
        }
    }

    private static function fail($order, $reason, $retry)
    {
        self::store($order, self::ERROR, $reason);
        [$text, $action] = self::text($reason);
        $next = $retry ? 'Будет повтор.' : "$action Вручную не создавайте: выйдет двойник.";
        if (!$retry && 'deleted' !== $reason && self::maybe_created($order)) {
            $next .= ' Заказ мог попасть в МойСклад: при отмене проверьте его и там.'; // Заданий больше нет, отмену никто не заметит.
        }
        // До последней попытки — только в журнал.
        IntegrationDiagnostics::order_issue($order->get_id(), "Заказ не передан в МойСклад: $text. $next", 'api_order_not_sent_', !$retry);
        return false;
    }

    /** Запрос на создание заказа уходил, и явного отказа на него не было. */
    private static function maybe_created($order)
    {
        return !in_array(self::meta($order, self::TRACE), ['', self::NO_ORDER], true);
    }

    private static function text($reason)
    {
        return self::TEXTS[$reason] ?? [sprintf('МойСклад отклонил запрос (%s)', strtoupper(str_replace('_', ' ', $reason))), 'Сообщите разработчику.'];
    }

    private static function meta($order, $key)
    {
        $order->read_meta_data(true);
        return $order->get_meta($key, true, 'edit');
    }

    /** Без полного сохранения заказа: оно ставит lock_callback_update и теряет следующий вебхук. */
    private static function store($order, $key, $value)
    {
        $order->read_meta_data(true);
        $order->update_meta_data($key, $value);
        add_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false', PHP_INT_MAX);
        try {
            $order->save_meta_data();
        } finally {
            remove_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false', PHP_INT_MAX);
        }
    }

    private static function planned($order_id)
    {
        $ids = as_get_scheduled_actions(['hook' => self::HOOK, 'group' => 'WooMS', 'status' => 'pending',
            'args' => ['order_id' => $order_id], 'partial_args_matching' => 'json'], 'ids');
        return reset($ids);
    }

    private static function plan($order_id, $attempt)
    {
        return self::planned($order_id) || as_schedule_single_action(time() + self::PAUSES[$attempt], self::HOOK,
            ['order_id' => $order_id, 'attempt' => $attempt + 1], 'WooMS');
    }

    private static function unplan($order_id)
    {
        if ($action = self::planned($order_id)) {
            \ActionScheduler::store()->cancel_action($action);
        }
    }

    public static function handle_button()
    {
        $id = absint($_GET['order_id'] ?? 0);
        check_admin_referer('wooms_send_order_' . $id);
        $order = wc_get_order($id);
        if (!$order || !current_user_can('edit_shop_order', $id) || !$order->is_paid()) {
            wp_die('Этот заказ нельзя отправить.', '', ['response' => 403, 'back_link' => true]);
        }
        if (null === self::send($order)) {
            wp_die('Прошлая попытка ещё не закрыта. Попробуйте через 5 минут.', '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect($order->get_edit_order_url());
        exit;
    }

    public static function metabox($post_or_order)
    {
        $order = wc_get_order($post_or_order);
        if ($uuid = $order->get_meta('wooms_id')) {
            printf('<p><a href="%s" target="_blank">Открыть в МойСклад</a></p>', esc_url('https://online.moysklad.ru/app/#customerorder/edit?id=' . $uuid));
            return;
        }
        $error = $order->get_meta(self::ERROR);
        $action = self::planned($order->get_id());
        $text = $error ? 'Не передан: ' . self::text($error)[0] . '.' : 'Не передан.';
        if ($action && \ActionScheduler::store()->fetch_action($action)->get_args()['attempt'] < count(self::PAUSES)) {
            $text .= ' Повтор в ' . wp_date('H:i', \ActionScheduler::store()->get_date($action)->getTimestamp()) . '.';
        } elseif (!$action && !$error && $order->is_paid()) {
            $text .= ' Сначала поищите его в МойСклад. Если он там есть, не отправляйте.'; // Заказ сорвался до появления следа.
        }
        printf('<p>%s</p>', esc_html($text));
        if ($order->is_paid()) {
            printf('<p><a class="button" href="%s">Отправить</a></p>', esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=wooms_send_order&order_id=' . $order->get_id()), 'wooms_send_order_' . $order->get_id()
            )));
        }
    }
}

/** Причина отказа — в сообщении, код 1 — отправку можно повторить. */
final class OrderSendError extends \RuntimeException
{}

OrderSender::init();

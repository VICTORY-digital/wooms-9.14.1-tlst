<?php
/**
 * Заглушка МойСклад для OrderSenderTests. Состояние — в файле, общее для процессов.
 * Отдельный процесс (убитый воркер, два обработчика): php order-sender-stub.php <kill|send> <файл состояния> <ID заказа>
 */

namespace WooMS {
    /** Подменённые часы для предела попытки: сдвиг задаёт заглушка. */
    function microtime($as_float = false)
    {
        return \microtime($as_float) + ($GLOBALS['os_clock'] ?? 0);
    }
}

namespace {

    const OS_API = 'https://api.moysklad.ru/api/remap/1.2/';
    const OS_HOOK = 'wooms_order_send_retry';

    /** Читает или меняет состояние под блокировкой файла. */
    function os_state(?callable $change = null)
    {
        $file = fopen($GLOBALS['os_file'], 'c+');
        flock($file, LOCK_EX);
        $state = json_decode((string) stream_get_contents($file), true)
            ?: ['orders' => [], 'agents' => [], 'log' => [], 'alerts' => [], 'journal' => []];
        if (!$change) {
            fclose($file);
            return $state;
        }
        $result = $change($state);
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, json_encode($state, JSON_UNESCAPED_UNICODE));
        fclose($file);
        return $result;
    }

    /** Чистое состояние МойСклад. */
    function os_reset()
    {
        if (is_file($GLOBALS['os_file'])) {
            unlink($GLOBALS['os_file']);
        }
    }

    function os_response($data, $code = 200)
    {
        return ['headers' => [], 'body' => json_encode($data), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    }

    function os_create($set, $entity, $body)
    {
        return os_state(function (&$state) use ($set, $entity, $body) {
            // По документации повтор с тем же syncId возвращает созданное раньше.
            if (!empty($body['syncId']) && !$GLOBALS['os_nosync']) {
                foreach ($state[$set] as $row) {
                    if (($row['syncId'] ?? '') === $body['syncId']) {
                        return $row;
                    }
                }
            }
            $id = wp_generate_uuid4();
            $row = ['id' => $id, 'name' => 'orders' === $set ? (string) random_int(1000000, 9999999) : 'A',
                'meta' => ['href' => OS_API . "entity/$entity/$id", 'type' => $entity]] + $body;
            $row['body'] = $body;
            return $state[$set][$id] = $row;
        });
    }

    /**
     * $GLOBALS['os_plan'](вид запроса, номер, путь) => null | 'connect' | 'lost' | 'kill' | 'foreign'
     * | ['http', код] | ['elapse', секунды по подменённым часам] | ['sleep', секунды настоящие]
     */
    function os_http($preempt, $args, $url)
    {
        if (0 !== strpos($url, OS_API)) {
            return new WP_Error('blocked', 'blocked');
        }
        $method = $args['method'];
        $path = urldecode(substr($url, strlen(OS_API)));
        $kind = $method . ' ' . preg_replace(['#^entity/#', '#\?.*#', '#[0-9a-f-]{36}#'], ['', '', 'ID'], $path);
        $number = $GLOBALS['os_count'][$kind] = ($GLOBALS['os_count'][$kind] ?? 0) + 1;
        $do = $GLOBALS['os_plan'] ? $GLOBALS['os_plan']($kind, $number, $path) : null;
        $body = json_decode($args['body'] ?? '', true) ?: [];
        os_state(function (&$state) use ($kind, $path, $body, $args) {
            $state['log'][] = ['kind' => $kind, 'path' => $path, 'body' => $body, 'timeout' => $args['timeout']];
        });
        if ('connect' === $do) {
            return new WP_Error('http_request_failed', 'cURL error 28: Connection timed out');
        }
        if (is_array($do) && 'http' === $do[0]) {
            return os_response(['errors' => [['error' => 'x', 'code' => 1000]]], $do[1]);
        }
        if (is_array($do) && 'elapse' === $do[0]) {
            $GLOBALS['os_clock'] += $do[1];
        }
        if (is_array($do) && 'sleep' === $do[0]) {
            usleep((int) ($do[1] * 1000000));
        }

        $result = null;
        if ('GET organization' === $kind) {
            $result = ['rows' => [['name' => 'O', 'meta' => ['href' => OS_API . 'entity/organization/1']]]];
        } elseif ('GET customerorder/metadata' === $kind) {
            $result = ['states' => [['name' => 'Подтвержден', 'meta' => ['href' => OS_API . 'st/1']]]];
        } elseif ('GET counterparty' === $kind && false !== strpos($path, 'syncId=')) {
            // Как настоящий МойСклад (проверено 24.12): такого поля фильтра у контрагента нет.
            return os_response(['errors' => [['error' => "неизвестное поле фильтрации 'syncId'", 'code' => 1034]]], 412);
        } elseif (preg_match('/^GET (customerorder|counterparty)$/', $kind, $type) && preg_match('/externalCode=([0-9a-f-]{36})/', $path, $key)) {
            $set = 'customerorder' === $type[1] ? 'orders' : 'agents';
            $trash = false !== strpos($path, 'isDeleted=true');
            $archived = false !== strpos($path, 'archived=true');
            $result = ['rows' => array_values(array_filter(os_state()[$set], fn($row) => ($row['externalCode'] ?? '') === $key[1]
                && !empty($row['trash']) === $trash && ($archived || empty($row['archived']))))];
        } elseif ('POST customerorder' === $kind && empty($body['agent'])) {
            return os_response(['errors' => [['code' => 3000]]], 412);
        } elseif ('GET counterparty' === $kind && false !== strpos($path, '?search=')) {
            $result = ['rows' => []];
        } elseif ('GET counterparty' === $kind) {
            preg_match('/email=(.*)$/', $path, $email);
            $result = ['rows' => array_values(array_filter(os_state()['agents'],
                fn($row) => ($row['email'] ?? '') === ($email[1] ?? '') && empty($row['archived'])))];
        } elseif ('POST counterparty' === $kind) {
            $result = os_create('agents', 'counterparty', $body);
        } elseif ('POST customerorder' === $kind) {
            $result = os_create('orders', 'customerorder', $body);
        } elseif ('GET customerorder/ID' === $kind) {
            $result = os_state()['orders'][basename($path)] ?? null;
        } elseif ('PUT customerorder/ID' === $kind) {
            $result = isset($body['syncId']) || isset($body['externalCode'])
                ? ['errors' => [['code' => 1047]]] : os_state()['orders'][basename($path)];
        }
        if ('foreign' === $do) {
            $result = ['rows' => [['id' => 'x', 'name' => 'x', 'externalCode' => 'other']]];
        }
        if ('lost' === $do) {
            return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        }
        if ('kill' === $do) {
            posix_kill(getmypid(), 9);
        }
        return null === $result ? os_response(['errors' => [['code' => 1021]]], 404) : os_response($result);
    }

    /** Место вызова темы (funcs/telegram.php). */
    function os_on_processing($order_id)
    {
        WooMS\Orders::order_update_to_moysklad($order_id);
    }

    function os_alert($issue)
    {
        os_state(function (&$state) use ($issue) {
            $state['alerts'][] = ['code' => $issue['code'], 'message' => $issue['message']];
        });
    }

    function os_journal($message, $level, $context)
    {
        if (($context['source'] ?? '') === WooMS\IntegrationDiagnostics::LOG_SOURCE) {
            os_state(function (&$state) use ($message, $context) {
                // Фильтр зовётся по разу на каждый обработчик журнала.
                $state['journal'][$context['event_id'] ?? md5($message)] = ['order_id' => $context['order_id'] ?? null, 'message' => $message];
            });
        }
        return $message;
    }

    function os_mail()
    {
        $GLOBALS['os_mails']++;
        return true;
    }

    /** Настройки прода, подменённый HTTP и сборщики сообщений. */
    function os_install($file)
    {
        $GLOBALS['os_file'] = $file;
        $GLOBALS['os_plan'] = null;
        $GLOBALS['os_count'] = [];
        $GLOBALS['os_nosync'] = false;
        $GLOBALS['os_clock'] = 0;
        $GLOBALS['os_mails'] = 0;
        $options = ['wooms_orders_sender_enable' => '', 'wooms_order_number_from_moysklad' => 1, 'wooms_orders_send_reserved' => '',
            'wooms_enable_orders_statuses_updater' => 1, 'wooms_enable_webhooks' => 1, 'wooms_orders_send_check_prefix_postfix' => 'prefix',
            'wooms_orders_send_prefix_postfix' => '', 'wooms_order_shipment_item_code' => '', 'wooms_org_name' => '', 'wooms_clients_update_enable' => ''];
        foreach ($options as $name => $value) {
            $GLOBALS['os_options'][$name] = static fn() => $value;
            add_filter("pre_option_$name", $GLOBALS['os_options'][$name]);
        }
        remove_action('woocommerce_order_status_processing', 'send_order_to_telegram');
        add_action('woocommerce_order_status_processing', 'os_on_processing');
        add_filter('pre_http_request', 'os_http', 10, 3);
        add_filter('pre_wp_mail', 'os_mail');
        add_action('wooms_integration_issue', 'os_alert');
        add_filter('woocommerce_logger_log_message', 'os_journal', 10, 3);
        delete_transient('wooms_order_statuses');
    }

    function os_uninstall()
    {
        foreach ($GLOBALS['os_options'] as $name => $filter) {
            remove_filter("pre_option_$name", $filter);
        }
        remove_action('woocommerce_order_status_processing', 'os_on_processing');
        remove_filter('pre_http_request', 'os_http', 10);
        remove_filter('pre_wp_mail', 'os_mail');
        remove_action('wooms_integration_issue', 'os_alert');
        remove_filter('woocommerce_logger_log_message', 'os_journal', 10);
        delete_transient('wooms_order_statuses');
        os_reset();
    }

    if (PHP_SAPI === 'cli' && isset($argv[3]) && realpath($argv[0]) === __FILE__) {
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        require '/var/www/html/wp-load.php';
        os_install($argv[2]);
        if ('kill' === $argv[1]) {
            $GLOBALS['os_plan'] = fn($kind) => 'POST customerorder' === $kind ? 'kill' : null;
            wc_get_order((int) $argv[3])->payment_complete('tx');
        } else {
            $GLOBALS['os_plan'] = fn() => ['sleep', 0.3];
            WooMS\Orders::order_update_to_moysklad((int) $argv[3]);
        }
    }
}

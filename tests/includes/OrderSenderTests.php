<?php

declare(strict_types=1);

use WooMS\OrderSender;

require_once __DIR__ . '/../order-sender-stub.php';

$made = ['orders' => [], 'products' => [], 'users' => []];

beforeEach(function (): void {
    os_install(sys_get_temp_dir() . '/order-sender-' . DB_NAME . '-' . getmypid() . '.json');
    os_reset();
    os_drop_actions();
});

afterEach(function () use (&$made): void {
    os_drop_actions();
    global $wpdb;
    $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE 'wooms_webhook_lock%'");
    foreach ($made['orders'] as $id) {
        os_order($id)->delete(true);
    }
    foreach ($made['products'] as $id) {
        wc_get_product($id)->delete(true);
    }
    foreach ($made['users'] as $id) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($id);
    }
    $made = ['orders' => [], 'products' => [], 'users' => []];
    wp_set_current_user(0);
    os_uninstall();
});

function os_drop_actions(): void
{
    foreach (as_get_scheduled_actions(['hook' => OS_HOOK, 'per_page' => -1], 'ids') as $action) {
        ActionScheduler::store()->delete_action($action);
    }
}

/** Заказ с товаром; $email '' — покупатель без адреса. */
$make = function (bool $linked = true, ?string $email = null) use (&$made): int {
    $product = new WC_Product_Simple();
    $product->set_name('Sender fixture');
    $product->set_regular_price('100');
    if ($linked) {
        $product->update_meta_data('wooms_id', wp_generate_uuid4());
    }
    $made['products'][] = $product->save();
    $order = wc_create_order();
    $order->add_product($product, 1);
    $order->set_billing_first_name('Зинаида');
    $order->set_billing_last_name('Проверкина');
    $order->set_billing_email($email ?? 'buyer' . $order->get_id() . '@example.test');
    $order->set_billing_phone('79991234567');
    $order->calculate_totals();
    $order->save();
    $made['orders'][] = $order->get_id();
    return $order->get_id();
};

function os_order(int $id): WC_Order
{
    wp_cache_flush();
    return wc_get_order($id);
}

function os_pay(int $id): void
{
    $GLOBALS['os_count'] = [];
    os_order($id)->payment_complete('tx');
}

function os_again(int $id): void
{
    $GLOBALS['os_count'] = [];
    os_order($id)->update_status('on-hold');
    os_order($id)->update_status('processing');
}

/** @return int[] ID ожидающих заданий заказа */
function os_pending(int $id): array
{
    return array_values(as_get_scheduled_actions(['hook' => OS_HOOK, 'status' => 'pending',
        'args' => ['order_id' => $id], 'partial_args_matching' => 'json', 'per_page' => -1], 'ids'));
}

/** Секунды до ближайшего задания. */
function os_delay(int $id): int
{
    return ActionScheduler::store()->get_date(os_pending($id)[0])->getTimestamp() - time();
}

/** Время прошло: аренда истекла. */
function os_expire(): void
{
    global $wpdb;
    $wpdb->query("UPDATE $wpdb->options SET option_value=CONCAT('1|',SUBSTRING_INDEX(option_value,'|',-1)) WHERE option_name LIKE 'wooms_webhook_lock%'");
    wp_cache_flush();
}

/** Созревшее задание выполняет настоящий Action Scheduler. */
function os_tick(int $id): void
{
    os_expire();
    $GLOBALS['os_count'] = [];
    foreach (os_pending($id) as $action) {
        ActionScheduler_QueueRunner::instance()->process_action($action, 'test');
    }
}

/** Нажатие «Отправить»: 'ok' или 'die <код>'. */
function os_button(int $id, ?string $nonce = null): string
{
    $GLOBALS['os_count'] = [];
    $_GET['order_id'] = $id;
    $_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce('wooms_send_order_' . $id);
    $redirect = static function () {
        throw new RuntimeException('ok');
    };
    $die = static fn() => static function ($message, $title = '', $args = []) {
        throw new RuntimeException('die ' . ($args['response'] ?? 0));
    };
    add_filter('wp_redirect', $redirect);
    add_filter('wp_die_handler', $die);
    try {
        OrderSender::handle_button();
        return 'none';
    } catch (RuntimeException $result) {
        return $result->getMessage();
    } finally {
        remove_filter('wp_redirect', $redirect);
        remove_filter('wp_die_handler', $die);
        unset($_GET['order_id'], $_REQUEST['_wpnonce']);
    }
}

function os_admin(): void
{
    wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
}

function os_log(string $kind): array
{
    return array_values(array_filter(os_state()['log'], fn($row) => $row['kind'] === $kind));
}

function os_alerts(): array
{
    return array_column(os_state()['alerts'], 'message');
}

/** Ответ на первый запрос вида $kind. */
function os_once(string $kind, $do): void
{
    $GLOBALS['os_plan'] = fn($k, $n) => $k === $kind && 1 === $n ? $do : null;
}

/** Заказ создан в МойСклад, а ответ потерян. */
function os_lost(int $id): void
{
    os_once('POST customerorder', 'lost');
    os_pay($id);
    $GLOBALS['os_plan'] = null;
}

/** Все запросы получают один и тот же отказ. */
function os_fail_all($do): void
{
    $GLOBALS['os_plan'] = fn() => $do;
}

function os_linked(int $id): bool
{
    return (bool) os_order($id)->get_meta('wooms_id');
}

function os_child(string $mode, int $id)
{
    return proc_open([PHP_BINARY, __DIR__ . '/../order-sender-stub.php', $mode, $GLOBALS['os_file'], (string) $id],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
}

/** Крутит цепочку до конца; возвращает паузы заданий. */
function os_drain(int $id): array
{
    $delays = [];
    while (os_pending($id) && count($delays) < 10) {
        $delays[] = (int) round(os_delay($id) / 10) * 10;
        os_tick($id);
    }
    return $delays;
}

$modes = ['syncId по документации' => [false], 'syncId при создании не узнаётся' => [true]];

it('нет соединения: цепочка ставится, после восстановления заказ передан', function () use ($make): void {
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    expect(os_state()['orders'])->toHaveCount(0);
    expect(os_pending($id))->toHaveCount(1);
    expect(abs(os_delay($id) - 360))->toBeLessThan(10);

    $GLOBALS['os_plan'] = null;
    os_tick($id);
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
    expect(os_pending($id))->toHaveCount(0);
});

it('ответ потерян: после повтора один заказ, ключ прежний', function (bool $nosync) use ($make): void {
    $GLOBALS['os_nosync'] = $nosync;
    $id = $make();
    os_lost($id);
    expect(os_linked($id))->toBeFalse();
    os_tick($id);

    $orders = array_values(os_state()['orders']);
    expect($orders)->toHaveCount(1);
    expect(os_log('POST customerorder'))->toHaveCount(1);
    expect(os_order($id)->get_meta('wooms_id'))->toBe($orders[0]['id']);
    expect(os_log('GET customerorder')[0]['path'])->toContain('externalCode=' . $orders[0]['body']['externalCode']);
    expect(os_alerts())->toBe([]);
})->with($modes);

it('нет ответа: 502 на юрлице, статусах, поиске контрагента — заказа нет, повтор передаёт', function (string $kind) use ($make): void {
    $id = $make(true, 'old@example.test');
    os_state(function (&$state): void {
        $state['agents']['a'] = ['id' => 'a', 'email' => 'old@example.test', 'meta' => ['href' => OS_API . 'entity/counterparty/a']];
    });
    $GLOBALS['os_plan'] = fn($k) => $k === $kind ? ['http', 502] : null;
    os_pay($id);
    expect(os_log('POST customerorder'))->toHaveCount(0);
    expect(os_log('POST counterparty'))->toHaveCount(0);
    expect(os_pending($id))->toHaveCount(1);

    $GLOBALS['os_plan'] = null;
    os_tick($id);
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_state()['agents'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
})->with(['GET organization', 'GET customerorder/metadata', 'GET counterparty']);

it('контрагент создан, ответ потерян: один заказ и один контрагент', function (string $case, bool $nosync) use ($make): void {
    $GLOBALS['os_nosync'] = $nosync;
    $id = $make(true, 'no email' === $case ? '' : null);
    os_once('POST counterparty', 'lost');
    os_pay($id);
    $GLOBALS['os_plan'] = null;
    if ('email changed' === $case) {
        $order = os_order($id);
        $order->set_billing_email('new@example.test');
        $order->save();
    }
    if ('archived' === $case) {
        os_state(function (&$state): void {
            foreach ($state['agents'] as &$agent) {
                $agent['archived'] = true;
            }
        });
    }
    os_tick($id);

    expect(os_state()['agents'])->toHaveCount(1);
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
})->with(['email', 'no email', 'email changed', 'archived'])->with($modes);

it('отказ 412 не повторяется', function () use ($make): void {
    $id = $make();
    $GLOBALS['os_plan'] = fn($k) => 'POST customerorder' === $k ? ['http', 412] : null;
    os_pay($id);

    expect(os_pending($id))->toHaveCount(0);
    expect(os_state()['alerts'])->toHaveCount(1);
    expect(os_state()['alerts'][0]['code'])->toBe('api_order_not_sent_' . $id);
    expect(os_alerts()[0])->toContain('МойСклад отклонил запрос (HTTP 412). Сообщите разработчику.');
});

it('отказ: товар без связи не создаёт пустой заказ; после связывания кнопка отправляет', function () use ($make): void {
    $id = $make(false);
    os_pay($id);
    expect(os_log('POST customerorder'))->toHaveCount(0);
    expect(os_pending($id))->toHaveCount(0);
    expect(os_alerts())->toHaveCount(1);
    expect(os_alerts()[0])->toContain('товар не связан с МойСклад');

    foreach (os_order($id)->get_items() as $item) {
        $product = $item->get_product();
        $product->update_meta_data('wooms_id', wp_generate_uuid4());
        $product->save();
    }
    os_admin();
    os_expire();
    expect(os_button($id))->toBe('ok');
    $orders = array_values(os_state()['orders']);
    expect($orders)->toHaveCount(1);
    expect($orders[0]['positions'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
});

it('процесс убит после ответа: один заказ и при повторе, и при повторном переходе', function () use ($make): void {
    $id = $make();
    proc_close(os_child('kill', $id));
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeFalse();
    os_tick($id);
    expect(os_linked($id))->toBeTrue();
    expect(os_state()['orders'])->toHaveCount(1);

    os_reset();
    $id = $make();
    proc_close(os_child('kill', $id));
    $requests = count(os_state()['log']);
    os_again($id); // Аренда убитого ещё держится: ни одного запроса.
    expect(os_state()['log'])->toHaveCount($requests);
    os_expire();
    os_again($id);
    expect(os_linked($id))->toBeTrue();
    expect(os_state()['orders'])->toHaveCount(1);
});

it('два обработчика сразу: один заказ', function () use ($make): void {
    $id = $make();
    remove_action('woocommerce_order_status_processing', 'os_on_processing');
    os_order($id)->payment_complete('tx');

    $first = os_child('send', $id);
    for ($i = 0; $i < 500 && !os_state()['log']; $i++) {
        usleep(10000);
    }
    $second = os_child('send', $id);
    proc_close($first);
    proc_close($second);

    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_state()['agents'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
});

it('кнопка во время повтора: один заказ, цепочка не обрывается', function () use ($make): void {
    os_admin();
    // Задание срабатывает, пока кнопка держит заказ, и кнопка тоже не дожидается ответа.
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    os_expire();
    $done = false;
    $GLOBALS['os_plan'] = function () use (&$done, $id) {
        if (!$done) {
            $done = true;
            foreach (os_pending($id) as $action) {
                ActionScheduler_QueueRunner::instance()->process_action($action, 'test');
            }
        }
        return 'connect';
    };
    expect(os_button($id))->toBe('ok');
    expect(os_pending($id))->toHaveCount(1);
    $GLOBALS['os_plan'] = null;
    os_tick($id);
    expect(os_linked($id))->toBeTrue();
    expect(os_state()['orders'])->toHaveCount(1);

    // Кнопка нажата, пока повтор держит заказ.
    os_reset();
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    $pressed = null;
    $GLOBALS['os_plan'] = function () use (&$pressed, $id) {
        if (null === $pressed) {
            $pressed = '';
            $pressed = os_button($id);
        }
        return null;
    };
    os_tick($id);
    expect($pressed)->toBe('die 409');
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
});

it('отменённый до повтора не шлёт; при следе есть сообщение', function () use ($make): void {
    $id = $make();
    os_lost($id);
    os_order($id)->update_status('cancelled');
    $requests = count(os_state()['log']);
    os_tick($id);
    expect(os_state()['log'])->toHaveCount($requests);
    expect(os_pending($id))->toHaveCount(0);
    expect(os_alerts())->toHaveCount(1);
    expect(os_alerts()[0])->toContain('отменён или остановлен, но мог попасть в МойСклад');

    os_reset();
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    os_order($id)->update_status('cancelled');
    $requests = count(os_state()['log']);
    os_tick($id);
    expect(os_state()['log'])->toHaveCount($requests);
    expect(os_alerts())->toBe([]);
});

it('возвращённый и уже переданный не шлёт', function () use ($make): void {
    $refunded = $make();
    $sent = $make();
    os_fail_all('connect');
    os_pay($refunded);
    os_pay($sent);
    $GLOBALS['os_plan'] = null;
    os_order($refunded)->update_status('refunded');
    $order = os_order($sent);
    $order->update_meta_data('wooms_id', wp_generate_uuid4());
    $order->save();

    $requests = count(os_state()['log']);
    os_tick($refunded);
    os_tick($sent);
    expect(os_state()['log'])->toHaveCount($requests);
    expect(os_pending($refunded))->toHaveCount(0);
    expect(os_pending($sent))->toHaveCount(0);
});

it('вся цепочка впустую: одно сообщение без данных клиента', function () use ($make): void {
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    $delays = os_drain($id);

    expect($delays)->toBe([360, 900, 1800, 3600, 7200, 360]);
    expect(os_log('GET organization'))->toHaveCount(6);
    expect(os_state()['alerts'])->toHaveCount(1);
    expect(os_alerts()[0])->toContain('МойСклад не отвечает. Когда МойСклад заработает, откройте заказ и нажмите «Отправить». Вручную не создавайте: выйдет двойник.');
    foreach (['Зинаида', 'Проверкина', '79991234567', 'example.test'] as $private) {
        expect(os_alerts()[0])->not->toContain($private);
    }
});

it('после повтора писем, «Новый заказ» и событий статуса не прибавилось', function () use ($make): void {
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    $count = fn() => [$GLOBALS['os_mails'], did_action('woocommerce_order_status_processing'), did_action('woocommerce_order_status_changed')];
    $before = $count();
    $GLOBALS['os_plan'] = null;
    os_tick($id);

    expect(os_linked($id))->toBeTrue();
    expect($count())->toBe($before);
});

it('предел 20 секунд на первой попытке, 45 в повторе, POST не начинается при остатке меньше 5', function () use ($make): void {
    $id = $make();
    $GLOBALS['os_plan'] = fn($k) => 'GET organization' === $k ? ['elapse', 16] : null;
    os_pay($id);
    $timeouts = array_column(os_state()['log'], 'timeout');
    expect($timeouts[0])->toBeGreaterThan(19)->toBeLessThanOrEqual(20);
    expect($timeouts[1])->toBeLessThanOrEqual(4);
    expect(os_log('POST counterparty'))->toHaveCount(0);
    expect(os_log('POST customerorder'))->toHaveCount(0);
    expect(os_pending($id))->toHaveCount(1);

    os_reset();
    $GLOBALS['os_plan'] = null;
    os_tick($id);
    expect(array_unique(array_column(os_state()['log'], 'timeout')))->toBe([45]);
    expect(os_linked($id))->toBeTrue();

    // Остатка хватило на контрагента, но не на заказ; 6 секунд остатка — ещё создаём.
    foreach ([[16, 0], [14, 1]] as [$spent, $posts]) {
        os_reset();
        $GLOBALS['os_clock'] = 0;
        $GLOBALS['os_plan'] = fn($k) => 'POST counterparty' === $k ? ['elapse', $spent] : null;
        os_pay($make());
        expect(os_log('POST customerorder'))->toHaveCount($posts);
    }
});

it('обычная отправка как раньше', function () use ($make): void {
    $id = $make();
    os_pay($id);

    expect(array_column(os_state()['log'], 'kind'))->toBe(['GET organization', 'GET customerorder/metadata', 'GET counterparty',
        'POST counterparty', 'POST customerorder']);
    expect($GLOBALS['os_mails'])->toBe(2);
    $body = os_log('POST customerorder')[0]['body'];
    unset($body['syncId'], $body['externalCode'], $body['moment'], $body['agent'], $body['positions'][0]['assortment']);
    // Ссылка на заказ зависит от хранилища заказов: с HPOS и без него адрес разный.
    $body['description'] = preg_replace(['/\d+/', '/(wp-admin\/).*$/'], ['N', '$1'], $body['description']);
    expect($body)->toBe([
        'organization' => ['meta' => ['href' => OS_API . 'entity/organization/1']],
        'description' => 'Посмотреть заказ на сайте: http://N.N.N.N/wp-admin/',
        'state' => ['meta' => ['href' => OS_API . 'st/1']],
        'positions' => [['quantity' => 1, 'price' => 10000, 'discount' => 0, 'vat' => 0, 'reserve' => 1]],
    ]);
    $agent = os_log('POST counterparty')[0]['body'];
    unset($agent['syncId'], $agent['externalCode']);
    expect(array_keys($agent))->toBe(['name', 'companyType', 'legalAddress', 'actualAddress', 'phone', 'email']);
    // Адресные индексы пишет только HPOS.
    $keys = array_diff(array_map(fn($meta) => $meta->key, os_order($id)->get_meta_data()), ['_billing_address_index', '_shipping_address_index']);
    sort($keys);
    expect($keys)->toBe(['_order_number', 'agent_uuid', 'lock_callback_update', 'wooms_id']);
});

it('ключ не уходит в PUT при повторном переходе; сбой GET ничего не меняет', function () use ($make): void {
    $id = $make();
    os_pay($id);
    os_again($id);
    $put = os_log('PUT customerorder/ID');
    expect($put)->toHaveCount(1);
    expect(array_intersect(['syncId', 'externalCode'], array_keys($put[0]['body'])))->toBe([]);

    $GLOBALS['os_plan'] = fn($k) => 'GET customerorder/ID' === $k ? ['http', 502] : null;
    os_again($id);
    expect(os_log('PUT customerorder/ID'))->toHaveCount(1);
    expect(os_log('POST counterparty'))->toHaveCount(1);
});

it('кнопка без nonce и без права не шлёт; без ушедшего POST доступна сразу', function () use ($make, &$made): void {
    $id = $make();
    os_fail_all('connect');
    os_pay($id);
    $GLOBALS['os_plan'] = null;
    $requests = count(os_state()['log']);

    os_admin();
    expect(os_button($id, 'bad'))->toStartWith('die');
    $made['users'][] = $user = wp_insert_user(['user_login' => 'sender' . $id, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    wp_set_current_user($user);
    expect(os_button($id))->toBe('die 403');
    // Обычное сохранение заказа ничего не отправляет.
    os_admin();
    $_POST['wooms_order_sync'] = 'on';
    try {
        os_order($id)->save();
        do_action('save_post_shop_order', $id);
    } finally {
        unset($_POST['wooms_order_sync']);
    }
    expect(os_state()['log'])->toHaveCount($requests);

    expect(os_button($id))->toBe('ok'); // Аренда не истекала: POST не уходил.
    expect(os_linked($id))->toBeTrue();
    $unpaid = $make();
    expect(os_button($unpaid))->toBe('die 403');
    expect(os_state()['orders'])->toHaveCount(1);

    // А после ушедшего POST без ответа прошлая попытка ещё не закрыта.
    $lost = $make();
    os_lost($lost);
    $requests = count(os_state()['log']);
    expect(os_button($lost))->toBe('die 409');
    expect(os_state()['log'])->toHaveCount($requests);
});

it('поиск по номеру МойСклад', function () use ($make): void {
    $id = $make();
    os_pay($id);
    $number = array_values(os_state()['orders'])[0]['name'];
    expect(os_order($id)->get_order_number())->toBe($number);

    expect(wc_get_orders(['s' => $number, 'search_filter' => 'all', 'return' => 'ids']))->toBe([$id]);
    expect(wc_get_orders(['s' => (string) $id, 'search_filter' => 'order_id', 'return' => 'ids']))->toBe([$id]);
})->skip(fn() => !\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'поиск по номеру меняется только для HPOS');

it('заказ в корзине не создаётся; после восстановления связывается', function () use ($make): void {
    $trash = fn(bool $value) => os_state(function (&$state) use ($value): void {
        foreach ($state['orders'] as &$row) {
            $row['trash'] = $value;
        }
    });
    $id = $make();
    os_lost($id);
    $trash(true);
    os_tick($id);
    expect(os_log('POST customerorder'))->toHaveCount(1);
    expect(os_linked($id))->toBeFalse();
    expect(os_pending($id))->toHaveCount(0);
    expect(os_alerts())->toHaveCount(1);
    expect(os_alerts()[0])->toContain('заказ лежит в корзине МойСклад. Восстановите его там');

    $trash(false);
    os_admin();
    os_expire();
    expect(os_button($id))->toBe('ok');
    expect(os_linked($id))->toBeTrue();
    expect(os_log('POST customerorder'))->toHaveCount(1);
});

it('нет ответа на поиск по следу (502, 412, чужая строка): POST нет', function ($do, bool $retry) use ($make): void {
    $id = $make();
    os_lost($id);
    $GLOBALS['os_plan'] = fn($k) => 'GET customerorder' === $k ? $do : null;
    os_tick($id);

    expect(os_log('POST customerorder'))->toHaveCount(1);
    expect(os_linked($id))->toBeFalse();
    expect(os_pending($id))->toHaveCount($retry ? 1 : 0);
    expect(os_alerts())->toHaveCount($retry ? 0 : 1);
    if (!$retry) {
        expect(os_alerts()[0])->toContain('МойСклад отклонил запрос (HTTP 412)');
    }
})->with(['502' => [['http', 502], true], '412' => [['http', 412], false], 'чужая строка' => ['foreign', true]]);

it('отказ 401 после потерянного ответа не стирает след', function () use ($make): void {
    $id = $make();
    os_lost($id);
    os_fail_all(['http', 401]);
    os_tick($id);
    expect(os_pending($id))->toHaveCount(0);
    expect(os_order($id)->get_meta('_wooms_send_trace'))->not->toBe('');

    $GLOBALS['os_plan'] = null;
    os_admin();
    os_expire();
    expect(os_button($id))->toBe('ok');
    expect(os_linked($id))->toBeTrue();
    expect(os_log('POST customerorder'))->toHaveCount(1);
    expect(os_order($id)->get_meta('_wooms_send_trace'))->toBe('');
});

it('правка на сайте после потерянного ответа: связан, есть сообщение', function () use ($make): void {
    $id = $make();
    os_lost($id);
    $order = os_order($id);
    foreach ($order->get_items() as $item) {
        $item->set_quantity(3);
        $item->set_total('300');
        $item->save();
    }
    os_order($id)->calculate_totals();
    os_tick($id);

    expect(os_linked($id))->toBeTrue();
    expect(os_log('POST customerorder'))->toHaveCount(1);
    expect(os_log('PUT customerorder/ID'))->toHaveCount(0);
    expect(os_alerts())->toBe(['Заказ попал в МойСклад до правки на сайте. Сверьте товары и сумму, исправьте в МойСклад.']);
});

it('статусы: 403 заказ не останавливает, есть сообщение', function () use ($make): void {
    $id = $make();
    $GLOBALS['os_plan'] = fn($k) => 'GET customerorder/metadata' === $k ? ['http', 403] : null;
    os_pay($id);

    expect(os_linked($id))->toBeTrue();
    expect(os_alerts())->toBe(['Заказ уходит в МойСклад без статуса «Подтвержден». Поставьте статус в МойСклад вручную и сообщите разработчику.']);
});

it('журнал: первый сбой записан с номером заказа, в Telegram его нет', function () use ($make): void {
    $id = $make();
    os_fail_all('connect');
    os_pay($id);

    $rows = array_values(array_filter(os_state()['journal'], fn($row) => false !== strpos($row['message'], 'не передан')));
    expect($rows)->toBe([['order_id' => $id, 'message' => 'Заказ не передан в МойСклад: МойСклад не отвечает. Будет повтор.']]);
    expect(os_alerts())->toBe([]);
});

it('ключ: syncId и externalCode равны, у заказа и контрагента разные', function () use ($make): void {
    $id = $make();
    $GLOBALS['os_plan'] = fn($k) => 'POST customerorder' === $k ? ['http', 503] : null;
    os_pay($id);
    $GLOBALS['os_plan'] = null;
    os_tick($id);

    $orders = os_log('POST customerorder');
    $agent = os_log('POST counterparty')[0]['body'];
    expect($orders)->toHaveCount(2);
    $key = $orders[0]['body']['syncId'];
    expect($key)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-a[0-9a-f]{3}-[0-9a-f]{12}$/');
    foreach ($orders as $post) {
        expect([$post['body']['syncId'], $post['body']['externalCode']])->toBe([$key, $key]);
    }
    expect($agent['externalCode'])->toBe($agent['syncId'])->not->toBe($key);
    foreach (os_state()['log'] as $request) {
        expect($request['path'])->not->toContain('syncId');
    }
});

/** Заказ не создан: ответ потерян, но МойСклад его не получил. */
function os_unsent(int $id): void
{
    os_once('POST customerorder', 'connect');
    os_pay($id);
    $GLOBALS['os_plan'] = null;
}

function os_trash_all(): void
{
    os_state(function (&$state): void {
        foreach ($state['orders'] as &$row) {
            $row['trash'] = true;
        }
    });
}

it('мог попасть: фраза есть — потерян и 401 на поиске; потерян и конец цепочки; потерян, не найден и отказ на контрагенте; потерян и отменён', function () use ($make): void {
    $phrase = 'Заказ мог попасть в МойСклад: при отмене проверьте его и там.';
    $last = function (callable $scenario) use ($make): string {
        os_reset();
        $GLOBALS['os_plan'] = null;
        $scenario($make());
        expect(os_alerts())->toHaveCount(1);
        return os_alerts()[0];
    };

    expect($last(function (int $id): void {
        os_lost($id);
        os_fail_all(['http', 401]);
        os_tick($id);
    }))->toContain($phrase);
    expect($last(function (int $id): void {
        os_lost($id);
        os_fail_all('connect');
        os_drain($id);
    }))->toContain($phrase);
    expect($last(function (int $id): void {
        os_unsent($id);
        os_state(function (&$state): void {
            $state['agents'] = [];
        });
        $GLOBALS['os_plan'] = fn($k) => 'POST counterparty' === $k ? ['http', 412] : null;
        os_tick($id);
        expect(os_log('POST counterparty'))->toHaveCount(2);
    }))->toContain($phrase);
    expect($last(function (int $id): void {
        os_lost($id);
        os_order($id)->update_status('cancelled');
        os_tick($id);
    }))->toContain('но мог попасть в МойСклад');
});

it('мог попасть: фразы нет — 412 на POST заказа; товар без связи при новом контрагенте; потерян, не найден, POST 412; потерян только контрагент и отменён; корзина; без следа', function () use ($make): void {
    $alerts = function (callable $scenario, bool $linked = true) use ($make): array {
        os_reset();
        $GLOBALS['os_plan'] = null;
        $scenario($make($linked));
        return os_alerts();
    };
    $none = fn(array $messages) => expect(implode("\n", $messages))->not->toContain('мог попасть');
    $refuse = fn($k) => 'POST customerorder' === $k ? ['http', 412] : null;

    $messages = $alerts(function (int $id) use ($refuse): void {
        $GLOBALS['os_plan'] = $refuse;
        os_pay($id);
    });
    expect($messages)->toHaveCount(1);
    $none($messages);

    $messages = $alerts(function (int $id): void {
        os_pay($id);
        expect(os_log('POST counterparty'))->toHaveCount(1);
    }, false);
    expect($messages)->toHaveCount(1);
    $none($messages);

    $messages = $alerts(function (int $id) use ($refuse): void {
        os_unsent($id);
        $GLOBALS['os_plan'] = $refuse;
        os_tick($id);
    });
    expect($messages)->toHaveCount(1);
    $none($messages);

    $messages = $alerts(function (int $id): void {
        os_once('POST counterparty', 'lost');
        os_pay($id);
        $GLOBALS['os_plan'] = null;
        os_order($id)->update_status('cancelled');
        os_tick($id);
    });
    expect($messages)->toBe([]);

    $messages = $alerts(function (int $id): void {
        os_lost($id);
        os_trash_all();
        os_tick($id);
    });
    expect($messages)->toHaveCount(1);
    $none($messages);

    $messages = $alerts(function (int $id): void {
        os_fail_all('connect');
        os_pay($id);
        os_drain($id);
    });
    expect($messages)->toHaveCount(1);
    $none($messages);
});

it('после отказа 412 кнопка сначала ищет заказ и контрагента по ключу, потом создаёт', function (bool $nosync) use ($make): void {
    $GLOBALS['os_nosync'] = $nosync;
    $id = $make(true, ''); // Без email контрагент находится только по ключу.
    $GLOBALS['os_plan'] = fn($k) => 'POST customerorder' === $k ? ['http', 412] : null;
    os_pay($id);
    $GLOBALS['os_plan'] = null;
    $before = count(os_state()['log']);
    os_admin();
    os_expire();
    expect(os_button($id))->toBe('ok');

    $requests = array_slice(os_state()['log'], $before);
    $kinds = array_column($requests, 'kind');
    $post = array_search('POST customerorder', $kinds, true);
    foreach (['GET customerorder', 'GET counterparty'] as $search) {
        $found = array_filter(array_slice($requests, 0, $post), fn($row) => $row['kind'] === $search && false !== strpos($row['path'], 'externalCode='));
        expect($found)->not->toBeEmpty();
    }
    expect(os_log('POST counterparty'))->toHaveCount(1);
    expect(os_state()['agents'])->toHaveCount(1);
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
})->with($modes);

it('429 и 408 на POST заказа: одно задание, сообщений нет, повтор передаёт', function (int $status) use ($make): void {
    $id = $make();
    $GLOBALS['os_plan'] = fn($k) => 'POST customerorder' === $k ? ['http', $status] : null;
    os_pay($id);
    expect(os_pending($id))->toHaveCount(1);
    expect(os_alerts())->toBe([]);

    $GLOBALS['os_plan'] = null;
    os_tick($id);
    expect(os_state()['orders'])->toHaveCount(1);
    expect(os_linked($id))->toBeTrue();
})->with([429, 408]);

it('ошибка PHP в журнале: класс, файл, строка, номер заказа, без текста', function () use ($make): void {
    $id = $make();
    $line = 0;
    $break = function () use (&$line) {
        $line = __LINE__ + 1;
        throw new TypeError('покупатель Зинаида 79991234567');
    };
    add_filter('wooms_order_data', $break, 40);
    try {
        os_pay($id);
    } finally {
        remove_filter('wooms_order_data', $break, 40);
    }

    $file = 'wp-content/plugins/wooms-tlst/tests/includes/OrderSenderTests.php';
    expect(array_values(os_state()['journal']))->toContain(['order_id' => $id, 'message' => "Отправка заказа: TypeError, $file:$line"]);
    expect(json_encode(os_state()['journal'], JSON_UNESCAPED_UNICODE))->not->toContain('Зинаида');
    expect(os_pending($id))->toHaveCount(1);
});

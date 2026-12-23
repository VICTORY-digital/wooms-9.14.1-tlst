<?php

declare(strict_types=1);

use WooMS\ProductStocks;

require_once __DIR__ . '/../data/stock-fixture.php';

beforeEach(function (): void { $this->stock = new StockFixture(); });
afterEach(function (): void { $this->stock->close(); });

it('retries_whole_batch_after_502', function (): void {
    $s = $this->stock;
    $ids = [$s->product(), $s->product()];
    $s->mark($ids);
    $s->down();
    $s->run();
    expect(array_map([$s, 'stock'], $ids))->toBe([5, 5]);
    expect($s->due())->toBe([]);
    expect(ActionScheduler::store()->get_date($s->pending()[0])->getTimestamp() - time())->toBeGreaterThan(290)->toBeLessThanOrEqual(300);
    $s->answer = null;
    $s->warp();
    $s->chain();
    expect(array_map([$s, 'stock'], $ids))->toBe([9, 9]);
    expect($s->markers())->toBe(0);
    expect($s->issues)->toBe([]);
});

it('retries_only_missing_row', function (): void {
    $s = $this->stock;
    $ids = [];
    for ($i = 0; $i < 20; $i++) $ids[] = $s->product();
    $missing = $s->uuid($ids[7]);
    unset($s->ms[$missing]);
    $s->mark($ids);
    $s->run();
    expect(count(array_filter($ids, fn ($id) => 9 === $s->stock($id))))->toBe(19);
    $s->ms[$missing] = 9;
    $s->warp();
    $s->chain();
    expect($s->gets[1])->toBe([$missing]);
    expect($s->stock($ids[7]))->toBe(9);
    expect($s->markers())->toBe(0);
});

it('response_without_rows_changes_nothing', function (array $body): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $s->answer = static fn () => [200, $body];
    $s->run();
    expect($s->stock($id))->toBe(5);
    expect($s->markers())->toBe(1);
    expect(count($s->pending()))->toBe(1);
})->with([[['meta' => []]], [['rows' => []]]]);

it('row_without_quantity_is_not_zero', function (): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $s->answer = static function ($rows) {
        unset($rows[0]['quantity']);
        return [200, ['rows' => $rows]];
    };
    $s->run();
    expect($s->stock($id))->toBe(5);
    expect(wc_get_product($id)->get_stock_status())->toBe('instock');
    expect($s->markers())->toBe(1);
});

it('one_failed_save_keeps_others', function (): void {
    $s = $this->stock;
    $ids = [$s->product(), $s->product(), $s->product()];
    $s->mark($ids);
    $s->hook('woocommerce_before_product_object_save', static function ($product) use ($ids) {
        if ($product->get_id() === $ids[1]) throw new RuntimeException('private save failure');
    });
    $s->run();
    expect(array_map([$s, 'stock'], $ids))->toBe([9, 5, 9]);
    expect($s->markers())->toBe(1);
    expect($s->marker($ids[1]))->not->toBeNull();
    $s->unhook('woocommerce_before_product_object_save');
    $s->warp();
    $s->chain();
    expect($s->gets[1])->toBe([$s->uuid($ids[1])]);
    expect($s->stock($ids[1]))->toBe(9);
    expect($s->issues)->toBe([]);
});

it('silent_db_failure_is_retried', function (): void {
    global $wpdb;
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $s->hook('query', static function ($query) use ($id) {
        $stock = 0 === strpos($query, 'UPDATE') && str_contains($query, "'_stock'") && preg_match("/`post_id` = $id\b/", $query);
        return $stock ? 'UPDATE wp_postmeta SET meta_id=meta_id WHERE 1=0' : $query;
    });
    $s->run();
    expect($s->stock($id))->toBe(5);
    expect($s->markers())->toBe(1);
    expect(count($s->pending()))->toBe(1);
});

it('new_mark_during_request_survives', function (string $moment): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $import = static function () use ($s, $id) {
        $s->mark($id);
        $s->unhook('woocommerce_before_product_object_save');
    };
    'request' === $moment ? $s->during = Closure::fromCallable($import) : $s->hook('woocommerce_before_product_object_save', $import);
    $s->run();
    expect(count($s->gets))->toBe(2);
    expect($s->gets[1])->toBe([$s->uuid($id)]);
    expect($s->stock($id))->toBe(9);
    expect($s->markers())->toBe(0);
})->with(['request', 'save']);

it('stops_after_four_attempts', function (): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $s->down();
    $s->run();
    for ($i = 0; $i < 6; $i++) {
        $s->warp();
        $s->chain();
    }
    expect(count($s->gets))->toBe(4);
    expect($s->signals('api_stock_sync_failed'))->toBe(["Остатки: сбой у 1 позиций (#$id). Обновит следующий импорт."]);
    expect(array_column($s->issues, 'code'))->toBe(['api_stock_sync_failed']);
    expect($s->markers())->toBe(0);
    expect($s->pending())->toBe([]);
    ProductStocks::update_product(wc_get_product($id), [])->save();
    expect($s->markers())->toBe(1);
});

it('sold_after_save_is_not_restored', function (): void {
    $s = $this->stock;
    $sold = $s->product(5, 1);
    $other = $s->product(5, null);
    $s->mark([$sold, $other]);
    $s->run();
    expect($s->stock($sold))->toBe(1);
    $s->sell($sold);
    $s->ms[$s->uuid($other)] = 9;
    $s->warp();
    $s->chain();
    expect($s->stock($other))->toBe(9);
    expect($s->stock($sold))->toBe(0);
});

it('sold_then_late_exception_is_not_restored', function (): void {
    $s = $this->stock;
    $id = $s->product(5, 3);
    $s->mark($id);
    $s->hook('woocommerce_variation_set_stock', static function () use ($s, $id) {
        $s->unhook('woocommerce_variation_set_stock');
        $s->sell($id);
        throw new RuntimeException('private late failure');
    });
    $s->run();
    $s->warp();
    $s->chain();
    expect($s->stock($id))->toBe(2);
    expect($s->signals('api_stock_sync_failed'))->toBe(["Остатки: сбой у 1 позиций (#$id). Обновит следующий импорт."]);
    expect(wp_json_encode($s->issues))->not->toContain('private');
});

it('sold_before_save_is_not_overwritten', function (string $moment): void {
    global $wpdb;
    $s = $this->stock;
    $first = $s->product(8, 8);
    $sold = $s->product(8, 8);
    $s->mark([$first, $sold]);
    if ('request' === $moment) {
        $s->during = Closure::fromCallable(static fn () => $s->sell($sold));
    } else {
        // Другой процесс продал вторую позицию, пока писали первую: кеш этого процесса об этом не знает.
        $s->hook('woocommerce_before_product_object_save', static function ($product) use ($wpdb, $s, $sold) {
            if ($product->get_id() === $sold) return;
            $s->unhook('woocommerce_before_product_object_save');
            get_post_meta($sold);
            $wpdb->query("UPDATE $wpdb->postmeta SET meta_value=7 WHERE post_id=$sold AND meta_key='_stock'");
        });
    }
    $s->run();
    expect($s->stock($sold))->toBe(7);
    expect($s->stock($first))->toBe(8);
    expect($s->markers())->toBe(0);
    expect(count($s->gets))->toBe(1);
    expect($s->issues)->toBe([]);
})->with(['request', 'save']);

it('two_handlers_write_once', function (): void {
    global $wpdb;
    $s = $this->stock;
    $ids = [$s->product(), $s->product()];
    $s->mark($ids);
    $taken = false;
    $writes = 0;
    $s->hook('woocommerce_after_product_object_save', static function ($product) use (&$writes, $ids) {
        $writes += in_array($product->get_id(), $ids, true);
    });
    // Между выборкой и взятием обе позиции забрал второй обработчик.
    $s->hook('query', static function ($query) use ($wpdb, &$taken) {
        if ($taken || 0 !== strpos(ltrim($query), 'UPDATE') || !str_contains($query, 'wooms_assortment_sync')) return $query;
        $taken = true;
        $wpdb->query("UPDATE $wpdb->postmeta SET meta_value=CONCAT(UNIX_TIMESTAMP()+300,'|1|',UUID()) WHERE meta_key='wooms_assortment_sync'");
        return $query;
    });
    ProductStocks::batch_handler();
    expect($s->gets)->toBe([]);
    expect($writes)->toBe(0);
});

it('expired_lease_does_not_write', function (): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    $writes = 0;
    $s->hook('woocommerce_after_product_object_save', static function ($product) use (&$writes, $id) {
        $writes += $product->get_id() === $id;
    });
    // Пока первый ждал ответ, срок вышел и позицию взял второй: записи у него ещё нет.
    $s->answer = static fn ($rows, $call) => 2 === $call ? [502, []] : [200, ['rows' => $rows]];
    $s->during = Closure::fromCallable(static function () use ($s) {
        $s->warp();
        ProductStocks::batch_handler();
    });
    $s->run();
    expect($writes)->toBe(0);
    expect($s->markers())->toBe(1);
    $s->warp();
    $s->chain();
    expect($writes)->toBe(1);
    expect($s->stock($id))->toBe(9);
});

it('deferred_retry_does_not_block_import', function (): void {
    $s = $this->stock;
    $waiting = $s->product(5, null);
    $s->mark($waiting);
    $s->run();
    expect(count($s->pending()))->toBe(1);
    $fresh = $s->product();
    ProductStocks::update_variation(wc_get_product($fresh), [])->save();
    ProductStocks::restart_after_batch();
    $s->chain();
    expect($s->stock($fresh))->toBe(9);
    expect($s->stock($waiting))->toBe(5);
    expect(count($s->gets))->toBe(2);
    expect(count($s->pending()))->toBe(1);
});

it('old_queue_is_processed', function (array $args): void {
    $s = $this->stock;
    $id = $s->product();
    update_post_meta($id, StockFixture::HOOK, 1);
    $s->run($args);
    expect($s->stock($id))->toBe(9);
    expect($s->markers())->toBe(0);
})->with([[[]], [[['count' => 20, 'last_ids' => [1, 2]]]]]);

it('crashed_action_is_reported', function (string $failure): void {
    $s = $this->stock;
    $s->mark($s->product());
    $action = as_schedule_single_action(time(), StockFixture::HOOK, [], 'WooMS');
    if ('exception' === $failure) {
        $s->hook('wooms_assortment_sync_filters', static function () { throw new RuntimeException('private crash'); });
        $s->process($action);
    } elseif ('timeout' === $failure) {
        ActionScheduler::store()->mark_failure($action);
        do_action('action_scheduler_failed_action', $action, 300);
    } else {
        ActionScheduler::store()->mark_failure($action);
        do_action('action_scheduler_unexpected_shutdown', $action, []);
    }
    $expected = 'shutdown' === $failure ? [] : ["Остатки: задание #$action прервано. Повтор в течение 5 минут."];
    expect($s->signals('api_stock_action_failed'))->toBe($expected);
    expect(count($s->issues))->toBe(count($expected));
    expect(count($s->pending()))->toBe(1);
})->with(['exception', 'timeout', 'shutdown']);

it('staggered_batches_give_one_signal', function (): void {
    $s = $this->stock;
    $groups = [];
    foreach ([0, 900, 1800] as $delay) {
        $groups[] = $group = [$s->product(), $s->product()];
        $s->mark($group, 3, time() + $delay);
    }
    $s->down();
    $s->run();
    expect($s->issues)->toBe([]);
    foreach ([$groups[1], $groups[2]] as $group) {
        expect($s->issues)->toBe([]);
        $s->mark($group, 3);
        $s->run();
    }
    expect(count($s->signals('api_stock_sync_failed')))->toBe(1);
    expect($s->signals('api_stock_sync_failed')[0])->toStartWith('Остатки: сбой у 6 позиций (#');
});

it('new_marks_do_not_hold_signal_forever', function (): void {
    global $wpdb;
    $s = $this->stock;
    $exhausted = $s->product();
    $taken = $s->product();
    $s->mark($exhausted, 3);
    $s->mark($taken, 1, time() + 1800);
    $s->down();
    $s->run();
    $s->mark($exhausted);
    $s->run();
    expect($s->issues)->toBe([]);
    expect((int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key='wooms_stock_failed'"))->toBe(1);
    $wpdb->query("UPDATE $wpdb->postmeta SET meta_value=meta_value-3601 WHERE meta_key='wooms_stock_failed'");
    $s->run();
    expect($s->signals('api_stock_sync_failed'))->toBe(["Остатки: сбой у 1 позиций (#$exhausted). Обновит следующий импорт."]);
});

it('crash_resumes_other_batches', function (bool $forever): void {
    global $wpdb;
    $s = $this->stock;
    $ids = [$s->product(), $s->product(), $s->product()];
    $s->mark($ids);
    $broken = 0;
    $s->hook('query', static function ($query) use (&$broken, $forever) {
        $claim = 0 === strpos(ltrim($query), 'UPDATE') && str_contains($query, 'wooms_assortment_sync') && str_contains($query, 'postmeta');
        return $claim && ($forever || !$broken) ? 'UPDATE wooms_no_such_table SET x=' . ++$broken : $query;
    });
    $suppress = $wpdb->suppress_errors(true);
    try {
        $runs = $s->run();
        for ($i = 0; $i < 8; $i++) {
            $s->warp();
            $runs += $s->chain();
        }
    } finally {
        $wpdb->suppress_errors($suppress);
    }
    if ($forever) {
        expect($runs)->toBe(5);
        expect($s->pending())->toBe([]);
        expect(end($s->issues)['message'])->toContain('Продолжит следующий импорт.');
    } else {
        expect(array_map([$s, 'stock'], $ids))->toBe([9, 9, 9]);
        expect(count($s->signals('api_stock_action_failed')))->toBe(1);
    }
})->with(['one error' => false, 'permanent' => true]);

it('poison_position_does_not_starve_neighbours', function (): void {
    $s = $this->stock;
    $ids = [$s->product(), $s->product(), $s->product()];
    $poison = $ids[1];
    $s->mark($ids);
    $log = sys_get_temp_dir() . '/stock-poison-' . wp_generate_uuid4();
    $action = as_schedule_single_action(time(), StockFixture::HOOK, [], 'WooMS');
    // Процессу нужна смерть посреди пакета, поэтому задания выполняет отдельный PHP.
    for ($i = 0; $i < 8 && $s->pending(); $i++) {
        $s->warp();
        $action = (int) $s->due()[0];
        $command = [PHP_BINARY, __DIR__ . '/../data/stock-poison-child.php', (string) $action, (string) $poison, $log];
        proc_close($process = proc_open($command, [1 => ['pipe', 'w']], $pipes));
        wp_cache_flush();
        if ('in-progress' !== ActionScheduler::store()->get_status($action)) continue;
        ActionScheduler::store()->mark_failure($action);
        do_action('action_scheduler_failed_action', $action, 300);
    }
    $written = (string) file_get_contents($log);
    unlink($log);
    $asked = substr_count($written, $s->uuid($poison));
    preg_match_all('/^сигнал (.+)$/mu', $written, $signals);
    expect([$s->stock($ids[0]), $s->stock($ids[2])])->toBe([9, 9]);
    expect($asked)->toBeLessThanOrEqual(4)->toBeGreaterThan(0);
    expect($s->pending())->toBe([]);
    expect($signals[1])->toBe(["api_stock_sync_failed: Остатки: сбой у 1 позиций (#$poison). Обновит следующий импорт."]);
    expect(array_column($s->issues, 'code'))->toBe(array_fill(0, 4, 'api_stock_action_failed'));
});

it('exhausted_positions_do_not_stall_the_queue', function (): void {
    $s = $this->stock;
    $stuck = [];
    for ($i = 0; $i < 20; $i++) $stuck[] = $s->product();
    $fresh = $s->product();
    $s->mark($fresh);
    // 20 позиций с последней оборванной попыткой идут в выборке раньше свежей.
    $s->mark($stuck, 4);
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE $wpdb->posts SET post_date=%s WHERE ID=%d", '2000-01-01 00:00:00', $fresh));
    wp_cache_flush();
    $due = time();
    $s->run([['count' => 0, 'retry_at' => $due]]);
    expect($s->stock($fresh))->toBe(9);
});

it('sold_while_waiting_is_not_restored', function (string $failure): void {
    $s = $this->stock;
    $sold = $s->product(1, 1);
    $other = $s->product();
    $journal = [];
    $s->hook('woocommerce_logger_log_message', static function ($message) use (&$journal) { return $journal[] = $message; });
    ProductStocks::update_variation(wc_get_product($sold), [])->save();
    $s->mark($other);
    $uuid = $s->uuid($sold);
    $s->answer = static fn ($rows, $call) => 'http' === $failure && $call < 3 ? [502, []]
        : [200, ['rows' => array_values(array_filter($rows, static fn ($row) => $call > 2 || $row['id'] !== $uuid))]];
    $s->run();
    $s->sell($sold);
    // Второй сбой: после него остаток сравнивается по-прежнему с первым взятием.
    for ($i = 0; $i < 2; $i++) {
        $s->warp();
        $s->chain();
    }
    expect([$s->stock($sold), wc_get_product($sold)->get_stock_status()])->toBe([0, 'outofstock']);
    expect($s->stock($other))->toBe(9);
    expect([$s->markers(), $s->pending(), $s->issues])->toBe([0, [], []]);
    expect(implode("\n", $journal))->toContain("#$sold изменился на сайте");
    // Следующий импорт позицию снова обновляет.
    $s->ms[$uuid] = 4;
    ProductStocks::update_variation(wc_get_product($sold), [])->save();
    $s->run();
    expect($s->stock($sold))->toBe(4);
})->with(['http', 'missing row']);

it('draft_does_not_loop_the_queue', function (): void {
    $s = $this->stock;
    $id = $s->product();
    $s->mark($id);
    wp_update_post(['ID' => $id, 'post_status' => 'draft']);
    expect($s->run())->toBe(1);
    expect($s->pending())->toBe([]);
});

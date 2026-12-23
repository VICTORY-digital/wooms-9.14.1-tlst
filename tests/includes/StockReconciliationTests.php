<?php

declare(strict_types=1);

use WooMS\StockReconciliation;

require_once __DIR__ . '/../data/stock-fixture.php';

beforeEach(function (): void {
    global $wpdb;
    $this->stock = new StockFixture();
    // Сверка читает весь каталог: товары эталонной базы на время теста убираются из опубликованных.
    $this->hidden = $wpdb->get_col("SELECT ID FROM $wpdb->posts WHERE post_status='publish' AND post_type IN ('product','product_variation')");
    if ($this->hidden) $wpdb->query("UPDATE $wpdb->posts SET post_status='draft' WHERE ID IN (" . implode(',', $this->hidden) . ')');
    wp_cache_flush();
    update_option('wooms_variations_completed', ['run_id' => 'run-1']);
    $this->start = strtotime('2027-01-05 02:01 Europe/Moscow');
    /** Следующий полный импорт прошёл. */
    $this->next = function (int $after = 10800): void {
        update_option('wooms_variations_completed', ['run_id' => 'run-2']);
        StockReconciliation::tick($this->start + $after);
    };
});
afterEach(function (): void {
    global $wpdb;
    $this->stock->close();
    if ($this->hidden) $wpdb->query("UPDATE $wpdb->posts SET post_status='publish' WHERE ID IN (" . implode(',', $this->hidden) . ')');
    wp_cache_flush();
});

it('all_match_is_silent', function (): void {
    $s = $this->stock;
    $s->product(5, 5);
    $s->product(2, 2, ['simple' => true]);
    $records = [];
    $s->hook('woocommerce_logger_log_message', static function ($message) use (&$records) { return $records[] = $message; });
    StockReconciliation::tick($this->start);
    StockReconciliation::tick($this->start + 60);
    expect($s->issues)->toBe([]);
    expect(count($s->gets))->toBe(1);
    expect($records)->toContain('Остатки: проверено 2 из 2.');
    expect(has_action('wooms_monitoring', [StockReconciliation::class, 'tick']))->toBe(20);
});

it('confirmed_mismatch_is_reported_once', function (): void {
    $s = $this->stock;
    $zero = $s->product(3, 0, ['simple' => true, 'name' => 'Футболка TURBO - L–XL']);
    $other = $s->product(3, 5);
    $s->product(4, 4);
    $s->mark($other, 0, time() + 3600);
    $marker = $s->marker($other);
    StockReconciliation::tick($this->start);
    expect($s->issues)->toBe([]);
    ($this->next)();
    ($this->next)(14400);
    expect($s->signals('api_stock_mismatch'))->toBe(['Остатки: проверено 3 из 3. На сайте есть, в МойСклад ноль: 1. Другие расхождения: 1.'
        . " Футболка TURBO - L–XL #$zero (сайт 3, МойСклад 0), #$other (сайт 3, МойСклад 5)"]);
    expect(count($s->issues))->toBe(1);
    expect(count($s->gets[1]))->toBe(2);
    expect([$s->stock($zero), $s->stock($other)])->toBe([3, 3]);
    expect([wc_get_product($zero)->get_stock_status(), $s->marker($zero), $s->marker($other)])->toBe(['instock', null, $marker]);
});

it('resolved_mismatch_is_silent', function (): void {
    $s = $this->stock;
    $id = $s->product(3, 5);
    StockReconciliation::tick($this->start);
    $s->ms[$s->uuid($id)] = 3;
    ($this->next)();
    expect(count($s->gets))->toBe(2);
    expect($s->issues)->toBe([]);
});

it('waits_for_next_import_before_confirming', function (string $case): void {
    $s = $this->stock;
    $s->product(3, 5);
    StockReconciliation::tick($this->start);
    StockReconciliation::tick($this->start + 900);
    delete_option('wooms_variations_completed');
    StockReconciliation::tick($this->start + 6000);
    expect(count($s->gets))->toBe(1);
    update_option('wooms_variations_completed', ['run_id' => 'run-1']);
    $busy = as_schedule_single_action(time() + 600, 'wooms_variables_walker_batch', [], 'WooMS');
    if ('next run' === $case) update_option('wooms_variations_completed', ['run_id' => 'run-2']);
    StockReconciliation::tick($this->start + 14401);
    expect(count($s->gets))->toBe(1);
    ActionScheduler::store()->delete_action($busy);
    StockReconciliation::tick($this->start + ('next run' === $case ? 7000 : 14500));
    expect(count($s->gets))->toBe(2);
    expect(count($s->signals('api_stock_mismatch')))->toBe(1);
})->with(['next run', 'four hours']);

it('api_failure_midway_is_reread', function (bool $recovers): void {
    $s = $this->stock;
    for ($i = 0; $i < 21; $i++) $s->product(5, 5, ['simple' => true]);
    $s->answer = static fn ($rows, $call) => 2 === $call || (!$recovers && $call > 1) ? [502, []] : [200, ['rows' => $rows]];
    StockReconciliation::tick($this->start);
    expect($s->issues)->toBe([]);
    ($this->next)();
    expect(count($s->gets[2]))->toBe(1);
    if ($recovers) {
        expect($s->issues)->toBe([]);
    } else {
        expect(array_column($s->issues, 'code'))->toBe(['api_stock_incomplete']);
        expect($s->issues[0]['message'])->toStartWith('Остатки: проверено 20 из 21. Не проверено: 1. #');
    }
})->with(['read again' => true, 'still down' => false]);

it('unread_then_mismatched_is_not_verified', function (): void {
    $s = $this->stock;
    $id = $s->product(3, 0, ['simple' => true]);
    $s->answer = static fn ($rows, $call) => 1 === $call ? [502, []] : [200, ['rows' => $rows]];
    StockReconciliation::tick($this->start);
    ($this->next)();
    expect(array_column($s->issues, 'code'))->toBe(['api_stock_incomplete']);
    expect($s->issues[0]['message'])->toBe("Остатки: проверено 0 из 1. Не проверено: 1. #$id (сайт 3, МойСклад 0)");
});

it('waits_for_the_hider', function (): void {
    $s = $this->stock;
    $id = $s->product(3, null);
    StockReconciliation::tick($this->start);
    $hider = as_schedule_single_action(time() + 60, 'wooms_cron_variations_hiding', [], 'WooMS');
    ($this->next)();
    expect(count($s->gets))->toBe(1);
    // Скрыватель обнулил убранную из МойСклад позицию.
    ActionScheduler::store()->delete_action($hider);
    $product = wc_get_product($id);
    $product->set_stock_quantity(0);
    $product->save();
    ($this->next)(10860);
    expect(count($s->gets))->toBe(2);
    expect($s->issues)->toBe([]);
});

it('late_first_reading_still_waits_four_hours', function (): void {
    $s = $this->stock;
    $s->product(3, 5);
    $busy = as_schedule_single_action(time() + 600, 'wooms_products_walker', [], 'WooMS');
    StockReconciliation::tick($this->start);
    ActionScheduler::store()->delete_action($busy);
    $first = $this->start + 7 * 3600;
    StockReconciliation::tick($first);
    StockReconciliation::tick($first + 60);
    StockReconciliation::tick($first + 14399);
    expect(count($s->gets))->toBe(1);
    // Обычный импорт в этот миг — ещё не восемь часов ожидания.
    $busy = as_schedule_single_action(time() + 600, 'wooms_products_walker', [], 'WooMS');
    StockReconciliation::tick($first + 14400);
    expect($s->issues)->toBe([]);
    ActionScheduler::store()->delete_action($busy);
    StockReconciliation::tick($first + 14460);
    expect(count($s->signals('api_stock_mismatch')))->toBe(1);
});

it('sql_failure_is_reported', function (string $broken): void {
    global $wpdb;
    $s = $this->stock;
    $s->product(5, 5);
    if ('selection' === $broken) {
        $s->hook('posts_request', static fn ($sql) => str_contains($sql, 'product_variation') ? 'SELECT ID FROM wooms_no_such_table' : $sql);
    } else {
        $s->hook('query', static fn ($query) => str_contains($query, 'parent_status') ? 'SELECT 1 FROM wooms_no_such_table' : $query);
    }
    $suppress = $wpdb->suppress_errors(true);
    try {
        StockReconciliation::tick($this->start);
        StockReconciliation::tick($this->start + 60);
    } finally {
        $wpdb->suppress_errors($suppress);
    }
    expect(array_column($s->issues, 'message'))->toBe(['Сверка остатков не выполнена: ошибка чтения данных сайта.']);
})->with(['selection', 'stock rows']);

it('empty_catalog_is_silent', function (): void {
    StockReconciliation::tick($this->start);
    expect($this->stock->issues)->toBe([]);
    expect($this->stock->gets)->toBe([]);
});

it('negative_and_fractional', function (): void {
    $s = $this->stock;
    $s->product(0, -2);
    $s->product(2, 2.7);
    StockReconciliation::tick($this->start);
    ($this->next)();
    expect(count($s->gets))->toBe(1);
    expect($s->issues)->toBe([]);
});

it('unlinked_product_is_skipped', function (): void {
    $s = $this->stock;
    $linked = $s->product(5, 5);
    $s->product(3, null, [], false);
    StockReconciliation::tick($this->start);
    ($this->next)();
    expect($s->gets)->toBe([[$s->uuid($linked)]]);
    expect($s->issues)->toBe([]);
});

it('absent_row_depends_on_site_status', function (): void {
    $s = $this->stock;
    $s->product(0, null);
    $sale = $s->product(3, null);
    StockReconciliation::tick($this->start);
    ($this->next)();
    expect(array_column($s->issues, 'message'))->toBe(["Остатки: проверено 1 из 2. Не проверено: 1. #$sale"]);
});

it('does_not_start_during_import_or_window', function (): void {
    $s = $this->stock;
    $s->product(3, 5);
    StockReconciliation::tick(strtotime('2027-01-05 01:59 Europe/Moscow'));
    StockReconciliation::tick(strtotime('2027-01-05 04:15 Europe/Moscow'));
    expect($s->gets)->toBe([]);
    expect(get_option('wooms_stock_reconciliation', null))->toBeNull();
    as_schedule_single_action(time() + 600, 'wooms_products_walker', [], 'WooMS');
    StockReconciliation::tick($this->start);
    StockReconciliation::tick($this->start + 28000);
    expect($s->issues)->toBe([]);
    StockReconciliation::tick($this->start + 28801);
    StockReconciliation::tick($this->start + 28900);
    expect($s->gets)->toBe([]);
    expect(array_column($s->issues, 'message'))->toBe(['Сверка остатков не выполнена: импорт не закончился за 8 часов.']);
});

<?php

declare(strict_types=1);

/**
 * Обвязка тестов остатков: товары, подменённый МойСклад и настоящий Action Scheduler.
 */
final class StockFixture
{
    const HOOK = 'wooms_assortment_sync';

    /** @var array<string,float|int> остаток МойСклад по uuid */
    public array $ms = [];
    /** @var array<int,string[]> uuid каждого запроса остатков */
    public array $gets = [];
    public array $issues = [];
    public ?Closure $answer = null;
    public ?Closure $during = null;
    public array $filters = [];
    private array $products = [];
    private array $orders = [];
    private array $options = [];
    private int $parent = 0;

    public function __construct()
    {
        foreach (['woomss_stock_sync_enabled', 'woomss_warehouse_id', 'wooms_config', 'timezone_string', 'wooms_variations_completed', 'wooms_stock_reconciliation'] as $name) {
            $this->options[$name] = get_option($name, null);
        }
        update_option('woomss_stock_sync_enabled', 1);
        delete_option('woomss_warehouse_id');
        update_option('wooms_config', ['stock_and_reserve' => 1] + (array) get_option('wooms_config', []));
        update_option('timezone_string', 'Europe/Moscow');
        delete_option('wooms_stock_reconciliation');
        $this->clean();
        $this->hook('pre_http_request', [$this, 'http'], 10, 3);
        $this->hook('wooms_integration_issue', function ($issue) { $this->issues[] = $issue; });
        $this->hook('pre_wp_mail', '__return_true');
    }

    public function hook(string $name, callable $callback, int $priority = 10, int $args = 1): void
    {
        add_filter($name, $callback, $priority, $args);
        $this->filters[] = [$name, $callback, $priority];
    }

    public function unhook(string $name): void
    {
        foreach ($this->filters as $key => [$hook, $callback, $priority]) {
            if ($hook !== $name) continue;
            remove_filter($hook, $callback, $priority);
            unset($this->filters[$key]);
        }
    }

    public function close(): void
    {
        foreach ($this->filters as [$name, $callback, $priority]) remove_filter($name, $callback, $priority);
        $this->clean();
        foreach ($this->orders as $order) $order->delete(true);
        foreach (array_reverse($this->products) as $id) wp_delete_post($id, true);
        foreach ($this->options as $name => $value) {
            null === $value ? delete_option($name) : update_option($name, $value);
        }
        wp_cache_flush();
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM $wpdb->postmeta WHERE meta_key IN ('wooms_assortment_sync','wooms_stock_failed')");
        foreach ([self::HOOK, 'wooms_products_walker', 'wooms_variables_walker_batch', 'wooms_cron_variations_hiding'] as $hook) {
            foreach (as_get_scheduled_actions(['hook' => $hook, 'per_page' => -1], 'ids') as $id) ActionScheduler::store()->delete_action($id);
        }
        wp_cache_flush();
    }

    /** Вариация (или простой товар) с остатком на сайте и в подменённом МойСклад. */
    public function product(int $stock = 5, $ms = 9, array $props = [], bool $linked = true): int
    {
        if (!$this->parent) {
            $parent = new WC_Product_Variable();
            $parent->set_name('Остатки: родитель');
            $this->products[] = $this->parent = $parent->save();
        }
        $simple = !empty($props['simple']);
        unset($props['simple']);
        $product = $simple ? new WC_Product_Simple() : new WC_Product_Variation();
        if (!$simple) $product->set_parent_id($this->parent);
        $product->set_props($props + ['name' => 'Позиция', 'regular_price' => 10, 'manage_stock' => true, 'stock_quantity' => $stock]);
        $uuid = wp_generate_uuid4();
        if ($linked) $product->update_meta_data('wooms_id', $uuid);
        $this->products[] = $id = $product->save();
        if (null !== $ms) $this->ms[$uuid] = $ms;
        return $id;
    }

    public function uuid(int $id): string
    {
        return (string) get_post_meta($id, 'wooms_id', true);
    }

    public function http($pre, $args, $url)
    {
        $body = [];
        $code = 200;
        if (false !== strpos($url, 'entity/assortment')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            preg_match_all('/(?:^|;)id=([0-9a-f-]{36})/', $query['filter'] ?? '', $match);
            $this->gets[] = $match[1];
            $call = count($this->gets);
            if ($this->during) {
                $during = $this->during;
                $this->during = null;
                $during();
            }
            $rows = [];
            foreach ($match[1] as $uuid) {
                if (!isset($this->ms[$uuid])) continue;
                $quantity = (float) $this->ms[$uuid];
                $rows[] = ['id' => $uuid, 'stock' => $quantity, 'reserve' => 0.0, 'inTransit' => 0.0, 'quantity' => $quantity];
            }
            $body = ['rows' => $rows];
            if ($this->answer) [$code, $body] = ($this->answer)($rows, $call);
        }
        return ['headers' => [], 'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    }

    public function down(): void
    {
        $this->answer = static fn () => [502, []];
    }

    public function mark($ids, int $attempt = 0, int $due = 0): void
    {
        foreach ((array) $ids as $id) update_post_meta($id, self::HOOK, ($due ?: time()) . "|$attempt|" . wp_generate_uuid4());
    }

    public function marker(int $id): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=%d AND meta_key=%s", $id, self::HOOK));
    }

    public function markers(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key='wooms_assortment_sync'");
    }

    public function stock(int $id): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=%d AND meta_key='_stock'", $id));
    }

    public function sell(int $id): void
    {
        $order = wc_create_order();
        $order->add_product(wc_get_product($id), 1);
        $order->save();
        $this->orders[] = $order;
        wc_reduce_stock_levels($order->get_id());
    }

    public function pending(): array
    {
        return array_values(as_get_scheduled_actions(['hook' => self::HOOK, 'status' => 'pending', 'per_page' => -1, 'orderby' => 'date', 'order' => 'ASC'], 'ids'));
    }

    public function due(): array
    {
        return array_values(array_filter($this->pending(), static fn ($id) => ActionScheduler::store()->get_date($id)->getTimestamp() <= time()));
    }

    public function process(int $action): void
    {
        ActionScheduler_QueueRunner::instance()->process_action($action, 'stock test');
    }

    /** Выполняет все созревшие задания остатков. */
    public function chain(int $max = 20): int
    {
        for ($count = 0; $count < $max && ($due = $this->due()); $count++) $this->process((int) $due[0]);
        return $count;
    }

    public function run(array $args = []): int
    {
        as_schedule_single_action(time(), self::HOOK, $args, 'WooMS');
        return $this->chain();
    }

    /** Пропускает паузу: взятые метки и отложенные задания становятся созревшими. */
    public function warp(): void
    {
        global $wpdb;
        $wpdb->query("UPDATE $wpdb->postmeta SET meta_value=CONCAT('1',SUBSTRING(meta_value,LOCATE('|',meta_value))) WHERE meta_key='wooms_assortment_sync' AND meta_value LIKE '%|%'");
        foreach ($this->pending() as $id) {
            $args = ActionScheduler::store()->fetch_action($id)->get_args();
            ActionScheduler::store()->delete_action($id);
            as_schedule_single_action(time() - 1, self::HOOK, $args, 'WooMS');
        }
        wp_cache_flush();
    }

    /** @return string[] тексты сигналов с этим кодом */
    public function signals(string $code): array
    {
        return array_column(array_filter($this->issues, static fn ($issue) => $code === $issue['code']), 'message');
    }
}

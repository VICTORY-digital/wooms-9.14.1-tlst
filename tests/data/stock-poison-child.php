<?php

declare(strict_types=1);

// Отдельный процесс для теста: задание остатков умирает при сохранении одной позиции.
// Аргументы: id задания, id позиции, файл с запрошенными uuid и сигналами.
require '/var/www/html/wp-load.php';

[, $action, $poison, $log] = $argv;

add_filter('pre_http_request', static function ($pre, $args, $url) use ($log) {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    preg_match_all('/(?:^|;)id=([0-9a-f-]{36})/', $query['filter'] ?? '', $match);
    file_put_contents($log, implode(' ', $match[1]) . "\n", FILE_APPEND);
    $rows = array_map(static fn ($uuid) => ['id' => $uuid, 'stock' => 9.0, 'reserve' => 0.0, 'inTransit' => 0.0, 'quantity' => 9.0], $match[1]);
    return ['headers' => [], 'body' => wp_json_encode(['rows' => $rows]), 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
}, 10, 3);
add_action('wooms_integration_issue', static function ($issue) use ($log) {
    file_put_contents($log, "сигнал {$issue['code']}: {$issue['message']}\n", FILE_APPEND);
});
add_filter('wooms_stock_product_save', static function ($product) use ($poison) {
    if ($product->get_id() === (int) $poison) exit(9);
    return $product;
}, 99);

ActionScheduler_QueueRunner::instance()->process_action((int) $action, 'stock poison test');

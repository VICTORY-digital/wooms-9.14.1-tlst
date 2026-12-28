<?php

declare(strict_types=1);

use WooMS\OrderUpdateFromMoySklad;

$diagnostics = array();
beforeEach(function () use (&$diagnostics): void {
    $diagnostics = array('records' => array(), 'http' => 0, 'had_start' => isset($_SERVER['REQUEST_TIME_FLOAT']),
        'start' => $_SERVER['REQUEST_TIME_FLOAT'] ?? null, 'request_id' => wp_generate_uuid4());
    $diagnostics['server'] = rest_get_server();
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 0.1;
    $diagnostics['info'] = static function ($source, $title, $context = array()) use (&$diagnostics): void {
        if (OrderUpdateFromMoySklad::class === $source && 'http_response' === ($context['phase'] ?? '')) {
            $diagnostics['records'][] = array('level' => 'info', 'title' => $title, 'context' => $context);
        }
    };
    $diagnostics['error'] = static function ($source, $title, $context = array()) use (&$diagnostics): void {
        if (OrderUpdateFromMoySklad::class === $source && 'http_response' === ($context['phase'] ?? '')) {
            $diagnostics['records'][] = array('level' => 'error', 'title' => $title, 'context' => $context);
        }
    };
    $diagnostics['http_filter'] = static function () use (&$diagnostics) {
        $diagnostics['http']++;
        return new WP_Error('unexpected_diagnostics_http', 'Response logging must not call a provider');
    };
    add_action('wooms_logger', $diagnostics['info'], 10, 3);
    add_action('wooms_logger_error', $diagnostics['error'], 10, 3);
    add_filter('pre_http_request', $diagnostics['http_filter']);
});
afterEach(function () use (&$diagnostics): void {
    remove_action('wooms_logger', $diagnostics['info'], 10);
    remove_action('wooms_logger_error', $diagnostics['error'], 10);
    remove_filter('pre_http_request', $diagnostics['http_filter']);
    if ($diagnostics['had_start']) { $_SERVER['REQUEST_TIME_FLOAT'] = $diagnostics['start']; }
    else { unset($_SERVER['REQUEST_TIME_FLOAT']); }
});

$diagnostic_request = static function ($route = '/wooms/v1/order-update/') use (&$diagnostics) {
    $request = new WP_REST_Request('POST', $route);
    $request->set_query_params(array('key' => 'never-log-this-webhook-secret', 'requestId' => $diagnostics['request_id']));
    $request->set_body(wp_json_encode(array('auditContext' => array('uid' => 'private-account@example.test'), 'events' => array(array('action' => 'UPDATE')))));
    return $request;
};

it('records an accepted webhook response without changing it', function (int $status) use (&$diagnostics, $diagnostic_request): void {
    $request = $diagnostic_request('/wooms/v1/order-update');
    $response = new WP_REST_Response(null, $status);
    expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $request))->toBe($response);
    expect(count($diagnostics['records']))->toBe(1);
    $record = $diagnostics['records'][0];
    expect($record['level'])->toBe('info');
    expect($record['context']['request_id'])->toBe($diagnostics['request_id']);
    expect($record['context']['http_status'])->toBe($status);
    expect($record['context']['provider_acceptable_status'])->toBeTrue();
    expect($record['context']['slow'])->toBeFalse();
    expect($record['context'])->not->toHaveKey('timing_ms');
    expect($record['context']['php_duration_ms'] >= 90)->toBeTrue();
    expect($record['context']['events_count'])->toBe(1);
    expect($record['context']['timing_source'])->toBe('php_request_start');
    expect($record['context']['timing_boundary'])->toBe('prepared_rest_response');
    expect($diagnostics['http'])->toBe(0);
})->with(array(200, 204));

it('records rejected responses including failures before the endpoint callback', function (int $status) use (&$diagnostics, $diagnostic_request): void {
    $response = new WP_REST_Response(array('code' => 'test_rest_failure', 'message' => 'private failure details'), $status);
    expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $diagnostic_request()))->toBe($response);
    expect(count($diagnostics['records']))->toBe(1);
    $record = $diagnostics['records'][0];
    expect($record['level'])->toBe('error');
    expect($record['context']['http_status'])->toBe($status);
    expect($record['context']['provider_acceptable_status'])->toBeFalse();
    $encoded = wp_json_encode($record);
    foreach (array('never-log-this-webhook-secret', 'private-account@example.test', 'private failure details') as $private) {
        expect(false === strpos($encoded, $private))->toBeTrue();
    }
    expect($diagnostics['http'])->toBe(0);
})->with(array(202, 400, 401, 409, 413, 429, 500, 503));

it('flags a slow successful PHP response without changing its status', function () use (&$diagnostics, $diagnostic_request): void {
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 2;
    $response = new WP_REST_Response(null, 204);
    expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $diagnostic_request()))->toBe($response);
    $record = $diagnostics['records'][0];
    expect($record['level'])->toBe('error');
    expect($record['context']['provider_acceptable_status'])->toBeTrue();
    expect($record['context']['slow'])->toBeTrue();
    expect($record['context']['php_duration_ms'] >= 1900)->toBeTrue();
    expect($response->get_status())->toBe(204);
});

it('omits malformed identifiers and skips decoding oversized bodies', function () use (&$diagnostics, $diagnostic_request): void {
    $request = $diagnostic_request();
    $request->set_query_params(array('key' => 'never-log-this-webhook-secret', 'requestId' => array('malformed')));
    $request->set_body(str_repeat('x', 65537));
    $response = new WP_REST_Response(array('error' => 'Payload too large'), 413);
    apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $request);
    expect(count($diagnostics['records']))->toBe(1);
    expect($diagnostics['records'][0]['context']['request_id'])->toBeNull();
    expect($diagnostics['records'][0]['context']['events_count'])->toBeNull();
});

it('leaves other REST routes alone', function () use (&$diagnostics, $diagnostic_request): void {
    $response = new WP_REST_Response(array('ok' => true), 200);
    expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $diagnostic_request('/wooms/v1/order-update-extra')))->toBe($response);
    expect($diagnostics['records'])->toBe(array());
});

it('handles a response to a webhook request without a body', function () use (&$diagnostics): void {
    $request = new WP_REST_Request('POST', '/wooms/v1/order-update/');
    $response = new WP_REST_Response(array('error' => 'Invalid webhook payload'), 400);
    expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $request))->toBe($response);
    expect(count($diagnostics['records']))->toBe(1);
    expect($diagnostics['records'][0]['context']['events_count'])->toBeNull();
});

it('uses a labelled fallback timer when PHP request time is unavailable', function () use (&$diagnostics, $diagnostic_request): void {
    unset($_SERVER['REQUEST_TIME_FLOAT']);
    apply_filters('rest_post_dispatch', new WP_REST_Response(null, 204), $diagnostics['server'], $diagnostic_request());
    expect($diagnostics['records'][0]['context']['timing_source'])->toBe('plugin_start');
    expect($diagnostics['records'][0]['context']['php_duration_ms'] >= 0)->toBeTrue();
});

it('preserves the webhook response if a logging listener throws', function () use (&$diagnostics, $diagnostic_request): void {
    $path = tempnam(sys_get_temp_dir(), 'wooms-response-log-');
    $original = ini_get('error_log');
    $listener = static function ($source): void {
        if (OrderUpdateFromMoySklad::class === $source) { throw new RuntimeException('Test broken log listener'); }
    };
    ini_set('error_log', $path);
    add_action('wooms_logger', $listener, 5);
    try {
        $response = new WP_REST_Response(null, 204);
        expect(apply_filters('rest_post_dispatch', $response, $diagnostics['server'], $diagnostic_request()))->toBe($response);
        $fallback = file_get_contents($path);
        expect(false !== strpos($fallback, $diagnostics['request_id']))->toBeTrue();
        expect(false === strpos($fallback, 'never-log-this-webhook-secret'))->toBeTrue();
    } finally {
        remove_action('wooms_logger', $listener, 5);
        ini_set('error_log', $original);
        unlink($path);
    }
});

it('includes only reached timing stages in slow responses and keeps them scoped to each request', function () use (&$diagnostics): void {
    $old_enabled = get_option('wooms_enable_webhooks', false);
    $old_secret = get_option('wooms_webhook_secret', false);
    $secret = str_repeat('t', 48);
    $uuid = wp_generate_uuid4();
    $request = new WP_REST_Request('POST', '/wooms/v1/order-update');
    $request->set_query_params(array('key' => $secret, 'requestId' => $diagnostics['request_id']));
    $request->set_body(wp_json_encode(array('events' => array(array(
        'meta' => array('href' => 'https://api.moysklad.ru/api/remap/1.2/entity/customerorder/' . $uuid),
    )))));
    $replay_key = 'wooms_webhook_replay_' . hash('sha256', $diagnostics['request_id']);
    $rate_key = 'wooms_webhook_rate_' . gmdate('YmdHi');
    $old_rate = get_transient($rate_key);
    delete_transient($rate_key);
    $permission_calls = 0;
    $slow_first_permission = static function ($value) use (&$permission_calls) {
        if (1 === ++$permission_calls) {
            usleep(20000);
        }
        return $value;
    };
    update_option('wooms_enable_webhooks', 1);
    update_option('wooms_webhook_secret', $secret, false);
    add_filter('pre_option_wooms_webhook_secret', $slow_first_permission);
    try {
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 2;
        $server = $diagnostics['server'];
        $response = $server->dispatch($request);
        expect($response->get_status())->toBe(204);
        expect(apply_filters('rest_post_dispatch', $response, $server, $request))->toBe($response);
        $context = $diagnostics['records'][0]['context'];
        $stages = $context['timing_ms'];
        expect($stages['before_permission'])->toBeGreaterThanOrEqual(1900);
        expect($stages['permission'])->toBeGreaterThanOrEqual(15);
        foreach (array('payload_validation', 'initial_replay_check', 'claim', 'after_claim_before_receive', 'receive_log', 'order_lookup', 'acknowledge', 'release') as $stage) {
            expect($stages[$stage])->toBeGreaterThanOrEqual(0);
        }
        expect($stages)->not->toHaveKey('enqueue');
        expect(wp_json_encode($stages))->not->toContain($secret, $uuid, $diagnostics['request_id']);

        $replay = clone $request;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 2;
        $response = $server->dispatch($replay);
        expect($response->get_status())->toBe(204);
        apply_filters('rest_post_dispatch', $response, $server, $replay);
        expect(array_keys($diagnostics['records'][1]['context']['timing_ms']))->toEqualCanonicalizing(array(
            'before_permission', 'permission', 'payload_validation', 'initial_replay_check',
            'after_callback_until_response', 'other_before_response',
        ));

        $rejected = clone $request;
        $rejected->set_query_params(array('key' => 'bad', 'requestId' => $diagnostics['request_id']));
        $response = $server->dispatch($rejected);
        expect($response->get_status())->toBe(401);
        apply_filters('rest_post_dispatch', $response, $server, $rejected);
        expect(array_keys($diagnostics['records'][2]['context']['timing_ms']))->toEqualCanonicalizing(array(
            'before_permission', 'permission',
            'after_callback_until_response', 'other_before_response',
        ));

        $fast = clone $request;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
        $response = $server->dispatch($fast);
        expect($response->get_status())->toBe(204);
        apply_filters('rest_post_dispatch', $response, $server, $fast);
        expect($diagnostics['records'][3]['context'])->not->toHaveKey('timing_ms');
        expect($diagnostics['http'])->toBe(0);
    } finally {
        remove_filter('pre_option_wooms_webhook_secret', $slow_first_permission);
        delete_transient($replay_key);
        false === $old_rate ? delete_transient($rate_key) : set_transient($rate_key, $old_rate, 2 * MINUTE_IN_SECONDS);
        false === $old_enabled ? delete_option('wooms_enable_webhooks') : update_option('wooms_enable_webhooks', $old_enabled);
        false === $old_secret ? delete_option('wooms_webhook_secret') : update_option('wooms_webhook_secret', $old_secret);
    }
});

it('records time after acquiring a lease even when processing stops before receipt', function (int $status) use (&$diagnostics): void {
    $request = new WP_REST_Request('POST', '/wooms/v1/order-update');
    $secret = str_repeat('t', 48);
    $request->set_query_params(array('key' => $secret, 'requestId' => $diagnostics['request_id']));
    $request->set_body(wp_json_encode(array('events' => array(array(
        'meta' => array('href' => 'https://api.moysklad.ru/api/remap/1.2/entity/customerorder/' . wp_generate_uuid4()),
    )))));
    $replay_key = 'pre_transient_wooms_webhook_replay_' . hash('sha256', $diagnostics['request_id']);
    $rate_key = 'pre_transient_wooms_webhook_rate_' . gmdate('YmdHi');
    $next_rate_key = 'pre_transient_wooms_webhook_rate_' . gmdate('YmdHi', time() + MINUTE_IN_SECONDS);
    $enabled_checks = 0;
    $replay_checks = 0;
    $secret_option = static fn () => $secret;
    $enable_option = static function () use ($status, &$enabled_checks) {
        $enabled_checks++;
        if (503 === $status && 2 === $enabled_checks) {
            usleep(20000);
            return 0;
        }
        // The extra check for the Allow header happens after the endpoint returns.
        if (3 === $enabled_checks) {
            usleep(20000);
        }
        return 1;
    };
    $transient_replay = static function () use ($status, &$replay_checks) {
        if (204 === $status && 2 === ++$replay_checks) {
            usleep(20000);
            return 'processed';
        }
        return false;
    };
    $transient_rate = static function () {
        usleep(20000);
        return 120;
    };
    add_filter('pre_option_wooms_webhook_secret', $secret_option);
    add_filter('pre_option_wooms_enable_webhooks', $enable_option);
    add_filter($replay_key, $transient_replay);
    add_filter($rate_key, $transient_rate);
    add_filter($next_rate_key, $transient_rate);
    try {
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 2;
        $server = $diagnostics['server'];
        $response = $server->dispatch($request);
        expect($response->get_status())->toBe($status);
        apply_filters('rest_post_dispatch', $response, $server, $request);
        $context = $diagnostics['records'][0]['context'];
        $stages = $context['timing_ms'];
        expect($stages['after_claim_before_receive'])->toBeGreaterThanOrEqual(15);
        expect($stages['release'])->toBeGreaterThanOrEqual(0);
        expect($stages['after_callback_until_response'])->toBeGreaterThanOrEqual(0);
        if (204 !== $status) {
            expect($stages['after_callback_until_response'])->toBeGreaterThanOrEqual(15);
        }
        expect($stages['other_before_response'])->toBeGreaterThanOrEqual(0);
        expect(array_sum($stages))->toEqualWithDelta($context['php_duration_ms'], 0.1);
        expect($stages)->not->toHaveKeys(array('receive_log', 'order_lookup', 'enqueue', 'acknowledge'));
        expect($diagnostics['http'])->toBe(0);
    } finally {
        remove_filter('pre_option_wooms_webhook_secret', $secret_option);
        remove_filter('pre_option_wooms_enable_webhooks', $enable_option);
        remove_filter($replay_key, $transient_replay);
        remove_filter($rate_key, $transient_rate);
        remove_filter($next_rate_key, $transient_rate);
    }
})->with(array(204, 503, 429));

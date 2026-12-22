<?php
/** Disposable local WP. HTTP only through synthetic pre_http_request responses. */
use function WooMS\absent_in_moysklad;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once __DIR__ . '/data/catalog-r11.php';
if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Requires local WP.' );
}

$queue = $calls = [];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$queue, &$calls ) {
	$calls[] = $url;
	if ( ! $queue || 'GET' !== $args['method'] ) {
		return new WP_Error( 'unexpected_request' );
	}
	[ $code, $body, $headers ] = array_shift( $queue ) + [ 2 => [] ];
	return $code ? [ 'headers' => $headers, 'response' => [ 'code' => $code ], 'body' => wp_json_encode( $body ) ] : new WP_Error( 'offline' );
}, PHP_INT_MAX, 3 );

$check = static function ( $ok, $case ) use ( &$queue ) {
	if ( ! $ok || $queue ) {
		throw new RuntimeException( $case );
	}
	echo "PASS $case\n";
};
$a = wp_generate_uuid4();
$b = wp_generate_uuid4();
$c = wp_generate_uuid4();
$check( is_wp_error( absent_in_moysklad( 'order', [ $a ] ) ) && is_wp_error( absent_in_moysklad( 'variant', [ $a, '../' ] ) )
	&& ! $calls, 'reject invalid input before HTTP' );
foreach ( [ 'variant', 'product' ] as $entity ) {
	$missing = wooms_fixture_not_found( $entity, $b );
	$url = WooMS\get_api_url( 'entity/' . $entity );
	$active = [ 'id' => $a, 'meta' => wooms_fixture_meta( $entity, $a ), 'archived' => false ];
	$archived = [ 'id' => $c, 'meta' => wooms_fixture_meta( $entity, $c ), 'archived' => true ];
	$empty = [ 'meta' => [ 'type' => $entity, 'href' => "$url/", 'size' => 0, 'offset' => 0, 'limit' => 1 ], 'rows' => [] ];
	$queue = [ [ 200, $active ], $missing, [ 200, $archived ] ];
	$check( absent_in_moysklad( $entity, [ $a, $b, $a, $c ] ) === [
		'absent' => [ $b => 'not_found', $c => 'archived' ], 'present' => [ $a ],
	] && str_ends_with( $calls[ count( $calls ) - 2 ], "/$entity/$b" ), "$entity direct evidence and deduplication" );

	$expanded = $active;
	$expanded['meta']['href'] .= '?expand=attributes';
	$queue = [ [ 200, $expanded ] ];
	$check( [ $a ] === absent_in_moysklad( $entity, [ $a ] )['present'], "$entity direct evidence ignores row query" );

	$hook = 'product' === $entity ? 'wooms_url_get_products_filters' : 'wooms_url_get_variants_filter';
	$filter = static function ( $filters ) { $filters[] = 'store_id=example'; return $filters; };
	add_filter( $hook, $filter );
	$queue = [ [ 200, $active ], [ 200, $empty ] ];
	$result = absent_in_moysklad( $entity, [ $a ] );
	parse_str( wp_parse_url( end( $calls ), PHP_URL_QUERY ), $params );
	$check( [ $a => 'filtered_out' ] === ( $result['absent'] ?? null )
		&& "archived=false;store.id=example;id=$a" === $params['filter'], "$entity exact filtered exclusion" );
	$queue = [ [ 200, $active ], [ 200, [ 'meta' => [ 'size' => 1 ] + $empty['meta'], 'rows' => [ $active ] ] ] ];
	$check( [ $a ] === absent_in_moysklad( $entity, [ $a ] )['present'], "$entity filtered presence" );
	if ( 'product' === $entity ) {
		foreach ( [
			'missing size' => [ 'rows' => [] ],
			'object rows' => [ 'rows' => (object) [] ] + $empty,
			'false rows' => [ 'rows' => false ] + $empty,
			'string size' => [ 'meta' => [ 'size' => '0' ] + $empty['meta'] ] + $empty,
			'truncated' => [ 'meta' => [ 'size' => 1 ] + $empty['meta'] ] + $empty,
			'short list metadata' => [ 'meta' => [ 'size' => 0 ], 'rows' => [] ],
			'previous page' => [ 'meta' => [ 'previousHref' => 'page' ] + $empty['meta'] ] + $empty,
			'next page' => [ 'meta' => [ 'nextHref' => null ] + $empty['meta'] ] + $empty,
			'wrong list type' => [ 'meta' => [ 'type' => 'variant' ] + $empty['meta'] ] + $empty,
			'wrong list href' => [ 'meta' => [ 'href' => WooMS\get_api_url( 'entity/variant/' ) ] + $empty['meta'] ] + $empty,
			'unexpected search' => [ 'meta' => [ 'href' => "$url/?search=absent" ] + $empty['meta'] ] + $empty,
			'contradictory echoed filter' => [ 'meta' => [ 'href' => "$url/?filter=id=$b" ] + $empty['meta'] ] + $empty,
			'string offset' => [ 'meta' => [ 'offset' => '0' ] + $empty['meta'] ] + $empty,
			'wrong row' => [ 'meta' => [ 'size' => 1 ] + $empty['meta'], 'rows' => [ [ 'id' => $b ] + $active ] ],
		] as $case => $body ) {
			$queue = [ [ 200, $active ], [ 200, $body ] ];
			$check( is_wp_error( absent_in_moysklad( $entity, [ $a ] ) ), $case );
		}
		$queue = [ [ 200, $active ], $missing ];
		$check( is_wp_error( absent_in_moysklad( $entity, [ $a ] ) ), '404 on list is not proof' );
	}
	remove_filter( $hook, $filter );
}
$redirect = wooms_fixture_not_found( 'product', $a );
$redirect[2]['location'] = "$url/$b";
$truncated = wooms_fixture_not_found( 'product', $a );
unset( $truncated[1]['errors'][0]['error'] );
foreach ( [
	'transport' => [ 0, null ],
	'bare 404' => [ 404, [] ],
	'wrong provider code' => wooms_fixture_not_found( 'product', $a, [ 'code' => 1020 ] ),
	'access denial with 1021' => wooms_fixture_not_found( 'product', $a, [ 'error' => 'Доступ запрещён: неверная аутентификация' ] ),
	'foreign type with curly quotes' => wooms_fixture_not_found( 'product', $a, [
		'error' => "Объект с типом ‘variant’ и идентификатором ‘{$a}’ не найден",
	] ),
	'code without message' => $truncated,
	'redirect on 404' => $redirect,
	'wrong error metadata' => wooms_fixture_not_found( 'product', $a, [ 'meta' => wooms_fixture_meta( 'variant', $a ) ] ),
	'wrong error metadata href' => wooms_fixture_not_found( 'product', $a, [ 'meta' => wooms_fixture_meta( 'product', $b ) ] ),
	'wrong entity in error text' => wooms_fixture_not_found( 'variant', $a ),
	'wrong id in error text' => wooms_fixture_not_found( 'product', $b ),
	'forbidden' => [ 403, [] ], 'server error' => [ 500, [] ], 'missing archived' => [ 200, [ 'id' => $a, 'meta' => [ 'type' => 'product' ] ] ],
	'wrong id' => [ 200, [ 'id' => $c ] + $active ],
	'wrong card href' => [ 200, [ 'meta' => [ 'href' => "$url/$b", 'type' => 'product' ] ] + $active ], 'rate limit' => [ 429, [], [ 'retry-after' => '30' ] ],
] as $case => $bad ) {
	$queue = [ $missing, $bad ];
	$check( is_wp_error( absent_in_moysklad( 'product', [ $b, $a ] ) ), "$case discards earlier evidence" );
}
$queue = [ [ 429, [], [ 'x-lognex-retry-after' => '100' ] ], [ 200, $active ] ];
$check( [ $a ] === absent_in_moysklad( 'product', [ $a ] )['present'], '429 recovered through shared transport' );

$before = count( $calls );
$timed_out = WooMS\MoySkladApiRequest::request( "$url/$a", WooMS\MoySkladApiRequest::arguments( 'GET', null ), microtime( true ) );
$check( is_wp_error( $timed_out ) && 'wooms_presence_budget' === $timed_out->get_error_code()
	&& $before === count( $calls ), 'deadline prevents wire attempt' );

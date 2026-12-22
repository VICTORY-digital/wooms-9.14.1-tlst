<?php
/** Shared guards, AS runner and notification capture for the disposable catalog tests. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
require_once __DIR__ . '/data/catalog-r11.php';

$hook = WooMS\ProductVariable::$walker_hook_name;
$hider = 'wooms_cron_variations_hiding';
$pause = 'wooms_variations_hiding_pause';
if ( 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() ) {
	throw new RuntimeException( 'Requires local WP.' );
}
if ( empty( $worker ) && ( get_posts( [ 'post_type' => [ 'product', 'product_variation' ], 'post_status' => 'any', 'numberposts' => 1 ] )
	|| as_has_scheduled_action( $hook ) || as_has_scheduled_action( $hider ) || as_has_scheduled_action( WooMS\Products\HOOK_NAME ) ) ) {
	throw new RuntimeException( 'Requires idle, empty local WP.' );
}

if ( ! empty( $alerts ) ) {
	define( 'TLST_CRITICAL_ALERT_RETRY_DELAYS', [] );
	function tlst_queue_alert( $source, $code, $id, $text ) {
		$GLOBALS['deliveries'][] = [ $source, $code, $id ];
		return true;
	}
	require $alerts;
}

$failures = 0;
$check = static function ( $ok, $case ) use ( &$failures ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $case . "\n";
	$failures += (int) ! $ok;
};
$issues = $deliveries = $calls = [];
add_action( 'wooms_integration_issue', static function ( $issue ) use ( &$issues ) {
	$issues[] = $issue;
} );
$reset = static function () use ( &$issues, &$deliveries, &$calls, $pause ) {
	delete_transient( $pause );
	$issues = $deliveries = $calls = [];
};
$signal = static function ( $code = null ) use ( &$issues, &$deliveries ) {
	return 1 === count( $issues ) && ( ! $code || $issues[0]['code'] === $code )
		&& ( ! function_exists( 'tlst_queue_alert' ) || [ [ 'wooms', $issues[0]['code'], $issues[0]['event_id'] ] ] === $deliveries );
};
$pending = static fn( $name ) => as_get_scheduled_actions( [ 'hook' => $name, 'status' => 'pending', 'per_page' => -1 ], 'ids' );
$execute = static function ( $id ) {
	if ( ! $id ) {
		return 'missing';
	}
	ActionScheduler_QueueRunner::instance()->process_action( $id, 'evidence-test' );
	return ActionScheduler::store()->get_status( $id );
};

$variant_row = static fn( $uuid, $parent ) => [
	'id' => $uuid, 'name' => 'Test', 'archived' => false, 'meta' => wooms_fixture_meta( 'variant', $uuid ),
	'product' => [ 'meta' => wooms_fixture_meta( 'product', $parent ) ], 'characteristics' => [],
	'salePrices' => [ [ 'value' => 9900, 'priceType' => [ 'name' => 'test' ] ] ],
];

$new_variant = static function ( $parent, $uuid, $marker = null ) {
	$v = new WC_Product_Variation();
	$v->set_props( [ 'parent_id' => $parent, 'regular_price' => '10', 'manage_stock' => true, 'stock_quantity' => 7 ] );
	$v->update_meta_data( 'wooms_id', $uuid );
	if ( $marker !== null ) $v->update_meta_data( 'wooms_session_id', $marker );
	return $v;
};

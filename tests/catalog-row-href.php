<?php
/** Disposable local WC installation only. */
use WooMS\CatalogPages;
use WooMS\Helper;

require __DIR__ . '/catalog-stand.php';

$parent = wp_generate_uuid4();
$id = wp_generate_uuid4();
$url = WooMS\get_api_url( 'entity/product/' . $parent );
$row = [
	'id' => $parent, 'variantsCount' => 1,
	'meta' => [ 'type' => 'product', 'href' => $url . '?expand=attributes' ],
];
$variant = $variant_row( $id, $parent );
$variant['meta']['href'] .= '?expand=product';
$variant['product']['meta']['href'] = $url . '?expand=attributes';
$validate = static function ( $row, $entity = 'product' ) {
	try {
		CatalogPages::validate_row( $entity, $row );
		return true;
	} catch ( RuntimeException $error ) {
		return $error->getMessage();
	}
};
$check( true === $validate( $row ), 'expanded product' );
$check( true === $validate( $variant, 'variant' ), 'expanded variant and parent' );
$check( $parent === Helper::product_uuid( $variant['product']['meta']['href'] ), 'parent link for batch and single lookup' );
$relative = $row;
$relative['meta']['href'] = "entity/product/$parent";
$check( true === $validate( $relative ), 'relative product resolves against trusted API origin' );
$relative['meta']['href'] .= '?expand=attributes';
$check( true === $validate( $relative ), 'relative product with query' );
$relative['meta']['href'] .= '#fragment';
$check( 'wooms_row_identity_invalid' === $validate( $relative ), 'relative fragment rejected' );
$variant['meta']['href'] = "$url/$id?expand=product";
$check( true === $validate( $variant, 'variant' ), 'nested variant' );
$variant['product']['meta']['href'] = "https://example.invalid/entity/product/$parent?expand=attributes";
$check( 'wooms_row_parent_invalid' === $validate( $variant, 'variant' ), 'foreign parent' );
foreach ( [
	'foreign origin' => str_replace( 'api.moysklad.ru', 'example.invalid', $url ),
	'wrong type' => str_replace( '/product/', '/variant/', $url ),
	'wrong UUID' => str_replace( $parent, $id, $url ),
	'fragment' => $url . '#broken',
] as $label => $bad ) {
	$row['meta']['href'] = $bad . '?expand=attributes';
	$check( 'wooms_row_identity_invalid' === $validate( $row ), $label );
}
$query = [ 'limit' => 1, 'offset' => 0 ];
$page_url = add_query_arg( $query, WooMS\get_api_url( 'entity/product?expand=attributes&filter=archived=false' ) );
$sample = [ 'id' => $parent, 'variantsCount' => 1, 'meta' => wooms_fixture_meta( 'product', $parent ) ];
$bad_page = wooms_fixture_page( $page_url, [ $sample, $sample ] );
$bad_page['meta']['href'] = add_query_arg( 'filter', 'archived=true', $bad_page['meta']['href'] );
try {
	CatalogPages::accept( 'product', wp_generate_uuid4(), $query, $bad_page, $failure, $page_url );
	$check( false, 'changed current page filter accepted' );
} catch ( RuntimeException $error ) {
	$check( 'wooms_page_resource_mismatch' === $error->getMessage(), 'page query is still checked' );
}
$rows = [ $row ];
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $rows ) {
	$entity = basename( wp_parse_url( $url, PHP_URL_PATH ) );
	if ( 'productfolder' === $entity ) {
		$id = wp_generate_uuid4();
		$rows = [ [
			'id' => $id, 'name' => 'Folder', 'archived' => false, 'updated' => '2026-01-01',
			'meta' => [ 'type' => $entity, 'href' => WooMS\get_api_url( "entity/$entity/$id" ) ],
		] ];
	} elseif ( 'product' !== $entity ) {
		$rows = [];
	}
	return [
		'headers' => [], 'response' => [ 'code' => 200 ],
		'body' => wp_json_encode( [ 'meta' => [ 'size' => count( $rows ) ], 'rows' => $rows ] ),
	];
}, PHP_INT_MAX, 3 );
$wpdb->query( 'START TRANSACTION' );
try {
	$action = as_schedule_single_action( time(), WooMS\Products\HOOK_NAME, [], 'WooMS' );
	$check( 'failed' === $execute( $action ) && $signal( 'api_catalog_failed' )
		&& 'wooms_row_identity_invalid' === ( $issues[0]['context']['reason'] ?? '' ), 'AS reports specific row rejection once' );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
exit( $failures ? 1 : 0 );

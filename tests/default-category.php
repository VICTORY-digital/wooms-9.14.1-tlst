<?php
/** wp eval 'require ".../tests/default-category.php";' на чистом локальном WooCommerce. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() ) {
	throw new RuntimeException( 'Requires isolated local WordPress.' );
}
$default = (int) get_option( 'default_product_cat' );
$terms   = get_categories( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
if ( 1 !== count( $terms ) || $default !== (int) $terms[0]->term_taxonomy_id || $terms[0]->count ) {
	throw new RuntimeException( 'Requires only an empty default category.' );
}
require_once dirname( __DIR__ ) . '/includes/ProductsCategories.php';
global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	$old = wp_insert_term( 'Old folder', 'product_cat' );
	$row = [ 'id' => 'test-folder', 'name' => 'New folder', 'updated' => '2026-12-25', 'archived' => false,
		'meta' => [ 'href' => 'https://api.moysklad.ru/api/remap/1.2/entity/productfolder/test-folder' ],
	];
	for ( $i = 0; $i < 2; ++$i ) {
		$ids = WooMS\ProductsCategories::product_categories_update( [ 'rows' => [ $row ] ] );
		$source = WooMS\ProductsCategories::check_term_by_ms_uuid( $row['id'] );
		if ( ! get_term_by( 'term_taxonomy_id', $default, 'product_cat' ) || term_exists( $old['term_id'], 'product_cat' )
			|| ! $source || ! in_array( (int) $source, array_map( 'intval', $ids ), true ) || ! term_exists( (int) $source, 'product_cat' ) ) {
			throw new RuntimeException( 'Import must preserve the default and current folder, removing the stale one.' );
		}
		if ( has_filter( 'wooms_productfolder', 'buildTlstGenderCategoryRows' ) ) {
			foreach ( [ 'male', 'female' ] as $gender ) {
				$branch = WooMS\ProductsCategories::check_term_by_ms_uuid( "tlst-gender-$gender-test-folder" );
				if ( ! $branch || ! term_exists( (int) $branch, 'product_cat' ) ) {
					throw new RuntimeException( 'Missing gender folder.' );
				}
			}
		}
	}
	echo "PASS: default category survived two imports\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}

<?php
/** Remap 1.2 catalog shapes observed 22 Dec. All identifiers and field values are generated locally. */
defined( 'ABSPATH' ) || exit;

function wooms_fixture_meta( $type, $id, $expand = false ) {
	return [
		'type' => $type,
		'href' => WooMS\get_api_url( "entity/$type/$id" ) . ( $expand ? '?expand=attributes' : '' ),
	];
}

/** Generate normal pages only. Keep deliberately inconsistent responses explicit in their tests. */
function wooms_fixture_page( $url, $items ) {
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$type = basename( wp_parse_url( $url, PHP_URL_PATH ) );
	$size = count( $items );
	$limit = (int) ( $query['limit'] ?? 1000 );
	$offset = (int) ( $query['offset'] ?? 0 );
	$rows = array_slice( $items, $offset, $limit );
	$meta = compact( 'type', 'size', 'limit', 'offset' ) + [ 'href' => $url ];
	if ( $offset + $limit < $size ) {
		$meta['nextHref'] = add_query_arg( 'offset', $offset + $limit, $url );
	}
	if ( $offset ) {
		$previous_limit = $offset < $limit ? $limit - $offset : $limit;
		$meta['previousHref'] = add_query_arg( [ 'offset' => max( 0, $offset - $limit ), 'limit' => $previous_limit ], $url );
	}
	// The collection echoes expand on product rows only. Nested folder and parent links stay plain.
	if ( 'product' === $type && 'attributes' === ( $query['expand'] ?? null ) ) {
		foreach ( $rows as &$row ) {
			$row['meta']['href'] = add_query_arg( 'expand', 'attributes', $row['meta']['href'] );
			$row += [ 'attributes' => [] ];
		}
		unset( $row );
	}
	return compact( 'meta', 'rows' );
}

/** Remap 1.2 direct GET for a missing product or variant. Only the entity and ID vary. */
function wooms_fixture_not_found( $entity, $id, array $overrides = [] ) {
	$error = $overrides + [
		'error' => "Объект с типом '$entity' и идентификатором '$id' не найден",
		'code' => 1021,
		'moreInfo' => 'https://dev.moysklad.ru/doc/api/remap/1.2/#/errors#error_1021',
	];
	return [ 404, [ 'errors' => [ $error ] ], [ 'content-type' => 'application/json;charset=UTF-8' ] ];
}

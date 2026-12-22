<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

/** Use exactly the importers' URL hooks, including their order relative to the filter hooks. */
function catalog_url( string $entity, array $query ) {
	$url = add_query_arg( $query, 'entity/' . $entity );
	if ( 'variant' === $entity ) {
		$filters = apply_filters( 'wooms_url_get_variants_filter', [ 'archived=false' ] );
		return apply_filters( 'wooms_url_get_variants', add_query_arg( 'filter', implode( ';', $filters ), $url ) );
	}

	if ( ProductAttributes::is_enabled() ) {
		$url = add_query_arg( 'expand', 'attributes', $url );
	}
	$url = apply_filters( 'wooms_url_get_products', $url );
	$filters = apply_filters( 'wooms_url_get_products_filters', [ 'archived=false' ] );
	return $filters ? add_query_arg( 'filter', implode( ';', $filters ), $url ) : $url;
}

/**
 * Verify each API ID independently. Callers own the incident and must discard the entire batch on error.
 *
 * @return array{absent: array<string,string>, present: string[]}|\WP_Error
 */
function absent_in_moysklad( string $entity, array $uuids ) {
	$result = [ 'absent' => [], 'present' => [] ];
	if ( ! in_array( $entity, [ 'product', 'variant' ], true ) ) {
		return new \WP_Error( 'wooms_invalid_entity', 'Неизвестный тип позиции МойСклад.' );
	}
	foreach ( $uuids as $uuid ) {
		if ( ! is_string( $uuid ) || ! wp_is_uuid( $uuid ) ) {
			return new \WP_Error( 'wooms_invalid_uuid', 'Некорректный идентификатор МойСклад.' );
		}
	}

	$deadline = microtime( true ) + 18;
	try {
		foreach ( array_unique( $uuids ) as $uuid ) {
			$reason = CatalogPresence::check( $entity, $uuid, $deadline );
			if ( is_wp_error( $reason ) ) {
				return $reason;
			}
			if ( null === $reason ) {
				$result['present'][] = $uuid;
			} else {
				$result['absent'][ $uuid ] = $reason;
			}
		}
	} catch ( \Throwable $error ) {
		return new \WP_Error( 'wooms_presence_exception', 'Ошибка проверки позиции в МойСклад.' );
	}
	return $result;
}

final class CatalogPresence {
	public static function check( $entity, $uuid, $deadline ) {
		$id = strtolower( $uuid );
		$path = 'entity/' . $entity;
		$item = self::get( get_api_url( "$path/$id" ), $entity, $id, $deadline );
		if ( is_wp_error( $item ) || 'not_found' === $item ) {
			return $item;
		}
		if ( property_exists( $item, 'rows' ) || ( $item->id ?? null ) !== $id || ! self::matches_meta( $item->meta ?? null, $entity, $id ) || ! is_bool( $item->archived ?? null ) ) {
			return self::invalid();
		}
		if ( $item->archived ) {
			return 'archived';
		}

		$limit = 'variant' === $entity ? (int) apply_filters( 'wooms_variant_iteration_size', 30 ) : (int) get_option( 'wooms_batch_size', 20 );
		$source = request_url( catalog_url( $entity, [ 'offset' => 0, 'limit' => $limit ] ) );
		$url = request_url( catalog_url( $entity, [ 'offset' => 0, 'limit' => 1 ] ) );
		if ( ! $source || ! $url || wp_parse_url( $url, PHP_URL_PATH ) !== MoySkladApiUrl::API_PATH . $path
			|| CatalogPages::predicate( $source ) !== CatalogPages::predicate( $url ) ) {
			return self::invalid();
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$filter = $query['filter'] ?? '';
		if ( ! is_string( $filter ) || '0' !== ( $query['offset'] ?? null ) || '1' !== ( $query['limit'] ?? null )
			|| preg_match( '/(?:^|;)\s*id\s*=/i', $filter ) ) {
			// A second id= would mean OR, not a narrower lookup.
			return self::invalid();
		}
		$extra = array_diff_key( $query, array_flip( [ 'limit', 'offset', 'expand', 'filter' ] ) );
		if ( ! $extra && in_array( $filter, [ '', 'archived=false' ], true ) ) {
			return null; // Direct GET already proved the only predicate.
		}

		$filter = ( '' === $filter ? '' : $filter . ';' ) . 'id=' . $id;
		$list = self::get( add_query_arg( 'filter', rawurlencode( $filter ), $url ), $entity, null, $deadline );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$meta = $list->meta ?? null;
		if ( property_exists( $list, 'id' ) || ! self::matches_meta( $meta, $entity ) || ! is_array( $list->rows ?? null )
			|| ( $meta->size ?? null ) !== count( $list->rows )
			|| ( $meta->offset ?? null ) !== 0 || ( $meta->limit ?? null ) !== 1
			|| property_exists( $meta, 'nextHref' ) || property_exists( $meta, 'previousHref' ) ) {
			return self::invalid();
		}
		parse_str( (string) wp_parse_url( $meta->href, PHP_URL_QUERY ), $echoed );
		$query['filter'] = $filter;
		foreach ( $echoed as $field => $value ) {
			if ( ! is_string( $value ) || ( $query[ $field ] ?? null ) !== $value ) {
				return self::invalid();
			}
		}
		if ( ! $list->rows ) {
			return 'filtered_out';
		}
		$row = $list->rows[0];
		if ( 1 !== count( $list->rows ) || ( $row->id ?? null ) !== $id || ! self::matches_meta( $row->meta ?? null, $entity, $id ) || false !== ( $row->archived ?? null ) ) {
			return self::invalid();
		}
		return null;
	}

	private static function invalid() {
		return new \WP_Error( 'wooms_presence_invalid', 'МойСклад вернул неполный или противоречивый ответ.' );
	}

	private static function matches_meta( $meta, $entity, $id = null ) {
		if ( ( $meta->type ?? null ) !== $entity || ! is_string( $meta->href ?? null )
			|| 'https' !== wp_parse_url( $meta->href, PHP_URL_SCHEME ) ) {
			return false;
		}
		$href = MoySkladApiUrl::normalize( $meta->href );
		if ( ! $href ) {
			return false;
		}
		$path = rtrim( substr( wp_parse_url( $href, PHP_URL_PATH ), strlen( MoySkladApiUrl::API_PATH ) ), '/' );
		if ( $path === 'entity/' . $entity . ( null === $id ? '' : '/' . $id ) ) {
			return true;
		}
		// The API also documents this href for variations in collection rows.
		return null !== $id && 'variant' === $entity
			&& preg_match( '~^entity/product/([^/]+)/' . $id . '$~D', $path, $parts ) && wp_is_uuid( $parts[1] );
	}

	private static function get( $url, $entity, $id, $deadline ) {
		$response = MoySkladApiRequest::request( $url, MoySkladApiRequest::arguments( 'GET', null ), $deadline );
		if ( is_wp_error( $response ) ) {
			return 'wooms_presence_budget' === $response->get_error_code() ? $response
				: new \WP_Error( 'wooms_presence_transport', 'Не удалось связаться с МойСклад.' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( null !== $id && 404 === $status && is_array( $data->errors ?? null ) && 1 === count( $data->errors ) ) {
			$error = $data->errors[0];
			if ( 1021 === ( $error->code ?? null ) && ( $error->error ?? null ) === "Объект с типом '$entity' и идентификатором '$id' не найден"
				&& ! property_exists( $data, 'id' ) && ! property_exists( $data, 'rows' ) && ! property_exists( $data, 'archived' )
				&& ( ! property_exists( $data, 'type' ) || $data->type === $entity )
				&& ( ! property_exists( $error, 'id' ) || $error->id === $id )
				&& ( ! property_exists( $error, 'type' ) || $error->type === $entity )
				&& ( ! property_exists( $data, 'meta' ) || self::matches_meta( $data->meta, $entity, $id ) )
				&& ( ! property_exists( $error, 'meta' ) || self::matches_meta( $error->meta, $entity, $id ) )
				&& ! wp_remote_retrieve_header( $response, 'location' ) ) {
				return 'not_found';
			}
			return self::invalid();
		}
		if ( 200 !== $status || ! is_object( $data ) || property_exists( $data, 'errors' ) ) {
			return new \WP_Error( 'wooms_presence_http', 'Ошибка ответа МойСклад при проверке позиции.', [ 'http_status' => $status ] );
		}
		return $data;
	}
}

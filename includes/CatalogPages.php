<?php

namespace WooMS;

defined( 'ABSPATH' ) || exit;

/** Keep each run's UUID journal outside AS arguments. */
final class CatalogPages {
	public static function predicate( $url ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		unset( $query['offset'], $query['limit'] );
		ksort( $query );
		return [ rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ), $query ];
	}

	public static function accept( string $entity, string $run, array $query, $data, &$failure = [], $url = null, $retry = false, $scope = null, &$summary = [] ) {
		$rows = $data['rows'] ?? null;
		$meta = $data['meta'] ?? [];
		$size = $meta['size'] ?? null;
		$offset = $query['offset'] ?? null;
		$limit = $query['limit'] ?? null;
		if ( ! empty( $data['errors'] ) || ! is_array( $rows ) || ! is_array( $meta ) || ! is_int( $size ) || $size < 0
			|| ! is_int( $offset ) || $offset < 0 || ! is_int( $limit ) || $limit < 1
			|| ( array_key_exists( 'offset', $meta ) && $meta['offset'] !== $offset )
			|| ( array_key_exists( 'limit', $meta ) && $meta['limit'] !== $limit )
			|| count( $rows ) > $limit || ( $rows && $offset + count( $rows ) > $size )
			|| ( ! $rows && $offset < $size ) ) {
			throw new \RuntimeException( 'wooms_page_invalid' );
		}

		$path = MoySkladApiUrl::API_PATH . 'entity/' . $entity;
		$predicate = self::predicate( request_url( $url ) );
		$filter = $predicate[1]['filter'] ?? '';
		if ( $predicate[0] !== $path || ! is_string( $filter ) ) {
			throw new \RuntimeException( 'wooms_page_filter_invalid' );
		}
		// The walkers advance by the number of rows received and never follow adjacent links.
		if ( ( array_key_exists( 'type', $meta ) && $entity !== $meta['type'] )
			|| ( array_key_exists( 'href', $meta ) && ! self::matches_page( $meta['href'], $predicate, $offset, $limit ) ) ) {
			throw new \RuntimeException( 'wooms_page_resource_mismatch' );
		}
		$active = in_array( 'archived=false', array_map( 'trim', explode( ';', $filter ) ), true );
		$zero = $page_ids = [];
		foreach ( $rows as $index => $item ) {
			if ( $active && is_array( $item ) && true === ( $item['archived'] ?? false ) ) {
				throw new \RuntimeException( 'wooms_archive_contradiction' );
			}
			$zero[ $index ] = self::validate_row( $entity, $item, 'single' === $scope ? $run : null );
		}

		// Interrupted runs expire by TTL.
		$key = self::key( $scope ?? $entity, $run );
		$state = ( $offset || $retry ) ? get_transient( $key ) : false;
		$signature = hash( 'sha256', serialize( array_column( $rows, 'id' ) ) );
		if ( ! $offset && ! $state ) {
			$state = [ 'predicate' => $predicate, 'size' => $size, 'offset' => 0, 'seen' => [] ];
		}
		// Replay only the interrupted page, preserving all earlier UUIDs.
		if ( $retry && ( $state['page_offset'] ?? null ) === $offset ) {
			if ( $state['signature'] !== $signature && ( $scope || $state['size'] === $size ) ) {
				throw new \RuntimeException( 'wooms_page_changed' );
			}
			$state['seen'] = array_slice( $state['seen'], 0, $state['prior_count'], true );
			$state['offset'] = $offset;
		}
		if ( ( $state['predicate'] ?? null ) !== $predicate || $offset !== ( $state['offset'] ?? null )
			|| ( $scope && $state['size'] !== $size ) ) {
			throw new \RuntimeException( 'wooms_page_gap' );
		}
		if ( $state['size'] !== $size ) {
			$state['changed'] = true;
			$state['size'] = $size;
		}
		if ( ! $rows ) {
			$summary = [ 'changed' => ! empty( $state['changed'] ), 'zero_prices' => array_keys( $state['seen'], false, true ) ];
			return [];
		}
		// Physical offsets advance even over a duplicate. Never import that UUID twice.
		$state['page_offset'] = $offset;
		$state['prior_count'] = count( $state['seen'] );
		$state['signature'] = $signature;
		$state['offset'] += count( $rows );
		foreach ( $rows as $index => $row ) {
			$id = strtolower( $row['id'] );
			if ( isset( $state['seen'][ $id ] ) ) {
				// Insertion before the cursor can shift a previously imported ID onto this page.
				if ( ! empty( $state['changed'] ) && ! isset( $page_ids[ $id ] ) ) {
					$summary['shifted'] = ( $summary['shifted'] ?? 0 ) + 1;
					$page_ids[ $id ] = true;
					unset( $rows[ $index ] );
					continue;
				}
				if ( 'product' === $entity ) {
					throw new \RuntimeException( 'wooms_page_id_repeated' );
				}
				$failure = $failure ?: [ 'reason' => 'wooms_page_id_repeated', 'row_uuid' => $id, 'row_index' => $offset + $index ];
				unset( $rows[ $index ] );
				continue;
			}
			$page_ids[ $id ] = true;
			// Keep the price status beside the UUID, including across page retries.
			$state['seen'][ $id ] = ! $zero[ $index ];
		}
		if ( ! set_transient( $key, $state, DAY_IN_SECONDS ) && get_transient( $key ) !== $state ) {
			throw new \RuntimeException( 'wooms_page_storage_failed' );
		}
		return $rows;
	}

	// Expand parameters describe the representation, not the resource. Page queries are checked separately.
	private static function row_path( $href ) {
		$url = MoySkladApiUrl::normalize( $href );
		return $url && null === wp_parse_url( $url, PHP_URL_FRAGMENT ) ? rtrim( wp_parse_url( $url, PHP_URL_PATH ), '/' ) : false;
	}

	public static function validate_row( string $entity, $row, $expected_parent = null ) {
		$id = $row['id'] ?? null;
		if ( ! is_string( $id ) || ! wp_is_uuid( $id ) || $entity !== ( $row['meta']['type'] ?? null ) ) {
			throw new \RuntimeException( 'wooms_row_identity_invalid' );
		}
		$href = self::row_path( $row['meta']['href'] ?? null );
		$base = MoySkladApiUrl::API_PATH . 'entity/';
		$match = $href && strcasecmp( $href, $base . $entity . '/' . $id ) === 0;
		if ( 'variant' === $entity ) {
			$parent = $row['product']['meta']['href'] ?? '';
			$parent_id = is_string( $parent ) ? rtrim( Helper::product_uuid( $parent ), '/' ) : '';
			$parent_href = self::row_path( $parent );
			if ( ! wp_is_uuid( $parent_id ) || ( $expected_parent && $expected_parent !== $parent_id )
				|| ( $parent !== $parent_id
				&& ( ! $parent_href || strcasecmp( $parent_href, $base . 'product/' . $parent_id ) !== 0 ) ) ) {
				throw new \RuntimeException( 'wooms_row_parent_invalid' );
			}
			$match = $match || ( $href && strcasecmp( $href, $base . 'product/' . $parent_id . '/' . $id ) === 0 );
		}
		if ( ! $match ) {
			throw new \RuntimeException( 'wooms_row_identity_invalid' );
		}
		if ( array_key_exists( 'archived', $row ) && ! is_bool( $row['archived'] ) ) {
			throw new \RuntimeException( 'wooms_archive_contradiction' );
		}
		if ( 'product' === $entity && true !== ( $row['archived'] ?? false ) && ( ! is_int( $row['variantsCount'] ?? null ) || $row['variantsCount'] < 0 ) ) {
			throw new \RuntimeException( 'wooms_variants_count_invalid' );
		}
		$regular = ProductsPrices\selected_price( $row, (string) get_option( 'wooms_price_id' ) );
		$sale = (string) get_option( 'wooms_price_sale_name' );
		if ( $sale !== '' ) {
			ProductsPrices\selected_price( $row, $sale );
		}
		return $regular !== null && (float) $regular['value'] === 0.0;
	}

	public static function product_zero_prices( $session ) {
		$state = get_transient( self::key( 'product', $session ) );
		return array_keys( $state['seen'] ?? [], false, true );
	}

	private static function key( $entity, $run ) {
		return 'wooms_catalog_pages_' . $entity . '_' . $run;
	}

	public static function finish( $entity, $run ) {
		delete_transient( self::key( $entity, $run ) );
	}

	private static function matches_page( $href, $predicate, $offset, $limit ) {
		if ( ! is_string( $href ) ) {
			return false;
		}
		// Check the source query before normalization or parse_str can drop duplicates.
		$seen = [];
		$separators = preg_quote( ini_get( 'arg_separator.input' ) ?: '&', '~' );
		foreach ( preg_split( '~[' . $separators . ']+~', (string) wp_parse_url( $href, PHP_URL_QUERY ) ) as $param ) {
			$name = ltrim( urldecode( explode( '=', $param, 2 )[0] ) );
			$key = explode( '[', $name, 2 )[0];
			if ( in_array( $key, [ 'offset', 'limit', 'archived', 'filter' ], true ) ) {
				if ( isset( $seen[ $key ] ) || $key !== $name ) {
					return false;
				}
				$seen[ $key ] = true;
			}
		}
		$url = request_url( $href );
		if ( ! $url || self::predicate( $url )[0] !== $predicate[0] ) {
			return false;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$expected = $predicate[1] + [ 'offset' => (string) $offset, 'limit' => (string) $limit ];
		if ( ! isset( $expected['archived'] ) && preg_match( '/(?:^|;)\s*archived=(true|false)(?:;|$)/', $expected['filter'] ?? '', $match ) ) {
			$expected['archived'] = $match[1];
		}

		foreach ( $query as $name => $value ) {
			if ( ! array_key_exists( $name, $expected ) || $expected[ $name ] !== $value ) {
				return false;
			}
		}
		return true;
	}
}

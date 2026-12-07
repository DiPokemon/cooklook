<?php
defined( 'ABSPATH' ) || exit;

/** Strip a possible broken URL suffix for comparison only. A number needs corroboration. */
function cooklook_search_stem( $query, $allow_numbers = false ) {
	$tail = $allow_numbers ? '%[0-9a-f]?|25[0-9a-f]|[0-9]' : '%[0-9a-f]?|25[a-f]';
	if ( preg_match( '/^(.{15,}\p{Cyrillic})\s+(?:' . $tail . ')$/iuD', $query, $match ) && false !== strpos( $match[1], ' ' ) ) {
		return $match[1];
	}
	return $query;
}

function cooklook_search_is_prefix( $short, $long ) {
	return mb_strlen( $short ) >= 8 && false !== strpos( $short, ' ' ) && 0 === strpos( $long, $short );
}

/** Work on one bounded page. Ambiguous prefixes remain separate choices. */
function cooklook_group_search_requests( $rows ) {
	$damaged = array();
	foreach ( $rows as $row ) {
		$stem = cooklook_search_stem( $row->query );
		if ( $stem !== $row->query ) {
			$damaged[] = mb_strtolower( $stem );
		}
	}
	$entries = array();
	foreach ( $rows as $row ) {
		$stem = cooklook_search_stem( $row->query, true );
		$key  = mb_strtolower( $stem );
		if ( $stem !== $row->query && cooklook_search_stem( $row->query ) === $row->query ) {
			// A bare digit is meaningful unless another row shows encoding damage on the same phrase.
			$stem = $row->query;
			foreach ( $damaged as $other ) {
				if ( cooklook_search_is_prefix( $key, $other ) || cooklook_search_is_prefix( $other, $key ) ) {
					$stem = cooklook_search_stem( $row->query, true );
					break;
				}
			}
		}
		$entries[] = array( 'request' => $row, 'suggestion' => $stem, 'key' => mb_strtolower( $stem ), 'variants' => array() );
	}
	usort( $entries, static function ( $a, $b ) {
		// Prefer a complete clean row when its text also occurs with a damaged suffix.
		return ( strlen( $b['key'] ) <=> strlen( $a['key'] ) )
			?: ( ( $a['suggestion'] !== $a['request']->query ) <=> ( $b['suggestion'] !== $b['request']->query ) )
			?: ( $b['request']->id <=> $a['request']->id );
	} );
	$groups = array();
	foreach ( $entries as $entry ) {
		$matches = array();
		foreach ( $groups as $index => $group ) {
			if ( cooklook_search_is_prefix( $entry['key'], $group['key'] ) ) {
				$matches[] = $index;
			}
		}
		if ( 1 === count( $matches ) ) {
			$groups[ $matches[0] ]['variants'][] = $entry['request'];
		} else {
			$groups[] = $entry;
		}
	}
	usort( $groups, static function ( $a, $b ) { return $b['request']->id <=> $a['request']->id; } );
	return $groups;
}

/** Resolve only damaged long phrases, in a single round trip with at most two titles per group. */
function cooklook_suggest_recipe_titles( $groups ) {
	global $wpdb;
	$lookups = array();
	foreach ( $groups as $index => $group ) {
		if ( $group['suggestion'] !== $group['request']->query ) {
			$lookups[] = $wpdb->prepare(
				"SELECT %d AS group_index, post_title FROM {$wpdb->posts}
				WHERE post_type = 'recipe' AND post_status = 'publish' AND post_password = ''
				AND post_title LIKE %s LIMIT 2", $index, $wpdb->esc_like( $group['suggestion'] ) . '%'
			);
		}
	}
	if ( ! $lookups ) {
		return $groups;
	}
	$sql = 1 === count( $lookups ) ? $lookups[0] : '(' . implode( ') UNION ALL (', $lookups ) . ')';
	$titles = array();
	foreach ( $wpdb->get_results( $sql ) as $match ) {
		$titles[ $match->group_index ][] = $match->post_title;
	}
	foreach ( $titles as $index => $matches ) {
		if ( 1 === count( $matches ) && '' !== cooklook_valid_search_term( $matches[0] ) ) {
			$groups[ $index ]['suggestion'] = $matches[0];
		}
	}
	return $groups;
}

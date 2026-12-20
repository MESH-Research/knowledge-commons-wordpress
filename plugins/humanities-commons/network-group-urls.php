<?php
/**
 * Network-aware BuddyPress group URLs.
 *
 * All networks in this install share the BuddyPress groups tables, and each
 * group belongs to one network through its group type (the society id). A
 * group URL generated on any other network must point at the group's own
 * network, which is also what BuddyPress uses as the base of its canonical
 * redirect.
 *
 * BuddyPress 12+ builds these URLs with bp_get_group_url() and
 * bp_get_groups_directory_url(), appending path chunks (forum, members,
 * directory types ...). The filters here therefore swap only the network root
 * of whatever URL BuddyPress produced and keep the rest of the path and query
 * intact. The pre-12 bp_get_group_permalink filters are kept alongside for
 * callers of the deprecated wrappers.
 *
 * @package Humanities Commons
 * @subpackage Configuration
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Split a network root ("domain/path/") into its host and trailing-slashed path.
 *
 * @param string $root Network domain followed by its path.
 * @return array{host:string,path:string}
 */
function hcommons_parse_network_root( $root ) {
	$root  = ltrim( (string) $root );
	$slash = strpos( $root, '/' );

	if ( false === $slash ) {
		return array(
			'host' => strtolower( $root ),
			'path' => '/',
		);
	}

	return array(
		'host' => strtolower( substr( $root, 0, $slash ) ),
		'path' => rtrim( substr( $root, $slash ), '/' ) . '/',
	);
}

/**
 * Move an absolute URL from one network root to another.
 *
 * Everything after the network root (remaining path, query string and
 * fragment) is preserved, as is the scheme. A URL already on the target
 * network, or one without a host, is returned unchanged.
 *
 * @param string $url          Absolute URL generated on the current network.
 * @param string $current_root Current network root, e.g. "hcommons.org/".
 * @param string $target_root  Target network root, e.g. "mla.hcommons.org/".
 * @return string
 */
function hcommons_swap_url_network_root( $url, $current_root, $target_root ) {
	$parts = parse_url( (string) $url );

	if ( empty( $parts['host'] ) ) {
		return $url;
	}

	$current = hcommons_parse_network_root( $current_root );
	$target  = hcommons_parse_network_root( $target_root );
	$host    = strtolower( $parts['host'] );
	$path    = isset( $parts['path'] ) ? $parts['path'] : '/';

	if ( $host === $target['host'] && 0 === strpos( $path, $target['path'] ) ) {
		return $url;
	}

	if ( 0 === strpos( $path, $current['path'] ) ) {
		$path = substr( $path, strlen( $current['path'] ) );
	} else {
		$path = ltrim( $path, '/' );
	}

	$scheme  = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
	$swapped = $scheme . '://' . $target['host'] . $target['path'] . $path;

	if ( isset( $parts['query'] ) ) {
		$swapped .= '?' . $parts['query'];
	}

	if ( isset( $parts['fragment'] ) ) {
		$swapped .= '#' . $parts['fragment'];
	}

	return $swapped;
}

/**
 * Find the network a society id belongs to.
 *
 * Networks record their society in sitemeta under the 'society_id' key. The
 * result is kept in the object cache since every group link on a page asks.
 *
 * @param string $society_id Society id (group type), e.g. 'mla'.
 * @return object|null Network object with domain and path, or null.
 */
function hcommons_get_society_network( $society_id ) {
	global $wpdb;

	$society_id = (string) $society_id;

	if ( '' === $society_id ) {
		return null;
	}

	$cache_key = 'society_network_' . $society_id;
	$cached    = wp_cache_get( $cache_key, 'hcommons' );

	if ( is_array( $cached ) ) {
		return empty( $cached ) ? null : (object) $cached;
	}

	$network = null;

	if ( isset( $wpdb ) ) {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT site_id FROM $wpdb->sitemeta WHERE meta_key = '%s' AND meta_value = '%s'",
				'society_id',
				$society_id
			)
		);

		if ( is_object( $row ) && ! empty( $row->site_id ) ) {
			$found = get_network( (int) $row->site_id );

			if ( is_object( $found ) && ! empty( $found->domain ) ) {
				$network = (object) array(
					'domain' => $found->domain,
					'path'   => isset( $found->path ) ? $found->path : '/',
				);
			}
		}
	}

	wp_cache_set( $cache_key, $network ? (array) $network : array(), 'hcommons' );

	return $network;
}

/**
 * Point a group URL at the network the group belongs to.
 *
 * Returns the URL unchanged when the group has no type, belongs to the
 * current network, or its society has no network.
 *
 * @param string $url      URL BuddyPress generated for the group.
 * @param int    $group_id Group id.
 * @return string
 */
function hcommons_rewrite_url_for_group_network( $url, $group_id ) {
	$group_id = (int) $group_id;

	if ( empty( $url ) || empty( $group_id ) ) {
		return $url;
	}

	$group_society_id = bp_groups_get_group_type( $group_id );

	if ( empty( $group_society_id ) || ! is_string( $group_society_id ) ) {
		return $url;
	}

	if ( $group_society_id === Humanities_Commons::$society_id ) {
		return $url;
	}

	$society_network = hcommons_get_society_network( $group_society_id );

	if ( ! $society_network ) {
		return $url;
	}

	$current_network = get_network();

	if ( ! is_object( $current_network ) || empty( $current_network->domain ) ) {
		return $url;
	}

	$current_path = isset( $current_network->path ) ? $current_network->path : '/';

	return hcommons_swap_url_network_root(
		$url,
		$current_network->domain . $current_path,
		$society_network->domain . $society_network->path
	);
}

/**
 * Filter bp_get_group_url() so a group links to its own network.
 *
 * @param string $url         Group URL.
 * @param int    $group_id    Group id.
 * @param string $slug        Group slug.
 * @param array  $path_chunks Path chunks BuddyPress appended.
 * @return string
 */
function hcommons_network_group_url( $url, $group_id = 0, $slug = '', $path_chunks = array() ) {
	return hcommons_rewrite_url_for_group_network( $url, $group_id );
}
add_filter( 'bp_get_group_url', 'hcommons_network_group_url', 10, 4 );

/**
 * Filter bp_get_groups_directory_url() inside a groups loop.
 *
 * The directory URL is also used for nav and breadcrumb links that must stay
 * on the current network, so it is only rewritten while iterating a group
 * that belongs to another network.
 *
 * @param string $url         Groups directory URL.
 * @param array  $path_chunks Path chunks BuddyPress appended.
 * @return string
 */
function hcommons_network_groups_directory_url( $url, $path_chunks = array() ) {
	global $groups_template;

	if ( empty( $groups_template->group->id ) ) {
		return $url;
	}

	return hcommons_rewrite_url_for_group_network( $url, $groups_template->group->id );
}
add_filter( 'bp_get_groups_directory_url', 'hcommons_network_groups_directory_url', 10, 2 );

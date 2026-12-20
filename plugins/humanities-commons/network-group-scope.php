<?php
/**
 * Network scoping for BuddyPress groups.
 *
 * In this multi-network install all networks share the BuddyPress groups
 * tables. A society network's groups queries and group counts must be
 * restricted to that network's group type, otherwise its directory tabs count
 * and list groups from every network in the install. The hub network (hc) is
 * the exception: it is the install-wide directory and lists groups from every
 * network, each linking to the group on its own network (see
 * network-group-urls.php).
 *
 * @package Humanities Commons
 * @subpackage Configuration
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Society id of the hub network, which lists groups from every network.
 */
if ( ! defined( 'HCOMMONS_HUB_SOCIETY_ID' ) ) {
	define( 'HCOMMONS_HUB_SOCIETY_ID', 'hc' );
}

/**
 * Whether a society id identifies the hub network.
 *
 * @param string $society_id Society id.
 * @return bool
 */
function hcommons_is_hub_society( $society_id ) {
	return HCOMMONS_HUB_SOCIETY_ID === $society_id;
}

/**
 * Apply the network policy to a bp_has_groups() argument set.
 *
 * Society networks are restricted to their own group type for every directory
 * scope, including 'personal' (My Groups). The hub network carries no type
 * restriction, so it lists groups from every network, except while its search
 * index is being built, when it must only index its own groups.
 *
 * @param array  $args           Parsed bp_has_groups() arguments.
 * @param string $society_id     Society id of the current network.
 * @param bool   $building_index True when the query feeds the network's own
 *                               search index rather than a directory listing.
 * @return array
 */
function hcommons_apply_network_group_scope( $args, $society_id, $building_index = false ) {
	if ( empty( $society_id ) ) {
		return $args;
	}

	if ( hcommons_is_hub_society( $society_id ) && ! $building_index ) {
		// The hub is the install-wide directory: no type clause at all, so
		// BP_Groups_Group::get() returns groups from every network.
		$args['group_type'] = '';
	} else {
		$args['group_type'] = $society_id;
	}

	// only show hc groups on /members/*/invite-anyone: society group
	// membership is managed externally, so invitations are hc-only
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
	if (
		! is_super_admin() &&
		( bp_is_user() && false !== strpos( $request_uri, 'invite-anyone' ) )
	) {
		$args['group_type'] = 'hc';
	}

	return $args;
}

/**
 * Filter the sitewide group count down to the current network's groups.
 *
 * On the hub the install-wide count BuddyPress already computed is the right
 * number, so it passes through unchanged.
 *
 * @param int $count Install-wide group count.
 * @return int
 */
function hcommons_network_total_group_count( $count ) {
	$society_id = Humanities_Commons::$society_id;

	if ( empty( $society_id ) || hcommons_is_hub_society( $society_id ) || ! class_exists( 'BP_Groups_Group' ) ) {
		return (int) $count;
	}

	static $cache = array();

	if ( ! isset( $cache[ $society_id ] ) ) {
		$groups = BP_Groups_Group::get(
			array(
				'group_type'        => $society_id,
				'show_hidden'       => false,
				'per_page'          => 1,
				'page'              => 1,
				'fields'            => 'ids',
				'update_meta_cache' => false,
			)
		);

		$cache[ $society_id ] = isset( $groups['total'] ) ? (int) $groups['total'] : (int) $count;
	}

	return $cache[ $society_id ];
}
add_filter( 'bp_get_total_group_count', 'hcommons_network_total_group_count' );

/**
 * Filter a user's group count down to their groups on the current network.
 *
 * On the hub the user's install-wide count passes through, matching the
 * install-wide My Groups list shown there.
 *
 * @param int $count   Install-wide group count for the user.
 * @param int $user_id User being counted. Defaults to displayed, then logged-in user.
 * @return int
 */
function hcommons_network_total_group_count_for_user( $count, $user_id = 0 ) {
	$society_id = Humanities_Commons::$society_id;

	if ( empty( $society_id ) || hcommons_is_hub_society( $society_id ) || ! class_exists( 'BP_Groups_Group' ) ) {
		return (int) $count;
	}

	if ( empty( $user_id ) ) {
		$user_id = bp_displayed_user_id() ? bp_displayed_user_id() : bp_loggedin_user_id();
	}

	if ( empty( $user_id ) ) {
		return (int) $count;
	}

	static $cache = array();

	$cache_key = $society_id . ':' . $user_id;

	if ( ! isset( $cache[ $cache_key ] ) ) {
		$show_hidden = ( (int) $user_id === (int) bp_loggedin_user_id() ) || bp_current_user_can( 'bp_moderate' );

		$groups = BP_Groups_Group::get(
			array(
				'user_id'           => $user_id,
				'group_type'        => $society_id,
				'show_hidden'       => $show_hidden,
				'per_page'          => 1,
				'page'              => 1,
				'fields'            => 'ids',
				'update_meta_cache' => false,
			)
		);

		$cache[ $cache_key ] = isset( $groups['total'] ) ? (int) $groups['total'] : (int) $count;
	}

	return $cache[ $cache_key ];
}
add_filter( 'bp_get_total_group_count_for_user', 'hcommons_network_total_group_count_for_user', 10, 2 );

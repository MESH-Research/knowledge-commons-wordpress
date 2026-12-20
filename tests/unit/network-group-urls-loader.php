<?php
/**
 * Loads the humanities-commons network group URL include with stubs for the
 * WordPress multi-network and BuddyPress functions it relies on.
 *
 * Per-test fixtures:
 *   $GLOBALS['_mock_group_types'][ $group_id ]        group type (society id)
 *   $GLOBALS['_mock_society_site_ids'][ $society_id ] network id in sitemeta
 *   $GLOBALS['_mock_networks'][ $network_id ]          object with domain/path
 *   $GLOBALS['_mock_current_network']                  object with domain/path
 *   $GLOBALS['groups_template']                        groups loop template
 */

if ( ! class_exists( 'Humanities_Commons' ) ) {
	class Humanities_Commons {
		public static $society_id;
	}
}

if ( ! function_exists( 'bp_groups_get_group_type' ) ) {
	function bp_groups_get_group_type( $group_id, $single = true ) {
		return $GLOBALS['_mock_group_types'][ $group_id ] ?? false;
	}
}

if ( ! function_exists( 'get_network' ) ) {
	function get_network( $network = null ) {
		if ( null === $network ) {
			return $GLOBALS['_mock_current_network'] ?? null;
		}
		return $GLOBALS['_mock_networks'][ (int) $network ] ?? null;
	}
}

if ( ! class_exists( 'HC_Test_Sitemeta_Wpdb' ) ) {
	/**
	 * Minimal stand-in for $wpdb: answers the society_id sitemeta lookup from
	 * $GLOBALS['_mock_society_site_ids'].
	 */
	class HC_Test_Sitemeta_Wpdb {
		public $sitemeta = 'wp_sitemeta';

		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( "'%s'", '%s', $query ), $args );
		}

		public function get_row( $query ) {
			if ( ! preg_match( '/meta_value = (\S+)/', $query, $m ) ) {
				return null;
			}
			$society_id = $m[1];
			if ( ! isset( $GLOBALS['_mock_society_site_ids'][ $society_id ] ) ) {
				return null;
			}
			return (object) array( 'site_id' => $GLOBALS['_mock_society_site_ids'][ $society_id ] );
		}
	}
}

if ( ! function_exists( '_test_apply_captured_filters_args' ) ) {
	/**
	 * Run every callback captured for a hook, passing extra filter arguments.
	 */
	function _test_apply_captured_filters_args( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['_captured_filters'][ $hook ] ?? array() as $callback ) {
			$value = call_user_func( $callback, $value, ...$args );
		}
		return $value;
	}
}

require_once dirname( __DIR__, 2 ) . '/plugins/humanities-commons/network-group-urls.php';

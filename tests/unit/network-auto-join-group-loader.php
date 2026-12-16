<?php
/**
 * Loads the real network auto-join group service and its WordPress wiring
 * for unit tests.
 */

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'get_network_option' ) ) {
	/**
	 * Like WordPress, a falsy network id means the current network.
	 */
	function get_network_option( $network_id, $option, $default_value = false ) {
		if ( ! $network_id ) {
			$network_id = (int) ( $GLOBALS['_mock_current_network_id'] ?? 1 );
		}
		return $GLOBALS['_mock_network_options'][ (int) $network_id ][ $option ] ?? $default_value;
	}
}

require_once dirname( __DIR__, 2 ) . '/plugins/humanities-commons/network-auto-join-group.php';
require_once dirname( __DIR__, 2 ) . '/plugins/humanities-commons/network-auto-join-group-wp.php';

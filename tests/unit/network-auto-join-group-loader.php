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

require_once dirname( __DIR__, 2 ) . '/plugins/humanities-commons/network-auto-join-group.php';
require_once dirname( __DIR__, 2 ) . '/plugins/humanities-commons/network-auto-join-group-wp.php';

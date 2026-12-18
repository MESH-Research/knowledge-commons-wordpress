<?php
/**
 * Loads the global network footer mu-plugin with the stubs it needs to render
 * outside WordPress.
 *
 * Every stub is guarded, because the whole unit suite shares one PHP process
 * and other loaders define some of the same symbols. The tests therefore only
 * rely on what all of those variants have in common: a settable
 * Humanities_Commons::$society_id and a current blog id that defaults to 1.
 */

// Root blog of every network. None of them is blog 1, so the default current
// blog is always an ordinary (non-root) site.
$hc_footer_root_blog_ids = [
	'HC_ROOT_BLOG_ID'         => '9001',
	'AJS_ROOT_BLOG_ID'        => '9002',
	'ARLISNA_ROOT_BLOG_ID'    => '9003',
	'ASEEES_ROOT_BLOG_ID'     => '9004',
	'CAA_ROOT_BLOG_ID'        => '9005',
	'MLA_ROOT_BLOG_ID'        => '9006',
	'MSU_ROOT_BLOG_ID'        => '9007',
	'SAH_ROOT_BLOG_ID'        => '9008',
	'UP_ROOT_BLOG_ID'         => '9009',
	'STEMEDPLUS_ROOT_BLOG_ID' => '9010',
];

foreach ( $hc_footer_root_blog_ids as $hc_footer_constant => $hc_footer_blog_id ) {
	if ( ! defined( $hc_footer_constant ) ) {
		define( $hc_footer_constant, $hc_footer_blog_id );
	}
}
unset( $hc_footer_root_blog_ids, $hc_footer_constant, $hc_footer_blog_id );

if ( ! class_exists( 'Humanities_Commons' ) ) {
	class Humanities_Commons {
		public static $society_id;
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return (int) ( $GLOBALS['_hc_mock']['current_blog_id'] ?? 1 );
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	/**
	 * Stand-in for the active theme. The name is injected per test via
	 * $GLOBALS['_mock_theme_name'].
	 */
	function wp_get_theme() {
		return new class() {
			public function get( $header ) {
				return 'Name' === $header ? ( $GLOBALS['_mock_theme_name'] ?? 'Twenty Twenty-Five' ) : '';
			}
		};
	}
}

require_once dirname( __DIR__, 2 ) . '/mu-plugins/hc-footer.php';

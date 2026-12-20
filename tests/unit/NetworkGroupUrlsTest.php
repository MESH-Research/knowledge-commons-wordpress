<?php
/**
 * Tests for network-aware BuddyPress group URLs.
 *
 * All networks share the BuddyPress groups tables, so a group reached on the
 * wrong network must link (and canonically redirect) to the network its group
 * type belongs to. BuddyPress 12+ builds URLs through bp_get_group_url() and
 * bp_get_groups_directory_url(), so the rewrite has to work on whatever path
 * chunks those append rather than rebuilding the URL from scratch.
 */

use PHPUnit\Framework\TestCase;

class NetworkGroupUrlsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['_mock_wp_cache']        = array();
		$GLOBALS['_mock_group_types']     = array();
		$GLOBALS['_mock_society_site_ids'] = array( 'mla' => 3, 'hc' => 1 );
		$GLOBALS['_mock_networks']        = array(
			1 => (object) array( 'domain' => 'hcommons.org', 'path' => '/' ),
			3 => (object) array( 'domain' => 'mla.hcommons.org', 'path' => '/' ),
		);
		$GLOBALS['_mock_current_network'] = $GLOBALS['_mock_networks'][1];
		$GLOBALS['wpdb']                  = new HC_Test_Sitemeta_Wpdb();
		unset( $GLOBALS['groups_template'] );
		Humanities_Commons::$society_id = 'hc';
	}

	protected function tearDown(): void {
		unset( $GLOBALS['groups_template'], $GLOBALS['wpdb'] );
	}

	/* ---- Root swapping ---------------------------------------------------- */

	public function test_swap_keeps_path_chunks_query_and_fragment() {
		$this->assertSame(
			'https://mla.hcommons.org/groups/magic/forum/?page=2#reply',
			hcommons_swap_url_network_root(
				'https://hcommons.org/groups/magic/forum/?page=2#reply',
				'hcommons.org/',
				'mla.hcommons.org/'
			)
		);
	}

	public function test_swap_preserves_scheme() {
		$this->assertSame(
			'http://mla.hcommons.org/groups/magic/',
			hcommons_swap_url_network_root( 'http://hcommons.org/groups/magic/', 'hcommons.org/', 'mla.hcommons.org/' )
		);
	}

	public function test_swap_replaces_network_path_prefix() {
		$this->assertSame(
			'https://mla.hcommons.org/sub/groups/magic/members/',
			hcommons_swap_url_network_root(
				'https://hcommons.org/root/groups/magic/members/',
				'hcommons.org/root/',
				'mla.hcommons.org/sub/'
			)
		);
	}

	public function test_swap_leaves_url_already_on_target_network_alone() {
		$url = 'https://mla.hcommons.org/groups/magic/';
		$this->assertSame( $url, hcommons_swap_url_network_root( $url, 'hcommons.org/', 'mla.hcommons.org/' ) );
	}

	public function test_swap_leaves_relative_or_empty_url_alone() {
		$this->assertSame( '', hcommons_swap_url_network_root( '', 'hcommons.org/', 'mla.hcommons.org/' ) );
		$this->assertSame( '/groups/magic/', hcommons_swap_url_network_root( '/groups/magic/', 'hcommons.org/', 'mla.hcommons.org/' ) );
	}

	/* ---- Society network lookup ------------------------------------------ */

	public function test_society_network_resolves_from_sitemeta() {
		$network = hcommons_get_society_network( 'mla' );
		$this->assertSame( 'mla.hcommons.org', $network->domain );
		$this->assertSame( '/', $network->path );
	}

	public function test_society_network_is_null_for_unknown_society() {
		$this->assertNull( hcommons_get_society_network( 'nosuch' ) );
	}

	/* ---- Group URL rewriting --------------------------------------------- */

	public function test_group_on_other_network_is_rewritten_with_path_chunks() {
		$GLOBALS['_mock_group_types'][42] = 'mla';

		$this->assertSame(
			'https://mla.hcommons.org/groups/magic/forum/topic/hello/?x=1',
			hcommons_rewrite_url_for_group_network( 'https://hcommons.org/groups/magic/forum/topic/hello/?x=1', 42 )
		);
	}

	public function test_group_on_current_network_is_unchanged() {
		$GLOBALS['_mock_group_types'][42] = 'hc';
		$url = 'https://hcommons.org/groups/magic/';

		$this->assertSame( $url, hcommons_rewrite_url_for_group_network( $url, 42 ) );
	}

	public function test_group_with_unknown_society_is_unchanged() {
		$GLOBALS['_mock_group_types'][42] = 'nosuch';
		$url = 'https://hcommons.org/groups/magic/';

		$this->assertSame( $url, hcommons_rewrite_url_for_group_network( $url, 42 ) );
	}

	public function test_group_without_type_is_unchanged() {
		$url = 'https://hcommons.org/groups/magic/';

		$this->assertSame( $url, hcommons_rewrite_url_for_group_network( $url, 42 ) );
		$this->assertSame( $url, hcommons_rewrite_url_for_group_network( $url, 0 ) );
	}

	public function test_group_url_filter_callback_rewrites_using_group_id() {
		$GLOBALS['_mock_group_types'][42] = 'mla';

		$this->assertSame(
			'https://mla.hcommons.org/groups/magic/members/',
			hcommons_network_group_url(
				'https://hcommons.org/groups/magic/members/',
				42,
				'magic',
				array( 'single_item' => 'magic', 'single_item_action' => 'members' )
			)
		);
	}

	public function test_group_url_hook_is_registered_and_rewrites() {
		$GLOBALS['_mock_group_types'][42] = 'mla';

		$this->assertSame(
			'https://mla.hcommons.org/groups/magic/',
			_test_apply_captured_filters_args( 'bp_get_group_url', 'https://hcommons.org/groups/magic/', 42, 'magic', array() )
		);
	}

	/* ---- Directory URL rewriting ----------------------------------------- */

	public function test_directory_url_outside_groups_loop_is_unchanged() {
		$url = 'https://hcommons.org/groups/';

		$this->assertSame( $url, hcommons_network_groups_directory_url( $url, array() ) );
	}

	public function test_directory_url_in_loop_for_foreign_group_is_rewritten() {
		$GLOBALS['_mock_group_types'][42] = 'mla';
		$GLOBALS['groups_template']       = (object) array( 'group' => (object) array( 'id' => 42 ) );

		$this->assertSame(
			'https://mla.hcommons.org/groups/type/committee/',
			hcommons_network_groups_directory_url( 'https://hcommons.org/groups/type/committee/', array( 'directory_type' => 'committee' ) )
		);
	}

	public function test_directory_url_in_loop_for_local_group_is_unchanged() {
		$GLOBALS['_mock_group_types'][42] = 'hc';
		$GLOBALS['groups_template']       = (object) array( 'group' => (object) array( 'id' => 42 ) );
		$url = 'https://hcommons.org/groups/';

		$this->assertSame( $url, hcommons_network_groups_directory_url( $url, array() ) );
	}

	public function test_directory_url_hook_is_registered_and_rewrites_in_loop() {
		$GLOBALS['_mock_group_types'][42] = 'mla';
		$GLOBALS['groups_template']       = (object) array( 'group' => (object) array( 'id' => 42 ) );

		$this->assertSame(
			'https://mla.hcommons.org/groups/',
			_test_apply_captured_filters_args( 'bp_get_groups_directory_url', 'https://hcommons.org/groups/', array() )
		);
	}
}

<?php
/**
 * Tests for the WordPress side of the network auto-join group.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/network-auto-join-group-loader.php';

class NetworkAutoJoinGroupAdapterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['_mock_current_network_id'] = 5;
		$GLOBALS['_mock_network_options']    = array(
			5 => array(
				Hcommons_Auto_Join_WP_Env::GROUP_OPTION  => 7,
				Hcommons_Auto_Join_WP_Env::STATUS_OPTION => array( 'state' => 'finished' ),
				'society_id'                             => 'stemedplus',
			),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_mock_current_network_id'], $GLOBALS['_mock_network_options'] );
	}

	public function test_network_zero_has_no_group_even_on_a_network_with_one() {
		$this->assertSame( 0, ( new Hcommons_Auto_Join_WP_Env() )->get_group_id( 0 ) );
	}

	public function test_a_real_network_reads_its_own_group() {
		$this->assertSame( 7, ( new Hcommons_Auto_Join_WP_Env() )->get_group_id( 5 ) );
	}

	public function test_network_zero_has_no_status_or_society() {
		$env = new Hcommons_Auto_Join_WP_Env();
		$this->assertSame( array(), $env->get_status( 0 ) );
		$this->assertSame( '', $env->society_for_network( 0 ) );
	}

	public function test_slug_is_read_from_a_bare_slug() {
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( 'foo' ) );
	}

	public function test_slug_is_read_from_a_group_url_with_or_without_trailing_slash() {
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( 'https://x.example.org/groups/foo/' ) );
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( 'https://x.example.org/groups/foo' ) );
	}

	public function test_slug_is_read_from_a_group_sub_page_url() {
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( 'https://x.example.org/groups/foo/members/' ) );
	}

	public function test_slug_input_ignores_surrounding_whitespace() {
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( "  foo \n" ) );
		$this->assertSame( 'foo', hcommons_auto_join_group_slug_from_input( ' https://x.example.org/groups/foo/ ' ) );
	}

	public function test_blank_input_has_no_slug() {
		$this->assertSame( '', hcommons_auto_join_group_slug_from_input( '   ' ) );
	}
}

<?php
/**
 * Tests for the network auto-join group settings form.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/network-auto-join-group-loader.php';

class NetworkAutoJoinGroupSettingsTest extends TestCase {

	private function view( array $over = array() ): array {
		return array_merge(
			array( 'input' => '', 'group_name' => '', 'group_url' => '', 'status' => array(), 'can_queue' => false, 'error' => '' ),
			$over
		);
	}

	public function test_field_carries_the_current_value() {
		$html = hcommons_auto_join_group_settings_html( $this->view( array( 'input' => 'everyone' ) ) );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="hcommons_auto_join_group"[^>]*value="everyone"/', $html );
	}

	public function test_no_bulk_add_button_until_a_group_is_set() {
		$html = hcommons_auto_join_group_settings_html( $this->view() );
		$this->assertStringNotContainsString( 'name="hcommons_auto_join_backfill"', $html );
	}

	public function test_bulk_add_button_is_usable_when_it_can_be_queued() {
		$html = hcommons_auto_join_group_settings_html( $this->view( array( 'group_name' => 'Everyone', 'can_queue' => true ) ) );
		$this->assertMatchesRegularExpression( '/<button[^>]*name="hcommons_auto_join_backfill"(?![^>]*disabled)[^>]*>/', $html );
	}

	public function test_bulk_add_button_is_disabled_while_a_run_is_pending() {
		$html = hcommons_auto_join_group_settings_html(
			$this->view( array( 'group_name' => 'Everyone', 'status' => array( 'state' => 'running', 'group_id' => 7, 'total' => 10, 'processed' => 4, 'added' => 4, 'updated' => 1 ) ) )
		);
		$this->assertMatchesRegularExpression( '/<button[^>]*name="hcommons_auto_join_backfill"[^>]*disabled/', $html );
		$this->assertStringContainsString( '4', $html );
		$this->assertStringContainsString( '10', $html );
	}

	public function test_values_are_escaped() {
		$html = hcommons_auto_join_group_settings_html( $this->view( array( 'input' => '"><script>', 'group_name' => '<b>x</b>' ) ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
	}

	public function test_an_error_is_shown_as_an_error_notice() {
		$html = hcommons_auto_join_group_settings_html( $this->view( array( 'error' => 'wrong_network' ) ) );
		$this->assertStringContainsString( 'notice-error', $html );
	}
}

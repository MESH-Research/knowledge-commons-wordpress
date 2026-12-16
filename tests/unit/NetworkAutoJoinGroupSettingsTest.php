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

	/**
	 * The whole tag of the bulk-add control, or '' when there is none.
	 */
	private function backfill_control( string $html ): string {
		return preg_match( '/<input\b[^>]*\bname="hcommons_auto_join_backfill"[^>]*>/', $html, $m ) ? $m[0] : '';
	}

	public function test_no_bulk_add_control_until_a_group_is_set() {
		$html = hcommons_auto_join_group_settings_html( $this->view() );
		$this->assertStringNotContainsString( 'name="hcommons_auto_join_backfill"', $html );
	}

	public function test_bulk_add_checkbox_is_usable_when_it_can_be_queued() {
		$html    = hcommons_auto_join_group_settings_html( $this->view( array( 'group_name' => 'Everyone', 'can_queue' => true ) ) );
		$control = $this->backfill_control( $html );
		$this->assertStringContainsString( 'type="checkbox"', $control );
		$this->assertDoesNotMatchRegularExpression( '/\bdisabled\b/', $control );
	}

	public function test_bulk_add_checkbox_is_disabled_while_a_run_is_pending() {
		$html    = hcommons_auto_join_group_settings_html(
			$this->view( array( 'group_name' => 'Everyone', 'status' => array( 'state' => 'running', 'group_id' => 7, 'total' => 10, 'processed' => 4, 'added' => 4, 'updated' => 1 ) ) )
		);
		$control = $this->backfill_control( $html );
		$this->assertStringContainsString( 'type="checkbox"', $control );
		$this->assertMatchesRegularExpression( '/\bdisabled\b/', $control );
		$this->assertStringContainsString( '4', $html );
		$this->assertStringContainsString( '10', $html );
	}

	public function test_section_renders_no_submit_button() {
		$html = hcommons_auto_join_group_settings_html( $this->view( array( 'group_name' => 'Everyone', 'can_queue' => true ) ) );
		$this->assertStringNotContainsString( 'type="submit"', $html );
		$this->assertStringNotContainsString( '<button', $html );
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

	public function test_a_bulk_add_waiting_to_continue_shows_its_progress() {
		$html = hcommons_auto_join_group_settings_html(
			$this->view( array( 'group_name' => 'Everyone', 'status' => array( 'state' => 'queued', 'group_id' => 7, 'total' => 10, 'processed' => 4, 'added' => 3, 'last_id' => 40, 'updated' => 1 ) ) )
		);
		$this->assertStringContainsString( '4', $html );
		$this->assertStringContainsString( '10', $html );
	}
}

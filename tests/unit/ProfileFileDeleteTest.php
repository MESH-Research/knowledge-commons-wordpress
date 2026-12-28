<?php
/**
 * Tests for the profile-attachment (CV) delete endpoint in
 * plugins/hc-custom/includes/bp-attachment-xprofile.php.
 *
 * Invariants locked in here: the endpoint is only reachable by logged-in
 * users, deletion is gated on a real capability over the profile owner, and
 * the file removed is resolved server-side from the stored field value inside
 * the attachment upload directory — never from a client-supplied path.
 */

require_once __DIR__ . '/profile-file-delete-loader.php';

use PHPUnit\Framework\TestCase;

class ProfileFileDeleteTest extends TestCase {

	const UPLOAD_PATH = '/srv/uploads/buddypress/bp-attachment-xprofile';
	const UPLOAD_URL  = 'https://hcommons.org/app/uploads/buddypress/bp-attachment-xprofile';

	protected function setUp(): void {
		$GLOBALS['_hc_mock'] = array(
			'current_user_id' => 5,
			'user_can'        => array( 'edit_user' => true ),
			'upload_path'     => self::UPLOAD_PATH,
			'upload_url'      => self::UPLOAD_URL,
			'fields'          => array( 12 => array( 'id' => 12, 'type' => 'bp_attachment' ) ),
			'field_data'      => array( 12 => array( 5 => self::UPLOAD_URL . '/cv-5.pdf' ) ),
		);
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
	}

	private function deletedFiles() {
		return $GLOBALS['_hc_mock']['deleted_files'] ?? array();
	}

	private function deletedFieldData() {
		return $GLOBALS['_hc_mock']['deleted_field_data'] ?? array();
	}

	// --- Hook registration ------------------------------------------------------

	public function test_endpoint_is_not_registered_for_anonymous_requests() {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/plugins/hc-custom/includes/bp-attachment-xprofile.php' );
		$this->assertStringNotContainsString( 'wp_ajax_nopriv_', $source );
		$this->assertStringContainsString( "'wp_ajax_hc_custom_delete_file'", $source );
	}

	// --- hc_custom_profile_file_delete_allowed ----------------------------------

	public function test_owner_with_edit_user_cap_may_delete_attachment_field() {
		$this->assertTrue( hc_custom_profile_file_delete_allowed( 5, 5, true, 'bp_attachment' ) );
	}

	public function test_anonymous_caller_may_not_delete() {
		$this->assertFalse( hc_custom_profile_file_delete_allowed( 5, 0, true, 'bp_attachment' ) );
	}

	public function test_missing_capability_blocks_deletion() {
		$this->assertFalse( hc_custom_profile_file_delete_allowed( 5, 5, false, 'bp_attachment' ) );
	}

	public function test_non_attachment_field_cannot_be_deleted_through_this_endpoint() {
		$this->assertFalse( hc_custom_profile_file_delete_allowed( 5, 5, true, 'textbox' ) );
		$this->assertFalse( hc_custom_profile_file_delete_allowed( 5, 5, true, null ) );
	}

	public function test_zero_owner_is_never_deletable() {
		$this->assertFalse( hc_custom_profile_file_delete_allowed( 0, 5, true, 'bp_attachment' ) );
	}

	// --- hc_custom_profile_file_path_from_url -----------------------------------

	public function test_stored_url_inside_upload_dir_maps_to_path() {
		$this->assertSame(
			self::UPLOAD_PATH . '/cv-5.pdf',
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/cv-5.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_scheme_mismatch_between_stored_url_and_upload_url_is_tolerated() {
		$http = str_replace( 'https://', 'http://', self::UPLOAD_URL );
		$this->assertSame(
			self::UPLOAD_PATH . '/cv-5.pdf',
			hc_custom_profile_file_path_from_url( $http . '/cv-5.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_url_on_foreign_host_is_rejected() {
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( 'https://evil.example/app/uploads/buddypress/bp-attachment-xprofile/x.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_url_outside_attachment_dir_on_same_host_is_rejected() {
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( 'https://hcommons.org/app/uploads/2024/01/other.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_sibling_directory_with_shared_prefix_is_rejected() {
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '-evil/x.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_path_traversal_in_stored_url_is_rejected() {
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/../../../wp-config.php', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/..%2F..%2Fwp-config.php', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
		$this->assertFalse(
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/a/../../x.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	public function test_absolute_filesystem_path_is_rejected() {
		$this->assertFalse( hc_custom_profile_file_path_from_url( '/etc/passwd', self::UPLOAD_URL, self::UPLOAD_PATH ) );
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_PATH . '/cv-5.pdf', self::UPLOAD_URL, self::UPLOAD_PATH ) );
	}

	public function test_empty_or_bare_directory_url_is_rejected() {
		$this->assertFalse( hc_custom_profile_file_path_from_url( '', self::UPLOAD_URL, self::UPLOAD_PATH ) );
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_URL, self::UPLOAD_URL, self::UPLOAD_PATH ) );
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/', self::UPLOAD_URL, self::UPLOAD_PATH ) );
	}

	public function test_query_string_and_fragment_are_rejected() {
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/cv.pdf?x=1', self::UPLOAD_URL, self::UPLOAD_PATH ) );
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/cv.pdf#frag', self::UPLOAD_URL, self::UPLOAD_PATH ) );
	}

	public function test_null_byte_is_rejected() {
		$this->assertFalse( hc_custom_profile_file_path_from_url( self::UPLOAD_URL . "/cv.pdf\0.jpg", self::UPLOAD_URL, self::UPLOAD_PATH ) );
	}

	public function test_nested_subdirectory_inside_upload_dir_is_allowed() {
		$this->assertSame(
			self::UPLOAD_PATH . '/2024/cv.pdf',
			hc_custom_profile_file_path_from_url( self::UPLOAD_URL . '/2024/cv.pdf', self::UPLOAD_URL, self::UPLOAD_PATH )
		);
	}

	// --- hc_custom_delete_profile_file ------------------------------------------

	public function test_owner_deletes_stored_file_and_field_data() {
		$this->assertSame( 'deleted', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame(
			array( array( 'file' => self::UPLOAD_PATH . '/cv-5.pdf', 'directory' => self::UPLOAD_PATH ) ),
			$this->deletedFiles()
		);
		$this->assertSame( array( array( 'field' => 12, 'user_id' => 5 ) ), $this->deletedFieldData() );
	}

	public function test_anonymous_request_is_forbidden_and_touches_nothing() {
		$GLOBALS['_hc_mock']['current_user_id'] = 0;
		$this->assertSame( 'forbidden', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame( array(), $this->deletedFiles() );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_caller_without_capability_is_forbidden_and_touches_nothing() {
		$GLOBALS['_hc_mock']['user_can'] = array();
		$this->assertSame( 'forbidden', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame( array(), $this->deletedFiles() );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_non_attachment_field_is_forbidden() {
		$GLOBALS['_hc_mock']['fields'][12]['type'] = 'textbox';
		$this->assertSame( 'forbidden', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_unknown_field_is_forbidden() {
		$this->assertSame( 'forbidden', hc_custom_delete_profile_file( 999, 5 ) );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_field_with_no_stored_value_reports_not_found() {
		$GLOBALS['_hc_mock']['field_data'] = array();
		$this->assertSame( 'not_found', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame( array(), $this->deletedFiles() );
	}

	public function test_stored_value_outside_upload_dir_clears_field_but_deletes_no_file() {
		$GLOBALS['_hc_mock']['field_data'][12][5] = 'https://hcommons.org/wp-config.php';
		$this->assertSame( 'deleted', hc_custom_delete_profile_file( 12, 5 ) );
		$this->assertSame( array(), $this->deletedFiles() );
		$this->assertSame( array( array( 'field' => 12, 'user_id' => 5 ) ), $this->deletedFieldData() );
	}

	public function test_deletion_is_anchored_to_the_attachment_upload_directory() {
		hc_custom_delete_profile_file( 12, 5 );
		$this->assertSame( self::UPLOAD_PATH, $this->deletedFiles()[0]['directory'] );
		$this->assertEmpty( $GLOBALS['_hc_mock']['unanchored_deletes'] ?? array() );
	}

	// --- hc_custom_delete_file (AJAX handler) -----------------------------------

	private function runHandler() {
		try {
			hc_custom_delete_file();
		} catch ( HcTestJsonSent $sent ) {
			return $sent;
		}
		$this->fail( 'handler did not send a JSON response' );
	}

	public function test_handler_ignores_client_supplied_path_and_deletes_stored_file() {
		$_POST['field_id_to_delete'] = '12';
		$_POST['file_to_delete']     = '/../../../../wp-config.php';
		$sent = $this->runHandler();
		$this->assertTrue( $sent->success );
		$this->assertSame( self::UPLOAD_PATH . '/cv-5.pdf', $this->deletedFiles()[0]['file'] );
		$this->assertEmpty( $GLOBALS['_hc_mock']['unanchored_deletes'] ?? array() );
	}

	public function test_handler_only_deletes_the_callers_own_data() {
		$GLOBALS['_hc_mock']['field_data'][12][7] = self::UPLOAD_URL . '/cv-7.pdf';
		$_POST['field_id_to_delete'] = '12';
		$_POST['user_id']            = '7';
		$this->runHandler();
		$this->assertSame( array( array( 'field' => 12, 'user_id' => 5 ) ), $this->deletedFieldData() );
		$this->assertSame( self::UPLOAD_PATH . '/cv-5.pdf', $this->deletedFiles()[0]['file'] );
	}

	public function test_handler_rejects_anonymous_caller_with_403() {
		$GLOBALS['_hc_mock']['current_user_id'] = 0;
		$_POST['field_id_to_delete']            = '12';
		$sent = $this->runHandler();
		$this->assertFalse( $sent->success );
		$this->assertSame( 403, $sent->status );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_handler_rejects_missing_or_non_numeric_field_id() {
		$sent = $this->runHandler();
		$this->assertFalse( $sent->success );
		$_POST['field_id_to_delete'] = 'abc';
		$sent = $this->runHandler();
		$this->assertFalse( $sent->success );
		$this->assertSame( array(), $this->deletedFieldData() );
	}

	public function test_handler_verifies_the_nonce() {
		$_POST['field_id_to_delete'] = '12';
		$this->runHandler();
		$this->assertContains( 'settings_general_nonce', $GLOBALS['_hc_mock']['nonce_checked'] ?? array() );
	}
}

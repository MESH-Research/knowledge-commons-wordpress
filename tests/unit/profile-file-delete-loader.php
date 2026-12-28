<?php
/**
 * Stubs for the WP/BP functions used by
 * plugins/hc-custom/includes/bp-attachment-xprofile.php, then loads it.
 *
 * Shares the $GLOBALS['_hc_mock'] convention of group-permissions-loader.php;
 * the get_current_user_id()/current_user_can() stubs are byte-compatible with
 * that loader so either may be defined first.
 */

if ( ! function_exists( '_hc_mock' ) ) {
	function _hc_mock( $key, $default = null ) {
		return isset( $GLOBALS['_hc_mock'][ $key ] ) ? $GLOBALS['_hc_mock'][ $key ] : $default;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $n ) {
		return abs( (int) $n );
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( $value, '/\\' ) . '/';
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( $value, '/\\' );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) _hc_mock( 'current_user_id', 0 );
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap, ...$args ) {
		$can = _hc_mock( 'user_can', array() );
		return ! empty( $can[ $cap ] );
	}
}
if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
		$GLOBALS['_hc_mock']['nonce_checked'][] = $action;
		return 1;
	}
}
if ( ! function_exists( 'xprofile_get_field' ) ) {
	function xprofile_get_field( $field_id, $user_id = null, $get_data = true ) {
		$fields = _hc_mock( 'fields', array() );
		if ( ! isset( $fields[ (int) $field_id ] ) ) {
			return null;
		}
		return (object) $fields[ (int) $field_id ];
	}
}
if ( ! function_exists( 'xprofile_delete_field_data' ) ) {
	function xprofile_delete_field_data( $field = '', $user_id = 0 ) {
		$GLOBALS['_hc_mock']['deleted_field_data'][] = array( 'field' => $field, 'user_id' => $user_id );
		unset( $GLOBALS['_hc_mock']['field_data'][ (int) $field ][ (int) $user_id ] );
		return true;
	}
}
if ( ! function_exists( 'wp_delete_file_from_directory' ) ) {
	/**
	 * Records the request instead of touching the filesystem. The real WP
	 * function additionally applies realpath containment; the code under test
	 * must never rely on that alone, so tests assert on what reaches here.
	 */
	function wp_delete_file_from_directory( $file, $directory ) {
		$GLOBALS['_hc_mock']['deleted_files'][] = array( 'file' => $file, 'directory' => $directory );
		return (bool) _hc_mock( 'delete_file_result', true );
	}
}
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $file ) {
		$GLOBALS['_hc_mock']['unanchored_deletes'][] = $file;
	}
}
if ( ! class_exists( 'HcTestJsonSent' ) ) {
	/** Thrown by the wp_send_json_* stubs to emulate the die() they perform. */
	class HcTestJsonSent extends RuntimeException {
		public $success;
		public $data;
		public $status;
		public function __construct( $success, $data = null, $status = null ) {
			parent::__construct( 'json sent' );
			$this->success = $success;
			$this->data    = $data;
			$this->status  = $status;
		}
	}
}
if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = null ) {
		throw new HcTestJsonSent( true, $data, $status_code );
	}
}
if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new HcTestJsonSent( false, $data, $status_code );
	}
}
if ( ! class_exists( 'BP_XProfile_ProfileData' ) ) {
	class BP_XProfile_ProfileData {
		public static function get_value_byid( $field_id, $user_ids = null ) {
			$data = _hc_mock( 'field_data', array() );
			return isset( $data[ (int) $field_id ][ (int) $user_ids ] ) ? $data[ (int) $field_id ][ (int) $user_ids ] : '';
		}
	}
}
if ( ! class_exists( 'BP_Attachment_XProfile' ) ) {
	/** Mirrors the two public properties BP_Attachment exposes after construction. */
	class BP_Attachment_XProfile {
		public $upload_path;
		public $url;
		public function __construct() {
			$this->upload_path = _hc_mock( 'upload_path', '/srv/uploads/buddypress/bp-attachment-xprofile' );
			$this->url         = _hc_mock( 'upload_url', 'https://hcommons.org/app/uploads/buddypress/bp-attachment-xprofile' );
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/plugins/hc-custom/includes/bp-attachment-xprofile.php';

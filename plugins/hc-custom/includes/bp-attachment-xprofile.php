<?php
/**
 * Customizations to bp-attachment-xprofile plugin
 *
 * @package Hc_Custom
 */

/**
 * Decide whether a profile attachment may be deleted.
 *
 * The caller must be logged in and hold a real capability over the profile
 * owner (edit_user semantics), and the field must be an attachment field. The
 * nonce is a CSRF check, not an authorisation check, and plays no part here.
 *
 * @param int         $owner_id        User whose profile data would be deleted.
 * @param int         $current_user_id The caller.
 * @param bool        $can_edit_owner  Result of current_user_can( 'edit_user', $owner_id ).
 * @param string|null $field_type      Type of the xprofile field, or null if it does not exist.
 * @return bool
 */
function hc_custom_profile_file_delete_allowed( $owner_id, $current_user_id, $can_edit_owner, $field_type ) {
	$owner_id        = (int) $owner_id;
	$current_user_id = (int) $current_user_id;

	if ( $owner_id <= 0 || $current_user_id <= 0 ) {
		return false;
	}

	if ( ! $can_edit_owner ) {
		return false;
	}

	return 'bp_attachment' === $field_type;
}

/**
 * Map a stored attachment URL to a filesystem path inside the attachment
 * upload directory.
 *
 * Returns false unless the URL sits under $upload_url (scheme-insensitively)
 * and its relative part is a plain file path: no traversal segments, no
 * query string or fragment, no control characters.
 *
 * @param string $stored_url  Value stored in the xprofile field (a URL).
 * @param string $upload_url  Public URL of the attachment upload directory.
 * @param string $upload_path Filesystem path of the attachment upload directory.
 * @return string|false
 */
function hc_custom_profile_file_path_from_url( $stored_url, $upload_url, $upload_path ) {
	if ( ! is_string( $stored_url ) || ! is_string( $upload_url ) || ! is_string( $upload_path ) ) {
		return false;
	}
	if ( '' === $stored_url || '' === $upload_url || '' === $upload_path ) {
		return false;
	}

	$strip_scheme = function ( $url ) {
		return preg_replace( '#^https?://#i', '', $url );
	};

	$base   = trailingslashit( $strip_scheme( $upload_url ) );
	$target = $strip_scheme( $stored_url );

	if ( 0 !== strpos( $target, $base ) ) {
		return false;
	}

	$relative = substr( $target, strlen( $base ) );

	if ( '' === $relative ) {
		return false;
	}
	if ( false !== strpos( $relative, '?' ) || false !== strpos( $relative, '#' ) ) {
		return false;
	}
	if ( preg_match( '/[\x00-\x1f\x7f]/', $relative ) ) {
		return false;
	}

	$relative = str_replace( '\\', '/', $relative );
	$decoded  = rawurldecode( $relative );

	foreach ( array( $relative, $decoded ) as $candidate ) {
		foreach ( explode( '/', $candidate ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
	}

	return trailingslashit( $upload_path ) . $decoded;
}

/**
 * Delete a user's profile attachment: the file on disk (resolved from the
 * stored field value, anchored to the attachment upload directory) and the
 * xprofile field data.
 *
 * @param int $field_id xprofile field ID.
 * @param int $owner_id User whose data is being deleted.
 * @return string One of 'forbidden', 'not_found', 'deleted'.
 */
function hc_custom_delete_profile_file( $field_id, $owner_id ) {
	$field_id = absint( $field_id );
	$owner_id = absint( $owner_id );

	$field      = $field_id ? xprofile_get_field( $field_id ) : null;
	$field_type = ( $field && isset( $field->type ) ) ? $field->type : null;

	$allowed = hc_custom_profile_file_delete_allowed(
		$owner_id,
		get_current_user_id(),
		$owner_id > 0 && current_user_can( 'edit_user', $owner_id ),
		$field_type
	);

	if ( ! $allowed ) {
		return 'forbidden';
	}

	$stored_url = BP_XProfile_ProfileData::get_value_byid( $field_id, $owner_id );
	if ( empty( $stored_url ) || ! is_string( $stored_url ) ) {
		return 'not_found';
	}

	$attachment = new BP_Attachment_XProfile();
	$file       = hc_custom_profile_file_path_from_url( $stored_url, $attachment->url, $attachment->upload_path );

	if ( false !== $file ) {
		wp_delete_file_from_directory( $file, $attachment->upload_path );
	}

	xprofile_delete_field_data( $field_id, $owner_id );

	return 'deleted';
}

/**
 * AJAX: delete the current user's profile attachment field and its file.
 *
 * Only the field ID is read from the request; the deletion target is resolved
 * server-side from the caller's own stored field value.
 */
function hc_custom_delete_file() {
	check_ajax_referer( 'settings_general_nonce', 'nonce' );

	$raw_field_id = isset( $_POST['field_id_to_delete'] ) ? wp_unslash( $_POST['field_id_to_delete'] ) : '';
	if ( ! is_string( $raw_field_id ) || ! ctype_digit( $raw_field_id ) || 0 === (int) $raw_field_id ) {
		wp_send_json_error( 'invalid_field', 400 );
	}

	$result = hc_custom_delete_profile_file( (int) $raw_field_id, get_current_user_id() );

	if ( 'deleted' === $result ) {
		wp_send_json_success();
	}

	wp_send_json_error( $result, 'forbidden' === $result ? 403 : 404 );
}
add_action( 'wp_ajax_hc_custom_delete_file', 'hc_custom_delete_file' );

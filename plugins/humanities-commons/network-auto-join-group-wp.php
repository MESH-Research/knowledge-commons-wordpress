<?php
/**
 * WordPress wiring for the network auto-join group.
 *
 * Supplies the real environment for Hcommons_Auto_Join_Group, feeds it from
 * the member type and cron hooks, and adds the setting to Network Admin →
 * Settings.
 *
 * @package Humanities Commons
 * @subpackage Configuration
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'added_term_relationship', 'hcommons_auto_join_on_term_added', 10, 3 );
add_action( 'bp_set_member_type', 'hcommons_auto_join_flush_user', 10, 1 );
add_action( 'shutdown', 'hcommons_auto_join_flush_all' );
add_action( 'bp_init', 'hcommons_auto_join_resume_current_user', 20 );
add_action( 'hcommons_auto_join_group_backfill', 'hcommons_auto_join_run_backfill', 10, 1 );
add_action( 'wpmu_options', 'hcommons_auto_join_render_settings' );
add_action( 'update_wpmu_options', 'hcommons_auto_join_save_settings' );

/**
 * WordPress and BuddyPress as seen by the auto-join rules.
 */
class Hcommons_Auto_Join_WP_Env implements Hcommons_Auto_Join_Env {

	const GROUP_OPTION  = 'hcommons_auto_join_group_id';
	const STATUS_OPTION = 'hcommons_auto_join_group_backfill';
	const ADDED_META    = 'hcommons_auto_joined_groups';
	const BACKFILL_HOOK = 'hcommons_auto_join_group_backfill';
	const PENDING_META  = 'hcommons_auto_join_pending';

	/**
	 * Network ids already looked up, as society id => network id.
	 *
	 * @var array
	 */
	private $networks = array();

	/**
	 * Network id for a society id.
	 *
	 * @param string $society_id Society id.
	 * @return int 0 when unknown.
	 */
	public function network_id_for_society( string $society_id ): int {
		if ( ! isset( $this->networks[ $society_id ] ) ) {
			global $wpdb;
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT site_id FROM $wpdb->sitemeta WHERE meta_key = %s AND meta_value = %s",
					'society_id',
					$society_id
				)
			);

			$this->networks[ $society_id ] = is_object( $row ) ? (int) $row->site_id : 0;
		}

		return $this->networks[ $society_id ];
	}

	/**
	 * Society id for a network.
	 *
	 * @param int $network_id Network id.
	 * @return string '' when unknown.
	 */
	public function society_for_network( int $network_id ): string {
		if ( $network_id < 1 ) {
			return '';
		}
		return (string) get_network_option( $network_id, 'society_id', '' );
	}

	/**
	 * The network's group.
	 *
	 * @param int $network_id Network id.
	 * @return int 0 when unset.
	 */
	public function get_group_id( int $network_id ): int {
		if ( $network_id < 1 ) {
			return 0;
		}
		return (int) get_network_option( $network_id, self::GROUP_OPTION, 0 );
	}

	/**
	 * Store the network's group.
	 *
	 * @param int $network_id Network id.
	 * @param int $group_id   Group id; 0 clears it.
	 */
	public function set_group_id( int $network_id, int $group_id ): void {
		if ( $network_id < 1 ) {
			return;
		}
		if ( $group_id < 1 ) {
			delete_network_option( $network_id, self::GROUP_OPTION );
			return;
		}
		update_network_option( $network_id, self::GROUP_OPTION, $group_id );
	}

	/**
	 * Find a group from a slug, numeric id or URL.
	 *
	 * @param string $input Slug, id or URL.
	 * @return int 0 when none.
	 */
	public function find_group_id( string $input ): int {
		$input = trim( $input );

		// An all-digit input is an id when such a group exists, else a slug.
		if ( ctype_digit( $input ) ) {
			$group_id = (int) groups_get_group( (int) $input )->id;
			if ( $group_id > 0 ) {
				return $group_id;
			}
		}

		$slug = hcommons_auto_join_group_slug_from_input( $input );
		if ( '' === $slug ) {
			return 0;
		}

		return (int) groups_get_id( sanitize_title( $slug ) );
	}

	/**
	 * The group's society (its group type).
	 *
	 * @param int $group_id Group id.
	 * @return string '' when the group does not exist.
	 */
	public function group_society( int $group_id ): string {
		if ( empty( groups_get_group( $group_id )->id ) ) {
			return '';
		}
		return (string) bp_groups_get_group_type( $group_id );
	}

	/**
	 * Whether the user is a member of the group.
	 *
	 * @param int $user_id  User id.
	 * @param int $group_id Group id.
	 */
	public function is_member( int $user_id, int $group_id ): bool {
		return (bool) groups_is_user_member( $user_id, $group_id );
	}

	/**
	 * Whether the user is banned from the group.
	 *
	 * @param int $user_id  User id.
	 * @param int $group_id Group id.
	 */
	public function is_banned( int $user_id, int $group_id ): bool {
		return (bool) groups_is_user_banned( $user_id, $group_id );
	}

	/**
	 * Add the user to the group without queueing a "you joined" notice.
	 *
	 * @param int  $user_id  User id.
	 * @param int  $group_id Group id.
	 * @param bool $welcome  Whether to send the group's welcome email.
	 */
	public function join( int $user_id, int $group_id, bool $welcome ): bool {
		$callbacks = array( 'ass_join_group_message', 'hc_custom_join_group_message' );
		if ( ! $welcome ) {
			$callbacks[] = 'ass_send_welcome_email';
		}

		$detached = array();
		foreach ( $callbacks as $callback ) {
			$priority = has_action( 'groups_join_group', $callback );
			if ( false !== $priority ) {
				remove_action( 'groups_join_group', $callback, $priority );
				$detached[ $callback ] = $priority;
			}
		}

		try {
			return (bool) groups_join_group( $group_id, $user_id );
		} finally {
			foreach ( $detached as $callback => $priority ) {
				add_action( 'groups_join_group', $callback, $priority, 2 );
			}
		}
	}

	/**
	 * Groups the user has been auto-added to.
	 *
	 * @param int $user_id User id.
	 * @return int[]
	 */
	public function auto_added_group_ids( int $user_id ): array {
		return array_map( 'intval', (array) get_user_meta( $user_id, self::ADDED_META, false ) );
	}

	/**
	 * Remember that the user has been auto-added to the group.
	 *
	 * @param int $user_id  User id.
	 * @param int $group_id Group id.
	 */
	public function record_auto_added( int $user_id, int $group_id ): void {
		add_user_meta( $user_id, self::ADDED_META, $group_id, false );
	}

	/**
	 * The user's default group email level.
	 *
	 * @param int $user_id User id.
	 * @return string '' when no preference.
	 */
	public function default_email_level( int $user_id ): string {
		return (string) get_user_meta( $user_id, 'default_group_notifications', true );
	}

	/**
	 * Set the user's email level for the group.
	 *
	 * @param int    $user_id  User id.
	 * @param int    $group_id Group id.
	 * @param string $level    Group Email Subscription level.
	 */
	public function set_email_level( int $user_id, int $group_id, string $level ): void {
		if ( function_exists( 'ass_group_subscription' ) ) {
			ass_group_subscription( $level, $user_id, $group_id );
		}
	}

	/**
	 * Everyone holding the society's member type.
	 *
	 * @param string $society_id Society id.
	 * @return int[]
	 */
	public function network_member_ids( string $society_id ): array {
		$taxonomy = bp_get_member_type_tax_name();
		// BuddyPress keys member types by term name.
		$term     = bp_get_term_by( 'name', $society_id, $taxonomy );
		if ( ! $term ) {
			return array();
		}

		$ids = bp_get_objects_in_term( $term->term_id, $taxonomy );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * The network's bulk add status.
	 *
	 * @param int $network_id Network id.
	 * @return array [] when never run.
	 */
	public function get_status( int $network_id ): array {
		if ( $network_id < 1 ) {
			return array();
		}
		$status = get_network_option( $network_id, self::STATUS_OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Store the network's bulk add status.
	 *
	 * @param int   $network_id Network id.
	 * @param array $status     Status; [] deletes it.
	 */
	public function set_status( int $network_id, array $status ): void {
		if ( $network_id < 1 ) {
			return;
		}
		if ( array() === $status ) {
			delete_network_option( $network_id, self::STATUS_OPTION );
			return;
		}
		update_network_option( $network_id, self::STATUS_OPTION, $status );
	}

	/**
	 * Schedule the bulk add on the network's main site, where the cron runner
	 * picks it up.
	 *
	 * @param int $network_id Network id.
	 */
	public function schedule_backfill( int $network_id ): void {
		if ( $network_id < 1 ) {
			return;
		}
		switch_to_blog( get_main_site_id( $network_id ) );
		try {
			wp_schedule_single_event( time(), self::BACKFILL_HOOK, array( $network_id ) );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Release memory between bulk add chunks.
	 */
	public function after_chunk(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Current time.
	 */
	public function now(): int {
		return time();
	}

	/**
	 * Write to the error log. Never throws.
	 *
	 * @param string $message Message.
	 */
	public function log( string $message ): void {
		try {
			error_log( 'Network auto-join group: ' . $message );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Whether BuddyPress groups can be used in this request.
	 */
	public function is_ready(): bool {
		return function_exists( 'groups_join_group' )
			&& function_exists( 'did_action' )
			&& did_action( 'bp_init' ) > 0
			&& function_exists( 'buddypress' )
			&& ! empty( buddypress()->groups->table_name );
	}

	/**
	 * Society ids waiting for a request where groups can be used.
	 *
	 * @param int $user_id User id.
	 * @return string[]
	 */
	public function pending_societies( int $user_id ): array {
		return array_values( array_unique( array_map( 'strval', (array) get_user_meta( $user_id, self::PENDING_META, false ) ) ) );
	}

	/**
	 * Remember a society id until groups can be used.
	 *
	 * @param int    $user_id    User id.
	 * @param string $society_id Society id.
	 */
	public function add_pending_society( int $user_id, string $society_id ): void {
		if ( ! in_array( $society_id, $this->pending_societies( $user_id ), true ) ) {
			add_user_meta( $user_id, self::PENDING_META, $society_id, false );
		}
	}

	/**
	 * Forget the society ids waiting for the user.
	 *
	 * @param int $user_id User id.
	 */
	public function clear_pending_societies( int $user_id ): void {
		delete_user_meta( $user_id, self::PENDING_META );
	}

	/**
	 * Whether the user currently holds the society's member type.
	 *
	 * @param int    $user_id    User id.
	 * @param string $society_id Society id.
	 */
	public function has_member_type( int $user_id, string $society_id ): bool {
		return (bool) bp_has_member_type( $user_id, $society_id );
	}

	/**
	 * Before a bulk add slice: stop recounting the group's members on every
	 * join.
	 *
	 * @param int $group_id Group id.
	 */
	public function begin_bulk( int $group_id ): void {
		if ( function_exists( 'bp_groups_defer_group_members_count' ) ) {
			bp_groups_defer_group_members_count( true );
		}
	}

	/**
	 * After a bulk add slice: count the group's members again, once.
	 *
	 * @param int $group_id Group id.
	 */
	public function end_bulk( int $group_id ): void {
		if ( function_exists( 'bp_groups_defer_group_members_count' ) ) {
			bp_groups_defer_group_members_count( false, $group_id );
		}
	}
}

/**
 * The group slug in a slug, group URL or group sub-page URL. In a path, the
 * segment after "groups" is preferred, else the last segment.
 *
 * @param string $input Slug or URL.
 * @return string '' when none.
 */
function hcommons_auto_join_group_slug_from_input( string $input ): string {
	$input    = trim( $input );
	$path     = parse_url( $input, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function; no WordPress needed.
	$segments = array_values( array_filter( explode( '/', is_string( $path ) ? $path : $input ), 'strlen' ) );
	if ( array() === $segments ) {
		return '';
	}

	$groups = array_search( 'groups', $segments, true );
	if ( false !== $groups && isset( $segments[ $groups + 1 ] ) ) {
		return (string) $segments[ $groups + 1 ];
	}

	return (string) end( $segments );
}

/**
 * The shared WordPress environment.
 *
 * @return Hcommons_Auto_Join_WP_Env
 */
function hcommons_auto_join_group_env(): Hcommons_Auto_Join_WP_Env {
	static $env = null;
	if ( null === $env ) {
		$env = new Hcommons_Auto_Join_WP_Env();
	}
	return $env;
}

/**
 * The shared auto-join service.
 *
 * @return Hcommons_Auto_Join_Group
 */
function hcommons_auto_join_group(): Hcommons_Auto_Join_Group {
	static $service = null;
	if ( null === $service ) {
		$service = new Hcommons_Auto_Join_Group( hcommons_auto_join_group_env() );
	}
	return $service;
}

/**
 * Whether BuddyPress groups are loaded.
 */
function hcommons_auto_join_groups_loaded(): bool {
	return function_exists( 'groups_join_group' ) && function_exists( 'bp_get_member_type_tax_name' );
}

/**
 * Note a member type newly given to a person. Never throws.
 *
 * Hooked to 'added_term_relationship'.
 *
 * @param int    $object_id Object (user) id.
 * @param int    $tt_id     Term taxonomy id.
 * @param string $taxonomy  Taxonomy.
 */
function hcommons_auto_join_on_term_added( $object_id, $tt_id, $taxonomy ) {
	try {
		// The taxonomy name is BuddyPress's default when its members component
		// is not loaded; the note is only acted on once groups are usable.
		$member_type_tax = function_exists( 'bp_get_member_type_tax_name' ) ? bp_get_member_type_tax_name() : 'bp_member_type';
		if ( $member_type_tax !== $taxonomy ) {
			return;
		}

		$term = get_term_by( 'term_taxonomy_id', (int) $tt_id );
		// BuddyPress keys member types by term name.
		if ( ! $term || empty( $term->name ) ) {
			return;
		}

		hcommons_auto_join_group()->note_type_added( (int) $object_id, (string) $term->name );
	} catch ( \Throwable $e ) {
		hcommons_auto_join_group_env()->log( "user $object_id, term taxonomy $tt_id: " . $e->getMessage() );
	}
}

/**
 * Act on member types noted for a person.
 *
 * Hooked to 'bp_set_member_type'.
 *
 * @param int $user_id User id.
 */
function hcommons_auto_join_flush_user( $user_id ) {
	if ( (int) $user_id < 1 ) {
		return;
	}
	hcommons_auto_join_group()->flush_pending( (int) $user_id );
}

/**
 * Act on everything still noted at the end of the request.
 *
 * Hooked to 'shutdown'.
 */
function hcommons_auto_join_flush_all() {
	hcommons_auto_join_group()->flush_pending();
}

/**
 * Act on member types the logged-in person gained in a request where
 * BuddyPress groups could not be used, such as the login callback. Never
 * throws.
 *
 * Hooked to 'bp_init' after BuddyPress has set up its globals.
 */
function hcommons_auto_join_resume_current_user() {
	try {
		if ( ! is_user_logged_in() ) {
			return;
		}
		hcommons_auto_join_group()->resume_pending( (int) get_current_user_id() );
	} catch ( \Throwable $e ) {
		hcommons_auto_join_group_env()->log( $e->getMessage() );
	}
}

/**
 * Run a queued bulk add.
 *
 * Hooked to the 'hcommons_auto_join_group_backfill' cron event.
 *
 * @param int $network_id Network id.
 */
function hcommons_auto_join_run_backfill( $network_id ) {
	if ( ! hcommons_auto_join_group_env()->is_ready() ) {
		hcommons_auto_join_group_env()->log( "network $network_id: bulk add not run because BuddyPress groups are not ready; status left as it was" );
		return;
	}
	hcommons_auto_join_group()->run_backfill( (int) $network_id );
}

/**
 * Save the network's group from Network Admin → Settings, and queue a bulk add
 * when asked.
 *
 * Hooked to 'update_wpmu_options', which core fires only after checking the
 * nonce and 'manage_network_options'.
 */
function hcommons_auto_join_save_settings() {
	// A form without the field must never clear the setting.
	if ( ! hcommons_auto_join_groups_loaded() || ! isset( $_POST['hcommons_auto_join_group'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by core.
		return;
	}

	$network_id = get_current_network_id();
	$input      = (string) wp_unslash( $_POST['hcommons_auto_join_group'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by core.
	$error      = hcommons_auto_join_group()->save_group( $network_id, $input );

	if ( '' !== $error ) {
		set_site_transient( 'hcommons_auto_join_group_error', $error, 60 );
		return;
	}

	if ( isset( $_POST['hcommons_auto_join_backfill'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by core.
		hcommons_auto_join_group()->queue_backfill( $network_id );
	}
}

/**
 * Render the setting on Network Admin → Settings.
 *
 * Hooked to 'wpmu_options'.
 */
function hcommons_auto_join_render_settings() {
	if ( ! hcommons_auto_join_groups_loaded() ) {
		return;
	}

	$network_id = get_current_network_id();
	$group_id   = hcommons_auto_join_group_env()->get_group_id( $network_id );
	$group      = $group_id > 0 ? groups_get_group( $group_id ) : null;
	$exists     = $group && ! empty( $group->id );

	$error = (string) get_site_transient( 'hcommons_auto_join_group_error' );
	if ( '' !== $error ) {
		delete_site_transient( 'hcommons_auto_join_group_error' );
	}

	$group_url = '';
	if ( $exists ) {
		$group_url = function_exists( 'bp_get_group_url' ) ? bp_get_group_url( $group ) : bp_get_group_permalink( $group );
	}

	echo hcommons_auto_join_group_settings_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built.
		array(
			'input'      => $exists ? (string) $group->slug : '',
			'group_name' => $exists ? (string) $group->name : '',
			'group_url'  => (string) $group_url,
			'status'     => hcommons_auto_join_group_env()->get_status( $network_id ),
			'can_queue'  => hcommons_auto_join_group()->can_queue( $network_id ),
			'error'      => $error,
		)
	);
}

/**
 * Network Admin → Settings markup for the auto-join group.
 *
 * @param array $view {
 *     @type string $input      Value shown in the field.
 *     @type string $group_name Saved group's name; '' when unset.
 *     @type string $group_url  Saved group's URL.
 *     @type array  $status     Bulk add status.
 *     @type bool   $can_queue  Whether a bulk add may be queued now.
 *     @type string $error      '', 'not_found' or 'wrong_network'.
 * }
 * @return string
 */
function hcommons_auto_join_group_settings_html( array $view ): string {
	$errors = array(
		'not_found'     => __( 'No group was found for that slug, ID or URL. The setting was not changed.', 'humanities-commons' ),
		'wrong_network' => __( 'That group belongs to a different network. The setting was not changed.', 'humanities-commons' ),
	);
	$error      = (string) ( $view['error'] ?? '' );
	$group_name = (string) ( $view['group_name'] ?? '' );
	$group_url  = (string) ( $view['group_url'] ?? '' );
	$status     = (array) ( $view['status'] ?? array() );

	ob_start();
	?>
	<h2><?php echo esc_html( __( 'Network Group', 'humanities-commons' ) ); ?></h2>
	<?php if ( '' !== $error ) : ?>
		<div class="notice notice-error inline">
			<p><?php echo esc_html( $errors[ $error ] ?? __( 'The group could not be saved.', 'humanities-commons' ) ); ?></p>
		</div>
	<?php endif; ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row">
				<label for="hcommons_auto_join_group"><?php echo esc_html( __( 'Group for new members', 'humanities-commons' ) ); ?></label>
			</th>
			<td>
				<input
					type="text"
					id="hcommons_auto_join_group"
					name="hcommons_auto_join_group"
					class="regular-text"
					value="<?php echo esc_attr( (string) ( $view['input'] ?? '' ) ); ?>"
					aria-describedby="hcommons_auto_join_group_desc"
				/>
				<p class="description" id="hcommons_auto_join_group_desc">
					<?php echo esc_html( __( 'Slug, ID or URL of a group on this network. New members of the network are added to it. Leave blank to turn this off.', 'humanities-commons' ) ); ?>
				</p>
				<?php if ( '' !== $group_name ) : ?>
					<p>
						<?php echo esc_html( __( 'Current group:', 'humanities-commons' ) ); ?>
						<?php if ( '' !== $group_url ) : ?>
							<a href="<?php echo esc_url( $group_url ); ?>"><?php echo esc_html( $group_name ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $group_name ); ?>
						<?php endif; ?>
					</p>
					<p>
						<label>
							<input
								type="checkbox"
								id="hcommons_auto_join_backfill"
								name="hcommons_auto_join_backfill"
								value="1"
								<?php echo empty( $view['can_queue'] ) ? 'disabled' : ''; ?>
							/>
							<?php echo esc_html( __( 'Also add all existing members of this network to the group when these settings are saved. They are not sent a welcome email.', 'humanities-commons' ) ); ?>
						</label>
					</p>
					<p class="description"><?php echo esc_html( hcommons_auto_join_status_text( $status ) ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
	</table>
	<?php
	return (string) ob_get_clean();
}

/**
 * One line describing the bulk add status.
 *
 * @param array $status Bulk add status.
 * @return string
 */
function hcommons_auto_join_status_text( array $status ): string {
	$state     = (string) ( $status['state'] ?? '' );
	$processed = (int) ( $status['processed'] ?? 0 );
	$total     = (int) ( $status['total'] ?? 0 );
	$added     = (int) ( $status['added'] ?? 0 );

	switch ( $state ) {
		case 'queued':
			if ( $processed > 0 ) {
				/* translators: 1: members processed, 2: total members, 3: members added. */
				return sprintf( __( 'Bulk add paused: %1$d of %2$d members checked, %3$d added. It will continue within the hour.', 'humanities-commons' ), $processed, $total, $added );
			}
			return __( 'Bulk add queued. It will start within the hour.', 'humanities-commons' );
		case 'running':
			/* translators: 1: members processed, 2: total members, 3: members added. */
			return sprintf( __( 'Bulk add running: %1$d of %2$d members checked, %3$d added.', 'humanities-commons' ), $processed, $total, $added );
		case 'finished':
			/* translators: 1: members processed, 2: total members, 3: members added. */
			return sprintf( __( 'Last bulk add finished: %1$d of %2$d members checked, %3$d added.', 'humanities-commons' ), $processed, $total, $added );
		default:
			return __( 'No bulk add has been run for this group.', 'humanities-commons' );
	}
}

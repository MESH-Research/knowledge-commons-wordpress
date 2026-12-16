<?php
/**
 * Rules for auto-joining new network members to a network's nominated group.
 *
 * All WordPress and BuddyPress access goes through Hcommons_Auto_Join_Env so
 * the rules can be unit-tested against an in-memory fake.
 *
 * @package Humanities Commons
 * @subpackage Configuration
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The outside world as seen by the auto-join rules.
 */
interface Hcommons_Auto_Join_Env {
	public function network_id_for_society( string $society_id ): int;   // 0 when unknown.
	public function society_for_network( int $network_id ): string;      // '' when unknown.
	public function get_group_id( int $network_id ): int;                // 0 when unset.
	public function set_group_id( int $network_id, int $group_id ): void; // 0 clears.
	public function find_group_id( string $input ): int;                 // Slug, numeric id or URL; 0 when none.
	public function group_society( int $group_id ): string;              // '' when the group does not exist.
	public function is_member( int $user_id, int $group_id ): bool;
	public function is_banned( int $user_id, int $group_id ): bool;
	public function join( int $user_id, int $group_id, bool $welcome ): bool;
	public function auto_added_group_ids( int $user_id ): array;         // int[].
	public function record_auto_added( int $user_id, int $group_id ): void;
	public function default_email_level( int $user_id ): string;         // '' when no preference.
	public function set_email_level( int $user_id, int $group_id, string $level ): void;
	public function network_member_ids( string $society_id ): array;     // int[].
	public function get_status( int $network_id ): array;                // [] when never run.
	public function set_status( int $network_id, array $status ): void;
	public function schedule_backfill( int $network_id ): void;
	public function after_chunk(): void;
	public function now(): int;
	public function log( string $message ): void;
}

/**
 * Auto-join rules.
 */
class Hcommons_Auto_Join_Group {

	const ADDED            = 'added';
	const ALREADY_MEMBER   = 'already_member';
	const PREVIOUSLY_ADDED = 'previously_added';
	const BANNED           = 'banned';
	const NO_GROUP         = 'no_group';
	const FAILED           = 'failed';

	/**
	 * Environment.
	 *
	 * @var Hcommons_Auto_Join_Env
	 */
	private $env;

	/**
	 * Member types noted but not yet acted on, as user id => society id => true.
	 *
	 * @var array
	 */
	private $pending = array();

	/**
	 * Constructor.
	 *
	 * @param Hcommons_Auto_Join_Env $env Environment.
	 */
	public function __construct( Hcommons_Auto_Join_Env $env ) {
		$this->env = $env;
	}

	/**
	 * Add a user to a group unless they have been handled before.
	 *
	 * @param int  $user_id  User id.
	 * @param int  $group_id Group id.
	 * @param bool $welcome  Whether to send the welcome message.
	 * @return string One of the class result constants.
	 */
	public function add_user( int $user_id, int $group_id, bool $welcome = true ): string {
		if ( $group_id < 1 || '' === $this->env->group_society( $group_id ) ) {
			return self::NO_GROUP;
		}

		if ( in_array( $group_id, $this->env->auto_added_group_ids( $user_id ), true ) ) {
			return self::PREVIOUSLY_ADDED;
		}

		if ( $this->env->is_banned( $user_id, $group_id ) ) {
			return self::BANNED;
		}

		if ( $this->env->is_member( $user_id, $group_id ) ) {
			$this->env->record_auto_added( $user_id, $group_id );
			return self::ALREADY_MEMBER;
		}

		if ( ! $this->env->join( $user_id, $group_id, $welcome ) ) {
			return self::FAILED;
		}

		$level = $this->env->default_email_level( $user_id );
		$this->env->set_email_level( $user_id, $group_id, '' === $level ? 'no' : $level );
		$this->env->record_auto_added( $user_id, $group_id );

		return self::ADDED;
	}

	/**
	 * Remember that a network's member type was newly added to a person.
	 *
	 * @param int    $user_id    User id.
	 * @param string $society_id Society (member type) id.
	 */
	public function note_type_added( int $user_id, string $society_id ): void {
		if ( '' === $society_id ) {
			return;
		}
		$this->pending[ $user_id ][ $society_id ] = true;
	}

	/**
	 * Act on everything remembered for a user, then forget it. Never throws.
	 *
	 * @param int $user_id User id, or 0 for everyone.
	 */
	public function flush_pending( int $user_id = 0 ): void {
		$user_ids = $user_id > 0 ? array( $user_id ) : array_keys( $this->pending );

		foreach ( $user_ids as $id ) {
			$societies = $this->pending[ $id ] ?? array();
			unset( $this->pending[ $id ] );

			foreach ( array_keys( $societies ) as $society_id ) {
				try {
					$group_id = $this->env->get_group_id( $this->env->network_id_for_society( (string) $society_id ) );
					if ( $group_id > 0 ) {
						$this->add_user( (int) $id, $group_id, true );
					}
				} catch ( \Throwable $e ) {
					$this->env->log( $e->getMessage() );
				}
			}
		}
	}
}

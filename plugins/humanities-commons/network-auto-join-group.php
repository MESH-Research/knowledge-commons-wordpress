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
	public function is_ready(): bool;                                    // BuddyPress groups usable in this request.
	public function pending_societies( int $user_id ): array;            // string[] waiting for a ready request.
	public function add_pending_society( int $user_id, string $society_id ): void;
	public function clear_pending_societies( int $user_id ): void;
	public function has_member_type( int $user_id, string $society_id ): bool; // Only called when ready.
	public function begin_bulk( int $group_id ): void;                   // Before a bulk add slice.
	public function end_bulk( int $group_id ): void;                     // After a bulk add slice, always.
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

		try {
			$joined = $this->env->join( $user_id, $group_id, $welcome );
		} catch ( \Throwable $e ) {
			// The membership may have been saved before a later join handler failed.
			$this->env->log( "user $user_id, group $group_id: join raised: " . $e->getMessage() );
			$joined = $this->env->is_member( $user_id, $group_id );
		}

		if ( ! $joined ) {
			$this->env->log( "user $user_id, group $group_id: could not be added" );
			return self::FAILED;
		}

		// Recorded first, so leaving sticks even if what follows fails.
		$this->env->record_auto_added( $user_id, $group_id );

		try {
			$level = $this->env->default_email_level( $user_id );
			$this->env->set_email_level( $user_id, $group_id, '' === $level ? 'no' : $level );
		} catch ( \Throwable $e ) {
			$this->env->log( "user $user_id, group $group_id: email level not set: " . $e->getMessage() );
		}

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
	 * Act on everything remembered for a user, then forget it. When BuddyPress
	 * groups cannot be used in this request, keep it for a later request
	 * instead. Never throws.
	 *
	 * @param int $user_id User id, or 0 for everyone.
	 */
	public function flush_pending( int $user_id = 0 ): void {
		$user_ids = $user_id > 0 ? array( $user_id ) : array_keys( $this->pending );

		foreach ( $user_ids as $id ) {
			$societies = array_keys( $this->pending[ $id ] ?? array() );
			unset( $this->pending[ $id ] );
			if ( array() === $societies ) {
				continue;
			}

			try {
				$ready = $this->env->is_ready();
			} catch ( \Throwable $e ) {
				$this->env->log( "user $id, societies " . implode( ',', $societies ) . ': ' . $e->getMessage() );
				$ready = false;
			}

			foreach ( $societies as $society_id ) {
				if ( $ready ) {
					$this->act_on_note( (int) $id, (string) $society_id );
					continue;
				}
				try {
					$this->env->add_pending_society( (int) $id, (string) $society_id );
				} catch ( \Throwable $e ) {
					$this->env->log( "user $id, society $society_id: " . $e->getMessage() );
				}
			}
		}
	}

	/**
	 * Act on member types remembered from a request where BuddyPress groups
	 * were not usable. Never throws.
	 *
	 * @param int $user_id User id.
	 */
	public function resume_pending( int $user_id ): void {
		if ( $user_id < 1 ) {
			return;
		}

		try {
			if ( ! $this->env->is_ready() ) {
				return;
			}
			$societies = $this->env->pending_societies( $user_id );
			if ( array() === $societies ) {
				return;
			}
			$this->env->clear_pending_societies( $user_id );
		} catch ( \Throwable $e ) {
			$this->env->log( "user $user_id, waiting societies: " . $e->getMessage() );
			return;
		}

		// The type may have been removed since it was remembered; act only on
		// types the person still holds.
		foreach ( $societies as $society_id ) {
			try {
				$held = $this->env->has_member_type( $user_id, (string) $society_id );
			} catch ( \Throwable $e ) {
				$this->env->log( "user $user_id, society $society_id: " . $e->getMessage() );
				continue;
			}
			if ( $held ) {
				$this->act_on_note( $user_id, (string) $society_id );
			}
		}
	}

	/**
	 * Add a person to the group of a network whose member type they gained.
	 * Never throws.
	 *
	 * @param int    $user_id    User id.
	 * @param string $society_id Society id.
	 */
	private function act_on_note( int $user_id, string $society_id ): void {
		try {
			$network_id = $this->env->network_id_for_society( $society_id );
			if ( $network_id < 1 ) {
				return;
			}
			$group_id = $this->env->get_group_id( $network_id );
			if ( $group_id > 0 && self::NO_GROUP === $this->add_user( $user_id, $group_id, true ) ) {
				$this->env->log( "user $user_id, society $society_id: group $group_id no longer exists" );
			}
		} catch ( \Throwable $e ) {
			$this->env->log( "user $user_id, society $society_id: " . $e->getMessage() );
		}
	}

	const CHUNK       = 200;
	const STALE_AFTER = 7200;
	const RUN_SECONDS = 900;

	/**
	 * Validate and store a network's group.
	 *
	 * @param int    $network_id Network id.
	 * @param string $input      Slug, id or URL; blank turns the feature off.
	 * @return string '' on success, or 'not_found' / 'wrong_network'.
	 */
	public function save_group( int $network_id, string $input ): string {
		$input = trim( $input );
		$old   = $this->env->get_group_id( $network_id );

		if ( '' === $input ) {
			$new = 0;
		} else {
			$new = $this->env->find_group_id( $input );
			if ( $new < 1 || '' === $this->env->group_society( $new ) ) {
				return 'not_found';
			}
			if ( $this->env->group_society( $new ) !== $this->env->society_for_network( $network_id ) ) {
				return 'wrong_network';
			}
		}

		$this->env->set_group_id( $network_id, $new );
		if ( $new !== $old ) {
			$this->env->set_status( $network_id, array() );
		}

		return '';
	}

	/**
	 * Whether a bulk add may be queued now.
	 *
	 * @param int $network_id Network id.
	 */
	public function can_queue( int $network_id ): bool {
		if ( ! $this->has_valid_group( $network_id ) ) {
			return false;
		}

		$status = $this->env->get_status( $network_id );
		if ( array() === $status || 'finished' === ( $status['state'] ?? '' ) ) {
			return true;
		}

		return $this->env->now() - (int) ( $status['updated'] ?? 0 ) > self::STALE_AFTER;
	}

	/**
	 * Queue a bulk add.
	 *
	 * @param int $network_id Network id.
	 */
	public function queue_backfill( int $network_id ): bool {
		if ( ! $this->can_queue( $network_id ) ) {
			return false;
		}

		$this->env->set_status(
			$network_id,
			array(
				'state'     => 'queued',
				'group_id'  => $this->env->get_group_id( $network_id ),
				'total'     => 0,
				'processed' => 0,
				'added'     => 0,
				'last_id'   => 0,
				'updated'   => $this->env->now(),
			)
		);
		$this->env->schedule_backfill( $network_id );

		return true;
	}

	/**
	 * Add current network members to the group, in ascending user id order,
	 * for at most RUN_SECONDS. When time runs out with members left, the run
	 * is queued again and continues after the last user id handled.
	 *
	 * Runs only a bulk add queued for the network's current group.
	 *
	 * @param int $network_id Network id.
	 * @return array Status after this run; the stored status unchanged when
	 *               nothing was queued.
	 */
	public function run_backfill( int $network_id ): array {
		$stored = $this->env->get_status( $network_id );
		if (
			'queued' !== ( $stored['state'] ?? '' )
			|| ! $this->has_valid_group( $network_id )
			|| (int) ( $stored['group_id'] ?? 0 ) !== $this->env->get_group_id( $network_id )
		) {
			return $stored;
		}

		$started  = $this->env->now();
		$group_id = $this->env->get_group_id( $network_id );
		$user_ids = array_unique( array_map( 'intval', $this->env->network_member_ids( $this->env->society_for_network( $network_id ) ) ) );
		sort( $user_ids );

		$status = array(
			'state'     => 'running',
			'group_id'  => $group_id,
			'total'     => (int) ( $stored['total'] ?? 0 ),
			'processed' => (int) ( $stored['processed'] ?? 0 ),
			'added'     => (int) ( $stored['added'] ?? 0 ),
			'last_id'   => (int) ( $stored['last_id'] ?? 0 ),
			'updated'   => $started,
		);
		if ( 0 === $status['processed'] && 0 === $status['last_id'] ) {
			$status['total'] = count( $user_ids );
		}

		$last_id   = $status['last_id'];
		$remaining = array_values(
			array_filter(
				$user_ids,
				function ( $user_id ) use ( $last_id ) {
					return $user_id > $last_id;
				}
			)
		);
		$chunks    = array_chunk( $remaining, self::CHUNK );

		$this->env->set_status( $network_id, $status );
		$this->env->begin_bulk( $group_id );
		try {
			foreach ( $chunks as $index => $chunk ) {
				foreach ( $chunk as $user_id ) {
					try {
						if ( self::ADDED === $this->add_user( $user_id, $group_id, false ) ) {
							++$status['added'];
						}
					} catch ( \Throwable $e ) {
						$this->env->log( "user $user_id, group $group_id: " . $e->getMessage() );
					}
					++$status['processed'];
					$status['last_id'] = $user_id;
				}
				$status['updated'] = $this->env->now();
				$this->env->set_status( $network_id, $status );
				$this->env->after_chunk();

				if ( $index < count( $chunks ) - 1 && $this->env->now() - $started >= self::RUN_SECONDS ) {
					$status['state'] = 'queued';
					$this->env->set_status( $network_id, $status );
					$this->env->schedule_backfill( $network_id );
					return $status;
				}
			}
		} finally {
			$this->env->end_bulk( $group_id );
		}

		$status['state']   = 'finished';
		$status['updated'] = $this->env->now();
		$this->env->set_status( $network_id, $status );

		return $status;
	}

	/**
	 * Whether the network has a group set and that group still exists.
	 *
	 * @param int $network_id Network id.
	 */
	private function has_valid_group( int $network_id ): bool {
		$group_id = $this->env->get_group_id( $network_id );
		return $group_id > 0 && '' !== $this->env->group_society( $group_id );
	}
}

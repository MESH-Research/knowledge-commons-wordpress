<?php
/**
 * Tests for the network auto-join group rules.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/network-auto-join-group-loader.php';

/**
 * In-memory environment for the auto-join rules.
 */
class FakeAutoJoinEnv implements Hcommons_Auto_Join_Env {
	public array $networks      = array();
	public array $group_ids     = array();
	public array $groups        = array();
	public array $members       = array();
	public array $banned        = array();
	public array $auto_added    = array();
	public array $email_prefs   = array();
	public array $email_levels  = array();
	public array $welcomed      = array();
	public array $type_holders  = array();
	public array $status        = array();
	public array $scheduled     = array();
	public array $logged        = array();
	public int $time            = 1000;
	public bool $join_throws    = false;
	public bool $join_fails     = false;

	public function network_id_for_society( string $society_id ): int {
		return (int) ( $this->networks[ $society_id ] ?? 0 );
	}

	public function society_for_network( int $network_id ): string {
		$society = array_search( $network_id, $this->networks, true );
		return false === $society ? '' : (string) $society;
	}

	public function get_group_id( int $network_id ): int {
		return (int) ( $this->group_ids[ $network_id ] ?? 0 );
	}

	public function set_group_id( int $network_id, int $group_id ): void {
		if ( 0 === $group_id ) {
			unset( $this->group_ids[ $network_id ] );
		} else {
			$this->group_ids[ $network_id ] = $group_id;
		}
	}

	public function find_group_id( string $input ): int {
		if ( ctype_digit( $input ) && isset( $this->groups[ (int) $input ] ) ) {
			return (int) $input;
		}
		foreach ( $this->groups as $id => $group ) {
			if ( $group['slug'] === $input ) {
				return (int) $id;
			}
		}
		return 0;
	}

	public function group_society( int $group_id ): string {
		return (string) ( $this->groups[ $group_id ]['society'] ?? '' );
	}

	public function is_member( int $user_id, int $group_id ): bool {
		return in_array( $user_id, $this->members[ $group_id ] ?? array(), true );
	}

	public function is_banned( int $user_id, int $group_id ): bool {
		return in_array( $user_id, $this->banned[ $group_id ] ?? array(), true );
	}

	public function join( int $user_id, int $group_id, bool $welcome ): bool {
		if ( $this->join_throws ) {
			throw new RuntimeException( 'join failed' );
		}
		if ( $this->join_fails ) {
			return false;
		}
		$this->members[ $group_id ][] = $user_id;
		if ( $welcome ) {
			$this->welcomed[] = "$user_id:$group_id";
		}
		return true;
	}

	public function auto_added_group_ids( int $user_id ): array {
		return $this->auto_added[ $user_id ] ?? array();
	}

	public function record_auto_added( int $user_id, int $group_id ): void {
		$ids = $this->auto_added[ $user_id ] ?? array();
		if ( ! in_array( $group_id, $ids, true ) ) {
			$ids[] = $group_id;
		}
		$this->auto_added[ $user_id ] = $ids;
	}

	public function default_email_level( int $user_id ): string {
		return (string) ( $this->email_prefs[ $user_id ] ?? '' );
	}

	public function set_email_level( int $user_id, int $group_id, string $level ): void {
		$this->email_levels[ "$user_id:$group_id" ] = $level;
	}

	public function network_member_ids( string $society_id ): array {
		return $this->type_holders[ $society_id ] ?? array();
	}

	public function get_status( int $network_id ): array {
		return $this->status[ $network_id ] ?? array();
	}

	public function set_status( int $network_id, array $status ): void {
		$this->status[ $network_id ] = $status;
	}

	public function schedule_backfill( int $network_id ): void {
		$this->scheduled[] = $network_id;
	}

	public function after_chunk(): void {
	}

	public function now(): int {
		return $this->time;
	}

	public function log( string $message ): void {
		$this->logged[] = $message;
	}
}

class NetworkAutoJoinGroupTest extends TestCase {

	/** @var FakeAutoJoinEnv */
	private $env;

	/** @var Hcommons_Auto_Join_Group */
	private $service;

	protected function setUp(): void {
		$this->env            = new FakeAutoJoinEnv();
		$this->env->groups[7] = array(
			'society' => 'stemedplus',
			'slug'    => 'stemedplus-group',
		);
		$this->env->networks  = array(
			'stemedplus' => 5,
			'mla'        => 3,
		);
		$this->env->group_ids = array( 5 => 7 );
		$this->service        = new Hcommons_Auto_Join_Group( $this->env );
	}

	public function test_new_network_member_joins_the_network_group() {
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending( 42 );
		$this->assertContains( 42, $this->env->members[7] );
	}

	public function test_nothing_happens_until_flushed() {
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->assertEmpty( $this->env->members[7] ?? array() );
	}

	public function test_network_without_a_group_adds_nobody() {
		$this->service->note_type_added( 42, 'mla' );
		$this->service->flush_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
	}

	public function test_unknown_member_type_is_ignored() {
		$this->service->note_type_added( 42, 'not-a-network' );
		$this->service->flush_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
	}

	public function test_two_networks_gained_at_once_join_both_groups() {
		$this->env->groups[9]    = array(
			'society' => 'mla',
			'slug'    => 'mla-all',
		);
		$this->env->group_ids[3] = 9;
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->note_type_added( 42, 'mla' );
		$this->service->flush_pending( 42 );
		$this->assertContains( 42, $this->env->members[7] );
		$this->assertContains( 42, $this->env->members[9] );
	}

	public function test_flush_for_one_person_leaves_others_pending() {
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->note_type_added( 43, 'stemedplus' );
		$this->service->flush_pending( 42 );
		$this->assertSame( array( 42 ), $this->env->members[7] );
		$this->service->flush_pending();
		$this->assertSame( array( 42, 43 ), $this->env->members[7] );
	}

	public function test_flushing_twice_does_not_act_twice() {
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending( 42 );
		$this->env->members[7] = array();
		$this->env->auto_added = array();
		$this->service->flush_pending( 42 );
		$this->assertSame( array(), $this->env->members[7] );
	}

	public function test_a_failure_while_adding_does_not_escape() {
		$this->env->join_throws = true;
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending( 42 ); // Must not throw.
		$this->assertEmpty( $this->env->members[7] ?? array() );
	}

	public function test_new_person_is_added_to_the_group() {
		$this->assertSame( 'added', $this->service->add_user( 42, 7 ) );
		$this->assertContains( 42, $this->env->members[7] );
	}

	public function test_added_person_gets_their_own_default_email_level() {
		$this->env->email_prefs[42] = 'dig';
		$this->service->add_user( 42, 7 );
		$this->assertSame( 'dig', $this->env->email_levels['42:7'] );
	}

	public function test_added_person_with_no_preference_gets_no_email() {
		$this->service->add_user( 42, 7 );
		$this->assertSame( 'no', $this->env->email_levels['42:7'] );
	}

	public function test_person_who_left_is_not_added_again() {
		$this->service->add_user( 42, 7 );
		$this->env->members[7] = array(); // They leave.
		$this->assertSame( 'previously_added', $this->service->add_user( 42, 7 ) );
		$this->assertNotContains( 42, $this->env->members[7] );
	}

	public function test_existing_member_is_left_alone_and_remembered() {
		$this->env->members[7]           = array( 42 );
		$this->env->email_levels['42:7'] = 'supersub';
		$this->assertSame( 'already_member', $this->service->add_user( 42, 7 ) );
		$this->assertSame( 'supersub', $this->env->email_levels['42:7'] );
		$this->env->members[7] = array(); // They leave later.
		$this->assertSame( 'previously_added', $this->service->add_user( 42, 7 ) );
	}

	public function test_banned_person_is_not_added() {
		$this->env->banned[7] = array( 42 );
		$this->assertSame( 'banned', $this->service->add_user( 42, 7 ) );
		$this->assertNotContains( 42, $this->env->members[7] ?? array() );
	}

	public function test_missing_group_adds_nobody() {
		$this->assertSame( 'no_group', $this->service->add_user( 42, 0 ) );
		$this->assertSame( 'no_group', $this->service->add_user( 42, 999 ) ); // Deleted group.
	}

	public function test_failed_join_is_not_remembered() {
		$this->env->join_fails = true;
		$this->assertSame( 'failed', $this->service->add_user( 42, 7 ) );
		$this->env->join_fails = false;
		$this->assertSame( 'added', $this->service->add_user( 42, 7 ) );
	}

	public function test_welcome_is_sent_only_when_asked() {
		$this->service->add_user( 42, 7 );
		$this->service->add_user( 43, 7, false );
		$this->assertSame( array( '42:7' ), $this->env->welcomed );
	}
}

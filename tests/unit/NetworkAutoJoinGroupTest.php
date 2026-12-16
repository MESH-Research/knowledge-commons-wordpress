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
	public array $join_throws_for = array();
	public bool $ready          = true;
	public array $pending       = array();
	public int $seconds_per_join = 0;
	public bool $email_throws   = false;
	public bool $join_throws_after_adding = false;
	public array $bulk_open     = array();
	public array $states_at_join = array();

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
		if ( false !== strpos( $input, '://' ) ) {
			$parts = array_values( array_filter( explode( '/', (string) parse_url( $input, PHP_URL_PATH ) ), 'strlen' ) );
			$input = $parts ? end( $parts ) : '';
		}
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
		if ( $this->join_throws || in_array( $user_id, $this->join_throws_for, true ) ) {
			throw new RuntimeException( 'join failed' );
		}
		if ( $this->join_fails ) {
			return false;
		}
		$this->members[ $group_id ][] = $user_id;
		if ( $this->join_throws_after_adding ) {
			throw new RuntimeException( 'join failed after saving' );
		}
		$this->time                  += $this->seconds_per_join;
		$this->states_at_join[]       = array_map(
			function ( $status ) {
				return $status['state'] ?? '';
			},
			$this->status
		);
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
		if ( $this->email_throws ) {
			throw new RuntimeException( 'email level failed' );
		}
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

	public function is_ready(): bool {
		return $this->ready;
	}

	public function pending_societies( int $user_id ): array {
		return $this->pending[ $user_id ] ?? array();
	}

	public function add_pending_society( int $user_id, string $society_id ): void {
		if ( ! in_array( $society_id, $this->pending[ $user_id ] ?? array(), true ) ) {
			$this->pending[ $user_id ][] = $society_id;
		}
	}

	public function clear_pending_societies( int $user_id ): void {
		unset( $this->pending[ $user_id ] );
	}

	public function has_member_type( int $user_id, string $society_id ): bool {
		return in_array( $user_id, $this->type_holders[ $society_id ] ?? array(), true );
	}

	public function begin_bulk( int $group_id ): void {
		$this->bulk_open[ $group_id ] = true;
	}

	public function end_bulk( int $group_id ): void {
		unset( $this->bulk_open[ $group_id ] );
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
		$this->env->groups[7]['slug'] = 'everyone';
		$this->env->groups[9]         = array(
			'society' => 'mla',
			'slug'    => 'mla-all',
		);
		$this->env->time              = 1000000;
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
		$this->env->group_ids[0] = 7; // As WordPress reads network 0 as the current network.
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

	public function test_group_can_be_set_by_slug_id_or_url() {
		$this->env->group_ids = array();
		$this->assertSame( '', $this->service->save_group( 5, 'everyone' ) );
		$this->assertSame( 7, $this->env->group_ids[5] );
		$this->assertSame( '', $this->service->save_group( 5, '7' ) );
		$this->assertSame( '', $this->service->save_group( 5, 'https://stemedplus.example.org/groups/everyone/' ) );
		$this->assertSame( 7, $this->env->group_ids[5] );
	}

	public function test_blank_input_turns_the_feature_off() {
		$this->assertSame( '', $this->service->save_group( 5, '  ' ) );
		$this->assertSame( 0, $this->env->get_group_id( 5 ) );
	}

	public function test_unknown_group_is_rejected_and_previous_value_kept() {
		$this->assertSame( 'not_found', $this->service->save_group( 5, 'no-such-group' ) );
		$this->assertSame( 7, $this->env->group_ids[5] );
	}

	public function test_group_from_another_network_is_rejected() {
		$this->assertSame( 'wrong_network', $this->service->save_group( 5, 'mla-all' ) );
		$this->assertSame( 7, $this->env->group_ids[5] );
	}

	public function test_changing_the_group_resets_the_bulk_add_status() {
		$this->env->groups[8] = array(
			'society' => 'stemedplus',
			'slug'    => 'other',
		);
		$this->env->status[5] = array(
			'state'     => 'finished',
			'group_id'  => 7,
			'total'     => 1,
			'processed' => 1,
			'added'     => 1,
			'updated'   => 1,
		);
		$this->service->save_group( 5, 'other' );
		$this->assertSame( array(), $this->env->get_status( 5 ) );
	}

	public function test_saving_the_same_group_keeps_the_status() {
		$this->env->status[5] = array(
			'state'     => 'finished',
			'group_id'  => 7,
			'total'     => 1,
			'processed' => 1,
			'added'     => 1,
			'updated'   => 1,
		);
		$this->service->save_group( 5, 'everyone' );
		$this->assertSame( 'finished', $this->env->get_status( 5 )['state'] );
	}

	public function test_bulk_add_cannot_be_queued_without_a_group() {
		$this->env->group_ids = array();
		$this->assertFalse( $this->service->queue_backfill( 5 ) );
		$this->assertSame( array(), $this->env->scheduled );
	}

	public function test_queueing_schedules_the_run_and_marks_it_queued() {
		$this->assertTrue( $this->service->queue_backfill( 5 ) );
		$this->assertSame( array( 5 ), $this->env->scheduled );
		$this->assertSame( 'queued', $this->env->get_status( 5 )['state'] );
	}

	public function test_cannot_queue_while_one_is_queued_or_running() {
		$this->service->queue_backfill( 5 );
		$this->assertFalse( $this->service->queue_backfill( 5 ) );
		$this->assertSame( array( 5 ), $this->env->scheduled );
	}

	public function test_a_stuck_run_can_be_queued_again_after_two_hours() {
		$this->env->status[5] = array(
			'state'     => 'running',
			'group_id'  => 7,
			'total'     => 10,
			'processed' => 3,
			'added'     => 3,
			'updated'   => 1000000,
		);
		$this->env->time      = 1000000 + 7200;
		$this->assertFalse( $this->service->can_queue( 5 ) );
		$this->env->time = 1000000 + 7201;
		$this->assertTrue( $this->service->can_queue( 5 ) );
	}

	public function test_bulk_add_adds_every_current_network_member() {
		$this->env->type_holders['stemedplus'] = array( 1, 2, 3 );
		$this->env->type_holders['mla']        = array( 4 );
		$this->service->queue_backfill( 5 );
		$status = $this->service->run_backfill( 5 );
		$this->assertSame( array( 1, 2, 3 ), $this->env->members[7] );
		$this->assertSame( 'finished', $status['state'] );
		$this->assertSame( 3, $status['total'] );
		$this->assertSame( 3, $status['processed'] );
		$this->assertSame( 3, $status['added'] );
		$this->assertSame( $status, $this->env->get_status( 5 ) );
	}

	public function test_bulk_add_skips_members_banned_and_people_who_left() {
		$this->env->type_holders['stemedplus'] = array( 1, 2, 3, 4 );
		$this->env->members[7]                 = array( 1 );
		$this->env->banned[7]                  = array( 2 );
		$this->env->auto_added[3]              = array( 7 );
		$this->service->queue_backfill( 5 );
		$status = $this->service->run_backfill( 5 );
		$this->assertSame( array( 1, 4 ), $this->env->members[7] );
		$this->assertSame( 1, $status['added'] );
		$this->assertSame( 4, $status['processed'] );
	}

	public function test_bulk_add_does_not_send_welcome_emails() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$this->service->run_backfill( 5 );
		$this->assertSame( array(), $this->env->welcomed );
	}

	public function test_running_the_bulk_add_twice_adds_nobody_twice() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$this->service->run_backfill( 5 );
		$this->assertTrue( $this->service->queue_backfill( 5 ) );
		$status = $this->service->run_backfill( 5 );
		$this->assertSame( array( 1, 2 ), $this->env->members[7] );
		$this->assertSame( 0, $status['added'] );
		$this->assertSame( 2, $status['processed'] );
		$this->assertSame( 'finished', $status['state'] );
	}

	public function test_bulk_add_carries_on_past_a_person_who_fails() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->env->join_throws_for            = array( 1 );
		$this->service->queue_backfill( 5 );
		$status = $this->service->run_backfill( 5 );
		$this->assertSame( array( 2 ), $this->env->members[7] );
		$this->assertSame( 2, $status['processed'] );
	}

	public function test_bulk_add_with_no_group_does_nothing() {
		$this->env->group_ids                  = array();
		$this->env->type_holders['stemedplus'] = array( 1 );
		$this->assertSame( array(), $this->service->run_backfill( 5 ) );
		$this->assertSame( array(), array_filter( $this->env->members ) );
	}

	public function test_joins_wait_until_buddypress_is_ready() {
		$this->env->ready = false;
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array( 'stemedplus' ), $this->env->pending_societies( 42 ) );
	}

	public function test_end_of_request_flush_also_waits_until_buddypress_is_ready() {
		$this->env->ready = false;
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending();
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array( 'stemedplus' ), $this->env->pending_societies( 42 ) );
	}

	public function test_waiting_join_happens_on_the_next_ready_request() {
		$this->env->ready = false;
		$this->service->note_type_added( 42, 'stemedplus' );
		$this->service->flush_pending( 42 );
		$this->env->ready                      = true;
		$this->env->type_holders['stemedplus'] = array( 42 );
		$this->service->resume_pending( 42 );
		$this->assertContains( 42, $this->env->members[7] );
		$this->assertSame( array( '42:7' ), $this->env->welcomed );
		$this->assertSame( array(), $this->env->pending_societies( 42 ) );
	}

	public function test_resuming_while_not_ready_keeps_what_is_waiting() {
		$this->env->pending[42] = array( 'stemedplus' );
		$this->env->ready       = false;
		$this->service->resume_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array( 'stemedplus' ), $this->env->pending_societies( 42 ) );
	}

	public function test_resuming_with_nothing_waiting_changes_nothing() {
		$this->service->resume_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array(), $this->env->auto_added );
		$this->assertSame( array(), $this->env->pending );
	}

	public function test_a_failure_while_resuming_does_not_escape() {
		$this->env->pending[42]                = array( 'stemedplus' );
		$this->env->type_holders['stemedplus'] = array( 42 );
		$this->env->join_throws                = true;
		$this->service->resume_pending( 42 ); // Must not throw.
		$this->assertEmpty( $this->env->members[7] ?? array() );
	}

	public function test_resuming_twice_does_not_act_twice() {
		$this->env->pending[42]                = array( 'stemedplus' );
		$this->env->type_holders['stemedplus'] = array( 42 );
		$this->service->resume_pending( 42 );
		$this->env->members[7] = array();
		$this->env->auto_added = array();
		$this->service->resume_pending( 42 );
		$this->assertSame( array(), $this->env->members[7] );
	}

	public function test_resuming_for_no_user_does_nothing() {
		$this->env->pending[0] = array( 'stemedplus' );
		$this->service->resume_pending( 0 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
	}

	public function test_waiting_unknown_member_type_is_ignored_on_resume() {
		$this->env->group_ids[0]                  = 7;
		$this->env->pending[42]                   = array( 'not-a-network' );
		$this->env->type_holders['not-a-network'] = array( 42 );
		$this->service->resume_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
	}

	public function test_bulk_add_shows_as_running_while_it_works() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$this->service->run_backfill( 5 );
		$this->assertSame( 'running', $this->env->states_at_join[0][5] );
	}

	public function test_bulk_add_that_runs_out_of_time_continues_later() {
		$ids                                   = range( 1, 450 );
		$this->env->type_holders['stemedplus'] = array_reverse( $ids );
		$this->env->seconds_per_join           = 3; // 200 joins = 600s; 400 joins = 1200s.
		$this->service->queue_backfill( 5 );
		$this->env->scheduled = array();

		$status = $this->service->run_backfill( 5 );
		$this->assertSame( 'queued', $status['state'] );
		$this->assertSame( $status, $this->env->get_status( 5 ) );
		$this->assertSame( array( 5 ), $this->env->scheduled );
		$this->assertSame( 450, $status['total'] );
		$this->assertGreaterThan( 0, $status['added'] );
		$this->assertLessThan( 450, $status['added'] );
		$this->assertSame( $status['added'], count( $this->env->members[7] ) );
		$this->assertSame( array(), $this->env->bulk_open );

		$status = $this->service->run_backfill( 5 );
		$this->assertSame( 'finished', $status['state'] );
		$this->assertSame( 450, $status['total'] );
		$this->assertSame( 450, $status['processed'] );
		$this->assertSame( 450, $status['added'] );
		$members = $this->env->members[7];
		sort( $members );
		$this->assertSame( $ids, $members );
		$this->assertSame( array(), $this->env->bulk_open );
	}

	public function test_bulk_add_with_nothing_queued_does_nothing() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->assertSame( array(), $this->service->run_backfill( 5 ) );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array(), $this->env->get_status( 5 ) );
	}

	public function test_bulk_add_queued_for_an_old_group_does_nothing_for_the_new_one() {
		$this->env->groups[8]                  = array(
			'society' => 'stemedplus',
			'slug'    => 'other',
		);
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$this->service->save_group( 5, 'other' );
		$this->service->run_backfill( 5 );
		$this->assertSame( array(), $this->env->members[8] ?? array() );
		$this->assertSame( array(), $this->env->get_status( 5 ) );
	}

	public function test_bulk_add_queued_for_a_group_that_is_no_longer_set_does_nothing() {
		$this->env->groups[8]                  = array(
			'society' => 'stemedplus',
			'slug'    => 'other',
		);
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$this->env->group_ids[5] = 8; // Changed without the status being reset.
		$queued                  = $this->env->get_status( 5 );
		$this->assertSame( $queued, $this->service->run_backfill( 5 ) );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( $queued, $this->env->get_status( 5 ) );
	}

	public function test_running_again_without_queueing_adds_nobody_and_keeps_the_status() {
		$this->env->type_holders['stemedplus'] = array( 1, 2 );
		$this->service->queue_backfill( 5 );
		$finished = $this->service->run_backfill( 5 );
		$this->env->members[7]                 = array();
		$this->env->auto_added                 = array();
		$this->env->time                      += 10;
		$this->assertSame( $finished, $this->service->run_backfill( 5 ) );
		$this->assertSame( array(), $this->env->members[7] );
		$this->assertSame( $finished, $this->env->get_status( 5 ) );
	}

	public function test_waiting_join_is_dropped_when_the_member_type_has_gone() {
		$this->env->pending[42] = array( 'stemedplus' );
		$this->service->resume_pending( 42 );
		$this->assertSame( array(), array_filter( $this->env->members ) );
		$this->assertSame( array(), $this->env->pending_societies( 42 ) );
	}

	public function test_waiting_join_happens_while_the_member_type_is_held() {
		$this->env->pending[42]                = array( 'stemedplus' );
		$this->env->type_holders['stemedplus'] = array( 42 );
		$this->service->resume_pending( 42 );
		$this->assertContains( 42, $this->env->members[7] );
	}

	public function test_only_waiting_networks_still_held_are_joined() {
		$this->env->group_ids[3]               = 9;
		$this->env->pending[42]                = array( 'stemedplus', 'mla' );
		$this->env->type_holders['mla']        = array( 42 );
		$this->service->resume_pending( 42 );
		$this->assertSame( array( 42 ), $this->env->members[9] );
		$this->assertSame( array(), $this->env->members[7] ?? array() );
		$this->assertSame( array(), $this->env->pending_societies( 42 ) );
	}

	public function test_person_is_remembered_even_when_setting_their_email_level_fails() {
		$this->env->email_throws = true;
		try {
			$this->service->add_user( 42, 7 );
		} catch ( \Throwable $e ) {
			unset( $e ); // Either outcome is acceptable; what matters is below.
		}
		$this->assertContains( 42, $this->env->members[7] );
		$this->env->members[7] = array(); // They leave.
		$this->assertSame( 'previously_added', $this->service->add_user( 42, 7 ) );
	}

	public function test_join_that_fails_after_adding_counts_as_added() {
		$this->env->join_throws_after_adding = true;
		$this->assertSame( 'added', $this->service->add_user( 42, 7 ) );
		$this->assertSame( 'no', $this->env->email_levels['42:7'] );
		$this->env->join_throws_after_adding = false;
		$this->env->members[7]               = array(); // They leave.
		$this->assertSame( 'previously_added', $this->service->add_user( 42, 7 ) );
	}

	public function test_join_that_fails_before_adding_is_a_failure_and_not_remembered() {
		$this->env->join_throws = true;
		$this->assertSame( 'failed', $this->service->add_user( 42, 7 ) );
		$this->assertSame( array(), $this->env->auto_added );
	}
}

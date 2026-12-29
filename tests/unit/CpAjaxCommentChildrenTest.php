<?php
/**
 * Tests for cpajax_get_children(), which looks up the replies to a comment
 * when a comment thread is reassigned to another paragraph.
 *
 * The comment ID reaches this lookup from an AJAX request that logged-out
 * visitors can make, so whatever is passed must only ever be treated as a
 * comment ID: it must not be able to widen the lookup to other comments or
 * break the query.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cpajax-comments-loader.php';

class CpAjaxCommentChildrenTest extends TestCase {

	protected function setUp(): void {
		$wpdb = new CpAjax_Fake_Wpdb();

		// Two top-level comments; comment 7 has three replies and one
		// grandchild, comment 8 has a single reply.
		$wpdb->insert_comment( 7, 0, '2026-01-01 09:00:00', 'first thread' );
		$wpdb->insert_comment( 8, 0, '2026-01-01 09:30:00', 'second thread' );
		$wpdb->insert_comment( 11, 7, '2026-01-03 10:00:00', 'latest reply' );
		$wpdb->insert_comment( 12, 7, '2026-01-01 10:00:00', 'earliest reply' );
		$wpdb->insert_comment( 13, 7, '2026-01-02 10:00:00', 'middle reply' );
		$wpdb->insert_comment( 14, 12, '2026-01-04 10:00:00', 'grandchild' );
		$wpdb->insert_comment( 15, 8, '2026-01-05 10:00:00', 'reply to second thread' );

		$GLOBALS['wpdb'] = $wpdb;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	private function child_ids( $comment_id ) {
		return array_map(
			function ( $comment ) {
				return (int) $comment->comment_ID;
			},
			cpajax_get_children( $comment_id )
		);
	}

	public function test_returns_the_direct_replies_oldest_first() {
		$this->assertSame( array( 12, 13, 11 ), $this->child_ids( 7 ) );
	}

	public function test_returns_full_comment_rows() {
		$children = cpajax_get_children( 8 );

		$this->assertCount( 1, $children );
		$this->assertSame( 'reply to second thread', $children[0]->comment_content );
		$this->assertEquals( 8, $children[0]->comment_parent );
	}

	public function test_excludes_grandchildren_and_other_threads() {
		$ids = $this->child_ids( 7 );

		$this->assertNotContains( 14, $ids );
		$this->assertNotContains( 15, $ids );
	}

	public function test_returns_nothing_for_a_comment_without_replies() {
		$this->assertSame( array(), cpajax_get_children( 15 ) );
	}

	public function test_accepts_the_id_as_a_numeric_string() {
		$this->assertSame( array( 12, 13, 11 ), $this->child_ids( '7' ) );
	}

	public function test_sql_in_the_id_cannot_widen_the_lookup_to_every_comment() {
		$this->assertSame( array(), $this->child_ids( "999' OR '1'='1" ) );
	}

	public function test_sql_after_a_real_id_still_returns_only_that_comments_replies() {
		$this->assertSame( array( 15 ), $this->child_ids( "8' OR comment_parent = '7" ) );
	}

	public function test_a_stray_quote_in_the_id_does_not_break_the_query() {
		$this->assertSame( array( 15 ), $this->child_ids( "8'" ) );
	}
}

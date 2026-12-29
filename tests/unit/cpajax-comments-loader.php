<?php
/**
 * Loads CommentPress Core's AJAX comments file with an in-memory stand-in for
 * $wpdb, so its queries run against a real SQL engine without WordPress or
 * MySQL. Relies on the add_action()/add_filter() stubs from bootstrap.php.
 */

if ( ! class_exists( 'CpAjax_Fake_Wpdb' ) ) {

	/**
	 * Minimal $wpdb backed by SQLite. Queries are genuinely executed, so a
	 * value that escapes its place in the statement changes the rows returned
	 * exactly as it would against MySQL.
	 */
	class CpAjax_Fake_Wpdb {

		public $comments = 'wp_comments';

		private $pdo;

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->exec(
				'CREATE TABLE wp_comments (
					comment_ID INTEGER PRIMARY KEY,
					comment_parent INTEGER NOT NULL DEFAULT 0,
					comment_date TEXT NOT NULL,
					comment_content TEXT NOT NULL
				)'
			);
		}

		public function insert_comment( $id, $parent, $date, $content = '' ) {
			$statement = $this->pdo->prepare( 'INSERT INTO wp_comments VALUES ( ?, ?, ?, ? )' );
			$statement->execute( array( $id, $parent, $date, $content ) );
		}

		/**
		 * Same contract as wpdb::prepare() for the placeholders in use: %d is
		 * cast to an integer, %s is escaped and quoted.
		 */
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}

			return preg_replace_callback(
				'/%([ds])/',
				function ( $match ) use ( &$args ) {
					$value = array_shift( $args );
					if ( 'd' === $match[1] ) {
						return (string) intval( $value );
					}
					return "'" . str_replace( "'", "''", (string) $value ) . "'";
				},
				$query
			);
		}

		public function get_results( $query ) {
			return $this->pdo->query( $query )->fetchAll( PDO::FETCH_OBJ );
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/plugins/commentpress-core/commentpress-ajax/cp-ajax-comments.php';

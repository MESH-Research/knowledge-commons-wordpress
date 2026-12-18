<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/hc-footer-loader.php';

/**
 * Every ordinary site on the install carries a small "This site is part of
 * Knowledge Commons" strip at the very bottom of the page. Sites on the
 * STEMEd+ network are the exception: they must not print it.
 *
 * The current blog is always an ordinary site here (see hc-footer-loader.php).
 */
class HcFooterTest extends TestCase {

	private $previous_society_id;

	protected function setUp(): void {
		parent::setUp();
		$this->previous_society_id   = Humanities_Commons::$society_id;
		$GLOBALS['_mock_theme_name'] = 'Twenty Twenty-Five';
		unset( $GLOBALS['_hc_mock']['current_blog_id'] );
	}

	protected function tearDown(): void {
		Humanities_Commons::$society_id = $this->previous_society_id;
		unset( $GLOBALS['_mock_theme_name'] );
		parent::tearDown();
	}

	private function renderFooterOnNetwork( string $society_id ): string {
		Humanities_Commons::$society_id = $society_id;

		ob_start();
		try {
			hcommons_wp_footer();
		} finally {
			$output = ob_get_clean();
		}

		return $output;
	}

	public function test_a_site_on_the_stemedplus_network_prints_no_network_footer(): void {
		$this->assertSame( '', $this->renderFooterOnNetwork( 'stemedplus' ) );
	}

	/**
	 * @dataProvider otherNetworks
	 */
	public function test_a_site_on_any_other_network_still_prints_the_network_footer( string $society_id ): void {
		$this->assertStringContainsString(
			'id="hcommons-network-footer"',
			$this->renderFooterOnNetwork( $society_id )
		);
	}

	public function otherNetworks(): array {
		return [
			'Knowledge Commons' => [ 'hc' ],
			'MLA'               => [ 'mla' ],
			'MSU'               => [ 'msu' ],
			'HASTAC'            => [ 'hastac' ],
		];
	}
}

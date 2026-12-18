<?php

use PHPUnit\Framework\TestCase;

/**
 * scripts/build-scripts/render-task-definition.py turns a task definition
 * template from config/<branch>/ into the definition CI registers for one
 * build.
 *
 * The templates name images by the branch's floating tag (…-app:staging).
 * The rendered definition names the exact build instead
 * (…-app:staging-v2.0.0-abc1234) and carries a "release" tag identifying it
 * (staging-app-v2-0-0-abc1234), so a registered revision always runs the
 * commit it was built from.
 */
class RenderTaskDefinitionTest extends TestCase {

	private const SCRIPT   = __DIR__ . '/../../scripts/build-scripts/render-task-definition.py';
	private const REGISTRY = '123456789012.dkr.ecr.us-east-1.amazonaws.com';

	private string $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/kc-taskdef-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir, 0755, true );
	}

	protected function tearDown(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		parent::tearDown();
	}

	/** A template shaped like the real ones: an app and an nginx container. */
	private function template( array $overrides = [] ): array {
		return array_replace(
			[
				'family'               => 'commons-wordpress-staging-app',
				'cpu'                  => '1536',
				'memory'               => '6144',
				'networkMode'          => 'bridge',
				'containerDefinitions' => [
					[
						'name'    => 'app',
						'image'   => self::REGISTRY . '/commons-wordpress-app:staging',
						'secrets' => [
							[
								'name'      => 'DB_HOST',
								'valueFrom' => 'arn:aws:secretsmanager:us-east-1:123456789012:secret:x:DB_HOST::',
							],
						],
					],
					[
						'name'  => 'nginx',
						'image' => self::REGISTRY . '/commons-wordpress-nginx:staging',
					],
				],
				'tags'                 => [
					[
						'key'   => 'application',
						'value' => 'kc',
					],
					[
						'key'   => 'environment',
						'value' => 'staging',
					],
				],
			],
			$overrides
		);
	}

	/** @return array{0:int,1:string} exit status and stdout. */
	private function run_script( string $template_contents, string $branch, string $build_tag ): array {
		$path = $this->dir . '/task-definition.json';
		file_put_contents( $path, $template_contents );
		$cmd = 'python3 ' . escapeshellarg( self::SCRIPT ) . ' ' . escapeshellarg( $path )
			. ' ' . escapeshellarg( $branch ) . ' ' . escapeshellarg( $build_tag );
		exec( $cmd . ' 2>/dev/null', $out, $rc );
		return [ $rc, implode( "\n", $out ) ];
	}

	/** Render a template that is expected to succeed and decode the result. */
	private function render( array $template, string $branch = 'staging', string $build_tag = 'staging-v2.0.0-abc1234' ): array {
		[ $rc, $out ] = $this->run_script( json_encode( $template ), $branch, $build_tag );
		$this->assertSame( 0, $rc, 'render should succeed' );
		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded, 'output should be a JSON object' );
		return $decoded;
	}

	/** @return array<string,string> tag key => value. */
	private function tags( array $definition ): array {
		$tags = [];
		foreach ( $definition['tags'] ?? [] as $tag ) {
			$tags[ $tag['key'] ] = $tag['value'];
		}
		return $tags;
	}

	/** @return array<string,string> container name => image. */
	private function images( array $definition ): array {
		$images = [];
		foreach ( $definition['containerDefinitions'] as $container ) {
			$images[ $container['name'] ] = $container['image'];
		}
		return $images;
	}

	public function test_branch_tagged_images_are_pinned_to_the_build_tag(): void {
		$rendered = $this->render( $this->template() );

		$this->assertSame(
			[
				'app'   => self::REGISTRY . '/commons-wordpress-app:staging-v2.0.0-abc1234',
				'nginx' => self::REGISTRY . '/commons-wordpress-nginx:staging-v2.0.0-abc1234',
			],
			$this->images( $rendered )
		);
	}

	public function test_images_not_on_the_branch_tag_are_left_alone(): void {
		$template                           = $this->template();
		$template['containerDefinitions'][] = [
			'name'  => 'sidecar',
			'image' => 'public.ecr.aws/example/agent:1.4.2',
		];
		$template['containerDefinitions'][] = [
			'name'  => 'untagged',
			'image' => 'public.ecr.aws/example/helper',
		];
		$template['containerDefinitions'][] = [
			'name'  => 'digest',
			'image' => 'public.ecr.aws/example/pinned@sha256:' . str_repeat( 'a', 64 ),
		];

		$images = $this->images( $this->render( $template ) );

		$this->assertSame( 'public.ecr.aws/example/agent:1.4.2', $images['sidecar'] );
		$this->assertSame( 'public.ecr.aws/example/helper', $images['untagged'] );
		$this->assertSame( 'public.ecr.aws/example/pinned@sha256:' . str_repeat( 'a', 64 ), $images['digest'] );
	}

	public function test_a_registry_port_is_not_mistaken_for_an_image_tag(): void {
		$template                                     = $this->template();
		$template['containerDefinitions'][0]['image'] = 'registry.example:5000/commons-wordpress-app:staging';
		$template['containerDefinitions'][1]['image'] = 'registry.example:5000/commons-wordpress-nginx';

		$images = $this->images( $this->render( $template ) );

		$this->assertSame( 'registry.example:5000/commons-wordpress-app:staging-v2.0.0-abc1234', $images['app'] );
		$this->assertSame( 'registry.example:5000/commons-wordpress-nginx', $images['nginx'] );
	}

	public function test_release_tag_names_branch_role_version_and_commit(): void {
		$tags = $this->tags( $this->render( $this->template() ) );

		$this->assertSame( 'staging-app-v2-0-0-abc1234', $tags['release'] );
	}

	public function test_release_tag_takes_its_role_from_the_family(): void {
		$template = $this->template( [ 'family' => 'commons-wordpress-prod-cron' ] );
		$template['containerDefinitions'][0]['image'] = self::REGISTRY . '/commons-wordpress-app:production';
		$template['containerDefinitions'][1]['image'] = self::REGISTRY . '/commons-wordpress-nginx:production';

		$tags = $this->tags( $this->render( $template, 'production', 'production-v2.1.13-0f9e8d7' ) );

		$this->assertSame( 'production-cron-v2-1-13-0f9e8d7', $tags['release'] );
	}

	public function test_release_tag_still_names_the_branch_when_the_build_tag_omits_it(): void {
		// main's build tags carry no branch prefix (v2.0.0-abc1234).
		$template = $this->template();
		$template['containerDefinitions'][0]['image'] = self::REGISTRY . '/commons-wordpress-app:main';
		$template['containerDefinitions'][1]['image'] = self::REGISTRY . '/commons-wordpress-nginx:main';

		$rendered = $this->render( $template, 'main', 'v2.0.0-abc1234' );

		$this->assertSame( 'main-app-v2-0-0-abc1234', $this->tags( $rendered )['release'] );
		$this->assertSame( self::REGISTRY . '/commons-wordpress-app:v2.0.0-abc1234', $this->images( $rendered )['app'] );
	}

	public function test_existing_tags_are_kept_alongside_the_release_tag(): void {
		$tags = $this->tags( $this->render( $this->template() ) );

		$this->assertSame( 'kc', $tags['application'] );
		$this->assertSame( 'staging', $tags['environment'] );
		$this->assertCount( 3, $tags );
	}

	public function test_a_release_tag_already_in_the_template_is_replaced_not_duplicated(): void {
		$template           = $this->template();
		$template['tags'][] = [
			'key'   => 'release',
			'value' => 'staging-app-v1-0-0-0000000',
		];

		$rendered = $this->render( $template );

		$release = array_values( array_filter( $rendered['tags'], fn( $tag ) => 'release' === $tag['key'] ) );
		$this->assertCount( 1, $release );
		$this->assertSame( 'staging-app-v2-0-0-abc1234', $release[0]['value'] );
	}

	public function test_a_template_without_tags_gains_the_release_tag(): void {
		$template = $this->template();
		unset( $template['tags'] );

		$rendered = $this->render( $template );

		$this->assertSame( [ 'release' => 'staging-app-v2-0-0-abc1234' ], $this->tags( $rendered ) );
	}

	public function test_everything_else_in_the_template_is_passed_through(): void {
		$template = $this->template();

		$rendered = $this->render( $template );

		foreach ( [ 'family', 'cpu', 'memory', 'networkMode' ] as $key ) {
			$this->assertSame( $template[ $key ], $rendered[ $key ], $key );
		}
		$this->assertSame(
			$template['containerDefinitions'][0]['secrets'],
			$rendered['containerDefinitions'][0]['secrets']
		);
		$this->assertSame(
			array_keys( $template ),
			array_keys( $rendered ),
			'no keys added or removed at the top level'
		);
	}

	public function test_fails_when_no_image_uses_the_branch_tag(): void {
		// Nothing to pin: registering this would not lock the definition
		// to the build, so it must not render at all.
		[ $rc, $out ] = $this->run_script( json_encode( $this->template() ), 'production', 'production-v2.0.0-abc1234' );

		$this->assertSame( 65, $rc );
		$this->assertSame( '', $out );
	}

	public function test_fails_when_the_template_is_not_valid_json(): void {
		[ $rc, $out ] = $this->run_script( '{ "family": ', 'staging', 'staging-v2.0.0-abc1234' );

		$this->assertSame( 65, $rc );
		$this->assertSame( '', $out );
	}

	public function test_fails_when_the_template_has_no_family(): void {
		$template = $this->template();
		unset( $template['family'] );

		[ $rc, $out ] = $this->run_script( json_encode( $template ), 'staging', 'staging-v2.0.0-abc1234' );

		$this->assertSame( 65, $rc );
		$this->assertSame( '', $out );
	}

	public function test_fails_when_the_template_file_is_missing(): void {
		$cmd = 'python3 ' . escapeshellarg( self::SCRIPT ) . ' ' . escapeshellarg( $this->dir . '/absent.json' )
			. ' staging staging-v2.0.0-abc1234';
		exec( $cmd . ' 2>/dev/null', $out, $rc );

		$this->assertSame( 66, $rc );
		$this->assertSame( '', implode( "\n", $out ) );
	}

	public function test_fails_with_a_usage_error_when_arguments_are_missing(): void {
		exec( 'python3 ' . escapeshellarg( self::SCRIPT ) . ' 2>/dev/null', $out, $rc );

		$this->assertSame( 64, $rc );
	}
}

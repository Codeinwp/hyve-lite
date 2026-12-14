<?php
/**
 * The Qdrant endpoint cannot be used to probe internal services.
 *
 * @package Codeinwp\HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\Qdrant_API;
use ThemeIsle\HyveLite\Qdrant_Endpoint;

require_once dirname( __DIR__ ) . '/fixtures/class-fake-qdrant.php';

/**
 * Class QdrantEndpointTest
 */
class QdrantEndpointTest extends WP_UnitTestCase {

	/**
	 * Marker the internal service answers with.
	 */
	const MARKER = 'INTERNAL-MARKER-9931';

	/**
	 * The internal service process.
	 *
	 * @var resource|null
	 */
	private static $server = null;

	/**
	 * Port the internal service listens on.
	 *
	 * @var int
	 */
	private static $port = 0;

	/**
	 * File the internal service logs requests to.
	 *
	 * @var string
	 */
	private static $log = '';

	/**
	 * Start an internal HTTP service on a loopback port.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$port = self::free_port();
		self::$log  = (string) wp_tempnam( 'hyve-probe' );

		self::$server = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Test fixture server.
			[ PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname( __DIR__ ) . '/fixtures/qdrant-probe-target.php' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'file', '/dev/null', 'w' ],
				2 => [ 'file', '/dev/null', 'w' ],
			],
			$pipes,
			null,
			[ 'HYVE_PROBE_LOG' => self::$log ]
		);

		for ( $i = 0; $i < 50; $i++ ) {
			$socket = @fsockopen( '127.0.0.1', self::$port ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Polls until the fixture server listens.
			if ( $socket ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				break;
			}
			usleep( 100000 );
		}
	}

	/**
	 * Stop the internal service.
	 */
	public static function tear_down_after_class() {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}
		wp_delete_file( self::$log );

		parent::tear_down_after_class();
	}

	/**
	 * A loopback port nothing listens on.
	 *
	 * @return int
	 */
	private static function free_port() {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$name   = stream_socket_get_name( $socket, false );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return (int) substr( (string) strrchr( (string) $name, ':' ), 1 );
	}

	/**
	 * Requests the internal service received.
	 *
	 * @return string
	 */
	private function probe_log() {
		clearstatcache();

		return (string) file_get_contents( self::$log ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local temp file.
	}

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		file_put_contents( self::$log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Local temp file.
		update_option( 'hyve_qdrant_status', 'inactive' );
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		foreach ( [ 'hyve_settings', 'hyve_qdrant_status', 'hyve_qdrant_migration', Qdrant_API::ERROR_OPTION_KEY, Qdrant_API::CONNECTION, Qdrant_API::SCHEMA, Qdrant_API::SITE ] as $option ) {
			delete_option( $option );
		}
		remove_all_filters( 'hyve_qdrant_allow_private_endpoint' );
		wp_clear_scheduled_hook( Qdrant_API::MIGRATE_HOOK );
		parent::tearDown();
	}

	/**
	 * Save the Qdrant credentials through the settings route.
	 *
	 * @param string $endpoint Endpoint.
	 *
	 * @return array<string, mixed>
	 */
	private function save( $endpoint ) {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/settings' );
		$request->set_param(
			'data',
			[
				'qdrant_api_key'  => 'dummy-qdrant-key',
				'qdrant_endpoint' => $endpoint,
			]
		);

		return (array) API::instance()->update_settings( $request )->get_data();
	}

	/**
	 * Endpoints the settings accept, and how they are stored.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function accepted_endpoints() {
		return [
			'host'               => [ 'https://xyz.cloud.qdrant.io', 'https://xyz.cloud.qdrant.io' ],
			'host and port'      => [ 'https://xyz.cloud.qdrant.io:6333', 'https://xyz.cloud.qdrant.io:6333' ],
			'trailing slash'     => [ 'https://xyz.cloud.qdrant.io/', 'https://xyz.cloud.qdrant.io' ],
			'local docker'       => [ 'http://127.0.0.1:6334', 'http://127.0.0.1:6334' ],
			'upper case scheme'  => [ 'HTTP://qdrant.lan', 'http://qdrant.lan' ],
			'ipv6 literal'       => [ 'http://[::1]:6333', 'http://[::1]:6333' ],
			'docker service'     => [ 'http://qdrant_db:6333', 'http://qdrant_db:6333' ],
			'surrounding spaces' => [ ' https://q.example.com ', 'https://q.example.com' ],
		];
	}

	/**
	 * Endpoints the settings refuse.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function refused_endpoints() {
		return [
			'query moves the port' => [ 'http://127.0.0.1:8089/?' ],
			'fragment'             => [ 'http://127.0.0.1:8089/#' ],
			'path'                 => [ 'https://q.example.com/collections' ],
			'userinfo'             => [ 'https://user:pass@q.example.com' ],
			'other scheme'         => [ 'ftp://q.example.com' ],
			'no scheme'            => [ 'q.example.com' ],
			'port out of range'    => [ 'https://q.example.com:70000' ],
			'bad host'             => [ 'https://q_example!.com' ],
		];
	}

	/**
	 * Accepted endpoints are reduced to scheme, host and port.
	 *
	 * @dataProvider accepted_endpoints
	 *
	 * @param string $endpoint Input.
	 * @param string $expected Stored form.
	 */
	public function test_normalize_accepts( $endpoint, $expected ) {
		$this->assertSame( $expected, Qdrant_Endpoint::normalize( $endpoint ) );
	}

	/**
	 * Parsing a valid endpoint translates nothing: the client parses it on
	 * plugins_loaded, before translations may load.
	 */
	public function test_valid_endpoint_translates_nothing() {
		$calls = 0;
		$count = function ( $translation ) use ( &$calls ) {
			++$calls;
			return $translation;
		};
		add_filter( 'gettext_hyve-lite', $count );

		try {
			Qdrant_Endpoint::config_parts( 'https://cluster.qdrant.io:6333' );
			Qdrant_Endpoint::config_parts( 'https://cluster.qdrant.io' );
		} finally {
			remove_filter( 'gettext_hyve-lite', $count );
		}

		$this->assertSame( 0, $calls );
	}

	/**
	 * Anything beyond scheme, host and port is refused.
	 *
	 * @dataProvider refused_endpoints
	 *
	 * @param string $endpoint Input.
	 */
	public function test_normalize_refuses( $endpoint ) {
		$this->assertWPError( Qdrant_Endpoint::normalize( $endpoint ) );
	}

	/**
	 * The audit's probe: an endpoint ending in `?` or `#` no longer reaches
	 * an arbitrary port, and the settings keep the previous value.
	 */
	public function test_settings_refuse_query_and_fragment_endpoints() {
		foreach ( [ '?', '#' ] as $suffix ) {
			$response = $this->save( 'http://127.0.0.1:' . self::$port . '/' . $suffix );

			$this->assertArrayHasKey( 'error', $response );
			$this->assertStringNotContainsString( self::MARKER, $response['error'] );
		}

		$this->assertSame( '', $this->probe_log() );
		$this->assertSame( '', Main::get_settings()['qdrant_endpoint'] );
	}

	/**
	 * A service that answers with an error body is not echoed back: the
	 * settings response names the status, not the reply or the URL.
	 */
	public function test_settings_do_not_echo_the_reply_of_the_endpoint() {
		$response = $this->save( 'http://127.0.0.1:' . self::$port );

		$this->assertStringContainsString( 'GET /collections', $this->probe_log() );
		$this->assertArrayHasKey( 'error', $response );
		$this->assertStringNotContainsString( self::MARKER, $response['error'] );
		$this->assertStringNotContainsString( '127.0.0.1', $response['error'] );
		$this->assertStringNotContainsString( self::MARKER, wp_json_encode( get_option( Qdrant_API::ERROR_OPTION_KEY ) ) );
	}

	/**
	 * A closed port fails with a fixed message, without the cURL text.
	 */
	public function test_closed_port_reports_a_fixed_message() {
		$response = $this->save( 'http://127.0.0.1:' . self::free_port() );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertStringNotContainsString( 'cURL', $response['error'] );
		$this->assertStringNotContainsString( '127.0.0.1', $response['error'] );
	}

	/**
	 * The migration status, shown in the dashboard while chunks wait, does
	 * not carry the reply either.
	 */
	public function test_migration_status_does_not_echo_the_reply() {
		$server       = new Hyve_Fake_Qdrant();
		$server->fail = [ 'PUT /points' => [ 418, self::MARKER . ' teapot reply' ] ];
		$qdrant       = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$server->attach( $qdrant );
		update_option( 'hyve_qdrant_status', 'active' );

		$result = $qdrant->add_points(
			[
				[
					'embeddings' => [ 1.0 ],
					'data'       => [],
				],
			]
		);

		$this->assertWPError( $result );
		$this->assertStringContainsString( '418', $result->get_error_message() );
		$this->assertStringNotContainsString( self::MARKER, $result->get_error_message() );
		$this->assertStringNotContainsString( 'qdrant.test', $result->get_error_message() );
		$this->assertStringNotContainsString( self::MARKER, wp_json_encode( get_option( Qdrant_API::ERROR_OPTION_KEY ) ) );

		( new DB_Table() )->insert(
			[
				'post_id'      => 1,
				'post_title'   => 'A',
				'post_content' => 'A',
				'embeddings'   => '[1]',
				'token_count'  => 1,
				'post_status'  => 'processed',
				'storage'      => 'WordPress',
			]
		);
		$this->assertStringNotContainsString( self::MARKER, (string) ( Qdrant_API::migration_status()['error'] ?? '' ) );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $qdrant, 'migrate_data' ] );
	}

	/**
	 * Redirects are not followed, so the API key never goes to another host.
	 */
	public function test_redirects_are_not_followed() {
		$qdrant = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$calls  = [];
		Hyve_Fake_Qdrant::use_handler(
			$qdrant,
			function ( $request ) use ( &$calls ) {
				$calls[] = (string) $request->getUri();
				return GuzzleHttp\Promise\Create::promiseFor( new GuzzleHttp\Psr7\Response( 302, [ 'Location' => 'http://169.254.169.254/latest' ] ) );
			}
		);

		$this->assertNotTrue( $qdrant->collection_exists() );
		$this->assertSame( [ 'https://qdrant.test:6333/collections' ], $calls );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $qdrant, 'migrate_data' ] );
	}

	/**
	 * An explicit port is used as given; a stored endpoint without one keeps
	 * Qdrant's default port, as before.
	 */
	public function test_ports() {
		$this->assertSame( [ 'http://127.0.0.1', 6334 ], Qdrant_Endpoint::config_parts( 'http://127.0.0.1:6334' ) );
		$this->assertSame( [ 'https://xyz.cloud.qdrant.io', 6333 ], Qdrant_Endpoint::config_parts( 'https://xyz.cloud.qdrant.io:6333' ) );
		$this->assertSame( [ 'https://xyz.cloud.qdrant.io', 6333 ], Qdrant_Endpoint::config_parts( 'https://xyz.cloud.qdrant.io' ) );
		$this->assertSame( [ 'https://q.example.com', 6333 ], Qdrant_Endpoint::config_parts( 'https://Q.Example.com' ) );
		// Stored before validation existed: the target the client always reached, and nothing else.
		$this->assertSame( [ 'http://qdrant.lan', 80 ], Qdrant_Endpoint::config_parts( 'http://qdrant.lan/' ) );
		$this->assertSame( [ 'http://127.0.0.1', 8089 ], Qdrant_Endpoint::config_parts( 'http://127.0.0.1:8089/?' ) );
		$this->assertSame( [ 'https://q.example.com', 443 ], Qdrant_Endpoint::config_parts( 'https://q.example.com#' ) );
		$this->assertNull( Qdrant_Endpoint::config_parts( 'http://[::1' ) );
	}

	/**
	 * A stored endpoint from before the update reaches only its scheme, host
	 * and port: no query or fragment rides along, and an unusable one builds
	 * no client.
	 */
	public function test_stored_legacy_endpoint_reaches_only_its_host_and_port() {
		$qdrant = new Qdrant_API( 'test-key', 'http://127.0.0.1:8089/?' );
		$calls  = [];
		Hyve_Fake_Qdrant::use_handler(
			$qdrant,
			function ( $request ) use ( &$calls ) {
				$calls[] = (string) $request->getUri();
				return GuzzleHttp\Promise\Create::promiseFor( new GuzzleHttp\Psr7\Response( 200, [], '{"result":{"collections":[]}}' ) );
			}
		);

		$qdrant->collection_exists();
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $qdrant, 'migrate_data' ] );

		$this->assertSame( [ 'http://127.0.0.1:8089/collections' ], $calls );
		$this->assertNull( ( new Qdrant_API( 'test-key', 'http://[::1' ) )->client );
	}

	/**
	 * The endpoint is checked whenever it is saved, also in Hyve Connect
	 * mode, where it is stored for a later disconnect to use.
	 */
	public function test_connect_mode_save_checks_the_endpoint() {
		update_option( 'hyve_settings', [ 'ai_mode' => \ThemeIsle\HyveLite\Hyve_Connect::MODE_CONNECT ] );
		add_filter( 'hyve_qdrant_allow_private_endpoint', '__return_false' );

		foreach ( [ 'http://127.0.0.1:' . self::$port . '/?', 'http://127.0.0.1:' . self::$port ] as $endpoint ) {
			$request = new WP_REST_Request( 'POST', '/hyve/v1/settings' );
			$request->set_param( 'data', [ 'qdrant_endpoint' => $endpoint ] );

			$this->assertArrayHasKey( 'error', (array) API::instance()->update_settings( $request )->get_data(), $endpoint );
		}

		$this->assertSame( '', (string) ( Main::get_settings()['qdrant_endpoint'] ?? '' ) );
		API::instance()->qdrant_deactivate();
		$this->assertSame( '', $this->probe_log() );
	}

	/**
	 * Addresses refused when private endpoints are not allowed.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function addresses() {
		return [
			'loopback'                => [ '127.0.0.1', false ],
			'private'                 => [ '10.1.2.3', false ],
			'private 172'             => [ '172.16.0.1', false ],
			'private 192'             => [ '192.168.1.1', false ],
			'link-local metadata'     => [ '169.254.169.254', false ],
			'unspecified'             => [ '0.0.0.0', false ],
			'carrier-grade nat'       => [ '100.64.0.1', false ],
			'benchmarking'            => [ '198.18.0.1', false ],
			'ietf protocol'           => [ '192.0.0.8', false ],
			'documentation'           => [ '203.0.113.5', false ],
			'multicast'               => [ '224.0.0.1', false ],
			'broadcast'               => [ '255.255.255.255', false ],
			'ipv4-mapped benchmark'   => [ '::ffff:198.18.0.1', false ],
			'ipv6 documentation'      => [ '2001:db8::1', false ],
			'local-use nat64'         => [ '64:ff9b:1::a00:1', false ],
			'ipv6 benchmarking'       => [ '2001:2::1', false ],
			'ipv6 documentation 3fff' => [ '3fff::1', false ],
			'srv6 sids'               => [ '5f00::1', false ],
			'ipv6 loopback'           => [ '::1', false ],
			'ipv4-mapped loopback'    => [ '::ffff:127.0.0.1', false ],
			'ipv4-mapped hex'         => [ '::ffff:7f00:1', false ],
			'ipv4-mapped private'     => [ '::ffff:10.0.0.1', false ],
			'nat64 private'           => [ '64:ff9b::a00:1', false ],
			'6to4 loopback'           => [ '2002:7f00:1::', false ],
			'unique local'            => [ 'fd00::1', false ],
			'ipv6 link-local'         => [ 'fe80::1', false ],
			'public v4'               => [ '8.8.8.8', true ],
			'public v6'               => [ '2001:4860:4860::8888', true ],
			'ipv4-mapped public'      => [ '::ffff:8.8.8.8', true ],
		];
	}

	/**
	 * Address classification, including IPv4 written inside IPv6.
	 *
	 * @dataProvider addresses
	 *
	 * @param string $ip     Address.
	 * @param bool   $expected Whether it is public.
	 */
	public function test_address_classification( $ip, $expected ) {
		$this->assertSame( $expected, Qdrant_Endpoint::is_public_ip( $ip ) );
	}

	/**
	 * A single site may use a private Qdrant, the normal local setup.
	 */
	public function test_single_site_allows_private_endpoints() {
		$this->assertTrue( Qdrant_Endpoint::check_address( 'http://127.0.0.1:6333' ) );
	}

	/**
	 * Where private endpoints are not allowed (a multisite subsite admin by
	 * default) a loopback, private or unresolvable host is refused before any
	 * request is sent.
	 */
	public function test_private_endpoints_refused_when_not_allowed() {
		add_filter( 'hyve_qdrant_allow_private_endpoint', '__return_false' );

		foreach ( [ 'http://127.0.0.1:' . self::$port, 'http://localhost:' . self::$port, 'http://[::ffff:127.0.0.1]:' . self::$port, 'http://unresolvable.invalid' ] as $endpoint ) {
			$this->assertWPError( Qdrant_Endpoint::check_address( $endpoint ), $endpoint );
		}

		$response = $this->save( 'http://127.0.0.1:' . self::$port );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( '', $this->probe_log() );
	}
}

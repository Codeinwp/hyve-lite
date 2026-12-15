<?php
/**
 * A disconnect during a platform outage never leaves the hosted copy behind.
 *
 * @package Codeinwp\HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\Main;

/**
 * Class ConnectDisconnectOutageTest
 *
 * The platform is faked with `pre_http_request`: 'up' stores and deletes,
 * 'down' fails at the transport layer, 'error' answers HTTP 500.
 */
class ConnectDisconnectOutageTest extends WP_UnitTestCase {

	/**
	 * Platform state: 'up', 'down' or 'error'.
	 *
	 * @var string
	 */
	private $platform = 'up';

	/**
	 * Source ids the fake platform holds.
	 *
	 * @var array<int, int>
	 */
	private $hosted = [];

	/**
	 * `hyve-kb` actions received, in order ('delete:all' for a wipe).
	 *
	 * @var array<int, string>
	 */
	private $calls = [];

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		new DB_Table();

		$this->platform = 'up';
		$this->hosted   = [];
		$this->calls    = [];
		add_filter( 'pre_http_request', [ $this, 'fake_platform' ], 10, 3 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		foreach ( [ 'hyve_settings', DB_Table::CONNECT_DELETE_OPTION, DB_Table::CONNECT_SYNC_OPTION, DB_Table::CONNECT_WIPE_OPTION, DB_Table::CONNECT_WIPE_LOCK ] as $option ) {
			delete_option( $option );
		}
		delete_transient( 'hyve_connect_stats' );
		foreach ( [ DB_Table::CONNECT_DELETE_HOOK, DB_Table::CONNECT_SYNC_HOOK, DB_Table::CONNECT_WIPE_HOOK, 'hyve_delete_posts', 'hyve_update_posts' ] as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		parent::tearDown();
	}

	/**
	 * The fake platform.
	 *
	 * @param false|array<string, mixed>|\WP_Error $pre  Short-circuit value.
	 * @param array<string, mixed>                 $args Request arguments.
	 * @param string                               $url  Request URL.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fake_platform( $pre, $args, $url ) {
		if ( 'down' === $this->platform ) {
			return new \WP_Error( 'http_request_failed', 'Could not resolve host.' );
		}

		if ( 'error' === $this->platform ) {
			return [
				'response' => [ 'code' => 500 ],
				'body'     => '{"message":"Server error"}',
			];
		}

		if ( false !== strpos( $url, Hyve_Connect::PATH_QUOTA ) ) {
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [ 'kb' => [ 'chunks' => count( $this->hosted ) ] ] ),
			];
		}

		$body   = json_decode( (string) $args['body'], true );
		$action = (string) ( $body['action'] ?? '' );
		$result = [];

		if ( 'delete' === $action && ! empty( $body['all'] ) ) {
			$this->calls[] = 'delete:all';
			$this->hosted  = [];
		} elseif ( 'delete' === $action ) {
			$this->calls[] = 'delete';
			$this->hosted  = array_values( array_diff( $this->hosted, $body['ids'] ) );
		} elseif ( 'upsert' === $action ) {
			$this->calls[] = 'upsert';
			foreach ( $body['documents'] as $document ) {
				$this->hosted[]      = (int) $document['id'];
				$result['results'][] = [
					'id'     => (int) $document['id'],
					'status' => 'stored',
				];
			}
		} elseif ( 'export' === $action ) {
			$this->calls[] = 'export';
			$result        = [
				'model'       => 'text-embedding-3-small',
				'items'       => [],
				'next_cursor' => null,
			];
		} else {
			$this->calls[] = $action;
		}

		return [
			'response' => [ 'code' => 200 ],
			'body'     => 'event: job_complete' . "\n" . 'data: ' . wp_json_encode( $result ) . "\n\n",
		];
	}

	/**
	 * A connected site with one synced source and one queued hosted delete.
	 *
	 * @return int The synced source.
	 */
	private function connected_site() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->hosted = [ $post_id, 9999 ];

		update_option( DB_Table::CONNECT_DELETE_OPTION, [ 9999 ] );
		wp_schedule_single_event( time() + 30, DB_Table::CONNECT_DELETE_HOOK );

		return $post_id;
	}

	/**
	 * Disconnect through the route handler.
	 *
	 * @param string $mode 'import' or 'clear'.
	 *
	 * @return mixed Response data.
	 */
	private function disconnect( $mode ) {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect' );
		$request->set_param( 'mode', $mode );

		return API::instance()->connect_disconnect( $request )->get_data();
	}

	/**
	 * Turn Connect back on through the settings route.
	 *
	 * @return array<string, mixed> Response data.
	 */
	private function enable() {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/settings' );
		$request->set_param( 'data', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		return API::instance()->update_settings( $request )->get_data();
	}

	/**
	 * The stored mode.
	 *
	 * @return string
	 */
	private function mode() {
		return Main::get_settings()['ai_mode'];
	}

	/**
	 * Clear during an outage: the site leaves, the wipe is remembered and
	 * retried, and the admin is told.
	 */
	public function test_clear_during_an_outage_remembers_the_wipe() {
		$this->connected_site();
		$this->platform = 'down';

		$response = $this->disconnect( 'clear' );

		$this->assertSame( Hyve_Connect::MODE_SELF, $this->mode() );
		$this->assertTrue( $response['success'] );
		$this->assertTrue( $response['wipePending'] );
		$this->assertNotEmpty( $response['warning'] );
		$this->assertTrue( DB_Table::instance()->connect_wipe_pending() );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) );
	}

	/**
	 * The retry wipes the hosted copy once the platform is back.
	 */
	public function test_wipe_retry_removes_the_hosted_copy() {
		$this->connected_site();
		$this->platform = 'down';
		$this->disconnect( 'clear' );

		DB_Table::instance()->connect_run_wipe();

		$this->assertTrue( DB_Table::instance()->connect_wipe_pending() );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) );

		$this->platform = 'up';
		DB_Table::instance()->connect_run_wipe();

		$this->assertSame( [], $this->hosted );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
		$this->assertFalse( wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) );
		$this->assertFalse( get_option( DB_Table::CONNECT_DELETE_OPTION ) );
	}

	/**
	 * A failed retry waits longer each time, up to a day.
	 */
	public function test_wipe_retry_backs_off() {
		DB_Table::instance()->connect_mark_wipe_pending();
		$this->platform = 'down';
		$delays         = [];

		for ( $i = 0; $i < 12; $i++ ) {
			wp_clear_scheduled_hook( DB_Table::CONNECT_WIPE_HOOK );
			DB_Table::instance()->connect_run_wipe();
			$delays[] = wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) - time();
		}

		$this->assertGreaterThan( $delays[0], $delays[1] );
		$this->assertLessThanOrEqual( DAY_IN_SECONDS, max( $delays ) );
		$this->assertGreaterThanOrEqual( DAY_IN_SECONDS - 5, end( $delays ) );
	}

	/**
	 * The retry never wipes while Connect is on: the hosted copy is then the
	 * live knowledge base.
	 */
	public function test_wipe_retry_never_runs_while_connected() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		DB_Table::instance()->connect_mark_wipe_pending();

		DB_Table::instance()->connect_run_wipe();

		$this->assertNotContains( 'delete:all', $this->calls );
	}

	/**
	 * Re-enabling while the wipe is pending wipes first, then syncs.
	 */
	public function test_reenable_wipes_before_switching() {
		$this->connected_site();
		$this->platform = 'down';
		$this->disconnect( 'clear' );

		// Removed while self-hosted, and a new source added meanwhile.
		$added = self::factory()->post->create();
		update_post_meta( $added, '_hyve_added', 1 );

		$this->platform = 'up';
		$response       = $this->enable();

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertSame( 'delete:all', $this->calls[0] );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );

		DB_Table::instance()->connect_run_sync();

		$this->assertSame( [ $added ], $this->hosted );
	}

	/**
	 * Re-enabling is refused while the pending wipe cannot run.
	 */
	public function test_reenable_is_refused_while_the_wipe_cannot_run() {
		$this->connected_site();
		$this->platform = 'down';
		$this->disconnect( 'clear' );

		$response = $this->enable();

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_SELF, $this->mode() );
		$this->assertTrue( DB_Table::instance()->connect_wipe_pending() );
	}

	/**
	 * Without a pending wipe, re-enabling sends no delete (control).
	 */
	public function test_reenable_without_a_pending_wipe_deletes_nothing() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );

		$this->enable();

		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertNotContains( 'delete:all', $this->calls );
	}

	/**
	 * Import during an outage is refused: the site stays connected and keeps
	 * its queued deletes.
	 */
	public function test_import_during_an_outage_is_refused() {
		$this->connected_site();
		$this->platform = 'down';

		$response = $this->disconnect( 'import' );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertSame( [ 9999 ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
	}

	/**
	 * A refused disconnect (an HTTP error, not an outage) keeps the queue.
	 *
	 * @return array<string, array{string}>
	 */
	public function disconnect_modes() {
		return [
			'import' => [ 'import' ],
			'clear'  => [ 'clear' ],
		];
	}

	/**
	 * An HTTP error aborts the disconnect with the queue intact.
	 *
	 * @dataProvider disconnect_modes
	 *
	 * @param string $mode Disconnect mode.
	 */
	public function test_http_error_keeps_the_site_connected_with_its_queue( $mode ) {
		$this->connected_site();
		$this->platform = 'error';

		$response = $this->disconnect( $mode );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertSame( [ 9999 ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
	}

	/**
	 * A reachable platform disconnects as before, with nothing left pending.
	 *
	 * @dataProvider disconnect_modes
	 *
	 * @param string $mode Disconnect mode.
	 */
	public function test_reachable_disconnect_leaves_nothing_pending( $mode ) {
		$this->connected_site();

		$response = $this->disconnect( $mode );

		$this->assertTrue( $response );
		$this->assertSame( Hyve_Connect::MODE_SELF, $this->mode() );
		$this->assertSame( [], $this->hosted );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
		$this->assertFalse( get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
	}

	/**
	 * Clear also forgets withdrawn posts, so they stay out when published again.
	 */
	public function test_clear_forgets_withdrawn_posts() {
		$this->connected_site();
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		update_post_meta( $draft, '_hyve_withdrawn', 1 );

		$this->disconnect( 'clear' );

		$this->assertSame( '', get_post_meta( $draft, '_hyve_withdrawn', true ) );
	}

	/**
	 * The dashboard knows about the pending wipe, so the notice survives a reload.
	 */
	public function test_dashboard_data_carries_the_pending_wipe() {
		DB_Table::instance()->connect_mark_wipe_pending();

		( new Main() )->admin_init();
		$data = apply_filters( 'hyve_options_data', [] );

		$this->assertTrue( $data['hostedWipePending'] );
	}

	/**
	 * Hold the wipe lock, as a wipe running in another request does.
	 *
	 * @return void
	 */
	private function hold_wipe_lock() {
		add_option( DB_Table::CONNECT_WIPE_LOCK, time() . ':other', '', false );
	}

	/**
	 * Re-enabling while another request is wiping is refused, so that wipe
	 * cannot land after the new sync.
	 */
	public function test_reenable_is_refused_while_a_wipe_runs() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		DB_Table::instance()->connect_mark_wipe_pending();
		$this->hold_wipe_lock();

		$response = $this->enable();

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_SELF, $this->mode() );
		$this->assertNotContains( 'delete:all', $this->calls );
	}

	/**
	 * The retry waits while another request is wiping, and checks again.
	 */
	public function test_wipe_retry_waits_for_a_running_wipe() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		DB_Table::instance()->connect_mark_wipe_pending();
		wp_clear_scheduled_hook( DB_Table::CONNECT_WIPE_HOOK );
		$this->hold_wipe_lock();

		DB_Table::instance()->connect_run_wipe();

		$this->assertNotContains( 'delete:all', $this->calls );
		$this->assertTrue( DB_Table::instance()->connect_wipe_pending() );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) );
	}

	/**
	 * A lock left by a request that died is taken over.
	 */
	public function test_wipe_takes_over_a_stale_lock() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		DB_Table::instance()->connect_mark_wipe_pending();
		add_option( DB_Table::CONNECT_WIPE_LOCK, ( time() - HOUR_IN_SECONDS ) . ':dead', '', false );

		DB_Table::instance()->connect_run_wipe();

		$this->assertContains( 'delete:all', $this->calls );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
		$this->assertFalse( get_option( DB_Table::CONNECT_WIPE_LOCK ) );
	}

	/**
	 * A wipe another request finished meanwhile is not sent again.
	 */
	public function test_wipe_settled_meanwhile_is_not_sent_again() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		DB_Table::instance()->connect_mark_wipe_pending();
		// Read by this request, then settled by another one.
		DB_Table::instance()->connect_wipe_pending();
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => DB_Table::CONNECT_WIPE_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		DB_Table::instance()->connect_run_wipe();

		$this->assertNotContains( 'delete:all', $this->calls );
	}

	/**
	 * The wipe is recorded before the site leaves Connect, so a re-enable
	 * never sees self-hosted mode without it.
	 */
	public function test_wipe_is_recorded_before_the_mode_flips() {
		$this->connected_site();
		$this->platform = 'down';
		$seen           = null;
		$check          = function () use ( &$seen ) {
			$seen = DB_Table::instance()->connect_wipe_pending();
		};
		add_action( 'update_option_hyve_settings', $check );

		$this->disconnect( 'clear' );
		remove_action( 'update_option_hyve_settings', $check );

		$this->assertTrue( $seen );
	}

	/**
	 * Clear during an outage stays connected when the pending wipe can't be
	 * stored: nothing would delete the hosted copy later.
	 */
	public function test_clear_is_refused_when_the_pending_wipe_is_not_stored() {
		$this->connected_site();
		$this->platform = 'down';
		$fail           = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . DB_Table::CONNECT_WIPE_OPTION, $fail, 10, 2 );

		$response = $this->disconnect( 'clear' );
		remove_filter( 'pre_update_option_' . DB_Table::CONNECT_WIPE_OPTION, $fail, 10 );

		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertNotEmpty( $response['error'] );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
	}

	/**
	 * A pending wipe whose retry was lost is scheduled again by the update cron.
	 */
	public function test_lost_wipe_retry_is_scheduled_again() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		DB_Table::instance()->connect_mark_wipe_pending();
		wp_clear_scheduled_hook( DB_Table::CONNECT_WIPE_HOOK );

		DB_Table::instance()->update_posts();

		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_WIPE_HOOK ) );
	}

	/**
	 * A refused disconnect leaves the running sync scheduled.
	 *
	 * @dataProvider disconnect_modes
	 *
	 * @param string $mode Disconnect mode.
	 */
	public function test_refused_disconnect_keeps_the_sync_scheduled( $mode ) {
		$this->connected_site();
		wp_schedule_single_event( time() + 10, DB_Table::CONNECT_SYNC_HOOK );
		$this->platform = 'import' === $mode ? 'down' : 'error';

		$response = $this->disconnect( $mode );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_SYNC_HOOK ) );
	}

	/**
	 * Clear also forgets trashed sources the sweep has not reached yet, so
	 * they never come back.
	 */
	public function test_clear_forgets_trashed_sources() {
		$this->connected_site();
		$trashed = self::factory()->post->create( [ 'post_status' => 'trash' ] );
		update_post_meta( $trashed, '_hyve_added', 1 );

		$this->disconnect( 'clear' );

		$this->assertSame( '', get_post_meta( $trashed, '_hyve_added', true ) );
	}

	/**
	 * A settings save that still has Connect on (it read the settings before
	 * a Clear landed) wipes the old hosted copy first and syncs again.
	 */
	public function test_connect_settings_save_with_a_pending_wipe_wipes_first() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$source = self::factory()->post->create();
		update_post_meta( $source, '_hyve_added', 1 );
		DB_Table::instance()->connect_mark_wipe_pending();
		$request = new WP_REST_Request( 'POST', '/hyve/v1/settings' );
		$request->set_param( 'data', [ 'welcome_message' => 'Hi there' ] );

		API::instance()->update_settings( $request );

		$this->assertContains( 'delete:all', $this->calls );
		$this->assertFalse( DB_Table::instance()->connect_wipe_pending() );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_SYNC_HOOK ) );
	}

	/**
	 * Clear forgets trashed sources of a type hidden from search too.
	 */
	public function test_clear_forgets_sources_of_types_hidden_from_search() {
		$this->connected_site();
		register_post_type(
			'hyve_test_hidden',
			[
				'public'              => true,
				'exclude_from_search' => true,
			]
		);
		$hidden = self::factory()->post->create(
			[
				'post_type'   => 'hyve_test_hidden',
				'post_status' => 'trash',
			]
		);
		update_post_meta( $hidden, '_hyve_added', 1 );

		$this->disconnect( 'clear' );

		unregister_post_type( 'hyve_test_hidden' );
		$this->assertSame( '', get_post_meta( $hidden, '_hyve_added', true ) );
	}

	/**
	 * A Connect settings save that read the settings before a Clear landed
	 * is refused instead of turning Connect back on.
	 */
	public function test_settings_save_prepared_before_a_clear_is_refused() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$clear = function ( $rules ) {
			// The Clear lands while this save is validating.
			$settings            = get_option( 'hyve_settings' );
			$settings['ai_mode'] = Hyve_Connect::MODE_SELF;
			update_option( 'hyve_settings', $settings );
			DB_Table::instance()->connect_mark_wipe_pending();
			return $rules;
		};
		add_filter( 'hyve_settings_validation', $clear );
		$request = new WP_REST_Request( 'POST', '/hyve/v1/settings' );
		$request->set_param( 'data', [ 'welcome_message' => 'Hi there' ] );

		$response = API::instance()->update_settings( $request )->get_data();
		remove_filter( 'hyve_settings_validation', $clear );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_SELF, $this->mode() );
		$this->assertTrue( DB_Table::instance()->connect_wipe_pending() );
	}

	/**
	 * A disconnect waits for no one: while a Connect settings save holds the
	 * lease, it is refused and the site stays connected.
	 */
	public function test_disconnect_is_refused_while_a_settings_save_runs() {
		$this->connected_site();
		$this->hold_wipe_lock();

		$response = $this->disconnect( 'clear' );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertNotContains( 'delete:all', $this->calls );
	}

	/**
	 * Turning Qdrant off while a Clear runs can't write Connect back on.
	 */
	public function test_qdrant_deactivate_waits_for_the_connect_lease() {
		update_option(
			'hyve_settings',
			[
				'ai_mode'         => Hyve_Connect::MODE_SELF,
				'qdrant_api_key'  => 'key',
				'qdrant_endpoint' => 'https://qdrant.example',
			]
		);
		$this->hold_wipe_lock();
		$request = new WP_REST_Request( 'POST', '/hyve/v1/qdrant' );
		$request->set_param( 'force', true );

		$response = API::instance()->qdrant_deactivate( $request )->get_data();

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( 'https://qdrant.example', Main::get_settings()['qdrant_endpoint'] );
	}

	/**
	 * An import whose lease was taken over (it ran past the TTL) stops
	 * instead of writing rows after another disconnect.
	 */
	public function test_import_stops_when_its_lease_is_taken_over() {
		$this->connected_site();
		$post_id = self::factory()->post->create();
		$pages   = 0;
		remove_filter( 'pre_http_request', [ $this, 'fake_platform' ], 10 );
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $post_id, &$pages ) {
				$body = json_decode( (string) $args['body'], true );
				if ( 'export' !== ( $body['action'] ?? '' ) ) {
					return [
						'response' => [ 'code' => 200 ],
						'body'     => "event: job_complete\ndata: {}\n\n",
					];
				}
				++$pages;
				if ( 2 === $pages ) {
					// Another request took the expired lease.
					global $wpdb;
					$wpdb->update( $wpdb->options, [ 'option_value' => time() . ':other' ], [ 'option_name' => DB_Table::CONNECT_WIPE_LOCK ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				$data = [
					'model'       => 'text-embedding-3-small',
					'items'       => [
						[
							'id'          => $post_id,
							'chunk_index' => $pages,
							'content'     => 'Chunk ' . $pages,
							'embedding'   => [ 0.1 ],
							'token_count' => 1,
						],
					],
					'next_cursor' => $pages < 3 ? 'page-' . ( $pages + 1 ) : null,
				];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => "event: job_complete\ndata: " . wp_json_encode( $data ) . "\n\n",
				];
			},
			10,
			2
		);

		$response = $this->disconnect( 'import' );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, $this->mode() );
		$this->assertSame( 2, $pages );
	}

	/**
	 * The over-limit prune keeps a hosted delete it couldn't send and retries it.
	 */
	public function test_prune_queues_a_hosted_delete_it_could_not_send() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->platform = 'down';

		DB_Table::instance()->delete_posts( [ $post_id ] );

		$this->assertSame( [ $post_id ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
	}
}

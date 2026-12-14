<?php
/**
 * Qdrant points are scoped to the site, and a reconnect reconciles them.
 *
 * @package Codeinwp\HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\Qdrant_API;

require_once dirname( __DIR__ ) . '/fixtures/class-fake-qdrant.php';

/**
 * Class QdrantSiteScopeTest
 */
class QdrantSiteScopeTest extends WP_UnitTestCase {

	/**
	 * Another site sharing the cluster.
	 */
	const OTHER_SITE = 'https://other-site.test';

	/**
	 * Chunk table.
	 *
	 * @var DB_Table
	 */
	private $table;

	/**
	 * Fake Qdrant server.
	 *
	 * @var Hyve_Fake_Qdrant
	 */
	private $server;

	/**
	 * Client wired to the fake server.
	 *
	 * @var Qdrant_API
	 */
	private $qdrant;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->table = new DB_Table();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hyve" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->table->delete_by_post_id( 0 );

		$this->server = new Hyve_Fake_Qdrant();
		$this->qdrant = $this->client();
		$this->set_singleton( $this->qdrant );

		update_option( 'hyve_qdrant_status', 'active' );
		update_option( Qdrant_API::SCHEMA, PHP_INT_MAX );
		update_option( Qdrant_API::SITE, Qdrant_API::site_key() );
		foreach ( [ 'hyve_qdrant_migration', Qdrant_API::ERROR_OPTION_KEY, Qdrant_API::MIGRATE_RETRY_AT, Qdrant_API::MIGRATE_LOCK, Qdrant_API::CONNECTION ] as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( Qdrant_API::MIGRATE_HOOK );
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'embeddings_response' ] );
		$openai = new ReflectionProperty( \ThemeIsle\HyveLite\OpenAI::class, 'instance' );
		$openai->setAccessible( true );
		$openai->setValue( null, null );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $this->qdrant, 'migrate_data' ] );
		$this->set_singleton( null );
		foreach ( [ 'hyve_qdrant_status', 'hyve_qdrant_migration', Qdrant_API::ERROR_OPTION_KEY, Qdrant_API::MIGRATE_RETRY_AT, Qdrant_API::MIGRATE_LOCK, Qdrant_API::RESET_LOCK, Qdrant_API::CHECKED_AT, Qdrant_API::CONNECTION, Qdrant_API::SCHEMA, Qdrant_API::SITE, Qdrant_API::TARGET, Qdrant_API::RESET_PENDING, Qdrant_API::UPGRADE_RETRY_AT, 'hyve_settings' ] as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( Qdrant_API::MIGRATE_HOOK );
		parent::tearDown();
	}

	/**
	 * A client wired to the fake server.
	 *
	 * @return Qdrant_API
	 */
	private function client() {
		$qdrant = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$this->server->attach( $qdrant );

		return $qdrant;
	}

	/**
	 * Replace the Qdrant_API singleton.
	 *
	 * @param Qdrant_API|null $instance The instance.
	 */
	private function set_singleton( $instance ) {
		$property = new ReflectionProperty( Qdrant_API::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $instance );
	}

	/**
	 * A point of a site, the way the plugin writes one.
	 *
	 * @param int               $post_id Source ID.
	 * @param string            $content Chunk text.
	 * @param string            $site    The site's URL.
	 * @param array<int, float> $vector  Vector.
	 *
	 * @return void
	 */
	private function point( $post_id, $content, $site, $vector = [ 1.0, 0.0, 0.0 ] ) {
		$this->server->put(
			wp_generate_uuid4(),
			[
				'post_id'      => (string) $post_id,
				'post_title'   => 'Title ' . $post_id,
				'post_content' => $content,
				'token_count'  => 10,
				'website_url'  => $site,
			],
			$vector
		);
	}

	/**
	 * A local chunk row.
	 *
	 * @param int    $post_id Source ID.
	 * @param string $content Chunk text.
	 * @param string $storage Storage backend.
	 *
	 * @return int Row ID.
	 */
	private function seed( $post_id, $content, $storage = 'Qdrant' ) {
		return $this->table->insert(
			[
				'post_id'      => $post_id,
				'post_title'   => 'Title ' . $post_id,
				'post_content' => $content,
				'embeddings'   => wp_json_encode( [ 1.0, 0.0, 0.0 ] ),
				'token_count'  => 10,
				'post_status'  => 'processed',
				'storage'      => $storage,
			]
		);
	}

	/**
	 * A large unrelated chunk, so the knowledge base outgrows the context
	 * budget and the scored search builds the context.
	 *
	 * @return void
	 */
	private function seed_padding() {
		$this->table->insert(
			[
				'post_id'      => 999,
				'post_title'   => 'Padding',
				'post_content' => 'Padding content.',
				'embeddings'   => wp_json_encode( [ 0.0, 0.0, 1.0 ] ),
				'token_count'  => 3000,
				'post_status'  => 'processed',
				'storage'      => 'Qdrant',
			]
		);
		$this->point( 999, 'Padding content.', get_site_url(), [ 0.0, 0.0, 1.0 ] );
	}

	/**
	 * Contents of the stored points of one site.
	 *
	 * @param string $site Site URL.
	 *
	 * @return array<int, string>
	 */
	private function contents_of( $site ) {
		$contents = [];

		foreach ( $this->server->payloads() as $payload ) {
			if ( $site === $payload['website_url'] ) {
				$contents[] = $payload['post_content'];
			}
		}

		sort( $contents );

		return $contents;
	}

	/**
	 * Storage of a row.
	 *
	 * @param int $id Row ID.
	 *
	 * @return string
	 */
	private function storage_of( $id ) {
		return $this->table->get( $id )->storage;
	}

	/**
	 * Search returns this site's points only, even for the same source ID.
	 */
	public function test_search_returns_only_this_sites_points() {
		$this->point( 5, 'Ours.', get_site_url() );
		$this->point( 5, 'Theirs: the vault code is B-7731.', self::OTHER_SITE );

		$results = $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 );

		$this->assertSame( [ 'Ours.' ], array_column( $results, 'post_content' ) );
	}

	/**
	 * Points written under the other scheme (WP-CLI or cron on an HTTPS
	 * site) or with a trailing slash are still this site's.
	 */
	public function test_search_matches_this_sites_url_variants() {
		$bare = preg_replace( '#^https?://#', '', untrailingslashit( get_site_url() ) );
		$this->point( 5, 'Plain.', 'http://' . $bare );
		$this->point( 6, 'Secure.', 'https://' . $bare );
		$this->point( 7, 'Slashed.', 'https://' . $bare . '/' );
		$this->point( 8, 'Theirs.', self::OTHER_SITE );

		$results = $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 );
		$found   = array_column( $results, 'post_content' );
		sort( $found );

		$this->assertSame( [ 'Plain.', 'Secure.', 'Slashed.' ], $found );
	}

	/**
	 * Deleting a source leaves another site's points for the same ID.
	 */
	public function test_delete_point_keeps_other_sites_points() {
		$this->point( 5, 'Ours.', get_site_url() );
		$this->point( 5, 'Theirs.', self::OTHER_SITE );

		$this->assertTrue( $this->qdrant->delete_point( 5 ) );

		$this->assertSame( [], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'Theirs.' ], $this->contents_of( self::OTHER_SITE ) );
	}

	/**
	 * Generation deletes, in both modes, leave another site's points.
	 */
	public function test_delete_ingestion_points_keep_other_sites_points() {
		foreach ( [ get_site_url(), self::OTHER_SITE ] as $site ) {
			foreach ( [ 'old', 'new' ] as $generation ) {
				$this->server->put(
					wp_generate_uuid4(),
					[
						'post_id'                    => '5',
						'post_content'               => $generation,
						'website_url'                => $site,
						'_hyve_ingestion_generation' => $generation,
					]
				);
			}
		}

		$this->assertTrue( $this->qdrant->delete_ingestion_points( 5, 'new', true ) );
		$this->assertSame( [ 'new' ], $this->contents_of( get_site_url() ) );

		$this->assertTrue( $this->qdrant->delete_ingestion_points( 5, 'new' ) );
		$this->assertSame( [], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'new', 'old' ], $this->contents_of( self::OTHER_SITE ) );
	}

	/**
	 * Disconnect removes every URL variant of this site, and nothing else.
	 */
	public function test_disconnect_removes_this_sites_variants_only() {
		$bare = preg_replace( '#^https?://#', '', untrailingslashit( get_site_url() ) );
		$this->point( 5, 'Plain.', 'http://' . $bare );
		$this->point( 6, 'Secure.', 'https://' . $bare );
		$this->point( 5, 'Theirs.', self::OTHER_SITE );

		$this->assertTrue( $this->qdrant->disconnect() );

		$this->assertSame( [ 'Theirs.' ], array_column( $this->server->payloads(), 'post_content' ) );
	}

	/**
	 * A hosted cluster refuses filters on unindexed fields, so a site
	 * connected before the update gets the site index before its first
	 * scoped query.
	 */
	public function test_connected_site_gets_the_site_index_before_scoped_calls() {
		$this->server->strict = true;
		delete_option( Qdrant_API::SCHEMA );
		$this->point( 5, 'Ours.', get_site_url() );

		$results = $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 );

		$this->assertNotWPError( $results );
		$this->assertSame( [ 'Ours.' ], array_column( $results, 'post_content' ) );
		$this->assertContains( 'website_url', $this->server->collections[ Qdrant_API::COLLECTION_NAME ]['indexes'] );
		$this->assertTrue( $this->qdrant->delete_point( 5 ) );

		// Recorded once done, so later calls skip it.
		$site_index = array_filter(
			$this->server->requests_to( 'PUT', '/index' ),
			function ( $request ) {
				return 'website_url' === $request['body']['field_name'];
			}
		);
		$this->assertCount( 1, $site_index );
	}

	/**
	 * A failed index creation is not retried on every call: until the delay
	 * passes, scoped calls fail without a request and chat uses local vectors.
	 */
	public function test_failed_site_index_is_retried_after_a_delay() {
		delete_option( Qdrant_API::SCHEMA );
		$this->point( 5, 'Ours.', get_site_url() );
		$this->server->fail = [ 'PUT /index' => [ 500, 'boom' ] ];

		$this->assertWPError( $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 ) );
		$this->assertWPError( $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 ) );

		$this->assertCount( 1, $this->server->requests_to( 'PUT', '/index' ) );
		$this->assertSame( [], $this->server->requests_to( 'POST', '/points/search' ) );
		$this->assertFalse( get_option( Qdrant_API::SCHEMA ) );

		$this->server->fail = [];
		update_option( Qdrant_API::UPGRADE_RETRY_AT, time() - 1, false );

		$this->assertSame( [ 'Ours.' ], array_column( $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 ), 'post_content' ) );
		$this->assertSame( Qdrant_API::SCHEMA_VERSION, (int) get_option( Qdrant_API::SCHEMA ) );
	}

	/**
	 * Connecting creates the site index along with the others.
	 */
	public function test_init_creates_the_site_index() {
		update_option( 'hyve_qdrant_status', 'inactive' );
		$this->server->strict = true;

		$this->assertTrue( $this->qdrant->init() );

		$this->assertContains( 'website_url', $this->server->collections[ Qdrant_API::COLLECTION_NAME ]['indexes'] );
	}

	/**
	 * After the site URL changes its chunks are uploaded again under the new
	 * one. Points under the old URL are not deleted: on a staging copy they
	 * belong to the production site.
	 */
	public function test_site_url_change_reuploads_without_deleting_old_points() {
		$old = 'https://old-domain.test';
		update_option( Qdrant_API::SITE, 'old-domain.test' );
		$row = $this->seed( 5, 'Ours.' );
		$this->point( 5, 'Ours.', $old );

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertSame( 'WordPress', $this->storage_of( $row ) );

		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Ours.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'Ours.' ], $this->contents_of( $old ) );
		$this->assertSame( Qdrant_API::site_key(), get_option( Qdrant_API::SITE ) );
		$this->assertFalse( Qdrant_API::has_pending_migration() );
	}

	/**
	 * A site that moved before this update has no points under its URL:
	 * the first check after the update uploads them again.
	 */
	public function test_site_moved_before_the_update_is_reuploaded() {
		delete_option( Qdrant_API::SCHEMA );
		delete_option( Qdrant_API::SITE );
		$row = $this->seed( 5, 'Ours.' );
		$this->point( 5, 'Ours.', 'https://old-domain.test' );

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertSame( 'WordPress', $this->storage_of( $row ) );
		$this->assertSame( Qdrant_API::site_key(), get_option( Qdrant_API::SITE ) );
	}

	/**
	 * A site whose points carry its URL needs no upload after the update.
	 */
	public function test_existing_points_are_kept_after_the_update() {
		delete_option( Qdrant_API::SCHEMA );
		delete_option( Qdrant_API::SITE );
		$row = $this->seed( 5, 'Ours.' );
		$this->point( 5, 'Ours.', set_url_scheme( get_site_url(), 'https' ) );

		$this->assertFalse( Qdrant_API::has_pending_migration() );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
		$this->assertSame( [], $this->server->requests_to( 'PUT', '/points' ) );
		$this->assertSame( Qdrant_API::site_key(), get_option( Qdrant_API::SITE ) );
	}

	/**
	 * Chat only uses a Qdrant point whose text is still a processed local
	 * chunk of the same source: a deleted source, an outdated version of an
	 * edited one, or another site's point is dropped.
	 */
	public function test_chat_ignores_points_without_a_local_chunk() {
		$this->seed( 5, 'Current text QUOKKA.' );
		$this->seed_padding();
		$this->point( 5, 'Current text QUOKKA.', get_site_url() );
		$this->point( 5, 'Outdated text QUOKKA.', get_site_url() );
		$this->point( 6, 'Deleted source QUOKKA.', get_site_url() );

		$context = API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 );

		$this->assertStringContainsString( 'Current text', $context );
		$this->assertStringNotContainsString( 'Outdated text', $context );
		$this->assertStringNotContainsString( 'Deleted source', $context );
	}

	/**
	 * Sources deleted or removed while Qdrant was disconnected locally are
	 * not in the collection after a reconnect, every surviving chunk is
	 * uploaded once, and another site's points stay.
	 */
	public function test_reconnect_after_local_disconnect_removes_stale_points() {
		$kept = $this->seed( 10, 'Kept.' );
		$this->seed( 11, 'Deleted STALE-4410.' );
		$this->seed( 12, 'Removed STALE-5521.' );
		foreach ( [
			10 => 'Kept.',
			11 => 'Deleted STALE-4410.',
			12 => 'Removed STALE-5521.',
		] as $post_id => $content ) {
			$this->point( $post_id, $content, get_site_url() );
		}
		$this->point( 11, 'Theirs.', self::OTHER_SITE );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'force', true );
		API::instance()->qdrant_deactivate( $request );
		$this->table->delete_by_post_id( 11 );
		$remove = new WP_REST_Request( 'DELETE' );
		$remove->set_param( 'id', 12 );
		API::instance()->delete_data( $remove );

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Kept.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'Theirs.' ], $this->contents_of( self::OTHER_SITE ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $kept ) );
		$this->assertTrue( Qdrant_API::is_active() );
	}

	/**
	 * Same after an authentication error made the integration inactive.
	 */
	public function test_reconnect_after_auth_error_removes_stale_points() {
		$this->seed( 10, 'Kept.' );
		$this->seed( 11, 'Deleted STALE-4410.' );
		$this->point( 10, 'Kept.', get_site_url() );
		$this->point( 11, 'Deleted STALE-4410.', get_site_url() );

		$this->server->fail = [ 'POST /points/search' => [ 401, 'Unauthorized' ] ];
		$this->assertWPError( $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 ) );
		$this->assertFalse( Qdrant_API::is_active() );
		$this->server->fail = [];
		$this->table->delete_by_post_id( 11 );

		$this->assertTrue( $this->client()->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Kept.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * Reconnecting to a new, empty cluster uploads every chunk, including
	 * those the old cluster held.
	 */
	public function test_reconnect_to_a_new_cluster_uploads_every_chunk() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		update_option( 'hyve_qdrant_status', 'inactive' );
		$this->server->collections = [];

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * When the clean-up fails the connection stays inactive and nothing
	 * local changes, so the stale points cannot come back.
	 */
	public function test_reconnect_stays_inactive_when_cleanup_fails() {
		$row = $this->seed( 10, 'Kept.' );
		update_option( 'hyve_qdrant_status', 'inactive' );
		$this->server->fail = [ 'POST /points/delete' => [ 500, 'boom' ] ];

		$this->assertWPError( $this->qdrant->init() );

		$this->assertFalse( Qdrant_API::is_active() );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * Switching to another cluster while connected uploads every chunk to
	 * it; the old cluster's copy is out of reach.
	 */
	public function test_switching_cluster_while_connected_uploads_every_chunk() {
		$row = $this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://old-cluster.test' );
		$this->server->collections = [];

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * A batch still uploading to the old cluster when the admin switches
	 * leaves its rows for the new cluster's migration.
	 */
	public function test_switch_during_a_migration_batch_uploads_its_rows_again() {
		$row = $this->seed( 10, 'First.', 'WordPress' );
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server = new Hyve_Fake_Qdrant();
		$new_client = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );

		$this->server->before = function ( $method, $path ) use ( $new_client ) {
			if ( 'PUT' === $method && '/collections/hyve/points' === $path ) {
				$this->server->before = null;
				$this->assertTrue( $new_client->init() );
			}
		};
		$this->qdrant->migrate_data();

		$this->assertSame( 'WordPress', $this->storage_of( $row ) );

		$this->set_singleton( $new_client );
		$new_client->migrate_data();
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertSame( [ 'First.' ], array_column( $new_server->payloads(), 'post_content' ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * Same when the URL changes while the batch is reading it for its points:
	 * those points carry the old URL, so the rows are not marked.
	 */
	public function test_url_change_while_points_are_built_uploads_rows_again() {
		$row   = $this->seed( 10, 'First.', 'WordPress' );
		$fired = false;
		$move  = function () {
			return 'http://moved.test';
		};
		$read  = function ( $url ) use ( &$fired, $move ) {
			if ( ! $fired ) {
				$fired = true;
				add_filter( 'option_siteurl', $move );
				Qdrant_API::has_pending_migration();
			}
			return $url;
		};
		add_filter( 'site_url', $read );

		try {
			$this->qdrant->migrate_data();
		} finally {
			remove_filter( 'site_url', $read );
		}

		$this->assertTrue( $fired );
		$this->assertSame( 'WordPress', $this->storage_of( $row ) );

		$this->qdrant->migrate_data();
		remove_filter( 'option_siteurl', $move );

		// The filter moves mid-point, which a cached option never does: compare texts.
		$this->assertSame( [ 'First.' ], array_values( array_unique( $this->contents_of( 'http://moved.test' ) ) ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * A worker built before a switch still holds the old cluster's client:
	 * it must not upload there and mark the rows as moved.
	 */
	public function test_worker_built_before_a_switch_does_not_mark_rows() {
		$row = $this->seed( 10, 'First.', 'WordPress' );
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server = new Hyve_Fake_Qdrant();
		$new_client = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );

		$this->assertTrue( $new_client->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( 'WordPress', $this->storage_of( $row ) );
		$this->assertSame( [], $this->server->requests_to( 'PUT', '/points' ) );

		$this->set_singleton( $new_client );
		$new_client->migrate_data();
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertSame( [ 'First.' ], array_column( $new_server->payloads(), 'post_content' ) );
	}

	/**
	 * A switch that lands after the upload, just before the rows are marked,
	 * still leaves them for the new cluster's migration.
	 */
	public function test_switch_before_rows_are_marked_uploads_them_again() {
		$row = $this->seed( 10, 'First.', 'WordPress' );
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server = new Hyve_Fake_Qdrant();
		$new_client = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );
		$switched = false;
		$switch   = function ( $query ) use ( &$switched, $new_client ) {
			if ( ! $switched && preg_match( "/^UPDATE .*SET .*storage.* = 'Qdrant'/i", $query ) ) {
				$switched = true;
				$this->assertTrue( $new_client->init() );
			}
			return $query;
		};
		add_filter( 'query', $switch );

		try {
			$this->qdrant->migrate_data();
		} finally {
			remove_filter( 'query', $switch );
		}

		$this->assertTrue( $switched );
		$this->assertSame( 'WordPress', $this->storage_of( $row ) );

		$this->set_singleton( $new_client );
		$new_client->migrate_data();
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertSame( [ 'First.' ], array_column( $new_server->payloads(), 'post_content' ) );
	}

	/**
	 * An authentication or not-found error from the cluster being switched
	 * to says nothing about the working one, which stays connected.
	 */
	public function test_failed_switch_keeps_the_old_connection_active() {
		$row = $this->seed( 10, 'Kept.' );
		$this->save_endpoint( 'https://qdrant.test' );

		foreach ( [
			'POST /points/delete' => 403,
			'GET /collections'    => 401,
		] as $request => $status ) {
			$new_server       = new Hyve_Fake_Qdrant();
			$new_server->fail = [ $request => [ $status, 'refused' ] ];
			$new_client       = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
			$new_server->attach( $new_client );

			$this->assertWPError( $new_client->init() );
			remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

			$this->assertTrue( Qdrant_API::is_active(), $request );
			$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
			$this->assertSame( 'https://qdrant.test', Main::get_settings()['qdrant_endpoint'] );
		}
	}

	/**
	 * A worker that runs while a switch is resetting storage, before the new
	 * cluster is recorded, does not mark rows for the old one.
	 */
	public function test_worker_during_a_switch_does_not_mark_rows() {
		$row = $this->seed( 10, 'First.', 'WordPress' );
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server = new Hyve_Fake_Qdrant();
		$new_client = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );
		$fired  = false;
		$worker = function ( $query ) use ( &$fired ) {
			if ( ! $fired && preg_match( '/^\s*(UPDATE|INSERT)/i', $query ) && false !== strpos( $query, Qdrant_API::SCHEMA ) ) {
				$fired = true;
				$this->qdrant->migrate_data();
			}
			return $query;
		};
		add_filter( 'query', $worker );

		try {
			$this->assertTrue( $new_client->init() );
		} finally {
			remove_filter( 'query', $worker );
			remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );
		}

		$this->assertTrue( $fired );
		$this->assertSame( 'WordPress', $this->storage_of( $row ) );
	}

	/**
	 * Direct indexing that uploads while a switch happens leaves its row for
	 * the new cluster's migration.
	 */
	public function test_switch_during_direct_indexing_leaves_the_row_for_migration() {
		$this->fake_embeddings();
		$id = $this->table->insert(
			[
				'post_id'      => 10,
				'post_title'   => 'Title 10',
				'post_content' => 'First.',
				'token_count'  => 10,
				'post_status'  => 'scheduled',
				'storage'      => 'WordPress',
			]
		);
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server = new Hyve_Fake_Qdrant();
		$new_client = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );

		$this->server->before = function ( $method, $path ) use ( $new_client ) {
			if ( 'PUT' === $method && '/collections/hyve/points' === $path ) {
				$this->server->before = null;
				$this->assertTrue( $new_client->init() );
			}
		};

		$this->assertTrue( $this->table->process_post( $id, false ) );
		$this->assertSame( 'processed', $this->table->get( $id )->post_status );
		$this->assertSame( 'WordPress', $this->storage_of( $id ) );

		$this->set_singleton( $new_client );
		$new_client->migrate_data();
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertSame( [ 'First.' ], array_column( $new_server->payloads(), 'post_content' ) );
	}

	/**
	 * Saving settings again after the cluster lost its collection uploads
	 * every chunk to the new, empty one.
	 */
	public function test_resave_after_the_collection_was_lost_uploads_every_chunk() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A recreated collection stays due for its reset until one completes:
	 * a clean-up that fails once does not leave every row marked for it.
	 */
	public function test_failed_reset_after_a_lost_collection_is_retried() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$this->server->fail        = [ 'POST /points/delete' => [ 500, 'boom' ] ];

		$this->assertWPError( $this->qdrant->init() );

		$this->server->fail = [];
		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A create request that fails after Qdrant created the collection still
	 * leaves the reset due.
	 */
	public function test_reset_stays_due_when_create_reports_an_error() {
		$this->seed( 10, 'First.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$this->server->fail        = [ 'PUT /collections/hyve' => [ 500, 'timeout' ] ];
		$this->server->before      = function ( $method, $path ) {
			if ( 'PUT' === $method && '/collections/hyve' === $path ) {
				$this->server->collections[ Qdrant_API::COLLECTION_NAME ] = [
					'points'  => [],
					'indexes' => [],
				];
			}
		};

		$this->assertWPError( $this->qdrant->init() );

		$this->server->fail   = [];
		$this->server->before = null;
		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A failed switch to another empty cluster keeps the working cluster's
	 * own pending reset.
	 */
	public function test_failed_switch_keeps_the_pending_reset_of_the_working_cluster() {
		$this->seed( 10, 'First.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$this->server->fail        = [ 'POST /points/delete' => [ 500, 'boom' ] ];
		$this->assertWPError( $this->qdrant->init() );
		$this->server->fail = [];

		$new_server              = new Hyve_Fake_Qdrant();
		$new_server->collections = [];
		$new_server->fail        = [ 'POST /points/delete' => [ 500, 'boom' ] ];
		$new_client              = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );
		$this->assertWPError( $new_client->init() );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * Two clusters' pending resets, written by overlapping requests, do not
	 * overwrite each other, whether both are added or one is cleared.
	 */
	public function test_pending_resets_of_two_clusters_are_independent() {
		$set = new ReflectionMethod( Qdrant_API::class, 'set_reset_pending' );
		$set->setAccessible( true );
		$due = new ReflectionMethod( Qdrant_API::class, 'reset_pending' );
		$due->setAccessible( true );

		foreach ( [ false, true ] as $b_due ) {
			$fired = false;
			$other = function ( $query ) use ( &$fired, $set, $b_due ) {
				if ( ! $fired && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/i', $query ) && false !== strpos( $query, Qdrant_API::RESET_PENDING ) ) {
					$fired = true;
					$set->invoke( null, 'https://b.test:6333', $b_due );
				}
				return $query;
			};
			$set->invoke( null, 'https://a.test:6333', false );
			$set->invoke( null, 'https://b.test:6333', ! $b_due );
			add_filter( 'query', $other );

			try {
				$set->invoke( null, 'https://a.test:6333', true );
			} finally {
				remove_filter( 'query', $other );
			}

			$this->assertTrue( $fired );
			$this->assertTrue( $due->invoke( null, 'https://a.test:6333' ) );
			$this->assertSame( $b_due, $due->invoke( null, 'https://b.test:6333' ) );
		}
	}

	/**
	 * When the pending reset cannot be recorded, the collection is not
	 * created: a reset that could be lost is never started.
	 */
	public function test_unrecorded_pending_reset_stops_before_create() {
		$this->seed( 10, 'First.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$fail                      = function ( $query ) {
			return preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) && false !== strpos( $query, Qdrant_API::RESET_PENDING ) ? '' : $query;
		};
		add_filter( 'query', $fail );

		try {
			$this->assertWPError( $this->qdrant->init() );
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertSame( [], $this->server->requests_to( 'PUT', '/collections/hyve' ) );
	}

	/**
	 * Fail the next storage UPDATE on the chunk table.
	 *
	 * @return callable The query filter, to remove.
	 */
	private function fail_storage_update() {
		$fail = function ( $query ) {
			return preg_match( '/^\s*UPDATE\s+`?\w*hyve`?\s+SET\s+`storage`/i', $query ) ? '' : $query;
		};
		add_filter( 'query', $fail );

		return $fail;
	}

	/**
	 * A reset whose storage UPDATE fails stays due: the next init reports
	 * the error, and the next check resets and uploads every chunk.
	 */
	public function test_failed_storage_update_keeps_the_reset_due() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$fail                      = $this->fail_storage_update();

		try {
			$this->assertWPError( $this->qdrant->init() );
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A URL change whose storage UPDATE fails is retried: the new URL is
	 * only recorded once every row waits for the upload.
	 */
	public function test_failed_storage_update_retries_the_url_change() {
		update_option( Qdrant_API::SITE, 'old-domain.test' );
		$row = $this->seed( 5, 'Ours.' );
		$this->point( 5, 'Ours.', 'https://old-domain.test' );
		$fail = $this->fail_storage_update();

		try {
			Qdrant_API::has_pending_migration();
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertSame( 'old-domain.test', get_option( Qdrant_API::SITE ) );

		delete_option( Qdrant_API::UPGRADE_RETRY_AT );
		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Ours.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * Overlapping saves for two clusters can record the other cluster's
	 * connection while the saved endpoint is this one: the next check
	 * resets this cluster and uploads every chunk to it.
	 */
	public function test_overlapping_saves_for_two_clusters_reset_the_saved_one() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$this->assertTrue( $this->qdrant->init() );

		$other_server = new Hyve_Fake_Qdrant();
		$other_client = new Qdrant_API( 'test-key', 'https://other-cluster.test' );
		$other_server->attach( $other_client );
		$this->assertTrue( $other_client->init() );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $other_client, 'migrate_data' ] );

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
		$this->assertFalse( Qdrant_API::has_pending_migration() );
	}

	/**
	 * Run a callback once, when a reset clears its due flag.
	 *
	 * @param callable $callback Runs before the clear.
	 * @param bool     $fired    Set once it ran.
	 *
	 * @return callable The query filter, to remove.
	 */
	private function before_reset_clear( $callback, &$fired ) {
		$fired  = false;
		$filter = function ( $query ) use ( $callback, &$fired ) {
			if ( ! $fired && preg_match( '/^\s*DELETE/i', $query ) && false !== strpos( $query, Qdrant_API::RESET_PENDING ) ) {
				$fired = true;
				$callback();
			}
			return $query;
		};
		add_filter( 'query', $filter );

		return $filter;
	}

	/**
	 * Mark this cluster's reset due.
	 */
	private function mark_reset_due() {
		$set = new ReflectionMethod( Qdrant_API::class, 'set_reset_pending' );
		$set->setAccessible( true );
		$set->invoke( null, $this->qdrant->client_target(), true );
	}

	/**
	 * A check from chat during a save's reset, after a batch uploaded under
	 * the new connection, does not start a second reset that could delete
	 * those points after the first one is done.
	 */
	public function test_check_during_a_saves_reset_does_not_reset_again() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->server->collections = [];
		$filter                    = $this->before_reset_clear(
			function () {
				$this->qdrant->migrate_data();
				$fail = $this->fail_storage_update();
				Qdrant_API::has_pending_migration();
				remove_filter( 'query', $fail );
			},
			$fired
		);

		try {
			$this->assertTrue( $this->qdrant->init() );
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertTrue( $fired );
		Qdrant_API::has_pending_migration();
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A save during a reset that chat started is refused rather than run
	 * as a second reset.
	 */
	public function test_save_during_a_checks_reset_is_refused() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->point( 10, 'First.', get_site_url() );
		$this->point( 11, 'Second.', get_site_url() );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->mark_reset_due();
		$filter = $this->before_reset_clear(
			function () {
				$this->qdrant->migrate_data();
				$fail = $this->fail_storage_update();
				$this->assertWPError( $this->qdrant->init() );
				remove_filter( 'query', $fail );
			},
			$fired
		);

		try {
			Qdrant_API::has_pending_migration();
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertTrue( $fired );
		Qdrant_API::has_pending_migration();
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * After a reset fails past its delete, chat answers from local vectors
	 * and the status shows the unfinished work with an error.
	 */
	public function test_failed_reset_keeps_chat_local_and_shows_in_status() {
		$this->seed( 5, 'Ours QUOKKA.' );
		$this->seed_padding();
		$this->point( 5, 'Ours QUOKKA.', get_site_url() );
		$this->save_endpoint( 'https://qdrant.test' );
		$this->mark_reset_due();
		$fail = $this->fail_storage_update();

		try {
			Qdrant_API::has_pending_migration();
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertSame( [], $this->contents_of( get_site_url() ) );
		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertStringContainsString( 'Ours QUOKKA', API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 ) );

		$status = Qdrant_API::migration_status();
		$this->assertTrue( $status['in_progress'] );
		$this->assertNotEmpty( $status['error'] );
	}

	/**
	 * After a URL change fails, chat answers from local vectors and the
	 * status shows the unfinished work with an error.
	 */
	public function test_failed_url_change_keeps_chat_local_and_shows_in_status() {
		update_option( Qdrant_API::SITE, 'old-domain.test' );
		$this->seed( 5, 'Ours QUOKKA.' );
		$this->seed_padding();
		$this->point( 5, 'Ours QUOKKA.', 'https://old-domain.test' );
		$fail = $this->fail_storage_update();

		try {
			Qdrant_API::has_pending_migration();
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertStringContainsString( 'Ours QUOKKA', API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 ) );

		$status = Qdrant_API::migration_status();
		$this->assertTrue( $status['in_progress'] );
		$this->assertNotEmpty( $status['error'] );
	}

	/**
	 * Re-saving settings after another site sharing the cluster recreated
	 * the collection uploads every chunk: none of this site's points are
	 * there, though the connection looks live.
	 */
	public function test_resave_after_another_site_recreated_the_collection_uploads_every_chunk() {
		$this->seed( 10, 'First.' );
		$this->seed( 11, 'Second.' );
		$this->point( 10, 'Theirs.', self::OTHER_SITE );
		$this->save_endpoint( 'https://qdrant.test' );

		$this->assertTrue( $this->qdrant->init() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'First.', 'Second.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'Theirs.' ], $this->contents_of( self::OTHER_SITE ) );
	}

	/**
	 * A connection from before this update answers chat from local vectors
	 * until the one-time check confirms this site's points.
	 */
	public function test_unconfirmed_connection_from_before_the_update_keeps_chat_local() {
		delete_option( Qdrant_API::SITE );
		$this->seed( 5, 'Ours QUOKKA.' );
		$this->seed_padding();
		$this->point( 5, 'Ours QUOKKA.', 'https://old-domain.test' );
		$this->server->fail = [ 'POST /points/count' => [ 500, 'boom' ] ];

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertStringContainsString( 'Ours QUOKKA', API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 ) );
	}

	/**
	 * A site that moved before this update and indexed more content since
	 * has points under both URLs: the first check uploads every chunk under
	 * the current one.
	 */
	public function test_site_moved_before_the_update_with_newer_points_is_reuploaded() {
		delete_option( Qdrant_API::SITE );
		$this->seed( 5, 'Older.' );
		$this->seed( 6, 'Newer.' );
		$this->point( 5, 'Older.', 'https://old-domain.test' );
		$this->point( 6, 'Newer.', get_site_url() );

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Newer.', 'Older.' ], $this->contents_of( get_site_url() ) );
		$this->assertSame( [ 'Older.' ], $this->contents_of( 'https://old-domain.test' ) );
	}

	/**
	 * A collection recreated without this site's points, with no settings
	 * save, is found by the next periodic count: chat answers from local
	 * vectors until every chunk is uploaded again.
	 */
	public function test_collection_recreated_without_a_save_is_reuploaded() {
		$this->seed( 5, 'Ours QUOKKA.' );
		$this->seed_padding();
		$this->point( 5, 'Ours QUOKKA.', get_site_url() );
		update_option( Qdrant_API::CHECKED_AT, time() );
		$this->assertFalse( Qdrant_API::has_pending_migration() );

		$this->server->collections[ Qdrant_API::COLLECTION_NAME ]['points'] = [];
		update_option( Qdrant_API::CHECKED_AT, time() - Qdrant_API::CHECK_INTERVAL - 1 );

		$this->assertTrue( Qdrant_API::has_pending_migration() );
		$this->assertStringContainsString( 'Ours QUOKKA', API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 ) );

		$this->qdrant->migrate_data();

		$this->assertSame( [ 'Ours QUOKKA.', 'Padding content.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A failed local row count is a failed check, retried later, not a
	 * passed one.
	 */
	public function test_failed_row_count_is_not_a_passed_check() {
		$this->seed( 5, 'Ours.' );
		$fail = function ( $query ) {
			return preg_match( '/^\s*SELECT COUNT\(\*\) FROM `?\w*hyve`? WHERE storage/i', $query ) ? 'SELECT broken FROM' : $query;
		};
		add_filter( 'query', $fail );

		try {
			Qdrant_API::has_pending_migration();
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertFalse( get_option( Qdrant_API::CHECKED_AT ) );
		$this->assertGreaterThan( time(), (int) get_option( Qdrant_API::UPGRADE_RETRY_AT ) );
	}

	/**
	 * Direct indexing writes the migration's point id, so a retried upload
	 * replaces its point instead of adding a second one.
	 */
	public function test_direct_indexing_uses_the_rows_point_id() {
		$row = $this->seed( 5, 'Ours.', 'WordPress' );
		$this->table->update( $row, [ 'post_status' => 'pending' ] );
		$this->fake_embeddings();

		$this->assertTrue( $this->table->process_post( $row ) );
		$this->table->update( $row, [ 'post_status' => 'pending' ] );
		$this->assertTrue( $this->table->process_post( $row ) );

		$this->assertSame( [ 'Ours.' ], $this->contents_of( get_site_url() ) );
	}

	/**
	 * A failed count of rows still to upload is pending: chat answers from
	 * local vectors and the status shows unfinished work.
	 */
	public function test_failed_pending_count_keeps_chat_local() {
		$this->seed( 5, 'Ours.', 'WordPress' );
		update_option( Qdrant_API::CHECKED_AT, time() );
		$fail = function ( $query ) {
			return false !== strpos( $query, "embeddings NOT IN ('', '[]', 'null')" ) && 0 === strpos( ltrim( $query ), 'SELECT COUNT' ) ? 'SELECT broken FROM' : $query;
		};
		add_filter( 'query', $fail );

		try {
			$pending = Qdrant_API::has_pending_migration();
			$status  = Qdrant_API::migration_status();
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertTrue( $pending );
		$this->assertTrue( $status['in_progress'] );
	}

	/**
	 * A point keeps its id whatever the request's scheme, so a retry over
	 * the other scheme replaces it.
	 */
	public function test_point_id_does_not_depend_on_the_request_scheme() {
		$scheme = function ( $url ) {
			return set_url_scheme( $url, 'http' );
		};
		add_filter( 'site_url', $scheme );
		$http = Qdrant_API::point_id( 'row-5' );
		remove_filter( 'site_url', $scheme );

		$scheme = function ( $url ) {
			return set_url_scheme( $url, 'https' );
		};
		add_filter( 'site_url', $scheme );
		$https = Qdrant_API::point_id( 'row-5' );
		remove_filter( 'site_url', $scheme );

		$this->assertSame( $http, $https );
	}

	/**
	 * An error stored by an earlier version, raw reply included, is shown
	 * as fixed text in the migration status.
	 */
	public function test_migration_status_never_shows_a_stored_raw_error() {
		$this->seed( 10, 'First.', 'WordPress' );
		update_option(
			Qdrant_API::ERROR_OPTION_KEY,
			[
				'code'     => 0,
				'message'  => 'cURL error 7: Failed to connect to 10.0.0.5 port 8089 INTERNAL-MARKER-9931',
				'date'     => wp_date( 'c' ),
				'provider' => 'Qdrant',
			]
		);

		$this->assertSame( 'Hyve could not connect to Qdrant.', Qdrant_API::migration_status()['error'] ?? '' );
	}

	/**
	 * The same cluster stored with different host case is not a switch.
	 */
	public function test_resave_with_a_differently_cased_host_is_not_a_switch() {
		$row = $this->seed( 10, 'Kept.' );
		$this->point( 10, 'Kept.', get_site_url() );
		$this->save_endpoint( 'https://Qdrant.Test' );

		$this->assertTrue( $this->qdrant->init() );

		$this->assertSame( [], $this->server->requests_to( 'POST', '/points/delete' ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * Between the remote prune and the local promotion of an import, chat
	 * still finds the published generation.
	 */
	public function test_chat_serves_a_published_generation_before_local_promotion() {
		$this->seed( 5, 'Old text QUOKKA.' );
		$this->table->insert(
			[
				'post_id'      => 5,
				'post_title'   => 'Title 5',
				'post_content' => 'New text QUOKKA.',
				'embeddings'   => wp_json_encode( [ 1.0, 0.0, 0.0 ] ),
				'token_count'  => 10,
				'post_status'  => 'staging',
				'storage'      => 'WordPress',
			]
		);
		$this->seed_padding();
		$this->point( 5, 'New text QUOKKA.', get_site_url() );

		$context = API::instance()->search_knowledge_base( [ 1.0, 0.0, 0.0 ], 0.3, 2000 );

		$this->assertStringContainsString( 'New text', $context );
	}

	/**
	 * Answer OpenAI embeddings requests with a fixed vector.
	 *
	 * @return void
	 */
	private function fake_embeddings() {
		$property = new ReflectionProperty( \ThemeIsle\HyveLite\OpenAI::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, new \ThemeIsle\HyveLite\OpenAI( 'scope-test-key' ) );
		delete_transient( 'hyve_rate_' . hash( 'sha256', 'scope-test-key:embeddings' ) );
		add_filter( 'pre_http_request', [ $this, 'embeddings_response' ], 10, 3 );
	}

	/**
	 * Fixed embeddings for every input.
	 *
	 * @param mixed                $pre  Previous result.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Request URL.
	 *
	 * @return array<string, mixed>
	 */
	public function embeddings_response( $pre, $args, $url ) {
		$input = json_decode( (string) ( $args['body'] ?? '{}' ), true );
		$data  = [];

		foreach ( array_keys( (array) ( $input['input'] ?? [ '' ] ) ) as $index ) {
			$data[] = [
				'index'     => $index,
				'embedding' => [ 1.0, 0.0, 0.0 ],
			];
		}

		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [],
			'body'     => (string) wp_json_encode( [ 'data' => $data ] ),
		];
	}

	/**
	 * A switch whose clean-up fails keeps the old cluster, so the index
	 * version recorded must stay the old cluster's.
	 */
	public function test_failed_switch_keeps_the_old_clusters_index_state() {
		delete_option( Qdrant_API::SCHEMA );
		$this->server->strict = true;
		$this->point( 5, 'Ours.', get_site_url() );
		$this->save_endpoint( 'https://qdrant.test' );
		$new_server       = new Hyve_Fake_Qdrant();
		$new_server->fail = [ 'POST /points/delete' => [ 500, 'boom' ] ];
		$new_client       = new Qdrant_API( 'test-key', 'https://new-cluster.test' );
		$new_server->attach( $new_client );

		$this->assertWPError( $new_client->init() );
		remove_action( Qdrant_API::MIGRATE_HOOK, [ $new_client, 'migrate_data' ] );

		$this->assertFalse( get_option( Qdrant_API::SCHEMA ) );
		$this->assertSame( [ 'Ours.' ], array_column( $this->qdrant->search( [ 1.0, 0.0, 0.0 ], 0.3 ), 'post_content' ) );
	}

	/**
	 * Same when the site URL changes while a batch uploads under the old one.
	 */
	public function test_url_change_during_a_migration_batch_uploads_its_rows_again() {
		$row  = $this->seed( 10, 'First.', 'WordPress' );
		$move = function () {
			return 'http://moved.test';
		};

		$this->server->before = function ( $method, $path ) use ( $move ) {
			if ( 'PUT' === $method && '/collections/hyve/points' === $path ) {
				$this->server->before = null;
				add_filter( 'option_siteurl', $move );
				Qdrant_API::has_pending_migration();
			}
		};
		$this->qdrant->migrate_data();

		$this->assertSame( 'WordPress', $this->storage_of( $row ) );

		$this->qdrant->migrate_data();
		remove_filter( 'option_siteurl', $move );

		$this->assertSame( [ 'First.' ], $this->contents_of( 'http://moved.test' ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * The same cluster written with its default port is not a switch.
	 */
	public function test_same_cluster_with_explicit_port_is_not_a_switch() {
		$row = $this->seed( 10, 'Kept.' );
		$this->point( 10, 'Kept.', get_site_url() );
		$this->save_endpoint( 'https://qdrant.test:6333' );

		$this->assertTrue( $this->qdrant->init() );

		$this->assertSame( [], $this->server->requests_to( 'POST', '/points/delete' ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
	}

	/**
	 * Store the endpoint the site was connected with.
	 *
	 * @param string $endpoint Endpoint.
	 *
	 * @return void
	 */
	private function save_endpoint( $endpoint ) {
		$settings                    = Main::get_settings();
		$settings['qdrant_api_key']  = 'test-key';
		$settings['qdrant_endpoint'] = $endpoint;
		Main::save_settings( $settings );
	}

	/**
	 * Saving settings again on a live connection deletes nothing.
	 */
	public function test_resave_on_a_live_connection_deletes_nothing() {
		$row = $this->seed( 10, 'Kept.' );
		$this->point( 10, 'Kept.', get_site_url() );

		$this->assertTrue( $this->qdrant->init() );

		$this->assertSame( [], $this->server->requests_to( 'POST', '/points/delete' ) );
		$this->assertSame( 'Qdrant', $this->storage_of( $row ) );
		$this->assertSame( [ 'Kept.' ], $this->contents_of( get_site_url() ) );
	}
}

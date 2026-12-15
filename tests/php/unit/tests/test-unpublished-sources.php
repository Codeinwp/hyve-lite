<?php
/**
 * Indexed posts that stop being published leave the knowledge base.
 *
 * @package Codeinwp\HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\Qdrant_API;

require_once dirname( __DIR__ ) . '/fixtures/class-fake-qdrant.php';

/**
 * Class UnpublishedSourcesTest
 *
 * Only published and private posts are indexed. A post that moves to any
 * other status is withdrawn (its chunks, Qdrant points or hosted copy are
 * removed) and is indexed again when it is published again.
 */
class UnpublishedSourcesTest extends WP_UnitTestCase {

	/**
	 * Outbound requests: URL and decoded body.
	 *
	 * @var array<int, array{url: string, body: mixed}>
	 */
	private $requests = [];

	/**
	 * Answer for platform and OpenAI calls: 'ok' or 'down'.
	 *
	 * @var string
	 */
	private $answer = 'ok';

	/**
	 * Fake Qdrant server, when a test uses one.
	 *
	 * @var Hyve_Fake_Qdrant|null
	 */
	private $server = null;

	/**
	 * Runs when the fake platform receives an upload, before it answers.
	 *
	 * @var callable|null
	 */
	private $on_upsert = null;

	/**
	 * Runs when the fake platform receives a delete, before it answers.
	 *
	 * @var callable|null
	 */
	private $on_delete = null;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		new DB_Table();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hyve" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		DB_Table::instance()->delete_by_post_id( 0 );

		$this->requests  = [];
		$this->answer    = 'ok';
		$this->on_upsert = null;
		$this->on_delete = null;
		delete_option( 'hyve_qdrant_status' );
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_SELF ] );
		add_filter( 'pre_http_request', [ $this, 'fake_http' ], 10, 3 );
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		unset( $_REQUEST['_inline_edit'], $_REQUEST['bulk_edit'] );
		remove_all_filters( 'pre_http_request' );
		$this->set_qdrant( null );
		$this->set_openai( null );
		foreach ( [ 'hyve_settings', 'hyve_qdrant_status', Qdrant_API::SCHEMA, Qdrant_API::SITE, DB_Table::CONNECT_DELETE_OPTION, DB_Table::CONNECT_SYNC_OPTION ] as $option ) {
			delete_option( $option );
		}
		delete_transient( 'hyve_connect_stats' );
		foreach ( [ DB_Table::CONNECT_DELETE_HOOK, DB_Table::CONNECT_SYNC_HOOK, DB_Table::WITHDRAW_HOOK, 'hyve_update_posts' ] as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Answer every outbound request: OpenAI and the platform per $answer,
	 * anything else refused.
	 *
	 * @param false|array<string, mixed>|\WP_Error $pre  Short-circuit value.
	 * @param array<string, mixed>                 $args Request arguments.
	 * @param string                               $url  Request URL.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fake_http( $pre, $args, $url ) {
		$body             = json_decode( isset( $args['body'] ) ? (string) $args['body'] : '', true );
		$this->requests[] = [
			'url'  => $url,
			'body' => $body,
		];

		if ( 'down' === $this->answer ) {
			return new \WP_Error( 'http_request_failed', 'Could not resolve host.' );
		}

		if ( false !== strpos( $url, '/moderations' ) ) {
			return $this->json( [ 'results' => [ [ 'flagged' => false ] ] ] );
		}

		if ( false !== strpos( $url, '/embeddings' ) ) {
			return $this->json( [ 'data' => [ [ 'embedding' => [ 1.0, 0.0, 0.0 ] ] ] ] );
		}

		if ( false !== strpos( $url, '/responses' ) ) {
			return $this->json( [ 'id' => 'resp_test' ] );
		}

		if ( false !== strpos( $url, Hyve_Connect::PATH_QUOTA ) ) {
			return $this->json( [ 'kb' => [ 'chunks' => 1 ] ] );
		}

		if ( is_array( $body ) && isset( $body['action'] ) ) {
			$result = [];

			if ( 'delete' === $body['action'] && null !== $this->on_delete ) {
				call_user_func( $this->on_delete );
			}

			if ( 'upsert' === $body['action'] ) {
				if ( null !== $this->on_upsert ) {
					call_user_func( $this->on_upsert );
				}

				foreach ( $body['documents'] as $document ) {
					$result['results'][] = [
						'id'     => (int) $document['id'],
						'status' => 'stored',
						'chunks' => 1,
						'tokens' => 10,
					];
				}
			}

			return [
				'response' => [ 'code' => 200 ],
				'body'     => 'event: job_complete' . "\n" . 'data: ' . wp_json_encode( $result ) . "\n\n",
			];
		}

		return new \WP_Error( 'unexpected_request', 'Unexpected request: ' . $url );
	}

	/**
	 * A JSON 200 response.
	 *
	 * @param array<string, mixed> $data Body.
	 *
	 * @return array<string, mixed>
	 */
	private function json( $data ) {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode( $data ),
		];
	}

	/**
	 * Platform requests with the given `hyve-kb` action.
	 *
	 * @param string $action Action name.
	 *
	 * @return array<int, array<string, mixed>> Decoded bodies.
	 */
	private function kb_requests( $action ) {
		$out = [];

		foreach ( $this->requests as $request ) {
			if ( is_array( $request['body'] ) && ( $request['body']['action'] ?? '' ) === $action ) {
				$out[] = $request['body'];
			}
		}

		return $out;
	}

	/**
	 * Ids of the platform deletes sent once the first upload started.
	 *
	 * @return array<int, array<int, int>>
	 */
	private function deletes_after_upload() {
		$uploaded = false;
		$out      = [];

		foreach ( $this->requests as $request ) {
			$action   = is_array( $request['body'] ) ? ( $request['body']['action'] ?? '' ) : '';
			$uploaded = $uploaded || 'upsert' === $action;

			if ( $uploaded && 'delete' === $action ) {
				$out[] = $request['body']['ids'];
			}
		}

		return $out;
	}

	/**
	 * A published post indexed in self-hosted mode, with one chunk row.
	 *
	 * @param string               $text Chunk text.
	 * @param array<string, mixed> $args Post arguments.
	 *
	 * @return int Post ID.
	 */
	private function indexed_post( $text = 'The launch code is HYVEMARKERA7731.', $args = [] ) {
		$post_id = self::factory()->post->create(
			array_merge(
				[
					'post_title'   => 'Launch plan',
					'post_content' => $text,
				],
				$args
			)
		);

		DB_Table::instance()->insert(
			[
				'post_id'      => $post_id,
				'post_title'   => 'Launch plan',
				'post_content' => $text,
				'embeddings'   => wp_json_encode( [ 1.0, 0.0, 0.0 ] ),
				'token_count'  => 12,
				'post_status'  => 'processed',
				'storage'      => 'WordPress',
			]
		);
		update_post_meta( $post_id, '_hyve_added', 1 );

		return $post_id;
	}

	/**
	 * Chunk rows of a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return int
	 */
	private function rows( $post_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'hyve', $post_id ) );
	}

	/**
	 * Move a post to a status the way its editor does.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  New status.
	 *
	 * @return void
	 */
	private function move( $post_id, $status ) {
		if ( 'trash' === $status ) {
			wp_trash_post( $post_id );
			return;
		}

		$update = [
			'ID'          => $post_id,
			'post_status' => $status,
		];

		if ( 'future' === $status ) {
			$update['post_date']     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			$update['post_date_gmt'] = $update['post_date'];
		}

		wp_update_post( $update );
	}

	/**
	 * Assert that a post was withdrawn from the knowledge base.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function assert_withdrawn( $post_id ) {
		clean_post_cache( $post_id );
		$this->assertSame( 0, $this->rows( $post_id ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_needs_update', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * Replace the Qdrant_API singleton.
	 *
	 * @param Qdrant_API|null $instance Instance.
	 *
	 * @return void
	 */
	private function set_qdrant( $instance ) {
		$property = new ReflectionProperty( Qdrant_API::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $instance );
	}

	/**
	 * Replace the OpenAI singleton, so the next call reads the settings.
	 *
	 * @param \ThemeIsle\HyveLite\OpenAI|null $instance Instance.
	 *
	 * @return void
	 */
	private function set_openai( $instance ) {
		$property = new ReflectionProperty( \ThemeIsle\HyveLite\OpenAI::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $instance );
	}

	/**
	 * Every status other than publish and private withdraws the source.
	 *
	 * @return array<string, array{string}>
	 */
	public function withdrawn_statuses() {
		return [
			'draft'   => [ 'draft' ],
			'pending' => [ 'pending' ],
			'future'  => [ 'future' ],
			'trash'   => [ 'trash' ],
		];
	}

	/**
	 * Self-hosted: the chunks go and the post is marked withdrawn.
	 *
	 * @dataProvider withdrawn_statuses
	 *
	 * @param string $status New status.
	 */
	public function test_leaving_publish_withdraws_the_source( $status ) {
		$post_id = $this->indexed_post();

		$this->move( $post_id, $status );

		$this->assertSame( $status, get_post_status( $post_id ) );
		$this->assert_withdrawn( $post_id );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A private post moved to draft is withdrawn too.
	 */
	public function test_private_to_draft_withdraws() {
		$post_id = $this->indexed_post( 'Private text.', [ 'post_status' => 'private' ] );

		$this->move( $post_id, 'draft' );

		$this->assert_withdrawn( $post_id );
	}

	/**
	 * Quick Edit and bulk edit skip save_post's flagging, not the withdrawal.
	 *
	 * @return array<string, array{string}>
	 */
	public function list_table_edits() {
		return [
			'quick edit' => [ '_inline_edit' ],
			'bulk edit'  => [ 'bulk_edit' ],
		];
	}

	/**
	 * Quick Edit and bulk edit withdraw the source.
	 *
	 * @dataProvider list_table_edits
	 *
	 * @param string $key Request key the list table sets.
	 */
	public function test_list_table_edits_withdraw( $key ) {
		$post_id          = $this->indexed_post();
		$_REQUEST[ $key ] = '1';

		$this->move( $post_id, 'draft' );

		$this->assert_withdrawn( $post_id );
	}

	/**
	 * Published to private keeps the source indexed.
	 */
	public function test_publish_to_private_keeps_the_source() {
		$post_id = $this->indexed_post();

		$this->move( $post_id, 'private' );

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * Editing a published source still flags it for re-indexing.
	 */
	public function test_editing_a_published_source_keeps_it() {
		$post_id = $this->indexed_post();

		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Launch plan v2',
			]
		);

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * A post that was never indexed is left alone.
	 */
	public function test_unindexed_post_is_ignored() {
		$post_id = self::factory()->post->create();

		$this->move( $post_id, 'draft' );

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * Pipeline-owned entries (not viewable) are never withdrawn.
	 */
	public function test_hyve_docs_entries_are_untouched() {
		$post_id = wp_insert_post(
			[
				'post_type'    => 'hyve_docs',
				'post_status'  => 'publish',
				'post_title'   => 'Custom data',
				'post_content' => 'Custom text.',
			]
		);
		DB_Table::instance()->insert(
			[
				'post_id'      => $post_id,
				'post_title'   => 'Custom data',
				'post_content' => 'Custom text.',
				'token_count'  => 3,
				'post_status'  => 'processed',
			]
		);
		update_post_meta( $post_id, '_hyve_added', 1 );

		$this->move( $post_id, 'draft' );
		DB_Table::instance()->update_posts();

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
	}

	/**
	 * Permanent deletion still removes everything.
	 */
	public function test_permanent_delete_still_removes_the_rows() {
		$post_id = $this->indexed_post();

		wp_delete_post( $post_id, true );

		$this->assertSame( 0, $this->rows( $post_id ) );
	}

	/**
	 * A withdrawn post is not served to an anonymous visitor.
	 */
	public function test_withdrawn_text_is_not_served_to_chat() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );

		$withdrawn = $this->indexed_post( 'The launch code is HYVEMARKERA7731.' );
		$this->indexed_post( 'Our opening hours are HYVEKEPTB4410.' );

		$this->move( $withdrawn, 'draft' );

		// The response carries the assembled context for an administrator only.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'message', 'What is the launch code?' );
		$request->set_param( 'thread_id', 'conv_local' );

		$response = API::instance()->send_chat( $request )->get_data();

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertStringContainsString( 'HYVEKEPTB4410', $response['content'] );
		$this->assertStringNotContainsString( 'HYVEMARKERA7731', $response['content'] );
	}

	/**
	 * With the only source withdrawn, chat answers as an empty knowledge base.
	 */
	public function test_withdrawing_the_only_source_empties_the_knowledge_base() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$post_id = $this->indexed_post();

		$this->move( $post_id, 'pending' );

		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'message', 'What is the launch code?' );

		$this->assertSame( 'kb_empty', API::instance()->send_chat( $request )->get_data()['code'] );
	}

	/**
	 * Publishing a withdrawn post queues it for re-indexing, and the update
	 * cron indexes it again.
	 */
	public function test_republishing_indexes_the_post_again() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		$post_id = $this->indexed_post();
		$this->move( $post_id, 'draft' );

		$this->move( $post_id, 'publish' );

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
		$this->assertNotFalse( wp_next_scheduled( 'hyve_update_posts' ) );

		DB_Table::instance()->update_posts();

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Making a withdrawn draft private also brings it back.
	 */
	public function test_withdrawn_post_made_private_is_restored() {
		$post_id = $this->indexed_post();
		$this->move( $post_id, 'draft' );

		$this->move( $post_id, 'private' );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * A post rescheduled for later comes back when WordPress publishes it.
	 */
	public function test_scheduled_post_returns_when_published() {
		$post_id = $this->indexed_post();
		$this->move( $post_id, 'future' );
		$this->assert_withdrawn( $post_id );

		wp_publish_post( $post_id );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Restoring a trashed post brings it back as a draft, still withdrawn.
	 */
	public function test_untrashed_post_stays_withdrawn() {
		$post_id = $this->indexed_post();
		wp_trash_post( $post_id );

		wp_untrash_post( $post_id );

		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assert_withdrawn( $post_id );
	}

	/**
	 * Removing a withdrawn post from the knowledge base keeps it out after
	 * it is published again.
	 */
	public function test_removing_a_withdrawn_post_keeps_it_out() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$post_id = $this->indexed_post();
		$this->move( $post_id, 'draft' );

		$request = new WP_REST_Request( 'DELETE', '/hyve/v1/data' );
		$request->set_param( 'id', $post_id );
		API::instance()->delete_data( $request );
		$this->move( $post_id, 'publish' );

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_added', true ) );
	}

	/**
	 * The add route refuses a post that is not published or private.
	 */
	public function test_add_route_refuses_a_draft() {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_content' => 'Draft text.',
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/data' );
		$request->set_param( 'data', [ 'ID' => $post_id ] );
		$response = API::instance()->add_data( $request )->get_data();

		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_processing_error', true ) );
		$this->assertSame( 0, $this->rows( $post_id ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * The row action offers adding only for published or private posts, and
	 * removal for withdrawn ones.
	 */
	public function test_row_action_follows_the_status() {
		$main      = new Main();
		$draft     = get_post( self::factory()->post->create( [ 'post_status' => 'draft' ] ) );
		$published = get_post( self::factory()->post->create() );
		$withdrawn = $this->indexed_post();
		$this->move( $withdrawn, 'draft' );

		$this->assertArrayNotHasKey( 'add_to_hyve_knowledge_base', $main->add_to_knowledge_base_row_action( [], $draft ) );
		$this->assertStringContainsString( 'data-action="add"', $main->add_to_knowledge_base_row_action( [], $published )['add_to_hyve_knowledge_base'] );
		$this->assertStringContainsString( 'data-action="delete"', $main->add_to_knowledge_base_row_action( [], get_post( $withdrawn ) )['add_to_hyve_knowledge_base'] );
	}

	/**
	 * Sources withdrawn before this fix (or by a path that skipped the
	 * hooks) are removed by the update cron, a batch at a time.
	 */
	public function test_update_cron_sweeps_stale_sources_in_batches() {
		$stale = [];

		for ( $i = 0; $i < DB_Table::WITHDRAW_BATCH + 1; $i++ ) {
			$post_id = self::factory()->post->create( [ 'post_status' => 'draft' ] );
			DB_Table::instance()->insert(
				[
					'post_id'      => $post_id,
					'post_title'   => 'Old',
					'post_content' => 'Stale text.',
					'token_count'  => 3,
					'post_status'  => 'processed',
				]
			);
			update_post_meta( $post_id, '_hyve_added', 1 );
			$stale[] = $post_id;
		}
		$trashed = self::factory()->post->create( [ 'post_status' => 'trash' ] );
		update_post_meta( $trashed, '_hyve_added', 1 );
		$kept = $this->indexed_post();
		wp_clear_scheduled_hook( DB_Table::WITHDRAW_HOOK );

		DB_Table::instance()->update_posts();

		$withdrawn = array_filter(
			$stale,
			function ( $id ) {
				return '1' === get_post_meta( $id, '_hyve_withdrawn', true );
			}
		);
		$this->assertCount( DB_Table::WITHDRAW_BATCH, $withdrawn );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::WITHDRAW_HOOK ) );

		DB_Table::instance()->withdraw_unpublished_sources();

		foreach ( $stale as $post_id ) {
			$this->assert_withdrawn( $post_id );
		}
		$this->assertSame( '1', get_post_meta( $trashed, '_hyve_withdrawn', true ) );
		$this->assertSame( 1, $this->rows( $kept ) );
		$this->assertSame( '1', get_post_meta( $kept, '_hyve_added', true ) );
	}

	/**
	 * The first load after updating runs the sweep right away.
	 */
	public function test_sweep_is_scheduled_once_after_updating() {
		delete_option( DB_Table::WITHDRAW_SWEPT_OPTION );
		wp_clear_scheduled_hook( DB_Table::WITHDRAW_HOOK );

		new DB_Table();

		$this->assertNotFalse( wp_next_scheduled( DB_Table::WITHDRAW_HOOK ) );
		$this->assertNotFalse( get_option( DB_Table::WITHDRAW_SWEPT_OPTION ) );

		wp_clear_scheduled_hook( DB_Table::WITHDRAW_HOOK );
		new DB_Table();

		$this->assertFalse( wp_next_scheduled( DB_Table::WITHDRAW_HOOK ) );
	}

	/**
	 * Qdrant: the site's points of the source are deleted.
	 */
	public function test_qdrant_withdraw_deletes_the_points() {
		$this->server = new Hyve_Fake_Qdrant( [ 'post_id', 'website_url', '_hyve_ingestion_generation', '_hyve_ingestion_pending' ] );
		$qdrant       = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$this->server->attach( $qdrant );
		$this->set_qdrant( $qdrant );
		update_option( 'hyve_qdrant_status', 'active' );
		update_option( Qdrant_API::SCHEMA, PHP_INT_MAX );
		update_option( Qdrant_API::SITE, Qdrant_API::site_key() );

		$post_id = $this->indexed_post();
		$kept    = $this->indexed_post( 'Kept text.' );
		foreach ( [ $post_id, $kept ] as $id ) {
			$this->server->put(
				wp_generate_uuid4(),
				[
					'post_id'      => (string) $id,
					'post_content' => 'Text',
					'website_url'  => get_site_url(),
				]
			);
		}

		$this->move( $post_id, 'draft' );

		$this->assert_withdrawn( $post_id );
		$this->assertSame( [ (string) $kept ], array_values( array_unique( array_column( $this->server->payloads(), 'post_id' ) ) ) );
	}

	/**
	 * Qdrant: a failed point delete does not break saving the post.
	 */
	public function test_qdrant_failure_does_not_break_the_save() {
		$this->server = new Hyve_Fake_Qdrant( [ 'post_id', 'website_url', '_hyve_ingestion_generation', '_hyve_ingestion_pending' ] );
		$qdrant       = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$this->server->attach( $qdrant );
		$this->set_qdrant( $qdrant );
		update_option( 'hyve_qdrant_status', 'active' );
		update_option( Qdrant_API::SCHEMA, PHP_INT_MAX );
		update_option( Qdrant_API::SITE, Qdrant_API::site_key() );
		$this->server->fail = [ 'POST points/delete' => [ 500, '{"status":{"error":"boom"}}' ] ];

		$post_id = $this->indexed_post();

		$this->move( $post_id, 'draft' );

		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assert_withdrawn( $post_id );
	}

	/**
	 * Connect: a withdrawn source is deleted on the platform.
	 */
	public function test_connect_withdraw_deletes_the_hosted_copy() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );

		$this->move( $post_id, 'draft' );

		$this->assertSame( [ [ $post_id ] ], array_column( $this->kb_requests( 'delete' ), 'ids' ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( [], $this->kb_requests( 'upsert' ) );
	}

	/**
	 * Connect: a delete that cannot reach the platform is queued for retry.
	 */
	public function test_connect_withdraw_during_an_outage_is_retried() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->answer = 'down';

		$this->move( $post_id, 'trash' );

		$this->assertSame( [ $post_id ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
	}

	/**
	 * Connect: a queued source is never uploaded once it stops being
	 * published, and a manual Sync drops a stale draft from the platform.
	 */
	public function test_connect_lookups_skip_unpublished_sources() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$queued = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		update_post_meta( $queued, '_hyve_added', 1 );
		$synced = self::factory()->post->create( [ 'post_status' => 'pending' ] );
		update_post_meta( $synced, '_hyve_added', 1 );
		update_post_meta( $synced, '_hyve_connect_synced_hash', 'HASH' );
		$published = self::factory()->post->create();
		update_post_meta( $published, '_hyve_added', 1 );

		$this->assertSame( [ $published ], DB_Table::instance()->connect_pending_posts( -1 ) );
		$this->assertSame( [ $published ], array_column( DB_Table::instance()->connect_local_manifest(), 'id' ) );
	}

	/**
	 * Connect: the bulk queue skips posts that are not published or private.
	 */
	public function test_connect_bulk_queue_skips_drafts() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$published = self::factory()->post->create();

		$this->assertSame( 1, DB_Table::instance()->connect_enqueue_posts( [ $draft, $published ] ) );
		$this->assertSame( '', get_post_meta( $draft, '_hyve_added', true ) );
	}

	/**
	 * Connect: a republished source is uploaded again by the update cron.
	 */
	public function test_connect_republish_uploads_again() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create( [ 'post_content' => 'Hosted text HYVEMARKERC2.' ] );
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->move( $post_id, 'draft' );

		$this->move( $post_id, 'publish' );
		DB_Table::instance()->update_posts();

		$uploads = $this->kb_requests( 'upsert' );
		$this->assertCount( 1, $uploads );
		$this->assertStringContainsString( 'HYVEMARKERC2', $uploads[0]['documents'][0]['content'] );
		$this->assertNotSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
	}

	/**
	 * Connect: a delete queued during an outage that runs after the post is
	 * published again leaves it hosted: the post is uploaded once more.
	 */
	public function test_connect_queued_delete_after_republish_ends_hosted() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create( [ 'post_content' => 'Hosted text HYVEMARKERC3.' ] );
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->answer = 'down';
		$this->move( $post_id, 'draft' );
		$this->answer = 'ok';

		$this->move( $post_id, 'publish' );
		DB_Table::instance()->update_posts();
		DB_Table::instance()->connect_run_deletes();
		DB_Table::instance()->update_posts();

		$actions = array_values(
			array_filter(
				array_map(
					function ( $request ) {
						return is_array( $request['body'] ) ? ( $request['body']['action'] ?? '' ) : '';
					},
					$this->requests
				)
			)
		);
		$this->assertSame( 'upsert', end( $actions ) );
		$this->assertNotSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
	}

	/**
	 * Connect: the delete retry acknowledges only the ids it sent; one
	 * queued while it ran stays queued.
	 */
	public function test_connect_delete_retry_keeps_ids_queued_meanwhile() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		update_option( DB_Table::CONNECT_DELETE_OPTION, [ 101 ] );
		$this->on_delete = function () {
			global $wpdb;
			$this->on_delete = null;
			// Another request's write: this request's option caches still hold [101].
			$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( [ 101, 202 ] ) ], [ 'option_name' => DB_Table::CONNECT_DELETE_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};

		DB_Table::instance()->connect_run_deletes();

		$this->assertSame( [ 202 ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
	}

	/**
	 * Connect: a withdrawal delete that lands after the post was published
	 * and uploaded again makes it upload once more.
	 */
	public function test_connect_late_withdrawal_delete_requeues_a_restored_source() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		$this->on_delete = function () use ( $post_id ) {
			$this->on_delete = null;
			// Published and uploaded again by other requests meanwhile.
			delete_post_meta( $post_id, '_hyve_withdrawn' );
			update_post_meta( $post_id, '_hyve_added', 1 );
			update_post_meta( $post_id, '_hyve_connect_synced_hash', 'NEW' );
		};

		$this->move( $post_id, 'draft' );

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * The sweep gives back a post published after its status check.
	 */
	public function test_sweep_restores_a_post_published_while_it_withdrew() {
		global $wpdb;
		$post_id = $this->indexed_post( 'Raced text.', [ 'post_status' => 'draft' ] );
		$publish = function ( $meta_id, $object_id, $meta_key ) use ( $post_id, $wpdb ) {
			if ( $post_id === (int) $object_id && '_hyve_withdrawn' === $meta_key ) {
				$wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		};
		add_action( 'added_post_meta', $publish, 10, 3 );

		DB_Table::instance()->withdraw_unpublished_sources();
		remove_action( 'added_post_meta', $publish, 10 );

		clean_post_cache( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: an attachment in the knowledge base is still synced and
	 * kept by reconcile; attachments don't follow a status of their own.
	 */
	public function test_connect_lookups_keep_attachments() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'guide.pdf',
				'post_mime_type' => 'application/pdf',
			]
		);
		update_post_meta( $attachment, '_hyve_added', 1 );

		$this->assertContains( $attachment, DB_Table::instance()->connect_pending_posts( -1 ) );
		$this->assertContains( $attachment, array_column( DB_Table::instance()->connect_local_manifest(), 'id' ) );
	}

	/**
	 * A restore stopped once the withdrawal marker is gone has already
	 * flagged the source for re-indexing.
	 */
	public function test_restore_flags_the_source_before_dropping_the_marker() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_withdrawn', 1 );
		$stop = function ( $meta_ids, $object_id, $meta_key ) {
			if ( '_hyve_withdrawn' === $meta_key ) {
				throw new RuntimeException( 'request stopped' );
			}
		};
		add_action( 'deleted_post_meta', $stop, 10, 3 );

		try {
			DB_Table::instance()->restore_source( $post_id );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'request stopped', $e->getMessage() );
		}
		remove_action( 'deleted_post_meta', $stop, 10 );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * A restore whose flag can't be written keeps the withdrawal marker,
	 * so the next status change restores the post.
	 */
	public function test_restore_keeps_the_marker_when_a_flag_is_not_stored() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_withdrawn', 1 );
		$fail = function ( $check, $object_id, $meta_key ) {
			return '_hyve_added' === $meta_key ? false : $check;
		};
		add_filter( 'add_post_metadata', $fail, 10, 3 );

		DB_Table::instance()->restore_source( $post_id );
		remove_filter( 'add_post_metadata', $fail, 10 );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * A withdrawal that lands while a restore runs keeps the post withdrawn.
	 */
	public function test_withdrawal_during_a_restore_keeps_the_post_withdrawn() {
		global $wpdb;
		$post_id = $this->indexed_post( 'Raced text.' );
		$this->move( $post_id, 'draft' );
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$unpublish = function ( $check, $object_id, $meta_key ) use ( $post_id, $wpdb, &$unpublish ) {
			if ( $post_id === (int) $object_id && '_hyve_withdrawn' === $meta_key ) {
				remove_filter( 'delete_post_metadata', $unpublish, 10 );
				// Another request unpublishes and withdraws the post.
				$wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				DB_Table::instance()->withdraw_sources( [ $post_id ] );
			}
			return $check;
		};
		add_filter( 'delete_post_metadata', $unpublish, 10, 3 );

		DB_Table::instance()->restore_source( $post_id );
		remove_filter( 'delete_post_metadata', $unpublish, 10 );

		wp_cache_delete( $post_id, 'post_meta' );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_added', true ) );
	}

	/**
	 * A withdrawal stopped after it removed the indexed flag leaves the
	 * post withdrawn, so republishing restores it.
	 */
	public function test_withdrawal_stopped_midway_leaves_the_post_restorable() {
		$post_id = $this->indexed_post( 'Stopped text.' );
		$stop    = function ( $meta_ids, $object_id, $meta_key ) {
			if ( '_hyve_added' === $meta_key ) {
				throw new RuntimeException( 'request stopped' );
			}
		};
		add_action( 'deleted_post_meta', $stop, 10, 3 );

		try {
			DB_Table::instance()->withdraw_sources( [ $post_id ] );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'request stopped', $e->getMessage() );
		}
		remove_action( 'deleted_post_meta', $stop, 10 );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * Connect: a late delete that lands during the update cron's upload of
	 * the republished post keeps the post flagged for another upload.
	 */
	public function test_connect_requeue_during_an_update_upload_survives_it() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create( [ 'post_content' => 'Republished text.' ] );
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		update_post_meta( $post_id, '_hyve_needs_update', 1 );
		$this->on_upsert = function () use ( $post_id ) {
			$this->on_upsert = null;
			// The withdrawal's delete lands after this upload and requeues the post.
			delete_post_meta( $post_id, '_hyve_connect_synced_hash' );
			update_post_meta( $post_id, '_hyve_needs_update', 1 );
		};

		DB_Table::instance()->update_posts();

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: the delete retry skips a source that came back since it was
	 * queued, so its new hosted copy stays.
	 */
	public function test_connect_delete_retry_skips_a_source_that_came_back() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$back = self::factory()->post->create();
		update_post_meta( $back, '_hyve_added', 1 );
		update_post_meta( $back, '_hyve_connect_synced_hash', 'NEW' );
		update_option( DB_Table::CONNECT_DELETE_OPTION, [ $back, 404 ] );

		DB_Table::instance()->connect_run_deletes();

		$deletes = $this->kb_requests( 'delete' );
		$this->assertCount( 1, $deletes );
		$this->assertSame( [ 404 ], array_map( 'intval', $deletes[0]['ids'] ) );
		$this->assertSame( 'NEW', get_post_meta( $back, '_hyve_connect_synced_hash', true ) );
		$this->assertFalse( get_option( DB_Table::CONNECT_DELETE_OPTION ) );
	}

	/**
	 * Connect: the delete retry keeps its ids queued when a restored
	 * source's re-index flag can't be written.
	 */
	public function test_connect_delete_retry_keeps_ids_when_the_requeue_fails() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		// Restored while the delete is in flight.
		$this->on_delete = function () use ( $post_id ) {
			$this->on_delete = null;
			update_post_meta( $post_id, '_hyve_added', 1 );
		};
		update_option( DB_Table::CONNECT_DELETE_OPTION, [ $post_id ] );
		$fail = function ( $check, $object_id, $meta_key ) {
			return '_hyve_needs_update' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $fail, 10, 3 );
		add_filter( 'add_post_metadata', $fail, 10, 3 );

		DB_Table::instance()->connect_run_deletes();
		remove_filter( 'update_post_metadata', $fail, 10 );
		remove_filter( 'add_post_metadata', $fail, 10 );

		$this->assertSame( [ $post_id ], get_option( DB_Table::CONNECT_DELETE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( DB_Table::CONNECT_DELETE_HOOK ) );
	}

	/**
	 * Connect: a delete already in flight when the post was restored makes
	 * the restored source upload again.
	 */
	public function test_connect_late_delete_of_a_restored_source_uploads_it_again() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		// Restored while the delete is in flight.
		$this->on_delete = function () use ( $post_id ) {
			$this->on_delete = null;
			update_post_meta( $post_id, '_hyve_added', 1 );
		};
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		update_option( DB_Table::CONNECT_DELETE_OPTION, [ $post_id ] );

		DB_Table::instance()->connect_run_deletes();

		$this->assertCount( 1, $this->kb_requests( 'delete' ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: a delete retry stopped right after its acknowledgement has
	 * already flagged the restored source for upload.
	 */
	public function test_connect_delete_retry_flags_a_restored_source_before_acknowledging() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		// Restored while the delete is in flight.
		$this->on_delete = function () use ( $post_id ) {
			$this->on_delete = null;
			update_post_meta( $post_id, '_hyve_added', 1 );
		};
		update_post_meta( $post_id, '_hyve_connect_synced_hash', 'HASH' );
		update_option( DB_Table::CONNECT_DELETE_OPTION, [ $post_id ] );
		$stop = function () {
			throw new RuntimeException( 'request stopped' );
		};
		add_action( 'delete_option_' . DB_Table::CONNECT_DELETE_OPTION, $stop );

		try {
			DB_Table::instance()->connect_run_deletes();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'request stopped', $e->getMessage() );
		}
		remove_action( 'delete_option_' . DB_Table::CONNECT_DELETE_OPTION, $stop );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: a source withdrawn while its batch upload is in flight has
	 * the late copy deleted instead of being marked synced.
	 */
	public function test_connect_batch_upload_finishing_after_withdrawal_is_deleted() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create( [ 'post_content' => 'Batch text.' ] );
		update_post_meta( $post_id, '_hyve_added', 1 );
		$this->on_upsert = function () use ( $post_id ) {
			$this->on_upsert = null;
			$this->move( $post_id, 'draft' );
		};

		DB_Table::instance()->connect_run_sync();

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		// The withdrawal's delete, then one for the copy stored after it.
		$this->assertSame( [ [ $post_id ], [ $post_id ] ], $this->deletes_after_upload() );
	}

	/**
	 * Connect: a source withdrawn while its single upload is in flight is
	 * not marked indexed again, and the late copy is deleted.
	 */
	public function test_connect_single_upload_finishing_after_withdrawal_is_deleted() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id         = self::factory()->post->create( [ 'post_content' => 'Single text.' ] );
		$this->on_upsert = function () use ( $post_id ) {
			$this->on_upsert = null;
			update_post_meta( $post_id, '_hyve_added', 1 );
			$this->move( $post_id, 'draft' );
		};

		$result = DB_Table::instance()->ingest_document(
			[
				'title'   => 'Single',
				'content' => 'Single text.',
			],
			[ 'post_id' => $post_id ]
		);

		$this->assertWPError( $result );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		// The withdrawal's delete, then one for the copy stored after it.
		$this->assertSame( [ [ $post_id ], [ $post_id ] ], $this->deletes_after_upload() );
	}

	/**
	 * The sweep leaves a post that was published again after it was picked.
	 */
	public function test_sweep_skips_a_post_published_meanwhile() {
		global $wpdb;
		$post_id = $this->indexed_post( 'Raced text.', [ 'post_status' => 'draft' ] );
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $post_id );
		$picked = function ( $posts, $query ) use ( $post_id ) {
			return DB_Table::WITHDRAW_BATCH === (int) $query->get( 'posts_per_page' ) ? [ $post_id ] : $posts;
		};
		add_filter( 'posts_pre_query', $picked, 10, 2 );

		DB_Table::instance()->withdraw_unpublished_sources();
		remove_filter( 'posts_pre_query', $picked, 10 );

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * A source of a post type without public pages is withdrawn too.
	 */
	public function test_non_viewable_post_type_is_withdrawn() {
		register_post_type( 'hyve_test_internal', [ 'public' => false ] );
		$post_id = $this->indexed_post( 'Internal text.', [ 'post_type' => 'hyve_test_internal' ] );

		$this->move( $post_id, 'draft' );

		$this->assert_withdrawn( $post_id );
		unregister_post_type( 'hyve_test_internal' );
	}

	/**
	 * A restored source of a type hidden from search is indexed again.
	 */
	public function test_restored_source_hidden_from_search_is_indexed_again() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		register_post_type(
			'hyve_test_hidden',
			[
				'public'              => true,
				'exclude_from_search' => true,
			]
		);
		$post_id = $this->indexed_post( 'Hidden text.', [ 'post_type' => 'hyve_test_hidden' ] );
		$this->move( $post_id, 'draft' );
		$this->move( $post_id, 'publish' );

		DB_Table::instance()->update_posts();

		$this->assertSame( 1, $this->rows( $post_id ) );
		unregister_post_type( 'hyve_test_hidden' );
	}

	/**
	 * Attachments don't follow a status of their own: one attached to a
	 * draft can still be added and queued for Hyve Connect.
	 */
	public function test_attachments_can_be_added_and_queued() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		$parent     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'guide.pdf',
				'post_mime_type' => 'application/pdf',
				'post_parent'    => $parent,
				'post_content'   => 'The guide covers HYVEGUIDE12.',
			]
		);

		$this->assertTrue( DB_Table::instance()->add_post( $attachment, 'add' ) );

		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$queued = self::factory()->attachment->create_object(
			[
				'file'           => 'map.pdf',
				'post_mime_type' => 'application/pdf',
				'post_parent'    => $parent,
				'post_content'   => 'The map shows HYVEMAP7.',
			]
		);
		$this->assertSame( 1, DB_Table::instance()->connect_enqueue_posts( [ $queued ] ) );
	}

	/**
	 * Embeddings a chat request cached after a withdrawal (it selected them
	 * just before) never put the withdrawn text in the prompt.
	 */
	public function test_withdrawn_rows_cached_by_a_running_chat_are_not_served() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		global $wpdb;
		$withdrawn = $this->indexed_post( 'The launch code is HYVEMARKERA7731.' );
		// Two weaker matches, so the knowledge base exceeds the budget below.
		foreach ( [ 'Our opening hours are HYVEKEPTB4410.', 'Parking is free on HYVEKEPTC22.' ] as $text ) {
			$kept = $this->indexed_post( $text );
			$wpdb->update( $wpdb->prefix . 'hyve', [ 'embeddings' => wp_json_encode( [ 0.6, 0.8, 0.0 ] ) ], [ 'post_id' => $kept ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		// A chat request selected the rows and read their text before the withdrawal...
		$table = DB_Table::instance();
		$rows  = $table->get_embeddings( 0, 50 );
		foreach ( $rows as $row ) {
			$table->get_post_data( (int) $row->id );
		}

		$this->move( $withdrawn, 'draft' );

		// ...and wrote its page to the cache after it.
		$set_cache = new ReflectionMethod( DB_Table::class, 'set_cache' );
		$set_cache->setAccessible( true );
		$set_cache->invoke( $table, 'hyve_embeddings_0_50', $rows );

		// Below the whole knowledge base, so chat searches the cached vectors.
		$budget = function () {
			return 20;
		};
		add_filter( 'hyve_chat_context_token_limit', $budget );
		// The response carries the assembled context for an administrator only.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'message', 'What is the launch code?' );
		$request->set_param( 'thread_id', 'conv_local' );
		$response = API::instance()->send_chat( $request )->get_data();
		remove_filter( 'hyve_chat_context_token_limit', $budget );

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertStringNotContainsString( 'HYVEMARKERA7731', $response['content'] );
	}

	/**
	 * A failed schedule leaves the one-time sweep due, so a later load
	 * schedules it again.
	 */
	public function test_sweep_marker_waits_for_a_scheduled_sweep() {
		delete_option( DB_Table::WITHDRAW_SWEPT_OPTION );
		wp_clear_scheduled_hook( DB_Table::WITHDRAW_HOOK );
		$fail = function ( $pre, $event ) {
			return DB_Table::WITHDRAW_HOOK === $event->hook ? false : $pre;
		};
		add_filter( 'pre_schedule_event', $fail, 10, 2 );

		new DB_Table();
		remove_filter( 'pre_schedule_event', $fail, 10 );

		$this->assertFalse( get_option( DB_Table::WITHDRAW_SWEPT_OPTION ) );

		new DB_Table();

		$this->assertNotFalse( wp_next_scheduled( DB_Table::WITHDRAW_HOOK ) );
		$this->assertNotFalse( get_option( DB_Table::WITHDRAW_SWEPT_OPTION ) );
	}

	/**
	 * A chunk withdrawn while chat reads it never puts cached text in the prompt.
	 */
	public function test_text_of_a_chunk_withdrawn_mid_read_is_not_served() {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		global $wpdb;
		$withdrawn = $this->indexed_post( 'The launch code is HYVEMARKERA7731.' );
		foreach ( [ 'Our opening hours are HYVEKEPTB4410.', 'Parking is free on HYVEKEPTC22.' ] as $text ) {
			$kept = $this->indexed_post( $text );
			$wpdb->update( $wpdb->prefix . 'hyve', [ 'embeddings' => wp_json_encode( [ 0.6, 0.8, 0.0 ] ) ], [ 'post_id' => $kept ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$row = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE post_id = %d', $wpdb->prefix . 'hyve', $withdrawn ) );
		DB_Table::instance()->get_post_data( $row );

		// The withdrawal lands as chat reads the chunk's text, cached or live.
		$done     = false;
		$withdraw = function ( $value ) use ( $withdrawn, &$done ) {
			if ( ! $done ) {
				$done = true;
				DB_Table::instance()->withdraw_sources( [ $withdrawn ] );
			}
			return $value;
		};
		$live     = function ( $query ) use ( $withdraw ) {
			if ( false !== strpos( $query, 'SELECT post_id, post_title, post_content' ) ) {
				$withdraw( null );
			}
			return $query;
		};
		add_filter( 'transient_' . DB_Table::CACHE_PREFIX . 'hyve_post_data_' . $row, $withdraw );
		add_filter( 'query', $live );
		$budget = function () {
			return 20;
		};
		add_filter( 'hyve_chat_context_token_limit', $budget );
		// The response carries the assembled context for an administrator only.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'message', 'What is the launch code?' );
		$request->set_param( 'thread_id', 'conv_local' );
		$response = API::instance()->send_chat( $request )->get_data();
		remove_filter( 'hyve_chat_context_token_limit', $budget );
		remove_filter( 'transient_' . DB_Table::CACHE_PREFIX . 'hyve_post_data_' . $row, $withdraw );
		remove_filter( 'query', $live );

		$this->assertTrue( $done );

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertStringNotContainsString( 'HYVEMARKERA7731', $response['content'] );
	}

	/**
	 * A status change handled after a later one (two requests out of order)
	 * follows the stored status, not the event's.
	 */
	public function test_a_late_status_event_follows_the_stored_status() {
		$post_id = $this->indexed_post();
		$post    = get_post( $post_id );

		// The draft request's hook runs after the post was published again.
		do_action( 'transition_post_status', 'draft', 'publish', $post );

		$this->assertSame( 1, $this->rows( $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * A post published again while its draft hook was withdrawing it (the
	 * publish hook found nothing to restore yet) ends indexed.
	 */
	public function test_post_published_while_its_draft_hook_withdraws_is_restored() {
		global $wpdb;
		$post_id = $this->indexed_post( 'Raced text.', [ 'post_status' => 'draft' ] );
		$publish = function ( $meta_id, $object_id, $meta_key ) use ( $post_id, $wpdb ) {
			if ( $post_id === (int) $object_id && '_hyve_withdrawn' === $meta_key ) {
				$wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		};
		add_action( 'added_post_meta', $publish, 10, 3 );

		do_action( 'transition_post_status', 'draft', 'publish', get_post( $post_id ) );
		remove_action( 'added_post_meta', $publish, 10 );

		clean_post_cache( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * A post published again while it is being withdrawn ends flagged for
	 * re-indexing, whichever withdrawal step the publish hook lands between.
	 */
	public function test_post_published_mid_withdrawal_ends_flagged() {
		global $wpdb;
		$post_id = $this->indexed_post( 'Raced text.', [ 'post_status' => 'draft' ] );
		update_post_meta( $post_id, '_hyve_needs_update', 1 );
		$publish = function ( $meta_id, $object_id, $meta_key ) use ( $post_id, $wpdb ) {
			if ( $post_id === (int) $object_id && '_hyve_withdrawn' === $meta_key ) {
				// Another request publishes it, and its hook runs now.
				$wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $post_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( $post_id );
				do_action( 'transition_post_status', 'publish', 'draft', get_post( $post_id ) );
			}
		};
		add_action( 'added_post_meta', $publish, 10, 3 );

		DB_Table::instance()->withdraw_sources( [ $post_id ] );
		remove_action( 'added_post_meta', $publish, 10 );

		clean_post_cache( $post_id );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_withdrawn', true ) );
	}

	/**
	 * Connect: a late-copy cleanup delete that lands after the post came
	 * back (and its new copy was uploaded) makes it upload again.
	 */
	public function test_connect_late_copy_cleanup_after_restore_requeues_the_source() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create( [ 'post_content' => 'Batch text.' ] );
		update_post_meta( $post_id, '_hyve_added', 1 );
		$this->on_upsert = function () use ( $post_id ) {
			$this->on_upsert = null;
			$this->move( $post_id, 'draft' );
			// The withdrawal's delete has run; the next delete is the cleanup.
			$this->on_delete = function () use ( $post_id ) {
				$this->on_delete = null;
				// Published and uploaded again by other requests meanwhile.
				delete_post_meta( $post_id, '_hyve_withdrawn' );
				update_post_meta( $post_id, '_hyve_added', 1 );
				update_post_meta( $post_id, '_hyve_connect_synced_hash', 'NEW' );
			};
		};

		DB_Table::instance()->connect_run_sync();

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: the same for the single-source upload's cleanup delete.
	 */
	public function test_connect_single_late_copy_cleanup_after_restore_requeues_the_source() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id         = self::factory()->post->create( [ 'post_content' => 'Single text.' ] );
		$this->on_upsert = function () use ( $post_id ) {
			$this->on_upsert = null;
			update_post_meta( $post_id, '_hyve_added', 1 );
			$this->move( $post_id, 'draft' );
			$this->on_delete = function () use ( $post_id ) {
				$this->on_delete = null;
				delete_post_meta( $post_id, '_hyve_withdrawn' );
				update_post_meta( $post_id, '_hyve_added', 1 );
				update_post_meta( $post_id, '_hyve_connect_synced_hash', 'NEW' );
			};
		};

		DB_Table::instance()->ingest_document(
			[
				'title'   => 'Single',
				'content' => 'Single text.',
			],
			[ 'post_id' => $post_id ]
		);

		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * Connect: a manual Sync's wipe of the hosted copy (nothing local was
	 * indexed when it read) uploads again a source restored before it landed.
	 */
	public function test_connect_sync_wipe_requeues_a_source_restored_meanwhile() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id         = self::factory()->post->create();
		$this->on_delete = function () use ( $post_id ) {
			$this->on_delete = null;
			// Published and uploaded by other requests while the Sync ran.
			update_post_meta( $post_id, '_hyve_added', 1 );
			update_post_meta( $post_id, '_hyve_connect_synced_hash', 'NEW' );
		};

		DB_Table::instance()->connect_reconcile();

		$this->assertCount( 1, $this->kb_requests( 'delete' ) );
		$this->assertSame( '', get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * A trashed attachment leaves the knowledge base, and comes back when
	 * it is restored from the trash.
	 */
	public function test_trashed_attachment_is_withdrawn_and_restored() {
		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'guide.pdf',
				'post_mime_type' => 'application/pdf',
				'post_content'   => 'The guide covers HYVEGUIDE12.',
			]
		);
		DB_Table::instance()->insert(
			[
				'post_id'      => $attachment,
				'post_title'   => 'Guide',
				'post_content' => 'The guide covers HYVEGUIDE12.',
				'embeddings'   => wp_json_encode( [ 1.0, 0.0, 0.0 ] ),
				'token_count'  => 6,
				'post_status'  => 'processed',
				'storage'      => 'WordPress',
			]
		);
		update_post_meta( $attachment, '_hyve_added', 1 );

		wp_trash_post( $attachment );

		$this->assertSame( 'trash', get_post_status( $attachment ) );
		$this->assert_withdrawn( $attachment );

		wp_untrash_post( $attachment );

		clean_post_cache( $attachment );
		$this->assertSame( '1', get_post_meta( $attachment, '_hyve_added', true ) );
		$this->assertSame( '1', get_post_meta( $attachment, '_hyve_needs_update', true ) );

		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->set_openai( null );
		DB_Table::instance()->update_posts();

		$this->assertSame( 1, $this->rows( $attachment ) );
		$this->assertSame( '', get_post_meta( $attachment, '_hyve_needs_update', true ) );
	}

	/**
	 * Qdrant: a point delete that lands after the post came back (and was
	 * re-indexed) leaves it flagged, so its points are uploaded again.
	 */
	public function test_qdrant_late_point_delete_requeues_a_restored_post() {
		$this->server = new Hyve_Fake_Qdrant( [ 'post_id', 'website_url', '_hyve_ingestion_generation', '_hyve_ingestion_pending' ] );
		$qdrant       = new Qdrant_API( 'test-key', 'https://qdrant.test' );
		$this->server->attach( $qdrant );
		$this->set_qdrant( $qdrant );
		update_option( 'hyve_qdrant_status', 'active' );
		update_option( Qdrant_API::SCHEMA, PHP_INT_MAX );
		update_option( Qdrant_API::SITE, Qdrant_API::site_key() );
		$post_id              = $this->indexed_post();
		$this->server->before = function ( $method, $path ) use ( $post_id ) {
			if ( 'POST' === $method && str_ends_with( $path, '/points/delete' ) ) {
				$this->server->before = null;
				// Published and re-indexed by other requests meanwhile.
				delete_post_meta( $post_id, '_hyve_withdrawn' );
				update_post_meta( $post_id, '_hyve_added', 1 );
				delete_post_meta( $post_id, '_hyve_needs_update' );
			}
		};

		DB_Table::instance()->withdraw_sources( [ $post_id ] );

		$this->assertSame( '1', get_post_meta( $post_id, '_hyve_needs_update', true ) );
	}

	/**
	 * A permanently deleted attachment leaves the knowledge base.
	 */
	public function test_permanently_deleted_attachment_is_removed() {
		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'guide.pdf',
				'post_mime_type' => 'application/pdf',
			]
		);
		DB_Table::instance()->insert(
			[
				'post_id'      => $attachment,
				'post_title'   => 'Guide',
				'post_content' => 'The guide covers HYVEGUIDE12.',
				'embeddings'   => wp_json_encode( [ 1.0, 0.0, 0.0 ] ),
				'token_count'  => 6,
				'post_status'  => 'processed',
				'storage'      => 'WordPress',
			]
		);
		update_post_meta( $attachment, '_hyve_added', 1 );

		wp_delete_attachment( $attachment, true );

		$this->assertSame( 0, $this->rows( $attachment ) );
	}

	/**
	 * Connect: a manual Sync whose reconcile deletes orphans uploads again a
	 * source added after it read the local manifest (the platform saw it as
	 * an orphan).
	 */
	public function test_connect_sync_reconcile_requeues_a_source_added_meanwhile() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$kept = self::factory()->post->create();
		update_post_meta( $kept, '_hyve_added', 1 );
		update_post_meta( $kept, '_hyve_connect_synced_hash', 'HASH' );
		$late  = self::factory()->post->create();
		$calls = 0;
		$fake  = function ( $pre, $args ) use ( $late, &$calls ) {
			$body = json_decode( (string) $args['body'], true );
			if ( 'reconcile' !== ( $body['action'] ?? '' ) ) {
				return $pre;
			}
			$data = [];
			if ( isset( $body['bucket_hashes'] ) ) {
				$data = [ 'differing_buckets' => [ Hyve_Connect::kb_bucket_of( $late ) ] ];
			} elseif ( isset( $body['buckets'] ) ) {
				++$calls;
				// Republished and uploaded by other requests; the platform
				// deletes it as an orphan of this bucket.
				update_post_meta( $late, '_hyve_added', 1 );
				update_post_meta( $late, '_hyve_connect_synced_hash', 'NEW' );
				$data = [
					'stale'   => [],
					'missing' => [],
				];
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => "event: job_complete\ndata: " . wp_json_encode( $data ) . "\n\n",
			];
		};
		// After the class's own fake, so this answer wins.
		add_filter( 'pre_http_request', $fake, 20, 2 );

		DB_Table::instance()->connect_reconcile();
		remove_filter( 'pre_http_request', $fake, 20 );

		$this->assertSame( 1, $calls );
		$this->assertSame( '', get_post_meta( $late, '_hyve_connect_synced_hash', true ) );
		$this->assertSame( '1', get_post_meta( $late, '_hyve_needs_update', true ) );
		$this->assertSame( 'HASH', get_post_meta( $kept, '_hyve_connect_synced_hash', true ) );
	}
}

<?php
/**
 * Tests for importing the hosted knowledge base back on disconnect.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Encryption;
use ThemeIsle\HyveLite\Hyve_Connect;

/**
 * Class ConnectImportTest.
 */
class ConnectImportTest extends WP_UnitTestCase {

	/**
	 * Ensure the KB table exists.
	 */
	protected function setUp(): void {
		parent::setUp();
		new DB_Table();
	}

	/**
	 * Reset filters and options between tests.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( 'hyve_settings' );
		parent::tearDown();
	}

	/**
	 * Return a canned SSE job_complete body for every HTTP call.
	 *
	 * @param array<string, mixed> $data Terminal payload.
	 *
	 * @return void
	 */
	private function intercept( array $data ) {
		$body = 'event: job_complete' . "\n" . 'data: ' . wp_json_encode( $data ) . "\n\n";

		add_filter(
			'pre_http_request',
			function () use ( $body ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => $body,
				];
			},
			10,
			3
		);
	}

	/**
	 * Import rebuilds one row set per surviving post: a stale row from an earlier
	 * attempt is cleared (no duplication) and a source whose post is gone is
	 * skipped rather than imported as an unreachable ghost chunk.
	 */
	public function test_import_skips_ghosts_and_does_not_duplicate() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$post = self::factory()->post->create();
		update_post_meta( $post, '_hyve_added', 1 );

		// A leftover row from a previous, failed import attempt.
		DB_Table::instance()->insert(
			[
				'post_id'     => (string) $post,
				'post_status' => 'processed',
				'storage'     => 'WordPress',
			]
		);

		$this->intercept(
			[
				'model'       => 'openai/text-embedding-3-small',
				'dims'        => 1536,
				'items'       => [
					[
						'id'          => $post,
						'chunk_index' => 0,
						'content'     => 'First chunk.',
						'embedding'   => [ 0.1, 0.2 ],
						'token_count' => 3,
					],
					[
						'id'          => $post,
						'chunk_index' => 1,
						'content'     => 'Second chunk.',
						'embedding'   => [ 0.3, 0.4 ],
						'token_count' => 2,
					],
					[
						'id'          => 987654,
						'chunk_index' => 0,
						'content'     => 'Ghost.',
						'embedding'   => [ 0.9 ],
						'token_count' => 1,
					],
				],
				'next_cursor' => null,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );

		API::instance()->connect_disconnect( $request );

		// Exactly the two real chunks: the stale row was cleared, the ghost skipped.
		$this->assertSame( 2, (int) DB_Table::instance()->get_count() );
	}

	/**
	 * Disconnecting with "clear" while a sync is still in flight must not leave
	 * not-yet-synced posts' local chunk rows behind: clear wipes the local index.
	 */
	public function test_clear_disconnect_deletes_leftover_local_chunks() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		// A regular post that was indexed locally but not yet synced up: it still
		// carries its local chunk rows (the sync had not reached it).
		$post = self::factory()->post->create();
		update_post_meta( $post, '_hyve_added', 1 );
		DB_Table::instance()->insert(
			[
				'post_id'     => (string) $post,
				'post_status' => 'processed',
				'storage'     => 'WordPress',
			]
		);
		$this->assertSame( 1, (int) DB_Table::instance()->get_count() );

		// kb_delete_all on the platform succeeds.
		$this->intercept(
			[
				'deleted' => [],
				'all'     => true,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'clear' );

		API::instance()->connect_disconnect( $request );

		// The leftover local chunk row is gone and the site is self-hosted again.
		$this->assertSame( 0, (int) DB_Table::instance()->get_count() );
		$this->assertSame( Hyve_Connect::MODE_SELF, \ThemeIsle\HyveLite\Main::get_settings()['ai_mode'] );
	}

	/**
	 * Disconnect must escape to self-hosted when the server is unreachable.
	 */
	public function test_clear_disconnect_escapes_when_server_unreachable() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		// Every hosted call fails at the transport layer.
		add_filter(
			'pre_http_request',
			function () {
				return new \WP_Error( 'http_request_failed', 'Could not resolve host.' );
			}
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'clear' );

		API::instance()->connect_disconnect( $request );

		// The user must not be stuck in Connect mode.
		$this->assertSame( Hyve_Connect::MODE_SELF, \ThemeIsle\HyveLite\Main::get_settings()['ai_mode'] );
	}

	/**
	 * Disconnect leaves stored credentials encrypted.
	 */
	public function test_disconnect_keeps_credentials_encrypted() {
		$api_key    = Encryption::encrypt( 'sk-openai' );
		$qdrant_key = Encryption::encrypt( 'qdrant-secret' );

		update_option(
			'hyve_settings',
			[
				'ai_mode'        => Hyve_Connect::MODE_CONNECT,
				'api_key'        => $api_key,
				'qdrant_api_key' => $qdrant_key,
			]
		);

		$this->intercept(
			[
				'deleted' => [],
				'all'     => true,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'clear' );

		API::instance()->connect_disconnect( $request );

		$stored = get_option( 'hyve_settings' );

		$this->assertSame( Hyve_Connect::MODE_SELF, $stored['ai_mode'] );
		$this->assertSame( $api_key, $stored['api_key'] );
		$this->assertSame( $qdrant_key, $stored['qdrant_api_key'] );
	}

	/**
	 * Disconnect keeps a credential it cannot decrypt (changed salts) instead of blanking it.
	 */
	public function test_disconnect_keeps_unreadable_credentials() {
		$unreadable = Encryption::PREFIX . base64_encode( str_repeat( 'x', 29 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_CONNECT,
				'api_key' => $unreadable,
			]
		);

		$this->intercept(
			[
				'deleted' => [],
				'all'     => true,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'clear' );

		API::instance()->connect_disconnect( $request );

		$this->assertSame( $unreadable, get_option( 'hyve_settings' )['api_key'] );
	}

	/**
	 * Import-mode disconnect needs the platform: when it is unreachable the
	 * site stays connected and the hosted copy is kept. Clear still leaves.
	 */
	public function test_import_disconnect_is_refused_when_unreachable() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$delete_called = false;

		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$delete_called ) {
				$payload = json_decode( isset( $args['body'] ) ? (string) $args['body'] : '', true );

				if ( is_array( $payload ) && 'delete' === ( $payload['action'] ?? '' ) ) {
					$delete_called = true;
				}

				return new \WP_Error( 'http_request_failed', 'Could not resolve host.' );
			},
			10,
			3
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );

		$response = API::instance()->connect_disconnect( $request )->get_data();

		// Still connected...
		$this->assertSame( Hyve_Connect::MODE_CONNECT, \ThemeIsle\HyveLite\Main::get_settings()['ai_mode'] );
		// ...with an error saying why...
		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'error', $response );
		// ...and the hosted copy it could not import is untouched.
		$this->assertFalse( $delete_called );
	}

	/**
	 * A mismatched embedding model aborts the import (its vectors are unusable
	 * locally) and leaves the site in Connect mode rather than half-migrated.
	 */
	public function test_import_rejects_a_mismatched_model() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$post = self::factory()->post->create();
		update_post_meta( $post, '_hyve_added', 1 );

		$this->intercept(
			[
				'model'       => 'cohere/embed-english-v3',
				'dims'        => 1024,
				'items'       => [
					[
						'id'          => $post,
						'chunk_index' => 0,
						'content'     => 'Nope.',
						'embedding'   => [ 0.1 ],
						'token_count' => 1,
					],
				],
				'next_cursor' => null,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );

		$response = API::instance()->connect_disconnect( $request )->get_data();

		$this->assertArrayHasKey( 'error', (array) $response );
		// Nothing imported and still connected: the user can retry or clear.
		$this->assertSame( 0, (int) DB_Table::instance()->get_count() );
		$this->assertSame( Hyve_Connect::MODE_CONNECT, ThemeIsle\HyveLite\Main::get_settings()['ai_mode'] );
	}

	/**
	 * Cancelling a migration (disconnect-import before the sync finishes) must
	 * not drop sources it never reached. A not-yet-synced source that still has
	 * local chunks is kept; a truly empty one (rejected/failed, no chunks) is
	 * forgotten and, if plugin-owned, deleted.
	 */
	public function test_import_keeps_unsynced_sources_with_local_chunks() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		// Not-yet-pushed source: marked, local chunks intact, no synced hash.
		$pending = self::factory()->post->create();
		update_post_meta( $pending, '_hyve_added', 1 );
		DB_Table::instance()->insert(
			[
				'post_id'     => (string) $pending,
				'post_status' => 'processed',
				'storage'     => 'WordPress',
			]
		);

		// Plugin-owned source that never had content to export (no chunks).
		$empty = self::factory()->post->create( [ 'post_type' => 'hyve_docs' ] );
		update_post_meta( $empty, '_hyve_added', 1 );

		// Platform is empty (the sync had barely started), delete-all succeeds.
		$this->intercept(
			[
				'items'       => [],
				'next_cursor' => null,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );

		API::instance()->connect_disconnect( $request );

		// The pending source survives with its marker and its chunk row.
		$this->assertSame( '1', get_post_meta( $pending, '_hyve_added', true ) );
		$this->assertSame( 1, (int) DB_Table::instance()->get_count() );

		// The empty plugin-owned source is forgotten (post deleted).
		$this->assertNull( get_post( $empty ) );
	}

	/**
	 * Import leaves out a source that is no longer published: its hosted
	 * copy may outlive the withdrawal while a delete waits for a retry.
	 */
	public function test_import_skips_unpublished_sources() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$published = self::factory()->post->create();
		update_post_meta( $published, '_hyve_added', 1 );
		$withdrawn = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		update_post_meta( $withdrawn, '_hyve_withdrawn', 1 );

		$item = function ( $id ) {
			return [
				'id'          => $id,
				'chunk_index' => 0,
				'content'     => 'Chunk of ' . $id,
				'embedding'   => [ 0.1 ],
				'token_count' => 1,
			];
		};
		$this->intercept(
			[
				'model'       => 'text-embedding-3-small',
				'items'       => [ $item( $published ), $item( $withdrawn ) ],
				'next_cursor' => null,
			]
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );
		API::instance()->connect_disconnect( $request );

		$this->assertSame( 1, (int) DB_Table::instance()->get_count() );
		$this->assertSame( 0, (int) ( DB_Table::instance()->get_counts_by_post_ids( [ $withdrawn ] )[ $withdrawn ] ?? 0 ) );
	}

	/**
	 * A source unpublished while Import is reading later pages leaves no rows.
	 */
	public function test_import_drops_a_source_unpublished_meanwhile() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_hyve_added', 1 );
		$chunk = function ( $index ) use ( $post_id ) {
			return [
				'id'          => $post_id,
				'chunk_index' => $index,
				'content'     => 'Chunk ' . $index,
				'embedding'   => [ 0.1 ],
				'token_count' => 1,
			];
		};

		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $post_id, $chunk ) {
				$body = json_decode( (string) $args['body'], true );
				$data = [];

				if ( 'export' === ( $body['action'] ?? '' ) && empty( $body['cursor'] ) ) {
					$data = [
						'model'       => 'text-embedding-3-small',
						'items'       => [ $chunk( 0 ) ],
						'next_cursor' => 'page-2',
					];
				} elseif ( 'export' === ( $body['action'] ?? '' ) ) {
					// Withdrawn by another request while this page was on its
					// way: written to the database, so this request's caches
					// still say published.
					global $wpdb;
					// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- simulates another request's writes.
					$wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $post_id ] );
					$wpdb->delete(
						$wpdb->postmeta,
						[
							'post_id'  => $post_id,
							'meta_key' => '_hyve_added',
						]
					);
					$wpdb->insert(
						$wpdb->postmeta,
						[
							'post_id'    => $post_id,
							'meta_key'   => '_hyve_withdrawn',
							'meta_value' => '1',
						]
					);
					// phpcs:enable
					DB_Table::instance()->delete_by_post_id( $post_id );
					$data = [
						'model'       => 'text-embedding-3-small',
						'items'       => [ $chunk( 1 ) ],
						'next_cursor' => null,
					];
				}

				return [
					'response' => [ 'code' => 200 ],
					'body'     => 'event: job_complete' . "\n" . 'data: ' . wp_json_encode( $data ) . "\n\n",
				];
			},
			10,
			2
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );
		API::instance()->connect_disconnect( $request );

		$this->assertSame( 0, (int) ( DB_Table::instance()->get_counts_by_post_ids( [ $post_id ] )[ $post_id ] ?? 0 ) );
	}

	/**
	 * An import that fails on a later page still leaves no rows for a source
	 * that is no longer published.
	 */
	public function test_failed_import_leaves_no_rows_for_unpublished_sources() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		$withdrawn = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		update_post_meta( $withdrawn, '_hyve_withdrawn', 1 );

		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $withdrawn ) {
				$body = json_decode( (string) $args['body'], true );

				if ( ! empty( $body['cursor'] ) ) {
					return new \WP_Error( 'http_request_failed', 'Operation timed out.' );
				}

				$data = [
					'model'       => 'text-embedding-3-small',
					'items'       => [
						[
							'id'          => $withdrawn,
							'chunk_index' => 0,
							'content'     => 'Withdrawn chunk.',
							'embedding'   => [ 0.1 ],
							'token_count' => 1,
						],
					],
					'next_cursor' => 'page-2',
				];

				return [
					'response' => [ 'code' => 200 ],
					'body'     => 'event: job_complete' . "\n" . 'data: ' . wp_json_encode( $data ) . "\n\n",
				];
			},
			10,
			2
		);

		$request = new WP_REST_Request( 'POST', '/hyve/v1/connect/disconnect' );
		$request->set_param( 'mode', 'import' );
		$response = API::instance()->connect_disconnect( $request )->get_data();

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( 0, (int) ( DB_Table::instance()->get_counts_by_post_ids( [ $withdrawn ] )[ $withdrawn ] ?? 0 ) );
	}
}

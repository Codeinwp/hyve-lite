<?php
/**
 * Test_Threads class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Threads.
 *
 * Covers the dashboard stats cache invalidation so the Overview message total
 * does not go stale after a new message is recorded.
 */
class Test_Threads extends WP_UnitTestCase {

	/**
	 * Tear down the test environment.
	 */
	public function tearDown(): void {
		delete_transient( Threads::MESSAGES_COUNT_TRANSIENT );
		delete_transient( Threads::CHART_DATA_TRANSIENT );
		parent::tearDown();
	}

	/**
	 * Creating a thread invalidates a primed messages-count cache.
	 */
	public function test_create_thread_invalidates_count_cache() {
		// Prime the cache with the current (empty) total.
		$this->assertSame( 0, (int) Threads::get_messages_count() );
		$this->assertNotFalse( get_transient( Threads::MESSAGES_COUNT_TRANSIENT ) );

		Threads::create_thread(
			'Hello',
			[
				'thread_id' => 'thread-1',
				'sender'    => 'user',
				'message'   => 'Hello',
			]
		);

		// The stale cache must be gone so the next read recomputes.
		$this->assertFalse( get_transient( Threads::MESSAGES_COUNT_TRANSIENT ) );
		$this->assertSame( 1, (int) Threads::get_messages_count() );
	}

	/**
	 * A first turn longer than the title cap still creates its thread, with a
	 * shortened title that cuts no entity, and keeps the whole message.
	 */
	public function test_long_first_turn_gets_a_short_title() {
		$message = str_repeat( 'a', Threads::TITLE_MAX_CHARS - 1 ) . '&amp;' . str_repeat( 'b', 70000 );

		$post_id = Threads::create_thread(
			$message,
			[
				'thread_id' => 'thread-long',
				'sender'    => 'user',
				'message'   => $message,
			]
		);

		$this->assertGreaterThan( 0, $post_id );

		// The stored title is neutral; the shortened message lives in meta.
		$this->assertSame( Threads::NEUTRAL_TITLE, get_post( $post_id )->post_title );

		$title = get_post_meta( $post_id, '_hyve_thread_title', true );

		$this->assertLessThanOrEqual( Threads::TITLE_MAX_CHARS + 1, mb_strlen( html_entity_decode( $title ) ) );
		$this->assertStringStartsWith( str_repeat( 'a', Threads::TITLE_MAX_CHARS - 1 ), $title );
		$this->assertStringNotContainsString( '&am', str_replace( '&amp;', '', $title ) );
		$this->assertSame( $message, get_post_meta( $post_id, '_hyve_thread_data', true )[0]['message'] );

		$short = Threads::create_thread(
			'Hello',
			[
				'thread_id' => 'thread-short',
				'sender'    => 'user',
				'message'   => 'Hello',
			]
		);

		$this->assertSame( 'Hello', get_post_meta( $short, '_hyve_thread_title', true ) );
	}

	/**
	 * Adding a message to a thread keeps the messages count current.
	 */
	public function test_add_message_updates_count() {
		$post_id = Threads::create_thread(
			'Hello',
			[
				'thread_id' => 'thread-1',
				'sender'    => 'user',
				'message'   => 'Hello',
			]
		);

		// Prime the cache at 1 (the user message).
		$this->assertSame( 1, (int) Threads::get_messages_count() );

		Threads::add_message(
			$post_id,
			[
				'thread_id' => 'thread-1',
				'sender'    => 'bot',
				'message'   => 'Hi there',
			]
		);

		// The bot reply must be reflected immediately, not after the cache TTL.
		$this->assertSame( 2, (int) Threads::get_messages_count() );
	}

	/**
	 * A visitor's first message, holding personal data.
	 */
	private const VISITOR_MESSAGE = 'Hi, I am Sam Dummy sam@dummy.example, refund order 77120 please';

	/**
	 * Submit a comment as a logged-out visitor, as wp-comments-post.php does.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return WP_Comment|WP_Error
	 */
	private function submit_anonymous_comment( $post_id ) {
		wp_set_current_user( 0 );

		return wp_handle_comment_submission(
			[
				'comment_post_ID' => $post_id,
				'author'          => 'probe',
				'email'           => 'probe@example.org',
				'comment'         => 'probe ' . $post_id,
			]
		);
	}

	/**
	 * Register the post type again under a pretty permalink structure.
	 *
	 * @param string $structure Permalink structure.
	 *
	 * @return void
	 */
	private function register_post_type_with_permalinks( $structure ) {
		$this->set_permalink_structure( $structure );
		( new ReflectionClass( Threads::class ) )->newInstanceWithoutConstructor()->register();
	}

	/**
	 * A thread recorded from a chat turn takes no comments or pings.
	 */
	public function test_recorded_thread_rejects_anonymous_comment() {
		$record_id = (int) apply_filters( 'hyve_chat_request', 'conv_sam', 0, self::VISITOR_MESSAGE );

		$this->assertSame( 'hyve_threads', get_post_type( $record_id ) );
		$this->assertFalse( comments_open( $record_id ) );
		$this->assertFalse( pings_open( $record_id ) );

		$result = $this->submit_anonymous_comment( $record_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_closed', $result->get_error_code() );
		$this->assertSame(
			0,
			(int) get_comments(
				[
					'post_id' => $record_id,
					'count'   => true,
				]
			)
		);
	}

	/**
	 * A thread stored with comments open, as before the fix, is still closed.
	 */
	public function test_stored_open_thread_rejects_comment() {
		global $wpdb;

		$record_id = Threads::create_thread(
			self::VISITOR_MESSAGE,
			[
				'thread_id' => 'conv_old',
				'sender'    => 'user',
				'message'   => self::VISITOR_MESSAGE,
			]
		);

		$wpdb->update(
			$wpdb->posts,
			[
				'comment_status' => 'open',
				'ping_status'    => 'open',
			],
			[ 'ID' => $record_id ]
		);
		clean_post_cache( $record_id );

		$this->assertSame( 'open', get_post( $record_id )->comment_status );
		$this->assertFalse( comments_open( $record_id ) );
		$this->assertFalse( pings_open( $record_id ) );

		$result = $this->submit_anonymous_comment( $record_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_closed', $result->get_error_code() );
	}

	/**
	 * Neither the slug nor the permalink of a thread carries the visitor's message.
	 */
	public function test_thread_slug_and_permalink_hide_the_message() {
		$this->register_post_type_with_permalinks( '/%postname%/' );

		$data = [
			'thread_id' => 'conv_slug',
			'sender'    => 'user',
			'message'   => self::VISITOR_MESSAGE,
		];

		$first  = Threads::create_thread( self::VISITOR_MESSAGE, $data );
		$second = Threads::create_thread( self::VISITOR_MESSAGE, $data );

		foreach ( [ $first, $second ] as $record_id ) {
			$slug      = get_post( $record_id )->post_name;
			$permalink = (string) get_permalink( $record_id );

			$this->assertNotSame( '', $slug );

			foreach ( [ 'sam', 'dummy', 'refund', '77120' ] as $word ) {
				$this->assertStringNotContainsString( $word, $slug );
				$this->assertStringNotContainsString( $word, $permalink );
			}
		}

		$this->assertNotSame( get_post( $first )->post_name, get_post( $second )->post_name );

		$this->register_post_type_with_permalinks( '' );
	}

	/**
	 * Render a feed template as core does for a feed request.
	 *
	 * @param string $feed     Feed query value.
	 * @param string $template Template file under wp-includes.
	 *
	 * @return string
	 */
	private function render_feed( $feed, $template ) {
		$this->go_to( home_url( '/?feed=' . $feed ) );

		ob_start();
		try {
			// Feed templates send headers, which fail under the CLI.
			@require ABSPATH . 'wp-includes/' . $template; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * Comment feeds don't print a pre-fix thread's message-based guid.
	 */
	public function test_comment_feeds_hide_stored_message_guid() {
		global $wpdb;

		$record_id = Threads::create_thread(
			self::VISITOR_MESSAGE,
			[
				'thread_id' => 'conv_guid',
				'sender'    => 'user',
				'message'   => self::VISITOR_MESSAGE,
			]
		);

		$slug = sanitize_title( self::VISITOR_MESSAGE );

		$wpdb->update(
			$wpdb->posts,
			[
				'post_name' => $slug,
				'guid'      => home_url( '/threads/' . $slug . '/' ),
			],
			[ 'ID' => $record_id ]
		);
		clean_post_cache( $record_id );

		$comment_id = self::factory()->comment->create(
			[
				'comment_post_ID'  => $record_id,
				'comment_approved' => '1',
				'comment_content'  => 'probe',
			]
		);

		wp_set_current_user( 0 );

		$outputs = [
			'guid' => (string) get_comment_guid( $comment_id ),
			'rss2' => $this->render_feed( 'comments-rss2', 'feed-rss2-comments.php' ),
			'atom' => $this->render_feed( 'comments-atom', 'feed-atom-comments.php' ),
		];

		$this->assertStringContainsString( '#comment-' . $comment_id, $outputs['rss2'] );
		$this->assertStringContainsString( '#comment-' . $comment_id, $outputs['atom'] );

		foreach ( $outputs as $label => $output ) {
			foreach ( [ 'sam', 'dummy', 'refund', '77120' ] as $word ) {
				$this->assertStringNotContainsString( $word, $output, $label );
			}
		}
	}

	/**
	 * A new thread stores a neutral title, so core readers of the raw title
	 * don't get the visitor's message.
	 */
	public function test_new_thread_stores_neutral_title() {
		$record_id = Threads::create_thread(
			self::VISITOR_MESSAGE,
			[
				'thread_id' => 'conv_title',
				'sender'    => 'user',
				'message'   => self::VISITOR_MESSAGE,
			]
		);

		$this->assertSame( 'Chat thread', get_post( $record_id )->post_title );

		wp_set_current_user( 0 );

		$block = render_block(
			[
				'blockName'    => 'core/navigation',
				'attrs'        => [ 'ref' => $record_id ],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);

		$this->assertStringContainsString( 'Chat thread', $block );
		$this->assertStringNotContainsString( 'Sam Dummy', $block );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( self::VISITOR_MESSAGE, get_the_title( $record_id ) );
	}

	/**
	 * A thread stored with the message as its title still shows it to readers.
	 */
	public function test_stored_message_title_still_shown_to_readers() {
		$record_id = self::factory()->post->create(
			[
				'post_type'   => 'hyve_threads',
				'post_title'  => self::VISITOR_MESSAGE,
				'post_status' => 'publish',
			]
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( self::VISITOR_MESSAGE, get_the_title( $record_id ) );
	}

	/**
	 * Store a thread as releases before the neutral title did.
	 *
	 * @return int
	 */
	private function create_stored_thread() {
		$slug = sanitize_title( self::VISITOR_MESSAGE );

		return self::factory()->post->create(
			[
				'post_type'   => 'hyve_threads',
				'post_title'  => self::VISITOR_MESSAGE,
				'post_name'   => $slug,
				'post_status' => 'publish',
				'guid'        => home_url( '/threads/' . $slug . '/' ),
			]
		);
	}

	/**
	 * The migration moves stored messages out of thread titles and slugs, a batch at a time.
	 */
	public function test_migration_neutralises_stored_titles() {
		$stored = [ $this->create_stored_thread(), $this->create_stored_thread(), $this->create_stored_thread() ];
		$new    = Threads::create_thread(
			'Already neutral',
			[
				'thread_id' => 'conv_new',
				'sender'    => 'user',
				'message'   => 'Already neutral',
			]
		);
		$page   = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, [ 'post_parent' => $stored[0] ], [ 'ID' => $page ] );
		clean_post_cache( $page );

		add_post_meta( $stored[0], '_wp_old_slug', sanitize_title( self::VISITOR_MESSAGE ) );
		add_post_meta( $stored[1], '_wp_desired_post_slug', sanitize_title( self::VISITOR_MESSAGE ) );

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		require_once dirname( __DIR__, 4 ) . '/vendor/codeinwp/themeisle-sdk/src/Modules/Abstract_Migration.php';

		$migration = require dirname( __DIR__, 4 ) . '/migrations/20261215000000_neutral_thread_titles.php';

		$this->assertTrue( $migration->should_run() );

		$this->assertSame( 2, Threads::migrate_stored_titles( 2, 0 ) );
		$this->assertTrue( Threads::is_migration_queued() );

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		$this->assertSame( 1, Threads::migrate_stored_titles( 2, 0 ) );
		$this->assertFalse( Threads::is_migration_queued() );
		$this->assertSame( 0, Threads::migrate_stored_titles( 2, 0 ) );
		$this->assertFalse( $migration->should_run() );

		$this->assertSame( 'Already neutral', get_post_meta( $new, '_hyve_thread_title', true ) );

		foreach ( $stored as $record_id ) {
			$post = get_post( $record_id );

			$this->assertSame( 'Chat thread', $post->post_title );
			$this->assertStringStartsWith( 'thread-', $post->post_name );
			$this->assertSame( (string) get_permalink( $record_id ), $post->guid );
			$this->assertFalse( metadata_exists( 'post', $record_id, '_wp_old_slug' ) );
			$this->assertFalse( metadata_exists( 'post', $record_id, '_wp_desired_post_slug' ) );
			$this->assertSame( self::VISITOR_MESSAGE, get_post_meta( $record_id, '_hyve_thread_title', true ) );
		}

		wp_set_current_user( 0 );

		$block = render_block(
			[
				'blockName'    => 'core/navigation',
				'attrs'        => [ 'ref' => $stored[0] ],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);

		$this->register_post_type_with_permalinks( '/%postname%/' );
		$page_link = (string) get_permalink( $page );
		$this->register_post_type_with_permalinks( '' );

		foreach ( [ 'sam', 'dummy', 'refund', '77120' ] as $word ) {
			$this->assertStringNotContainsString( $word, $block );
			$this->assertStringNotContainsString( $word, $page_link );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( self::VISITOR_MESSAGE, get_the_title( $stored[0] ) );
	}

	/**
	 * One run keeps migrating batches while its time budget lasts.
	 */
	public function test_migration_runs_several_batches_in_one_call() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->create_stored_thread();
		}

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		$this->assertSame( 5, Threads::migrate_stored_titles( 2 ) );
		$this->assertFalse( Threads::has_legacy_threads() );
		$this->assertFalse( Threads::is_migration_queued() );
	}

	/**
	 * Threads already titled "Chat thread" still lose a message slug and slug backups.
	 */
	public function test_migration_cleans_already_neutral_threads() {
		$slug = sanitize_title( self::VISITOR_MESSAGE );

		// Renamed through XML-RPC before the fix.
		$renamed = self::factory()->post->create(
			[
				'post_type'   => 'hyve_threads',
				'post_title'  => 'Chat thread',
				'post_name'   => $slug,
				'post_status' => 'publish',
				'guid'        => home_url( '/threads/' . $slug . '/' ),
			]
		);

		// A run that stopped after the row update.
		$interrupted = Threads::create_thread(
			self::VISITOR_MESSAGE,
			[
				'thread_id' => 'conv_cut',
				'sender'    => 'user',
				'message'   => self::VISITOR_MESSAGE,
			]
		);

		foreach ( [ $renamed, $interrupted ] as $record_id ) {
			add_post_meta( $record_id, '_wp_old_slug', $slug );
			add_post_meta( $record_id, '_wp_desired_post_slug', $slug );
		}

		$this->assertTrue( Threads::has_legacy_threads() );

		Threads::migrate_stored_titles();

		$this->assertFalse( Threads::has_legacy_threads() );

		foreach ( [ $renamed, $interrupted ] as $record_id ) {
			$post = get_post( $record_id );

			$this->assertStringStartsWith( 'thread-', $post->post_name );
			$this->assertFalse( metadata_exists( 'post', $record_id, '_wp_old_slug' ) );
			$this->assertFalse( metadata_exists( 'post', $record_id, '_wp_desired_post_slug' ) );

			foreach ( [ 'sam', 'dummy', 'refund', '77120' ] as $word ) {
				$this->assertStringNotContainsString( $word, $post->guid );
			}
		}

		$this->assertSame( self::VISITOR_MESSAGE, get_post_meta( $interrupted, '_hyve_thread_title', true ) );
	}

	/**
	 * A message slug that happens to start with `thread-` is still replaced.
	 */
	public function test_migration_replaces_message_slug_starting_with_thread() {
		$record_id = self::factory()->post->create(
			[
				'post_type'   => 'hyve_threads',
				'post_title'  => 'Chat thread',
				'post_name'   => 'thread-123-refund-sam-dummy',
				'post_status' => 'publish',
				'guid'        => home_url( '/threads/thread-123-refund-sam-dummy/' ),
			]
		);

		$this->assertTrue( Threads::has_legacy_threads() );

		Threads::migrate_stored_titles();

		$post = get_post( $record_id );

		$this->assertMatchesRegularExpression( '/^thread-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $post->post_name );
		$this->assertStringNotContainsString( 'refund', $post->guid );
		$this->assertFalse( Threads::has_legacy_threads() );
	}

	/**
	 * A run that dies partway leaves a cron event that finishes the migration.
	 */
	public function test_migration_resumes_after_a_killed_run() {
		$stored = [ $this->create_stored_thread(), $this->create_stored_thread() ];

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		$kill = static function () {
			throw new RuntimeException( 'killed' );
		};

		add_action( 'clean_post_cache', $kill );

		try {
			Threads::migrate_stored_titles();
			$this->fail( 'The run should have been killed.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		} finally {
			remove_action( 'clean_post_cache', $kill );
		}

		$this->assertTrue( Threads::is_migration_queued() );

		do_action( Threads::MIGRATE_TITLES_HOOK );

		$this->assertFalse( Threads::has_legacy_threads() );
		$this->assertFalse( Threads::is_migration_queued() );

		foreach ( $stored as $record_id ) {
			$this->assertSame( self::VISITOR_MESSAGE, get_post_meta( $record_id, '_hyve_thread_title', true ) );
		}
	}

	/**
	 * A run whose batch another run already migrated keeps the migration queued.
	 */
	public function test_overlapping_run_keeps_the_continuation() {
		global $wpdb;

		$stored = [ $this->create_stored_thread(), $this->create_stored_thread(), $this->create_stored_thread() ];

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		// Another run updates this batch's rows first, then dies.
		$other_run = static function () use ( $wpdb, $stored, &$other_run ) {
			remove_action( 'added_post_meta', $other_run );

			foreach ( [ $stored[0], $stored[1] ] as $record_id ) {
				$wpdb->update(
					$wpdb->posts,
					[
						'post_title' => 'Chat thread',
						'post_name'  => 'thread-' . wp_generate_uuid4(),
					],
					[ 'ID' => $record_id ]
				);
			}
		};

		add_action( 'added_post_meta', $other_run );

		$this->assertSame( 0, Threads::migrate_stored_titles( 2, 0 ) );
		$this->assertTrue( Threads::has_legacy_threads() );
		$this->assertTrue( Threads::is_migration_queued() );

		do_action( Threads::MIGRATE_TITLES_HOOK );

		$this->assertFalse( Threads::has_legacy_threads() );
		$this->assertFalse( Threads::is_migration_queued() );
	}

	/**
	 * A run that dies before its last check still leaves a run queued.
	 */
	public function test_run_stopped_before_its_last_check_stays_queued() {
		$this->create_stored_thread();

		wp_unschedule_hook( Threads::MIGRATE_TITLES_HOOK );

		// The closing check is the only legacy query limited to one row.
		$kill = static function ( $query ) {
			if ( false !== strpos( $query, 'NOT REGEXP' ) && preg_match( '/LIMIT 1$/', $query ) ) {
				throw new RuntimeException( 'killed' );
			}

			return $query;
		};

		add_filter( 'query', $kill );

		try {
			Threads::migrate_stored_titles();
			$this->fail( 'The run should have been killed.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		} finally {
			remove_filter( 'query', $kill );
		}

		$this->assertTrue( Threads::is_migration_queued() );
	}

	/**
	 * A message added while the migration runs doesn't restore the legacy title.
	 */
	public function test_message_added_during_migration_keeps_neutral_title() {
		global $wpdb;

		$record_id = $this->create_stored_thread();

		update_post_meta( $record_id, '_hyve_thread_data', [] );

		// The migration lands just before the message's update query runs.
		$migrate = static function ( $query ) use ( $wpdb, &$migrate ) {
			if ( 0 === strpos( $query, 'UPDATE `' . $wpdb->posts . '`' ) && false !== strpos( $query, 'post_modified' ) ) {
				remove_filter( 'query', $migrate );
				Threads::migrate_stored_titles();
			}

			return $query;
		};

		add_filter( 'query', $migrate );

		Threads::add_message(
			$record_id,
			[
				'thread_id' => 'conv_late',
				'sender'    => 'bot',
				'message'   => 'Hello',
			]
		);

		remove_filter( 'query', $migrate );

		$post = get_post( $record_id );

		$this->assertSame( 'Chat thread', $post->post_title );
		$this->assertStringStartsWith( 'thread-', $post->post_name );
		$this->assertFalse( Threads::has_legacy_threads() );
		$this->assertCount( 1, get_post_meta( $record_id, '_hyve_thread_data', true ) );
	}

	/**
	 * A batch run twice at once doesn't overwrite a moved message.
	 */
	public function test_migration_keeps_moved_message() {
		$record_id = $this->create_stored_thread();

		Threads::migrate_stored_titles();
		Threads::migrate_stored_titles();

		$this->assertSame( self::VISITOR_MESSAGE, get_post_meta( $record_id, '_hyve_thread_title', true ) );
		$this->assertCount( 1, get_post_meta( $record_id, '_hyve_thread_title', false ) );
	}

	/**
	 * Comments on an ordinary post are unaffected.
	 */
	public function test_comments_on_regular_post_still_work() {
		$post_id = self::factory()->post->create( [ 'comment_status' => 'open' ] );

		$this->assertTrue( comments_open( $post_id ) );
		$this->assertInstanceOf( WP_Comment::class, $this->submit_anonymous_comment( $post_id ) );
	}
}

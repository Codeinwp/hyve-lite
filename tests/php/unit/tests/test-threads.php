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

		$title = get_post( $post_id )->post_title;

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

		$this->assertSame( 'Hello', get_post( $short )->post_title );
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
}

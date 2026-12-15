<?php
/**
 * Test_Chat_Message_Length class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Chat_Message_Length.
 *
 * A chat message over the length limit is refused before anything is sent to
 * OpenAI or the platform, and before anything is stored.
 */
class Test_Chat_Message_Length extends WP_UnitTestCase {

	/**
	 * Outbound request URLs.
	 *
	 * @var array<int, string>
	 */
	private $requests = [];

	/**
	 * An anonymous visitor in self-hosted mode, with a one-chunk knowledge base and a faked OpenAI.
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( 0 );

		DB_Table::instance()->create_table();
		DB_Table::instance()->insert(
			[
				'post_id'      => 1,
				'post_title'   => 'Refunds',
				'post_content' => 'Refunds are issued within 14 days.',
				'embeddings'   => wp_json_encode( [ 0.7, 0.8, 0.9 ] ),
				'token_count'  => 10,
				'post_status'  => 'processed',
			]
		);

		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);

		$this->reset_openai();

		add_filter( 'hyve_chat_rate_limits', '__return_empty_array' );
		add_filter( 'pre_http_request', [ $this, 'fake_openai' ], 10, 3 );
	}

	/**
	 * Drop the fakes and the cached OpenAI client.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		$this->reset_openai();

		parent::tear_down();
	}

	/**
	 * Drop the cached OpenAI client, so the next call reads the settings.
	 */
	private function reset_openai(): void {
		$instance = new ReflectionProperty( OpenAI::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}

	/**
	 * Answer OpenAI requests and record each URL.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  Request URL.
	 *
	 * @return array<string, mixed>
	 */
	public function fake_openai( $pre, $args, $url ) {
		$this->requests[] = $url;

		if ( false !== strpos( $url, '/moderations' ) ) {
			$body = [ 'results' => [ [ 'flagged' => false ] ] ];
		} elseif ( false !== strpos( $url, '/embeddings' ) ) {
			$body = [ 'data' => [ [ 'embedding' => [ 0.7, 0.8, 0.9 ] ] ] ];
		} elseif ( false !== strpos( $url, '/conversations' ) ) {
			$body = [ 'id' => 'conv_visitor' ];
		} else {
			$body = [
				'id'     => 'resp_run1',
				'status' => 'queued',
			];
		}

		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode( $body ),
		];
	}

	/**
	 * Send a chat message as the visitor.
	 *
	 * @param string               $message The message.
	 * @param array<string, mixed> $extra   Extra params.
	 *
	 * @return array<string, mixed>
	 */
	private function send( $message, $extra = [] ) {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_header( 'x_wp_nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'message', $message );

		foreach ( $extra as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request )->get_data();
	}

	/**
	 * Assert a turn was refused as too long, with nothing sent or stored.
	 *
	 * @param array<string, mixed> $data The send reply.
	 *
	 * @return void
	 */
	private function assert_refused( $data ) {
		global $wpdb;

		$this->assertSame( 'message_too_long', $data['code'] );
		$this->assertStringContainsString( number_format_i18n( API::max_message_length() ), $data['error'] );
		$this->assertSame( [], $this->requests );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hyve\\_stream\\_job\\_%'" ) );
	}

	/**
	 * A first turn one character over the limit is refused, in poll and stream mode.
	 */
	public function test_first_turn_over_the_limit_is_refused() {
		$message = str_repeat( 'a', API::MAX_MESSAGE_LENGTH + 1 );

		$this->assert_refused( $this->send( $message ) );
		$this->assert_refused( $this->send( $message, [ 'mode' => 'stream' ] ) );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
	}

	/**
	 * A follow-up over the limit leaves the conversation untouched.
	 */
	public function test_follow_up_over_the_limit_is_not_stored() {
		$record_id = Threads::create_thread(
			'Hi',
			[
				'thread_id' => 'conv_visitor',
				'sender'    => 'user',
				'message'   => 'Hi',
			]
		);

		$this->assert_refused(
			$this->send(
				str_repeat( 'a', API::MAX_MESSAGE_LENGTH + 1 ),
				[
					'thread_id' => 'conv_visitor',
					'record_id' => $record_id,
				]
			)
		);

		$this->assertCount( 1, get_post_meta( $record_id, '_hyve_thread_data', true ) );
	}

	/**
	 * A message at the limit is answered as before.
	 */
	public function test_message_at_the_limit_is_answered() {
		$data = $this->send( str_repeat( 'a', API::MAX_MESSAGE_LENGTH ) );

		$this->assertSame( 'resp_run1', $data['query_run'] );
	}

	/**
	 * The limit counts characters, not bytes.
	 */
	public function test_limit_counts_characters() {
		$this->assertSame( 'resp_run1', $this->send( str_repeat( '€', API::MAX_MESSAGE_LENGTH ) )['query_run'] );

		$this->requests = [];

		$this->assert_refused( $this->send( str_repeat( '€', API::MAX_MESSAGE_LENGTH + 1 ) ) );
	}

	/**
	 * The filter lowers and raises the limit in self-hosted mode.
	 */
	public function test_filter_changes_the_limit() {
		add_filter(
			'hyve_chat_max_message_length',
			function () {
				return 10;
			}
		);

		$this->assert_refused( $this->send( str_repeat( 'a', 11 ) ) );
		$this->assertSame( 'resp_run1', $this->send( str_repeat( 'a', 10 ) )['query_run'] );

		remove_all_filters( 'hyve_chat_max_message_length' );
		add_filter(
			'hyve_chat_max_message_length',
			function () {
				return 5000;
			}
		);

		$this->assertSame( 'resp_run1', $this->send( str_repeat( 'a', 4500 ) )['query_run'] );
	}

	/**
	 * Connect mode refuses an over-long message before calling the platform,
	 * and never goes above the platform's own limit.
	 */
	public function test_connect_refuses_before_calling_the_platform() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		add_filter(
			'hyve_chat_max_message_length',
			function () {
				return 5000;
			}
		);

		$this->assertSame( Hyve_Connect::MAX_MESSAGE_LENGTH, API::max_message_length() );
		$this->assert_refused( $this->send( str_repeat( 'a', Hyve_Connect::MAX_MESSAGE_LENGTH + 1 ) ) );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
	}

	/**
	 * The widget is told the limit, so the input can enforce it too.
	 */
	public function test_widget_gets_the_limit() {
		$this->assertSame( API::MAX_MESSAGE_LENGTH, ( new Main() )->get_frontend_data()['messageLimit'] );
	}

	/**
	 * Escape a message the way the widget sends it (text node to innerHTML).
	 *
	 * @param string $typed What the visitor typed.
	 *
	 * @return string
	 */
	private function as_sent( $typed ) {
		return strtr(
			$typed,
			[
				'&'      => '&amp;',
				'<'      => '&lt;',
				'>'      => '&gt;',
				"\u{a0}" => '&nbsp;',
			]
		);
	}

	/**
	 * The limit counts what the visitor typed, not the escaped text the widget sends.
	 */
	public function test_limit_counts_typed_characters_of_an_escaped_message() {
		foreach ( [ '<a & b>', "\u{a0}", '&amp;' ] as $unit ) {
			$typed = mb_substr( str_repeat( $unit, API::MAX_MESSAGE_LENGTH ), 0, API::MAX_MESSAGE_LENGTH );

			$this->assertSame( 'resp_run1', $this->send( $this->as_sent( $typed ) )['query_run'] ?? null, $unit );

			$this->requests = [];

			$this->assert_refused( $this->send( $this->as_sent( $typed . 'x' ) ) );
		}
	}

	/**
	 * Only the widget's own escapes count as one character: other entities,
	 * which the widget never sends, count as sent.
	 */
	public function test_other_entities_count_as_sent() {
		$this->assert_refused( $this->send( str_repeat( '&hellip;', 600 ) ) );
	}

	/**
	 * In Connect mode a message the platform would refuse for its sent length
	 * is refused here, before the platform is called.
	 */
	public function test_connect_refuses_an_escaped_message_over_the_platform_limit() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$data = $this->send( $this->as_sent( str_repeat( '&', 1000 ) ) );

		$this->assertSame( 'message_too_long', $data['code'] );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A thread id longer than any the site or platform mints is refused
	 * before anything is sent or stored.
	 */
	public function test_oversized_thread_id_is_refused() {
		foreach ( [ 'POST', 'GET' ] as $method ) {
			$request = new WP_REST_Request( $method, '/hyve/v1/chat' );
			$request->set_header( 'x_wp_nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_param( 'message', 'Hi' );
			$request->set_param( 'thread_id', str_repeat( 'a', 129 ) );
			$request->set_param( 'run_id', 'resp_1' );
			$request->set_param( 'record_id', 0 );

			$response = rest_do_request( $request );

			$this->assertSame( 400, $response->get_status(), $method );
		}

		$this->assertSame( [], $this->requests );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
	}

	/**
	 * An oversized page URL is dropped, not stored, and the turn is still answered.
	 */
	public function test_oversized_page_url_is_not_stored() {
		$long = home_url( '/?q=' . str_repeat( 'a', 3000 ) );
		$ok   = home_url( '/?q=fine' );

		$dropped = $this->send(
			'Hi',
			[
				'mode'     => 'stream',
				'page_url' => $long,
			]
		);
		$kept    = $this->send(
			'Hi',
			[
				'mode'     => 'stream',
				'page_url' => $ok,
			]
		);

		$this->assertArrayNotHasKey( 'page', get_transient( 'hyve_stream_job_' . $dropped['stream_token'] )['debug'] );
		$this->assertSame( $ok, get_transient( 'hyve_stream_job_' . $kept['stream_token'] )['debug']['page'] );
	}
}

<?php
/**
 * Test_Chat_Preview_Flag class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Chat_Preview_Flag.
 *
 * `is_test` keeps the admin live preview out of Messages. Only an administrator
 * can set it: from anyone else it is ignored and the turn is recorded.
 */
class Test_Chat_Preview_Flag extends WP_UnitTestCase {

	/**
	 * Whether the faked moderation flags the message.
	 *
	 * @var bool
	 */
	private $flagged = false;

	/**
	 * Self-hosted mode, a one-chunk knowledge base and a faked OpenAI.
	 */
	public function set_up() {
		parent::set_up();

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
	 * Answer OpenAI requests.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  Request URL.
	 *
	 * @return array<string, mixed>
	 */
	public function fake_openai( $pre, $args, $url ) {
		$method = isset( $args['method'] ) ? (string) $args['method'] : 'GET';

		if ( false !== strpos( $url, '/moderations' ) ) {
			$body = [
				'results' => [
					[
						'flagged'         => $this->flagged,
						'categories'      => [ 'harassment' => $this->flagged ],
						'category_scores' => [ 'harassment' => $this->flagged ? 0.99 : 0.01 ],
					],
				],
			];
		} elseif ( false !== strpos( $url, '/embeddings' ) ) {
			$body = [ 'data' => [ [ 'embedding' => [ 0.7, 0.8, 0.9 ] ] ] ];
		} elseif ( false !== strpos( $url, '/conversations' ) ) {
			$body = [ 'id' => 'conv_visitor' ];
		} elseif ( 'POST' === $method ) {
			$body = [
				'id'     => 'resp_run1',
				'status' => 'queued',
			];
		} else {
			$body = [
				'id'     => 'resp_run1',
				'object' => 'response',
				'status' => 'completed',
				'output' => [
					[
						'type'    => 'message',
						'status'  => 'completed',
						'role'    => 'assistant',
						'content' => [
							[
								'text' => wp_json_encode(
									[
										'response' => 'Refunds take 14 days.',
										'success'  => true,
									]
								),
							],
						],
					],
				],
			];
		}

		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode( $body ),
		];
	}

	/**
	 * Dispatch a chat request as the current user.
	 *
	 * @param string               $method GET or POST.
	 * @param array<string, mixed> $params Request params.
	 *
	 * @return array<string, mixed>
	 */
	private function chat( $method, $params ) {
		$request = new WP_REST_Request( $method, '/hyve/v1/chat' );
		$request->set_header( 'x_wp_nonce', wp_create_nonce( 'wp_rest' ) );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request )->get_data();
	}

	/**
	 * Send a turn with `is_test` and poll it the way the preview does.
	 *
	 * @return array<string, mixed> The send reply.
	 */
	private function preview_turn() {
		$sent = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'is_test' => true,
			]
		);

		$this->chat(
			'GET',
			[
				'run_id'    => $sent['query_run'],
				'thread_id' => $sent['thread_id'],
				'record_id' => $sent['record_id'] ?? 0,
				'is_test'   => true,
			]
		);

		return $sent;
	}

	/**
	 * Users who are not administrators.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public function non_admin_roles() {
		return [
			'visitor'    => [ null ],
			'subscriber' => [ 'subscriber' ],
			'editor'     => [ 'editor' ],
		];
	}

	/**
	 * Log in with a role, or as nobody.
	 *
	 * @param string|null $role The role, or null for a logged-out visitor.
	 *
	 * @return void
	 */
	private function log_in( $role ) {
		wp_set_current_user( null === $role ? 0 : self::factory()->user->create( [ 'role' => $role ] ) );
	}

	/**
	 * A non-admin's `is_test` turn is recorded, user message and reply, and
	 * both chat hooks fire.
	 *
	 * @dataProvider non_admin_roles
	 *
	 * @param string|null $role The caller's role.
	 */
	public function test_non_admin_turn_is_recorded( $role ) {
		$this->log_in( $role );

		$requests  = did_filter( 'hyve_chat_request' );
		$responses = did_action( 'hyve_chat_response' );

		$sent = $this->preview_turn();

		$this->assertNotEmpty( $sent['record_id'] );
		$this->assertCount( 2, get_post_meta( $sent['record_id'], '_hyve_thread_data', true ) );
		$this->assertSame( $requests + 1, did_filter( 'hyve_chat_request' ) );
		$this->assertSame( $responses + 1, did_action( 'hyve_chat_response' ) );
	}

	/**
	 * The stream job of a non-admin's `is_test` turn records it.
	 *
	 * @dataProvider non_admin_roles
	 *
	 * @param string|null $role The caller's role.
	 */
	public function test_non_admin_stream_job_is_recorded( $role ) {
		$this->log_in( $role );

		$sent = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'mode'    => 'stream',
				'is_test' => true,
			]
		);

		$job = get_transient( 'hyve_stream_job_' . $sent['stream_token'] );

		$this->assertIsArray( $job );
		$this->assertFalse( $job['is_test'] );
	}

	/**
	 * A visitor's flagged `is_test` message is recorded with its moderation event.
	 */
	public function test_visitor_flagged_turn_is_recorded() {
		wp_set_current_user( 0 );
		$this->flagged = true;

		$data = $this->chat(
			'POST',
			[
				'message' => 'Flag me.',
				'is_test' => true,
			]
		);

		$this->assertSame( 'content_flagged', $data['code'] );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
	}

	/**
	 * A visitor's rate-limited `is_test` request leaves its event on the thread.
	 */
	public function test_visitor_rate_limited_turn_is_recorded() {
		wp_set_current_user( 0 );

		$record_id = Threads::create_thread(
			'Hi',
			[
				'thread_id' => 'conv_visitor',
				'sender'    => 'user',
				'message'   => 'Hi',
			]
		);

		add_filter(
			'hyve_chat_rate_limits',
			function () {
				return [ MINUTE_IN_SECONDS => 0 ];
			},
			20
		);

		$data = $this->chat(
			'POST',
			[
				'message'   => 'Again',
				'thread_id' => 'conv_visitor',
				'record_id' => $record_id,
				'is_test'   => true,
			]
		);

		$entries = get_post_meta( $record_id, '_hyve_thread_data', true );

		$this->assertSame( 'rate_limited', $data['code'] );
		$this->assertSame( 'rate_limited', end( $entries )['message'] );
	}

	/**
	 * A visitor's Connect `is_test` turn is recorded, and the platform request
	 * keeps its shape.
	 */
	public function test_visitor_connect_turn_is_recorded() {
		wp_set_current_user( 0 );
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		remove_all_filters( 'pre_http_request' );

		$sent_payloads = [];
		$body          = 'event: job_complete' . "\n" . 'data: ' . wp_json_encode(
			[
				'thread_id' => 'th-1',
				'answered'  => true,
				'reply'     => 'Hello there.',
			]
		) . "\n\n";

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $body, &$sent_payloads ) {
				if ( false !== strpos( $url, Hyve_Connect::SLUG_CHAT ) ) {
					$sent_payloads[] = json_decode( (string) $args['body'], true );
				}

				return [
					'response' => [ 'code' => 200 ],
					'body'     => $body,
				];
			},
			10,
			3
		);

		$sent = $this->preview_turn();

		$this->assertNotEmpty( $sent['record_id'] );
		$this->assertCount( 2, get_post_meta( $sent['record_id'], '_hyve_thread_data', true ) );
		$this->assertCount( 1, $sent_payloads );
		$this->assertArrayNotHasKey( 'is_test', $sent_payloads[0] );
	}

	/**
	 * The administrator's preview stays unrecorded, as before.
	 */
	public function test_admin_preview_is_not_recorded() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$responses = did_action( 'hyve_chat_response' );

		$sent = $this->preview_turn();

		$this->assertNull( $sent['record_id'] );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
		$this->assertSame( $responses, did_action( 'hyve_chat_response' ) );

		$stream = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'mode'    => 'stream',
				'is_test' => true,
			]
		);

		$this->assertTrue( get_transient( 'hyve_stream_job_' . $stream['stream_token'] )['is_test'] );
	}

	/**
	 * An administrator chatting without the flag is recorded.
	 */
	public function test_admin_without_flag_is_recorded() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$sent = $this->chat( 'POST', [ 'message' => 'How long do refunds take?' ] );

		$this->assertNotEmpty( $sent['record_id'] );
	}
}

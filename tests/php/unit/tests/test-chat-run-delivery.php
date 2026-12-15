<?php
/**
 * Test_Chat_Run_Delivery class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Chat_Run_Delivery.
 *
 * The self-hosted poll delivers a run only to the thread that created it, and
 * only once: a repeated or parallel poll must not record the reply, fire its
 * hooks or run its tools again. The run id must also never steer the OpenAI
 * request away from `responses/{id}`.
 */
class Test_Chat_Run_Delivery extends WP_UnitTestCase {

	/**
	 * Outbound requests, as [ method, url ].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private $requests = [];

	/**
	 * The status the faked background run reports.
	 *
	 * @var string
	 */
	private $run_status = 'completed';

	/**
	 * The faked background run's output items.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $run_output = [];

	/**
	 * Self-hosted mode, an anonymous visitor, a one-chunk knowledge base and a faked OpenAI.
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

		$this->run_output = [ $this->reply_item( 'Refunds take 14 days.' ) ];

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
	 * A completed assistant message item.
	 *
	 * @param string $reply The reply text.
	 *
	 * @return array<string, mixed>
	 */
	private function reply_item( $reply ) {
		return [
			'type'    => 'message',
			'status'  => 'completed',
			'role'    => 'assistant',
			'content' => [
				[
					'text' => wp_json_encode(
						[
							'response' => $reply,
							'success'  => true,
						]
					),
				],
			],
		];
	}

	/**
	 * Answer OpenAI requests and record each one.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  Request URL.
	 *
	 * @return array<string, mixed>
	 */
	public function fake_openai( $pre, $args, $url ) {
		$method           = isset( $args['method'] ) ? (string) $args['method'] : 'GET';
		$this->requests[] = [ $method, $url ];

		if ( false !== strpos( $url, '/moderations' ) ) {
			$body = [ 'results' => [ [ 'flagged' => false ] ] ];
		} elseif ( false !== strpos( $url, '/embeddings' ) ) {
			$body = [ 'data' => [ [ 'embedding' => [ 0.7, 0.8, 0.9 ] ] ] ];
		} elseif ( false !== strpos( $url, '/conversations' ) ) {
			$body = [ 'id' => 'conv_visitor' ];
		} elseif ( 'POST' === $method && false !== strpos( $url, '/responses' ) ) {
			// A background run, or the synchronous continuation after a tool round.
			$body = false !== strpos( (string) $args['body'], 'function_call_output' )
				? [
					'id'     => 'resp_next',
					'status' => 'completed',
					'output' => [ $this->reply_item( 'Your order has shipped.' ) ],
				]
				: [
					'id'     => 'resp_run1',
					'status' => 'queued',
				];
		} else {
			$body = [
				'id'     => 'resp_run1',
				'object' => 'response',
				'status' => $this->run_status,
				'output' => $this->run_output,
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
	 * @return \WP_REST_Response
	 */
	private function chat( $method, $params ) {
		$request = new WP_REST_Request( $method, '/hyve/v1/chat' );
		$request->set_header( 'x_wp_nonce', wp_create_nonce( 'wp_rest' ) );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Send a visitor message on the poll transport.
	 *
	 * @param string $message The message.
	 *
	 * @return array<string, mixed> The send reply.
	 */
	private function send( $message = 'How long do refunds take?' ) {
		$sent = $this->chat( 'POST', [ 'message' => $message ] )->get_data();

		$this->assertSame( 'resp_run1', $sent['query_run'] );

		return $sent;
	}

	/**
	 * Poll a run.
	 *
	 * @param array<string, mixed> $sent  The send reply.
	 * @param array<string, mixed> $extra Params to add or override.
	 *
	 * @return array<string, mixed>
	 */
	private function poll( $sent, $extra = [] ) {
		return $this->chat(
			'GET',
			array_merge(
				[
					'run_id'    => $sent['query_run'],
					'thread_id' => $sent['thread_id'],
					'record_id' => $sent['record_id'] ?? 0,
					'message'   => 'How long do refunds take?',
				],
				$extra
			)
		)->get_data();
	}

	/**
	 * Count the outbound requests made from here on.
	 *
	 * @return void
	 */
	private function reset_requests() {
		$this->requests = [];
	}

	/**
	 * Read a thread's transcript.
	 *
	 * @param int $record_id The thread post ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function entries( $record_id ) {
		return get_post_meta( $record_id, '_hyve_thread_data', true );
	}

	/**
	 * Make the next delete of a transient find it already gone, as when a
	 * parallel request claimed it first.
	 *
	 * @param string $transient The transient name.
	 *
	 * @return void
	 */
	private function lose_claim_race( $transient ) {
		add_action(
			'delete_transient_' . $transient,
			function () use ( $transient ) {
				delete_option( '_transient_' . $transient );
			}
		);
	}

	/**
	 * A completed run is delivered and recorded once; polling it again is
	 * refused without another OpenAI request, hook or transcript entry.
	 */
	public function test_completed_run_is_delivered_once() {
		$sent  = $this->send();
		$fired = did_action( 'hyve_chat_response' );

		$first = $this->poll( $sent );

		$this->assertSame( 'completed', $first['status'] );
		$this->assertSame( 'Refunds take 14 days.', $first['message'] );
		$this->assertSame( $fired + 1, did_action( 'hyve_chat_response' ) );
		$this->assertCount( 2, $this->entries( $sent['record_id'] ) );

		$this->reset_requests();

		for ( $i = 0; $i < 3; $i++ ) {
			$again = $this->poll( $sent );

			$this->assertArrayHasKey( 'error', $again );
			$this->assertArrayNotHasKey( 'message', $again );
		}

		$this->assertSame( [], $this->requests );
		$this->assertSame( $fired + 1, did_action( 'hyve_chat_response' ) );
		$this->assertCount( 2, $this->entries( $sent['record_id'] ) );
	}

	/**
	 * A conversation deleted while its run was pending is treated as no
	 * record: the reply is still delivered, and nothing is written to it.
	 */
	public function test_run_whose_conversation_was_deleted_is_still_delivered() {
		$sent = $this->send();

		wp_delete_post( (int) $sent['record_id'], true );

		$reply = $this->poll( $sent );

		$this->assertSame( 'completed', $reply['status'] );
		$this->assertSame( 'Refunds take 14 days.', $reply['message'] );
		$this->assertEmpty( $reply['record_id'] ?? null );
		$this->assertSame( '', get_post_meta( (int) $sent['record_id'], '_hyve_thread_data', true ) );
	}

	/**
	 * A run holding a tool call runs the tool handler and the continuation
	 * request once, however often it is polled.
	 */
	public function test_tool_round_runs_once() {
		$this->run_output = [
			[
				'type'      => 'function_call',
				'call_id'   => 'call_1',
				'name'      => 'order_status',
				'arguments' => '{}',
			],
		];

		$handled = 0;

		add_filter(
			'hyve_execute_tool_calls',
			function ( $outputs, $calls ) use ( &$handled ) {
				++$handled;

				return [
					[
						'type'    => 'function_call_output',
						'call_id' => $calls[0]['call_id'],
						'output'  => 'shipped',
					],
				];
			},
			10,
			2
		);

		$sent = $this->send();
		$this->reset_requests();

		$this->assertSame( 'Your order has shipped.', $this->poll( $sent )['message'] );
		$this->assertArrayHasKey( 'error', $this->poll( $sent ) );

		$continuations = array_filter(
			$this->requests,
			function ( $request ) {
				return 'POST' === $request[0] && false !== strpos( $request[1], '/responses' );
			}
		);

		$this->assertSame( 1, $handled );
		$this->assertCount( 1, $continuations );
	}

	/**
	 * A poll naming another thread is refused with no request or recording,
	 * and the run still reaches its own thread afterwards.
	 */
	public function test_poll_from_another_thread_is_refused() {
		$sent  = $this->send();
		$other = Threads::create_thread(
			'Other chat',
			[
				'thread_id' => 'conv_other',
				'sender'    => 'user',
				'message'   => 'Other chat',
			]
		);
		$fired = did_action( 'hyve_chat_response' );

		$this->reset_requests();

		$refused = $this->poll(
			$sent,
			[
				'thread_id' => 'conv_other',
				'record_id' => $other,
			]
		);

		$this->assertArrayHasKey( 'error', $refused );
		$this->assertSame( [], $this->requests );
		$this->assertSame( $fired, did_action( 'hyve_chat_response' ) );
		$this->assertCount( 1, $this->entries( $other ) );
		$this->assertCount( 1, $this->entries( $sent['record_id'] ) );

		$this->assertSame( 'completed', $this->poll( $sent )['status'] );
		$this->assertCount( 2, $this->entries( $sent['record_id'] ) );
	}

	/**
	 * A run this site never created is refused before any OpenAI request.
	 */
	public function test_unknown_run_is_refused_without_a_request() {
		$data = $this->chat(
			'GET',
			[
				'run_id'    => 'resp_unknown',
				'thread_id' => 'conv_visitor',
				'record_id' => 0,
			]
		)->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * Polls while the run is still generating keep it pending, and the poll
	 * after it completes delivers it.
	 */
	public function test_pending_run_is_delivered_when_it_completes() {
		$sent             = $this->send();
		$this->run_status = 'in_progress';

		$this->assertSame( [ 'status' => 'in_progress' ], $this->poll( $sent ) );
		$this->assertSame( [ 'status' => 'in_progress' ], $this->poll( $sent ) );
		$this->assertCount( 1, $this->entries( $sent['record_id'] ) );

		$this->run_status = 'completed';

		$this->assertSame( 'Refunds take 14 days.', $this->poll( $sent )['message'] );
		$this->assertCount( 2, $this->entries( $sent['record_id'] ) );
	}

	/**
	 * A run can stay queued past an hour (a site can ask OpenAI for a longer
	 * completion window), so its marker outlasts that and a late poll still
	 * gets the reply.
	 */
	public function test_run_marker_outlasts_a_long_queue() {
		$sent = $this->send();

		$this->assertGreaterThan( time() + 12 * HOUR_IN_SECONDS, (int) get_option( '_transient_timeout_hyve_run_' . $sent['query_run'] ) );
	}

	/**
	 * Two polls that both see the run completed deliver it once: the one that
	 * loses the claim returns an error and has no side effects.
	 */
	public function test_parallel_poll_that_loses_the_claim_has_no_side_effects() {
		$handled = 0;

		add_filter(
			'hyve_execute_tool_calls',
			function () use ( &$handled ) {
				++$handled;
				return null;
			}
		);

		$sent  = $this->send();
		$fired = did_action( 'hyve_chat_response' );

		$this->lose_claim_race( 'hyve_run_' . $sent['query_run'] );

		$data = $this->poll( $sent );

		$this->assertArrayHasKey( 'error', $data );
		$this->assertSame( 0, $handled );
		$this->assertSame( $fired, did_action( 'hyve_chat_response' ) );
		$this->assertCount( 1, $this->entries( $sent['record_id'] ) );
	}

	/**
	 * A run that ended without an answer is final too: the poll that sees it
	 * claims it, and later polls make no OpenAI request.
	 */
	public function test_failed_run_is_claimed() {
		$sent             = $this->send();
		$this->run_status = 'failed';

		$this->assertSame( [ 'status' => 'failed' ], $this->poll( $sent ) );

		$this->reset_requests();

		$this->assertArrayHasKey( 'error', $this->poll( $sent ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * The reply is recorded with the message the visitor sent, not one the
	 * poll supplies.
	 */
	public function test_reply_hook_gets_the_sent_message() {
		$queries = [];

		add_action(
			'hyve_chat_response',
			function ( $run_id, $thread_id, $query ) use ( &$queries ) {
				$queries[] = $query;
			},
			10,
			3
		);

		$sent = $this->send();
		$this->poll( $sent, [ 'message' => 'Something never asked.' ] );

		$this->assertSame( [ 'How long do refunds take?' ], $queries );
	}

	/**
	 * A completed object with no `output` is an error, not a fatal.
	 */
	public function test_completed_run_without_output_is_an_error() {
		$sent             = $this->send();
		$this->run_output = null;

		$data = $this->poll( $sent );

		$this->assertSame( 'No messages found.', $data['error'] );
	}

	/**
	 * Single-use transients (the stream and Connect jobs) are handed to one
	 * caller only, even when two requests read them at once.
	 */
	public function test_claim_transient_is_single_use() {
		set_transient( 'hyve_stream_job_abc', [ 'message' => 'Hi' ], MINUTE_IN_SECONDS );

		$this->assertSame( [ 'message' => 'Hi' ], API::claim_transient( 'hyve_stream_job_abc' ) );
		$this->assertNull( API::claim_transient( 'hyve_stream_job_abc' ) );
		$this->assertNull( API::claim_transient( 'hyve_stream_job_missing' ) );

		set_transient( 'hyve_stream_job_raced', [ 'message' => 'Hi' ], MINUTE_IN_SECONDS );
		$this->lose_claim_race( 'hyve_stream_job_raced' );

		$this->assertNull( API::claim_transient( 'hyve_stream_job_raced' ) );
	}

	/**
	 * A Connect run polled by two requests at once is delivered to one.
	 */
	public function test_connect_run_is_delivered_once_to_parallel_polls() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		remove_all_filters( 'pre_http_request' );

		$body = 'event: job_complete' . "\n" . 'data: ' . wp_json_encode(
			[
				'thread_id' => 'th-1',
				'answered'  => true,
				'reply'     => 'Hello there.',
			]
		) . "\n\n";

		add_filter(
			'pre_http_request',
			function () use ( $body ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => $body,
				];
			}
		);

		$sent  = $this->chat( 'POST', [ 'message' => 'Hi' ] )->get_data();
		$fired = did_action( 'hyve_chat_response' );

		$this->assertSame( 1, preg_match( '/^[A-Za-z0-9]{24}$/', $sent['query_run'] ) );

		$this->lose_claim_race( 'hyve_connect_run_' . $sent['query_run'] );

		$data = $this->poll( $sent );

		$this->assertArrayHasKey( 'error', $data );
		$this->assertSame( $fired, did_action( 'hyve_chat_response' ) );
	}

	/**
	 * A Connect run token passes the route and is served from its transient.
	 */
	public function test_connect_run_token_passes_the_route() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		remove_all_filters( 'pre_http_request' );

		$body = 'event: job_complete' . "\n" . 'data: ' . wp_json_encode(
			[
				'thread_id' => 'th-1',
				'answered'  => true,
				'reply'     => 'Hello there.',
			]
		) . "\n\n";

		add_filter(
			'pre_http_request',
			function () use ( $body ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => $body,
				];
			}
		);

		$sent = $this->chat( 'POST', [ 'message' => 'Hi' ] )->get_data();
		$data = $this->poll( $sent );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertStringContainsString( 'Hello there.', $data['message'] );
	}

	/**
	 * Run ids that would leave `responses/{id}` are refused by the route
	 * before any OpenAI request.
	 *
	 * @dataProvider traversal_run_ids
	 *
	 * @param string $run_id The crafted run id.
	 */
	public function test_route_refuses_run_ids_outside_the_allowed_shape( $run_id ) {
		$response = $this->chat(
			'GET',
			[
				'run_id'    => $run_id,
				'thread_id' => 'conv_visitor',
				'record_id' => 0,
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * Crafted run ids.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function traversal_run_ids() {
		return [
			'parent path'      => [ '../models' ],
			'path and query'   => [ '../files/x?limit=1' ],
			'nested traversal' => [ 'resp_1/../../vector_stores/vs_1' ],
			'encoded slash'    => [ '..%2Fmodels' ],
			'too long'         => [ str_repeat( 'a', 129 ) ],
		];
	}

	/**
	 * The OpenAI client fetches only well-formed response ids, at their own path.
	 */
	public function test_get_response_fetches_only_response_ids() {
		foreach ( [ '../models', '', "resp_1\n", 'resp_1/x', 'resp 1' ] as $bad ) {
			$this->assertWPError( OpenAI::instance()->get_response( $bad ), $bad );
		}

		$this->assertSame( [], $this->requests );

		$this->assertSame( 'resp_run1', OpenAI::instance()->get_response( 'resp_abc_123' )->id );
		$this->assertSame( [ 'GET', 'https://api.openai.com/v1/responses/resp_abc_123' ], $this->requests[0] );
	}

	/**
	 * Another kind of OpenAI object is not taken for a response.
	 */
	public function test_get_response_refuses_other_objects() {
		remove_all_filters( 'pre_http_request' );

		add_filter(
			'pre_http_request',
			function () {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'     => 'vs_1',
							'object' => 'vector_store',
							'status' => 'completed',
						]
					),
				];
			}
		);

		$this->assertWPError( OpenAI::instance()->get_response( 'resp_abc' ) );
	}
}

<?php
/**
 * Test_Chat_Stream_Fallback class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Stream;
use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Chat_Stream_Fallback.
 *
 * When the widget gives up on a stream and falls back to polling, the turn is
 * still recorded once: by the stream when it claims the turn first, and then
 * the fallback serves its reply; otherwise by the fallback.
 */
class Test_Chat_Stream_Fallback extends WP_UnitTestCase {

	/**
	 * Outbound request URLs.
	 *
	 * @var array<int, string>
	 */
	private $requests = [];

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
		} elseif ( isset( $args['method'] ) && 'GET' === $args['method'] ) {
			// A poll of the background run: it has finished.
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
	 * Dispatch a chat request as the visitor.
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
	 * Start a streamed turn and return its token.
	 *
	 * @return string
	 */
	private function start_stream() {
		$token = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'mode'    => 'stream',
			]
		)->get_data()['stream_token'];

		$this->requests = [];

		return $token;
	}

	/**
	 * The widget's fallback after giving up on the stream.
	 *
	 * @param string $token The stream token.
	 *
	 * @return array<string, mixed>
	 */
	private function fall_back( $token ) {
		return $this->chat(
			'POST',
			[
				'message'      => 'How long do refunds take?',
				'thread_id'    => 'conv_visitor',
				'stream_token' => $token,
			]
		)->get_data();
	}

	/**
	 * Poll a run.
	 *
	 * @param string $run_id The run id.
	 *
	 * @return array<string, mixed>
	 */
	private function poll( $run_id ) {
		return $this->chat(
			'GET',
			[
				'run_id'    => $run_id,
				'thread_id' => 'conv_visitor',
				'record_id' => 0,
			]
		)->get_data();
	}

	/**
	 * The reply the stream sent and kept.
	 *
	 * @return array<string, mixed>
	 */
	private function stream_reply() {
		return [
			'success'   => true,
			'message'   => '<p>Refunds take 14 days.</p>',
			'record_id' => 41,
			'thread_id' => 'conv_visitor',
		];
	}

	/**
	 * A stream that recorded the turn first: the fallback answers with the
	 * stream's reply, once, with no new run, recording or hook.
	 */
	public function test_fallback_serves_the_reply_of_a_stream_that_recorded_the_turn() {
		$token = $this->start_stream();

		$this->assertTrue( API::claim_stream_turn( $token, 'conv_visitor' ) );
		API::keep_stream_reply( $token, $this->stream_reply() );

		$this->assertFalse( get_transient( 'hyve_stream_retry_' . $token ) );

		$requests  = did_filter( 'hyve_chat_request' );
		$responses = did_action( 'hyve_chat_response' );

		$sent = $this->fall_back( $token );

		$this->assertSame( $token, $sent['query_run'] );
		$this->assertSame( 'conv_visitor', $sent['thread_id'] );
		$this->assertArrayNotHasKey( 'content', $sent );

		$reply = $this->poll( $token );

		$this->assertSame( 'completed', $reply['status'] );
		$this->assertSame( '<p>Refunds take 14 days.</p>', $reply['message'] );
		$this->assertSame( 41, $reply['record_id'] );

		$this->assertArrayHasKey( 'error', $this->poll( $token ) );
		$this->assertSame( [], $this->requests );
		$this->assertSame( $requests, did_filter( 'hyve_chat_request' ) );
		$this->assertSame( $responses, did_action( 'hyve_chat_response' ) );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
	}

	/**
	 * A fallback that arrives while the stream is still recording waits for its reply.
	 */
	public function test_fallback_waits_for_a_stream_that_is_recording() {
		$token = $this->start_stream();

		$this->assertTrue( API::claim_stream_turn( $token, 'conv_visitor' ) );

		$this->assertSame( $token, $this->fall_back( $token )['query_run'] );
		$this->assertSame( [ 'status' => 'in_progress' ], $this->poll( $token ) );

		API::keep_stream_reply( $token, $this->stream_reply() );

		$this->assertSame( 'completed', $this->poll( $token )['status'] );
	}

	/**
	 * A fallback left waiting for a stream that then failed is told so, and
	 * its next fallback with the token is answered once on the stream's record.
	 */
	public function test_waiting_fallback_for_a_failed_stream_retries_once() {
		$token     = $this->start_stream();
		$record_id = Threads::create_thread(
			'How long do refunds take?',
			[
				'thread_id' => 'conv_visitor',
				'sender'    => 'user',
				'message'   => 'How long do refunds take?',
			]
		);

		$this->assertTrue( API::claim_stream_turn( $token, 'conv_visitor' ) );
		$this->assertSame( $token, $this->fall_back( $token )['query_run'] );

		API::allow_stream_retry( $token, $record_id, 'conv_visitor' );
		API::keep_stream_reply(
			$token,
			[
				'failed'    => true,
				'record_id' => $record_id,
				'thread_id' => 'conv_visitor',
			]
		);

		$reply = $this->poll( $token );

		$this->assertSame( 'stream_failed', $reply['code'] );
		$this->assertArrayNotHasKey( 'status', $reply );

		$sent = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertSame( $record_id, (int) $sent['record_id'] );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertCount( 1, get_post_meta( $record_id, '_hyve_thread_data', true ) );

		$this->requests = [];

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A fallback that claims the turn first answers and records it, and the
	 * stream then records nothing.
	 */
	public function test_fallback_that_claims_first_owns_the_turn() {
		$token = $this->start_stream();

		$sent = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertNotEmpty( $sent['record_id'] );
		$this->assertFalse( API::claim_stream_turn( $token, 'conv_visitor' ) );
		$this->assertFalse( get_transient( 'hyve_stream_reply_' . $token ) );
	}

	/**
	 * A fallback that takes the turn removes the stream's job, so a stream
	 * request arriving after it has nothing to run.
	 */
	public function test_fallback_that_claims_first_cancels_the_stream_job() {
		$token = $this->start_stream();

		$this->assertNotFalse( get_transient( 'hyve_stream_job_' . $token ) );

		// The job is already gone when the turn is claimed, so no stream can
		// take it in between.
		$job_at_claim = 'unclaimed';

		add_action(
			'delete_transient_hyve_stream_turn_' . $token,
			function () use ( $token, &$job_at_claim ) {
				$job_at_claim = get_transient( 'hyve_stream_job_' . $token );
			}
		);

		$this->fall_back( $token );

		$this->assertFalse( $job_at_claim );
		$this->assertFalse( get_transient( 'hyve_stream_job_' . $token ) );
	}

	/**
	 * Without a stored turn marker the setup hands out no stream token, so
	 * the widget sends the turn through the poll flow, which answers and
	 * records it once.
	 */
	public function test_setup_without_a_turn_marker_answers_through_the_poll_flow() {
		global $wpdb;

		$fail_marker = function ( $query ) {
			return false !== strpos( $query, "'_transient_hyve_stream_turn_" ) ? 'SELECT * FROM hyve_no_such_table' : $query;
		};

		add_filter( 'query', $fail_marker );
		$suppressed = $wpdb->suppress_errors();

		$setup = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'mode'    => 'stream',
			]
		)->get_data();

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail_marker );

		$this->assertArrayNotHasKey( 'stream_token', $setup );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hyve\\_stream\\_job\\_%'" ) );
		$this->assertSame( 0, (int) Threads::get_thread_count() );

		$sent = $this->chat( 'POST', [ 'message' => 'How long do refunds take?' ] )->get_data();

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
	}

	/**
	 * A token the site never issued, or one whose stream failed without
	 * recording, gets a normal answer.
	 */
	public function test_fallback_for_a_stream_that_has_not_finished_answers_normally() {
		$this->assertSame( 'resp_run1', $this->fall_back( $this->start_stream() )['query_run'] );
	}

	/**
	 * A token the site never issued starts no run.
	 */
	public function test_fallback_with_an_unknown_token_is_refused() {
		$this->assertArrayHasKey( 'error', $this->fall_back( 'UnknownToken000000000000' ) );
		$this->assertSame( [], $this->requests );
		$this->assertSame( 0, (int) Threads::get_thread_count() );
	}

	/**
	 * Once a token's turn is claimed, a repeated fallback starts no new run:
	 * after a fallback that answered it, and after the stream's reply was served.
	 */
	public function test_repeated_fallback_starts_no_new_run() {
		$token = $this->start_stream();

		$this->assertSame( 'resp_run1', $this->fall_back( $token )['query_run'] );

		$this->requests = [];
		$threads        = (int) Threads::get_thread_count();

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( [], $this->requests );
		$this->assertSame( $threads, (int) Threads::get_thread_count() );

		$served = $this->start_stream();

		API::claim_stream_turn( $served, 'conv_visitor' );
		API::keep_stream_reply( $served, $this->stream_reply() );

		$this->fall_back( $served );
		$this->poll( $served );

		$this->assertArrayHasKey( 'error', $this->fall_back( $served ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A fallback served the stream's reply is not a new request, so the rate
	 * limit the stream setup reached does not withhold an answered turn.
	 */
	public function test_served_fallback_is_not_rate_limited() {
		add_filter(
			'hyve_chat_rate_limits',
			function () {
				return [ MINUTE_IN_SECONDS => 1 ];
			},
			20
		);

		$token = $this->start_stream();

		API::claim_stream_turn( $token, 'conv_visitor' );
		API::keep_stream_reply( $token, $this->stream_reply() );

		$this->assertSame( $token, $this->fall_back( $token )['query_run'] ?? null );
		$this->assertSame( 'completed', $this->poll( $token )['status'] );
	}

	/**
	 * A fallback after a stream that failed and recorded the turn answers it
	 * again on that record, without recording the visitor's message twice.
	 */
	public function test_fallback_after_a_failed_stream_retries_on_its_record() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );
		$this->stream_connect( $token, new WP_Error( 'connect_unavailable', 'Down.' ) );
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->reset_openai();

		$threads   = get_posts(
			[
				'post_type' => 'hyve_threads',
				'fields'    => 'ids',
			]
		);
		$requests  = did_filter( 'hyve_chat_request' );
		$record_id = (int) $threads[0];

		$sent = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertSame( $record_id, (int) $sent['record_id'] );
		$this->assertSame( $requests, did_filter( 'hyve_chat_request' ) );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertCount( 2, get_post_meta( $record_id, '_hyve_thread_data', true ) );

		$this->requests = [];

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A stream that died after it took the turn (its hold expired) leaves
	 * the waiting fallback one retry, which records the visitor's message.
	 */
	public function test_waiting_fallback_for_a_stream_that_died_retries_once() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );
		$this->assertSame( $token, $this->fall_back( $token )['query_run'] );
		$this->assertSame( [ 'status' => 'in_progress' ], $this->poll( $token ) );

		delete_transient( 'hyve_stream_reply_' . $token );

		$this->assertSame( 'stream_failed', $this->poll( $token )['code'] );

		$sent = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertNotEmpty( $sent['record_id'] );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertCount( 1, get_post_meta( (int) $sent['record_id'], '_hyve_thread_data', true ) );

		$this->requests = [];

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A fallback that arrives after a stream died having recorded the
	 * visitor's message retries on that record, without recording it again.
	 */
	public function test_fallback_after_a_stream_died_reuses_its_record() {
		$token     = $this->start_stream();
		$record_id = Threads::create_thread(
			'How long do refunds take?',
			[
				'thread_id' => 'conv_visitor',
				'sender'    => 'user',
				'message'   => 'How long do refunds take?',
			]
		);

		$this->assertIsArray( $this->claim_job( $token ) );
		API::allow_stream_retry( $token, $record_id, 'conv_visitor' );
		delete_transient( 'hyve_stream_reply_' . $token );

		$requests = did_filter( 'hyve_chat_request' );
		$sent     = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );
		$this->assertSame( $record_id, (int) $sent['record_id'] );
		$this->assertSame( $requests, did_filter( 'hyve_chat_request' ) );
		$this->assertCount( 1, get_post_meta( $record_id, '_hyve_thread_data', true ) );
	}

	/**
	 * A reply the provider cut off is not served or recorded as an answer:
	 * the stream records the failure, and the fallback's one retry records
	 * the turn's only reply and fires the reply hook once.
	 */
	public function test_cut_off_stream_reply_is_answered_once_by_the_retry() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );
		$this->assertSame( $token, $this->fall_back( $token )['query_run'] );

		$responses = did_action( 'hyve_chat_response' );

		// What the stream does when OpenAI::stream_response() reports a cut-off reply.
		$failed = new ReflectionMethod( Stream::class, 'record_failed_stream' );
		$failed->setAccessible( true );
		$failed->invoke( new Stream(), $token, 'conv_visitor', null, 'How long do refunds take?', false, 'stream_incomplete', 'Cut off.' );

		$this->assertSame( 'stream_failed', $this->poll( $token )['code'] );

		$sent = $this->fall_back( $token );

		$this->assertSame( 'resp_run1', $sent['query_run'] );

		$reply = $this->poll( 'resp_run1' );

		$this->assertSame( 'completed', $reply['status'] );
		$this->assertSame( $responses + 1, did_action( 'hyve_chat_response' ) );

		$senders = wp_list_pluck( get_post_meta( (int) $sent['record_id'], '_hyve_thread_data', true ), 'sender' );

		$this->assertSame( 1, count( array_keys( $senders, 'user', true ) ) );
		$this->assertSame( 1, count( array_keys( $senders, 'bot', true ) ) );
		$this->assertSame( 1, (int) Threads::get_thread_count() );

		$this->requests = [];

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A streamed reply that ends before `response.completed` is an error.
	 */
	public function test_stream_response_reports_a_cut_off_reply() {
		$delta = 'data: ' . wp_json_encode(
			[
				'type'  => 'response.output_text.delta',
				'delta' => '{"response":"Refunds',
			]
		) . "\n\n";
		$done  = 'data: ' . wp_json_encode(
			[
				'type'     => 'response.completed',
				'response' => [ 'id' => 'resp_1' ],
			]
		) . "\n\n";

		$cut_off = $this->stream_from( $delta );

		$this->assertWPError( $cut_off );
		$this->assertSame( 'stream_incomplete', $cut_off->get_error_code() );
		$this->assertSame( '{"response":"Refunds', $this->stream_from( $delta . $done )['text'] );
	}

	/**
	 * Run OpenAI::stream_response() against a recorded SSE body.
	 *
	 * @param string $body The SSE body.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function stream_from( $body ) {
		// The client requests `<base>responses`, here a temporary file.
		$base_url = trailingslashit( get_temp_dir() ) . 'hyve-sse-' . wp_generate_password( 8, false ) . '-';

		file_put_contents( $base_url . 'responses', $body ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$base = new ReflectionProperty( OpenAI::class, 'base_url' );
		$base->setAccessible( true );
		$original = $base->getValue();
		$base->setValue( null, 'file://' . $base_url );

		try {
			$result = OpenAI::instance()->stream_response( [], 'conv_visitor', '__return_null' );
		} finally {
			$base->setValue( null, $original );
			wp_delete_file( $base_url . 'responses' );
		}

		return $result;
	}

	/**
	 * A stream that dies in a reply listener has already kept its reply, so
	 * the waiting fallback is served it, not a retry that answers again.
	 */
	public function test_stream_that_dies_in_a_reply_listener_is_not_answered_again() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );
		$this->assertSame( $token, $this->fall_back( $token )['query_run'] );

		$listener = function () {
			throw new RuntimeException( 'Listener died.' );
		};

		add_action( 'hyve_chat_response', $listener );

		try {
			$this->stream_connect(
				$token,
				[
					'thread_id' => 'conv_visitor',
					'answered'  => true,
					'reply'     => '<p>Refunds take 14 days.</p>',
				]
			);
			$this->fail( 'The listener should have ended the stream.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Listener died.', $e->getMessage() );
		} finally {
			remove_action( 'hyve_chat_response', $listener );
			update_option(
				'hyve_settings',
				[
					'ai_mode' => Hyve_Connect::MODE_SELF,
					'api_key' => 'sk-test',
				]
			);
			$this->reset_openai();
		}

		$reply = $this->poll( $token );

		$this->assertSame( 'completed', $reply['status'] );
		$this->assertStringContainsString( 'Refunds take 14 days.', $reply['message'] );
		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( 0, $this->model_runs() );
	}

	/**
	 * A stream that dies in a later `hyve_chat_request` listener, after the
	 * visitor's message is stored, leaves its retry that record: the retry
	 * stores the message no second time, on the reply and failure paths.
	 */
	public function test_stream_that_dies_after_storing_the_message_is_retried_on_its_record() {
		$results = [
			'reply'   => [
				'thread_id' => 'conv_visitor',
				'answered'  => true,
				'reply'     => '<p>Refunds take 14 days.</p>',
			],
			'failure' => new WP_Error( 'connect_unavailable', 'Down.' ),
		];

		foreach ( $results as $path => $result ) {
			$token = $this->start_stream();

			$this->assertIsArray( $this->claim_job( $token ), $path );

			$listener = function () {
				throw new RuntimeException( 'Listener died.' );
			};

			add_filter( 'hyve_chat_request', $listener, 20 );

			try {
				$this->stream_connect( $token, $result );
				$this->fail( 'The listener should have ended the stream.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'Listener died.', $e->getMessage(), $path );
			} finally {
				remove_filter( 'hyve_chat_request', $listener, 20 );
				update_option(
					'hyve_settings',
					[
						'ai_mode' => Hyve_Connect::MODE_SELF,
						'api_key' => 'sk-test',
					]
				);
				$this->reset_openai();
			}

			$threads = get_posts(
				[
					'post_type' => 'hyve_threads',
					'fields'    => 'ids',
				]
			);

			$this->assertCount( 1, $threads, $path );

			// The stream's hold expires.
			delete_transient( 'hyve_stream_reply_' . $token );

			$sent = $this->fall_back( $token );

			$this->assertSame( 'resp_run1', $sent['query_run'], $path );
			$this->assertSame( (int) $threads[0], (int) $sent['record_id'], $path );
			$this->assertSame( 1, (int) Threads::get_thread_count(), $path );

			$senders = wp_list_pluck( get_post_meta( (int) $threads[0], '_hyve_thread_data', true ), 'sender' );

			$this->assertSame( 1, count( array_keys( $senders, 'user', true ) ), $path );

			wp_delete_post( (int) $threads[0], true );
		}
	}

	/**
	 * A Connect first turn whose stream died after storing the message is
	 * retried in the stream's conversation: the platform gets its id, and
	 * the message and the retry's reply share one record.
	 */
	public function test_connect_first_turn_retry_stays_in_the_stream_conversation() {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );
		remove_all_filters( 'pre_http_request' );

		$platform_threads = [];

		// The platform starts a conversation when the request names none.
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$platform_threads ) {
				$payload = json_decode( (string) $args['body'], true );
				$thread  = ! empty( $payload['thread_id'] ) ? $payload['thread_id'] : 'th-platform-new';

				if ( false !== strpos( $url, Hyve_Connect::SLUG_CHAT ) ) {
					$platform_threads[] = isset( $payload['thread_id'] ) ? $payload['thread_id'] : null;
				}

				return [
					'response' => [ 'code' => 200 ],
					'body'     => 'event: job_complete' . "\n" . 'data: ' . wp_json_encode(
						[
							'thread_id' => $thread,
							'answered'  => true,
							'reply'     => 'Refunds take 14 days.',
						]
					) . "\n\n",
				];
			},
			10,
			3
		);

		$setup = $this->chat(
			'POST',
			[
				'message' => 'How long do refunds take?',
				'mode'    => 'stream',
			]
		)->get_data();
		$token = $setup['stream_token'];

		$this->assertEmpty( $setup['thread_id'] );
		$this->assertIsArray( $this->claim_job( $token ) );

		$listener = function () {
			throw new RuntimeException( 'Listener died.' );
		};

		add_filter( 'hyve_chat_request', $listener, 20 );

		try {
			$this->stream_connect(
				$token,
				[
					'thread_id' => 'th-stream',
					'answered'  => true,
					'reply'     => '<p>Refunds take 14 days.</p>',
				]
			);
			$this->fail( 'The listener should have ended the stream.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Listener died.', $e->getMessage() );
		} finally {
			remove_filter( 'hyve_chat_request', $listener, 20 );
		}

		// The stream's hold expires, and the first-turn widget falls back with no conversation.
		delete_transient( 'hyve_stream_reply_' . $token );

		$sent = $this->chat(
			'POST',
			[
				'message'      => 'How long do refunds take?',
				'stream_token' => $token,
			]
		)->get_data();

		$this->assertSame( 'th-stream', $sent['thread_id'] );
		$this->assertSame( [ 'th-stream' ], $platform_threads );

		$reply = $this->chat(
			'GET',
			[
				'run_id'    => $sent['query_run'],
				'thread_id' => $sent['thread_id'],
				'record_id' => $sent['record_id'],
			]
		)->get_data();

		$this->assertSame( 'Refunds take 14 days.', wp_strip_all_tags( $reply['message'] ) );
		$this->assertSame( 1, (int) Threads::get_thread_count() );

		$senders = wp_list_pluck( get_post_meta( (int) $sent['record_id'], '_hyve_thread_data', true ), 'sender' );

		$this->assertSame( [ 'user', 'bot' ], array_values( $senders ) );
	}

	/**
	 * A stream whose reply could not be stored for the fallback still answers
	 * the turn once: the fallback is refused rather than retried, and the
	 * turn has one bot reply and one reply hook.
	 */
	public function test_reply_that_could_not_be_stored_is_not_answered_again() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );

		$blocked = function ( $value, $old_value ) {
			return $old_value;
		};

		$option    = '_transient_hyve_stream_reply_' . $token;
		$responses = did_action( 'hyve_chat_response' );

		add_filter( 'pre_update_option_' . $option, $blocked, 10, 2 );
		$this->stream_connect(
			$token,
			[
				'thread_id' => 'conv_visitor',
				'answered'  => true,
				'reply'     => '<p>Refunds take 14 days.</p>',
			]
		);
		remove_filter( 'pre_update_option_' . $option, $blocked, 10 );
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->reset_openai();

		// The stream's hold expires.
		delete_transient( 'hyve_stream_reply_' . $token );

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( 0, $this->model_runs() );
		$this->assertSame( $responses + 1, did_action( 'hyve_chat_response' ) );

		$threads = get_posts(
			[
				'post_type' => 'hyve_threads',
				'fields'    => 'ids',
			]
		);
		$senders = wp_list_pluck( get_post_meta( (int) $threads[0], '_hyve_thread_data', true ), 'sender' );

		$this->assertSame( [ 'user', 'bot' ], array_values( $senders ) );
	}

	/**
	 * A served streamed turn is never retried, even when the stream failed
	 * to remove its retry mark.
	 */
	public function test_served_turn_is_not_retried_when_its_mark_survived() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );

		API::keep_stream_reply( $token, $this->stream_reply() );

		// The stream ended before its cleanup, or the delete failed.
		API::allow_stream_retry( $token, 41, 'conv_visitor' );

		$this->assertSame( 'completed', $this->poll( $token )['status'] );

		$this->requests = [];

		$this->assertArrayHasKey( 'error', $this->fall_back( $token ) );
		$this->assertSame( 0, $this->model_runs() );
	}

	/**
	 * A fallback that overlaps the poll serving a stream's reply starts no
	 * run, even when the stream's retry mark survived its cleanup.
	 */
	public function test_fallback_overlapping_the_serving_poll_starts_no_run() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );

		API::keep_stream_reply( $token, $this->stream_reply() );
		API::allow_stream_retry( $token, 41, 'conv_visitor' );

		$overlap = null;

		add_action(
			'deleted_transient',
			function ( $transient ) use ( $token, &$overlap ) {
				if ( null === $overlap && 'hyve_stream_reply_' . $token === $transient ) {
					$overlap = $this->fall_back( $token );
				}
			}
		);

		$this->assertSame( 'completed', $this->poll( $token )['status'] );
		$this->assertArrayHasKey( 'error', $overlap );
		$this->assertSame( 0, $this->model_runs() );
	}

	/**
	 * Write a stream's state the way another request does: straight to the
	 * database, past this request's option cache.
	 *
	 * @param string $name  The transient name.
	 * @param mixed  $value The value.
	 */
	private function write_from_another_request( $name, $value ) {
		global $wpdb;

		$rows = [
			'_transient_timeout_' . $name => time() + 3 * MINUTE_IN_SECONDS,
			'_transient_' . $name         => maybe_serialize( $value ),
		];

		foreach ( $rows as $option => $stored ) {
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->options,
				[
					'option_name'  => $option,
					'option_value' => $stored,
					'autoload'     => 'off',
				]
			);
		}
	}

	/**
	 * A fallback that read the turn's state before the stream took the turn
	 * decides from the state as stored after its own claim fails: it waits
	 * for the stream instead of refusing the visitor or running the model.
	 */
	public function test_fallback_decides_from_state_stored_after_its_claim_fails() {
		global $wpdb;

		$token = $this->start_stream();

		// The stream takes the turn between the fallback's first read and its claim.
		add_action(
			'deleted_transient',
			function ( $transient ) use ( $token, $wpdb ) {
				if ( 'hyve_stream_job_' . $token !== $transient ) {
					return;
				}

				$wpdb->delete( $wpdb->options, [ 'option_name' => '_transient_hyve_stream_turn_' . $token ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$this->write_from_another_request(
					'hyve_stream_reply_' . $token,
					[
						'thread_id' => 'conv_visitor',
						'data'      => null,
					]
				);
				$this->write_from_another_request(
					'hyve_stream_retry_' . $token,
					[
						'record_id' => null,
						'thread_id' => 'conv_visitor',
					]
				);
			}
		);

		$sent = $this->fall_back( $token );

		$this->assertSame( $token, $sent['query_run'] ?? $sent );
		$this->assertSame( 0, $this->model_runs() );

		// The stream's retry mark is still its own.
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", '_transient_hyve_stream_retry_' . $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * A failed Connect first turn retried after the site switched to
	 * self-hosted records its reply on the stream's record.
	 */
	public function test_retry_after_a_mode_switch_records_the_reply_on_the_stream_record() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );
		$this->stream_connect( $token, new WP_Error( 'connect_unavailable', 'Down.' ), '' );

		// The site switches back to self-hosted before the widget falls back.
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);
		$this->reset_openai();

		$sent = $this->chat(
			'POST',
			[
				'message'      => 'Hello?',
				'stream_token' => $token,
			]
		)->get_data();

		$this->assertSame( 'resp_run1', $sent['query_run'] );

		$reply = $this->chat(
			'GET',
			[
				'run_id'    => $sent['query_run'],
				'thread_id' => $sent['thread_id'],
				'record_id' => $sent['record_id'],
			]
		)->get_data();

		$this->assertSame( 'completed', $reply['status'] );
		$this->assertSame( 1, (int) Threads::get_thread_count() );

		$senders = wp_list_pluck( get_post_meta( (int) $sent['record_id'], '_hyve_thread_data', true ), 'sender' );

		$this->assertSame( [ 'user', 'event', 'bot' ], array_values( $senders ) );
	}

	/**
	 * A stream token must have a token's shape.
	 */
	public function test_stream_token_shape() {
		$response = $this->chat(
			'POST',
			[
				'message'      => 'Hi',
				'stream_token' => '../x',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * Run the Connect stream for a turn against a faked platform result.
	 *
	 * @param string $turn      The turn token.
	 * @param mixed  $result    The platform's terminal result, or a WP_Error.
	 * @param string $thread_id The job's conversation id ('' on a first turn).
	 *
	 * @return string The SSE frames sent.
	 */
	private function stream_connect( $turn, $result, $thread_id = 'th-1' ) {
		update_option( 'hyve_settings', [ 'ai_mode' => Hyve_Connect::MODE_CONNECT ] );

		$client = new class() extends Hyve_Connect {
			/**
			 * The faked terminal result.
			 *
			 * @var mixed
			 */
			public $result;

			/**
			 * Return the faked result.
			 *
			 * @param array<string, mixed> $payload  Ignored.
			 * @param callable             $on_event Ignored.
			 *
			 * @return mixed
			 */
			public function stream_chat( $payload, $on_event ) {
				return $this->result;
			}
		};

		$client->result = $result;

		$property = new ReflectionProperty( Hyve_Connect::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $client );

		$events = '';

		ob_start(
			function ( $buffer ) use ( &$events ) {
				$events .= $buffer;

				return '';
			}
		);

		$stream = new ReflectionMethod( Stream::class, 'stream_connect' );
		$stream->setAccessible( true );

		try {
			$stream->invoke( new Stream(), $turn, 'Hello?', $thread_id, null, false, Main::get_settings(), 'No answer.' );
		} finally {
			ob_end_clean();
			$property->setValue( null, null );
		}

		return $events;
	}

	/**
	 * Take a stream's job and turn, as the stream request does before it
	 * calls a model.
	 *
	 * @param string $token The stream token.
	 *
	 * @return array<string, mixed>|null
	 */
	private function claim_job( $token ) {
		$claim = new ReflectionMethod( Stream::class, 'claim_job' );
		$claim->setAccessible( true );

		return $claim->invoke( new Stream(), $token );
	}

	/**
	 * Count the model runs among the recorded requests.
	 *
	 * @return int
	 */
	private function model_runs() {
		return count(
			array_filter(
				$this->requests,
				function ( $url ) {
					return false !== strpos( $url, '/responses' );
				}
			)
		);
	}

	/**
	 * A fallback that arrives while the stream's model request runs starts
	 * no run of its own, on either provider, and is served the stream's reply.
	 */
	public function test_fallback_during_a_running_stream_starts_no_run() {
		foreach ( [ Hyve_Connect::MODE_SELF, Hyve_Connect::MODE_CONNECT ] as $mode ) {
			$token = $this->start_stream();

			$this->assertIsArray( $this->claim_job( $token ) );

			update_option(
				'hyve_settings',
				[
					'ai_mode' => $mode,
					'api_key' => 'sk-test',
				]
			);
			$this->reset_openai();

			$this->assertSame( $token, $this->fall_back( $token )['query_run'], $mode );
			$this->assertSame( [ 'status' => 'in_progress' ], $this->poll( $token ) );
			$this->assertSame( [], $this->requests, $mode );

			API::keep_stream_reply( $token, $this->stream_reply() );

			$this->assertSame( 'completed', $this->poll( $token )['status'] );

			update_option(
				'hyve_settings',
				[
					'ai_mode' => Hyve_Connect::MODE_SELF,
					'api_key' => 'sk-test',
				]
			);
			$this->reset_openai();
		}
	}

	/**
	 * A stream that took its job just before the fallback took the turn
	 * runs no model: one model run answers the turn.
	 */
	public function test_stream_that_lost_the_turn_after_taking_its_job_runs_no_model() {
		$token     = $this->start_stream();
		$fell_back = false;

		add_action(
			'deleted_transient',
			function ( $transient ) use ( $token, &$fell_back ) {
				if ( ! $fell_back && 'hyve_stream_job_' . $token === $transient ) {
					$fell_back = true;
					$this->fall_back( $token );
				}
			}
		);

		$this->assertNull( $this->claim_job( $token ) );
		$this->assertTrue( $fell_back );
		$this->assertSame( 1, $this->model_runs() );
		$this->assertFalse( get_transient( 'hyve_stream_reply_' . $token ) );
	}

	/**
	 * A stream request after the fallback took the turn has no job to run.
	 */
	public function test_stream_after_the_fallback_has_no_job() {
		$token = $this->start_stream();

		$this->fall_back( $token );

		$this->assertNull( $this->claim_job( $token ) );
	}

	/**
	 * A stream renews its in-progress mark, so a waiting fallback keeps
	 * waiting through a long turn but not after the stream stopped.
	 */
	public function test_stream_turn_hold_is_renewed() {
		$token = $this->start_stream();

		$this->assertIsArray( $this->claim_job( $token ) );

		$timeout = (int) get_option( '_transient_timeout_hyve_stream_reply_' . $token );

		$this->assertGreaterThan( time() + 2 * MINUTE_IN_SECONDS, $timeout );
		$this->assertLessThanOrEqual( time() + 3 * MINUTE_IN_SECONDS, $timeout );

		update_option( '_transient_timeout_hyve_stream_reply_' . $token, time() + 5 );
		API::hold_stream_turn( $token, 'conv_visitor' );

		$this->assertGreaterThan( time() + 2 * MINUTE_IN_SECONDS, (int) get_option( '_transient_timeout_hyve_stream_reply_' . $token ) );
	}

	/**
	 * The Connect stream, which owns its turn, records it and keeps the reply.
	 */
	public function test_connect_stream_records_its_turn() {
		$answer = [
			'thread_id' => 'th-1',
			'answered'  => true,
			'reply'     => '<p>Hi</p>',
		];

		set_transient( 'hyve_stream_turn_TurnOwnedByStream0000000', 1, HOUR_IN_SECONDS );
		API::claim_stream_turn( 'TurnOwnedByStream0000000', 'th-1' );

		$this->assertStringContainsString( 'event: done', $this->stream_connect( 'TurnOwnedByStream0000000', $answer ) );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertIsArray( get_transient( 'hyve_stream_reply_TurnOwnedByStream0000000' )['data'] );
	}

	/**
	 * A failed Connect stream records the failure once and keeps the marker
	 * the widget's fallback retries on.
	 */
	public function test_connect_stream_error_records_the_turn_once() {
		set_transient( 'hyve_stream_turn_TurnWithError00000000000', 1, HOUR_IN_SECONDS );
		API::claim_stream_turn( 'TurnWithError00000000000', 'th-1' );

		$events = $this->stream_connect( 'TurnWithError00000000000', new WP_Error( 'connect_unavailable', 'Down.' ) );

		$this->assertStringContainsString( 'event: error', $events );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertTrue( get_transient( 'hyve_stream_reply_TurnWithError00000000000' )['data']['failed'] );
	}

	/**
	 * A Connect stream ending on the site's fallback message (an empty knowledge
	 * base) records its failure once and keeps that reply.
	 */
	public function test_connect_stream_fallback_message_records_once() {
		set_transient( 'hyve_stream_turn_KbUnavailableOwned000000', 1, HOUR_IN_SECONDS );
		API::claim_stream_turn( 'KbUnavailableOwned000000', 'th-1' );

		$events = $this->stream_connect( 'KbUnavailableOwned000000', new WP_Error( 'kb_unavailable', 'Purged.' ) );

		$this->assertStringContainsString( 'event: done', $events );
		$this->assertSame( 1, (int) Threads::get_thread_count() );
		$this->assertSame( 'No answer.', get_transient( 'hyve_stream_reply_KbUnavailableOwned000000' )['data']['message'] );
	}

	/**
	 * A stream whose turn is claimed by a parallel stream request records
	 * once: only one claim wins.
	 */
	public function test_turn_is_claimed_once() {
		$token = $this->start_stream();

		$this->assertTrue( API::claim_stream_turn( $token, 'conv_visitor' ) );
		$this->assertFalse( API::claim_stream_turn( $token, 'conv_visitor' ) );
	}
}

<?php
/**
 * Streaming chat endpoint.
 *
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\OpenAI;

/**
 * Streams a chat reply over Server-Sent Events.
 *
 * Real streaming cannot go through the WP REST API (it buffers the whole
 * response), so the reply is delivered from a custom admin-ajax endpoint that
 * proxies OpenAI's stream: browser <-> WordPress <-> OpenAI. The widget falls
 * back to the REST poll flow when a host buffers or cannot stream.
 */
class Stream {
	/**
	 * Nonce action for the streaming endpoint.
	 *
	 * @var string
	 */
	public const NONCE_ACTION = 'hyve_stream';

	/**
	 * AJAX action that renews the widget's nonces.
	 *
	 * @var string
	 */
	public const REFRESH_ACTION = 'hyve_refresh_nonce';

	/**
	 * Find the byte offset where the JSON `response` field's value begins.
	 *
	 * @param string $buffer The JSON text received so far.
	 *
	 * @return int|null Offset just after the opening quote, or null if not begun.
	 */
	public static function find_response_value_start( $buffer ) {
		if ( ! preg_match( '/"response"\s*:\s*"/', $buffer, $match, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		return $match[0][1] + strlen( $match[0][0] );
	}

	/**
	 * Decode the JSON `response` string value from a (possibly incomplete) buffer.
	 *
	 * Any incomplete trailing escape / surrogate / UTF-8 sequence is held back so
	 * the result is always valid, whole-character UTF-8. Decoding is delegated to
	 * json_decode so every escape - including surrogate-pair emoji - is handled
	 * correctly and identically to the final authoritative decode.
	 *
	 * @param string $buffer The JSON text received so far.
	 * @param int    $start  Offset of the value (from find_response_value_start()).
	 *
	 * @return string Decoded response text so far (may be empty).
	 */
	public static function decode_response_value( $buffer, $start ) {
		$len = strlen( $buffer );
		$i   = $start;
		$end = $len;

		// Find the end of the string value: the first unescaped quote, else EOF.
		while ( $i < $len ) {
			if ( '\\' === $buffer[ $i ] ) {
				$i += 2;
				continue;
			}

			if ( '"' === $buffer[ $i ] ) {
				$end = $i;
				break;
			}

			++$i;
		}

		$raw = self::trim_incomplete_escape( substr( $buffer, $start, $end - $start ) );

		$decoded = json_decode( '"' . $raw . '"' );

		// Drop trailing bytes that form an incomplete UTF-8 sequence, then retry.
		$guard = 0;
		while ( ! is_string( $decoded ) && '' !== $raw && $guard < 4 ) {
			$raw     = substr( $raw, 0, -1 );
			$decoded = json_decode( '"' . $raw . '"' );
			++$guard;
		}

		return is_string( $decoded ) ? $decoded : '';
	}

	/**
	 * Remove an incomplete trailing escape from a raw (still-escaped) JSON string
	 * value so it can be safely wrapped in quotes and decoded.
	 *
	 * @param string $raw Raw escaped value.
	 *
	 * @return string
	 */
	private static function trim_incomplete_escape( $raw ) {
		// A trailing lone (odd-count) backslash is a half-written escape.
		$backslashes = 0;
		$j           = strlen( $raw ) - 1;

		while ( $j >= 0 && '\\' === $raw[ $j ] ) {
			++$backslashes;
			--$j;
		}

		if ( 1 === $backslashes % 2 ) {
			$raw = substr( $raw, 0, -1 );
		}

		// An incomplete \uXXXX (fewer than 4 hex digits).
		$raw = (string) preg_replace( '/\\\\u[0-9a-fA-F]{0,3}$/', '', $raw );

		// A lone high surrogate (\uD800-\uDBFF) still awaiting its low surrogate.
		$raw = (string) preg_replace( '/\\\\u[dD][89abAB][0-9a-fA-F]{2}$/', '', $raw );

		return $raw;
	}

	/**
	 * Decode the `response` field value from a (possibly incomplete) JSON buffer.
	 *
	 * @param string $buffer The JSON text received so far.
	 *
	 * @return string|null Decoded response text so far, or null if not started.
	 */
	public static function extract_partial_response( $buffer ) {
		$start = self::find_response_value_start( $buffer );

		return null === $start ? null : self::decode_response_value( $buffer, $start );
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_ajax_hyve_stream', [ $this, 'stream' ] );
		add_action( 'wp_ajax_nopriv_hyve_stream', [ $this, 'stream' ] );
		add_action( 'wp_ajax_' . self::REFRESH_ACTION, [ $this, 'refresh_nonce' ] );
		add_action( 'wp_ajax_nopriv_' . self::REFRESH_ACTION, [ $this, 'refresh_nonce' ] );
	}

	/**
	 * Hand the widget fresh REST and stream nonces.
	 *
	 * Cached pages can outlive the nonces they embed, and core's `rest-nonce`
	 * renewal is for logged-in users only. admin-ajax sends no-cache headers,
	 * and POST only keeps the reply out of URL-keyed caches.
	 *
	 * @return void
	 */
	public function refresh_nonce() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_send_json_error( null, 405 );
		}

		wp_send_json(
			[
				'rest'   => wp_create_nonce( 'wp_rest' ),
				'stream' => wp_create_nonce( self::NONCE_ACTION ),
			]
		);
	}

	/**
	 * Take a stream job and its turn, so only one request runs a model for
	 * the turn. Null when the job is gone, or when the widget's poll fallback
	 * took the turn after this request took the job.
	 *
	 * @param string $token The stream token.
	 *
	 * @return array<string, mixed>|null
	 */
	private function claim_job( $token ) {
		// Consumed so it cannot be replayed, even by a parallel request.
		$job = '' !== $token ? API::claim_transient( 'hyve_stream_job_' . $token ) : null;

		if ( ! is_array( $job ) ) {
			return null;
		}

		// '' for a job queued before turns were claimed, which runs as before.
		$turn      = ! empty( $job['turn'] ) ? $token : '';
		$thread_id = isset( $job['thread_id'] ) ? (string) $job['thread_id'] : '';

		return API::claim_stream_turn( $turn, $thread_id ) ? $job : null;
	}

	/**
	 * Handle the streaming request.
	 *
	 * @return void
	 */
	public function stream() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$nonce = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

		// Validate before opening the stream, so no SSE headers or buffer teardown
		// happen for an invalid/unauthorized request. A non-200 response makes the
		// client fall back to the poll flow.
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			status_header( 403 );
			exit;
		}

		$job = $this->claim_job( $token );

		if ( ! is_array( $job ) ) {
			status_header( 410 );
			exit;
		}

		// The turn is this request's to answer now: finish it even when the
		// widget stops waiting, so its poll fallback is served this reply.
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}

		$thread_id       = isset( $job['thread_id'] ) ? $job['thread_id'] : '';
		$record_id       = isset( $job['record_id'] ) ? $job['record_id'] : null;
		$message         = isset( $job['message'] ) ? $job['message'] : '';
		$context         = isset( $job['context'] ) ? $job['context'] : '';
		$is_test         = ! empty( $job['is_test'] );
		$source_post_ids = isset( $job['source_post_ids'] ) ? $job['source_post_ids'] : [];
		$page            = isset( $job['page'] ) && is_array( $job['page'] ) ? $job['page'] : null;
		$debug           = isset( $job['debug'] ) && is_array( $job['debug'] ) ? $job['debug'] : [];
		// The claimed turn; '' for a job queued before turns were claimed.
		$turn = ! empty( $job['turn'] ) ? $token : '';

		Main::add_labels_to_default_settings();
		$settings        = Main::get_settings();
		$default_message = isset( $settings['default_message'] ) ? $settings['default_message'] : '';

		$this->open_stream();

		if ( Hyve_Connect::is_active() ) {
			$this->stream_connect( $turn, $message, $thread_id, $record_id, $is_test, $settings, $default_message, $page, $debug );
			exit;
		}

		$items = OpenAI::build_chat_items( $context, $message );

		$this->send_event( 'status', [ 'state' => 'thinking' ] );

		$raw         = '';
		$sent        = 0;
		$value_start = null;

		$on_delta = function ( $delta ) use ( &$raw, &$sent, &$value_start ) {
			$raw .= $delta;

			if ( null === $value_start ) {
				$value_start = self::find_response_value_start( $raw );

				if ( null === $value_start ) {
					return;
				}
			}

			$current = self::decode_response_value( $raw, $value_start );

			if ( strlen( $current ) > $sent ) {
				$this->send_event( 'delta', [ 'text' => substr( $current, $sent ) ] );
				$sent = strlen( $current );
			}
		};

		$result      = null;
		$cancelled   = false;
		$used_tools  = false;
		$tool_rounds = 0;
		$usage_in    = 0;
		$usage_out   = 0;
		$has_usage   = false;

		for ( $i = 0; ; $i++ ) {
			$raw         = '';
			$sent        = 0;
			$value_start = null;

			if ( 0 < $i ) {
				API::hold_stream_turn( $turn, $thread_id );
			}

			$result = OpenAI::instance()->stream_response( $items, $thread_id, $on_delta );

			if ( is_wp_error( $result ) ) {
				$this->record_failed_stream( $turn, $thread_id, $record_id, $message, $is_test, (string) $result->get_error_code(), $result->get_error_message() );
				$this->send_event( 'error', [ 'message' => $result->get_error_message() ] );
				exit;
			}

			// Renewed again for the tool round or the recording that follows.
			API::hold_stream_turn( $turn, $thread_id );

			// Sum usage across tool round-trips so the recorded trace reflects
			// the whole turn, not only the closing response.
			$run_usage = API::normalize_usage( isset( $result['usage'] ) ? $result['usage'] : null );

			if ( null !== $run_usage ) {
				$has_usage  = true;
				$usage_in  += $run_usage['input'];
				$usage_out += $run_usage['output'];
			}

			$tool_calls = $result['tool_calls'];

			if ( empty( $tool_calls ) || $cancelled ) {
				break;
			}

			$outputs = null;

			if ( $i < OpenAI::MAX_TOOL_ITERATIONS ) {
				/**
				 * Execute the model's tool calls and return function_call_output
				 * items to feed back on the next turn. Lite attaches no handler.
				 *
				 * @param array|null $outputs    Continuation items, or null when unhandled.
				 * @param array      $tool_calls The requested calls (call_id, name, arguments).
				 */
				$outputs = apply_filters( 'hyve_execute_tool_calls', null, $tool_calls );
			}

			if ( ! is_array( $outputs ) || empty( $outputs ) ) {
				$outputs   = OpenAI::abort_tool_calls( $tool_calls );
				$cancelled = true;

				if ( empty( $outputs ) ) {
					break;
				}

				add_filter( 'hyve_create_response_params', [ OpenAI::class, 'suppress_tools' ], 100 );
			}

			$this->send_event( 'status', [ 'state' => 'tool' ] );

			$used_tools = true;
			++$tool_rounds;
			$items = $outputs;
		}

		if ( $cancelled ) {
			remove_filter( 'hyve_create_response_params', [ OpenAI::class, 'suppress_tools' ], 100 );
		}

		// Authoritative result: interpret the complete JSON exactly as the poll
		// flow (get_chat) does, so the recorded message and the shown reply match.
		$interpreted = OpenAI::interpret_chat_payload( $result['text'], $default_message );

		if ( $interpreted['decoded'] ) {
			$payload  = $interpreted['payload'];
			$answered = $interpreted['answered'];
			$final    = $interpreted['final'];
		} else {
			// The completed reply is not valid JSON. Keep whatever was already
			// streamed rather than wiping the visible answer back to the
			// default message.
			$partial = self::extract_partial_response( $result['text'] );

			if ( null !== $partial && '' !== trim( $partial ) ) {
				$answered = true;
				$final    = $partial;
				$payload  = [
					'success'  => true,
					'response' => $partial,
				];
			} else {
				$answered = false;
				$final    = esc_html( $default_message );
				$payload  = [
					'success'  => false,
					'response' => '',
				];
			}
		}

		// Source links cite the knowledge-base chunks behind an answer; a
		// tool-driven reply is grounded in the tool result instead, so citing
		// whatever chunks happened to match the question would mislead.
		if ( $answered && ! $used_tools && ! empty( $settings['show_source_link'] ) ) {
			$final = API::instance()->maybe_append_source_link( $final, $source_post_ids );
		}

		// Record the turn once, now that the reply has landed: the user message
		// (hyve_chat_request) then the reply (hyve_chat_response), preserving the
		// poll flow's contract so logging and analytics are unaffected. Test chats
		// from the admin live preview are never recorded.
		if ( ! $is_test ) {
			$record_id = $this->record_request(
				$turn,
				$thread_id,
				function () use ( $thread_id, $record_id, $message ) {
					return apply_filters( 'hyve_chat_request', $thread_id, $record_id, $message );
				}
			);
		}

		$data = [
			'success'   => $answered,
			'message'   => $final,
			'record_id' => $record_id ? $record_id : null,
			'thread_id' => $thread_id,
		];

		// Let extensions attach extra reply data (e.g. follow-up suggestions or a
		// skill list) to the terminal event. Shared with the poll flow (get_chat)
		// so both paths surface the same data to the widget. A filter that returns
		// a non-array is ignored so it cannot corrupt the done frame.
		$reply = apply_filters( 'hyve_chat_reply_data', $data, $payload, $answered );

		if ( is_array( $reply ) ) {
			$data = $reply;
		}

		// Carry the filtered display/success back so the recorded turn matches
		// what the visitor saw (a skill turn may have been promoted to answered).
		if ( isset( $data['display'] ) ) {
			$payload['display'] = $data['display'];
		}

		if ( isset( $data['success'] ) ) {
			$payload['success'] = $data['success'];
		}

		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			$data['message'] = OpenAI::sanitize_chat_response( $data['message'] );
			$final           = $data['message'];
		}

		$extra = [
			'mode'       => 'self_hosted',
			'transport'  => 'stream',
			'tools_used' => $used_tools,
		];

		if ( 0 < $tool_rounds ) {
			$extra['tool_iterations'] = $tool_rounds;
		}

		if ( $cancelled ) {
			$extra['tools_aborted'] = true;
		}

		if ( $has_usage ) {
			$extra['usage'] = [
				'input'  => $usage_in,
				'output' => $usage_out,
			];
		}

		$payload['debug'] = API::finalize_chat_debug( $debug, $extra, $payload );

		// Kept before the reply hook, so a request that dies in a listener
		// leaves its fallback this reply, not a retry that answers again.
		API::keep_stream_reply( $turn, $data );

		if ( ! $is_test ) {
			do_action( 'hyve_chat_response', $result['id'], $thread_id, $message, $record_id, $payload, $final );
		}

		$this->send_event( 'done', $data );

		exit;
	}

	/**
	 * Relay a Hyve Connect chat turn to the browser.
	 *
	 * The platform streams clean `delta` events (and a `sources` event), which
	 * are forwarded as-is; the terminal `job_complete` carries the raw pieces
	 * from which the plugin assembles the final reply, owning presentation
	 * (default_message on unanswered, source links) exactly as self-hosted.
	 *
	 * @param string                    $token           Stream turn token ('' when the job predates turn claims).
	 * @param string                    $message         Visitor message.
	 * @param string                    $thread_id       Thread id (empty starts a conversation).
	 * @param int|null                  $record_id       Existing conversation record.
	 * @param bool                      $is_test         Admin live-preview chat (not recorded).
	 * @param array<string, mixed>      $settings        Plugin settings.
	 * @param string                    $default_message Fallback shown when the model cannot answer.
	 * @param array<string, mixed>|null $page            Current page payload (see Page_Context::payload()).
	 * @param array<string, mixed>      $debug           Debug trace collected when the turn was prepared.
	 *
	 * @return void
	 */
	private function stream_connect( $token, $message, $thread_id, $record_id, $is_test, $settings, $default_message, $page = null, $debug = [] ) {
		$sources = [];

		$on_event = function ( $event, $data ) use ( &$sources ) {
			if ( 'delta' === $event ) {
				$this->send_event( 'delta', [ 'text' => isset( $data['text'] ) ? $data['text'] : '' ] );
			} elseif ( 'sources' === $event && isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$sources = $data['items'];
			} elseif ( 'status' === $event ) {
				$this->send_event( 'status', is_array( $data ) ? $data : [] );
			}
			// kb_state is informational here; the terminal event drives the outcome.
		};

		$payload = [
			'message'   => $message,
			'thread_id' => '' !== $thread_id ? $thread_id : null,
			'settings'  => Hyve_Connect::chat_settings( $settings ),
			'stream'    => true,
		];

		if ( ! empty( $page ) ) {
			$payload['page'] = $page;
		}

		$result = Hyve_Connect::instance()->stream_chat( $payload, $on_event );

		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();

			// An empty/purged KB is visitor-facing parity with self-hosted: show
			// the site's default_message rather than an error.
			if ( is_string( $error_code ) && false !== strpos( $error_code, 'kb_unavailable' ) ) {
				$this->finish_failed_turn( $token, $thread_id, $record_id, $message, $is_test, (string) $error_code, $result->get_error_message(), esc_html( $default_message ) );
			} else {
				$this->record_failed_stream( $token, $thread_id, $record_id, $message, $is_test, (string) $error_code, $result->get_error_message() );
				$this->send_event( 'error', [ 'message' => Hyve_Connect::visitor_message() ] );
			}

			return;
		}

		// The platform found nothing to answer from (the local count was stale).
		if ( API::connect_kb_empty( $result ) ) {
			$this->finish_failed_turn( $token, $thread_id, $record_id, $message, $is_test, 'kb_empty', '', esc_html( $default_message ) );

			return;
		}

		$resolved = API::instance()->connect_reply_final( $result, $settings, esc_html( $default_message ) );
		$answered = $resolved['answered'];
		$reply    = $resolved['reply'];
		$final    = $resolved['final'];
		$thread   = isset( $result['thread_id'] ) ? $result['thread_id'] : $thread_id;

		$payload = [
			'success'  => $answered,
			'response' => $reply,
		];

		if ( $answered && ! empty( $result['follow_ups'] ) && is_array( $result['follow_ups'] ) ) {
			$payload['follow_ups'] = $result['follow_ups'];
		}

		// Platform-detected signals; folded into the payload so the generic
		// actions mapper (hyve_chat_reply_data) turns each into an action.
		if ( isset( $result['signals'] ) && is_array( $result['signals'] ) ) {
			foreach ( $result['signals'] as $type => $value ) {
				if ( $value ) {
					$payload[ $type ] = true;
				}
			}
		}

		if ( ! $is_test ) {
			$record_id = $this->record_request(
				$token,
				$thread,
				function () use ( $thread, $record_id, $message ) {
					return apply_filters( 'hyve_chat_request', $thread, $record_id, $message );
				}
			);
		}

		$data = [
			'success'   => $answered,
			'message'   => $final,
			'record_id' => $record_id ? $record_id : null,
			'thread_id' => $thread,
		];

		$reply = apply_filters( 'hyve_chat_reply_data', $data, $payload, $answered );

		if ( is_array( $reply ) ) {
			$data = $reply;
		}

		// Carry the filtered display/success back so the recorded turn matches
		// what the visitor saw (a skill turn may have been promoted to answered).
		if ( isset( $data['display'] ) ) {
			$payload['display'] = $data['display'];
		}

		if ( isset( $data['success'] ) ) {
			$payload['success'] = $data['success'];
		}

		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			$data['message'] = OpenAI::sanitize_chat_response( $data['message'] );
			$final           = $data['message'];
		}

		$payload['debug'] = API::finalize_chat_debug(
			array_merge( $debug, API::instance()->connect_debug( $result ) ),
			[
				'mode'      => 'connect',
				'transport' => 'stream',
			],
			$payload
		);

		// Kept before the reply hook, so a request that dies in a listener
		// leaves its fallback this reply, not a retry that answers again.
		API::keep_stream_reply( $token, $data );

		if ( ! $is_test ) {
			API::cache_question_vector( $message, isset( $result['question_embedding'] ) ? $result['question_embedding'] : null );

			do_action( 'hyve_chat_response', $thread, $thread, $message, $record_id, $payload, $final );
		}

		$this->send_event( 'done', $data );
	}

	/**
	 * Run a step that stores the visitor's message through
	 * `hyve_chat_request`, and save the record for a retry as soon as Threads
	 * stores it (priority 10). A retry after a later listener ends the
	 * request then reuses the record instead of storing the message again.
	 *
	 * @param string   $token     Stream turn token.
	 * @param string   $thread_id The conversation the message is stored under.
	 * @param callable $record    Stores the message and returns its record.
	 *
	 * @return mixed The record.
	 */
	private function record_request( $token, $thread_id, $record ) {
		$track = static function ( $record_id ) use ( $token, $thread_id ) {
			API::allow_stream_retry( $token, $record_id, $thread_id );

			return $record_id;
		};

		add_filter( 'hyve_chat_request', $track, 11 );

		try {
			$record_id = $record();
		} finally {
			remove_filter( 'hyve_chat_request', $track, 11 );
		}

		// A later listener may have changed the record.
		API::allow_stream_retry( $token, $record_id, $thread_id );

		return $record_id;
	}

	/**
	 * Record a failed stream's turn. A poll fallback retries it once on the
	 * same record instead of recording the message again; without one (the
	 * connection ended after text arrived) the turn is still recorded.
	 *
	 * @param string   $token     Stream turn token.
	 * @param string   $thread_id Thread id.
	 * @param int|null $record_id Existing conversation record.
	 * @param string   $message   Visitor message.
	 * @param bool     $is_test   Admin live-preview chat (not recorded).
	 * @param string   $code      The failure code.
	 * @param string   $detail    The failure detail.
	 *
	 * @return void
	 */
	private function record_failed_stream( $token, $thread_id, $record_id, $message, $is_test, $code, $detail ) {
		$recorded = $this->record_request(
			$token,
			$thread_id,
			function () use ( $thread_id, $record_id, $message, $is_test, $code, $detail ) {
				return API::instance()->record_chat_failure( $thread_id, $record_id, $message, $is_test, $code, $detail );
			}
		);

		API::keep_stream_reply(
			$token,
			[
				'failed'    => true,
				'record_id' => $recorded,
				'thread_id' => $thread_id,
			]
		);
	}

	/**
	 * Close a streamed turn that ends with the site's fallback message instead
	 * of a reply: record the failure once and send it as the reply.
	 *
	 * @param string   $token     Stream turn token.
	 * @param string   $thread_id Thread id.
	 * @param int|null $record_id Existing conversation record.
	 * @param string   $message   Visitor message.
	 * @param bool     $is_test   Admin live-preview chat (not recorded).
	 * @param string   $code      The failure code.
	 * @param string   $detail    The failure detail.
	 * @param string   $fallback  The escaped fallback message shown instead.
	 *
	 * @return void
	 */
	private function finish_failed_turn( $token, $thread_id, $record_id, $message, $is_test, $code, $detail, $fallback ) {
		$data = [
			'success'   => false,
			'message'   => $fallback,
			'record_id' => $record_id ? $record_id : null,
		];

		if ( 'kb_empty' === $code ) {
			$data['code'] = 'kb_empty';
		}

		API::keep_stream_reply( $token, $data );
		API::instance()->record_chat_failure( $thread_id, $record_id, $message, $is_test, $code, $detail );

		$this->send_event( 'done', $data );
	}

	/**
	 * Send the SSE headers, disable buffering and emit an initial comment so the
	 * client can quickly detect whether the pipe is flushable.
	 *
	 * @return void
	 */
	private function open_stream() {
		// Streaming can outlast the default execution limit; lift it so long
		// replies are not cut off. Discouraged on managed hosts (where it is a
		// no-op) but required for self-hosted streaming, and guarded so a
		// disabled function is skipped rather than silenced.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit
		}

		// Stop the host from gzip-buffering the stream. ini_set fails silently
		// when the directive is locked, so no error suppression is needed.
		ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		// Disable output buffering by closing any active buffers (output_buffering
		// itself is PHP_INI_PERDIR and cannot be changed at runtime).
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		header( 'Content-Type: text/event-stream; charset=utf-8' );
		header( 'Cache-Control: no-cache, no-transform' );
		header( 'Connection: keep-alive' );
		header( 'X-Accel-Buffering: no' );

		echo ': connected' . "\n\n";
		$this->flush();
	}

	/**
	 * Emit a named SSE event with a JSON payload.
	 *
	 * @param string               $event Event name.
	 * @param array<string, mixed> $data  Payload.
	 *
	 * @return void
	 */
	private function send_event( $event, $data ) {
		// SSE is delivered as text/event-stream, not HTML: the event name is an
		// internal constant and the payload is JSON-encoded, so HTML escaping
		// would corrupt the frame and does not apply here.
		echo 'event: ' . $event . "\n" . 'data: ' . wp_json_encode( $data ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->flush();
	}

	/**
	 * Flush output to the client.
	 *
	 * @return void
	 */
	private function flush() {
		if ( ob_get_level() > 0 ) {
			ob_flush();
		}

		flush();
	}
}

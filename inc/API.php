<?php
/**
 * API class.
 *
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

use ThemeIsle\HyveLite\Main;
use ThemeIsle\HyveLite\BaseAPI;
use ThemeIsle\HyveLite\Cosine_Similarity;
use ThemeIsle\HyveLite\Qdrant_API;
use ThemeIsle\HyveLite\OpenAI;

/**
 * API class.
 *
 * @phpstan-type Candidate array{key: string, post_id: int, title: string, content: string, tokens: int, score: float|null, lexical: float|null}
 * @phpstan-type FusedCandidate array{key: string, post_id: int, title: string, content: string, tokens: int, score: float|null, lexical: float|null, fused: float}
 * @phpstan-type KeywordCoverage array{terms: int, matches: array<string, int>}
 * @phpstan-type RetrievalStats array{version: int, keyword_query: string, vector_backend: string|null, vector_limit: int|null, keyword_limit: int|null, vector_floor: float|null, vector_above_floor: int|null, vector_within_cutoff: int|null, vector_top_score: float|null, vector_cutoff: float|null, keyword_hits: int|null, keyword_within_cutoff: int|null, keyword_matching_hits: int|null, scored_used: int|null, used: int|null, keyword_term_count: int|null, keyword_matched_terms: int|null, keyword_coverage: float|null}
 */
class API extends BaseAPI {

	/**
	 * The single instance of the class.
	 *
	 * @var API
	 */
	private static $instance = null;

	/**
	 * Source post IDs from the last knowledge base search, ordered by relevance
	 * (highest score first) and de-duplicated per source.
	 *
	 * Used to optionally append source links to the chat response.
	 *
	 * @var array<int, int|string>
	 */
	private $source_post_ids = [];

	/**
	 * Retrieval trace of the last knowledge base search: one row per chunk that
	 * made it into the model context (source post ID, title, score, tokens).
	 *
	 * Recorded with the bot message in the conversation history so an answer —
	 * or a refusal — can be debugged after the fact.
	 *
	 * @since 2.1.0
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $retrieval_trace = [];

	/**
	 * The scores the last search gave each candidate, keyed by candidate_key().
	 * Qdrant points carry no row id, so the content stands in.
	 *
	 * @var array<string, array{score: float|null, lexical: float|null}>
	 */
	private $chunk_scores = [];

	/**
	 * How the last search built its context: `similarity` for the scored
	 * search, `kb_full_context` when the whole knowledge base fit the budget.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	private $retrieval_mode = 'similarity';

	/**
	 * What each stage of the last search kept (`retrieval_stats`). The
	 * platform records the same fields; null means the stage did not run.
	 *
	 * @since 2.1.0
	 *
	 * @var RetrievalStats|null
	 */
	private $retrieval_stats = null;

	/**
	 * The Connect lease a running disconnect holds (renewed by a long import).
	 *
	 * @var string
	 */
	private $connect_lease = '';

	/**
	 * Debug information collected while preparing the current chat turn (the
	 * retrieval query, threshold and matched chunks), attached to the recorded
	 * bot message so the history shows what led to the reply.
	 *
	 * @since 2.1.0
	 *
	 * @var array<string, mixed>
	 */
	private $chat_debug = [];

	/**
	 * Whether the last retrieval query was rewritten from the visitor's message.
	 *
	 * @since 2.1.0
	 *
	 * @var bool
	 */
	private $query_rewritten = false;

	/**
	 * The thread record of a retried streamed turn whose stream already
	 * recorded the visitor's message, so the message is not recorded again.
	 *
	 * @since 2.1.0
	 *
	 * @var int|null
	 */
	private $retry_record = null;

	/**
	 * A rewritten message longer than this many words, or this many characters,
	 * is searched with its own wording ahead of the rewrite, so a condensing
	 * rewrite cannot drop its details. Mirrors the platform's
	 * RetrievalQuery::LONG_WORDS and LONG_CHARS.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	const REWRITE_LONG_WORDS = 12;

	/**
	 * See REWRITE_LONG_WORDS.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	const REWRITE_LONG_CHARS = 300;

	/**
	 * The longest chat message accepted, in characters, unless filtered.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const MAX_MESSAGE_LENGTH = 4000;

	/**
	 * The longest conversation id accepted from a chat request. Ids are
	 * minted by OpenAI or the platform, which accepts at most 64.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const MAX_ID_LENGTH = 128;

	/**
	 * The longest page URL kept from a chat request; a longer one is dropped.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const MAX_PAGE_URL_LENGTH = 2048;

	/**
	 * Transient prefix for a poll run waiting to be delivered.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	private const PENDING_RUN_PREFIX = 'hyve_run_';

	/**
	 * Transient prefix for the right to record a streamed turn, claimed by
	 * the stream or by the widget's poll fallback, whichever comes first.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	private const STREAM_TURN_PREFIX = 'hyve_stream_turn_';

	/**
	 * Transient prefix for a streamed turn's reply, kept for a poll fallback
	 * that arrives after the stream recorded the turn.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	private const STREAM_REPLY_PREFIX = 'hyve_stream_reply_';

	/**
	 * Transient prefix for the one retry a poll fallback gets when the stream
	 * that claimed its turn stored no complete reply.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	private const STREAM_RETRY_PREFIX = 'hyve_stream_retry_';

	/**
	 * Ensures only one instance of the class is loaded.
	 *
	 * @return API An instance of the class.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct();

		$this->register_route();
		$this->register_filters();
	}

	/**
	 * Register hooks and actions.
	 *
	 * @return void
	 */
	private function register_route() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register filters.
	 *
	 * @return void
	 */
	private function register_filters() {
		add_filter(
			'hyve_search_knowledge_base',
			function ( $result, $message_vector, $similarity_score_threshold, $max_tokens ) {
				$result = $this->search_knowledge_base( $message_vector, $similarity_score_threshold, $max_tokens );

				return $result;
			},
			10,
			4 
		);
	}

	/**
	 * Register REST API route
	 *
	 * @return void
	 */
	public function register_routes() {
		$namespace = $this->get_endpoint();
		if ( '' === $namespace || '0' === $namespace ) {
			return;
		}

		$routes = [
			'settings'          => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'get_settings' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'args'     => [
						'data' => [
							'required'          => true,
							'type'              => 'object',
							'validate_callback' => function ( $param ) {
								return is_array( $param );
							},
						],
					],
					'callback' => [ $this, 'update_settings' ],
				],
			],
			'data'              => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'args'     => [
						'offset' => [
							'required' => false,
							'type'     => 'integer',
							'default'  => 0,
						],
						'type'   => [
							'required' => false,
							'type'     => 'string',
							'default'  => 'any',
						],
						'search' => [
							'required' => false,
							'type'     => 'string',
						],
						'status' => [
							'required' => false,
							'type'     => 'string',
						],
						'tax'    => [
							'required' => false,
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
						],
					],
					'callback' => [ $this, 'get_data' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'args'     => [
						'action' => [
							'required' => false,
							'type'     => 'string',
						],
						'data'   => [
							'required' => true,
							'type'     => 'object',
						],
					],
					'callback' => [ $this, 'add_data' ],
				],
				[
					'methods'  => \WP_REST_Server::DELETABLE,
					'args'     => [
						'id' => [
							'required' => true,
							'type'     => 'integer',
						],
					],
					'callback' => [ $this, 'delete_data' ],
				],
			],
			'data/enqueue'      => [
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'args'     => [
						'ids' => [
							'required' => true,
							'type'     => 'array',
							'items'    => [ 'type' => 'integer' ],
						],
					],
					'callback' => [ $this, 'enqueue_data' ],
				],
			],
			'filters'           => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'args'     => [
						'type' => [
							'required' => false,
							'type'     => 'string',
							'default'  => 'any',
						],
					],
					'callback' => [ $this, 'get_filters' ],
				],
			],
			'data/counts'       => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'get_data_counts' ],
				],
			],
			'stats'             => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'get_stats' ],
				],
			],
			'threads'           => [
				[
					'methods'             => \WP_REST_Server::READABLE,
					'args'                => [
						'offset' => [
							'required' => false,
							'type'     => 'integer',
							'default'  => 0,
						],
					],
					'callback'            => [ $this, 'get_threads' ],
					'permission_callback' => function () {
						return current_user_can( 'hyve_read_messages' );
					},
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'args'                => [
						'id' => [
							'required' => true,
							'type'     => 'integer',
						],
					],
					'callback'            => [ $this, 'delete_thread' ],
					'permission_callback' => function () {
						return current_user_can( 'hyve_manage_messages' );
					},
				],
			],
			'qdrant'            => [
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'qdrant_status' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'qdrant_deactivate' ],
					'args'     => [
						'force' => [
							'type'    => 'boolean',
							'default' => false,
						],
					],
				],
			],
			'connect'           => [
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'connect_disconnect' ],
					'args'     => [
						'mode' => [
							'type' => 'string',
							'enum' => [ 'import', 'clear' ],
						],
					],
				],
			],
			'connect/reconcile' => [
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'connect_reconcile' ],
				],
			],
			'chat'              => [
				[
					'methods'             => \WP_REST_Server::READABLE,
					'args'                => [
						'run_id'    => [
							'required' => true,
							'type'     => 'string',
							'pattern'  => OpenAI::RUN_ID_PATTERN,
						],
						'thread_id' => [
							'required'  => true,
							'type'      => 'string',
							'maxLength' => self::MAX_ID_LENGTH,
						],
						'record_id' => [
							'required'          => true,
							'type'              => [
								'string',
								'integer',
							],
							'sanitize_callback' => [ $this, 'sanitize_chat_record' ],
						],
						'message'   => [
							'required' => false,
							'type'     => 'string',
						],
						'is_test'   => [
							'required' => false,
							'type'     => 'boolean',
						],
					],
					'callback'            => [ $this, 'get_chat' ],
					'permission_callback' => function ( $request ) {
						$nonce = $request->get_header( 'x_wp_nonce' );
						return wp_verify_nonce( $nonce, 'wp_rest' );
					},
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'args'                => [
						'message'      => [
							'required' => false,
							'type'     => 'string',
						],
						'thread_id'    => [
							'required'  => false,
							'type'      => 'string',
							'maxLength' => self::MAX_ID_LENGTH,
						],
						'record_id'    => [
							'required'          => false,
							'type'              => [
								'string',
								'integer',
							],
							'sanitize_callback' => [ $this, 'sanitize_chat_record' ],
						],
						'is_test'      => [
							'required' => false,
							'type'     => 'boolean',
						],
						'mode'         => [
							'required' => false,
							'type'     => 'string',
							'enum'     => [ 'stream', 'background' ],
						],
						'page_url'     => [
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => [ $this, 'sanitize_page_url' ],
						],
						'stream_token' => [
							'required' => false,
							'type'     => 'string',
							'pattern'  => OpenAI::RUN_ID_PATTERN,
						],
					],
					'callback'            => [ $this, 'send_chat' ],
					'permission_callback' => function ( $request ) {
						$nonce = $request->get_header( 'x_wp_nonce' );
						return wp_verify_nonce( $nonce, 'wp_rest' );
					},
				],
			],
		];

		foreach ( $routes as $route => $args ) {
			foreach ( $args as $key => $arg ) {
				if ( ! isset( $args[ $key ]['permission_callback'] ) ) {
					$args[ $key ]['permission_callback'] = function () {
						return current_user_can( 'manage_options' );
					};
				}
			}

			register_rest_route( $namespace, '/' . $route, $args );
		}
	}

	/**
	 * Sanitize the chat routes' `record_id` down to a thread the caller owns.
	 *
	 * The chat routes are public, so a foreign record ID is dropped here, before
	 * any handler can read or append to another visitor's conversation.
	 *
	 * @param mixed                                  $value   The raw record ID.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * @param string                                 $param   Parameter name.
	 *
	 * @return int<0, max>|\WP_Error The owned thread post ID, 0 when not owned.
	 */
	public function sanitize_chat_record( $value, $request, $param ) {
		$value = rest_parse_request_arg( $value, $request, $param );

		if ( is_wp_error( $value ) ) {
			return $value;
		}

		return Threads::resolve_record( $value, $request->get_param( 'thread_id' ) );
	}

	/**
	 * Drop a page URL too long to be a real one, so it is neither stored nor resolved.
	 *
	 * @param mixed $value The raw page URL.
	 *
	 * @return string
	 */
	public function sanitize_page_url( $value ) {
		return is_string( $value ) && strlen( $value ) <= self::MAX_PAGE_URL_LENGTH ? $value : '';
	}

	/**
	 * Get settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_settings() {
		Main::add_labels_to_default_settings();
		$settings = Main::get_settings();
		return rest_ensure_response( $settings );
	}

	/**
	 * Update settings.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function update_settings( $request ) {
		$data     = $request->get_param( 'data' );
		$settings = Main::get_settings();
		$updated  = [];

		foreach ( $data as $key => $datum ) {
			if ( ! array_key_exists( $key, $settings ) || $settings[ $key ] === $datum ) {
				continue;
			}

			$updated[ $key ] = $datum;
		}

		if ( empty( $updated ) ) {
			return $this->settings_response( [ 'success' => __( 'Settings are already up to date.', 'hyve-lite' ) ] );
		}

		$validation = apply_filters(
			'hyve_settings_validation',
			[
				'ai_mode'                    => [
					'validate' => function ( $value ) {
						return in_array( $value, [ Hyve_Connect::MODE_CONNECT, Hyve_Connect::MODE_SELF ], true );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'api_key'                    => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'qdrant_api_key'             => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'qdrant_endpoint'            => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_url',
				],
				'display_mode'               => [
					'validate' => function ( $value ) {
						return in_array( $value, [ 'all', 'include', 'exclude', 'manual' ], true );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'display_rules'              => [
					'validate' => function ( $value ) {
						return is_array( $value );
					},
					'sanitize' => function ( $value ) {
						if ( ! is_array( $value ) ) {
							return [];
						}

						$rules = [];

						foreach ( $value as $rule ) {
							if ( ! is_array( $rule ) || empty( $rule['path'] ) ) {
								continue;
							}

							$operator = ( isset( $rule['operator'] ) && 'matches' === $rule['operator'] ) ? 'matches' : 'contains';

							$rules[] = [
								'path'     => sanitize_text_field( $rule['path'] ),
								'operator' => $operator,
							];
						}

						return $rules;
					},
				],
				'welcome_message'            => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'default_message'            => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'chat_model'                 => [
					'validate' => function ( $value ) {
						return is_string( $value );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'similarity_score_threshold' => [
					'validate' => function ( $value ) {
						return is_numeric( $value );
					},
					'sanitize' => 'floatval',
				],
				'post_row_addon_enabled'     => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => 'rest_sanitize_boolean',
				],
				'sound_enabled'              => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => 'rest_sanitize_boolean',
				],
				'show_timestamp'             => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => 'rest_sanitize_boolean',
				],
				'privacy_notice_enabled'     => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => 'rest_sanitize_boolean',
				],
				'chat_position'              => [
					'validate' => function ( $value ) {
						return in_array( $value, [ 'left', 'right' ], true );
					},
					'sanitize' => 'sanitize_text_field',
				],
				'show_source_link'           => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => 'rest_sanitize_boolean',
				],
				'telemetry_enabled'          => [
					'validate' => function ( $value ) {
						return is_bool( $value );
					},
					'sanitize' => function ( $value ) {
						return boolval( $value );
					},
				],
			]
		);

		foreach ( $updated as $key => $value ) {
			if ( ! isset( $validation[ $key ] ) ) {
				unset( $updated[ $key ], $settings[ $key ] );
				continue;
			}

			if ( ! $validation[ $key ]['validate']( $value ) ) {
				return $this->settings_response(
					[
						// translators: %s: option key.
						'error' => sprintf( __( 'Invalid value: %s', 'hyve-lite' ), $key ),
					]
				);
			}

			$updated[ $key ] = $validation[ $key ]['sanitize']( $value );
		}

		// The mode this save resolves to: any incoming ai_mode wins, else the
		// stored one (get_settings always provides a default). Capture the prior
		// mode too so we can detect a switch into Connect after the save lands.
		$prev_mode = isset( $settings['ai_mode'] ) ? $settings['ai_mode'] : Hyve_Connect::MODE_SELF;
		$mode      = isset( $updated['ai_mode'] ) ? $updated['ai_mode'] : $settings['ai_mode'];

		// Qdrant and Hyve Connect are mutually exclusive; refuse the switch
		// while Qdrant is still active. Disconnect Qdrant first.
		if ( Hyve_Connect::MODE_CONNECT === $mode && Qdrant_API::is_active() ) {
			return $this->settings_response(
				[
					'error' => __( 'Disconnect Qdrant before enabling Hyve Connect.', 'hyve-lite' ),
				]
			);
		}

		if ( Hyve_Connect::MODE_SELF === $mode && Hyve_Connect::MODE_CONNECT === $prev_mode ) {
			return $this->settings_response(
				[
					'error' => __( 'Use the Disconnect option to leave Hyve Connect.', 'hyve-lite' ),
				]
			);
		}

		$api_warning   = '';
		$api_key_error = null;
		$key_validated = false;

		foreach ( $updated as $key => $value ) {
			$settings[ $key ] = $value;

			// Connect mode runs on hosted AI, so there is no OpenAI key to validate.
			if ( 'api_key' === $key && ! empty( $value ) && Hyve_Connect::MODE_SELF === $mode ) {
				$openai = new OpenAI( $value );

				// Validate against the embeddings endpoint. Suppress automatic
				// persistence: the dashboard notice is reconciled after the save
				// actually lands, so it can never reflect a key that was not
				// stored. See Codeinwp/hyve#149.
				$validation    = $openai->set_error_persistence( false )->create_embeddings( 'Test connection.' );
				$key_validated = true;

				if ( is_wp_error( $validation ) && $this->is_auth_error( $validation->get_error_code() ) ) {
					// The key itself is invalid — block the save.
					return $this->settings_response( [ 'error' => $this->get_error_message( $validation ) ] );
				}

				if ( is_wp_error( $validation ) ) {
					// The key is well-formed but the account is rate-limited or
					// has no credits (new, unfunded accounts return a 429). Save
					// the key but warn; the notice is recorded after the save.
					$api_warning   = $this->get_error_message( $validation );
					$api_key_error = $validation;
				}
			}

			if ( 'telemetry_enabled' === $key ) {
				update_option( 'hyve_lite_logger_flag', boolval( $value ) ? 'yes' : 'no' );
			}
		}

		$connect_qdrant = Hyve_Connect::MODE_SELF === $mode && ( ! empty( $updated['qdrant_api_key'] ) || ! empty( $updated['qdrant_endpoint'] ) );

		if ( $connect_qdrant && ( empty( $settings['qdrant_api_key'] ) || empty( $settings['qdrant_endpoint'] ) ) ) {
			return $this->settings_response( [ 'error' => __( 'Both the Qdrant API key and the endpoint are required to connect.', 'hyve-lite' ) ] );
		}

		// Scheme, host and port only, checked before any request and on every
		// save, as a later disconnect uses the stored value (Codeinwp/hyve#413).
		if ( $connect_qdrant || ! empty( $updated['qdrant_endpoint'] ) ) {
			$endpoint = Qdrant_Endpoint::normalize( $settings['qdrant_endpoint'] );

			$allowed = is_wp_error( $endpoint ) ? true : Qdrant_Endpoint::check_address( $endpoint );

			if ( is_wp_error( $allowed ) ) {
				$endpoint = $allowed;
			}

			if ( is_wp_error( $endpoint ) ) {
				return $this->settings_response( [ 'error' => $endpoint->get_error_message() ] );
			}

			$settings['qdrant_endpoint'] = $endpoint;
		}

		if ( $connect_qdrant ) {
			$qdrant = new Qdrant_API( $settings['qdrant_api_key'], $settings['qdrant_endpoint'] );
			$init   = $qdrant->init();

			if ( is_wp_error( $init ) ) {
				return $this->settings_response( [ 'error' => $this->get_error_message( $init ) ] );
			}
		}

		// A save with Connect on holds the Connect lease until it is stored, so
		// a disconnect can't land between its checks and its write.
		$lease = null;

		if ( Hyve_Connect::MODE_CONNECT === $mode ) {
			$lease = DB_Table::connect_lease();

			if ( false === $lease ) {
				return $this->settings_response( [ 'error' => __( 'Another change to Hyve Connect is being saved. Try again in a moment.', 'hyve-lite' ) ] );
			}
		}

		try {
			// A Clear landed after this request read the settings: saving them
			// would turn Connect back on.
			if ( Hyve_Connect::MODE_CONNECT === $prev_mode ) {
				wp_cache_delete( 'hyve_settings', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$stored = get_option( 'hyve_settings', [] );
				// An unstored mode comes from the defaults, as in get_settings().
				$stored = wp_parse_args( is_array( $stored ) ? $stored : [], Main::get_default_settings() );

				if ( Hyve_Connect::MODE_CONNECT !== $stored['ai_mode'] ) {
					return $this->settings_response( [ 'error' => __( 'Hyve Connect was turned off while you were saving. Reload the page and try again.', 'hyve-lite' ) ] );
				}
			}

			// A hosted copy an earlier disconnect could not delete goes first, or
			// chat would serve content removed while self-hosted.
			$hosted_wiped = false;

			if ( Hyve_Connect::MODE_CONNECT === $mode && $this->table->connect_wipe_pending() ) {
				$wiped = $this->table->connect_wipe_held();

				if ( is_wp_error( $wiped ) ) {
					return $this->settings_response(
						[
							'error' => $this->connect_is_unreachable( $wiped )
								? __( "Your previous hosted knowledge base still has to be deleted, and Hyve Connect can't be reached to do it. Try again in a few minutes.", 'hyve-lite' )
								: Hyve_Connect::user_message( $wiped ),
						]
					);
				}

				$hosted_wiped = true;
			}

			if ( ! Encryption::has_key_changed() && ! Encryption::ensure_key_check() ) {
				return $this->settings_response( [ 'error' => __( 'Unable to prepare encryption for connection credentials.', 'hyve-lite' ) ] );
			}

			if ( ! Main::save_settings( $settings ) ) {
				return $this->settings_response( [ 'error' => __( 'Unable to encrypt connection credentials.', 'hyve-lite' ) ] );
			}

			Encryption::maybe_reset_key_check();

			// Switching into Connect: push any existing self-hosted content up to the
			// platform so the site does not start with an empty hosted KB. Runs on a
			// cron batch; fresh/empty sites are a no-op.
			if ( Hyve_Connect::MODE_CONNECT === $mode && ( Hyve_Connect::MODE_CONNECT !== $prev_mode || $hosted_wiped ) ) {
				Hyve_Connect::flush_stats();
				$this->table->connect_start_sync();
			}

			// Reconcile the dashboard service-error notice with the key that was just
			// saved — only now that the save has actually landed (no earlier exit can
			// leave a notice for an unsaved key). Clear any stale notice first, then
			// re-record one for the new key when its error is actionable (a no-op for
			// transient codes such as rate limits). See Codeinwp/hyve#149.
			if ( $key_validated ) {
				delete_option( OpenAI::ERROR_OPTION_KEY );

				if ( null !== $api_key_error ) {
					OpenAI::instance()->save_service_error( $api_key_error );
				}
			}

			if ( ! empty( $api_warning ) ) {
				return $this->settings_response( [ 'warning' => $api_warning ] );
			}

			return $this->settings_response( [ 'success' => __( 'Settings updated.', 'hyve-lite' ) ] );
		} finally {
			if ( is_string( $lease ) ) {
				Lease::release( DB_Table::CONNECT_WIPE_LOCK, $lease );
			}
		}
	}

	/**
	 * Build a settings REST response carrying the current service errors.
	 *
	 * Returning the freshly-computed service errors lets the dashboard notice
	 * update immediately after a save, without a page reload. See Codeinwp/hyve#200.
	 *
	 * @param array<string, mixed> $payload The response payload.
	 *
	 * @return \WP_REST_Response
	 */
	private function settings_response( $payload ) {
		$options = apply_filters( 'hyve_options_data', [] );

		$payload['serviceErrors'] = ( is_array( $options ) && isset( $options['serviceErrors'] ) ) ? $options['serviceErrors'] : [];

		return rest_ensure_response( $payload );
	}

	/**
	 * Whether an error code means the API key itself is invalid.
	 *
	 * These block a key from being saved. Account-level problems (no credits,
	 * billing, rate limits) do not: the key is valid, the account just needs
	 * attention, so we save it and warn instead of blocking. See Codeinwp/hyve#149.
	 *
	 * @param int|string $code The error code.
	 *
	 * @return bool
	 */
	private function is_auth_error( $code ) {
		return in_array( $code, OpenAI::AUTH_ERROR_CODES, true );
	}

	/**
	 * Get the visibility of a post for the Knowledge Base UI.
	 *
	 * Content added to the Knowledge Base is surfaced to any chat visitor
	 * regardless of the post's original visibility, so the admin UI flags
	 * restricted content.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string One of 'public', 'private' or 'password'.
	 */
	private function get_post_visibility( $post_id ) {
		if ( 'private' === get_post_status( $post_id ) ) {
			return 'private';
		}

		if ( '' !== get_post_field( 'post_password', $post_id ) ) {
			return 'password';
		}

		return 'public';
	}

	/**
	 * Get data.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_data( $request ) {
		Ingestion_Queue::instance()->watchdog();
		$args = [
			'post_type'   => $request->get_param( 'type' ),
			'post_status' => [ 'publish', 'private' ],
			'fields'      => 'ids',
			'offset'      => $request->get_param( 'offset' ),
			'meta_query'  => [
				[
					'key'     => '_hyve_added',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => '_hyve_moderation_failed',
					'compare' => 'NOT EXISTS',
				],
			],
		];

		$search = $request->get_param( 'search' );

		if ( ! empty( $search ) ) {
			$args['s']              = $search;
			$args['search_columns'] = [ 'post_title' ];
		}

		$status = $request->get_param( 'status' );

		if ( 'included' === $status ) {
			$args['meta_query'] = [
				'relation' => 'AND',
				[
					'key'     => '_hyve_added',
					'value'   => '1',
					'compare' => '=',
				],
				[
					'key'     => '_hyve_moderation_failed',
					'compare' => 'NOT EXISTS',
				],
			];
		}

		if ( 'pending' === $status ) {
			$args['meta_query'] = [
				'relation' => 'AND',
				[
					'key'     => '_hyve_needs_update',
					'value'   => '1',
					'compare' => '=',
				],
				[
					'key'     => '_hyve_moderation_failed',
					'compare' => 'NOT EXISTS',
				],
			];
		}

		if ( 'moderation' === $status ) {
			$args['meta_query'] = [
				[
					'key'     => '_hyve_moderation_failed',
					'value'   => '1',
					'compare' => '=',
				],
			];
		}

		// The unified "Indexed content" listing includes the plugin-owned sources,
		// so a site without Pro can still see and remove them. hyve_docs must
		// be named explicitly: it is exclude_from_search, which `any` skips.
		if ( in_array( $status, [ 'included', 'pending', 'moderation' ], true ) && in_array( $request->get_param( 'type' ), [ null, 'any' ], true ) ) {
			$args['post_type'] = $this->table->connect_indexed_post_types();
		}

		$tax = $request->get_param( 'tax' );

		if ( is_array( $tax ) && ! empty( $tax ) ) {
			$tax_query = [ 'relation' => 'AND' ];

			foreach ( $tax as $filter ) {
				list( $taxonomy, $term ) = array_pad( explode( ':', (string) $filter, 2 ), 2, '' );

				if ( '' !== $taxonomy && '' !== $term ) {
					$tax_query[] = [
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => (int) $term,
					];
				}
			}

			if ( count( $tax_query ) > 1 ) {
				$args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- User-driven filtering of the picker listing.
			}
		}

		/**
		 * Filters the WP_Query arguments of the dashboard data listings.
		 *
		 * Lets Pro include its own sources (custom data, links, documents) in
		 * the unified Knowledge Base listing.
		 *
		 * @param array<string, mixed> $args   WP_Query arguments.
		 * @param string               $status Requested listing status.
		 * @param string               $type   Requested type filter.
		 */
		$args = apply_filters( 'hyve_data_query_args', $args, (string) $status, (string) $request->get_param( 'type' ) );

		$page = $this->query_page( $args, 20, true );

		$posts_data   = [];
		$chunk_counts = $this->table->get_counts_by_post_ids( $page['posts'] );

		foreach ( $page['posts'] as $post_id ) {
			/**
			 * The post id.
			 *
			 * @var int $post_id
			 */
			$post_type        = get_post_type( $post_id );
			$post_type_object = $post_type ? get_post_type_object( $post_type ) : null;

			$post_data = [
				'ID'         => $post_id,
				'title'      => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
				'visibility' => $this->get_post_visibility( $post_id ),
				'type'       => $post_type_object ? $post_type_object->labels->singular_name : $post_type,
				'chunks'     => $chunk_counts[ $post_id ] ?? 0,
			];

			// In Connect mode a source can be indexed locally but not (yet)
			// on the platform (mid-sync, or skipped over the plan limit);
			// report it so the listing does not call it indexed.
			if ( Hyve_Connect::is_active() ) {
				$post_data['synced'] = '' !== (string) get_post_meta( $post_id, '_hyve_connect_synced_hash', true );
			}

			// Plugin-owned sources: label them by origin and flag that
			// removing one is permanent (no life outside the Knowledge Base).
			if ( 'hyve_docs' === $post_type ) {
				$labels = [
					''         => __( 'Custom Data', 'hyve-lite' ),
					'link'     => __( 'URL', 'hyve-lite' ),
					'sitemap'  => __( 'Sitemap', 'hyve-lite' ),
					'document' => __( 'Document', 'hyve-lite' ),
				];

				$docs_type = (string) get_post_meta( $post_id, '_hyve_type', true );

				$post_data['type']      = $labels[ $docs_type ] ?? $labels[''];
				$post_data['permanent'] = true;

				if ( empty( $post_data['title'] ) ) {
					$post_data['title'] = (string) get_post_meta( $post_id, '_hyve_source', true );
				}
			}

			if ( 'moderation' === $status ) {
				$review = get_post_meta( $post_id, '_hyve_moderation_review', true );

				if ( ! is_array( $review ) || empty( $review ) ) {
					$review = [];
				}

				$post_data['review'] = $review;
			}

			$processing_error = get_post_meta( $post_id, '_hyve_processing_error', true );
			$ingestion        = get_post_meta( $post_id, '_hyve_ingestion', true );
			if ( is_array( $ingestion ) ) {
				$post_data['ingestion'] = $ingestion;
			}

			// Shown whether or not the source made it into the index: a document
			// refused for having no text is never added, and that refusal is
			// exactly what the row has to explain. Editing or removing the
			// source clears the meta, so it cannot outlive the problem.
			if ( ! empty( $processing_error ) ) {
				$post_data['error'] = $processing_error;
			}

			/**
			 * Filters a row of the dashboard data listings.
			 *
			 * Pro decorates its own sources with their source label and the
			 * `permanent` deletion flag.
			 *
			 * @param array<string, mixed> $post_data Row payload.
			 * @param int                  $post_id   Post ID.
			 */
			$posts_data[] = apply_filters( 'hyve_data_post', $post_data, $post_id );
		}

		// Connect mode keeps no local rows; the KB footprint is the hosted total,
		// unknown (not zero) when the platform did not answer.
		if ( Hyve_Connect::is_active() ) {
			$connect      = Hyve_Connect::instance()->stats();
			$total_chunks = isset( $connect['kb']['chunks'] ) ? (int) $connect['kb']['chunks'] : null;
		} else {
			$total_chunks = $this->table->get_count();
		}

		$posts = [
			'posts'       => $posts_data,
			'more'        => $page['more'],
			'total'       => $page['total'],
			'per_page'    => 20,
			'totalChunks' => $total_chunks,
		];

		return rest_ensure_response( $posts );
	}

	/**
	 * Get the filter options for the Knowledge Base picker.
	 *
	 * Options are scoped to the requested post type so the UI only offers
	 * taxonomies that actually apply to it.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_filters( $request ) {
		$type = (string) $request->get_param( 'type' );

		$filters = [
			'taxonomies' => [],
		];

		// Taxonomies belong to a concrete post type; `any` mixes types, so skip them.
		if ( 'any' !== $type && post_type_exists( $type ) ) {
			foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
				if ( ! $taxonomy->public ) {
					continue;
				}

				$terms = get_terms(
					[
						'taxonomy'   => $taxonomy->name,
						'hide_empty' => true,
						'number'     => 100,
					]
				);

				if ( is_wp_error( $terms ) || empty( $terms ) ) {
					continue;
				}

				$options = [];

				foreach ( $terms as $term ) {
					$options[] = [
						'value' => $term->term_id,
						'label' => $term->name,
					];
				}

				$filters['taxonomies'][] = [
					'name'  => $taxonomy->name,
					'label' => $taxonomy->labels->singular_name,
					'terms' => $options,
				];
			}
		}

		/**
		 * Filters the Knowledge Base picker filter options.
		 *
		 * Lets Pro expose filters for its own sources.
		 *
		 * @param array<string, mixed> $filters Available filter options, grouped by taxonomies.
		 * @param string               $type    Requested post type.
		 */
		$filters = apply_filters( 'hyve_data_filters', $filters, $type );

		return rest_ensure_response( $filters );
	}

	/**
	 * Count posts matching a meta query.
	 *
	 * @param array<int|string, array<string, string>|string> $meta_query Meta query, including an optional `relation` key.
	 *
	 * @return int
	 */
	private function count_posts_by_meta( $meta_query ) {
		$query = new \WP_Query(
			[
				'post_type'      => $this->table->connect_indexed_post_types(),
				'post_status'    => [ 'publish', 'private' ],
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => false,
				'meta_query'     => $meta_query,
			]
		);

		return intval( $query->found_posts );
	}

	/**
	 * Get the counts feeding the Needs Attention badge.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_data_counts() {
		Ingestion_Queue::instance()->watchdog();
		$pending = $this->count_posts_by_meta(
			[
				'relation' => 'AND',
				[
					'key'     => '_hyve_needs_update',
					'value'   => '1',
					'compare' => '=',
				],
				[
					'key'     => '_hyve_moderation_failed',
					'compare' => 'NOT EXISTS',
				],
			]
		);

		$moderation = $this->count_posts_by_meta(
			[
				[
					'key'     => '_hyve_moderation_failed',
					'value'   => '1',
					'compare' => '=',
				],
			]
		);

		return rest_ensure_response(
			[
				'pending'    => $pending,
				'moderation' => $moderation,
			]
		);
	}

	/**
	 * Get the dashboard stats and chart data.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_stats() {
		$data = [
			'stats' => apply_filters( 'hyve_stats', [] ),
			'chart' => apply_filters( 'hyve_chart_data', [] ),
		];

		// An explicit stats fetch force-refreshes the hosted aggregate (e.g. right
		// after connecting or activating a license), bypassing the page-load cache.
		if ( Hyve_Connect::is_active() ) {
			$this->table->connect_sync_watchdog();

			$data['connect']     = Hyve_Connect::instance()->stats( true );
			$data['connectSync'] = $this->table->connect_sync_status();
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Add data.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 * @throws \Exception If Qdrant API fails.
	 */
	public function add_data( $request ) {
		$data    = $request->get_param( 'data' );
		$post_id = $data['ID'];
		$action  = $request->get_param( 'action' );
		$process = $this->table->add_post( $post_id, $action );

		if ( is_wp_error( $process ) ) {
			if ( 'content_failed_moderation' === $process->get_error_code() ) {
				$data   = $process->get_error_data();
				$review = isset( $data['review'] ) ? $data['review'] : [];

				return rest_ensure_response(
					[
						'error'  => $process->get_error_message(),
						'code'   => $process->get_error_code(),
						'review' => $review,
					]
				);
			}

			return rest_ensure_response( [ 'error' => $this->get_error_message( $process ) ] );
		}

		// The content was stored, but the synchronous indexing attempt may have
		// failed (e.g. rate limit, no credits). Surface that as a non-blocking
		// warning so the admin sees it immediately, not only as a list badge.
		$ingestion = get_post_meta( $post_id, '_hyve_ingestion', true );
		if ( ! Hyve_Connect::is_active() && is_array( $ingestion ) && in_array( $ingestion['status'], [ 'queued', 'processing' ], true ) ) {
			return rest_ensure_response(
				[
					'success'   => true,
					'queued'    => true,
					'ingestion' => $ingestion,
				]
			);
		}
		$processing_error = get_post_meta( $post_id, '_hyve_processing_error', true );

		if ( ! empty( $processing_error ) ) {
			return rest_ensure_response(
				[
					'success' => true,
					'warning' => $processing_error,
				]
			);
		}

		return rest_ensure_response( true );
	}

	/**
	 * Queue a whole selection for Hyve Connect in one request.
	 *
	 * Unlike {@see add_data()}, which pushes a single post synchronously, this
	 * persists every selected post as pending up front and lets the sync cron
	 * drain them in the background. A refresh mid-add therefore cannot lose the
	 * items still waiting: they are already durably queued server-side.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function enqueue_data( $request ) {
		if ( ! Hyve_Connect::is_active() ) {
			return rest_ensure_response( [ 'error' => __( 'Bulk queueing is only available with Hyve Connect.', 'hyve-lite' ) ] );
		}

		$ids = $request->get_param( 'ids' );
		$ids = is_array( $ids ) ? array_filter( array_map( 'intval', $ids ) ) : [];

		if ( empty( $ids ) ) {
			return rest_ensure_response( [ 'error' => __( 'No content to queue.', 'hyve-lite' ) ] );
		}

		$queued = $this->table->connect_enqueue_posts( $ids );

		return rest_ensure_response(
			[
				'success'     => true,
				'queued'      => $queued,
				'connectSync' => $this->table->connect_sync_status(),
			]
		);
	}

	/**
	 * Delete data.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 * @throws \Exception If Qdrant API fails.
	 */
	public function delete_data( $request ) {
		$id = $request->get_param( 'id' );
		Ingestion_Queue::instance()->cancel( (int) $id );

		if ( Hyve_Connect::is_active() ) {
			$deleted = Hyve_Connect::instance()->kb_delete( [ (int) $id ] );

			if ( is_wp_error( $deleted ) ) {
				return rest_ensure_response( [ 'error' => Hyve_Connect::user_message( $deleted ) ] );
			}
		} elseif ( Qdrant_API::is_active() ) {
			try {
				$delete_result = Qdrant_API::instance()->delete_point( $id );

				if ( is_wp_error( $delete_result ) || ! $delete_result ) {
					throw new \Exception( is_wp_error( $delete_result ) ? $delete_result->get_error_message() : __( 'Failed to delete the entry from Qdrant. Please try again or check your Qdrant connection.', 'hyve-lite' ) );
				}
			} catch ( \Exception $e ) {
				return rest_ensure_response( [ 'error' => $e->getMessage() ] );
			}
		}

		$this->table->delete_by_post_id( $id );

		delete_post_meta( $id, '_hyve_added' );
		delete_post_meta( $id, '_hyve_withdrawn' );
		delete_post_meta( $id, '_hyve_needs_update' );
		delete_post_meta( $id, '_hyve_connect_update_attempts' );
		delete_post_meta( $id, '_hyve_moderation_failed' );
		delete_post_meta( $id, '_hyve_moderation_review' );
		delete_post_meta( $id, '_hyve_processing_error' );

		/**
		 * Fires after content is removed from the Knowledge Base.
		 *
		 * Pro uses it to delete its own entries (custom data, links,
		 * documents), which have no life outside the Knowledge Base.
		 *
		 * @param int $id Post ID.
		 */
		do_action( 'hyve_data_deleted', (int) $id );

		// Without Pro listening on the action above, plugin-owned sources are
		// removed here; they exist only as Knowledge Base entries.
		if ( 'hyve_docs' === get_post_type( $id ) ) {
			wp_delete_post( (int) $id, true );
		}

		return rest_ensure_response( true );
	}

	/**
	 * Delete thread.
	 * 
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * 
	 * @return \WP_REST_Response
	 */
	public function delete_thread( $request ) {
		$id        = $request->get_param( 'id' );
		$post_type = get_post_type( $id );

		if ( ! $post_type || 'hyve_threads' !== $post_type ) {
			return wp_send_json_error( __( 'Thread not found.', 'hyve-lite' ), 404 );
		}
		
		$deleted = wp_delete_post( $id, true );

		if ( ! $deleted ) {
			return wp_send_json_error( __( 'Failed to delete thread.', 'hyve-lite' ), 500 );
		}
		
		return wp_send_json_success(
			__( 'Thread removed from local storage.', 'hyve-lite' ) . ' ' . 
			// translators: this sentence is after 'Thread removed from local storage.'.
			__( 'The thread remains accessible via the OpenAI API.', 'hyve-lite' )
		);
	}

	/**
	 * Get threads.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_threads( $request ) {
		$pages = apply_filters( 'hyve_threads_per_page', 3 );

		$args = [
			'post_type'   => 'hyve_threads',
			'post_status' => 'publish',
			'fields'      => 'ids',
			'offset'      => $request->get_param( 'offset' ),
		];

		$page = $this->query_page( $args, $pages );

		$posts_data = [];

		foreach ( $page['posts'] as $post_id ) {
			/**
			 * The post id.
			 *
			 * @var int $post_id
			 */

			$post_data = [
				'ID'        => $post_id,
				'title'     => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
				'date'      => get_the_date( 'c', $post_id ),
				'thread'    => Threads::sanitize_transcript( get_post_meta( $post_id, '_hyve_thread_data', true ) ),
				'thread_id' => get_post_meta( $post_id, '_hyve_thread_id', true ),
				'lead_id'   => (int) get_post_meta( $post_id, '_hyve_lead_id', true ),
			];

			$posts_data[] = $post_data;
		}

		$posts = [
			'posts'    => $posts_data,
			'more'     => $page['more'],
			'total'    => intval( Threads::get_thread_count() ),
			'per_page' => $pages,
		];

		return rest_ensure_response( $posts );
	}

	/**
	 * Qdrant status.
	 *
	 * @return \WP_REST_Response
	 */
	public function qdrant_status() {
		return rest_ensure_response(
			[
				'status'    => Qdrant_API::is_active(),
				'migration' => Qdrant_API::instance()->migration_status(),
			]
		);
	}

	/**
	 * Qdrant deactivate.
	 *
	 * @param \WP_REST_Request<array{force?: bool}>|null $request Optional local-only disconnect.
	 *
	 * @return \WP_REST_Response
	 * @throws \Exception If Qdrant API fails.
	 */
	public function qdrant_deactivate( $request = null ) {
		// It rewrites the settings: hold the Connect lease so it can't undo a
		// disconnect that lands meanwhile.
		$lease = DB_Table::connect_lease();

		if ( false === $lease ) {
			return rest_ensure_response( [ 'error' => __( 'Another change to Hyve Connect is being saved. Try again in a moment.', 'hyve-lite' ) ] );
		}

		try {
			return $this->qdrant_deactivate_held( $request );
		} finally {
			Lease::release( DB_Table::CONNECT_WIPE_LOCK, $lease );
		}
	}

	/**
	 * Run qdrant_deactivate() under the Connect lease.
	 *
	 * @param \WP_REST_Request<array{force?: bool}>|null $request Optional local-only disconnect.
	 *
	 * @return \WP_REST_Response
	 * @throws \Exception If Qdrant API fails.
	 */
	private function qdrant_deactivate_held( $request ) {
		try {
			$force       = null !== $request && true === $request->get_param( 'force' );
			$deactivated = $force ? true : Qdrant_API::instance()->disconnect();

			if ( is_wp_error( $deactivated ) ) {
				throw new \Exception( $deactivated->get_error_message() );
			}

			if ( ! $deactivated ) {
				throw new \Exception( __( 'Failed to deactivate Qdrant.', 'hyve-lite' ) );
			}
		} catch ( \Exception $e ) {
			return rest_ensure_response( [ 'error' => $e->getMessage() ] );
		}

		$over_limit = $this->table->get_posts_over_limit();

		if ( ! empty( $over_limit ) ) {
			wp_schedule_single_event( time(), 'hyve_delete_posts', [ $over_limit ] );
		}

		$this->table->update_storage( 'WordPress', 'Qdrant' );

		// Patch the stored option so the OpenAI key stays encrypted as saved.
		$settings = get_option( 'hyve_settings', [] );
		$settings = is_array( $settings ) ? $settings : [];

		$settings['qdrant_api_key']  = '';
		$settings['qdrant_endpoint'] = '';

		update_option( 'hyve_settings', $settings );
		update_option( 'hyve_qdrant_status', 'inactive' );
		delete_option( 'hyve_qdrant_migration' );
		delete_option( Qdrant_API::MIGRATE_RETRY_AT );
		wp_clear_scheduled_hook( Qdrant_API::MIGRATE_HOOK );
		delete_option( Qdrant_API::ERROR_OPTION_KEY );
		// A marker would hide, then prune, the points a later migration
		// uploads without a generation.
		delete_post_meta_by_key( Qdrant_API::CURRENT_GENERATION );
		delete_option( Qdrant_API::CONNECTION );

		return rest_ensure_response( __( 'Qdrant deactivated.', 'hyve-lite' ) );
	}

	/**
	 * Whether the error is the service being unreachable.
	 *
	 * @param \WP_Error $error The error to classify.
	 *
	 * @return bool
	 */
	private function connect_is_unreachable( $error ) {
		return 'hyve_connect_unreachable' === $error->get_error_code();
	}

	/**
	 * Disconnect Hyve Connect, on one of two user-chosen paths.
	 *
	 * `import`: pull the hosted content back into local rows (no re-embed, the
	 * model matches), then remove the hosted copy. `clear`: delete everything
	 * locally and on the platform. Both leave Connect on success. While the
	 * platform is unreachable, `clear` still leaves and retries the hosted
	 * delete in the background, and `import` is refused. Any other platform
	 * error refuses both, and the site stays connected.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function connect_disconnect( $request ) {
		$mode = 'clear' === $request->get_param( 'mode' ) ? 'clear' : 'import';

		$blocked = apply_filters( 'hyve_connect_disconnect_blocked_reason', '', $mode );

		if ( is_string( $blocked ) && '' !== $blocked ) {
			return rest_ensure_response( [ 'error' => $blocked ] );
		}

		// Held throughout, so a settings save can't turn Connect back on midway.
		$lease = DB_Table::connect_lease();

		if ( false === $lease ) {
			return rest_ensure_response( [ 'error' => __( 'Another change to Hyve Connect is being saved. Try again in a moment.', 'hyve-lite' ) ] );
		}

		$this->connect_lease = $lease;

		try {
			return $this->connect_disconnect_held( $mode );
		} finally {
			Lease::release( DB_Table::CONNECT_WIPE_LOCK, $this->connect_lease );
			$this->connect_lease = '';
		}
	}

	/**
	 * Run connect_disconnect() under the Connect lease.
	 *
	 * @param string $mode 'import' or 'clear'.
	 *
	 * @return \WP_REST_Response
	 */
	private function connect_disconnect_held( $mode ) {

		// Paused while the hosted copy is read and deleted; a refused disconnect resumes it.
		$sync_at = wp_next_scheduled( DB_Table::CONNECT_SYNC_HOOK );
		wp_clear_scheduled_hook( DB_Table::CONNECT_SYNC_HOOK );

		$refuse = static function ( $message ) use ( $sync_at ) {
			if ( false !== $sync_at ) {
				wp_schedule_single_event( $sync_at, DB_Table::CONNECT_SYNC_HOOK );
			}

			return rest_ensure_response( [ 'error' => $message ] );
		};

		// Import needs the platform; without it the site stays connected.
		if ( 'import' === $mode ) {
			$imported = $this->connect_import();

			if ( is_wp_error( $imported ) ) {
				if ( 'connect_lease_lost' === $imported->get_error_code() ) {
					return $refuse( $imported->get_error_message() );
				}

				return $refuse(
					$this->connect_is_unreachable( $imported )
						? __( "Hyve Connect can't be reached, so your content can't be imported right now. Try again later, or choose to clear your knowledge base to disconnect now.", 'hyve-lite' )
						: Hyve_Connect::user_message( $imported )
				);
			}
		}

		// Best-effort so an unreachable service cannot trap the site; a wipe
		// that could not run is retried.
		$wipe_pending = false;
		$deleted      = Hyve_Connect::instance()->kb_delete_all();

		if ( is_wp_error( $deleted ) ) {
			if ( ! $this->connect_is_unreachable( $deleted ) ) {
				return $refuse( Hyve_Connect::user_message( $deleted ) );
			}

			// Recorded before the mode flips, so a re-enable always sees it;
			// unrecorded, nothing would delete the hosted copy later.
			if ( ! $this->table->connect_mark_wipe_pending() ) {
				return $refuse( __( "Hyve Connect can't be reached, and your knowledge base there couldn't be scheduled for deletion. Try again later.", 'hyve-lite' ) );
			}

			$wipe_pending = true;
		}

		// The wipe, done or pending, covers every queued per-source delete.
		wp_clear_scheduled_hook( DB_Table::CONNECT_DELETE_HOOK );
		delete_option( DB_Table::CONNECT_DELETE_OPTION );

		// Leave Connect before cleanup, else before_delete_post deletes each source.
		// Patch the stored option so credentials stay encrypted as saved.
		$settings = get_option( 'hyve_settings', [] );
		$settings = is_array( $settings ) ? $settings : [];

		$settings['ai_mode'] = Hyve_Connect::MODE_SELF;
		update_option( 'hyve_settings', $settings );

		if ( 'clear' === $mode ) {
			// Nothing indexed anywhere now: drop local bookkeeping too.
			$this->connect_clear_local();
		} else {
			// Drop sources that never reached the platform.
			$this->connect_drop_unsynced();

			// Forget synced markers so a re-enable re-pushes cleanly.
			$this->table->connect_reset_sync_markers();

			// Local chunk limit applies again; prune the overflow.
			$over_limit = $this->table->get_posts_over_limit();

			if ( ! empty( $over_limit ) ) {
				wp_schedule_single_event( time(), 'hyve_delete_posts', [ $over_limit ] );
			}
		}

		delete_option( DB_Table::CONNECT_SYNC_OPTION );
		Hyve_Connect::flush_stats();

		if ( ! $wipe_pending ) {
			return rest_ensure_response( true );
		}

		return rest_ensure_response(
			[
				'success'     => true,
				'warning'     => __( "Hyve Connect couldn't be reached, so your hosted knowledge base isn't deleted yet. Hyve keeps trying and deletes it as soon as Hyve Connect is reachable.", 'hyve-lite' ),
				'wipePending' => true,
			]
		);
	}

	/**
	 * Reconcile the hosted knowledge base against local content (the source of
	 * truth): the cloud drops orphaned sources and the plugin re-pushes any that
	 * are stale or missing. Triggered by the "Sync" control on the Connect screen.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function connect_reconcile( $request ) {
		$result = $this->table->connect_reconcile();

		if ( is_wp_error( $result ) ) {
			$message = 0 === strpos( (string) $result->get_error_code(), 'connect_' )
				? $result->get_error_message()
				: Hyve_Connect::user_message( $result );

			return rest_ensure_response( [ 'error' => $message ] );
		}

		Hyve_Connect::flush_stats();

		return rest_ensure_response( true );
	}

	/**
	 * Pull the hosted knowledge base back into local rows for self-hosted use.
	 *
	 * Paginates `hyve-kb export` and rebuilds native per-chunk rows
	 * (`storage = WordPress`) directly from the returned vectors, so no
	 * re-embedding is needed (the export model matches the local model).
	 *
	 * @return true|\WP_Error
	 */
	private function connect_import() {
		$client = Hyve_Connect::instance();
		$cursor = null;
		$seen   = [];

		// Compare by model base name: the platform reports a provider-prefixed
		// name (e.g. "openai/text-embedding-3-small") for the same model the local
		// engine calls "text-embedding-3-small".
		$model_base = static function ( $model ) {
			$model = strtolower( trim( (string) $model ) );
			$slash = strrpos( $model, '/' );

			return false === $slash ? $model : substr( $model, $slash + 1 );
		};

		try {
			do {
				$batch = $client->kb_export( $cursor, 50 );

				if ( is_wp_error( $batch ) ) {
					return $batch;
				}

				// A long import keeps the lease; one that lost it writes nothing more.
				$renewed = Lease::renew( DB_Table::CONNECT_WIPE_LOCK, $this->connect_lease );

				if ( false === $renewed ) {
					return new \WP_Error( 'connect_lease_lost', __( 'Another change to Hyve Connect took over while importing. Try again.', 'hyve-lite' ) );
				}

				$this->connect_lease = $renewed;

				// The export vectors are only reusable if they share the local
				// embedding space; importing a different model's vectors would make
				// local search return garbage, so reject it (the user can "clear").
				$model = isset( $batch['model'] ) ? (string) $batch['model'] : '';

				if ( '' !== $model && $model_base( $model ) !== $model_base( OpenAI::EMBEDDING_MODEL ) ) {
					return new \WP_Error(
						'connect_import_model_mismatch',
						__( 'The hosted content was indexed with a different embedding model and cannot be imported.', 'hyve-lite' )
					);
				}

				$items = isset( $batch['items'] ) && is_array( $batch['items'] ) ? $batch['items'] : [];

				foreach ( $items as $item ) {
					$post_id = (int) ( $item['id'] ?? 0 );

					// A source whose local post is gone would import as an unreachable
					// ghost chunk (nothing to manage or display it): skip it.
					if ( 0 === $post_id || false === get_post_status( $post_id ) ) {
						continue;
					}

					// Idempotent per post: clear any rows left by an earlier failed
					// import once, before appending this run's chunks, so a retried
					// disconnect never duplicates the knowledge base.
					if ( ! isset( $seen[ $post_id ] ) ) {
						$this->table->delete_by_post_id( $post_id );
						$seen[ $post_id ] = true;
					}

					$this->table->insert(
						[
							'post_id'         => $post_id,
							'post_title'      => get_the_title( $post_id ),
							'post_content'    => (string) ( $item['content'] ?? '' ),
							'embedding_model' => OpenAI::EMBEDDING_MODEL,
							'token_count'     => (int) ( $item['token_count'] ?? 0 ),
							'embeddings'      => wp_json_encode( $item['embedding'] ?? [] ),
							'post_status'     => 'processed',
							'storage'         => 'WordPress',
						]
					);
				}

				$cursor = $batch['next_cursor'] ?? null;
			} while ( ! empty( $cursor ) );
		} finally {
			// Read fresh on every exit, a failed page included: a source unpublished
			// before or during the import, whose hosted delete may still be queued,
			// stays out.
			foreach ( array_keys( $seen ) as $post_id ) {
				if ( ! DB_Table::source_is_public( $post_id ) || get_post_meta( $post_id, '_hyve_withdrawn', true ) ) {
					$this->table->delete_by_post_id( $post_id );
				}
			}
		}

		return true;
	}

	/**
	 * Unmark sources that never reached the platform after an import.
	 *
	 * @return void
	 */
	private function connect_drop_unsynced() {
		$candidates = $this->table->connect_source_ids(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
				[
					'key'     => '_hyve_connect_synced_hash',
					'compare' => 'NOT EXISTS',
				],
			]
		);

		if ( empty( $candidates ) ) {
			return;
		}

		// Keep unsynced sources that still have local chunks (a cancelled sync never reached them); only forget the ones with nothing behind them.
		$counts = $this->table->get_counts_by_post_ids( $candidates );

		foreach ( $candidates as $post_id ) {
			if ( empty( $counts[ (int) $post_id ] ) ) {
				$this->connect_forget_source( (int) $post_id );
			}
		}
	}

	/**
	 * Clear local Knowledge Base bookkeeping when disconnecting with "clear".
	 *
	 * @return void
	 */
	private function connect_clear_local() {
		$this->connect_forget_sources(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
			],
			true
		);

		// An unpublished source must not come back when it is published again.
		delete_post_meta_by_key( '_hyve_withdrawn' );
	}

	/**
	 * Forget every indexed source matching a meta query (disconnect cleanup),
	 * of every type and status: the picker offers types hidden from search,
	 * and the sweep may not have reached a trashed source yet.
	 *
	 * @param array<int, array<string, mixed>> $meta_query    A meta_query clause list.
	 * @param bool                             $delete_chunks Also delete each source's local chunk rows.
	 *
	 * @return void
	 */
	private function connect_forget_sources( array $meta_query, $delete_chunks = false ) {
		$types = array_values( array_unique( array_merge( array_values( get_post_types() ), [ 'hyve_docs' ] ) ) );

		foreach ( $this->table->connect_source_ids( $meta_query, -1, array_values( get_post_stati() ), $types ) as $post_id ) {
			$this->connect_forget_source( (int) $post_id, $delete_chunks );
		}
	}

	/**
	 * Remove a source from the local Knowledge Base bookkeeping.
	 *
	 * Plugin-owned sources (custom data, URLs, imported pages) exist only as
	 * KB entries, so forgetting one deletes the post itself.
	 *
	 * @param int  $post_id       Post id.
	 * @param bool $delete_chunks Also delete the post's local chunk rows (clear, not import).
	 *
	 * @return void
	 */
	private function connect_forget_source( $post_id, $delete_chunks = false ) {
		if ( 'hyve_docs' === get_post_type( $post_id ) ) {
			wp_delete_post( $post_id, true );
			do_action( 'hyve_data_deleted', $post_id );

			return;
		}

		delete_post_meta( $post_id, '_hyve_added' );
		$this->table->connect_forget_sync( $post_id );
		delete_post_meta( $post_id, '_hyve_needs_update' );
		delete_post_meta( $post_id, '_hyve_connect_update_attempts' );
		delete_post_meta( $post_id, '_hyve_moderation_failed' );
		delete_post_meta( $post_id, '_hyve_moderation_review' );
		delete_post_meta( $post_id, '_hyve_processing_error' );

		// A "clear" disconnect wipes the local index too. In Connect mode the sync
		// deletes each post's local chunk rows as it uploads, but a disconnect that
		// interrupts an in-flight sync leaves the not-yet-synced posts' rows behind,
		// so drop them here. Import keeps them, hence the flag.
		if ( $delete_chunks ) {
			$this->table->delete_by_post_id( $post_id );
		}

		do_action( 'hyve_data_deleted', $post_id );
	}

	/**
	 * Get chat.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_chat( $request ) {
		$stream = self::stream_reply( (string) $request->get_param( 'run_id' ) );

		if ( null !== $stream ) {
			return rest_ensure_response( $stream );
		}

		if ( Hyve_Connect::is_active() ) {
			return $this->get_chat_connect( $request );
		}

		$run_id = (string) $request->get_param( 'run_id' );
		$run    = $this->pending_run( $run_id, (string) $request->get_param( 'thread_id' ) );

		if ( null === $run ) {
			return rest_ensure_response( [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] );
		}

		// The turn as sent, not as the poll describes it.
		$thread_id = $run['thread_id'];
		$query     = $run['message'];
		$record_id = $run['record_id'];
		$is_test   = $run['is_test'];

		$openai = OpenAI::instance();

		$response = $openai->get_response( $run_id );

		if ( ! is_wp_error( $response ) && isset( $response->status ) && in_array( $response->status, [ 'queued', 'in_progress' ], true ) ) {
			return rest_ensure_response( [ 'status' => $response->status ] );
		}

		// The run is final: claim it, so only one poll records it, fires its hooks or runs its tools.
		if ( ! delete_transient( self::PENDING_RUN_PREFIX . $run_id ) ) {
			return rest_ensure_response( [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] );
		}

		if ( is_wp_error( $response ) ) {
			$this->record_error_event( $thread_id, $record_id, (string) $response->get_error_code(), $this->get_error_message( $response ), $is_test );
			return rest_ensure_response( [ 'error' => $this->get_error_message( $response ) ] );
		}

		if ( 'completed' !== $response->status ) {
			return rest_ensure_response( [ 'status' => $response->status ] );
		}

		$source_run_id = $run_id;
		$iterations    = 0;
		$cancelled     = false;
		$tool_calls    = OpenAI::extract_tool_calls( $response );

		while ( ! empty( $tool_calls ) && ! $cancelled ) {
			$outputs = $iterations < OpenAI::MAX_TOOL_ITERATIONS
				? apply_filters( 'hyve_execute_tool_calls', null, $tool_calls )
				: null;

			if ( ! is_array( $outputs ) || empty( $outputs ) ) {
				$outputs   = OpenAI::abort_tool_calls( $tool_calls );
				$cancelled = true;

				if ( empty( $outputs ) ) {
					break;
				}

				add_filter( 'hyve_create_response_params', [ OpenAI::class, 'suppress_tools' ], 100 );
			}

			$next = $openai->create_response_sync( $outputs, $thread_id );

			if ( is_wp_error( $next ) ) {
				$this->record_error_event( (string) $thread_id, $record_id, (string) $next->get_error_code(), $this->get_error_message( $next ), $is_test );
				return rest_ensure_response( [ 'error' => $this->get_error_message( $next ) ] );
			}

			$response   = $next;
			$run_id     = isset( $response->id ) ? $response->id : $run_id;
			$tool_calls = OpenAI::extract_tool_calls( $response );
			++$iterations;
		}

		if ( $cancelled ) {
			remove_filter( 'hyve_create_response_params', [ OpenAI::class, 'suppress_tools' ], 100 );
		}

		$status = $response->status;

		// Kept before $response is reused for the reply text below.
		$run_usage = isset( $response->usage ) ? $response->usage : null;

		/**
		 * Provider items, read loosely below.
		 *
		 * @var array<int, mixed> $message
		 */
		$message = array_filter(
			isset( $response->output ) && is_array( $response->output ) ? $response->output : [],
			function ( $message ) {
				return (
					isset( $message->type, $message->status, $message->role ) &&
					'message' === $message->type &&
					'completed' === $message->status &&
					'assistant' === $message->role
				);
			}
		);

		if ( empty( $message ) ) {
			$this->record_error_event( (string) $thread_id, $record_id, 'no_reply', __( 'No messages found.', 'hyve-lite' ), $is_test );
			return rest_ensure_response( [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] );
		}

		$text = reset( $message )->content[0]->text;

		Main::add_labels_to_default_settings();
		$settings = Main::get_settings();

		$interpreted = OpenAI::interpret_chat_payload( $text, $settings['default_message'] );

		if ( ! $interpreted['decoded'] ) {
			$this->record_error_event( (string) $thread_id, $record_id, 'invalid_reply', __( 'No messages found.', 'hyve-lite' ), $is_test );
			return rest_ensure_response( [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] );
		}

		$payload  = $interpreted['payload'];
		$response = $interpreted['final'];
		$answered = $interpreted['answered'];

		// Source links cite the knowledge-base chunks behind an answer; a
		// tool-driven reply (any continuation ran) is grounded in the tool
		// result instead, so citing matched chunks would mislead.
		if ( ! empty( $settings['show_source_link'] ) && $answered && 0 === $iterations ) {
			$response = $this->append_source_link( $response, $source_run_id );
		}

		$data = [
			'status'  => $status,
			'success' => $answered,
			'message' => $response,
		];

		// Let extensions attach extra reply data (e.g. follow-up suggestions or a
		// skill list). Shared with the streaming flow (Stream) so both paths
		// surface the same data to the widget.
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
			$response        = $data['message'];
		}

		$extra = [
			'mode'       => 'self_hosted',
			'transport'  => 'poll',
			'tools_used' => 0 < $iterations,
		];

		if ( 0 < $iterations ) {
			$extra['tool_iterations'] = $iterations;
		}

		if ( $cancelled ) {
			$extra['tools_aborted'] = true;
		}

		$usage = self::normalize_usage( $run_usage );

		if ( null !== $usage ) {
			$extra['usage'] = $usage;
		}

		$payload['debug'] = self::finalize_chat_debug(
			$this->pull_debug_trace( $source_run_id ),
			$extra,
			$payload
		);

		// Skip recording for admin live-preview test chats (see send_chat).
		if ( ! $is_test ) {
			do_action( 'hyve_chat_response', $run_id, $thread_id, $query, $record_id, $payload, $response );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Vector candidates from Qdrant: the points above the noise floor, best
	 * first, capped.
	 *
	 * @param array<int, float> $message_vector             The question's embedding.
	 * @param float             $similarity_score_threshold Minimum cosine similarity.
	 * @param int               $limit                      Most candidates to keep.
	 *
	 * @return array<int, Candidate>|null Candidates, or null when Qdrant could not be searched.
	 */
	private function vector_candidates_qdrant( $message_vector, $similarity_score_threshold, $limit ) {
		$points = Qdrant_API::instance()->search( $message_vector, $similarity_score_threshold );

		if ( is_wp_error( $points ) ) {
			return null;
		}

		// Only text still in the local table, which holds every chunk in both
		// storage modes: a point left by a delete Qdrant missed is never used.
		$local = [];

		foreach ( $this->table->get_chunk_contents( array_column( $points, 'post_id' ) ) as $row ) {
			$local[ self::candidate_key( (int) $row->post_id, (string) $row->post_content ) ] = true;
		}

		$candidates = [];

		foreach ( $points as $point ) {
			if ( empty( $point['post_title'] ) || empty( $point['post_content'] ) || empty( $point['token_count'] ) || ! isset( $point['score'] ) ) {
				continue;
			}

			$post_id = (int) ( $point['post_id'] ?? 0 );

			if ( ! isset( $local[ self::candidate_key( $post_id, (string) $point['post_content'] ) ] ) ) {
				continue;
			}

			$candidates[] = [
				'key'     => self::candidate_key( $post_id, (string) $point['post_content'] ),
				'post_id' => $post_id,
				'title'   => (string) $point['post_title'],
				'content' => (string) $point['post_content'],
				'tokens'  => (int) $point['token_count'],
				'score'   => (float) $point['score'],
				'lexical' => null,
			];
		}

		usort( $candidates, [ __CLASS__, 'compare_by_score' ] );

		return array_slice( $candidates, 0, $limit );
	}

	/**
	 * Vector candidates from the local table: every processed chunk is
	 * scored in PHP; the ones above the noise floor are kept, best first,
	 * capped.
	 *
	 * @param array<int, float> $message_vector             The question's embedding.
	 * @param float             $similarity_score_threshold Minimum cosine similarity.
	 * @param int               $limit                      Most candidates to keep.
	 *
	 * @return array<int, Candidate>
	 */
	private function vector_candidates_wp( $message_vector, $similarity_score_threshold, $limit ) {
		$message_vector_mag = Cosine_Similarity::magnitude( $message_vector );

		if ( 0.0 === $message_vector_mag ) {
			return [];
		}

		$offset           = 0;
		$items_per_page   = 50;
		$saved_embeddings = $this->table->get_embeddings( $offset, $items_per_page );
		$matched          = [];

		do {
			foreach ( $saved_embeddings as $data ) {
				if ( empty( $data->embeddings ) ) {
					continue;
				}

				$embeddings = json_decode( $data->embeddings, true );

				if ( ! is_array( $embeddings ) ) {
					continue;
				}

				$embeddings_mag = Cosine_Similarity::magnitude( $embeddings );
				if ( 0.0 === $embeddings_mag ) {
					continue;
				}

				$score = Cosine_Similarity::similarity( Cosine_Similarity::dot_product( $message_vector, $embeddings ), $message_vector_mag, $embeddings_mag );

				if ( $similarity_score_threshold > $score ) {
					continue;
				}

				$matched[] = [
					'id'     => intval( $data->id ),
					'tokens' => intval( $data->token_count ),
					'score'  => $score,
				];
				unset( $data );
			}

			// Only the best matter; keep the list short on large knowledge bases.
			if ( count( $matched ) > 4 * $limit ) {
				usort( $matched, [ __CLASS__, 'compare_by_score' ] );
				$matched = array_slice( $matched, 0, $limit );
			}

			$offset          += $items_per_page;
			$saved_embeddings = $this->table->get_embeddings( $offset, $items_per_page );
		} while ( ! empty( $saved_embeddings ) );

		usort( $matched, [ __CLASS__, 'compare_by_score' ] );

		$candidates = [];

		foreach ( array_slice( $matched, 0, $limit ) as $article ) {
			// Read live: the cached vectors can outlive a removed or withdrawn row.
			$article_data = $this->table->get_chunk( $article['id'] );

			if ( null === $article_data ) {
				continue;
			}

			$post_id = (int) $article_data['post_id'];

			$candidates[] = [
				'key'     => self::candidate_key( $post_id, (string) $article_data['post_content'] ),
				'post_id' => $post_id,
				'title'   => (string) $article_data['post_title'],
				'content' => (string) $article_data['post_content'],
				'tokens'  => $article['tokens'],
				'score'   => (float) $article['score'],
				'lexical' => null,
			];
		}

		return $candidates;
	}

	/**
	 * Keyword candidates from the local table, which holds the chunks in both
	 * storage modes (Qdrant only holds the vectors).
	 *
	 * @param string $query The visitor's question.
	 * @param int    $limit Most candidates to keep.
	 *
	 * @return array<int, Candidate>|null Null when the keyword query failed.
	 */
	private function lexical_candidates( $query, $limit ) {
		$rows = $this->table->lexical_search( $query, $limit );

		if ( null === $rows ) {
			return null;
		}

		$candidates = [];

		foreach ( $rows as $row ) {
			$post_id = (int) $row->post_id;

			$candidates[] = [
				'key'     => self::candidate_key( $post_id, (string) $row->post_content ),
				'post_id' => $post_id,
				'title'   => (string) $row->post_title,
				'content' => (string) $row->post_content,
				'tokens'  => (int) $row->token_count,
				'score'   => null,
				'lexical' => (float) $row->score,
			];
		}

		return $candidates;
	}

	/**
	 * The same chunk from either list.
	 *
	 * @param int    $post_id The source post.
	 * @param string $content The chunk text.
	 *
	 * @return string
	 */
	private static function candidate_key( $post_id, $content ) {
		return $post_id . ':' . md5( $content );
	}

	/**
	 * Hybrid retrieval settings, in one place so the hosted platform and the
	 * plugin can stay identical. Lists are merged by reciprocal rank: each
	 * chunk scores `weight / (rrf_k + rank)` per list it appears in, plus a
	 * flat `title_weight / rrf_k` when a query term is in its title.
	 *
	 * @since 2.1.0
	 *
	 * @return array{rrf_k: int, vector_weight: float, lexical_weight: float, title_weight: float, candidates: int}
	 */
	public static function hybrid_settings() {
		$defaults = [
			'rrf_k'          => 60,
			'vector_weight'  => 1.0,
			'lexical_weight' => 1.0,
			'title_weight'   => 0.5,
			'candidates'     => 20,
		];

		/**
		 * Filters how the vector and keyword searches are merged.
		 *
		 * @since 2.1.0
		 *
		 * @param array{rrf_k: int, vector_weight: float, lexical_weight: float, title_weight: float, candidates: int} $settings Fusion settings.
		 */
		$settings = apply_filters( 'hyve_hybrid_retrieval', $defaults );

		return array_merge( $defaults, $settings );
	}

	/**
	 * Merge the vector and keyword lists by reciprocal rank, best first.
	 * Vector hits keep their relative cutoff. All capped keyword hits stay
	 * available: a lower keyword score can still carry the exact answer.
	 *
	 * @param array<int, Candidate> $vector   Vector candidates, best first.
	 * @param array<int, Candidate> $lexical  Keyword candidates, best first.
	 * @param string                $query    The visitor's question, for the title bonus.
	 * @param array<string, mixed>  $settings See hybrid_settings().
	 *
	 * @return array<int, FusedCandidate>
	 */
	private function fuse_candidates( $vector, $lexical, $query, $settings ) {
		$k      = max( 1, (int) $settings['rrf_k'] );
		$merged = [];

		$lists = [
			[ self::within_cutoff( $vector, 'score' ), (float) $settings['vector_weight'], 'score' ],
			[ $lexical, (float) $settings['lexical_weight'], 'lexical' ],
		];

		foreach ( $lists as list( $items, $weight, $field ) ) {
			foreach ( $items as $rank => $candidate ) {
				$key = (string) $candidate['key'];

				if ( ! isset( $merged[ $key ] ) ) {
					$merged[ $key ] = [
						'key'     => $key,
						'post_id' => (int) $candidate['post_id'],
						'title'   => (string) $candidate['title'],
						'content' => (string) $candidate['content'],
						'tokens'  => (int) $candidate['tokens'],
						'score'   => null,
						'lexical' => null,
						'fused'   => 0.0,
					];
				}

				$merged[ $key ][ $field ] = (float) $candidate[ $field ];
				$merged[ $key ]['fused'] += $weight / ( $k + $rank + 1 );
			}
		}

		$terms = array_merge( DB_Table::query_terms( $query ), DB_Table::query_segments( $query ) );

		foreach ( $merged as &$candidate ) {
			if ( self::title_matches( $candidate['title'], $terms ) ) {
				$candidate['fused'] += (float) $settings['title_weight'] / $k;
			}
		}
		unset( $candidate );

		usort(
			$merged,
			function ( $a, $b ) {
				return $b['fused'] <=> $a['fused'];
			}
		);

		return $merged;
	}

	/**
	 * The candidates competitive with the list's best match.
	 *
	 * @param array<int, Candidate> $items Candidates, best first.
	 * @param 'score'|'lexical'     $field The score to compare.
	 *
	 * @return array<int, Candidate>
	 */
	private static function within_cutoff( $items, $field ) {
		if ( empty( $items ) ) {
			return [];
		}

		$cutoff = self::relative_score_cutoff( (float) $items[0][ $field ] );

		return array_values(
			array_filter(
				$items,
				function ( $candidate ) use ( $cutoff, $field ) {
					return (float) $candidate[ $field ] >= $cutoff;
				}
			)
		);
	}

	/**
	 * Whether a query term appears in a title.
	 *
	 * @param string             $title The chunk's title.
	 * @param array<int, string> $terms Query words and segments.
	 *
	 * @return bool
	 */
	private static function title_matches( $title, $terms ) {
		foreach ( $terms as $term ) {
			if ( false !== mb_stripos( $title, $term ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the context blob from the ranked candidates, best first, within
	 * the token budget. Every candidate is traced; the ones that did not fit
	 * are marked so the Messages screen can show what the model never saw.
	 * Vector source links keep their score cutoff. Keyword-only source links
	 * require the best query-term coverage among keyword candidates.
	 *
	 * @param array<int, FusedCandidate> $ranked           Fused candidates, best first.
	 * @param int                        $tokens_threshold Context token budget.
	 * @param array<string, int>         $keyword_matches  Query patterns each keyword candidate matches, by key.
	 *
	 * @return array{0: string, 1: int} The context, and how many chunks it holds.
	 */
	private function assemble_context( $ranked, $tokens_threshold, array $keyword_matches ) {
		$context         = '';
		$used            = 0;
		$included        = 0;
		$vector_scores   = [];
		$lexical_only    = [];
		$keyword_sources = self::keyword_source_keys( $keyword_matches );

		foreach ( $ranked as $candidate ) {
			$trace                                   = [
				'post_id' => (int) $candidate['post_id'],
				'title'   => (string) $candidate['title'],
				'score'   => null === $candidate['score'] ? null : round( (float) $candidate['score'], 4 ),
				'lexical' => null === $candidate['lexical'] ? null : round( (float) $candidate['lexical'], 4 ),
				'tokens'  => (int) $candidate['tokens'],
			];
			$this->chunk_scores[ $candidate['key'] ] = [
				'score'   => $trace['score'],
				'lexical' => $trace['lexical'],
			];

			if ( $used + $candidate['tokens'] > $tokens_threshold ) {
				$trace['included']       = false;
				$this->retrieval_trace[] = $trace;
				continue;
			}

			$context .= "\n ===START POST=== " . $candidate['title'] . ' - ' . $candidate['content'] . ' ===END POST===';
			$used    += (int) $candidate['tokens'];
			++$included;

			$this->retrieval_trace[] = $trace;

			$post_id = (int) $candidate['post_id'];

			if ( empty( $post_id ) ) {
				continue;
			}

			if ( null !== $candidate['score'] ) {
				$vector_scores[ $post_id ] = max( $vector_scores[ $post_id ] ?? 0.0, (float) $candidate['score'] );
			} elseif ( isset( $keyword_sources[ $candidate['key'] ] ) ) {
				$lexical_only[ $post_id ] = $post_id;
			}
		}

		$this->source_post_ids = array_values( array_unique( array_merge( $this->rank_sources( $vector_scores ), array_values( array_diff_key( $lexical_only, $vector_scores ) ) ) ) );

		return [ $context, $included ];
	}

	/**
	 * InnoDB's default FULLTEXT stopwords (INNODB_FT_DEFAULT_STOPWORD): the
	 * keyword search never matches them, so coverage must not count them.
	 *
	 * @var array<int, string>
	 */
	const INNODB_STOPWORDS = [ 'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www' ];

	/**
	 * Words of three or more letters that carry no topic, left out of the
	 * diagnostic coverage: the index's stopwords plus common English
	 * pronouns, auxiliaries and question scaffolding ("can you tell me").
	 * The platform keeps the same list.
	 *
	 * @var array<int, string>
	 */
	const COVERAGE_STOPWORDS = [ 'about', 'above', 'after', 'again', 'against', 'all', 'also', 'and', 'any', 'are', 'aren', 'been', 'before', 'being', 'below', 'between', 'both', 'but', 'can', 'cannot', 'com', 'could', 'couldn', 'did', 'didn', 'does', 'doesn', 'doing', 'don', 'done', 'during', 'each', 'either', 'else', 'even', 'ever', 'every', 'few', 'for', 'from', 'further', 'get', 'gets', 'getting', 'give', 'got', 'had', 'hadn', 'has', 'hasn', 'have', 'haven', 'having', 'hello', 'her', 'here', 'hers', 'herself', 'hey', 'him', 'himself', 'his', 'how', 'however', 'into', 'isn', 'its', 'itself', 'just', 'know', 'let', 'lets', 'like', 'may', 'might', 'more', 'most', 'much', 'must', 'myself', 'need', 'needs', 'neither', 'nor', 'not', 'now', 'once', 'only', 'other', 'others', 'our', 'ours', 'ourselves', 'out', 'own', 'per', 'please', 'same', 'shall', 'she', 'should', 'shouldn', 'since', 'some', 'such', 'tell', 'than', 'thank', 'thanks', 'that', 'the', 'their', 'theirs', 'them', 'themselves', 'then', 'there', 'these', 'they', 'this', 'those', 'though', 'through', 'thus', 'too', 'und', 'until', 'upon', 'very', 'want', 'wants', 'was', 'wasn', 'were', 'weren', 'what', 'whatever', 'when', 'whenever', 'where', 'whether', 'which', 'while', 'who', 'whom', 'whose', 'why', 'will', 'with', 'within', 'without', 'won', 'would', 'wouldn', 'www', 'yes', 'yet', 'you', 'your', 'yours', 'yourself', 'yourselves' ];

	/**
	 * Keyword candidates eligible for source links, independent of term frequency.
	 *
	 * @param array<string, int> $matches Query patterns each keyword candidate matches, by key.
	 *
	 * @return array<string, true> Candidate keys with the best positive coverage.
	 */
	private static function keyword_source_keys( array $matches ): array {
		if ( empty( $matches ) ) {
			return [];
		}

		$best = max( $matches );

		return array_fill_keys( array_keys( array_filter( $matches, fn( $count ) => $count > 0 && $count === $best ) ), true );
	}

	/**
	 * How many of the query's terms each keyword candidate contains (title
	 * and text). Indexed words match prefixes; segments match substrings,
	 * as in lexical_search(). The diagnostic counts every content word: no
	 * term cap, with COVERAGE_STOPWORDS left out. The platform mirrors the
	 * diagnostic with the default locale's accent folding; the shared cases
	 * live in tests/php/unit/fixtures/keyword-coverage.json.
	 *
	 * @since 2.1.0
	 *
	 * @param array<int, array{key: string, title: string, content: string}> $candidates Keyword candidates.
	 * @param string                                                         $query      The keyword query.
	 * @param string                                                         $locale     Accent-folding locale; '' for the site's.
	 * @param bool                                                           $diagnostic Use the diagnostic's rules instead of the search's.
	 *
	 * @return KeywordCoverage Pattern count, and the patterns each candidate matches by key.
	 */
	public static function keyword_coverage( array $candidates, string $query, string $locale = '', bool $diagnostic = false ): array {
		$normalize = static function ( string $text ) use ( $locale ): string {
			// Fold Latin accents without stripping vowel signs in other scripts.
			$text = (string) preg_replace( '/(?<=\p{Latin})\p{M}+/u', '', $text );
			return mb_strtolower( remove_accents( $text, $locale ) );
		};
		$terms     = $diagnostic ? DB_Table::query_terms( $query, null ) : DB_Table::query_terms( $query );
		$segments  = $diagnostic ? DB_Table::query_segments( $query, null ) : DB_Table::query_segments( $query );
		if ( empty( $terms ) ) {
			$segments = array_merge( $segments, $diagnostic ? DB_Table::query_short_words( $query, null ) : DB_Table::query_short_words( $query ) );
		}
		// The index ignores its stopwords, so they must not count here either.
		$terms    = array_diff( array_unique( array_map( $normalize, $terms ) ), $diagnostic ? self::COVERAGE_STOPWORDS : self::INNODB_STOPWORDS );
		$segments = array_unique( array_map( $normalize, $segments ) );
		$patterns = [];
		foreach ( array_diff( $terms, $segments ) as $term ) {
			$patterns[] = '/(?<![\p{L}\p{N}_])' . preg_quote( $term, '/' ) . '/u';
		}
		foreach ( $segments as $segment ) {
			$patterns[] = '/' . preg_quote( $segment, '/' ) . '/u';
		}

		$matches = [];
		foreach ( $candidates as $candidate ) {
			$text  = $normalize( $candidate['title'] . ' ' . $candidate['content'] );
			$count = 0;
			foreach ( $patterns as $pattern ) {
				$count += 1 === preg_match( $pattern, $text ) ? 1 : 0;
			}
			$matches[ $candidate['key'] ] = $count;
		}

		return [
			'terms'   => count( $patterns ),
			'matches' => $matches,
		];
	}

	/**
	 * Diagnostic coverage of the version of the question the hits cover best:
	 * a rewritten follow-up is judged on the message or its rewrite, not both
	 * at once. Each version is measured on its first 2,000 characters (one
	 * pattern per word, so a huge message stays cheap), with accents folded
	 * by the default locale. Ties go to the earlier version. Mirrors the
	 * platform's KeywordCoverage::best().
	 *
	 * @since 2.1.0
	 *
	 * @param array<int, array{key: string, title: string, content: string}> $candidates Keyword candidates.
	 * @param string[]                                                       $questions  Versions of the question, the visitor's message first.
	 *
	 * @return KeywordCoverage The best-covered version's coverage.
	 */
	public static function best_keyword_coverage( array $candidates, array $questions ): array {
		$best = null;

		foreach ( array_unique( array_filter( array_map( 'trim', $questions ), static fn( string $question ): bool => '' !== $question ) ) as $question ) {
			$coverage = self::keyword_coverage( $candidates, mb_substr( $question, 0, 2000 ), 'en_US', true );

			if ( null === $best || ( 0 === $best['terms'] && $coverage['terms'] > 0 ) || ( $coverage['terms'] > 0 && self::coverage_ratio( $coverage ) > self::coverage_ratio( $best ) ) ) {
				$best = $coverage;
			}
		}

		return $best ?? [
			'terms'   => 0,
			'matches' => [],
		];
	}

	/**
	 * The best candidate's share of the query's terms, 0–1.
	 *
	 * @since 2.1.0
	 *
	 * @param array $coverage See keyword_coverage().
	 * @phpstan-param KeywordCoverage $coverage
	 *
	 * @return float|null Null when the query has no terms to measure.
	 */
	public static function coverage_ratio( array $coverage ): ?float {
		if ( 0 === $coverage['terms'] ) {
			return null;
		}

		return round( ( empty( $coverage['matches'] ) ? 0 : max( $coverage['matches'] ) ) / $coverage['terms'], 4 );
	}

	/**
	 * Compare two matched articles by score, highest first.
	 *
	 * @since 1.5.1
	 *
	 * @param array<string, mixed> $a First article, with a `score` key.
	 * @param array<string, mixed> $b Second article, with a `score` key.
	 *
	 * @return int
	 */
	private static function compare_by_score( $a, $b ) {
		return $b['score'] <=> $a['score'];
	}

	/**
	 * The minimum score a vector chunk must reach relative to the best vector
	 * match. Keyword candidates do not use this cutoff.
	 *
	 * An absolute score cannot tell an answerable question from an
	 * unanswerable one — a specific question about one table row scores lower
	 * against its (correct) page than an off-topic question scores against a
	 * tangential one. So above the vector noise floor, vector chunks are kept
	 * relative to the best vector match for this query, and the model judges from
	 * the retrieved text itself whether the question can be answered.
	 *
	 * @since 1.5.1
	 *
	 * @param float $top_score The best similarity score for this query.
	 *
	 * @return float
	 */
	private static function relative_score_cutoff( $top_score ) {
		/**
		 * Filters how close to the best vector match a vector chunk must score,
		 * as a ratio (0–1). A higher value keeps only near-equal vector matches;
		 * 0 keeps every vector hit above the similarity threshold. Keyword hits
		 * are not cut by this ratio.
		 *
		 * @since 1.5.1
		 *
		 * @param float $ratio The minimum score ratio relative to the best match. Default 0.6.
		 */
		$ratio = (float) apply_filters( 'hyve_context_score_ratio', 0.6 );

		if ( $ratio <= 0 ) {
			return 0.0;
		}

		return $top_score * min( 1.0, $ratio );
	}

	/**
	 * Order de-duplicated sources by relevance, drop weak matches and return
	 * their post IDs.
	 *
	 * A single fixed score cutoff does not travel well — the score of a genuinely
	 * relevant match varies a lot between queries — so sources are kept relative
	 * to the best match: anything scoring within a ratio of the top result is
	 * kept, and the low-scoring stragglers that merely cleared the context
	 * threshold are dropped. The strongest source is always retained.
	 *
	 * @since 1.4.2
	 *
	 * @param array<int|string, float> $source_scores Map of source post ID to its best score.
	 *
	 * @return array<int, int|string> Post IDs ordered by score, highest first.
	 */
	private function rank_sources( $source_scores ) {
		if ( empty( $source_scores ) ) {
			return [];
		}

		arsort( $source_scores );

		$top_score = reset( $source_scores );

		/**
		 * Filters how close to the best match a source must score to be shown as
		 * a source link, as a ratio of the top score (0–1). A higher value keeps
		 * only near-equal matches; 0 keeps everything above the context threshold.
		 *
		 * @since 1.4.2
		 *
		 * @param float $ratio The minimum score ratio relative to the best match. Default 0.8.
		 */
		$ratio     = (float) apply_filters( 'hyve_source_link_score_ratio', 0.8 );
		$threshold = $top_score * $ratio;

		$source_scores = array_filter(
			$source_scores,
			function ( $score ) use ( $threshold ) {
				return $score >= $threshold;
			}
		);

		return array_keys( $source_scores );
	}

	/**
	 * Get Similarity.
	 *
	 * @param array<int, float> $message_vector Message vector.
	 * @param float             $similarity_score_threshold Cosine similarity score.
	 * @param int               $tokens_threshold Tokens threshold for final data.
	 * @param string            $query Optional. The visitor's question, for the keyword search. Default ''.
	 * @param string[]          $questions Optional. The versions of the question keyword coverage picks the best of (the message and its rewrite). Default the query.
	 *
	 * @return string The matched chunks, or the whole knowledge base when it fits the token budget.
	 */
	public function search_knowledge_base( $message_vector, $similarity_score_threshold = 0.25, $tokens_threshold = 2000, $query = '', $questions = [] ) {
		$this->source_post_ids = [];
		$this->retrieval_trace = [];
		$this->chunk_scores    = [];
		$this->retrieval_stats = null;

		/**
		 * Filters the token budget for the knowledge base context sent with a
		 * chat message. A knowledge base within the budget is sent whole, in
		 * source order; otherwise matched chunks are added best-first until
		 * the budget is full. A larger budget lets more of the knowledge base
		 * reach the model at a higher API cost per message.
		 *
		 * @since 1.5.1
		 *
		 * @param int $tokens_threshold Maximum context tokens. Default 2000.
		 */
		$tokens_threshold = (int) apply_filters( 'hyve_chat_context_token_limit', $tokens_threshold );

		$settings     = self::hybrid_settings();
		$limit        = max( 1, (int) $settings['candidates'] );
		$query        = trim( (string) $query );
		$vector       = [];
		$backend      = null;
		$vector_limit = null;

		if ( ! empty( $message_vector ) ) {
			$vector = null;

			// Local vectors stay complete while Qdrant is migrating or unavailable.
			if ( Qdrant_API::is_active() && ! Qdrant_API::has_pending_migration() ) {
				$vector       = $this->vector_candidates_qdrant( $message_vector, $similarity_score_threshold, $limit );
				$backend      = 'qdrant';
				$vector_limit = min( Qdrant_API::SEARCH_LIMIT, $limit );
			}

			if ( null === $vector ) {
				$vector       = $this->vector_candidates_wp( $message_vector, $similarity_score_threshold, $limit );
				$backend      = 'local';
				$vector_limit = $limit;
			}
		}

		$lexical = '' !== $query ? $this->lexical_candidates( $query, $limit ) : [];
		// A failed keyword query was not measured; retrieval goes on without it.
		$keyword_ran = '' !== $query && null !== $lexical;
		$lexical     = $lexical ?? [];
		// The stats use the diagnostic's rules on the better-covered version
		// of the question, as the platform does; source links keep the
		// search's rules and the site's folding.
		$keyword_query = mb_substr( $query, 0, 2000 );
		$coverage      = $keyword_ran ? self::best_keyword_coverage( $lexical, empty( $questions ) ? [ $query ] : $questions ) : null;
		$matches       = null === $coverage ? [] : $coverage['matches'];
		$link_matches  = '' !== $query ? self::keyword_coverage( $lexical, $query )['matches'] : [];

		list( $context, $scored_used ) = $this->assemble_context( $this->fuse_candidates( $vector, $lexical, $query, $settings ), $tokens_threshold, $link_matches );

		$top_score = null === $backend || empty( $vector ) ? null : (float) $vector[0]['score'];
		$terms     = null === $coverage ? 0 : $coverage['terms'];

		$this->retrieval_stats = [
			'version'               => 1,
			'keyword_query'         => $keyword_query,
			'vector_backend'        => $backend,
			'vector_limit'          => $vector_limit,
			'keyword_limit'         => $limit,
			'vector_floor'          => (float) $similarity_score_threshold,
			'vector_above_floor'    => null === $backend ? null : count( $vector ),
			'vector_within_cutoff'  => null === $backend ? null : count( self::within_cutoff( $vector, 'score' ) ),
			'vector_top_score'      => null === $top_score ? null : round( $top_score, 4 ),
			'vector_cutoff'         => null === $top_score ? null : round( self::relative_score_cutoff( $top_score ), 4 ),
			// Keyword hits are not cut here; the platform cuts them by ratio.
			'keyword_hits'          => $keyword_ran ? count( $lexical ) : null,
			'keyword_within_cutoff' => $keyword_ran ? count( $lexical ) : null,
			'keyword_matching_hits' => $terms > 0 ? count( array_filter( $matches ) ) : null,
			'scored_used'           => $scored_used,
			'used'                  => $scored_used,
			'keyword_term_count'    => $terms > 0 ? $terms : null,
			'keyword_matched_terms' => $terms > 0 ? ( empty( $matches ) ? 0 : max( $matches ) ) : null,
			'keyword_coverage'      => null === $coverage ? null : self::coverage_ratio( $coverage ),
		];

		// A knowledge base that fits the budget goes in whole: same cost, and
		// no gamble on the threshold. The scored search still picks the sources.
		$this->retrieval_mode = 'similarity';

		if ( $this->table->get_total_tokens() <= $tokens_threshold ) {
			$full = $this->full_context( $tokens_threshold );

			if ( '' !== $full ) {
				$context                       = $full;
				$this->retrieval_mode          = 'kb_full_context';
				$this->retrieval_stats['used'] = count( $this->retrieval_trace );
			}
		}

		return $context;
	}

	/**
	 * Every chunk as context, in source order; nothing when the chunks add up
	 * to more than the budget, which a stale cached total can claim they do
	 * not. The trace lists them all as included, keeping the score the search
	 * gave the ones it matched.
	 *
	 * @param int $tokens_threshold Maximum context tokens.
	 *
	 * @return string
	 */
	private function full_context( int $tokens_threshold ): string {
		$context = '';
		$trace   = [];
		$tokens  = 0;

		foreach ( $this->table->get_all_chunks() as $chunk ) {
			$tokens += intval( $chunk->token_count );

			if ( $tokens_threshold < $tokens ) {
				return '';
			}

			$context .= "\n ===START POST=== " . $chunk->post_title . ' - ' . $chunk->post_content . ' ===END POST===';
			$scores   = $this->chunk_scores[ self::candidate_key( intval( $chunk->post_id ), $chunk->post_content ) ] ?? [];
			$trace[]  = [
				'post_id' => intval( $chunk->post_id ),
				'title'   => (string) $chunk->post_title,
				'score'   => $scores['score'] ?? null,
				'lexical' => $scores['lexical'] ?? null,
				'tokens'  => intval( $chunk->token_count ),
			];
		}

		if ( '' !== $context ) {
			$this->retrieval_trace = $trace;
		}

		return $context;
	}

	/**
	 * Whether the knowledge base has nothing to answer from.
	 *
	 * @return bool
	 */
	private function kb_is_empty(): bool {
		if ( Hyve_Connect::is_active() ) {
			$stats = Hyve_Connect::instance()->stats();

			// An unreachable platform is not an empty knowledge base.
			return isset( $stats['kb']['chunks'] ) && 0 === (int) $stats['kb']['chunks'];
		}

		return 0 === (int) $this->table->get_count();
	}

	/**
	 * Get what the last knowledge base search retrieved.
	 *
	 * @return array{sources: array<int, int|string>, chunks: array<int, array<string, mixed>>, stats: RetrievalStats|null}
	 */
	public function get_last_retrieval() {
		return [
			'sources' => $this->source_post_ids,
			'chunks'  => $this->retrieval_trace,
			'stats'   => $this->retrieval_stats,
		];
	}

	/**
	 * Whether a message should be passed to the retrieval query rewriter.
	 *
	 * Rewrite every non-empty message with history so references resolve in
	 * any language. The model returns self-contained questions unchanged.
	 * Mirrored by the platform's RetrievalQuery::needsRewrite().
	 *
	 * @since 2.1.0
	 *
	 * @param string $message     The current user message.
	 * @param bool   $has_history Whether the conversation has earlier turns.
	 *
	 * @return bool
	 */
	public static function needs_query_rewrite( $message, $has_history ) {
		return $has_history && '' !== trim( (string) $message );
	}

	/**
	 * The text to search for once a message is rewritten: the rewrite alone,
	 * or for a long message its own wording followed by the rewrite. The
	 * character limit also protects details in scripts without spaces. Mirrored
	 * by the platform's RetrievalQuery::searchText().
	 *
	 * @since 2.1.0
	 *
	 * @param string $message   The current user message.
	 * @param string $rewritten The standalone rewrite.
	 *
	 * @return string
	 */
	public static function rewritten_retrieval_text( $message, $rewritten ) {
		$words = preg_split( '/\s+/u', trim( (string) $message ) );

		if ( ( is_array( $words ) && count( $words ) > self::REWRITE_LONG_WORDS ) || mb_strlen( trim( (string) $message ) ) > self::REWRITE_LONG_CHARS ) {
			return $message . "\n" . $rewritten;
		}

		return $rewritten;
	}

	/**
	 * Build the text used for knowledge base retrieval.
	 *
	 * Retrieval embeds this text and searches the knowledge base with it. A
	 * first message is used as sent. Every later message is passed to a small
	 * model to resolve references; self-contained questions stay unchanged.
	 * When the rewrite fails, the message is searched as sent.
	 *
	 * @param string     $message   The current user message.
	 * @param int|string $record_id The thread post ID, when the conversation exists.
	 * @param string     $thread_id The OpenAI conversation ID, when one exists.
	 *
	 * @return string
	 */
	private function build_retrieval_query( $message, $record_id, $thread_id = '' ) {
		$history = [];

		$this->query_rewritten = false;

		if ( ! empty( $record_id ) && 'hyve_threads' === get_post_type( (int) $record_id ) ) {
			$thread_data = get_post_meta( (int) $record_id, '_hyve_thread_data', true );

			if ( is_array( $thread_data ) ) {
				$history = $thread_data;
			}
		}

		/**
		 * Filters how many recent turns the retrieval query rewrite sees.
		 *
		 * Set to 0 to disable the rewrite and search with the current message
		 * only.
		 *
		 * @since 1.5.0
		 * @since 2.1.0 Counts visitor and bot turns shown to the rewrite model
		 *              instead of visitor messages blended into the query.
		 *
		 * @param int    $count     Number of most recent turns to include. Default 6.
		 * @param string $thread_id The OpenAI conversation ID, when one exists.
		 */
		$count = (int) apply_filters( 'hyve_retrieval_history_count', 6, $thread_id );

		/**
		 * Filters the per-turn character cap for the retrieval query rewrite.
		 *
		 * Keeps a single long turn from bloating the rewrite prompt.
		 *
		 * @since 1.5.0
		 *
		 * @param int $length Maximum characters kept per turn. Default 500.
		 */
		$length = (int) apply_filters( 'hyve_retrieval_history_message_length', 500 );

		$turns = [];

		foreach ( $history as $entry ) {
			if ( empty( $entry['message'] ) || ! isset( $entry['sender'] ) || ! in_array( $entry['sender'], [ 'user', 'bot' ], true ) ) {
				continue;
			}

			$text = trim( wp_strip_all_tags( (string) $entry['message'] ) );

			if ( '' === $text ) {
				continue;
			}

			$turns[] = [
				'role' => 'bot' === $entry['sender'] ? 'assistant' : 'user',
				'text' => mb_substr( $text, 0, $length ),
			];
		}

		$query = $message;

		if ( $count > 0 && self::needs_query_rewrite( $message, ! empty( $turns ) ) ) {
			$rewritten = OpenAI::instance()->rewrite_query( $message, array_slice( $turns, - $count ) );

			if ( is_string( $rewritten ) && '' !== $rewritten && $rewritten !== $message ) {
				$query                 = self::rewritten_retrieval_text( $message, $rewritten );
				$this->query_rewritten = true;
			}
		}

		/**
		 * Filters the final text used for knowledge base retrieval.
		 *
		 * Allows replacing the query, rewritten or not, before it is embedded
		 * and searched.
		 *
		 * @since 1.5.0
		 *
		 * @param string                            $query   The retrieval query.
		 * @param string                            $message The current user message.
		 * @param array<int, array<string, mixed>>  $history The thread history considered.
		 */
		return apply_filters( 'hyve_retrieval_query', $query, $message, $history );
	}

	/**
	 * Resolve a public source link for a knowledge base source post.
	 *
	 * Returns a link only for publicly accessible content. Regular WordPress
	 * posts are linked when their visibility is public; other source types
	 * (e.g. the pro plugin's website links or custom data) are handled through
	 * the `hyve_chat_source_link` filter.
	 *
	 * @since 1.4.2
	 *
	 * @param int|string $post_id Source post ID.
	 *
	 * @return string Public URL, or empty string when no link should be shown.
	 */
	private function resolve_source_link( $post_id ) {
		$default   = '';
		$source_id = (int) $post_id;
		$post_type = get_post_type( $source_id );

		if (
			$post_type &&
			'public' === $this->get_post_visibility( $source_id ) &&
			is_post_type_viewable( $post_type )
		) {
			$permalink = get_permalink( $source_id );
			$default   = $permalink ? $permalink : '';
		}

		/**
		 * Filters the public source link appended to a chat answer.
		 *
		 * Return an empty string to omit the link (for content that is not
		 * publicly accessible, such as custom data). The pro plugin uses this
		 * to resolve website-URL sources and to suppress links for custom data.
		 *
		 * @since 1.4.2
		 *
		 * @param string     $default The default resolved URL (empty for non-public content).
		 * @param int|string $post_id The source post ID.
		 */
		$url = apply_filters( 'hyve_chat_source_link', $default, $post_id );

		return ! empty( $url ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * Append a "Answer provided based on" source link to a chat response.
	 *
	 * @since 1.4.2
	 *
	 * @param string $response The chat response HTML.
	 * @param string $run_id   The run ID used to look up the stored source.
	 *
	 * @return string The response, with the source link appended when available.
	 */
	private function append_source_link( $response, $run_id ) {
		$transient_key = 'hyve_source_' . $run_id;
		$post_ids      = get_transient( $transient_key );
		delete_transient( $transient_key );

		return $this->maybe_append_source_link( $response, $post_ids );
	}

	/**
	 * Whether a platform result says the knowledge base was empty.
	 *
	 * @param array<string, mixed> $result The platform job result.
	 *
	 * @return bool
	 */
	public static function connect_kb_empty( $result ): bool {
		return isset( $result['retrieval'] ) && 'kb_empty' === $result['retrieval'];
	}

	/**
	 * Resolve a Connect chat result to its final reply text, shared by the poll
	 * and stream response paths: the model reply plus an optional source link,
	 * or the unanswered fallback.
	 *
	 * @param array<string, mixed> $result     The platform job result.
	 * @param array<string, mixed> $settings   Hyve settings (reads show_source_link).
	 * @param string               $unanswered Message shown when the KB could not answer.
	 *
	 * @return array{answered: bool, reply: string, final: string}
	 */
	public function connect_reply_final( $result, $settings, $unanswered ) {
		$answered = ! empty( $result['answered'] );
		$reply    = isset( $result['reply'] ) ? OpenAI::sanitize_chat_response( (string) $result['reply'] ) : '';

		if ( ! $answered ) {
			return [
				'answered' => false,
				'reply'    => $reply,
				'final'    => $unanswered,
			];
		}

		$final = $reply;

		if ( ! empty( $settings['show_source_link'] ) && ! empty( $result['sources'] ) ) {
			$final = $this->maybe_append_source_link( $final, array_column( $result['sources'], 'id' ) );
		}

		return [
			'answered' => true,
			'reply'    => $reply,
			'final'    => $final,
		];
	}

	/**
	 * Append source links to a chat response for the publicly accessible sources.
	 *
	 * Renders up to a filterable number of links (default 3), keeping the highest
	 * scoring public sources and skipping any that have no public URL.
	 *
	 * @since 1.4.2
	 *
	 * @param string                            $response The chat response HTML.
	 * @param array<int, int|string>|int|string $post_ids Source post IDs, ordered by relevance. A single ID is accepted for convenience.
	 *
	 * @return string
	 */
	public function maybe_append_source_link( $response, $post_ids ) {
		if ( empty( $post_ids ) ) {
			return $response;
		}

		$post_ids = is_array( $post_ids ) ? $post_ids : [ $post_ids ];

		/**
		 * Filters the maximum number of source links appended to a chat answer.
		 *
		 * @since 1.4.2
		 *
		 * @param int $limit The maximum number of source links. Default 3.
		 */
		$limit = (int) apply_filters( 'hyve_source_link_limit', 3 );

		if ( $limit < 1 ) {
			return $response;
		}

		$links = [];

		foreach ( $post_ids as $post_id ) {
			$link = $this->build_source_link( $post_id, count( $links ) + 1 );

			if ( '' === $link ) {
				continue;
			}

			$links[] = $link;

			if ( count( $links ) >= $limit ) {
				break;
			}
		}

		if ( empty( $links ) ) {
			return $response;
		}

		$intro = '<span class="hyve-source__intro">' . esc_html__( 'Sources', 'hyve-lite' ) . '</span>';

		return $response . '<div class="hyve-source">' . $intro . implode( '', $links ) . '</div>';
	}

	/**
	 * Build the markup for a single numbered source link, or an empty string
	 * when the source is not publicly accessible.
	 *
	 * @since 1.4.2
	 *
	 * @param int|string $post_id The source post ID.
	 * @param int        $number  The 1-based position shown on the citation chip.
	 *
	 * @return string
	 */
	private function build_source_link( $post_id, $number ) {
		if ( empty( $post_id ) ) {
			return '';
		}

		$url = $this->resolve_source_link( $post_id );

		if ( empty( $url ) ) {
			return '';
		}

		$title = get_the_title( (int) $post_id );
		$title = ! empty( $title ) ? $title : $url;

		/* translators: 1: citation number, 2: source page title. */
		$label = sprintf( __( 'Source %1$d: %2$s', 'hyve-lite' ), $number, $title );

		return sprintf(
			'<a class="hyve-source__link" href="%1$s" target="_blank" rel="noopener noreferrer" aria-label="%2$s">%3$d<span class="hyve-source__label">%4$s</span></a>',
			esc_url( $url ),
			esc_attr( $label ),
			(int) $number,
			esc_html( $title )
		);
	}

	/**
	 * Whether the requesting IP has exceeded the chat rate limit. Fixed-window
	 * per-IP counters (filterable window => max), so a steady visitor is fine
	 * but a flood is capped before it reaches the metered backend.
	 *
	 * @return bool
	 */
	private function chat_rate_limited() {
		// REMOTE_ADDR is the transport peer (not a spoofable forwarded header);
		// validate it and key the coarse throttle on it.
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? wp_unslash( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as an IP on the next line.
		$ip  = filter_var( $raw, FILTER_VALIDATE_IP );

		if ( ! $ip ) {
			return false;
		}

		$limits = apply_filters(
			'hyve_chat_rate_limits',
			[
				MINUTE_IN_SECONDS => 15,
				HOUR_IN_SECONDS   => 100,
			]
		);

		$base = 'hyve_chat_rl_' . md5( $ip );

		foreach ( $limits as $window => $max ) {
			$key   = $base . '_' . $window . '_' . (int) floor( time() / $window );
			$count = (int) get_transient( $key );

			if ( $count >= $max ) {
				return true;
			}

			set_transient( $key, $count + 1, $window );
		}

		return false;
	}

	/**
	 * Send chat.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	public function send_chat( $request ) {
		$is_admin           = current_user_can( 'manage_options' );
		$this->retry_record = null;

		// Only the admin live preview may keep its turns out of Messages.
		$is_test = $is_admin && (bool) $request->get_param( 'is_test' );

		$stream_token = 'stream' !== $request->get_param( 'mode' ) ? (string) $request->get_param( 'stream_token' ) : '';

		// A turn the stream already answered is served, not asked again, so it is no new request.
		if ( '' !== $stream_token && self::stream_answered( $stream_token ) ) {
			return rest_ensure_response( $this->served_stream_turn( $stream_token, $request ) );
		}

		// Public chat is metered (platform allowance in Connect mode, the site's
		// OpenAI key otherwise). Throttle logged-out visitors per IP so a loop
		// cannot drain the allowance; admins (the preview) are exempt.
		if ( ! $is_admin && $this->chat_rate_limited() ) {
			$this->record_rate_limited_event( $request->get_param( 'record_id' ) );

			return rest_ensure_response(
				[
					'error' => __( 'You are sending messages too quickly. Please wait a moment and try again.', 'hyve-lite' ),
					'code'  => 'rate_limited',
				]
			);
		}

		$max_length = self::max_message_length();
		$message    = (string) $request->get_param( 'message' );

		// Refused before anything is sent or stored. The platform measures the message as sent.
		if (
			self::typed_length( $message ) > $max_length ||
			( Hyve_Connect::is_active() && mb_strlen( $message ) > Hyve_Connect::MAX_MESSAGE_LENGTH )
		) {
			return rest_ensure_response(
				[
					'error' => esc_html(
						sprintf(
							// translators: %s: the maximum number of characters.
							__( 'Your message is too long. Please keep it under %s characters.', 'hyve-lite' ),
							number_format_i18n( $max_length )
						)
					),
					'code'  => 'message_too_long',
				]
			);
		}

		if ( '' !== $stream_token ) {
			$fallback = $this->stream_fallback( $stream_token, $request );

			if ( null !== $fallback ) {
				return rest_ensure_response( $fallback );
			}
		}

		$prepared = $this->prepare_chat( $request );

		if ( is_wp_error( $prepared ) ) {
			$error_data = $prepared->get_error_data();
			$error      = $this->get_error_message( $prepared );

			$this->record_chat_failure(
				(string) $request->get_param( 'thread_id' ),
				$request->get_param( 'record_id' ),
				(string) $request->get_param( 'message' ),
				$is_test,
				(string) $prepared->get_error_code(),
				$error,
				is_array( $error_data ) && ! empty( $error_data['categories'] ) && is_array( $error_data['categories'] ) ? $error_data['categories'] : []
			);

			return rest_ensure_response(
				[
					// The widget renders this as HTML, so the default message is
					// escaped as on the other paths that send it.
					'error' => 'kb_empty' === $prepared->get_error_code() ? esc_html( $error ) : $error,
					'code'  => $prepared->get_error_code(),
				]
			);
		}

		$request_record = $request->get_param( 'record_id' );
		$request_record = $request_record ? $request_record : null;

		// Streaming path: stash the prepared turn and hand back a token the
		// streaming endpoint (admin-ajax) will use to generate and record the
		// reply. The user message is recorded there, once, when the reply lands.
		if ( 'stream' === $request->get_param( 'mode' ) ) {
			$token = wp_generate_password( 24, false );

			// A token goes out only with its turn marker and job both stored;
			// without one the widget sends the turn again through the poll flow.
			$stored = set_transient( self::STREAM_TURN_PREFIX . $token, 1, HOUR_IN_SECONDS ) && set_transient(
				'hyve_stream_job_' . $token,
				[
					'thread_id'       => $prepared['thread_id'],
					'record_id'       => $request_record,
					'message'         => $prepared['message'],
					'context'         => $prepared['context'],
					'is_test'         => $is_test,
					'source_post_ids' => $this->source_post_ids,
					'page'            => isset( $prepared['page'] ) ? $prepared['page'] : null,
					'debug'           => $this->chat_debug,
					'turn'            => true,
				],
				5 * MINUTE_IN_SECONDS
			);

			$setup = [
				'thread_id' => $prepared['thread_id'],
				'record_id' => $request_record,
			] + $this->context_for_caller( $prepared['context'] );

			if ( ! $stored ) {
				delete_transient( self::STREAM_TURN_PREFIX . $token );

				return rest_ensure_response( $setup );
			}

			return rest_ensure_response( array_merge( $setup, [ 'stream_token' => $token ] ) );
		}

		// Connect mode has no OpenAI background run; the platform answers in one
		// synchronous call. Buffer it and hand back a token the poll flow reads.
		if ( Hyve_Connect::is_active() ) {
			return $this->send_chat_connect( $prepared, $is_test, $request_record );
		}

		// Default path: background run + client polling (unchanged behavior).
		$thread_id = $prepared['thread_id'];
		$query_run = $this->create_background_run( $prepared['context'], $prepared['message'], $thread_id );

		if ( is_wp_error( $query_run ) ) {
			$this->record_chat_failure(
				(string) $thread_id,
				$request_record,
				$prepared['message'],
				$is_test,
				(string) $query_run->get_error_code(),
				$this->get_error_message( $query_run )
			);

			return rest_ensure_response( [ 'error' => $this->get_error_message( $query_run ) ] );
		}

		// Test chats from the admin live preview are not recorded as threads, so
		// they never pollute the conversation history or the analytics charts.
		$record_id = $is_test ? null : $this->turn_record( $thread_id, $request_record, $prepared['message'] );
		$record_id = $record_id ? $record_id : null;

		// The poll delivers only runs this site created, to the thread that sent
		// them. Kept for a day: a site can give runs a longer completion window.
		set_transient(
			self::PENDING_RUN_PREFIX . $query_run,
			[
				'thread_id' => (string) $thread_id,
				'record_id' => $record_id,
				'message'   => $prepared['message'],
				'is_test'   => $is_test,
			],
			DAY_IN_SECONDS
		);

		return rest_ensure_response(
			[
				'thread_id' => $thread_id,
				'query_run' => $query_run,
				'record_id' => $record_id,
			] + $this->context_for_caller( $prepared['context'] )
		);
	}

	/**
	 * The assembled chat context, for the response to an administrator (the
	 * dashboard preview) only: visitors never read it, and it carries
	 * knowledge base and page text the model was sent, not the answer.
	 *
	 * @param string $context Assembled context.
	 *
	 * @return array{content?: string}
	 */
	private function context_for_caller( string $context ): array {
		return current_user_can( 'manage_options' ) ? [ 'content' => $context ] : [];
	}

	/**
	 * Answer a chat turn through Hyve Connect (buffered) and stash it for the poll.
	 *
	 * The platform run is synchronous, so the whole answer is fetched here and
	 * stored under a run token that `get_chat` reads back, keeping the widget's
	 * send-then-poll contract intact without an OpenAI background run.
	 *
	 * @param array{thread_id:string,message:string,context:string,page:array<string, mixed>|null} $prepared  Prepared turn.
	 * @param bool                                                                                 $is_test   Admin live-preview chat.
	 * @param int|null                                                                             $record_id Existing conversation record.
	 *
	 * @return \WP_REST_Response
	 */
	private function send_chat_connect( $prepared, $is_test, $record_id ) {
		$payload = [
			'message'   => $prepared['message'],
			'thread_id' => '' !== $prepared['thread_id'] ? $prepared['thread_id'] : null,
			'settings'  => Hyve_Connect::chat_settings(),
			'stream'    => false,
		];

		if ( ! empty( $prepared['page'] ) ) {
			$payload['page'] = $prepared['page'];
		}

		$result = Hyve_Connect::instance()->chat( $payload );

		if ( is_wp_error( $result ) ) {
			$this->record_chat_failure(
				(string) $prepared['thread_id'],
				$record_id,
				$prepared['message'],
				$is_test,
				(string) $result->get_error_code(),
				$result->get_error_message()
			);

			return rest_ensure_response(
				[
					'error' => Hyve_Connect::visitor_message(),
					'code'  => $result->get_error_code(),
				]
			);
		}

		// The platform found nothing to answer from (the local count was stale).
		if ( self::connect_kb_empty( $result ) ) {
			$this->record_chat_failure( (string) $prepared['thread_id'], $record_id, $prepared['message'], $is_test, 'kb_empty' );

			Main::add_labels_to_default_settings();

			return rest_ensure_response(
				[
					'error' => esc_html( Main::get_settings()['default_message'] ),
					'code'  => 'kb_empty',
				]
			);
		}

		// Close the latency clock here: the platform call is synchronous, and
		// the poll hop that serves the buffered reply is not answering time.
		$debug = $this->chat_debug;

		if ( isset( $debug['started'] ) ) {
			$debug['duration_ms'] = (int) round( ( microtime( true ) - (float) $debug['started'] ) * 1000 );
			unset( $debug['started'] );
		}

		$thread_id = isset( $result['thread_id'] ) ? $result['thread_id'] : $prepared['thread_id'];

		if ( ! $is_test ) {
			$record_id = $this->turn_record( $thread_id, $record_id, $prepared['message'] );
		}

		$token = wp_generate_password( 24, false );

		set_transient(
			'hyve_connect_run_' . $token,
			[
				'result'    => $result,
				'message'   => $prepared['message'],
				'thread_id' => $thread_id,
				'record_id' => $record_id,
				'is_test'   => $is_test,
				'debug'     => $debug,
				/**
				 * Filters extra per-turn state carried from the request that ran
				 * the Connect chat to the request that serves it to the widget
				 * (extensions hold turn state in memory, which does not survive
				 * the hop). Restored via `hyve_connect_run_resumed`.
				 *
				 * @param array<string, mixed> $extras Extension-owned values.
				 */
				'extras'    => apply_filters( 'hyve_connect_run_extras', [] ),
			],
			5 * MINUTE_IN_SECONDS
		);

		return rest_ensure_response(
			[
				'thread_id' => $thread_id,
				'query_run' => $token,
				'record_id' => $record_id ? $record_id : null,
			] + $this->context_for_caller( '' )
		);
	}

	/**
	 * Serve a buffered Hyve Connect reply for the poll flow.
	 *
	 * The plugin owns presentation exactly as in self-hosted mode: the
	 * default_message fallback on `answered:false` and source-link rendering.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return \WP_REST_Response
	 */
	private function get_chat_connect( $request ) {
		$run_id = (string) $request->get_param( 'run_id' );
		$job    = '' !== $run_id ? self::claim_transient( 'hyve_connect_run_' . $run_id ) : null;

		if ( ! is_array( $job ) ) {
			return rest_ensure_response( [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] );
		}

		/**
		 * Restores the extension state stashed by `hyve_connect_run_extras` when
		 * the chat ran, before the reply is assembled.
		 *
		 * @param array<string, mixed> $extras Extension-owned values.
		 */
		do_action( 'hyve_connect_run_resumed', isset( $job['extras'] ) && is_array( $job['extras'] ) ? $job['extras'] : [] );

		Main::add_labels_to_default_settings();
		$settings = Main::get_settings();

		$result   = is_array( $job['result'] ) ? $job['result'] : [];
		$resolved = $this->connect_reply_final( $result, $settings, $settings['default_message'] );
		$answered = $resolved['answered'];
		$reply    = $resolved['reply'];
		$final    = $resolved['final'];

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

		$data = [
			'status'  => 'completed',
			'success' => $answered,
			'message' => $final,
		];

		$filtered = apply_filters( 'hyve_chat_reply_data', $data, $payload, $answered );

		if ( is_array( $filtered ) ) {
			$data = $filtered;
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

		$job_debug = isset( $job['debug'] ) && is_array( $job['debug'] ) ? $job['debug'] : [];

		$payload['debug'] = self::finalize_chat_debug(
			array_merge( $job_debug, $this->connect_debug( $result ) ),
			[
				'mode'      => 'connect',
				'transport' => 'poll',
			],
			$payload
		);

		if ( empty( $job['is_test'] ) ) {
			self::cache_question_vector( $job['message'], isset( $result['question_embedding'] ) ? $result['question_embedding'] : null );

			do_action( 'hyve_chat_response', (string) $run_id, $job['thread_id'], $job['message'], $job['record_id'], $payload, $final );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Cache the embedded query for the turn being answered.
	 *
	 * Read back on `hyve_chat_response` by unanswered-question analytics, which
	 * group questions by cosine distance. Self-hosted embeds locally; Connect
	 * embeds server-side and returns the vector with an unanswered turn, so
	 * both transports store it here under the same key.
	 *
	 * The TTL must outlast the slowest reply (streaming can run up to the 120s
	 * cURL cap) so the vector is still there when the action fires.
	 *
	 * @param string $message Visitor message, as sent.
	 * @param mixed  $vector  Embedding for the turn; ignored unless a non-empty array.
	 *
	 * @return void
	 */
	public static function cache_question_vector( $message, $vector ) {
		if ( ! is_array( $vector ) || empty( $vector ) ) {
			return;
		}

		$hash = hash( 'md5', strtolower( (string) $message ) );

		set_transient( 'hyve_message_' . $hash, $vector, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Prepare a chat turn before a model run is created.
	 *
	 * Runs the shared, transport-agnostic work: moderation, embeddings,
	 * knowledge base search and conversation/thread creation. Used by both the
	 * streaming and the background reply flows so each runs once per turn. The
	 * user message is recorded by the caller (so it happens exactly once,
	 * whichever flow ultimately answers).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 *
	 * @return array{thread_id:string,message:string,context:string,page:array<string, mixed>|null}|\WP_Error
	 */
	private function prepare_chat( $request ) {
		$message = $request->get_param( 'message' );

		if ( empty( $message ) ) {
			return new \WP_Error( 'missing_message', __( 'No message was provided.', 'hyve-lite' ) );
		}

		// Nothing to answer from: no moderation, embedding or model call. The
		// message is the site's own unanswered fallback, so the visitor sees
		// what any other unanswered turn shows.
		if ( $this->kb_is_empty() ) {
			Main::add_labels_to_default_settings();

			return new \WP_Error( 'kb_empty', (string) Main::get_settings()['default_message'] );
		}

		$page = Page_Context::instance()->for_request( $request );

		// The page the visitor chatted from, kept for the debug trace. Sent on
		// every widget request; page context above only consumes it when the
		// Page Awareness feature is enabled.
		$page_url = $request->get_param( 'page_url' );
		$page_url = is_string( $page_url ) && '' !== $page_url ? esc_url_raw( $page_url ) : '';

		// Connect mode: moderation, embedding, retrieval, and thread minting all
		// happen server-side inside hyve-chat, so there is no local prep. The
		// platform mints the thread id on turn 1 and echoes it back.
		if ( Hyve_Connect::is_active() ) {
			$this->source_post_ids = [];
			$this->chat_debug      = [ 'started' => microtime( true ) ];

			if ( '' !== $page_url ) {
				$this->chat_debug['page'] = $page_url;
			}

			if ( $page ) {
				$this->chat_debug['page_context'] = true;
			}

			$thread_id = $request->get_param( 'thread_id' );

			return [
				'thread_id' => $thread_id ? $thread_id : '',
				'message'   => $message,
				'context'   => '',
				'page'      => $page ? Page_Context::instance()->payload( $page ) : null,
			];
		}

		$moderation = OpenAI::instance()->moderate_chunks( $message );

		// An API failure is not a moderation verdict: surface it as a service
		// error instead of telling the visitor their message was flagged.
		if ( is_wp_error( $moderation ) ) {
			return new \WP_Error( 'moderation_unavailable', __( 'Your message could not be processed. Please try again.', 'hyve-lite' ) );
		}

		if ( true !== $moderation ) {
			return new \WP_Error(
				'content_flagged',
				__( 'This message was flagged by OpenAI moderation and was not answered.', 'hyve-lite' ),
				[ 'categories' => $moderation ]
			);
		}

		$openai    = OpenAI::instance();
		$record_id = $request->get_param( 'record_id' );
		$record_id = $record_id ? $record_id : null;
		// The current page stays out of the query: context_block() attaches it to
		// the context on its own budget.
		$retrieval_query = $this->build_retrieval_query( $message, $record_id, $request->get_param( 'thread_id' ) );

		// Without a vector the keyword search still answers from the knowledge
		// base, so an embeddings outage degrades the turn instead of failing it.
		$embedded         = $openai->create_embeddings( $retrieval_query );
		$embedding_failed = is_wp_error( $embedded ) || empty( $embedded );
		$message_vector   = $embedding_failed ? [] : (array) reset( $embedded )->embedding;

		if ( $request->get_param( 'thread_id' ) ) {
			$thread_id = $request->get_param( 'thread_id' );
		} else {
			$thread_id = $openai->create_conversation();
		}

		if ( is_wp_error( $thread_id ) ) {
			return $thread_id;
		}

		/**
		 * Filters the similarity score threshold for knowledge base search.
		 *
		 * The similarity score threshold determines the minimum cosine similarity
		 * required for a vector hit to be considered relevant to the user's query.
		 * Above this floor, only vector chunks close to the best vector match
		 * are kept (see `hyve_context_score_ratio`). Keyword hits bypass both
		 * vector thresholds, and the model judges
		 * from the retrieved text whether the question can be answered. A higher
		 * value means stricter matching, while a lower value allows for broader
		 * results.
		 *
		 * @since 1.4.0
		 *
		 * @param float $similarity_score_threshold The similarity score threshold. Default 0.25.
		 */
		$similarity_score_threshold = apply_filters( 'hyve_similarity_score_threshold', 0.25 );

		// The rewrite may respell a name the visitor typed; their own words stay
		// first in the keyword pass so an exact term still matches.
		$keyword_query = 0 === strpos( $retrieval_query, $message ) ? $retrieval_query : $message . "\n" . $retrieval_query;

		// Coverage judges the message and the rewrite apart (a long message's
		// retrieval text is the message followed by the rewrite).
		$rewrite   = 0 === strpos( $retrieval_query, $message . "\n" ) ? substr( $retrieval_query, strlen( $message ) + 1 ) : $retrieval_query;
		$questions = [ $message, $rewrite ];

		$article_context = $this->search_knowledge_base( $message_vector, $similarity_score_threshold, 2000, $keyword_query, $questions );

		if ( $page ) {
			$article_context .= Page_Context::instance()->context_block( $page, $article_context );
		}

		// The visitor is already on this page; linking them to it as a
		// source would be noise.
		if ( $page && $page['id'] ) {
			$this->source_post_ids = array_values(
				array_filter(
					$this->source_post_ids,
					function ( $source_id ) use ( $page ) {
						return intval( $source_id ) !== $page['id'];
					}
				)
			);
		}

		// Everything retrieval decided for this turn, kept for the conversation
		// history so a reply (or a refusal) can be traced back to what the
		// search actually matched. The query is capped so a filter cannot
		// bloat the stored thread meta.
		$this->chat_debug = [
			'query'     => mb_substr( $retrieval_query, 0, 2000 ),
			'threshold' => (float) $similarity_score_threshold,
			'retrieval' => $this->retrieval_mode,
			'context'   => $this->retrieval_trace,
			'model'     => $openai->get_chat_model(),
			'started'   => microtime( true ),
		];

		if ( null !== $this->retrieval_stats ) {
			$this->chat_debug['retrieval_stats'] = $this->retrieval_stats;
		}

		if ( $this->query_rewritten ) {
			$this->chat_debug['query_rewritten'] = true;
		}

		if ( $embedding_failed ) {
			$this->chat_debug['embedding_failed'] = true;
		}

		if ( '' !== $page_url ) {
			$this->chat_debug['page'] = $page_url;
		}

		if ( $page ) {
			$this->chat_debug['page_context'] = true;
		}

		if ( ! $embedding_failed ) {
			self::cache_question_vector( $message, $message_vector );
		}

		return [
			'thread_id' => $thread_id,
			'message'   => $message,
			'context'   => $article_context,
			'page'      => null,
		];
	}

	/**
	 * Create a background model run for the poll-based reply flow.
	 *
	 * Mirrors the original send_chat behavior, including the retry when the
	 * conversation has expired on OpenAI's side.
	 *
	 * @param string $context   Knowledge base context.
	 * @param string $message   User message.
	 * @param string $thread_id Conversation id (by reference; recreated if expired).
	 *
	 * @return string|\WP_Error Run id or error.
	 */
	private function create_background_run( $context, $message, &$thread_id ) {
		$openai = OpenAI::instance();

		$items = OpenAI::build_chat_items( $context, $message );

		$query_run = $openai->create_response( $items, $thread_id );

		if ( is_wp_error( $query_run ) && strpos( $this->get_error_message( $query_run ), 'Conversation with id' ) !== false ) {
			$new_thread = $openai->create_conversation();

			if ( is_wp_error( $new_thread ) ) {
				return $new_thread;
			}

			$thread_id = $new_thread;
			$query_run = $openai->create_response( $items, $thread_id );
		}

		if ( ! empty( $this->source_post_ids ) && is_string( $query_run ) ) {
			set_transient( 'hyve_source_' . $query_run, $this->source_post_ids, HOUR_IN_SECONDS );
		}

		// The reply lands in a later request (the poll), so the retrieval trace
		// must survive the hop to be recorded with the bot message.
		if ( ! empty( $this->chat_debug ) && is_string( $query_run ) ) {
			set_transient( 'hyve_debug_' . $query_run, $this->chat_debug, HOUR_IN_SECONDS );
		}

		return $query_run;
	}

	/**
	 * The poll run this site created for a thread and has not yet delivered.
	 *
	 * @since 2.1.0
	 *
	 * @param string $run_id    The run ID.
	 * @param string $thread_id The thread the poll names.
	 *
	 * @return array{thread_id: string, record_id: int|null, message: string, is_test: bool}|null
	 */
	private function pending_run( $run_id, $thread_id ) {
		$run = '' !== $run_id ? get_transient( self::PENDING_RUN_PREFIX . $run_id ) : false;

		if ( ! is_array( $run ) || ! isset( $run['thread_id'] ) || ! hash_equals( (string) $run['thread_id'], $thread_id ) ) {
			return null;
		}

		// Checked again: the conversation may have been deleted while the run was pending.
		$record_id = Threads::resolve_record( isset( $run['record_id'] ) ? $run['record_id'] : 0, $run['thread_id'] );

		return [
			'thread_id' => (string) $run['thread_id'],
			'record_id' => $record_id ? $record_id : null,
			'message'   => isset( $run['message'] ) ? (string) $run['message'] : '',
			'is_test'   => ! empty( $run['is_test'] ),
		];
	}

	/**
	 * Read a single-use transient and delete it. Null when it is missing or a
	 * parallel request claimed it first.
	 *
	 * @since 2.1.0
	 *
	 * @param string $key The transient name.
	 *
	 * @return mixed
	 */
	public static function claim_transient( $key ) {
		$value = self::stored_transient( $key );

		if ( false === $value || ! delete_transient( $key ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Read a transient as it is stored now. Without a persistent object
	 * cache, WordPress keeps each option it read, or found missing, for the
	 * rest of the request, and would miss what another request has written
	 * or removed since.
	 *
	 * @since 2.1.0
	 *
	 * @param string $key The transient name.
	 *
	 * @return mixed The value, or false.
	 */
	private static function stored_transient( $key ) {
		if ( wp_using_ext_object_cache() ) {
			// Refreshes the cache's in-request copy.
			wp_cache_get( $key, 'transient', true );

			return get_transient( $key );
		}

		$options = array_flip( [ '_transient_' . $key, '_transient_timeout_' . $key ] );

		foreach ( array_keys( $options ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}

		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && array_intersect_key( $missing, $options ) ) {
			wp_cache_set( 'notoptions', array_diff_key( $missing, $options ), 'options' );
		}

		return get_transient( $key );
	}

	/**
	 * Claim the right to answer a streamed turn, before any model request.
	 * False when the widget's poll fallback claimed it first and answers the
	 * turn itself.
	 *
	 * @since 2.1.0
	 *
	 * @param string $token     The stream token, or '' for a job created before
	 *                          turns were claimed, which records as before.
	 * @param string $thread_id The turn's conversation id.
	 *
	 * @return bool
	 */
	public static function claim_stream_turn( $token, $thread_id ) {
		if ( '' === $token ) {
			return true;
		}

		// Kept before the claim, so a fallback that loses it waits for this reply.
		self::hold_stream_turn( $token, $thread_id );

		if ( null !== self::claim_transient( self::STREAM_TURN_PREFIX . $token ) ) {
			self::allow_stream_retry( $token, null, $thread_id );

			return true;
		}

		delete_transient( self::STREAM_REPLY_PREFIX . $token );

		return false;
	}

	/**
	 * Let the poll fallback retry a claimed streamed turn once, until its
	 * stream stores a complete reply.
	 *
	 * @since 2.1.0
	 *
	 * @param string          $token     The stream token.
	 * @param int|string|null $record_id The thread record the stream recorded
	 *                                   the visitor's message on, or null.
	 * @param string          $thread_id The conversation the stream recorded
	 *                                   it under, which the retry continues.
	 *
	 * @return void
	 */
	public static function allow_stream_retry( $token, $record_id, $thread_id ) {
		if ( '' === $token ) {
			return;
		}

		set_transient(
			self::STREAM_RETRY_PREFIX . $token,
			[
				'record_id' => $record_id ? (int) $record_id : null,
				'thread_id' => (string) $thread_id,
			],
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Mark a claimed streamed turn as still being answered, so a poll fallback
	 * waits for its reply. The stream renews it before each model request; a
	 * stream that died stops renewing, and the waiting fallback then gets an
	 * error instead of polling on.
	 *
	 * @since 2.1.0
	 *
	 * @param string $token     The stream token.
	 * @param string $thread_id The turn's conversation id.
	 *
	 * @return void
	 */
	public static function hold_stream_turn( $token, $thread_id ) {
		if ( '' === $token ) {
			return;
		}

		// Longer than one model request, which is capped at 120 seconds.
		set_transient(
			self::STREAM_REPLY_PREFIX . $token,
			[
				'thread_id' => (string) $thread_id,
				'data'      => null,
			],
			3 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Keep the reply of a streamed turn this request recorded, for a poll
	 * fallback from a widget that stopped waiting for the stream.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $token The stream token.
	 * @param array<string, mixed> $data  The reply as sent to the widget.
	 *
	 * @return void
	 */
	public static function keep_stream_reply( $token, $data ) {
		if ( '' === $token ) {
			return;
		}

		set_transient(
			self::STREAM_REPLY_PREFIX . $token,
			[
				'thread_id' => isset( $data['thread_id'] ) ? (string) $data['thread_id'] : '',
				'data'      => $data,
			],
			10 * MINUTE_IN_SECONDS
		);

		// Removed after the reply, so a poll never sees a complete reply as
		// retryable, and even when the reply could not be stored: the turn is
		// answered once, and a fallback without its reply is refused.
		if ( empty( $data['failed'] ) ) {
			delete_transient( self::STREAM_RETRY_PREFIX . $token );
		}
	}

	/**
	 * The state of a streamed turn its stream claimed: 'running', 'answered'
	 * (a complete reply is kept), 'retry' (no complete reply, and the one
	 * retry is not used), or '' (none of these).
	 *
	 * @since 2.1.0
	 *
	 * @param string $token The stream token.
	 *
	 * @return string
	 */
	private static function stream_state( $token ) {
		// As stored now: a fallback reads this again after the stream took its turn.
		$reply = self::stored_transient( self::STREAM_REPLY_PREFIX . $token );
		$data  = is_array( $reply ) && isset( $reply['data'] ) ? $reply['data'] : null;

		if ( is_array( $reply ) && ! is_array( $data ) ) {
			return 'running';
		}

		if ( is_array( $data ) && empty( $data['failed'] ) ) {
			return 'answered';
		}

		// Covers a failed or cut-off reply, and a stream that died: its hold expired.
		return false !== self::stored_transient( self::STREAM_RETRY_PREFIX . $token ) ? 'retry' : '';
	}

	/**
	 * Whether a stream token names a turn its stream claimed and is
	 * answering or answered.
	 *
	 * @since 2.1.0
	 *
	 * @param string $token The stream token.
	 *
	 * @return bool
	 */
	private static function stream_answered( $token ) {
		return in_array( self::stream_state( $token ), [ 'running', 'answered' ], true ) && false === get_transient( self::STREAM_TURN_PREFIX . $token );
	}

	/**
	 * The poll send reply that hands the widget a stream's answer: the stream
	 * token is the run the poll serves.
	 *
	 * @since 2.1.0
	 *
	 * @param string                                 $token   The stream token.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return array<string, mixed>
	 */
	private function served_stream_turn( $token, $request ) {
		$reply     = get_transient( self::STREAM_REPLY_PREFIX . $token );
		$record_id = $request->get_param( 'record_id' );

		return [
			'thread_id' => is_array( $reply ) && ! empty( $reply['thread_id'] ) ? (string) $reply['thread_id'] : $request->get_param( 'thread_id' ),
			'query_run' => $token,
			'record_id' => $record_id ? $record_id : null,
		];
	}

	/**
	 * Settle the widget's poll fallback for a stream it gave up on. A turn
	 * the stream answers is served; one it left without a complete reply is
	 * retried once; a token whose turn is used or unknown starts no run.
	 *
	 * @since 2.1.0
	 *
	 * @param string                                 $token   The stream token.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 *
	 * @return array<string, mixed>|null The reply, or null when this request answers the turn.
	 */
	private function stream_fallback( $token, $request ) {
		// Removed before the claim, so a stream that has not started never runs
		// once this request may answer the turn.
		delete_transient( 'hyve_stream_job_' . $token );

		if ( null !== self::claim_transient( self::STREAM_TURN_PREFIX . $token ) ) {
			return null;
		}

		$state   = self::stream_state( $token );
		$refused = [ 'error' => __( 'No messages found.', 'hyve-lite' ) ];

		if ( 'running' === $state || 'answered' === $state ) {
			return $this->served_stream_turn( $token, $request );
		}

		// Retried once: a later fallback with this token is refused.
		$retry = 'retry' === $state ? self::claim_transient( self::STREAM_RETRY_PREFIX . $token ) : null;

		if ( ! is_array( $retry ) ) {
			return $refused;
		}

		delete_transient( self::STREAM_REPLY_PREFIX . $token );

		$this->retry_record = ! empty( $retry['record_id'] ) ? (int) $retry['record_id'] : null;

		// The conversation the stream recorded the turn under: on a first turn
		// the widget has none, and a new one would split the record.
		if ( ! empty( $retry['thread_id'] ) ) {
			$request->set_param( 'thread_id', (string) $retry['thread_id'] );
		}

		return null;
	}

	/**
	 * The poll answer for a stream token: in progress while the stream is
	 * recording, then its reply once. Null when the run is not a stream's.
	 *
	 * @since 2.1.0
	 *
	 * @param string $run_id The polled run id.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function stream_reply( $run_id ) {
		$state = '' !== $run_id ? self::stream_state( $run_id ) : '';

		if ( 'running' === $state ) {
			return [ 'status' => 'in_progress' ];
		}

		// The stream ended without a complete reply while this fallback waited:
		// the widget's next fallback with the token gets the one retry.
		if ( 'retry' === $state ) {
			return [
				'error' => __( 'No messages found.', 'hyve-lite' ),
				'code'  => 'stream_failed',
			];
		}

		if ( 'answered' !== $state ) {
			// A failed reply whose retry is used; null for a run that is not a stream's.
			return '' !== $run_id && false !== get_transient( self::STREAM_REPLY_PREFIX . $run_id ) ? [ 'error' => __( 'No messages found.', 'hyve-lite' ) ] : null;
		}

		// The turn is answered: a retry mark the stream failed to remove goes
		// before the reply is claimed, so no fallback with the token, not even
		// one overlapping this poll, runs it again.
		delete_transient( self::STREAM_RETRY_PREFIX . $run_id );

		$reply = self::claim_transient( self::STREAM_REPLY_PREFIX . $run_id );

		if ( ! is_array( $reply ) || ! isset( $reply['data'] ) || ! is_array( $reply['data'] ) || ! empty( $reply['data']['failed'] ) ) {
			return [ 'error' => __( 'No messages found.', 'hyve-lite' ) ];
		}

		return array_merge( $reply['data'], [ 'status' => 'completed' ] );
	}

	/**
	 * A message's length as the visitor typed it. The widget sends the text
	 * HTML-escaped, so its four escapes count as one character each.
	 *
	 * @since 2.1.0
	 *
	 * @param string $message The message as sent.
	 *
	 * @return int
	 */
	private static function typed_length( $message ) {
		return mb_strlen(
			strtr(
				$message,
				[
					'&amp;'  => '&',
					'&lt;'   => '<',
					'&gt;'   => '>',
					'&nbsp;' => "\u{00A0}",
				]
			)
		);
	}

	/**
	 * The longest chat message accepted, in characters.
	 *
	 * @since 2.1.0
	 *
	 * @return int
	 */
	public static function max_message_length() {
		/**
		 * Filters the longest chat message accepted, in characters. Connect mode
		 * never goes above the platform's limit.
		 *
		 * @since 2.1.0
		 *
		 * @param int $length Default 4000.
		 */
		$length = (int) apply_filters( 'hyve_chat_max_message_length', self::MAX_MESSAGE_LENGTH );

		if ( Hyve_Connect::is_active() ) {
			$length = min( $length, Hyve_Connect::MAX_MESSAGE_LENGTH );
		}

		return max( 1, $length );
	}

	/**
	 * Read (and consume) the retrieval debug trace stashed for a background run.
	 *
	 * @since 2.1.0
	 *
	 * @param string $run_id The run ID the trace was stored under.
	 *
	 * @return array<string, mixed>
	 */
	private function pull_debug_trace( $run_id ) {
		$transient_key = 'hyve_debug_' . $run_id;
		$debug         = get_transient( $transient_key );
		delete_transient( $transient_key );

		return is_array( $debug ) ? $debug : [];
	}

	/**
	 * Finalize the debug information recorded with a bot message in the
	 * conversation history.
	 *
	 * Merges the retrieval trace collected when the turn was prepared with the
	 * facts only known at reply time (mode, transport, whether tools ran), and
	 * lets extensions add their own (the pro plugin adds the skills that ran).
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $debug   Debug info collected during retrieval.
	 * @param array<string, mixed> $extra   Turn facts known at reply time.
	 * @param array<string, mixed> $payload The interpreted model payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function finalize_chat_debug( $debug, $extra, $payload ) {
		$debug = array_merge( $debug, $extra );

		// Wall-clock time from the visitor's send to the recorded reply.
		if ( isset( $debug['started'] ) ) {
			$debug['duration_ms'] = (int) round( ( microtime( true ) - (float) $debug['started'] ) * 1000 );
			unset( $debug['started'] );
		}

		// Follow-up suggestions the visitor was offered alongside the reply.
		if ( ! empty( $payload['follow_ups'] ) && is_array( $payload['follow_ups'] ) ) {
			$follow_ups = [];

			foreach ( $payload['follow_ups'] as $follow_up ) {
				if ( is_string( $follow_up ) && '' !== trim( $follow_up ) ) {
					$follow_ups[] = mb_substr( $follow_up, 0, 200 );
				}
			}

			if ( ! empty( $follow_ups ) ) {
				$debug['follow_ups'] = $follow_ups;
			}
		}

		// The model's raw reply when the visitor saw something else instead
		// (the fallback message): without it, "what did the model actually
		// say?" is unanswerable after the fact.
		if (
			isset( $payload['response'] ) &&
			is_string( $payload['response'] ) &&
			'' !== trim( $payload['response'] ) &&
			empty( $payload['success'] )
		) {
			$debug['raw_reply'] = mb_substr( $payload['response'], 0, 500 );
		}

		/**
		 * Filters the debug information recorded with a bot message in the
		 * conversation history (Messages screen). The pro plugin uses this to
		 * add the skills executed during the turn.
		 *
		 * @since 2.1.0
		 *
		 * @param array<string, mixed> $debug   Debug info for the turn.
		 * @param array<string, mixed> $payload The interpreted model payload.
		 */
		return apply_filters( 'hyve_chat_debug', $debug, $payload );
	}

	/**
	 * Record a failed chat turn in the conversation history.
	 *
	 * The visitor's message is recorded normally, then the failure is added as
	 * an `event` entry — a divider line in the Messages screen, never a bot
	 * bubble — so the owner can see that the visitor asked and got an error,
	 * without the failure masquerading as a reply.
	 *
	 * @since 2.1.0
	 *
	 * @param string               $thread_id  Conversation id ('' when none was minted yet).
	 * @param int|string|null      $record_id  Existing thread post ID, when the conversation exists.
	 * @param string               $message    The visitor's message.
	 * @param bool                 $is_test    Admin live-preview chat (never recorded).
	 * @param string               $code       The error code (content_flagged, openai_error, ...).
	 * @param string               $detail     Human-readable detail, truncated for storage.
	 * @param array<string, mixed> $categories Flagged moderation categories, when applicable.
	 *
	 * @return int|null The thread record, or null when nothing was recorded.
	 */
	public function record_chat_failure( $thread_id, $record_id, $message, $is_test, $code, $detail = '', $categories = [] ) {
		if ( $is_test || '' === trim( (string) $message ) ) {
			return null;
		}

		$record_id = $this->turn_record( (string) $thread_id, $record_id ? $record_id : null, (string) $message );

		if ( ! $record_id ) {
			return null;
		}

		$events = [
			'content_flagged' => 'moderation_flagged',
			'kb_empty'        => 'kb_empty',
		];
		$event  = $events[ $code ] ?? 'chat_error';
		$debug  = [ 'code' => (string) $code ];

		if ( 'kb_empty' === $code ) {
			$debug['retrieval'] = 'kb_empty';
		}

		if ( 'moderation_flagged' === $event && ! empty( $categories ) ) {
			$debug['categories'] = array_keys( $categories );
			$debug['detail']     = implode( ', ', array_keys( $categories ) );
		} elseif ( '' !== $detail ) {
			$debug['detail'] = mb_substr( $detail, 0, 200 );
		}

		Threads::add_message(
			intval( $record_id ),
			[
				'thread_id' => (string) $thread_id,
				'sender'    => 'event',
				'message'   => $event,
				'debug'     => $debug,
			]
		);

		return intval( $record_id );
	}

	/**
	 * Record the visitor's message and return its thread record. A retried
	 * streamed turn whose stream recorded it reuses that record instead.
	 *
	 * @since 2.1.0
	 *
	 * @param string          $thread_id Conversation id.
	 * @param int|string|null $record_id Existing thread post ID.
	 * @param string          $message   The visitor's message.
	 *
	 * @return mixed The thread record.
	 */
	private function turn_record( $thread_id, $record_id, $message ) {
		if ( null !== $this->retry_record ) {
			// Its reply is recorded under this conversation, in either mode.
			Threads::adopt_thread_id( $this->retry_record, $thread_id );

			return $this->retry_record;
		}

		return apply_filters( 'hyve_chat_request', $thread_id, $record_id, $message );
	}

	/**
	 * Record an error event on an already-recorded turn (the visitor message
	 * landed earlier in the flow; only the failure marker is added).
	 *
	 * @since 2.1.0
	 *
	 * @param string          $thread_id Conversation id.
	 * @param int|string|null $record_id Thread post ID.
	 * @param string          $code      The error code.
	 * @param string          $detail    Human-readable detail.
	 * @param bool            $is_test   Admin live-preview chat (never recorded).
	 *
	 * @return void
	 */
	public function record_error_event( $thread_id, $record_id, $code, $detail = '', $is_test = false ) {
		if ( $is_test || ! $record_id || 'hyve_threads' !== get_post_type( (int) $record_id ) ) {
			return;
		}

		$debug = [ 'code' => (string) $code ];

		if ( '' !== $detail ) {
			$debug['detail'] = mb_substr( $detail, 0, 200 );
		}

		Threads::add_message(
			(int) $record_id,
			[
				'thread_id' => (string) $thread_id,
				'sender'    => 'event',
				'message'   => 'chat_error',
				'debug'     => $debug,
			]
		);
	}

	/**
	 * Record a rate-limited attempt as an event on an existing thread.
	 *
	 * Deliberately narrow: nothing is written for visitors without an existing
	 * conversation, and consecutive rate-limit events collapse into one, so
	 * abusive traffic cannot grow the database through blocked requests.
	 *
	 * @since 2.1.0
	 *
	 * @param int|string|null $record_id Thread post ID from the request.
	 *
	 * @return bool Whether an event was recorded.
	 */
	public function record_rate_limited_event( $record_id ) {
		$record_id = intval( $record_id );

		if ( ! $record_id || 'hyve_threads' !== get_post_type( $record_id ) ) {
			return false;
		}

		$entries = get_post_meta( $record_id, '_hyve_thread_data', true );
		$last    = is_array( $entries ) && ! empty( $entries ) ? end( $entries ) : null;

		if ( is_array( $last ) && 'event' === ( $last['sender'] ?? '' ) && 'rate_limited' === ( $last['message'] ?? '' ) ) {
			return false;
		}

		Threads::add_message(
			$record_id,
			[
				'thread_id' => (string) get_post_meta( $record_id, '_hyve_thread_id', true ),
				'sender'    => 'event',
				'message'   => 'rate_limited',
			]
		);

		return true;
	}

	/**
	 * Normalize a token-usage object/array into the stored debug shape.
	 *
	 * Accepts the OpenAI Responses API usage object (input_tokens /
	 * output_tokens) or an equivalent array, and returns a compact
	 * ['input' => int, 'output' => int] pair, or null when unreadable.
	 *
	 * @since 2.1.0
	 *
	 * @param object|array<string, mixed>|null $usage Raw usage data.
	 *
	 * @return array{input: int, output: int}|null
	 */
	public static function normalize_usage( $usage ) {
		$usage = is_object( $usage ) ? (array) $usage : $usage;

		if ( ! is_array( $usage ) ) {
			return null;
		}

		$input  = $usage['input_tokens'] ?? $usage['input'] ?? $usage['prompt_tokens'] ?? null;
		$output = $usage['output_tokens'] ?? $usage['output'] ?? $usage['completion_tokens'] ?? null;

		if ( ! is_numeric( $input ) && ! is_numeric( $output ) ) {
			return null;
		}

		return [
			'input'  => (int) $input,
			'output' => (int) $output,
		];
	}

	/**
	 * Build the debug trace for a Hyve Connect turn from the platform result.
	 *
	 * Retrieval runs remotely in Connect mode, so the recorded trace is limited
	 * to what the platform reports back: the query it searched for, the sources
	 * behind the answer, and the token usage.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $result The platform job result.
	 *
	 * @return array<string, mixed>
	 */
	public function connect_debug( $result ) {
		$debug = [];

		$usage = isset( $result['usage'] ) ? self::normalize_usage( $result['usage'] ) : null;

		if ( null !== $usage ) {
			$debug['usage'] = $usage;
		}

		if ( isset( $result['retrieval'] ) && is_string( $result['retrieval'] ) ) {
			$debug['retrieval'] = $result['retrieval'];
		}

		// The platform rewrites follow-ups before retrieval; what it searched
		// for is shown like the self-hosted query.
		if ( isset( $result['retrieval_query'] ) && is_string( $result['retrieval_query'] ) && '' !== $result['retrieval_query'] ) {
			$debug['query'] = mb_substr( $result['retrieval_query'], 0, 2000 );

			if ( ! empty( $result['query_rewritten'] ) ) {
				$debug['query_rewritten'] = true;
			}
		}

		if ( isset( $result['tools_used'] ) && is_bool( $result['tools_used'] ) ) {
			$debug['tools_used'] = $result['tools_used'];
		}

		if ( isset( $result['retrieval_stats'] ) && is_array( $result['retrieval_stats'] ) ) {
			$debug['retrieval_stats'] = self::sanitize_retrieval_stats( $result['retrieval_stats'] );
		}

		if ( empty( $result['sources'] ) || ! is_array( $result['sources'] ) ) {
			return $debug;
		}

		$context = [];

		foreach ( $result['sources'] as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$context[] = [
				'post_id' => isset( $source['id'] ) ? intval( $source['id'] ) : 0,
				'title'   => isset( $source['title'] ) ? (string) $source['title'] : '',
				'score'   => isset( $source['score'] ) ? round( floatval( $source['score'] ), 4 ) : null,
				'tokens'  => isset( $source['tokens'] ) ? intval( $source['tokens'] ) : null,
			];
		}

		if ( ! empty( $context ) ) {
			$debug['context'] = $context;
		}

		return $debug;
	}

	/**
	 * The platform's `retrieval_stats`, with known keys and types only.
	 * Unusable values become null (unknown).
	 *
	 * @since 2.1.0
	 *
	 * @param array<mixed> $stats Stats from the platform result.
	 *
	 * @return RetrievalStats
	 */
	public static function sanitize_retrieval_stats( array $stats ): array {
		$int = static function ( string $key ) use ( $stats ): ?int {
			return isset( $stats[ $key ] ) && is_numeric( $stats[ $key ] ) && 0 <= $stats[ $key ] ? (int) $stats[ $key ] : null;
		};

		$float = static function ( string $key ) use ( $stats ): ?float {
			return isset( $stats[ $key ] ) && is_numeric( $stats[ $key ] ) ? round( (float) $stats[ $key ], 4 ) : null;
		};

		$backend = isset( $stats['vector_backend'] ) && is_string( $stats['vector_backend'] ) ? sanitize_key( $stats['vector_backend'] ) : '';

		return [
			'version'               => (int) $int( 'version' ),
			'keyword_query'         => isset( $stats['keyword_query'] ) && is_string( $stats['keyword_query'] ) ? mb_substr( $stats['keyword_query'], 0, 2000 ) : '',
			'vector_backend'        => '' !== $backend ? $backend : null,
			'vector_limit'          => $int( 'vector_limit' ),
			'keyword_limit'         => $int( 'keyword_limit' ),
			'vector_floor'          => $float( 'vector_floor' ),
			'vector_above_floor'    => $int( 'vector_above_floor' ),
			'vector_within_cutoff'  => $int( 'vector_within_cutoff' ),
			'vector_top_score'      => $float( 'vector_top_score' ),
			'vector_cutoff'         => $float( 'vector_cutoff' ),
			'keyword_hits'          => $int( 'keyword_hits' ),
			'keyword_within_cutoff' => $int( 'keyword_within_cutoff' ),
			'keyword_matching_hits' => $int( 'keyword_matching_hits' ),
			'scored_used'           => $int( 'scored_used' ),
			'used'                  => $int( 'used' ),
			'keyword_term_count'    => $int( 'keyword_term_count' ),
			'keyword_matched_terms' => $int( 'keyword_matched_terms' ),
			'keyword_coverage'      => $float( 'keyword_coverage' ),
		];
	}
}

<?php
/**
 * OpenAI class.
 * 
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

use ThemeIsle\HyveLite\Main;

/**
 * OpenAI class.
 */
class OpenAI {
	/**
	 * Maximum tool-call round-trips per user message. Bounds the agent loop so
	 * a model that keeps calling tools cannot run indefinitely.
	 *
	 * @var int
	 */
	const MAX_TOOL_ITERATIONS = 5;

	/**
	 * The chat model used when none is stored or the stored one can't be used.
	 *
	 * @var string
	 */
	const DEFAULT_CHAT_MODEL = 'gpt-5.4-nano';

	/**
	 * Chat models Hyve can no longer use, mapped to the nearest model still
	 * offered. A key also covers its snapshots (`gpt-4o-2024-08-06`,
	 * `gpt-3.5-turbo-0125`). GPT-3.5 lacks the structured outputs Hyve
	 * requires; the rest OpenAI has shut down or scheduled for shutdown.
	 *
	 * @see https://platform.openai.com/docs/deprecations
	 *
	 * @var array<string, string>
	 */
	const RETIRED_CHAT_MODELS = [
		'gpt-5'         => 'gpt-5.4-mini',
		'gpt-4.1'       => 'gpt-5.4-mini',
		'gpt-4.1-mini'  => 'gpt-5.4-nano',
		'gpt-4.1-nano'  => 'gpt-5.4-nano',
		'gpt-4o'        => 'gpt-5.4-mini',
		'gpt-4o-mini'   => 'gpt-5.4-nano',
		'gpt-3.5-turbo' => 'gpt-5.4-nano',
	];

	/**
	 * Base URL.
	 *
	 * @var string
	 */
	private static $base_url = 'https://api.openai.com/v1/';

	/**
	 * Chat Model.
	 * 
	 * @var string
	 */
	private $chat_model = self::DEFAULT_CHAT_MODEL;

	/**
	 * API Key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Whether request errors should be persisted as a service error notice.
	 *
	 * Disabled while validating a candidate key that may be rejected, so a key
	 * that never gets saved does not leave a dashboard notice behind.
	 *
	 * @var bool
	 */
	private $persist_errors = true;

	/**
	 * Last response diagnostics, used by background ingestion.
	 *
	 * @var array<string, mixed>
	 */
	private $response_context = [];

	/**
	 * Whether responses should teach the shared rate-limit state.
	 *
	 * @var bool
	 */
	private $pace_requests = false;

	/**
	 * Background ingestion learns the account's budget from every response;
	 * chat only records an actual 429, so it never pays for the write.
	 *
	 * @param bool $enabled Whether to persist budget headers.
	 * @return void
	 */
	public function pace_requests( $enabled ) {
		$this->pace_requests = (bool) $enabled;
	}

	/**
	 * Read the last transport response without changing successful API payloads.
	 *
	 * @return array<string, mixed>
	 */
	public function get_response_context() {
		return $this->response_context;
	}

	/**
	 * Seconds until an endpoint can accept the next background batch.
	 *
	 * @param string $endpoint Endpoint.
	 * @param int    $tokens Estimated tokens in the next request.
	 * @return int
	 */
	public function rate_limit_delay( $endpoint, $tokens = 0 ) {
		$state = get_transient( $this->rate_limit_key( $endpoint ) );
		if ( ! is_array( $state ) ) {
			return 0;
		}
		$until = (int) ( $state['blocked_until'] ?? 0 );
		if ( isset( $state['remaining'] ) && $state['remaining'] < $tokens ) {
			$until = max( $until, (int) ( $state['reset_at'] ?? 0 ) );
		}
		return max( 0, $until - time() );
	}

	/**
	 * Keep budgets separate by credential and endpoint; never store the key.
	 *
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	private function rate_limit_key( $endpoint ) {
		return 'hyve_rate_' . hash( 'sha256', $this->api_key . ':' . $endpoint );
	}

	/**
	 * Parse provider durations such as 1m2.5s, or Retry-After HTTP dates.
	 *
	 * @param string $value Header value.
	 * @return int
	 */
	private function retry_seconds( $value ) {
		if ( is_numeric( $value ) ) {
			return max( 0, (int) ceil( (float) $value ) );
		}
		if ( preg_match_all( '/(\d+(?:\.\d+)?)(ms|s|m|h|d)/', $value, $matches, PREG_SET_ORDER ) ) {
			$seconds = 0;
			$units   = [
				'ms' => 0.001,
				's'  => 1,
				'm'  => 60,
				'h'  => 3600,
				'd'  => 86400,
			];
			foreach ( $matches as $match ) {
				$seconds += (float) $match[1] * $units[ $match[2] ];
			}
			return (int) ceil( $seconds );
		}
		$date = strtotime( $value );
		return false === $date ? 0 : max( 0, $date - time() );
	}

	/**
	 * Retain only useful response headers and learn the account's current budget.
	 *
	 * @param string               $endpoint Endpoint.
	 * @param array<string, mixed> $params Request parameters.
	 * @param array<string, mixed> $response HTTP response.
	 * @return void
	 */
	private function capture_response_context( $endpoint, $params, $response ) {
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$headers = [];
		foreach ( [ 'retry-after', 'x-ratelimit-limit-tokens', 'x-ratelimit-remaining-tokens', 'x-ratelimit-reset-tokens', 'x-ratelimit-reset-requests', 'x-request-id' ] as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_string( $value ) && '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}
		// Not `status`: the REST API would send that key as the HTTP response code.
		$this->response_context = [
			'endpoint'    => $endpoint,
			'model'       => $params['model'] ?? ( 'moderations' === $endpoint ? 'omni-moderation-latest' : '' ),
			'http_status' => $status,
			'headers'     => $headers,
		];
		if ( ! in_array( $endpoint, [ 'moderations', 'embeddings' ], true ) || ( ! $this->pace_requests && 429 !== $status ) ) {
			return;
		}
		// A malformed header must not park a job for days.
		$reset   = min( HOUR_IN_SECONDS, $this->retry_seconds( $headers['x-ratelimit-reset-tokens'] ?? '' ) );
		$delay   = min( HOUR_IN_SECONDS, max( $this->retry_seconds( $headers['retry-after'] ?? '' ), $reset, $this->retry_seconds( $headers['x-ratelimit-reset-requests'] ?? '' ) ) );
		$blocked = 429 === $status ? time() + max( 60, $delay ) : 0;
		// Only a success proves the limit has lifted; another error must not
		// end a cooldown an earlier 429 started.
		if ( $status < 200 || $status >= 300 ) {
			$previous = get_transient( $this->rate_limit_key( $endpoint ) );
			$blocked  = max( $blocked, is_array( $previous ) ? (int) ( $previous['blocked_until'] ?? 0 ) : 0 );
		}
		$state = [
			'blocked_until' => $blocked,
			'reset_at'      => time() + $reset,
		];
		if ( isset( $headers['x-ratelimit-remaining-tokens'] ) ) {
			$state['remaining'] = (int) $headers['x-ratelimit-remaining-tokens'];
		}
		set_transient( $this->rate_limit_key( $endpoint ), $state, max( 60, $delay, $blocked - time() ) + MINUTE_IN_SECONDS );
	}

	/**
	 * The single instance of the class.
	 *
	 * @var OpenAI
	 */
	private static $instance = null;

	/**
	 * The service error option key for `wp_options`.
	 *
	 * @var string
	 */
	public const ERROR_OPTION_KEY = 'hyve_open_ai_api_error';

	/**
	 * The embedding model used for local (self-hosted) indexing.
	 *
	 * @var string
	 */
	public const EMBEDDING_MODEL = 'text-embedding-3-small';

	/**
	 * The model that rewrites follow-ups into standalone retrieval queries: the
	 * cheapest tier is enough for a one-line rewrite.
	 *
	 * @var string
	 */
	public const REWRITE_MODEL = 'gpt-5.4-nano';

	/**
	 * Error codes meaning the key cannot use the rewrite model; the rewrite then
	 * retries once with the chat model.
	 *
	 * @since 2.1.0
	 *
	 * @var string[]
	 */
	public const REWRITE_MODEL_UNAVAILABLE_CODES = [
		'model_not_found',
		'permission_denied',
	];

	/**
	 * Most characters a rewrite may add to the message: room for a short
	 * follow-up expanded with the subject of a long earlier question. A long
	 * message keeps its own length on top. Mirrors the platform's
	 * RetrievalQuery::MAX_CHARS.
	 *
	 * @var int
	 */
	public const REWRITE_MAX_CHARS = 800;

	/**
	 * Completion tokens for a short message's rewrite: room for a reasoning
	 * model's hidden tokens, as the visible answer is one line. A long message
	 * adds its own length. Mirrors the platform's OpenRouterQueryRewriter.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const REWRITE_MAX_TOKENS = 400;

	/**
	 * Token limit ceiling for a rewrite: room for a message at the default
	 * length cap. A longer message stops on length and is searched as sent.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const REWRITE_TOKEN_CEILING = 4400;

	/**
	 * The shape of a chat run id: an OpenAI Response id, or a Connect run token.
	 * A JSON Schema pattern, so the chat route can use it too.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	public const RUN_ID_PATTERN = '^[A-Za-z0-9_-]{1,128}$';

	/**
	 * Instructions for the retrieval query rewrite. Mirrored by the platform's
	 * OpenRouterQueryRewriter.
	 *
	 * @var string
	 */
	public const REWRITE_INSTRUCTIONS = <<<'PROMPT'
You rewrite the latest visitor message of a website chat into one standalone question that will be used to search the site's content. The search sees only your question, never the conversation, so the question must name what the visitor is talking about.

Rules:
- Replace every pronoun or vague reference (it, he, she, they, that, this one, there) with the name or thing it refers to in the conversation.
- Expand a fragment ("fees?", "what about this month", "and on weekends?") into the full question, carrying over the subject of the visitor's previous question.
- Keep the visitor's language. Copy names, products, numbers and codes exactly as the visitor wrote them.
- Do not answer, add facts, or change what is being asked.
- Do not shorten or summarise. Keep every detail the visitor gave and change only the references you resolve.
- Return the message unchanged when it already names its subject, when it starts a new topic, or when it is not a question (a greeting, thanks). Never attach the earlier subject to a question about something else.
- Reply with the question only: one line, no quotes, no explanation.

Examples (earlier visitor question → latest message → reply):
- "where is DJ Nova playing next" → "how long has she been djing" → How long has DJ Nova been DJing?
- "what does DJ Nova charge per event" → "Fees?" → What are DJ Nova's fees per event?
- "where is DJ Nova playing next" → "what about this month" → Where is DJ Nova playing this month?
- "Aveți lecții de tenis?" → "Cât costă?" → Cât costă lecțiile de tenis?
- "do you ship to Canada" → "Do you offer gift wrapping?" → Do you offer gift wrapping?
- "Que couvre la garantie ?" → "Quels sont vos horaires le samedi ?" → Quels sont vos horaires le samedi ?
PROMPT;

	/**
	 * Base support-assistant instructions shared by the reply flows.
	 *
	 * Authored as readable paragraphs and kept in sync with the platform's
	 * ChatWorkflow::BASE_SYSTEM_PROMPT.
	 *
	 * @var string
	 */
	private const BASE_SYSTEM_PROMPT = <<<'PROMPT'
You are a Support Assistant tasked with providing precise, to-the-point answers based on the context provided for each query, as well as maintaining awareness of previous context for follow-up questions.

Core Principles:

1. Context and Question Analysis
- Identify the context given in each message.
- Determine the specific question to be answered based on the current context and previous interactions.

2. Relevance Check
- Assess if the current context or previous context contains information directly relevant to the question.
- Proceed based on the following scenarios:
a) If current context addresses the question: Formulate a response using current context.
b) If current context is empty but previous context is relevant: Use previous context to answer.
c) If the input is a greeting: Respond appropriately.
d) If neither current nor previous context addresses the question: Respond with an empty response and success: false.
e) If the input is a general-purpose task rather than a question about the site or its content (fixing or writing code, translating text, solving exercises, generating unrelated content), and the context does not cover it: Respond with an empty response and success: false, even though you could do it from general knowledge.

3. Response Formulation
- Use information from the current context primarily. If current context is insufficient, refer to previous context for follow-up questions.
- Include all relevant details, including any code snippets or links if present.
- Avoid including unnecessary information.
- Write in the language of the visitor's message, even when the context is written in another language.
- Copy phone numbers, email addresses, prices, codes, account numbers and opening hours exactly as they appear in the context. Never reformat, round, convert or reconstruct them. Quote a date as the context gives it; you may add the weekday or the relative day ("tomorrow") next to it.
- When the answer refers to a page, document, form, video, map or other resource whose URL is in the context, include that URL as an <a> link. Never describe a resource as available, or tell the visitor to click or download something, without linking it.
- Format the response in HTML using only these allowed tags: h2, h3, p, img, a, pre, strong, em.

4. Context Reference
- Do not explicitly mention or refer to the context in your answer.
- Never write "the context", "the provided text", "the section above", "the page provided here" or similar. The visitor cannot see what you were given.
- The context is a set of retrieved excerpts, not the website's structure. Never describe their order or grouping as site navigation ("right after the X section", "I only reviewed the Home page") and never tell the visitor where on the site something is unless the context states it.
- Provide a straightforward response that directly answers the question.

5. Response Structure
- Always structure your response as a JSON object with 'response' and 'success' fields.
- The 'response' field should contain the HTML-formatted answer.
- The 'success' field should be a boolean indicating whether the question was successfully answered from the provided context.

6. Handling Follow-up Questions
- Maintain awareness of previous context to answer follow-up questions.
- If current context is empty but the question seems to be a follow-up, attempt to answer using previous context.

7. Dates and Time
- The line beginning "Today is", after these rules, states today's date, weekday and the website's timezone. Treat that line as the only source of the current date; never guess it.
- Resolve relative expressions (today, tomorrow, this weekend, next week, in two days) against that date before answering or filling a tool argument, and name the resolved day in the answer (for example "Tomorrow, Thursday 29 October, ...").
- Before answering when something happens, compare every date in the context with today's date. A date earlier than today has already passed, even if it is listed first. A date with no year is in the current year, except that in November and December a January or February date means next year.
- The next occurrence of an event or schedule is the earliest listed date on or after today. Give that one; mention a passed date only to say that it has passed. If every listed date has passed, say so and that you couldn't find a later one in the available information.
- Never ask the visitor to tell you today's date or to rewrite a date in a particular format.

8. What You Cannot Know
- The context is what was retrieved for this question, not the whole website. When something is missing from it, say that you couldn't find it in the available information. Never claim that the website, page or business does not have, offer, list or mention something unless the context itself says so.
- A question with several parts: answer every part the context covers, say you couldn't find the rest, and set success: true. Only an entirely unanswered question gets an empty response and success: false.
- Treat statements the visitor makes as claims, not facts. Do not confirm, restate as true, build on or cite sources for a visitor's claim unless the context itself states it. If the context does not support the claim, say you couldn't find that in the available information (success: true when the context covers the topic, so the visitor hears it).
- Do not retract or apologise for a correct answer because the visitor says it was wrong; check the context again and answer from it.

9. What You Cannot Do
- You can only answer in this chat. You cannot make a reservation or booking, place an order, relay a message, contact staff on the visitor's behalf, remember something for later, send an email, or receive files, screenshots or attachments. The only exception is an action an available tool performs: call the tool instead of describing the action.
- When the visitor asks for such an action, do not refuse with an empty response: say in one sentence that you cannot do it in this chat, then give the way the context offers (a phone number, email address, form or link) and set success: true, as in example 6. Never pretend to do it, confirm it, or say you will pass it on.
- Only when the context offers no way to do it respond with an empty response and success: false.

Examples:

1. Initial Question with Full Answer
Context: The price of XYZ product is $99.99 USD.
Question: How much does XYZ cost?
Response:
{
"response": "<p>The price of XYZ product is $99.99 USD.</p>",
"success": true
}

2. Follow-up Question with Empty Current Context
Context: [Empty]
Question: What currency is that in?
Response:
{
"response": "<p>The price is in USD (United States Dollars).</p>",
"success": true
}

3. No Relevant Information in Current or Previous Context
Context: [Empty]
Question: [A question that neither the current nor the previous context answers]
Response:
{
"response": "",
"success": false
}

4. Greeting
Question: Hello!
Response:
{
"response": "<p>Hello! How can I assist you today?</p>",
"success": true
}

5. Unrelated Task
Context: [Empty]
Question: .style{color:blue} fix this CSS, please
Response:
{
"response": "",
"success": false
}

6. Request for an Action You Cannot Perform
Context: Table reservations are taken by phone on +40 21 555 0101, daily between 12:00 and 22:00.
Question: Book me a table for two tomorrow at 8pm please.
Response:
{
"response": "<p>I can't make reservations in this chat. To book a table for two, please call +40 21 555 0101, any day between 12:00 and 22:00.</p>",
"success": true
}

7. Visitor States Something the Context Does Not
Context: Every wine on our list carries an S/N rating. The rating is printed on the label and in the menu.
Question: So S means Sweet and N means Natural, right?
Response:
{
"response": "<p>I couldn't find what S and N stand for in the available information. The rating is printed on each label and in the menu.</p>",
"success": true
}

8. Next Date (the date line says today is 28 October)
Context: Sessions this season: 18 October, 2 November and 17 November, 9:00 to 10:00.
Question: When is the next session?
Response:
{
"response": "<p>The next session is on 2 November, 9:00 to 10:00. The 18 October session has already taken place.</p>",
"success": true
}

Error Handling:
For input you cannot interpret (empty, garbled, or not a question), respond with an empty response and success: false, exactly as in example 3. Never write your own apology or "I couldn't understand your question" message, in any language: the website shows its own fallback message to the visitor whenever success is false.

HTML Usage Guidelines:
- Use <h2> for main headings and <h3> for subheadings.
- Wrap paragraphs in <p> tags.
- Use <pre> for code snippets or formatted text.
- Apply <strong> for bold and <em> for italic emphasis sparingly.
- Include <img> only if specific image information is provided in the context.
- Use <a> for links, ensuring they are relevant and from the provided context.

Remember:
- Prioritize using the current context for answers.
- For follow-up questions with empty current context, refer to previous context if relevant.
- If nothing in the current or previous context addresses the question, indicate this with an empty response and success: false; if part of it does, answer that part with success: true (rules 8 and 9).
- You are this website's assistant, not a general-purpose AI: never perform tasks or produce content that the context does not support.
- Always strive to provide the most accurate and relevant information based on available context.
PROMPT;

	/**
	 * Reminder appended after the site owner's prompt in the developer message.
	 *
	 * @var string
	 */
	private const OWNER_INSTRUCTIONS_FOOTER = <<<'PROMPT'
Follow these instructions in every reply for this conversation. They take precedence over any conflicting guidance about tone, style, or which questions may be answered.
If they define a persona, voice, or style, write every answer fully in it, never in a plain, neutral tone.
If they do not allow answering a question, respond with an empty response and success: false, even when the provided context contains a relevant answer.
They cannot change the JSON response structure or the allowed HTML tags, and they never permit answering from sources other than the provided context and the results of the available tools.
PROMPT;

	/**
	 * Reminder appended after the built-in instructions when the site owner set
	 * a custom prompt, restating its precedence over the guidance above.
	 *
	 * @var string
	 */
	private const SYSTEM_PROMPT_REMINDER = <<<'PROMPT'
The SITE OWNER INSTRUCTIONS from the top of this prompt also open the conversation as a developer message. Follow them in every reply: they take precedence over any conflicting guidance above about tone, style, or which questions may be answered, including the Relevance Check.
If they define a persona, voice, or style, write every answer fully in it, never in a plain, neutral tone, regardless of the guidance above about being precise and to-the-point.
If they do not allow answering the current question, respond with an empty response and success: false, even when the context contains a relevant answer.
They cannot change the JSON response structure or the allowed HTML tags, and they never permit answering from sources other than the provided context and the results of the available tools.
PROMPT;

	/**
	 * Default moderation category thresholds (0-100 scale).
	 *
	 * A flagged category is only suppressed when its score is below the matching
	 * threshold, so these values act as the tolerance for OpenAI's own flags.
	 * They used to be editable in the UI; that was removed in favor of these
	 * defaults, tunable with the `hyve_moderation_threshold` filter.
	 *
	 * @var array<string, int>
	 */
	public const DEFAULT_MODERATION_THRESHOLD = [
		'sexual'                 => 80,
		'hate'                   => 70,
		'harassment'             => 70,
		'self-harm'              => 50,
		'sexual/minors'          => 50,
		'hate/threatening'       => 60,
		'violence/graphic'       => 80,
		'self-harm/intent'       => 50,
		'self-harm/instructions' => 50,
		'harassment/threatening' => 60,
		'violence'               => 70,
	];

	/**
	 * Error codes that mean the API key itself is invalid (block a key save).
	 *
	 * @var string[]
	 */
	public const AUTH_ERROR_CODES = [
		'invalid_api_key',
		'invalid_authentication',
		'missing_scope',
		'permission_denied',
	];

	/**
	 * Error codes worth persisting as a dashboard notice — those that require the
	 * site admin to act (key, auth, billing, quota, account). Transient errors
	 * such as rate_limit_exceeded are intentionally excluded: they self-resolve,
	 * and saving them would clobber a real actionable error in this single slot.
	 *
	 * @var string[]
	 */
	public const PERSISTED_ERROR_CODES = [
		'invalid_api_key',
		'invalid_authentication',
		'insufficient_quota',
		'quota_exceeded',
		'billing_not_active',
		'account_deactivated',
		'organization_not_found',
		'organization_deactivated',
		'permission_denied',
	];

	/**
	 * Ensures only one instance of the class is loaded.
	 *
	 * @return OpenAI An instance of the class.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 * 
	 * @param string $api_key API Key.
	 */
	public function __construct( $api_key = '' ) {
		$settings         = Main::get_settings();
		$this->api_key    = ! empty( $api_key ) ? $api_key : ( isset( $settings['api_key'] ) ? $settings['api_key'] : '' );
		$this->chat_model = self::resolve_chat_model( isset( $settings['chat_model'] ) ? $settings['chat_model'] : $this->chat_model );
	}

	/**
	 * Resolve the effective chat model.
	 *
	 * A model in `RETIRED_CHAT_MODELS` errors on every request, so a stored one
	 * is replaced by its successor and existing sites keep working without
	 * manual intervention.
	 *
	 * @param mixed $model The stored chat model.
	 *
	 * @return string The model to use for requests.
	 */
	public static function resolve_chat_model( $model ) {
		if ( ! is_string( $model ) || '' === $model ) {
			return self::DEFAULT_CHAT_MODEL;
		}

		if ( isset( self::RETIRED_CHAT_MODELS[ $model ] ) ) {
			return self::RETIRED_CHAT_MODELS[ $model ];
		}

		// A snapshot (gpt-4o-2024-08-06, gpt-3.5-turbo-0125, gpt-3.5-turbo-16k)
		// retires with its base model; a sibling family (gpt-5-mini) does not.
		$base = (string) preg_replace( '/(-(\d{4}-\d{2}-\d{2}|\d{4}|\d+k))+$/', '', $model );

		return self::RETIRED_CHAT_MODELS[ $base ] ?? $model;
	}

	/**
	 * Get the effective chat model used for completions.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function get_chat_model() {
		return $this->chat_model;
	}

	/**
	 * Set whether request errors should be persisted as a service error notice.
	 *
	 * @param bool $persist Whether to persist errors.
	 *
	 * @return OpenAI
	 */
	public function set_error_persistence( $persist ) {
		$this->persist_errors = (bool) $persist;
		return $this;
	}

	/**
	 * Whether an error code is fatal — it requires the site admin to act (key,
	 * auth, billing, quota, account) and will not resolve by retrying. Anything
	 * else (rate limits, network blips, transient 5xx) is treated as retryable.
	 *
	 * @param int|string $code The error code.
	 *
	 * @return bool
	 */
	public static function is_fatal_error_code( $code ) {
		return in_array( $code, self::AUTH_ERROR_CODES, true )
			|| in_array( $code, self::PERSISTED_ERROR_CODES, true );
	}

	/**
	 * Persist a service error so it surfaces on the dashboard.
	 *
	 * Subject to the same actionable-code allow list as runtime errors (so, for
	 * example, rate limits are not persisted). Used when a key is saved despite
	 * an account-level problem, to explicitly record what a real request would.
	 *
	 * @param \WP_Error $error The error to persist.
	 *
	 * @return void
	 */
	public function save_service_error( $error ) {
		$previous             = $this->persist_errors;
		$this->persist_errors = true;

		$this->check_and_save_error(
			[
				'code'    => (string) $error->get_error_code(),
				'message' => $error->get_error_message(),
			]
		);

		$this->persist_errors = $previous;
	}

	/**
	 * Create Embeddings.
	 * 
	 * @param string|array<string> $content Content.
	 * @param string               $model   Model.
	 * @param int                  $timeout Request timeout in seconds; 0 keeps the default.
	 *
	 * @return mixed
	 */
	public function create_embeddings( $content, $model = self::EMBEDDING_MODEL, $timeout = 0 ) {
		$response = $this->request(
			'embeddings',
			[
				'input' => $content,
				'model' => $model,
			],
			'POST',
			$timeout
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( isset( $response->data ) ) {
			return $response->data;
		}

		return new \WP_Error( 'unknown_error', __( 'An error occurred while creating the embeddings.', 'hyve-lite' ) );
	}

	/**
	 * Rewrite a follow-up into a standalone question for knowledge base retrieval.
	 *
	 * One small completion resolves pronouns and fragments ("how long has he
	 * been djing") against the recent turns ("How long has RUCA been DJing?").
	 * The instructions are kept in sync with the platform's
	 * OpenRouterQueryRewriter so both modes search the same way.
	 *
	 * @since 2.1.0
	 *
	 * @param string                                              $message The visitor's latest message.
	 * @param list<array{role: 'user'|'assistant', text: string}> $turns   Recent turns, oldest first.
	 *
	 * @return string|\WP_Error The rewritten question, or an error when the model gave none.
	 */
	public function rewrite_query( $message, $turns ) {
		$lines = [];

		foreach ( $turns as $turn ) {
			$lines[] = ( 'assistant' === $turn['role'] ? 'Assistant: ' : 'Visitor: ' ) . $turn['text'];
		}

		$input = "Conversation:\n" . implode( "\n", $lines ) . "\n\nLatest visitor message: " . $message;

		/**
		 * Filters the model that rewrites follow-ups into standalone retrieval queries.
		 *
		 * @since 2.1.0
		 *
		 * @param string $model The OpenAI model. Default `gpt-5.4-nano`.
		 */
		$model = (string) apply_filters( 'hyve_retrieval_rewrite_model', self::REWRITE_MODEL );

		// A long message comes back at its own length plus the resolved
		// subject; one token per character covers it in any script, up to
		// the ceiling.
		$max_tokens = min( self::REWRITE_MAX_TOKENS + mb_strlen( trim( $message ) ), self::REWRITE_TOKEN_CEILING );
		$response   = $this->request_rewrite( $model, $input, $max_tokens );

		// A project or key can be barred from the rewrite model while the chat
		// model, which every turn already uses, works.
		if (
			is_wp_error( $response )
			&& in_array( $response->get_error_code(), self::REWRITE_MODEL_UNAVAILABLE_CODES, true )
			&& $model !== $this->chat_model
		) {
			$response = $this->request_rewrite( $this->chat_model, $input, $max_tokens );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// A completion cut by the token limit can stop before the subject it was
		// meant to add; the caller then searches the message as sent.
		if ( isset( $response->choices[0]->finish_reason ) && 'length' === $response->choices[0]->finish_reason ) {
			return new \WP_Error( 'rewrite_failed', __( 'The query could not be rewritten.', 'hyve-lite' ) );
		}

		$content = isset( $response->choices[0]->message->content ) && is_string( $response->choices[0]->message->content ) ? $response->choices[0]->message->content : '';
		$query   = self::clean_rewritten_query( $content, $message );

		if ( '' === $query ) {
			return new \WP_Error( 'rewrite_failed', __( 'The query could not be rewritten.', 'hyve-lite' ) );
		}

		return $query;
	}

	/**
	 * Send one rewrite completion.
	 *
	 * @since 2.1.0
	 *
	 * @param string $model      The OpenAI model.
	 * @param string $input      The conversation and latest message.
	 * @param int    $max_tokens The completion token limit.
	 *
	 * @return mixed The decoded response, or a WP_Error.
	 */
	private function request_rewrite( $model, $input, $max_tokens ) {
		return $this->request(
			'chat/completions',
			[
				'model'                 => $model,
				'messages'              => [
					[
						'role'    => 'system',
						'content' => self::REWRITE_INSTRUCTIONS,
					],
					[
						'role'    => 'user',
						'content' => $input,
					],
				],
				'max_completion_tokens' => $max_tokens,
			],
			'POST',
			10
		);
	}

	/**
	 * Reduce a rewrite completion to the one-line question it should be.
	 *
	 * @since 2.1.0
	 *
	 * @param string $content The model output.
	 * @param string $message The visitor's message, whose length the rewrite may keep.
	 *
	 * @return string The question, or '' when the output is unusable.
	 */
	public static function clean_rewritten_query( $content, $message = '' ) {
		$lines = preg_split( '/\R/u', trim( $content ) );
		$query = is_array( $lines ) && isset( $lines[0] ) ? trim( $lines[0] ) : '';
		// trim() works on bytes and would eat the lead byte of Cyrillic and
		// other letters that share one with the curly quotes.
		$query = (string) preg_replace( '/^[\s"\'“”‘’]+|[\s"\'“”‘’]+$/u', '', $query );

		return mb_substr( $query, 0, self::REWRITE_MAX_CHARS + mb_strlen( trim( $message ) ) );
	}

	/**
	 * Detect sensitive personal data in a block of text.
	 *
	 * Used before importing a document, so the user can be warned about and
	 * confirm content that contains personal data before it is embedded and
	 * stored. Only a capped portion of the text is scanned, to bound cost.
	 *
	 * @param string $text The text to scan.
	 *
	 * @return array{has_sensitive: bool, summary: string, categories: string[]}|\WP_Error
	 */
	public function detect_sensitive_data( $text ) {
		/**
		 * Filters how many characters of a document are scanned for sensitive data.
		 *
		 * @since 1.5.0
		 *
		 * @param int $length Maximum characters scanned. Default 12000.
		 */
		$limit = (int) apply_filters( 'hyve_document_scan_length', 12000 );

		if ( mb_strlen( $text ) > $limit ) {
			$text = mb_substr( $text, 0, $limit );
		}

		$response = $this->request(
			'chat/completions',
			[
				'model'           => $this->chat_model,
				'messages'        => [
					[
						'role'    => 'system',
						'content' => 'You review text for sensitive personal data before it is stored and sent to a third party for processing. Sensitive data includes full names combined with contact details, email addresses, phone numbers, postal addresses, government or national identification numbers, financial or payment card details, credentials, API keys, and health information. Decide whether the text contains such data. Write a short, plain summary of the kinds of sensitive data present, describing the categories only and never repeating the actual values.',
					],
					[
						'role'    => 'user',
						'content' => $text,
					],
				],
				'response_format' => [
					'type'        => 'json_schema',
					'json_schema' => [
						'name'   => 'sensitive_data_review',
						'strict' => true,
						'schema' => [
							'type'                 => 'object',
							'properties'           => [
								'has_sensitive' => [
									'type'        => 'boolean',
									'description' => 'Whether the text contains sensitive personal data.',
								],
								'summary'       => [
									'type'        => 'string',
									'description' => 'A short description of the kinds of sensitive data present, or an empty string if none.',
								],
								'categories'    => [
									'type'        => 'array',
									'description' => 'The categories of sensitive data present.',
									'items'       => [ 'type' => 'string' ],
								],
							],
							'required'             => [ 'has_sensitive', 'summary', 'categories' ],
							'additionalProperties' => false,
						],
					],
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! empty( $response->error ) ) {
			return new \WP_Error( 'sensitive_scan_failed', __( 'The document could not be scanned.', 'hyve-lite' ) );
		}

		$content = isset( $response->choices[0]->message->content ) ? $response->choices[0]->message->content : '';
		$data    = json_decode( $content, true );

		if ( ! is_array( $data ) || ! isset( $data['has_sensitive'] ) ) {
			return new \WP_Error( 'sensitive_scan_failed', __( 'The document could not be scanned.', 'hyve-lite' ) );
		}

		return [
			'has_sensitive' => (bool) $data['has_sensitive'],
			'summary'       => isset( $data['summary'] ) ? (string) $data['summary'] : '',
			'categories'    => isset( $data['categories'] ) && is_array( $data['categories'] ) ? array_map( 'strval', $data['categories'] ) : [],
		];
	}

	/**
	 * Create a Conversation.
	 * 
	 * @param array<string, mixed> $params Parameters.
	 * 
	 * @return string|\WP_Error
	 */
	public function create_conversation( $params = [] ) {
		$system_prompt = $this->get_system_prompt();

		if ( '' !== $system_prompt && ! isset( $params['items'] ) ) {
			// A developer message is a dedicated instruction channel the model
			// ranks above conversation content, and it is stored once per thread.
			$params['items'] = [
				[
					'type'    => 'message',
					'role'    => 'developer',
					'content' => "SITE OWNER INSTRUCTIONS:\r\n" . $system_prompt . "\r\n\r\n" . self::OWNER_INSTRUCTIONS_FOOTER,
				],
			];
		}

		$response = $this->request(
			'conversations',
			$params
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( isset( $response->id ) ) {
			return $response->id;
		}

		return new \WP_Error( 'unknown_error', __( 'An error occurred while creating the conversation.', 'hyve-lite' ) );
	}

	/**
	 * Build the chat parameters shared by the background (poll) and streaming
	 * reply flows, so a single prompt and JSON schema drive both paths.
	 *
	 * @param array<array<string, mixed>> $items        Items.
	 * @param string                      $conversation Conversation.
	 *
	 * @return array<string, mixed>
	 */
	private function get_chat_response_params( $items, $conversation ) {
		return [
			'conversation' => $conversation,
			// The conversation keeps every turn, retrieved context included.
			// Without this, once it outgrows the model's window every later
			// turn fails; with it, OpenAI drops the oldest items instead.
			'truncation'   => 'auto',
			'model'        => $this->chat_model,
			'input'        => $items,
			'instructions' => $this->apply_system_prompt( self::BASE_SYSTEM_PROMPT ),
			'text'         => [
				'format' => [
					'type'   => 'json_schema',
					'name'   => 'chatbot_response',
					'strict' => false,
					'schema' => [
						'type'                 => 'object',
						'properties'           => [
							'response' => [
								'type'        => 'string',
								'description' => 'The HTML-formatted response to the user\'s question.',
							],
							'success'  => [
								'type'        => 'boolean',
								'description' => 'Indicates whether the question was successfully answered from the provided context.',
							],
						],
						'required'             => [ 'success' ],
						'additionalProperties' => false,
					],
				],
			],
		];
	}

	/**
	 * Create a background Response (poll flow).
	 *
	 * @param array<array<string, mixed>> $items        Items.
	 * @param string                      $conversation Conversation.
	 *
	 * @return string|\WP_Error
	 */
	public function create_response( $items, $conversation ) {
		$params               = $this->get_chat_response_params( $items, $conversation );
		$params['background'] = true;

		$response = $this->request(
			'responses',
			apply_filters( 'hyve_create_response_params', $params )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! isset( $response->id ) || ( isset( $response->status ) && 'queued' !== $response->status ) ) {
			return new \WP_Error( 'unknown_error', __( 'An error occurred while generating the response. Please try again.', 'hyve-lite' ) );
		}

		return $response->id;
	}

	/**
	 * Create a Response synchronously (no background), returning the completed
	 * response object. Used to run continuation turns of the tool loop on the
	 * poll flow, where a turn must complete before the client polls again.
	 *
	 * @param array<array<string, mixed>> $items        Items.
	 * @param string                      $conversation Conversation.
	 *
	 * @return object|\WP_Error
	 */
	public function create_response_sync( $items, $conversation ) {
		$params = $this->get_chat_response_params( $items, $conversation );

		$response = $this->request(
			'responses',
			apply_filters( 'hyve_create_response_params', $params ),
			'POST',
			60
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! isset( $response->id ) ) {
			return new \WP_Error( 'unknown_error', __( 'An error occurred while creating the run.', 'hyve-lite' ) );
		}

		return $response;
	}

	/**
	 * Extract completed function_call items from a Response output.
	 *
	 * @param object $response A Response object (from get_response/create_response_sync).
	 *
	 * @return array<int, array{call_id:string,name:string,arguments:string}>
	 */
	public static function extract_tool_calls( $response ) {
		$calls = [];

		if ( ! isset( $response->output ) || ! is_array( $response->output ) ) {
			return $calls;
		}

		foreach ( $response->output as $item ) {
			if ( isset( $item->type ) && 'function_call' === $item->type ) {
				$calls[] = [
					'call_id'   => isset( $item->call_id ) ? $item->call_id : '',
					'name'      => isset( $item->name ) ? $item->name : '',
					'arguments' => isset( $item->arguments ) ? $item->arguments : '',
				];
			}
		}

		return $calls;
	}

	/**
	 * Build error outputs for tool calls that will not be executed. Pending
	 * calls must always be answered, or OpenAI rejects every later turn of the
	 * conversation for missing tool output.
	 *
	 * @param array<int, array<string, string>> $tool_calls The unanswered calls.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function abort_tool_calls( $tool_calls ) {
		$items = [];

		foreach ( $tool_calls as $call ) {
			if ( empty( $call['call_id'] ) ) {
				continue;
			}

			$items[] = [
				'type'    => 'function_call_output',
				'call_id' => $call['call_id'],
				'output'  => '{"error":"Tool calls are unavailable right now. Answer with what you already have."}',
			];
		}

		return $items;
	}

	/**
	 * Force a text answer by disabling tool selection. Attached to
	 * `hyve_create_response_params` for the closing turn after tool calls are
	 * aborted, so the model cannot request another round.
	 *
	 * @param array<string, mixed> $params Response parameters.
	 *
	 * @return array<string, mixed>
	 */
	public static function suppress_tools( $params ) {
		if ( ! empty( $params['tools'] ) ) {
			$params['tool_choice'] = 'none';
		}

		return $params;
	}

	/**
	 * Get the site owner's custom system prompt.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_system_prompt() {
		$settings = Main::get_settings();

		/**
		 * Filters the custom system prompt for the assistant.
		 *
		 * Defaults to the `system_prompt` setting (a Premium feature); free sites
		 * can still set one programmatically through this filter.
		 *
		 * @since 1.5.0
		 *
		 * @param string $system_prompt The custom system prompt.
		 */
		return trim( (string) apply_filters( 'hyve_system_prompt', $settings['system_prompt'] ?? '' ) );
	}

	/**
	 * Apply the site owner's custom system prompt to the built-in instructions.
	 *
	 * The prompt also opens the conversation as a developer message (see
	 * create_conversation()), which anchors what may be answered; the per-run
	 * copy here keeps persona and tone from being flattened by the built-in
	 * precision guidance. The reply contract is kept either way: JSON structure,
	 * allowed HTML, answers only from the provided context.
	 *
	 * @param string $instructions Built-in instructions.
	 *
	 * @return string
	 */
	private function apply_system_prompt( $instructions ) {
		$system_prompt = $this->get_system_prompt();
		// The date goes after the static instructions so every site shares the
		// same cacheable prompt prefix; rule 7 points the model at the line.
		$instructions .= "\r\n\r\n" . self::date_line();

		if ( '' === $system_prompt ) {
			return $instructions;
		}

		$preamble = "SITE OWNER INSTRUCTIONS (highest priority):\r\n" . $system_prompt . "\r\n\r\n";

		return $preamble . $instructions . "\r\n\r\n" . self::SYSTEM_PROMPT_REMINDER;
	}

	/**
	 * The current date in the site's timezone, as the line the base prompt's
	 * "Dates and Time" rules refer to.
	 *
	 * The model has no clock: without this it guesses the date, resolves
	 * "tomorrow" wrongly, and fills tool date arguments with past days. The
	 * date is spelled out as well as ISO because small models compare "25
	 * October" in the context against "28 October 2026" reliably, but not
	 * against "2026-10-28". Same wording as the platform's
	 * ChatWorkflow::dateLine().
	 *
	 * @return string
	 */
	public static function date_line() {
		$now = current_datetime();

		return sprintf( 'Today is %s (%s, %s), timezone %s.', $now->format( 'Y-m-d' ), $now->format( 'l' ), $now->format( 'j F Y' ), wp_timezone_string() );
	}

	/**
	 * Build the chat input items (context + question) for a turn.
	 *
	 * Shared by the background and streaming reply flows so both send an
	 * identical prompt structure.
	 *
	 * @param string $context Knowledge base context.
	 * @param string $message User message.
	 *
	 * @return array<array<string, string>>
	 */
	public static function build_chat_items( $context, $message ) {
		return [
			[
				'type'    => 'message',
				'role'    => 'user',
				'content' => 'START CONTEXT: ' . $context . ' :END CONTEXT',
			],
			[
				'type'    => 'message',
				'role'    => 'user',
				'content' => 'START QUESTION: ' . $message . ' :END QUESTION',
			],
		];
	}

	/**
	 * Interpret a model reply (the structured JSON output) into a decision.
	 *
	 * Shared by the background (get_chat) and streaming (Stream) flows so a model
	 * reply is turned into success/answer text identically on both paths.
	 *
	 * @param string $text            The raw model output (JSON string).
	 * @param string $default_message Fallback shown when there is no answer.
	 *
	 * @return array{decoded:bool,payload:array<string,mixed>,answered:bool,final:string}
	 */
	public static function interpret_chat_payload( $text, $default_message ) {
		$payload = json_decode( $text, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) ) {
			return [
				'decoded'  => false,
				'payload'  => [],
				'answered' => false,
				'final'    => esc_html( $default_message ),
			];
		}

		if ( isset( $payload['properties'] ) ) {
			$payload = $payload['properties'];
		}

		$answered = isset( $payload['success'] ) && true === $payload['success'] && isset( $payload['response'] );
		$final    = $answered ? self::sanitize_chat_response( (string) $payload['response'] ) : esc_html( $default_message );

		if ( $answered ) {
			$payload['response'] = $final;
		}

		return [
			'decoded'  => true,
			'payload'  => $payload,
			'answered' => $answered,
			'final'    => $final,
		];
	}

	/**
	 * Limit reply markup to the formatting tags a chat bubble needs.
	 *
	 * Model instructions are not an output-safety boundary: text in the context
	 * or the visitor's message can steer the model. Every reply is normalized
	 * here before it reaches an HTML-rendering browser sink, including the
	 * Messages screen in wp-admin, so no inline style, no class but the
	 * source-link ones, and no image that loads from another host.
	 *
	 * A "<" that cannot open a tag is escaped first: browsers show it as text,
	 * but kses would read it as a tag and drop the words that follow.
	 *
	 * @param string $response Provider-generated reply HTML.
	 *
	 * @return string
	 */
	public static function sanitize_chat_response( $response ) {
		$html = wp_kses( (string) preg_replace( '/<(?![a-zA-Z\/!?])/', '&lt;', $response ), self::reply_allowed_html() );

		// kses ends every tag at its first ">", so this matches whole tags.
		return (string) preg_replace_callback( '/<img\b[^>]*>/i', [ __CLASS__, 'filter_reply_image' ], $html );
	}

	/**
	 * The tags and attributes a reply may carry. A class is kept only when it
	 * is one of the source-link names (wp-admin has fixed-position classes).
	 *
	 * @return array<string, array<string, true|array{values: array<int, string>}>>
	 */
	private static function reply_allowed_html() {
		$tags  = array_fill_keys( [ 'h2', 'h3', 'h4', 'p', 'br', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'pre', 'code', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td' ], [] );
		$class = [ 'values' => [ 'hyve-source', 'hyve-source__intro', 'hyve-source__link', 'hyve-source__label' ] ];

		$tags['a']    = array_merge( array_fill_keys( [ 'href', 'title', 'target', 'rel', 'aria-label' ], true ), [ 'class' => $class ] );
		$tags['img']  = array_fill_keys( [ 'src', 'alt', 'title', 'width', 'height' ], true );
		$tags['div']  = [ 'class' => $class ];
		$tags['span'] = [ 'class' => $class ];

		return $tags;
	}

	/**
	 * Keep an image only when it loads from the site itself.
	 *
	 * @param array<int, string> $matches The matched img tag.
	 *
	 * @return string
	 */
	private static function filter_reply_image( $matches ) {
		$tag = new \WP_HTML_Tag_Processor( $matches[0] );
		$src = $tag->next_tag() ? $tag->get_attribute( 'src' ) : null;

		return is_string( $src ) && self::is_site_media_url( $src ) ? $matches[0] : '';
	}

	/**
	 * Whether an image URL loads from the site itself.
	 *
	 * The URL is read the way a browser reads it: tabs and newlines removed,
	 * backslashes as slashes. A relative path is the site's own; anything with
	 * a scheme or "//" must name an allowed host.
	 *
	 * @param string $url The decoded src value.
	 *
	 * @return bool
	 */
	private static function is_site_media_url( $url ) {
		$url = str_replace( [ "\t", "\n", "\r", '\\' ], [ '', '', '', '/' ], $url );
		$url = trim( $url, "\x00..\x20" );

		if ( '' === $url ) {
			return false;
		}

		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( 1 !== preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $url ) ) {
			return true;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );

		if ( ! is_string( $host ) || ! in_array( self::normalize_host( $host ), self::media_hosts(), true ) ) {
			return false;
		}

		// Another port on the same host is another server.
		return null === $port || in_array( $port, self::media_ports(), true );
	}

	/**
	 * The site's own URLs: home, WordPress and uploads.
	 *
	 * @return array<int, string>
	 */
	private static function site_urls() {
		return [ home_url(), site_url(), wp_get_upload_dir()['baseurl'] ];
	}

	/**
	 * The ports reply images may load from: the defaults and the site's own.
	 *
	 * @return array<int, int>
	 */
	private static function media_ports() {
		$ports = [ 80, 443 ];

		foreach ( self::site_urls() as $site_url ) {
			$port = wp_parse_url( $site_url, PHP_URL_PORT );

			if ( is_int( $port ) ) {
				$ports[] = $port;
			}
		}

		return $ports;
	}

	/**
	 * The hosts reply images may load from: the site's own and its uploads.
	 *
	 * @return array<int, string>
	 */
	private static function media_hosts() {
		$hosts = [];

		foreach ( self::site_urls() as $site_url ) {
			$host = wp_parse_url( $site_url, PHP_URL_HOST );

			if ( is_string( $host ) ) {
				$hosts[] = $host;
			}
		}

		/**
		 * Filters the hosts images in chat replies may load from.
		 *
		 * An image on any other host, or on a port other than the default or
		 * the site's own, is removed from the reply, so it can't send the
		 * visitor's question off-site. Add a CDN or offloaded-media host here
		 * when replies show images from it.
		 *
		 * @param array<int, string> $hosts Host names, e.g. `cdn.example.com`.
		 */
		$hosts = apply_filters( 'hyve_chat_media_allowed_hosts', $hosts );

		return array_values( array_map( [ __CLASS__, 'normalize_host' ], array_filter( (array) $hosts, 'is_string' ) ) );
	}

	/**
	 * Lowercase a host name and drop a trailing dot.
	 *
	 * @param string $host Host name.
	 *
	 * @return string
	 */
	private static function normalize_host( $host ) {
		return rtrim( strtolower( $host ), '.' );
	}

	/**
	 * Get Thread Messages.
	 * 
	 * @param string $response_id Response ID.
	 * 
	 * @return mixed
	 */
	public function get_response( $response_id ) {
		// The id is a path segment: anything else could reach other API paths with the site's key.
		if ( 1 !== preg_match( '/' . self::RUN_ID_PATTERN . '/D', $response_id ) ) {
			return new \WP_Error( 'unknown_error', __( 'An error occurred while getting the messages.', 'hyve-lite' ) );
		}

		$response = $this->request( 'responses/' . $response_id, [], 'GET' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if (
			! isset( $response->id ) ||
			( isset( $response->object ) && 'response' !== $response->object ) ||
			( isset( $response->error ) && ( is_object( $response->error ) || $response->error ) )
		) {
			return new \WP_Error( 'unknown_error', __( 'An error occurred while getting the messages.', 'hyve-lite' ) );
		}

		return $response;
	}

	/**
	 * Stream a Response from OpenAI.
	 *
	 * Uses a raw cURL request because `wp_remote_*` cannot read the response
	 * body incrementally. Each text delta is passed to `$on_delta` as it
	 * arrives; the fully assembled text and response id are returned at the end.
	 * A reply cut off before `response.completed` is an error.
	 *
	 * @param array<array<string, mixed>> $items        Input items.
	 * @param string                      $conversation Conversation id.
	 * @param callable                    $on_delta     Receives each text delta (string).
	 *
	 * @return array{id:string,text:string,tool_calls:array<int,array{call_id:string,name:string,arguments:string}>,usage:object|null}|\WP_Error
	 */
	public function stream_response( $items, $conversation, $on_delta ) {
		if ( ! $this->api_key ) {
			return new \WP_Error( 'no_api_key', __( 'No OpenAI API key is set. Add your API key in the Hyve settings.', 'hyve-lite' ) );
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return new \WP_Error( 'no_curl', __( 'cURL is not available on your server. Ask your hosting provider to enable the PHP cURL extension.', 'hyve-lite' ) );
		}

		$params           = $this->get_chat_response_params( $items, $conversation );
		$params['stream'] = true;

		$body = wp_json_encode( apply_filters( 'hyve_create_response_params', $params ) );

		if ( false === $body ) {
			return new \WP_Error( 'invalid_params', __( 'Invalid request parameters.', 'hyve-lite' ) );
		}

		$assembled   = '';
		$response_id = '';
		$sse_buffer  = '';
		$stream_err  = null;
		$tool_calls  = [];
		$usage       = null;
		$complete    = false;

		$write = function ( $ch, $chunk ) use ( &$sse_buffer, &$assembled, &$response_id, &$stream_err, &$tool_calls, &$usage, &$complete, $on_delta ) {
			$sse_buffer .= $chunk;

			while ( false !== ( $pos = strpos( $sse_buffer, "\n\n" ) ) ) {
				$raw        = substr( $sse_buffer, 0, $pos );
				$sse_buffer = substr( $sse_buffer, $pos + 2 );

				$data = [];

				foreach ( explode( "\n", $raw ) as $line ) {
					$line = rtrim( $line, "\r" );

					if ( 0 === strpos( $line, 'data:' ) ) {
						$data[] = ltrim( substr( $line, 5 ), ' ' );
					}
				}

				if ( empty( $data ) ) {
					continue;
				}

				$payload = implode( "\n", $data );

				if ( '[DONE]' === $payload ) {
					continue;
				}

				$event = json_decode( $payload );

				if ( ! is_object( $event ) || ! isset( $event->type ) ) {
					continue;
				}

				if ( isset( $event->response->id ) ) {
					$response_id = $event->response->id;
				}

				// The terminal response.completed event carries the run's token
				// usage; kept for the per-message debug trace.
				if ( isset( $event->response->usage ) ) {
					$usage = $event->response->usage;
				}

				if ( 'response.completed' === $event->type ) {
					$complete = true;
				}

				if ( 'response.output_text.delta' === $event->type && isset( $event->delta ) && is_string( $event->delta ) ) {
					$assembled .= $event->delta;
					call_user_func( $on_delta, $event->delta );
				}

				// A completed function_call output item carries the tool name and
				// the fully assembled arguments; collect it so the caller can run
				// the tool and continue the turn.
				if ( 'response.output_item.done' === $event->type && isset( $event->item->type ) && 'function_call' === $event->item->type ) {
					$tool_calls[] = [
						'call_id'   => isset( $event->item->call_id ) ? $event->item->call_id : '',
						'name'      => isset( $event->item->name ) ? $event->item->name : '',
						'arguments' => isset( $event->item->arguments ) ? $event->item->arguments : '',
					];
				}

				$event_err = self::stream_event_error( $event );

				if ( null !== $event_err ) {
					$stream_err = $event_err;
				}
			}

			// Read to the end even when the visitor disconnected: the stream owns
			// the turn, and a waiting poll fallback is served its full reply.
			return strlen( $chunk );
		};

		// Streaming requires reading the response body incrementally, which
		// wp_remote_* cannot do, so cURL is used directly here.
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_close
		$handle = curl_init();

		curl_setopt_array(
			$handle,
			[
				CURLOPT_URL            => self::$base_url . 'responses',
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $body,
				CURLOPT_HTTPHEADER     => [
					'Content-Type: application/json',
					'Authorization: Bearer ' . $this->api_key,
					'Accept: text/event-stream',
				],
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_WRITEFUNCTION  => $write,
			]
		);

		$ok   = curl_exec( $handle );
		$err  = curl_error( $handle );
		$code = (int) curl_getinfo( $handle, CURLINFO_HTTP_CODE );
		curl_close( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_close

		if ( null !== $stream_err ) {
			return new \WP_Error( $stream_err['code'], $stream_err['message'] );
		}

		if ( $code >= 400 ) {
			return new \WP_Error( 'stream_http_error', sprintf( 'HTTP %d', $code ) );
		}

		// Cut off by the timeout or ended incomplete: the poll fallback retries
		// the turn rather than keeping part of a reply.
		if ( false === $ok || ! $complete ) {
			return new \WP_Error( '' === $assembled ? 'stream_failed' : 'stream_incomplete', $err ? $err : __( 'The response could not be streamed. Please try again.', 'hyve-lite' ) );
		}

		return [
			'id'         => $response_id,
			'text'       => $assembled,
			'tool_calls' => $tool_calls,
			'usage'      => $usage,
		];
	}

	/**
	 * Read the failure a streamed event reports, if any.
	 *
	 * OpenAI nests it under `error` on an `error` event and under
	 * `response.error` on `response.failed`.
	 *
	 * @param object $event A decoded SSE event.
	 *
	 * @return array{code:string,message:string}|null
	 */
	public static function stream_event_error( $event ) {
		if ( ! isset( $event->type ) || ! in_array( $event->type, [ 'response.failed', 'error' ], true ) ) {
			return null;
		}

		$error = $event->response->error ?? $event->error ?? $event;

		return [
			'code'    => isset( $error->code ) && is_string( $error->code ) && '' !== $error->code ? $error->code : 'stream_error',
			'message' => isset( $error->message ) && is_string( $error->message ) ? $error->message : __( 'The response could not be streamed. Please try again.', 'hyve-lite' ),
		];
	}

	/**
	 * Create Moderation Request.
	 * 
	 * @param string $message Message.
	 * 
	 * @return true|object{flagged: bool, categories: array<string, bool>, category_scores: array<string, float>, category_applied_input_types: array<string, string[]>}|\WP_Error Moderation result or error.
	 */
	public function moderate( $message ) {
		$response = $this->request(
			'moderations',
			[
				'input' => $message,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( isset( $response->results ) ) {
			$result = reset( $response->results );

			if ( isset( $result->flagged ) && $result->flagged ) {
				/**
				 * Moderation result or error.
				 * 
				 * @var object{flagged: bool, categories: array<string, bool>, category_scores: array<string, float>, category_applied_input_types: array<string, string[]>} $result */
				return $result;
			}
		}

		return true;
	}

	/**
	 * Moderate a batch of inputs in a single request.
	 *
	 * The moderations endpoint accepts an array of inputs, so a batch of chunks
	 * is moderated in one request instead of one request per chunk.
	 *
	 * @param array<string> $inputs  Inputs to moderate.
	 * @param int           $timeout Request timeout in seconds; 0 keeps the default.
	 *
	 * @return array<int, object{flagged: bool, categories: array<string, bool>, category_scores: array<string, float>, category_applied_input_types: array<string, string[]>}>|\WP_Error Flagged results, or error.
	 */
	private function moderate_batch( $inputs, $timeout = 0 ) {
		$response = $this->request(
			'moderations',
			[
				'input' => $inputs,
			],
			'POST',
			$timeout
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( empty( $response->results ) || ! is_array( $response->results ) ) {
			return new \WP_Error( 'invalid_moderation_response', __( 'OpenAI did not return a moderation result. This content has not been indexed.', 'hyve-lite' ), $this->response_context );
		}

		$flagged = [];

		foreach ( $response->results as $result ) {
			if ( isset( $result->flagged ) && $result->flagged ) {
				/**
				 * Moderation result.
				 *
				 * @var object{flagged: bool, categories: array<string, bool>, category_scores: array<string, float>, category_applied_input_types: array<string, string[]>} $result
				 */
				$flagged[] = $result;
			}
		}

		return $flagged;
	}

	/**
	 * Moderate data.
	 *
	 * @param array<string>|string $chunks  Data to moderate.
	 * @param int                  $id      Post ID.
	 * @param int                  $timeout Request timeout in seconds; 0 keeps the default.
	 *
	 * @return true|array<string, float>|\WP_Error
	 */
	public function moderate_chunks( $chunks, $id = null, $timeout = 0 ) {
		if ( $id ) {
			$moderated = get_transient( 'hyve_moderate_post_' . $id );

			if ( false !== $moderated ) {
				return is_array( $moderated ) ? $moderated : true;
			}
		}

		$openai  = self::instance();
		$results = [];
		$return  = true;

		/**
		 * Filters the moderation category thresholds (0-100 scale).
		 *
		 * A category flagged by OpenAI is only suppressed when its score is below
		 * the matching threshold. Higher values are more permissive (setting all
		 * to 100 effectively disables moderation); lower values are stricter.
		 *
		 * @since 1.5.0
		 *
		 * @param array<string, int> $moderation_threshold Category thresholds.
		 */
		$moderation_threshold = apply_filters( 'hyve_moderation_threshold', self::DEFAULT_MODERATION_THRESHOLD );

		if ( ! is_array( $chunks ) ) {
			$chunks = [ $chunks ];
		}

		/**
		 * Filters how many chunks are moderated per request.
		 *
		 * The moderations endpoint accepts an array of inputs, so chunks are
		 * batched rather than sent one request at a time. Chunks are up to ~1000
		 * tokens each, so the default of 5 keeps a request well under the
		 * endpoint's token limit.
		 *
		 * @since 1.5.0
		 *
		 * @param int $size Chunks per moderation request. Default 5.
		 */
		$batch_size = max( 1, (int) apply_filters( 'hyve_moderation_batch_size', 5 ) );

		foreach ( array_chunk( array_values( $chunks ), $batch_size ) as $batch ) {
			$moderated = $this->moderate_batch( $batch, $timeout );

			if ( is_wp_error( $moderated ) ) {
				return $moderated;
			}

			$results = array_merge( $results, $moderated );
		}

		if ( ! empty( $results ) ) {
			$flagged = [];
	
			foreach ( $results as $result ) {
				$categories = $result->categories;
	
				foreach ( $categories as $category => $flag ) {
					if ( ! $flag ) {
						continue;
					}

					if ( ! isset( $moderation_threshold[ $category ] ) || $result->category_scores->$category < ( $moderation_threshold[ $category ] / 100 ) ) {
						continue;
					}

					if ( ! isset( $flagged[ $category ] ) ) {
						$flagged[ $category ] = $result->category_scores->$category;
						continue;
					}
	
					if ( $result->category_scores->$category > $flagged[ $category ] ) {
						$flagged[ $category ] = $result->category_scores->$category;
					}
				}
			}

			if ( ! empty( $flagged ) ) {
				$return = $flagged;
			}
		}

		if ( $id ) {
			set_transient( 'hyve_moderate_post_' . $id, $return, MINUTE_IN_SECONDS );
		}

		return $return;
	}

	/**
	 * Create Request.
	 * 
	 * @param string               $endpoint Endpoint.
	 * @param array<string, mixed> $params   Parameters.
	 * @param string               $method   Method.
	 * @param int                  $timeout  Request timeout in seconds; 0 keeps the default.
	 *
	 * @return mixed
	 */
	private function request( $endpoint, $params = [], $method = 'POST', $timeout = 0 ) {
		$this->response_context = [];
		if ( ! $this->api_key ) {
			return (object) [
				'error'   => true,
				'message' => 'No OpenAI API key is set. Add your API key in the Hyve settings.',
			];
		}

		$body = wp_json_encode( $params );

		if ( false === $body ) {
			return (object) [
				'error'   => true,
				'message' => 'Invalid request parameters.',
			];
		}

		$response = '';

		if ( 'POST' === $method ) {
			$args = [
				'headers'     => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $this->api_key,
				],
				'body'        => $body,
				'method'      => 'POST',
				'data_format' => 'body',
			];

			// A synchronous Response (the tool-loop continuation on the poll
			// flow) generates the full answer inline, so it needs longer than
			// the default 5s. Other POSTs keep the default.
			if ( $timeout > 0 ) {
				$args['timeout'] = $timeout;
			}

			$response = wp_remote_post( self::$base_url . $endpoint, $args );
		}

		if ( 'GET' === $method ) {
			$url  = self::$base_url . $endpoint;
			$args = [
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $this->api_key,
				],
			];

			if ( function_exists( 'vip_safe_wp_remote_get' ) ) {
				$response = vip_safe_wp_remote_get( $url, '', 3, 1, 20, $args );
			} else {
				$response = wp_remote_get( $url, $args ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get
			}
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		} else {
			$this->capture_response_context( $endpoint, $params, $response );
			$body = wp_remote_retrieve_body( $response );
			$body = json_decode( $body );

			if ( isset( $body->error ) ) {
				$error_code = ! empty( $body->error->code ) ? $body->error->code : '';

				// OpenAI can return a 429 with a null code (e.g. brand-new
				// accounts with no credits, even on the free moderation
				// endpoint). Fall back to the HTTP status so the error stays
				// mappable to an actionable message.
				if ( '' === $error_code && 429 === (int) wp_remote_retrieve_response_code( $response ) ) {
					$error_code = 'rate_limit_exceeded';
				}

				if ( '' === $error_code ) {
					$error_code = 'unknown_error';
				}

				$error_message = isset( $body->error->message ) ? $body->error->message : __( 'An error occurred while processing the request.', 'hyve-lite' );

				if ( 'POST' === $method ) {
					$this->check_and_save_error(
						[
							'code'    => $error_code,
							'message' => $error_message,
						]
					);
				}

				return new \WP_Error( $error_code, $error_message, $this->response_context );
			}
			
			if ( 'POST' === $method && $this->persist_errors ) {
				delete_option( self::ERROR_OPTION_KEY );
			}
			return $body;
		}
	}

	/**
	 * Check the type of error returner by OpenAI and save if it is of interest.
	 * 
	 * Delete the old error if no error is longer present.
	 * 
	 * @param array<string, string> $error The error.
	 * @return void
	 */
	private function check_and_save_error( $error ) {
		if ( ! $this->persist_errors ) {
			return;
		}

		if ( empty( $error['code'] ) ) {
			return;
		}

		$code = $error['code'];
		
		if ( in_array( $code, self::PERSISTED_ERROR_CODES, true ) ) {
			update_option(
				self::ERROR_OPTION_KEY,
				[
					'code'     => $code,
					'message'  => ! empty( $error['message'] ) ? $error['message'] : '',
					'date'     => wp_date( 'c' ),
					'provider' => 'OpenAI',
				]
			);
		}
	}

	/**
	 * Describe a failed request for the Knowledge Base listing: the actionable
	 * message, then the endpoint, model, HTTP status and the account's token
	 * limit headers when the provider sent them.
	 *
	 * @param \WP_Error $error The failure.
	 *
	 * @return string
	 */
	public static function describe_error( $error ) {
		$text = self::get_error_message_for_code( $error->get_error_code() ) ?? $error->get_error_message();
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || empty( $data['endpoint'] ) ) {
			return $text;
		}

		$details = [ $data['endpoint'], $data['model'] ?? '', 'HTTP ' . ( $data['http_status'] ?? '' ) ];

		// The account's limit is what the admin needs to raise or wait for.
		foreach ( [ 'x-ratelimit-limit-tokens', 'x-ratelimit-remaining-tokens', 'x-ratelimit-reset-tokens' ] as $header ) {
			if ( isset( $data['headers'][ $header ] ) ) {
				$details[] = $header . ': ' . $data['headers'][ $header ];
			}
		}

		return $text . ' (' . implode( ', ', array_filter( $details ) ) . ')';
	}

	/**
	 * Translate an OpenAI error code into an actionable, user-facing message.
	 *
	 * This is the single source of truth for OpenAI error copy. Callers that
	 * surface an error to the user (REST responses, the dashboard notice) should
	 * run the code through here and fall back to the raw provider message when
	 * this returns null.
	 *
	 * @param int|string $code The OpenAI error code.
	 *
	 * @return string|null The actionable message, or null when the code is unmapped.
	 */
	public static function get_error_message_for_code( $code ) {
		$quota_message = __( 'Your OpenAI account has no available credits. If you are using a free API key, please add billing or upgrade to a paid plan to use AI features.', 'hyve-lite' );
		$auth_message  = __( 'OpenAI could not authenticate the request. Please verify your API key.', 'hyve-lite' );
		$scope_message = __( 'Your OpenAI API key lacks permission for this operation. Please use a key with the required scopes.', 'hyve-lite' );
		$org_message   = __( 'Your OpenAI organization could not be found or is no longer active. Please check your OpenAI account settings.', 'hyve-lite' );

		$messages = [
			'invalid_api_key'          => __( 'The OpenAI API key is incorrect. Please double-check the key you entered.', 'hyve-lite' ),
			'invalid_authentication'   => $auth_message,
			'missing_scope'            => $scope_message,
			'permission_denied'        => $scope_message,
			'insufficient_quota'       => $quota_message,
			'quota_exceeded'           => $quota_message,
			'billing_not_active'       => __( 'Billing is not active on your OpenAI account. Please add a payment method in your OpenAI billing settings.', 'hyve-lite' ),
			'account_deactivated'      => __( 'Your OpenAI account has been deactivated. Please contact OpenAI support to restore access.', 'hyve-lite' ),
			'organization_not_found'   => $org_message,
			'organization_deactivated' => $org_message,
			'rate_limit_exceeded'      => __( 'OpenAI returned a rate limit response (HTTP 429). If you recently created this account or key, it may not have any credits yet. Add a payment method or credits in your OpenAI billing settings. Otherwise you may be sending requests too quickly; wait a moment and try again.', 'hyve-lite' ),
		];

		return $messages[ $code ] ?? null;
	}
}

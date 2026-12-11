<?php
/**
 * Tests for the usage telemetry payload.
 *
 * @package Codeinwp\HyveLite
 */

use ThemeIsle\HyveLite\Main;

/**
 * Class PluginUsageTest
 */
class PluginUsageTest extends WP_UnitTestCase {

	/**
	 * Settings reported with their values.
	 *
	 * @var list<string>
	 */
	const VALUE_KEYS = [
		'ai_mode',
		'chat_model',
		'similarity_score_threshold',
		'post_row_addon_enabled',
		'sound_enabled',
		'show_timestamp',
		'privacy_notice_enabled',
		'chat_position',
		'show_source_link',
		'display_mode',
		'telemetry_enabled',
		'follow_up_questions',
		'page_context_enabled',
		'proactive_trigger',
		'proactive_delay',
		'proactive_scroll_depth',
		'lead_capture_enabled',
		'lead_trigger_pre_chat',
		'lead_trigger_unanswered',
		'lead_trigger_contact_request',
		'lead_pre_chat_required',
		'skills_enabled',
	];

	/**
	 * Settings reported only as "yes"/"no".
	 *
	 * @var list<string>
	 */
	const FLAG_KEYS = [
		'api_key',
		'qdrant_api_key',
		'webhook_url',
		'system_prompt',
		'welcome_message',
		'default_message',
		'display_rules',
		'chat_name',
		'proactive_message',
		'lead_form_heading',
		'lead_offer_text',
		'lead_thanks_text',
		'lead_already_text',
		'lead_form_fields',
		'predefined_questions',
		'chat_icon',
		'colors',
		'skills_allowed',
	];

	/**
	 * Pro-style defaults, so "customized" is judged as it is with Pro active.
	 *
	 * @var array<string, mixed>
	 */
	const PRO_DEFAULTS = [
		'chat_name'            => '',
		'system_prompt'        => '',
		'proactive_message'    => '',
		'colors'               => [
			'chat_background' => '#ffffff',
			'user_background' => '#1155cc',
		],
		'chat_icon'            => [
			'type'  => '',
			'value' => '',
		],
		'lead_form_heading'    => '',
		'lead_offer_text'      => '',
		'lead_thanks_text'     => '',
		'lead_already_text'    => '',
		'lead_form_fields'     => [
			[
				'id'    => 'email',
				'label' => 'Email',
				'type'  => 'email',
			],
		],
		'predefined_questions' => [],
		'webhook_url'          => '',
		'webhook_events'       => [ 'message.user' ],
		'skills_allowed'       => [ 'core/get-site-info' ],
	];

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		delete_option( 'hyve_settings' );
		remove_all_filters( 'hyve_default_settings' );
		parent::tearDown();
	}

	/**
	 * Register Pro-style defaults.
	 */
	private function add_pro_defaults() {
		add_filter(
			'hyve_default_settings',
			function ( $settings ) {
				return array_merge( $settings, self::PRO_DEFAULTS );
			}
		);
	}

	/**
	 * Build the payload the SDK logger posts.
	 *
	 * @return array<string, mixed>
	 */
	private function payload() {
		return ( new Main() )->plugin_usage( [] );
	}

	/**
	 * Extension keys, free text and URLs never leave the site; customized ones read "yes".
	 */
	public function test_only_allowlisted_settings_are_reported() {
		$this->add_pro_defaults();

		Main::save_settings(
			[
				'api_key'                 => 'sk-SECRET-OPENAI',
				'qdrant_api_key'          => 'SECRET-QDRANT-KEY',
				'qdrant_endpoint'         => 'https://SECRET-QDRANT.example',
				'assistant_id'            => 'SECRET-ASSISTANT',
				'chat_model'              => 'gpt-5.4-mini',
				'welcome_message'         => 'SECRET-WELCOME',
				'default_message'         => 'SECRET-DEFAULT',
				'display_mode'            => 'include',
				'display_rules'           => [ [ 'path' => '/SECRET-PATH/' ] ],
				'webhook_url'             => 'https://hooks.invalid/catch/SECRET-TOKEN-123',
				'webhook_events'          => [ 'SECRET-EVENT' ],
				'system_prompt'           => 'SECRET-PROMPT',
				'chat_name'               => 'SECRET-NAME',
				'proactive_message'       => 'SECRET-PROACTIVE',
				'lead_capture_enabled'    => true,
				'lead_form_heading'       => 'SECRET-HEADING',
				'lead_offer_text'         => 'SECRET-OFFER',
				'lead_thanks_text'        => 'SECRET-THANKS',
				'lead_already_text'       => 'SECRET-ALREADY',
				'lead_form_fields'        => [ [ 'label' => 'SECRET-LABEL' ] ],
				'predefined_questions'    => [ 'SECRET-QUESTION' ],
				'chat_icon'               => [
					'type'  => 'custom',
					'value' => 'https://SECRET-ICON.example/icon.png',
				],
				'colors'                  => [ 'chat_background' => '#5EC4E7' ],
				'skills_allowed'          => [ 'SECRET-SKILL' ],
				'some_extension_settings' => 'SECRET-EXTENSION',
			]
		);

		$payload  = $this->payload();
		$settings = $payload['settings'];
		$json     = (string) wp_json_encode( $payload );

		$this->assertSame( [], array_diff( array_keys( $settings ), self::VALUE_KEYS, self::FLAG_KEYS ) );
		$this->assertStringNotContainsString( 'SECRET', $json );
		$this->assertStringNotContainsString( '5EC4E7', $json );
		$this->assertArrayNotHasKey( 'webhook_events', $settings );

		foreach ( self::FLAG_KEYS as $key ) {
			$this->assertSame( 'yes', $settings[ $key ], $key );
		}
	}

	/**
	 * Empty settings and settings left at their default read "no".
	 */
	public function test_default_or_empty_settings_read_no() {
		$this->add_pro_defaults();

		Main::save_settings(
			array_merge(
				self::PRO_DEFAULTS,
				[
					// What the dashboard saves when the welcome text is left alone.
					'welcome_message' => 'Hello! How can I help you today?',
					'default_message' => '',
					'display_rules'   => [],
				]
			)
		);

		$settings = $this->payload()['settings'];

		foreach ( self::FLAG_KEYS as $key ) {
			$this->assertSame( 'no', $settings[ $key ], $key );
		}
	}

	/**
	 * Allowlisted settings keep their values and types.
	 */
	public function test_allowlisted_settings_keep_their_values() {
		Main::save_settings(
			[
				'ai_mode'              => 'self_hosted',
				'chat_model'           => 'gpt-5.4-mini',
				'display_mode'         => 'manual',
				'sound_enabled'        => false,
				'lead_capture_enabled' => true,
				'proactive_delay'      => 15,
			]
		);

		$payload  = $this->payload();
		$settings = $payload['settings'];

		$this->assertSame( 'self_hosted', $settings['ai_mode'] );
		$this->assertSame( 'gpt-5.4-mini', $settings['chat_model'] );
		$this->assertSame( 'manual', $settings['display_mode'] );
		$this->assertFalse( $settings['sound_enabled'] );
		$this->assertTrue( $settings['lead_capture_enabled'] );
		$this->assertSame( 15, $settings['proactive_delay'] );
		$this->assertArrayHasKey( 'stats', $payload );
	}

	/**
	 * Without Pro, the payload is exactly Lite's reportable keys.
	 */
	public function test_lite_only_payload_keys() {
		Main::save_settings( [ 'chat_model' => 'gpt-5.4-mini' ] );

		$this->assertEqualsCanonicalizing(
			[
				'ai_mode',
				'chat_model',
				'similarity_score_threshold',
				'post_row_addon_enabled',
				'sound_enabled',
				'show_timestamp',
				'privacy_notice_enabled',
				'chat_position',
				'show_source_link',
				'display_mode',
				'telemetry_enabled',
				'api_key',
				'qdrant_api_key',
				'welcome_message',
				'default_message',
				'display_rules',
			],
			array_keys( $this->payload()['settings'] )
		);
	}
}

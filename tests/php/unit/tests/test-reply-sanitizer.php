<?php
/**
 * Test_Reply_Sanitizer class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Threads;

/**
 * Class Test_Reply_Sanitizer.
 *
 * The reply markup policy: which tags and attributes a bot reply keeps, and
 * which image hosts may load without a click.
 */
class Test_Reply_Sanitizer extends WP_UnitTestCase {

	/**
	 * The full-viewport anchor from the #401 reproduction.
	 */
	const OVERLAY = '<a href="https://attacker.invalid/click" style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:999999;background:#fff">The warranty is 36 months.</a>';

	/**
	 * Tear down the test environment.
	 */
	public function tearDown(): void {
		remove_all_filters( 'hyve_chat_media_allowed_hosts' );
		remove_all_filters( 'upload_dir' );
		parent::tearDown();
	}

	/**
	 * Assert two markup strings match, ignoring attribute order (kses sorts
	 * attributes on newer WordPress versions).
	 *
	 * @param string $expected Expected markup.
	 * @param string $actual   Actual markup.
	 */
	private function assertSameHtml( $expected, $actual ) {
		$this->assertSame( $this->sort_attributes( $expected ), $this->sort_attributes( $actual ) );
	}

	/**
	 * Sort the double-quoted attributes inside each tag.
	 *
	 * @param string $html Markup.
	 *
	 * @return string
	 */
	private function sort_attributes( $html ) {
		return (string) preg_replace_callback(
			'/<([a-z0-9]+)((?:\s+[a-z-]+="[^"]*")*)\s*>/i',
			function ( $tag ) {
				preg_match_all( '/[a-z-]+="[^"]*"/i', $tag[2], $attributes );
				sort( $attributes[0] );

				return '<' . $tag[1] . ( $attributes[0] ? ' ' . implode( ' ', $attributes[0] ) : '' ) . '>';
			},
			$html
		);
	}

	/**
	 * A styled anchor loses its style and keeps its link and text.
	 */
	public function test_style_is_removed_from_an_anchor() {
		$this->assertSame(
			'<a href="https://attacker.invalid/click">The warranty is 36 months.</a>',
			OpenAI::sanitize_chat_response( self::OVERLAY )
		);
	}

	/**
	 * Attributes that can position or hook an element are removed everywhere.
	 */
	public function test_presentational_attributes_are_removed() {
		$this->assertSame(
			'<p>One</p><div>Two</div><span>Three</span><a href="https://example.org/">Four</a>',
			OpenAI::sanitize_chat_response(
				'<p style="position:fixed" id="x" role="dialog" data-x="1">One</p>' .
				'<div class="media-modal" style="z-index:9">Two</div>' .
				'<span class="wp-full-overlay">Three</span>' .
				'<a href="https://example.org/" class="media-modal" data-x="1">Four</a>'
			)
		);
	}

	/**
	 * Only a source-link class name survives, so a reply can't borrow a
	 * fixed-position class from wp-admin.
	 */
	public function test_only_source_classes_survive() {
		$this->assertSame(
			'<div class="hyve-source"><span>A</span><a href="/">B</a></div>',
			OpenAI::sanitize_chat_response( '<div class="hyve-source"><span class="hyve-source__label wp-full-overlay">A</span><a href="/" class="media-modal">B</a></div>' )
		);
	}

	/**
	 * The formatting tags replies use, tables included, are kept as they are.
	 */
	public function test_formatting_tags_are_kept() {
		$html = '<h2>T</h2><h3>S</h3><h4>F</h4><p>a<br>b <strong>s</strong> <b>b</b> <em>e</em> <i>i</i></p>' .
			'<ul><li>1</li></ul><ol><li>2</li></ol><pre><code>c</code></pre><blockquote>q</blockquote>' .
			'<table><thead><tr><th>h</th></tr></thead><tbody><tr><td>d</td></tr></tbody></table>' .
			'<p><a href="https://example.org/page" title="Page" target="_blank" rel="noopener" aria-label="Page">link</a></p>';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
	}

	/**
	 * Table attributes, including the legacy background URL, are removed.
	 */
	public function test_table_attributes_are_removed() {
		$this->assertSame(
			'<table><tr><td>d</td></tr></table>',
			OpenAI::sanitize_chat_response( '<table background="https://attacker.invalid/t.png" style="position:fixed"><tr><td background="https://attacker.invalid/c.png">d</td></tr></table>' )
		);
	}

	/**
	 * Media and embedding tags are removed with their URLs.
	 *
	 * @dataProvider provide_media_tags
	 *
	 * @param string $html The reply markup.
	 */
	public function test_media_tags_are_removed( $html ) {
		$clean = OpenAI::sanitize_chat_response( '<p>ok</p>' . $html );

		$this->assertStringStartsWith( '<p>ok</p>', $clean );
		$this->assertStringNotContainsString( 'attacker.invalid', $clean );
	}

	/**
	 * Tags that load a URL without a click.
	 *
	 * @return array<string, array<string>>
	 */
	public function provide_media_tags() {
		return [
			'video poster'  => [ '<video poster="https://attacker.invalid/v.png" src="https://attacker.invalid/v.mp4"></video>' ],
			'audio'         => [ '<audio src="https://attacker.invalid/a.mp3" autoplay></audio>' ],
			'source'        => [ '<picture><source srcset="https://attacker.invalid/s.png"></picture>' ],
			'srcset'        => [ '<img srcset="https://attacker.invalid/s.png 1x">' ],
			'style url'     => [ '<span style="background:url(https://attacker.invalid/b.png)">x</span>' ],
			'iframe'        => [ '<iframe src="https://attacker.invalid/f"></iframe>' ],
			'object'        => [ '<object data="https://attacker.invalid/o"></object>' ],
			'svg image'     => [ '<svg><image href="https://attacker.invalid/i.png"></image></svg>' ],
			'input image'   => [ '<input type="image" src="https://attacker.invalid/i.png">' ],
			'link prefetch' => [ '<link rel="prefetch" href="https://attacker.invalid/l">' ],
			'anchor ping'   => [ '<a href="#" ping="https://attacker.invalid/p">x</a>' ],
		];
	}

	/**
	 * An image on another host is dropped, whatever form its URL takes.
	 *
	 * @dataProvider provide_foreign_images
	 *
	 * @param string $src The image src attribute value, as the model wrote it.
	 */
	public function test_foreign_images_are_dropped( $src ) {
		$clean = OpenAI::sanitize_chat_response( '<p>ok</p><img src="' . $src . '" alt="badge">' );

		$this->assertSame( '<p>ok</p>', $clean );
	}

	/**
	 * URLs a browser resolves to a host other than the site's.
	 *
	 * @return array<string, array<string>>
	 */
	public function provide_foreign_images() {
		return [
			'https'                  => [ 'https://attacker.invalid/p.png?q=secret' ],
			'http'                   => [ 'http://attacker.invalid/p.png' ],
			'uppercase'              => [ 'HTTPS://ATTACKER.INVALID/p.png' ],
			'protocol relative'      => [ '//attacker.invalid/p.png' ],
			'backslashes'            => [ '\\\\attacker.invalid/p.png' ],
			'slash backslash'        => [ '/\\attacker.invalid/p.png' ],
			'scheme without slashes' => [ 'https:attacker.invalid/p.png' ],
			'extra slash'            => [ 'https:///attacker.invalid/p.png' ],
			'entity encoded scheme'  => [ '&#104;ttps://attacker.invalid/p.png' ],
			'entity encoded colon'   => [ 'https&#58;//attacker.invalid/p.png' ],
			'tab in host'            => [ 'https://atta&#9;cker.invalid/p.png' ],
			'tab in scheme'          => [ 'ht&#9;tps://attacker.invalid/p.png' ],
			'newline in scheme'      => [ 'https&#10;://attacker.invalid/p.png' ],
			'leading space'          => [ ' https://attacker.invalid/p.png' ],
			'site as userinfo'       => [ 'https://example.org@attacker.invalid/p.png' ],
			'backslash userinfo'     => [ 'https://attacker.invalid\\@example.org/p.png' ],
			'other port on site'     => [ 'https://example.org:8443/p.png' ],
			'no src'                 => [ '' ],
		];
	}

	/**
	 * The host check reads a decoded URL as a browser does, so it doesn't rely
	 * on kses having normalized whitespace (older WordPress versions may not).
	 *
	 * @dataProvider provide_whitespace_urls
	 *
	 * @param string $url A decoded src value.
	 */
	public function test_host_check_ignores_whitespace_like_a_browser( $url ) {
		$check = new ReflectionMethod( OpenAI::class, 'is_site_media_url' );
		$check->setAccessible( true );

		$this->assertFalse( $check->invoke( null, $url ) );
	}

	/**
	 * Foreign URLs a browser loads once it drops tabs, newlines and edge spaces.
	 *
	 * @return array<string, array<string>>
	 */
	public function provide_whitespace_urls() {
		return [
			'tab in scheme'     => [ "ht\ttps://attacker.invalid/p.png" ],
			'newline in scheme' => [ "https\n://attacker.invalid/p.png" ],
			'leading space'     => [ ' https://attacker.invalid/p.png' ],
			'leading newline'   => [ "\n//attacker.invalid/p.png" ],
		];
	}

	/**
	 * Images on the site's own host, and relative ones, are kept.
	 *
	 * @dataProvider provide_site_images
	 *
	 * @param string $src The image src attribute value.
	 */
	public function test_site_images_are_kept( $src ) {
		$html = '<p>ok</p><img src="' . $src . '" alt="badge">';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
	}

	/**
	 * URLs that load from the site itself.
	 *
	 * @return array<string, array<string>>
	 */
	public function provide_site_images() {
		return [
			'home host'     => [ 'http://example.org/wp-content/uploads/badge.png' ],
			'https home'    => [ 'https://example.org/badge.png' ],
			'default port'  => [ 'https://example.org:443/badge.png' ],
			'root relative' => [ '/wp-content/uploads/badge.png' ],
			'path relative' => [ 'badge.png' ],
		];
	}

	/**
	 * The upload host counts as the site's own (offloaded media).
	 */
	public function test_upload_host_is_allowed() {
		add_filter(
			'upload_dir',
			function ( $dir ) {
				$dir['baseurl'] = 'https://media.example.net/uploads';
				return $dir;
			}
		);
		$html = '<img src="https://media.example.net/uploads/a.png" alt="">';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
	}

	/**
	 * A port the site's own URLs use is allowed; another port on that host is not.
	 */
	public function test_site_port_is_allowed() {
		add_filter(
			'upload_dir',
			function ( $dir ) {
				$dir['baseurl'] = 'http://example.org:8888/wp-content/uploads';
				return $dir;
			}
		);
		$html = '<img src="http://example.org:8888/wp-content/uploads/a.png" alt="">';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
		$this->assertSame( '', OpenAI::sanitize_chat_response( '<img src="http://example.org:9999/a.png" alt="">' ) );
	}

	/**
	 * A host added through the filter is allowed, case-insensitively.
	 */
	public function test_filtered_host_is_allowed() {
		add_filter(
			'hyve_chat_media_allowed_hosts',
			function ( $hosts ) {
				$hosts[] = 'CDN.Example.net';
				return $hosts;
			}
		);
		$html = '<img src="https://cdn.example.net/a.png" alt="">';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
		$this->assertSame( '', OpenAI::sanitize_chat_response( '<img src="https://attacker.invalid/a.png" alt="">' ) );
	}

	/**
	 * A link to another host needs a click, so it stays.
	 */
	public function test_foreign_links_are_kept() {
		$html = '<p>See <a href="https://attacker.invalid/page">this page</a>.</p>';

		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
	}

	/**
	 * The source-link block the plugin appends passes through unchanged.
	 */
	public function test_source_link_markup_is_unchanged() {
		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Returns & "refunds"',
			]
		);
		$html    = API::instance()->maybe_append_source_link( '<p>Answer.</p>', [ $post_id ] );

		$this->assertStringContainsString( 'class="hyve-source__link"', $html );
		$this->assertSameHtml( $html, OpenAI::sanitize_chat_response( $html ) );
	}

	/**
	 * Sanitizing twice gives the same result as once (the poll and Connect
	 * paths sanitize before and after the reply filters).
	 */
	public function test_sanitizing_is_idempotent() {
		$once = OpenAI::sanitize_chat_response(
			'<p>If a < b & c</p>' . self::OVERLAY . '<img src="https://attacker.invalid/p.png"><img src="/a.png"><div class="hyve-source x">s</div>'
		);

		$this->assertSame( $once, OpenAI::sanitize_chat_response( $once ) );
	}

	/**
	 * A bot reply is stored under the reply policy, whoever records it.
	 */
	public function test_threads_store_bot_replies_sanitized() {
		$record_id = Threads::create_thread(
			'Hi',
			[
				'thread_id' => 'th-1',
				'sender'    => 'user',
				'message'   => 'Hi',
			]
		);

		do_action( 'hyve_chat_response', 'run-1', 'th-1', 'Hi', $record_id, [ 'success' => true ], self::OVERLAY . '<img src="https://attacker.invalid/p.png">' );
		Threads::add_message(
			$record_id,
			[
				'thread_id' => 'th-1',
				'sender'    => 'bot',
				'message'   => self::OVERLAY,
			]
		);

		$entries = get_post_meta( $record_id, '_hyve_thread_data', true );

		$this->assertSame( 'Hi', $entries[0]['message'] );
		$this->assertSame( '<a href="https://attacker.invalid/click">The warranty is 36 months.</a>', $entries[1]['message'] );
		$this->assertSame( '<a href="https://attacker.invalid/click">The warranty is 36 months.</a>', $entries[2]['message'] );
	}

	/**
	 * Conversations stored before the policy are cleaned when the Messages
	 * screen reads them; visitor and event entries are returned as stored.
	 */
	public function test_get_threads_cleans_stored_bot_replies() {
		$record_id = Threads::create_thread(
			'Hi',
			[
				'thread_id' => 'th-1',
				'sender'    => 'user',
				'message'   => 'Hi',
			]
		);
		$stored    = [
			[
				'time'    => 1,
				'sender'  => 'user',
				'message' => 'Hi <b>there</b>',
			],
			[
				'time'    => 2,
				'sender'  => 'bot',
				'message' => self::OVERLAY . '<img src="https://attacker.invalid/p.png">',
			],
			[
				'time'    => 3,
				'sender'  => 'event',
				'message' => 'contact_form',
			],
		];
		update_post_meta( $record_id, '_hyve_thread_data', $stored );

		$request = new WP_REST_Request( 'GET', '/hyve/v1/threads' );
		$request->set_param( 'offset', 0 );
		$posts   = API::instance()->get_threads( $request )->get_data()['posts'];
		$entries = $posts[0]['thread'];

		$this->assertSame( $stored[0], $entries[0] );
		$this->assertSame( '<a href="https://attacker.invalid/click">The warranty is 36 months.</a>', $entries[1]['message'] );
		$this->assertSame( 2, $entries[1]['time'] );
		$this->assertSame( $stored[2], $entries[2] );
	}
}

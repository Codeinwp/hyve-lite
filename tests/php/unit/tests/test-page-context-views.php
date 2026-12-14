<?php
/**
 * Test_Page_Context_Views class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\API;
use ThemeIsle\HyveLite\DB_Table;
use ThemeIsle\HyveLite\Hyve_Connect;
use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Page_Context;

/**
 * Page context resolves only the public views WordPress serves: the URL
 * reaches a server-side fetch, so any other same-origin path must stop here.
 */
class Test_Page_Context_Views extends WP_UnitTestCase {
	/**
	 * URLs handed to the content filter, with the post it was given.
	 *
	 * @var array<int, array{post: \WP_Post|null, url: string}>
	 */
	private $extracted = [];

	/**
	 * Rewrite rules registered before this test.
	 *
	 * @var array<string, string>
	 */
	private $rules_top = [];

	/**
	 * Rewrite endpoints registered before this test.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private $endpoints = [];

	/**
	 * Enable the feature, register a public archive of each kind and record
	 * every extraction.
	 */
	public function set_up() {
		parent::set_up();

		new DB_Table();

		global $wp_rewrite;
		$this->rules_top = $wp_rewrite->extra_rules_top;
		$this->endpoints = $wp_rewrite->endpoints;

		$this->use_permalinks( '/%postname%/' );

		$news = self::factory()->category->create(
			[
				'name' => 'News',
				'slug' => 'news',
			]
		);
		self::factory()->category->create(
			[
				'name'   => 'Local',
				'slug'   => 'local',
				'parent' => $news,
			]
		);
		self::factory()->tag->create( [ 'slug' => 'sale' ] );

		$rock = wp_insert_term( 'Rock', 'hyve_test_genre', [ 'slug' => 'rock' ] );
		wp_insert_term(
			'Indie',
			'hyve_test_genre',
			[
				'slug'   => 'indie',
				'parent' => $rock['term_id'],
			]
		);
		wp_insert_term( 'Secret', 'hyve_test_internal', [ 'slug' => 'secret' ] );
		wp_insert_term( 'Cars', 'hyve_test_topic', [ 'slug' => 'cars' ] );

		$author = self::factory()->user->create(
			[
				'role'          => 'author',
				'user_nicename' => 'jane',
			]
		);
		self::factory()->post->create(
			[
				'post_author' => $author,
				'post_status' => 'publish',
				'post_date'   => '2024-05-06 10:00:00',
			]
		);

		add_filter( 'hyve_page_context_enabled', '__return_true' );
		add_filter(
			'hyve_page_context_content',
			function ( $content, $post, $url ) {
				$this->extracted[] = [
					'post' => $post,
					'url'  => $url,
				];

				return 'Rendered page text.';
			},
			10,
			3
		);
	}

	/**
	 * Switch the permalink structure and rebuild the rules. Types and
	 * taxonomies only add their rewrite rules when registered under a
	 * structure, as on a real request.
	 *
	 * @param string $structure Permalink structure.
	 *
	 * @return void
	 */
	private function use_permalinks( string $structure ): void {
		global $wp_rewrite;

		$this->set_permalink_structure( $structure );

		// Generating rules keeps each taxonomy's rules in extra_rules_top, so
		// the previous structure's would stay; a real request starts afresh.
		$wp_rewrite->extra_rules_top = $this->rules_top;

		register_post_type(
			'hyve_test_product',
			[
				'public'      => true,
				'has_archive' => 'products',
				'rewrite'     => [ 'slug' => 'product' ],
			]
		);
		register_post_type(
			'hyve_test_memo',
			[
				'public'      => true,
				'has_archive' => false,
				'rewrite'     => [ 'slug' => 'memo' ],
			]
		);
		register_taxonomy(
			'hyve_test_genre',
			'post',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [
					'slug'         => 'genre',
					'hierarchical' => true,
				],
			]
		);
		register_post_type( 'hyve_test_private', [ 'public' => false ] );
		register_taxonomy(
			'hyve_test_topic',
			'post',
			[
				'public'    => true,
				'query_var' => false,
				'rewrite'   => [ 'slug' => 'topic' ],
			]
		);
		// Archive rules a plugin could add for types that have no public archive.
		add_rewrite_rule( 'memos/?$', 'index.php?post_type=hyve_test_memo', 'top' );
		add_rewrite_rule( 'privates/?$', 'index.php?post_type=hyve_test_private', 'top' );
		// Endpoint-style rules whose vars carry no value, or an array.
		add_rewrite_rule( 'hyve-file/?$', 'index.php?hyve_test_file=', 'top' );
		add_rewrite_rule( 'hyve-list/?$', 'index.php?hyve_test_list[]=1', 'top' );
		register_taxonomy(
			'hyve_test_internal',
			'post',
			[
				'public'    => false,
				'query_var' => 'internal',
				'rewrite'   => [ 'slug' => 'internal' ],
			]
		);

		create_initial_taxonomies();
		$wp_rewrite->flush_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rules_flush_rules -- Tests rebuild the rules for each structure.
	}

	/**
	 * Restore the permalink setup and drop the test types.
	 */
	public function tear_down() {
		remove_all_filters( 'hyve_page_context_enabled' );
		remove_all_filters( 'hyve_page_context_content' );
		remove_all_filters( 'hyve_page_context_is_public_view' );
		remove_all_filters( 'pre_http_request' );
		DB_Table::instance()->delete_by_post_id( 4321 );
		unregister_post_type( 'hyve_test_product' );
		unregister_post_type( 'hyve_test_memo' );
		unregister_taxonomy( 'hyve_test_genre' );
		unregister_taxonomy( 'hyve_test_internal' );
		unregister_taxonomy( 'hyve_test_topic' );
		unregister_post_type( 'hyve_test_private' );
		delete_option( 'category_base' );
		$this->set_permalink_structure( '' );
		$GLOBALS['wp_rewrite']->extra_rules_top = $this->rules_top;
		$GLOBALS['wp_rewrite']->endpoints       = $this->endpoints;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Resolve a page URL the way a chat request does.
	 *
	 * @param string $url The page_url param.
	 *
	 * @return array{id:int,title:string,url:string,indexed:bool}|null
	 */
	private function resolve( string $url ) {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'page_url', $url );

		return Page_Context::instance()->for_request( $request );
	}

	/**
	 * The site origin followed by a path exactly as given (home_url() would
	 * collapse leading slashes).
	 *
	 * @param string $path Site-relative path.
	 *
	 * @return string
	 */
	private function url( string $path ): string {
		return untrailingslashit( home_url( '/' ) ) . $path;
	}

	/**
	 * Same-origin paths that are not a public WordPress view.
	 *
	 * @return array<string, array{string}>
	 */
	public static function refused_paths(): array {
		return [
			'apache status'                 => [ '/server-status' ],
			'apache status, slash'          => [ '/server-status/' ],
			'apache status, suffix'         => [ '/server-status/D1' ],
			'rest root'                     => [ '/wp-json/' ],
			'rest route'                    => [ '/wp-json/wp/v2/users' ],
			'admin'                         => [ '/wp-admin/' ],
			'cron'                          => [ '/wp-cron.php' ],
			'xml-rpc'                       => [ '/xmlrpc.php' ],
			'readme'                        => [ '/readme.html' ],
			'missing slug'                  => [ '/missing-slug/' ],
			'feed'                          => [ '/feed/' ],
			'comments feed'                 => [ '/comments/feed/' ],
			'category feed'                 => [ '/category/news/feed/' ],
			'search feed'                   => [ '/search/widgets/feed/rss2/' ],
			'sitemap'                       => [ '/wp-sitemap.xml' ],
			'robots'                        => [ '/robots.txt' ],
			'favicon'                       => [ '/favicon.ico' ],
			'missing category'              => [ '/category/missing/' ],
			'missing tag'                   => [ '/tag/missing/' ],
			'missing author'                => [ '/author/nobody/' ],
			'missing custom term'           => [ '/genre/missing/' ],
			'non-public taxonomy'           => [ '/internal/secret/' ],
			'type without archive'          => [ '/memo/' ],
			'archive rule, no archive'      => [ '/memos/' ],
			'archive rule, non-public type' => [ '/privates/' ],
			'rule with an empty var'        => [ '/hyve-file/' ],
			'rule with an array var'        => [ '/hyve-list/' ],
			'month 13'                      => [ '/2024/13/' ],
			'day past the month end'        => [ '/2024/04/31/' ],
			'leap day in a common year'     => [ '/2023/02/29/' ],
			'dot segment'                   => [ '/a/../server-status' ],
			'leading dot segment'           => [ '/./server-status' ],
			'dot segment past an archive'   => [ '/category/news/../../server-status' ],
			'encoded dot segment'           => [ '/a/%2e%2e/server-status' ],
			'mixed-case encoded dots'       => [ '/a/%2E%2e/server-status' ],
			'half-encoded dot segment'      => [ '/a/.%2e/server-status' ],
			'encoded single dot'            => [ '/%2e/server-status' ],
			'double slash'                  => [ '//server-status' ],
			'double slash inside a view'    => [ '/category//news/' ],
			'encoded slash'                 => [ '/category%2fnews/' ],
			'upper-case encoded slash'      => [ '/category%2Fnews/' ],
			'encoded backslash'             => [ '/a%5cb/' ],
			'backslash'                     => [ '/a\\b/' ],
			'encoded control byte'          => [ '/a%0ab/' ],
			'encoded nul'                   => [ '/a%00b/' ],
		];
	}

	/**
	 * A path WordPress does not serve as a public view never reaches the
	 * content filter, so nothing is fetched and no page block is built.
	 *
	 * @dataProvider refused_paths
	 *
	 * @param string $path Site-relative path.
	 */
	public function test_non_view_paths_are_refused( string $path ): void {
		$this->assertNull( $this->resolve( $this->url( $path ) ) );
		$this->assertFalse( Page_Context::is_public_view( $this->url( $path ) ) );
		$this->assertSame( [], $this->extracted );
	}

	/**
	 * Public front-end views WordPress serves.
	 *
	 * @return array<string, array{string}>
	 */
	public static function public_views(): array {
		return [
			'home'                  => [ '/' ],
			'home through index'    => [ '/index.php' ],
			'home, page 2'          => [ '/page/2/' ],
			'category'              => [ '/category/news/' ],
			'category, no slash'    => [ '/category/news' ],
			'child category'        => [ '/category/news/local/' ],
			'category, page 2'      => [ '/category/news/page/2/' ],
			'tag'                   => [ '/tag/sale/' ],
			'custom taxonomy'       => [ '/genre/rock/' ],
			'taxonomy without var'  => [ '/topic/cars/' ],
			'pathinfo'              => [ '/index.php/category/news/' ],
			'child custom term'     => [ '/genre/rock/indie/' ],
			'author'                => [ '/author/jane/' ],
			'year'                  => [ '/2024/' ],
			'month'                 => [ '/2024/05/' ],
			'day'                   => [ '/2024/05/06/' ],
			'post type archive'     => [ '/products/' ],
			'post type archive, p2' => [ '/products/page/2/' ],
			'search'                => [ '/search/widgets/' ],
			'search, page 2'        => [ '/search/widgets/page/2/' ],
			'leap day'              => [ '/2024/02/29/' ],
		];
	}

	/**
	 * Home, archives and search still get page context, extracted by URL
	 * with no post.
	 *
	 * @dataProvider public_views
	 *
	 * @param string $path Site-relative path.
	 */
	public function test_public_views_resolve_by_url( string $path ): void {
		$url  = home_url( $path );
		$page = $this->resolve( $url . '?utm_source=x#top' );

		$this->assertIsArray( $page );
		$this->assertSame( 0, $page['id'] );
		$this->assertSame( $url, $page['url'] );
		$this->assertTrue( Page_Context::is_public_view( $url ) );

		$this->assertStringContainsString( 'Rendered page text.', Page_Context::instance()->context_block( $page ) );
		$this->assertSame(
			[
				[
					'post' => null,
					'url'  => $url,
				],
			],
			$this->extracted
		);
	}

	/**
	 * The bare origin is the home page, as before.
	 */
	public function test_bare_origin_resolves_to_the_home_page(): void {
		$this->assertSame( home_url( '/' ), $this->resolve( untrailingslashit( home_url() ) )['url'] );
	}

	/**
	 * A taxonomy or post type that is not publicly queryable has no public
	 * archive, even when a rule for it matches (admin requests keep a
	 * non-public taxonomy's query var).
	 */
	public function test_archives_of_non_queryable_types_are_refused(): void {
		$this->assertIsArray( $this->resolve( home_url( '/genre/rock/' ) ) );
		$this->assertIsArray( $this->resolve( home_url( '/products/' ) ) );

		get_taxonomy( 'hyve_test_genre' )->publicly_queryable           = false;
		get_post_type_object( 'hyve_test_product' )->publicly_queryable = false;

		$this->assertNull( $this->resolve( home_url( '/genre/rock/' ) ) );
		$this->assertNull( $this->resolve( home_url( '/products/' ) ) );
	}

	/**
	 * A public post still resolves as a post, while a post that is not public
	 * does not resolve at all.
	 */
	public function test_posts_keep_their_own_rules(): void {
		$public = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$draft  = self::factory()->post->create( [ 'post_status' => 'draft' ] );

		$page = $this->resolve( get_permalink( $public ) );

		$this->assertSame( $public, $page['id'] );
		$this->assertTrue( Page_Context::is_public_view( (string) get_permalink( $public ) ) );
		$this->assertTrue( Page_Context::is_public_view( home_url( '/?p=' . $public ) ) );

		$this->assertNull( $this->resolve( home_url( '/?p=' . $draft ) ) );
		$this->assertFalse( Page_Context::is_public_view( home_url( '/?p=' . $draft ) ) );
	}

	/**
	 * The helper Pro calls on each redirect hop answers whether or not the
	 * feature is on, and refuses other origins.
	 */
	public function test_is_public_view_does_not_depend_on_the_feature_toggle(): void {
		remove_all_filters( 'hyve_page_context_enabled' );

		$this->assertTrue( Page_Context::is_public_view( home_url( '/category/news/' ) ) );
		$this->assertFalse( Page_Context::is_public_view( home_url( '/server-status' ) ) );
		$this->assertFalse( Page_Context::is_public_view( 'https://evil.example/category/news/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'http://example.org:8443/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'not a url' ) );
	}

	/**
	 * With plain permalinks there are no rules: only the home page is a view
	 * by path, and archives (which live in the query string) read as home.
	 */
	public function test_plain_permalinks_allow_only_the_home_path(): void {
		$this->use_permalinks( '' );

		$this->assertSame( home_url( '/' ), $this->resolve( home_url( '/' ) )['url'] );
		$this->assertSame( home_url( '/index.php' ), $this->resolve( home_url( '/index.php' ) )['url'] );
		$this->assertSame( home_url( '/' ), $this->resolve( home_url( '/?cat=1' ) )['url'] );
		$this->assertNull( $this->resolve( home_url( '/server-status' ) ) );
		$this->assertNull( $this->resolve( home_url( '/index.php/server-status' ) ) );
		$this->assertNull( $this->resolve( home_url( '/category/news/' ) ) );
	}

	/**
	 * With PATHINFO permalinks (the installer's choice when rewrites are off)
	 * views live under index.php/; the same paths without it are not served
	 * by WordPress.
	 */
	public function test_index_permalinks_match_under_index_php(): void {
		$this->use_permalinks( '/index.php/%postname%/' );

		$this->assertIsArray( $this->resolve( home_url( '/index.php/category/news/' ) ) );
		$this->assertIsArray( $this->resolve( home_url( '/index.php/page/2/' ) ) );
		$this->assertIsArray( $this->resolve( home_url( '/index.php/' ) ) );
		$this->assertNull( $this->resolve( home_url( '/category/news/' ) ) );
		$this->assertNull( $this->resolve( home_url( '/server-status/D1' ) ) );
		$this->assertNull( $this->resolve( home_url( '/index.php/server-status' ) ) );
	}

	/**
	 * A site in a subdirectory only owns the paths under its home path.
	 */
	public function test_subdirectory_site_refuses_paths_outside_its_home(): void {
		update_option( 'home', 'http://example.org/blog' );
		$this->use_permalinks( '/%postname%/' );

		$this->assertSame( 'http://example.org/blog/', $this->resolve( 'http://example.org/blog/' )['url'] );
		$this->assertSame( 'http://example.org/blog', $this->resolve( 'http://example.org/blog' )['url'] );
		$this->assertIsArray( $this->resolve( 'http://example.org/blog/category/news/' ) );
		$this->assertNull( $this->resolve( 'http://example.org/' ) );
		$this->assertNull( $this->resolve( 'http://example.org/server-status' ) );
		$this->assertNull( $this->resolve( 'http://example.org/blogger/' ) );
		$this->assertNull( $this->resolve( 'http://example.org/blog/../server-status' ) );
	}

	/**
	 * A scheme's default port is the same as no port, on either side (HTTP
	 * clients drop it from redirect targets); any other port must match. The
	 * URL is rebuilt with the site's own spelling, which WordPress compares
	 * against home_url().
	 */
	public function test_default_port_counts_as_no_port(): void {
		$post  = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'port-post',
			]
		);
		$front = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);

		update_option( 'home', 'https://example.org:443' );

		foreach ( [ 'https://example.org', 'https://example.org:443' ] as $origin ) {
			$this->assertSame( $post, $this->resolve( $origin . '/port-post/' )['id'], $origin );
			$this->assertSame( 'https://example.org:443/category/news/', $this->resolve( $origin . '/category/news/' )['url'], $origin );
		}

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$this->assertSame( $front, $this->resolve( 'https://example.org/' )['id'] );
		$this->assertSame( $front, $this->resolve( 'https://example.org:443/' )['id'] );

		update_option( 'show_on_front', 'posts' );

		$this->assertTrue( Page_Context::is_public_view( 'https://example.org:443/category/news/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'https://example.org:8443/category/news/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'https://example.org:80/category/news/' ) );

		update_option( 'home', 'https://example.org' );

		$this->assertSame( 'https://example.org/category/news/', $this->resolve( 'https://example.org:443/category/news/' )['url'] );
		$this->assertSame( $post, $this->resolve( 'https://example.org:443/port-post/' )['id'] );
		$this->assertTrue( Page_Context::is_public_view( 'http://example.org:80/category/news/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'https://example.org:8443/category/news/' ) );

		update_option( 'home', 'http://example.org:8080' );

		$this->assertTrue( Page_Context::is_public_view( 'http://example.org:8080/category/news/' ) );
		$this->assertFalse( Page_Context::is_public_view( 'http://example.org/category/news/' ) );
	}

	/**
	 * Sites can allow their own virtual pages, or refuse a view, through the
	 * filter. It sees the path and the matched query vars.
	 */
	public function test_filter_decides_loop_views(): void {
		$seen = [];

		add_filter(
			'hyve_page_context_is_public_view',
			function ( $allowed, $path, $query_vars ) use ( &$seen ) {
				$seen[ $path ] = [ $allowed, $query_vars ];

				if ( '/virtual-tour/' === $path ) {
					return true;
				}

				return '/tag/sale/' === $path ? false : $allowed;
			},
			10,
			3
		);

		$this->assertSame( home_url( '/virtual-tour/' ), $this->resolve( home_url( '/virtual-tour/' ) )['url'] );
		$this->assertTrue( Page_Context::is_public_view( home_url( '/virtual-tour/' ) ) );
		$this->assertNull( $this->resolve( home_url( '/tag/sale/' ) ) );
		$this->assertFalse( Page_Context::is_public_view( home_url( '/tag/sale/' ) ) );
		$this->assertIsArray( $this->resolve( home_url( '/category/news/' ) ) );

		$this->assertSame(
			[
				false,
				[
					'pagename' => 'virtual-tour',
					'page'     => '',
				],
			],
			$seen['/virtual-tour/']
		);
		$this->assertSame( [ true, [ 'tag' => 'sale' ] ], $seen['/tag/sale/'] );
		$this->assertSame( [ true, [ 'category_name' => 'news' ] ], $seen['/category/news/'] );

		// Under PATHINFO permalinks no rule matches a path outside index.php/.
		$this->use_permalinks( '/index.php/%postname%/' );
		$this->resolve( home_url( '/server-status' ) );
		$this->assertSame( [ false, [] ], $seen['/server-status'] );
	}

	/**
	 * The filter only decides views: it cannot let an unsafe path, another
	 * origin or a non-public post through.
	 */
	public function test_filter_cannot_allow_unsafe_urls(): void {
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );

		add_filter( 'hyve_page_context_is_public_view', '__return_true' );

		$this->assertNull( $this->resolve( $this->url( '/a/../server-status' ) ) );
		$this->assertNull( $this->resolve( $this->url( '/a/%2e%2e/server-status' ) ) );
		$this->assertNull( $this->resolve( $this->url( '//server-status' ) ) );
		$this->assertNull( $this->resolve( $this->url( '/a%2fb/' ) ) );
		// PHP's URL parser would turn these bytes into "_".
		$this->assertNull( $this->resolve( $this->url( "/a\nb/" ) ) );
		$this->assertNull( $this->resolve( $this->url( "/a\x00b/" ) ) );
		$this->assertFalse( Page_Context::is_public_view( $this->url( "/a\tb/" ) ) );
		$this->assertNull( $this->resolve( 'https://evil.example/server-status' ) );
		$this->assertNull( $this->resolve( home_url( '/?p=' . $draft ) ) );
		$this->assertSame( [], $this->extracted );
	}

	/**
	 * A post URL with an endpoint after it (an embed, a feed, a page endpoint
	 * such as an account section) is not the post's public view, even though
	 * url_to_postid() resolves it to the post.
	 */
	public function test_post_endpoints_are_refused(): void {
		// WP_Rewrite::init() clears endpoints; plugins add theirs on `init`.
		add_rewrite_endpoint( 'orders', EP_ROOT | EP_PAGES );
		$GLOBALS['wp_rewrite']->flush_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rules_flush_rules -- Tests rebuild the rules.

		$post = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'hello-endpoints',
			]
		);
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'account',
			]
		);

		$this->assertSame( $post, $this->resolve( get_permalink( $post ) )['id'] );
		$this->assertTrue( Page_Context::is_public_view( (string) get_permalink( $post ) ) );
		$this->assertTrue( Page_Context::is_public_view( get_permalink( $post ) . 'comment-page-2/' ) );
		$this->assertTrue( Page_Context::is_public_view( (string) get_permalink( $page ) ) );

		$this->assertNull( $this->resolve( (string) get_post_embed_url( $post ) ) );
		$this->assertFalse( Page_Context::is_public_view( (string) get_post_embed_url( $post ) ) );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $post ) . 'feed/' ) );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $post ) . 'trackback/' ) );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $page ) . 'orders/' ) );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $page ) . 'orders/12/' ) );

		// A post id in the query string does not vouch for some other path.
		$this->assertFalse( Page_Context::is_public_view( $this->url( '/wp-json/?p=' . $post ) ) );
		$this->assertTrue( Page_Context::is_public_view( $this->url( '/?p=' . $post ) ) );

		foreach ( [ '/%postname%/', '/index.php/%postname%/', '' ] as $structure ) {
			$this->use_permalinks( $structure );

			$this->assertFalse( Page_Context::is_public_view( $this->url( '/server-status?p=' . $post ) ), $structure );
			$this->assertTrue( Page_Context::is_public_view( $this->url( '/?p=' . $post ) ), $structure );
			$this->assertTrue( Page_Context::is_public_view( $this->url( '/index.php?p=' . $post ) ), $structure );
		}

		// A query string on the post's own path still resolves; another post's id does not.
		$this->use_permalinks( '/%postname%/' );

		// url_to_postid() also reads a post id written into the path itself.
		foreach ( [ '/server-status&p=', '/server-status/&page_id=', '/server-status/&attachment_id=' ] as $path ) {
			foreach ( [ '', '?x=1' ] as $query ) {
				$url = $this->url( $path . $post . $query );

				$this->assertNull( $this->resolve( $url ), $url );
				$this->assertFalse( Page_Context::is_public_view( $url ), $url );
			}
		}

		$other = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->assertSame( $post, $this->resolve( get_permalink( $post ) . '?replytocom=1' )['id'] );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $post ) . '?p=' . $other ) );
	}

	/**
	 * Only query vars a post's own view can carry pass: an endpoint added
	 * through add_rewrite_rule() with its own var does not, while a
	 * language var registered as a taxonomy's (as Polylang does) does.
	 */
	public function test_post_rules_allow_only_post_view_vars(): void {
		register_taxonomy(
			'hyve_test_language',
			'post',
			[
				'public'             => false,
				'publicly_queryable' => true,
				'query_var'          => 'lang',
				'rewrite'            => false,
			]
		);
		wp_insert_term( 'Français', 'hyve_test_language', [ 'slug' => 'fr' ] );
		$GLOBALS['wp']->add_query_var( 'hyve_review' );
		add_rewrite_rule( '^(fr)/?$', 'index.php?lang=$matches[1]', 'top' );
		add_rewrite_rule( '^(fr)/([^/]+)/?$', 'index.php?lang=$matches[1]&name=$matches[2]', 'top' );
		add_rewrite_rule( '^(account)/review-order/?$', 'index.php?pagename=$matches[1]&hyve_review=1', 'top' );
		$GLOBALS['wp_rewrite']->flush_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rules_flush_rules -- Tests rebuild the rules.

		$post = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'bonjour',
			]
		);
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'account',
			]
		);

		$this->assertSame( $post, $this->resolve( home_url( '/fr/bonjour/' ) )['id'] );
		$this->assertTrue( Page_Context::is_public_view( home_url( '/fr/' ) ) );
		$this->assertTrue( Page_Context::is_public_view( (string) get_permalink( $page ) ) );
		$this->assertFalse( Page_Context::is_public_view( home_url( '/account/review-order/' ) ) );

		$GLOBALS['wp']->remove_query_var( 'hyve_review' );
		unregister_taxonomy( 'hyve_test_language' );
	}

	/**
	 * An excluded endpoint var stays excluded even when a taxonomy or post
	 * type registers the same name as its query var.
	 */
	public function test_endpoint_vars_stay_excluded_when_registered_again(): void {
		register_taxonomy(
			'hyve_test_embed',
			'post',
			[
				'public'    => true,
				'query_var' => 'embed',
			]
		);
		register_post_type(
			'hyve_test_feed',
			[
				'public'    => true,
				'query_var' => 'feed',
			]
		);

		$post = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'hello-embed',
			]
		);

		$this->assertTrue( Page_Context::is_public_view( (string) get_permalink( $post ) ) );
		$this->assertFalse( Page_Context::is_public_view( (string) get_post_embed_url( $post ) ) );
		$this->assertFalse( Page_Context::is_public_view( get_permalink( $post ) . 'feed/' ) );

		unregister_taxonomy( 'hyve_test_embed' );
		unregister_post_type( 'hyve_test_feed' );
	}

	/**
	 * A post under a localized rewrite base resolves from the URL a browser
	 * sends (percent-encoded) as well as from its raw form. Only non-ASCII
	 * escapes are decoded: an encoded "?" must not smuggle in a post id.
	 */
	public function test_post_under_a_localized_base_resolves_encoded(): void {
		register_post_type(
			'hyve_test_recipe',
			[
				'public'  => true,
				'rewrite' => [ 'slug' => 'recettes-été' ],
			]
		);
		$this->use_permalinks( '/%postname%/' );

		$post = self::factory()->post->create(
			[
				'post_type'   => 'hyve_test_recipe',
				'post_status' => 'publish',
				'post_name'   => 'tarte',
			]
		);

		$this->assertSame( $post, $this->resolve( $this->url( '/recettes-été/tarte/' ) )['id'] );
		$this->assertSame( $post, $this->resolve( $this->url( '/recettes-%C3%A9t%C3%A9/tarte/' ) )['id'] );
		$this->assertTrue( Page_Context::is_public_view( $this->url( '/recettes-%C3%A9t%C3%A9/tarte/' ) ) );
		$this->assertFalse( Page_Context::is_public_view( $this->url( '/server-status%3Fp=' . $post ) ) );

		unregister_post_type( 'hyve_test_recipe' );
	}

	/**
	 * Posts keep resolving under structures whose rules carry archive vars.
	 */
	public function test_posts_resolve_under_dated_and_category_permalinks(): void {
		$post = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_date'     => '2024-05-06 10:00:00',
				'post_category' => [ get_category_by_slug( 'news' )->term_id ],
			]
		);

		foreach ( [ '/%year%/%monthnum%/%postname%/', '/%category%/%postname%/' ] as $structure ) {
			$this->use_permalinks( $structure );

			$this->assertSame( $post, $this->resolve( get_permalink( $post ) )['id'], $structure );
		}
	}

	/**
	 * A localized archive base is matched decoded, as WordPress does, while
	 * the URL fetched and cached stays the one the visitor sent.
	 */
	public function test_localized_archive_base_matches_decoded(): void {
		update_option( 'category_base', 'nouvelles-école' );
		$this->use_permalinks( '/%postname%/' );

		$url  = $this->url( '/nouvelles-%C3%A9cole/news/' );
		$page = $this->resolve( $url );

		$this->assertIsArray( $page );
		$this->assertSame( $url, $page['url'] );
		$this->assertTrue( Page_Context::is_public_view( $url ) );
		$this->assertNull( $this->resolve( $this->url( '/nouvelles-%C3%A9cole/missing/' ) ) );
	}

	/**
	 * Content cached for a path before this fix is not served: the path is
	 * refused before the cache is read.
	 */
	public function test_content_cached_for_a_refused_path_is_not_served(): void {
		$url = home_url( '/server-status' );

		set_transient( Page_Context::CACHE_PREFIX . 'url_' . md5( $url ), [ 'content' => 'Apache Server Status' ], DAY_IN_SECONDS );

		$this->assertNull( $this->resolve( $url ) );
	}

	/**
	 * Fake OpenAI for a self-hosted chat turn and record the queued prompt.
	 *
	 * @param array<int, string> $prompts Request bodies sent to /responses.
	 *
	 * @return void
	 */
	private function fake_openai( array &$prompts ): void {
		update_option(
			'hyve_settings',
			[
				'ai_mode' => Hyve_Connect::MODE_SELF,
				'api_key' => 'sk-test',
			]
		);

		$instance = new ReflectionProperty( OpenAI::class, 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$instance->setAccessible( true );
		}
		$instance->setValue( null, null );

		DB_Table::instance()->insert(
			[
				'post_id'      => 4321,
				'post_title'   => 'Hours',
				'post_content' => 'We open at nine.',
				'embeddings'   => wp_json_encode( [ 0.1, 0.2, 0.3 ] ),
				'token_count'  => 10,
				'post_status'  => 'processed',
			]
		);

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$prompts ) {
				if ( false !== strpos( $url, '/moderations' ) ) {
					return [
						'response' => [ 'code' => 200 ],
						'body'     => wp_json_encode( [ 'results' => [ [ 'flagged' => false ] ] ] ),
					];
				}

				if ( false !== strpos( $url, '/embeddings' ) ) {
					return [
						'response' => [ 'code' => 200 ],
						'body'     => wp_json_encode( [ 'data' => [ [ 'embedding' => [ 0.1, 0.2, 0.3 ] ] ] ] ),
					];
				}

				if ( false !== strpos( $url, '/responses' ) ) {
					$prompts[] = (string) $args['body'];

					return [
						'response' => [ 'code' => 200 ],
						'body'     => wp_json_encode( [ 'id' => 'resp_views' ] ),
					];
				}

				return new WP_Error( 'unexpected_request', 'Unfaked outbound request: ' . $url );
			},
			10,
			3
		);
	}

	/**
	 * Send a self-hosted chat turn from a page.
	 *
	 * @param string $page_url The page the visitor is on.
	 * @param string $mode     Transport mode, '' for the poll flow.
	 *
	 * @return array<string, mixed>
	 */
	private function chat_from( string $page_url, string $mode = '' ): array {
		$request = new WP_REST_Request( 'POST', '/hyve/v1/chat' );
		$request->set_param( 'message', 'What is on this page?' );
		$request->set_param( 'page_url', $page_url );
		$request->set_param( 'thread_id', 'conv_views' );

		if ( '' !== $mode ) {
			$request->set_param( 'mode', $mode );
		}

		return API::instance()->send_chat( $request )->get_data();
	}

	/**
	 * End to end: a visitor's chat turn from a refused path sends no page
	 * block to the model, and the response carries no assembled context.
	 */
	public function test_chat_turn_from_a_refused_path_builds_no_page_block(): void {
		$prompts = [];
		$this->fake_openai( $prompts );

		$response = $this->chat_from( home_url( '/server-status/D1' ) );

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertSame( [], $this->extracted );
		$this->assertCount( 1, $prompts );
		$this->assertStringNotContainsString( 'CURRENT PAGE', $prompts[0] );
		$this->assertStringContainsString( 'We open at nine.', $prompts[0] );
	}

	/**
	 * A visitor's turn from an archive still grounds the model in the page,
	 * but the assembled context is not returned to the visitor.
	 */
	public function test_visitors_do_not_receive_the_assembled_context(): void {
		$prompts = [];
		$this->fake_openai( $prompts );

		$response = $this->chat_from( home_url( '/category/news/' ) );

		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertSame( 'resp_views', $response['query_run'] );
		$this->assertArrayNotHasKey( 'content', $response );
		$this->assertStringContainsString( 'START CURRENT PAGE', $prompts[0] );
		$this->assertStringContainsString( 'Rendered page text.', $prompts[0] );

		$stream = $this->chat_from( home_url( '/category/news/' ), 'stream' );

		$this->assertArrayHasKey( 'stream_token', $stream );
		$this->assertArrayNotHasKey( 'content', $stream );
	}

	/**
	 * Administrators (the dashboard preview) still receive the context.
	 */
	public function test_administrators_receive_the_assembled_context(): void {
		$prompts = [];
		$this->fake_openai( $prompts );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$response = $this->chat_from( home_url( '/category/news/' ) );

		$this->assertStringContainsString( 'Rendered page text.', $response['content'] );
		$this->assertStringContainsString( 'We open at nine.', $response['content'] );

		$stream = $this->chat_from( home_url( '/category/news/' ), 'stream' );

		$this->assertStringContainsString( 'Rendered page text.', $stream['content'] );
	}
}

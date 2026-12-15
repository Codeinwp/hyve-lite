<?php
/**
 * Test_Threads_Capabilities class.
 *
 * @package Codeinwp/HyveLite
 */

use ThemeIsle\HyveLite\Threads;

/**
 * Chat threads honour the Hyve message capabilities in core, XML-RPC included.
 */
class Test_Threads_Capabilities extends WP_XMLRPC_UnitTestCase {

	/**
	 * The recorded thread.
	 *
	 * @var int
	 */
	private $record_id;

	/**
	 * Record a visitor's thread.
	 */
	public function set_up() {
		parent::set_up();

		$this->record_id = Threads::create_thread(
			'Hi, I am Sam Dummy',
			[
				'thread_id' => 'conv_sam',
				'sender'    => 'user',
				'message'   => 'Hi, I am Sam Dummy',
			]
		);
	}

	/**
	 * Create a user who holds only `hyve_read_messages`, as a site might grant support staff.
	 *
	 * @return int
	 */
	private function create_support_user() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		( new WP_User( $user_id ) )->add_cap( 'hyve_read_messages' );

		return $user_id;
	}

	/**
	 * Assert an XML-RPC call was refused with the given status.
	 *
	 * @param mixed $result Method result.
	 * @param int   $code   Expected fault code.
	 *
	 * @return void
	 */
	private function assertFault( $result, $code = 401 ) {
		$this->assertInstanceOf( IXR_Error::class, $result );
		$this->assertSame( $code, $result->code );
	}

	/**
	 * The thread count.
	 *
	 * @return int
	 */
	private function count_threads() {
		return (int) wp_count_posts( 'hyve_threads' )->publish;
	}

	/**
	 * An Editor can't list, read, retitle or delete threads.
	 */
	public function test_editor_is_refused() {
		self::make_user_by_role( 'editor' );

		$author = get_post( $this->record_id )->post_author;

		$this->assertFault( $this->myxmlrpcserver->wp_getPosts( [ 1, 'editor', 'editor', [ 'post_type' => 'hyve_threads' ] ] ) );
		$this->assertFault( $this->myxmlrpcserver->wp_getPost( [ 1, 'editor', 'editor', $this->record_id ] ) );
		$this->assertFault( $this->myxmlrpcserver->wp_editPost( [ 1, 'editor', 'editor', $this->record_id, [ 'post_title' => 'RETITLED-BY-editor' ] ] ) );
		$this->assertFault( $this->myxmlrpcserver->wp_deletePost( [ 1, 'editor', 'editor', $this->record_id ] ) );

		$post = get_post( $this->record_id );

		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( 'Chat thread', $post->post_title );
		$this->assertSame( 'Hi, I am Sam Dummy', get_post_meta( $this->record_id, '_hyve_thread_title', true ) );
		$this->assertSame( $author, $post->post_author );
	}

	/**
	 * An Author can't forge a thread.
	 */
	public function test_author_cannot_create_thread() {
		self::make_user_by_role( 'author' );

		$before = $this->count_threads();

		$this->assertFault(
			$this->myxmlrpcserver->wp_newPost(
				[
					1,
					'author',
					'author',
					[
						'post_type'   => 'hyve_threads',
						'post_status' => 'publish',
						'post_title'  => 'FORGED-hyve_threads-BY-author',
					],
				]
			)
		);
		$this->assertSame( $before, $this->count_threads() );
	}

	/**
	 * An Administrator keeps read, edit and delete, but nobody creates threads through core.
	 */
	public function test_administrator_keeps_access_but_cannot_create() {
		self::make_user_by_role( 'administrator' );

		$posts = $this->myxmlrpcserver->wp_getPosts( [ 1, 'administrator', 'administrator', [ 'post_type' => 'hyve_threads' ] ] );

		$this->assertIsArray( $posts );
		$this->assertContains( (string) $this->record_id, wp_list_pluck( $posts, 'post_id' ) );
		$this->assertIsArray( $this->myxmlrpcserver->wp_getPost( [ 1, 'administrator', 'administrator', $this->record_id ] ) );

		$this->assertFault(
			$this->myxmlrpcserver->wp_newPost(
				[
					1,
					'administrator',
					'administrator',
					[
						'post_type'  => 'hyve_threads',
						'post_title' => 'FORGED-BY-admin',
					],
				]
			)
		);

		$this->assertTrue( $this->myxmlrpcserver->wp_deletePost( [ 1, 'administrator', 'administrator', $this->record_id ] ) );
		$this->assertNull( get_post( $this->record_id ) );
	}

	/**
	 * A logged-in user can't comment on a thread through XML-RPC.
	 */
	public function test_subscriber_cannot_comment_on_thread() {
		self::make_user_by_role( 'subscriber' );

		$this->assertFault( $this->myxmlrpcserver->wp_newComment( [ 1, 'subscriber', 'subscriber', $this->record_id, [ 'content' => 'probe' ] ] ), 403 );
		$this->assertSame(
			0,
			(int) get_comments(
				[
					'post_id' => $this->record_id,
					'count'   => true,
				]
			)
		);
	}

	/**
	 * The post capabilities map to the Hyve message capabilities.
	 */
	public function test_capability_map() {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$admin  = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$support = $this->create_support_user();

		foreach ( [ 'read_post', 'edit_post', 'delete_post' ] as $cap ) {
			$this->assertFalse( user_can( $editor, $cap, $this->record_id ), "editor: $cap" );
			$this->assertTrue( user_can( $admin, $cap, $this->record_id ), "admin: $cap" );
		}

		$this->assertTrue( user_can( $support, 'read_post', $this->record_id ) );
		$this->assertFalse( user_can( $support, 'edit_post', $this->record_id ) );
		$this->assertFalse( user_can( $support, 'delete_post', $this->record_id ) );

		$create = get_post_type_object( 'hyve_threads' )->cap->create_posts;

		$this->assertFalse( user_can( $admin, $create ) );
		$this->assertFalse( user_can( $editor, $create ) );
	}

	/**
	 * The plugin's Messages route still serves an administrator and a support user.
	 */
	public function test_messages_route_still_works() {
		$users = [
			'administrator' => self::factory()->user->create( [ 'role' => 'administrator' ] ),
			'support'       => $this->create_support_user(),
		];

		foreach ( $users as $label => $user_id ) {
			wp_set_current_user( $user_id );

			$response = rest_do_request( new WP_REST_Request( 'GET', '/hyve/v1/threads' ) );

			$this->assertSame( 200, $response->get_status(), $label );

			$titles = wp_list_pluck( $response->get_data()['posts'], 'title', 'ID' );

			$this->assertSame( 'Hi, I am Sam Dummy', $titles[ $this->record_id ] ?? null, $label );
		}
	}

	/**
	 * Store an approved comment on the thread, as a site might hold from before the fix.
	 *
	 * @return void
	 */
	private function add_stored_comment() {
		self::factory()->comment->create(
			[
				'comment_post_ID'  => $this->record_id,
				'comment_approved' => '1',
				'comment_content'  => 'probe',
			]
		);
	}

	/**
	 * A thread's title doesn't reach users without `hyve_read_messages` through core output.
	 */
	public function test_core_output_hides_thread_title() {
		$this->add_stored_comment();

		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( 'Sam Dummy', get_the_title( $this->record_id ) );

		ob_start();
		the_widget( 'WP_Widget_Recent_Comments' );
		$widget = (string) ob_get_clean();

		$this->assertStringContainsString( 'Chat thread', $widget );
		$this->assertStringNotContainsString( 'Sam Dummy', $widget );
		$block = render_block(
			[
				'blockName'    => 'core/latest-comments',
				'attrs'        => [],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);

		$this->assertStringContainsString( 'Chat thread', $block );
		$this->assertStringNotContainsString( 'Sam Dummy', $block );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$this->assertStringNotContainsString( 'Sam Dummy', _draft_or_post_title( $this->record_id ) );
	}

	/**
	 * An Editor moderating comments doesn't get the thread title from XML-RPC.
	 */
	public function test_editor_get_comments_hides_thread_title() {
		$this->add_stored_comment();
		self::make_user_by_role( 'editor' );

		$comments = $this->myxmlrpcserver->wp_getComments( [ 1, 'editor', 'editor', [ 'post_id' => $this->record_id ] ] );

		$this->assertIsArray( $comments );
		$this->assertNotEmpty( $comments );

		foreach ( $comments as $comment ) {
			$this->assertStringNotContainsString( 'Sam Dummy', $comment['post_title'] );
		}
	}

	/**
	 * An Editor can't make a thread the parent of a page and read its title back.
	 */
	public function test_thread_cannot_be_a_page_parent() {
		self::make_user_by_role( 'editor' );

		$page_id = $this->myxmlrpcserver->wp_newPage(
			[
				1,
				'editor',
				'editor',
				[
					'title'             => 'Probe',
					'wp_page_parent_id' => $this->record_id,
					'post_status'       => 'publish',
				],
			]
		);

		$this->assertIsString( $page_id );
		$this->assertSame( 0, get_post( (int) $page_id )->post_parent );

		$other = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$updated = wp_update_post( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_update_post_wp_update_post
			[
				'ID'          => $other,
				'post_parent' => $this->record_id,
			]
		);

		$this->assertSame( $other, $updated );
		$this->assertSame( 0, get_post( $other )->post_parent );

		$page = $this->myxmlrpcserver->wp_getPage( [ 1, (int) $page_id, 'editor', 'editor' ] );

		$this->assertIsArray( $page );
		$this->assertStringNotContainsString( 'Sam Dummy', (string) $page['wp_page_parent_title'] );
	}

	/**
	 * Run a WXR export of all content.
	 *
	 * @return string
	 */
	private function export_all() {
		require_once ABSPATH . 'wp-admin/includes/export.php';

		ob_start();
		try {
			// export_wp() sends download headers, which fail under the CLI.
			@export_wp( [ 'content' => 'all' ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * An export by a user who can't read threads carries no visitor message.
	 */
	public function test_export_hides_thread_messages() {
		$exporter = self::factory()->user->create( [ 'role' => 'editor' ] );

		( new WP_User( $exporter ) )->add_cap( 'export' );
		wp_set_current_user( $exporter );

		$export = $this->export_all();

		$this->assertStringContainsString( '<wp:post_id>' . $this->record_id . '</wp:post_id>', $export );
		$this->assertStringNotContainsString( 'Sam Dummy', $export );

		// export_wp() declares functions, so it runs once per process.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertFalse( apply_filters( 'wxr_export_skip_postmeta', false, '_hyve_thread_title', null ) );
		$this->assertFalse( apply_filters( 'wxr_export_skip_postmeta', false, '_hyve_thread_data', null ) );
	}

	/**
	 * Users who can read threads still see the real title.
	 */
	public function test_readers_see_thread_title() {
		foreach ( [ self::factory()->user->create( [ 'role' => 'administrator' ] ), $this->create_support_user() ] as $user_id ) {
			wp_set_current_user( $user_id );

			$this->assertSame( 'Hi, I am Sam Dummy', get_the_title( $this->record_id ) );
		}
	}
}

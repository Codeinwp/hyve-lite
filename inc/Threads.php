<?php
/**
 * Post Tpe Class.
 *
 * @package Codeinwp\HyveLite
 */

namespace ThemeIsle\HyveLite;

/**
 * Class Threads
 */
class Threads {

	/**
	 * Longest thread title, in characters. The whole message stays in the transcript.
	 *
	 * @since 2.1.0
	 *
	 * @var int
	 */
	public const TITLE_MAX_CHARS = 200;

	public const CHART_DATA_TRANSIENT = 'hyve_charts_data';

	public const MESSAGES_COUNT_TRANSIENT = 'hyve_messages_count';

	/**
	 * The title stored on every thread. The visitor's message is kept in meta.
	 */
	public const NEUTRAL_TITLE = 'Chat thread';

	/**
	 * Cron hook that moves stored messages out of older thread titles.
	 */
	public const MIGRATE_TITLES_HOOK = 'hyve_migrate_thread_titles';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', [ $this, 'register' ] );
		add_action( 'hyve_chat_response', [ $this, 'record_message' ], 10, 6 );
		add_filter( 'hyve_chat_request', [ $this, 'record_thread' ], 10, 3 );
		add_filter( 'comments_open', [ $this, 'close_comments' ], 10, 2 );
		add_filter( 'pings_open', [ $this, 'close_comments' ], 10, 2 );
		add_filter( 'the_title', [ $this, 'hide_title' ], 10, 2 );
		add_filter( 'get_the_guid', [ $this, 'hide_guid' ], 10, 2 );
		add_filter( 'wp_insert_post_parent', [ $this, 'reject_thread_parent' ], 10, 3 );
		add_action( self::MIGRATE_TITLES_HOOK, [ self::class, 'run_title_migration' ] );
		add_filter( 'wxr_export_skip_postmeta', [ $this, 'skip_export_meta' ], 10, 2 );
	}

	/**
	 * Leave thread messages out of a WXR export by a user who can't read threads.
	 *
	 * @param bool   $skip     Whether to skip the meta.
	 * @param string $meta_key Meta key.
	 *
	 * @return bool
	 */
	public function skip_export_meta( $skip, $meta_key ) {
		if ( in_array( $meta_key, [ '_hyve_thread_title', '_hyve_thread_data' ], true ) && ! current_user_can( 'hyve_read_messages' ) ) {
			return true;
		}

		return $skip;
	}

	/**
	 * Core's slug backup meta keys, which can hold an old message-based slug.
	 */
	private const SLUG_BACKUP_KEYS = [ '_wp_old_slug', '_wp_desired_post_slug' ];

	/**
	 * Whether any thread still stores a message-based title or slug, or a slug backup.
	 *
	 * @return bool
	 */
	public static function has_legacy_threads() {
		return [] !== self::find_legacy_rows( 1 ) || [] !== self::find_slug_backups( 1 );
	}

	/**
	 * A migrated thread's slug: `thread-<uuid4>`, with core's trash suffix.
	 */
	private const OPAQUE_SLUG_PATTERN = '^thread-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}(__trashed)?$';

	/**
	 * Threads whose title isn't neutral or whose slug isn't an opaque `thread-<uuid4>`.
	 *
	 * @param int $limit Rows to return.
	 *
	 * @return array<int, object{ID: string, post_title: string, post_name: string}>
	 */
	private static function find_legacy_rows( $limit ) {
		global $wpdb;

		/**
		 * Legacy threads.
		 *
		 * @var array<int, object{ID: string, post_title: string, post_name: string}> $rows
		 */
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_name FROM %i WHERE post_type = 'hyve_threads' AND ( post_title <> %s OR post_name NOT REGEXP %s ) ORDER BY ID LIMIT %d", $wpdb->posts, self::NEUTRAL_TITLE, self::OPAQUE_SLUG_PATTERN, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration.

		return $rows;
	}

	/**
	 * Threads that still hold a slug backup, whatever their title.
	 *
	 * @param int $limit Rows to return.
	 *
	 * @return array<int, string>
	 */
	private static function find_slug_backups( $limit ) {
		global $wpdb;

		/**
		 * Thread IDs.
		 *
		 * @var array<int, string> $ids
		 */
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE p.post_type = 'hyve_threads' AND m.meta_key IN ( %s, %s ) LIMIT %d", $wpdb->postmeta, $wpdb->posts, self::SLUG_BACKUP_KEYS[0], self::SLUG_BACKUP_KEYS[1], $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration.

		return $ids;
	}

	/**
	 * Cron callback for the next title migration batch.
	 *
	 * @return void
	 */
	public static function run_title_migration() {
		self::migrate_stored_titles();
	}

	/**
	 * Whether a title migration run is queued, as a continuation or a fallback.
	 *
	 * @return bool
	 */
	public static function is_migration_queued() {
		return false !== wp_next_scheduled( self::MIGRATE_TITLES_HOOK ) || false !== wp_next_scheduled( self::MIGRATE_TITLES_HOOK, [ 'fallback' ] );
	}

	/**
	 * Move the message out of the title, slug, guid and slug backups of threads
	 * stored before titles were neutral. Runs batches until none remain or the time budget
	 * is spent, then schedules the rest on cron.
	 *
	 * @param int $limit  Threads per batch.
	 * @param int $budget Seconds to keep starting batches.
	 *
	 * @return int Threads migrated.
	 */
	public static function migrate_stored_titles( $limit = 100, $budget = 10 ) {
		$deadline = microtime( true ) + $budget;
		$total    = 0;

		// Cron drops an event before running it, and the SDK marks the migration
		// done, so a fallback run stays queued until a run finds nothing left.
		if ( ! wp_next_scheduled( self::MIGRATE_TITLES_HOOK, [ 'fallback' ] ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::MIGRATE_TITLES_HOOK, [ 'fallback' ] );
		}

		do {
			$migrated = self::migrate_title_batch( $limit, $full );
			$total   += $migrated;
		} while ( $full && $migrated > 0 && microtime( true ) < $deadline );

		// Decide from what remains, not from this run's batches: an overlapping
		// run may have taken them and died. A run that changed nothing leaves
		// only the fallback, so it doesn't select the same rows in a tight loop.
		if ( ! self::has_legacy_threads() ) {
			wp_unschedule_hook( self::MIGRATE_TITLES_HOOK );
		} elseif ( $migrated > 0 && ! wp_next_scheduled( self::MIGRATE_TITLES_HOOK ) ) {
			wp_schedule_single_event( time(), self::MIGRATE_TITLES_HOOK );
		}

		return $total;
	}

	/**
	 * Migrate one batch of stored thread titles.
	 *
	 * @param int  $limit Threads per batch.
	 * @param bool $full  Set to whether the batch was full.
	 *
	 * @return int Threads migrated.
	 */
	private static function migrate_title_batch( $limit, &$full ) {
		global $wpdb;

		$rows     = self::find_legacy_rows( $limit );
		$migrated = 0;

		foreach ( $rows as $row ) {
			$post_id = (int) $row->ID;

			// Core's slug backups hold the old message slug; threads have no rewrite to redirect.
			foreach ( self::SLUG_BACKUP_KEYS as $key ) {
				delete_post_meta( $post_id, $key );
			}

			// A run that stopped after this step keeps the message it already moved.
			if ( ! metadata_exists( 'post', $post_id, '_hyve_thread_title' ) ) {
				add_post_meta( $post_id, '_hyve_thread_title', wp_slash( wp_strip_all_tags( $row->post_title ) ), true );
			}

			// The row is changed last, so a run that stops earlier selects it again.
			// Matching the old values skips a thread another run already changed.
			$migrated += (int) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration; the cache is cleaned below.
				$wpdb->posts,
				[
					'post_title' => self::NEUTRAL_TITLE,
					'post_name'  => 'thread-' . wp_generate_uuid4(),
					// The guid was built from the old message-based permalink.
					'guid'       => (string) get_permalink( $post_id ),
				],
				[
					'ID'         => $post_id,
					'post_title' => $row->post_title,
					'post_name'  => $row->post_name,
				]
			);

			clean_post_cache( $post_id );
		}

		// Backups left on threads the query above no longer selects.
		$backups = self::find_slug_backups( $limit );

		foreach ( $backups as $post_id ) {
			foreach ( self::SLUG_BACKUP_KEYS as $key ) {
				delete_post_meta( (int) $post_id, $key );
			}
		}

		$full = count( $rows ) === $limit || count( $backups ) === $limit;

		return $migrated + count( $backups );
	}

	/**
	 * Keep threads from being another post's parent. XML-RPC returns a page's
	 * parent title unfiltered.
	 *
	 * @param int                  $post_parent Parent post ID.
	 * @param int                  $post_id     Post ID.
	 * @param array<string, mixed> $new_postarr Parsed post data.
	 *
	 * @return int
	 */
	public function reject_thread_parent( $post_parent, $post_id, $new_postarr ) {
		if ( $post_parent && 'hyve_threads' === get_post_type( $post_parent ) && 'hyve_threads' !== ( $new_postarr['post_type'] ?? '' ) ) {
			return 0;
		}

		return $post_parent;
	}

	/**
	 * Serve a thread's guid as its ID-based permalink. Threads stored before the
	 * rewrite was removed keep a guid built from the visitor's message, which
	 * comment feeds print.
	 *
	 * @param string $guid    Stored guid.
	 * @param int    $post_id Post ID.
	 *
	 * @return string
	 */
	public function hide_guid( $guid, $post_id ) {
		if ( $post_id && 'hyve_threads' === get_post_type( $post_id ) ) {
			return (string) get_permalink( $post_id );
		}

		return $guid;
	}

	/**
	 * Keep comments and pings closed on threads, including ones stored open.
	 *
	 * @param bool $open    Whether the post is open.
	 * @param int  $post_id Post ID.
	 *
	 * @return bool
	 */
	public function close_comments( $open, $post_id ) {
		if ( $open && 'hyve_threads' === get_post_type( $post_id ) ) {
			return false;
		}

		return $open;
	}

	/**
	 * Show a thread's title, the visitor's first message, only to users who can
	 * read threads. New threads keep it in meta; older ones in the stored title.
	 *
	 * @param string $title   Post title.
	 * @param int    $post_id Post ID.
	 *
	 * @return string
	 */
	public function hide_title( $title, $post_id = 0 ) {
		if ( ! $post_id || 'hyve_threads' !== get_post_type( $post_id ) ) {
			return $title;
		}

		if ( ! current_user_can( 'read_post', $post_id ) ) {
			return __( 'Chat thread', 'hyve-lite' );
		}

		$message = get_post_meta( $post_id, '_hyve_thread_title', true );

		return is_string( $message ) && '' !== $message ? esc_html( $message ) : $title;
	}

	/**
	 * Register the post types.
	 * 
	 * @return void
	 */
	public function register() {
		$labels = [
			'name'               => _x( 'Threads', 'post type general name', 'hyve-lite' ),
			'singular_name'      => _x( 'Thread', 'post type singular name', 'hyve-lite' ),
			'menu_name'          => _x( 'Threads', 'admin menu', 'hyve-lite' ),
			'name_admin_bar'     => _x( 'Thread', 'add new on admin bar', 'hyve-lite' ),
			'add_new'            => _x( 'Add New', 'Thread', 'hyve-lite' ),
			'add_new_item'       => __( 'Add New Thread', 'hyve-lite' ),
			'new_item'           => __( 'New Thread', 'hyve-lite' ),
			'edit_item'          => __( 'Edit Thread', 'hyve-lite' ),
			'view_item'          => __( 'View Thread', 'hyve-lite' ),
			'all_items'          => __( 'All Threads', 'hyve-lite' ),
			'search_items'       => __( 'Search Threads', 'hyve-lite' ),
			'parent_item_colon'  => __( 'Parent Thread:', 'hyve-lite' ),
			'not_found'          => __( 'No Threads found.', 'hyve-lite' ),
			'not_found_in_trash' => __( 'No Threads found in Trash.', 'hyve-lite' ),
		];

		$args = [
			'labels'             => $labels,
			'description'        => __( 'Threads.', 'hyve-lite' ),
			'public'             => false,
			'publicly_queryable' => false,
			'show_ui'            => false,
			'show_in_menu'       => false,
			'query_var'          => false,
			'rewrite'            => false,
			// Only the plugin creates threads; core interfaces such as XML-RPC
			// need the Hyve message capabilities.
			'capability_type'    => [ 'hyve_thread', 'hyve_threads' ],
			'map_meta_cap'       => false,
			'capabilities'       => [
				'read'                   => 'read',
				'read_post'              => 'hyve_read_messages',
				'read_private_posts'     => 'hyve_read_messages',
				'edit_post'              => 'hyve_manage_messages',
				'edit_posts'             => 'hyve_manage_messages',
				'edit_others_posts'      => 'hyve_manage_messages',
				'edit_private_posts'     => 'hyve_manage_messages',
				'edit_published_posts'   => 'hyve_manage_messages',
				'publish_posts'          => 'hyve_manage_messages',
				'delete_post'            => 'hyve_manage_messages',
				'delete_posts'           => 'hyve_manage_messages',
				'delete_others_posts'    => 'hyve_manage_messages',
				'delete_private_posts'   => 'hyve_manage_messages',
				'delete_published_posts' => 'hyve_manage_messages',
				'create_posts'           => 'do_not_allow',
			],
			'has_archive'        => false,
			'hierarchical'       => false,
			'show_in_rest'       => false,
			'supports'           => [ 'title', 'editor', 'custom-fields' ],
		];

		register_post_type( 'hyve_threads', $args );
	}

	/**
	 * Record the message.
	 * 
	 * @param string               $run_id    Run ID.
	 * @param string               $thread_id Thread ID.
	 * @param string               $query     Query.
	 * @param string|int           $record_id Record ID.
	 * @param array<string, mixed> $message   Message.
	 * @param string               $response  Response.
	 * 
	 * @return void
	 */
	public function record_message( $run_id, $thread_id, $query, $record_id, $message, $response ) {
		if ( ! $record_id ) {
			return;
		}

		// The debug trace explains the reply after the fact: whether the model
		// answered, what the retrieval matched and which tools ran. Without it a
		// refusal is indistinguishable from a genuine knowledge gap.
		$debug = isset( $message['debug'] ) && is_array( $message['debug'] ) ? $message['debug'] : [];

		if ( isset( $message['success'] ) ) {
			$debug['answered'] = (bool) $message['success'];
		}

		self::add_message(
			intval( $record_id ),
			[
				'thread_id' => $thread_id,
				'sender'    => 'bot',
				'message'   => (string) $response,
				'display'   => isset( $message['display'] ) && is_array( $message['display'] ) ? $message['display'] : null,
				'debug'     => ! empty( $debug ) ? $debug : null,
			]
		);
	}

	/**
	 * Record the thread.
	 * 
	 * @param string     $thread_id Thread ID.
	 * @param string|int $record_id Record ID.
	 * @param string     $message   Message.
	 * 
	 * @return int
	 */
	public function record_thread( $thread_id, $record_id, $message ) {
		if ( $record_id ) {
			$record_id = self::add_message(
				intval( $record_id ),
				[
					'thread_id' => $thread_id,
					'sender'    => 'user',
					'message'   => $message,
				]
			);
		} else {
			$record_id = self::create_thread(
				$message,
				[
					'thread_id' => $thread_id,
					'sender'    => 'user',
					'message'   => $message,
				]
			);
		}

		return $record_id;
	}

	/**
	 * Resolve a client-supplied thread record the caller actually owns.
	 *
	 * Record IDs are sequential post IDs, so they prove nothing on their own.
	 * The conversation id is known only to the visitor who holds it, so the
	 * record is accepted only when it matches the one stored on the thread.
	 *
	 * @param mixed $record_id The thread post ID from the request.
	 * @param mixed $thread_id The conversation id from the request.
	 *
	 * @return int<0, max> The thread post ID, or 0 when it does not belong to the caller.
	 */
	public static function resolve_record( $record_id, $thread_id ) {
		$record_id = is_scalar( $record_id ) ? absint( $record_id ) : 0;
		$thread_id = is_scalar( $thread_id ) ? (string) $thread_id : '';

		if ( $record_id < 1 || '' === $thread_id || 'hyve_threads' !== get_post_type( $record_id ) ) {
			return 0;
		}

		$stored = (string) get_post_meta( $record_id, '_hyve_thread_id', true );

		// Placeholder threads carry no id, so there is nothing to prove ownership with.
		if ( '' === $stored || ! hash_equals( $stored, $thread_id ) ) {
			return 0;
		}

		return $record_id;
	}

	/**
	 * Give a thread with no conversation id (a failed first turn recorded it
	 * before one was minted) the id of the conversation that continues it.
	 *
	 * @since 2.1.0
	 *
	 * @param int    $record_id The thread post ID.
	 * @param string $thread_id The conversation id.
	 *
	 * @return void
	 */
	public static function adopt_thread_id( $record_id, $thread_id ) {
		if (
			'' === (string) $thread_id ||
			'hyve_threads' !== get_post_type( $record_id ) ||
			'' !== (string) get_post_meta( $record_id, '_hyve_thread_id', true )
		) {
			return;
		}

		update_post_meta( $record_id, '_hyve_thread_id', (string) $thread_id );
	}

	/**
	 * Apply the reply markup policy to a stored transcript's bot entries, so
	 * conversations recorded before it render safely in Messages.
	 *
	 * @param mixed $entries The stored `_hyve_thread_data` value.
	 *
	 * @return mixed
	 */
	public static function sanitize_transcript( $entries ) {
		if ( ! is_array( $entries ) ) {
			return $entries;
		}

		foreach ( $entries as $index => $entry ) {
			if ( is_array( $entry ) && 'bot' === ( $entry['sender'] ?? '' ) && isset( $entry['message'] ) && is_string( $entry['message'] ) ) {
				$entries[ $index ]['message'] = OpenAI::sanitize_chat_response( $entry['message'] );
			}
		}

		return $entries;
	}

	/**
	 * Build a stored transcript entry, carrying an optional `display` (skill
	 * cards or choices) alongside the message so history matches what was shown,
	 * and an optional `debug` trace (answered flag, retrieval sources and
	 * scores, tools) so the reply can be explained after the fact. Bot replies
	 * are stored under the reply markup policy.
	 *
	 * @param array<string, mixed> $data The message data.
	 *
	 * @return array<string, mixed>
	 */
	private static function build_entry( $data ) {
		$entry = [
			'time'    => time(),
			'sender'  => $data['sender'],
			'message' => 'bot' === $data['sender'] ? OpenAI::sanitize_chat_response( (string) $data['message'] ) : wp_kses_post( $data['message'] ),
		];

		if ( ! empty( $data['display'] ) && is_array( $data['display'] ) ) {
			$entry['display'] = $data['display'];
		}

		if ( ! empty( $data['debug'] ) && is_array( $data['debug'] ) ) {
			$entry['debug'] = $data['debug'];
		}

		return $entry;
	}

	/**
	 * Create a new thread.
	 *
	 * @param string               $title The title of the thread.
	 * @param array<string, mixed> $data The data of the thread.
	 *
	 * @return int
	 */
	public static function create_thread( $title, $data ) {
		// A whole long message would not fit the title column, and the insert would fail.
		if ( mb_strlen( $title ) > self::TITLE_MAX_CHARS ) {
			$title = wp_html_excerpt( $title, self::TITLE_MAX_CHARS, '…' );
		}

		$post_id = wp_insert_post(
			[
				// Core reads the stored title in places no filter reaches, so the
				// message is kept in meta and shown through hide_title().
				'post_title'     => self::NEUTRAL_TITLE,
				'post_content'   => '',
				'post_status'    => 'publish',
				'post_type'      => 'hyve_threads',
				// The slug would otherwise be built from the visitor's message.
				'post_name'      => 'thread-' . wp_generate_uuid4(),
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			]
		);

		$thread_data = [ self::build_entry( $data ) ];

		update_post_meta( $post_id, '_hyve_thread_data', $thread_data );
		update_post_meta( $post_id, '_hyve_thread_count', 1 );
		update_post_meta( $post_id, '_hyve_thread_id', $data['thread_id'] );
		update_post_meta( $post_id, '_hyve_thread_title', wp_slash( wp_strip_all_tags( $title ) ) );

		self::flush_stats_cache();

		return $post_id;
	}

	/**
	 * Invalidate the cached dashboard stats after a thread or message changes.
	 *
	 * Both the per-day chart and the total messages count are cached; both must
	 * be cleared together so the Overview totals and the chart stay in sync.
	 *
	 * @return void
	 */
	private static function flush_stats_cache() {
		delete_transient( self::CHART_DATA_TRANSIENT );
		delete_transient( self::MESSAGES_COUNT_TRANSIENT );
	}

	/**
	 * Add a new message to a thread.
	 * 
	 * @param int                  $post_id The ID of the thread.
	 * @param array<string, mixed> $data The data of the message.
	 * 
	 * @return int
	 */
	public static function add_message( $post_id, $data ) {
		global $wpdb;

		$thread_id = get_post_meta( $post_id, '_hyve_thread_id', true );

		if ( $thread_id !== $data['thread_id'] ) {
			// A failed first turn records the thread before any conversation
			// is minted, leaving an empty placeholder id. Adopt the real id
			// on the next successful turn instead of forking a new thread.
			if ( '' === (string) $thread_id && '' !== (string) $data['thread_id'] ) {
				update_post_meta( $post_id, '_hyve_thread_id', $data['thread_id'] );
			} else {
				return self::create_thread( $data['message'], $data );
			}
		}

		$thread_data = get_post_meta( $post_id, '_hyve_thread_data', true );

		$thread_data[] = self::build_entry( $data );

		update_post_meta( $post_id, '_hyve_thread_data', $thread_data );
		update_post_meta( $post_id, '_hyve_thread_count', count( $thread_data ) );
		
		// Only the dates: wp_update_post() writes the whole row back, which
		// could restore a title the title migration replaced meanwhile.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is cleaned below.
			$wpdb->posts,
			[
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );

		self::flush_stats_cache();
		return $post_id;
	}

	/**
	 * Get Thread Count.
	 * 
	 * @return int
	 */
	public static function get_thread_count() {
		$threads = wp_count_posts( 'hyve_threads' );
		return $threads->publish;
	}

	/**
	 * Get Messages Count.
	 * 
	 * @return int
	 */
	public static function get_messages_count() {
		$messages = get_transient( self::MESSAGES_COUNT_TRANSIENT );

		if ( ! $messages ) {
			global $wpdb;

			$messages = $wpdb->get_var( $wpdb->prepare( "SELECT SUM( CAST( meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} WHERE meta_key = %s", '_hyve_thread_count' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

			if ( ! $messages ) {
				$messages = 0;
			}

			set_transient( self::MESSAGES_COUNT_TRANSIENT, $messages, HOUR_IN_SECONDS );
		}

		return $messages;
	}

	/**
	 * Get the datasets for charts.
	 * 
	 * @return  array{messages: int[], labels: string[], sessions: int[]} The datasets.
	 */
	public static function get_chart_datasets() {
		$cached_data = get_transient( self::CHART_DATA_TRANSIENT );

		if ( false !== $cached_data ) {
			return $cached_data;
		}
	
		$days                 = 90;
		$current_timestamp    = time();
		$start_date_timestamp = strtotime( "-{$days} days", $current_timestamp );
		$start_date           = gmdate( 'Y-m-d', $start_date_timestamp );

		$messages_per_day = [];
		$sessions_per_day = [];
		$paged            = 1;
		$posts_per_page   = 30; // Process in batches.

		do {
			$args = [
				'post_type'      => 'hyve_threads',
				'posts_per_page' => $posts_per_page,
				'paged'          => $paged,
				'post_status'    => 'publish',
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'date_query'     => [
					[
						'column' => 'post_modified_gmt',
						'after'  => $start_date,
					],
				],
				'fields'         => 'ids',
			];

			$query = new \WP_Query( $args );

			if ( $query->have_posts() ) {
				foreach ( $query->posts as $post_id ) {
					/**
					 * The post id.
					 *
					 * @var int $post_id
					 */

					$thread_data = get_post_meta( $post_id, '_hyve_thread_data', true );
					if ( ! is_array( $thread_data ) ) {
						continue;
					}

					// Find the earliest message in this thread within the range.
					$thread_dates = [];
					foreach ( $thread_data as $message_entry ) {
						if (
							isset( $message_entry['sender'], $message_entry['time'] ) &&
							'user' === $message_entry['sender'] &&
							$message_entry['time'] >= $start_date_timestamp
						) {
							$message_date = gmdate( 'Y-m-d', $message_entry['time'] );
							if ( ! isset( $messages_per_day[ $message_date ] ) ) {
								$messages_per_day[ $message_date ] = 0;
							}
							++$messages_per_day[ $message_date ];

							$thread_dates[ $message_date ] = true;
						}
					}
					// Count this thread as a session for the earliest day it appears in the range.
					if ( ! empty( $thread_dates ) ) {
						$first_date = array_key_first( $thread_dates );
						if ( ! isset( $sessions_per_day[ $first_date ] ) ) {
							$sessions_per_day[ $first_date ] = 0;
						}
						++$sessions_per_day[ $first_date ];
					}
				}
			}
			++$paged;
		} while ( $query->max_num_pages >= $paged );

		wp_reset_postdata();

		// Ensure all days in the range are present, even if with 0 messages/sessions.
		$labels   = [];
		$messages = [];
		$sessions = [];
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$timestamp  = strtotime( "-{$i} days", $current_timestamp );
			$date_key   = gmdate( 'Y-m-d', $timestamp );
			$labels[]   = $date_key;
			$messages[] = isset( $messages_per_day[ $date_key ] ) ? $messages_per_day[ $date_key ] : 0;
			$sessions[] = isset( $sessions_per_day[ $date_key ] ) ? $sessions_per_day[ $date_key ] : 0;
		}

		$output_data = [
			'labels'   => $labels,
			'messages' => $messages,
			'sessions' => $sessions,
		];

		set_transient( self::CHART_DATA_TRANSIENT, $output_data, HOUR_IN_SECONDS );

		return $output_data;
	}
}

<?php
/**
 * Database Table Class.
 *
 * @package Codeinwp\HyveLite
 */

namespace ThemeIsle\HyveLite;

use ThemeIsle\HyveLite\OpenAI;
use ThemeIsle\HyveLite\Qdrant_API;
use ThemeIsle\HyveLite\Tokenizer;

/**
 * Class DB_Table
 */
class DB_Table {

	/**
	 * The name of our database table.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public $table_name;

	/**
	 * The version of our database table.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public $version = '1.3.0';

	/**
	 * Cache prefix.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	const CACHE_PREFIX = 'hyve-';

	/**
	 * Maximum number of times a chunk is retried after a transient failure
	 * before it is marked failed. See Codeinwp/hyve#199.
	 *
	 * @var int
	 */
	const MAX_PROCESS_ATTEMPTS = 5;

	/**
	 * Source documents pushed to Hyve Connect per sync batch.
	 *
	 * @var int
	 */
	const CONNECT_SYNC_BATCH = 10;

	/**
	 * The option key tracking the to-Connect sync job.
	 *
	 * @var string
	 */
	const CONNECT_SYNC_OPTION = 'hyve_connect_sync';

	/**
	 * Fingerprint of the platform account (license) the KB was last synced to, so
	 * an identity change (e.g. free -> paid activation) can trigger a re-push.
	 *
	 * @var string
	 */
	const CONNECT_IDENTITY_OPTION = 'hyve_connect_identity';

	/**
	 * The cron hook that drives the to-Connect sync job.
	 *
	 * @var string
	 */
	const CONNECT_SYNC_HOOK = 'hyve_lite_connect_sync';

	/**
	 * Source ids whose hosted copy still needs deleting because the delete-time
	 * platform call failed (e.g. the server was unreachable). Retried by cron so
	 * a failed delete never strands an orphan the empty-KB reconcile cannot see.
	 *
	 * @var string
	 */
	const CONNECT_DELETE_OPTION = 'hyve_connect_pending_deletes';

	/**
	 * The cron hook that retries pending hosted deletes.
	 *
	 * @var string
	 */
	const CONNECT_DELETE_HOOK = 'hyve_lite_connect_delete';

	/**
	 * How long an `in_progress` sync may go without advancing before the
	 * watchdog treats its run as lost and reschedules it. Comfortably beyond a
	 * single batch (a ~60s HTTP call plus the 10s inter-pass gap).
	 *
	 * @var int
	 */
	const CONNECT_SYNC_STALL = 300;

	/**
	 * How long a sync paused for an outage or rate limit waits before it may
	 * resume, so a persistent refusal is not replayed on every page view.
	 *
	 * @var int
	 */
	const CONNECT_PAUSE_RESUME = 5 * MINUTE_IN_SECONDS;

	/**
	 * Cron hook that re-checks a paused sync once its wait has passed.
	 *
	 * @var string
	 */
	const CONNECT_RESUME_HOOK = 'hyve_lite_connect_resume';

	/**
	 * How long a post may carry the `_hyve_post_processing` flag before it is
	 * treated as leaked (an add interrupted mid-request) and ignored. Comfortably
	 * beyond a single synchronous add, so a live one is never mistaken for stale.
	 *
	 * @var int
	 */
	const PROCESSING_STALL = 300;

	/**
	 * Post statuses a source may have while it is indexed.
	 *
	 * @var array<int, string>
	 */
	const INDEXABLE_STATUSES = [ 'publish', 'private' ];

	/**
	 * Stored statuses of indexed sources: attachments are stored as `inherit`
	 * (or `trash`, with MEDIA_TRASH) rather than following their parent.
	 *
	 * @var array<int, string>
	 */
	const SOURCE_STATUSES = [ 'publish', 'private', 'inherit' ];

	/**
	 * Cron hook that continues withdrawing unpublished sources.
	 *
	 * @var string
	 */
	const WITHDRAW_HOOK = 'hyve_withdraw_unpublished';

	/**
	 * Unpublished sources withdrawn per sweep run.
	 *
	 * @var int
	 */
	const WITHDRAW_BATCH = 20;

	/**
	 * Option set once the first sweep after updating has been scheduled.
	 *
	 * @var string
	 */
	const WITHDRAW_SWEPT_OPTION = 'hyve_unpublished_swept';

	/**
	 * Option marking a hosted knowledge base that a disconnect could not delete.
	 *
	 * @var string
	 */
	const CONNECT_WIPE_OPTION = 'hyve_connect_wipe_pending';

	/**
	 * Cron hook that retries the pending hosted wipe.
	 *
	 * @var string
	 */
	const CONNECT_WIPE_HOOK = 'hyve_lite_connect_wipe';

	/**
	 * Lease held while a hosted wipe or a change of Connect mode runs (a
	 * disconnect, a settings save with Connect on), so none of them overlap.
	 *
	 * @var string
	 */
	const CONNECT_WIPE_LOCK = 'hyve_connect_wipe_lock';

	/**
	 * Seconds after which a wipe lease is considered abandoned.
	 *
	 * @var int
	 */
	const CONNECT_WIPE_LOCK_TTL = 300;

	/**
	 * The single instance of the class.
	 *
	 * @var DB_Table
	 */
	private static $instance = null;

	/**
	 * Ensures only one instance of the class is loaded.
	 *
	 * @return DB_Table An instance of the class.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * DB_Table constructor.
	 *
	 * @since 1.2.0
	 */
	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'hyve';
		Ingestion_Queue::instance();

		add_action(
			'hyve_process_post',
			function ( $id ) {
				if ( Hyve_Connect::is_active() ) {
					return;
				}

				// Discard the return value: a cron/action callback must not return anything.
				$this->process_post( $id );
			},
			10,
			1
		);
		add_action( 'hyve_delete_posts', [ $this, 'delete_posts' ], 10, 1 );
		add_action( 'hyve_update_posts', [ $this, 'update_posts' ] );

		if ( ! wp_next_scheduled( 'hyve_update_posts' ) ) {
			wp_schedule_event( time(), 'hourly', 'hyve_update_posts' );
		}

		// Sources unpublished before withdrawal existed are removed right away.
		// Marked only once scheduled, so a failed schedule is tried again.
		if ( ! get_option( self::WITHDRAW_SWEPT_OPTION ) && ( wp_next_scheduled( self::WITHDRAW_HOOK ) || wp_schedule_single_event( time(), self::WITHDRAW_HOOK ) ) ) {
			update_option( self::WITHDRAW_SWEPT_OPTION, 1 );
		}

		if ( ! $this->table_exists() || version_compare( $this->version, get_option( $this->table_name . '_db_version' ), '>' ) ) {
			$this->create_table();
		}
	}

	/**
	 * Create the table.
	 * 
	 * @return void
	 *
	 * @since 1.2.0
	 */
	public function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = 'CREATE TABLE ' . $this->table_name . ' (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		date datetime NOT NULL,
		modified datetime NOT NULL,
		post_id mediumtext NOT NULL,
		post_title mediumtext NOT NULL,
		post_content longtext NOT NULL,
		embeddings longtext NOT NULL,
		embedding_model VARCHAR(255) NOT NULL DEFAULT "",
		token_count int(11) NOT NULL DEFAULT 0,
		post_status VARCHAR(255) NOT NULL DEFAULT "scheduled",
        storage VARCHAR(255) NOT NULL DEFAULT "WordPress",
		PRIMARY KEY (id),
		FULLTEXT KEY content_search (post_title,post_content)
		) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;';

		dbDelta( $sql );
		update_option( $this->table_name . '_db_version', $this->version );
	}

	/**
	 * Check if the table exists.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function table_exists() {
		global $wpdb;
		$table = sanitize_text_field( $this->table_name );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Get columns and formats.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return [
			'date'            => '%s',
			'modified'        => '%s',
			'post_id'         => '%s',
			'post_title'      => '%s',
			'post_content'    => '%s',
			'embeddings'      => '%s',
			'embedding_model' => '%s',
			'token_count'     => '%d',
			'post_status'     => '%s',
			'storage'         => '%s',
		];
	}

	/**
	 * Get default column values.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_column_defaults() {
		return [
			'date'            => gmdate( 'Y-m-d H:i:s' ),
			'modified'        => gmdate( 'Y-m-d H:i:s' ),
			'post_id'         => '',
			'post_title'      => '',
			'post_content'    => '',
			'embeddings'      => '',
			'embedding_model' => '',
			'token_count'     => 0,
			'post_status'     => 'scheduled',
			'storage'         => 'WordPress',
		];
	}

	/**
	 * Get a row by ID.
	 * 
	 * @since 1.3.0
	 * 
	 * @param int $id The row ID.
	 * 
	 * @return object{
	 *     id: string,
	 *     date: string,
	 *     modified: string,
	 *     post_id: string,
	 *     post_title: string,
	 *     post_content: string,
	 *     embeddings: string,
	 *     token_count: string,
	 *     post_status: string,
	 *     storage: string
	 * }
	 */
	public function get( $id ) {
		global $wpdb;

		$cache = $this->get_cache( 'entry_' . $id );

		if ( false !== $cache ) {
			return $cache;
		}

		$result = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table_name, $id ) );

		$this->set_cache( 'entry_' . $id, $result );

		return $result;
	}

	/**
	 * Insert a new row.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $data The data to insert.
	 *
	 * @return int
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$column_formats  = $this->get_columns();
		$column_defaults = $this->get_column_defaults();

		$data = wp_parse_args( $data, $column_defaults );
		$data = array_intersect_key( $data, $column_formats );

		$wpdb->insert( $this->table_name, $data, $column_formats );

		$this->delete_cache( 'entries' );
		$this->delete_cache( 'entries_count' );
		$this->delete_cache( 'total_tokens' );
		$this->delete_cache( 'chunk_counts' );
		$this->delete_cache( 'cached_embeddings' );

		return $wpdb->insert_id;
	}

	/**
	 * Update a row.
	 *
	 * @since 1.2.0
	 *
	 * @param int                  $id The row ID.
	 * @param array<string, mixed> $data The data to update.
	 *
	 * @return int
	 */
	public function update( int $id, array $data ): int {
		global $wpdb;

		$column_formats  = $this->get_columns();
		$column_defaults = $this->get_column_defaults();

		$data = array_intersect_key( $data, $column_formats );

		$rows_affected = $wpdb->update( $this->table_name, $data, [ 'id' => $id ], $column_formats, [ '%d' ] );

		$this->delete_cache( 'entry_' . $id );
		$this->delete_cache( 'entries_processed' );
		$this->delete_cache( 'total_tokens' );
		$this->delete_cache( 'cached_embeddings' );

		return $rows_affected;
	}

	/**
	 * Delete rows by post ID.
	 * 
	 * @since 1.2.0
	 * 
	 * @param int $post_id The post ID.
	 * 
	 * @return int
	 */
	public function delete_by_post_id( $post_id ) {
		global $wpdb;
		Ingestion_Queue::instance()->cancel( (int) $post_id );

		$rows_affected = $wpdb->delete( $this->table_name, [ 'post_id' => $post_id ], [ '%d' ] );

		$this->delete_cache( 'entries' );
		$this->delete_cache( 'entries_processed' );
		$this->delete_cache( 'entries_count' );
		$this->delete_cache( 'total_tokens' );
		$this->delete_cache( 'chunk_counts' );
		$this->delete_cache( 'cached_embeddings' );

		return $rows_affected;
	}

	/**
	 * Get all rows by status.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status The status.
	 * @param int    $limit The limit.
	 *
	 * @return array<object{
	 *     id: string,
	 *     date: string,
	 *     modified: string,
	 *     post_id: string,
	 *     post_title: string,
	 *     post_content: string,
	 *     embeddings: string,
	 *     token_count: string,
	 *     post_status: string,
	 *     storage: string
	 * }>
	 */
	public function get_by_status( string $status, int $limit = 500 ): array {
		global $wpdb;

		$cache = $this->get_cache( 'entries_' . $status );

		if ( is_array( $cache ) ) {
			return $cache;
		}

		$results = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_status = %s LIMIT %d', $this->table_name, $status, $limit ) );

		if ( 'scheduled' !== $status ) {
			$this->set_cache( 'entries_' . $status, $results );
		}

		return $results;
	}

	/**
	 * Get all rows by storage.
	 *
	 * @since 1.2.0
	 *
	 * @param string $storage The storage.
	 * @param int    $limit The limit.
	 *
	 * @return array<object{
	 *     id: string,
	 *     date: string,
	 *     modified: string,
	 *     post_id: string,
	 *     post_title: string,
	 *     post_content: string,
	 *     embeddings: string,
	 *     token_count: string,
	 *     post_status: string,
	 *     storage: string
	 * }>
	 */
	public function get_by_storage( string $storage, int $limit = 100 ): array {
		global $wpdb;
		$results = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE storage = %s LIMIT %d', $this->table_name, $storage, $limit ) );
		return $results;
	}

	/**
	 * Get processed rows whose vectors still live only in this table.
	 *
	 * Only processed rows have an embedding to migrate; scheduled ones are
	 * sent to Qdrant when they are processed. Rows with no vector at all
	 * (a hosted export can omit it) have nothing to move and are left out,
	 * so they never count as pending or as moved.
	 *
	 * @since 2.0.5
	 *
	 * @param int $limit The limit.
	 *
	 * @return array<object{
	 *     id: string,
	 *     post_id: string,
	 *     post_title: string,
	 *     post_content: string,
	 *     embeddings: string,
	 *     token_count: string,
	 *     storage: string
	 * }>
	 */
	public function get_unmigrated( int $limit = 100 ): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE storage = %s AND post_status = %s AND embeddings NOT IN ('', '[]', 'null') ORDER BY id ASC LIMIT %d", $this->table_name, 'WordPress', 'processed', $limit ) );
	}

	/**
	 * Count processed rows whose vectors still live only in this table; see get_unmigrated().
	 *
	 * @since 2.0.5
	 *
	 * @return int|false False when the count failed.
	 */
	public function get_unmigrated_count() {
		global $wpdb;

		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE storage = %s AND post_status = %s AND embeddings NOT IN ('', '[]', 'null')", $this->table_name, 'WordPress', 'processed' ) );

		return null === $count ? false : (int) $count;
	}

	/**
	 * Count rows held in a given storage backend.
	 *
	 * @param string $storage Storage backend (e.g. WordPress|Qdrant).
	 *
	 * @return int
	 */
	public function get_count_by_storage( string $storage ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE storage = %s', $this->table_name, $storage ) );
	}

	/**
	 * Get embeddings with pagination.
	 * 
	 * @param int $offset The offset for pagination.
	 * @param int $limit  The limit of results to return.
	 * 
	 * @return array<object{
	 *     id: string,
	 *     embeddings: string,
	 *     token_count: string
	 * }>
	 */
	public function get_embeddings( $offset, $limit = 50 ) {
		$cache_key = 'hyve_embeddings_' . $offset . '_' . $limit;
		$cache     = $this->get_cache( $cache_key );

		if ( false !== $cache ) {
			return $cache;
		}

		global $wpdb;
		$posts = $wpdb->get_results( $wpdb->prepare( 'SELECT id, embeddings, token_count FROM %i WHERE post_status = %s LIMIT %d OFFSET %d', $this->table_name, 'processed', $limit, $offset ) );
		
		if ( empty( $posts ) ) {
			return [];
		}

		$cached_embeddings = $this->get_cache( 'cached_embeddings' );
		if ( false === $cached_embeddings ) {
			$cached_embeddings = [];
		}
		$cached_embeddings[] = $cache_key;

		$this->set_cache( $cache_key, $posts );
		$this->set_cache( 'cached_embeddings', $cached_embeddings );

		return $posts;
	}

	/**
	 * Keyword search over processed chunks: the terms the question shares
	 * with a chunk, whatever its vector score. Word scripts go through the
	 * FULLTEXT index (each term as a prefix, so `morpheus8` finds
	 * `Morpheus8`); scripts without word boundaries (Thai, CJK) are matched
	 * as substrings instead, since the index tokenizes those as whole runs.
	 * Words with combining marks also use substrings (FULLTEXT can split
	 * at vowel signs and viramas within a word). When no word reaches the
	 * index at all, two-character Arabic, Hebrew and Hangul words (`سن من`)
	 * are matched as substrings too; alongside indexed terms they would
	 * outrank them, since index scores scale with the corpus and a
	 * substring hit does not.
	 *
	 * @since 2.1.0
	 *
	 * @param string $query The visitor's question.
	 * @param int    $limit Most matches to return.
	 *
	 * @return array<object{id: string, post_id: string, post_title: string, post_content: string, token_count: string, score: string}>|null Best first; null when the query failed.
	 */
	public function lexical_search( string $query, int $limit = 20 ): ?array {
		$terms    = self::query_terms( $query );
		$segments = self::query_segments( $query );

		if ( empty( $terms ) ) {
			$segments = array_values( array_unique( array_merge( $segments, self::query_short_words( $query ) ) ) );
		}

		if ( empty( $terms ) && empty( $segments ) ) {
			return [];
		}

		global $wpdb;

		$score    = [];
		$bindings = [];

		if ( ! empty( $terms ) ) {
			$score[]    = 'MATCH( post_title, post_content ) AGAINST( %s IN BOOLEAN MODE )';
			$bindings[] = implode( ' ', array_map( fn( $term ) => $term . '*', $terms ) );
		}

		foreach ( $segments as $segment ) {
			// A title hit counts double: proper nouns live there.
			$score[]    = '( CASE WHEN post_title LIKE %s THEN 2 ELSE 0 END ) + ( CASE WHEN post_content LIKE %s THEN 1 ELSE 0 END )';
			$like       = '%' . $wpdb->esc_like( $segment ) . '%';
			$bindings[] = $like;
			$bindings[] = $like;
		}

		$bindings[] = $this->table_name;
		$bindings[] = 'processed';
		$bindings[] = $limit;

		$sql = 'SELECT id, post_id, post_title, post_content, token_count, ( ' . implode( ' + ', $score ) . ' ) AS score FROM %i WHERE post_status = %s HAVING score > 0 ORDER BY score DESC, id ASC LIMIT %d';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the score clause and its bindings are built together above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$bindings ) );

		// A failed query (a missing FULLTEXT index, say) is not "no matches".
		return '' === $wpdb->last_error ? $rows : null;
	}

	/**
	 * The question's words for the FULLTEXT index: letters, digits and marks,
	 * at least three characters (InnoDB indexes nothing shorter), at most
	 * ten of them by default. A Latin word carrying marks also adds its mark-free form,
	 * after the whole words, so decomposed input (`gia` + U+0301 from a
	 * Vietnamese keyboard) still reaches precomposed `giá` through the
	 * collation. Other scripts keep their marks: they belong to the word.
	 *
	 * @param string   $query The visitor's question.
	 * @param int|null $limit Most terms; null for all.
	 *
	 * @return array<int, string>
	 */
	public static function query_terms( string $query, ?int $limit = 10 ): array {
		$words = preg_split( '/[^\p{L}\p{N}\p{M}]+/u', mb_strtolower( $query ), -1, PREG_SPLIT_NO_EMPTY );
		$terms = [];
		$bare  = [];

		if ( false === $words ) {
			return [];
		}

		foreach ( $words as $word ) {
			if ( mb_strlen( $word ) < 3 || 1 === preg_match( '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]+$/u', $word ) ) {
				continue;
			}

			$terms[ $word ] = $word;

			if ( 1 === preg_match( '/^[\p{Latin}\p{N}\p{M}]*\p{M}[\p{Latin}\p{N}\p{M}]*$/u', $word ) ) {
				$stripped = (string) preg_replace( '/\p{M}+/u', '', $word );

				if ( mb_strlen( $stripped ) >= 3 ) {
					$bare[ $stripped ] = $stripped;
				}
			}
		}

		return array_slice( array_values( $terms + $bare ), 0, $limit );
	}

	/**
	 * Words containing combining marks and runs from scripts without word
	 * boundaries, matched as substrings. At least two characters, at most
	 * five segments by default. A marked word must start with a letter or digit.
	 *
	 * @param string   $query The visitor's question.
	 * @param int|null $limit Most segments; null for all.
	 *
	 * @return array<int, string>
	 */
	public static function query_segments( string $query, ?int $limit = 5 ): array {
		preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]{2,}/u', $query, $matches );
		preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}]*/u', $query, $words );

		foreach ( $words[0] as $word ) {
			if ( 1 === preg_match( '/\p{M}/u', $word ) ) {
				$matches[0][] = $word;
			}
		}

		return array_slice( array_values( array_unique( $matches[0] ) ), 0, $limit );
	}

	/**
	 * Short words in scripts where those are content words below the
	 * index's three-character minimum: two letters of Arabic or Hebrew
	 * (`سن من`), one or two Hangul syllables (`내 집`, each syllable a
	 * whole morpheme). Latin and Cyrillic two-letter words are stopwords
	 * and stay out, as do single Arabic and Hebrew letters and lone jamo.
	 * At most five by default.
	 *
	 * @param string   $query The visitor's question.
	 * @param int|null $limit Most words; null for all.
	 *
	 * @return array<int, string>
	 */
	public static function query_short_words( string $query, ?int $limit = 5 ): array {
		preg_match_all( '/(?<![\p{L}\p{N}\p{M}])(?:(?:(?=\p{L})[\p{Arabic}\p{Hebrew}\x{AC00}-\x{D7A3}]){2}|[\x{AC00}-\x{D7A3}])(?![\p{L}\p{N}\p{M}])/u', $query, $matches );

		return array_slice( array_values( array_unique( $matches[0] ) ), 0, $limit );
	}

	/**
	 * A chunk row's source, title and text, read live (no cache): chat uses
	 * it so a removed or withdrawn chunk is never served.
	 *
	 * @param int $id The row ID.
	 *
	 * @return array{post_id: string, post_title: string, post_content: string}|null
	 */
	public function get_chunk( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_id, post_title, post_content FROM %i WHERE id = %d', $this->table_name, $id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return [
			'post_id'      => (string) ( $row['post_id'] ?? '' ),
			'post_title'   => (string) ( $row['post_title'] ?? '' ),
			'post_content' => (string) ( $row['post_content'] ?? '' ),
		];
	}

	/**
	 * Get post data by ID.
	 * 
	 * @param int $id The row ID.
	 * 
	 * @return array{post_title: string, post_content: string}|null
	 */
	public function get_post_data( $id ) {
		$cache_key = 'hyve_post_data_' . $id;
		$cache     = $this->get_cache( $cache_key );

		if ( false !== $cache ) {
			return $cache;
		}

		global $wpdb;
		$post = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_content FROM %i WHERE id = %d', $this->table_name, $id ), ARRAY_A );

		if ( empty( $post ) ) {
			return null;
		}

		$this->set_cache( $cache_key, $post );

		return $post;
	}

	/**
	 * Get the source post ID for a chunk row.
	 *
	 * @since 1.4.2
	 *
	 * @param int $id Row ID in the table.
	 *
	 * @return string|null Source post ID, or null if the row does not exist.
	 */
	public function get_post_id( $id ) {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE id = %d', $this->table_name, $id ) );
	}

	/**
	 * Mark uploaded rows as stored in Qdrant, only while the connection and
	 * cluster they were uploaded to are still the current ones. One
	 * statement, so a reconnect that resets storage cannot land between the
	 * check and the write.
	 *
	 * @since 2.1.0
	 *
	 * @param array<int> $ids        Row IDs.
	 * @param string     $connection Connection ID the upload ran on.
	 * @param string     $target     Cluster the upload went to (Qdrant_API::client_target()).
	 *
	 * @return int Rows marked.
	 */
	public function mark_uploaded( array $ids, string $connection, string $target ): int {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( empty( $ids ) ) {
			return 0;
		}

		$list   = implode( ',', $ids );
		$marked = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET storage = %s WHERE storage = %s AND id IN ($list) AND ", $this->table_name, 'Qdrant', 'WordPress' ) . $this->qdrant_current( $connection, $target ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Integer IDs; the condition is prepared.

		foreach ( $ids as $id ) {
			$this->delete_cache( 'entry_' . $id );
		}
		$this->delete_cache( 'entries' );
		$this->delete_cache( 'entries_processed' );
		$this->delete_cache( 'total_tokens' );
		$this->delete_cache( 'cached_embeddings' );

		return $marked;
	}

	/**
	 * SQL storage value for rows uploaded on a connection: Qdrant while that
	 * connection and cluster are current, else WordPress, so a migration
	 * uploads them to the current one.
	 *
	 * @since 2.1.0
	 *
	 * @param string $connection Connection ID the upload ran on.
	 * @param string $target     Cluster the upload went to.
	 *
	 * @return string
	 */
	public function qdrant_storage_sql( string $connection, string $target ): string {
		return 'IF( ' . $this->qdrant_current( $connection, $target ) . ", 'Qdrant', 'WordPress' )";
	}

	/**
	 * SQL condition: the Qdrant connection is this one and the recorded
	 * cluster is this one. A connection made before clusters were recorded
	 * has none, which matches.
	 *
	 * @param string $connection Connection ID.
	 * @param string $target     Cluster.
	 *
	 * @return string
	 */
	private function qdrant_current( string $connection, string $target ): string {
		global $wpdb;

		return (string) $wpdb->prepare(
			'( %s <> %s AND EXISTS ( SELECT 1 FROM %i WHERE option_name = %s AND option_value = %s ) AND NOT EXISTS ( SELECT 1 FROM %i WHERE option_name = %s AND option_value <> %s ) )',
			$connection,
			'',
			$wpdb->options,
			Qdrant_API::CONNECTION,
			$connection,
			$wpdb->options,
			Qdrant_API::TARGET,
			$target
		);
	}

	/**
	 * Text of the processed and staged chunks of some sources. Staged rows
	 * count: an import reveals them in Qdrant before promoting them here.
	 *
	 * @since 2.1.0
	 *
	 * @param array<mixed> $post_ids Source IDs as stored in Qdrant payloads.
	 *
	 * @return array<object{post_id: string, post_content: string}>
	 */
	public function get_chunk_contents( array $post_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );

		if ( empty( $ids ) ) {
			return [];
		}

		$list = implode( ',', $ids );

		return $wpdb->get_results( $wpdb->prepare( "SELECT post_id, post_content FROM %i WHERE post_status IN ( %s, %s ) AND post_id IN ($list)", $this->table_name, 'processed', 'staging' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer IDs.
	}

	/**
	 * Get the processed chunks of a source post.
	 *
	 * Used to pin the visitor's current page into the chat context. Rows stay
	 * in this table in both storage backends (Qdrant only holds the vectors),
	 * so this works regardless of where embeddings live.
	 *
	 * @since 1.5.0
	 *
	 * @param int $post_id The source post ID.
	 * @param int $limit   Maximum chunks to return.
	 *
	 * @return array<object{post_title: string, post_content: string, token_count: string}>
	 */
	public function get_chunks_by_post_id( $post_id, $limit = 20 ) {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT post_title, post_content, token_count FROM %i WHERE post_id = %d AND post_status = %s ORDER BY id ASC LIMIT %d', $this->table_name, $post_id, 'processed', $limit ) );
	}

	/**
	 * Update storage of all rows.
	 * 
	 * @since 1.3.0
	 * 
	 * @param string $to   The storage.
	 * @param string $from The storage.
	 * 
	 * @return int|false Rows changed, or false on a database error.
	 */
	public function update_storage( $to, $from ) {
		global $wpdb;
		$updated = $wpdb->update( $this->table_name, [ 'storage' => $to ], [ 'storage' => $from ], [ '%s' ], [ '%s' ] );
		$this->delete_cache( 'entries' );
		$this->delete_cache( 'entries_processed' );
		$this->delete_cache( 'cached_embeddings' );
		return $updated;
	}

	/**
	 * Get Posts over limit.
	 * 
	 * @since 1.3.0
	 * 
	 * @return array<integer>
	 */
	public function get_posts_over_limit() {
		$limit = apply_filters( 'hyve_chunks_limit', 500 );

		global $wpdb;
		$posts = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_status <> %s ORDER BY id DESC LIMIT %d, %d', $this->table_name, 'staging', $limit, $this->get_count() ) );

		if ( ! $posts ) {
			return [];
		}

		$posts = wp_list_pluck( $posts, 'post_id' );
		$posts = array_unique( $posts );

		return $posts;
	}

	/**
	 * Add Post to queue.
	 * 
	 * @since 1.3.1
	 * 
	 * @param int    $post_id The post ID.
	 * @param string $action The action.
	 * 
	 * @return true|\WP_Error
	 * @throws \Exception If Qdrant API fails.
	 */
	public function add_post( $post_id, $action = 'add' ) {
		// Stamped with the start time so an add interrupted before the matching
		// delete below leaves a flag that can be aged out instead of sticking.
		update_post_meta( $post_id, '_hyve_post_processing', time() );

		$content = $this->post_source_content( (int) $post_id );

		$result = $this->ingest_document(
			[
				'title'   => get_the_title( $post_id ),
				'content' => $content,
			],
			[
				'action'             => 'update' === $action ? 'update' : 'add',
				'override'           => 'override' === $action,
				'post_id'            => $post_id,
				'create'             => false,
				'persist_moderation' => true,
				'retry_async'        => 'update' === $action,
			]
		);

		delete_post_meta( $post_id, '_hyve_post_processing' );

		return $result;
	}

	/**
	 * Ingest a document into the knowledge base.
	 *
	 * Shared pipeline for every data source (posts, custom data, links and
	 * sitemap entries): tokenize -> moderate -> (replace old chunks on update)
	 * -> insert chunk rows -> embed. The only things that vary between sources
	 * are how the owning post is resolved and what extra meta it carries, both
	 * expressed through `$args`.
	 *
	 * @since 1.4.0
	 *
	 * @param array<string, mixed> $doc  The document, with `title` and `content` keys.
	 * @param array<string, mixed> $args {
	 *     Optional. Ingestion options.
	 *
	 *     @type string               $action             'add' or 'update'. Default 'add'.
	 *     @type bool                 $override           Skip the moderation gate. Default false.
	 *     @type int|null             $post_id            Existing post to attach chunks to. Required
	 *                                                    for the posts source and for any update.
	 *     @type bool                 $create             Create (add) or update a managed `hyve_docs`
	 *                                                    post. False for the posts source, where the
	 *                                                    WP post already exists and is left untouched.
	 *                                                    Default false.
	 *     @type string               $post_type          Post type to create when `create` is true.
	 *                                                    Default 'hyve_docs'.
	 *     @type array<string, mixed> $meta               Extra post meta to set on success.
	 *     @type bool                 $persist_moderation Store/clear `_hyve_moderation_*` meta on
	 *                                                    `post_id`. Default false.
	 *     @type bool                 $retry_async        Retry a failed embedding in the background
	 *                                                    via cron. When false, failures are terminal
	 *                                                    and recorded for immediate, synchronous
	 *                                                    surfacing to the caller. Default true.
	 * }
	 *
	 * @return true|\WP_Error
	 * @throws \Exception If Qdrant API fails.
	 */
	public function ingest_document( $doc, $args = [] ) {
		$result  = $this->run_ingest( $doc, $args );
		$post_id = (int) ( $args['post_id'] ?? 0 );

		// The row reports the latest attempt. Moderation has its own meta, and
		// a busy or unpublished source is not a failure.
		if ( is_wp_error( $result ) ) {
			if ( in_array( $result->get_error_code(), [ 'content_failed_moderation', 'ingestion_in_progress', 'source_not_public' ], true ) ) {
				delete_post_meta( $post_id, '_hyve_processing_error' );
			} else {
				$this->record_processing_error( $post_id, $result, false );
			}
		} elseif ( $post_id && ! Ingestion_Queue::instance()->is_active( $post_id ) ) {
			// Indexed synchronously: an older background verdict no longer applies.
			delete_post_meta( $post_id, '_hyve_ingestion' );
		}

		return $result;
	}

	/**
	 * Run the ingest pipeline. Failures return without recording; the caller
	 * records them.
	 *
	 * @param array<string, mixed> $doc  The document, with `title` and `content` keys.
	 * @param array<string, mixed> $args Ingestion options (see ingest_document()).
	 *
	 * @return true|\WP_Error
	 * @throws \Exception If Qdrant API fails.
	 */
	private function run_ingest( array $doc, array $args ) {
		// No extractable text (media-only content, empty page, a body that is
		// only a shortcode): refuse up front so nothing is queued or marked as
		// added in either mode.
		if ( '' === Tokenizer::html_to_text( (string) ( $doc['content'] ?? '' ) ) ) {
			return new \WP_Error( 'empty_content', __( 'There is no text content to index.', 'hyve-lite' ) );
		}

		// Only published and private posts are indexed; withdrawal removes the rest.
		if ( empty( $args['create'] ) && ! empty( $args['post_id'] ) && ! self::may_index( (int) $args['post_id'] ) ) {
			return new \WP_Error( 'source_not_public', __( 'Only published or private content can be added to the knowledge base.', 'hyve-lite' ) );
		}

		// Connect mode ships the whole document to the platform, which chunks,
		// moderates, embeds, and stores it. No local chunking/embedding/rows.
		if ( Hyve_Connect::is_active() ) {
			return $this->ingest_document_connect( $doc, $args );
		}

		$action             = $args['action'] ?? 'add';
		$override           = ! empty( $args['override'] );
		$create             = ! empty( $args['create'] );
		$post_id            = $args['post_id'] ?? null;
		$post_type          = $args['post_type'] ?? 'hyve_docs';
		$extra_meta         = $args['meta'] ?? [];
		$persist_moderation = ! empty( $args['persist_moderation'] );
		$allow_retry        = $args['retry_async'] ?? true;

		try {
			$data = Tokenizer::tokenize(
				[
					'ID'      => $post_id,
					'title'   => $doc['title'],
					'content' => $doc['content'],
				]
			);
		} catch ( \Exception $e ) {
			// The vocabulary could not be loaded; an error, not a crashed request.
			return new \WP_Error(
				'tokenizer_unavailable',
				sprintf(
					// translators: %s: the reason the tokenizer could not start.
					__( 'The content could not be tokenized: %s', 'hyve-lite' ),
					$e->getMessage()
				)
			);
		}

		$chunks = array_column( $data, 'post_content' );
		$queued = Ingestion_Queue::instance();
		if ( $queued->is_active( (int) $post_id ) ) {
			return $queued->enqueue( $doc, $args, $data );
		}
		if ( count( $data ) > max( 1, (int) apply_filters( 'hyve_sync_ingestion_chunks', 5 ) ) ) {
			return $queued->enqueue( $doc, $args, $data );
		}
		// Only reuse the per-post moderation cache for an existing WP post
		// (the posts source). Freshly submitted content is always re-moderated.
		$moderation = OpenAI::instance()->moderate_chunks( $chunks, $persist_moderation ? $post_id : null );

		if ( is_wp_error( $moderation ) ) {
			if ( 'rate_limit_exceeded' === $moderation->get_error_code() ) {
				return $queued->enqueue( $doc, $args, $data );
			}
			return $moderation;
		}

		if ( true !== $moderation && ! $override ) {
			if ( $persist_moderation && $post_id ) {
				update_post_meta( $post_id, '_hyve_moderation_failed', 1 );
				update_post_meta( $post_id, '_hyve_moderation_review', $moderation );
			}

			return new \WP_Error(
				'content_failed_moderation',
				__( 'The content failed the moderation check.', 'hyve-lite' ),
				[ 'review' => $moderation ]
			);
		}

		// Resolve the owning post. Moderation has passed, so creating/updating a
		// managed post here cannot leave an orphan behind on rejection.
		if ( 'update' === $action ) {
			if ( Qdrant_API::is_active() ) {
				try {
					$delete_result = Qdrant_API::instance()->delete_point( $post_id );

					if ( is_wp_error( $delete_result ) || ! $delete_result ) {
						throw new \Exception( is_wp_error( $delete_result ) ? $delete_result->get_error_message() : __( 'Failed to delete the entry from Qdrant. Please try again or check your Qdrant connection.', 'hyve-lite' ) );
					}
				} catch ( \Exception $e ) {
					return new \WP_Error( 'qdrant_error', $e->getMessage() );
				}
			}

			$this->delete_by_post_id( $post_id );

			if ( $create ) {
				$updated = wp_update_post(
					[
						'ID'           => $post_id,
						'post_title'   => $doc['title'],
						'post_content' => $doc['content'],
					]
				);

				if ( ! $updated ) {
					return new \WP_Error( 'failed_update_post', __( 'Failed to update post.', 'hyve-lite' ) );
				}
			}
		} elseif ( $create ) {
			$post_id = wp_insert_post(
				[
					'post_title'   => $doc['title'],
					'post_content' => $doc['content'],
					'post_status'  => 'publish',
					'post_type'    => $post_type,
				]
			);

			if ( ! $post_id ) {
				return new \WP_Error( 'failed_insert_post', __( 'Failed to add post.', 'hyve-lite' ) );
			}
		}

		$processing_error = null;

		foreach ( $data as $datum ) {
			$datum['post_id'] = $post_id;

			$id     = $this->insert( $datum );
			$result = $this->process_post( $id, $allow_retry );

			if ( is_wp_error( $result ) && null === $processing_error ) {
				$processing_error = $result;
			}
		}

		update_post_meta( $post_id, '_hyve_added', 1 );

		foreach ( $extra_meta as $meta_key => $meta_value ) {
			update_post_meta( $post_id, $meta_key, $meta_value );
		}

		// When retries are disabled a chunk failure is terminal, so record the
		// reason against the post. This also restores the error if a later
		// chunk's success cleared it mid-loop, keeping the surfaced reason honest.
		if ( ! $allow_retry && null !== $processing_error ) {
			$this->record_processing_error( $post_id, $processing_error, false );
		}

		if ( $persist_moderation ) {
			delete_post_meta( $post_id, '_hyve_moderation_failed' );
			delete_post_meta( $post_id, '_hyve_moderation_review' );
			delete_post_meta( $post_id, '_hyve_needs_update' );
			$this->delete_cache( 'cached_embeddings' );
		}

		return true;
	}

	/**
	 * Ingest a document via Hyve Connect.
	 *
	 * The hosted counterpart to the local pipeline: the whole document goes to
	 * `hyve-kb upsert` (the platform chunks/moderates/embeds/stores), and the
	 * post keeps the same `_hyve_*` bookkeeping the KB listing already reads, so
	 * both modes look identical in the UI. No local chunk rows or vectors.
	 *
	 * @param array<string, mixed> $doc  The document, with `title` and `content`.
	 * @param array<string, mixed> $args Ingestion options (see ingest_document()).
	 *
	 * @return true|\WP_Error
	 */
	private function ingest_document_connect( $doc, $args ) {
		$action             = $args['action'] ?? 'add';
		$create             = ! empty( $args['create'] );
		$post_id            = $args['post_id'] ?? null;
		$post_type          = $args['post_type'] ?? 'hyve_docs';
		$extra_meta         = $args['meta'] ?? [];
		$persist_moderation = ! empty( $args['persist_moderation'] );

		// Resolve the owning post. Managed sources (links, custom text, sitemap)
		// create/update a hyve_docs post; the posts source already has one. A
		// source created here that the platform then rejects is cleaned up so no
		// orphan is left behind, mirroring the local path's moderate-then-create.
		$created_here = false;

		if ( 'update' === $action && $create && $post_id ) {
			$updated = wp_update_post(
				[
					'ID'           => $post_id,
					'post_title'   => $doc['title'],
					'post_content' => $doc['content'],
				]
			);

			if ( ! $updated ) {
				return new \WP_Error( 'failed_update_post', __( 'Failed to update post.', 'hyve-lite' ) );
			}
		} elseif ( $create ) {
			$post_id = wp_insert_post(
				[
					'post_title'   => $doc['title'],
					'post_content' => $doc['content'],
					'post_status'  => 'publish',
					'post_type'    => $post_type,
				]
			);

			if ( ! $post_id ) {
				return new \WP_Error( 'failed_insert_post', __( 'Failed to insert post.', 'hyve-lite' ) );
			}

			$created_here = true;
		}

		if ( ! $post_id ) {
			return new \WP_Error( 'missing_post', __( 'Missing post reference.', 'hyve-lite' ) );
		}

		// Only a flag already set is settled by this upload: one set while it
		// runs (an edit, or a late delete's requeue) asks for another.
		wp_cache_delete( (int) $post_id, 'post_meta' );
		$flagged = '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true );

		$document = $this->connect_document( (int) $post_id, $doc );
		$result   = Hyve_Connect::instance()->kb_upsert( [ $document ] );

		if ( is_wp_error( $result ) ) {
			if ( $created_here ) {
				wp_delete_post( $post_id, true );
			}

			return $result;
		}

		$status = isset( $result['results'][0] ) && is_array( $result['results'][0] ) ? $result['results'][0] : [];
		$state  = $status['status'] ?? 'failed';

		// Did not fit the plan's remaining budget (the platform skips instead
		// of refusing); surface it as the usual limit message.
		if ( 'skipped' === $state ) {
			if ( $created_here ) {
				wp_delete_post( $post_id, true );
			} else {
				delete_post_meta( $post_id, '_hyve_needs_update' );
				$this->connect_forget_sync( (int) $post_id );

				$status = $this->connect_sync_status();

				if ( empty( $status['in_progress'] ) && empty( $status['blocked'] ) ) {
					$this->connect_start_sync();
				}
			}

			return new \WP_Error(
				'hyve_connect_quota_exceeded',
				__( 'You have reached your Hyve Connect limit for now. Upgrade your plan for more.', 'hyve-lite' )
			);
		}

		if ( 'stored' !== $state ) {
			$review = $this->connect_moderation_review( $status );

			// A real post keeps its moderation meta for the listing; an orphan
			// created here for a rejected managed source is removed instead.
			// On a retained rejection the platform kept the previously-synced
			// copy, and the synced hash from that sync already describes it.
			if ( 'rejected' === $state && $persist_moderation && ! $created_here ) {
				update_post_meta( $post_id, '_hyve_moderation_failed', 1 );
				update_post_meta( $post_id, '_hyve_moderation_review', $review );
			}

			if ( $created_here ) {
				wp_delete_post( $post_id, true );
			}

			if ( 'rejected' === $state ) {
				return new \WP_Error(
					'content_failed_moderation',
					__( 'The content failed moderation policies.', 'hyve-lite' ),
					[ 'review' => $review ]
				);
			}

			return new \WP_Error( 'connect_index_failed', __( 'Hyve Connect could not index this content.', 'hyve-lite' ) );
		}

		// Unpublished while the upload ran: delete the late copy.
		if ( ! $created_here && ! self::source_is_public( (int) $post_id ) ) {
			$this->connect_delete_source( [ (int) $post_id ] );
			$this->requeue_restored( [ (int) $post_id ] );

			return new \WP_Error( 'source_not_public', __( 'Only published or private content can be added to the knowledge base.', 'hyve-lite' ) );
		}

		update_post_meta( $post_id, '_hyve_added', 1 );
		// Cleared here on success. ingest_document() also clears it when moderation rejects a retry.
		delete_post_meta( $post_id, '_hyve_processing_error' );
		// The synced hash marks the source as on the platform (so the sync job
		// skips it) and feeds cheap reconcile fingerprints.
		$this->connect_store_synced_hash( (int) $post_id, hash( 'sha256', (string) $document['content'] ) );

		foreach ( $extra_meta as $meta_key => $meta_value ) {
			update_post_meta( $post_id, $meta_key, $meta_value );
		}

		if ( $persist_moderation ) {
			delete_post_meta( $post_id, '_hyve_moderation_failed' );
			delete_post_meta( $post_id, '_hyve_moderation_review' );

			if ( $flagged ) {
				delete_post_meta( $post_id, '_hyve_needs_update' );
			}
		}

		Hyve_Connect::flush_stats();

		return true;
	}

	/**
	 * The text a post contributes to the knowledge base.
	 *
	 * Rendered rather than raw: `the_content` expands blocks and shortcodes, so
	 * a page-builder page yields its text instead of its markup. Rendered as a
	 * logged-out visitor, because the knowledge base answers anonymous visitors
	 * and a shortcode can hand a signed-in administrator more than the public
	 * sees: core's `[gallery]` returns the captions of a private post's images
	 * to anyone who passes `read_post`.
	 *
	 * Rendered inside the loop, because builders such as Elementor find the post
	 * through `get_the_ID()`; from REST or cron there is no current post, so
	 * they return the raw (for Elementor, empty) content.
	 *
	 * Every path that sends a post to Connect reads it from here, so the content
	 * the platform stores and the content its hash is computed from are the same
	 * string.
	 *
	 * @param int $post_id The post id.
	 *
	 * @return string
	 */
	private function post_source_content( int $post_id ): string {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		global $wp_query;

		$user        = get_current_user_id();
		$previous    = $GLOBALS['post'] ?? null;
		$in_the_loop = $wp_query instanceof \WP_Query && $wp_query->in_the_loop;

		wp_set_current_user( 0 );

		// As `the_post()` does; restored below.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->in_the_loop = true;
		}

		try {
			return (string) apply_filters( 'the_content', $post->post_content );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['post'] = $previous;

			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->in_the_loop = $in_the_loop;
			}

			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			}

			wp_set_current_user( $user );
		}
	}

	/**
	 * Build the contract-shaped document for a Hyve Connect upsert.
	 *
	 * @param int                  $post_id The owning post id (site-scoped source id).
	 * @param array<string, mixed> $doc     The document, with `title` and `content`.
	 *
	 * @return array<string, mixed>
	 */
	private function connect_document( $post_id, $doc ) {
		$url = get_permalink( $post_id );

		return [
			'id'      => $post_id,
			'type'    => $this->connect_source_type( $post_id ),
			'title'   => (string) $doc['title'],
			'url'     => $url ? $url : null,
			// The plugin extracts text; the platform chunks it. Structured
			// extraction keeps tables as "label | value" lines and headings on
			// their own line, so hosted retrieval sees the same clean text as
			// self-hosted (see Tokenizer::html_to_text()).
			'content' => Tokenizer::html_to_text( (string) $doc['content'] ),
		];
	}

	/**
	 * Map a WordPress post type to a Hyve Connect source type.
	 *
	 * @param int $post_id The post id.
	 *
	 * @return string One of post|page|product|doc.
	 */
	private function connect_source_type( $post_id ) {
		$map = [
			'page'      => 'page',
			'product'   => 'product',
			'hyve_docs' => 'doc',
		];

		$type = (string) get_post_type( $post_id );

		return $map[ $type ] ?? 'post';
	}

	/**
	 * Translate a platform `rejected` result's categories into the local
	 * `_hyve_moderation_review` shape (category => score).
	 *
	 * @param array<string, mixed> $status A single upsert result.
	 *
	 * @return array<string, float>
	 */
	private function connect_moderation_review( $status ) {
		$categories = isset( $status['moderation']['categories'] ) && is_array( $status['moderation']['categories'] )
			? $status['moderation']['categories']
			: [];

		$review = [];

		foreach ( $categories as $category ) {
			$review[ (string) $category ] = 1.0;
		}

		return $review;
	}

	/**
	 * Posts indexed locally but not yet pushed to Hyve Connect.
	 *
	 * These carry the KB bookkeeping meta (`_hyve_added`) but the platform does
	 * not yet hold them (no synced hash): the existing self-hosted content to
	 * sync on enable, or everything after an inactivity purge.
	 *
	 * @param int $limit Max posts to return (-1 for all).
	 *
	 * @return array<int> Post ids.
	 */
	public function connect_pending_posts( $limit = self::CONNECT_SYNC_BATCH ) {
		return $this->connect_source_ids(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
				[
					'key'     => '_hyve_connect_synced_hash',
					'compare' => 'NOT EXISTS',
				],
				// A source the platform rejected on moderation, or one that
				// failed to index (no text content), stays out of the pending
				// set so the batch never re-picks it forever.
				[
					'key'     => '_hyve_moderation_failed',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => '_hyve_processing_error',
					'compare' => 'NOT EXISTS',
				],
			],
			$limit,
			self::SOURCE_STATUSES
		);
	}

	/**
	 * How many sources still need pushing to Hyve Connect.
	 *
	 * @return int
	 */
	public function connect_pending_count() {
		return count( $this->connect_pending_posts( -1 ) );
	}

	/**
	 * Whether any source is currently believed to live on Hyve Connect.
	 *
	 * @return bool
	 */
	public function connect_has_synced() {
		return ! empty(
			$this->connect_source_ids(
				[
					[
						'key'     => '_hyve_connect_synced_hash',
						'compare' => 'EXISTS',
					],
				],
				1
			)
		);
	}

	/**
	 * Begin (or resume) pushing existing local content to Hyve Connect.
	 *
	 * Called when a site with indexed content switches into Connect mode, and by
	 * the purge auto-recovery path. Seeds the progress option and schedules the
	 * first cron run. With nothing pending it schedules nothing, and writes the
	 * status only to carry an outage probe for the update cron's edited pages.
	 *
	 * @param bool $probe Resuming after an outage: a rate-limit or maintenance
	 *                    answer pauses again at once while the probe lasts. It
	 *                    lasts one pause wait at most, and ends sooner on any
	 *                    other failure or a stored upload, on batch progress, or
	 *                    when the update cron finds nothing to send. Seeded in
	 *                    the same write that makes the job runnable.
	 *
	 * @return void
	 */
	public function connect_start_sync( $probe = false ) {
		$this->connect_clear_processing_errors();

		$pending     = $this->connect_pending_count();
		$probe_until = $probe ? time() + self::CONNECT_PAUSE_RESUME : 0;

		if ( 0 === $pending ) {
			if ( $probe ) {
				update_option( self::CONNECT_SYNC_OPTION, [ 'probe_until' => $probe_until ] );
			}
			return;
		}

		update_option(
			self::CONNECT_SYNC_OPTION,
			[
				'total'       => $pending,
				'current'     => 0,
				'in_progress' => true,
				'blocked'     => false,
				'message'     => '',
				'heartbeat'   => time(),
				'probe_until' => $probe_until,
			]
		);

		Hyve_Connect::flush_stats();
		wp_schedule_single_event( time(), self::CONNECT_SYNC_HOOK );
	}

	/**
	 * Durably queue posts for the to-Connect sync job in a single pass.
	 *
	 * Each post is marked as belonging to the Knowledge Base (`_hyve_added`)
	 * without a synced hash, which is exactly the pending state the sync drain
	 * looks for, and then the cron is kicked. Because the whole selection is
	 * persisted up front (rather than one REST call per post), a page refresh
	 * mid-add can no longer drop the items still waiting to be pushed.
	 *
	 * @param array<int> $post_ids Post ids to queue.
	 *
	 * @return int How many posts were newly queued.
	 */
	public function connect_enqueue_posts( $post_ids ) {
		$queued = 0;

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;

			if ( $post_id <= 0 || ! self::may_index( $post_id ) ) {
				continue;
			}

			// Already on the platform: nothing to push.
			if ( '' !== (string) get_post_meta( $post_id, '_hyve_connect_synced_hash', true ) ) {
				continue;
			}

			// A fresh queueing clears the terminal markers a previous interrupted
			// or rejected attempt may have left, so the source re-enters the
			// pending set instead of being skipped forever.
			delete_post_meta( $post_id, '_hyve_moderation_failed' );
			delete_post_meta( $post_id, '_hyve_moderation_review' );
			delete_post_meta( $post_id, '_hyve_processing_error' );
			delete_post_meta( $post_id, '_hyve_post_processing' );

			update_post_meta( $post_id, '_hyve_added', 1 );
			++$queued;
		}

		if ( 0 === $queued ) {
			return 0;
		}

		$status = $this->connect_sync_status();

		// Fold the new work into a run already in flight (e.g. a mode-switch
		// sync): bump its total and make sure a pass is queued to carry it. The
		// drain re-derives the pending set each pass, so it picks the posts up.
		if ( ! empty( $status['in_progress'] ) ) {
			// total tracks the whole job (done + still pending), not just what
			// is left, so the progress bar stays honest as new work folds in.
			$status['total']     = (int) ( $status['current'] ?? 0 ) + $this->connect_pending_count();
			$status['heartbeat'] = time();
			update_option( self::CONNECT_SYNC_OPTION, $status );
			Hyve_Connect::flush_stats();

			if ( ! wp_next_scheduled( self::CONNECT_SYNC_HOOK ) ) {
				wp_schedule_single_event( time(), self::CONNECT_SYNC_HOOK );
			}

			return $queued;
		}

		$this->connect_start_sync();

		return $queued;
	}

	/**
	 * Forget per-source processing errors so a new sync round re-attempts them.
	 *
	 * An error recorded before the switch to Connect comes from the local
	 * OpenAI pipeline (e.g. a bad key) and says nothing about whether the
	 * platform can index the source; left in place it would exclude the source
	 * from the pending set forever. An error recorded by a previous Connect
	 * round gets one fresh attempt per new round (switch, recovery, identity
	 * change), never a retry loop within the same round.
	 *
	 * @return void
	 */
	private function connect_clear_processing_errors() {
		$post_ids = $this->connect_source_ids(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
				[
					'key'     => '_hyve_processing_error',
					'compare' => 'EXISTS',
				],
			]
		);

		foreach ( $post_ids as $post_id ) {
			delete_post_meta( (int) $post_id, '_hyve_processing_error' );
		}
	}

	/**
	 * Cron handler: push one batch of pending sources to Hyve Connect.
	 *
	 * Builds whole documents from the posts we still hold (title + content) so a
	 * re-sync never depends on local chunk rows, upserts them, then marks each
	 * accepted source synced and drops its now-redundant local chunk rows (the
	 * platform owns the content in Connect mode). Reschedules until drained.
	 *
	 * @return void
	 */
	public function connect_run_sync() {
		if ( ! Hyve_Connect::is_active() ) {
			$this->connect_finish_sync();
			return;
		}

		$post_ids = $this->connect_pending_posts();

		if ( empty( $post_ids ) ) {
			$this->connect_finish_sync();
			return;
		}

		$documents = [];
		$empty     = 0;
		$flagged   = [];

		foreach ( $post_ids as $post_id ) {
			// The batch is about to read the source's current content, so its
			// re-index flag is lifted first: a flag found after the request was
			// set by an edit made meanwhile. Sources that stay pending get it back.
			if ( '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true ) ) {
				$flagged[] = (int) $post_id;
				delete_post_meta( $post_id, '_hyve_needs_update' );
			}

			// Keyed by post id so the success loop can recover each sent hash.
			$document = $this->connect_document(
				(int) $post_id,
				[
					'title'   => get_the_title( $post_id ),
					'content' => $this->post_source_content( (int) $post_id ),
				]
			);

			// No text to index (media-only content, empty page): terminal, the
			// platform has nothing to store and moderation rejects empty input.
			if ( '' === trim( (string) $document['content'] ) ) {
				$this->record_processing_error(
					(int) $post_id,
					new \WP_Error( 'connect_empty_content', __( 'There is no text content to index.', 'hyve-lite' ) ),
					false
				);
				++$empty;
				continue;
			}

			$documents[ (int) $post_id ] = $document;
		}

		if ( empty( $documents ) ) {
			$this->connect_advance_sync( $empty );
			return;
		}

		// Empty sources were failed above; only sent sources can stay pending.
		$flagged = array_values( array_intersect( $flagged, array_keys( $documents ) ) );
		$result  = Hyve_Connect::instance()->kb_upsert( $documents );

		// The request can take a minute; read the mode as it is now, not as this
		// process cached it before the call.
		wp_cache_delete( 'hyve_settings', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$live_settings = Main::get_settings();

		// Disconnected while the request ran: nothing here applies anymore.
		if ( Hyve_Connect::MODE_CONNECT !== ( $live_settings['ai_mode'] ?? '' ) ) {
			$this->connect_restore_flags( $flagged );
			$this->connect_finish_sync();
			return;
		}

		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();

			// Over the plan's storage/churn cap: retrying will not help until the
			// user upgrades or trims content, so stop and surface the block.
			if ( is_string( $error_code ) && false !== strpos( $error_code, 'quota_exceeded' ) ) {
				$data = $result->get_error_data();

				$this->connect_restore_flags( $flagged );
				$this->connect_block_sync(
					$result->get_error_message(),
					is_array( $data ) && isset( $data['quota'] ) && is_array( $data['quota'] ) ? $data['quota'] : []
				);
				return;
			}

			$failed = $this->connect_handle_sync_error( $result, array_keys( $documents ), $empty );
			$this->connect_restore_flags( array_diff( $flagged, $failed ) );
			return;
		}

		$status_by_id = [];

		foreach ( ( isset( $result['results'] ) && is_array( $result['results'] ) ? $result['results'] : [] ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$status_by_id[ (int) $row['id'] ] = $row;
			}
		}

		$handled      = 0;
		$storage_skip = false;

		foreach ( array_keys( $documents ) as $post_id ) {
			$row = $status_by_id[ (int) $post_id ] ?? [];
			// A document absent from the response is treated as failed, never
			// stored: assuming success would write a synced hash for content that
			// may not be on the platform, so it would never be re-pushed.
			$state = isset( $row['status'] ) ? $row['status'] : 'failed';

			// Did not fit the plan's remaining budget: stays pending for a
			// later batch, or the block below when nothing fits anymore.
			if ( 'skipped' === $state ) {
				$storage_skip = $storage_skip || 'storage' === ( $row['reason'] ?? '' );
				$this->connect_restore_flags( array_intersect( $flagged, [ $post_id ] ) );
				continue;
			}

			++$handled;

			// Either way the local chunk rows are redundant in Connect mode.
			$this->delete_by_post_id( $post_id );

			// Flag the rejection for the KB listing; a retained prior sync keeps
			// its existing hash, a brand-new rejected source stays unsynced.
			if ( 'rejected' === $state ) {
				update_post_meta( $post_id, '_hyve_moderation_failed', 1 );
				update_post_meta( $post_id, '_hyve_moderation_review', $this->connect_moderation_review( $row ) );

				continue;
			}

			// The platform could not index it (nothing extractable, provider
			// failure): surface the error and stop re-picking the source.
			if ( 'failed' === $state ) {
				$this->record_processing_error(
					$post_id,
					new \WP_Error( 'connect_index_failed', __( 'Hyve Connect could not index this content.', 'hyve-lite' ) ),
					false
				);

				continue;
			}

			// Withdrawn or removed while the upload ran: delete the late copy.
			if ( ! $this->connect_still_added( (int) $post_id ) ) {
				$this->connect_delete_source( [ (int) $post_id ] );
				$this->requeue_restored( [ (int) $post_id ] );

				continue;
			}

			// The synced hash marks the source as on the platform.
			$doc_content = isset( $documents[ (int) $post_id ]['content'] ) ? (string) $documents[ (int) $post_id ]['content'] : '';
			$this->connect_store_synced_hash( (int) $post_id, hash( 'sha256', $doc_content ) );
		}

		// The platform fills a batch greedily, so a batch where nothing fit
		// means nothing more will: same terminal state as a refused batch.
		// Empty-content sources handled locally still count as progress.
		if ( 0 === $handled && 0 === $empty ) {
			$storage = isset( $result['kb']['storage'] ) && is_array( $result['kb']['storage'] ) ? $result['kb']['storage'] : [];

			$this->connect_block_sync(
				$storage_skip
					? __( 'Knowledge base storage quota exceeded.', 'hyve-lite' )
					: __( 'Knowledge base indexing limit reached for this period.', 'hyve-lite' ),
				$storage_skip
					? [
						'kind'  => 'storage',
						'limit' => isset( $storage['limit'] ) ? (int) $storage['limit'] : 0,
						'used'  => isset( $storage['used'] ) ? (int) $storage['used'] : 0,
					]
					: [ 'kind' => 'indexing' ]
			);
			return;
		}

		$this->connect_advance_sync( $handled + $empty );
	}

	/**
	 * Bound retries for a failed batch without discarding sources or local rows.
	 *
	 * A validation failure that names documents fails only those. Anything the
	 * whole site shares (credentials, an outage that outlasts the retry budget)
	 * pauses the job with the sources still pending, like a plan block, so a
	 * backlog is never written off one batch at a time. Other 4xx responses are
	 * terminal for the batch. Synced markers stay untouched and failed sources
	 * stay in the manifest so a manual reconcile can recover them.
	 *
	 * @param \WP_Error $error       Batch error.
	 * @param int[]     $post_ids    Sources sent in the failed request, in request order.
	 * @param int       $empty_count Empty sources already handled in this pass.
	 *
	 * @return int[] Sources failed by this pass; the rest stay pending.
	 */
	private function connect_handle_sync_error( $error, $post_ids, $empty_count ) {
		$status   = $this->connect_sync_status();
		$attempts = (int) ( $status['attempts'] ?? 0 ) + 1;
		$data     = $error->get_error_data();
		$http     = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		$rejected = 422 === $http ? $this->connect_rejected_documents( $data['errors'] ?? [], $post_ids ) : [];

		if ( ! empty( $rejected ) ) {
			return $this->connect_fail_sources( array_keys( $rejected ), $error, $empty_count, $rejected );
		}

		$scope = $this->connect_error_scope( $error );

		if ( $this->connect_may_retry( $scope, $attempts ) ) {
			$status['attempts']  = $attempts;
			$status['heartbeat'] = time();

			// Any failure but a rate-limit or maintenance answer ends the probe.
			if ( 'later' !== $scope ) {
				$status['probe_until'] = 0;
			}

			update_option( self::CONNECT_SYNC_OPTION, $status );
			wp_schedule_single_event( time() + ( MINUTE_IN_SECONDS * $attempts ), self::CONNECT_SYNC_HOOK );
			return [];
		}

		// Out of retries: settle whether the failure is the platform's or the batch's.
		$scope = 'unknown' === $scope ? $this->connect_settle_unknown_scope( $error ) : $scope;

		if ( 'batch' === $scope ) {
			return $this->connect_fail_sources( $post_ids, $error, $empty_count );
		}

		$this->connect_pause_sync( $scope, $error );

		return [];
	}

	/**
	 * Who must act on a failed Connect request.
	 *
	 * @param \WP_Error $error The request error.
	 *
	 * @return 'auth'|'batch'|'site'|'later'|'unknown' `auth` (reconnect),
	 *         `batch` (the content sent), `site` (this site's setup, a missing
	 *         route or refused header), `later` (rate limit, maintenance) or
	 *         `unknown` (a provider or server failure that may be either side).
	 */
	private function connect_error_scope( \WP_Error $error ) {
		$data = $error->get_error_data();
		$http = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		$code = $error->get_error_code();

		if ( 'hyve_connect_auth_failed' === $code || in_array( $http, [ 401, 403 ], true ) ) {
			return 'auth';
		}

		if ( in_array( $http, [ 400, 413, 422 ], true ) || in_array( $code, [ 'hyve_connect_invalid_request', 'hyve_connect_invalid_params' ], true ) ) {
			return 'batch';
		}

		if ( 'hyve_connect_rate_limited' === $code || in_array( $http, [ 425, 429, 502, 503, 504 ], true ) ) {
			return 'later';
		}

		if ( $http >= 400 && $http < 500 && ! in_array( $http, [ 408, 409 ], true ) ) {
			return 'site';
		}

		return 'unknown';
	}

	/**
	 * Whether a failed upload gets another try before the job pauses or the
	 * platform is asked to settle it. Temporary and unexplained failures get
	 * MAX_PROCESS_ATTEMPTS tries, except a rate-limit or maintenance answer
	 * while an outage resume is still probing: that outage is not over.
	 *
	 * @param string $scope    The failure's scope, from connect_error_scope().
	 * @param int    $attempts Tries so far, this one included.
	 *
	 * @return bool
	 */
	private function connect_may_retry( $scope, $attempts ) {
		if ( ! in_array( $scope, [ 'later', 'unknown' ], true ) || $attempts >= self::MAX_PROCESS_ATTEMPTS ) {
			return false;
		}

		return 'later' !== $scope || (int) ( $this->connect_sync_status()['probe_until'] ?? 0 ) <= time();
	}

	/**
	 * End an outage resume's probe after any failure but a rate-limit or
	 * maintenance answer, a stored upload, or when nothing is left to send.
	 *
	 * Rereads the stored status past this request's option cache and changes
	 * only the probe: an upload can outlast the cron lock, and another cron
	 * process may have paused or advanced the job meanwhile.
	 *
	 * @return void
	 */
	private function connect_end_probe() {
		wp_cache_delete( self::CONNECT_SYNC_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$status = $this->connect_sync_status();

		if ( empty( $status['probe_until'] ) ) {
			return;
		}

		$status['probe_until'] = 0;
		update_option( self::CONNECT_SYNC_OPTION, $status );
	}

	/**
	 * Settle an `unknown` failure by asking the platform: it could be an outage
	 * or content the platform cannot process, and pausing on the latter would
	 * replay it on every resume, so it pauses only if the platform is down. The
	 * platform's rate limiter and kill switch guard the upload route alone, so
	 * this probe cannot decide a rate-limited request; those are `later` already.
	 *
	 * @param \WP_Error $error The request error.
	 *
	 * @return 'auth'|'batch'|'site'|'later' The scope with `unknown` resolved.
	 */
	private function connect_settle_unknown_scope( \WP_Error $error ) {
		$scope = $this->connect_error_scope( $error );

		if ( 'unknown' !== $scope ) {
			return $scope;
		}

		$stats = Hyve_Connect::instance()->stats( true );

		return 'error' === ( $stats['service'] ?? '' ) ? 'later' : 'batch';
	}

	/**
	 * Pause syncing for a failure the whole site shares, with the sources
	 * still pending and a timed re-check.
	 *
	 * @param string    $scope `auth`, `site` or `later`, from connect_error_scope().
	 * @param \WP_Error $error The request error.
	 *
	 * @return void
	 */
	private function connect_pause_sync( $scope, \WP_Error $error ) {
		if ( 'auth' === $scope ) {
			$message = __( 'Hyve Connect rejected this site\'s credentials. Reconnect to resume syncing.', 'hyve-lite' );
		} elseif ( 'site' === $scope ) {
			$message = sprintf(
				// translators: %s is the error message returned by Hyve Connect.
				__( 'Hyve Connect refused the request (%s). Syncing retries once it is available again.', 'hyve-lite' ),
				$error->get_error_message()
			);
		} else {
			$message = __( 'Hyve Connect could not be reached. Syncing resumes once it is available again.', 'hyve-lite' );
		}

		$this->connect_block_sync( $message, [ 'kind' => 'auth' === $scope ? 'auth' : 'unavailable' ], time() + self::CONNECT_PAUSE_RESUME );
	}

	/**
	 * Map a validation failure's `documents.N.*` field errors back to sources.
	 *
	 * @param mixed $errors   Field errors from the platform, keyed by field name.
	 * @param int[] $post_ids Sources in request order.
	 *
	 * @return array<int, string> Source id => first field message.
	 */
	private function connect_rejected_documents( $errors, $post_ids ) {
		$rejected = [];

		foreach ( is_array( $errors ) ? $errors : [] as $field => $messages ) {
			if ( ! preg_match( '/(?:^|\.)documents\.(\d+)(?:\.|$)/', (string) $field, $match ) || ! isset( $post_ids[ (int) $match[1] ] ) ) {
				continue;
			}

			$post_id = $post_ids[ (int) $match[1] ];
			$message = is_array( $messages ) ? reset( $messages ) : $messages;

			if ( ! isset( $rejected[ $post_id ] ) ) {
				$rejected[ $post_id ] = is_string( $message ) ? $message : '';
			}
		}

		return $rejected;
	}

	/**
	 * Mark sources failed for this round and move the job past them.
	 *
	 * The batch cleared each source's re-index flag, so a flag present now was
	 * set by an edit during the request: leave that source pending so the new
	 * content gets its own attempt. The edit came from another request, so the
	 * flag is re-read past this process's cache.
	 *
	 * @param int[]              $post_ids    Sources to fail.
	 * @param \WP_Error          $error       Why they failed.
	 * @param int                $empty_count Empty sources already handled in this pass.
	 * @param array<int, string> $messages    Per-source messages that replace the batch message.
	 *
	 * @return int[] The sources actually failed.
	 */
	private function connect_fail_sources( $post_ids, $error, $empty_count, $messages = [] ) {
		$failed = [];

		foreach ( $post_ids as $post_id ) {
			clean_post_cache( $post_id );

			if ( '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true ) ) {
				continue;
			}

			$reason = empty( $messages[ $post_id ] ) ? $error : new \WP_Error( $error->get_error_code(), $messages[ $post_id ] );

			$this->record_processing_error( $post_id, $reason, false );
			$failed[] = $post_id;
		}

		$this->connect_advance_sync( count( $failed ) + $empty_count );

		return $failed;
	}

	/**
	 * Give sources that stay pending after a batch their re-index flag back.
	 *
	 * @param int[] $post_ids Sources flagged when the batch was built.
	 *
	 * @return void
	 */
	private function connect_restore_flags( $post_ids ) {
		foreach ( $post_ids as $post_id ) {
			update_post_meta( $post_id, '_hyve_needs_update', 1 );
		}
	}

	/**
	 * Record progress after a batch and reschedule if any sources remain.
	 *
	 * @param int $done Sources handled in the batch just finished.
	 *
	 * @return void
	 */
	private function connect_advance_sync( $done ) {
		$status = get_option( self::CONNECT_SYNC_OPTION, [] );

		if ( empty( $status ) ) {
			return;
		}

		$status['current']     = (int) ( $status['current'] ?? 0 ) + (int) $done;
		$status['attempts']    = 0;
		$status['probe_until'] = 0;
		$has_more              = $this->connect_pending_count() > 0;
		$status['in_progress'] = $has_more;
		$status['heartbeat']   = time();

		update_option( self::CONNECT_SYNC_OPTION, $status );
		Hyve_Connect::flush_stats();

		if ( $has_more ) {
			wp_schedule_single_event( time() + 10, self::CONNECT_SYNC_HOOK );
		}
	}

	/**
	 * Rescue a sync whose cron run was lost (event unscheduled, then the process
	 * killed mid-batch, e.g. the 60s HTTP call outlasting max_execution_time).
	 * When a sync claims to be in progress but nothing is queued to drive it and
	 * it has not advanced within CONNECT_SYNC_STALL, reschedule it. Cheap enough
	 * to call on every admin load; a healthy run (recent heartbeat or a queued
	 * pass) is left untouched.
	 *
	 * @return void
	 */
	public function connect_sync_watchdog() {
		$status = $this->connect_sync_status();

		if ( empty( $status['in_progress'] ) ) {
			return;
		}

		// A pass is already queued to carry the job forward.
		if ( wp_next_scheduled( self::CONNECT_SYNC_HOOK ) ) {
			return;
		}

		// Advanced recently: a batch is likely still executing, not stranded.
		$heartbeat = isset( $status['heartbeat'] ) ? (int) $status['heartbeat'] : 0;

		if ( ( time() - $heartbeat ) < self::CONNECT_SYNC_STALL ) {
			return;
		}

		wp_schedule_single_event( time(), self::CONNECT_SYNC_HOOK );
	}

	/**
	 * Mark the sync job complete (nothing left to push).
	 *
	 * @return void
	 */
	private function connect_finish_sync() {
		$status = get_option( self::CONNECT_SYNC_OPTION, [] );

		if ( empty( $status ) ) {
			return;
		}

		$status['in_progress'] = false;
		update_option( self::CONNECT_SYNC_OPTION, $status );
		Hyve_Connect::flush_stats();
	}

	/**
	 * Stop the sync job with its sources still pending: the plan's limit was
	 * hit, the credentials were rejected or the platform is unavailable. Records
	 * why, and for a plan block the quota numbers at block time (so auto-resume
	 * can tell "something changed" from "still does not fit").
	 *
	 * @param string               $message      Why the job stopped, as shown to the admin.
	 * @param array<string, mixed> $quota        `kind` is storage, indexing, auth or unavailable; a storage block adds the platform's {limit, used}.
	 * @param int                  $resume_after Earliest time the job may resume; 0 for no wait. A cron event re-checks it then.
	 *
	 * @return void
	 */
	private function connect_block_sync( $message, $quota = [], $resume_after = 0 ) {
		$status = get_option( self::CONNECT_SYNC_OPTION, [] );

		$status['in_progress']  = false;
		$status['blocked']      = true;
		$status['message']      = (string) $message;
		$status['quota']        = $quota;
		$status['resume_after'] = (int) $resume_after;

		update_option( self::CONNECT_SYNC_OPTION, $status );
		Hyve_Connect::flush_stats();

		wp_clear_scheduled_hook( self::CONNECT_RESUME_HOOK );

		if ( $resume_after > 0 ) {
			wp_schedule_single_event( (int) $resume_after, self::CONNECT_RESUME_HOOK );
		}
	}

	/**
	 * Current to-Connect sync job status (for the UI progress state).
	 *
	 * @return array<string, mixed>
	 */
	public function connect_sync_status() {
		$status = get_option( self::CONNECT_SYNC_OPTION, [] );

		return is_array( $status ) ? $status : [];
	}

	/**
	 * Forget which sources live on Hyve Connect (disconnect, or before re-sync).
	 *
	 * @return void
	 */
	public function connect_reset_sync_markers() {
		$synced = $this->connect_source_ids(
			[
				[
					'key'     => '_hyve_connect_synced_hash',
					'compare' => 'EXISTS',
				],
			]
		);

		foreach ( $synced as $post_id ) {
			$this->connect_forget_sync( $post_id );
		}
	}

	/**
	 * Resume a blocked sync once its cause has lifted: a plan block when the
	 * quota numbers have actually changed (upgrade, freed space on another
	 * site, a new usage window), a credential or outage pause when the
	 * platform answers the stats call again after the wait.
	 *
	 * Cheap on every admin load, and run once by cron when a pause's wait
	 * ends: reads the cached stats, so the platform is consulted at most once
	 * per cache window. Both storage and the indexing windows must have
	 * headroom, or resuming would immediately re-block. For a storage block
	 * the numbers must also have MOVED since the block (cap raised or space
	 * freed): leftover room alone means the knowledge base simply does not
	 * fit, and resuming would retry-loop against the cap.
	 *
	 * @return void
	 */
	public function connect_maybe_resume_blocked() {
		$status = $this->connect_sync_status();

		if ( empty( $status['blocked'] ) || (int) ( $status['resume_after'] ?? 0 ) > time() ) {
			return;
		}

		// A timed pause with its cron check still ahead leaves the probing to
		// that check, so admin loads do not poll the platform meanwhile.
		if ( (int) ( $status['resume_after'] ?? 0 ) > 0 && (int) wp_next_scheduled( self::CONNECT_RESUME_HOOK ) > time() ) {
			return;
		}

		$stats = Hyve_Connect::instance()->stats();

		// Still down, or no room yet: a paused job checks again after another wait.
		if ( 'error' === ( $stats['service'] ?? '' ) ) {
			$this->connect_recheck_pause( $status );
			return;
		}

		$storage = isset( $stats['kb']['storage'] ) && is_array( $stats['kb']['storage'] ) ? $stats['kb']['storage'] : [];
		$limit   = isset( $storage['limit'] ) ? (int) $storage['limit'] : 0;
		$used    = isset( $storage['used'] ) ? (int) $storage['used'] : 0;

		if ( $limit <= 0 || $used >= $limit ) {
			$this->connect_recheck_pause( $status );
			return;
		}

		$windows = isset( $stats['indexing']['windows'] ) && is_array( $stats['indexing']['windows'] ) ? $stats['indexing']['windows'] : [];

		foreach ( $windows as $window ) {
			if ( isset( $window['remaining'] ) && (int) $window['remaining'] <= 0 ) {
				$this->connect_recheck_pause( $status );
				return;
			}
		}

		$snapshot = isset( $status['quota'] ) && is_array( $status['quota'] ) ? $status['quota'] : [];

		if ( isset( $snapshot['kind'] ) && 'storage' === $snapshot['kind'] ) {
			$snap_limit = isset( $snapshot['limit'] ) ? (int) $snapshot['limit'] : 0;
			$snap_used  = isset( $snapshot['used'] ) ? (int) $snapshot['used'] : 0;

			if ( $limit <= $snap_limit && $used >= $snap_used ) {
				return;
			}
		}

		delete_option( self::CONNECT_SYNC_OPTION );
		// The stats route answering does not prove uploads are back: an outage
		// resume probes them once before it may pause again.
		$this->connect_start_sync( 'unavailable' === ( $snapshot['kind'] ?? '' ) );

		// Edits held back while the job was paused go out again.
		wp_schedule_single_event( time(), 'hyve_update_posts' );
	}

	/**
	 * Re-arm the cron check of a paused job for one more wait. Only the cron
	 * event moves: the status is left alone, so a job restarted or dropped
	 * while the stats call ran is not overwritten. A plan block has no wait
	 * and keeps waiting for its numbers to move.
	 *
	 * @param array<string, mixed> $status The blocked sync status.
	 *
	 * @return void
	 */
	private function connect_recheck_pause( array $status ) {
		if ( (int) ( $status['resume_after'] ?? 0 ) <= 0 ) {
			return;
		}

		wp_clear_scheduled_hook( self::CONNECT_RESUME_HOOK );
		wp_schedule_single_event( time() + self::CONNECT_PAUSE_RESUME, self::CONNECT_RESUME_HOOK );
	}

	/**
	 * Re-push local content when Hyve Connect has lost it (inactivity purge).
	 *
	 * Compares what we believe is synced against the platform's reported KB
	 * state; if the platform is empty/purged while we still hold synced sources,
	 * clears the stale markers and restarts the sync from the posts we keep.
	 *
	 * @return void
	 */
	public function connect_check_recovery() {
		if ( ! Hyve_Connect::is_active() ) {
			return;
		}

		$status = $this->connect_sync_status();

		// Do not stack recovery on an in-flight sync. A plan-blocked one
		// does not stop it: an empty account (e.g. right after an upgrade)
		// still needs the full re-sync, which re-blocks if the cap holds.
		if ( ! empty( $status['in_progress'] ) ) {
			return;
		}

		if ( ! $this->connect_has_synced() ) {
			return;
		}

		$stats = Hyve_Connect::instance()->stats( true );
		$state = isset( $stats['kb']['state'] ) ? $stats['kb']['state'] : '';

		if ( in_array( $state, [ 'empty', 'purged' ], true ) ) {
			$this->connect_reset_sync_markers();
			$this->connect_start_sync();
		}
	}

	/**
	 * Re-push the whole KB when the platform account changes underneath it.
	 *
	 * The account is keyed by license (free -> paid activation, or a key swap),
	 * so a change points the site at a different, mostly-empty account. Sources
	 * synced to the old one are absent from the new one, and the recovery check
	 * above never fires because the new account is not fully empty (e.g. content
	 * synced after the switch). Forget the stale markers and restart the sync so
	 * everything lands on the current account. First run just records the
	 * identity, leaving any in-progress sync untouched.
	 *
	 * @return void
	 */
	public function connect_check_identity() {
		if ( ! Hyve_Connect::is_active() ) {
			return;
		}

		$license     = (string) apply_filters( 'product_hyve_license_key', '' );
		$fingerprint = hash( 'sha256', '' !== $license ? $license : 'free' );
		$stored      = (string) get_option( self::CONNECT_IDENTITY_OPTION, '' );

		if ( $fingerprint === $stored ) {
			return;
		}

		update_option( self::CONNECT_IDENTITY_OPTION, $fingerprint );

		// No prior identity: record only, so shipping this never disturbs a
		// healthy, already-synced site.
		if ( '' === $stored ) {
			return;
		}

		$this->connect_reset_sync_markers();
		$this->connect_start_sync();
		Hyve_Connect::flush_stats();
	}

	/**
	 * Content hash of one source, computed exactly as the upsert path sends it
	 * (via connect_document), so it matches the platform's stored content_hash.
	 *
	 * @param int $post_id The source post id.
	 *
	 * @return string sha256 of the sent content.
	 */
	public function connect_source_hash( $post_id ) {
		$doc = $this->connect_document(
			(int) $post_id,
			[
				'title'   => get_the_title( $post_id ),
				'content' => $this->post_source_content( (int) $post_id ),
			]
		);

		return hash( 'sha256', (string) $doc['content'] );
	}

	/**
	 * Record the hash a source last synced to the cloud, plus the post's modified
	 * time and the extractor version then, so the manifest can reuse it while
	 * the post and the extraction are unchanged.
	 *
	 * @param int    $post_id The source post id.
	 * @param string $hash    Hash of the content that was synced.
	 *
	 * @return void
	 */
	private function connect_store_synced_hash( $post_id, $hash ) {
		update_post_meta( (int) $post_id, '_hyve_connect_synced_hash', $hash );
		update_post_meta( (int) $post_id, '_hyve_connect_synced_modified', (int) get_post_modified_time( 'U', true, $post_id ) );
		update_post_meta( (int) $post_id, '_hyve_connect_synced_extractor', Tokenizer::EXTRACTOR_VERSION );
	}

	/**
	 * Post types a KB source can live under. Listed explicitly because hyve_docs
	 * is registered exclude_from_search, which the "any" pseudo-type skips.
	 *
	 * @return array<string>
	 */
	public function connect_indexed_post_types() {
		$types              = get_post_types( [ 'exclude_from_search' => false ] );
		$types['hyve_docs'] = 'hyve_docs';

		return array_values( $types );
	}

	/**
	 * Post ids across the indexed post types matching a meta query. The single
	 * shared shape behind every Connect source lookup (pending, synced, manifest).
	 *
	 * @param array<int, array<string, mixed>> $meta_query A meta_query clause list.
	 * @param int                              $limit      Max ids (-1 for all).
	 * @param string|array<int, string>        $statuses   Post statuses to match.
	 * @param array<int, string>|null          $types      Post types to match; the Connect indexed types by default.
	 *
	 * @return array<int>
	 */
	public function connect_source_ids( array $meta_query, $limit = -1, $statuses = 'any', $types = null ) {
		return get_posts(
			[
				'post_type'      => $types ?? $this->connect_indexed_post_types(),
				'post_status'    => $statuses,
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-off Connect read, not a hot path.
			]
		);
	}

	/**
	 * Forget a source's synced markers (its hash, cache-invalidation time and
	 * extractor version).
	 *
	 * @param int $post_id The source post id.
	 *
	 * @return void
	 */
	public function connect_forget_sync( $post_id ) {
		delete_post_meta( (int) $post_id, '_hyve_connect_synced_hash' );
		delete_post_meta( (int) $post_id, '_hyve_connect_synced_modified' );
		delete_post_meta( (int) $post_id, '_hyve_connect_synced_extractor' );
	}

	/**
	 * Remove a source's hosted copy, retrying in the background if the platform
	 * cannot be reached now.
	 *
	 * A fire-and-forget delete strands an orphan when the call fails (the post is
	 * gone locally, so the empty-KB reconcile can never rediscover it). Queue the
	 * failed ids instead so a cron pass finishes the delete once the service is
	 * back.
	 *
	 * @param int[] $source_ids Source (post) ids whose hosted chunks to delete.
	 *
	 * @return void
	 */
	public function connect_delete_source( $source_ids ) {
		$source_ids = array_values( array_unique( array_map( 'intval', (array) $source_ids ) ) );

		if ( empty( $source_ids ) ) {
			return;
		}

		$result = Hyve_Connect::instance()->kb_delete( $source_ids );

		if ( is_wp_error( $result ) ) {
			$this->connect_queue_deletes( $source_ids );
		}

		Hyve_Connect::flush_stats();
	}

	/**
	 * Add source ids to the pending-delete queue and schedule a retry.
	 *
	 * @param int[] $source_ids Source ids that failed to delete on the platform.
	 *
	 * @return void
	 */
	private function connect_queue_deletes( $source_ids ) {
		$pending = get_option( self::CONNECT_DELETE_OPTION, [] );
		$pending = is_array( $pending ) ? $pending : [];
		$pending = array_values( array_unique( array_merge( array_map( 'intval', $pending ), array_map( 'intval', $source_ids ) ) ) );

		update_option( self::CONNECT_DELETE_OPTION, $pending );

		if ( ! wp_next_scheduled( self::CONNECT_DELETE_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::CONNECT_DELETE_HOOK );
		}
	}

	/**
	 * Retry the queued hosted deletes. Clears the queue on success, backs off and
	 * reschedules while the platform is still unreachable.
	 *
	 * @return void
	 */
	public function connect_run_deletes() {
		// Disconnected: the whole hosted copy is being cleared anyway, so the
		// queue is moot.
		if ( ! Hyve_Connect::is_active() ) {
			delete_option( self::CONNECT_DELETE_OPTION );
			return;
		}

		$pending = get_option( self::CONNECT_DELETE_OPTION, [] );
		$pending = is_array( $pending ) ? array_values( array_unique( array_map( 'intval', $pending ) ) ) : [];

		if ( empty( $pending ) ) {
			return;
		}

		// A source back in the knowledge base keeps its hosted copy: its
		// upload replaces the old one. One that comes back meanwhile is
		// requeued below.
		$send = array_values(
			array_filter(
				$pending,
				function ( $post_id ) {
					wp_cache_delete( $post_id, 'post_meta' );

					return '' === (string) get_post_meta( $post_id, '_hyve_added', true );
				}
			)
		);

		if ( ! empty( $send ) ) {
			$result = Hyve_Connect::instance()->kb_delete( $send );

			if ( is_wp_error( $result ) ) {
				wp_schedule_single_event( time() + 300, self::CONNECT_DELETE_HOOK );
				return;
			}
		}

		// Flagged first: a request stopped after the acknowledgement keeps the
		// duty, and a flag that couldn't be written keeps the ids queued.
		if ( ! $this->requeue_restored( $send ) ) {
			wp_schedule_single_event( time() + 300, self::CONNECT_DELETE_HOOK );
			return;
		}

		// Acknowledge only what was sent: ids queued meanwhile stay queued.
		wp_cache_delete( self::CONNECT_DELETE_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$queued = get_option( self::CONNECT_DELETE_OPTION, [] );
		$left   = is_array( $queued ) ? array_values( array_diff( array_map( 'intval', $queued ), $pending ) ) : [];

		if ( empty( $left ) ) {
			delete_option( self::CONNECT_DELETE_OPTION );
		} else {
			update_option( self::CONNECT_DELETE_OPTION, $left );
		}

		Hyve_Connect::flush_stats();
	}

	/**
	 * Upload again the sources indexed after a reconcile read its manifest:
	 * the platform deleted them as orphans (within the given buckets).
	 *
	 * @param array<array{id: int, hash: string}> $manifest The manifest the reconcile sent.
	 * @param array<int, int>|null                $buckets  Bucket => index of the buckets it covered, or null for all.
	 *
	 * @return void
	 */
	private function connect_requeue_added_since( array $manifest, $buckets = null ) {
		$known = array_flip( array_map( 'intval', array_column( $manifest, 'id' ) ) );
		$added = $this->connect_source_ids(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
			]
		);

		$late = array_filter(
			array_map( 'intval', $added ),
			static function ( $post_id ) use ( $known, $buckets ) {
				return ! isset( $known[ $post_id ] ) && ( null === $buckets || isset( $buckets[ Hyve_Connect::kb_bucket_of( $post_id ) ] ) );
			}
		);

		$this->requeue_restored( array_values( $late ) );
	}

	/**
	 * Index again the sources added back to the knowledge base while their
	 * hosted or Qdrant delete was in flight: the delete removed the new copy.
	 *
	 * @param array<int> $post_ids Source post IDs just deleted remotely.
	 *
	 * @return bool Whether every such source is flagged.
	 */
	private function requeue_restored( array $post_ids ) {
		$flagged = true;

		foreach ( $post_ids as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );

			if ( get_post_meta( $post_id, '_hyve_added', true ) ) {
				$this->connect_forget_sync( $post_id );
				update_post_meta( $post_id, '_hyve_needs_update', 1 );
				wp_schedule_single_event( time(), 'hyve_update_posts' );

				wp_cache_delete( $post_id, 'post_meta' );
				$flagged = $flagged && '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true );
			}
		}

		return $flagged;
	}

	/**
	 * Whether a disconnect left a hosted copy that still has to be deleted.
	 *
	 * @return bool
	 */
	public function connect_wipe_pending() {
		// Read fresh: another request may have recorded or settled it.
		wp_cache_delete( self::CONNECT_WIPE_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return false !== get_option( self::CONNECT_WIPE_OPTION );
	}

	/**
	 * Remember that the hosted copy could not be deleted, and retry later.
	 *
	 * @return bool Whether the pending wipe is stored.
	 */
	public function connect_mark_wipe_pending() {
		update_option( self::CONNECT_WIPE_OPTION, [ 'attempts' => 0 ], false );

		if ( ! $this->connect_wipe_pending() ) {
			return false;
		}

		wp_clear_scheduled_hook( self::CONNECT_WIPE_HOOK );
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CONNECT_WIPE_HOOK );

		return true;
	}

	/**
	 * Delete the whole hosted copy a disconnect left behind. On success,
	 * nothing is pending any more: the wipe also covers every queued
	 * per-source delete. On failure, the retry backs off from five minutes
	 * up to a day.
	 *
	 * Runs under the Connect lease, so a retry and a re-enable never overlap:
	 * a wipe landing after the new sync would delete it.
	 *
	 * @return true|\WP_Error
	 */
	public function connect_wipe() {
		$lease = self::connect_lease();

		if ( false === $lease ) {
			return new \WP_Error( 'connect_wipe_busy', __( 'Your previous hosted knowledge base is being deleted. Try again in a minute.', 'hyve-lite' ) );
		}

		try {
			return $this->connect_wipe_held();
		} finally {
			Lease::release( self::CONNECT_WIPE_LOCK, $lease );
		}
	}

	/**
	 * Run connect_wipe() for a caller that already holds the Connect lease.
	 *
	 * @return true|\WP_Error
	 */
	public function connect_wipe_held() {
		// Another request may have settled it since this one read it.
		wp_cache_delete( self::CONNECT_WIPE_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$state = get_option( self::CONNECT_WIPE_OPTION );

		if ( ! is_array( $state ) ) {
			return true;
		}

		$deleted = Hyve_Connect::instance()->kb_delete_all();

		if ( is_wp_error( $deleted ) ) {
			$attempts = (int) ( $state['attempts'] ?? 0 ) + 1;

			update_option( self::CONNECT_WIPE_OPTION, [ 'attempts' => $attempts ], false );
			wp_clear_scheduled_hook( self::CONNECT_WIPE_HOOK );
			wp_schedule_single_event( time() + (int) min( DAY_IN_SECONDS, 5 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 10 ) ) ), self::CONNECT_WIPE_HOOK );

			return $deleted;
		}

		delete_option( self::CONNECT_WIPE_OPTION );
		delete_option( self::CONNECT_DELETE_OPTION );
		wp_clear_scheduled_hook( self::CONNECT_WIPE_HOOK );
		wp_clear_scheduled_hook( self::CONNECT_DELETE_HOOK );
		Hyve_Connect::flush_stats();

		return true;
	}

	/**
	 * Claim the Connect lease (see CONNECT_WIPE_LOCK).
	 *
	 * @return string|false The lease, or false while another request holds it.
	 */
	public static function connect_lease() {
		return Lease::acquire( self::CONNECT_WIPE_LOCK, self::CONNECT_WIPE_LOCK_TTL );
	}

	/**
	 * Retry the pending hosted wipe while self-hosted. Turning Connect on
	 * again wipes first instead.
	 *
	 * @return void
	 */
	public function connect_run_wipe() {
		if ( ! $this->connect_wipe_pending() || Hyve_Connect::is_active() ) {
			return;
		}

		$wiped = $this->connect_wipe();

		// Another request is wiping: check again once it is done.
		if ( is_wp_error( $wiped ) && 'connect_wipe_busy' === $wiped->get_error_code() && ! wp_next_scheduled( self::CONNECT_WIPE_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CONNECT_WIPE_HOOK );
		}
	}

	/**
	 * Schedule the wipe retry again when a pending wipe has none, e.g. after
	 * the request running it died.
	 *
	 * @return void
	 */
	private function connect_wipe_watchdog() {
		if ( $this->connect_wipe_pending() && ! Hyve_Connect::is_active() && ! wp_next_scheduled( self::CONNECT_WIPE_HOOK ) ) {
			wp_schedule_single_event( time(), self::CONNECT_WIPE_HOOK );
		}
	}

	/**
	 * Every local source that belongs on Hyve Connect, as a {id, hash} manifest
	 * for reconcile. The hash is the cached last-synced hash while the post is
	 * unchanged (no re-hash), or the current content hash once it changes. A
	 * moderation-failed source is listed at its last-synced hash when it was ever
	 * synced (its kept cloud copy), and skipped otherwise.
	 *
	 * @return array<array{id: int, hash: string}>
	 */
	public function connect_local_manifest() {
		// An unpublished source is left out, so reconcile deletes its hosted copy.
		$post_ids = $this->connect_source_ids(
			[
				[
					'key'     => '_hyve_added',
					'compare' => 'EXISTS',
				],
			],
			-1,
			self::SOURCE_STATUSES
		);

		$manifest = [];

		foreach ( $post_ids as $post_id ) {
			$post_id     = (int) $post_id;
			$synced_hash = (string) get_post_meta( $post_id, '_hyve_connect_synced_hash', true );
			$flagged     = '' !== (string) get_post_meta( $post_id, '_hyve_moderation_failed', true );

			if ( $flagged ) {
				// Keep the last-good copy that is still on the cloud; a never-synced
				// rejected source is not on the cloud, so leave it out.
				if ( '' === $synced_hash ) {
					continue;
				}

				$manifest[] = [
					'id'   => $post_id,
					'hash' => $synced_hash,
				];
				continue;
			}

			$synced_modified  = (int) get_post_meta( $post_id, '_hyve_connect_synced_modified', true );
			$current_modified = (int) get_post_modified_time( 'U', true, $post_id );
			$synced_extractor = (int) get_post_meta( $post_id, '_hyve_connect_synced_extractor', true );
			$unedited         = '' !== $synced_hash && $synced_modified === $current_modified;

			if ( $unedited && Tokenizer::EXTRACTOR_VERSION === $synced_extractor ) {
				$hash = $synced_hash;
			} else {
				// An unedited post synced by an older extractor is rehashed: its
				// text may read differently now. When it does not, note the
				// extractor so the next reconcile reuses the hash again.
				$hash = $this->connect_source_hash( $post_id );

				if ( $unedited && $hash === $synced_hash ) {
					update_post_meta( $post_id, '_hyve_connect_synced_extractor', Tokenizer::EXTRACTOR_VERSION );
				}
			}

			$manifest[] = [
				'id'   => $post_id,
				'hash' => $hash,
			];
		}

		return $manifest;
	}

	/**
	 * Reconcile the hosted KB against local (the source of truth).
	 *
	 * Reconcile the cloud KB with local content via a drill-down: root aggregate
	 * -> differing buckets -> scoped manifest. The cloud deletes orphans; the
	 * plugin re-pushes stale/missing sources through the sync job.
	 *
	 * @return true|\WP_Error True when reconciled (or already in sync).
	 */
	public function connect_reconcile() {
		if ( ! Hyve_Connect::is_active() ) {
			return new \WP_Error( 'connect_inactive', __( 'Hyve Connect is not active.', 'hyve-lite' ) );
		}

		$status = $this->connect_sync_status();

		if ( ! empty( $status['in_progress'] ) ) {
			return new \WP_Error( 'connect_busy', __( 'A sync is already in progress.', 'hyve-lite' ) );
		}

		// A manual Sync retries a plan-blocked job. Since the platform admits
		// documents greedily (skips cost nothing), the retry is one cheap round:
		// it stores whatever fits and re-blocks with fresh numbers if nothing
		// does. Clear the block only once the network round below resolves; a
		// failed reconcile must leave the blocked state (and its banner) intact.
		$was_blocked = ! empty( $status['blocked'] );

		$manifest = $this->connect_local_manifest();
		$connect  = Hyve_Connect::instance();

		// 1. Root check: one aggregate. Match -> nothing to do.
		$root = $connect->kb_reconcile( [], Hyve_Connect::kb_aggregate( $manifest ) );

		if ( is_wp_error( $root ) ) {
			return $root;
		}

		if ( ! empty( $root['in_sync'] ) ) {
			$this->connect_confirm_synced_sources( $manifest );
			$this->connect_clear_blocked_state( $was_blocked );
			return true;
		}

		// Empty local KB but the cloud is not in sync (it still holds content):
		// the bucketed reconcile below cannot clear it (an empty manifest yields
		// no bucket hashes, so the platform reports nothing differing) and the
		// full-path delete is deliberately disabled for an empty manifest. Local
		// is authoritative and the user asked to sync, so wipe the hosted copy.
		if ( empty( $manifest ) ) {
			$deleted = $connect->kb_delete_all();

			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}

			$this->connect_requeue_added_since( $manifest );

			$this->connect_clear_blocked_state( $was_blocked );
			return true;
		}

		// 2. Bucket compare: find which slices differ.
		$compare = $connect->kb_reconcile( [], null, Hyve_Connect::kb_bucket_hashes( $manifest ) );

		if ( is_wp_error( $compare ) ) {
			return $compare;
		}

		$differing = ( isset( $compare['differing_buckets'] ) && is_array( $compare['differing_buckets'] ) )
			? array_map( 'intval', $compare['differing_buckets'] )
			: [];

		if ( empty( $differing ) ) {
			$this->connect_confirm_synced_sources( $manifest );
			$this->connect_clear_blocked_state( $was_blocked );
			return true;
		}

		// 3. Scoped detail: send only the differing buckets' sources. The cloud
		// deletes orphans within those buckets and returns what to re-push.
		$scope  = array_flip( $differing );
		$scoped = array_values(
			array_filter(
				$manifest,
				function ( $entry ) use ( $scope ) {
					return isset( $scope[ Hyve_Connect::kb_bucket_of( $entry['id'] ) ] );
				}
			)
		);

		$diff = $connect->kb_reconcile( $scoped, null, [], $differing );

		if ( is_wp_error( $diff ) ) {
			return $diff;
		}

		$this->connect_requeue_added_since( $manifest, $scope );

		// Stale (changed) + missing (never landed) -> re-push. Unmark them so the
		// sync job picks exactly these up, then kick it.
		$to_push = array_merge(
			isset( $diff['stale'] ) ? $diff['stale'] : [],
			isset( $diff['missing'] ) ? $diff['missing'] : []
		);

		if ( isset( $diff['stale'], $diff['missing'] ) && is_array( $diff['stale'] ) && is_array( $diff['missing'] ) ) {
			$pushing = array_map( 'intval', $to_push );

			$this->connect_confirm_synced_sources(
				array_filter(
					$manifest,
					static function ( $entry ) use ( $pushing ) {
						return ! in_array( (int) $entry['id'], $pushing, true );
					}
				)
			);
		}

		foreach ( $to_push as $id ) {
			$this->connect_forget_sync( $id );
		}

		if ( ! empty( $to_push ) ) {
			// Kicks a fresh sync, overwriting the blocked state with in_progress.
			$this->connect_start_sync();
		} else {
			$this->connect_clear_blocked_state( $was_blocked );
		}

		return true;
	}

	/**
	 * Repair failed-source bookkeeping when reconcile confirms hosted content.
	 *
	 * An upload can succeed while its response is lost. Once matching hashes
	 * confirm it, a stopped retry must not leave the source marked failed. A
	 * concurrent edit must still be indexed, so verify the manifest is current.
	 * Only pass sources the platform holds: local chunk rows are dropped here,
	 * and a source still to be pushed must keep them until it lands.
	 *
	 * @param array<array{id: int, hash: string}> $manifest Confirmed manifest.
	 *
	 * @return void
	 */
	private function connect_confirm_synced_sources( $manifest ) {
		foreach ( $manifest as $entry ) {
			$post_id = $entry['id'];

			if ( '' === (string) get_post_meta( $post_id, '_hyve_processing_error', true )
				|| '' !== (string) get_post_meta( $post_id, '_hyve_moderation_failed', true )
				|| $entry['hash'] !== $this->connect_source_hash( $post_id ) ) {
				continue;
			}

			$this->connect_store_synced_hash( $post_id, $entry['hash'] );
			delete_post_meta( $post_id, '_hyve_processing_error' );
			delete_post_meta( $post_id, '_hyve_needs_update' );
			$this->delete_by_post_id( $post_id );
		}
	}

	/**
	 * Clear a resolved plan-block once a reconcile round has actually confirmed
	 * there is nothing left to push. No-op unless the job was blocked, so a
	 * healthy (unblocked) sync state is never disturbed.
	 *
	 * @param bool $was_blocked Whether the sync was plan-blocked on entry.
	 *
	 * @return void
	 */
	private function connect_clear_blocked_state( $was_blocked ) {
		if ( $was_blocked ) {
			delete_option( self::CONNECT_SYNC_OPTION );
		}
	}

	/**
	 * Process posts.
	 * 
	 * @since 1.2.0
	 * 
	 * @param int  $id          The post ID.
	 * @param bool $allow_retry Whether a transient failure may be retried
	 *                          asynchronously via the hyve_process_post cron.
	 *                          When false, a failure is terminal and returned to
	 *                          the caller for immediate, synchronous handling.
	 *                          Default true.
	 *
	 * @return true|\WP_Error True on success, or the error encountered.
	 */
	public function process_post( $id, $allow_retry = true ) {
		$post     = $this->get( $id );
		$content  = $post->post_content;
		$openai   = OpenAI::instance();
		$stripped = wp_strip_all_tags( $content );

		// Prepend the title to the text sent for embedding so it contributes to the vector.
		if ( ! empty( $post->post_title ) ) {
			$stripped = $post->post_title . ' ' . $stripped;
		}
		$embeddings = $openai->create_embeddings( $stripped );

		if ( is_wp_error( $embeddings ) || ! $embeddings ) {
			$error = is_wp_error( $embeddings )
				? $embeddings
				: new \WP_Error( 'unknown_error', __( 'An unexpected error occurred while indexing this content.', 'hyve-lite' ) );

			$this->handle_processing_failure( $id, (int) $post->post_id, $error, $allow_retry );
			return $error;
		}

		$embeddings = reset( $embeddings );
		$embeddings = $embeddings->embedding;
		$data       = [ 'storage' => 'WordPress' ];

		if ( Qdrant_API::is_active() ) {
			$connection = Qdrant_API::connection_id();
			$qdrant     = Qdrant_API::instance();

			try {
				$success = $qdrant->add_point(
					$embeddings,
					[
						'post_id'      => $post->post_id,
						'post_title'   => $post->post_title,
						'post_content' => $post->post_content,
						'token_count'  => $post->token_count,
						'website_url'  => get_site_url(),
					],
					// The migration's id, so a retry or a later upload replaces this point.
					Qdrant_API::point_id( 'row-' . $id )
				);
			} catch ( \Exception $e ) {
				$success = new \WP_Error( 'qdrant_error', $e->getMessage() );
			}

			if ( is_wp_error( $success ) ) {
				$this->handle_processing_failure( $id, (int) $post->post_id, $success, $allow_retry );
				return $success;
			}

			// Marked while not yet processed, and only for the connection and
			// cluster it went to; otherwise the migration uploads it.
			$data = [];

			if ( true === $success ) {
				$this->mark_uploaded( [ $id ], $connection, $qdrant->client_target() );
			}
		}

		$this->update(
			$id,
			$data + [
				'embeddings'      => wp_json_encode( $embeddings ),
				'embedding_model' => OpenAI::EMBEDDING_MODEL,
				'post_status'     => 'processed',
			]
		);

		// Processing succeeded; clear any error and retry counter from a previous attempt.
		delete_post_meta( (int) $post->post_id, '_hyve_processing_error' );
		delete_transient( self::CACHE_PREFIX . 'process_attempts_' . $id );

		return true;
	}

	/**
	 * Handle a failed processing attempt.
	 *
	 * Fatal errors (bad key, no credits, billing) will not resolve by retrying,
	 * so they stop immediately and the entry is marked failed. Transient errors
	 * (rate limits, network blips) are retried with a linear backoff up to
	 * MAX_PROCESS_ATTEMPTS, then also marked failed. Either way the reason is
	 * recorded for the Knowledge Base UI. See Codeinwp/hyve#199.
	 *
	 * @since 1.4.0
	 *
	 * @param int       $id          The chunk row ID.
	 * @param int       $post_id     The source post ID.
	 * @param \WP_Error $error       The error encountered while processing.
	 * @param bool      $allow_retry Whether an async retry may be scheduled. When
	 *                               false the failure is terminal. Default true.
	 *
	 * @return void
	 */
	private function handle_processing_failure( $id, $post_id, $error, $allow_retry = true ) {
		$transient  = self::CACHE_PREFIX . 'process_attempts_' . $id;
		$attempts   = (int) get_transient( $transient ) + 1;
		$is_fatal   = OpenAI::is_fatal_error_code( $error->get_error_code() );
		$will_retry = $allow_retry && ! $is_fatal && $attempts < self::MAX_PROCESS_ATTEMPTS;

		$this->record_processing_error( $post_id, $error, $will_retry );

		if ( $will_retry ) {
			set_transient( $transient, $attempts, DAY_IN_SECONDS );
			wp_schedule_single_event( time() + ( MINUTE_IN_SECONDS * $attempts ), 'hyve_process_post', [ $id ] );
			return;
		}

		// Terminal: stop retrying and mark the chunk failed.
		delete_transient( $transient );
		$this->update( $id, [ 'post_status' => 'failed' ] );
	}

	/**
	 * Record a processing error against the source post so it can be surfaced
	 * in the Knowledge Base UI instead of failing silently. The stored message
	 * includes whether the entry will be retried or needs the admin to act.
	 * See Codeinwp/hyve#199.
	 *
	 * @since 1.4.0
	 *
	 * @param int       $post_id    The source post ID.
	 * @param \WP_Error $error      The error encountered while processing.
	 * @param bool      $will_retry Whether another attempt is scheduled.
	 *
	 * @return void
	 */
	private function record_processing_error( $post_id, $error, $will_retry ) {
		if ( empty( $post_id ) ) {
			return;
		}

		$message = OpenAI::describe_error( $error );

		// translators: both sentences are appended after the error message that caused the failure.
		$suffix = $will_retry
			? __( 'This content will be retried automatically.', 'hyve-lite' )
			: __( 'Fix the reported issue and re-add this content.', 'hyve-lite' );

		update_post_meta( $post_id, '_hyve_processing_error', $message . ' ' . $suffix );
	}

	/**
	 * Update posts.
	 * 
	 * @since 1.3.1
	 * 
	 * @return void
	 */
	public function update_posts() {
		$this->withdraw_unpublished_sources();
		$this->connect_wipe_watchdog();

		$connect = Hyve_Connect::is_active();

		// A paused or blocked sync holds edits back too; resuming it re-runs this.
		if ( $connect && ! empty( $this->connect_sync_status()['blocked'] ) ) {
			return;
		}

		$args = [
			'post_type'      => self::tracked_post_types(),
			'post_status'    => self::SOURCE_STATUSES,
			'posts_per_page' => 5,
			'fields'         => 'ids',
			'meta_query'     => [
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
				// Owned by a background import; it must not fill this page.
				[
					'key'     => Ingestion_Queue::JOB,
					'compare' => 'NOT EXISTS',
				],
			],
		];

		// A flag left on a removed source must not upload it to the platform.
		if ( $connect ) {
			$args['meta_query'][] = [
				'key'     => '_hyve_added',
				'compare' => 'EXISTS',
			];
		}

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			// Nothing left to probe an outage with, unless a batch still runs.
			if ( $connect && empty( $this->connect_sync_status()['in_progress'] ) ) {
				$this->connect_end_probe();
			}
			return;
		}

		$posts = $query->posts;

		foreach ( $posts as $post_id ) {
			/**
			 * The post id.
			 *
			 * @var int $post_id
			 */
			// A background import already owns this source.
			if ( Ingestion_Queue::instance()->is_active( $post_id ) ) {
				continue;
			}

			// The upload is about to read the current content, so the flag is
			// lifted first: a flag found afterwards was set by a newer edit. A
			// flag already gone was claimed by an overlapping run.
			if ( $connect && ! delete_post_meta( (int) $post_id, '_hyve_needs_update', 1 ) ) {
				continue;
			}

			$result = $this->add_post( $post_id, 'update' );

			if ( ! is_wp_error( $result ) ) {
				if ( $connect ) {
					delete_post_meta( (int) $post_id, '_hyve_connect_update_attempts' );
					$this->connect_end_probe();
				}
				continue;
			}

			// Terminal until the post is edited again, so surface the error and
			// stop re-queueing; an edit clears the error and re-flags the post.
			if ( 'empty_content' === $result->get_error_code() ) {
				delete_post_meta( (int) $post_id, '_hyve_connect_update_attempts' );
				$this->record_processing_error( (int) $post_id, $result, false );
				delete_post_meta( (int) $post_id, '_hyve_needs_update' );
				continue;
			}

			// The post stays flagged, so the next run tries again.
			if ( 'tokenizer_unavailable' === $result->get_error_code() ) {
				$this->record_processing_error( (int) $post_id, $result, true );
				update_post_meta( (int) $post_id, '_hyve_needs_update', 1 );
				continue;
			}

			if ( $connect && $this->connect_update_failed( (int) $post_id, $result ) ) {
				return;
			}
		}

		wp_schedule_single_event( time() + 60, 'hyve_update_posts' );
	}

	/**
	 * Settle a Connect failure for an edited, already synced source whose
	 * flag update_posts() lifted. Outcomes:
	 *
	 * - Superseded: a removal or a newer edit made during the upload drops
	 *   the stale error; a newer edit keeps its own flag.
	 * - Bounded retry: a rate limit, maintenance answer or server failure
	 *   puts the flag back for the next cron run, up to MAX_PROCESS_ATTEMPTS.
	 * - Pause or block: credentials, the site's setup, a plan limit, or an
	 *   outage that outlasts the retries stops the whole site's syncing with
	 *   the flag kept.
	 * - Failed: content the platform refuses keeps its error and loses its
	 *   flag, so the cron does not re-send it.
	 *
	 * A flag is put back only while the source is still in the knowledge base.
	 *
	 * @param int       $post_id The edited source.
	 * @param \WP_Error $error   The update failure.
	 *
	 * @return bool Whether syncing was paused or blocked, so the cron run should stop.
	 */
	private function connect_update_failed( $post_id, \WP_Error $error ) {
		$code = $error->get_error_code();
		$data = $error->get_error_data();

		// Any failure but a rate-limit or maintenance answer ends the probe.
		if ( 'later' !== $this->connect_error_scope( $error ) ) {
			$this->connect_end_probe();
		}

		// A removal or a newer edit supersedes this result and its retry budget.
		if ( $this->connect_update_superseded( $post_id ) ) {
			delete_post_meta( $post_id, '_hyve_processing_error' );
			return false;
		}

		// A moderation rejection keeps the source out of this cron on its own.
		if ( 'content_failed_moderation' === $code ) {
			delete_post_meta( $post_id, '_hyve_connect_update_attempts' );
			return false;
		}

		if ( is_string( $code ) && false !== strpos( $code, 'quota_exceeded' ) ) {
			delete_post_meta( $post_id, '_hyve_connect_update_attempts' );
			// The platform skipped the source: the ingest path already queued
			// it for the sync job. A refused upload carries the plan's numbers:
			// keep the edit and block, as a batch does.
			if ( ! is_array( $data ) || ! isset( $data['quota'] ) || ! is_array( $data['quota'] ) ) {
				return false;
			}

			delete_post_meta( $post_id, '_hyve_processing_error' );
			$this->connect_requeue_update( $post_id );
			$this->connect_block_sync( $error->get_error_message(), $data['quota'] );
			return true;
		}

		$scope    = $this->connect_error_scope( $error );
		$attempts = (int) get_post_meta( $post_id, '_hyve_connect_update_attempts', true ) + 1;

		// Temporary or unexplained failures get the same bounded retries as a
		// batch, one cron run apart, before the job pauses or the platform is
		// asked to settle them.
		if ( $this->connect_may_retry( $scope, $attempts ) ) {
			if ( $this->connect_requeue_update( $post_id ) ) {
				update_post_meta( $post_id, '_hyve_connect_update_attempts', $attempts );
				$this->record_processing_error( $post_id, $error, true );
			}
			return false;
		}

		delete_post_meta( $post_id, '_hyve_connect_update_attempts' );
		$scope = $this->connect_settle_unknown_scope( $error );

		if ( 'batch' !== $scope ) {
			// Not this source's fault: the pause carries the reason instead.
			delete_post_meta( $post_id, '_hyve_processing_error' );
			$this->connect_requeue_update( $post_id );
			$this->connect_pause_sync( $scope, $error );
			return true;
		}

		// The error ingest_document() recorded describes the content sent; an
		// edit made meanwhile (flagged from another request) supersedes it.
		clean_post_cache( $post_id );

		if ( '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true ) ) {
			delete_post_meta( $post_id, '_hyve_processing_error' );
		}

		return false;
	}

	/**
	 * Whether the claimed edit was removed or superseded during its upload.
	 *
	 * @param int $post_id Source post ID.
	 *
	 * @return bool
	 */
	private function connect_update_superseded( $post_id ) {
		clean_post_cache( $post_id );

		return '' === (string) get_post_meta( $post_id, '_hyve_added', true )
			|| '' !== (string) get_post_meta( $post_id, '_hyve_needs_update', true );
	}

	/**
	 * Put an edited source's flag back for the next cron run, unless it left
	 * the knowledge base meanwhile: a removal can finish during the stats call
	 * that settles a failure, and a stray flag would upload the page again.
	 *
	 * @param int $post_id The edited source.
	 *
	 * @return bool Whether the source is still in the knowledge base.
	 */
	private function connect_requeue_update( $post_id ) {
		clean_post_cache( $post_id );

		if ( '' === (string) get_post_meta( $post_id, '_hyve_added', true ) ) {
			delete_post_meta( $post_id, '_hyve_processing_error' );
			delete_post_meta( $post_id, '_hyve_connect_update_attempts' );
			return false;
		}

		update_post_meta( $post_id, '_hyve_needs_update', 1 );

		return true;
	}

	/**
	 * Whether a post status may stay indexed.
	 *
	 * @param string $status Post status.
	 *
	 * @return bool
	 */
	public static function is_indexable_status( $status ) {
		return in_array( $status, self::INDEXABLE_STATUSES, true );
	}

	/**
	 * Whether a post type's sources follow their post status. `hyve_docs`
	 * entries are managed by the ingest pipeline and always published.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return bool
	 */
	public static function tracks_status( $post_type ) {
		return 'hyve_docs' !== $post_type;
	}

	/**
	 * Post types whose sources follow their post status.
	 *
	 * @return array<int, string>
	 */
	private static function tracked_post_types() {
		return array_values( array_filter( get_post_types(), [ self::class, 'tracks_status' ] ) );
	}

	/**
	 * Remove sources that stopped being published from the knowledge base:
	 * their chunks, Qdrant points or hosted copy. Each is marked so it is
	 * indexed again when it is published again.
	 *
	 * @param array<int> $post_ids Source post IDs.
	 *
	 * @return void
	 */
	public function withdraw_sources( array $post_ids ) {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );

		if ( empty( $post_ids ) ) {
			return;
		}

		foreach ( $post_ids as $post_id ) {
			// Marked before anything is removed, so a stopped request leaves
			// the post restorable.
			update_post_meta( $post_id, '_hyve_withdrawn', 1 );

			// The flag goes next: queue workers and uploads check it. A request
			// killed between here and the remote delete keeps the copies; an
			// accepted gap until a durable per-post queue finishes withdrawals.
			delete_post_meta( $post_id, '_hyve_added' );

			foreach ( [ '_hyve_needs_update', '_hyve_connect_update_attempts', '_hyve_processing_error', '_hyve_moderation_failed', '_hyve_moderation_review', '_hyve_post_processing' ] as $key ) {
				delete_post_meta( $post_id, $key );
			}

			$this->connect_forget_sync( $post_id );
			$this->delete_by_post_id( $post_id );

			// And again last: a publish that restored the post meanwhile
			// consumed it, and the status check after withdrawing restores
			// the post again from it.
			update_post_meta( $post_id, '_hyve_withdrawn', 1 );
		}

		if ( Hyve_Connect::is_active() ) {
			$this->connect_delete_source( $post_ids );
			$this->requeue_restored( $post_ids );
			return;
		}

		if ( ! Qdrant_API::is_active() ) {
			return;
		}

		// A point a failed delete leaves behind is never served: chat only
		// uses Qdrant results that are still local chunks.
		foreach ( $post_ids as $post_id ) {
			Qdrant_API::instance()->delete_point( $post_id );
		}

		$this->requeue_restored( $post_ids );
	}

	/**
	 * Whether a source may stay indexed, read fresh from the database.
	 *
	 * @phpstan-impure
	 *
	 * @param int $post_id Source post ID.
	 *
	 * @return bool
	 */
	public static function source_is_public( $post_id ) {
		clean_post_cache( $post_id );

		return self::may_index( $post_id );
	}

	/**
	 * Whether a source may be indexed: a `hyve_docs` entry, an attachment
	 * outside the trash, or a post that is published or private.
	 *
	 * @param int $post_id Source post ID.
	 *
	 * @return bool
	 */
	private static function may_index( $post_id ) {
		$type = (string) get_post_type( $post_id );

		if ( ! self::tracks_status( $type ) ) {
			return true;
		}

		// An attachment's own status, not its parent's: only the trash removes it.
		if ( 'attachment' === $type ) {
			return 'trash' !== get_post_field( 'post_status', $post_id );
		}

		return self::is_indexable_status( (string) get_post_status( $post_id ) );
	}

	/**
	 * Whether a source is still in the knowledge base, read fresh from the
	 * database: another request may have removed it.
	 *
	 * @param int $post_id Source post ID.
	 *
	 * @return bool
	 */
	private function connect_still_added( $post_id ) {
		wp_cache_delete( $post_id, 'post_meta' );

		return '' !== (string) get_post_meta( $post_id, '_hyve_added', true );
	}

	/**
	 * Index a withdrawn source again once it is published again, through
	 * the update cron like an edit.
	 *
	 * @param int $post_id Source post ID.
	 *
	 * @return void
	 */
	public function restore_source( $post_id ) {
		wp_cache_delete( $post_id, 'post_meta' );

		if ( '' === (string) get_post_meta( $post_id, '_hyve_withdrawn', true ) ) {
			return;
		}

		// The marker goes last, and only once both flags are stored, so a
		// stopped request or a failed write leaves the restore owed.
		update_post_meta( $post_id, '_hyve_added', 1 );
		update_post_meta( $post_id, '_hyve_needs_update', 1 );
		wp_schedule_single_event( time(), 'hyve_update_posts' );

		wp_cache_delete( $post_id, 'post_meta' );

		if ( '' === (string) get_post_meta( $post_id, '_hyve_added', true ) || '' === (string) get_post_meta( $post_id, '_hyve_needs_update', true ) ) {
			return;
		}

		delete_post_meta( $post_id, '_hyve_withdrawn' );

		// Unpublished meanwhile: that withdrawal's marker was just removed.
		if ( ! self::source_is_public( $post_id ) ) {
			$this->withdraw_sources( [ $post_id ] );
		}
	}

	/**
	 * Withdraw a batch of indexed sources that are no longer published:
	 * ones unpublished before withdrawal existed, by a path that skips the
	 * status hooks, or during an upload that marked them indexed again.
	 * Continues in the background while more remain.
	 *
	 * @return void
	 */
	public function withdraw_unpublished_sources() {
		$post_ids = get_posts(
			[
				'post_type'      => self::tracked_post_types(),
				'post_status'    => array_values( array_diff( get_post_stati(), self::INDEXABLE_STATUSES, [ 'inherit', 'auto-draft' ] ) ),
				'fields'         => 'ids',
				'posts_per_page' => self::WITHDRAW_BATCH,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- cron batch, not a hot path.
					[
						'key'     => '_hyve_added',
						'compare' => 'EXISTS',
					],
				],
			]
		);

		// Read the status again: a post published since the query keeps its source.
		$stale = array_filter(
			$post_ids,
			function ( $post_id ) {
				return ! self::source_is_public( $post_id );
			}
		);

		$this->withdraw_sources( $stale );

		// Published while it was withdrawn: its publish hook found nothing to restore.
		foreach ( $stale as $post_id ) {
			if ( self::source_is_public( $post_id ) ) {
				$this->restore_source( $post_id );
			}
		}

		if ( count( $post_ids ) === self::WITHDRAW_BATCH ) {
			wp_schedule_single_event( time() + 10, self::WITHDRAW_HOOK );
		}
	}

	/**
	 * Delete posts.
	 * 
	 * @since 1.3.0
	 * 
	 * @param array<int> $posts The posts.
	 * 
	 * @return void
	 */
	public function delete_posts( array $posts ): void {
		$twenty = array_slice( $posts, 0, 20 );

		// A delete that can't reach the platform is queued and retried.
		if ( Hyve_Connect::is_active() && ! empty( $twenty ) ) {
			$this->connect_delete_source( $twenty );
		}

		foreach ( $twenty as $id ) {
			$this->delete_by_post_id( $id );
	
			delete_post_meta( $id, '_hyve_added' );
			delete_post_meta( $id, '_hyve_needs_update' );
			delete_post_meta( $id, '_hyve_connect_update_attempts' );
			delete_post_meta( $id, '_hyve_moderation_failed' );
			delete_post_meta( $id, '_hyve_moderation_review' );
		}

		if ( ! empty( $twenty ) ) {
			$this->delete_cache( 'cached_embeddings' );
		}

		$has_more = count( $posts ) > 20;

		if ( $has_more ) {
			wp_schedule_single_event( time() + 10, 'hyve_delete_posts', [ array_slice( $posts, 20 ) ] );
		}
	}

	/**
	 * Get Total Rows Count.
	 * 
	 * @since 1.2.0
	 * 
	 * @return int
	 */
	public function get_count() {
		$cache = $this->get_cache( 'entries_count' );

		if ( false !== $cache ) {
			return $cache;
		}

		global $wpdb;

		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_status <> %s', $this->table_name, 'staging' ) );

		$this->set_cache( 'entries_count', $count );

		return $count;
	}

	/**
	 * Total tokens across every processed chunk: the size of the whole
	 * knowledge base, which decides whether it fits a chat's context budget.
	 *
	 * @since 2.1.0
	 *
	 * @return int
	 */
	public function get_total_tokens(): int {
		$cache = $this->get_cache( 'total_tokens' );

		if ( false !== $cache ) {
			return (int) $cache;
		}

		global $wpdb;

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( SUM( token_count ), 0 ) FROM %i WHERE post_status = %s', $this->table_name, 'processed' ) );

		$this->set_cache( 'total_tokens', $total );

		return $total;
	}

	/**
	 * Every processed chunk, in source order. Only called when the whole
	 * knowledge base fits a context budget, so the result is small.
	 *
	 * @since 2.1.0
	 *
	 * @return array<object{post_id: string, post_title: string, post_content: string, token_count: string}>
	 */
	public function get_all_chunks(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, post_title, post_content, token_count FROM %i WHERE post_status = %s ORDER BY post_id ASC, id ASC', $this->table_name, 'processed' ) );
	}

	/**
	 * Invalidate derived data after a staged index is published.
	 *
	 * @return void
	 */
	public function invalidate_ingestion_cache() {
		foreach ( [ 'entries', 'entries_processed', 'entries_count', 'total_tokens', 'chunk_counts', 'cached_embeddings' ] as $key ) {
			$this->delete_cache( $key );
		}
	}

	/**
	 * Get chunk counts for a set of posts.
	 *
	 * The full per-post map is cached and invalidated together with
	 * `entries_count`, so listings do not re-run the aggregate per page.
	 *
	 * @since 1.4.0
	 *
	 * @param array<int> $post_ids The post IDs.
	 *
	 * @return array<int, int> Chunk counts keyed by post ID.
	 */
	public function get_counts_by_post_ids( $post_ids ) {
		$post_ids = array_filter( array_map( 'intval', $post_ids ) );

		if ( empty( $post_ids ) ) {
			return [];
		}

		$counts = $this->get_cache( 'chunk_counts' );

		if ( ! is_array( $counts ) ) {
			global $wpdb;

			$results = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, COUNT(*) AS chunks FROM %i WHERE post_status <> %s GROUP BY post_id', $this->table_name, 'staging' ) );

			$counts = [];

			foreach ( $results as $row ) {
				$counts[ intval( $row->post_id ) ] = intval( $row->chunks );
			}

			$this->set_cache( 'chunk_counts', $counts );
		}

		return array_intersect_key( $counts, array_flip( $post_ids ) );
	}

	/**
	 * Return cache.
	 * 
	 * @since 1.2.0
	 * 
	 * @param string $key The cache key.
	 * 
	 * @return mixed
	 */
	private function get_cache( $key ) {
		$key = $this->get_cache_key( $key );

		if ( $this->get_cache_key( 'entries_processed' ) === $key ) {
			$total = get_transient( $key . '_total' );

			if ( false === $total ) {
				return false;
			}

			$entries = [];

			for ( $i = 0; $i < $total; $i++ ) {
				$chunk_key = $key . '_' . $i;
				$chunk     = get_transient( $chunk_key );

				if ( false === $chunk ) {
					return false;
				}

				$entries = array_merge( $entries, $chunk );
			}

			return $entries;
		}

		return get_transient( $key );
	}

	/**
	 * Set cache.
	 * 
	 * @since 1.2.0
	 * 
	 * @param string $key The cache key.
	 * @param mixed  $value The cache value.
	 * @param int    $expiration The expiration time.
	 * 
	 * @return bool
	 */
	private function set_cache( $key, $value, $expiration = DAY_IN_SECONDS ) {
		$key = $this->get_cache_key( $key );

		if ( $this->get_cache_key( 'entries_processed' ) === $key ) {
			$chunks = array_chunk( $value, 50 );
			$total  = count( $chunks );

			foreach ( $chunks as $index => $chunk ) {
				$chunk_key = $key . '_' . $index;
				set_transient( $chunk_key, $chunk, $expiration );
			}

			set_transient( $key . '_total', $total, $expiration );
			return true;
		}
		return set_transient( $key, $value, $expiration );
	}

	/**
	 * Delete cache.
	 * 
	 * @since 1.2.0
	 * 
	 * @param string $key The cache key.
	 * 
	 * @return bool
	 */
	private function delete_cache( $key ) {
		if ( 'cached_embeddings' === $key ) {
			$cached_embeddings = $this->get_cache( $key );
			if ( is_array( $cached_embeddings ) ) {
				foreach ( $cached_embeddings as $cached_embedding_key ) {
					$this->delete_cache( $cached_embedding_key );
				}
			}
		}

		$key = $this->get_cache_key( $key );

		if ( $this->get_cache_key( 'entries_processed' ) === $key ) {
			$total = get_transient( $key . '_total' );

			if ( false === $total ) {
				return true;
			}

			for ( $i = 0; $i < $total; $i++ ) {
				$chunk_key = $key . '_' . $i;
				delete_transient( $chunk_key );
			}

			delete_transient( $key . '_total' );
			return true;
		}

		return delete_transient( $key );
	}

	/**
	 * Return cache key.
	 * 
	 * @since 1.2.0
	 * 
	 * @param string $key The cache key.
	 * 
	 * @return string
	 */
	private function get_cache_key( $key ) {
		return self::CACHE_PREFIX . $key;
	}
}

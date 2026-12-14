<?php
/**
 * Qdrant_API class.
 * 
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

use ThemeIsle\HyveLite\Main;
use Qdrant\Qdrant;
use Qdrant\Endpoints\Collections;
use Qdrant\Models\PointsStruct;
use Qdrant\Models\PointStruct;
use Qdrant\Models\VectorStruct;
use Qdrant\Models\Filter\Filter;
use Qdrant\Models\Filter\Condition\MatchAny;
use Qdrant\Models\Filter\Condition\MatchString;
use Qdrant\Models\Request\CreateCollection;
use Qdrant\Models\Request\CreateIndex;
use Qdrant\Models\Request\SearchRequest;
use Qdrant\Models\Request\VectorParams;

/**
 * Qdrant_API class.
 */
class Qdrant_API {
	/**
	 * Collection name.
	 * 
	 * @var string
	 */
	const COLLECTION_NAME = 'hyve';

	/**
	 * Most points a search returns.
	 *
	 * @var int
	 */
	public const SEARCH_LIMIT = 10;

	/**
	 * The service error option key for `wp_options`.
	 * 
	 * @var string
	 */
	public const ERROR_OPTION_KEY = 'hyve_qdrant_api_error';

	/**
	 * Post meta naming the only generation search may return for a source
	 * whose older Qdrant points could not be pruned yet. One row per source,
	 * so concurrent updates for different sources cannot overwrite each
	 * other; search reads them all in one query.
	 */
	public const CURRENT_GENERATION = '_hyve_qdrant_generation';

	/**
	 * Option identifying the current Qdrant connection. A marker records the
	 * connection it was written for, so one from before a reconnection never
	 * hides or prunes what the new connection's migration uploads.
	 */
	public const CONNECTION = 'hyve_qdrant_connection';

	/**
	 * Option holding the site key (see site_key()) this site's points were
	 * uploaded under. A different current key means the site moved.
	 */
	public const SITE = 'hyve_qdrant_site';

	/**
	 * Option holding the payload index version this connection has.
	 */
	public const SCHEMA = 'hyve_qdrant_schema';

	/**
	 * Option naming the host and port the current connection uploads to, so
	 * a client built for another one stays out of the migration.
	 */
	public const TARGET = 'hyve_qdrant_target';

	/**
	 * Prefix of the per-cluster option set while a (re)created collection's
	 * reset has not completed, so the next connect to it resets again. One
	 * option each, so no request rewrites another cluster's.
	 */
	public const RESET_PENDING = 'hyve_qdrant_reset_pending_';

	/**
	 * Current payload index version: 2 adds the website_url index.
	 *
	 * @var int
	 */
	public const SCHEMA_VERSION = 2;

	/**
	 * Option holding when a failed index or site check may run again.
	 *
	 * @var string
	 */
	public const UPGRADE_RETRY_AT = 'hyve_qdrant_upgrade_retry_at';

	/**
	 * Option holding when this site's points were last counted.
	 *
	 * @var string
	 */
	public const CHECKED_AT = 'hyve_qdrant_checked_at';

	/**
	 * Seconds between counts of this site's points.
	 *
	 * @var int
	 */
	public const CHECK_INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Cron hook that moves local vectors to Qdrant.
	 *
	 * @var string
	 */
	public const MIGRATE_HOOK = 'hyve_lite_migrate_data';

	/**
	 * Delay before a failed migration batch is tried again, in seconds.
	 *
	 * @var int
	 */
	public const MIGRATE_RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Shared retry deadline, independent of WordPress's cron snapshots.
	 *
	 * @var string
	 */
	public const MIGRATE_RETRY_AT = 'hyve_qdrant_migration_retry_at';

	/**
	 * Option held while a migration batch is uploading, so concurrent cron
	 * runs normally serialize. Claimed with INSERT IGNORE; stale after
	 * MIGRATE_LOCK_TTL. An upload that outlives the TTL (a dripping response
	 * on a host without cURL) can overlap the next run; that is harmless
	 * because migration points carry stable ids, so the repeat upsert
	 * overwrites the same points rather than duplicating them.
	 *
	 * @var string
	 */
	public const MIGRATE_LOCK = 'hyve_qdrant_migration_lock';

	/**
	 * Seconds after which a migration lock is treated as abandoned.
	 *
	 * @var int
	 */
	public const MIGRATE_LOCK_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Option held while this site's points are reset, so resets run one at
	 * a time. Same claim and TTL as the migration lock.
	 *
	 * @var string
	 */
	public const RESET_LOCK = 'hyve_qdrant_reset_lock';

	/**
	 * Qdrant Client. Unset when the stored credentials are incomplete.
	 *
	 * @var Qdrant|null
	 */
	public $client;

	/**
	 * Endpoint the client was built for.
	 *
	 * @var string
	 */
	private $endpoint = '';

	/**
	 * Whether init() is trying another cluster while one is connected: its
	 * errors must not deactivate the working connection.
	 *
	 * @var bool
	 */
	private $switching = false;

	/**
	 * The single instance of the class.
	 *
	 * @var Qdrant_API
	 */
	private static $instance = null;

	/**
	 * Ensures only one instance of the class is loaded.
	 *
	 * @return Qdrant_API An instance of the class.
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
	 * @param string $api_key  API Key.
	 * @param string $endpoint Endpoint.
	 */
	public function __construct( $api_key = '', $endpoint = '' ) {
		$settings = Main::get_settings();
		$api_key  = ! empty( $api_key ) ? $api_key : $settings['qdrant_api_key'];
		$endpoint = ! empty( $endpoint ) ? $endpoint : $settings['qdrant_endpoint'];

		if ( empty( $api_key ) || empty( $endpoint ) ) {
			return;
		}

		$parts = Qdrant_Endpoint::config_parts( $endpoint );

		if ( null === $parts ) {
			return;
		}

		$this->endpoint      = $endpoint;
		list( $host, $port ) = $parts;

		$config = new \Qdrant\Config( $host, $port );
		$config->setApiKey( $api_key );

		$transport    = new Qdrant_HTTP_Client( $config );
		$this->client = new Qdrant( $transport );

		add_action( self::MIGRATE_HOOK, [ $this, 'migrate_data' ] );
	}

	/**
	 * Initialize Qdrant Integration.
	 * 
	 * @return bool|\WP_Error
	 */
	public function init() {
		$saved = (string) Main::get_settings()['qdrant_endpoint'];
		$moved = '' !== $saved && Qdrant_Endpoint::config_parts( $saved ) !== Qdrant_Endpoint::config_parts( $this->endpoint );

		$this->switching = $moved && 'active' === self::fresh_option( 'hyve_qdrant_status' );

		try {
			return $this->connect( $moved );
		} finally {
			$this->switching = false;
		}
	}

	/**
	 * Connect to this client's cluster.
	 *
	 * @param bool $moved Whether it differs from the saved endpoint.
	 *
	 * @return bool|\WP_Error
	 */
	private function connect( $moved ) {
		$collection_exists = $this->collection_exists();

		if ( is_wp_error( $collection_exists ) ) {
			return $collection_exists;
		}

		$lock = self::acquire_lock( self::RESET_LOCK );

		if ( false === $lock ) {
			return new \WP_Error( 'qdrant_busy', __( 'Hyve is already updating this site\'s data in Qdrant. Please try again in a few minutes.', 'hyve-lite' ) );
		}

		try {
			return $this->connect_locked( $moved, $collection_exists );
		} finally {
			self::release_lock( $lock, self::RESET_LOCK );
		}
	}

	/**
	 * Connect while holding the reset lock.
	 *
	 * @param bool $moved             Whether it differs from the saved endpoint.
	 * @param bool $collection_exists Whether the collection exists.
	 *
	 * @return bool|\WP_Error
	 */
	private function connect_locked( $moved, $collection_exists ) {
		// A recreated collection holds none of this site's chunks, until a reset completes.
		$fresh = $moved || ! $collection_exists || 'active' !== self::fresh_option( 'hyve_qdrant_status' ) || self::reset_pending( $this->client_target() );

		if ( ! $collection_exists ) {
			// Due before the request: a create that reports an error may still have run.
			if ( ! self::set_reset_pending( $this->client_target(), true ) ) {
				return new \WP_Error( 'qdrant_state_error', __( 'Hyve could not save the Qdrant connection state. Please try again.', 'hyve-lite' ) );
			}

			$create_collection = $this->create_collection();

			if ( is_wp_error( $create_collection ) ) {
				return $create_collection;
			}
		}

		// Ensure the payload index required to filter/delete by post_id exists,
		// including on collections created before this index was introduced.
		$payload_index = $this->ensure_payload_index();

		if ( is_wp_error( $payload_index ) ) {
			return $payload_index;
		}

		// Fewer points than stored rows: another site sharing the cluster
		// recreated the collection, though every other signal says it is live.
		if ( ! $fresh ) {
			$fresh = self::lacks_points( $this );

			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
		}

		// Its points are replaced from the local table: sources deleted while
		// Qdrant was inactive must not come back, and a new cluster lacks the
		// old one's, also when the endpoint changes while connected. Re-saving
		// settings on a live connection to the same cluster keeps all of it.
		if ( $fresh ) {
			$reset = $this->reset();

			if ( is_wp_error( $reset ) ) {
				return $reset;
			}
		}

		// Recorded only now: a failed switch keeps the old cluster and its state.
		update_option( self::SCHEMA, self::SCHEMA_VERSION );
		update_option( self::TARGET, $this->client_target(), false );
		update_option( 'hyve_qdrant_status', 'active' );
		delete_option( self::MIGRATE_RETRY_AT );
		self::start_migration();

		return true;
	}

	/**
	 * Schedule the next migration batch unless one is already pending.
	 *
	 * @since 2.0.5
	 *
	 * @param int $delay Seconds from now.
	 *
	 * @return void
	 */
	public static function schedule_migration( int $delay = 0 ) {
		if ( false !== wp_next_scheduled( self::MIGRATE_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 0, $delay ), self::MIGRATE_HOOK );
	}

	/**
	 * Re-arm a migration whose cron event was lost (a fatal mid-batch), or
	 * run a batch at shutdown when the event is overdue because WP-Cron never
	 * fires (blocked by HTTP auth, DISABLE_WP_CRON without a system cron).
	 * Skipped while a batch is uploading: that run schedules the next one
	 * itself, and a parallel run would upload the same rows.
	 *
	 * @since 2.0.5
	 *
	 * @return void
	 */
	private static function rearm_migration() {
		if ( self::is_locked() ) {
			return;
		}

		$next = wp_next_scheduled( self::MIGRATE_HOOK );

		if ( false === $next ) {
			self::schedule_migration();
			return;
		}

		if ( $next <= time() - self::MIGRATE_RETRY_DELAY && ! has_action( 'shutdown', [ self::instance(), 'migrate_data' ] ) ) {
			add_action( 'shutdown', [ self::instance(), 'migrate_data' ] );
		}
	}

	/**
	 * Whether a migration batch holds the lock and it is not stale.
	 *
	 * @since 2.0.5
	 *
	 * @return bool
	 */
	private static function is_locked() {
		$lock = self::get_lock();

		return false !== $lock && $lock['time'] > time() - self::MIGRATE_LOCK_TTL;
	}

	/**
	 * Read a migration lock with a valid token and timestamp.
	 *
	 * @since 2.0.5
	 *
	 * @param string $name Lock option.
	 *
	 * @return array{token: string, time: int}|false
	 */
	private static function get_lock( $name = self::MIGRATE_LOCK ) {
		$lock = get_option( $name, false );

		if ( ! is_array( $lock ) || ! isset( $lock['token'], $lock['time'] ) || ! is_string( $lock['token'] ) || ! is_int( $lock['time'] ) ) {
			return false;
		}

		return [
			'token' => $lock['token'],
			'time'  => $lock['time'],
		];
	}

	/**
	 * Claim the migration lock.
	 *
	 * @since 2.0.5
	 *
	 * @param string $name Lock option.
	 *
	 * @return string|false The token to release it with, or false when another run holds it.
	 */
	private static function acquire_lock( $name = self::MIGRATE_LOCK ) {
		global $wpdb;

		$lock = self::get_lock( $name );

		if ( false !== $lock && $lock['time'] > time() - self::MIGRATE_LOCK_TTL ) {
			return false;
		}

		if ( false !== $lock ) {
			self::delete_lock( $lock, $name );
		}

		$token = wp_generate_uuid4();
		$value = [
			'token' => $token,
			'time'  => time(),
		];

		// add_option() can overwrite a concurrent insert through ON DUPLICATE KEY UPDATE.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				maybe_serialize( $value )
			)
		);
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( 1 !== $claimed ) {
			return false;
		}

		return $token;
	}

	/**
	 * Release the migration lock, only if this run still holds it.
	 *
	 * @since 2.0.5
	 *
	 * @param string $token The token acquire_lock() returned.
	 * @param string $name  Lock option.
	 *
	 * @return void
	 */
	private static function release_lock( $token, $name = self::MIGRATE_LOCK ) {
		$lock = self::get_lock( $name );

		if ( false !== $lock && $lock['token'] === $token ) {
			self::delete_lock( $lock, $name );
		}
	}

	/**
	 * Delete only the lock that was read, preserving a concurrent replacement.
	 *
	 * @since 2.0.5
	 *
	 * @param array{token: string, time: int} $lock The stored lock.
	 * @param string                          $name Lock option.
	 *
	 * @return void
	 */
	private static function delete_lock( array $lock, $name = self::MIGRATE_LOCK ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $wpdb->options WHERE option_name = %s AND option_value = %s",
				$name,
				maybe_serialize( $lock )
			)
		);
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Whether local chunks are still waiting to be moved to Qdrant.
	 *
	 * Chat must keep answering from the local vectors until this is false:
	 * Qdrant only holds the chunks the migration has already uploaded. A
	 * stalled migration is re-armed here so a site recovers from chat
	 * traffic alone.
	 *
	 * @since 2.0.5
	 *
	 * @return bool
	 */
	public static function has_pending_migration() {
		if ( ! self::is_active() ) {
			return false;
		}

		self::check_site();

		// Qdrant may lack this site's chunks until a reset or URL change completes.
		if ( self::reconcile_due() ) {
			return true;
		}

		// A failed count is pending: Qdrant may be partway through an upload.
		if ( 0 === DB_Table::instance()->get_unmigrated_count() ) {
			return false;
		}

		self::rearm_migration();

		return true;
	}

	/**
	 * Get the configured client, or a WP_Error when it is not available.
	 *
	 * The constructor leaves the client unset when either credential is
	 * missing, so every method that talks to Qdrant must fail gracefully
	 * instead of passing null to the Qdrant library.
	 *
	 * @return Qdrant|\WP_Error
	 */
	private function ensure_client() {
		if ( $this->client instanceof Qdrant ) {
			return $this->client;
		}

		return new \WP_Error( 'qdrant_not_configured', __( 'Qdrant is not connected. Please check your API key and endpoint URL in the Integrations settings.', 'hyve-lite' ) );
	}

	/**
	 * Check if collection exists.
	 *
	 * @return bool|\WP_Error
	 */
	public function collection_exists() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {

			$response = ( new Collections( $client ) )->list();
			delete_option( self::ERROR_OPTION_KEY );
			
			if ( empty( $response['result'] ) || empty( $response['result']['collections'] ) || ! is_array( $response['result']['collections'] ) ) {
				return false;
			}

			foreach ( $response['result']['collections'] as $collection ) {
				if ( self::COLLECTION_NAME === $collection['name'] ) {
					return true;
				}
			}

			return false;
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Create collection.
	 * 
	 * @return bool|\WP_Error
	 */
	public function create_collection() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {
			$collection = new CreateCollection();
			$collection->addVector( new VectorParams( 1536, VectorParams::DISTANCE_COSINE ), 'embeddings' );
			$response = $client->collections( self::COLLECTION_NAME )->create( $collection );
			delete_option( self::ERROR_OPTION_KEY );

			return $response['result'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Ensure the payload index needed to filter and delete by post_id exists.
	 *
	 * Qdrant requires a keyword index on a payload field before it can be used in
	 * a filter. Without it, deleting or updating points by post_id fails with a
	 * 400 Bad Request and the vectors are left orphaned. Creating an index that
	 * already exists is a no-op, so this is safe to run on every init.
	 *
	 * @since 1.4.2
	 *
	 * @return bool|\WP_Error
	 */
	public function ensure_payload_index() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {
			// Every field a filter names: hosted clusters refuse unindexed filters.
			foreach ( [ 'post_id', 'website_url', '_hyve_ingestion_generation', '_hyve_ingestion_pending' ] as $field ) {
				$client->collections( self::COLLECTION_NAME )->index()->create(
					new CreateIndex( $field, 'keyword' )
				);
			}
			delete_option( self::ERROR_OPTION_KEY );

			return true;
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Add point to collection.
	 * 
	 * @param array<float>         $embeddings Embeddings.
	 * @param array<string, mixed> $data Data.
	 * @param string               $id   Point id; a random one when empty.
	 * 
	 * @return bool|\WP_Error
	 */
	public function add_point( $embeddings, $data, $id = '' ) {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {
			$points = new PointsStruct();

			$points->addPoint(
				new PointStruct(
					'' !== $id ? $id : self::random_hash(),
					new VectorStruct( $embeddings, 'embeddings' ),
					$data
				)
			);

			$response = $client->collections( self::COLLECTION_NAME )->points()->upsert( $points, [ 'wait' => 'true' ] );

			delete_option( self::ERROR_OPTION_KEY );

			return 'completed' === $response['result']['status'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}


	/**
	 * Add points to collection.
	 *
	 * @param array<int, array{id?: string, embeddings: array<int, float>, data: array<string, mixed>}> $points Points. A point without an id gets a random one.
	 *
	 * @return bool|\WP_Error
	 */
	public function add_points( $points ) {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {
			$points_struct = new PointsStruct();

			foreach ( $points as $point ) {
				$points_struct->addPoint(
					new PointStruct(
						$point['id'] ?? self::random_hash(),
						new VectorStruct( $point['embeddings'], 'embeddings' ),
						$point['data']
					)
				);
			}

			$response = $client->collections( self::COLLECTION_NAME )->points()->upsert( $points_struct, [ 'wait' => 'true' ] );

			delete_option( self::ERROR_OPTION_KEY );

			return 'completed' === $response['result']['status'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Delete point from collection.
	 * 
	 * @param int $id ID.
	 * 
	 * @return bool|\WP_Error
	 */
	public function delete_point( $id ) {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$schema = $this->ensure_schema();

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		try {
			$response = $client->collections( self::COLLECTION_NAME )->points()->deleteByFilter(
				( new Filter() )
					->addMust( self::site_condition() )
					->addMust( new MatchString( 'post_id', (string) $id ) )
			);

			delete_option( self::ERROR_OPTION_KEY );

			// Every generation is gone, so no older one is left to hide.
			self::set_current_generation( (int) $id, null );

			return 'acknowledged' === $response['result']['status'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Remove an unpublished generation, or prune older ones after publication.
	 *
	 * @param int    $post_id Source ID.
	 * @param string $generation Ingestion generation.
	 * @param bool   $keep Keep this generation and delete older points instead.
	 * @return bool|\WP_Error
	 */
	public function delete_ingestion_points( $post_id, $generation, $keep = false ) {
		$client = $this->ensure_client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$schema = $this->ensure_schema();
		if ( is_wp_error( $schema ) ) {
			return $schema;
		}
		try {
			$filter = ( new Filter() )->addMust( self::site_condition() )->addMust( new MatchString( 'post_id', (string) $post_id ) );
			$match  = new MatchString( '_hyve_ingestion_generation', $generation );
			if ( $keep ) {
				$filter->addMustNot( $match );
			} else {
				$filter->addMust( $match );
			}
			$response = $client->collections( self::COLLECTION_NAME )->points()->deleteByFilter( $filter );
			delete_option( self::ERROR_OPTION_KEY );
			return 'acknowledged' === $response['result']['status'];
		} catch ( \Throwable $error ) {
			return $this->handle_exception( $error );
		}
	}

	/**
	 * Make a fully uploaded generation searchable in one payload operation.
	 *
	 * @param array<string> $ids Deterministic point IDs.
	 * @return bool|\WP_Error
	 */
	public function publish_ingestion_points( $ids ) {
		$client = $this->ensure_client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		try {
			$response = $client->collections( self::COLLECTION_NAME )->points()->payload()->set( $ids, [ '_hyve_ingestion_pending' => 'no' ], [ 'wait' => 'true' ] );
			delete_option( self::ERROR_OPTION_KEY );
			return 'completed' === $response['result']['status'];
		} catch ( \Throwable $error ) {
			return $this->handle_exception( $error );
		}
	}

	/**
	 * This site's points, without staged ones or the older generations of any
	 * source whose prune is still pending. Filtering in the query keeps the
	 * result limit applied to visible points only.
	 *
	 * @return Filter
	 */
	private function visible_points_filter() {
		$filter = ( new Filter() )
			->addMust( self::site_condition() )
			->addMustNot( new MatchString( '_hyve_ingestion_pending', 'yes' ) );

		foreach ( self::pending_prunes() as $post_id => $generation ) {
			$filter->addMustNot(
				( new Filter() )
					->addMust( new MatchString( 'post_id', (string) $post_id ) )
					->addMustNot( new MatchString( '_hyve_ingestion_generation', $generation ) )
			);
		}

		return $filter;
	}

	/**
	 * Read an option past this request's cache, so a change another request
	 * made meanwhile is seen.
	 *
	 * @param string $name Option name.
	 *
	 * @return string
	 */
	private static function fresh_option( $name ) {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see a concurrent change.
	}

	/**
	 * The current connection's identity, or '' while Qdrant is inactive.
	 * Connections made before this option existed get one on first use.
	 *
	 * @return string
	 */
	public static function connection_id() {
		if ( 'active' !== self::fresh_option( 'hyve_qdrant_status' ) ) {
			return '';
		}

		$id = self::fresh_option( self::CONNECTION );

		if ( '' === $id ) {
			// Two requests may race here; the first stored value wins.
			add_option( self::CONNECTION, wp_generate_uuid4(), '', false );
			wp_cache_delete( 'notoptions', 'options' );
			$id = self::fresh_option( self::CONNECTION );
		}

		return $id;
	}

	/**
	 * Sources waiting for an older generation to be pruned on the current
	 * connection.
	 *
	 * @return array<int, string> Generation to keep, by source ID.
	 */
	public static function pending_prunes() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = %s", self::CURRENT_GENERATION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh on every search; normally no rows.

		if ( empty( $rows ) ) {
			return [];
		}

		$connection = self::connection_id();
		$pending    = [];

		foreach ( $rows as $row ) {
			$generation = self::parse_marker( (string) $row->meta_value, $connection );

			if ( '' !== $generation ) {
				$pending[ (int) $row->post_id ] = $generation;
			}
		}

		return $pending;
	}

	/**
	 * The generation a source's marker keeps on the current connection.
	 *
	 * @param int $post_id Source ID.
	 *
	 * @return string The generation, or '' when there is no current marker.
	 */
	public static function current_generation( $post_id ) {
		wp_cache_delete( $post_id, 'post_meta' );

		return self::parse_marker( (string) get_post_meta( $post_id, self::CURRENT_GENERATION, true ), self::connection_id() );
	}

	/**
	 * Read a stored `connection|generation` marker for one connection.
	 *
	 * @param string $marker     Stored value.
	 * @param string $connection Connection to match.
	 *
	 * @return string
	 */
	private static function parse_marker( $marker, $connection ) {
		$parts = explode( '|', $marker, 2 );

		return '' !== $connection && 2 === count( $parts ) && $parts[0] === $connection ? $parts[1] : '';
	}

	/**
	 * Record which generation search may return for a source, or clear it.
	 *
	 * @param int         $post_id    Source ID.
	 * @param string|null $generation Generation to keep, or null when nothing older remains.
	 * @param string|null $connection Connection the caller's upload ran on. A marker
	 *                                for any other connection is not written.
	 *
	 * @return void
	 */
	public static function set_current_generation( $post_id, $generation, $connection = null ) {
		if ( null === $generation ) {
			delete_post_meta( $post_id, self::CURRENT_GENERATION );
			return;
		}

		$current = self::connection_id();

		// Qdrant was deactivated, or reconnected, since the caller's upload:
		// its marker would hide the new connection's migrated points.
		if ( '' === $current || ( null !== $connection && $connection !== $current ) ) {
			return;
		}

		update_post_meta( $post_id, self::CURRENT_GENERATION, $current . '|' . $generation );
	}

	/**
	 * Search collection.
	 * 
	 * @param array<float> $embeddings Embeddings.
	 * @param float        $score_threshold Cosine similarity threshold.
	 * 
	 * @return array<array<string, mixed>>|\WP_Error
	 */
	public function search( $embeddings, $score_threshold ) {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$schema = $this->ensure_schema();

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		try {
			$search   = (
				new SearchRequest(
					new VectorStruct( $embeddings, 'embeddings' )
				)
			)
			->setLimit( self::SEARCH_LIMIT )
			->setFilter( $this->visible_points_filter() )
			->setScoreThreshold( $score_threshold )
			->setWithPayload( true );
			$response = $client->collections( self::COLLECTION_NAME )->points()->search( $search );

			// Any completed search means the service recovered.
			delete_option( self::ERROR_OPTION_KEY );

			if ( empty( $response['result'] ) ) {
				return [];
			}

			$results = $response['result'];

			$payload = array_map(
				function ( $result ) {
					$payload          = $result['payload'];
					$payload['score'] = $result['score'];
					return $payload;
				},
				$results
			);

			return $payload;
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Disconnect Qdrant Integration.
	 *
	 * @since 1.3.0
	 *  
	 * @return bool|\WP_Error
	 */
	public function disconnect() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$schema = $this->ensure_schema();

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		try {
			$response = $client->collections( self::COLLECTION_NAME )->points()->deleteByFilter(
				( new Filter() )->addMust( self::site_condition() )
			);

			return 'acknowledged' === $response['result']['status'];
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'collection_error', self::throwable_message( $e ) );
		}
	}

	/**
	 * Delete every point of this site, recording a failure like other calls.
	 *
	 * @return bool|\WP_Error
	 */
	private function delete_site_points() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		try {
			$response = $client->collections( self::COLLECTION_NAME )->points()->deleteByFilter(
				( new Filter() )->addMust( self::site_condition() )
			);
			delete_option( self::ERROR_OPTION_KEY );

			return 'acknowledged' === $response['result']['status'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Count this site's points.
	 *
	 * @return int|\WP_Error
	 */
	private function count_site_points() {
		$client = $this->ensure_client();

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$schema = $this->ensure_schema();

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		try {
			$response = $client->collections( self::COLLECTION_NAME )->points()->count(
				( new Filter() )->addMust( self::site_condition() ),
				true
			);

			return (int) $response['result']['count'];
		} catch ( \Throwable $e ) {
			return $this->handle_exception( $e );
		}
	}

	/**
	 * Replace this site's points on this cluster with every local chunk:
	 * delete them, then start a new connection with every row waiting for
	 * the migration. Due until every write is stored, so a failed one is
	 * retried.
	 *
	 * @return true|\WP_Error
	 */
	private function reset() {
		global $wpdb;

		$target = $this->client_target();
		$error  = new \WP_Error( 'qdrant_state_error', __( 'Hyve could not save the Qdrant connection state. Please try again.', 'hyve-lite' ) );

		if ( ! self::set_reset_pending( $target, true ) ) {
			return $error;
		}

		$cleared = $this->delete_site_points();

		if ( true !== $cleared ) {
			return is_wp_error( $cleared ) ? $cleared : new \WP_Error( 'collection_error', __( 'Qdrant did not confirm the clean-up.', 'hyve-lite' ) );
		}

		// Target first: a worker for the old cluster must not find its own
		// target still recorded. Then no markers and a new identity, so an
		// import still finishing for the old connection cannot write one.
		if ( ! self::store( self::TARGET, $target ) ) {
			return $error;
		}

		delete_post_meta_by_key( self::CURRENT_GENERATION );

		$markers = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = %s", self::CURRENT_GENERATION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see the delete.

		if ( 0 !== $markers || ! self::store( self::CONNECTION, wp_generate_uuid4() ) || false === DB_Table::instance()->update_storage( 'WordPress', 'Qdrant' ) || ! self::store( self::SITE, self::site_key(), null ) ) {
			return $error;
		}

		self::set_reset_pending( $target, false );

		return true;
	}

	/**
	 * Write an option and confirm it is stored, past a stale cache.
	 *
	 * @param string    $name     Option name.
	 * @param string    $value    Value.
	 * @param bool|null $autoload Autoload.
	 *
	 * @return bool
	 */
	private static function store( $name, $value, $autoload = false ) {
		update_option( $name, $value, $autoload );

		if ( self::fresh_option( $name ) !== $value ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			update_option( $name, $value, $autoload );
		}

		return self::fresh_option( $name ) === $value;
	}

	/**
	 * Show the migration of every row not yet in Qdrant, and schedule it.
	 *
	 * @return void
	 */
	private static function start_migration() {
		$total = DB_Table::instance()->get_unmigrated_count();

		if ( 0 !== $total ) {
			update_option(
				'hyve_qdrant_migration',
				[
					'total'       => (int) $total,
					'current'     => 0,
					'in_progress' => true,
				]
			);

			self::schedule_migration();
		}
	}

	/**
	 * Whether a cluster's reset is still due.
	 *
	 * @param string $target Cluster.
	 *
	 * @return bool
	 */
	private static function reset_pending( $target ) {
		return '' !== self::fresh_option( self::RESET_PENDING . md5( $target ) );
	}

	/**
	 * Mark a cluster's reset due, or done.
	 *
	 * @param string $target Cluster.
	 * @param bool   $due    Whether its reset is due.
	 *
	 * @return bool Whether the stored state now matches.
	 */
	private static function set_reset_pending( $target, $due ) {
		$name = self::RESET_PENDING . md5( $target );

		if ( $due ) {
			return self::store( $name, '1' );
		}

		delete_option( $name );

		if ( self::reset_pending( $target ) ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			delete_option( $name );
		}

		return ! self::reset_pending( $target );
	}

	/**
	 * Scheme, host and port this client talks to, or '' without a client.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function client_target() {
		$parts = Qdrant_Endpoint::config_parts( $this->endpoint );

		return null === $parts ? '' : implode( ':', $parts );
	}

	/**
	 * Matches this site's points. Points carry get_site_url() as it was when
	 * written, whose scheme follows the request (WP-CLI and some crons write
	 * http on an https site), so every scheme and slash variant counts.
	 *
	 * @since 2.1.0
	 *
	 * @return MatchAny
	 */
	private static function site_condition() {
		$urls = [];

		foreach ( array_unique( [ self::site_key(), (string) preg_replace( '#^https?://#i', '', untrailingslashit( (string) get_site_url() ) ) ] ) as $site ) {
			foreach ( [ 'http://', 'https://' ] as $scheme ) {
				$urls[] = $scheme . $site;
				$urls[] = $scheme . $site . '/';
			}
		}

		return new MatchAny( 'website_url', $urls );
	}

	/**
	 * Create the website_url index on a connection made before it existed,
	 * before the first filter that names it: hosted clusters refuse filters
	 * on unindexed fields. A failure is retried after a delay.
	 *
	 * @since 2.1.0
	 *
	 * @return true|\WP_Error
	 */
	private function ensure_schema() {
		if ( self::SCHEMA_VERSION <= (int) get_option( self::SCHEMA, 0 ) ) {
			return true;
		}

		if ( (int) get_option( self::UPGRADE_RETRY_AT, 0 ) > time() ) {
			return new \WP_Error( 'collection_error', self::safe_message( 0 ) );
		}

		$index = $this->ensure_payload_index();

		if ( is_wp_error( $index ) ) {
			update_option( self::UPGRADE_RETRY_AT, time() + self::MIGRATE_RETRY_DELAY, false );
			return $index;
		}

		update_option( self::SCHEMA, self::SCHEMA_VERSION );

		return true;
	}

	/**
	 * Upload this site's chunks again when its points are not under its
	 * current URL: the site moved since they were uploaded, or, for a
	 * connection made before this check existed, none carry its URL.
	 * Points under an old URL are left alone: on a staging copy they are
	 * the production site's, and search no longer matches them.
	 *
	 * Also resets the saved cluster when the connection state is another
	 * cluster's (overlapping settings saves) or its reset did not finish.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	private static function check_site() {
		$check = (int) get_option( self::CHECKED_AT, 0 ) <= time() - self::CHECK_INTERVAL;

		if ( ( ! $check && ! self::reconcile_due() ) || (int) get_option( self::UPGRADE_RETRY_AT, 0 ) > time() ) {
			return;
		}

		$lock = self::acquire_lock( self::RESET_LOCK );

		// Another reset is running; it stays due until one completes.
		if ( false === $lock ) {
			return;
		}

		try {
			self::reconcile();
		} finally {
			self::release_lock( $lock, self::RESET_LOCK );
		}
	}

	/**
	 * Whether the saved cluster's reset is due: the connection state is
	 * another cluster's (overlapping settings saves), or its reset did not
	 * finish.
	 *
	 * @param string $target Saved cluster.
	 *
	 * @return bool
	 */
	private static function reset_due( $target ) {
		return '' !== $target && ( ! in_array( self::fresh_option( self::TARGET ), [ '', $target ], true ) || self::reset_pending( $target ) );
	}

	/**
	 * Whether a reset or an upload under the site's URL is unfinished, so
	 * Qdrant may lack this site's chunks.
	 *
	 * @return bool
	 */
	private static function reconcile_due() {
		// '' is a connection from before this check, until its points are confirmed.
		return self::reset_due( self::instance()->client_target() ) || self::fresh_option( self::SITE ) !== self::site_key();
	}

	/**
	 * Reset the saved cluster, or upload under a new URL, under the reset lock.
	 *
	 * @return void
	 */
	private static function reconcile() {
		$qdrant  = self::instance();
		$current = self::site_key();
		// Read again: the reset that held the lock may have completed it.
		$stored = self::fresh_option( self::SITE );
		$reset  = self::reset_due( $qdrant->client_target() );

		if ( ! $reset && $stored === $current && (int) get_option( self::CHECKED_AT, 0 ) > time() - self::CHECK_INTERVAL ) {
			return;
		}

		// Unconfirmed, or due a periodic count: every stored row needs a
		// point under this site's URL. Fewer means the site moved, or the
		// cluster lost them.
		if ( ! $reset && ( '' === $stored || $stored === $current ) ) {
			$lacks = self::lacks_points( $qdrant );

			if ( is_wp_error( $lacks ) || ( ! $lacks && ! self::store( self::SITE, $current, null ) ) ) {
				update_option( self::UPGRADE_RETRY_AT, time() + self::MIGRATE_RETRY_DELAY, false );
				return;
			}

			if ( ! $lacks ) {
				update_option( self::CHECKED_AT, time(), false );
				return;
			}
		}

		// Replace this site's points under its current URL with every local
		// chunk, one point each. Points under an old URL stay: on a staging
		// copy they are the production site's.
		$schema = $qdrant->ensure_schema();
		$result = is_wp_error( $schema ) ? $schema : $qdrant->reset();

		if ( is_wp_error( $result ) ) {
			update_option( self::UPGRADE_RETRY_AT, time() + self::MIGRATE_RETRY_DELAY, false );
			return;
		}

		update_option( self::CHECKED_AT, time(), false );
		self::start_migration();
	}

	/**
	 * Whether the cluster holds fewer of this site's points than rows
	 * marked as stored there.
	 *
	 * @param Qdrant_API $qdrant Client.
	 *
	 * @return bool|\WP_Error
	 */
	private static function lacks_points( $qdrant ) {
		global $wpdb;

		$rows = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE storage = %s', $wpdb->prefix . 'hyve', 'Qdrant' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A failed count must not read as none.

		if ( null === $rows ) {
			return new \WP_Error( 'qdrant_state_error', __( 'Hyve could not save the Qdrant connection state. Please try again.', 'hyve-lite' ) );
		}

		if ( (int) $rows < 1 ) {
			return false;
		}

		$count = $qdrant->count_site_points();

		return is_wp_error( $count ) ? $count : $count < (int) $rows;
	}

	/**
	 * Message for a caught throwable.
	 *
	 * The Qdrant client throws a bare Error on a response-less
	 * RequestException (for example, a TLS verification failure), so give
	 * a readable cause.
	 *
	 * @since 2.0.5
	 *
	 * @param \Throwable $e The throwable.
	 *
	 * @return string
	 */
	private static function throwable_message( $e ) {
		return self::safe_message( $e instanceof \Exception ? (int) $e->getCode() : 0 );
	}

	/**
	 * Message for a failed call that names no URL and repeats nothing the
	 * endpoint sent: the endpoint is admin-chosen and may be an internal
	 * service (Codeinwp/hyve#413).
	 *
	 * @since 2.1.0
	 *
	 * @param int $code HTTP status, or 0 when there was no response.
	 *
	 * @return string
	 */
	private static function safe_message( $code ) {
		$message = self::get_error_message_for_code( $code );

		if ( null !== $message ) {
			return $message;
		}

		if ( $code >= 400 && $code < 600 ) {
			// translators: %d: HTTP status code.
			return sprintf( __( 'Qdrant returned an error (HTTP %d).', 'hyve-lite' ), $code );
		}

		return __( 'Hyve could not connect to Qdrant.', 'hyve-lite' );
	}

	/**
	 * Migrate Data to Qdrant.
	 * 
	 * @return void
	 */
	public function migrate_data() {
		$token = self::acquire_lock();

		if ( false === $token ) {
			return;
		}

		try {
			// A second request may still cache the overdue event in autoloaded options.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( self::MIGRATE_RETRY_AT, 'options' );
			$next     = wp_next_scheduled( self::MIGRATE_HOOK );
			$retry_at = (int) get_option( self::MIGRATE_RETRY_AT, 0 );

			// A cron worker may already have captured the event recovered at shutdown.
			if ( $retry_at > time() ) {
				if ( false !== $next && $next <= time() ) {
					wp_unschedule_event( $next, self::MIGRATE_HOOK );
				}
				self::schedule_migration( $retry_at - time() );
				return;
			}

			// Another request may have recovered the event before this shutdown runs.
			if ( 'shutdown' === current_action() && ( false === $next || $next > time() - self::MIGRATE_RETRY_DELAY ) ) {
				return;
			}

			// WP-Cron consumes its event before dispatch; shutdown recovery must do the same.
			if ( false !== $next && $next <= time() ) {
				wp_unschedule_event( $next, self::MIGRATE_HOOK );
			}

			delete_option( self::MIGRATE_RETRY_AT );
			$this->migrate_batch();
		} finally {
			self::release_lock( $token );
		}
	}

	/**
	 * Upload one batch of local vectors and schedule the next.
	 *
	 * @since 2.0.5
	 *
	 * @return void
	 */
	private function migrate_batch() {
		if ( ! self::is_active() ) {
			$this->finish_migration();
			return;
		}

		// Read first: a reconnect or move after this, while the points take the
		// site URL, invalidates the batch rather than marking stale points.
		$connection = self::connection_id();
		$db_table   = DB_Table::instance();
		$posts      = $db_table->get_unmigrated();

		if ( empty( $posts ) ) {
			$this->finish_migration();
			return;
		}

		$points   = [];
		$uploaded = [];

		foreach ( $posts as $post ) {
			$embeddings = json_decode( $post->embeddings, true );

			if ( ! is_array( $embeddings ) || empty( $embeddings ) ) {
				// Unreadable vector: normalise it to the empty form the
				// query excludes, so the row is neither moved nor retried.
				$db_table->update( intval( $post->id ), [ 'embeddings' => '[]' ] );
				continue;
			}

			$uploaded[] = intval( $post->id );

			// A stable id makes a retried batch overwrite rather than duplicate
			// points Qdrant stored before the first response was lost.
			$points[] = [
				'id'         => self::point_id( 'row-' . $post->id ),
				'embeddings' => $embeddings,
				'data'       => [
					'post_id'      => $post->post_id,
					'post_title'   => $post->post_title,
					'post_content' => $post->post_content,
					'token_count'  => $post->token_count,
					'website_url'  => get_site_url(),
				],
			];
		}

		$target = self::fresh_option( self::TARGET );

		// Built before a switch to another cluster; a worker built after it uploads.
		if ( '' !== $target && $target !== $this->client_target() ) {
			self::schedule_migration();
			return;
		}

		$success = empty( $points ) ? true : $this->add_points( $points );

		if ( is_wp_error( $success ) || true !== $success ) {
			// A transient failure keeps the batch local and tries again later;
			// chat keeps answering from the local vectors meanwhile. A terminal
			// error has already marked Qdrant inactive, which ends the migration.
			if ( ! is_wp_error( $success ) ) {
				update_option(
					self::ERROR_OPTION_KEY,
					[
						'code'     => 'incomplete',
						'message'  => __( 'Qdrant did not confirm the upload.', 'hyve-lite' ),
						'date'     => wp_date( 'c' ),
						'provider' => 'Qdrant',
					]
				);
			}

			if ( self::is_active() ) {
				update_option( self::MIGRATE_RETRY_AT, time() + self::MIGRATE_RETRY_DELAY, false );
				self::schedule_migration( self::MIGRATE_RETRY_DELAY );
			} else {
				$this->finish_migration();
			}

			return;
		}

		// Rows stay unmigrated if a reconnect or move reset the connection meanwhile.
		$db_table->mark_uploaded( $uploaded, $connection, $this->client_target() );

		if ( 0 !== $db_table->get_unmigrated_count() ) {
			self::schedule_migration( 10 );
			return;
		}

		$this->finish_migration();
	}

	/**
	 * Mark the migration as no longer running.
	 *
	 * @since 2.0.5
	 *
	 * @return void
	 */
	private function finish_migration() {
		delete_option( self::MIGRATE_RETRY_AT );
		$migration_status = get_option( 'hyve_qdrant_migration', [] );

		if ( empty( $migration_status ) ) {
			return;
		}

		$migration_status['in_progress'] = false;
		update_option( 'hyve_qdrant_migration', $migration_status );
	}

	/**
	 * Persist a Qdrant service error and reconcile the connection status.
	 *
	 * Surfaces the failure in the dashboard notice and, for errors that mean
	 * the integration is no longer usable (revoked key, or a missing collection
	 * or cluster), marks the connection inactive so the UI stops reporting a
	 * connection that no longer works.
	 *
	 * @since 1.4.2
	 *
	 * @param \Throwable $e The caught exception.
	 *
	 * @return \WP_Error
	 */
	private function handle_exception( $e ) {
		$code    = $e instanceof \Exception ? $e->getCode() : 0;
		$message = self::throwable_message( $e );

		update_option(
			self::ERROR_OPTION_KEY,
			[
				'code'     => $code,
				'message'  => $message,
				'date'     => wp_date( 'c' ),
				'provider' => 'Qdrant',
			]
		);

		if ( in_array( $code, [ 401, 403, 404 ], true ) && ! $this->switching ) {
			update_option( 'hyve_qdrant_status', 'inactive' );
		}

		return new \WP_Error( 'collection_error', $message );
	}

	/**
	 * Get an actionable message for a Qdrant error code.
	 *
	 * @since 1.4.2
	 *
	 * @param int|string $code The error code.
	 *
	 * @return string|null The message, or null when the code is unmapped.
	 */
	public static function get_error_message_for_code( $code ) {
		$credentials = __( 'Hyve could not authenticate with Qdrant. Please check your API key and endpoint URL in the Integrations settings.', 'hyve-lite' );

		$messages = [
			401 => $credentials,
			403 => $credentials,
			404 => __( 'Your Qdrant collection or cluster could not be reached. It may have been deleted or paused. Please check your Qdrant instance and reconnect.', 'hyve-lite' ),
		];

		return isset( $messages[ $code ] ) ? $messages[ $code ] : null;
	}

	/**
	 * Qdrant Status.
	 *
	 * @since 1.3.0
	 *
	 * @phpstan-impure
	 *
	 * @return bool
	 */
	public static function is_active() {
		return 'active' === get_option( 'hyve_qdrant_status', 'inactive' );
	}

	/**
	 * Qdrant Migration Status.
	 * 
	 * @since 1.3.0
	 * 
	 * @return array{}|array{total: int, current: int, in_progress: bool, error?: string}
	 */
	public static function migration_status() {
		$status = get_option( 'hyve_qdrant_migration', [] );

		if ( ! self::is_active() ) {
			return is_array( $status ) ? $status : [];
		}

		self::check_site();
		$status = get_option( 'hyve_qdrant_migration', [] );

		// Report what is actually left in the table rather than a counter the
		// cron may never have advanced.
		$remaining = DB_Table::instance()->get_unmigrated_count();

		if ( 0 !== $remaining ) {
			self::rearm_migration();
		}

		// A failed count is shown as unfinished, like a pending reset.
		$due       = self::reconcile_due() || false === $remaining;
		$remaining = (int) $remaining;

		// An unfinished reset or URL change uploads every row again.
		if ( $due ) {
			$remaining += DB_Table::instance()->get_count_by_storage( 'Qdrant' );
		}

		$total  = max( (int) ( $status['total'] ?? 0 ), $remaining );
		$status = [
			'total'       => $total,
			'current'     => max( 0, $total - $remaining ),
			'in_progress' => $remaining > 0 || $due,
		];

		$error = get_option( self::ERROR_OPTION_KEY, false );

		if ( $status['in_progress'] && is_array( $error ) && ! empty( $error['date'] ) ) {
			// Fixed text by code: an earlier version stored the remote reply.
			$status['error'] = is_numeric( $error['code'] ?? 0 ) ? self::safe_message( (int) ( $error['code'] ?? 0 ) ) : (string) ( $error['message'] ?? '' );
		}

		// A failed attempt waits for its retry.
		if ( $due && ! isset( $status['error'] ) && (int) get_option( self::UPGRADE_RETRY_AT, 0 ) > time() ) {
			$status['error'] = __( 'this site\'s data could not be replaced', 'hyve-lite' );
		}

		return $status;
	}

	/**
	 * Random Hash.
	 * 
	 * @since 1.3.0
	 * 
	 * @return string
	 */
	public static function random_hash() {
		return self::format_uuid( random_bytes( 16 ) );
	}

	/**
	 * Stable point id for a chunk of this site.
	 *
	 * @since 2.0.5
	 *
	 * @param string $key What the point represents, e.g. the chunk row id.
	 *
	 * @return string
	 */
	public static function point_id( $key ) {
		// The site key, not get_site_url(): its scheme follows the request.
		return self::format_uuid( md5( self::site_key() . '|' . $key, true ) );
	}

	/**
	 * The site's address without scheme or trailing slash. Read from the
	 * option, not get_site_url(), so per-request filters cannot flip it.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public static function site_key() {
		return (string) preg_replace( '#^https?://#i', '', untrailingslashit( trim( (string) get_option( 'siteurl' ) ) ) );
	}

	/**
	 * Lay 16 bytes out as a version 4 UUID, the id format Qdrant accepts.
	 *
	 * @param string $data 16 bytes.
	 *
	 * @return string
	 */
	private static function format_uuid( $data ) {
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}
}

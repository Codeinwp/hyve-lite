<?php
/**
 * In-memory Qdrant REST server for unit tests.
 *
 * @package Codeinwp\HyveLite
 */

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use ThemeIsle\HyveLite\Qdrant_API;

/**
 * Answers the Qdrant routes the plugin uses, evaluating filters like the
 * real server: keyword matches compare typed values, and strict mode refuses
 * a filter on a field without an index.
 */
class Hyve_Fake_Qdrant {

	/**
	 * Collections by name: points by id, and indexed fields.
	 *
	 * @var array<string, array{points: array<string, array{vector: array<int, float>, payload: array<string, mixed>}>, indexes: array<int, string>}>
	 */
	public $collections = [];

	/**
	 * Refuse filters on unindexed fields, as hosted clusters do.
	 *
	 * @var bool
	 */
	public $strict = false;

	/**
	 * Requests received: method, path, decoded body.
	 *
	 * @var array<int, array{method: string, path: string, body: mixed}>
	 */
	public $requests = [];

	/**
	 * Canned failures: "METHOD path-suffix" => [status, body].
	 *
	 * @var array<string, array{0: int, 1: string}>
	 */
	public $fail = [];

	/**
	 * Runs before each request is answered, e.g. to interleave another request.
	 *
	 * @var (callable(string, string): void)|null
	 */
	public $before = null;

	/**
	 * Create the collection the plugin uses.
	 *
	 * @param array<int, string> $indexes Indexed fields.
	 */
	public function __construct( $indexes = [ 'post_id', '_hyve_ingestion_generation', '_hyve_ingestion_pending' ] ) {
		$this->collections[ Qdrant_API::COLLECTION_NAME ] = [
			'points'  => [],
			'indexes' => $indexes,
		];
	}

	/**
	 * Route the client of a Qdrant_API instance to this server.
	 *
	 * @param Qdrant_API $qdrant Instance built with credentials.
	 *
	 * @return void
	 */
	public function attach( Qdrant_API $qdrant ) {
		self::use_handler( $qdrant, $this );
	}

	/**
	 * Route a client's requests to a Guzzle handler, with the default middleware.
	 *
	 * @param Qdrant_API $qdrant  Instance built with credentials.
	 * @param callable   $handler Handler.
	 * @phpstan-param callable(\Psr\Http\Message\RequestInterface, array<string, mixed>): \GuzzleHttp\Promise\PromiseInterface $handler
	 *
	 * @return void
	 */
	public static function use_handler( Qdrant_API $qdrant, callable $handler ) {
		$transport_property = new ReflectionProperty( Qdrant\Qdrant::class, 'client' );
		$transport_property->setAccessible( true );
		$transport     = $transport_property->getValue( $qdrant->client );
		$http_property = new ReflectionProperty( Qdrant\Http\GuzzleClient::class, 'client' );
		$http_property->setAccessible( true );
		$config            = $http_property->getValue( $transport )->getConfig();
		$config['handler'] = HandlerStack::create( $handler );
		$http_property->setValue( $transport, new Client( $config ) );
	}

	/**
	 * Store a point.
	 *
	 * @param string               $id      Point id.
	 * @param array<string, mixed> $payload Payload.
	 * @param array<int, float>    $vector  Vector.
	 *
	 * @return void
	 */
	public function put( $id, $payload, $vector = [ 1.0, 0.0, 0.0 ] ) {
		$this->collections[ Qdrant_API::COLLECTION_NAME ]['points'][ $id ] = [
			'vector'  => $vector,
			'payload' => $payload,
		];
	}

	/**
	 * Payloads of the stored points.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function payloads() {
		return array_values( array_column( $this->collections[ Qdrant_API::COLLECTION_NAME ]['points'] ?? [], 'payload' ) );
	}

	/**
	 * Requests whose method and path end match.
	 *
	 * @param string $method Method.
	 * @param string $suffix Path end.
	 *
	 * @return array<int, array{method: string, path: string, body: mixed}>
	 */
	public function requests_to( $method, $suffix ) {
		return array_values(
			array_filter(
				$this->requests,
				function ( $request ) use ( $method, $suffix ) {
					return $method === $request['method'] && str_ends_with( $request['path'], $suffix );
				}
			)
		);
	}

	/**
	 * Guzzle handler.
	 *
	 * @param RequestInterface     $request Request.
	 * @param array<string, mixed> $options Options.
	 *
	 * @return GuzzleHttp\Promise\PromiseInterface
	 */
	public function __invoke( RequestInterface $request, array $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Guzzle handler signature.
		$method = $request->getMethod();
		$path   = $request->getUri()->getPath();
		$body   = json_decode( (string) $request->getBody(), true );

		$this->requests[] = [
			'method' => $method,
			'path'   => $path,
			'body'   => $body,
		];

		if ( is_callable( $this->before ) ) {
			( $this->before )( $method, $path );
		}

		foreach ( $this->fail as $key => $failure ) {
			list( $fail_method, $suffix ) = explode( ' ', $key, 2 );

			if ( $fail_method === $method && str_ends_with( $path, $suffix ) ) {
				return Create::promiseFor( new Response( $failure[0], [], $failure[1] ) );
			}
		}

		return Create::promiseFor( $this->route( $method, $path, is_array( $body ) ? $body : [] ) );
	}

	/**
	 * Answer one request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $body   Body.
	 *
	 * @return Response
	 */
	private function route( $method, $path, $body ) {
		if ( 'GET' === $method && '/collections' === $path ) {
			$names = array_map(
				function ( $name ) {
					return [ 'name' => $name ];
				},
				array_keys( $this->collections )
			);

			return $this->ok( [ 'collections' => $names ] );
		}

		if ( ! preg_match( '#^/collections/([^/]+)(/.*)?$#', $path, $parts ) ) {
			return $this->error( 404, 'Not found' );
		}

		$name = $parts[1];
		$rest = $parts[2] ?? '';

		if ( 'PUT' === $method && '' === $rest ) {
			$this->collections[ $name ] = [
				'points'  => [],
				'indexes' => [],
			];
			return $this->ok( true );
		}

		if ( ! isset( $this->collections[ $name ] ) ) {
			return $this->error( 404, 'Collection not found' );
		}

		$collection = &$this->collections[ $name ];

		if ( isset( $body['filter'] ) ) {
			$missing = array_diff( $this->filter_keys( $body['filter'] ), $collection['indexes'] );

			if ( $this->strict && ! empty( $missing ) ) {
				return $this->error( 400, 'Bad request: Index required but not found for "' . reset( $missing ) . '"' );
			}
		}

		switch ( $method . ' ' . $rest ) {
			case 'PUT /index':
				$collection['indexes'][] = $body['field_name'];
				$collection['indexes']   = array_values( array_unique( $collection['indexes'] ) );
				return $this->ok( [ 'status' => 'acknowledged' ] );

			case 'PUT /points':
				foreach ( $body['points'] as $point ) {
					$collection['points'][ (string) $point['id'] ] = [
						'vector'  => array_values( $point['vector'] )[0],
						'payload' => $point['payload'] ?? [],
					];
				}
				return $this->ok( [ 'status' => 'completed' ] );

			case 'POST /points/delete':
				foreach ( $collection['points'] as $id => $point ) {
					if ( $this->matches( $body['filter'], $point['payload'] ) ) {
						unset( $collection['points'][ $id ] );
					}
				}
				return $this->ok( [ 'status' => 'acknowledged' ] );

			case 'POST /points/payload':
				foreach ( $body['points'] as $id ) {
					if ( isset( $collection['points'][ (string) $id ] ) ) {
						$collection['points'][ (string) $id ]['payload'] = array_merge( $collection['points'][ (string) $id ]['payload'], $body['payload'] );
					}
				}
				return $this->ok( [ 'status' => 'completed' ] );

			case 'POST /points/count':
				$count = 0;
				foreach ( $collection['points'] as $point ) {
					if ( ! isset( $body['filter'] ) || $this->matches( $body['filter'], $point['payload'] ) ) {
						++$count;
					}
				}
				return $this->ok( [ 'count' => $count ] );

			case 'POST /points/search':
				$query   = $body['vector']['vector'] ?? $body['vector'];
				$results = [];
				foreach ( $collection['points'] as $id => $point ) {
					if ( isset( $body['filter'] ) && ! $this->matches( $body['filter'], $point['payload'] ) ) {
						continue;
					}
					$score = $this->cosine( $query, $point['vector'] );
					if ( isset( $body['score_threshold'] ) && $score < $body['score_threshold'] ) {
						continue;
					}
					$results[] = [
						'id'      => $id,
						'score'   => $score,
						'payload' => $point['payload'],
					];
				}
				usort(
					$results,
					function ( $a, $b ) {
						return $b['score'] <=> $a['score'];
					}
				);
				return $this->ok( array_slice( $results, 0, $body['limit'] ?? 10 ) );
		}

		return $this->error( 404, 'Not found' );
	}

	/**
	 * Every payload field a filter names.
	 *
	 * @param array<string, mixed> $filter Filter.
	 *
	 * @return array<int, string>
	 */
	private function filter_keys( $filter ) {
		$keys = [];

		foreach ( [ 'must', 'must_not', 'should' ] as $clause ) {
			foreach ( $filter[ $clause ] ?? [] as $condition ) {
				$keys = array_merge( $keys, isset( $condition['key'] ) ? [ $condition['key'] ] : $this->filter_keys( $condition ) );
			}
		}

		return $keys;
	}

	/**
	 * Whether a payload satisfies a filter.
	 *
	 * @param array<string, mixed> $filter  Filter.
	 * @param array<string, mixed> $payload Payload.
	 *
	 * @return bool
	 */
	private function matches( $filter, $payload ) {
		foreach ( $filter['must'] ?? [] as $condition ) {
			if ( ! $this->condition( $condition, $payload ) ) {
				return false;
			}
		}

		foreach ( $filter['must_not'] ?? [] as $condition ) {
			if ( $this->condition( $condition, $payload ) ) {
				return false;
			}
		}

		if ( ! empty( $filter['should'] ) ) {
			foreach ( $filter['should'] as $condition ) {
				if ( $this->condition( $condition, $payload ) ) {
					return true;
				}
			}
			return false;
		}

		return true;
	}

	/**
	 * Evaluate one condition, or a nested filter.
	 *
	 * @param array<string, mixed> $condition Condition.
	 * @param array<string, mixed> $payload   Payload.
	 *
	 * @return bool
	 */
	private function condition( $condition, $payload ) {
		if ( ! isset( $condition['key'] ) ) {
			return $this->matches( $condition, $payload );
		}

		if ( ! array_key_exists( $condition['key'], $payload ) ) {
			return false;
		}

		$value = $payload[ $condition['key'] ];

		if ( array_key_exists( 'value', $condition['match'] ) ) {
			return $value === $condition['match']['value'];
		}

		return in_array( $value, $condition['match']['any'], true );
	}

	/**
	 * Cosine similarity.
	 *
	 * @param array<int, float> $a Vector.
	 * @param array<int, float> $b Vector.
	 *
	 * @return float
	 */
	private function cosine( $a, $b ) {
		$dot = 0.0;
		$na  = 0.0;
		$nb  = 0.0;

		foreach ( $a as $i => $value ) {
			$dot += $value * ( $b[ $i ] ?? 0.0 );
			$na  += $value * $value;
		}

		foreach ( $b as $value ) {
			$nb += $value * $value;
		}

		return ( $na > 0 && $nb > 0 ) ? $dot / sqrt( $na * $nb ) : 0.0;
	}

	/**
	 * Successful response.
	 *
	 * @param mixed $result Result.
	 *
	 * @return Response
	 */
	private function ok( $result ) {
		return new Response(
			200,
			[ 'content-type' => 'application/json' ],
			(string) wp_json_encode(
				[
					'result' => $result,
					'status' => 'ok',
				]
			)
		);
	}

	/**
	 * Error response shaped like Qdrant's.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Error.
	 *
	 * @return Response
	 */
	private function error( $status, $message ) {
		return new Response( $status, [ 'content-type' => 'application/json' ], (string) wp_json_encode( [ 'status' => [ 'error' => $message ] ] ) );
	}
}

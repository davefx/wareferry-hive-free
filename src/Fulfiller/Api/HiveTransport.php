<?php
/**
 * Hive Merchant API transport.
 *
 * @package Wareferry\Hive
 */

namespace Wareferry\Hive\Fulfiller\Api;

use Wareferry\Hive\Core\Fulfilment\ApiException;
use Wareferry\Hive\Core\Fulfilment\Dto\ApiError;
use Wareferry\Hive\Core\Http\HttpClientInterface;
use Wareferry\Hive\Core\Http\HttpResponse;
use Wareferry\Hive\Fulfiller\Auth\Credentials;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Sends one request to Hive (Bearer API key, JSON) and turns HTTP errors into ApiError codes.
 * It never retries: creating an order twice is worse than failing once, and the core
 * reschedules retryable failures.
 */
final class HiveTransport {

	private const TIMEOUT = 30;

	/**
	 * Credentials.
	 *
	 * @var Credentials
	 */
	private Credentials $credentials;

	/**
	 * HTTP client.
	 *
	 * @var HttpClientInterface
	 */
	private HttpClientInterface $http;

	/**
	 * Constructor.
	 *
	 * @param Credentials         $credentials Credentials.
	 * @param HttpClientInterface $http        HTTP client.
	 */
	public function __construct( Credentials $credentials, HttpClientInterface $http ) {
		$this->credentials = $credentials;
		$this->http        = $http;
	}

	/**
	 * Credentials.
	 */
	public function credentials(): Credentials {
		return $this->credentials;
	}

	/**
	 * Base URL of the configured environment (host and /merchant_api/v2).
	 */
	public function base(): string {
		return Credentials::ENV_PRODUCTION === $this->credentials->get_environment() ? Endpoints::BASE_PRODUCTION : Endpoints::BASE_STAGING;
	}

	/**
	 * Calls one endpoint.
	 *
	 * A list value becomes one comma-separated parameter, the form Hive documents for its
	 * `[in]` filters (`sku_code[in]=A,B`).
	 *
	 * @param string                              $method HTTP method.
	 * @param string                              $path   Path after the base, e.g. Endpoints::PATH_ORDERS.
	 * @param array<string, scalar|array<scalar>> $query  Query parameters.
	 * @param array<string, mixed>|null           $body   JSON body, or null.
	 * @return array<mixed> Decoded JSON object.
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	public function call( string $method, string $path, array $query = array(), ?array $body = null ): array {
		$url   = $this->base() . $path;
		$pairs = array();

		foreach ( $query as $name => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ',', array_map( 'rawurlencode', array_map( 'strval', $value ) ) );
			} else {
				$value = rawurlencode( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value );
			}

			$pairs[] = rawurlencode( $name ) . '=' . $value;
		}

		if ( array() !== $pairs ) {
			$url .= '?' . implode( '&', $pairs );
		}

		return $this->fetch( $method, $url, $body );
	}

	/**
	 * Follows a `pagination.next_page_url` Hive returned. Only links under this environment's
	 * base URL are followed, so a response cannot send the key elsewhere.
	 *
	 * @param string $link Absolute URL or path.
	 * @return array<mixed>
	 * @throws ApiException On a foreign host or a failed call.
	 */
	public function follow( string $link ): array {
		$host = (string) preg_replace( '#^(https://[^/]+).*$#', '$1', $this->base() );
		$url  = 0 === strpos( $link, '/' ) ? $host . $link : $link;

		if ( 0 !== strpos( $url, $this->base() . '/' ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Hive returned a page link to another address.' ) );
		}

		return $this->fetch( 'GET', $url, null );
	}

	/**
	 * Sends the request and decodes the answer.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $url    Full URL.
	 * @param array<string, mixed>|null $body   JSON body, or null.
	 * @return array<mixed>
	 * @throws ApiException On a transport, HTTP or decoding error.
	 */
	private function fetch( string $method, string $url, ?array $body ): array {
		if ( ! $this->credentials->is_complete() ) {
			throw new ApiException( new ApiError( ApiError::CODE_AUTHENTICATION, 'Enter your Hive API key first.' ) );
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->credentials->get_api_key(),
			'Accept'        => 'application/json',
		);

		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		$response = $this->http->request( $method, $url, $headers, null !== $body ? (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '', self::TIMEOUT );

		if ( $response->is_transport_failure() ) {
			throw new ApiException( new ApiError( ApiError::CODE_TRANSPORT, sprintf( 'Hive could not be reached: %s', $response->get_error() ) ) );
		}

		$status = $response->get_status();

		if ( $status >= 400 ) {
			throw new ApiException( self::error( $response ) );
		}

		if ( '' === trim( $response->get_body() ) ) {
			return array();
		}

		$decoded = json_decode( $response->get_body(), true );

		if ( ! is_array( $decoded ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Hive returned a response that is not JSON.', $status ) );
		}

		return $decoded;
	}

	/**
	 * Error for a 4xx or 5xx response. Hive's `Error` body has `errors` in one of three shapes
	 * (field => messages, a list of strings, a list of {message, code, pointer}) and may add
	 * `title` and `status`.
	 *
	 * @param HttpResponse $response Response.
	 */
	private static function error( HttpResponse $response ): ApiError {
		$status   = $response->get_status();
		$decoded  = json_decode( $response->get_body(), true );
		$fields   = array();
		$messages = array();
		$code     = '';
		$title    = '';

		if ( is_array( $decoded ) ) {
			$title  = isset( $decoded['title'] ) && is_string( $decoded['title'] ) ? trim( $decoded['title'] ) : '';
			$errors = $decoded['errors'] ?? null;

			if ( is_array( $errors ) && array() !== $errors && array_keys( $errors ) !== range( 0, count( $errors ) - 1 ) ) {
				foreach ( $errors as $field => $list ) {
					$text = implode( ' ', array_map( 'strval', array_filter( (array) $list, 'is_scalar' ) ) );

					if ( '' !== $text ) {
						$fields[ (string) $field ] = $text;
						$messages[]                = $field . ' ' . $text;
					}
				}
			} elseif ( is_array( $errors ) ) {
				foreach ( $errors as $entry ) {
					if ( is_string( $entry ) && '' !== $entry ) {
						$messages[] = $entry;
					} elseif ( is_array( $entry ) && isset( $entry['message'] ) && is_scalar( $entry['message'] ) ) {
						$messages[] = (string) $entry['message'];

						if ( isset( $entry['pointer'] ) && is_string( $entry['pointer'] ) && '' !== $entry['pointer'] ) {
							$fields[ $entry['pointer'] ] = (string) $entry['message'];
						}

						if ( '' === $code && isset( $entry['code'] ) && is_scalar( $entry['code'] ) ) {
							$code = (string) $entry['code'];
						}
					}
				}
			}
		}

		$message = implode( '; ', $messages );
		$message = '' !== $message ? $message : $title;
		$message = '' !== $message ? $message : sprintf( 'Hive answered HTTP %d.', $status );

		if ( 401 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, 'Hive rejected the API key. Check that it is active and belongs to this environment (production or staging).', $status, $code );
		}

		if ( 403 === $status ) {
			return new ApiError( ApiError::CODE_AUTHENTICATION, sprintf( 'Hive refused access with this API key: %s', $message ), $status, $code );
		}

		if ( 404 === $status ) {
			return new ApiError( ApiError::CODE_NOT_FOUND, $message, $status, $code );
		}

		if ( 415 === $status ) {
			return new ApiError( ApiError::CODE_CONFIGURATION, $message, $status, $code );
		}

		if ( 429 === $status ) {
			return new ApiError( ApiError::CODE_RATE_LIMITED, $message, $status, $code );
		}

		if ( $status >= 500 ) {
			return new ApiError( ApiError::CODE_SERVER, $message, $status, $code );
		}

		return new ApiError( ApiError::CODE_VALIDATION, $message, $status, $code, $fields );
	}
}

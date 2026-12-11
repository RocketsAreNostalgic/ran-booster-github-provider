<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Shared GitHub HTTP request construction, single-hop guarded transport, header
 * normalization, rate-limit/SSO detection, and HTTP/transport classification.
 *
 * @internal
 */
final class GitHubHttpClient {

	public const API_VERSION      = '2022-11-28';
	public const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';
	public const MAX_RETRY_AFTER  = 86400;

	/** @var list<int> */
	public const REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

	/**
	 * Build standard GitHub REST API request headers.
	 *
	 * @return array<string, string>
	 */
	public static function build_headers(
		string $accept = 'application/vnd.github+json',
		string $api_version = self::API_VERSION,
		?string $user_agent = 'RAN-Booster',
		#[\SensitiveParameter] string $token = '',
		?string $content_type = null
	): array {
		$headers = array(
			'Accept'               => $accept,
			'X-GitHub-Api-Version' => $api_version,
		);
		if ( null !== $user_agent ) {
			$headers['User-Agent'] = $user_agent;
		}
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $content_type ) {
			$headers['Content-Type'] = $content_type;
		}

		return $headers;
	}

	/**
	 * Build bounded WordPress HTTP API request arguments with redirects disabled.
	 *
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	public static function build_request_args(
		float|int $timeout,
		#[\SensitiveParameter] array $headers,
		?int $limit_response_size = null,
		?string $method = null,
		#[\SensitiveParameter] ?string $body = null
	): array {
		$arguments = array();
		if ( null !== $method ) {
			$arguments['method'] = $method;
		}
		$arguments['timeout']     = $timeout;
		$arguments['redirection'] = 0;
		if ( null !== $limit_response_size ) {
			$arguments['limit_response_size'] = $limit_response_size;
		}
		$arguments['reject_unsafe_urls'] = true;
		$arguments['headers']            = $headers;
		if ( null !== $body ) {
			$arguments['body'] = $body;
		}

		return $arguments;
	}

	/**
	 * Execute one bounded, non-redirecting GitHub HTTP request with before/after operation-guard checks.
	 *
	 * @param array<string, mixed>                                  $arguments
	 * @param callable(string, string, array<string, mixed>): mixed $transport
	 * @return array{response:mixed,status:int,body:string,wp_error:bool}
	 */
	public static function send(
		string $method,
		string $url,
		#[\SensitiveParameter] array $arguments,
		callable $transport,
		?Closure $assert_operation = null
	): array {
		$request_args                       = $arguments;
		$request_args['redirection']        = 0;
		$request_args['reject_unsafe_urls'] = true;

		$assert_operation?->__invoke();
		$response = $transport( $method, $url, $request_args );
		$assert_operation?->__invoke();

		if ( self::is_wp_error_response( $response ) ) {
			return array(
				'response' => $response,
				'status'   => 0,
				'body'     => '',
				'wp_error' => true,
			);
		}

		if ( ! is_array( $response ) ) {
			return array(
				'response' => $response,
				'status'   => 0,
				'body'     => '',
				'wp_error' => false,
			);
		}

		return array(
			'response' => $response,
			'status'   => self::response_code( $response ),
			'body'     => self::response_body( $response ),
			'wp_error' => false,
		);
	}

	public static function is_redirect_status( int $status ): bool {
		return in_array( $status, self::REDIRECT_STATUSES, true );
	}

	/**
	 * Detect GitHub primary (429, or 403 with x-ratelimit-remaining: 0) and secondary
	 * (403 with numeric or HTTP-date retry-after) rate-limit responses.
	 */
	public static function is_rate_limited_response( mixed $response, int $status ): bool {
		return null !== self::rate_limit_classification( $response, $status );
	}

	/**
	 * Detect GitHub's `X-GitHub-SSO: required` authorization challenge on 403 responses
	 * without retaining or exposing the header's SSO URL.
	 */
	public static function is_sso_required_response( #[\SensitiveParameter] mixed $response, int $status ): bool {
		if ( 403 !== $status ) {
			return false;
		}

		foreach ( self::response_header_values( $response, 'x-github-sso' ) as $value ) {
			if ( 1 === preg_match( '/\Arequired(?:\s*;|\s|\z)/i', trim( $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Canonical classification for GitHub HTTP status codes and primary/secondary rate-limit signals.
	 *
	 * @return 'ok'|'bad_request'|'credential_rejected'|'rate_limited'|'rate_limited_secondary'|'permission_denied'|'not_found'|'gone'|'unprocessable'|'redirect_blocked'|'http_4xx_other'|'http_5xx'|'response_invalid'
	 */
	public static function classify_status( int $status, mixed $response = null ): string {
		if ( $status >= 200 && $status < 300 ) {
			return 'ok';
		}
		if ( 401 === $status ) {
			return 'credential_rejected';
		}
		$rate_limit = self::rate_limit_classification( $response, $status );
		if ( null !== $rate_limit ) {
			return $rate_limit;
		}
		if ( 403 === $status ) {
			return 'permission_denied';
		}
		if ( 404 === $status ) {
			return 'not_found';
		}
		if ( 410 === $status ) {
			return 'gone';
		}
		if ( 422 === $status ) {
			return 'unprocessable';
		}
		if ( 400 === $status ) {
			return 'bad_request';
		}
		if ( self::is_redirect_status( $status ) ) {
			return 'redirect_blocked';
		}
		if ( $status >= 400 && $status < 500 ) {
			return 'http_4xx_other';
		}
		if ( $status >= 500 && $status <= 599 ) {
			return 'http_5xx';
		}

		return 'response_invalid';
	}

	public static function http_failure_reason( int $status ): string {
		return match ( true ) {
			self::is_redirect_status( $status ) => 'redirect_blocked',
			$status >= 400 && $status < 500 => 'http_4xx_other',
			$status >= 500 && $status <= 599 => 'http_5xx',
			default => 'response_invalid',
		};
	}

	/**
	 * Parse Retry-After as whole seconds (1..86400), clamping oversized values and
	 * converting RFC 9110 IMF-fixdate strings relative to $now.
	 */
	public static function rate_limit_retry_after( #[\SensitiveParameter] mixed $response, ?int $now = null ): ?int {
		if ( ! is_array( $response ) ) {
			return null;
		}

		$resolved = null;
		foreach ( self::retry_after_values( $response ) as $value ) {
			$seconds = self::rate_limit_integer( $value, self::MAX_RETRY_AFTER, true );
			if ( null === $seconds ) {
				$retry_at = self::parse_http_date( $value );
				if ( null !== $retry_at ) {
					$delta = $retry_at->getTimestamp() - ( $now ?? time() );
					if ( $delta >= 1 ) {
						$seconds = min( self::MAX_RETRY_AFTER, $delta );
					}
				}
			}
			if ( null !== $seconds && ( null === $resolved || $seconds > $resolved ) ) {
				$resolved = $seconds;
			}
		}

		return $resolved;
	}

	/**
	 * Parse X-RateLimit-Reset as a positive Unix timestamp.
	 */
	public static function rate_limit_reset_at( #[\SensitiveParameter] mixed $response ): ?int {
		if ( ! is_array( $response ) ) {
			return null;
		}

		foreach ( self::split_comma_values( self::response_header_values( $response, 'x-ratelimit-reset' ) ) as $value ) {
			$reset = self::rate_limit_integer( $value, PHP_INT_MAX, false );
			if ( null !== $reset ) {
				return $reset;
			}
		}

		return null;
	}

	/**
	 * Classify a WordPress HTTP transport error into a closed Core transport reason
	 * without exposing raw error text.
	 *
	 * @return 'blocked_by_site'|'http_timeout'|'dns_failed'|'tls_failed'|'transport_other'
	 */
	public static function transport_reason( #[\SensitiveParameter] mixed $error ): string {
		if ( ! is_object( $error ) ) {
			return 'transport_other';
		}

		$code = is_callable( array( $error, 'get_error_code' ) ) ? $error->get_error_code() : null;
		if ( is_string( $code ) ) {
			if ( 'http_request_not_executed' === $code ) {
				return 'blocked_by_site';
			}
			$lower_code = strtolower( $code );
			if ( in_array( $lower_code, array( 'http_request_timed_out', 'http_timeout', 'curl_timeout', 'operation_timedout' ), true ) ) {
				return 'http_timeout';
			}
			if ( in_array( $lower_code, array( 'http_dns_failed', 'dns_failed', 'couldnt_resolve_host' ), true ) ) {
				return 'dns_failed';
			}
			if ( in_array( $lower_code, array( 'http_tls_failed', 'tls_failed', 'ssl_error', 'ssl_connect_error' ), true ) ) {
				return 'tls_failed';
			}
		}

		$message = is_callable( array( $error, 'get_error_message' ) ) ? $error->get_error_message() : null;
		if ( ! is_string( $message ) || '' === trim( $message ) ) {
			return 'transport_other';
		}

		if ( 1 === preg_match( '/\bcurl\s+error\s+28\b|\btimed\s*out\b|\btimeout\b/i', $message ) ) {
			return 'http_timeout';
		}
		if ( 1 === preg_match( '/\bcurl\s+error\s+(?:5|6)\b|could\s+not\s+resolve|name\s+or\s+service\s+not\s+known|\bgetaddrinfo\b/i', $message ) ) {
			return 'dns_failed';
		}
		if ( 1 === preg_match( '/\bcurl\s+error\s+(?:35|51|53|54|58|59|60|66|77|80|83|90|91)\b|\bssl\s+certificate\b|\bssl:\s|\btls\b/i', $message ) ) {
			return 'tls_failed';
		}

		return 'transport_other';
	}

	public static function http_source_code( #[\SensitiveParameter] mixed $error ): ?string {
		$code = is_object( $error ) && is_callable( array( $error, 'get_error_code' ) ) ? $error->get_error_code() : null;

		return is_string( $code ) ? 'wp_http.' . $code : null;
	}

	public static function is_wp_error_response( mixed $response ): bool {
		if ( function_exists( __NAMESPACE__ . '\\is_wp_error' ) || function_exists( 'is_wp_error' ) ) {
			return is_wp_error( $response );
		}

		return $response instanceof \WP_Error;
	}

	public static function response_code( mixed $response ): int {
		if ( ! is_array( $response ) ) {
			return 0;
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_response_code' ) || function_exists( 'wp_remote_retrieve_response_code' ) ) {
			return (int) wp_remote_retrieve_response_code( $response );
		}

		$code = is_array( $response['response'] ?? null ) ? ( $response['response']['code'] ?? 0 ) : 0;

		return is_int( $code ) || ( is_string( $code ) && is_numeric( $code ) ) ? (int) $code : 0;
	}

	public static function response_body( mixed $response ): string {
		if ( ! is_array( $response ) ) {
			return '';
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_body' ) || function_exists( 'wp_remote_retrieve_body' ) ) {
			return (string) wp_remote_retrieve_body( $response );
		}

		return is_string( $response['body'] ?? null ) ? $response['body'] : '';
	}

	/**
	 * Report whether a named header is present on the HTTP response, even when its value is empty.
	 */
	public static function has_response_header( mixed $response, string $header ): bool {
		if ( ! is_array( $response ) ) {
			return false;
		}

		$headers = $response['headers'] ?? null;
		if ( is_array( $headers ) ) {
			$needle = strtolower( $header );
			foreach ( array_keys( $headers ) as $name ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					return true;
				}
			}
			return false;
		}

		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			return null !== $headers->getValues( $header ) || null !== $headers->getValues( strtolower( $header ) );
		}

		if ( $headers instanceof \ArrayAccess ) {
			return $headers->offsetExists( $header ) || $headers->offsetExists( strtolower( $header ) );
		}

		return array() !== self::response_header_values( $response, $header );
	}

	/**
	 * Return one normalized header string, preserving array-valued duplicate headers.
	 */
	public static function response_header( mixed $response, string $header ): string {
		$values = array();
		foreach ( self::response_header_values( $response, $header ) as $value ) {
			if ( '' !== trim( $value ) ) {
				$values[] = $value;
			}
		}

		if ( array() === $values ) {
			return '';
		}
		if ( 1 === count( $values ) ) {
			return $values[0];
		}

		$trimmed = array_values( array_unique( array_map( 'trim', $values ) ) );
		if ( 1 === count( $trimmed ) ) {
			return $values[0];
		}

		return implode( ', ', $values );
	}

	/**
	 * Return all string values carried by a response header, reading individual lines from
	 * WordPress Requests header objects via getValues() when available so duplicate headers
	 * are not lost to comma-joining.
	 *
	 * @return list<string>
	 */
	public static function response_header_values( mixed $response, string $header ): array {
		if ( ! is_array( $response ) ) {
			return array();
		}

		$headers = $response['headers'] ?? null;
		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			$values = $headers->getValues( $header );
			if ( null === $values ) {
				$values = $headers->getValues( strtolower( $header ) );
			}

			return self::header_value_list( $values );
		}

		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_header' ) || function_exists( 'wp_remote_retrieve_header' ) ) {
			return self::header_value_list( wp_remote_retrieve_header( $response, $header ) );
		}

		if ( is_array( $headers ) ) {
			if ( array_key_exists( $header, $headers ) ) {
				return self::header_value_list( $headers[ $header ] );
			}
			$needle = strtolower( $header );
			foreach ( $headers as $name => $value ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					return self::header_value_list( $value );
				}
			}

			return array();
		}

		if ( $headers instanceof \ArrayAccess ) {
			$lower = strtolower( $header );
			if ( $headers->offsetExists( $header ) ) {
				return self::header_value_list( $headers->offsetGet( $header ) );
			}
			if ( $headers->offsetExists( $lower ) ) {
				return self::header_value_list( $headers->offsetGet( $lower ) );
			}
		}

		return array();
	}

	/**
	 * Classify a GitHub response as primary (`rate_limited`), secondary (`rate_limited_secondary`),
	 * or not rate limited (`null`).
	 *
	 * @return 'rate_limited'|'rate_limited_secondary'|null
	 */
	private static function rate_limit_classification( mixed $response, int $status ): ?string {
		if ( 429 !== $status && 403 !== $status ) {
			return null;
		}

		$has_zero_remaining     = false;
		$has_positive_remaining = false;
		foreach ( self::split_comma_values( self::response_header_values( $response, 'x-ratelimit-remaining' ) ) as $remaining ) {
			$trimmed = trim( $remaining );
			if ( '0' === $trimmed ) {
				$has_zero_remaining = true;
			} elseif ( 1 === preg_match( '/\A[1-9][0-9]*\z/', $trimmed ) ) {
				$has_positive_remaining = true;
			}
		}

		$has_retry_after = self::has_valid_retry_after( $response );

		if ( 403 === $status ) {
			if ( $has_zero_remaining ) {
				return 'rate_limited';
			}

			return $has_retry_after ? 'rate_limited_secondary' : null;
		}

		if ( $has_zero_remaining ) {
			return 'rate_limited';
		}
		if ( $has_positive_remaining && $has_retry_after ) {
			return 'rate_limited_secondary';
		}

		return 'rate_limited';
	}

	private static function has_valid_retry_after( mixed $response ): bool {
		foreach ( self::retry_after_values( $response ) as $value ) {
			$trimmed = trim( $value );
			if ( '' === $trimmed ) {
				continue;
			}
			if ( 1 === preg_match( '/\A\d+\z/', $trimmed ) || null !== self::parse_http_date( $trimmed ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract individual Retry-After values even when a Requests header dictionary
	 * joined repeated headers with commas, while keeping HTTP-date commas intact.
	 *
	 * @return list<string>
	 */
	private static function retry_after_values( mixed $response ): array {
		$values = array();
		foreach ( self::response_header_values( $response, 'retry-after' ) as $raw ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				continue;
			}
			if ( ! str_contains( $trimmed, ',' ) || null !== self::parse_http_date( $trimmed ) ) {
				$values[] = $trimmed;
				continue;
			}
			$parts = preg_split( '/,(?!\s*\d{2}\s+[A-Za-z]{3}\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+GMT)/', $trimmed );
			if ( ! is_array( $parts ) ) {
				$values[] = $trimmed;
				continue;
			}
			foreach ( $parts as $part ) {
				$candidate = trim( $part );
				if ( '' !== $candidate ) {
					$values[] = $candidate;
				}
			}
		}

		return $values;
	}

	/**
	 * Split comma-joined numeric/token header lines into individual trimmed values.
	 *
	 * @param list<string> $raw_values
	 * @return list<string>
	 */
	private static function split_comma_values( array $raw_values ): array {
		$values = array();
		foreach ( $raw_values as $raw ) {
			foreach ( explode( ',', $raw ) as $part ) {
				$trimmed = trim( $part );
				if ( '' !== $trimmed ) {
					$values[] = $trimmed;
				}
			}
		}

		return $values;
	}

	private static function parse_http_date( string $value ): ?DateTimeImmutable {
		$trimmed  = trim( $value );
		$retry_at = DateTimeImmutable::createFromFormat(
			'!' . self::HTTP_DATE_FORMAT,
			$trimmed,
			new DateTimeZone( 'GMT' )
		);

		return false !== $retry_at && $retry_at->format( self::HTTP_DATE_FORMAT ) === $trimmed ? $retry_at : null;
	}

	private static function rate_limit_integer( mixed $value, int $maximum, bool $clamp ): ?int {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trimmed = trim( $value );
		if ( 1 !== preg_match( '/\A[0-9]+\z/', $trimmed ) ) {
			return null;
		}
		$normalized = ltrim( $trimmed, '0' );
		if ( '' === $normalized ) {
			return null;
		}
		$number = filter_var(
			$normalized,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => $maximum,
				),
			)
		);
		if ( false !== $number ) {
			return $number;
		}

		return $clamp ? $maximum : null;
	}

	/**
	 * @return list<string>
	 */
	private static function header_value_list( mixed $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) ) {
				$list[] = $item;
			}
		}

		return $list;
	}
}

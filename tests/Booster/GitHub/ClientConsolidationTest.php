<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWpError.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy;
use RAN\BoosterGitHubProvider\V1\GitHubHttpClient;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\GitHubRepositoryIdentity;
use RAN\BoosterGitHubProvider\V1\RepositoryBrowser;
use RAN\BoosterGitHubProvider\V1\RepositoryWebhookClient;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\RepositoryReference;
use RuntimeException;

final class ClientConsolidationTest extends TestCase {

	/** @return array<string, array{int, array<string, mixed>, string, bool}> */
	public static function status_classifications(): array {
		return array(
			'200 ok'                        => array( 200, array(), 'ok', false ),
			'201 created'                   => array( 201, array(), 'ok', false ),
			'204 no content'                => array( 204, array(), 'ok', false ),
			'302 redirect blocked'          => array( 302, array(), 'redirect_blocked', false ),
			'307 redirect blocked'          => array( 307, array(), 'redirect_blocked', false ),
			'400 bad request'               => array( 400, array(), 'bad_request', false ),
			'401 credential rejected'       => array( 401, array(), 'credential_rejected', false ),
			'403 permission denied'         => array( 403, array(), 'permission_denied', false ),
			'403 primary rate limit'        => array( 403, array( 'headers' => array( 'X-RateLimit-Remaining' => '0' ) ), 'rate_limited', true ),
			'403 secondary retry seconds'   => array( 403, array( 'headers' => array( 'Retry-After' => '120' ) ), 'rate_limited_secondary', true ),
			'403 secondary retry http date' => array( 403, array( 'headers' => array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ) ), 'rate_limited_secondary', true ),
			'403 malformed retry after'     => array( 403, array( 'headers' => array( 'retry-after' => 'soon' ) ), 'permission_denied', false ),
			'404 not found'                 => array( 404, array(), 'not_found', false ),
			'410 gone'                      => array( 410, array(), 'gone', false ),
			'422 unprocessable'             => array( 422, array(), 'unprocessable', false ),
			'429 rate limited'              => array( 429, array(), 'rate_limited', true ),
			'429 secondary positive quota'  => array(
				429,
				array(
					'headers' => array(
						'X-RateLimit-Remaining' => '42',
						'Retry-After'           => '60',
					),
				),
				'rate_limited_secondary',
				true,
			),
			'418 other 4xx'                 => array( 418, array(), 'http_4xx_other', false ),
			'500 server error'              => array( 500, array(), 'http_5xx', false ),
			'503 service unavailable'       => array( 503, array(), 'http_5xx', false ),
			'0 invalid status'              => array( 0, array(), 'response_invalid', false ),
		);
	}

	/** @param array<string, mixed> $response */
	#[DataProvider( 'status_classifications' )]
	public function test_http_client_classifies_statuses_and_rate_limits_consistently(
		int $status,
		array $response,
		string $expected_classification,
		bool $expected_rate_limited
	): void {
		self::assertSame( $expected_classification, GitHubHttpClient::classify_status( $status, $response ) );
		self::assertSame( $expected_rate_limited, GitHubHttpClient::is_rate_limited_response( $response, $status ) );
		self::assertSame( $expected_rate_limited, RepositoryBrowser::is_rate_limited_response( $response, $status ) );
	}

	public function test_http_client_executes_single_hop_guarded_requests_without_following_redirects(): void {
		$canary     = 'ghp_single_hop_consolidation_canary_123456';
		$observed   = array();
		$guard_hits = 0;

		$headers                    = GitHubHttpClient::build_headers(
			'application/vnd.github+json',
			GitHubHttpClient::API_VERSION,
			'RAN-Booster',
			$canary
		);
		$args                       = GitHubHttpClient::build_request_args( 15, $headers, 1024 );
		$args['redirection']        = 5;
		$args['reject_unsafe_urls'] = false;

		$result = GitHubHttpClient::send(
			'GET',
			'https://api.github.com/repos/owner/example',
			$args,
			static function ( string $method, string $url, #[\SensitiveParameter] array $request_args ) use ( &$observed ): array {
				$observed[] = array(
					'method' => $method,
					'url'    => $url,
					'args'   => $request_args,
				);
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://objects.githubusercontent.com/releases/pack.zip' ),
					'body'     => '',
				);
			},
			static function () use ( &$guard_hits ): void {
				++$guard_hits;
			}
		);

		self::assertSame( 302, $result['status'] );
		self::assertSame( '', $result['body'] );
		self::assertFalse( $result['wp_error'] );
		self::assertSame( 2, $guard_hits );
		self::assertCount( 1, $observed );
		self::assertSame( 'Bearer ' . $canary, $observed[0]['args']['headers']['Authorization'] ?? null );
		self::assertSame( 0, $observed[0]['args']['redirection'] );
		self::assertTrue( $observed[0]['args']['reject_unsafe_urls'] );
		self::assertArrayNotHasKey( 'redirect_rejected', $result );
		self::assertArrayNotHasKey( 'has_authorization', $result );
	}

	public function test_http_client_parses_duplicate_headers_http_date_retry_after_sso_and_transport_reasons(): void {
		$now = 1_792_567_000;

		// Trimmed numeric, oversized clamp, HTTP-date, past date, and duplicate headers.
		self::assertSame( 120, GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => ' 120 ' ) ), $now ) );
		self::assertSame( 86400, GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => '86401' ) ), $now ) );
		self::assertSame( 86400, GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => '999999999999999999999999' ) ), $now ) );
		self::assertNull( GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => '0' ) ), $now ) );
		$future_date = gmdate( GitHubHttpClient::HTTP_DATE_FORMAT, $now + 185 );
		self::assertSame( 185, GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => ' ' . $future_date . ' ' ) ), $now ) );
		$far_future = gmdate( GitHubHttpClient::HTTP_DATE_FORMAT, $now + 200000 );
		self::assertSame( 86400, GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => $far_future ) ), $now ) );
		$past_date = gmdate( GitHubHttpClient::HTTP_DATE_FORMAT, $now - 30 );
		self::assertNull( GitHubHttpClient::rate_limit_retry_after( array( 'headers' => array( 'Retry-After' => $past_date ) ), $now ) );
		self::assertSame( 2000000000, GitHubHttpClient::rate_limit_reset_at( array( 'headers' => array( 'X-RateLimit-Reset' => ' 2000000000 ' ) ) ) );

		// Array-valued duplicate headers are preserved instead of discarded.
		$dup_scopes = array( 'headers' => array( 'x-oauth-scopes' => array( 'gist', 'admin:repo_hook' ) ) );
		self::assertSame( 'gist, admin:repo_hook', GitHubHttpClient::response_header( $dup_scopes, 'x-oauth-scopes' ) );
		$dup_retry = array( 'headers' => array( 'Retry-After' => array( '', '45', '90' ) ) );
		self::assertSame( 90, GitHubHttpClient::rate_limit_retry_after( $dup_retry, $now ) );
		$dup_zero = array( 'headers' => array( 'X-RateLimit-Remaining' => array( '5', '0' ) ) );
		self::assertSame( 'rate_limited', GitHubHttpClient::classify_status( 403, $dup_zero ) );
		$dup_identical = array( 'headers' => array( 'Retry-After' => array( '60', '60' ) ) );
		self::assertSame( '60', GitHubHttpClient::response_header( $dup_identical, 'retry-after' ) );

		// X-GitHub-SSO detection on 403 only.
		$sso_response = array(
			'headers' => array(
				'X-GitHub-SSO' => 'required; url=https://github.com/orgs/acme/sso?authorization_request=secret_canary',
			),
		);
		self::assertTrue( GitHubHttpClient::is_sso_required_response( $sso_response, 403 ) );
		self::assertFalse( GitHubHttpClient::is_sso_required_response( $sso_response, 200 ) );
		self::assertFalse( GitHubHttpClient::is_sso_required_response( array( 'headers' => array( 'X-GitHub-SSO' => 'partial-results; organizations=1' ) ), 403 ) );

		// Transport classification for timeout, DNS, TLS, blocked_by_site, and fallback.
		self::assertSame( 'blocked_by_site', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_not_executed' ) ) );
		self::assertSame( 'http_timeout', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_timed_out' ) ) );
		self::assertSame( 'http_timeout', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds' ) ) );
		self::assertSame( 'dns_failed', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_dns_failed' ) ) );
		self::assertSame( 'dns_failed', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed', 'cURL error 6: Could not resolve host: api.github.com' ) ) );
		self::assertSame( 'tls_failed', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_tls_failed' ) ) );
		self::assertSame( 'tls_failed', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed', 'cURL error 60: SSL certificate problem: unable to get local issuer certificate' ) ) );
		self::assertSame( 'transport_other', GitHubHttpClient::transport_reason( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' ) ) );
	}

	public function test_canonical_repository_identity_validator_is_shared_across_layers(): void {
		foreach ( array( 'a', 'octocat', 'Rockets-Are-Nostalgic', str_repeat( 'a', 39 ) ) as $owner ) {
			self::assertTrue( GitHubRepositoryIdentity::is_valid_owner( $owner ), $owner );
		}
		foreach ( array( '', '-lead', 'trail-', 'double--hyphen', 'under_score', 'dot.owner', '.', '..', str_repeat( 'a', 40 ), "octocat\n" ) as $owner ) {
			self::assertFalse( GitHubRepositoryIdentity::is_valid_owner( $owner ), $owner );
		}

		foreach ( array( 'octocat/hello-world', 'RocketsAreNostalgic/.github', 'owner-1/repo_name.v2', 'a/' . str_repeat( 'r', 100 ) ) as $repo ) {
			self::assertTrue( GitHubRepositoryIdentity::is_valid_repository( $repo ), $repo );
			self::assertNotNull( GitHubRepositoryIdentity::encode_repository( $repo ), $repo );
		}

		$invalid_repos = array(
			'',
			'no-slash',
			'owner/repo/extra',
			'-bad/repo',
			'bad--owner/repo',
			'bad_owner/repo',
			'owner/.',
			'owner/..',
			'./repo',
			'../repo',
			'owner/' . str_repeat( 'r', 101 ),
			"owner/repo\n",
		);
		$provider      = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		$credential_policy = new CredentialPolicy();
		$webhook_policy    = new WebhookPolicy();
		$webhook_client    = new RepositoryWebhookClient();

		foreach ( $invalid_repos as $invalid ) {
			self::assertFalse( GitHubRepositoryIdentity::is_valid_repository( $invalid ), $invalid );
			self::assertNull( GitHubRepositoryIdentity::encode_repository( $invalid ), $invalid );

			$webhook_rejected = false;
			try {
				$webhook_policy->normalize_webhook(
					array(
						'label'        => 'Hook',
						'scope'        => 'repository',
						'target'       => $invalid,
						'authority_id' => '101',
					),
					'github-webhook-policy-secret-value-0001'
				);
			} catch ( InvalidWebhookInput ) {
				$webhook_rejected = true;
			}
			self::assertTrue( $webhook_rejected, 'WebhookPolicy must reject: ' . $invalid );

			$client_rejected = false;
			try {
				$webhook_client->check( '101', $invalid, 'https://site.example/hook', 'token-value' );
			} catch ( RuntimeException ) {
				$client_rejected = true;
			}
			self::assertTrue( $client_rejected, 'RepositoryWebhookClient must reject: ' . $invalid );
		}

		$owner_rejected = false;
		try {
			$credential_policy->normalize_credential(
				array(
					'label'         => 'Fine-grained',
					'kind'          => 'fine-grained',
					'configuration' => array( 'owner' => 'bad--owner' ),
				),
				'github_pat_' . str_repeat( 'a', 40 )
			);
		} catch ( InvalidCredentialInput ) {
			$owner_rejected = true;
		}
		self::assertTrue( $owner_rejected );
		self::assertSame( '', $provider->expected_update_uri( new RepositoryReference( 'bad--owner/repo', '101', false, null ) ) );
	}

	public function test_production_source_contains_no_runtime_reflection_shims(): void {
		$root     = dirname( __DIR__, 3 ) . '/src';
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found    = array();
		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static source boundary check over package files.
			$source = file_get_contents( $file->getPathname() );
			self::assertIsString( $source );
			foreach ( token_get_all( $source ) as $token ) {
				if ( is_array( $token ) && T_STRING === $token[0] && str_starts_with( $token[1], 'Reflection' ) ) {
					$found[] = $file->getFilename() . ':' . $token[2] . ':' . $token[1];
				}
			}
		}

		self::assertSame( array(), $found );
	}

	public function test_duplicate_rate_limit_headers_and_leading_zero_retry_after_parse_under_requests_objects(): void {
		// Faithful WordPress Requests header dictionary: offsetGet() comma-joins duplicate headers while getValues() exposes individual lines.
		$primary_response   = array(
			'headers' => $this->requests_headers(
				array(
					'retry-after'           => array( '60', '120' ),
					'x-ratelimit-reset'     => array( '2000000000', '2000000120' ),
					'x-ratelimit-remaining' => array( '1', '0' ),
				)
			),
		);
		$secondary_response = array(
			'headers' => $this->requests_headers(
				array(
					'retry-after'       => array( '60', '120' ),
					'x-ratelimit-reset' => array( '2000000000', '2000000120' ),
				)
			),
		);
		self::assertSame( 'rate_limited', GitHubHttpClient::classify_status( 403, $primary_response ) );
		self::assertSame( 'rate_limited_secondary', GitHubHttpClient::classify_status( 403, $secondary_response ) );
		self::assertSame( 120, GitHubHttpClient::rate_limit_retry_after( $secondary_response ) );
		self::assertSame( 2000000000, GitHubHttpClient::rate_limit_reset_at( $secondary_response ) );

		// Comma-joined fallback (no getValues()) still parses duplicate numeric headers without breaking HTTP-date commas.
		$joined_fallback = array(
			'headers' => array(
				'Retry-After'       => '60, 120',
				'X-RateLimit-Reset' => '2000000000, 2000000120',
			),
		);
		self::assertSame( 'rate_limited_secondary', GitHubHttpClient::classify_status( 403, $joined_fallback ) );
		self::assertSame( 120, GitHubHttpClient::rate_limit_retry_after( $joined_fallback ) );
		self::assertSame( 2000000000, GitHubHttpClient::rate_limit_reset_at( $joined_fallback ) );

		$future_http_date = gmdate( 'D, d M Y H:i:s', time() + 90 ) . ' GMT';
		$date_and_delta   = array(
			'headers' => array(
				'Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT, ' . $future_http_date,
			),
		);
		$parsed_date_wait = GitHubHttpClient::rate_limit_retry_after( $date_and_delta );
		self::assertNotNull( $parsed_date_wait );
		self::assertGreaterThanOrEqual( 1, $parsed_date_wait );
		self::assertLessThanOrEqual( 95, $parsed_date_wait );
		self::assertNull(
			GitHubHttpClient::rate_limit_retry_after(
				array(
					'headers' => array(
						'Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT',
					),
				)
			)
		);

		// Leading zeros in numeric Retry-After normalize before integer validation rather than clamping to 86400.
		foreach ( array(
			'000120'                    => 120,
			'05'                        => 5,
			'000'                       => null,
			'00086401'                  => 86400,
			'0000000000000000000000120' => 120,
			'000999999999999999999999'  => 86400,
		) as $raw => $expected ) {
			$response = array(
				'headers' => array(
					'Retry-After' => $raw,
				),
			);
			self::assertSame( $expected, GitHubHttpClient::rate_limit_retry_after( $response ), $raw );
		}
	}

	/**
	 * @param array<string, list<string>> $lines
	 * @return \ArrayAccess<string, string>
	 */
	private function requests_headers( array $lines ): \ArrayAccess {
		return new class( $lines ) implements \ArrayAccess {
			/** @param array<string, list<string>> $lines */
			public function __construct( private array $lines ) {}

			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Foreign PHP ArrayAccess interface method.
			public function offsetExists( mixed $offset ): bool {
				return is_string( $offset ) && isset( $this->lines[ strtolower( $offset ) ] );
			}

			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Foreign PHP ArrayAccess interface method.
			public function offsetGet( mixed $offset ): mixed {
				return is_string( $offset ) && isset( $this->lines[ strtolower( $offset ) ] )
					? implode( ',', $this->lines[ strtolower( $offset ) ] )
					: null;
			}

			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Foreign PHP ArrayAccess interface method.
			public function offsetSet( mixed $offset, mixed $value ): void {}

			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Foreign PHP ArrayAccess interface method.
			public function offsetUnset( mixed $offset ): void {}

			/** @return list<string>|null */
			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Foreign WordPress Requests Headers contract method.
			public function getValues( string $key ): ?array {
				return $this->lines[ strtolower( $key ) ] ?? null;
			}
		};
	}
}

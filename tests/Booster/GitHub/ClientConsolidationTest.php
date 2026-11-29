<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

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
			'403 secondary retry seconds'   => array( 403, array( 'headers' => array( 'Retry-After' => '120' ) ), 'rate_limited', true ),
			'403 secondary retry http date' => array( 403, array( 'headers' => array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ) ), 'rate_limited', true ),
			'403 malformed retry after'     => array( 403, array( 'headers' => array( 'retry-after' => 'soon' ) ), 'permission_denied', false ),
			'404 not found'                 => array( 404, array(), 'not_found', false ),
			'410 gone'                      => array( 410, array(), 'gone', false ),
			'422 unprocessable'             => array( 422, array(), 'unprocessable', false ),
			'429 rate limited'              => array( 429, array(), 'rate_limited', true ),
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

	public function test_http_client_strips_authorization_on_redirect_and_enforces_host_allowlist(): void {
		$canary     = 'ghp_redirect_consolidation_canary_1234567890';
		$observed   = array();
		$responses  = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'Location' => 'https://objects.githubusercontent.com/releases/pack.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => 'zip-bytes',
			),
		);
		$guard_hits = 0;

		$headers = GitHubHttpClient::build_headers(
			'application/octet-stream',
			GitHubHttpClient::API_VERSION,
			'RAN-Booster-Release-Deployments',
			$canary
		);
		$args    = GitHubHttpClient::build_request_args( 15, $headers, 1024 );
		$result  = GitHubHttpClient::send(
			'GET',
			'https://api.github.com/repos/owner/example/releases/assets/1',
			$args,
			static function ( string $method, string $url, #[\SensitiveParameter] array $request_args ) use ( &$observed, &$responses ): array {
				$observed[] = array(
					'method' => $method,
					'url'    => $url,
					'args'   => $request_args,
				);
				$next       = array_shift( $responses );
				self::assertIsArray( $next );
				return $next;
			},
			static function () use ( &$guard_hits ): void {
				++$guard_hits;
			},
			2,
			array( 'objects.githubusercontent.com' )
		);

		self::assertSame( 200, $result['status'] );
		self::assertSame( 'zip-bytes', $result['body'] );
		self::assertFalse( $result['has_authorization'] );
		self::assertFalse( $result['redirect_rejected'] );
		self::assertSame( 4, $guard_hits );
		self::assertCount( 2, $observed );
		self::assertSame( 'Bearer ' . $canary, $observed[0]['args']['headers']['Authorization'] ?? null );
		self::assertArrayNotHasKey( 'Authorization', $observed[1]['args']['headers'] );
		self::assertSame( 0, $observed[0]['args']['redirection'] );
		self::assertSame( 0, $observed[1]['args']['redirection'] );
		self::assertTrue( $observed[0]['args']['reject_unsafe_urls'] );
		self::assertTrue( $observed[1]['args']['reject_unsafe_urls'] );

		$blocked = GitHubHttpClient::send(
			'GET',
			'https://api.github.com/repos/owner/example/releases/assets/1',
			$args,
			static function ( string $method, string $url, #[\SensitiveParameter] array $request_args ): array {
				unset( $method, $url, $request_args );
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://evil.example/pack.zip' ),
					'body'     => '',
				);
			},
			null,
			2,
			array( 'objects.githubusercontent.com' )
		);
		self::assertTrue( $blocked['redirect_rejected'] );

		$exhausted_hops = 0;
		$exhausted      = GitHubHttpClient::send(
			'GET',
			'https://api.github.com/repos/owner/example/releases/assets/1',
			$args,
			static function ( string $method, string $url, #[\SensitiveParameter] array $request_args ) use ( &$exhausted_hops ): array {
				unset( $method, $url, $request_args );
				++$exhausted_hops;
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://objects.githubusercontent.com/releases/hop-' . $exhausted_hops . '.zip' ),
					'body'     => '',
				);
			},
			null,
			2,
			array( 'objects.githubusercontent.com' )
		);
		self::assertSame( 3, $exhausted_hops );
		self::assertSame( 302, $exhausted['status'] );
		self::assertTrue( $exhausted['redirect_rejected'] );
		self::assertFalse( $exhausted['has_authorization'] );

		$no_redirects = GitHubHttpClient::send(
			'GET',
			'https://api.github.com/repos/owner/example/releases/assets/1',
			$args,
			static function ( string $method, string $url, #[\SensitiveParameter] array $request_args ): array {
				unset( $method, $url, $request_args );
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://objects.githubusercontent.com/releases/pack.zip' ),
					'body'     => '',
				);
			},
			null,
			0,
			array()
		);
		self::assertSame( 302, $no_redirects['status'] );
		self::assertFalse( $no_redirects['redirect_rejected'] );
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
			self::assertSame( $repo, GitHubRepositoryIdentity::parse_github_url( 'https://github.com/' . $repo ), $repo );
			self::assertSame( $repo, GitHubRepositoryIdentity::parse_github_url( 'https://github.com/' . $repo . '/', true ), $repo );
			self::assertNull( GitHubRepositoryIdentity::parse_github_url( 'https://github.com/' . $repo . '/' ), $repo );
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
}

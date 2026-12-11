<?php


declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubHttpClient;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\RepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RuntimeException;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;

final class RepositoryResolverTest extends TestCase {

	private const TOKEN = 'github-resolution-token-canary';

	private bool $had_webhook_transients;
	private mixed $previous_webhook_transients;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function setUp(): void {
		parent::setUp();

		$this->had_webhook_transients      = array_key_exists( 'ran_booster_webhook_test_transients', $GLOBALS );
		$this->previous_webhook_transients = $GLOBALS['ran_booster_webhook_test_transients'] ?? null;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Preserve this existing extracted host-fixture binding shared by the test setup and WordPress or Core doubles.
		$GLOBALS['ran_booster_webhook_test_transients'] = array();

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response(
				200,
				array(
					'id'             => 987654321,
					'full_name'      => 'RocketsAreNostalgic/ran-booster',
					'private'        => false,
					'default_branch' => 'main',
				)
			)
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function tearDown(): void {
		if ( $this->had_webhook_transients ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Preserve this existing extracted host-fixture binding shared by the test setup and WordPress or Core doubles.
			$GLOBALS['ran_booster_webhook_test_transients'] = $this->previous_webhook_transients;
		} else {
			unset( $GLOBALS['ran_booster_webhook_test_transients'] );
		}

		parent::tearDown();
	}

	public function test_documents_organisation_scoped_fine_grained_token_profiles(): void {
		$setup = $this->provider( new RepositoryResolverSecretsStub() )->get_metadata()->admin?->setup;

		self::assertNotNull( $setup );
		self::assertStringContainsString( 'limited to one user or organisation', $setup->credential_summary );
		self::assertStringContainsString( 'select the project repositories once', $setup->credential_summary );
		self::assertStringContainsString( 'Booster does not change that GitHub repository selection', $setup->credential_summary );
		self::assertStringContainsString( 'Contents to Read-only', $setup->credential_summary );
		self::assertStringContainsString( 'admin:repo_hook', $setup->credential_summary );
		self::assertStringContainsString( 'write:repo_hook cannot remove a webhook', $setup->credential_summary );
		self::assertStringContainsString( 'repo gives far more access than Booster needs', $setup->credential_summary );
		self::assertStringContainsString( 'Webhooks: Read and write, which covers set-up through removal (read-only is not enough)', $setup->credential_summary );
		self::assertStringNotContainsString( 'Workflows: Read and write', $setup->credential_summary );
	}

	public function test_anonymous_lookup_resolves_canonical_public_repository_metadata(): void {
		$secrets    = new RepositoryResolverSecretsStub();
		$repository = ( new RepositoryBrowser( $secrets ) )->repository( 'rocketsarenostalgic/ran-booster' );

		self::assertSame(
			array(
				'provider'               => 'gh',
				'locator'                => 'RocketsAreNostalgic/ran-booster',
				'package_slug'           => 'ran-booster',
				'provider_repository_id' => '987654321',
				'private'                => false,
				'default_branch'         => 'main',
				'credential_id'          => null,
			),
			$repository->to_array()
		);
		self::assertSame( array(), $secrets->lookups );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertCount( 1, $requests );
		self::assertSame(
			'https://api.github.com/repos/rocketsarenostalgic/ran-booster',
			$requests[0]['url']
		);
		self::assertSame( 0, $requests[0]['arguments']['redirection'] );
		self::assertArrayNotHasKey(
			'Authorization',
			$requests[0]['arguments']['headers']
		);
		self::assertSame(
			array(
				'Accept'               => 'application/vnd.github+json',
				'X-GitHub-Api-Version' => GitHubHttpClient::API_VERSION,
				'User-Agent'           => 'RAN-Booster',
			),
			$requests[0]['arguments']['headers']
		);
	}

	public function test_mixed_case_repository_name_keeps_canonical_provider_identity(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response(
				200,
				array(
					'id'             => 565105478,
					'full_name'      => 'RocketsAreNostalgic/tnyGmaps',
					'private'        => false,
					'default_branch' => 'master',
				)
			)
		);

		$repository = ( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->repository(
			'RocketsAreNostalgic/tnyGmaps'
		);

		self::assertSame( 'RocketsAreNostalgic/tnyGmaps', $repository->locator );
		self::assertSame( 'tnyGmaps', $repository->package_slug );
		self::assertSame( '565105478', $repository->provider_repository_id );
	}

	public function test_selected_git_hub_credential_resolves_actual_private_repository_metadata(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response(
				200,
				array(
					'id'             => '9223372036854775807123',
					'full_name'      => 'RocketsAreNostalgic/private-plugin',
					'private'        => true,
					'default_branch' => 'develop',
				)
			)
		);
		$secrets    = new RepositoryResolverSecretsStub(
			array(
				'private-profile' => self::TOKEN,
			)
		);
		$repository = ( new RepositoryBrowser( $secrets ) )->repository(
			'RocketsAreNostalgic/private-plugin',
			'private-profile'
		);
		$requests   = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertTrue( $repository->private );
		self::assertSame( 'develop', $repository->default_branch );
		self::assertSame( '9223372036854775807123', $repository->provider_repository_id );
		self::assertSame( 'private-profile', $repository->credential_id );
		self::assertSame( array( 'private-profile' ), $secrets->lookups );
		self::assertSame(
			'Bearer ' . self::TOKEN,
			$requests[0]['arguments']['headers']['Authorization']
		);
		self::assertStringNotContainsString( self::TOKEN, $requests[0]['url'] );
	}

	public function test_invalid_git_hub_handle_is_rejected_before_any_http_request(): void {
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );

		try {
			$browser->repository( 'invalid owner/repository' );
			self::fail( 'Invalid GitHub handles must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	public function test_missing_selected_credential_fails_before_any_http_request(): void {
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );

		try {
			$browser->repository( 'RocketsAreNostalgic/private-plugin', 'missing-profile' );
			self::fail( 'A missing selected credential must not become an anonymous request.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 401, $exception->getCode() );
			self::assertStringNotContainsString( 'missing-profile', $exception->getMessage() );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	public function test_rejected_credential_never_appears_in_url_or_error(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			array(
				'response' => array( 'code' => 401 ),
				'body'     => '{"credential":"' . self::TOKEN . '"}',
			)
		);
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'rejected-profile' => self::TOKEN ) )
		);

		try {
			$browser->repository( 'RocketsAreNostalgic/private-plugin', 'rejected-profile' );
			self::fail( 'Rejected credentials must fail repository resolution.' );
		} catch ( RuntimeException $exception ) {
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

			self::assertSame( 401, $exception->getCode() );
			self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
			self::assertStringNotContainsString( self::TOKEN, $requests[0]['url'] );
		}
	}

	public function test_anonymous_lookup_carries_only_valid_numeric_rate_limit_facts(): void {
		foreach ( array( array( '120', '2000000000', 120, 2000000000 ), array( 'header-canary', '999999999999999999999999', null, null ), array( '0', '-1', null, null ), array( '86401', '1', 86400, 1 ) ) as $facts ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				$this->error_response(
					403,
					array(
						'X-RateLimit-Remaining' => '0',
						'Retry-After'           => $facts[0],
						'X-RateLimit-Reset'     => $facts[1],
					)
				)
			);
			try {
				( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->repository( 'fixture/rate-limited' );
				self::fail( 'Rate-limited lookup must fail.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 403, $exception->getCode() );
				self::assertStringNotContainsString( 'header-canary', $exception->getMessage() );
				self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
				self::assertInstanceOf( ProviderRequestFailed::class, $exception );
				$failure = ProviderFailure::from_throwable( $exception );
				self::assertNotNull( $failure );
				self::assertSame( 'rate_limited', $failure->reason );
				self::assertSame( 403, $failure->http_status );
				self::assertSame( $facts[2], $failure->retry_after );
				self::assertSame( $facts[3], $failure->reset_at );
			}
		}
	}

	/**
	 * @param array<array-key,mixed> $headers
	 */
	#[DataProvider( 'rate_limit_response_provider' )]
	public function test_exact_repository_maps_rate_limit_responses(
		int $status,
		array $headers
	): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->error_response( $status, $headers )
		);
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );

		try {
			$browser->repository( 'RocketsAreNostalgic/rate-limited-plugin' );
			self::fail( 'A failed exact-repository request must not return repository data.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( $status, $exception->getCode() );
			self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
			self::assertStringNotContainsString( 'header-canary', $exception->getMessage() );
		}
	}

	/**
	 * @param array<array-key,mixed> $headers
	 */
	#[DataProvider( 'rate_limit_response_provider' )]
	public function test_authenticated_listing_maps_rate_limit_responses(
		int $status,
		array $headers
	): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->error_response( $status, $headers )
		);
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'listing-profile' => self::TOKEN ) )
		);

		try {
			$browser->browse( RepositoryBrowseRequest::accessible( 'listing-profile' ) );
			self::fail( 'A failed authenticated listing must not return repository data.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( $status, $exception->getCode() );
			self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
			self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
			self::assertStringNotContainsString( 'header-canary', $exception->getMessage() );
		}
	}

	/**
	 * @param array<array-key,mixed> $headers
	 */
	#[DataProvider( 'rate_limit_response_provider' )]
	public function test_public_listing_maps_rate_limit_responses(
		int $status,
		array $headers
	): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->error_response( $status, $headers )
		);
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );

		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' ) );
			self::fail( 'A failed public listing must not return repository data.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( $status, $exception->getCode() );
			self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
			self::assertStringNotContainsString( 'header-canary', $exception->getMessage() );
		}
	}

	/**
	 * @return array<string, array{string, array{token: string, kind: string, owner: string}}>
	 */
	public static function public_lookup_profile_provider(): array {
		return array(
			'classic PAT across owners'      => array(
				'classic-public',
				array(
					'token' => 'github-classic-public-canary',
					'kind'  => 'classic',
					'owner' => '',
				),
			),
			'fine-grained PAT across owners' => array(
				'fine-public',
				array(
					'token' => 'github-fine-public-canary',
					'kind'  => 'fine-grained',
					'owner' => 'ConfiguredElsewhere',
				),
			),
		);
	}

	/**
	 * @param array{token: string, kind: string, owner: string} $profile
	 */
	#[DataProvider( 'public_lookup_profile_provider' )]
	public function test_explicit_public_profile_authenticates_owner_and_every_page_without_associating_results(
		string $profile_id,
		array $profile
	): void {
		$first_page = array();
		for ( $index = 1; $index <= 30; ++$index ) {
			$first_page[] = array(
				'id'             => $index,
				'full_name'      => 'UnrelatedOwner/package-' . $index,
				'private'        => 30 === $index,
				'default_branch' => 'main',
			);
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					200,
					array(
						'type'  => 'Organization',
						'login' => 'UnrelatedOwner',
					)
				),
				$this->response( 200, $first_page ),
				$this->response(
					200,
					array(
						array(
							'id'             => 31,
							'full_name'      => 'UnrelatedOwner/package-31',
							'private'        => false,
							'default_branch' => 'main',
						),
					)
				),
			)
		);
		$secrets = new RepositoryResolverSecretsStub( array( $profile_id => $profile ) );
		$result  = ( new RepositoryBrowser( $secrets ) )->browse(
			RepositoryBrowseRequest::public_owner( 'UnrelatedOwner', $profile_id )
		);

		self::assertCount( 30, $result->repositories );
		self::assertSame( array( $profile_id ), $secrets->lookups );
		foreach ( $result->repositories as $repository ) {
			self::assertFalse( $repository->private );
			self::assertNull( $repository->credential_id );
		}

		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 3, $requests );
		self::assertSame( 'https://api.github.com/users/UnrelatedOwner', $requests[0]['url'] );
		self::assertStringContainsString( '/orgs/UnrelatedOwner/repos?type=public&', $requests[1]['url'] );
		foreach ( $requests as $request ) {
			self::assertSame( 'Bearer ' . $profile['token'], $request['arguments']['headers']['Authorization'] );
			self::assertStringNotContainsString( $profile['token'], $request['url'] );
		}
	}

	public function test_missing_explicit_public_profile_fails_before_any_http_request(): void {
		$secrets = new RepositoryResolverSecretsStub();
		$browser = new RepositoryBrowser( $secrets );

		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic', 'missing-profile' ) );
			self::fail( 'A missing public lookup profile must not become an anonymous request.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 401, $exception->getCode() );
			self::assertStringNotContainsString( 'missing-profile', $exception->getMessage() );
			self::assertSame( array( 'missing-profile' ), $secrets->lookups );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	/**
	 * @param array<array-key,mixed> $headers
	 */
	#[DataProvider( 'rate_limit_response_provider' )]
	public function test_explicit_public_profile_never_retries_denials_anonymously(
		int $status,
		array $headers
	): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->error_response( $status, $headers ) );
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'public-profile' => self::TOKEN ) )
		);

		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic', 'public-profile' ) );
			self::fail( 'An authenticated public lookup denial must fail closed.' );
		} catch ( RuntimeException $exception ) {
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
			self::assertSame( $status, $exception->getCode() );
			self::assertCount( 1, $requests );
			self::assertSame( 'Bearer ' . self::TOKEN, $requests[0]['arguments']['headers']['Authorization'] );
		}
	}

	public function test_explicit_public_profile_fails_closed_when_a_later_page_is_rate_limited(): void {
		$first_page = array();
		for ( $index = 1; $index <= 30; ++$index ) {
			$first_page[] = array(
				'id'             => $index,
				'full_name'      => 'RocketsAreNostalgic/package-' . $index,
				'private'        => false,
				'default_branch' => 'main',
			);
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					200,
					array(
						'type'  => 'User',
						'login' => 'RocketsAreNostalgic',
					)
				),
				$this->response( 200, $first_page ),
				$this->error_response( 429, array() ),
			)
		);
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'public-profile' => self::TOKEN ) )
		);

		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic', 'public-profile' ) );
			self::fail( 'A later authenticated page denial must not return partial results.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 429, $exception->getCode() );
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
			self::assertCount( 3, $requests );
			foreach ( $requests as $request ) {
				self::assertSame( 'Bearer ' . self::TOKEN, $request['arguments']['headers']['Authorization'] );
			}
		}
	}

	public function test_anonymous_public_lookup_never_infers_a_constant_or_remembers_a_prior_profile(): void {
		$secrets = new RepositoryResolverSecretsStub(
			array(
				'constant'       => 'github-constant-canary',
				'public-profile' => self::TOKEN,
			)
		);
		$browser = new RepositoryBrowser( $secrets );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					200,
					array(
						'type'  => 'User',
						'login' => 'RocketsAreNostalgic',
					)
				),
				$this->response( 200, array() ),
			)
		);

		$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic', 'public-profile' ) );
		self::assertSame( array( 'public-profile' ), $secrets->lookups );
		foreach ( \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() as $request ) {
			self::assertSame( 'Bearer ' . self::TOKEN, $request['arguments']['headers']['Authorization'] );
		}

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					200,
					array(
						'type'  => 'User',
						'login' => 'RocketsAreNostalgic',
					)
				),
				$this->response( 200, array() ),
			)
		);
		$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' ) );

		self::assertSame( array( 'public-profile' ), $secrets->lookups );
		foreach ( \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() as $request ) {
			self::assertArrayNotHasKey( 'Authorization', $request['arguments']['headers'] );
		}

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->repository_identity_response() );
		$browser->repository( 'RocketsAreNostalgic/example-plugin' );
		self::assertSame( array( 'public-profile' ), $secrets->lookups );
		self::assertArrayNotHasKey(
			'Authorization',
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests()[0]['arguments']['headers']
		);
	}

	public function test_listing_keeps_earlier_results_when_a_later_page_is_rate_limited(): void {
		$items = array();
		for ( $index = 1; $index <= 30; ++$index ) {
			$items[] = array(
				'id'             => $index,
				'full_name'      => 'RocketsAreNostalgic/package-' . $index,
				'private'        => true,
				'default_branch' => 'main',
			);
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response( 200, $items ),
				$this->error_response( 429, array() ),
			)
		);
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'listing-profile' => self::TOKEN ) )
		);

		$result = $browser->browse( RepositoryBrowseRequest::accessible( 'listing-profile' ) );

		self::assertTrue( $result->is_partial() );
		self::assertSame( RepositoryBrowseResult::RATE_LIMIT, $result->partial_reason );
		self::assertCount( 30, $result->repositories );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_listing_returns_an_explicit_partial_result_after_five_pages(): void {
		$pages = array();
		for ( $page = 0; $page < RepositoryBrowseRequest::MAX_REMOTE_CALLS; ++$page ) {
			$items = array();
			for ( $index = 1; $index <= 30; ++$index ) {
				$id      = $page * 30 + $index;
				$items[] = array(
					'id'             => $id,
					'full_name'      => 'RocketsAreNostalgic/package-' . $id,
					'private'        => true,
					'default_branch' => 'main',
				);
			}
			$pages[] = $this->response( 200, $items );
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $pages );
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'listing-profile' => self::TOKEN ) )
		);

		$result = $browser->browse( RepositoryBrowseRequest::accessible( 'listing-profile' ) );

		self::assertTrue( $result->is_partial() );
		self::assertSame( RepositoryBrowseResult::LIMIT, $result->partial_reason );
		self::assertCount( 150, $result->repositories );
		self::assertCount( RepositoryBrowseRequest::MAX_REMOTE_CALLS, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_thirty_representative_repository_objects_fit_within_the_response_budget(): void {
		$items = array();
		for ( $index = 1; $index <= 30; ++$index ) {
			$items[] = array(
				'id'             => $index,
				'full_name'      => 'RocketsAreNostalgic/representative-package-' . $index,
				'private'        => false,
				'default_branch' => 'main',
				'description'    => str_repeat( 'Representative repository metadata. ', 150 ),
			);
		}
		$large_page = $this->response( 200, $items );
		self::assertGreaterThan( 150000, strlen( $large_page['body'] ) );
		self::assertLessThanOrEqual( RepositoryBrowseRequest::PER_RESPONSE_BYTES, strlen( $large_page['body'] ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$large_page,
				$this->response( 200, array() ),
			)
		);
		$result = ( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'listing-profile' => self::TOKEN ) ) ) )->browse(
			RepositoryBrowseRequest::accessible( 'listing-profile' )
		);

		self::assertFalse( $result->is_partial() );
		self::assertCount( 30, $result->repositories );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 2, $requests );
		self::assertStringContainsString( 'per_page=30', $requests[0]['url'] );
		self::assertSame( RepositoryBrowseRequest::PER_RESPONSE_BYTES + 1, $requests[0]['arguments']['limit_response_size'] );
	}

	public function test_listing_rejects_an_invalid_success_response_without_leaking_it(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response( 200, array( 'message' => 'upstream-response-canary' ) )
		);
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'listing-profile' => self::TOKEN ) )
		);

		try {
			$browser->browse( RepositoryBrowseRequest::accessible( 'listing-profile' ) );
			self::fail( 'An invalid repository-list response must not be accepted.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 502, $exception->getCode() );
			self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
		}
	}

	/**
	 * @return array<string, array{int, array<string, string>}>
	 */
	public static function rate_limit_response_provider(): array {
		return array(
			'explicit 429'                   => array( 429, array() ),
			'exhausted rate-limit allowance' => array( 403, array( 'X-RateLimit-Remaining' => '0' ) ),
			'valid retry-after delay'        => array( 403, array( 'Retry-After' => '120' ) ),
			'valid retry-after date'         => array( 403, array( 'Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT' ) ),
			'ordinary permission denial'     => array( 403, array() ),
			'malformed rate-limit headers'   => array(
				403,
				array(
					'X-RateLimit-Remaining' => 'header-canary',
					'Retry-After'           => 'header-canary',
				),
			),
		);
	}

	public function test_discovery_and_credential_validation_do_not_expose_retryable_deployment_failures(): void {
		$transport = new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $transport );
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );

		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' ) );
			self::fail( 'A discovery transport failure must be reported normally.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringNotContainsString( 'http_request_failed', $failure->getMessage() );
		}

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $transport );
		$result = ( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'profile-1' => self::TOKEN ) ) ) )
			->validate_credential( 'profile-1' );

		self::assertFalse( $result->is_valid() );
		self::assertSame( 'unavailable', $result->reason );
	}

	public function test_repository_path_check_distinguishes_directories_from_files_and_missing_paths(): void {
		$browser = new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'private-profile' => self::TOKEN ) )
		);
		$ref     = str_repeat( 'a', 40 );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response(
				200,
				array(
					array(
						'name' => 'plugin.php',
						'type' => 'file',
					),
				)
			)
		);
		self::assertTrue(
			$browser->path_exists( 'RocketsAreNostalgic/private-plugin', $ref, 'packages/My Plugin', 'private-profile', true )
		);
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertSame(
			'https://api.github.com/repos/RocketsAreNostalgic/private-plugin/contents/packages/My%20Plugin?ref=' . $ref,
			$requests[0]['url']
		);
		self::assertSame( 'Bearer ' . self::TOKEN, $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 1024, $requests[0]['arguments']['limit_response_size'] );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->response(
				200,
				array(
					'name' => 'plugin.php',
					'type' => 'file',
				)
			)
		);
		self::assertFalse( $browser->path_exists( 'RocketsAreNostalgic/private-plugin', $ref, 'packages/plugin.php', 'private-profile', true ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->error_response( 404, array() ), $this->response( 200, array() ) ) );
		self::assertFalse( $browser->path_exists( 'RocketsAreNostalgic/private-plugin', $ref, 'packages/missing', 'private-profile', true ) );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 2, $requests );
		self::assertStringEndsWith( '/repos/RocketsAreNostalgic/private-plugin/branches?per_page=1', $requests[1]['url'] );
		self::assertSame( 'Bearer ' . self::TOKEN, $requests[1]['arguments']['headers']['Authorization'] );
	}

	public function test_repository_path_absence_on_a_public_repository_without_a_credential_needs_no_access_proof(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->error_response( 404, array() ) ) );

		self::assertFalse( ( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->path_exists( 'RocketsAreNostalgic/example-plugin', str_repeat( 'a', 40 ), 'packages/missing' ) );
		self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	/** @return array<string, array{mixed}> */
	/** @return array<string, array{int|string}> */
	public static function unproven_path_access_probes(): array {
		return array(
			'probe also 404'           => array( 404 ),
			'probe forbidden'          => array( 403 ),
			'probe is not a list'      => array( 'not_a_list' ),
			'probe entry is malformed' => array( 'malformed_entry' ),
		);
	}

	#[DataProvider( 'unproven_path_access_probes' )]
	public function test_a_credentialed_path_404_is_not_absence_until_access_is_proven( int|string $probe ): void {
		foreach ( array( false, true ) as $is_private ) {
			$reply = match ( true ) {
				is_int( $probe ) => $this->error_response( $probe, array() ),
				'not_a_list' === $probe => $this->response( 200, array( 'message' => 'not a list' ) ),
				default => $this->response( 200, array( array( 'name' => 'other' ) ) ),
			};
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->error_response( 404, array() ), $reply ) );
			$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );
			try {
				$browser->path_exists( 'owner/example', str_repeat( 'a', 40 ), 'packages/example', 'read-profile', $is_private );
				self::fail( 'A 404 without proof of access must not report the path as absent.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 404, $exception->getCode() );
				$failure = ProviderFailure::carried( $exception );
				self::assertNotNull( $failure );
				self::assertSame( 'repository_not_found_or_no_access', $failure->reason );
				self::assertSame( 404, $failure->http_status );
				self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
				self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
				self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
			}
		}
	}

	/** @return array<string, array{int|\RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError, string, ?int}> */
	public static function transient_path_access_probes(): array {
		return array(
			'probe rejected credential' => array( 401, 'credential_rejected', 401 ),
			'probe rate limited'        => array( 429, 'rate_limited', 429 ),
			'probe server error'        => array( 503, 'http_5xx', 503 ),
			'probe transport failure'   => array( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' ), 'transport_other', null ),
		);
	}

	#[DataProvider( 'transient_path_access_probes' )]
	public function test_transient_or_auth_path_probe_errors_surface_their_real_failure_instead_of_404(
		int|\RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError $probe,
		string $expected_reason,
		?int $expected_status
	): void {
		$reply = is_int( $probe ) ? $this->error_response( $probe, array() ) : $probe;
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->error_response( 404, array() ), $reply ) );
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );
		try {
			$browser->path_exists( 'owner/example', str_repeat( 'a', 40 ), 'packages/example', 'read-profile', true );
			self::fail( 'Transient or auth probe failure must not report path absence.' );
		} catch ( RuntimeException $exception ) {
			$failure = ProviderFailure::carried( $exception );
			self::assertNotNull( $failure );
			self::assertSame( $expected_reason, $failure->reason );
			self::assertSame( $expected_status, $failure->http_status );
			self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	public function test_repository_path_check_rejects_malformed_or_unexpected_successful_bodies(): void {
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );
		$ref     = str_repeat( 'a', 40 );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => " \n[]",
			)
		);
		self::assertTrue( $browser->path_exists( 'RocketsAreNostalgic/example-plugin', $ref, 'packages/example' ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => " \n{}",
			)
		);
		self::assertFalse( $browser->path_exists( 'RocketsAreNostalgic/example-plugin', $ref, 'packages/example' ) );

		foreach ( array( '', ' ', 'null', 'true', '"file"', '<html>unavailable</html>' ) as $body ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $body,
				)
			);

			try {
				$browser->path_exists( 'RocketsAreNostalgic/example-plugin', $ref, 'packages/example' );
				self::fail( 'Unexpected successful GitHub path responses must fail closed.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 'response_invalid', ProviderFailure::carried( $failure )?->reason );
				self::assertSame( 502, $failure->getCode() );
			}
		}
	}

	public function test_reports_missing_branch_only_after_current_contents_access_is_proven(): void {
		foreach ( array( false, true ) as $check_identity ) {
			$responses   = $check_identity ? array( $this->repository_identity_response( true ) ) : array();
			$responses[] = $this->error_response( 404, array() );
			$responses[] = $this->response( 200, array() );
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $responses );
			$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );

			try {
				if ( $check_identity ) {
					$browser->branch_head( 'RocketsAreNostalgic/example-plugin', 'deleted', '987654321', 'read-profile', true );
				} else {
					$browser->current_branch_head( 'RocketsAreNostalgic/example-plugin', 'deleted', 'read-profile', true );
				}
				self::fail( 'A missing branch must never resolve to another commit.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 404, $failure->getCode() );
				self::assertInstanceOf( ProviderRequestFailed::class, $failure );
				$reason = ProviderFailure::carried( $failure );
				self::assertNotNull( $reason );
				self::assertSame( 'ref_not_found', $reason->reason );
				self::assertSame( 404, $reason->http_status );
				self::assertSame( 'provider_reference_unavailable', $reason->deployment_outcome_code() );
				self::assertStringNotContainsString( self::TOKEN, $failure->getMessage() );
				self::assertStringNotContainsString( 'upstream-response-canary', $failure->getMessage() );
			}
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
			self::assertCount( $check_identity ? 3 : 2, $requests );
			$probe = $requests[ count( $requests ) - 1 ];
			self::assertSame( 'https://api.github.com/repos/RocketsAreNostalgic/example-plugin/branches?per_page=1', $probe['url'] );
			self::assertSame( 0, $probe['arguments']['redirection'] );
			self::assertSame( 65536, $probe['arguments']['limit_response_size'] );
			self::assertSame( 'Bearer ' . self::TOKEN, $probe['arguments']['headers']['Authorization'] );
		}
	}

	public function test_gone_branch_carries_reference_failure_without_an_access_probe(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->error_response( 410, array() ) );
		try {
			( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->current_branch_head( 'owner/example', 'deleted' );
			self::fail( 'A gone branch must not resolve.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 410, $failure->getCode() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'ref_not_found', $carried->reason );
			self::assertSame( 410, $carried->http_status );
		}
		self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_branch_redirect_is_blocked_without_claiming_a_rename_or_following_it(): void {
		foreach ( array( 301, 302, 303, 307, 308 ) as $status ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				$this->error_response( $status, array( 'Location' => 'https://example.invalid/redirect-canary?access_token=synthetic' ) )
			);
			try {
				( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->current_branch_head( 'owner/example', 'old-name' );
				self::fail( 'A branch redirect must never resolve to another branch.' );
			} catch ( RuntimeException $failure ) {
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried );
				self::assertSame( 'redirect_blocked', $carried->reason );
				self::assertNull( $carried->http_status );
				self::assertStringNotContainsString( 'redirect-canary', $failure->getMessage() );
				self::assertStringNotContainsString( 'upstream-response-canary', $failure->getMessage() );
			}
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
			self::assertCount( 1, $requests );
			self::assertSame( 0, $requests[0]['arguments']['redirection'] );
		}
	}

	#[DataProvider( 'branch_access_probes' )]
	public function test_branch_404_does_not_confuse_metadata_access_or_bad_probes_with_contents_access( int $status, string $body, bool $readable ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true ),
				$this->error_response( 404, array() ),
				array(
					'response' => array( 'code' => $status ),
					'body'     => $body,
				),
			)
		);
		try {
			( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) ) )
				->branch_head( 'RocketsAreNostalgic/example-plugin', 'deleted', '987654321', 'read-profile', true );
			self::fail( 'An inaccessible or missing branch must not resolve.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 404, $failure->getCode() );
			$reason = ProviderFailure::carried( $failure );
			self::assertNotNull( $reason );
			self::assertSame( $readable ? 'ref_not_found' : 'repository_not_found_or_no_access', $reason->reason );
			self::assertSame( 404, $reason->http_status );
			self::assertStringNotContainsString( 'upstream-response-canary', $failure->getMessage() );
		}
		self::assertCount( 3, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	/** @return array<string, array{int, string, bool}> */
	public static function branch_access_probes(): array {
		return array(
			'empty repository'    => array( 200, '[]', true ),
			'readable branch'     => array( 200, '[{"name":"main","commit":{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}}]', true ),
			'branch reappeared'   => array( 200, '[{"name":"deleted","commit":{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}}]', false ),
			'metadata only'       => array( 404, '{"message":"upstream-response-canary"}', false ),
			'denied contents'     => array( 403, '[]', false ),
			'redirect'            => array( 301, '[]', false ),
			'not modified'        => array( 304, '[]', false ),
			'not a list'          => array( 200, '{}', false ),
			'not JSON'            => array( 200, 'upstream-response-canary', false ),
			'wrong item'          => array( 200, '[null]', false ),
			'missing name'        => array( 200, '[{"commit":{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}}]', false ),
			'invalid branch name' => array( 200, '[{"name":"","commit":{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}}]', false ),
			'wrong commit'        => array( 200, '[{"name":"main","commit":{"sha":"upstream-response-canary"}}]', false ),
			'too many items'      => array( 200, '[{},{}]', false ),
		);
	}

	public function test_branch_access_probe_transient_and_auth_failures_surface_their_real_cause(): void {
		foreach ( array(
			'rejected credential' => array( $this->error_response( 401, array() ), 'credential_rejected', 401 ),
			'rate limited'        => array( $this->error_response( 429, array( 'retry-after' => '60' ) ), 'rate_limited', 429 ),
			'server error'        => array( $this->error_response( 503, array() ), 'http_5xx', 503 ),
			'transport failure'   => array( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' ), 'transport_other', null ),
		) as $label => list( $probe, $expected_reason, $expected_status ) ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array( $this->error_response( 404, array() ), $probe )
			);
			try {
				( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->current_branch_head( 'owner/example', 'deleted' );
				self::fail( 'Probe failure must not resolve branch: ' . $label );
			} catch ( RuntimeException $failure ) {
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried, $label );
				self::assertSame( $expected_reason, $carried->reason, $label );
				self::assertSame( $expected_status, $carried->http_status, $label );
			}
		}
	}

	public function test_public_browse_reports_owner_not_found_and_validates_account_login_and_preserves_sso_and_secondary_rate_limit(): void {
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );

		// Unknown owner 404 emits owner_not_found instead of repository_not_found_or_no_access.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->error_response( 404, array() ) );
		try {
			$browser->browse( RepositoryBrowseRequest::public_owner( 'nonexistent-owner' ) );
			self::fail( 'Unknown public owner must fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'owner_not_found', $exception->failure->reason );
			self::assertSame( 404, $exception->failure->http_status );
		}

		// Invalid account login in GET /users/{owner} fails closed before requesting repos.
		foreach ( array( '../evil', 'bad--owner', 'owner/repo', '' ) as $bad_login ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->response(
						200,
						array(
							'type'  => 'User',
							'login' => $bad_login,
						)
					),
					$this->response( 200, array() ),
				)
			);
			try {
				$browser->browse( RepositoryBrowseRequest::public_owner( 'octocat' ) );
				self::fail( 'Invalid account login must fail closed: ' . $bad_login );
			} catch ( ProviderRequestFailed $exception ) {
				self::assertSame( 'response_invalid', $exception->failure->reason );
				self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
			}
		}

		// X-GitHub-SSO on 403 attaches github.sso_required source_code without leaking URL.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->error_response(
				403,
				array( 'X-GitHub-SSO' => 'required; url=https://github.com/orgs/secret-org/sso?authorization_request=sso_canary' )
			)
		);
		try {
			$browser->repository( 'owner/example', 'read-profile' );
			self::fail( 'SSO-challenged 403 must fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'permission_denied', $exception->failure->reason );
			self::assertSame( 'github.sso_required', $exception->failure->source_code );
			self::assertStringNotContainsString( 'sso_canary', $exception->getMessage() );
		}

		// Secondary rate limit on 403 + Retry-After emits rate_limited_secondary with retry_after.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
			$this->error_response( 403, array( 'Retry-After' => ' 90 ' ) )
		);
		try {
			$browser->repository( 'owner/example', 'read-profile' );
			self::fail( 'Secondary rate limit must fail.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'rate_limited_secondary', $exception->failure->reason );
			self::assertSame( 90, $exception->failure->retry_after );
		}

		// Exhausted browse capacity before page 1 throws ProviderRequestFailed('http_timeout', 503) instead of bare RuntimeException.
		$exhausted = RepositoryBrowseRequest::accessible( 'read-profile' );
		for ( $call = 0; $call < RepositoryBrowseRequest::MAX_REMOTE_CALLS; ++$call ) {
			$exhausted->claim_remote_call();
		}
		try {
			$browser->browse( $exhausted );
			self::fail( 'Empty partial browse must throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 503, $exception->getCode() );
			self::assertSame( 'http_timeout', $exception->failure->reason );
			self::assertSame( 503, $exception->failure->http_status );
		}
	}

	public function test_branch_success_still_requires_the_requested_name_and_commit(): void {
		foreach ( array( 'main', 'other' ) as $name ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				$this->response(
					200,
					array(
						'name'   => $name,
						'commit' => array( 'sha' => str_repeat( 'A', 40 ) ),
					)
				)
			);
			try {
				$head = ( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) )->current_branch_head( 'owner/example', 'main' );
				self::assertSame( 'main', $name );
				self::assertSame( str_repeat( 'a', 40 ), $head );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 'other', $name );
				self::assertSame( 502, $failure->getCode() );
			}
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	/** @return array<string, array{int, array<string, string>, string}> */
	public static function documented_failure_responses(): array {
		// GitHub documents 401/403, private-resource 404 and primary rate-limit headers.
		// https://docs.github.com/en/rest/using-the-rest-api/troubleshooting-the-rest-api
		return array(
			'rejected credential'        => array( 401, array(), 'credential_rejected' ),
			'permission denied'          => array( 403, array(), 'permission_denied' ),
			'private resource ambiguity' => array( 404, array(), 'repository_not_found_or_no_access' ),
			'primary rate limit'         => array(
				403,
				array(
					'x-ratelimit-remaining' => '0',
					'retry-after'           => '120',
					'x-ratelimit-reset'     => '2000000000',
				),
				'rate_limited',
			),
			'explicit rate limit'        => array( 429, array( 'retry-after' => '120' ), 'rate_limited' ),
			'bad input'                  => array( 400, array(), 'http_4xx_other' ),
			'validation failure'         => array( 422, array(), 'http_4xx_other' ),
			'upstream unavailable'       => array( 503, array(), 'http_5xx' ),
			'upstream timeout status'    => array( 504, array(), 'http_5xx' ),
			'refused redirect'           => array( 301, array( 'location' => 'https://example.invalid/remote-canary' ), 'redirect_blocked' ),
		);
	}

	/** @param array<string, string> $headers */
	#[DataProvider( 'documented_failure_responses' )]
	public function test_repository_reads_and_browse_carry_documented_http_failures( int $status, array $headers, string $reason ): void {
		foreach ( array( 'lookup', 'browse', 'branch', 'revision', 'path' ) as $operation ) {
			$responses   = 'revision' === $operation ? array( $this->repository_identity_response() ) : array();
			$responses[] = $this->error_response( $status, $headers );
			if ( in_array( $operation, array( 'branch', 'revision', 'path' ), true ) && 404 === $status ) {
				$responses[] = $this->error_response( 404, array() );
			}
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $responses );
			$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );
			try {
				if ( 'lookup' === $operation ) {
					$browser->repository( 'owner/example', 'read-profile' );
				} elseif ( 'browse' === $operation ) {
					$browser->browse( RepositoryBrowseRequest::accessible( 'read-profile' ) );
				} elseif ( 'branch' === $operation ) {
					$browser->current_branch_head( 'owner/example', 'main', 'read-profile' );
				} elseif ( 'revision' === $operation ) {
					$browser->immutable_ref( 'RocketsAreNostalgic/example-plugin', 'main', '987654321', 'read-profile' );
				} else {
					$browser->path_exists( 'owner/example', str_repeat( 'a', 40 ), 'packages/example', 'read-profile' );
				}
				self::fail( 'A documented failed response must not become a success.' );
			} catch ( RuntimeException $exception ) {
				$expected_reason = 'revision' === $operation && 422 === $status ? 'ref_not_found' : $reason;
				$failure         = ProviderFailure::carried( $exception );
				self::assertNotNull( $failure );
				self::assertSame( $expected_reason, $failure->reason );
				self::assertSame( 'redirect_blocked' === $expected_reason ? null : $status, $failure->http_status );
				self::assertSame( isset( $headers['retry-after'] ) ? 120 : null, $failure->retry_after );
				self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
				self::assertStringNotContainsString( 'remote-canary', $exception->getMessage() );
				self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
			}
		}
	}

	public function test_word_press_error_codes_keep_only_provable_transport_causes(): void {
		// WordPress wraps Requests exceptions and invalid URLs as http_request_failed.
		// https://developer.wordpress.org/reference/classes/wp_http/request/
		foreach ( array(
			'http_request_not_executed' => 'blocked_by_site',
			'http_request_failed'       => 'transport_other',
			'unknown_canary'            => 'transport_other',
		) as $code => $reason ) {
			foreach ( array( 'lookup', 'browse', 'branch', 'revision', 'path' ) as $operation ) {
				$responses   = 'revision' === $operation ? array( $this->repository_identity_response() ) : array();
				$responses[] = new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( $code );
				\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $responses );
				$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub() );
				try {
					match ( $operation ) {
						'lookup' => $browser->repository( 'RocketsAreNostalgic/example-plugin' ),
						'browse' => $browser->browse( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' ) ),
						'branch' => $browser->current_branch_head( 'RocketsAreNostalgic/example-plugin', 'main' ),
						'revision' => $browser->immutable_ref( 'RocketsAreNostalgic/example-plugin', 'main', '987654321' ),
						'path' => $browser->path_exists( 'RocketsAreNostalgic/example-plugin', str_repeat( 'a', 40 ), 'packages/example' ),
					};
					self::fail( 'A transport failure must not become success.' );
				} catch ( RuntimeException $exception ) {
					$failure = ProviderFailure::carried( $exception );
					self::assertNotNull( $failure );
					self::assertSame( $reason, $failure->reason );
					self::assertNull( $failure->http_status );
					self::assertStringNotContainsString( $code, $exception->getMessage() );
				}
			}
		}
	}

	/** @return array<string, array{int, array<string, string>, string}> */
	public static function credential_failure_responses(): array {
		return array(
			'rejected'         => array( 401, array(), 'credential_rejected' ),
			'denied'           => array( 403, array(), 'permission_denied' ),
			'not found'        => array( 404, array(), 'http_4xx_other' ),
			'primary rate'     => array(
				403,
				array(
					'x-ratelimit-remaining' => '0',
					'retry-after'           => '120',
				),
				'rate_limited',
			),
			'rate'             => array( 429, array( 'retry-after' => '120' ), 'rate_limited' ),
			'bad input'        => array( 400, array(), 'http_4xx_other' ),
			'validation'       => array( 422, array(), 'http_4xx_other' ),
			'upstream'         => array( 503, array(), 'http_5xx' ),
			'upstream timeout' => array( 504, array(), 'http_5xx' ),
			'redirect'         => array( 301, array(), 'redirect_blocked' ),
		);
	}

	/** @param array<string, string> $headers */
	#[DataProvider( 'credential_failure_responses' )]
	public function test_credential_validation_preserves_factory_and_attaches_known_cause( int $status, array $headers, string $reason ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->error_response( $status, $headers ) );
		$result  = ( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) ) )->validate_credential( 'read-profile' );
		$failure = $result->failure;
		self::assertSame( 'rate_limited' === $reason ? 'rate_limited' : ( in_array( $status, array( 401, 403 ), true ) ? 'invalid' : 'unavailable' ), $result->reason );
		self::assertInstanceOf( ProviderFailure::class, $failure );
		self::assertSame( $reason, $failure->reason );
		self::assertSame( 'redirect_blocked' === $reason ? null : $status, $failure->http_status );
		self::assertSame( isset( $headers['retry-after'] ) ? 120 : null, $failure->retry_after );
		self::assertStringNotContainsString( self::TOKEN, (string) $result->get_display_message() );
		self::assertStringNotContainsString( 'upstream-response-canary', (string) $result->get_display_message() );
	}

	public function test_missing_credentials_and_failed_transport_keep_safe_validation_causes(): void {
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );
		$result  = $browser->validate_credential( 'missing-profile' );
		$failure = $result->failure;
		self::assertSame( 'invalid', $result->reason );
		self::assertInstanceOf( ProviderFailure::class, $failure );
		self::assertSame( 'credential_missing', $failure->reason );
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		foreach ( array(
			'http_request_not_executed' => 'blocked_by_site',
			'http_request_failed'       => 'transport_other',
		) as $code => $reason ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( $code ) );
			$result  = $browser->validate_credential( 'read-profile' );
			$failure = $result->failure;
			self::assertSame( 'unavailable', $result->reason );
			self::assertInstanceOf( ProviderFailure::class, $failure );
			self::assertSame( $reason, $failure->reason );
			self::assertNull( $failure->http_status );
		}
	}

	public function test_expiration_fact_does_not_overrule_a_success_or_permission_denial(): void {
		foreach ( array( 200, 401, 403 ) as $status ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				array(
					'response' => array( 'code' => $status ),
					'headers'  => array( 'GitHub-Authentication-Token-Expiration' => '2020-01-02 03:04:05 UTC' ),
					'body'     => '{"login":"octocat"}',
				)
			);
			$result  = ( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) ) )->validate_credential( 'read-profile' );
			$failure = $result->failure;
			self::assertSame( 200 === $status, $result->is_valid() );
			if ( 200 === $status ) {
				self::assertSame( '2020-01-02T03:04:05Z', $result->expiry?->expires_at );
			} else {
				self::assertInstanceOf( ProviderFailure::class, $failure );
				self::assertSame( 401 === $status ? 'credential_expired' : 'permission_denied', $failure->reason );
				self::assertSame( 401 === $status ? '2020-01-02T03:04:05Z' : null, $failure->credential_expires_at );
			}
		}
	}

	public function test_credential_store_failure_is_not_a_rejected_credential_and_guards_still_propagate(): void {
		$store_error = new RuntimeException( self::TOKEN );
		$store       = new class( $store_error ) implements \RAN\RepositoryProvider\ProviderCredentialStore {
			public function __construct( private RuntimeException $failure ) {
			}
			public function credential_profiles(): array {
				return array();
			}
			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw $this->failure;
			}
			public function has_webhook_profile(): bool {
				return false;
			}
		};
		foreach ( array( 'lookup', 'browse', 'validation' ) as $operation ) {
			$browser = new RepositoryBrowser( $store );
			try {
				if ( 'lookup' === $operation ) {
					$browser->repository( 'owner/example', 'read-profile' );
				} elseif ( 'browse' === $operation ) {
					$browser->browse( RepositoryBrowseRequest::accessible( 'read-profile' ) );
				} else {
					$result  = $browser->validate_credential( 'read-profile' );
					$failure = $result->failure;
					self::assertSame( 'unavailable', $result->reason );
					self::assertSame( 'credential_store_unavailable', $failure?->reason );
					continue;
				}
				self::fail( 'A failed store must not become success.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 'credential_store_unavailable', ProviderFailure::carried( $failure )?->reason );
				self::assertStringNotContainsString( self::TOKEN, $failure->getMessage() );
			}
		}
		$guard_error = new RuntimeException( 'guard-canary', 409 );
		$browser     = new RepositoryBrowser(
			new RepositoryResolverSecretsStub(),
			static function () use ( $guard_error ): void {
				throw $guard_error;
			}
		);
		try {
			$browser->validate_credential( 'read-profile' );
			self::fail( 'The guard must propagate.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( $guard_error, $failure );
		}
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_partial_transport_failure_and_dropped_items_use_existing_provider_partial_reason(): void {
		$item    = array(
			'id'             => 987654321,
			'full_name'      => 'owner/example',
			'private'        => false,
			'default_branch' => 'main',
		);
		$browser = new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) );
		foreach ( array( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' ), $this->error_response( 503, array() ), $this->error_response( 504, array() ) ) as $tail ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->response( 200, array_fill( 0, 30, $item ) ), $tail ) );
			$result = $browser->browse( RepositoryBrowseRequest::accessible( 'read-profile' ) );
			self::assertCount( 30, $result->repositories );
			self::assertSame( RepositoryBrowseResult::PROVIDER, $result->partial_reason );
		}
		foreach ( array( array( $item, array( 'full_name' => self::TOKEN ) ), array( array( 'full_name' => self::TOKEN ) ), array( $item, array_replace( $item, array( 'id' => str_repeat( 'x', 192 ) ) ) ) ) as $items ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->response( 200, $items ) );
			$result = $browser->browse( RepositoryBrowseRequest::accessible( 'read-profile' ) );
			self::assertSame( RepositoryBrowseResult::PROVIDER, $result->partial_reason );
			self::assertCount( count( $items ) - 1, $result->repositories );
		}
	}

	public function test_bad_and_oversized_successful_replies_carry_response_failures(): void {
		foreach ( array(
			'invalid'  => 'response_invalid',
			'object'   => 'response_invalid',
			'oversize' => 'response_too_large',
		) as $shape => $reason ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => 'oversize' === $shape ? str_repeat( 'x', RepositoryBrowseRequest::PER_RESPONSE_BYTES + 1 ) : ( 'object' === $shape ? '{}' : 'null' ),
				)
			);
			try {
				( new RepositoryBrowser( new RepositoryResolverSecretsStub( array( 'read-profile' => self::TOKEN ) ) ) )->browse( RepositoryBrowseRequest::accessible( 'read-profile' ) );
				self::fail( 'A malformed or oversized response must fail closed.' );
			} catch ( RuntimeException $exception ) {
				$carried = ProviderFailure::carried( $exception );
				self::assertNotNull( $carried );
				self::assertSame( $reason, $carried->reason );
				self::assertSame( 'provider_unavailable', $carried->deployment_outcome_code() );
			}
		}
	}

	public function test_diagnostics_distinguish_rejection_permission_and_carried_rate_limit(): void {
		foreach ( array( array( 401, array(), 'gh.repository.credential_rejected' ), array( 403, array(), 'gh.repository.denied' ), array( 403, array( 'x-ratelimit-remaining' => '0' ), 'gh.repository.rate_limited' ), array( 503, array(), 'gh.repository.unavailable' ) ) as [ $status, $headers, $code ] ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->error_response( $status, $headers ) );
			$results = ( new \RAN\BoosterGitHubProvider\V1\Diagnostics( new RepositoryBrowser( new RepositoryResolverSecretsStub() ) ) )->diagnose(
				new \RAN\RepositoryProvider\ProviderDiagnosticRequest( null, 'owner/example' )
			);
			self::assertSame( $code, $results[1]->code );
			if ( 503 === $status ) {
				self::assertNotNull( $results[1]->failure );
			}
			self::assertStringNotContainsString( 'upstream-response-canary', implode( ' ', $results[1]->to_array() ) );
		}
	}

	public function test_diagnostics_does_not_call_local_credential_failures_remote_rejections(): void {
		foreach ( array( new RepositoryResolverSecretsStub(), new RepositoryResolverSecretsStub( array( 'read-profile' => '' ) ) ) as $store ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset( $this->response( 200, array() ) );
			$results = ( new \RAN\BoosterGitHubProvider\V1\Diagnostics( new RepositoryBrowser( $store ) ) )->diagnose(
				new \RAN\RepositoryProvider\ProviderDiagnosticRequest( 'read-profile', 'owner/example' )
			);
			self::assertSame( 'gh.repository.credential_unavailable', $results[1]->code );
			self::assertSame( 'The saved GitHub credential is not available for this check.', $results[1]->message );
			self::assertNotNull( $results[1]->failure );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	public function test_list_branches_supports_public_private_and_empty_repositories(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response( false, '987654321' ),
				$this->response(
					200,
					array(
						array( 'name' => 'main' ),
						array( 'name' => 'develop' ),
					)
				),
			)
		);
		$secrets  = new RepositoryResolverSecretsStub( array( 'private-profile' => self::TOKEN ) );
		$provider = $this->provider( $secrets );
		$public   = $provider->list_branches(
			new RepositoryBranchListRequest( new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null ) )
		);

		self::assertSame( array( 'main', 'develop' ), $public->branches );
		self::assertSame( 'main', $public->default_branch );
		self::assertTrue( $public->is_default( 'main' ) );
		self::assertFalse( $public->is_partial() );
		self::assertSame( array(), $secrets->lookups );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 2, $requests );
		self::assertSame( 'https://api.github.com/repos/RocketsAreNostalgic/example-plugin', $requests[0]['url'] );
		self::assertSame( 'https://api.github.com/repos/RocketsAreNostalgic/example-plugin/branches?per_page=100&page=1', $requests[1]['url'] );
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertArrayNotHasKey( 'Authorization', $requests[1]['arguments']['headers'] );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true, '987654321' ),
				$this->response( 200, array() ),
			)
		);
		$private_empty = $provider->list_branches(
			new RepositoryBranchListRequest( new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', true, 'private-profile' ) )
		);

		self::assertSame( array(), $private_empty->branches );
		self::assertSame( 'main', $private_empty->default_branch );
		self::assertFalse( $private_empty->is_partial() );
		self::assertSame( array( 'private-profile' ), $secrets->lookups );
		foreach ( \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() as $request ) {
			self::assertSame( 'Bearer ' . self::TOKEN, $request['arguments']['headers']['Authorization'] );
			self::assertStringNotContainsString( self::TOKEN, $request['url'] );
		}
	}

	public function test_list_branches_paginates_deduplicates_and_distinguishes_exact_200_from_truncated_200(): void {
		$make_branches = static function ( int $start, int $count ): array {
			$items = array();
			for ( $i = $start; $i < $start + $count; ++$i ) {
				$items[] = array( 'name' => 'branch-' . $i );
			}
			return $items;
		};
		$browser       = new RepositoryBrowser( new RepositoryResolverSecretsStub() );
		$reference     = new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null );

		// Exact 200 across 3 pages where page 2 has 10 duplicates and page 3 has 10 remaining (< 100): not partial.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ),
				$this->response( 200, array_merge( $make_branches( 1, 10 ), $make_branches( 101, 90 ) ) ),
				$this->response( 200, $make_branches( 191, 10 ) ),
			)
		);
		$exact = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $exact->branches );
		self::assertFalse( $exact->is_partial() );
		self::assertNull( $exact->partial_reason );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		// Two full 100-item pages where page 2 Link has no rel="next" is complete (not partial), in 3 calls.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ) + array(
					'headers' => array(
						'Link' => '<https://api.github.com/repositories/987654321/branches?per_page=100&page=2>; rel="next", <https://api.github.com/repositories/987654321/branches?per_page=100&page=2>; rel="last"',
					),
				),
				$this->response( 200, $make_branches( 101, 100 ) ) + array(
					'headers' => array(
						'Link' => '<https://api.github.com/repositories/987654321/branches?per_page=100&page=1>; rel="prev", <https://api.github.com/repositories/987654321/branches?per_page=100&page=1>; rel="first"',
					),
				),
			)
		);
		$complete_two_pages = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $complete_two_pages->branches );
		self::assertFalse( $complete_two_pages->is_partial() );
		self::assertNull( $complete_two_pages->partial_reason );
		self::assertCount( 3, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		// Two full 100-item pages with no Link header followed by an empty page 3 is also complete (not partial).
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ),
				$this->response( 200, $make_branches( 101, 100 ) ),
				$this->response( 200, array() ),
			)
		);
		$complete_without_link = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $complete_without_link->branches );
		self::assertFalse( $complete_without_link->is_partial() );
		self::assertNull( $complete_without_link->partial_reason );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		// Two full 100-item pages where page 2 advertises rel="next" marks LIMIT in 3 calls without following Link URL.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ) + array(
					'headers' => array(
						'link' => '<https://untrusted.example/page=2>; rel="next"',
					),
				),
				$this->response( 200, $make_branches( 101, 100 ) ) + array(
					'headers' => array(
						'link' => '<https://untrusted.example/page=1>; rel="prev", <https://untrusted.example/page=3>; rel="next"',
					),
				),
			)
		);
		$full_pages_with_next = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $full_pages_with_next->branches );
		self::assertTrue( $full_pages_with_next->is_partial() );
		self::assertSame( RepositoryBranchListResult::LIMIT, $full_pages_with_next->partial_reason );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 3, $requests );
		self::assertSame( 'https://api.github.com/repos/RocketsAreNostalgic/example-plugin/branches?per_page=100&page=2', $requests[2]['url'] );

		// A 201st unique branch on page 3 without Link headers truncates at 200 with LIMIT.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ),
				$this->response( 200, $make_branches( 101, 100 ) ),
				$this->response( 200, $make_branches( 201, 1 ) ),
			)
		);
		$overflow_page_three = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $overflow_page_three->branches );
		self::assertSame( RepositoryBranchListResult::LIMIT, $overflow_page_three->partial_reason );

		// A 201st unique branch on a short final page truncates at 200 with LIMIT.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $make_branches( 1, 100 ) ),
				$this->response( 200, array_merge( $make_branches( 1, 10 ), $make_branches( 101, 90 ) ) ),
				$this->response( 200, $make_branches( 191, 11 ) ),
			)
		);
		$overflow = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertCount( 200, $overflow->branches );
		self::assertSame( RepositoryBranchListResult::LIMIT, $overflow->partial_reason );
	}

	public function test_list_branches_rejects_identity_change_and_page_one_failure_and_maps_partial_failures(): void {
		$browser   = new RepositoryBrowser( new RepositoryResolverSecretsStub() );
		$reference = new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null );

		// Identity change fails before listing branches.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->repository_identity_response( false, '111111111' ) )
		);
		try {
			$browser->list_branches( new RepositoryBranchListRequest( $reference ) );
			self::fail( 'Changed repository identity must reject branch listing.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'repository_identity_changed', $failure->failure->reason );
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}

		// Page-1 failure rethrows instead of returning an empty partial result.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->error_response( 429, array( 'Retry-After' => '60' ) ),
			)
		);
		try {
			$browser->list_branches( new RepositoryBranchListRequest( $reference ) );
			self::fail( 'Page-1 branch failure must rethrow.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'rate_limited', $failure->failure->reason );
			self::assertSame( 60, $failure->failure->retry_after );
		}

		// Invalid items are skipped and flagged as PROVIDER; invalid default_branch becomes null.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					200,
					array(
						'id'             => '987654321',
						'full_name'      => 'RocketsAreNostalgic/example-plugin',
						'private'        => false,
						'default_branch' => 'invalid branch',
					)
				),
				$this->response(
					200,
					array(
						array( 'name' => 'main' ),
						array( 'name' => 'bad..branch' ),
						array( 'missing' => true ),
					)
				),
			)
		);
		$skipped = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertSame( array( 'main' ), $skipped->branches );
		self::assertNull( $skipped->default_branch );
		self::assertSame( RepositoryBranchListResult::PROVIDER, $skipped->partial_reason );

		// Page 2+ failures return partial results with exact mapped reasons.
		$first_page = array();
		for ( $i = 1; $i <= 100; ++$i ) {
			$first_page[] = array( 'name' => 'branch-' . $i );
		}
		foreach ( array(
			array( $this->error_response( 429, array() ), RepositoryBranchListResult::RATE_LIMIT ),
			array( $this->error_response( 401, array() ), RepositoryBranchListResult::AUTHORIZATION ),
			array( $this->error_response( 503, array() ), RepositoryBranchListResult::PROVIDER ),
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => str_repeat( 'x', RepositoryBranchListRequest::PER_RESPONSE_BYTES + 1 ),
				),
				RepositoryBranchListResult::LIMIT,
			),
		) as [ $second_page, $expected_reason ] ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->repository_identity_response(),
					$this->response( 200, $first_page ),
					$second_page,
				)
			);
			$partial = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
			self::assertCount( 100, $partial->branches );
			self::assertSame( $expected_reason, $partial->partial_reason );
		}

		// Page-2 failure after an all-invalid page 1 returns a partial result instead of rethrowing.
		$all_invalid_page = array_fill( 0, 100, array( 'name' => 'bad..branch' ) );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->response( 200, $all_invalid_page ),
				$this->error_response( 429, array() ),
			)
		);
		$all_invalid_partial = $browser->list_branches( new RepositoryBranchListRequest( $reference ) );
		self::assertSame( array(), $all_invalid_partial->branches );
		self::assertSame( RepositoryBranchListResult::RATE_LIMIT, $all_invalid_partial->partial_reason );
	}

	private function provider( RepositoryResolverSecretsStub $secrets ): GitHubProvider {
		$provider = GitHubProvider::create(
			$secrets,
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}

	/**
	 * @return array<array-key,mixed>
	 */
	private function repository_identity_response( bool $is_private = false, string $id = '987654321' ): array {
		return $this->response(
			200,
			array(
				'id'             => $id,
				'full_name'      => 'RocketsAreNostalgic/example-plugin',
				'private'        => $is_private,
				'default_branch' => 'main',
			)
		);
	}

	/**
	 * @param array<array-key,mixed> $body
	 * @return array<array-key,mixed>
	 */
	private function response( int $status, array $body ): array {
		return array(
			'response' => array( 'code' => $status ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
			'body'     => json_encode( $body, JSON_THROW_ON_ERROR ),
		);
	}

	/**
	 * @param array<array-key,mixed> $headers
	 * @return array<array-key,mixed>
	 */
	private function error_response( int $status, array $headers ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			'body'     => '{"message":"upstream-response-canary"}',
		);
	}
}

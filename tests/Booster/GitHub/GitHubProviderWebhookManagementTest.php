<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RuntimeException;

final class GitHubProviderWebhookManagementTest extends TestCase {

	private const SAVED_TOKEN = 'saved-token-canary';
	private const SECRET      = 'signing-secret-canary';

	/** @return iterable<string, array{'upsert-create'|'upsert-repair'|'check'|'ping'|'delete'}> */
	public static function management_credential_sources(): iterable {
		foreach ( array( 'upsert-create', 'upsert-repair', 'check', 'ping', 'delete' ) as $operation ) {
			yield $operation . ' with saved credential' => array( $operation );
		}
	}

	/** @param 'upsert-create'|'upsert-repair'|'check'|'ping'|'delete' $operation */
	#[DataProvider( 'management_credential_sources' )]
	public function test_management_operation_uses_the_selected_saved_credential( string $operation ): void {
		$store    = new RepositoryResolverSecretsStub( array( 'saved-profile' => self::SAVED_TOKEN ) );
		$provider = $this->provider( $store );
		$token    = self::SAVED_TOKEN;
		$profile  = 'saved-profile';

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $this->responses_for( $operation ) );

		$result   = $this->operate( $provider, $operation, $profile );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		$expected = $this->operation_expectation( $operation );

		self::assertTrue( $result->succeeded() );
		self::assertSame( $expected['code'], $result->code() );
		self::assertSame( $expected['methods'], array_column( array_column( $requests, 'arguments' ), 'method' ) );
		self::assertSame( array( 'saved-profile' ), $store->lookups );
		self::assertNotEmpty( $requests );
		foreach ( $requests as $remote_request ) {
			self::assertSame( 'Bearer ' . $token, $remote_request['arguments']['headers']['Authorization'] );
			self::assertSame( 0, $remote_request['arguments']['redirection'] );
			self::assertLessThanOrEqual( 262144, $remote_request['arguments']['limit_response_size'] );
		}
		self::assertLessThanOrEqual( 5, count( $requests ) );
		if ( isset( $expected['mutation'] ) ) {
			$payload = json_decode( $requests[ $expected['mutation'] ]['arguments']['body'], true, 32, JSON_THROW_ON_ERROR );
			self::assertSame( 'https://site.example/hook', $payload['config']['url'] ?? null );
			self::assertSame( self::SECRET, $payload['config']['secret'] ?? null );
			self::assertSame( array( 'push' ), $payload['events'] ?? null );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test-only secret-containment assertion.
		$serialized = json_encode( $result->to_array(), JSON_THROW_ON_ERROR );
		self::assertStringNotContainsString( self::SAVED_TOKEN, $serialized );
		self::assertStringNotContainsString( self::SECRET, $serialized );
	}

	/** @return iterable<string, array{string|null, string, string, int}> */
	public static function invalid_credential_sources(): iterable {
		yield 'no saved credential' => array( null, 'invalid_token', 'Choose a saved GitHub credential.', 0 );
		yield 'blank saved credential' => array( '   ', 'invalid_token', 'Choose a saved GitHub credential.', 0 );
		yield 'unavailable saved credential' => array( 'missing-profile', 'credential_missing', 'The selected GitHub credential is unavailable. Nothing was changed on GitHub.', 1 );
		yield 'empty secret saved credential' => array( 'empty-secret', 'credential_format_invalid', 'The selected GitHub credential is unavailable. Nothing was changed on GitHub.', 1 );
	}

	#[DataProvider( 'invalid_credential_sources' )]
	public function test_invalid_credential_source_returns_failed_result_before_any_remote_request(
		?string $profile,
		string $expected_code,
		string $expected_remediation,
		int $lookups
	): void {
		$store    = new RepositoryResolverSecretsStub(
			array(
				'saved-profile' => self::SAVED_TOKEN,
				'empty-secret'  => '',
			)
		);
		$provider = $this->provider( $store );

		foreach ( array( 'upsert-create', 'check', 'ping', 'delete' ) as $operation ) {
			$store->lookups = array();
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );

			$result = $this->operate( $provider, $operation, $profile );

			self::assertSame( 'failed', $result->state(), $operation );
			self::assertSame( $expected_code, $result->code(), $operation );
			self::assertSame( $expected_remediation, $result->to_array()['remediation'], $operation );
			self::assertNull( $result->hook_id(), $operation );
			self::assertCount( $lookups, $store->lookups, $operation );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $operation );
		}
	}

	public function test_credential_store_failure_returns_failed_result_without_remote_requests(): void {
		$store    = new class() implements \RAN\RepositoryProvider\ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}
			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw new RuntimeException( 'store-secret-canary' );
			}
			public function has_webhook_profile(): bool {
				return false;
			}
		};
		$provider = GitHubProvider::create(
			$store,
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		foreach ( array( 'upsert-create', 'check', 'ping', 'delete' ) as $operation ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );

			$result = $this->operate( $provider, $operation, 'saved-profile' );

			self::assertSame( 'failed', $result->state(), $operation );
			self::assertSame( 'credential_store_unavailable', $result->code(), $operation );
			self::assertStringNotContainsString( 'store-secret-canary', $result->to_array()['remediation'], $operation );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $operation );
		}
	}

	public function test_zero_scope_classic_pat_stops_as_classic_scope_insufficient_through_provider(): void {
		$classic_token = 'ghp_' . str_repeat( 'a', 40 );
		$store         = new RepositoryResolverSecretsStub(
			array(
				'classic-zero' => array(
					'token' => $classic_token,
					'kind'  => 'classic',
				),
			)
		);
		$provider      = $this->provider( $store );

		foreach ( array( array( 'x-oauth-scopes' => '' ), array() ) as $headers ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->response( 200, array( 'id' => 101 ), $headers ),
					$this->response( 403, array( 'message' => 'Must have admin rights to Repository.' ) ),
				)
			);

			$result = $provider->check( '101', 'owner/example', 'https://site.example/hook', 'classic-zero' );

			self::assertSame( 'failed', $result->state() );
			self::assertSame( 'classic_scope_insufficient', $result->code() );
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	private function provider( RepositoryResolverSecretsStub $store ): GitHubProvider {
		$provider = GitHubProvider::create(
			$store,
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}

	/** @param 'upsert-create'|'upsert-repair'|'check'|'ping'|'delete' $operation */
	private function operate( GitHubProvider $provider, string $operation, ?string $profile ): RepositoryWebhookOperationResult {
		return match ( $operation ) {
			'upsert-create', 'upsert-repair' => $provider->upsert( '101', 'owner/example', 'https://site.example/hook', $profile, self::SECRET ),
			'check'                          => $provider->check( '101', 'owner/example', 'https://site.example/hook', $profile ),
			'ping'                           => $provider->ping( '101', 'owner/example', 'https://site.example/hook', $profile ),
			'delete'                         => $provider->delete( '101', 'owner/example', 'https://site.example/hook', $profile ),
		};
	}

	/**
	 * @param 'upsert-create'|'upsert-repair'|'check'|'ping'|'delete' $operation
	 * @return list<array<string, mixed>>
	 */
	private function responses_for( string $operation ): array {
		$repo = $this->response( 200, array( 'id' => 101 ), array( 'x-oauth-scopes' => 'admin:repo_hook' ) );
		$hook = $this->hook();

		return match ( $operation ) {
			'upsert-create' => array( $repo, $this->response( 200, array() ), $this->response( 201, $hook ), $this->response( 200, $hook ) ),
			'upsert-repair' => array( $repo, $this->response( 200, array( $hook ) ), $this->response( 200, $hook ), $this->response( 200, $hook ) ),
			'check'         => array( $repo, $this->response( 200, array( $hook ) ) ),
			'ping'          => array( $repo, $this->response( 200, array( $hook ) ), $this->response( 204, array() ) ),
			'delete'        => array( $repo, $this->response( 200, array( $hook ) ), $this->response( 204, array() ), $this->response( 200, array() ) ),
		};
	}

	/**
	 * @param 'upsert-create'|'upsert-repair'|'check'|'ping'|'delete' $operation
	 * @return array{code:string,methods:list<string>,mutation?:int}
	 */
	private function operation_expectation( string $operation ): array {
		return match ( $operation ) {
			'upsert-create' => array(
				'code'     => 'configured_pending_delivery',
				'methods'  => array( 'GET', 'GET', 'POST', 'GET' ),
				'mutation' => 2,
			),
			'upsert-repair' => array(
				'code'     => 'repaired_pending_delivery',
				'methods'  => array( 'GET', 'GET', 'PATCH', 'GET' ),
				'mutation' => 2,
			),
			'check'         => array(
				'code'    => 'configuration_confirmed',
				'methods' => array( 'GET', 'GET' ),
			),
			'ping'          => array(
				'code'    => 'ping_requested',
				'methods' => array( 'GET', 'GET', 'POST' ),
			),
			'delete'        => array(
				'code'    => 'absence_confirmed',
				'methods' => array( 'GET', 'GET', 'DELETE', 'GET' ),
			),
		};
	}

	/** @return array<string, mixed> */
	private function hook(): array {
		return array(
			'id'     => 55,
			'active' => true,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => 'https://site.example/hook',
				'content_type' => 'json',
			),
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private function response( int $status, mixed $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test transport fixture.
			'body'     => json_encode( $body, JSON_THROW_ON_ERROR ),
		);
	}
}

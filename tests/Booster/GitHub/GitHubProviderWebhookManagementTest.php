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

	/** @return iterable<string, array{string|null, string, int}> */
	public static function invalid_credential_sources(): iterable {
		yield 'no saved credential' => array( null, 'Choose a saved GitHub credential.', 0 );
		yield 'unavailable saved credential' => array( 'missing-profile', 'The selected GitHub credential is unavailable.', 1 );
	}

	#[DataProvider( 'invalid_credential_sources' )]
	public function test_invalid_credential_source_fails_before_any_remote_request(
		?string $profile,
		string $message,
		int $lookups
	): void {
		$store    = new RepositoryResolverSecretsStub( array( 'saved-profile' => self::SAVED_TOKEN ) );
		$provider = $this->provider( $store );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );

		try {
			$provider->check( '101', 'owner/example', 'https://site.example/hook', $profile );
			self::fail( 'Invalid credential selection must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertSame( $message, $exception->getMessage() );
		}

		self::assertCount( $lookups, $store->lookups );
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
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

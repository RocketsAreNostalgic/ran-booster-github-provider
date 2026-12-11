<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\RepositoryBrowser;
use RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError;
use RAN\BoosterGitHubProvider\V1\RepositoryWebhookClient;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;

final class RepositoryWebhookClientTest extends TestCase {

	private const TOKEN  = 'request-token-canary';
	private const SECRET = 'webhook-signing-canary-which-must-not-return';
	private const REPO   = 'owner/example';
	private const ID     = '101';
	private const URL    = 'https://site.example/hook';

	/** @return iterable<string, array{'upsert'|'check'|'ping'|'delete'}> */
	public static function all_actions(): iterable {
		yield 'upsert' => array( 'upsert' );
		yield 'check' => array( 'check' );
		yield 'ping' => array( 'ping' );
		yield 'delete' => array( 'delete' );
	}

	/** @param 'upsert'|'check'|'ping'|'delete' $action */
	#[DataProvider( 'all_actions' )]
	public function test_repository_identity_mismatch_stops_every_action_before_hooks_or_secrets( string $action ): void {
		$cases = array(
			'repository_identity_mismatch' => array( array( 'id' => 999 ) ),
			'response_invalid'             => array( array( 'full_name' => self::REPO ), array(), '<html>portal</html>' ),
		);
		foreach ( $cases as $expected_code => $bodies ) {
			foreach ( $bodies as $body ) {
				\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
					array(
						is_string( $body )
							? array(
								'response' => array( 'code' => 200 ),
								'headers'  => array( 'x-oauth-scopes' => 'admin:repo_hook' ),
								'body'     => $body,
							)
							: $this->response( 200, $body, array( 'x-oauth-scopes' => 'admin:repo_hook' ) ),
					)
				);

				$result   = $this->invoke( $action );
				$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

				self::assertSame( 'failed', $result->state(), $action );
				self::assertSame( $expected_code, $result->code(), $action );
				self::assertNull( $result->hook_id(), $action );
				self::assertSame( 'unknown', $result->to_array()['delivery'], $action );
				self::assertCount( 1, $requests, $action . ' must not list or mutate hooks on preflight refusal.' );
				self::assertSame( 'https://api.github.com/repos/owner/example', $requests[0]['url'] );
				self::assertSame( 65536, $requests[0]['arguments']['limit_response_size'] );
				self::assertSame( 0, $requests[0]['arguments']['redirection'] );
				$this->assert_no_secrets( $result );
			}
		}
	}

	/** @return iterable<string, array{string}> */
	public static function insufficient_classic_scopes(): iterable {
		yield 'write:repo_hook cannot remove a hook' => array( 'write:repo_hook' );
		yield 'read:repo_hook' => array( 'read:repo_hook' );
		yield 'public_repo is not repo' => array( 'public_repo' );
		yield 'unrelated scopes' => array( 'gist, workflow' );
	}

	#[DataProvider( 'insufficient_classic_scopes' )]
	public function test_classic_scope_insufficient_stops_every_action_without_removal_clause( string $scopes ): void {
		foreach ( array( 'upsert', 'check', 'ping', 'delete' ) as $action ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array( $this->response( 200, array( 'id' => 101 ), array( 'x-oauth-scopes' => $scopes ) ) )
			);

			$result   = $this->invoke( $action );
			$evidence = $result->to_array();
			$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

			self::assertSame( 'failed', $result->state(), $action );
			self::assertSame( 'classic_scope_insufficient', $result->code(), $action );
			self::assertNull( $result->hook_id(), $action );
			self::assertStringNotContainsString( 'by hand', $evidence['remediation'], 'Classic scope failure never appends manual removal.' );
			self::assertCount( 1, $requests, $action . ' must stop before listing hooks.' );
			$this->assert_no_secrets( $result );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test-only scope-containment assertion.
			$encoded = json_encode( $evidence, JSON_THROW_ON_ERROR );
			self::assertStringNotContainsString( 'workflow', $encoded );
			self::assertStringNotContainsString( 'gist', $encoded );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function sufficient_classic_scopes(): iterable {
		yield 'admin:repo_hook alone' => array( 'admin:repo_hook' );
		yield 'admin:repo_hook with unrelated scopes' => array( 'admin:repo_hook, gist' );
		yield 'repo alone' => array( 'repo' );
		yield 'case-insensitive Repo' => array( 'Repo' );
	}

	#[DataProvider( 'sufficient_classic_scopes' )]
	public function test_sufficient_classic_scopes_proceed_to_hook_operations( string $scopes ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response( 200, array( 'id' => 101 ), array( 'x-oauth-scopes' => $scopes ) ),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
			)
		);

		$result = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );

		self::assertTrue( $result->succeeded() );
		self::assertSame( 'configuration_confirmed', $result->code() );
		self::assertSame( '55', $result->hook_id() );
	}

	/** @param 'upsert'|'check'|'ping'|'delete' $action */
	#[DataProvider( 'all_actions' )]
	public function test_preflight_transport_and_server_errors_preserve_their_exact_codes( string $action ): void {
		foreach ( array(
			array( new RepositoryResolverWpError( 'http_request_failed' ), 'transport_other' ),
			array( new RepositoryResolverWpError( 'http_request_timed_out' ), 'http_timeout' ),
			array( new RepositoryResolverWpError( 'http_dns_failed' ), 'dns_failed' ),
			array( new RepositoryResolverWpError( 'http_tls_failed' ), 'tls_failed' ),
			array( new RepositoryResolverWpError( 'http_request_not_executed' ), 'blocked_by_site' ),
			array( $this->response( 302, array(), array( 'Location' => 'https://other.example/repos' ) ), 'redirect_blocked' ),
			array( $this->response( 405, array( 'message' => 'upstream-response-canary' ) ), 'http_4xx_other' ),
			array( $this->response( 410, array( 'message' => 'upstream-response-canary' ) ), 'http_4xx_other' ),
			array( $this->response( 403, array(), array( 'X-GitHub-SSO' => 'required; url=https://github.com/orgs/org/sso?authorization_request=secret' ) ), 'sso_authorization_required' ),
			array( $this->response( 503, array( 'message' => 'upstream-response-canary' ) ), 'assessment_unavailable' ),
		) as list( $reply, $expected_code ) ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $reply ) );

			$result = $this->invoke( $action );

			self::assertSame( 'failed', $result->state(), $action . ':' . $expected_code );
			self::assertSame( $expected_code, $result->code(), $action . ':' . $expected_code );
			self::assertNull( $result->hook_id(), $action . ':' . $expected_code );
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $action . ':' . $expected_code );
			$this->assert_no_secrets( $result );
		}
	}

	/** @return iterable<string, array{int, array<string, string>, string}> */
	public static function preflight_http_failures(): iterable {
		yield 'unauthorized' => array( 401, array(), 'credential_rejected' );
		yield 'forbidden' => array( 403, array(), 'permission_denied' );
		yield 'primary rate limit' => array( 403, array( 'x-ratelimit-remaining' => '0' ), 'rate_limited' );
		yield 'too many requests' => array( 429, array(), 'rate_limited' );
		yield 'not found' => array( 404, array(), 'repository_not_found_or_no_access' );
		yield 'bad request' => array( 400, array(), 'http_4xx_other' );
		yield 'unprocessable' => array( 422, array(), 'http_4xx_other' );
	}

	/** @param array<string, string> $headers */
	#[DataProvider( 'preflight_http_failures' )]
	public function test_preflight_http_failures_are_failed_and_delete_appends_manual_removal_only_on_access_codes( int $status, array $headers, string $code ): void {
		foreach ( array( 'upsert', 'check', 'ping', 'delete' ) as $action ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array( $this->response( $status, array( 'message' => 'upstream-response-canary' ), $headers ) )
			);

			$result      = $this->invoke( $action );
			$remediation = $result->to_array()['remediation'];

			self::assertSame( 'failed', $result->state(), $action );
			self::assertSame( $code, $result->code(), $action );
			self::assertNull( $result->hook_id(), $action );
			self::assertLessThanOrEqual( 255, strlen( $remediation ), $action );
			$expects_by_hand = 'delete' === $action && in_array( $code, array( 'credential_rejected', 'permission_denied', 'repository_not_found_or_no_access' ), true );
			if ( $expects_by_hand ) {
				self::assertStringEndsWith( ' Or remove the webhook by hand on GitHub.', $remediation, $action );
			} else {
				self::assertStringNotContainsString( 'by hand', $remediation, $action );
			}
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $action );
			$this->assert_no_secrets( $result );
		}
	}

	/** @param 'upsert'|'check'|'ping'|'delete' $action */
	#[DataProvider( 'all_actions' )]
	public function test_multiple_matching_hooks_fail_closed_across_every_action( string $action ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, self::URL ), $this->hook( 56, self::URL ) ) ),
			)
		);

		$result   = $this->invoke( $action );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertSame( 'failed', $result->state(), $action );
		self::assertSame( 'matching_hooks_ambiguous', $result->code(), $action );
		self::assertNull( $result->hook_id(), $action );
		self::assertSame( array( 'GET', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ), $action );
	}

	/** @param 'upsert'|'check'|'ping'|'delete' $action */
	#[DataProvider( 'all_actions' )]
	public function test_third_full_discovery_page_stops_every_action_as_incomplete( string $action ): void {
		$page = array();
		for ( $id = 1; $id <= 100; ++$id ) {
			$page[] = $this->hook( $id, 'https://other.example/' . $id );
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, $page ),
				$this->response( 200, $page ),
				$this->response( 200, $page ),
			)
		);

		$result = $this->invoke( $action );

		self::assertSame( 'failed', $result->state(), $action );
		self::assertSame( 'hook_inventory_incomplete', $result->code(), $action );
		self::assertNull( $result->hook_id(), $action );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $action );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_hook_lists(): iterable {
		yield 'hook list is an object' => array( '{"message":"not a list"}' );
		yield 'hook list is an empty object' => array( '{}' );
		yield 'hook list is a sequential numeric-key object' => array( '{"0":{"id":99}}' );
		yield 'hook list entry lacks an identity' => array( '[{"name":"web"}]' );
	}

	#[DataProvider( 'invalid_hook_lists' )]
	public function test_invalid_hook_list_stops_every_action_before_mutation( string $body ): void {
		foreach ( array( 'upsert', 'check', 'ping', 'delete' ) as $action ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->repo_ok(),
					$this->raw_response( 200, $body ),
					$this->response( 503, array() ),
				)
			);

			$result = $this->invoke( $action );

			self::assertSame( 'failed', $result->state(), $action );
			self::assertSame( 'hook_inventory_invalid', $result->code(), $action );
			self::assertSame( 'unknown', $result->to_array()['delivery'], $action );
			self::assertNull( $result->hook_id(), $action );
			self::assertSame( array( 'GET', 'GET' ), array_column( array_column( \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), 'arguments' ), 'method' ), $action );
		}
	}

	/** @return iterable<string, array{string, string, bool}> */
	public static function exact_callback_url_cases(): iterable {
		yield 'exact standard URL' => array( 'https://site.example/wp-json/ran/v1/hook', 'https://site.example/wp-json/ran/v1/hook', true );
		yield 'exact rest_route query' => array( 'https://site.example/?rest_route=/ran/v1/hook', 'https://site.example/?rest_route=/ran/v1/hook', true );
		yield 'exact non-default port' => array( 'https://site.example:8443/hook', 'https://site.example:8443/hook', true );
		yield 'case differs' => array( 'https://site.example/Hook', 'https://site.example/hook', false );
		yield 'trailing slash differs' => array( 'https://site.example/hook/', 'https://site.example/hook', false );
		yield 'explicit default port differs' => array( 'https://site.example:443/hook', 'https://site.example/hook', false );
		yield 'query parameter order differs' => array( 'https://site.example/?b=2&a=1', 'https://site.example/?a=1&b=2', false );
		yield 'percent encoding differs' => array( 'https://site.example/?rest_route=%2Fran%2Fv1%2Fhook', 'https://site.example/?rest_route=/ran/v1/hook', false );
		yield 'non-default port differs' => array( 'https://site.example:8443/hook', 'https://site.example/hook', false );
	}

	#[DataProvider( 'exact_callback_url_cases' )]
	public function test_callback_url_matching_is_strictly_byte_for_byte( string $remote_url, string $callback_url, bool $should_match ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, $remote_url ) ) ),
			)
		);

		$result = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, $callback_url, self::TOKEN );

		self::assertTrue( $result->succeeded() );
		if ( $should_match ) {
			self::assertSame( 'configuration_confirmed', $result->code() );
			self::assertSame( '55', $result->hook_id() );
		} else {
			self::assertSame( 'hook_absent', $result->code() );
			self::assertNull( $result->hook_id() );
			self::assertTrue( $result->confirms_absence() );
		}
	}

	public function test_upsert_creates_hook_across_three_pages_without_requesting_ping(): void {
		$page = array();
		for ( $id = 1; $id <= 100; ++$id ) {
			$page[] = $this->hook( $id, 'https://other.example/' . $id );
		}
		$created = $this->hook( 999, self::URL );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, $page ),
				$this->response( 200, $page ),
				$this->response( 200, array( $this->hook( 301, 'https://other.example/301' ) ) ),
				$this->response( 201, $created ),
				$this->response( 200, $created ),
			)
		);

		$result   = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertTrue( $result->succeeded() );
		self::assertSame( 'configured_pending_delivery', $result->code() );
		self::assertSame( '999', $result->hook_id() );
		self::assertSame( 'configured_pending_delivery', $result->to_array()['delivery'] );
		self::assertCount( 6, $requests );
		self::assertSame( array( 'GET', 'GET', 'GET', 'GET', 'POST', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
		self::assertSame( array( 65536, 262144, 262144, 262144, 65536, 65536 ), array_column( array_column( $requests, 'arguments' ), 'limit_response_size' ) );
		foreach ( $requests as $request ) {
			self::assertStringNotContainsString( '/pings', $request['url'], 'upsert() must never call /pings.' );
		}
		$this->assert_no_secrets( $result );
	}

	public function test_upsert_repairs_single_matching_hook_without_requesting_ping(): void {
		$existing = array(
			'id'     => 55,
			'active' => false,
			'events' => array( 'issues' ),
			'config' => array(
				'url'          => self::URL,
				'content_type' => 'form',
			),
		);
		$repaired = $this->hook( 55, self::URL );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $existing ) ),
				$this->response( 200, $repaired ),
				$this->response( 200, $repaired ),
			)
		);

		$result   = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertTrue( $result->succeeded() );
		self::assertSame( 'repaired_pending_delivery', $result->code() );
		self::assertSame( '55', $result->hook_id() );
		self::assertSame( 'configured_pending_delivery', $result->to_array()['delivery'] );
		self::assertSame( array( 'GET', 'GET', 'PATCH', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
		self::assertSame(
			array(
				'name'   => 'web',
				'active' => true,
				'events' => array( 'push' ),
				'config' => array(
					'url'          => self::URL,
					'content_type' => 'json',
					'insecure_ssl' => '0',
					'secret'       => self::SECRET,
				),
			),
			json_decode( $requests[2]['arguments']['body'], true, 32, JSON_THROW_ON_ERROR )
		);
		foreach ( $requests as $request ) {
			self::assertStringNotContainsString( '/pings', $request['url'], 'upsert() must never call /pings.' );
		}
		$this->assert_no_secrets( $result );
	}

	public function test_failed_create_readback_compensates_only_after_confirmed_absence(): void {
		$created = $this->hook( 55, self::URL );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
				$this->response( 201, $created ),
				$this->response( 503, array( 'message' => 'readback unavailable' ) ),
				$this->response( 204, array() ),
				$this->response( 404, array() ),
			)
		);

		$result   = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'setup_compensated', $result->code() );
		self::assertSame( '55', $result->hook_id() );
		self::assertSame( 'absent', $result->to_array()['delivery'] );
		self::assertSame( array( 'GET', 'GET', 'POST', 'GET', 'DELETE', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
	}

	public function test_incomplete_create_compensation_remains_partial(): void {
		$created = $this->hook( 55, self::URL );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
				$this->response( 201, $created ),
				$this->response( 503, array( 'message' => 'readback unavailable' ) ),
				$this->response( 500, array( 'message' => 'delete failed' ) ),
				$this->response( 200, $created ),
			)
		);

		$result = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );

		self::assertSame( 'partial', $result->state() );
		self::assertSame( 'setup_compensation_incomplete', $result->code() );
		self::assertSame( '55', $result->hook_id() );
		self::assertFalse( $result->confirms_absence() );
	}

	public function test_repair_readback_failure_remains_ambiguous(): void {
		$hook = $this->hook( 55, self::URL );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $hook ) ),
				$this->response( 200, $hook ),
				$this->response( 503, array( 'message' => 'readback unavailable' ) ),
			)
		);

		$result   = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();

		self::assertSame( 'ambiguous', $result->state() );
		self::assertSame( 'reconfigure_readback_unavailable', $result->code() );
		self::assertSame( '55', $result->hook_id() );
		self::assertSame( array( 'GET', 'GET', 'PATCH', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
	}

	public function test_upsert_readback_mismatch_and_invalid_shape(): void {
		$drifted = array(
			'id'     => 55,
			'active' => false,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => self::URL,
				'content_type' => 'json',
			),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
				$this->response( 201, $drifted ),
				$this->response( 200, $drifted ),
			)
		);
		$mismatch = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		self::assertSame( 'partial', $mismatch->state() );
		self::assertSame( 'configuration_readback_mismatch', $mismatch->code() );

		$incomplete = array(
			'id'     => 55,
			'config' => array( 'url' => self::URL ),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
				$this->response( 200, $incomplete ),
				$this->response( 200, $incomplete ),
			)
		);
		$unknown = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET );
		self::assertSame( 'ambiguous', $unknown->state() );
		self::assertSame( 'configuration_readback_invalid', $unknown->code() );
	}

	public function test_check_reports_absent_confirmed_drift_and_failed_unknown(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
			)
		);
		$absent = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertTrue( $absent->confirms_absence() );
		self::assertSame( 'hook_absent', $absent->code() );
		self::assertNull( $absent->hook_id() );

		$drifted = array(
			'id'     => 55,
			'active' => true,
			'events' => array( 'push', 'pull_request' ),
			'config' => array(
				'url'          => self::URL,
				'content_type' => 'json',
			),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $drifted ) ),
			)
		);
		$drift = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertTrue( $drift->succeeded() );
		self::assertSame( 'configuration_drift', $drift->code() );
		self::assertSame( '55', $drift->hook_id() );
		self::assertSame( 'mismatched', $drift->to_array()['configuration']['events'] );

		$incomplete = array(
			'id'     => 55,
			'config' => array( 'url' => self::URL ),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $incomplete ) ),
			)
		);
		$invalid = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $invalid->state(), 'Read-only check with unknown fields must fail, never return ambiguous.' );
		self::assertSame( 'hook_readback_invalid', $invalid->code() );
	}

	public function test_ping_checks_presence_and_configuration_before_posting(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
			)
		);
		$absent = ( new RepositoryWebhookClient() )->ping( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $absent->state() );
		self::assertSame( 'hook_absent', $absent->code() );
		self::assertSame( 'absent', $absent->to_array()['delivery'] );
		self::assertFalse( $absent->confirms_absence() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		$drifted = array(
			'id'     => 55,
			'active' => false,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => self::URL,
				'content_type' => 'json',
			),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $drifted ) ),
			)
		);
		$mismatched = ( new RepositoryWebhookClient() )->ping( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $mismatched->state() );
		self::assertSame( 'hook_ownership_mismatch', $mismatched->code() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), 'Drifted hook must not receive POST /pings.' );

		$incomplete = array(
			'id'     => 55,
			'config' => array( 'url' => self::URL ),
		);
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $incomplete ) ),
			)
		);
		$unknown = ( new RepositoryWebhookClient() )->ping( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $unknown->state() );
		self::assertSame( 'hook_readback_invalid', $unknown->code() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
				$this->response( 204, array() ),
			)
		);
		$ok       = ( new RepositoryWebhookClient() )->ping( self::ID, self::REPO, self::URL, self::TOKEN );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertTrue( $ok->succeeded() );
		self::assertSame( 'ping_requested', $ok->code() );
		self::assertSame( 'unknown', $ok->to_array()['delivery'] );
		self::assertSame( array( 'GET', 'GET', 'POST' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
		self::assertStringEndsWith( '/hooks/55/pings', $requests[2]['url'] );
		$this->assert_no_secrets( $ok );
	}

	public function test_delete_confirms_already_absent_and_proves_post_delete_absence_via_hook_list(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
			)
		);
		$already_absent = ( new RepositoryWebhookClient() )->delete( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertTrue( $already_absent->confirms_absence() );
		self::assertSame( 'absence_confirmed', $already_absent->code() );
		self::assertNull( $already_absent->hook_id() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
				$this->response( 204, array() ),
				$this->response( 200, array( $this->hook( 56, 'https://other.example/hook' ) ) ),
			)
		);
		$deleted  = ( new RepositoryWebhookClient() )->delete( self::ID, self::REPO, self::URL, self::TOKEN );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertTrue( $deleted->confirms_absence() );
		self::assertSame( 'absence_confirmed', $deleted->code() );
		self::assertSame( '55', $deleted->hook_id() );
		self::assertSame( array( 'GET', 'GET', 'DELETE', 'GET' ), array_column( array_column( $requests, 'arguments' ), 'method' ) );
		self::assertStringContainsString( '/hooks?per_page=100&page=1', $requests[3]['url'] );

		foreach ( array(
			'post-delete list 503'       => $this->response( 503, array() ),
			'post-delete list transport' => new RepositoryResolverWpError( 'http_request_failed' ),
			'post-delete list invalid'   => $this->raw_response( 200, '{}' ),
		) as $label => $after ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->repo_ok(),
					$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
					$this->response( 204, array() ),
					$after,
				)
			);
			$uncertain = ( new RepositoryWebhookClient() )->delete( self::ID, self::REPO, self::URL, self::TOKEN );
			self::assertSame( 'ambiguous', $uncertain->state(), $label );
			self::assertSame( 'remove_readback_unavailable', $uncertain->code(), $label );
			self::assertSame( '55', $uncertain->hook_id(), $label );
			self::assertFalse( $uncertain->confirms_absence(), $label );
		}

		// When post-delete readback succeeds and still observes the hook, report partial hook_still_present.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
				$this->response( 204, array() ),
				$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
			)
		);
		$still_present = ( new RepositoryWebhookClient() )->delete( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'partial', $still_present->state() );
		self::assertSame( 'hook_still_present', $still_present->code() );
		self::assertSame( '55', $still_present->hook_id() );
		self::assertSame( 'matched', $still_present->to_array()['configuration']['endpoint'] );
		self::assertFalse( $still_present->confirms_absence() );
	}

	/** @return iterable<string, array{string, list<mixed>, bool}> */
	public static function fine_grained_403_sites(): iterable {
		yield 'upsert list' => array( 'upsert', array(), false );
		yield 'upsert create' => array( 'upsert', array( array() ), false );
		yield 'upsert repair' => array( 'upsert', array( array( self::static_hook() ) ), false );
		yield 'check list' => array( 'check', array(), false );
		yield 'ping list' => array( 'ping', array(), false );
		yield 'ping post' => array( 'ping', array( array( self::static_hook() ) ), false );
		yield 'delete list' => array( 'delete', array(), true );
		yield 'delete hook' => array( 'delete', array( array( self::static_hook() ) ), true );
	}

	/**
	 * @param 'upsert'|'check'|'ping'|'delete' $action
	 * @param list<mixed>                      $hook_list_bodies
	 */
	#[DataProvider( 'fine_grained_403_sites' )]
	public function test_fine_grained_403_reports_fine_grained_permission_denied_distinct_from_classic( string $action, array $hook_list_bodies, bool $expects_by_hand ): void {
		foreach ( array(
			'fine-grained' => array( array(), 'fine_grained_permission_denied', 'This fine-grained token needs the Webhooks permission (read and write) on this repository.' ),
			'classic'      => array( array( 'x-oauth-scopes' => 'admin:repo_hook' ), 'permission_denied', 'The selected credential cannot manage webhooks on this repository.' ),
		) as $kind => [ $repo_headers, $expected_code, $expected_text ] ) {
			$queue = array( $this->response( 200, array( 'id' => 101 ), $repo_headers ) );
			foreach ( $hook_list_bodies as $list_body ) {
				$queue[] = $this->response( 200, $list_body );
			}
			$queue[] = $this->response( 403, array( 'message' => 'upstream-response-canary' ) );
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $queue );

			$result      = $this->invoke( $action );
			$remediation = $result->to_array()['remediation'];

			self::assertSame( 'failed', $result->state(), $kind . ':' . $action );
			self::assertSame( $expected_code, $result->code(), $kind . ':' . $action );
			self::assertSame(
				$expected_text . ( $expects_by_hand ? ' Or remove the webhook by hand on GitHub.' : '' ),
				$remediation,
				$kind . ':' . $action
			);
			self::assertLessThanOrEqual( 255, strlen( $remediation ), $kind . ':' . $action );
			$this->assert_no_secrets( $result );
		}
	}

	/** @return iterable<string, array{int|null, array<string,string>, string, string, string}> */
	public static function hook_failure_responses(): iterable {
		yield 'credential rejected' => array( 401, array(), 'failed', 'credential_rejected', 'GitHub rejected the selected credential. Choose a valid credential and try again.' );
		yield 'permission denied' => array( 403, array(), 'failed', 'permission_denied', 'The selected credential cannot manage webhooks on this repository.' );
		yield 'primary rate limit' => array( 403, array( 'x-ratelimit-remaining' => '0' ), 'ambiguous', 'rate_limited', 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.' );
		yield 'retry-after seconds' => array( 403, array( 'retry-after' => '60' ), 'ambiguous', 'rate_limited_secondary', 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed. Try again in about 1 minute.' );
		yield 'retry-after date' => array( 403, array( 'retry-after' => 'Wed, 21 Oct 2015 07:28:00 GMT' ), 'ambiguous', 'rate_limited_secondary', 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.' );
		yield 'too many requests' => array( 429, array(), 'ambiguous', 'rate_limited', 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.' );
		yield 'not found or no access' => array( 404, array(), 'failed', 'repository_not_found_or_no_access', 'GitHub could not find the repository, or the credential cannot manage its webhooks.' );
		yield 'bad request' => array( 400, array(), 'failed', 'http_4xx_other', 'GitHub rejected the fixed webhook inputs.' );
		yield 'validation failed' => array( 422, array(), 'failed', 'http_4xx_other', 'GitHub rejected the fixed webhook inputs.' );
		yield 'redirect blocked' => array( 302, array( 'location' => 'https://other.example/hooks' ), 'failed', 'redirect_blocked', 'GitHub redirected the request somewhere that is not allowed. Nothing was changed on GitHub.' );
		yield 'transport failure' => array( null, array(), 'ambiguous', 'transport_other', 'GitHub could not be reached; the outcome is unknown.' );
		yield 'server error keeps fallback' => array( 503, array(), 'ambiguous', '', 'Inspect the provider state before retrying; automatic retry is disabled.' );
	}

	/** @return array<string, array{'upsert'|'check'|'ping'|'delete', list<mixed>, string, bool, bool}> */
	private function hook_failure_sites(): array {
		$hook = $this->hook( 55, self::URL );
		return array(
			'upsert list'   => array( 'upsert', array( $this->repo_ok() ), 'hook_inventory_unavailable', false, true ),
			'upsert create' => array( 'upsert', array( $this->repo_ok(), $this->response( 200, array() ) ), 'setup_failed_ambiguous', false, false ),
			'upsert repair' => array( 'upsert', array( $this->repo_ok(), $this->response( 200, array( $hook ) ) ), 'reconfigure_failed_ambiguous', true, false ),
			'check list'    => array( 'check', array( $this->repo_ok() ), 'hook_inventory_unavailable', false, true ),
			'ping list'     => array( 'ping', array( $this->repo_ok() ), 'hook_inventory_unavailable', false, true ),
			'ping post'     => array( 'ping', array( $this->repo_ok(), $this->response( 200, array( $hook ) ) ), 'ping_request_failed_ambiguous', true, false ),
			'delete list'   => array( 'delete', array( $this->repo_ok() ), 'hook_inventory_unavailable', false, true ),
			'delete hook'   => array( 'delete', array( $this->repo_ok(), $this->response( 200, array( $hook ) ) ), 'remove_failed_ambiguous', true, false ),
		);
	}

	/** @param array<string,string> $headers */
	#[DataProvider( 'hook_failure_responses' )]
	public function test_every_failed_hook_request_reports_what_the_response_proves( ?int $status, array $headers, string $state, string $code, string $remediation ): void {
		foreach ( $this->hook_failure_sites() as $site => [ $action, $prefix, $fallback, $has_hook, $before_mutation ] ) {
			$reply = null === $status ? new RepositoryResolverWpError( 'http_request_failed' ) : $this->response( $status, array( 'message' => 'upstream-response-canary' ), $headers );
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( ...$prefix, $reply ) );

			$result   = $this->invoke( $action );
			$evidence = $result->to_array();

			$expected_state = $before_mutation && 'ambiguous' === $state ? 'failed' : $state;
			$expected_text  = $remediation;
			if ( $before_mutation ) {
				$expected_text = match ( $code ) {
					'rate_limited'           => 'GitHub rate limited the request. Nothing was changed on GitHub.',
					'rate_limited_secondary' => '60' === ( $headers['retry-after'] ?? null )
						? 'GitHub rate limited the request. Nothing was changed on GitHub. Try again in about 1 minute.'
						: 'GitHub rate limited the request. Nothing was changed on GitHub.',
					'transport_other'        => 'GitHub could not be reached. Nothing was changed on GitHub.',
					default                  => $remediation,
				};
			}
			self::assertSame( $expected_state, $result->state(), $site );
			self::assertSame( '' === $code ? $fallback : $code, $result->code(), $site );
			$by_hand = str_starts_with( $site, 'delete' ) && in_array( $code, array( 'credential_rejected', 'permission_denied', 'repository_not_found_or_no_access' ), true );
			self::assertSame( $expected_text . ( $by_hand ? ' Or remove the webhook by hand on GitHub.' : '' ), $evidence['remediation'], $site );
			self::assertLessThanOrEqual( 255, strlen( $evidence['remediation'] ), $site );
			self::assertSame( $has_hook ? '55' : null, $result->hook_id(), $site );
			self::assertCount( count( $prefix ) + 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $site );
			$this->assert_no_secrets( $result );
		}
	}

	/** @return iterable<string, array{int, array<string,string>, bool, string, string}> */
	public static function browser_rate_limit_parity_cases(): iterable {
		yield '403 padded zero remaining' => array( 403, array( 'x-ratelimit-remaining' => ' 0 ' ), true, 'failed', 'rate_limited' );
		yield '403 retry-after zero' => array( 403, array( 'retry-after' => '0' ), true, 'failed', 'rate_limited_secondary' );
		yield '403 invalid http date stays permission denied' => array( 403, array( 'retry-after' => 'Wed, 32 Oct 2026 07:28:00 GMT' ), false, 'failed', 'permission_denied' );
		yield '400 with rate-limit headers stays input rejection' => array(
			400,
			array(
				'x-ratelimit-remaining' => '0',
				'retry-after'           => '60',
			),
			false,
			'failed',
			'http_4xx_other',
		);
		yield '401 with rate-limit headers stays credential rejection' => array(
			401,
			array(
				'x-ratelimit-remaining' => '0',
				'retry-after'           => '60',
			),
			false,
			'failed',
			'credential_rejected',
		);
		yield '422 with rate-limit headers stays input rejection' => array(
			422,
			array(
				'x-ratelimit-remaining' => '0',
				'retry-after'           => '60',
			),
			false,
			'failed',
			'http_4xx_other',
		);
	}

	public function test_zero_scope_classic_pat_is_never_misclassified_as_fine_grained(): void {
		$classic_token = 'ghp_' . str_repeat( 'c', 40 );
		$cases         = array(
			'ghp prefix with empty header'       => array( $classic_token, null, array( 'x-oauth-scopes' => '' ) ),
			'ghp prefix with absent header'      => array( $classic_token, null, array() ),
			'explicit classic with empty header' => array( self::TOKEN, 'classic', array( 'x-oauth-scopes' => '' ) ),
			'explicit classic absent header'     => array( self::TOKEN, 'classic', array() ),
			'present empty x-oauth-scopes'       => array( self::TOKEN, null, array( 'x-oauth-scopes' => '' ) ),
		);
		foreach ( $cases as $label => list( $token, $kind, $headers ) ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->response( 200, array( 'id' => 101 ), $headers ),
					$this->response( 403, array( 'message' => 'Must have admin rights to Repository.' ) ),
				)
			);

			$result = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, $token, $kind );

			self::assertSame( 'failed', $result->state(), $label );
			self::assertSame( 'classic_scope_insufficient', $result->code(), $label );
			self::assertCount( 1, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests(), $label );
		}

		// Fine-grained token with github_pat_ prefix still reports fine_grained_permission_denied even if kind was mislabeled.
		$fine_token = 'github_pat_' . str_repeat( 'f', 40 );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response( 200, array( 'id' => 101 ), array() ),
				$this->response( 403, array( 'message' => 'Resource not accessible by personal access token' ) ),
			)
		);
		$fine_result = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, $fine_token, 'classic' );
		self::assertSame( 'failed', $fine_result->state() );
		self::assertSame( 'fine_grained_permission_denied', $fine_result->code() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_json_encoding_failure_returns_failed_before_any_mutating_http_request(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->repo_ok(),
				$this->response( 200, array() ),
			)
		);

		$result = ( new RepositoryWebhookClient() )->upsert( self::ID, self::REPO, self::URL, self::TOKEN, "\xB1\x31" );

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'request_encoding_failed', $result->code() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_rate_limit_headers_add_bounded_wait_guidance_from_http_date_and_reset_timestamp(): void {
		$future_http_date = gmdate( \RAN\BoosterGitHubProvider\V1\GitHubHttpClient::HTTP_DATE_FORMAT, time() + 180 );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response( 403, array(), array( 'Retry-After' => $future_http_date ) ),
			)
		);
		$secondary = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $secondary->state() );
		self::assertSame( 'rate_limited_secondary', $secondary->code() );
		self::assertMatchesRegularExpression( '/Try again in about [23] minutes\.$/', $secondary->to_array()['remediation'] );

		$future_reset = (string) ( time() + 180 );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					403,
					array(),
					array(
						'X-RateLimit-Remaining' => '0',
						'X-RateLimit-Reset'     => $future_reset,
					)
				),
			)
		);
		$primary = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );
		self::assertSame( 'failed', $primary->state() );
		self::assertSame( 'rate_limited', $primary->code() );
		self::assertMatchesRegularExpression( '/Try again in about [23] minutes\.$/', $primary->to_array()['remediation'] );
	}

	/** @param array<string,string> $headers */
	#[DataProvider( 'browser_rate_limit_parity_cases' )]
	public function test_webhook_rate_limit_classification_reuses_browser_predicate( int $status, array $headers, bool $rate_limited, string $state, string $code ): void {
		$response = $this->response( $status, array(), $headers );
		self::assertSame( $rate_limited, RepositoryBrowser::is_rate_limited_response( $response, $status ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->repo_ok(), $response ) );
		$result = ( new RepositoryWebhookClient() )->check( self::ID, self::REPO, self::URL, self::TOKEN );

		self::assertSame( $state, $result->state() );
		self::assertSame( $code, $result->code() );
	}

	public function test_delete_readback_failure_preserves_timeout_and_rate_limit_cause_and_retry_guidance(): void {
		$cases = array(
			'timeout'              => array(
				new RepositoryResolverWpError( 'http_request_timed_out', 'cURL error 28: Operation timed out' ),
				array( 'Webhook removal could not be confirmed:', 'took too long to respond' ),
			),
			'secondary rate limit' => array(
				$this->response( 403, array( 'message' => 'upstream-response-canary' ), array( 'Retry-After' => '120' ) ),
				array( 'Webhook removal could not be confirmed:', 'rate limited', 'Try again in about 2 minutes.' ),
			),
			'primary rate limit'   => array(
				$this->response( 429, array( 'message' => 'upstream-response-canary' ), array( 'Retry-After' => '45' ) ),
				array( 'Webhook removal could not be confirmed:', 'rate limited', 'Try again in less than a minute.' ),
			),
			'server 503 fallback'  => array(
				$this->response( 503, array( 'message' => 'upstream-response-canary' ) ),
				array( 'Inspect the provider state before retrying; automatic retry is disabled.' ),
			),
		);

		foreach ( $cases as $label => list( $readback_response, $expected_fragments ) ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					$this->repo_ok(),
					$this->response( 200, array( $this->hook( 55, self::URL ) ) ),
					$this->response( 204, array() ),
					$readback_response,
				)
			);

			$result      = ( new RepositoryWebhookClient() )->delete( self::ID, self::REPO, self::URL, self::TOKEN );
			$remediation = $result->to_array()['remediation'];

			self::assertSame( 'ambiguous', $result->state(), $label );
			self::assertSame( 'remove_readback_unavailable', $result->code(), $label );
			self::assertSame( '55', $result->hook_id(), $label );
			self::assertFalse( $result->confirms_absence(), $label );
			self::assertLessThanOrEqual( 255, strlen( $remediation ), $label );
			foreach ( $expected_fragments as $fragment ) {
				self::assertStringContainsString( $fragment, $remediation, $label );
			}
			$this->assert_no_secrets( $result );
		}
	}

	/** @param 'upsert'|'check'|'ping'|'delete' $action */
	private function invoke( string $action ): RepositoryWebhookOperationResult {
		$client = new RepositoryWebhookClient();

		return match ( $action ) {
			'upsert' => $client->upsert( self::ID, self::REPO, self::URL, self::TOKEN, self::SECRET ),
			'check'  => $client->check( self::ID, self::REPO, self::URL, self::TOKEN ),
			'ping'   => $client->ping( self::ID, self::REPO, self::URL, self::TOKEN ),
			'delete' => $client->delete( self::ID, self::REPO, self::URL, self::TOKEN ),
		};
	}

	private function assert_no_secrets( RepositoryWebhookOperationResult $result ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test-only secret-containment assertion.
		$encoded = json_encode( $result->to_array(), JSON_THROW_ON_ERROR );
		self::assertStringNotContainsString( self::TOKEN, $encoded );
		self::assertStringNotContainsString( self::SECRET, $encoded );
		self::assertStringNotContainsString( 'upstream-response-canary', $encoded );
	}

	/** @return array<string, mixed> */
	private function repo_ok(): array {
		return $this->response( 200, array( 'id' => 101 ), array( 'x-oauth-scopes' => 'admin:repo_hook' ) );
	}

	/** @return array<string, mixed> */
	private static function static_hook(): array {
		return array(
			'id'     => 55,
			'active' => true,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => self::URL,
				'content_type' => 'json',
			),
		);
	}

	/** @return array<string, mixed> */
	private function hook( int $id, string $url ): array {
		return array(
			'id'     => $id,
			'active' => true,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => $url,
				'content_type' => 'json',
			),
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private function response( int $status, mixed $body, array $headers = array() ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test transport fixture.
		return $this->raw_response( $status, json_encode( $body, JSON_THROW_ON_ERROR ), $headers );
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private function raw_response( int $status, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}
}

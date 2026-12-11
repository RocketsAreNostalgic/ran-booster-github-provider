<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use JsonException;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RuntimeException;

/** Fixed-origin GitHub client for repository-webhook-management/4. */
final class RepositoryWebhookClient {

	public function __construct( private ?\Closure $assert_operation = null ) {}

	private const ORIGIN          = 'https://api.github.com';
	private const CALL_TIMEOUT    = 8.0;
	private const TOTAL_TIMEOUT   = 25.0;
	private const LIST_PAGE_BYTES = 262144;
	private const READ_BYTES      = 65536;
	private const REMOVE_BY_HAND  = ' Or remove the webhook by hand on GitHub.';

	public function upsert(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		#[\SensitiveParameter] string $secret,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		$deadline = microtime( true ) + self::TOTAL_TIMEOUT;
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $token, $deadline, '', $credential_kind );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}

		$fine_grained = $prepared['fine_grained'];
		$match        = $prepared['match'];
		if ( null === $match ) {
			$created = $this->request( 'POST', $this->hooks_path( $repository ), $token, $this->payload( $callback_url, $secret ), self::READ_BYTES, $deadline );
			if ( 201 !== $created['status'] ) {
				return $this->failure_result( $created, 'setup_failed_ambiguous', null, '', false, $fine_grained );
			}
			$created_hook = $this->decode_hook( $created['body'] );
			$hook_id      = $this->hook_id( $created_hook );
			if ( null === $hook_id ) {
				return $this->uncertain( 'setup_response_invalid' );
			}
			$readback = $this->request( 'GET', $this->hook_path( $repository, $hook_id ), $token, null, self::READ_BYTES, $deadline );
			$hook     = 200 === $readback['status'] ? $this->decode_hook( $readback['body'] ) : null;
			if ( null !== $hook && hash_equals( $hook_id, (string) $this->hook_id( $hook ) ) ) {
				return $this->configured_result( $hook, $this->configuration( $hook, $callback_url ), 'configured_pending_delivery' );
			}
			$deleted = $this->request( 'DELETE', $this->hook_path( $repository, $hook_id ), $token, null, 0, $deadline );
			$absent  = $this->request( 'GET', $this->hook_path( $repository, $hook_id ), $token, null, self::READ_BYTES, $deadline );
			if ( 204 === $deleted['status'] && 404 === $absent['status'] ) {
				return $this->result( 'failed', 'setup_compensated', $hook_id, $this->unknown_configuration(), 'absent', 'The unusable remote hook was removed; setup may be tried again.' );
			}

			return $this->result( 'partial', 'setup_compensation_incomplete', $hook_id, $this->unknown_configuration(), 'unknown', 'Inspect the identified remote hook before retrying.' );
		}

		$hook_id = $this->hook_id( $match[0] );
		if ( null === $hook_id ) {
			return $this->refused_before_change( 'hook_inventory_invalid' );
		}
		$updated = $this->request( 'PATCH', $this->hook_path( $repository, $hook_id ), $token, $this->payload( $callback_url, $secret ), self::READ_BYTES, $deadline );
		if ( 200 !== $updated['status'] ) {
			return $this->failure_result( $updated, 'reconfigure_failed_ambiguous', $hook_id, '', false, $fine_grained );
		}
		$readback = $this->request( 'GET', $this->hook_path( $repository, $hook_id ), $token, null, self::READ_BYTES, $deadline );
		$hook     = 200 === $readback['status'] ? $this->decode_hook( $readback['body'] ) : null;
		if ( null === $hook || ! hash_equals( $hook_id, (string) $this->hook_id( $hook ) ) ) {
			return $this->uncertain( 'reconfigure_readback_unavailable', $hook_id );
		}

		return $this->configured_result( $hook, $this->configuration( $hook, $callback_url ), 'repaired_pending_delivery' );
	}

	public function check(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		$deadline = microtime( true ) + self::TOTAL_TIMEOUT;
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $token, $deadline, '', $credential_kind );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}

		$match = $prepared['match'];
		if ( null === $match ) {
			return $this->result( 'succeeded', 'hook_absent', null, $this->unknown_configuration(), 'absent', 'No webhook for this site is configured on GitHub.' );
		}

		$hook_id       = $this->hook_id( $match[0] );
		$configuration = $match[1];
		if ( null === $hook_id || in_array( 'unknown', $configuration, true ) ) {
			return $this->result( 'failed', 'hook_readback_invalid', $hook_id, $configuration, 'unknown', 'Inspect the remote hook before relying on it.' );
		}

		return $this->result(
			'succeeded',
			in_array( 'mismatched', $configuration, true ) ? 'configuration_drift' : 'configuration_confirmed',
			$hook_id,
			$configuration,
			'unknown',
			in_array( 'mismatched', $configuration, true ) ? 'Repair the webhook before relying on it.' : 'A correctly signed inbound delivery is still required for verification.'
		);
	}

	public function ping(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		$deadline = microtime( true ) + self::TOTAL_TIMEOUT;
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $token, $deadline, '', $credential_kind );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}

		$match = $prepared['match'];
		if ( null === $match ) {
			return $this->result( 'failed', 'hook_absent', null, $this->unknown_configuration(), 'absent', 'No webhook for this site is configured on GitHub.' );
		}

		$hook_id       = $this->hook_id( $match[0] );
		$configuration = $match[1];
		if ( null === $hook_id || in_array( 'unknown', $configuration, true ) ) {
			return $this->result( 'failed', 'hook_readback_invalid', $hook_id, $configuration, 'unknown', 'Inspect the remote hook before sending a ping.' );
		}
		if ( in_array( 'mismatched', $configuration, true ) ) {
			return $this->result( 'failed', 'hook_ownership_mismatch', $hook_id, $configuration, 'unknown', 'The remote hook does not match this site. Repair it before sending a ping.' );
		}

		$ping = $this->request( 'POST', $this->hook_path( $repository, $hook_id ) . '/pings', $token, array(), 0, $deadline );
		if ( 200 > $ping['status'] || 300 <= $ping['status'] ) {
			return $this->failure_result( $ping, 'ping_request_failed_ambiguous', $hook_id, '', false, $prepared['fine_grained'] );
		}

		return $this->result( 'succeeded', 'ping_requested', $hook_id, $configuration, 'unknown', 'GitHub accepted the ping request. Only an authenticated inbound delivery can verify the signing secret.' );
	}

	public function delete(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		$deadline = microtime( true ) + self::TOTAL_TIMEOUT;
		$prepared = $this->prepare( $repository_id, $repository, $callback_url, $token, $deadline, self::REMOVE_BY_HAND, $credential_kind );
		if ( $prepared instanceof RepositoryWebhookOperationResult ) {
			return $prepared;
		}

		$fine_grained = $prepared['fine_grained'];
		$match        = $prepared['match'];
		if ( null === $match ) {
			return $this->result( 'succeeded', 'absence_confirmed', null, $this->unknown_configuration(), 'absent', 'The remote hook is absent.' );
		}

		$hook_id = $this->hook_id( $match[0] );
		if ( null === $hook_id ) {
			return $this->refused_before_change( 'hook_inventory_invalid' );
		}

		$deleted = $this->request( 'DELETE', $this->hook_path( $repository, $hook_id ), $token, null, 0, $deadline );
		if ( 204 !== $deleted['status'] ) {
			return $this->failure_result( $deleted, 'remove_failed_ambiguous', $hook_id, self::REMOVE_BY_HAND, false, $fine_grained );
		}

		$remaining = $this->list_matching_hooks( $repository, $callback_url, $token, $deadline, $fine_grained, '', false );
		if ( $remaining instanceof RepositoryWebhookOperationResult ) {
			return $this->remove_readback_unavailable_result( $remaining, $hook_id );
		}
		if ( array() !== $remaining ) {
			return $this->result(
				'partial',
				'hook_still_present',
				$hook_id,
				$remaining[0][1],
				'unknown',
				'The remote webhook is still present on GitHub after removal. Inspect the hook on GitHub or remove it by hand.'
			);
		}

		return $this->result( 'succeeded', 'absence_confirmed', $hook_id, $this->unknown_configuration(), 'absent', 'The remote hook is absent.' );
	}

	/**
	 * Shared read-only preamble for all v4 actions:
	 * 1. Confirm repository identity and classic token scope via GET /repos/{owner}/{repo}.
	 * 2. Read the complete hook list (up to 3 pages) and match byte-for-byte on callback URL.
	 * 3. Fail closed when more than one hook matches.
	 *
	 * @return RepositoryWebhookOperationResult|array{fine_grained:bool,match:array{0:array<string,mixed>,1:array{endpoint:string,events:string,content_type:string,active:string}}|null}
	 */
	private function prepare(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		float $deadline,
		string $access_suffix = '',
		?string $credential_kind = null
	): RepositoryWebhookOperationResult|array {
		if ( '' === trim( $repository_id ) || strlen( $repository_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository_id ) ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}

		$response = $this->request( 'GET', $this->repository_path( $repository ), $token, null, self::READ_BYTES, $deadline );
		if ( 200 !== $response['status'] ) {
			return $this->preflight_failure_result( $response, $access_suffix );
		}

		$data = json_decode( $response['body'], true, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $data ) || ! isset( $data['id'] ) || ! is_scalar( $data['id'] ) ) {
			return $this->result( 'failed', 'response_invalid', null, $this->unknown_configuration(), 'unknown', 'GitHub returned an invalid repository response. Nothing was changed.' );
		}
		if ( ! hash_equals( $repository_id, trim( (string) $data['id'] ) ) ) {
			return $this->result( 'failed', 'repository_identity_mismatch', null, $this->unknown_configuration(), 'unknown', 'This credential is for a different repository. Nothing was changed.' );
		}

		$scopes       = GitHubHttpClient::response_header( $response['response'], 'x-oauth-scopes' );
		$fine_grained = $this->is_fine_grained_credential( $token, $credential_kind, $response['response'] );
		if ( ! $fine_grained ) {
			$grants = '' === trim( $scopes ) ? array() : array_map( 'trim', explode( ',', strtolower( $scopes ) ) );
			if ( ! in_array( 'repo', $grants, true ) && ! in_array( 'admin:repo_hook', $grants, true ) ) {
				return $this->result( 'failed', 'classic_scope_insufficient', null, $this->unknown_configuration(), 'unknown', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' );
			}
		}

		$matches = $this->list_matching_hooks( $repository, $callback_url, $token, $deadline, $fine_grained, $access_suffix, true );
		if ( $matches instanceof RepositoryWebhookOperationResult ) {
			return $matches;
		}
		if ( 1 < count( $matches ) ) {
			return $this->refused_before_change( 'matching_hooks_ambiguous' );
		}

		return array(
			'fine_grained' => $fine_grained,
			'match'        => $matches[0] ?? null,
		);
	}

	/**
	 * Determine whether the token is a fine-grained PAT rather than a classic/OAuth token.
	 *
	 * Prefers authoritative token prefixes and explicit Booster credential metadata so a
	 * zero-scope classic PAT (whose X-OAuth-Scopes header is empty) is never misclassified
	 * as fine-grained.
	 */
	private function is_fine_grained_credential( #[\SensitiveParameter] string $token, ?string $credential_kind, #[\SensitiveParameter] mixed $response ): bool {
		if ( str_starts_with( $token, 'github_pat_' ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\Agh[pousr]_/', $token ) ) {
			return false;
		}
		if ( 'fine-grained' === $credential_kind ) {
			return true;
		}
		if ( 'classic' === $credential_kind ) {
			return false;
		}

		return ! GitHubHttpClient::has_response_header( $response, 'x-oauth-scopes' );
	}

	/**
	 * @return RepositoryWebhookOperationResult|list<array{0:array<string,mixed>,1:array{endpoint:string,events:string,content_type:string,active:string}}>
	 */
	private function list_matching_hooks(
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		float $deadline,
		bool $fine_grained,
		string $access_suffix,
		bool $nothing_changed
	): RepositoryWebhookOperationResult|array {
		$matches = array();
		for ( $page = 1; $page <= 3; ++$page ) {
			$response = $this->request( 'GET', $this->hooks_path( $repository ) . '?per_page=100&page=' . $page, $token, null, self::LIST_PAGE_BYTES, $deadline );
			if ( 200 !== $response['status'] ) {
				return $this->failure_result( $response, 'hook_inventory_unavailable', null, $access_suffix, $nothing_changed, $fine_grained );
			}
			$hooks = $this->decode_list( $response['body'] );
			if ( null === $hooks ) {
				return $nothing_changed ? $this->refused_before_change( 'hook_inventory_invalid' ) : $this->uncertain( 'hook_inventory_invalid' );
			}
			foreach ( $hooks as $hook ) {
				$configuration = $this->configuration( $hook, $callback_url );
				if ( 'matched' === $configuration['endpoint'] ) {
					$matches[] = array( $hook, $configuration );
				}
			}
			if ( count( $hooks ) < 100 ) {
				break;
			}
			if ( 3 === $page ) {
				return $nothing_changed ? $this->refused_before_change( 'hook_inventory_incomplete' ) : $this->uncertain( 'hook_inventory_incomplete' );
			}
		}

		return $matches;
	}

	/**
	 * Pre-flight GET /repos/{owner}/{repo} failure mapping: preserves exact transport,
	 * redirect, 4xx, rate-limit, and SSO causes while reporting 5xx as `assessment_unavailable`.
	 *
	 * @param array{status:int,body:string,response:mixed,transport_error:?string} $response
	 */
	private function preflight_failure_result( array $response, string $access_suffix ): RepositoryWebhookOperationResult {
		if ( null !== $response['transport_error'] ) {
			return $this->transport_failure_result( $response['transport_error'], null, true );
		}

		$status         = $response['status'];
		$classification = GitHubHttpClient::classify_status( $status, $response['response'] );
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return $this->rate_limit_result( $classification, $response['response'], null, true );
		}
		if ( 'permission_denied' === $classification && GitHubHttpClient::is_sso_required_response( $response['response'], $status ) ) {
			return $this->result( 'failed', 'sso_authorization_required', null, $this->unknown_configuration(), 'unknown', 'This credential needs GitHub organisation SSO authorisation for this repository.' . $access_suffix );
		}

		return match ( $classification ) {
			'credential_rejected' => $this->result( 'failed', 'credential_rejected', null, $this->unknown_configuration(), 'unknown', 'GitHub rejected the selected credential. Choose a valid credential and try again.' . $access_suffix ),
			'permission_denied' => $this->result( 'failed', 'permission_denied', null, $this->unknown_configuration(), 'unknown', 'The selected credential cannot manage webhooks on this repository.' . $access_suffix ),
			'not_found' => $this->result( 'failed', 'repository_not_found_or_no_access', null, $this->unknown_configuration(), 'unknown', 'GitHub could not find the repository, or the credential cannot manage its webhooks.' . $access_suffix ),
			'redirect_blocked' => $this->result( 'failed', 'redirect_blocked', null, $this->unknown_configuration(), 'unknown', 'GitHub redirected the request somewhere that is not allowed. Nothing was changed on GitHub.' ),
			'bad_request', 'unprocessable', 'gone', 'http_4xx_other' => $this->result( 'failed', 'http_4xx_other', null, $this->unknown_configuration(), 'unknown', 'GitHub rejected the fixed webhook inputs.' ),
			default => $this->result( 'failed', 'assessment_unavailable', null, $this->unknown_configuration(), 'unknown', 'GitHub could not be reached. Nothing was changed on GitHub.' ),
		};
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array{status:int,body:string,response:mixed,transport_error:?string}
	 */
	private function request( string $method, string $path, #[\SensitiveParameter] string $token, #[\SensitiveParameter] ?array $body, int $limit, float $deadline ): array {
		$remaining = $deadline - microtime( true );
		if ( $remaining <= 0 ) {
			return array(
				'status'          => 0,
				'body'            => '',
				'response'        => array(),
				'transport_error' => 'http_timeout',
			);
		}
		$encoded_body = null;
		if ( null !== $body ) {
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fixed bounded provider payload; JSON exceptions fail closed.
				$encoded_body = json_encode( $body, JSON_THROW_ON_ERROR );
			} catch ( JsonException ) {
				return array(
					'status'          => 0,
					'body'            => '',
					'response'        => array(),
					'transport_error' => 'request_encoding_failed',
				);
			}
		}
		$headers   = GitHubHttpClient::build_headers(
			api_version: GitHubHttpClient::API_VERSION,
			token: $token,
			content_type: null !== $body ? 'application/json' : null
		);
		$arguments = GitHubHttpClient::build_request_args(
			min( self::CALL_TIMEOUT, $remaining ),
			$headers,
			$limit,
			$method,
			$encoded_body
		);
		$result    = GitHubHttpClient::send(
			$method,
			self::ORIGIN . $path,
			$arguments,
			static function ( string $request_method, string $request_url, #[\SensitiveParameter] array $request_args ): mixed {
				$request_args['method'] = $request_method;
				return wp_remote_request( $request_url, $request_args );
			},
			$this->assert_operation
		);
		if ( $result['wp_error'] ) {
			return array(
				'status'          => 0,
				'body'            => '',
				'response'        => $result['response'],
				'transport_error' => GitHubHttpClient::transport_reason( $result['response'] ),
			);
		}
		return array(
			'status'          => $result['status'],
			'body'            => $result['body'],
			'response'        => $result['response'],
			'transport_error' => null,
		);
	}

	private function hooks_path( string $repository ): string {
		return $this->repository_path( $repository ) . '/hooks';
	}

	private function hook_path( string $repository, string $hook_id ): string {
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,18}\z/D', $hook_id ) ) {
			throw new RuntimeException( 'The GitHub hook identity is invalid.', 400 );
		}
		return $this->hooks_path( $repository ) . '/' . rawurlencode( $hook_id );
	}

	private function repository_path( string $repository ): string {
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository ) ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
		$encoded = GitHubRepositoryIdentity::encode_repository( trim( $repository, ' ' ) );
		if ( null === $encoded ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
		return '/repos/' . $encoded;
	}

	/** @return array<string,mixed>|null */
	private function decode_hook( string $body ): ?array {
		$data = json_decode( $body, true, 32, JSON_BIGINT_AS_STRING );
		return is_array( $data ) && null !== $this->hook_id( $data ) ? $data : null;
	}

	/** @return list<array<string,mixed>>|null */
	private function decode_list( string $body ): ?array {
		// Preserve the JSON shape before converting hook fields to associative arrays.
		$raw = json_decode( $body, false, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$data = json_decode( $body, true, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			return null;
		}
		foreach ( $data as $index => $hook ) {
			if ( ! $raw[ $index ] instanceof \stdClass || ! is_array( $hook ) || null === $this->hook_id( $hook ) ) {
				return null;
			}
		}
		return $data;
	}

	/** @param array<string,mixed>|null $hook */
	private function hook_id( ?array $hook ): ?string {
		$id = $hook['id'] ?? null;
		$id = is_int( $id ) || is_string( $id ) ? trim( (string) $id ) : '';
		return 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $id ) ? $id : null;
	}

	/**
	 * @param array<string,mixed> $hook
	 * @return array{endpoint:string,events:string,content_type:string,active:string}
	 */
	private function configuration( array $hook, string $callback_url ): array {
		$config = is_array( $hook['config'] ?? null ) ? $hook['config'] : array();
		$events = is_array( $hook['events'] ?? null ) ? $hook['events'] : null;
		return array(
			'endpoint'     => is_string( $config['url'] ?? null ) ? ( hash_equals( $callback_url, $config['url'] ) ? 'matched' : 'mismatched' ) : 'unknown',
			'events'       => is_array( $events ) ? ( array( 'push' ) === $events ? 'matched' : 'mismatched' ) : 'unknown',
			'content_type' => is_string( $config['content_type'] ?? null ) ? ( 'json' === $config['content_type'] ? 'matched' : 'mismatched' ) : 'unknown',
			'active'       => is_bool( $hook['active'] ?? null ) ? ( $hook['active'] ? 'matched' : 'mismatched' ) : 'unknown',
		);
	}

	/** @return array<string,mixed> */
	private function payload( string $callback_url, #[\SensitiveParameter] string $secret ): array {
		return array(
			'name'   => 'web',
			'active' => true,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => $callback_url,
				'content_type' => 'json',
				'insecure_ssl' => '0',
				'secret'       => $secret,
			),
		);
	}

	/**
	 * @param array<string,mixed> $hook
	 * @param array{endpoint:string,events:string,content_type:string,active:string} $configuration
	 */
	private function configured_result( array $hook, array $configuration, string $success_code ): RepositoryWebhookOperationResult {
		$hook_id = $this->hook_id( $hook );
		if ( null === $hook_id || in_array( 'unknown', $configuration, true ) ) {
			return $this->uncertain( 'configuration_readback_invalid', $hook_id );
		}
		if ( in_array( 'mismatched', $configuration, true ) ) {
			return $this->result( 'partial', 'configuration_readback_mismatch', $hook_id, $configuration, 'unknown', 'Inspect the identified remote hook before retrying.' );
		}
		return $this->result( 'succeeded', $success_code, $hook_id, $configuration, 'configured_pending_delivery', 'Send a correctly signed push delivery before treating the hook as verified.' );
	}

	/**
	 * Reports a failed /hooks* request by what the response proves. Anything not listed keeps the
	 * caller's ambiguous fallback code, unless the request ran before any mutation, which cannot
	 * have changed anything. The access suffix is appended only to the results that mean the
	 * credential cannot act on the repository.
	 *
	 * @param array{status:int,body:string,response:mixed,transport_error:?string} $response
	 */
	private function failure_result(
		array $response,
		string $fallback_code,
		?string $hook_id = null,
		string $access_suffix = '',
		bool $nothing_changed = false,
		bool $fine_grained = false
	): RepositoryWebhookOperationResult {
		if ( null !== $response['transport_error'] ) {
			return $this->transport_failure_result( $response['transport_error'], $hook_id, $nothing_changed );
		}

		$status         = $response['status'];
		$classification = GitHubHttpClient::classify_status( $status, $response['response'] );
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return $this->rate_limit_result( $classification, $response['response'], $hook_id, $nothing_changed );
		}
		if ( 'permission_denied' === $classification ) {
			if ( GitHubHttpClient::is_sso_required_response( $response['response'], $status ) ) {
				return $this->result( 'failed', 'sso_authorization_required', $hook_id, $this->unknown_configuration(), 'unknown', 'This credential needs GitHub organisation SSO authorisation for this repository.' . $access_suffix );
			}
			return $fine_grained
				? $this->result( 'failed', 'fine_grained_permission_denied', $hook_id, $this->unknown_configuration(), 'unknown', 'This fine-grained token needs the Webhooks permission (read and write) on this repository.' . $access_suffix )
				: $this->result( 'failed', 'permission_denied', $hook_id, $this->unknown_configuration(), 'unknown', 'The selected credential cannot manage webhooks on this repository.' . $access_suffix );
		}

		return match ( $classification ) {
			'credential_rejected' => $this->result( 'failed', 'credential_rejected', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub rejected the selected credential. Choose a valid credential and try again.' . $access_suffix ),
			'not_found' => $this->result( 'failed', 'repository_not_found_or_no_access', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub could not find the repository, or the credential cannot manage its webhooks.' . $access_suffix ),
			'redirect_blocked' => $this->result( 'failed', 'redirect_blocked', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub redirected the request somewhere that is not allowed. Nothing was changed on GitHub.' ),
			'bad_request', 'unprocessable', 'gone', 'http_4xx_other' => $this->result( 'failed', 'http_4xx_other', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub rejected the fixed webhook inputs.' ),
			default => $nothing_changed ? $this->refused_before_change( $fallback_code ) : $this->uncertain( $fallback_code, $hook_id ),
		};
	}

	private function transport_failure_result( string $code, ?string $hook_id, bool $nothing_changed ): RepositoryWebhookOperationResult {
		if ( 'request_encoding_failed' === $code ) {
			return $this->result( 'failed', 'request_encoding_failed', $hook_id, $this->unknown_configuration(), 'unknown', 'The webhook request payload could not be encoded. Nothing was changed on GitHub.' );
		}

		$state       = $nothing_changed ? 'failed' : 'ambiguous';
		$remediation = match ( $code ) {
			'http_timeout' => $nothing_changed
				? 'GitHub took too long to respond. Nothing was changed on GitHub.'
				: 'GitHub took too long to respond; the outcome is unknown.',
			'dns_failed' => $nothing_changed
				? 'This site could not look up GitHub. Nothing was changed on GitHub.'
				: 'This site could not look up GitHub; the outcome is unknown.',
			'tls_failed' => $nothing_changed
				? 'This site could not make a secure connection to GitHub. Nothing was changed on GitHub.'
				: 'This site could not make a secure connection to GitHub; the outcome is unknown.',
			'blocked_by_site' => $nothing_changed
				? 'This site blocks outbound requests to GitHub. Nothing was changed on GitHub.'
				: 'This site blocks outbound requests to GitHub; the outcome is unknown.',
			default => $nothing_changed
				? 'GitHub could not be reached. Nothing was changed on GitHub.'
				: 'GitHub could not be reached; the outcome is unknown.',
		};

		return $this->result( $state, $code, $hook_id, $this->unknown_configuration(), 'unknown', $remediation );
	}

	private function rate_limit_result( string $code, #[\SensitiveParameter] mixed $response, ?string $hook_id, bool $nothing_changed ): RepositoryWebhookOperationResult {
		$state = $nothing_changed ? 'failed' : 'ambiguous';
		$base  = $nothing_changed
			? 'GitHub rate limited the request. Nothing was changed on GitHub.'
			: 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.';
		$wait  = $this->rate_limit_wait_suffix( $response );

		return $this->result( $state, $code, $hook_id, $this->unknown_configuration(), 'unknown', $base . $wait );
	}

	private function rate_limit_wait_suffix( #[\SensitiveParameter] mixed $response ): string {
		$seconds = GitHubHttpClient::rate_limit_retry_after( $response );
		if ( null === $seconds ) {
			$reset_at = GitHubHttpClient::rate_limit_reset_at( $response );
			$now      = time();
			if ( null !== $reset_at && $reset_at > $now && $reset_at <= $now + GitHubHttpClient::MAX_RETRY_AFTER ) {
				$seconds = $reset_at - $now;
			}
		}
		if ( null === $seconds || $seconds < 1 ) {
			return '';
		}
		if ( $seconds < 60 ) {
			return ' Try again in less than a minute.';
		}
		$minutes = (int) ceil( $seconds / 60 );

		return 1 === $minutes
			? ' Try again in about 1 minute.'
			: ' Try again in about ' . $minutes . ' minutes.';
	}

	/** Refusal stopped before any remote mutation, so nothing on GitHub changed. */
	private function refused_before_change( string $code ): RepositoryWebhookOperationResult {
		return $this->result( 'failed', $code, null, $this->unknown_configuration(), 'unknown', 'Inspect the provider state before retrying; automatic retry is disabled.' );
	}

	/**
	 * Keep post-delete readback failure ambiguous while preserving typed transport/rate-limit cause
	 * and bounded retry guidance within the API 15 `RepositoryWebhookOperationResult` value object.
	 */
	private function remove_readback_unavailable_result(
		RepositoryWebhookOperationResult $readback_failure,
		string $hook_id
	): RepositoryWebhookOperationResult {
		if ( in_array(
			$readback_failure->code(),
			array(
				'http_timeout',
				'dns_failed',
				'tls_failed',
				'blocked_by_site',
				'transport_other',
				'rate_limited',
				'rate_limited_secondary',
			),
			true
		) ) {
			$detail = $readback_failure->to_array()['remediation'];
			if ( '' !== $detail ) {
				return $this->result(
					'ambiguous',
					'remove_readback_unavailable',
					$hook_id,
					$this->unknown_configuration(),
					'unknown',
					'Webhook removal could not be confirmed: ' . $detail
				);
			}
		}

		return $this->uncertain( 'remove_readback_unavailable', $hook_id );
	}

	private function uncertain( string $code, ?string $hook_id = null ): RepositoryWebhookOperationResult {
		return $this->result( 'ambiguous', $code, $hook_id, $this->unknown_configuration(), 'unknown', 'Inspect the provider state before retrying; automatic retry is disabled.' );
	}

	/** @param array{endpoint:string,events:string,content_type:string,active:string} $configuration */
	private function result( string $state, string $code, ?string $hook_id, array $configuration, string $delivery, string $remediation ): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult( $state, $code, $this->now(), $hook_id, $configuration, $delivery, $remediation );
	}

	/** @return array{endpoint:string,events:string,content_type:string,active:string} */
	private function unknown_configuration(): array {
		return array(
			'endpoint'     => 'unknown',
			'events'       => 'unknown',
			'content_type' => 'unknown',
			'active'       => 'unknown',
		);
	}

	private function now(): string {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}
}

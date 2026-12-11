<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseMode;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RuntimeException;

/**
 * Lists the repositories available to the configured GitHub token.
 *
 * The token is used only in the server-side request and is never included in
 * the returned repository data or in exception messages.
 */
class RepositoryBrowser {

	const API_URL         = 'https://api.github.com/user/repos';
	const PUBLIC_API_BASE = 'https://api.github.com';
	const PER_PAGE        = 30;
	const BRANCH_PER_PAGE = 100;

	private ProviderCredentialStore $credentials;

	public function __construct( ProviderCredentialStore $credentials, private ?\Closure $assert_operation = null ) {
		$this->credentials = $credentials;
	}

	/**
	 * Resolve one repository from GitHub's canonical repository response.
	 *
	 * An omitted credential deliberately means an anonymous request, even when
	 * the site has a default GitHub credential. A selected credential is looked
	 * up only in GitHub's provider scope and is never included in the URL or an
	 * exception message.
	 */
	public function repository(
		string $full_name,
		?string $credential_id = null,
		float|int $timeout = 15,
		?int $response_size = null,
		bool $authenticate_default = false
	): RepositoryDescriptor {
		$full_name = $this->validate_repository_name( $full_name );
		$headers   = $this->request_headers();

		if ( null !== $credential_id || $authenticate_default ) {
			$credential = $this->read_credential_material( $credential_id );
			$token      = is_array( $credential ) && isset( $credential['secret'] ) && is_string( $credential['secret'] )
				? trim( $credential['secret'] )
				: '';

			if ( '' === $token ) {
				$this->fail_request( null === $credential ? 'credential_missing' : 'credential_format_invalid' );
			}

			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$arguments = GitHubHttpClient::build_request_args( $timeout, $headers, $response_size );

		$response = $this->guarded_get(
			self::PUBLIC_API_BASE . '/repos/' . $this->encode_repository_name( $full_name ),
			$arguments
		);

		if ( is_wp_error( $response ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}

		$status         = (int) wp_remote_retrieve_response_code( $response );
		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}

		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			$this->fail_request( $classification, $status, $response );
		}

		if ( 'permission_denied' === $classification ) {
			$this->fail_request( 'permission_denied', $status, source_code: $this->sso_source_code( $response, $status ) );
		}

		if ( 'not_found' === $classification ) {
			$this->fail_request( 'repository_not_found_or_no_access', $status );
		}

		if ( 'ok' !== $classification ) {
			$this->fail_request( GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		$item       = json_decode( wp_remote_retrieve_body( $response ), true, 512, JSON_BIGINT_AS_STRING );
		$repository = $this->descriptor_from_item( $item, $credential_id );

		if ( null === $repository || 0 !== strcasecmp( $full_name, $repository->locator ) ) {
			$this->fail_request( 'response_invalid' );
		}

		return $repository;
	}

	/**
	 * Resolve the immutable commit currently at a repository branch head.
	 *
	 * This request is used to reject delayed webhook deliveries before an
	 * archive session (and its authentication hook) is created. Public
	 * repositories remain anonymous unless a credential was explicitly
	 * selected; private repositories may use the provider's default credential.
	 */
	public function branch_head(
		string $full_name,
		string $branch,
		string $expected_repository_id,
		?string $credential_id = null,
		bool $is_private = false
	): string {
		$full_name = $this->validate_repository_name( $full_name );
		$branch    = $this->validate_branch( $branch );
		$identity  = $this->repository( $full_name, $credential_id, 15, 65536, $is_private );

		if ( ! hash_equals( $expected_repository_id, $identity->provider_repository_id ) ) {
			$this->fail_request( 'repository_identity_changed' );
		}

		return $this->current_branch_head( $full_name, $branch, $credential_id, $is_private );
	}

	/**
	 * Resolve a branch, tag or commit to an immutable repository-bound commit.
	 */
	public function immutable_ref(
		string $full_name,
		string $ref,
		string $expected_repository_id,
		?string $credential_id = null,
		bool $is_private = false
	): string {
		$full_name = $this->validate_repository_name( $full_name );
		$ref       = $this->validate_ref( $ref );
		$identity  = $this->repository( $full_name, $credential_id, 15, 65536, $is_private );

		if ( ! hash_equals( $expected_repository_id, $identity->provider_repository_id ) ) {
			$this->fail_request( 'repository_identity_changed' );
		}

		$probe_headers     = $this->authenticated_request_headers( $credential_id, $is_private );
		$headers           = $probe_headers;
		$headers['Accept'] = 'application/vnd.github.sha';
		$response          = $this->guarded_get(
			self::PUBLIC_API_BASE
				. '/repos/'
				. $this->encode_repository_name( $full_name )
				. '/commits/'
				. rawurlencode( $ref ),
			GitHubHttpClient::build_request_args( 15, $headers, 128 )
		);

		if ( is_wp_error( $response ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}

		$status         = (int) wp_remote_retrieve_response_code( $response );
		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'bad_request' === $classification ) {
			$this->fail_request( 'http_4xx_other', $status );
		}
		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			// The retry type stores only a normalized integer delay and fixed message.
			$this->fail_request( $classification, $status, $response );
		}
		if ( 'permission_denied' === $classification ) {
			$this->fail_request( 'permission_denied', $status, source_code: $this->sso_source_code( $response, $status ) );
		}
		if ( 'not_found' === $classification ) {
			$reason = $this->repository_contents_readable( $full_name, $ref, $probe_headers ) ? 'ref_not_found' : 'repository_not_found_or_no_access';
			$this->fail_request( $reason, $status );
		}
		if ( 'gone' === $classification ) {
			$this->fail_request( 'ref_not_found', $status );
		}
		if ( 'unprocessable' === $classification ) {
			$this->fail_request( 'ref_not_found', $status );
		}
		if ( 'ok' !== $classification ) {
			$this->fail_request( GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		$sha = trim( wp_remote_retrieve_body( $response ) );
		if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $sha ) ) {
			$this->fail_request( 'response_invalid' );
		}

		return strtolower( $sha );
	}

	/**
	 * Re-read a previously identity-bound branch without another repository call.
	 */
	public function current_branch_head(
		string $full_name,
		string $branch,
		?string $credential_id = null,
		bool $is_private = false
	): string {
		$full_name = $this->validate_repository_name( $full_name );
		$branch    = $this->validate_branch( $branch );

		$headers = $this->authenticated_request_headers( $credential_id, $is_private );

		$response = $this->guarded_get(
			self::PUBLIC_API_BASE
				. '/repos/'
				. $this->encode_repository_name( $full_name )
				. '/branches/'
				. rawurlencode( $branch ),
			GitHubHttpClient::build_request_args( 15, $headers, 65536 )
		);

		if ( is_wp_error( $response ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}

		$status         = (int) wp_remote_retrieve_response_code( $response );
		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'bad_request' === $classification ) {
			$this->fail_request( 'http_4xx_other', $status );
		}

		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}

		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			// The retry type stores only a normalized integer delay and fixed message.
			$this->fail_request( $classification, $status, $response );
		}

		if ( 'permission_denied' === $classification ) {
			$this->fail_request( 'permission_denied', $status, source_code: $this->sso_source_code( $response, $status ) );
		}

		if ( 'not_found' === $classification ) {
			$readable = $this->repository_contents_readable( $full_name, $branch, $headers );
			$this->fail_request( $readable ? 'ref_not_found' : 'repository_not_found_or_no_access', 404 );
		}

		if ( 'gone' === $classification ) {
			$this->fail_request( 'ref_not_found', 410 );
		}

		if ( 'redirect_blocked' === $classification ) {
			// A redirect is refused, not evidence of a branch rename or its destination.
			$this->fail_request( 'redirect_blocked' );
		}

		if ( 'ok' !== $classification ) {
			$this->fail_request( GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$sha  = is_array( $data ) && is_array( $data['commit'] ?? null )
			? $data['commit']['sha'] ?? null
			: null;

		if ( ! is_array( $data )
			|| ! is_string( $data['name'] ?? null )
			|| ! hash_equals( $branch, $data['name'] )
			|| ! is_string( $sha )
			|| 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $sha )
		) {
			$this->fail_request( 'response_invalid' );
		}

		return strtolower( $sha );
	}

	/** Check one normalized repository-relative directory at an immutable ref. */
	public function path_exists( string $full_name, string $ref, string $path, ?string $credential_id = null, bool $is_private = false ): bool {
		$full_name = $this->validate_repository_name( $full_name );
		try {
			$path = RepositoryRelativePath::normalize( $path );
		} catch ( InvalidArgumentException $exception ) {
			// Chained for developers and never rendered.
			throw new RuntimeException( 'The GitHub repository path check is invalid.', 400, $exception );
		}
		if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $ref ) ) {
			throw new RuntimeException( 'The GitHub repository path check is invalid.', 400 );
		}

		$headers  = $this->authenticated_request_headers( $credential_id, $is_private );
		$response = $this->guarded_get(
			self::PUBLIC_API_BASE . '/repos/' . $this->encode_repository_name( $full_name ) . '/contents/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) . '?ref=' . rawurlencode( strtolower( $ref ) ),
			GitHubHttpClient::build_request_args( 15, $headers, 1024 )
		);
		if ( is_wp_error( $response ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}
		$status         = (int) wp_remote_retrieve_response_code( $response );
		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'not_found' === $classification ) {
			// A credentialed 404 also means the credential cannot read the repository, so absence needs proof of access.
			if ( ! $is_private && null === $credential_id ) {
				return false;
			}
			if ( $this->repository_contents_readable( $full_name, $ref, $headers ) ) {
				return false;
			}
			$this->fail_request( 'repository_not_found_or_no_access', $status );
		}
		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			$this->fail_request( $classification, $status, $response );
		}
		if ( 'permission_denied' === $classification ) {
			$this->fail_request( 'permission_denied', $status, source_code: $this->sso_source_code( $response, $status ) );
		}
		if ( 'ok' !== $classification ) {
			$this->fail_request( GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		// GitHub returns a JSON list for a directory and an object for a file,
		// symlink, or submodule. The response is deliberately capped, so validate
		// its shape without requiring the potentially truncated JSON to decode.
		$prefix = substr( ltrim( wp_remote_retrieve_body( $response ) ), 0, 1 );
		if ( '[' === $prefix ) {
			return true;
		}
		if ( '{' === $prefix ) {
			return false;
		}

		$this->fail_request( 'response_invalid' );
	}

	public function validate_credential( string $credential_id, float $timeout = 15.0 ): CredentialValidationResult {
		try {
			$credential = $this->read_credential_material( $credential_id );
		} catch ( RuntimeException $exception ) {
			if ( 'credential_store_unavailable' === ProviderFailure::carried( $exception )?->reason ) {
				return $this->validation_failure( 'unavailable', 'credential_store_unavailable' );
			}
			throw $exception;
		}
		$token = is_array( $credential ) && is_string( $credential['secret'] ?? null )
			? trim( $credential['secret'] )
			: '';

		if ( '' === $token ) {
			return $this->validation_failure( 'invalid', null === $credential ? 'credential_missing' : 'credential_format_invalid' );
		}

		$response = $this->guarded_get(
			self::PUBLIC_API_BASE . '/user',
			GitHubHttpClient::build_request_args(
				$timeout,
				array_merge(
					$this->request_headers(),
					array( 'Authorization' => 'Bearer ' . $token )
				),
				65536
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->validation_failure( 'unavailable', GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}

		$status         = (int) wp_remote_retrieve_response_code( $response );
		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'credential_rejected' === $classification ) {
			$expires_at = $this->credential_expiry_report( $response )->expires_at;
			$expired    = null !== $expires_at && new DateTimeImmutable( $expires_at ) <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
			return $this->validation_failure( 'invalid', $expired ? 'credential_expired' : 'credential_rejected', 401, null, $expired ? $expires_at : null );
		}

		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return $this->validation_failure( 'rate_limited', $classification, $status, $response );
		}

		if ( 'permission_denied' === $classification ) {
			return $this->validation_failure( 'invalid', 'permission_denied', 403, source_code: $this->sso_source_code( $response, $status ) );
		}

		if ( 'ok' !== $classification ) {
			return $this->validation_failure( 'unavailable', GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! is_string( $body['login'] ?? null ) || '' === trim( $body['login'] ) ) {
			return $this->validation_failure( 'invalid_response', 'response_invalid' );
		}

		return CredentialValidationResult::valid( $this->credential_expiry_report( $response ) );
	}

	/**
	 * Parse GitHub's optional token-expiration header without retaining the raw
	 * response value. Missing or untrustworthy metadata remains explicitly
	 * unknown.
	 *
	 * @param array<string, mixed> $response WordPress HTTP response.
	 */
	private function credential_expiry_report( array $response ): CredentialExpiryReport {
		$value = GitHubHttpClient::response_header( $response, 'GitHub-Authentication-Token-Expiration' );
		if ( '' === $value
			|| strlen( $value ) > 64
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $value )
		) {
			return CredentialExpiryReport::unknown();
		}

		$format = match ( true ) {
			1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\z/D', $value ) => '!Y-m-d H:i:s \U\T\C',
			1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [+-](?:[01]\d|2[0-3])[0-5]\d\z/D', $value ) => '!Y-m-d H:i:s O',
			default => null,
		};
		if ( null === $format ) {
			return CredentialExpiryReport::unknown();
		}

		$expiry = DateTimeImmutable::createFromFormat( $format, $value, new DateTimeZone( 'UTC' ) );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $expiry
			|| ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) )
			|| $expiry->format( substr( $format, 1 ) ) !== $value
		) {
			return CredentialExpiryReport::unknown();
		}

		return CredentialExpiryReport::known(
			$expiry->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' )
		);
	}

	public function browse( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		return RepositoryBrowseMode::PUBLIC_OWNER === $request->get_mode()
			? $this->browse_public( $request )
			: $this->browse_accessible( $request );
	}

	public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
		$full_name = $this->validate_repository_name( $request->repository->locator );
		$encoded   = $this->encode_repository_name( $full_name );
		$headers   = $this->authenticated_request_headers( $request->repository->credential_id, $request->repository->private );

		$item       = $this->browse_request(
			self::PUBLIC_API_BASE . '/repos/' . $encoded,
			$headers,
			$request,
			false
		);
		$descriptor = $this->descriptor_from_item( $item, $request->repository->credential_id );
		if ( null === $descriptor || 0 !== strcasecmp( $full_name, $descriptor->locator ) ) {
			$this->fail_request( 'response_invalid' );
		}
		if ( ! hash_equals( (string) $request->repository->provider_repository_id, $descriptor->provider_repository_id ) ) {
			$this->fail_request( 'repository_identity_changed' );
		}
		$default_branch = GitReferenceSyntax::is_valid_named_reference( $descriptor->default_branch )
			? $descriptor->default_branch
			: null;

		$branches          = array();
		$seen              = array();
		$had_invalid_items = false;

		for ( $page = 1; ; ++$page ) {
			if ( ! $request->has_capacity() ) {
				return new RepositoryBranchListResult( $branches, $default_branch, RepositoryBranchListResult::LIMIT );
			}

			$url           = self::PUBLIC_API_BASE
				. '/repos/'
				. $encoded
				. '/branches?per_page=' . self::BRANCH_PER_PAGE . '&page=' . $page;
			$has_next_page = null;
			try {
				$items = $this->browse_request( $url, $headers, $request, true, $has_next_page );
			} catch ( RuntimeException | InvalidArgumentException $exception ) {
				$this->assert_operation?->__invoke();
				if ( 1 === $page ) {
					throw $exception;
				}

				return new RepositoryBranchListResult(
					$branches,
					$default_branch,
					$this->partial_reason( (int) $exception->getCode(), $exception )
				);
			}

			$item_count = count( $items );
			foreach ( $items as $branch_item ) {
				$name = is_array( $branch_item ) ? ( $branch_item['name'] ?? null ) : null;
				if ( ! is_string( $name ) || ! GitReferenceSyntax::is_valid_named_reference( $name ) ) {
					$had_invalid_items = true;
					continue;
				}

				$key = ':' . $name;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}

				if ( RepositoryBranchListRequest::MAX_RESULTS <= count( $branches ) ) {
					return new RepositoryBranchListResult( $branches, $default_branch, RepositoryBranchListResult::LIMIT );
				}

				$seen[ $key ] = true;
				$branches[]   = $name;
			}

			if ( $item_count < self::BRANCH_PER_PAGE || false === $has_next_page ) {
				return new RepositoryBranchListResult(
					$branches,
					$default_branch,
					$had_invalid_items ? RepositoryBranchListResult::PROVIDER : null
				);
			}

			if ( true === $has_next_page && RepositoryBranchListRequest::MAX_RESULTS <= count( $branches ) ) {
				return new RepositoryBranchListResult( $branches, $default_branch, RepositoryBranchListResult::LIMIT );
			}
		}
	}

	private function browse_accessible( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		$credential_id = (string) $request->get_credential_id();
		$credential    = $this->read_credential_material( $credential_id );
		$token         = is_array( $credential ) && is_string( $credential['secret'] ?? null )
			? trim( $credential['secret'] )
			: '';

		if ( '' === $token ) {
			$this->fail_request( null === $credential ? 'credential_missing' : 'credential_format_invalid' );
		}

		$headers                  = $this->request_headers();
		$headers['Authorization'] = 'Bearer ' . $token;

		return $this->browse_pages(
			self::API_URL . '?affiliation=owner%2Ccollaborator%2Corganization_member',
			$headers,
			$request,
			$credential_id,
			false
		);
	}

	private function browse_public( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		$owner = trim( (string) $request->get_owner() );
		if ( ! GitHubRepositoryIdentity::is_valid_owner( $owner ) ) {
			throw new RuntimeException( 'Enter a valid GitHub user or organisation name.', 400 );
		}

		$credential_id = $request->get_credential_id();
		$headers       = $this->request_headers();
		if ( null !== $credential_id ) {
			$credential = $this->read_credential_material( $credential_id );
			$token      = is_array( $credential ) && is_string( $credential['secret'] ?? null )
				? trim( $credential['secret'] )
				: '';

			if ( '' === $token ) {
				$this->fail_request( null === $credential ? 'credential_missing' : 'credential_format_invalid' );
			}

			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$account      = $this->browse_request(
			self::PUBLIC_API_BASE . '/users/' . rawurlencode( $owner ),
			$headers,
			$request,
			not_found_reason: 'owner_not_found'
		);
		$account_type = is_string( $account['type'] ?? null ) ? $account['type'] : '';
		if ( array_key_exists( 'login', $account ) && ! GitHubRepositoryIdentity::is_valid_owner( $account['login'] ) ) {
			$this->fail_request( 'response_invalid' );
		}
		$canonical_owner = is_string( $account['login'] ?? null ) ? $account['login'] : $owner;

		if ( 'Organization' === $account_type ) {
			$endpoint = self::PUBLIC_API_BASE . '/orgs/' . rawurlencode( $canonical_owner ) . '/repos?type=public';
		} elseif ( 'User' === $account_type ) {
			$endpoint = self::PUBLIC_API_BASE . '/users/' . rawurlencode( $canonical_owner ) . '/repos?type=owner';
		} else {
			throw new RuntimeException( 'That GitHub account is not a user or organisation.', 400 );
		}

		return $this->browse_pages( $endpoint, $headers, $request, null, true );
	}

	/** @param array<string, string> $headers */
	private function browse_pages(
		string $endpoint,
		#[\SensitiveParameter] array $headers,
		RepositoryBrowseRequest $request,
		?string $credential_id,
		bool $public_only
	): RepositoryBrowseResult {
		$repositories      = array();
		$had_invalid_items = false;

		for ( $page = 1; ; ++$page ) {
			$this->assert_operation?->__invoke();
			if ( ! $request->has_capacity() ) {
				return $this->partial_browse_result( $repositories, 503 );
			}

			$separator = str_contains( $endpoint, '?' ) ? '&' : '?';
			$url       = $endpoint . $separator . 'per_page=' . self::PER_PAGE . '&page=' . $page . '&sort=full_name';
			try {
				$items = $this->browse_request( $url, $headers, $request, true );
			} catch ( RuntimeException | InvalidArgumentException $exception ) {
				$this->assert_operation?->__invoke();
				if ( array() === $repositories
					|| ( $public_only
						&& null !== $request->get_credential_id()
						&& in_array( (int) $exception->getCode(), array( 401, 403, 429 ), true ) )
				) {
					throw $exception;
				}

				return $this->partial_browse_result( $repositories, (int) $exception->getCode(), $exception );
			}

			foreach ( $items as $item ) {
				$repository = $this->descriptor_from_item( $item, $credential_id );
				if ( null === $repository ) {
					$had_invalid_items = true;
					continue;
				}
				if ( $public_only && $repository->private ) {
					continue;
				}

				$repositories[] = $repository;
				if ( RepositoryBrowseRequest::MAX_RESULTS <= count( $repositories ) ) {
					return $this->partial_browse_result( $repositories, 206 );
				}
			}

			if ( count( $items ) < self::PER_PAGE ) {
				$this->sort_repositories( $repositories );

				return new RepositoryBrowseResult( $repositories, $had_invalid_items ? RepositoryBrowseResult::PROVIDER : null );
			}
		}
	}

	/**
	 * @param array<string, string> $headers
	 * @param-out ?bool $has_next_page
	 * @return array<array-key,mixed>
	 */
	private function browse_request( string $url, #[\SensitiveParameter] array $headers, RepositoryBrowseRequest|RepositoryBranchListRequest $request, bool $expect_list = false, ?bool &$has_next_page = null, string $not_found_reason = 'repository_not_found_or_no_access' ): array {
		$response = $this->guarded_get(
			$url,
			GitHubHttpClient::build_request_args(
				$request->claim_remote_call(),
				$headers,
				$request->get_response_size_limit()
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $response ), source_code: GitHubHttpClient::http_source_code( $response ) );
		}

		$body   = wp_remote_retrieve_body( $response );
		$status = (int) wp_remote_retrieve_response_code( $response );
		try {
			$request->accept_response_body( $body );
		} catch ( RuntimeException $exception ) {
			if ( 413 === $exception->getCode() ) {
				$this->fail_request( 'response_too_large' );
			}
			throw $exception;
		}

		$classification = GitHubHttpClient::classify_status( $status, $response );
		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			$this->fail_request( $classification, $status, $response );
		}
		if ( 'permission_denied' === $classification ) {
			$this->fail_request( 'permission_denied', $status, source_code: $this->sso_source_code( $response, $status ) );
		}
		if ( 'not_found' === $classification ) {
			$this->fail_request( $not_found_reason, $status );
		}
		if ( 'ok' !== $classification ) {
			$this->fail_request( GitHubHttpClient::http_failure_reason( $status ), $status >= 400 && $status <= 599 ? $status : null );
		}

		$data = json_decode( $body, true, 512, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $data ) ) {
			$this->fail_request( 'response_invalid' );
		}

		if ( $expect_list && ( ! array_is_list( $data ) || '[' !== substr( ltrim( $body ), 0, 1 ) ) ) {
			$this->fail_request( 'response_invalid' );
		}

		$has_next_page = $this->link_next_state( $response );

		return $data;
	}

	/**
	 * Reports whether a response Link header advertises a next page (`true`),
	 * is present without `rel="next"` (`false`), or is absent (`null`).
	 */
	private function link_next_state( mixed $response ): ?bool {
		if ( ! is_array( $response ) ) {
			return null;
		}
		$header  = wp_remote_retrieve_header( $response, 'link' );
		$values  = is_array( $header ) ? $header : array( $header );
		$present = false;
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$present = true;
			if ( 1 === preg_match( '/(?:^|,)\s*<[^>\r\n]+>\s*(?:;\s*[^,;\r\n]+)*;\s*rel\s*=\s*(?:"(?:[^"]*\s)?next(?:\s[^"]*)?"|next(?=\s*(?:;|,|$)))/i', $value ) ) {
				return true;
			}
		}

		return $present ? false : null;
	}

	/** @param list<RepositoryDescriptor> $repositories */
	private function partial_browse_result( array $repositories, int $status, ?\Throwable $exception = null ): RepositoryBrowseResult {
		if ( array() === $repositories ) {
			if ( null !== $exception && null !== ProviderFailure::carried( $exception ) ) {
				throw $exception;
			}
			$this->fail_request( 'http_timeout', $status >= 400 && $status <= 599 ? $status : null );
		}

		$this->sort_repositories( $repositories );

		return new RepositoryBrowseResult( $repositories, $this->partial_reason( $status, $exception ) );
	}

	private function partial_reason( int $status, ?\Throwable $exception = null ): string {
		$reason = match ( $status ) {
			401, 403 => RepositoryBrowseResult::AUTHORIZATION,
			429 => RepositoryBrowseResult::RATE_LIMIT,
			206, 413, 503 => RepositoryBrowseResult::LIMIT,
			default => RepositoryBrowseResult::PROVIDER,
		};

		if ( null !== $exception ) {
			$failure = ProviderFailure::carried( $exception );
			if ( null !== $failure ) {
				$reason = match ( $failure->reason ) {
					'rate_limited', 'rate_limited_secondary' => RepositoryBrowseResult::RATE_LIMIT,
					'credential_rejected', 'credential_expired', 'permission_denied' => RepositoryBrowseResult::AUTHORIZATION,
					'response_too_large' => RepositoryBrowseResult::LIMIT,
					default => RepositoryBrowseResult::PROVIDER,
				};
			}
		}

		return $reason;
	}

	/** @return array<string, mixed>|null */
	private function read_credential_material( ?string $credential_id ): ?array {
		$this->assert_operation?->__invoke();
		try {
			$credential = $this->credentials->credential_material( $credential_id );
		} catch ( \Throwable ) {
			$this->fail_request( 'credential_store_unavailable' );
		}
		$this->assert_operation?->__invoke();
		return $credential;
	}

	/** @param array<string, string> $headers */
	private function repository_contents_readable( string $full_name, string $ref, #[\SensitiveParameter] array $headers ): bool {
		// Metadata access alone does not prove Contents permission on a private repository.
		$probe = $this->guarded_get(
			self::PUBLIC_API_BASE . '/repos/' . $this->encode_repository_name( $full_name ) . '/branches?per_page=1',
			GitHubHttpClient::build_request_args( 15, $headers, 65536 )
		);
		if ( is_wp_error( $probe ) ) {
			$this->fail_request( GitHubHttpClient::transport_reason( $probe ), source_code: GitHubHttpClient::http_source_code( $probe ) );
		}
		$status         = (int) wp_remote_retrieve_response_code( $probe );
		$classification = GitHubHttpClient::classify_status( $status, $probe );
		if ( 'credential_rejected' === $classification ) {
			$this->fail_request( 'credential_rejected', $status );
		}
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			$this->fail_request( $classification, $status, $probe );
		}
		if ( 'http_5xx' === $classification ) {
			$this->fail_request( 'http_5xx', $status );
		}
		if ( 'ok' !== $classification ) {
			return false;
		}
		$branches = json_decode( wp_remote_retrieve_body( $probe ) );
		return is_array( $branches ) && ( array() === $branches
			|| ( 1 === count( $branches ) && $branches[0] instanceof \stdClass
				&& is_string( $branches[0]->name ?? null )
				&& GitReferenceSyntax::is_valid_named_reference( $branches[0]->name )
				&& $ref !== $branches[0]->name
				&& ( $branches[0]->commit ?? null ) instanceof \stdClass
				&& is_string( $branches[0]->commit->sha ?? null )
				&& 1 === preg_match( '/\A[0-9a-f]{40}\z/iD', $branches[0]->commit->sha ) ) );
	}

	private function sso_source_code( #[\SensitiveParameter] mixed $response, int $status ): ?string {
		return GitHubHttpClient::is_sso_required_response( $response, $status ) ? 'github.sso_required' : null;
	}

	private function fail_request( string $reason, ?int $http_status = null, #[\SensitiveParameter] mixed $response = null, ?string $expires_at = null, #[\SensitiveParameter] ?string $source_code = null ): never {
		$is_rate_limit = in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true );
		$retry         = $is_rate_limit ? GitHubHttpClient::rate_limit_retry_after( $response ) : null;
		$reset         = $is_rate_limit ? GitHubHttpClient::rate_limit_reset_at( $response ) : null;
		throw new ProviderRequestFailed(
			new ProviderFailure( $reason, $http_status, $retry, $reset, $expires_at, $source_code )
		);
	}

	/** @param 'invalid'|'unavailable'|'rate_limited'|'invalid_response' $factory */
	private function validation_failure( string $factory, string $reason, ?int $http_status = null, #[\SensitiveParameter] mixed $response = null, ?string $expires_at = null, #[\SensitiveParameter] ?string $source_code = null ): CredentialValidationResult {
		$is_rate_limit = in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true );
		$retry         = $is_rate_limit ? GitHubHttpClient::rate_limit_retry_after( $response ) : null;
		$reset         = $is_rate_limit ? GitHubHttpClient::rate_limit_reset_at( $response ) : null;

		return CredentialValidationResult::$factory(
			new ProviderFailure( $reason, $http_status, $retry, $reset, $expires_at, $source_code )
		);
	}

	public static function is_rate_limited_response( mixed $response, int $status ): bool {
		return GitHubHttpClient::is_rate_limited_response( $response, $status );
	}

	/** @param array<string,mixed> $arguments */
	private function guarded_get( string $url, #[\SensitiveParameter] array $arguments ): mixed {
		$result = GitHubHttpClient::send(
			'GET',
			$url,
			$arguments,
			static function ( string $method, string $request_url, #[\SensitiveParameter] array $request_args ): mixed {
				unset( $method );
				return wp_remote_get( $request_url, $request_args );
			},
			$this->assert_operation
		);

		return $result['response'];
	}

	/**
	 * @return array<string, string>
	 */
	private function request_headers(): array {
		return GitHubHttpClient::build_headers( api_version: GitHubHttpClient::API_VERSION );
	}

	/** @return array<string, string> */
	private function authenticated_request_headers( ?string $credential_id, bool $is_private ): array {
		$headers = $this->request_headers();

		if ( ! $is_private && null === $credential_id ) {
			return $headers;
		}

		$credential = $this->read_credential_material( $credential_id );
		$token      = is_array( $credential ) && is_string( $credential['secret'] ?? null )
			? trim( $credential['secret'] )
			: '';

		if ( '' === $token ) {
			$this->fail_request( null === $credential ? 'credential_missing' : 'credential_format_invalid' );
		}

		$headers['Authorization'] = 'Bearer ' . $token;

		return $headers;
	}

	private function validate_repository_name( string $full_name ): string {
		$full_name = trim( $full_name );

		if ( ! GitHubRepositoryIdentity::is_valid_repository( $full_name ) ) {
			throw new RuntimeException( 'Enter a valid GitHub repository in owner/repository form.', 400 );
		}

		return $full_name;
	}

	private function validate_branch( string $branch ): string {
		if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
			throw new RuntimeException( 'Enter a valid GitHub repository branch.', 400 );
		}

		return $branch;
	}

	private function validate_ref( string $ref ): string {
		try {
			return $this->validate_branch( $ref );
		} catch ( RuntimeException ) {
			throw new RuntimeException( 'Enter a valid GitHub repository branch, tag or commit.', 400 );
		}
	}

	private function encode_repository_name( string $full_name ): string {
		$encoded = GitHubRepositoryIdentity::encode_repository( $full_name );
		if ( null === $encoded ) {
			throw new RuntimeException( 'Enter a valid GitHub repository in owner/repository form.', 400 );
		}

		return $encoded;
	}

	private function descriptor_from_item( mixed $item, ?string $credential_id = null ): ?RepositoryDescriptor {
		if ( ! is_array( $item )
			|| ! isset( $item['id'] )
			|| ( ! is_int( $item['id'] ) && ! is_string( $item['id'] ) )
			|| empty( $item['full_name'] )
			|| ! is_string( $item['full_name'] )
			|| ! array_key_exists( 'private', $item )
			|| ! is_bool( $item['private'] )
			|| empty( $item['default_branch'] )
			|| ! is_string( $item['default_branch'] ) ) {
			return null;
		}

		$provider_repository_id = trim( (string) $item['id'] );
		if ( '' === $provider_repository_id ) {
			return null;
		}

		try {
			$full_name = $this->validate_repository_name( $item['full_name'] );
			$parts     = explode( '/', $full_name );
			return new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$full_name,
				$parts[1],
				$provider_repository_id,
				$item['private'],
				$item['default_branch'],
				null !== $credential_id && '' !== $credential_id ? $credential_id : null
			);
		} catch ( RuntimeException | InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * @param list<RepositoryDescriptor> $repositories Repositories to sort.
	 */
	private function sort_repositories( array &$repositories ): void {
		usort(
			$repositories,
			static function ( RepositoryDescriptor $left, RepositoryDescriptor $right ): int {
				return strcasecmp( $left->locator, $right->locator );
			}
		);
	}
}

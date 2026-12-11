<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\RepositoryWebhookSettingsLink;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer as WebhookNormalizerContract;
use RAN\RepositoryProvider\WebhookRequest;
use RuntimeException;

/**
 * First-party GitHub repository provider implementing Booster Provider API 15
 * resolution, browsing, archive preparation, webhook normalization/management,
 * and prospective/native release capabilities.
 */
final class GitHubProvider implements RepositoryProvider, RepositoryPathInspector, CredentialValidator, CredentialedPublicRepositoryBrowser, RepositoryBranchLister, WebhookNormalizerContract, ProviderCredentialPolicySupplier, RepositoryWebhookSettingsLink, RepositoryWebhookLifecycle, RepositoryReleaseMetadata, RepositoryReleaseCandidateListing, RepositoryReleaseInspector, RepositoryReleaseAcquirer, RepositoryReleaseOneShotAcquirer, RepositoryReleaseNativeTargets {
	private ProviderMetadata $metadata;
	private ProviderCredentialStore $credentials;
	private RepositoryBrowser $browser;
	private RepositoryWebhookClient $webhook_client;
	private WebhookNormalizer $webhooks;
	private Diagnostics $diagnostics;
	private CredentialPolicy $credential_policy;
	private object $registrar;

	/**
	 * @var (Closure(): int)|null Host-resolved archive-limit supplier.
	 */
	private ?Closure $maximum_artifact_bytes;

	/** @var array<string, GitHubReleaseNativeTarget> */
	private array $native_targets = array();

	/** @return self The factory constructs this concrete first-party provider. */
	public static function create(
		ProviderCredentialStore $credentials,
		AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
		object $registrar,
		?callable $maximum_artifact_bytes = null,
		?callable $operation_guard = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null
	): RepositoryProvider {
		$assert_operation = null === $operation_guard ? null : static function () use ( $operation_guard ): void {
			try {
				if ( true === $operation_guard() ) {
					return;
				}
			} catch ( \Throwable ) {
				throw new RuntimeException( 'GitHub provider operation is unavailable.' );
			}
			throw new RuntimeException( 'GitHub provider operation is unavailable.' );
		};
		if ( null !== $operation_guard ) {
			if ( ! is_callable( array( $registrar, 'with_operation_guard' ) ) ) {
				throw new RuntimeException( 'The guarded release registrar is incompatible.' );
			}
			$registrar = $registrar->with_operation_guard( $operation_guard );
		}
		if ( null !== $native_mutation_begin || null !== $native_mutation_complete ) {
			if ( ! is_object( $registrar ) || null === $operation_guard || null === $native_mutation_begin || null === $native_mutation_complete || ! is_callable( array( $registrar, 'with_native_mutation_callbacks' ) ) ) {
				throw new RuntimeException( 'The guarded native registrar is incompatible.' );
			}
			$registrar = $registrar->with_native_mutation_callbacks( $native_mutation_begin, $native_mutation_complete );
		}
		if ( ! is_object( $registrar ) ) {
			throw new RuntimeException( 'The guarded release registrar is incompatible.' );
		}
		$provider = new self(
			$credentials,
			new RepositoryBrowser( $credentials, $assert_operation ),
			new WebhookNormalizer( $credentials, $delivery_evidence, $assert_operation ),
			new RepositoryWebhookClient( $assert_operation ),
			$registrar,
			$maximum_artifact_bytes,
			$assert_operation
		);
		if ( function_exists( 'add_filter' ) ) {
			( new GitHubDocumentation( $provider->get_metadata() ) )->register();
		}

		return $provider;
	}

	private function __construct(
		ProviderCredentialStore $credentials,
		RepositoryBrowser $browser,
		WebhookNormalizer $webhooks,
		RepositoryWebhookClient $webhook_client,
		object $registrar,
		?callable $maximum_artifact_bytes = null,
		private ?Closure $assert_operation = null
	) {
		$this->registrar              = $registrar;
		$this->maximum_artifact_bytes = null === $maximum_artifact_bytes ? null : Closure::fromCallable( $maximum_artifact_bytes );
		$this->credentials            = $credentials;
		$this->browser                = $browser;
		$this->webhooks               = $webhooks;
		$this->webhook_client         = $webhook_client;
		$this->diagnostics            = new Diagnostics( $browser );
		$this->credential_policy      = new CredentialPolicy();
		$this->metadata               = new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com/',
			'Owner',
			new ProviderAdminMetadata(
				array(
					new CredentialKindMetadata(
						'classic',
						'Classic personal access token',
						'Personal access token',
						'ghp_...',
						array(),
						'Classic PAT'
					),
					new CredentialKindMetadata(
						'fine-grained',
						'Fine-grained personal access token',
						'Personal access token',
						'github_pat_...',
						array(
							new CredentialFieldMetadata(
								'owner',
								'Resource owner',
								'text',
								true,
								'organization-or-user',
								'Enter the GitHub username or organization selected as the token resource owner, not an email address.'
							),
						),
						'Fine-grained PAT'
					),
				),
				array(
					new WebhookScopeMetadata(
						'owner',
						'GitHub owner',
						true,
						'Owner',
						'organization-or-user',
						'Use this secret for repositories belonging to one organization or user.',
						true
					),
					new WebhookScopeMetadata(
						'repository',
						'GitHub repository',
						true,
						'Repository',
						'organization-or-user/repository',
						'Use this secret only for one repository.'
					),
				),
				new ProviderSetupMetadata(
					'Public repositories need no token. For private repository browsing and archive reads, prefer a fine-grained personal access token: choose the resource owner, select only the repositories this site needs, and set Repository permissions → Contents to Read-only (Metadata: Read-only is automatic). A fine-grained token is limited to one user or organisation, so select the project repositories once and use its saved Booster profile for the packages that need it. Booster does not change that GitHub repository selection. Webhook management needs more: classic tokens need admin:repo_hook (write:repo_hook cannot remove a webhook, and repo gives far more access than Booster needs); fine-grained tokens need Repository permissions → Webhooks: Read and write, which covers set-up through removal (read-only is not enough). Keep elevated webhook-management capabilities on a separate saved credential from ordinary read access where possible. A classic personal access token with repo scope is inherently broad and cannot be limited to selected repositories or read-only access. For organisation repositories, the token owner also needs repository access and any required SSO authorisation or organisation approval.',
					array(
						array(
							'label' => 'Create and manage GitHub personal access tokens',
							'url'   => 'https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens',
						),
						array(
							'label' => 'Required fine-grained token permissions',
							'url'   => 'https://docs.github.com/en/rest/authentication/permissions-required-for-fine-grained-personal-access-tokens',
						),
						array(
							'label' => 'Organisation token policies and approval',
							'url'   => 'https://docs.github.com/en/organizations/managing-programmatic-access-to-your-organization/setting-a-personal-access-token-policy-for-your-organization',
						),
					),
					'Repository Settings → Webhooks → Add webhook',
					'Just the push event',
					'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook',
					'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries'
				),
				new ProviderNavigationPlacement(
					ProviderNavigationPlacement::GIT_HOST,
					100
				),
				'owner/repository'
			),
			archive_api_version: 2
		);
	}

	public function get_metadata(): ProviderMetadata {
		return $this->metadata;
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->diagnostics;
	}

	public function get_credential_policy(): ProviderCredentialPolicy {
		return $this->credential_policy;
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->webhooks->get_webhook_policy();
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		return $this->webhooks->diagnose_webhook_readiness();
	}

	public function validate_credential( string $credential_id ): CredentialValidationResult {
		return $this->browser->validate_credential( $credential_id );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		return $this->browser->browse( $request );
	}

	public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
		$this->assert_operation?->__invoke();

		return $this->browser->list_branches( $request );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->browser->repository( $request->locator, $request->credential_id );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		$repository = $request->repository;
		$selected   = $request->selected_commit;
		if ( null !== $selected && 1 !== preg_match( '/\A[0-9a-f]{40}\z/D', $selected ) ) {
			throw new RuntimeException( 'GitHub does not support this selected commit identity.', 400 );
		}

		$ref             = $request->ref;
		$expected_branch = $request->expected_branch;
		$repository_id   = $repository->provider_repository_id;

		if ( null === $repository_id ) {
			throw new RuntimeException( 'The managed GitHub repository does not have a stable provider identity.', 409 );
		}

		$historical_verifier = null;
		if ( null !== $selected ) {
			if ( $repository->private && null === $repository->credential_id ) {
				$this->assert_operation?->__invoke();
				$credential = $this->credentials->credential_material( null );
				$this->assert_operation?->__invoke();
				$id = $credential['id'] ?? null;
				if ( ! is_string( $id ) || '' === $id ) {
					throw new RuntimeException( 'The selected GitHub credential identity is unavailable.' );
				}
				$repository = new RepositoryReference( $repository->locator, $repository_id, true, $id );
			}
			$historical_verifier = function () use ( $repository, $repository_id, $selected ): void {
				$resolved = $this->browser->immutable_ref( $repository->locator, $selected, $repository_id, $repository->credential_id, $repository->private );
				if ( ! hash_equals( $selected, $resolved ) ) {
					throw new StaleDeployment( 'GitHub did not resolve the selected commit exactly.', 409 );
				}
			};
			$historical_verifier();
			$ref = $selected;
		} elseif ( null !== $expected_branch ) {
			if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/iD', $ref ) ) {
				throw new RuntimeException( 'The GitHub deployment event does not contain a valid commit.', 400 );
			}
			$ref  = strtolower( $ref );
			$head = $this->browser->branch_head(
				$repository->locator,
				$expected_branch,
				$repository_id,
				$repository->credential_id,
				$repository->private
			);

			if ( ! hash_equals( $ref, $head ) ) {
				throw new StaleDeployment( 'The GitHub deployment event is stale because the configured branch has moved.', 409 );
			}
		} else {
			$ref = $this->browser->immutable_ref(
				$repository->locator,
				$ref,
				$repository_id,
				$repository->credential_id,
				$repository->private
			);
		}

		$url = 'https://api.github.com/repos/'
			. $this->encode_repository_name( $repository->locator )
			. '/zipball/'
			. rawurlencode( $ref );

		$head_verifier = $historical_verifier ?? $this->assert_operation;
		if ( null === $selected && null !== $expected_branch ) {
			$head_verifier = function () use ( $repository, $expected_branch, $ref ): void {
				$head = $this->browser->current_branch_head(
					$repository->locator,
					$expected_branch,
					$repository->credential_id,
					$repository->private
				);

				if ( ! hash_equals( $ref, $head ) ) {
					throw new StaleDeployment( 'The GitHub deployment event is stale because the configured branch has moved.', 409 );
				}
			};
		}

		return new AuthenticatedPreparedArchive(
			$url,
			$ref,
			$this->archive_authorizer( $repository ),
			$head_verifier,
			operation_guard: null === $this->assert_operation ? null : function (): bool {
				$this->assert_operation?->__invoke();
				return true;
			}
		);
	}

	public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
		return $this->browser->path_exists(
			$repository->locator,
			$ref,
			$path,
			$repository->credential_id,
			$repository->private
		);
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		return $this->webhooks->normalize_webhook( $request );
	}

	public function repository_webhook_settings_url( string $locator ): string {
		return 'https://github.com/' . $this->encode_repository_name( $locator ) . '/settings/hooks';
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		if ( ! $this->is_valid_repository_locator( $repository->locator ) ) {
			return '';
		}

		return 'https://github.com/' . $this->encode_repository_name( $repository->locator );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		$update_uri = $this->expected_update_uri( $repository );
		if ( '' === $update_uri || '' === $tag || strlen( $tag ) > 100 ) {
			return '';
		}

		return $update_uri . '/releases/tag/' . rawurlencode( $tag );
	}

	public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true )
			|| '' === $installed_identifier ) {
			return false;
		}
		$key = self::native_target_key( $package_type, $installed_identifier );

		return isset( $this->native_targets[ $key ] ) && $this->native_targets[ $key ]->status()->active;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceBeforeLastUsed -- Core RepositoryReleaseNativeTargetFactory requires the package-root argument; GitHub targets use the installed identifier.
	public function create_native_target(
		string $package_type,
		RepositoryReference $repository,
		string $metadata_file,
		string $package_root,
		string $installed_identifier,
		string $channel,
		string $deployment_policy
	): RepositoryReleaseNativeTarget {
		$repository_id = $repository->provider_repository_id;
		if ( '' === $this->expected_update_uri( $repository ) || null === $repository_id ) {
			throw new RuntimeException( 'The GitHub release native target repository is invalid.' );
		}

		$target = new GitHubReleaseNativeTarget(
			$this->registrar,
			$package_type,
			$metadata_file,
			$repository->locator,
			$repository_id,
			$this->release_access_token( $repository ),
			$channel,
			$deployment_policy,
			$this->maximum_artifact_bytes
		);
		$this->native_targets[ self::native_target_key( $package_type, $installed_identifier ) ] = $target;

		return $target;
	}

	private static function native_target_key( string $package_type, string $installed_identifier ): string {
		$identity = strtolower( str_replace( '\\', '/', $installed_identifier ) );

		return $package_type . ':' . ( 'plugin' === $package_type ? ltrim( $identity, '/' ) : $identity );
	}

	/**
	 * List GitHub release candidates for a repository and channel.
	 *
	 * Preserves operation-guard aborts, missing repository identity configuration errors,
	 * filesystem checks, and local credential-store/material failures without collapsing
	 * them into untyped HTTP 503.
	 *
	 * @throws InvalidArgumentException           When repository identity configuration is missing or candidate asset names are malformed.
	 * @throws RepositoryReleaseReadUnavailable   When the filesystem is unsupported, local credentials fail, or the read is rate-limited/unavailable.
	 * @throws RuntimeException                   When the operation guard aborts, the registrar/source is incompatible, or the response is invalid.
	 */
	public function list_release_candidates(
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList {
		$this->assert_operation?->__invoke();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported( 'listing' );
		}
		$credential_failure = null;
		$source             = $this->release_source( $package_type, $repository, $channel, false, $credential_failure );
		if ( ! is_callable( array( $source, 'list' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->list(),
			'GitHub release candidate listing is unavailable.'
		);
		$this->assert_operation?->__invoke();
		if ( null !== $credential_failure && $this->failure( $result, 'list', 'credential_unavailable' ) ) {
			$this->release_credential_unavailable( $credential_failure );
		}
		$this->listing_failure( $result );
		if ( ! $this->success( $result, 'releases_listed', 'not_applicable' )
			|| ! is_array( $result['value']['candidates'] ?? null )
			|| ! empty( $result['value']['not_modified'] ) ) {
			throw new RuntimeException( 'GitHub returned invalid release candidates.', 502 );
		}

		$candidates = array();
		foreach ( $result['value']['candidates'] as $release ) {
			if ( ! is_array( $release )
				|| ! is_string( $release['release_identity'] ?? null )
				|| ! is_string( $release['tag'] ?? null )
				|| ! is_string( $release['version'] ?? null )
				|| ! is_bool( $release['prerelease'] ?? null )
				|| ! is_string( $release['published_at'] ?? null )
				|| ! is_array( $release['expected_asset_names'] ?? null )
				|| ! is_string( $release['details_url'] ?? null )
				|| ! hash_equals( $this->release_details_url( $repository, $release['tag'] ), $release['details_url'] ) ) {
				throw new RuntimeException( 'GitHub returned invalid release candidates.', 502 );
			}
			if ( ! array_is_list( $release['expected_asset_names'] ) ) {
				throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
			}
			foreach ( $release['expected_asset_names'] as $asset_name ) {
				if ( ! is_string( $asset_name ) ) {
					throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
				}
			}
			if ( ( array_key_exists( 'publication_immutable', $release ) && ! is_bool( $release['publication_immutable'] ) && null !== $release['publication_immutable'] )
				|| ( array_key_exists( 'provenance_verified', $release ) && ! is_bool( $release['provenance_verified'] ) && null !== $release['provenance_verified'] ) ) {
				throw new RuntimeException( 'GitHub returned invalid release candidates.', 502 );
			}
			$publication_immutable                   = $release['publication_immutable'] ?? null;
			$provenance_verified                     = $release['provenance_verified'] ?? null;
			[ $artifact_identity, $artifact_sha256 ] = $this->artifact_evidence( $release );
			$candidates[]                            = new RepositoryReleaseCandidate(
				$release['release_identity'],
				$release['tag'],
				$release['version'],
				$release['prerelease'],
				$release['published_at'],
				$release['expected_asset_names'],
				$artifact_identity,
				$artifact_sha256,
				$publication_immutable,
				$provenance_verified
			);
		}

		if ( array_key_exists( 'search_exhausted', $result['value'] ) && array_key_exists( 'diagnostics', $result['value'] ) ) {
			return new RepositoryReleaseCandidateList(
				$candidates,
				$result['value']['search_exhausted'],
				$result['value']['diagnostics']
			);
		}

		return new RepositoryReleaseCandidateList( $candidates );
	}

	/**
	 * Inspect one exact GitHub release without retaining the temporary archive.
	 *
	 * Carries bounded rejection reasons (including `ProviderFailure` for missing or
	 * ambiguous package assets), clamped rate-limit delays, and local credential failures.
	 *
	 * @throws InvalidArgumentException            When repository identity configuration is missing.
	 * @throws RepositoryReleaseInspectionRejected When the release is invalid, deleted, changed, or incompatible.
	 * @throws RepositoryReleaseReadUnavailable    When the filesystem is unsupported, repository identity changed, local credentials fail, or the read is rate-limited/unavailable.
	 * @throws RuntimeException                    When the operation guard aborts, the registrar/source is incompatible, or inspection evidence is invalid.
	 */
	public function inspect_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		if ( ! $this->bounded_opaque_value( $provider_release_id, 191 )
			|| ! $this->bounded_opaque_value( $tag, 100 ) ) {
			throw RepositoryReleaseInspectionRejected::invalid_release();
		}
		$this->assert_operation?->__invoke();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported( 'inspection' );
		}

		$credential_failure = null;
		$source             = $this->release_source( $package_type, $repository, $channel, true, $credential_failure );
		if ( ! is_callable( array( $source, 'inspect' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->inspect( $provider_release_id, $tag ),
			'GitHub release inspection is unavailable.'
		);
		$this->assert_operation?->__invoke();
		if ( $this->failure( $this->without_rejection( $result )[0], 'inspect', 'invalid_configuration' ) ) {
			// An older updater runtime rejects the opt-in; inspect again without it.
			$credential_failure = null;
			$source             = $this->release_source( $package_type, $repository, $channel, false, $credential_failure );
			if ( ! is_callable( array( $source, 'inspect' ) ) ) {
				throw new RuntimeException( 'The public release source is incompatible.' );
			}
			$result = $this->invoke_release_source(
				static fn (): mixed => $source->inspect( $provider_release_id, $tag ),
				'GitHub release inspection is unavailable.'
			);
			$this->assert_operation?->__invoke();
		}
		[ $result, $rejection ] = $this->without_rejection( $result );
		if ( null !== $credential_failure && $this->failure( $result, 'inspect', 'credential_unavailable' ) ) {
			$this->release_credential_unavailable( $credential_failure );
		}
		if ( $this->failure( $result, 'inspect', 'rate_limited' ) ) {
			throw new RepositoryReleaseReadUnavailable(
				'GitHub release inspection is rate limited.',
				502,
				null,
				new ProviderFailure( 'rate_limited', retry_after: $this->clamped_retry_after( $result ), source_code: 'release_updater.rate_limited' )
			);
		}
		if ( $this->read_unavailable( $result, 'inspect' ) ) {
			throw new RepositoryReleaseReadUnavailable( 'GitHub release inspection access is unavailable.', 502 );
		}
		if ( ! $this->success( $result, 'release_inspected', 'complete' ) || ! is_array( $result['value'] ) ) {
			if ( $this->failure( $result, 'inspect', 'filesystem_unsupported' ) ) {
				$this->filesystem_unsupported( 'inspection' );
			}
			if ( $this->failure( $result, 'inspect', 'repository_identity_changed' ) ) {
				$this->repository_identity_changed( 'inspection' );
			}
			if ( $this->failure( $result, 'inspect', 'invalid_release' ) ) {
				throw RepositoryReleaseInspectionRejected::invalid_release();
			}
			if ( $this->failure( $result, 'inspect', 'package_incompatible' ) ) {
				$detail = $this->rejection_detail( $rejection );
				throw RepositoryReleaseInspectionRejected::incompatible(
					$detail,
					$this->incompatible_release_failure( $detail )
				);
			}
			if ( $this->failure( $result, 'inspect', 'release_unavailable' ) || $this->failure( $result, 'inspect', 'release_changed' ) ) {
				// A deleted or changed release is no longer the selected release, as at acquisition.
				throw RepositoryReleaseInspectionRejected::invalid_release();
			}
			throw new RuntimeException( 'GitHub could not inspect the selected release.', 502 );
		}
		try {
			$maximum_artifact_bytes = $this->maximum_artifact_bytes();
			$facts                  = $result['value'];
			if ( ! hash_equals( $provider_release_id, $facts['release_identity'] ?? '' )
				|| ! hash_equals( $tag, $facts['tag'] ?? '' )
				|| ! hash_equals( $package_type, $facts['target_type'] ?? '' )
				|| ! hash_equals( $channel, $facts['channel'] ?? '' )
				|| ! hash_equals( $this->expected_update_uri( $repository ), $facts['canonical_update_uri'] ?? '' )
				|| ! hash_equals( $repository->locator, $facts['repository_locator'] ?? '' )
				|| ( null !== $maximum_artifact_bytes && ( $facts['maximum_artifact_bytes'] ?? null ) !== $maximum_artifact_bytes ) ) {
				throw new RuntimeException();
			}
			$actual_repository_id = $facts['repository_identity'] ?? null;
			if ( ! is_string( $actual_repository_id ) || ! $this->bounded_opaque_value( $actual_repository_id, 191 ) ) {
				throw new RuntimeException();
			}
			[ $artifact_identity, $artifact_sha256 ]         = $this->artifact_evidence( $facts );
			[ $publication_immutable, $provenance_verified ] = $this->immutability_evidence( $facts );
			$inspection                                      = new RepositoryReleaseInspection(
				$facts['release_identity'],
				$facts['tag'],
				$facts['version'],
				$facts['commit_identity'],
				$facts['package_root'],
				$facts['main_file'],
				$facts['fingerprint'],
				$artifact_identity,
				$artifact_sha256,
				$publication_immutable,
				$provenance_verified
			);
			if ( ! hash_equals( (string) $repository->provider_repository_id, $actual_repository_id ) ) {
				$this->repository_identity_changed( 'inspection' );
			}
			return $inspection;
		} catch ( RepositoryReleaseReadUnavailable $failure ) {
			throw $failure;
		} catch ( \Throwable ) {
			throw new RuntimeException( 'GitHub returned invalid release inspection evidence.', 502 );
		}
	}

	/**
	 * Acquire a previously inspected GitHub release matching an exact v2 fingerprint.
	 *
	 * Shares the same rejection, rate-limit, cleanup, and local credential contract as
	 * `acquire_release_one_shot()`.
	 *
	 * @throws InvalidArgumentException             When repository identity configuration is missing.
	 * @throws RepositoryReleaseAcquisitionRejected When the release is invalid, changed, incompatible, or temporary artifact cleanup fails.
	 * @throws RepositoryReleaseReadUnavailable     When the filesystem is unsupported, repository identity changed, local credentials fail, or the read is rate-limited/unavailable.
	 * @throws RuntimeException                     When the operation guard aborts, the registrar/source is incompatible, or acquisition evidence is invalid.
	 */
	public function acquire_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact {
		if ( ! $this->bounded_opaque_value( $provider_release_id, 191 )
			|| ! $this->bounded_opaque_value( $tag, 100 )
			|| 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) {
			throw RepositoryReleaseAcquisitionRejected::invalid_release();
		}

		return $this->acquire_release_envelope(
			$package_type,
			$repository,
			$provider_release_id,
			$tag,
			$channel,
			$expected_fingerprint
		)->artifact;
	}

	/**
	 * Inspect and acquire one GitHub release in a single download pass.
	 *
	 * @throws InvalidArgumentException             When repository identity configuration is missing.
	 * @throws RepositoryReleaseAcquisitionRejected When the release is invalid, changed, incompatible, or temporary artifact cleanup fails.
	 * @throws RepositoryReleaseReadUnavailable     When the filesystem is unsupported, repository identity changed, local credentials fail, or the read is rate-limited/unavailable.
	 * @throws RuntimeException                     When the operation guard aborts, the registrar/source is incompatible, or acquisition evidence is invalid.
	 */
	public function acquire_release_one_shot(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseOneShotAcquisition {
		if ( ! $this->bounded_opaque_value( $provider_release_id, 191 )
			|| ! $this->bounded_opaque_value( $tag, 100 ) ) {
			throw RepositoryReleaseAcquisitionRejected::invalid_release();
		}

		return $this->acquire_release_envelope(
			$package_type,
			$repository,
			$provider_release_id,
			$tag,
			$channel,
			null
		);
	}

	/**
	 * Shared release acquisition flow for two-step and one-shot acquisition so both paths
	 * preserve identical operation-guard, rejection-reason, rate-limit, and cleanup behavior.
	 */
	private function acquire_release_envelope(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel,
		?string $expected_fingerprint
	): RepositoryReleaseOneShotAcquisition {
		$this->assert_operation?->__invoke();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported( 'acquisition' );
		}

		$credential_failure = null;
		$source             = $this->release_source( $package_type, $repository, $channel, true, $credential_failure );
		if ( ! is_callable( array( $source, 'acquire' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->acquire( $provider_release_id, $tag, $expected_fingerprint ),
			'GitHub release acquisition is unavailable.'
		);
		$this->assert_operation_for_acquisition( $result );
		if ( $this->failure( $this->without_rejection( $result )[0], 'acquire', 'invalid_configuration' ) ) {
			// An older updater runtime rejects the opt-in; acquire again without it.
			$credential_failure = null;
			$source             = $this->release_source( $package_type, $repository, $channel, false, $credential_failure );
			if ( ! is_callable( array( $source, 'acquire' ) ) ) {
				throw new RuntimeException( 'The public release source is incompatible.' );
			}
			$result = $this->invoke_release_source(
				static fn (): mixed => $source->acquire( $provider_release_id, $tag, $expected_fingerprint ),
				'GitHub release acquisition is unavailable.'
			);
			$this->assert_operation_for_acquisition( $result );
		}
		[ $result, $rejection ] = $this->without_rejection( $result );
		if ( is_array( $result ) && 'failed' === ( $result['cleanup_status'] ?? null ) ) {
			throw RepositoryReleaseAcquisitionRejected::cleanup_failed();
		}
		if ( null !== $credential_failure && $this->failure( $result, 'acquire', 'credential_unavailable' ) ) {
			$this->release_credential_unavailable( $credential_failure );
		}
		if ( $this->failure( $result, 'acquire', 'rate_limited' ) ) {
			throw new RepositoryReleaseReadUnavailable(
				'GitHub release acquisition is rate limited.',
				502,
				null,
				new ProviderFailure( 'rate_limited', retry_after: $this->clamped_retry_after( $result ), source_code: 'release_updater.rate_limited' )
			);
		}
		if ( $this->read_unavailable( $result, 'acquire' ) ) {
			throw new RepositoryReleaseReadUnavailable( 'GitHub release acquisition access is unavailable.', 502 );
		}
		if ( ! $this->success( $result, 'release_acquired', 'retained' )
			|| ! is_array( $result['value'] ?? null )
			|| 2 !== count( $result['value'] )
			|| array_diff( array_keys( $result['value'] ), array( 'inspection', 'artifact' ) ) !== array()
			|| ! is_array( $result['value']['inspection'] ?? null )
			|| ! is_object( $result['value']['artifact'] ?? null ) ) {
			if ( ! $this->discard_rejected_artifact( $result ) ) {
				throw RepositoryReleaseAcquisitionRejected::cleanup_failed();
			}
			if ( $this->failure( $result, 'acquire', 'filesystem_unsupported' ) ) {
				$this->filesystem_unsupported( 'acquisition' );
			}
			if ( $this->failure( $result, 'acquire', 'repository_identity_changed' ) ) {
				$this->repository_identity_changed( 'acquisition' );
			}
			if ( $this->failure( $result, 'acquire', 'package_incompatible' ) ) {
				if ( 'tag_mismatch' === $this->rejection_reason( $rejection ) ) {
					throw RepositoryReleaseAcquisitionRejected::changed();
				}
				$detail = $this->rejection_detail( $rejection );
				throw RepositoryReleaseAcquisitionRejected::incompatible(
					$detail,
					$this->incompatible_release_failure( $detail )
				);
			}
			if ( $this->failure( $result, 'acquire', 'release_changed' ) ) {
				throw RepositoryReleaseAcquisitionRejected::changed();
			}
			if ( $this->failure( $result, 'acquire', 'invalid_release' )
				|| $this->failure( $result, 'acquire', 'release_unavailable' ) ) {
				throw RepositoryReleaseAcquisitionRejected::invalid_release();
			}
			throw new RuntimeException( 'GitHub could not acquire the selected release.', 502 );
		}

		return $this->validate_acquisition_evidence(
			$package_type,
			$repository,
			$provider_release_id,
			$tag,
			$channel,
			$expected_fingerprint,
			$result['value']
		);
	}

	/** @param array<array-key, mixed> $value */
	private function validate_acquisition_evidence(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel,
		?string $expected_fingerprint,
		array $value
	): RepositoryReleaseOneShotAcquisition {
		try {
			$maximum_artifact_bytes = $this->maximum_artifact_bytes();
			$facts                  = $value['inspection'];
			if ( ! is_array( $facts )
				|| ! is_string( $facts['release_identity'] ?? null ) || ! hash_equals( $provider_release_id, $facts['release_identity'] )
				|| ! is_string( $facts['tag'] ?? null ) || ! hash_equals( $tag, $facts['tag'] )
				|| ! is_string( $facts['target_type'] ?? null ) || ! hash_equals( $package_type, $facts['target_type'] )
				|| ! is_string( $facts['fingerprint'] ?? null )
				|| ( null === $expected_fingerprint
					? 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $facts['fingerprint'] )
					: ! hash_equals( $expected_fingerprint, $facts['fingerprint'] ) )
				|| ! is_string( $facts['channel'] ?? null ) || ! hash_equals( $channel, $facts['channel'] )
				|| ! is_string( $facts['canonical_update_uri'] ?? null ) || ! hash_equals( $this->expected_update_uri( $repository ), $facts['canonical_update_uri'] )
				|| ! is_string( $facts['repository_locator'] ?? null ) || ! hash_equals( $repository->locator, $facts['repository_locator'] )
				|| ( null !== $maximum_artifact_bytes && ( $facts['maximum_artifact_bytes'] ?? null ) !== $maximum_artifact_bytes ) ) {
				throw new RuntimeException();
			}
			$actual_repository_id = $facts['repository_identity'] ?? null;
			if ( ! is_string( $actual_repository_id ) || ! $this->bounded_opaque_value( $actual_repository_id, 191 )
				|| ! is_string( $facts['version'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $facts['version'] )
				|| ! is_string( $facts['commit_identity'] ?? null )
				|| ! $this->bounded_opaque_value( $facts['commit_identity'], 191 )
				|| ! is_string( $facts['package_root'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $facts['package_root'] )
				|| ! is_string( $facts['main_file'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $facts['main_file'] )
				|| ! is_int( $facts['artifact_size'] ?? null )
				|| ! is_int( $facts['maximum_artifact_bytes'] ?? null )
				|| $facts['artifact_size'] < 1
				|| $facts['maximum_artifact_bytes'] < $facts['artifact_size']
				|| ! is_string( $facts['artifact_sha256'] ?? null )
				|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $facts['artifact_sha256'] )
				|| ! is_object( $value['artifact'] ?? null )
				|| ! method_exists( $value['artifact'], 'inspect' )
				|| ! method_exists( $value['artifact'], 'discard' ) ) {
				throw new RuntimeException();
			}
			[ $artifact_identity, $artifact_sha256 ]         = $this->artifact_evidence( $facts );
			[ $publication_immutable, $provenance_verified ] = $this->immutability_evidence( $facts );
			$inspection                                      = new RepositoryReleaseInspection(
				$facts['release_identity'],
				$facts['tag'],
				$facts['version'],
				$facts['commit_identity'],
				$facts['package_root'],
				$facts['main_file'],
				$facts['fingerprint'],
				$artifact_identity,
				$artifact_sha256,
				$publication_immutable,
				$provenance_verified
			);
			if ( ! hash_equals( (string) $repository->provider_repository_id, $actual_repository_id ) ) {
				$this->repository_identity_changed( 'acquisition' );
			}

			return new RepositoryReleaseOneShotAcquisition(
				$inspection,
				new GitHubReleaseArtifact(
					$value['artifact'],
					$facts['version'],
					$facts['commit_identity'],
					$facts['package_root'],
					$facts['main_file'],
					$facts['artifact_size'],
					$facts['maximum_artifact_bytes'],
					$facts['artifact_sha256']
				)
			);
		} catch ( \Throwable $failure ) {
			try {
				$artifact       = $value['artifact'] ?? null;
				$cleanup_failed = ! is_object( $artifact ) || ! is_callable( array( $artifact, 'discard' ) ) || ! $artifact->discard();
			} catch ( \Throwable ) {
				$cleanup_failed = true;
			}
			if ( $cleanup_failed ) {
				throw RepositoryReleaseAcquisitionRejected::cleanup_failed();
			}
			if ( $failure instanceof RepositoryReleaseReadUnavailable ) {
				throw $failure;
			}
			throw new RuntimeException( 'GitHub returned invalid release acquisition evidence.', 502 );
		}
	}

	public function upsert(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id,
		#[\SensitiveParameter] string $signing_secret
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->upsert( $repository_id, $repository, $callback_url, $credential['secret'], $signing_secret, $credential['kind'] );
	}

	public function check(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->check( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	public function ping(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->ping( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	public function delete(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->delete( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	/**
	 * Resolve a saved GitHub credential for webhook management without throwing pre-HTTP
	 * exceptions that Core would classify as ambiguous remote outcomes.
	 *
	 * @return RepositoryWebhookOperationResult|array{secret:string,kind:?string}
	 */
	private function webhook_credential( ?string $credential_profile_id ): RepositoryWebhookOperationResult|array {
		$credential_profile_id = null === $credential_profile_id ? null : trim( $credential_profile_id );
		if ( null === $credential_profile_id || '' === $credential_profile_id ) {
			return $this->pre_http_webhook_failure( 'invalid_token', 'Choose a saved GitHub credential.' );
		}

		$this->assert_operation?->__invoke();
		try {
			$material = $this->credentials->credential_material( $credential_profile_id );
		} catch ( \Throwable ) {
			$this->assert_operation?->__invoke();
			return $this->pre_http_webhook_failure(
				'credential_store_unavailable',
				'Booster could not read the saved GitHub credential. Nothing was changed on GitHub.'
			);
		}
		$this->assert_operation?->__invoke();

		$secret = is_array( $material ) && is_string( $material['secret'] ?? null ) ? trim( $material['secret'] ) : '';
		if ( '' === $secret ) {
			return $this->pre_http_webhook_failure(
				null === $material ? 'credential_missing' : 'credential_format_invalid',
				'The selected GitHub credential is unavailable. Nothing was changed on GitHub.'
			);
		}

		$kind = is_string( $material['kind'] ?? null ) ? strtolower( trim( $material['kind'] ) ) : null;
		if ( ! in_array( $kind, array( 'classic', 'fine-grained' ), true ) ) {
			$kind = null;
		}

		return array(
			'secret' => $secret,
			'kind'   => $kind,
		);
	}

	private function pre_http_webhook_failure( string $code, string $remediation ): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult(
			'failed',
			$code,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
			null,
			array(
				'endpoint'     => 'unknown',
				'events'       => 'unknown',
				'content_type' => 'unknown',
				'active'       => 'unknown',
			),
			'unknown',
			$remediation
		);
	}

	private function credential( ?string $credential_profile_id ): string {
		$credential_profile_id = null === $credential_profile_id ? null : trim( $credential_profile_id );
		if ( null === $credential_profile_id || '' === $credential_profile_id ) {
			throw new RuntimeException( 'Choose a saved GitHub credential.', 400 );
		}

		$this->assert_operation?->__invoke();
		$material = $this->credentials->credential_material( $credential_profile_id );
		$this->assert_operation?->__invoke();
		$secret = is_array( $material ) && is_string( $material['secret'] ?? null ) ? trim( $material['secret'] ) : '';
		if ( '' === $secret ) {
			throw new RuntimeException( 'The selected GitHub credential is unavailable.', 400 );
		}

		return $secret;
	}

	private function assert_repository_id( string $repository_id ): void {
		if ( '' === trim( $repository_id ) || strlen( $repository_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository_id ) ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
	}

	/**
	 * @param array<array-key, mixed> $facts
	 * @return array{0: string, 1: string}
	 */
	private function artifact_evidence( array $facts ): array {
		$identity = $facts['artifact_identity'] ?? '';
		$sha256   = $facts['artifact_sha256'] ?? '';
		if ( ! is_string( $identity ) || ! is_string( $sha256 )
			|| ( '' !== $sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $sha256 ) ) ) {
			throw new RuntimeException( 'GitHub returned invalid release artifact evidence.', 502 );
		}

		return array( $identity, $sha256 );
	}

	/**
	 * @param array<array-key, mixed> $facts
	 * @return array{0: ?bool, 1: ?bool}
	 */
	private function immutability_evidence( array $facts ): array {
		if ( ! array_key_exists( 'assurance_facts', $facts ) ) {
			return array( null, null );
		}
		$assurance = $facts['assurance_facts'];
		if ( ! is_array( $assurance )
			|| ( array_key_exists( 'publication_immutable', $assurance ) && ! is_bool( $assurance['publication_immutable'] ) )
			|| ( array_key_exists( 'provenance_verified', $assurance ) && ! is_bool( $assurance['provenance_verified'] ) ) ) {
			throw new RuntimeException( 'GitHub returned invalid release assurance evidence.', 502 );
		}

		return array(
			$assurance['publication_immutable'] ?? null,
			$assurance['provenance_verified'] ?? null,
		);
	}

	private function is_valid_repository_locator( string $locator ): bool {
		return GitHubRepositoryIdentity::is_valid_repository( $locator );
	}

	private function encode_repository_name( string $full_name ): string {
		$encoded = GitHubRepositoryIdentity::encode_repository( $full_name );
		if ( null === $encoded ) {
			throw new RuntimeException( 'GitHub repository names must use the owner/repository form.' );
		}

		return $encoded;
	}

	private function archive_authorizer( RepositoryReference $repository ): ?Closure {
		if ( ! $repository->private && null === $repository->credential_id ) {
			return null;
		}

		$credential_id = $repository->credential_id;
		$this->assert_operation?->__invoke();
		$credential = $this->credentials->credential_material( $credential_id );
		$this->assert_operation?->__invoke();
		$token = is_array( $credential ) ? ( $credential['secret'] ?? '' ) : '';

		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			if ( null !== $credential_id ) {
				throw new RuntimeException( 'The selected GitHub credential is not configured.' );
			}

			throw new RuntimeException( 'RAN_BOOSTER_GITHUB_TOKEN or the Booster secrets file is not configured.' );
		}

		$resolved_id = $credential['id'] ?? null;
		if ( null !== $this->assert_operation ) {
			if ( ! is_string( $resolved_id ) || '' === $resolved_id ) {
				throw new RuntimeException( 'The selected GitHub credential identity is unavailable.' );
			}

			return function ( array $arguments ) use ( $resolved_id ): array {
				$this->assert_operation?->__invoke();
				$arguments['headers']['Authorization'] = 'Bearer ' . $this->credential( $resolved_id );

				return $arguments;
			};
		}

		$authorization = 'Bearer ' . trim( $token );
		return static function ( array $arguments ) use ( $authorization ): array {
			$arguments['headers']['Authorization'] = $authorization;

			return $arguments;
		};
	}

	private function release_access_token( RepositoryReference $repository, ?string &$credential_failure = null ): ?Closure {
		if ( ! $repository->private && null === $repository->credential_id ) {
			return null;
		}

		$resolved_id = $repository->credential_id;
		return function () use ( &$resolved_id, &$credential_failure ): string {
			$this->assert_operation?->__invoke();
			try {
				$credential = $this->credentials->credential_material( $resolved_id );
			} catch ( \Throwable ) {
				$this->assert_operation?->__invoke();
				$credential_failure = 'credential_store_unavailable';
				$this->release_credential_unavailable( 'credential_store_unavailable' );
			}
			$this->assert_operation?->__invoke();
			if ( null !== $this->assert_operation ) {
				$id = $credential['id'] ?? null;
				if ( ! is_string( $id ) || '' === $id || ( null !== $resolved_id && $resolved_id !== $id ) ) {
					$credential_failure = null === $credential ? 'credential_missing' : 'credential_format_invalid';
					$this->release_credential_unavailable( $credential_failure );
				}
				$resolved_id = $id;
			}
			$token = is_array( $credential ) ? ( $credential['secret'] ?? null ) : null;
			if ( ! is_string( $token ) || '' === trim( $token ) ) {
				$credential_failure = null === $credential ? 'credential_missing' : 'credential_format_invalid';
				$this->release_credential_unavailable( $credential_failure );
			}

			$trimmed = trim( $token );
			if ( strlen( $trimmed ) > 512 || 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $trimmed ) ) {
				$credential_failure = 'credential_format_invalid';
				$this->release_credential_unavailable( 'credential_format_invalid' );
			}

			return $trimmed;
		};
	}

	private function release_source( string $package_type, RepositoryReference $repository, string $channel, bool $rejection_reasons = false, ?string &$credential_failure = null ): object {
		$repository_id = $repository->provider_repository_id;
		if ( null === $repository_id ) {
			throw new InvalidArgumentException( 'The GitHub release service configuration is unavailable.' );
		}
		$arguments              = array( 'github', $package_type, $repository->locator, $repository_id, $channel, $this->release_access_token( $repository, $credential_failure ) );
		$maximum_artifact_bytes = $this->maximum_artifact_bytes();
		if ( null !== $maximum_artifact_bytes ) {
			$arguments[] = $maximum_artifact_bytes;
		}

		if ( ! is_callable( array( $this->registrar, 'releases' ) ) ) {
			throw new RuntimeException( 'The public release registrar is incompatible.' );
		}
		if ( $rejection_reasons ) {
			try {
				return $this->registrar->releases( ...$arguments, rejection_reasons: true );
			} catch ( \Error $error ) {
				if ( \Error::class !== $error::class || 'Unknown named parameter $rejection_reasons' !== $error->getMessage() ) {
					throw $error;
				}
				return $this->registrar->releases( ...$arguments ); // A registrar that predates the opt-in has no such parameter.
			}
		}

		return $this->registrar->releases( ...$arguments );
	}

	/**
	 * Execute one release-source call while preserving operation-guard, configuration,
	 * and credential-store errors instead of collapsing them to untyped HTTP 503.
	 *
	 * @param callable(): mixed $call
	 */
	private function invoke_release_source( callable $call, string $unavailable_message ): mixed {
		try {
			return $call();
		} catch ( \Throwable $exception ) {
			$this->assert_operation?->__invoke();
			if ( $exception instanceof RepositoryReleaseReadUnavailable
				|| $exception instanceof ProviderRequestFailed
				|| $exception instanceof InvalidArgumentException ) {
				throw $exception;
			}
			throw new RuntimeException( $unavailable_message, 503 );
		}
	}

	private function assert_operation_for_acquisition( mixed $result ): void {
		if ( null === $this->assert_operation ) {
			return;
		}
		try {
			( $this->assert_operation )();
		} catch ( \Throwable $abort ) {
			if ( ! $this->discard_rejected_artifact( $result ) ) {
				throw RepositoryReleaseAcquisitionRejected::cleanup_failed();
			}
			throw $abort;
		}
	}

	/**
	 * Surface a provider-known local credential failure as a typed ProviderFailure so
	 * Core does not map it to generic `http_5xx`.
	 */
	private function release_credential_unavailable( string $reason ): never {
		$message = match ( $reason ) {
			'credential_store_unavailable' => 'The selected GitHub credential store is unavailable.',
			'credential_format_invalid'    => 'The selected GitHub credential is invalid.',
			default                        => 'The selected GitHub credential is unavailable.',
		};
		$code = 'credential_store_unavailable' === $reason ? 503 : 401;

		throw new RepositoryReleaseReadUnavailable(
			$message,
			$code,
			null,
			new ProviderFailure( $reason )
		);
	}

	private function incompatible_release_failure( ?string $detail ): ?ProviderFailure {
		return in_array( $detail, array( 'package_asset_missing', 'package_asset_ambiguous' ), true )
			? new ProviderFailure( $detail )
			: null;
	}

	/** @param array<array-key, mixed> $result */
	private function clamped_retry_after( array $result ): ?int {
		$retry_after = $result['retry_after'] ?? null;

		return is_int( $retry_after ) ? min( GitHubHttpClient::MAX_RETRY_AFTER, $retry_after ) : null;
	}

	/**
	 * Splits the opt-in sixth `rejection` key from a six-key inspect envelope.
	 *
	 * A malformed six-key shape is returned unchanged so the strict decoders reject it.
	 *
	 * @return array{0:mixed,1:mixed}
	 */
	private function without_rejection( mixed $result ): array {
		if ( ! is_array( $result ) || 6 !== count( $result ) || ! array_key_exists( 'rejection', $result ) ) {
			return array( $result, null );
		}
		$rejection = $result['rejection'];
		unset( $result['rejection'] );
		if ( null !== $rejection && ( false !== ( $result['ok'] ?? null ) || 'package_incompatible' !== ( $result['code'] ?? null ) ) ) {
			$result['rejection'] = $rejection;
			return array( $result, null );
		}

		return array( $result, $rejection );
	}

	private function rejection_reason( mixed $rejection ): ?string {
		if ( ! is_array( $rejection ) || 2 !== count( $rejection ) || ! is_string( $rejection['reason'] ?? null )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $rejection['reason'] )
			|| ! array_key_exists( 'detail', $rejection )
			|| ( null !== $rejection['detail'] && ( ! is_string( $rejection['detail'] ) || 1 !== preg_match( '/\A[\x20-\x7E]{1,120}\z/D', $rejection['detail'] ) ) ) ) {
			return null;
		}

		return $rejection['reason'];
	}

	/**
	 * Maps a bounded updater rejection reason to an existing Core reason code.
	 *
	 * The updater's free-text detail is deliberately not carried.
	 */
	private function rejection_detail( mixed $rejection ): ?string {
		$reason = $this->rejection_reason( $rejection );
		if ( null === $reason ) {
			return null;
		}

		return match ( $reason ) {
			'tag_not_version' => 'release_version_invalid',
			'no_package_zip' => 'package_asset_missing',
			'multiple_package_zips' => 'package_asset_ambiguous',
			'digest_missing' => 'digest_missing',
			'download_digest_mismatch' => 'download_digest_mismatch',
			'asset_too_large', 'archive_size_limit' => 'package_archive_too_large',
			'download_size_mismatch' => 'package_archive_size_invalid',
			'archive_unreadable' => 'package_archive_unreadable',
			'archive_entry_limit' => 'package_archive_entry_limit',
			'archive_path_unsafe' => 'package_archive_path_unsafe',
			'archive_path_duplicate' => 'package_archive_path_duplicate',
			'archive_root_not_single' => 'package_archive_root_invalid',
			'no_package_header', 'header_name_missing' => 'package_header_missing',
			'package_type_mismatch' => 'package_type_mismatch',
			'header_plugin_ambiguous', 'header_duplicate' => 'package_header_ambiguous',
			'header_invalid' => 'package_header_invalid',
			'header_update_uri_missing' => 'package_update_uri_missing',
			'header_update_uri_mismatch' => 'package_update_uri_invalid',
			'header_version_mismatch' => 'release_version_mismatch',
			'header_requires_php_unmet', 'header_requires_wp_unmet' => 'package_compatibility_invalid',
			default => null,
		};
	}

	private function maximum_artifact_bytes(): ?int {
		$this->assert_operation?->__invoke();
		$maximum = null === $this->maximum_artifact_bytes ? null : ( $this->maximum_artifact_bytes )();
		$this->assert_operation?->__invoke();
		return $maximum;
	}

	/**
	 * A site without a direct filesystem fails every release read the same way until it changes,
	 * so it is reported as a fixed site condition rather than a transient 503.
	 *
	 * @param 'listing'|'inspection'|'acquisition' $operation
	 */
	private function filesystem_unsupported( string $operation ): never {
		throw new RepositoryReleaseReadUnavailable(
			'GitHub release ' . $operation . ' requires a direct filesystem.',
			501,
			null,
			new ProviderFailure( 'site_filesystem_unsupported' )
		);
	}

	/**
	 * Report a live repository identity mismatch without collapsing it into malformed evidence.
	 *
	 * @param 'inspection'|'acquisition' $operation
	 */
	private function repository_identity_changed( string $operation ): never {
		throw new RepositoryReleaseReadUnavailable(
			'The GitHub repository identity changed during release ' . $operation . '.',
			409,
			null,
			new ProviderFailure( 'repository_identity_changed' )
		);
	}

	private function ensure_direct_filesystem(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) ) {
			if ( ! defined( 'ABSPATH' ) ) {
				return false;
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		if ( defined( 'FS_METHOD' ) && 'direct' !== constant( 'FS_METHOD' ) ) {
			return false;
		}
		if ( $wp_filesystem instanceof \WP_Filesystem_Direct ) {
			return true;
		}
		if ( is_object( $wp_filesystem ) || 'direct' !== get_filesystem_method() ) {
			return false;
		}

		// Initialization replaces the global; inspect its current value after the call.
		return WP_Filesystem() && ( $GLOBALS['wp_filesystem'] ?? null ) instanceof \WP_Filesystem_Direct;
	}

	private function success( mixed $result, string $code, string $cleanup_status ): bool {
		return is_array( $result ) && 5 === count( $result )
			&& array_diff( array_keys( $result ), array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ) ) === array()
			&& true === $result['ok'] && $code === $result['code'] && null === $result['retry_after'] && $cleanup_status === $result['cleanup_status'];
	}

	/**
	 * Matches release-updater envelopes that indicate unavailable read access.
	 *
	 * The locked `ran/wp-release-updater` envelope combines remote HTTP 401/403/404
	 * responses into `repository_access_unavailable`; local credential distinctions
	 * (`credential_store_unavailable`, `credential_missing`, `credential_format_invalid`)
	 * are intercepted earlier via `$credential_failure` before reaching this fallback.
	 */
	private function read_unavailable( mixed $result, string $operation ): bool {
		return $this->failure( $result, $operation, 'credential_unavailable' )
			|| $this->failure( $result, $operation, 'repository_access_unavailable' )
			|| $this->failure( $result, $operation, 'rate_limited' );
	}

	private function listing_failure( mixed $result ): void {
		if ( ! is_array( $result ) ) {
			return;
		}
		$code    = $result['code'] ?? null;
		$message = match ( $code ) {
			'invalid_configuration' => 'GitHub release listing configuration is invalid.',
			'invalid_release' => 'The requested GitHub release is invalid.',
			'runtime_not_ready' => 'GitHub release listing runtime is not ready.',
			'runtime_unavailable' => 'GitHub release listing runtime is unavailable.',
			'provider_unavailable' => 'GitHub release provider is unavailable.',
			'filesystem_unsupported' => 'GitHub release listing requires a direct filesystem.',
			'credential_unavailable' => 'GitHub release listing credentials are unavailable.',
			'repository_access_unavailable' => 'GitHub release candidate access is unavailable.',
			'rate_limited' => 'GitHub release listing is rate limited.',
			'release_unavailable' => 'The requested GitHub release is unavailable.',
			'package_incompatible' => 'The GitHub release package is incompatible.',
			'release_changed' => 'The GitHub release changed.',
			'operation_failed' => 'GitHub release candidate listing failed.',
			'cleanup_failed' => 'GitHub release listing cleanup failed.',
			default => null,
		};
		if ( null === $message ) {
			return;
		}
		if ( ! $this->failure( $result, 'list', $code ) ) {
			return;
		}
		if ( 'filesystem_unsupported' === $code ) {
			$this->filesystem_unsupported( 'listing' );
		}
		if ( $this->read_unavailable( $result, 'list' ) ) {
			if ( 'rate_limited' === $code ) {
				throw new RepositoryReleaseReadUnavailable(
					$message,
					502,
					null,
					new ProviderFailure( 'rate_limited', retry_after: $this->clamped_retry_after( $result ), source_code: 'release_updater.' . $code )
				);
			}
			throw new RepositoryReleaseReadUnavailable( $message, 502 );
		}
		throw new RuntimeException( $message, 502 );
	}

	private function failure( mixed $result, string $operation, string $code ): bool {
		if ( ! is_array( $result ) || 5 !== count( $result )
			|| array_diff( array_keys( $result ), array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ) ) !== array()
			|| false !== $result['ok'] || $code !== $result['code'] || null !== $result['value']
			|| ! in_array( $result['cleanup_status'], array( 'not_applicable', 'complete', 'failed' ), true )
			|| ( 'list' === $operation && 'not_applicable' !== $result['cleanup_status'] )
			|| 'failed' === $result['cleanup_status'] ) {
			return false;
		}

		return 'rate_limited' === $code
			? ( null === $result['retry_after'] || ( is_int( $result['retry_after'] ) && 1 <= $result['retry_after'] ) )
			: null === $result['retry_after'];
	}

	private function discard_rejected_artifact( mixed $result ): bool {
		$artifact = is_array( $result ) && is_array( $result['value'] ?? null ) ? $result['value']['artifact'] ?? null : null;
		if ( ! is_object( $artifact ) || ! method_exists( $artifact, 'discard' ) ) {
			return true;
		}
		try {
			return true === $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function bounded_opaque_value( string $value, int $maximum_bytes ): bool {
		return '' !== $value
			&& strlen( $value ) <= $maximum_bytes
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}

<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use LogicException;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;

/** Maps a managed GitHub package onto the selected provider-neutral runtime. */
final class GitHubReleaseNativeTarget implements RepositoryReleaseNativeTarget {

	private ?object $updater = null;

	/** @var (Closure(): string)|null */
	private ?Closure $access_token;

	/** @var (Closure(): int)|null */
	private ?Closure $maximum_artifact_bytes;

	/** @param string|callable|null $access_token */
	public function __construct(
		private object $registrar,
		private string $package_type,
		private string $metadata_file,
		private string $repository,
		private string $provider_repository_id,
		#[\SensitiveParameter] string|callable|null $access_token,
		private string $channel,
		private string $deployment_policy,
		?callable $maximum_artifact_bytes = null
	) {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true )
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )
			|| ! in_array( $deployment_policy, array( 'disabled', 'forced-off', 'manual', 'automatic' ), true ) ) {
			throw new LogicException( 'The GitHub release native target is incompatible.' );
		}
		$this->access_token           = is_string( $access_token )
			? static fn (): string => $access_token
			: ( null === $access_token ? null : Closure::fromCallable( $access_token ) );
		$this->maximum_artifact_bytes = null === $maximum_artifact_bytes ? null : Closure::fromCallable( $maximum_artifact_bytes );
	}

	public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
		return 'github' === $runtime_provider && $this->provider_repository_id === $repository_identity && $this->channel === $channel;
	}

	public function register(): bool {
		try {
			if ( null === $this->updater ) {
				$method    = 'plugin' === $this->package_type ? 'plugin' : 'theme';
				$arguments = array(
					'github',
					$this->metadata_file,
					$this->repository,
					$this->provider_repository_id,
					$this->channel,
					$this->deployment_policy,
					$this->access_token,
				);
				if ( null !== $this->maximum_artifact_bytes ) {
					$arguments[] = ( $this->maximum_artifact_bytes )();
				}
				if ( ! is_callable( array( $this->registrar, $method ) ) ) {
					return false;
				}
				$this->updater = $this->registrar->{$method}( ...$arguments );
			}
			return null !== $this->updater && is_callable( array( $this->updater, 'register' ) ) && true === $this->updater->register();
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		if ( null === $this->updater ) {
			return new RepositoryReleaseNativeTargetStatus( false );
		}
		if ( ! is_callable( array( $this->updater, 'status' ) ) ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}

		try {
			return RepositoryReleaseNativeTargetStatus::from_broker_status(
				$this->updater->status(),
				$this->candidate_code( ... )
			);
		} catch ( \Throwable ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}
	}

	public function refresh(): bool {
		if ( null === $this->updater || ! is_callable( array( $this->updater, 'refresh' ) ) ) {
			return false;
		}

		try {
			return true === $this->updater->refresh();
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function candidate_code( string $value ): string {
		return match ( $value ) {
			'archive_identity_verified' => 'release_identity_verified',
			'archive_version_mismatch' => 'release_version_mismatch',
			'archive_header_missing' => 'package_header_missing',
			'archive_header_duplicate' => 'package_header_ambiguous',
			'archive_metadata_identity_mismatch' => 'package_header_invalid',
			'archive_unreadable', 'archive_entry_unreadable', 'archive_header_unreadable' => 'package_archive_unreadable',
			'archive_zip_extension_unavailable' => 'package_zip_extension_unavailable',
			'archive_size_limit' => 'package_archive_too_large',
			'archive_path_unsafe', 'archive_file_identity_mismatch', 'archive_target_policy_invalid' => 'package_archive_path_unsafe',
			'archive_path_duplicate' => 'package_archive_path_duplicate',
			'archive_root_mismatch' => 'package_archive_root_invalid',
			'archive_entry_limit' => 'package_archive_entry_limit',
			'archive_update_uri_mismatch' => 'package_update_uri_invalid',
			'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' => 'package_compatibility_invalid',
			'digest_missing' => 'digest_missing',
			default => 'github_updater_release_incompatible',
		};
	}
}

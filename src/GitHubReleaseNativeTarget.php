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

	private string $last_failure_code = '';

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
		$this->last_failure_code = '';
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
					$this->last_failure_code = 'github_updater_registrar_incompatible';
					return false;
				}
				$updater = $this->registrar->{$method}( ...$arguments );
				if ( ! is_object( $updater ) ) {
					$this->last_failure_code = 'github_updater_handle_incompatible';
					return false;
				}
				$this->updater = $updater;
			}
			if ( ! is_callable( array( $this->updater, 'register' ) ) ) {
				$this->last_failure_code = 'github_updater_handle_incompatible';
				return false;
			}
			if ( true !== $this->updater->register() ) {
				$this->last_failure_code = 'github_updater_registration_declined';
				return false;
			}
			return true;
		} catch ( \Throwable ) {
			$this->last_failure_code = 'github_updater_registration_failed';
			return false;
		}
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		if ( null === $this->updater ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: $this->last_failure_code );
		}
		if ( ! is_callable( array( $this->updater, 'status' ) ) ) {
			return new RepositoryReleaseNativeTargetStatus(
				false,
				failure_code: '' !== $this->last_failure_code ? $this->last_failure_code : 'github_updater_status_unavailable'
			);
		}

		try {
			$outer = $this->updater->status();
		} catch ( \Throwable ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}

		if ( ! is_array( $outer ) || 5 !== count( $outer )
			|| array_diff( array_keys( $outer ), array( 'state', 'declaration_accepted', 'hooks_registered', 'code', 'native' ) ) !== array() ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_incompatible' );
		}
		if ( 'active' !== $outer['state']
			|| true !== $outer['declaration_accepted']
			|| true !== $outer['hooks_registered']
			|| 'target_active' !== $outer['code'] ) {
			if ( 'inactive' === $outer['state'] ) {
				$code = $this->status_code( $outer['code'] );

				return new RepositoryReleaseNativeTargetStatus(
					false,
					failure_code: '' === $code
						? ( '' !== $this->last_failure_code ? $this->last_failure_code : 'github_updater_status_incompatible' )
						: 'github_updater_' . substr( $code, 0, 48 )
				);
			}

			return new RepositoryReleaseNativeTargetStatus( false, failure_code: $this->last_failure_code );
		}
		$status        = $outer['native'];
		$expected_keys = is_array( $status )
			? 10
				+ ( array_key_exists( 'last_native_outcome', $status ) ? 1 : 0 )
				+ ( array_key_exists( 'next_check', $status ) ? 1 : 0 )
			: 0;
		if ( ! is_array( $status )
			|| count( $status ) !== $expected_keys
			|| array_diff(
				array_keys( $status ),
				array(
					'candidate_header_version',
					'candidate_tag',
					'candidate_validation_code',
					'candidate_version',
					'failure_code',
					'installed_version',
					'last_check',
					'last_native_outcome',
					'next_check',
					'offered_release_identity',
					'offered_version',
					'relationship',
				)
			) !== array()
			|| ! $this->valid_updater_status( $status ) ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_incompatible' );
		}

		$candidate_code           = $this->candidate_code( $status['candidate_validation_code'] );
		$candidate_tag            = $this->status_text( $status['candidate_tag'], 100 );
		$candidate_version        = $this->status_version( $status['candidate_version'] );
		$candidate_header_version = $this->status_version( $status['candidate_header_version'] );
		$release_id               = $this->status_text( $status['offered_release_identity'], 191 );
		if ( '' !== $release_id && null === $status['candidate_validation_code'] ) {
			if ( '' === $candidate_tag || $candidate_version !== $status['offered_version']
				|| null !== $status['candidate_header_version'] || 'newer' !== $status['relationship'] ) {
				return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_incompatible' );
			}
			// The host reserves this field for the identity of an inspected archive.
			$release_id = '';
		}
		if ( '' === $candidate_code || '' === $candidate_tag || '' === $candidate_version ) {
			$candidate_code           = '';
			$candidate_tag            = '';
			$candidate_version        = '';
			$candidate_header_version = '';
		}
		$failure_code = $this->status_code( $status['failure_code'] );
		$next_check   = array_key_exists( 'next_check', $status ) && is_int( $status['next_check'] ) && 0 < $status['next_check']
			? $status['next_check']
			: null;

		try {
			return new RepositoryReleaseNativeTargetStatus(
				true,
				$this->status_version( $status['offered_version'] ),
				$this->status_relationship( $status['relationship'] ),
				is_int( $status['last_check'] ) && 0 < $status['last_check'] ? $status['last_check'] : null,
				$next_check,
				'' !== $failure_code ? $failure_code : $this->last_failure_code,
				$candidate_code,
				$candidate_tag,
				$candidate_version,
				$candidate_header_version,
				$release_id
			);
		} catch ( \Throwable ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_incompatible' );
		}
	}

	public function refresh(): bool {
		if ( null === $this->updater ) {
			$this->last_failure_code = 'github_updater_not_registered';
			return false;
		}
		if ( ! is_callable( array( $this->updater, 'refresh' ) ) ) {
			$this->last_failure_code = 'github_updater_refresh_unsupported';
			return false;
		}

		$this->last_failure_code = '';
		try {
			if ( true !== $this->updater->refresh() ) {
				$this->last_failure_code = 'github_updater_refresh_declined';
				return false;
			}
			return true;
		} catch ( \Throwable ) {
			$this->last_failure_code = 'github_updater_refresh_failed';
			return false;
		}
	}

	private function candidate_code( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		return match ( $value ) {
			'archive_identity_verified' => 'release_identity_verified',
			'archive_version_mismatch' => 'release_version_mismatch',
			'archive_header_missing' => 'package_header_missing',
			'archive_header_duplicate' => 'package_header_ambiguous',
			'archive_metadata_identity_mismatch' => 'package_header_invalid',
			'archive_unreadable' => 'package_archive_unreadable',
			'archive_entry_unreadable' => 'package_archive_entry_unreadable',
			'archive_header_unreadable' => 'package_archive_header_unreadable',
			'archive_zip_extension_unavailable' => 'package_zip_extension_unavailable',
			'archive_size_limit' => 'package_archive_too_large',
			'archive_path_unsafe' => 'package_archive_path_unsafe',
			'archive_file_identity_mismatch' => 'package_archive_file_identity_mismatch',
			'archive_target_policy_invalid' => 'package_archive_target_policy_invalid',
			'archive_path_duplicate' => 'package_archive_path_duplicate',
			'archive_root_mismatch', 'archive_root_not_single' => 'package_archive_root_invalid',
			'archive_entry_limit' => 'package_archive_entry_limit',
			'archive_update_uri_mismatch' => 'package_update_uri_invalid',
			'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' => 'package_compatibility_invalid',
			'archive_changed_before_extraction' => 'archive_changed_before_extraction',
			'digest_missing' => 'digest_missing',
			'candidate_not_newer',
			'candidate_admission_rejected',
			'candidate_descriptor_mismatch',
			'candidate_inspection_failed',
			'candidate_invalid',
			'candidate_list_invalid',
			'candidate_validation_failed',
			'release_list_failed' => 'github_updater_release_incompatible',
			default => 'github_updater_candidate_unknown',
		};
	}

	/** @param array<string, mixed> $status */
	private function valid_updater_status( array $status ): bool {
		return ( null === $status['candidate_tag'] || '' !== $this->status_text( $status['candidate_tag'], 100 ) )
			&& ( null === $status['candidate_validation_code'] || '' !== $this->status_code( $status['candidate_validation_code'] ) )
			&& ( null === $status['candidate_version'] || '' !== $this->status_version( $status['candidate_version'] ) )
			&& ( null === $status['candidate_header_version'] || '' !== $this->status_version( $status['candidate_header_version'] ) )
			&& ( null === $status['failure_code'] || '' !== $this->status_code( $status['failure_code'] ) )
			&& ( null === $status['installed_version'] || '' !== $this->status_version( $status['installed_version'] ) )
			&& ( null === $status['last_check'] || ( is_int( $status['last_check'] ) && 0 < $status['last_check'] ) )
			&& ( ! array_key_exists( 'last_native_outcome', $status ) || null === $status['last_native_outcome'] || is_array( $status['last_native_outcome'] ) )
			&& ( ! array_key_exists( 'next_check', $status ) || null === $status['next_check'] || ( is_int( $status['next_check'] ) && 0 < $status['next_check'] ) )
			&& ( null === $status['offered_version'] || '' !== $this->status_version( $status['offered_version'] ) )
			&& ( null === $status['offered_release_identity'] || '' !== $this->status_text( $status['offered_release_identity'], 191 ) )
			&& ( ( null === $status['offered_version'] ) === ( null === $status['offered_release_identity'] ) )
			&& ( null === $status['relationship'] || '' !== $this->status_relationship( $status['relationship'] ) );
	}

	private function status_code( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $value ) ? $value : '';
	}

	private function status_relationship( mixed $value ): string {
		return is_string( $value ) && in_array( $value, array( 'newer', 'same', 'older', 'invalid' ), true ) ? $value : '';
	}

	private function status_text( mixed $value, int $maximum_length ): string {
		return is_string( $value ) && strlen( $value ) <= $maximum_length && 0 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ? $value : '';
	}

	private function status_version( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $value ) ? $value : '';
	}
}

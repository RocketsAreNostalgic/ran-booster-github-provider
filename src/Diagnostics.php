<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderDiagnosticBudgetExceeded;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RuntimeException;

/**
 * GitHub credential and repository reachability diagnostics for Core troubleshooting.
 */
final readonly class Diagnostics implements ProviderDiagnostics {

	public function __construct( private RepositoryBrowser $browser ) {
	}

	public function diagnose( ProviderDiagnosticRequest $request ): array {
		return array(
			$this->credential_result( $request ),
			$this->repository_result( $request ),
		);
	}

	private function credential_result( ProviderDiagnosticRequest $request ): ProviderDiagnosticResult {
		$credential_id = $request->get_credential_id();
		if ( null === $credential_id ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::NOT_CONFIGURED,
				'gh.credential.not_configured',
				'No GitHub credential was selected.',
				'Select a credential to verify access to private repositories.'
			);
		}

		try {
			$result = $this->browser->validate_credential( $credential_id, $request->claim_remote_call() );
		} catch ( ProviderDiagnosticBudgetExceeded ) {
			return $this->budget_result( 'gh.credential.budget_exhausted' );
		} catch ( \Throwable $exception ) {
			return $this->unavailable_result( 'gh.credential.unavailable', 'GitHub credential validation could not be completed.', $exception );
		}

		if ( $result->is_valid() ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::PASSED,
				'gh.credential.valid',
				'GitHub accepted the selected credential.',
				'No action is needed.'
			);
		}

		$carried_failure = null !== $result->failure ? new ProviderRequestFailed( $result->failure ) : null;
		if ( CredentialValidationResult::RATE_LIMITED === $result->reason ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'gh.credential.rate_limited',
				'GitHub rate-limited credential validation.',
				'Try the check again after the rate limit resets.',
				$carried_failure
			);
		}

		if ( 'credential_store_unavailable' === $result->failure?->reason ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'gh.credential.store_unavailable',
				'Booster could not read the saved GitHub credential.',
				'Check the credential sidecar and try again.',
				$carried_failure
			);
		}

		if ( in_array( $result->reason, array( CredentialValidationResult::UNAVAILABLE, CredentialValidationResult::INVALID_RESPONSE ), true ) ) {
			return $this->unavailable_result( 'gh.credential.unavailable', 'GitHub credential validation could not be completed.', $carried_failure );
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::FAILED,
			'gh.credential.invalid',
			'GitHub did not accept the selected credential.',
			'Check the token, repository access, organisation approval, and expiry.',
			$carried_failure
		);
	}

	private function repository_result( ProviderDiagnosticRequest $request ): ProviderDiagnosticResult {
		$repository = $request->get_repository();
		if ( null === $repository ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::NOT_CONFIGURED,
				'gh.repository.not_configured',
				'No GitHub repository was selected for the reachability check.',
				'Select a repository to verify its visibility and scope.'
			);
		}

		try {
			$this->browser->repository( $repository, $request->get_credential_id(), $request->claim_remote_call(), 65536 );
		} catch ( ProviderDiagnosticBudgetExceeded ) {
			return $this->budget_result( 'gh.repository.budget_exhausted' );
		} catch ( RuntimeException $exception ) {
			return $this->repository_failure( $exception );
		} catch ( \Throwable $exception ) {
			return $this->unavailable_result( 'gh.repository.unavailable', 'GitHub repository access could not be completed.', $exception );
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'gh.repository.reachable',
			'GitHub returned the selected repository.',
			'No action is needed.'
		);
	}

	private function repository_failure( RuntimeException $exception ): ProviderDiagnosticResult {
		$code    = $exception->getCode();
		$failure = ProviderFailure::carried( $exception );
		if ( in_array( $failure?->reason, array( 'credential_missing', 'credential_format_invalid', 'credential_store_unavailable' ), true ) ) {
			$store_unavailable = 'credential_store_unavailable' === $failure->reason;
			return new ProviderDiagnosticResult(
				$store_unavailable ? ProviderDiagnosticResult::WARNING : ProviderDiagnosticResult::FAILED,
				'gh.repository.credential_unavailable',
				'The saved GitHub credential is not available for this check.',
				$store_unavailable
					? 'Check the credential sidecar and try again.'
					: 'Select a saved credential and check its configuration.',
				$exception
			);
		}
		if ( in_array( $failure?->reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			$code = 429;
		}
		return match ( $code ) {
			401 => new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'gh.repository.credential_rejected',
				'GitHub rejected the selected credential.',
				'Check the credential and its expiry.',
				$exception
			),
			403 => new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'gh.repository.denied',
				'GitHub denied access to the selected repository.',
				'Check the token permissions and organisation approval.',
				$exception
			),
			404 => new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'gh.repository.not_found',
				'GitHub could not find the selected repository with this credential.',
				'Check the repository name and credential repository access.',
				$exception
			),
			429 => new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'gh.repository.rate_limited',
				'GitHub rate-limited the repository check.',
				'Try the check again after the rate limit resets.',
				$exception
			),
			default => $this->unavailable_result( 'gh.repository.unavailable', 'GitHub repository access could not be completed.', $exception ),
		};
	}

	private function budget_result( string $code ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			$code,
			'This GitHub check was not run because the diagnostic budget was exhausted.',
			'Run diagnostics again after other provider requests have completed.'
		);
	}

	private function unavailable_result( string $code, string $message, ?\Throwable $failure = null ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			$code,
			$message,
			'Try again and check GitHub service status if the problem continues.',
			$failure
		);
	}
}

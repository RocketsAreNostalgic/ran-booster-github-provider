<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once dirname( __DIR__, 2 ) . '/Support/NeutralReleaseUpdaterFixtures.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\NeutralReleaseUpdaterFixtures;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;

final class PublicReleaseResultMappingTest extends TestCase {
	public function test_late_limit_callback_selection_loss_discards_inspection_and_acquisition(): void {
		foreach ( array( 'inspect_release', 'acquire_release' ) as $operation ) {
			$path       = $this->archive();
			$artifact   = new PublicReleaseArtifactFixture( $path );
			$source     = new PublicReleaseSourceFixture(
				$this->listing(),
				$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
				$this->envelope(
					true,
					'release_acquired',
					array(
						'inspection' => $this->facts(),
						'artifact'   => $artifact,
					),
					'retained'
				)
			);
			$available  = true;
			$calls      = 0;
			$provider   = GitHubProvider::create(
				new RepositoryResolverSecretsStub(),
				new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
				new PublicReleaseRegistrarFixture( $source ),
				static function () use ( &$available, &$calls ): int {
					$available = ++$calls < 2;
					return 52428800;
				},
				static function () use ( &$available ): bool {
					return $available; }
			);
			$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
			try {
				if ( 'acquire_release' === $operation ) {
					$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				} else {
					$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				}
				self::fail( 'Late selection loss must discard returned release evidence.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode() );
				if ( 'acquire_release' === $operation ) {
					self::assertFileDoesNotExist( $path );
				}
			} finally {
				$artifact->discard();
			}
		}
	}

	public function test_candidate_asset_names_preserve_the_certified_core_rejection_contract(): void {
		foreach ( array( array( 1 => 'example.zip' ), array( 'asset' => 'example.zip' ), array( 42 ) ) as $names ) {
			$listing = $this->listing();
			$listing['value']['candidates'][0]['expected_asset_names'] = $names;
			$provider = $this->provider( new PublicReleaseSourceFixture( $listing, array(), array() ) );
			try {
				$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
				self::fail( 'Malformed asset-name collections must fail.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertSame( 'The repository release candidate is invalid.', $failure->getMessage() );
			}
		}
		foreach ( array( array(), array( 'example.zip' ) ) as $names ) {
			$listing = $this->listing();
			$listing['value']['candidates'][0]['expected_asset_names'] = $names;
			$provider = $this->provider( new PublicReleaseSourceFixture( $listing, array(), array() ) );
			$result   = $provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
			self::assertSame( $names, $result->candidates[0]->expected_asset_names );
		}
	}

	public function test_listing_maps_artifact_facts_from_each_candidate_without_inspection(): void {
		$listing                         = $this->listing();
		$historical                      = $listing['value']['candidates'][0];
		$sha256                          = hash( 'sha256', 'historical asset' );
		$latest                          = array_replace(
			$historical,
			array(
				'release_identity' => '43',
				'tag'              => 'v1.2.4',
				'version'          => '1.2.4',
				'details_url'      => 'https://github.com/owner/example/releases/tag/v1.2.4',
			)
		);
		$latest['expected_asset_names']  = array();
		$historical['artifact_identity'] = '810';
		$historical['artifact_sha256']   = $sha256;
		$listing['value']['candidates']  = array( $latest, $historical );
		$source                          = new PublicReleaseSourceFixture( $listing, array(), array() );
		$result                          = $this->provider( $source )->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );

		self::assertCount( 2, $result->candidates );
		self::assertSame( '43', $result->candidates[0]->provider_release_id );
		self::assertSame( '42', $result->candidates[1]->provider_release_id );
		self::assertSame( '', $result->candidates[0]->artifact_identity );
		self::assertSame( '', $result->candidates[0]->artifact_sha256 );
		self::assertSame( '810', $result->candidates[1]->artifact_identity );
		self::assertSame( $sha256, $result->candidates[1]->artifact_sha256 );
		self::assertSame( 1, $source->list_calls );
		self::assertSame( 0, $source->inspect_calls );
		self::assertSame( 0, $source->acquire_calls );
	}

	public function test_inspection_forwards_only_supplied_artifact_facts(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$facts      = $this->facts();
		foreach ( array( array( 'artifact_identity' => '810' ), array() ) as $extra ) {
			$source = new PublicReleaseSourceFixture( array(), $this->envelope( true, 'release_inspected', $extra + $facts, 'complete' ), array() );
			$result = $this->provider( $source )->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::assertSame( $facts['fingerprint'], $result->fingerprint );
			self::assertSame( $extra['artifact_identity'] ?? '', $result->artifact_identity );
			self::assertSame( $facts['artifact_sha256'], $result->artifact_sha256 );
			self::assertSame( 0, $source->list_calls );
			self::assertSame( 1, $source->inspect_calls );
			self::assertSame( 0, $source->acquire_calls );
		}
	}

	public function test_missing_public_registrar_method_preserves_incompatible_registrar_error(): void {
		$provider = GitHubProvider::create( new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), new \stdClass() );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionCode( 0 );
		$this->expectExceptionMessage( 'The public release registrar is incompatible.' );
		$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
	}

	public function test_an_unsupported_filesystem_is_a_fixed_site_condition_for_every_release_read(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$operations = array(
			'listing'     => static fn ( GitHubProvider $provider ): mixed => $provider->list_release_candidates( 'plugin', $repository, 'stable' ),
			'inspection'  => static fn ( GitHubProvider $provider ): mixed => $provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' ),
			'acquisition' => static fn ( GitHubProvider $provider ): mixed => $provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' ),
		);
		foreach ( $operations as $name => $operation ) {
			NeutralReleaseUpdaterFixtures::reset();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Preserve this existing extracted host-fixture binding shared by the test setup and WordPress or Core doubles.
			$GLOBALS['ran_booster_release_filesystem_method'] = 'ftpext';
			$source = new PublicReleaseSourceFixture( $this->listing(), $this->envelope( true, 'release_inspected', $this->facts(), 'complete' ), array() );
			try {
				$operation( $this->provider( $source ) );
				self::fail( 'An unsupported filesystem was not reported for ' . $name . '.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'GitHub release ' . $name . ' requires a direct filesystem.', $failure->getMessage() );
				self::assertSame( 501, $failure->getCode() );
				self::assertSame( 0, $source->inspect_calls + $source->acquire_calls, 'The public source is not reached.' );
				self::assertInstanceOf( RepositoryReleaseReadUnavailable::class, $failure );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried );
				self::assertSame( 'site_filesystem_unsupported', $carried->reason );
				self::assertNull( $carried->http_status );
				self::assertNull( $carried->retry_after );
			}
		}
	}

	public function test_inspection_maps_a_deleted_or_changed_release_to_an_invalid_release_rejection(): void {
		foreach ( array( 'release_unavailable', 'release_changed' ) as $code ) {
			foreach ( array( 'not_applicable', 'complete' ) as $cleanup ) {
				$provider = $this->provider( new PublicReleaseSourceFixture( $this->listing(), $this->envelope( false, $code, null, $cleanup ), array() ) );
				try {
					$provider->inspect_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'stable' );
					self::fail( 'A ' . $code . ' inspection was not rejected.' );
				} catch ( RepositoryReleaseInspectionRejected $failure ) {
					self::assertSame( RepositoryReleaseInspectionRejected::INVALID_RELEASE, $failure->reason, $code );
				}
			}
		}
	}

	public function test_acquisition_maps_deleted_release_to_invalid_and_changed_release_to_changed(): void {
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = 'v2:' . str_repeat( 'b', 64 );
		foreach ( array(
			'release_unavailable' => RepositoryReleaseAcquisitionRejected::INVALID_RELEASE,
			'release_changed'     => RepositoryReleaseAcquisitionRejected::CHANGED,
		) as $code => $expected_reason ) {
			foreach ( array( 'not_applicable', 'complete' ) as $cleanup ) {
				$provider = $this->provider( new PublicReleaseSourceFixture( $this->listing(), array(), $this->envelope( false, $code, null, $cleanup ) ) );
				try {
					$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
					self::fail( 'A ' . $code . ' acquisition was not rejected.' );
				} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
					self::assertSame( $expected_reason, $failure->reason, $code . ':' . $cleanup );
				}
			}
		}

		$with_retry                = $this->envelope( false, 'release_unavailable', null, 'complete' );
		$with_retry['retry_after'] = 5;
		try {
			$this->provider( new PublicReleaseSourceFixture( $this->listing(), array(), $with_retry ) )
				->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'A release_unavailable acquisition with retry_after must stay 502.' );
		} catch ( \RuntimeException $failure ) {
			self::assertNotInstanceOf( RepositoryReleaseAcquisitionRejected::class, $failure );
			self::assertSame( 502, $failure->getCode() );
		}

		try {
			$this->provider( new PublicReleaseSourceFixture( $this->listing(), array(), $this->envelope( false, 'release_unavailable', null, 'failed' ) ) )
				->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'A release_unavailable acquisition with failed cleanup must report cleanup_failed.' );
		} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $failure->reason );
		}
	}

	public function test_source_filesystem_unsupported_maps_to_fixed_site_condition_across_release_reads(): void {
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = 'v2:' . str_repeat( 'b', 64 );
		$operations  = array(
			'listing'     => static fn ( GitHubProvider $provider ): mixed => $provider->list_release_candidates( 'plugin', $repository, 'stable' ),
			'inspection'  => static fn ( GitHubProvider $provider ): mixed => $provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' ),
			'acquisition' => static fn ( GitHubProvider $provider ): mixed => $provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' ),
		);
		foreach ( $operations as $name => $operation ) {
			$cleanups = 'listing' === $name ? array( 'not_applicable' ) : array( 'not_applicable', 'complete' );
			foreach ( $cleanups as $cleanup ) {
				$envelope = $this->envelope( false, 'filesystem_unsupported', null, $cleanup );
				$provider = $this->provider( new PublicReleaseSourceFixture( $envelope, $envelope, $envelope ) );
				try {
					$operation( $provider );
					self::fail( 'Source filesystem_unsupported was not reported as 501 for ' . $name . '.' );
				} catch ( \RuntimeException $failure ) {
					self::assertSame( 'GitHub release ' . $name . ' requires a direct filesystem.', $failure->getMessage(), $name );
					self::assertSame( 501, $failure->getCode(), $name );
					self::assertInstanceOf( RepositoryReleaseReadUnavailable::class, $failure, $name );
					$carried = ProviderFailure::carried( $failure );
					self::assertNotNull( $carried );
					self::assertSame( 'site_filesystem_unsupported', $carried->reason );
					self::assertNull( $carried->http_status );
					self::assertNull( $carried->retry_after );
				}
			}
		}

		$malformed                = $this->envelope( false, 'filesystem_unsupported', null, 'complete' );
		$malformed['retry_after'] = 5;
		foreach ( array( 'inspection', 'acquisition' ) as $name ) {
			$provider = $this->provider( new PublicReleaseSourceFixture( $this->listing(), $malformed, $malformed ) );
			try {
				$operations[ $name ]( $provider );
				self::fail( 'Malformed filesystem_unsupported must fail closed as 502.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode(), $name );
			}
		}
	}

	/** @return iterable<string, array{string, ?int, string}> */
	public static function unmapped_inspection_failures(): iterable {
		yield 'operation failed' => array( 'operation_failed', null, 'complete' );
		yield 'runtime not ready' => array( 'runtime_not_ready', null, 'not_applicable' );
		yield 'unknown code' => array( 'a_future_failure_code', null, 'complete' );
		yield 'release unavailable with a retry delay' => array( 'release_unavailable', 5, 'complete' );
		yield 'release unavailable with failed cleanup' => array( 'release_unavailable', null, 'failed' );
	}

	#[DataProvider( 'unmapped_inspection_failures' )]
	public function test_inspection_keeps_other_failures_as_a_bad_gateway( string $code, ?int $retry_after, string $cleanup ): void {
		$result                = $this->envelope( false, $code, null, $cleanup );
		$result['retry_after'] = $retry_after;
		$provider              = $this->provider( new PublicReleaseSourceFixture( $this->listing(), $result, array() ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionCode( 502 );
		$this->expectExceptionMessage( 'GitHub could not inspect the selected release.' );
		$provider->inspect_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'stable' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function setUp(): void {
		NeutralReleaseUpdaterFixtures::reset();
	}

	public function test_maps_public_success_and_acquires_without_an_extra_inspection(): void {
		$source     = new PublicReleaseSourceFixture(
			$this->listing(),
			$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
			$this->envelope(
				true,
				'release_acquired',
				array(
					'inspection' => $this->facts(),
					'artifact'   => new PublicReleaseArtifactFixture( $this->archive() ),
				),
				'retained'
			)
		);
		$provider   = $this->provider( $source );
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		self::assertCount( 1, $provider->list_release_candidates( 'plugin', $repository, 'stable' )->candidates );
		self::assertSame( 'v2:' . str_repeat( 'b', 64 ), $provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' )->fingerprint );
		$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' )->discard();
		self::assertSame( 1, $source->inspect_calls );
		self::assertSame( 1, $source->acquire_calls );
	}

	public function test_maps_reordered_public_envelopes_and_acquisition_value(): void {
		$source     = new PublicReleaseSourceFixture(
			array_reverse( $this->listing(), true ),
			array_reverse( $this->envelope( true, 'release_inspected', $this->facts(), 'complete' ), true ),
			array_reverse(
				$this->envelope(
					true,
					'release_acquired',
					array(
						'artifact'   => new PublicReleaseArtifactFixture( $this->archive() ),
						'inspection' => $this->facts(),
					),
					'retained'
				),
				true
			)
		);
		$provider   = $this->provider( $source );
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );

		self::assertCount( 1, $provider->list_release_candidates( 'plugin', $repository, 'stable' )->candidates );
		self::assertSame( 'v2:' . str_repeat( 'b', 64 ), $provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' )->fingerprint );
		$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' )->discard();
	}

	public function test_maps_reordered_public_failure_envelope(): void {
		$provider = $this->provider(
			new PublicReleaseSourceFixture(
				$this->listing(),
				$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
				array_reverse( $this->envelope( false, 'release_changed', null ), true )
			)
		);

		try {
			$provider->acquire_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
			self::fail( 'A reordered release-change failure was not mapped.' );
		} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CHANGED, $failure->reason );
		}
	}

	public function test_rejects_v1_before_the_public_source_and_maps_cleanup_before_failure(): void {
		$source     = new PublicReleaseSourceFixture( $this->listing(), $this->envelope( true, 'release_inspected', $this->facts(), 'complete' ), $this->envelope( false, 'release_changed', null, 'failed' ) );
		$provider   = $this->provider( $source );
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		try {
			$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v1:' . str_repeat( 'b', 64 ), 'stable' );
			self::fail( 'v1 was accepted.' );
		} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::INVALID_RELEASE, $failure->reason );
			self::assertSame( 0, $source->acquire_calls ); }
		try {
			$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
			self::fail( 'failed cleanup was accepted.' );
		} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $failure->reason ); }
	}

	public function test_known_listing_failures_keep_fixed_meanings(): void {
		$messages = array(
			'invalid_configuration'         => 'GitHub release listing configuration is invalid.',
			'invalid_release'               => 'The requested GitHub release is invalid.',
			'runtime_not_ready'             => 'GitHub release listing runtime is not ready.',
			'runtime_unavailable'           => 'GitHub release listing runtime is unavailable.',
			'provider_unavailable'          => 'GitHub release provider is unavailable.',
			'filesystem_unsupported'        => 'GitHub release listing requires a direct filesystem.',
			'credential_unavailable'        => 'GitHub release listing credentials are unavailable.',
			'repository_access_unavailable' => 'GitHub release candidate access is unavailable.',
			'rate_limited'                  => 'GitHub release listing is rate limited.',
			'release_unavailable'           => 'The requested GitHub release is unavailable.',
			'package_incompatible'          => 'The GitHub release package is incompatible.',
			'release_changed'               => 'The GitHub release changed.',
			'operation_failed'              => 'GitHub release candidate listing failed.',
			'cleanup_failed'                => 'GitHub release listing cleanup failed.',
		);
		foreach ( $messages as $code => $message ) {
			$result = $this->envelope( false, $code, null );
			if ( 'rate_limited' === $code ) {
				$result['retry_after'] = 30;
			}
			$provider = $this->provider( new PublicReleaseSourceFixture( array_reverse( $result, true ), array(), array() ) );
			try {
				$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
				self::fail( 'A failed listing must not become a candidate list.' );
			} catch ( \RuntimeException $failure ) {
				$is_filesystem = 'filesystem_unsupported' === $code;
				$expects_read  = in_array( $code, array( 'credential_unavailable', 'repository_access_unavailable', 'rate_limited', 'filesystem_unsupported' ), true );
				self::assertSame( $message, $failure->getMessage(), $code );
				self::assertSame( $is_filesystem ? 501 : 502, $failure->getCode(), $code );
				self::assertSame( $expects_read, $failure instanceof RepositoryReleaseReadUnavailable, $code );
				self::assertNull( $failure->getPrevious() );
			}
		}
	}

	public function test_listing_retry_bounds_preserve_rate_limit_and_carrier_facts(): void {
		foreach ( array(
			array( null, null ),
			array( 1, 1 ),
			array( 30, 30 ),
			array( 86400, 86400 ),
			array( 86401, 86400 ),
			array( PHP_INT_MAX, 86400 ),
		) as [ $retry, $expected_retry ] ) {
			$result                = $this->envelope( false, 'rate_limited', null );
			$result['retry_after'] = $retry;
			$provider              = $this->provider( new PublicReleaseSourceFixture( $result, array(), array() ) );
			try {
				$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
				self::fail( 'Rate limits must preserve the read fallback.' );
			} catch ( RepositoryReleaseReadUnavailable $failure ) {
				self::assertSame( 'GitHub release listing is rate limited.', $failure->getMessage() );
				self::assertSame( 502, $failure->getCode() );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried );
				self::assertSame( 'rate_limited', $carried->reason );
				self::assertSame( $expected_retry, $carried->retry_after );
				self::assertNull( $carried->http_status );
				self::assertNull( $carried->reset_at );
				self::assertNull( $carried->credential_expires_at );
			}
		}
	}

	public function test_malformed_listing_failures_remain_invalid_candidates(): void {
		$base                = $this->envelope( false, 'rate_limited', null );
		$base['retry_after'] = 86401;
		$cases               = array(
			array_replace( $base, array( 'code' => 'unknown-upstream-secret-message' ) ),
			array_replace( $base, array( 'ok' => 0 ) ),
			array_replace( $base, array( 'value' => array( 'message' => 'upstream-secret-message' ) ) ),
			array_replace( $base, array( 'cleanup_status' => 'complete' ) ),
			array_replace( $base, array( 'cleanup_status' => 'failed' ) ),
			array_replace( $base, array( 'cleanup_status' => 'retained' ) ),
			$base + array( 'message' => 'upstream-secret-message' ),
		);
		foreach ( array( 0, -1, '30', 30.0, true, array() ) as $retry ) {
			$cases[] = array_replace( $base, array( 'retry_after' => $retry ) );
		}
		foreach ( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ) as $key ) {
			$missing = $base;
			unset( $missing[ $key ] );
			$cases[] = $missing;
		}
		$cases[] = array_replace(
			$base,
			array(
				'code'        => 'operation_failed',
				'retry_after' => 30,
			)
		);
		foreach ( $cases as $result ) {
			$provider = $this->provider( new PublicReleaseSourceFixture( $result, array(), array() ) );
			try {
				$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
				self::fail( 'Malformed failed envelopes must be rejected.' );
			} catch ( \RuntimeException $failure ) {
				self::assertNotInstanceOf( RepositoryReleaseReadUnavailable::class, $failure );
				self::assertSame( 'GitHub returned invalid release candidates.', $failure->getMessage() );
				self::assertNull( $failure->getPrevious() );
			}
		}
	}

	public function test_inspection_preserves_the_updater_rate_limit(): void {
		$result                = $this->envelope( false, 'rate_limited', null, 'complete' );
		$result['retry_after'] = 60;
		$provider              = $this->provider( new PublicReleaseSourceFixture( array(), $result, array() ) );
		try {
			$provider->inspect_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'stable' );
			self::fail( 'The rate-limited inspection must stop.' );
		} catch ( RepositoryReleaseReadUnavailable $failure ) {
			self::assertSame( 'GitHub release inspection is rate limited.', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'rate_limited', $carried->reason );
			self::assertSame( 60, $carried->retry_after );
		}
	}

	public function test_oversized_retry_after_clamps_consistently_across_inspection_and_acquisition(): void {
		$result                = $this->envelope( false, 'rate_limited', null, 'complete' );
		$result['retry_after'] = 86401;
		$provider              = $this->provider( new PublicReleaseSourceFixture( $this->listing(), $result, $result ) );
		$repository            = new RepositoryReference( 'owner/example', '123456789', false, null );
		foreach ( array( 'inspect', 'acquire', 'acquire_one_shot' ) as $operation ) {
			try {
				if ( 'inspect' === $operation ) {
					$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				} elseif ( 'acquire' === $operation ) {
					$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				} else {
					$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				}
				self::fail( 'Oversized rate limit must still throw RepositoryReleaseReadUnavailable for ' . $operation . '.' );
			} catch ( RepositoryReleaseReadUnavailable $failure ) {
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried, $operation );
				self::assertSame( 'rate_limited', $carried->reason, $operation );
				self::assertSame( 86400, $carried->retry_after, $operation );
				self::assertSame( 'release_updater.rate_limited', $carried->source_code, $operation );
			}
		}
	}

	public function test_acquire_release_and_inspect_release_preserve_parity_for_rate_limit_asset_failures_and_tag_mismatch(): void {
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = 'v2:' . str_repeat( 'b', 64 );

		// acquire_release() maps rate_limited with ProviderFailure, retry_after, and source_code.
		$rate_limited                = $this->envelope( false, 'rate_limited', null, 'complete' );
		$rate_limited['retry_after'] = 45;
		try {
			$this->provider( new PublicReleaseSourceFixture( array(), array(), $rate_limited ) )
				->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'acquire_release rate_limited must throw RepositoryReleaseReadUnavailable.' );
		} catch ( RepositoryReleaseReadUnavailable $failure ) {
			self::assertSame( 'GitHub release acquisition is rate limited.', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'rate_limited', $carried->reason );
			self::assertSame( 45, $carried->retry_after );
			self::assertSame( 'release_updater.rate_limited', $carried->source_code );
		}

		// Both inspect_release() and acquire_release() carry ProviderFailure on package_asset_missing / package_asset_ambiguous.
		foreach ( array(
			'no_package_zip'        => 'package_asset_missing',
			'multiple_package_zips' => 'package_asset_ambiguous',
		) as $reason => $expected ) {
			$envelope = $this->envelope( false, 'package_incompatible', null, 'complete' ) + array(
				'rejection' => array(
					'reason' => $reason,
					'detail' => null,
				),
			);
			try {
				$this->provider( new PublicReleaseSourceFixture( array(), $envelope, array() ) )
					->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				self::fail( 'inspect_release package_incompatible must reject.' );
			} catch ( RepositoryReleaseInspectionRejected $rejection ) {
				self::assertSame( RepositoryReleaseInspectionRejected::INCOMPATIBLE, $rejection->reason );
				self::assertSame( $expected, $rejection->detail );
				self::assertSame( $expected, ProviderFailure::carried( $rejection )?->reason );
			}

			try {
				$this->provider( new PublicReleaseSourceFixture( array(), array(), $envelope ) )
					->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
				self::fail( 'acquire_release package_incompatible must reject.' );
			} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
				self::assertSame( RepositoryReleaseAcquisitionRejected::INCOMPATIBLE, $rejection->reason );
				self::assertSame( $expected, $rejection->detail );
				self::assertSame( $expected, ProviderFailure::carried( $rejection )?->reason );
			}
		}

		// acquire_release() maps tag_mismatch to CHANGED just like acquire_release_one_shot().
		$tag_mismatch = $this->envelope( false, 'package_incompatible', null, 'complete' ) + array(
			'rejection' => array(
				'reason' => 'tag_mismatch',
				'detail' => null,
			),
		);
		try {
			$this->provider( new PublicReleaseSourceFixture( array(), array(), $tag_mismatch ) )
				->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'acquire_release tag_mismatch must reject as CHANGED.' );
		} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CHANGED, $rejection->reason );
			self::assertNull( $rejection->detail );
		}
	}

	public function test_release_methods_preserve_missing_repository_id_and_credential_store_errors_without_503_collapse(): void {
		$missing_id_repo = new RepositoryReference( 'owner/example', null, false, null );
		$source          = new PublicReleaseSourceFixture( $this->listing(), array(), array() );
		$provider        = $this->provider( $source );

		foreach ( array(
			'list'             => static fn ( GitHubProvider $target ): mixed => $target->list_release_candidates( 'plugin', $missing_id_repo, 'stable' ),
			'inspect'          => static fn ( GitHubProvider $target ): mixed => $target->inspect_release( 'plugin', $missing_id_repo, '42', 'v1.2.3', 'stable' ),
			'acquire'          => static fn ( GitHubProvider $target ): mixed => $target->acquire_release( 'plugin', $missing_id_repo, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' ),
			'acquire_one_shot' => static fn ( GitHubProvider $target ): mixed => $target->acquire_release_one_shot( 'plugin', $missing_id_repo, '42', 'v1.2.3', 'stable' ),
		) as $name => $call ) {
			try {
				$call( $provider );
				self::fail( 'Missing provider_repository_id must throw InvalidArgumentException for ' . $name . '.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertSame( 'The GitHub release service configuration is unavailable.', $failure->getMessage(), $name );
			}
		}

		// Credential-store exceptions preserve credential_store_unavailable instead of untyped 503.
		$broken_store = new class() implements \RAN\RepositoryProvider\ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}
			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw new \RuntimeException( 'sidecar-secret-canary' );
			}
			public function has_webhook_profile(): bool {
				return false;
			}
		};
		$private_repo = new RepositoryReference( 'owner/example', '123456789', true, 'saved-profile' );
		$registrar    = new class() {
			public function releases( mixed ...$arguments ): object {
				$credentials = $arguments[5] ?? null;
				return new class( $credentials ) {
					public function __construct( private mixed $credentials ) {}
					/** @return array<string, mixed> */
					public function list(): array {
						if ( is_callable( $this->credentials ) ) {
							( $this->credentials )();
						}
						return array();
					}
					/** @return array<string, mixed> */
					public function inspect( string $id, string $tag ): array {
						unset( $id, $tag );
						if ( is_callable( $this->credentials ) ) {
							( $this->credentials )();
						}
						return array();
					}
					/** @return array<string, mixed> */
					public function acquire( string $id, string $tag, ?string $fingerprint = null ): array {
						unset( $id, $tag, $fingerprint );
						if ( is_callable( $this->credentials ) ) {
							( $this->credentials )();
						}
						return array();
					}
				};
			}
		};
		$guarded      = GitHubProvider::create( $broken_store, new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), $registrar );
		self::assertInstanceOf( GitHubProvider::class, $guarded );

		foreach ( array(
			'list'             => static fn ( GitHubProvider $target ): mixed => $target->list_release_candidates( 'plugin', $private_repo, 'stable' ),
			'inspect'          => static fn ( GitHubProvider $target ): mixed => $target->inspect_release( 'plugin', $private_repo, '42', 'v1.2.3', 'stable' ),
			'acquire'          => static fn ( GitHubProvider $target ): mixed => $target->acquire_release( 'plugin', $private_repo, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' ),
			'acquire_one_shot' => static fn ( GitHubProvider $target ): mixed => $target->acquire_release_one_shot( 'plugin', $private_repo, '42', 'v1.2.3', 'stable' ),
		) as $name => $call ) {
			try {
				$call( $guarded );
				self::fail( 'Credential store failure must surface RepositoryReleaseReadUnavailable for ' . $name . '.' );
			} catch ( RepositoryReleaseReadUnavailable $failure ) {
				self::assertSame( 'credential_store_unavailable', ProviderFailure::carried( $failure )?->reason, $name );
				self::assertStringNotContainsString( 'sidecar-secret-canary', $failure->getMessage(), $name );
			}
		}

		// Non-unknown-named-parameter Errors inside registrar->releases() are not silently double-invoked.
		$error_registrar = new class() {
			public int $calls = 0;
			public function releases( mixed ...$arguments ): object {
				unset( $arguments );
				++$this->calls;
				throw new \TypeError( 'Registrar internal type failure.' );
			}
		};
		$error_provider  = GitHubProvider::create( new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), $error_registrar );
		self::assertInstanceOf( GitHubProvider::class, $error_provider );
		try {
			$error_provider->inspect_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'stable' );
			self::fail( 'Internal registrar TypeError must propagate without retrying.' );
		} catch ( \TypeError $error ) {
			self::assertSame( 'Registrar internal type failure.', $error->getMessage() );
			self::assertSame( 1, $error_registrar->calls );
		}
	}

	public function test_rate_limit_with_null_retry_uses_existing_read_fallback(): void {
		$provider = $this->provider( new PublicReleaseSourceFixture( array_reverse( $this->envelope( false, 'rate_limited', null ), true ), $this->envelope( true, 'release_inspected', $this->facts(), 'complete' ), $this->envelope( false, 'operation_failed', null ) ) );
		$this->expectException( RepositoryReleaseReadUnavailable::class );
		$provider->list_release_candidates( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), 'stable' );
	}

	public function test_rejects_non_boolean_success_and_mismatched_inspection_facts(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$provider   = $this->provider(
			new PublicReleaseSourceFixture(
				array(
					'ok'             => 'true',
					'code'           => 'releases_listed',
					'value'          => array(),
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
				),
				$this->envelope( true, 'release_inspected', array_replace( $this->facts(), array( 'channel' => 'preview' ) ), 'complete' ),
				$this->envelope( false, 'operation_failed', null )
			)
		);

		try {
			$provider->list_release_candidates( 'plugin', $repository, 'stable' );
			self::fail( 'A non-boolean success result was accepted.' );
		} catch ( \RuntimeException ) {
			self::addToAssertionCount( 1 );
		}
		$provider = $this->provider(
			new PublicReleaseSourceFixture(
				$this->listing(),
				$this->envelope( true, 'release_inspected', array_replace( $this->facts(), array( 'channel' => 'preview' ) ), 'complete' ),
				$this->envelope( false, 'operation_failed', null )
			)
		);
		$this->expectException( \RuntimeException::class );
		$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
	}

	public function test_discards_malformed_retained_acquisition_before_rejecting_it(): void {
		$path    = $this->archive();
		$fixture = new PublicReleaseArtifactFixture( $path );
		$source  = new PublicReleaseSourceFixture(
			$this->listing(),
			$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
			$this->envelope(
				true,
				'release_acquired',
				array(
					'inspection' => $this->facts(),
					'artifact'   => $fixture,
					'unexpected' => true,
				),
				'retained'
			)
		);

		try {
			try {
				$this->provider( $source )->acquire_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				self::fail( 'A malformed retained acquisition must be rejected.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode() );
			}
			self::assertSame( 1, $source->acquire_calls );
			self::assertSame( 1, $fixture->discard_calls );
			self::assertFileDoesNotExist( $path );
		} finally {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}
	}

	public function test_malformed_acquisition_preserves_the_first_discard_failure(): void {
		$path    = $this->archive();
		$fixture = new PublicReleaseArtifactFixture( $path, true );
		$source  = new PublicReleaseSourceFixture(
			$this->listing(),
			$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
			$this->envelope(
				true,
				'release_acquired',
				array(
					'inspection' => $this->facts(),
					'artifact'   => $fixture,
					'unexpected' => true,
				),
				'retained'
			)
		);

		try {
			try {
				$this->provider( $source )->acquire_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				self::fail( 'A failed first discard must remain a cleanup failure.' );
			} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
				self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $failure->reason );
			}
			self::assertSame( 1, $source->acquire_calls );
			self::assertSame( 1, $fixture->discard_calls );
			self::assertFileExists( $path );
		} finally {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}
	}

	public function test_inspection_rejects_a_different_configured_host_limit(): void {
		$facts                           = $this->facts();
		$facts['maximum_artifact_bytes'] = 1048576;
		$source                          = new PublicReleaseSourceFixture( $this->listing(), $this->envelope( true, 'release_inspected', $facts, 'complete' ), array() );
		$provider                        = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new PublicReleaseRegistrarFixture( $source ),
			static fn (): int => 52428800
		);

		try {
			$provider->inspect_release( 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '42', 'v1.2.3', 'stable' );
			self::fail( 'Inspection facts must match the configured host limit.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 502, $failure->getCode() );
		}
		self::assertSame( 1, $source->inspect_calls );
		self::assertSame( 0, $source->acquire_calls );
	}

	public function test_inspection_and_acquisition_report_repository_identity_mismatch_as_typed_failure(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$mismatched = array_replace( $this->facts(), array( 'repository_identity' => '987654321' ) );
		$path       = $this->archive();
		$artifact   = new PublicReleaseArtifactFixture( $path );
		$source     = new PublicReleaseSourceFixture(
			$this->listing(),
			$this->envelope( true, 'release_inspected', $mismatched, 'complete' ),
			$this->envelope(
				true,
				'release_acquired',
				array(
					'inspection' => $mismatched,
					'artifact'   => $artifact,
				),
				'retained'
			)
		);
		$provider   = $this->provider( $source );

		try {
			$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'Repository identity mismatch must fail inspection with a typed failure.' );
		} catch ( RepositoryReleaseReadUnavailable $failure ) {
			self::assertSame( 409, $failure->getCode() );
			self::assertStringNotContainsString( '987654321', $failure->getMessage() );
			self::assertStringNotContainsString( '123456789', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'repository_identity_changed', $carried->reason );
			self::assertNull( $carried->http_status );
			self::assertNull( $carried->retry_after );
			self::assertNull( $carried->source_code );
		}

		try {
			try {
				$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				self::fail( 'Repository identity mismatch must fail acquisition with a typed failure.' );
			} catch ( RepositoryReleaseReadUnavailable $failure ) {
				self::assertSame( 409, $failure->getCode() );
				self::assertStringNotContainsString( '987654321', $failure->getMessage() );
				self::assertStringNotContainsString( '123456789', $failure->getMessage() );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried );
				self::assertSame( 'repository_identity_changed', $carried->reason );
				self::assertNull( $carried->http_status );
				self::assertNull( $carried->retry_after );
				self::assertNull( $carried->source_code );
			}
			self::assertSame( 1, $artifact->discard_calls );
			self::assertFileDoesNotExist( $path );
		} finally {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}

		$cleanup_path     = $this->archive();
		$cleanup_artifact = new PublicReleaseArtifactFixture( $cleanup_path, true );
		$cleanup_provider = $this->provider(
			new PublicReleaseSourceFixture(
				$this->listing(),
				array(),
				$this->envelope(
					true,
					'release_acquired',
					array(
						'inspection' => $mismatched,
						'artifact'   => $cleanup_artifact,
					),
					'retained'
				)
			)
		);
		try {
			try {
				$cleanup_provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				self::fail( 'A failed discard during identity mismatch must remain a cleanup failure.' );
			} catch ( RepositoryReleaseAcquisitionRejected $failure ) {
				self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $failure->reason );
			}
			self::assertSame( 1, $cleanup_artifact->discard_calls );
		} finally {
			if ( is_file( $cleanup_path ) ) {
				unlink( $cleanup_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}
	}

	public function test_source_repository_identity_changed_failure_envelope_maps_to_typed_failure(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$envelope   = $this->envelope( false, 'repository_identity_changed', null, 'complete' );
		$provider   = $this->provider( new PublicReleaseSourceFixture( $this->listing(), $envelope, $envelope ) );

		foreach ( array( 'inspect', 'acquire' ) as $operation ) {
			try {
				if ( 'inspect' === $operation ) {
					$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				} else {
					$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				}
				self::fail( 'repository_identity_changed envelope must throw for ' . $operation . '.' );
			} catch ( RepositoryReleaseReadUnavailable $failure ) {
				self::assertSame( 409, $failure->getCode(), $operation );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried );
				self::assertSame( 'repository_identity_changed', $carried->reason, $operation );
			}
		}
	}

	/** @return iterable<string, array{array<string, mixed>, ?string}> */
	public static function malformed_repository_identity_facts(): iterable {
		yield 'missing repository_identity' => array( array(), 'repository_identity' );
		yield 'null repository_identity' => array( array( 'repository_identity' => null ), null );
		yield 'empty repository_identity' => array( array( 'repository_identity' => '' ), null );
		yield 'non-string repository_identity' => array( array( 'repository_identity' => 987654321 ), null );
		yield 'control byte repository_identity' => array( array( 'repository_identity' => "987\x00654" ), null );
		yield 'oversized repository_identity' => array( array( 'repository_identity' => str_repeat( '9', 192 ) ), null );
		yield 'mismatched repository_identity with malformed artifact_sha256' => array(
			array(
				'repository_identity' => '987654321',
				'artifact_sha256'     => 'not-a-sha256',
			),
			null,
		);
		yield 'mismatched repository_identity with malformed version' => array(
			array(
				'repository_identity' => '987654321',
				'version'             => '',
			),
			null,
		);
	}

	/** @param array<string, mixed> $override */
	#[DataProvider( 'malformed_repository_identity_facts' )]
	public function test_malformed_repository_identity_stays_invalid_evidence_not_identity_mismatch( array $override, ?string $unset_key ): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		$facts      = array_replace( $this->facts(), $override );
		if ( null !== $unset_key ) {
			unset( $facts[ $unset_key ] );
		}
		$path     = $this->archive();
		$artifact = new PublicReleaseArtifactFixture( $path );
		$provider = $this->provider(
			new PublicReleaseSourceFixture(
				$this->listing(),
				$this->envelope( true, 'release_inspected', $facts, 'complete' ),
				$this->envelope(
					true,
					'release_acquired',
					array(
						'inspection' => $facts,
						'artifact'   => $artifact,
					),
					'retained'
				)
			)
		);

		try {
			$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'Malformed repository_identity must fail inspection closed.' );
		} catch ( \RuntimeException $failure ) {
			self::assertNotInstanceOf( RepositoryReleaseReadUnavailable::class, $failure );
			self::assertSame( 502, $failure->getCode() );
			self::assertSame( 'GitHub returned invalid release inspection evidence.', $failure->getMessage() );
		}

		try {
			try {
				$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
				self::fail( 'Malformed repository_identity must fail acquisition closed.' );
			} catch ( \RuntimeException $failure ) {
				self::assertNotInstanceOf( RepositoryReleaseReadUnavailable::class, $failure );
				self::assertSame( 502, $failure->getCode() );
				self::assertSame( 'GitHub returned invalid release acquisition evidence.', $failure->getMessage() );
			}
			self::assertSame( 1, $artifact->discard_calls );
			self::assertFileDoesNotExist( $path );
		} finally {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}
	}

	public function test_one_shot_acquisition_maps_envelopes_failures_rate_limits_and_cleanup(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );

		// Success with opt-in sixth rejection => null key and assurance_facts immutability flags.
		$path     = $this->archive();
		$artifact = new PublicReleaseArtifactFixture( $path );
		$facts    = $this->facts() + array(
			'assurance_facts' => array(
				'publication_immutable' => true,
				'provenance_verified'   => false,
			),
		);
		$source   = new PublicReleaseSourceFixture(
			$this->listing(),
			array(),
			$this->envelope(
				true,
				'release_acquired',
				array(
					'inspection' => $facts,
					'artifact'   => $artifact,
				),
				'retained'
			) + array( 'rejection' => null )
		);
		$acquired = $this->provider( $source )->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
		self::assertSame( 1, $source->acquire_calls );
		self::assertNull( $source->last_acquire_fingerprint );
		self::assertTrue( $acquired->inspection->publication_immutable );
		self::assertFalse( $acquired->inspection->provenance_verified );
		self::assertTrue( $acquired->artifact->discard() );

		// release_changed maps to CHANGED (distinct from two-step acquire_release).
		try {
			$this->provider( new PublicReleaseSourceFixture( array(), array(), $this->envelope( false, 'release_changed', null, 'complete' ) ) )
				->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot release_changed must throw CHANGED.' );
		} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CHANGED, $rejection->reason );
		}

		// package_incompatible carries detail and ProviderFailure for package_asset_missing / package_asset_ambiguous.
		foreach ( array(
			'no_package_zip'        => 'package_asset_missing',
			'multiple_package_zips' => 'package_asset_ambiguous',
		) as $reason => $expected ) {
			$envelope = $this->envelope( false, 'package_incompatible', null, 'complete' ) + array(
				'rejection' => array(
					'reason' => $reason,
					'detail' => null,
				),
			);
			try {
				$this->provider( new PublicReleaseSourceFixture( array(), array(), $envelope ) )
					->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				self::fail( 'One-shot package_incompatible must reject.' );
			} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
				self::assertSame( RepositoryReleaseAcquisitionRejected::INCOMPATIBLE, $rejection->reason );
				self::assertSame( $expected, $rejection->detail );
				self::assertSame( $expected, ProviderFailure::carried( $rejection )?->reason );
			}
		}

		// rate_limited carries retry_after and release_updater.rate_limited source_code.
		$rate_limited                = $this->envelope( false, 'rate_limited', null, 'complete' );
		$rate_limited['retry_after'] = 45;
		try {
			$this->provider( new PublicReleaseSourceFixture( array(), array(), $rate_limited ) )
				->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot rate_limited must throw RepositoryReleaseReadUnavailable.' );
		} catch ( RepositoryReleaseReadUnavailable $failure ) {
			self::assertSame( 'GitHub release acquisition is rate limited.', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'rate_limited', $carried->reason );
			self::assertSame( 45, $carried->retry_after );
			self::assertSame( 'release_updater.rate_limited', $carried->source_code );
		}

		// cleanup_status => failed throws CLEANUP_FAILED.
		try {
			$this->provider( new PublicReleaseSourceFixture( array(), array(), $this->envelope( false, 'package_incompatible', null, 'failed' ) ) )
				->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot failed cleanup must throw CLEANUP_FAILED.' );
		} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $rejection->reason );
		}

		// Malformed fingerprint in one-shot evidence discards artifact and returns 502.
		$bad_path     = $this->archive();
		$bad_artifact = new PublicReleaseArtifactFixture( $bad_path );
		try {
			try {
				$this->provider(
					new PublicReleaseSourceFixture(
						array(),
						array(),
						$this->envelope(
							true,
							'release_acquired',
							array(
								'inspection' => array_replace( $this->facts(), array( 'fingerprint' => 'v1:' . str_repeat( 'b', 64 ) ) ),
								'artifact'   => $bad_artifact,
							),
							'retained'
						)
					)
				)->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				self::fail( 'Malformed one-shot fingerprint must fail closed.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode() );
				self::assertSame( 'GitHub returned invalid release acquisition evidence.', $failure->getMessage() );
			}
			self::assertSame( 1, $bad_artifact->discard_calls );
			self::assertFileDoesNotExist( $bad_path );
		} finally {
			if ( is_file( $bad_path ) ) {
				unlink( $bad_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
			}
		}
	}

	public function test_malformed_immutability_or_provenance_evidence_fails_closed_across_release_reads(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );

		// Non-bool publication_immutable or provenance_verified on listing fails as 502.
		foreach ( array(
			array( 'publication_immutable' => 'yes' ),
			array( 'provenance_verified' => 1 ),
		) as $bad_candidate_fields ) {
			$listing                            = $this->listing();
			$listing['value']['candidates'][0] += $bad_candidate_fields;
			try {
				$this->provider( new PublicReleaseSourceFixture( $listing, array(), array() ) )
					->list_release_candidates( 'plugin', $repository, 'stable' );
				self::fail( 'Non-boolean candidate immutability fields must fail closed.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode() );
				self::assertSame( 'GitHub returned invalid release candidates.', $failure->getMessage() );
			}
		}

		// Non-array assurance_facts or non-bool flags fail inspection and one-shot acquisition (discarding artifact).
		foreach ( array(
			'not-an-array',
			array( 'publication_immutable' => 'true' ),
			array( 'publication_immutable' => null ),
			array( 'provenance_verified' => 0 ),
			array( 'provenance_verified' => null ),
		) as $bad_assurance ) {
			$bad_facts = $this->facts() + array( 'assurance_facts' => $bad_assurance );
			$path      = $this->archive();
			$artifact  = new PublicReleaseArtifactFixture( $path );
			$provider  = $this->provider(
				new PublicReleaseSourceFixture(
					$this->listing(),
					$this->envelope( true, 'release_inspected', $bad_facts, 'complete' ),
					$this->envelope(
						true,
						'release_acquired',
						array(
							'inspection' => $bad_facts,
							'artifact'   => $artifact,
						),
						'retained'
					)
				)
			);

			try {
				$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				self::fail( 'Malformed assurance_facts must fail inspection closed.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 502, $failure->getCode() );
				self::assertSame( 'GitHub returned invalid release inspection evidence.', $failure->getMessage() );
			}

			try {
				try {
					$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
					self::fail( 'Malformed assurance_facts must fail one-shot acquisition closed.' );
				} catch ( \RuntimeException $failure ) {
					self::assertSame( 502, $failure->getCode() );
					self::assertSame( 'GitHub returned invalid release acquisition evidence.', $failure->getMessage() );
				}
				self::assertSame( 1, $artifact->discard_calls );
				self::assertFileDoesNotExist( $path );
			} finally {
				if ( is_file( $path ) ) {
					unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
				}
			}
		}
	}

	public function test_superseded_acquisition_reports_cleanup_failed_when_artifact_discard_fails_or_throws(): void {
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
		foreach ( array( 'acquire', 'acquire_one_shot' ) as $method ) {
			foreach ( array( 'returns_false', 'throws' ) as $failure_mode ) {
				$path = $this->archive();
				try {
					$artifact = new PublicReleaseArtifactFixture(
						$path,
						'returns_false' === $failure_mode,
						'throws' === $failure_mode
					);
					$active   = true;
					$source   = new PublicReleaseSourceFixture(
						$this->listing(),
						$this->envelope( true, 'release_inspected', $this->facts(), 'complete' ),
						$this->envelope(
							true,
							'release_acquired',
							array(
								'artifact' => $artifact,
								'facts'    => $this->facts(),
							),
							'retained'
						),
						static function () use ( &$active ): void {
							// Flip the guard false during acquisition so post-acquire guard check runs with a retained artifact.
							$active = false;
						}
					);
					$provider = GitHubProvider::create(
						new RepositoryResolverSecretsStub(),
						new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
						new PublicReleaseRegistrarFixture( $source ),
						operation_guard: static function () use ( &$active ): bool {
							return $active;
						}
					);
					self::assertInstanceOf( GitHubProvider::class, $provider );

					try {
						if ( 'acquire' === $method ) {
							$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable' );
						} else {
							$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
						}
						self::fail( 'Failed discard during superseded ' . $method . ' (' . $failure_mode . ') must throw cleanup_failed.' );
					} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
						self::assertSame( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED, $rejection->reason, $method . ':' . $failure_mode );
						self::assertStringNotContainsString( 'discard-exception-canary', $rejection->getMessage(), $method . ':' . $failure_mode );
					}
					self::assertSame( 1, $artifact->discard_calls, $method . ':' . $failure_mode );
				} finally {
					if ( is_file( $path ) ) {
						unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture fallback cleanup.
					}
				}
			}
		}
	}

	private function provider( PublicReleaseSourceFixture $source ): GitHubProvider {
		return GitHubProvider::create( new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), new PublicReleaseRegistrarFixture( $source ) ); }
	/**
	 * @return array<array-key,mixed>
	 */
	private function envelope( bool $ok, string $code, mixed $value, string $cleanup = 'not_applicable' ): array {
		return array(
			'ok'             => $ok,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => $cleanup,
		); }
	/**
	 * @return array<array-key,mixed>
	 */
	private function listing(): array {
		return $this->envelope(
			true,
			'releases_listed',
			array(
				'candidates'   => array(
					array(
						'release_identity'     => '42',
						'tag'                  => 'v1.2.3',
						'version'              => '1.2.3',
						'prerelease'           => false,
						'published_at'         => '2026-09-06T12:00:00Z',
						'expected_asset_names' => array( 'example.zip' ),
						'details_url'          => 'https://github.com/owner/example/releases/tag/v1.2.3',
					),
				),
				'not_modified' => false,
			)
		); }
	private function archive(): string {
		$path = tempnam( sys_get_temp_dir(), 'p3-mapping-' );
		file_put_contents( $path, 'protocol3-bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Exact temporary structural-artifact fixture.
		return $path; }
	/**
	 * @return array<array-key,mixed>
	 */
	private function facts(): array {
		return array(
			'release_identity'       => '42',
			'tag'                    => 'v1.2.3',
			'version'                => '1.2.3',
			'commit_identity'        => str_repeat( 'a', 40 ),
			'package_root'           => 'example',
			'main_file'              => 'example.php',
			'fingerprint'            => 'v2:' . str_repeat( 'b', 64 ),
			'target_type'            => 'plugin',
			'channel'                => 'stable',
			'canonical_update_uri'   => 'https://github.com/owner/example',
			'repository_locator'     => 'owner/example',
			'repository_identity'    => '123456789',
			'maximum_artifact_bytes' => 52428800,
			'artifact_size'          => 15,
			'artifact_sha256'        => hash( 'sha256', 'protocol3-bytes' ),
		); }
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete public-artifact test double belongs beside the custody or mapping contract it exercises.
final class PublicReleaseRegistrarFixture {
	public ?\Closure $guard = null;
	public function with_operation_guard( callable $guard ): object {
		$this->guard = \Closure::fromCallable( $guard );
		return $this;
	}
	public function __construct( private PublicReleaseSourceFixture $source ) {}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Structural release-registrar fixture accepts the real contract arguments.
	public function releases( mixed ...$arguments ): object {
		return $this->source; }
}
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete public-artifact test double belongs beside the custody or mapping contract it exercises.
final class PublicReleaseSourceFixture {
	public int $list_calls                   = 0;
	public int $inspect_calls                = 0;
	public int $acquire_calls                = 0;
	public ?string $last_acquire_fingerprint = null;
	/**
	 * @param array<array-key,mixed> $acquire
	 * @param array<array-key,mixed> $inspect
	 * @param array<array-key,mixed> $release_list
	 */
	public function __construct(
		private array $release_list,
		private array $inspect,
		private array $acquire,
		private ?\Closure $on_acquire = null
	) {}
	/**
	 * @return array<array-key,mixed>
	 */
	public function list(): array {
		++$this->list_calls;
		return $this->release_list;
	}
	/**
	 * @return array<array-key,mixed>
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Structural release-source fixture preserves the public lookup signature.
	public function inspect( string $id, string $tag ): array {
		++$this->inspect_calls;
		return $this->inspect;
	}
	/**
	 * @return array<array-key,mixed>
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Structural release-source fixture preserves the public acquisition signature.
	public function acquire( string $id, string $tag, ?string $fingerprint = null ): array {
		++$this->acquire_calls;
		$this->last_acquire_fingerprint = $fingerprint;
		if ( null !== $this->on_acquire ) {
			( $this->on_acquire )();
		}
		return $this->acquire; }
}
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete public-artifact test double belongs beside the custody or mapping contract it exercises.
final class PublicReleaseArtifactFixture {
	public int $discard_calls = 0;

	public function __construct(
		private string $path,
		private bool $fail_first_discard = false,
		private bool $throw_on_discard = false
	) {} public function inspect( callable $reader ): mixed {
		return $reader( $this->path );
	} public function discard(): bool {
		++$this->discard_calls;
		if ( $this->throw_on_discard ) {
			throw new \RuntimeException( 'discard-exception-canary' );
		}
		if ( $this->fail_first_discard && 1 === $this->discard_calls ) {
			return false;
		}
		if ( is_file( $this->path ) ) {
			unlink( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact temporary structural-artifact fixture.
		} return ! file_exists( $this->path ); }
}

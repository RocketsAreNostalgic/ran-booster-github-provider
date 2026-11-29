<?php

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Isolated host-contract test stand-in for the Core-owned PreparedArtifact interface when Core vendor packages are not installed.
namespace RAN\WPBranchUpdater\V1\Contract;

/** Immutable archive facts required by the scoped WordPress mutation. */
interface PreparedPackageArtifact {

	public function get_path(): string;

	public function get_expected_version(): string;

	public function assert_unchanged(): void;
}

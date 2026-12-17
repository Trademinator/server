<?php

namespace App\Domain\Intelligence;

use Composer\InstalledVersions;
use RuntimeException;
use Trademinator\Profit\Algorithm;
use Trademinator\Profit\Calculator;
use Trademinator\Profit\PackageRevision;

/** Composer provenance and compatibility boundary for frozen Server replays. */
final class TournamentProfit
{
    public static function revision(): PackageRevision
    {
        return new PackageRevision(
            InstalledVersions::getPrettyVersion('trademinator/profit'),
            InstalledVersions::getReference('trademinator/profit'),
        );
    }

    /** @return array{algorithm: string, package: array{name: string, version: string, reference: string}} */
    public static function identity(): array
    {
        return ['algorithm' => Algorithm::ID, 'package' => self::revision()->toArray()];
    }

    public static function calculator(): Calculator
    {
        return new Calculator(self::revision());
    }

    public static function isShared(array $policy): bool
    {
        return ($policy['version'] ?? null) === TournamentBalanceComparison::VERSION;
    }

    /** Old manifests retain their original engine; an unknown contract never falls back. */
    public static function assertPolicy(array $policy): void
    {
        if (self::isShared($policy)) {
            if (! is_array($policy['profit'] ?? null) || ComparisonDigest::hash($policy['profit']) !== ComparisonDigest::hash(self::identity())
                || ! is_string($policy['base_asset'] ?? null) || $policy['base_asset'] === ''
                || ! is_string($policy['quote_asset'] ?? null) || $policy['quote_asset'] === ''
                || ($policy['minimum_profit'] ?? null) !== '0') {
                throw new RuntimeException('Frozen profit algorithm, package revision or currencies are incompatible with this worker.');
            }

            return;
        }
        if (! in_array($policy['version'] ?? null, [null, TournamentBalanceComparison::LEGACY_VERSION,
            TournamentBalanceComparison::PREVIOUS_VERSION], true) || array_key_exists('profit', $policy)) {
            throw new RuntimeException('Unknown or mixed historical profit contract.');
        }
    }

    /** Execution and currency inputs shared by candidates; actions are deliberately excluded. */
    public static function contract(array $policy): array
    {
        return array_intersect_key($policy, array_flip(['version', 'profit', 'initial_quote', 'base_asset', 'quote_asset',
            'policy', 'slippage_bps', 'minimum_profit', 'volume_participation', 'rules']));
    }

    public static function assertResultPolicy(array $result, array $policy): void
    {
        self::assertPolicy($policy);
        if (self::isShared($policy)) {
            if (! is_array($result['profit'] ?? null) || ComparisonDigest::hash($result['profit']) !== ComparisonDigest::hash($policy['profit'])
                || ($result['profit_contract_sha256'] ?? null) !== ComparisonDigest::hash(self::contract($policy))) {
                throw new RuntimeException('Replay result differs from the frozen profit contract.');
            }
        } elseif (array_key_exists('profit', $result)) {
            throw new RuntimeException('Shared profit result cannot enter a historical comparison.');
        }
    }

    /** Saved historical results remain comparable to each other, never to shared-engine results. */
    public static function assertComparable(array $left, array $right): void
    {
        $shared = array_key_exists('profit', $left) || array_key_exists('profit', $right);
        if (! $shared) {
            return;
        }
        if (! is_array($left['profit'] ?? null) || ! is_array($right['profit'] ?? null)
            || ComparisonDigest::hash($left['profit']) !== ComparisonDigest::hash($right['profit'])) {
            throw new RuntimeException('Cannot compare different profit algorithms or package revisions.');
        }
        foreach (['profit_contract_sha256', 'profit_window_sha256'] as $field) {
            if (! isset($left[$field], $right[$field]) || $left[$field] !== $right[$field]) {
                throw new RuntimeException('Cannot compare different profit algorithms, revisions, currencies or execution windows.');
            }
        }
    }
}

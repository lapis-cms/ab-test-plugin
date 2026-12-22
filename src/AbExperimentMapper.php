<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use InvalidArgumentException;

use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function mb_strlen;
use function preg_match;
use function round;
use function strtolower;
use function trim;

/**
 * Validates experiment inputs, hydrates database rows, and builds statistical results.
 *
 * @internal
 *
 * @phpstan-import-type Evaluation from Significance
 * @phpstan-type Experiment array{id: int, slug: string, name: string, status: string, variants: non-empty-list<string>, winner: ?string, created_at: string, updated_at: string}
 * @phpstan-type VariantStat array{variant: string, impressions: int, conversions: int, rate: float}
 * @phpstan-type ExperimentResult array{id: int, slug: string, name: string, status: string, variants: non-empty-list<string>, winner: ?string, created_at: string, updated_at: string, stats: list<VariantStat>, significance: Evaluation}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect small pure helpers for input validation, row hydration, and metrics mapping.
final class AbExperimentMapper
{
    /** Maximum length of an experiment slug. */
    private const int MAX_SLUG = 80;

    /** Maximum length of an experiment display name. */
    private const int MAX_NAME = 160;

    /** Maximum length of a variant identifier. */
    private const int MAX_VARIANT = 40;

    /**
     * Validates and normalizes an experiment slug (`a-z`, `0-9`, `-`, `_`, `:`).
     *
     * @throws InvalidArgumentException invalid slug format
     */
    public static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $valid = 1 === preg_match('/^[a-z0-9][a-z0-9:_-]*$/', $slug);

        if ('' === $slug || mb_strlen($slug) > self::MAX_SLUG || ! $valid) {
            throw new InvalidArgumentException('Experiment slug must start with a letter or number and contain only lowercase letters, numbers, hyphens, underscores, or colons.');
        }

        return $slug;
    }

    /**
     * Validates and trims an experiment display name.
     *
     * @throws InvalidArgumentException empty or overly long name
     */
    public static function normalizeName(string $name): string
    {
        $name = trim($name);

        if ('' === $name || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('Experiment name must be between 1 and 160 characters.');
        }

        return $name;
    }

    /**
     * Validates and deduplicates experiment variants (minimum 2).
     *
     * @param list<string> $variants
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException fewer than 2 valid unique variants or invalid variant name
     */
    public static function normalizeVariants(array $variants): array
    {
        $clean = [];

        foreach ($variants as $variant) {
            $normalized = strtolower(trim($variant));

            if ('' === $normalized) {
                continue;
            }

            $valid = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $normalized);

            if (mb_strlen($normalized) > self::MAX_VARIANT || ! $valid) {
                throw new InvalidArgumentException("Invalid variant '{$normalized}'.");
            }

            if (! in_array($normalized, $clean, strict: true)) {
                $clean[] = $normalized;
            }
        }

        if (count($clean) < 2) {
            throw new InvalidArgumentException('An experiment requires at least 2 unique variants.');
        }

        return $clean;
    }

    /**
     * Hydrates a database row into a typed Experiment array.
     *
     * @param array<string, mixed> $row
     *
     * @return Experiment
     */
    public static function hydrate(array $row): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode(self::asString($row['variants'] ?? '[]'), associative: true);
        $variants = self::extractVariants($decoded);
        /** @var mixed $rawWinner */
        $rawWinner = $row['winner'] ?? null;

        return [
            'id' => self::asInt($row['id'] ?? 0),
            'slug' => self::asString($row['slug'] ?? ''),
            'name' => self::asString($row['name'] ?? ''),
            'status' => self::asString($row['status'] ?? 'running'),
            'variants' => [] === $variants ? ['a', 'b'] : array_values($variants),
            'winner' => is_string($rawWinner) && '' !== $rawWinner ? $rawWinner : null,
            'created_at' => self::asString($row['created_at'] ?? ''),
            'updated_at' => self::asString($row['updated_at'] ?? ''),
        ];
    }

    /**
     * Combines an experiment with its per-variant stats and two-proportion significance.
     *
     * @param Experiment $experiment
     * @param array<string, array{impressions: int, conversions: int}> $byVariant
     *
     * @return ExperimentResult
     *
     * @pure
     */
    public static function buildResult(array $experiment, array $byVariant): array
    {
        $stats = [];

        foreach ($experiment['variants'] as $variant) {
            $counts = $byVariant[$variant] ?? ['impressions' => 0, 'conversions' => 0];
            $impressions = $counts['impressions'];
            $conversions = $counts['conversions'];
            $rate = $impressions > 0 ? round(($conversions / $impressions) * 100.0, precision: 2) : 0.0;

            $stats[] = [
                'variant' => $variant,
                'impressions' => $impressions,
                'conversions' => $conversions,
                'rate' => $rate,
            ];
        }

        $first = $stats[0];
        $second = $stats[1] ?? ['variant' => 'b', 'impressions' => 0, 'conversions' => 0, 'rate' => 0.0];
        $eval = Significance::evaluate($first['impressions'], $first['conversions'], $second['impressions'], $second['conversions']);
        $leader = match ($eval['leader']) {
            'a' => $first['variant'],
            'b' => $second['variant'],
            default => null,
        };

        return [
            ...$experiment,
            'stats' => $stats,
            'significance' => [
                'zScore' => $eval['zScore'],
                'confidence' => $eval['confidence'],
                'significant' => $eval['significant'],
                'leader' => $leader,
            ],
        ];
    }

    /**
     * Safely coerces a database column value to string.
     *
     * @pure
     */
    public static function asString(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => '',
        };
    }

    /**
     * Safely coerces a database column value to int.
     *
     * @pure
     */
    public static function asInt(mixed $value): int
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) && is_numeric($value) => (int) $value,
            default => 0,
        };
    }

    /**
     * Extracts non-empty string variants from decoded JSON.
     *
     * @return list<string>
     *
     * @pure
     */
    private static function extractVariants(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            return [];
        }

        $variants = [];

        /** @var mixed $item */
        foreach ($decoded as $item) {
            if (! is_string($item) || '' === $item) {
                continue;
            }

            $variants[] = $item;
        }

        return $variants;
    }
}

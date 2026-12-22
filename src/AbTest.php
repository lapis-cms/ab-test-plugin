<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Http\PageCache;

use function count;
use function in_array;
use function json_encode;
use function random_int;
use function strtolower;
use function trim;

/**
 * Core A/B testing service: experiment CRUD, sticky variant assignment,
 * impression/conversion tracking, and per-experiment statistical results.
 *
 * @api
 *
 * @phpstan-import-type Experiment from AbExperimentMapper
 * @phpstan-import-type ExperimentResult from AbExperimentMapper
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect core A/B experiment service covering CRUD, assignment, stats, and results.
final readonly class AbTest
{
    /** Cookie holding sticky assignments (`slug=variant|slug2=variant2`). */
    public const string COOKIE = 'lapis_ab';

    /** Allowed lifecycle statuses for an experiment. */
    public const array STATUSES = ['running', 'paused', 'completed'];

    /** Database connection and page cache flushed whenever experiments change. */
    public function __construct(
        private Db $db,
        private PageCache $cache,
    ) {}

    /**
     * Creates a new running experiment and initializes zeroed stats rows for every variant.
     *
     * @param list<string> $variants
     *
     * @return Experiment
     *
     * @throws InvalidArgumentException invalid slug, name, variants, or duplicate slug
     */
    public function create(string $slug, string $name, array $variants = ['a', 'b']): array
    {
        $slug = AbExperimentMapper::normalizeSlug($slug);
        $name = AbExperimentMapper::normalizeName($name);
        $cleanVariants = AbExperimentMapper::normalizeVariants($variants);
        $existing = $this->find($slug);

        if (null !== $existing) {
            throw new InvalidArgumentException("Experiment '{$slug}' already exists.");
        }

        $now = Db::now();
        $encoded = (string) json_encode($cleanVariants);
        $id = 0;

        $this->db->transaction(function () use ($slug, $name, $encoded, $now, $cleanVariants, &$id): void {
            $id = $this->db->insert('ab_experiments', [
                'slug' => $slug,
                'name' => $name,
                'status' => 'running',
                'variants' => $encoded,
                'winner' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($cleanVariants as $variant) {
                $this->db->upsert(
                    'ab_stats',
                    ['experiment_slug' => $slug, 'variant' => $variant, 'impressions' => 0, 'conversions' => 0],
                    ['experiment_slug', 'variant'],
                    ['variant'],
                );
            }
        });

        $this->cache->flush();

        return [
            'id' => $id,
            'slug' => $slug,
            'name' => $name,
            'status' => 'running',
            'variants' => $cleanVariants,
            'winner' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Changes an experiment's status (`running`, `paused`, `completed`) and optional winner.
     *
     * @return Experiment
     *
     * @throws InvalidArgumentException unknown experiment, invalid status, or unknown winner variant
     */
    public function setStatus(string $slug, string $status, ?string $winner = null): array
    {
        $slug = strtolower(trim($slug));
        $status = strtolower(trim($status));

        if (! in_array($status, self::STATUSES, strict: true)) {
            throw new InvalidArgumentException("Invalid status '{$status}'.");
        }

        $experiment = $this->find($slug);

        if (null === $experiment) {
            throw new InvalidArgumentException("Experiment '{$slug}' not found.");
        }

        $resolvedWinner = null;

        if ('completed' === $status) {
            $candidate = null !== $winner && '' !== trim($winner) ? strtolower(trim($winner)) : $experiment['winner'];

            if (null !== $candidate && ! in_array($candidate, $experiment['variants'], strict: true)) {
                throw new InvalidArgumentException("Variant '{$candidate}' is not part of experiment '{$slug}'.");
            }

            $resolvedWinner = $candidate;
        }

        $now = Db::now();

        $this->db->update(
            'ab_experiments',
            ['status' => $status, 'winner' => $resolvedWinner, 'updated_at' => $now],
            'slug = ?',
            [$slug],
        );

        $this->cache->flush();

        return [
            ...$experiment,
            'status' => $status,
            'winner' => $resolvedWinner,
            'updated_at' => $now,
        ];
    }

    /** Deletes an experiment and its metrics. */
    public function delete(string $slug): bool
    {
        $slug = strtolower(trim($slug));

        if ('' === $slug) {
            return false;
        }

        $existing = $this->find($slug);

        if (null === $existing) {
            return false;
        }

        $this->db->transaction(function () use ($slug): void {
            $this->db->run('DELETE FROM ab_stats WHERE experiment_slug = ?', [$slug]);
            $this->db->run('DELETE FROM ab_experiments WHERE slug = ?', [$slug]);
        });

        $this->cache->flush();

        return true;
    }

    /**
     * Finds a single experiment by slug.
     *
     * @return ?Experiment
     */
    public function find(string $slug): ?array
    {
        $slug = strtolower(trim($slug));

        if ('' === $slug) {
            return null;
        }

        $row = $this->db->first(
            'SELECT id, slug, name, status, variants, winner, created_at, updated_at FROM ab_experiments WHERE slug = ?',
            [$slug],
        );

        return null === $row ? null : AbExperimentMapper::hydrate($row);
    }

    /** Whether at least one experiment is currently running. */
    public function hasRunning(): bool
    {
        return null !== $this->db->first("SELECT 1 AS running FROM ab_experiments WHERE status = 'running' LIMIT 1");
    }

    /**
     * Resolves a visitor's variant for an experiment:
     * - completed: always returns the declared winner (or first variant), no impression counted
     * - paused: returns sticky cookie variant (or first variant), no impression counted
     * - running: returns valid sticky cookie variant without recounting, or assigns randomly and counts an impression
     */
    public function assign(string $slug, ?string $cookieValue = null): string
    {
        $experiment = $this->find($slug);

        if (null === $experiment) {
            return 'a';
        }

        $variants = $experiment['variants'];

        if ('completed' === $experiment['status']) {
            $winner = $experiment['winner'];

            return null !== $winner && in_array($winner, $variants, strict: true) ? $winner : $variants[0];
        }

        $sticky = AbCookie::extractVariant($experiment['slug'], $variants, $cookieValue);

        if ('paused' === $experiment['status']) {
            return $sticky ?? $variants[0];
        }

        if (null !== $sticky) {
            return $sticky;
        }

        $chosen = $variants[random_int(0, count($variants) - 1)] ?? $variants[0];
        $this->recordImpression($experiment['slug'], $chosen);

        return $chosen;
    }

    /** Increments impressions for a variant of an experiment. */
    public function recordImpression(string $slug, string $variant): void
    {
        $slug = strtolower(trim($slug));
        $variant = strtolower(trim($variant));

        if ('' === $slug || '' === $variant) {
            return;
        }

        $this->db->upsert(
            'ab_stats',
            ['experiment_slug' => $slug, 'variant' => $variant, 'impressions' => 1, 'conversions' => 0],
            ['experiment_slug', 'variant'],
            ['impressions' => ':old.impressions + 1'],
        );
    }

    /** Records a conversion when the experiment is running and the variant is valid. */
    public function recordConversion(string $slug, string $variant): bool
    {
        $slug = strtolower(trim($slug));
        $variant = strtolower(trim($variant));

        if ('' === $slug || '' === $variant) {
            return false;
        }

        $experiment = $this->find($slug);

        if (null === $experiment || 'running' !== $experiment['status'] || ! in_array($variant, $experiment['variants'], strict: true)) {
            return false;
        }

        $this->db->upsert(
            'ab_stats',
            ['experiment_slug' => $slug, 'variant' => $variant, 'impressions' => 0, 'conversions' => 1],
            ['experiment_slug', 'variant'],
            ['conversions' => ':old.conversions + 1'],
        );

        return true;
    }

    /**
     * All experiments (newest first) with per-variant metrics and statistical significance.
     *
     * @return list<ExperimentResult>
     */
    public function results(): array
    {
        $rows = $this->db->all('SELECT id, slug, name, status, variants, winner, created_at, updated_at FROM ab_experiments ORDER BY id DESC');
        $statRows = $this->db->all('SELECT experiment_slug, variant, impressions, conversions FROM ab_stats');

        /** @var array<string, array<string, array{impressions: int, conversions: int}>> $indexed */
        $indexed = [];

        foreach ($statRows as $row) {
            $expSlug = AbExperimentMapper::asString($row['experiment_slug'] ?? '');
            $variant = AbExperimentMapper::asString($row['variant'] ?? '');
            $indexed[$expSlug][$variant] = [
                'impressions' => AbExperimentMapper::asInt($row['impressions'] ?? 0),
                'conversions' => AbExperimentMapper::asInt($row['conversions'] ?? 0),
            ];
        }

        $results = [];

        foreach ($rows as $row) {
            $experiment = AbExperimentMapper::hydrate($row);
            $results[] = AbExperimentMapper::buildResult($experiment, $indexed[$experiment['slug']] ?? []);
        }

        return $results;
    }
}

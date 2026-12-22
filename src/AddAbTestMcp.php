<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Events\McpRegistering;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Tempest\EventBus\EventHandler;

use function array_key_exists;
use function count;
use function is_array;
use function is_string;
use function strtolower;
use function trim;

/**
 * Registers A/B testing MCP tools (`ab_tests_list`, `ab_test_results`,
 * `ab_test_create`, `ab_test_status`) when Lapis assembles its MCP registry.
 *
 * @internal
 *
 * @phpstan-import-type ExperimentResult from AbExperimentMapper
 */
final readonly class AddAbTestMcp
{
    /** Experiment store and audit log for MCP mutations. */
    public function __construct(
        private AbTest $abTest,
        private AuditLog $audit,
    ) {}

    /** Registers all A/B testing tools on the MCP server. */
    #[EventHandler]
    public function __invoke(McpRegistering $event): void
    {
        $event->tool(new McpTool(
            name: 'ab_tests_list',
            description: 'Lists all A/B experiments with their variants, status, winner, conversion metrics, and statistical significance.',
            properties: [],
            required: [],
            handler: $this->listExperiments(...),
            readOnly: true,
            idempotent: true,
        ));

        $event->tool(new McpTool(
            name: 'ab_test_results',
            description: 'Returns metrics and two-proportion z-test significance for a single A/B experiment by slug.',
            properties: [
                'slug' => ['type' => 'string', 'description' => 'Experiment slug (e.g. "hero-cta").'],
            ],
            required: ['slug'],
            handler: $this->experimentResults(...),
            readOnly: true,
            idempotent: true,
        ));

        $event->tool(new McpTool(
            name: 'ab_test_create',
            description: 'Creates a new running A/B experiment with at least two variants (defaults to ["a", "b"]).',
            properties: [
                'slug' => ['type' => 'string', 'description' => 'Unique experiment slug (lowercase letters, digits, hyphens, underscores, or colons).'],
                'name' => ['type' => 'string', 'description' => 'Human-readable experiment display name.'],
                'variants' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Variant identifiers (at least 2 unique entries; defaults to ["a", "b"]).',
                ],
            ],
            required: ['slug', 'name'],
            handler: $this->createExperiment(...),
            readOnly: false,
            destructive: false,
            idempotent: false,
            ability: 'settings',
        ));

        $event->tool(new McpTool(
            name: 'ab_test_status',
            description: 'Updates an A/B experiment status (running, paused, or completed) and optional winning variant.',
            properties: [
                'slug' => ['type' => 'string', 'description' => 'Experiment slug.'],
                'status' => ['type' => 'string', 'enum' => AbTest::STATUSES, 'description' => 'Target status: running, paused, or completed.'],
                'winner' => ['type' => 'string', 'description' => 'Optional winning variant when marking the experiment completed.'],
            ],
            required: ['slug', 'status'],
            handler: $this->updateStatus(...),
            readOnly: false,
            destructive: false,
            idempotent: true,
            ability: 'settings',
        ));
    }

    /**
     * Lists every A/B experiment with stats and significance.
     *
     * @return array{count: int, experiments: list<ExperimentResult>}
     */
    private function listExperiments(): array
    {
        $experiments = $this->abTest->results();

        return [
            'count' => count($experiments),
            'experiments' => $experiments,
        ];
    }

    /**
     * Returns stats and statistical significance for one experiment.
     *
     * @param array<string, mixed> $args
     * @return ExperimentResult
     * @throws McpException when the slug is missing or does not match an experiment
     */
    private function experimentResults(array $args): array
    {
        $slug = strtolower(self::requiredString($args, 'slug'));

        foreach ($this->abTest->results() as $result) {
            if ($result['slug'] === $slug) {
                return $result;
            }
        }

        throw McpException::tool("Experiment '{$slug}' not found.");
    }

    /**
     * Creates a new running A/B experiment.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid arguments or duplicate slug
     */
    private function createExperiment(array $args, McpContext $ctx): array
    {
        $slug = self::requiredString($args, 'slug');
        $name = self::requiredString($args, 'name');
        $variants = self::readVariants($args);

        try {
            $experiment = $this->abTest->create($slug, $name, $variants);
        } catch (InvalidArgumentException $exception) {
            throw McpException::tool($exception->getMessage());
        }

        $this->audit->record(
            action: 'mcp.ab_test_create',
            subject: $experiment['name'],
            detail: $ctx->auditDetail(['slug' => $experiment['slug'], 'variants' => $experiment['variants']]),
            userId: $ctx->userId,
        );

        return ['experiment' => $experiment];
    }

    /**
     * Updates an experiment's lifecycle status and optional winner.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException on invalid slug, status, or winner variant
     */
    private function updateStatus(array $args, McpContext $ctx): array
    {
        $slug = self::requiredString($args, 'slug');
        $status = self::requiredString($args, 'status');
        $winner = self::optionalString($args, 'winner');

        try {
            $experiment = $this->abTest->setStatus($slug, $status, $winner);
        } catch (InvalidArgumentException $exception) {
            throw McpException::tool($exception->getMessage());
        }

        $this->audit->record(
            action: 'mcp.ab_test_status',
            subject: $experiment['name'],
            detail: $ctx->auditDetail([
                'slug' => $experiment['slug'],
                'status' => $experiment['status'],
                'winner' => $experiment['winner'],
            ]),
            userId: $ctx->userId,
        );

        return ['experiment' => $experiment];
    }

    /**
     * Extracts a required non-empty string argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the argument is missing or not a non-empty string
     */
    private static function requiredString(array $args, string $key): string
    {
        $value = self::optionalString($args, $key);

        if (null === $value || '' === trim($value)) {
            throw McpException::tool("Missing required string argument '{$key}'.");
        }

        return trim($value);
    }

    /**
     * Extracts an optional string argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when present and not a string
     */
    private static function optionalString(array $args, string $key): ?string
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return null;
        }

        if (! is_string($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be a string.");
        }

        return $args[$key];
    }

    /**
     * Extracts optional string variants list, defaulting to `['a', 'b']`.
     *
     * @param array<string, mixed> $args
     * @return list<string>
     * @throws McpException when variants is not an array of strings
     */
    private static function readVariants(array $args): array
    {
        if (! array_key_exists('variants', $args) || null === $args['variants']) {
            return ['a', 'b'];
        }

        if (! is_array($args['variants'])) {
            throw McpException::tool("Argument 'variants' must be an array of strings.");
        }

        $variants = [];

        /** @var mixed $item */
        foreach ($args['variants'] as $item) {
            if (! is_string($item)) {
                throw McpException::tool("Every item in 'variants' must be a string.");
            }

            $variants[] = $item;
        }

        return $variants;
    }
}

<?php

declare(strict_types=1);

namespace Lapis\AbTest\Tests;

use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpServer;
use Lapis\Testing\LapisTestCase;

use function is_array;
use function json_decode;
use function json_encode;

/** Runs the A/B testing plugin tests against the small starter site in tests/site. */
abstract class TestCase extends LapisTestCase
{
    /** The small site the tests run on. */
    protected ?string $siteRoot = __DIR__ . '/site';

    /**
     * Dispatches one JSON-RPC 2.0 payload through Lapis's MCP server and decodes the reply.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function mcpRpc(array $payload, ?McpContext $context = null): array
    {
        $server = $this->container->get(McpServer::class);
        $raw = (string) $server->handleMessage((string) json_encode($payload), $context);
        /** @var mixed $decoded */
        $decoded = json_decode($raw, associative: true);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Invokes a single MCP tool and returns its `result` payload.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function mcpTool(string $name, array $arguments = [], ?McpContext $context = null): array
    {
        $reply = $this->mcpRpc(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]],
            $context,
        );
        /** @var mixed $result */
        $result = $reply['result'] ?? [];

        /** @var array<string, mixed> */
        return is_array($result) ? $result : [];
    }
}

<?php

declare(strict_types=1);

use Lapis\AbTest\AbTest;
use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Mcp\McpContext;

use function Tempest\Container\get;

it('exposes A/B test MCP tools in tools/list and filters them in read-only mode', function () {
    $fullCtx = new McpContext(transport: 'stdio', readOnly: false);
    $roCtx = new McpContext(transport: 'stdio', readOnly: true);

    $fullTools = $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $fullCtx)['result']['tools'];
    $fullByName = [];

    foreach ($fullTools as $tool) {
        $fullByName[$tool['name']] = $tool;
    }

    expect($fullByName)
        ->toHaveKeys(['ab_tests_list', 'ab_test_results', 'ab_test_create', 'ab_test_status'])
        ->and($fullByName['ab_tests_list']['annotations']['readOnlyHint'])
        ->toBeTrue()
        ->and($fullByName['ab_tests_list']['annotations']['idempotentHint'])
        ->toBeTrue()
        ->and($fullByName['ab_test_results']['annotations']['readOnlyHint'])
        ->toBeTrue()
        ->and($fullByName['ab_test_create']['annotations']['readOnlyHint'])
        ->toBeFalse()
        ->and($fullByName['ab_test_create']['annotations']['destructiveHint'])
        ->toBeFalse()
        ->and($fullByName['ab_test_status']['annotations']['idempotentHint'])
        ->toBeTrue();

    $roNames = array_column(
        $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $roCtx)['result']['tools'],
        'name',
    );

    expect($roNames)
        ->toContain('ab_tests_list', 'ab_test_results')
        ->not->toContain('ab_test_create', 'ab_test_status');

    $blocked = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'ab_test_create', 'arguments' => ['slug' => 'blocked', 'name' => 'Blocked']],
        ],
        $roCtx,
    );

    expect($blocked['result']['isError'])
        ->toBeTrue()
        ->and($blocked['result']['content'][0]['text'])
        ->toContain('read-only');
});

it('restricts ab_test_create and ab_test_status to admins while allowing editors to read', function () {
    $this->actingAsEditor('editor@example.com', Role::Editor);
    $editor = get(Auth::class)->user();
    $editorCtx = new McpContext(transport: 'http', readOnly: false, userId: $editor['id'], userName: $editor['name'], role: Role::Editor->value);

    $editorNames = array_column(
        $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $editorCtx)['result']['tools'],
        'name',
    );
    expect($editorNames)->toContain('ab_tests_list', 'ab_test_results')->not->toContain('ab_test_create', 'ab_test_status');

    $editorCreate = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'ab_test_create', 'arguments' => ['slug' => 'editor-denied', 'name' => 'Denied']],
        ],
        $editorCtx,
    );
    $editorStatus = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'ab_test_status', 'arguments' => ['slug' => 'editor-denied', 'status' => 'paused']],
        ],
        $editorCtx,
    );
    expect($editorCreate['result']['isError'])->toBeTrue()->and($editorStatus['result']['isError'])->toBeTrue();

    $this->actingAsEditor('admin@example.com', Role::Admin);
    $admin = get(Auth::class)->user();
    $adminCtx = new McpContext(transport: 'http', readOnly: false, userId: $admin['id'], userName: $admin['name'], role: Role::Admin->value);

    $adminNames = array_column(
        $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], $adminCtx)['result']['tools'],
        'name',
    );
    expect($adminNames)->toContain('ab_tests_list', 'ab_test_results', 'ab_test_create', 'ab_test_status');

    $adminCreate = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => ['name' => 'ab_test_create', 'arguments' => ['slug' => 'admin-ok', 'name' => 'Admin Allowed']],
        ],
        $adminCtx,
    );
    expect($adminCreate['result']['isError'])
        ->toBeFalse()
        ->and($adminCreate['result']['structuredContent']['experiment']['slug'])
        ->toBe('admin-ok');

    $logs = get(AuditLog::class)->list(action: 'mcp.ab_test_create');
    expect($logs['total'])->toBe(1)->and($logs['items'][0]['user_id'])->toBe($admin['id']);
});

it('supports ab_test_create, ab_tests_list, ab_test_results, and ab_test_status round-trip via McpServer', function () {
    $ctx = new McpContext(transport: 'stdio', readOnly: false);

    $created = $this->mcpTool('ab_test_create', ['slug' => 'hero-cta', 'name' => 'Hero CTA', 'variants' => ['control', 'bold']], $ctx);
    expect($created['isError'])
        ->toBeFalse()
        ->and($created['structuredContent']['experiment'])
        ->toMatchArray(['slug' => 'hero-cta', 'name' => 'Hero CTA', 'status' => 'running', 'variants' => ['control', 'bold'], 'winner' => null]);

    $defaulted = $this->mcpTool('ab_test_create', ['slug' => 'footer-cta', 'name' => 'Footer CTA'], $ctx);
    expect($defaulted['isError'])->toBeFalse()->and($defaulted['structuredContent']['experiment']['variants'])->toBe(['a', 'b']);

    $listed = $this->mcpTool('ab_tests_list', context: $ctx);
    expect($listed['isError'])
        ->toBeFalse()
        ->and($listed['structuredContent']['count'])
        ->toBe(2)
        ->and(array_column($listed['structuredContent']['experiments'], 'slug'))
        ->toContain('hero-cta', 'footer-cta');
});

it('returns statistical significance via ab_test_results and updates status and winner via ab_test_status', function () {
    $ctx = new McpContext(transport: 'stdio', readOnly: false);
    $ab = get(AbTest::class);
    $ab->create('hero-cta', 'Hero CTA', ['control', 'bold']);

    for ($i = 0; $i < 40; $i++) {
        $ab->recordImpression('hero-cta', 'control');
        $ab->recordImpression('hero-cta', 'bold');
    }

    for ($i = 0; $i < 16; $i++) {
        if ($i < 4) {
            $ab->recordConversion('hero-cta', 'control');
        }

        $ab->recordConversion('hero-cta', 'bold');
    }

    $results = $this->mcpTool('ab_test_results', ['slug' => 'hero-cta'], $ctx);
    expect($results['isError'])
        ->toBeFalse()
        ->and($results['structuredContent']['slug'])
        ->toBe('hero-cta')
        ->and($results['structuredContent']['significance']['significant'])
        ->toBeTrue()
        ->and($results['structuredContent']['significance']['leader'])
        ->toBe('bold');

    $paused = $this->mcpTool('ab_test_status', ['slug' => 'hero-cta', 'status' => 'paused'], $ctx);
    $completed = $this->mcpTool('ab_test_status', ['slug' => 'hero-cta', 'status' => 'completed', 'winner' => 'bold'], $ctx);
    expect($paused['structuredContent']['experiment']['status'])
        ->toBe('paused')
        ->and($completed['structuredContent']['experiment']['status'])
        ->toBe('completed')
        ->and($completed['structuredContent']['experiment']['winner'])
        ->toBe('bold');
});

it('maps invalid arguments and unknown experiments to MCP tool errors', function () {
    $ctx = new McpContext(transport: 'stdio', readOnly: false);
    $call = fn (string $name, array $args = []): array => $this->mcpRpc(
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]],
        $ctx,
    )['result'];

    get(AbTest::class)->create('hero-cta', 'Hero CTA', ['a', 'b']);

    expect($call('ab_test_create', ['slug' => 'hero-cta', 'name' => 'Duplicate'])['isError'])
        ->toBeTrue()
        ->and($call('ab_test_results', ['slug' => 'does-not-exist'])['isError'])
        ->toBeTrue()
        ->and($call('ab_test_status', ['slug' => 'hero-cta', 'status' => 'completed', 'winner' => 'unknown'])['isError'])
        ->toBeTrue()
        ->and($call('ab_test_status', ['slug' => 'hero-cta', 'status' => 'invalid'])['isError'])
        ->toBeTrue();
});

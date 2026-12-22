<?php

declare(strict_types=1);

use Lapis\AbTest\AbTest;
use Lapis\AbTest\Significance;
use Lapis\Database\Db;
use Lapis\Events\FormSubmitted;
use Lapis\Http\PageCache;
use Lapis\LapisConfig;
use Tempest\Http\GenericRequest;
use Tempest\Http\Method;
use Tempest\Http\Request;
use Tempest\Http\Status;

use function Tempest\Container\get;
use function Tempest\EventBus\event;

it('is discovered by Lapis and runs its database migration', function () {
    $this->assertPluginLoaded('ab-test');

    $tables = get(Db::class)->tables();
    expect($tables)->toContain('ab_experiments')->toContain('ab_stats');
});

it('supports experiment CRUD, status transitions, winner validation, and deletion', function () {
    $ab = get(AbTest::class);

    $created = $ab->create('hero-cta', 'Hero CTA Test', ['a', 'b']);
    expect($created)
        ->toMatchArray([
            'slug' => 'hero-cta',
            'name' => 'Hero CTA Test',
            'status' => 'running',
            'variants' => ['a', 'b'],
            'winner' => null,
        ])
        ->and($created['id'])
        ->toBeGreaterThan(0);

    expect(static fn (): array => $ab->create('hero-cta', 'Duplicate'))->toThrow(InvalidArgumentException::class);
    expect(static fn (): array => $ab->create('bad slug!', 'Invalid'))->toThrow(InvalidArgumentException::class);
    expect(static fn (): array => $ab->create('one-var', 'Only One', ['a']))->toThrow(InvalidArgumentException::class);

    $paused = $ab->setStatus('hero-cta', 'paused');
    expect($paused['status'])->toBe('paused')->and($paused['winner'])->toBeNull();

    expect(static fn (): array => $ab->setStatus('hero-cta', 'completed', 'unknown'))->toThrow(InvalidArgumentException::class);

    $completed = $ab->setStatus('hero-cta', 'completed', 'b');
    expect($completed['status'])->toBe('completed')->and($completed['winner'])->toBe('b');

    $resumed = $ab->setStatus('hero-cta', 'running');
    expect($resumed['status'])->toBe('running')->and($resumed['winner'])->toBeNull();

    expect($ab->delete('hero-cta'))
        ->toBeTrue()
        ->and($ab->find('hero-cta'))
        ->toBeNull()
        ->and(get(Db::class)->all('SELECT * FROM ab_stats WHERE experiment_slug = ?', ['hero-cta']))
        ->toBeEmpty()
        ->and($ab->delete('hero-cta'))
        ->toBeFalse();
});

it('assigns sticky variants, counts impressions only on new assignments, and respects completed winners', function () {
    $ab = get(AbTest::class);
    $ab->create('hero-cta', 'Hero CTA', ['a', 'b']);

    // New assignment picks a valid variant and records 1 impression.
    $assigned = $ab->assign('hero-cta');
    expect($assigned)->toBeIn(['a', 'b']);

    $results = $ab->results();
    $totalImpressions = array_sum(array_column($results[0]['stats'], 'impressions'));
    expect($totalImpressions)->toBe(1);

    // Sticky cookie keeps the visitor on 'b' without incrementing impressions.
    expect($ab->assign('hero-cta', 'b'))
        ->toBe('b')
        ->and($ab->assign('hero-cta', 'hero-cta=a'))
        ->toBe('a');

    $afterSticky = array_sum(array_column($ab->results()[0]['stats'], 'impressions'));
    expect($afterSticky)->toBe(1);

    // Paused experiments do not record impressions.
    $ab->setStatus('hero-cta', 'paused');
    expect($ab->assign('hero-cta'))->toBe('a');
    expect(array_sum(array_column($ab->results()[0]['stats'], 'impressions')))->toBe(1);

    // Completed winner overrides any sticky cookie and does not record impressions.
    $ab->setStatus('hero-cta', 'completed', 'b');
    expect($ab->assign('hero-cta', 'a'))
        ->toBe('b')
        ->and($ab->assign('hero-cta'))
        ->toBe('b');
    expect(array_sum(array_column($ab->results()[0]['stats'], 'impressions')))->toBe(1);
});

it('counts impressions, conversions, and conversion rates accurately', function () {
    $ab = get(AbTest::class);
    $ab->create('pricing-cta', 'Pricing CTA', ['control', 'bold']);

    for ($i = 0; $i < 40; $i++) {
        $ab->recordImpression('pricing-cta', 'control');
        $ab->recordImpression('pricing-cta', 'bold');
    }

    for ($i = 0; $i < 4; $i++) {
        expect($ab->recordConversion('pricing-cta', 'control'))->toBeTrue();
    }

    for ($i = 0; $i < 16; $i++) {
        expect($ab->recordConversion('pricing-cta', 'bold'))->toBeTrue();
    }

    expect($ab->recordConversion('pricing-cta', 'invalid'))->toBeFalse();

    $result = $ab->results()[0];
    expect($result['stats'])
        ->toBe([
            ['variant' => 'control', 'impressions' => 40, 'conversions' => 4, 'rate' => 10.0],
            ['variant' => 'bold', 'impressions' => 40, 'conversions' => 16, 'rate' => 40.0],
        ])
        ->and($result['significance']['significant'])
        ->toBeTrue()
        ->and($result['significance']['leader'])
        ->toBe('bold');

    // Paused experiments ignore new conversions.
    $ab->setStatus('pricing-cta', 'paused');
    expect($ab->recordConversion('pricing-cta', 'bold'))->toBeFalse();
});

it('evaluates statistical significance with a pure-PHP two-proportion z-test', function () {
    // Zero impressions: safe baseline.
    expect(Significance::evaluate(0, 0, 50, 10))->toBe([
        'zScore' => 0.0,
        'confidence' => 0.0,
        'significant' => false,
        'leader' => null,
    ]);

    // Equal conversion rates: z = 0, not significant.
    expect(Significance::evaluate(100, 20, 100, 20))->toBe([
        'zScore' => 0.0,
        'confidence' => 0.0,
        'significant' => false,
        'leader' => null,
    ]);

    // Fewer than 30 impressions per variant cannot be significant even with a huge gap.
    $tooSmall = Significance::evaluate(25, 2, 25, 20);
    expect($tooSmall['significant'])->toBeFalse()->and($tooSmall['leader'])->toBe('b');

    // Clear winner for B with >= 30 impressions per variant.
    $winnerB = Significance::evaluate(200, 20, 200, 42);
    expect($winnerB['significant'])
        ->toBeTrue()
        ->and($winnerB['leader'])
        ->toBe('b')
        ->and($winnerB['zScore'])
        ->toBeLessThan(-1.96)
        ->and($winnerB['confidence'])
        ->toBeGreaterThanOrEqual(95.0);

    // Clear winner for A with >= 30 impressions per variant.
    $winnerA = Significance::evaluate(150, 45, 150, 15);
    expect($winnerA['significant'])
        ->toBeTrue()
        ->and($winnerA['leader'])
        ->toBe('a')
        ->and($winnerA['zScore'])
        ->toBeGreaterThan(1.96)
        ->and($winnerA['confidence'])
        ->toBeGreaterThanOrEqual(99.0);

    // Small non-significant difference with >= 30 impressions per variant.
    $noise = Significance::evaluate(100, 10, 100, 12);
    expect($noise['significant'])
        ->toBeFalse()
        ->and(abs($noise['zScore']))
        ->toBeLessThan(1.96)
        ->and($noise['confidence'])
        ->toBeLessThan(95.0);
});

it('renders only the assigned <x-ab> variant, sets a sticky cookie, and prevents page cache bleed', function () {
    $ab = get(AbTest::class);
    $ab->create('hero-cta', 'Hero CTA', ['a', 'b']);

    // Enable page caching to verify running experiments never bleed across visitors.
    get(LapisConfig::class)->pageCache = true;

    $first = $this->visit('/ab-demo')->assertOk();
    $hasA = str_contains($first->body, 'Variant A CTA');
    $hasB = str_contains($first->body, 'Variant B CTA');

    expect($hasA xor $hasB)
        ->toBeTrue()
        ->and($first->headers['Cache-Control']->first())
        ->toContain('no-store')
        ->and($first->headers['Set-Cookie']->first())
        ->toContain(AbTest::COOKIE . '=')
        ->and(get(PageCache::class)->get('ab-demo'))
        ->toBeNull();

    // Subsequent visit with sticky cookie renders that exact variant with no extra impression.
    $stickyA = $this->visit('/ab-demo', headers: ['Cookie' => AbTest::COOKIE . '=hero-cta=a'])->assertOk();
    expect($stickyA->body)->toContain('Variant A CTA')->not->toContain('Variant B CTA');

    $stickyB = $this->visit('/ab-demo', headers: ['Cookie' => AbTest::COOKIE . '=hero-cta=b'])->assertOk();
    expect($stickyB->body)->toContain('Variant B CTA')->not->toContain('Variant A CTA');

    // Only the initial uncookied visit recorded an impression (not the two sticky visits, and not double-counted for two <x-ab> tags).
    expect(array_sum(array_column($ab->results()[0]['stats'], 'impressions')))->toBe(1);

    // Completed winner always renders the winner even when a cookie requests the losing variant.
    $ab->setStatus('hero-cta', 'completed', 'b');
    $completed = $this->visit('/ab-demo', headers: ['Cookie' => AbTest::COOKIE . '=hero-cta=a'])->assertOk();
    expect($completed->body)->toContain('Variant B CTA')->not->toContain('Variant A CTA');
});

it('records conversions via POST /lapis-ab/convert from explicit payload or sticky cookie', function () {
    $ab = get(AbTest::class);
    $ab->create('hero-cta', 'Hero CTA', ['a', 'b']);
    $ab->create('footer-cta', 'Footer CTA', ['a', 'b']);

    // Explicit payload.
    $this->http
        ->post('/lapis-ab/convert', ['experiment' => 'hero-cta', 'variant' => 'a'], headers: ['Content-Type' => 'application/json'])
        ->assertStatus(Status::NO_CONTENT);

    // Cookie-driven for a single named experiment.
    $this->http
        ->post(
            '/lapis-ab/convert',
            ['experiment' => 'hero-cta'],
            headers: ['Content-Type' => 'application/json', 'Cookie' => AbTest::COOKIE . '=hero-cta=b'],
        )
        ->assertStatus(Status::NO_CONTENT);

    // Pure cookie beacon (no payload) converts every running experiment in the cookie.
    $this->http
        ->post(
            '/lapis-ab/convert',
            [],
            headers: ['Content-Type' => 'application/json', 'Cookie' => AbTest::COOKIE . '=hero-cta=b|footer-cta=a'],
        )
        ->assertStatus(Status::NO_CONTENT);

    $bySlug = [];

    foreach ($ab->results() as $item) {
        $bySlug[$item['slug']] = $item['stats'];
    }

    expect($bySlug['hero-cta'][0]['conversions'])
        ->toBe(1)
        ->and($bySlug['hero-cta'][1]['conversions'])
        ->toBe(2)
        ->and($bySlug['footer-cta'][0]['conversions'])
        ->toBe(1);
});

it('tracks form submission conversions for visitor cookies and form:<name> experiments', function () {
    $ab = get(AbTest::class);
    $ab->create('hero-cta', 'Hero CTA', ['a', 'b']);
    $ab->create('form:contact', 'Contact Form', ['a', 'b']);

    $request = new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/contact',
        headers: ['Cookie' => AbTest::COOKIE . '=hero-cta=b|form%3Acontact=b'],
    );
    $this->container->singleton(Request::class, static fn (): Request => $request);

    event(new FormSubmitted('contact', 1, ['email' => 'visitor@example.com']));

    $bySlug = [];

    foreach ($ab->results() as $item) {
        $bySlug[$item['slug']] = $item['stats'];
    }

    // Both hero-cta (b) and form:contact (b) recorded exactly once.
    expect($bySlug['hero-cta'][1]['conversions'])
        ->toBe(1)
        ->and($bySlug['form:contact'][1]['conversions'])
        ->toBe(1)
        ->and($bySlug['form:contact'][0]['conversions'])
        ->toBe(0);

    // Without a cookie, a running form:<name> experiment still tracks a conversion on its default variant.
    $emptyRequest = new GenericRequest(method: Method::POST, uri: '/_lapis/forms/contact');
    $this->container->singleton(Request::class, static fn (): Request => $emptyRequest);

    event(new FormSubmitted('contact', 2, ['email' => 'second@example.com']));

    $bySlug = [];

    foreach ($ab->results() as $item) {
        $bySlug[$item['slug']] = $item['stats'];
    }

    expect($bySlug['form:contact'][0]['conversions'])->toBe(1);
});

it('protects the editor API with auth and CSRF and supports full experiment management', function () {
    // Guests are denied (401).
    $this->http->get('/_lapis/api/ab-test')->assertStatus(Status::UNAUTHORIZED);
    $this->http
        ->post('/_lapis/api/ab-test/create', ['slug' => 'hero-cta', 'name' => 'Hero'], headers: ['Content-Type' => 'application/json'])
        ->assertStatus(Status::UNAUTHORIZED);

    $this->actingAsEditor();

    // Missing CSRF token on writes is denied (403).
    $this->api()->post('ab-test/create', ['slug' => 'hero-cta', 'name' => 'Hero'], withToken: false)->assertStatus(Status::FORBIDDEN);
    $this->api()->post('ab-test/status', ['slug' => 'hero-cta', 'status' => 'paused'], withToken: false)->assertStatus(Status::FORBIDDEN);
    $this->api()->post('ab-test/delete', ['slug' => 'hero-cta'], withToken: false)->assertStatus(Status::FORBIDDEN);

    // Authenticated create, list, status update, editor state, and delete.
    $created = $this
        ->api()
        ->post('ab-test/create', ['slug' => 'hero-cta', 'name' => 'Hero CTA', 'variants' => ['a', 'b']])
        ->assertOk();
    expect($created->body['ok'])->toBeTrue()->and($created->body['experiment']['slug'])->toBe('hero-cta');

    // Duplicate create fails cleanly with 422.
    $this->api()->post('ab-test/create', ['slug' => 'hero-cta', 'name' => 'Hero CTA'])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $listed = $this->http->get('/_lapis/api/ab-test')->assertOk();
    expect($listed->body['ok'])->toBeTrue()->and($listed->body['experiments'])->toHaveCount(1);

    // Initial editor state includes the plugin's experiments.
    $editorState = $this->editorState('/');
    expect($editorState['plugins']['ab-test']['experiments'])->toHaveCount(1);

    $completed = $this->api()->post('ab-test/status', ['slug' => 'hero-cta', 'status' => 'completed', 'winner' => 'b'])->assertOk();
    expect($completed->body['experiment']['status'])->toBe('completed')->and($completed->body['experiment']['winner'])->toBe('b');

    $deleted = $this->api()->post('ab-test/delete', ['slug' => 'hero-cta'])->assertOk();
    expect($deleted->body['ok'])->toBeTrue()->and($deleted->body['deleted'])->toBeTrue()->and($deleted->body['experiments'])->toBeEmpty();
});

it('ships matching English and Hungarian translations and registers the editor script', function () {
    $extractKeys = static function (string $file): array {
        $raw = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $lines = false === $raw ? [] : $raw;
        $keys = [];

        foreach ($lines as $line) {
            $matches = [];
            if (1 !== preg_match('/^  ([a-z0-9_]+):/', $line, $matches)) {
                continue;
            }

            $keys[] = $matches[1];
        }

        return $keys;
    };

    $enKeys = $extractKeys(__DIR__ . '/../lang/messages.en.yml');
    $huKeys = $extractKeys(__DIR__ . '/../lang/messages.hu.yml');

    expect($enKeys)->not->toBeEmpty()->and($huKeys)->toBe($enKeys);

    $this->actingAsEditor();
    $state = $this->editorState('/');
    $scripts = $state['editorScripts'];
    expect(array_any($scripts, static fn (string $url): bool => str_starts_with($url, '/_lapis/plugins/ab-test/ab-test.js?')))->toBeTrue();
});

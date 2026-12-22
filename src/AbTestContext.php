<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Lapis\Http\PageCacheRules;
use Tempest\Container\Singleton;
use Tempest\Http\Request;

use function array_key_exists;
use function strtolower;
use function trim;

/**
 * Per-request A/B testing state: parses the visitor's cookie once, ensures multiple
 * `<x-ab>` tags for the same experiment on one page agree on the same variant and
 * record at most one impression, and tracks whether a `Set-Cookie` header must be sent.
 *
 * @internal
 */
#[Singleton]
final class AbTestContext
{
    /** @var array<string, string> assignments from the incoming cookie plus new ones */
    private array $cookies = [];

    /** @var array<string, string> memoized assignments for this request */
    private array $assigned = [];

    /** @var array<string, string> newly assigned variants that must be persisted in Set-Cookie */
    private array $pendingCookie = [];

    /** Whether a running experiment was rendered during this request. */
    private bool $runningOnPage = false;

    /** Resets per-request state from the incoming HTTP request. */
    public function reset(Request $request): void
    {
        $this->cookies = AbCookie::fromRequest($request);
        $this->assigned = [];
        $this->pendingCookie = [];
        $this->runningOnPage = false;
    }

    /** Resolves and memoizes the variant for an experiment during the current page render. */
    public function resolve(string $slug, AbTest $abTest, PageCacheRules $cacheRules): string
    {
        $slug = strtolower(trim($slug));

        if ('' === $slug) {
            return '';
        }

        if (array_key_exists($slug, $this->assigned)) {
            return $this->assigned[$slug];
        }

        $experiment = $abTest->find($slug);
        $running = null !== $experiment && 'running' === $experiment['status'];

        if ($running) {
            $cacheRules->enabled = false;
            $this->runningOnPage = true;
        }

        $existing = $this->cookies[$slug] ?? null;
        $variant = $abTest->assign($slug, $existing);
        $this->assigned[$slug] = $variant;

        if ($running && $existing !== $variant) {
            $this->cookies[$slug] = $variant;
            $this->pendingCookie[$slug] = $variant;
        }

        return $variant;
    }

    /**
     * Whether any running experiment was evaluated on the current page.
     *
     * @mutation-free
     */
    public function hasRunningOnPage(): bool
    {
        return $this->runningOnPage;
    }

    /**
     * Whether new sticky assignments need to be written via `Set-Cookie`.
     *
     * @mutation-free
     */
    public function needsCookie(): bool
    {
        return [] !== $this->pendingCookie;
    }

    /**
     * Encoded value for the `lapis_ab` cookie.
     *
     * @mutation-free
     */
    public function cookieValue(): string
    {
        return AbCookie::format($this->cookies);
    }
}

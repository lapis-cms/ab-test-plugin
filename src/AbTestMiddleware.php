<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Lapis\Http\PageCacheRules;
use Lapis\Http\SecurityHeaders;
use Override;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function str_starts_with;

/**
 * Page middleware for A/B experiments:
 * - resets per-request assignment context from the visitor's cookie
 * - prevents shared page cache bleed while any experiment is running
 * - attaches `Cache-Control: private, no-store` and the sticky `lapis_ab` cookie when needed
 *
 * @internal
 */
final readonly class AbTestMiddleware implements HttpMiddleware
{
    /** Thirty days in seconds for sticky variant cookies. */
    private const int COOKIE_MAX_AGE = 2_592_000;

    /** The experiment store, per-request assignment context, and page cache rules. */
    public function __construct(
        private AbTest $abTest,
        private AbTestContext $context,
        private PageCacheRules $cacheRules,
    ) {}

    /** Runs before and after page rendering to keep variants sticky and out of shared caches. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $this->context->reset($request);

        $hasRunning = $this->abTest->hasRunning();

        if ($hasRunning) {
            $this->cacheRules->enabled = false;
        }

        $response = $next($request);

        if ($this->context->hasRunningOnPage()) {
            $response = SecurityHeaders::replace($response, 'Cache-Control', 'private, no-store');
        }

        if ($this->context->needsCookie()) {
            $proto = $request->headers->get('x-forwarded-proto');
            $secure = 'https' === $proto || str_starts_with($request->uri, 'https://');
            $header = AbTest::COOKIE . '=' . $this->context->cookieValue() . '; Path=/; Max-Age=' . self::COOKIE_MAX_AGE . '; SameSite=Lax' . ($secure ? '; Secure' : '');
            $response = $response->addHeader('Set-Cookie', $header);
        }

        return $response;
    }
}

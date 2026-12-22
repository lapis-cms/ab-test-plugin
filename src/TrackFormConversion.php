<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Lapis\Events\FormSubmitted;
use Tempest\Container\Container;
use Tempest\EventBus\EventHandler;
use Tempest\Http\Request;

use function array_key_exists;

/**
 * Records conversions when a visitor submits a Lapis form:
 * - tracks every running experiment present in the visitor's `lapis_ab` cookie
 * - also tracks a running experiment whose slug matches `form:<name>`
 *
 * @internal
 */
final readonly class TrackFormConversion
{
    /** Experiment service and container for reading the active HTTP request's cookie. */
    public function __construct(
        private AbTest $abTest,
        private Container $container,
    ) {}

    /** Handles a verified (non-spam) form submission. */
    #[EventHandler]
    public function __invoke(FormSubmitted $event): void
    {
        $hasRequest = $this->container->has(Request::class);
        $cookies = $hasRequest ? AbCookie::fromRequest($this->container->get(Request::class)) : [];

        /** @var array<string, true> $recorded */
        $recorded = [];

        foreach ($cookies as $slug => $variant) {
            $converted = $this->abTest->recordConversion($slug, $variant);

            if (! $converted) {
                continue;
            }

            $recorded[$slug] = true;
        }

        $formSlug = "form:{$event->form}";

        if (array_key_exists($formSlug, $recorded)) {
            return;
        }

        $experiment = $this->abTest->find($formSlug);

        if (null === $experiment || 'running' !== $experiment['status']) {
            return;
        }

        $this->abTest->recordConversion($formSlug, $experiment['variants'][0]);
    }
}

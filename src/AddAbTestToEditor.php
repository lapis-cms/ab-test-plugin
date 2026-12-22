<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Lapis\Events\EditorStateBuilding;
use Tempest\EventBus\EventHandler;

/**
 * Seeds the editor's initial state (`lapis.plugin('ab-test')`) with the current
 * experiments and metrics so the A/B Testing panel opens without a blank flash.
 *
 * @internal
 */
final readonly class AddAbTestToEditor
{
    /** The experiment store. */
    public function __construct(
        private AbTest $abTest,
    ) {}

    /** Attaches current experiment results to the editor state payload. */
    #[EventHandler]
    public function __invoke(EditorStateBuilding $event): void
    {
        $event->plugin('ab-test', ['experiments' => $this->abTest->results()]);
    }
}

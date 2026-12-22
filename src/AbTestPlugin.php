<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Lapis\Plugins\Extend;
use Lapis\Plugins\Plugin;
use Override;

/**
 * Cookie-based A/B testing with conversion tracking and statistical significance:
 * `<x-ab experiment="hero-cta" variant="a">` splits visitors stickily without
 * bleeding across the page cache, `/lapis-ab/convert` and form submissions record
 * conversions, and More → A/B Testing manages experiments and significance.
 *
 * @api
 */
final class AbTestPlugin implements Plugin
{
    /** Route prefix for the conversion endpoint (`/lapis-ab/convert`). */
    public const string PREFIX = 'lapis-ab';

    /** The plugin's name: the key of `plugins:` in lapis.config.php. */
    #[Override]
    public function name(): string
    {
        return 'ab-test';
    }

    /** Its name in `./lapis plugins`. */
    #[Override]
    public function title(): string
    {
        return 'A/B Testing';
    }

    /** Registers the conversion route prefix, cookie/cache middleware, and editor script. */
    #[Override]
    public function register(Extend $lapis): void
    {
        $lapis->pages(__DIR__ . '/../pages', prefix: self::PREFIX);
        $lapis->middleware(AbTestMiddleware::class);
        $lapis->editorScript(__DIR__ . '/../editor/ab-test.js');
    }
}

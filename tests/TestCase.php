<?php

declare(strict_types=1);

namespace Lapis\AbTest\Tests;

use Lapis\Testing\LapisTestCase;

/** Runs the A/B testing plugin tests against the small starter site in tests/site. */
abstract class TestCase extends LapisTestCase
{
    /** The small site the tests run on. */
    protected ?string $siteRoot = __DIR__ . '/site';
}

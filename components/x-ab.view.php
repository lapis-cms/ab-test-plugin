<?php
/**
 * Renders its slot only when the visitor is assigned to the given variant of an experiment:
 *
 *   <x-ab experiment="hero-cta" variant="a">
 *       <a href="/signup">Start free trial</a>
 *   </x-ab>
 *   <x-ab experiment="hero-cta" variant="b">
 *       <a href="/signup">Get started now</a>
 *   </x-ab>
 *
 * Prevents shared page cache bleed while the experiment is running.
 */

$__experiment = '';
$__variant = '';
foreach ($attributes ?? [] as $__key => $__value) {
    if ('experiment' === $__key) {
        $__experiment = strtolower(trim((string) $__value));
    }
    if ('variant' === $__key) {
        $__variant = strtolower(trim((string) $__value));
    }
}

$__show = false;
if ('' !== $__experiment && '' !== $__variant) {
    $__context = \Tempest\Container\get(\Lapis\AbTest\AbTestContext::class);
    $__abTest = \Tempest\Container\get(\Lapis\AbTest\AbTest::class);
    $__cacheRules = \Tempest\Container\get(\Lapis\Http\PageCacheRules::class);
    $__show = $__context->resolve($__experiment, $__abTest, $__cacheRules) === $__variant;
}
?>
<?php if ($__show): ?><x-slot /><?php endif; ?>

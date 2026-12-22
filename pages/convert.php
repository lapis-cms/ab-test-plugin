<?php

// POST /lapis-ab/convert: records a conversion from an explicit payload or the visitor's sticky cookie (204).
use Lapis\AbTest\AbCookie;
use Lapis\AbTest\AbTest;
use Lapis\Routing\Post;
use Tempest\Http\Request;

return #[Post] function (Request $request): void {
    $body = $request->body;
    $abTest = \Tempest\Container\get(AbTest::class);
    $cookies = AbCookie::fromRequest($request);

    $rawExperiment = $body['experiment'] ?? $body['slug'] ?? null;
    $rawVariant = $body['variant'] ?? null;

    $experiment = is_string($rawExperiment) ? strtolower(trim($rawExperiment)) : '';
    $variant = is_string($rawVariant) ? strtolower(trim($rawVariant)) : '';

    if ('' !== $experiment && '' !== $variant) {
        $abTest->recordConversion($experiment, $variant);

        return;
    }

    if ('' !== $experiment) {
        $cookieVariant = $cookies[$experiment] ?? '';

        if ('' !== $cookieVariant) {
            $abTest->recordConversion($experiment, $cookieVariant);
        }

        return;
    }

    foreach ($cookies as $slug => $assignedVariant) {
        $abTest->recordConversion($slug, $assignedVariant);
    }
};

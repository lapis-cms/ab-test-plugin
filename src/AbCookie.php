<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use Tempest\Http\Request;

use function explode;
use function implode;
use function in_array;
use function is_string;
use function rawurldecode;
use function rawurlencode;
use function str_contains;
use function strtolower;
use function trim;

/**
 * Parses and formats the `lapis_ab` sticky assignment cookie (`slug=variant|slug2=variant2`).
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity five small pure helpers for parsing, formatting, and extracting sticky A/B cookies.
final class AbCookie
{
    /**
     * Parses a cookie value (`slug=variant|slug2=variant2`) into a slug => variant map.
     *
     * @return array<string, string>
     *
     * @pure
     */
    public static function parse(?string $value): array
    {
        if (null === $value || '' === trim($value)) {
            return [];
        }

        $map = [];

        foreach (explode('|', $value) as $pair) {
            if (! str_contains($pair, '=')) {
                continue;
            }

            $parts = explode('=', $pair, limit: 2);
            $slug = strtolower(trim(rawurldecode($parts[0])));
            $variant = strtolower(trim(rawurldecode($parts[1] ?? '')));

            if ('' !== $slug && '' !== $variant) {
                $map[$slug] = $variant;
            }
        }

        return $map;
    }

    /**
     * Encodes a slug => variant map into a safe cookie string.
     *
     * @param array<string, string> $assignments
     *
     * @pure
     */
    public static function format(array $assignments): string
    {
        $parts = [];

        foreach ($assignments as $slug => $variant) {
            $parts[] = rawurlencode($slug) . '=' . rawurlencode($variant);
        }

        return implode('|', $parts);
    }

    /**
     * Extracts the `lapis_ab` assignment map from an HTTP request's raw Cookie header or cookies array.
     *
     * @return array<string, string>
     */
    public static function fromRequest(Request $request): array
    {
        $header = $request->headers->get('cookie');

        if (is_string($header) && '' !== $header) {
            $fromHeader = self::parseHeader($header);

            if (null !== $fromHeader) {
                return $fromHeader;
            }
        }

        $cookie = $request->cookies[AbTest::COOKIE] ?? null;

        return null !== $cookie && is_string($cookie->value) ? self::parse($cookie->value) : [];
    }

    /**
     * Extracts a valid sticky variant from either a direct variant string (`'b'`) or an encoded cookie string.
     *
     * @param non-empty-list<string> $variants
     *
     * @pure
     */
    public static function extractVariant(string $slug, array $variants, ?string $cookieValue): ?string
    {
        if (null === $cookieValue || '' === trim($cookieValue)) {
            return null;
        }

        $direct = strtolower(trim($cookieValue));

        if (in_array($direct, $variants, strict: true)) {
            return $direct;
        }

        $parsed = self::parse($cookieValue);
        $candidate = $parsed[$slug] ?? null;

        return null !== $candidate && in_array($candidate, $variants, strict: true) ? $candidate : null;
    }

    /**
     * Parses the `lapis_ab` entry from a raw HTTP Cookie header string.
     *
     * @return ?array<string, string>
     *
     * @pure
     */
    private static function parseHeader(string $header): ?array
    {
        foreach (explode(';', $header) as $segment) {
            $segment = trim($segment);

            if (! str_contains($segment, '=')) {
                continue;
            }

            $parts = explode('=', $segment, limit: 2);

            if (AbTest::COOKIE !== trim($parts[0])) {
                continue;
            }

            return self::parse(rawurldecode(trim($parts[1] ?? '')));
        }

        return null;
    }
}

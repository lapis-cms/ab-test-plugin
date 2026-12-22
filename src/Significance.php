<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use function abs;
use function exp;
use function max;
use function min;
use function round;
use function sqrt;

/**
 * Pure-PHP two-proportion z-test for comparing two experiment variants.
 * Requires at least 30 impressions per variant and 95% confidence (`|z| >= 1.96`)
 * before declaring statistical significance.
 *
 * @api
 *
 * @phpstan-type Evaluation array{zScore: float, confidence: float, significant: bool, leader: ?string}
 */
final class Significance
{
    /** Minimum impressions required for each variant before significance can be claimed. */
    public const int MIN_IMPRESSIONS = 30;

    /** Critical z-value for a two-tailed 95% confidence level. */
    public const float Z_THRESHOLD = 1.96;

    /** Square root of 2, used to convert z-scores into erf() inputs. */
    private const float SQRT_TWO = 1.414_213_562_373_095_1;

    /**
     * Evaluates statistical significance between variant A and variant B.
     *
     * @return Evaluation
     *
     * @pure
     */
    public static function evaluate(int $impA, int $convA, int $impB, int $convB): array
    {
        $impA = max(0, $impA);
        $impB = max(0, $impB);

        if (0 === $impA || 0 === $impB) {
            return ['zScore' => 0.0, 'confidence' => 0.0, 'significant' => false, 'leader' => null];
        }

        $convA = max(0, min($convA, $impA));
        $convB = max(0, min($convB, $impB));

        $rateA = $convA / $impA;
        $rateB = $convB / $impB;
        $leader = self::pickLeader($rateA, $rateB);

        $pooled = ($convA + $convB) / ($impA + $impB);
        $standardError = sqrt($pooled * (1.0 - $pooled) * ((1.0 / $impA) + (1.0 / $impB)));

        if ($standardError <= 0.0) {
            return ['zScore' => 0.0, 'confidence' => 0.0, 'significant' => false, 'leader' => $leader];
        }

        $zScore = ($rateA - $rateB) / $standardError;
        $absZ = abs($zScore);
        $pValue = 2.0 * (1.0 - self::normalCdf($absZ));
        $confidence = max(0.0, min(100.0, (1.0 - $pValue) * 100.0));
        $significant = $impA >= self::MIN_IMPRESSIONS && $impB >= self::MIN_IMPRESSIONS && $absZ >= self::Z_THRESHOLD;

        return [
            'zScore' => round($zScore, precision: 4),
            'confidence' => round($confidence, precision: 1),
            'significant' => $significant,
            'leader' => $leader,
        ];
    }

    /**
     * Picks the leading variant label (`'a'`, `'b'`, or `null` on a tie).
     *
     * @pure
     */
    private static function pickLeader(float $rateA, float $rateB): ?string
    {
        if ($rateA > $rateB) {
            return 'a';
        }

        if ($rateB > $rateA) {
            return 'b';
        }

        return null;
    }

    /**
     * Standard normal cumulative distribution function via Abramowitz & Stegun 7.1.26.
     *
     * @pure
     */
    private static function normalCdf(float $z): float
    {
        $x = abs($z) / self::SQRT_TWO;
        $t = 1.0 / (1.0 + (0.327_591_1 * $x));
        $poly = ((((((((1.061_405_429 * $t) - 1.453_152_027) * $t) + 1.421_413_741) * $t) - 0.284_496_736) * $t) + 0.254_829_592) * $t;
        $erf = 1.0 - ($poly * exp(-$x * $x));
        $signedErf = $z < 0.0 ? -$erf : $erf;

        return 0.5 * (1.0 + $signedErf);
    }
}

<?php

namespace App\Support\Geometry;

/**
 * Zoning/traffic polygons from the external DSO source can carry tens of thousands
 * of points (e.g. a municipality-wide "Verkeer" bestemmingsvlak), which bloats the
 * edit page HTML to several MB just for a small preview map. Simplify each ring with
 * Douglas-Peucker (tolerance in degrees, ~3m at NL latitude) before embedding it.
 */
final class DouglasPeucker
{
    public static function simplify($coordinates, float $toleranceDegrees = 0.00003)
    {
        if (empty($coordinates) || ! is_array($coordinates)) {
            return $coordinates;
        }

        $first = $coordinates[0] ?? null;
        $isRing = is_array($first) && isset($first[0]) && is_numeric($first[0]) && isset($first[1]) && is_numeric($first[1]);

        if ($isRing) {
            return count($coordinates) > 4
                ? self::simplifyRing($coordinates, $toleranceDegrees)
                : $coordinates;
        }

        return array_map(
            fn ($nested) => self::simplify($nested, $toleranceDegrees),
            $coordinates
        );
    }

    private static function simplifyRing(array $points, float $tolerance): array
    {
        $end = count($points) - 1;

        if ($end < 2) {
            return $points;
        }

        $dmax = 0;
        $index = 0;

        for ($i = 1; $i < $end; $i++) {
            $d = self::perpendicularDistance($points[$i], $points[0], $points[$end]);
            if ($d > $dmax) {
                $index = $i;
                $dmax = $d;
            }
        }

        if ($dmax <= $tolerance) {
            return [$points[0], $points[$end]];
        }

        $left = self::simplifyRing(array_slice($points, 0, $index + 1), $tolerance);
        $right = self::simplifyRing(array_slice($points, $index), $tolerance);

        return [...array_slice($left, 0, -1), ...$right];
    }

    private static function perpendicularDistance(array $point, array $lineStart, array $lineEnd): float
    {
        [$x, $y] = $point;
        [$x1, $y1] = $lineStart;
        [$x2, $y2] = $lineEnd;

        $dx = $x2 - $x1;
        $dy = $y2 - $y1;

        if ($dx == 0 && $dy == 0) {
            return sqrt(($x - $x1) ** 2 + ($y - $y1) ** 2);
        }

        $t = max(0, min(1, (($x - $x1) * $dx + ($y - $y1) * $dy) / ($dx ** 2 + $dy ** 2)));

        return sqrt(($x - ($x1 + $t * $dx)) ** 2 + ($y - ($y1 + $t * $dy)) ** 2);
    }
}

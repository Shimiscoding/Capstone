<?php

namespace App\Support;

class OperationalAreaCoverage
{
    private const EARTH_RADIUS = 6378137;

    public static function fromInput(string $input): ?array
    {
        $coverage = json_decode($input, true, 8);
        if (! is_array($coverage)) {
            return null;
        }

        if (($coverage['type'] ?? null) === 'circle') {
            $center = self::point($coverage['center'] ?? null);
            $radius = self::number($coverage['radius'] ?? null, 1, 50000);

            return $center && $radius !== null ? ['type' => 'circle', 'center' => $center, 'radius' => $radius] : null;
        }

        $vertices = $coverage['vertices'] ?? null;
        if (($coverage['type'] ?? null) !== 'polygon' || ! is_array($vertices) || ! array_is_list($vertices)
            || count($vertices) < 3 || count($vertices) > 100) {
            return null;
        }

        $vertices = array_map(self::point(...), $vertices);
        if (in_array(null, $vertices, true) || ! self::isSimplePolygon($vertices)) {
            return null;
        }

        return ['type' => 'polygon', 'vertices' => $vertices];
    }

    /** Positive distances are inside. The uncertainty margin is applied by the caller. */
    public static function signedDistance(array $coverage, float $latitude, float $longitude): float
    {
        if ($coverage['type'] === 'circle') {
            $center = $coverage['center'];
            $a = sin(deg2rad($center['lat'] - $latitude) / 2) ** 2
                + cos(deg2rad($latitude)) * cos(deg2rad($center['lat'])) * sin(deg2rad($center['lng'] - $longitude) / 2) ** 2;

            return $coverage['radius'] - 2 * self::EARTH_RADIUS * asin(sqrt(min(1, $a)));
        }

        // Google Maps draws non-geodesic polygon edges straight in Mercator.
        // Use the local scale at the fix to express the edge distance in meters.
        $latitude = max(-85.0511, min(85.0511, $latitude));
        $scale = self::EARTH_RADIUS * cos(deg2rad($latitude));
        $mercatorY = self::mercatorY($latitude);
        $inside = false;
        $nearest = INF;
        $vertices = array_map(fn (array $vertex) => [
            $scale * deg2rad($vertex['lng'] - $longitude),
            $scale * (self::mercatorY($vertex['lat']) - $mercatorY),
        ], $coverage['vertices']);

        foreach ($vertices as $index => [$x, $y]) {
            [$nextX, $nextY] = $vertices[($index + 1) % count($vertices)];
            $dx = $nextX - $x;
            $dy = $nextY - $y;
            $fraction = max(0, min(1, -($x * $dx + $y * $dy) / ($dx ** 2 + $dy ** 2)));
            $nearest = min($nearest, hypot($x + $fraction * $dx, $y + $fraction * $dy));
            if (($y > 0) !== ($nextY > 0) && $x - $y * $dx / $dy > 0) {
                $inside = ! $inside;
            }
        }

        return $inside ? $nearest : -$nearest;
    }

    private static function isSimplePolygon(array $vertices): bool
    {
        $longitudes = array_column($vertices, 'lng');
        if (max($longitudes) - min($longitudes) >= 180 || count(array_unique(array_map(json_encode(...), $vertices))) !== count($vertices)) {
            return false;
        }

        $points = array_map(fn (array $point) => [deg2rad($point['lng']), self::mercatorY($point['lat'])], $vertices);
        $twiceArea = 0.0;
        $count = count($points);
        foreach ($points as $i => $a) {
            $b = $points[($i + 1) % $count];
            $twiceArea += self::cross($points[0], $a, $b);
            for ($j = $i + 2; $j < $count; $j++) {
                if ($i === 0 && $j === $count - 1) {
                    continue;
                }
                if (self::intersects($a, $b, $points[$j], $points[($j + 1) % $count])) {
                    return false;
                }
            }
        }

        return abs($twiceArea) > 1e-15;
    }

    private static function intersects(array $a, array $b, array $c, array $d): bool
    {
        foreach ([0, 1] as $axis) {
            if (max($a[$axis], $b[$axis]) < min($c[$axis], $d[$axis]) || max($c[$axis], $d[$axis]) < min($a[$axis], $b[$axis])) {
                return false;
            }
        }

        return self::cross($a, $b, $c) * self::cross($a, $b, $d) <= 0
            && self::cross($c, $d, $a) * self::cross($c, $d, $b) <= 0;
    }

    private static function cross(array $a, array $b, array $c): float
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    private static function mercatorY(float $latitude): float
    {
        return asinh(tan(deg2rad($latitude)));
    }

    private static function point(mixed $point): ?array
    {
        if (! is_array($point)) {
            return null;
        }
        $lat = self::number($point['lat'] ?? null, -85, 85);
        $lng = self::number($point['lng'] ?? null, -180, 180);

        return $lat === null || $lng === null ? null : ['lat' => round($lat, 7) + 0.0, 'lng' => round($lng, 7) + 0.0];
    }

    private static function number(mixed $value, float $min, float $max): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= $min && $value <= $max ? (float) $value : null;
    }
}

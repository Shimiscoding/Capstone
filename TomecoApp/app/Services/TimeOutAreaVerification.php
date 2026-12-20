<?php

namespace App\Services;

use App\Models\OperationalArea;
use App\Support\OperationalAreaCoverage;

class TimeOutAreaVerification
{
    public function check(array $assignedAreas, array $coordinates): ?array
    {
        if ($assignedAreas === []) {
            return null;
        }

        $mapped = OperationalArea::query()->whereIn('name', $assignedAreas)->whereNotNull('coverage')->get();
        if ($mapped->isEmpty()) {
            return null;
        }
        if (! isset($coordinates['latitude'], $coordinates['longitude'])) {
            return ['status' => 'unverified', 'reason' => 'missing_location'];
        }

        $distances = $mapped->mapWithKeys(fn (OperationalArea $area) => [
            $area->name => OperationalAreaCoverage::signedDistance($area->coverage, $coordinates['latitude'], $coordinates['longitude']),
        ]);
        if (! isset($coordinates['accuracy'])) {
            $containingArea = $distances->search(fn (float $distance) => $distance > 0);
            $pointCheck = $containingArea !== false
                ? ['status' => 'inside', 'area' => (string) $containingArea]
                : ['status' => $distances->containsStrict(0.0) ? 'boundary' : 'outside'];

            return ['status' => 'unverified', 'reason' => 'missing_accuracy', 'point_check' => $pointCheck];
        }

        $accuracy = (float) $coordinates['accuracy'];
        $nearBoundary = false;
        foreach ($distances as $name => $distance) {
            if ($distance > $accuracy) {
                return ['status' => 'inside', 'area' => (string) $name];
            }
            $nearBoundary = $nearBoundary || abs($distance) <= $accuracy;
        }

        if ($nearBoundary) {
            return ['status' => 'unverified', 'reason' => 'near_boundary'];
        }
        if ($mapped->count() !== count(array_unique($assignedAreas))) {
            return ['status' => 'unverified', 'reason' => 'unmapped_assignment'];
        }

        return ['status' => 'outside'];
    }
}

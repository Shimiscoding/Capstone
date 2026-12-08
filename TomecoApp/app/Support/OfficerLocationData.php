<?php

namespace App\Support;

use App\Models\OfficerLocation;
use App\Models\User;
use App\Services\OfficerLocationService;

class OfficerLocationData
{
    public static function make(OfficerLocation $location, OfficerLocationService $service): array
    {
        $officer = $location->officer;
        $attendance = $officer->enforcerAttendances->first();
        $onDuty = $officer->effectiveAccountStatus() === User::STATUS_ACTIVE && $attendance?->time_in !== null && $attendance->time_out === null;
        $timeOutLocation = $attendance?->time_out !== null
            && $attendance->time_out_latitude !== null
            && $attendance->time_out_longitude !== null
                ? ['latitude' => $attendance->time_out_latitude, 'longitude' => $attendance->time_out_longitude]
                : null;

        return [
            'profile_photo_url' => $officer->profile_photo_url,
            'id' => $officer->id, 'name' => $officer->fullName, 'personnel_id' => $officer->username,
            'team_id' => $officer->supervisor_id,
            'team' => $officer->supervisor?->fullName ? $officer->supervisor->fullName.' Team' : 'Unassigned',
            'supervisor' => $officer->supervisor?->fullName, 'area' => $officer->area,
            'assigned_areas' => $officer->assignedAreas(),
            'latitude' => $location->latitude, 'longitude' => $location->longitude,
            'accuracy' => $location->accuracy,
            'low_accuracy' => $location->accuracy !== null && $location->accuracy > config('officer-location.low_accuracy_meters'),
            'speed' => $location->speed, 'heading' => $location->heading,
            'is_sharing' => $location->is_sharing && $onDuty, 'on_duty' => $onDuty,
            'status' => $service->status($location, $onDuty),
            'time_in' => $attendance?->time_in?->toIso8601String(),
            'time_out' => $attendance?->time_out?->toIso8601String(),
            'time_out_location' => $timeOutLocation,
            'recorded_at' => $location->recorded_at?->toIso8601String(),
            'received_at' => $location->updated_at?->toIso8601String(),
            'details_url' => route('location-monitoring.officers.details', $officer),
        ];
    }
}

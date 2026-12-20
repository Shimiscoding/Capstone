<?php

namespace App\Http\Controllers;

use App\Models\OfficerLocationHistory;
use App\Models\OperationalArea;
use App\Models\User;
use App\Services\AttendanceRules;
use App\Services\OfficerLocationService;
use App\Support\OfficerLocationData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LocationMonitoringController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeViewer($request->user());

        return view('location-monitoring.index', ['googleMapsKey' => config('services.google_maps.browser_key'), 'mapCenter' => config('officer-location.map_center'), 'thresholds' => ['active' => config('officer-location.active_seconds'), 'offline' => config('officer-location.offline_seconds')]]);
    }

    public function officers(Request $request, OfficerLocationService $service, AttendanceRules $rules): JsonResponse
    {
        $viewer = $request->user();
        $this->authorizeViewer($viewer);
        $officers = $this->authorizedOfficers($viewer, $rules->date())->get()
            ->map(fn (User $officer) => OfficerLocationData::make($officer, $officer->currentLocation, $service));
        $statuses = $officers->countBy('status');
        $assignedAreaNames = $officers->pluck('assigned_areas')->flatten()->unique()->values()->all();
        $areaCoverage = OperationalArea::query()->whereIn('name', $assignedAreaNames)
            ->whereNotNull('coverage')->get(['name', 'coverage']);

        return response()->json([
            'officers' => $officers,
            'teams' => $officers->whereNotNull('team_id')->unique('team_id')->map(fn ($item) => ['id' => $item['team_id'], 'name' => $item['team']])->values(),
            'areas' => $officers->pluck('area')->filter()->unique()->sort()->values(),
            'area_coverage' => $areaCoverage,
            'summary' => ['on_duty' => $officers->where('on_duty', true)->count(), 'offline' => ($statuses['offline'] ?? 0) + ($statuses['delayed'] ?? 0), 'active_teams' => $officers->where('on_duty', true)->pluck('team_id')->filter()->unique()->count(), 'alerts' => ($statuses['offline'] ?? 0) + $officers->where('low_accuracy', true)->count()],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function history(Request $request, User $officer): JsonResponse
    {
        $this->authorizeOfficer($request->user(), $officer);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $points = OfficerLocationHistory::where('user_id', $officer->id)->whereDate('recorded_at', $data['date'])->orderBy('recorded_at')->get(['latitude', 'longitude', 'accuracy', 'speed', 'heading', 'recorded_at']);

        return response()->json(['officer' => ['id' => $officer->id, 'name' => $officer->fullName], 'points' => $points]);
    }

    public function details(Request $request, User $officer): RedirectResponse
    {
        $viewer = $request->user();
        $this->authorizeOfficer($viewer, $officer);

        return to_route($viewer->isAdmin() ? 'dashboard.users.enforcers.show' : 'supervisor.enforcers.attendance', $officer);
    }

    private function authorizedOfficers(User $viewer, string $date): Builder
    {
        return User::query()->where('role', User::ROLE_OFFICER)
            ->when($viewer->isSupervisor(), fn (Builder $query) => $query->where('supervisor_id', $viewer->id))
            ->where(fn (Builder $query) => $query->has('currentLocation')->orWhereHas('enforcerAttendances',
                fn (Builder $attendance) => $attendance->whereDate('attendance_date', $date)->whereNotNull('time_out')))
            ->with(['supervisor', 'currentLocation', 'enforcerAttendances' => fn ($attendance) => $attendance->forDutyDate($date)->limit(1)]);
    }

    private function authorizeViewer(User $viewer): void
    {
        abort_unless($viewer->isAdmin() || $viewer->isSupervisor(), 403);
    }

    private function authorizeOfficer(User $viewer, User $officer): void
    {
        $this->authorizeViewer($viewer);
        abort_unless($officer->isOfficer() && ($viewer->isAdmin() || $officer->supervisor_id === $viewer->id), 404);
    }
}

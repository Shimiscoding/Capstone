<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAreaAssignmentRequest;
use App\Models\OperationalArea;
use App\Models\User;
use App\Support\OperationalAreaCoverage;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AreaAssignmentController extends Controller
{
    public function index(Request $request): View
    {
        $viewer = $request->user();
        abort_unless($viewer->isAdmin() || $viewer->isSupervisor() || $viewer->isOfficer(), 403);
        $canManage = $viewer->isAdmin() || $viewer->isSupervisor();

        $search = trim((string) $request->query('search', ''));
        $area = trim((string) $request->query('area', ''));
        $type = User::ROLE_OFFICER;
        $officerQuery = User::query()
            ->where('role', $type)
            ->when($viewer->isSupervisor(), fn ($query) => $query->where('supervisor_id', $viewer->id))
            ->when($viewer->isOfficer(), fn ($query) => $query->whereKey($viewer->id))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('firstName', 'like', "%{$search}%")
                        ->orWhere('middleName', 'like', "%{$search}%")
                        ->orWhere('lastName', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            });

        if ($area === '__unassigned') {
            $officerQuery->where(fn ($query) => $query->whereNull('area')->orWhere('area', ''));
        } elseif ($area !== '') {
            $officerQuery->where(fn ($query) => $query
                ->whereRaw('LOWER(TRIM(area)) = ?', [mb_strtolower($area)])
                ->orWhereJsonContains('additional_areas', $area));
        }

        $officers = $officerQuery
            ->with('supervisor:id,firstName,middleName,lastName,nameExtension')
            ->orderBy('firstName')->orderBy('lastName')
            ->paginate(20)->withQueryString();

        $catalog = OperationalArea::query()->orderBy('name')->get();
        $areas = $catalog->pluck('name');
        $maxAreas = User::MAX_ASSIGNED_AREAS;
        $sharedAreaNames = $viewer->isSupervisor()
            ? User::query()->where('role', User::ROLE_OFFICER)
                ->where(fn (Builder $query) => $query->whereNull('supervisor_id')->orWhere('supervisor_id', '!=', $viewer->id))
                ->get(['area', 'additional_areas'])->flatMap->assignedAreas()
                ->map(fn ($name) => $this->areaKey($name))->flip()->all()
            : [];

        return view('area-assignments.index', compact('officers', 'areas', 'catalog', 'search', 'area', 'canManage', 'type', 'maxAreas', 'sharedAreaNames'));
    }

    public function update(UpdateAreaAssignmentRequest $request, User $staff): RedirectResponse
    {
        $areas = array_values(array_filter($request->validated('areas'), fn ($area) => $area !== null));
        DB::transaction(function () use ($request, $staff, $areas): void {
            // Serialize assignment changes with catalog rename and delete operations.
            $available = OperationalArea::query()->whereIn('name', $areas)->orderBy('id')->lockForUpdate()->pluck('name');
            $current = User::query()->lockForUpdate()->findOrFail($staff->id);
            $viewer = $request->user();
            abort_unless($current->isOfficer() && ($viewer->isAdmin() || $current->supervisor_id === $viewer->id), 403);

            if (array_diff($areas, $available->merge($current->assignedAreas())->all())) {
                throw ValidationException::withMessages(['areas' => 'An area was renamed or deleted. Select from the current list.']);
            }
            $this->saveAssignments($current, $areas);
        }, 3);

        return back()->with('area_assignment_success', $staff->fullName.' area assignment was updated.');
    }

    public function storeArea(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() || $request->user()->isSupervisor(), 403);
        $attributes = $request->validate(['name' => ['required', 'string', 'max:255', 'unique:operational_areas,name']]);
        $area = OperationalArea::create([...$attributes, 'coverage' => $this->coverage($request)]);

        return $this->returnToCatalog($area->name.' was added to the area list.');
    }

    public function updateArea(Request $request, OperationalArea $operationalArea): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() || $request->user()->isSupervisor(), 403);
        $attributes = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('operational_areas', 'name')->ignore($operationalArea)],
        ]);
        if ($request->filled('coverage')) {
            $attributes['coverage'] = $this->coverage($request);
        }

        $name = DB::transaction(function () use ($request, $operationalArea, $attributes): string {
            $area = OperationalArea::query()->lockForUpdate()->findOrFail($operationalArea->id);
            $name = $attributes['name'] ?? $area->name;
            if ($name !== $area->name) {
                $this->changeOfficerAssignments($request->user(), $area->name, $name);
            }
            $area->update($attributes);

            return $name;
        }, 3);

        return $this->returnToCatalog($name.' was updated.');
    }

    public function destroyArea(Request $request, OperationalArea $operationalArea): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() || $request->user()->isSupervisor(), 403);

        $name = DB::transaction(function () use ($request, $operationalArea): string {
            $area = OperationalArea::query()->lockForUpdate()->findOrFail($operationalArea->id);
            $this->changeOfficerAssignments($request->user(), $area->name, null);
            $area->delete();

            return $area->name;
        }, 3);

        return $this->returnToCatalog($name.' was deleted.');
    }

    private function changeOfficerAssignments(User $viewer, string $previous, ?string $replacement): void
    {
        $key = $this->areaKey($previous);
        $hasArea = fn (User $officer) => in_array($key, array_map($this->areaKey(...), $officer->assignedAreas()), true);
        $officerIds = User::query()->where('role', User::ROLE_OFFICER)->select('id', 'area', 'additional_areas')
            ->lazyById(200)->filter($hasArea)->pluck('id')->all();
        $officers = User::query()->where('role', User::ROLE_OFFICER)->whereKey($officerIds)
            ->orderBy('id')->lockForUpdate()->get()->filter($hasArea);

        if ($viewer->isSupervisor() && $officers->contains(fn (User $officer) => $officer->supervisor_id !== $viewer->id)) {
            throw ValidationException::withMessages(['catalog' => 'An administrator can rename or delete areas assigned to other teams.']);
        }

        foreach ($officers as $officer) {
            $areas = collect($officer->assignedAreas())
                ->map(fn (string $name) => $this->areaKey($name) === $key ? $replacement : $name)
                ->filter(fn (?string $name) => $name !== null)
                ->unique(fn (string $name) => $this->areaKey($name))->values()->all();

            $this->saveAssignments($officer, $areas);
        }
    }

    private function saveAssignments(User $officer, array $areas): void
    {
        $officer->update([
            'area' => $areas[0] ?? null,
            'additional_areas' => count($areas) > 1 ? array_slice($areas, 1) : null,
        ]);
    }

    private function areaKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    private function returnToCatalog(string $message): RedirectResponse
    {
        return back()->with(['area_assignment_success' => $message, 'show_operational_areas' => true]);
    }

    private function coverage(Request $request): array
    {
        $attributes = $request->validate(['coverage' => ['required', 'string', 'max:10000']], [
            'coverage.required' => 'Place a pin and set a radius, or draw a boundary on the map.',
        ]);

        return OperationalAreaCoverage::fromInput($attributes['coverage'])
            ?? throw ValidationException::withMessages(['coverage' => 'Set a radius between 1 and 50,000 meters or draw a boundary with 3 to 100 corners and no crossing edges.']);
    }
}

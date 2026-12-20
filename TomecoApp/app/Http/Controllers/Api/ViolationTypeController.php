<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ViolationIssued;
use App\Models\ViolationType;
use App\Services\ViolationCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ViolationTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'form_group' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($validated['search'] ?? '');
        $query = ViolationType::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('description', 'like', "%{$search}%")
                ->orWhere('section_id', $search)))
            ->orderBy('section_id');
        // Filter sections by their related printed form option.
        if (filled($validated['form_group'] ?? null)) {
            $group = ViolationCatalog::groupFor($validated['form_group']);
            $query->whereHas('formOption', fn ($options) => $options->where(fn ($options) => $options
                ->where('label', $validated['form_group'])->orWhere('form_key', $group)));
        }
        $types = $query->paginate(100)->withQueryString();

        $options = ViolationIssued::query()->orderBy('sort_order')->get();

        return response()->json(['success' => true, 'form_options' => $options->pluck('label'),
            'form_option_records' => $options,
            'data' => $types->items(), 'meta' => ['current_page' => $types->currentPage(), 'last_page' => $types->lastPage(), 'total' => $types->total()]]);
    }

    public function formOptions(): JsonResponse
    {
        return response()->json(['success' => true,
            'data' => ViolationIssued::query()->orderBy('sort_order')->get()]);
    }
}

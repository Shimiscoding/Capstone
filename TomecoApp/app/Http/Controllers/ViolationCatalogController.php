<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveViolationCatalogRequest;
use App\Models\ViolationIssued;
use App\Models\ViolationType;
use App\Support\ViolationCatalogContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ViolationCatalogController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $catalog = $request->query('catalog') === 'categories' ? 'categories' : 'sections';
        $returnQuery = ViolationCatalogContext::query($request, $catalog);
        $search = $returnQuery['search'] ?? '';
        $categories = ViolationIssued::query()->orderBy('sort_order')->orderBy('id')->get();
        $categoryFilter = $returnQuery['category'] ?? null;
        if ($categoryFilter !== null && ! $categories->contains('id', $categoryFilter)) {
            $categoryFilter = null;
            unset($returnQuery['category']);
        }

        $counts = ['categories' => $categories->count(), 'sections' => ViolationType::query()->count()];
        if ($catalog === 'categories') {
            $query = ViolationIssued::query()
                ->when($search !== '', fn ($query) => $query->where('label', 'like', '%'.$search.'%'))
                ->orderBy('sort_order')->orderBy('id');
        } else {
            $query = ViolationType::query()->with('formOption')
                ->when($categoryFilter !== null, fn ($query) => $query->where('violation_issued_id', $categoryFilter))
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('description', 'like', '%'.$search.'%')
                    ->orWhere('section_id', 'like', '%'.$search.'%')
                    ->orWhereHas('formOption', fn ($query) => $query->where('label', 'like', '%'.$search.'%'))))
                ->orderBy('section_id');
        }

        $entries = $query->paginate(15, ['*'], 'page', $returnQuery['page'] ?? 1)->appends($returnQuery);

        // A failed edit can belong to a different page or no longer match the filters.
        $retryEntry = null;
        $errors = $request->session()->get('errors');
        $retryId = $request->old('catalog_id');
        $retryCreate = $errors?->any() && $request->old('catalog_kind') === $catalog
            && $request->old('catalog_action') === 'create';
        if (! $retryCreate && $errors?->any() && $request->old('catalog_kind') === $catalog
            && is_scalar($retryId) && ctype_digit((string) $retryId)) {
            $retryEntry = $catalog === 'categories'
                ? ViolationIssued::query()->find($retryId)
                : ViolationType::query()->with('formOption')->find($retryId);
        }

        return view('dashboard.violation-catalog', compact(
            'catalog', 'search', 'categories', 'categoryFilter', 'counts', 'entries', 'retryEntry', 'retryCreate', 'returnQuery',
        ));
    }

    public function storeCategory(SaveViolationCatalogRequest $request): RedirectResponse
    {
        $category = new ViolationIssued($request->safe()->only(['label', 'fines']));
        $category->form_key = $category->label;
        $category->sort_order = min(65535, (int) (ViolationIssued::query()->max('sort_order') ?? -1) + 1);
        $category->save();

        return to_route('dashboard.violations.index', ['catalog' => 'categories'])
            ->with('violation_catalog_success', 'Violation category added.');
    }

    public function storeSection(SaveViolationCatalogRequest $request): RedirectResponse
    {
        ViolationType::create($request->safe()->only(['section_id', 'description', 'violation_issued_id', 'fines']));

        return to_route('dashboard.violations.index', ['catalog' => 'sections'])
            ->with('violation_catalog_success', 'Violation section added.');
    }

    public function updateCategory(SaveViolationCatalogRequest $request, ViolationIssued $category): RedirectResponse
    {
        $category->update($request->safe()->only(['label', 'fines']));

        return to_route('dashboard.violations.index', $request->returnQuery())
            ->with('violation_catalog_success', 'Violation category updated.');
    }

    public function updateSection(SaveViolationCatalogRequest $request, ViolationType $section): RedirectResponse
    {
        $section->update($request->safe()->only(['description', 'violation_issued_id', 'fines']));

        return to_route('dashboard.violations.index', $request->returnQuery())
            ->with('violation_catalog_success', 'Violation section updated.');
    }
}

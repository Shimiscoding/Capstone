@extends('layouts.admin-dashboard')

@section('title', 'Violation catalog')
@section('activePage', 'violation-catalog')
@section('workspaceClass', 'workspace-full-width violation-catalog-workspace')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/violation-catalog.css') }}?v={{ filemtime(public_path('css/violation-catalog.css')) }}">
@endpush

@section('content')
    @php
        $isSections = $catalog === 'sections';
        $isFiltered = $search !== '' || ($isSections && $categoryFilter !== null);
        $createPayload = function ($kind) use ($categoryFilter) {
            return [
                'kind' => $kind,
                'mode' => 'create',
                'categoryId' => $kind === 'sections' ? $categoryFilter : null,
                'url' => $kind === 'sections'
                    ? route('dashboard.violations.sections.store', ['catalog' => 'sections'])
                    : route('dashboard.violations.categories.store', ['catalog' => 'categories']),
            ];
        };
        $entryPayload = function ($entry) use ($catalog, $returnQuery) {
            $isSection = $catalog === 'sections';

            return [
                'id' => $entry->getKey(),
                'kind' => $catalog,
                'mode' => 'edit',
                'label' => $isSection ? 'Section '.$entry->section_id : $entry->label,
                'description' => $isSection ? $entry->description : '',
                'section' => $isSection ? $entry->section_id : null,
                'category' => $isSection ? ($entry->formOption?->label ?? 'Unassigned') : $entry->label,
                'categoryId' => $isSection ? $entry->violation_issued_id : null,
                'fines' => $entry->fines,
                'url' => $isSection
                    ? route('dashboard.violations.sections.update', ['section' => $entry] + $returnQuery)
                    : route('dashboard.violations.categories.update', ['category' => $entry] + $returnQuery),
            ];
        };
        $retryPayload = $retryEntry ? $entryPayload($retryEntry) : (($retryCreate ?? false) ? $createPayload($catalog) : null);
        if ($retryPayload) {
            if (!$isSections) {
                $oldLabel = old('label', $retryPayload['label'] ?? '');
                $retryPayload['label'] = is_scalar($oldLabel) ? (string) $oldLabel : '';
            } else {
                $oldCategory = old('violation_issued_id', $retryPayload['categoryId']);
                $retryPayload['categoryId'] = is_scalar($oldCategory) ? (string) $oldCategory : '';
                if ($retryPayload['mode'] === 'create') {
                    $oldSection = old('section_id');
                    $retryPayload['section'] = is_scalar($oldSection) ? (string) $oldSection : '';
                }
            }
            $oldDescription = old('description', $retryPayload['description'] ?? '');
            $oldFines = old('fines', $retryPayload['fines'] ?? '');
            $retryPayload['description'] = is_scalar($oldDescription) ? (string) $oldDescription : '';
            $retryPayload['fines'] = is_scalar($oldFines) ? (string) $oldFines : '';
        }
        $labelError = $retryPayload && !$isSections && $errors->has('label');
        $sectionError = $retryPayload && $isSections && $retryPayload['mode'] === 'create' && $errors->has('section_id');
        $categoryError = $retryPayload && $isSections && $errors->has('violation_issued_id');
        $descriptionError = $retryPayload && $isSections && $errors->has('description');
        $finesError = $retryPayload && $errors->has('fines');
    @endphp

    <div class="page-head users-page-head">
        <div class="users-heading-copy">
            <p class="eyebrow">Administration</p>
            <h1>Violation catalog <span class="users-heading-count">{{ number_format($entries->total()) }}</span></h1>
            <p class="page-description">Add or edit violation categories, sections, and fines.</p>
        </div>
    </div>

    @if (session('violation_catalog_success'))
        <div class="success-message" role="status">{{ session('violation_catalog_success') }}</div>
    @endif
    @if ($errors->any())
        <div class="flash-alert is-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <nav class="settings-tabs catalog-navigation" aria-label="Catalog views">
        <a class="{{ $isSections ? 'is-active' : '' }}" href="{{ route('dashboard.violations.index', ['catalog' => 'sections']) }}" @if ($isSections) aria-current="page" @endif>Sections ({{ number_format($counts['sections']) }})</a>
        <a class="{{ !$isSections ? 'is-active' : '' }}" href="{{ route('dashboard.violations.index', ['catalog' => 'categories']) }}" @if (!$isSections) aria-current="page" @endif>Categories ({{ number_format($counts['categories']) }})</a>
    </nav>

    <form class="users-reference-toolbar catalog-toolbar" method="GET" action="{{ route('dashboard.violations.index') }}" role="search" novalidate>
        <input type="hidden" name="catalog" value="{{ $catalog }}">
        <div class="users-toolbar-main">
            <div class="users-toolbar-actions">
                <label class="toolbar-search">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5"/><path d="m12.2 12.2 4 4"/></svg>
                    <span class="sr-only">{{ $isSections ? 'Search sections' : 'Search categories' }}</span>
                    <input name="search" type="search" id="catalogSearch" value="{{ $search }}" placeholder="{{ $isSections ? 'Search section or violation' : 'Search category' }}">
                </label>
                @if ($isSections)
                    <label class="users-filter-chip">
                        <span>Category</span>
                        <select name="category">
                            <option value="">All categories</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->getKey() }}" @selected($categoryFilter === (int) $category->getKey())>{{ $category->label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <button class="toolbar-outline-button" type="submit">Filter</button>
                @if ($isFiltered)
                    <a class="toolbar-text-button" href="{{ route('dashboard.violations.index', ['catalog' => $catalog]) }}">Clear filters</a>
                @endif
                <button class="toolbar-outline-button toolbar-add-user" id="openAddCategory" type="button" aria-haspopup="dialog" aria-controls="editCatalogModal"
                    data-catalog-entry="{{ json_encode($createPayload('categories'), JSON_INVALID_UTF8_SUBSTITUTE) }}"><span aria-hidden="true">+</span> Add category</button>
                <button class="toolbar-outline-button toolbar-add-user" id="openAddSection" type="button" aria-haspopup="dialog" aria-controls="editCatalogModal"
                    @if ($categories->isEmpty()) disabled aria-describedby="catalogCreateHelp" @endif
                    data-catalog-entry="{{ json_encode($createPayload('sections'), JSON_INVALID_UTF8_SUBSTITUTE) }}"><span aria-hidden="true">+</span> Add section</button>
            </div>
        </div>
        @if ($categories->isEmpty())
            <p class="catalog-field-help catalog-create-help" id="catalogCreateHelp">Add a category first, then add a section to it.</p>
        @endif
    </form>

    <section class="table-card catalog-card" aria-label="{{ $isSections ? 'Violation sections' : 'Violation categories' }}">
        <div class="table-scroll" role="region" aria-label="{{ $isSections ? 'Violation sections table, scroll horizontally to see all columns' : 'Violation categories table, scroll horizontally to see all columns' }}" tabindex="0">
            <table class="users-table catalog-table {{ $isSections ? 'catalog-sections-table' : 'catalog-categories-table' }}">
                <caption class="sr-only">{{ $isSections ? 'Violation sections, descriptions, categories and fines' : 'Violation categories and fines' }}</caption>
                <thead>
                    <tr>
                        @if ($isSections)
                            <th scope="col">Section</th>
                            <th scope="col">Violation</th>
                            <th scope="col">Category</th>
                        @else
                            <th scope="col">Category</th>
                        @endif
                        <th scope="col">Fine (PHP)</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            @if ($isSections)
                                <td>{{ $entry->section_id }}</td>
                                <td class="catalog-description">{{ $entry->description }}</td>
                                <td>{{ $entry->formOption?->label ?? 'Unassigned' }}</td>
                            @else
                                <td>{{ $entry->label }}</td>
                            @endif
                            <td class="catalog-fine">{{ $entry->fines === null ? 'Not set' : '₱'.number_format((float) $entry->fines, 2) }}</td>
                            <td>
                                <button class="page-button catalog-edit-button" type="button" aria-haspopup="dialog" aria-controls="editCatalogModal"
                                    aria-label="{{ $isSections ? 'Edit section '.$entry->section_id : 'Edit category '.$entry->label }}"
                                    data-catalog-entry="{{ json_encode($entryPayload($entry), JSON_INVALID_UTF8_SUBSTITUTE) }}">Edit</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $isSections ? 5 : 3 }}" class="empty-state">
                                <strong>{{ $isFiltered ? 'No matching '.($isSections ? 'sections' : 'categories') : 'No '.($isSections ? 'sections' : 'categories').' available' }}</strong>
                                <span>{{ $isFiltered ? 'Try a different search or filter.' : ($categories->isEmpty() ? 'Use Add category to create your first category, then add a section.' : 'Use '.($isSections ? 'Add section' : 'Add category').' to create a catalog entry.') }}</span>
                                @if ($isFiltered)
                                    <a class="page-button" href="{{ route('dashboard.violations.index', ['catalog' => $catalog]) }}">Clear filters</a>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="table-footer">
            <span>Showing {{ $entries->firstItem() ?? 0 }}–{{ $entries->lastItem() ?? 0 }} of {{ number_format($entries->total()) }} {{ $isSections ? 'sections' : 'categories' }}</span>
            <nav class="pagination-actions" aria-label="{{ $isSections ? 'Section pages' : 'Category pages' }}">
                @if ($entries->onFirstPage())<span class="page-button is-disabled" aria-disabled="true">Previous</span>@else<a class="page-button" href="{{ $entries->previousPageUrl() }}">Previous</a>@endif
                <span class="catalog-page-number">Page {{ $entries->currentPage() }} of {{ max(1, $entries->lastPage()) }}</span>
                @if ($entries->hasMorePages())<a class="page-button" href="{{ $entries->nextPageUrl() }}">Next</a>@else<span class="page-button is-disabled" aria-disabled="true">Next</span>@endif
            </nav>
        </div>
    </section>

    <dialog class="attendance-restriction-modal catalog-modal" id="editCatalogModal" aria-labelledby="editCatalogTitle" aria-describedby="editCatalogContext catalogHistoryHelp"
        @if ($retryPayload) data-retry-entry="{{ json_encode($retryPayload, JSON_INVALID_UTF8_SUBSTITUTE) }}" @endif>
        <div class="attendance-modal-head">
            <div>
                <h2 id="editCatalogTitle" tabindex="-1">{{ $isSections ? 'Edit violation section' : 'Edit violation category' }}</h2>
                <p id="editCatalogContext"></p>
            </div>
            <button type="button" data-close-catalog-modal aria-label="Close {{ $isSections ? 'Edit violation section' : 'Edit violation category' }} dialog">&times;</button>
        </div>
        <form class="attendance-restriction-form catalog-edit-form" id="editCatalogForm" method="POST" action="" novalidate>
            @csrf
            <input type="hidden" name="_method" value="PUT" id="catalogMethod" disabled>
            <div class="catalog-fields">
                <div class="form-field" id="catalogSectionField" hidden>
                    <label for="catalogSection">Section number</label>
                    <input id="catalogSection" name="section_id" type="number" min="1" max="2147483647" step="1" inputmode="numeric" disabled
                        aria-describedby="catalogSectionHelp{{ $sectionError ? ' catalogSectionError' : '' }}" @if ($sectionError) aria-invalid="true" @endif>
                    <small class="catalog-field-help" id="catalogSectionHelp">Enter the section number from the applicable ordinance. The number must be unique.</small>
                    <span class="catalog-field-error" id="catalogSectionError" @if (!$sectionError) hidden @endif>{{ $sectionError ? $errors->first('section_id') : '' }}</span>
                </div>
                <div class="form-field" id="catalogLabelField" @if ($isSections) hidden @endif>
                    <label for="catalogLabel">Category name</label>
                    <input id="catalogLabel" name="label" type="text" maxlength="255" @if (!$isSections) required @else disabled @endif
                        aria-describedby="catalogLabelHelp{{ $labelError ? ' catalogLabelError' : '' }}" @if ($labelError) aria-invalid="true" @endif>
                    <small class="catalog-field-help" id="catalogLabelHelp">Maximum 255 characters.</small>
                    <span class="catalog-field-error" id="catalogLabelError" @if (!$labelError) hidden @endif>{{ $labelError ? $errors->first('label') : '' }}</span>
                </div>
                <div class="form-field" id="catalogCategoryField" @if (!$isSections) hidden @endif>
                    <label for="catalogCategory">Category</label>
                    <select id="catalogCategory" name="violation_issued_id" @if ($isSections) required @else disabled @endif
                        aria-describedby="catalogCategoryHelp{{ $categoryError ? ' catalogCategoryError' : '' }}" @if ($categoryError) aria-invalid="true" @endif>
                        <option value="">Select a category</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->getKey() }}">{{ $category->label }}</option>
                        @endforeach
                    </select>
                    <small class="catalog-field-help" id="catalogCategoryHelp">Choose the category for this section.</small>
                    <span class="catalog-field-error" id="catalogCategoryError" @if (!$categoryError) hidden @endif>{{ $categoryError ? $errors->first('violation_issued_id') : '' }}</span>
                </div>
                <div class="form-field" id="catalogDescriptionField" @if (!$isSections) hidden @endif>
                    <label for="catalogDescription">Violation description</label>
                    <textarea id="catalogDescription" name="description" rows="6" maxlength="5000" @if ($isSections) required @else disabled @endif
                        aria-describedby="catalogDescriptionHelp{{ $descriptionError ? ' catalogDescriptionError' : '' }}" @if ($descriptionError) aria-invalid="true" @endif></textarea>
                    <small class="catalog-field-help" id="catalogDescriptionHelp">Maximum 5,000 characters.</small>
                    <span class="catalog-field-error" id="catalogDescriptionError" @if (!$descriptionError) hidden @endif>{{ $descriptionError ? $errors->first('description') : '' }}</span>
                </div>
                <div class="form-field">
                    <label for="catalogFines">Fine (PHP)</label>
                    <input id="catalogFines" name="fines" type="number" min="0" step="0.01" max="99999999.99" inputmode="decimal"
                        aria-describedby="catalogFinesHelp{{ $finesError ? ' catalogFinesError' : '' }}" @if ($finesError) aria-invalid="true" @endif>
                    <small class="catalog-field-help" id="catalogFinesHelp">Leave blank if no fine has been set.</small>
                    <span class="catalog-field-error" id="catalogFinesError" @if (!$finesError) hidden @endif>{{ $finesError ? $errors->first('fines') : '' }}</span>
                </div>
                <p class="catalog-history-help" id="catalogHistoryHelp">Catalog changes apply to future use. Existing ticket records keep their recorded descriptions and amounts.</p>
            </div>
            <div class="attendance-modal-actions">
                <button type="button" data-close-catalog-modal aria-label="Cancel {{ $isSections ? 'Edit violation section' : 'Edit violation category' }} dialog">Cancel</button>
                <button type="submit">Save changes</button>
            </div>
        </form>
    </dialog>
@endsection

@push('scripts')
    <script src="{{ asset('js/violation-catalog.js') }}?v={{ filemtime(public_path('js/violation-catalog.js')) }}" defer></script>
@endpush

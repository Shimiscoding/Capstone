<?php

namespace App\Http\Requests;

use App\Services\ViolationCatalog;
use App\Support\ViolationCatalogContext;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveViolationCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'fines' => ['bail', 'present', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];

        if ($this->catalog() === 'sections') {
            $rules['description'] = ['bail', 'required', 'string', 'max:5000'];
            $rules['violation_issued_id'] = ['bail', 'required', 'integer', Rule::exists('violation_issued', 'id')];
            if ($this->creating()) {
                $rules['section_id'] = ['bail', 'required', 'integer', 'min:1', 'max:2147483647', Rule::unique('violations_type', 'section_id')];
            }
        } else {
            $category = $this->route('category');
            $rules['label'] = [
                'bail', 'required', 'string', 'max:255',
                Rule::unique('violation_issued', 'label')->ignore($category),
                Rule::unique('violation_issued', 'form_key')->ignore($category),
                function (string $attribute, mixed $value, \Closure $fail) use ($category): void {
                    $canonical = ViolationCatalog::groupFor($value);
                    if (in_array($canonical, [...ViolationCatalog::COMMON_GROUPS, 'Others'], true)
                        && $canonical !== $category?->form_key) {
                        $fail('This name belongs to another printed form category.');
                    }
                },
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'fines.present' => 'Enter a fine amount or leave it blank if no fine has been set.',
            'fines.numeric' => 'Enter a valid fine amount in pesos.',
            'fines.decimal' => 'Use no more than two decimal places for the fine.',
            'fines.min' => 'The fine must be zero or greater.',
            'fines.max' => 'The fine must not exceed 99,999,999.99 pesos.',
            'description.required' => 'Enter the violation description.',
            'label.required' => 'Enter the category name.',
            'label.unique' => 'This category name is already in use or belongs to another printed form category.',
            'violation_issued_id.required' => 'Select a category for this section.',
            'violation_issued_id.integer' => 'Select a category from the list.',
            'violation_issued_id.exists' => 'Select an available category from the list.',
            'section_id.required' => 'Enter the section number.',
            'section_id.integer' => 'Use a whole number for the section.',
            'section_id.min' => 'The section number must be at least 1.',
            'section_id.max' => 'The section number must not exceed 2,147,483,647.',
            'section_id.unique' => 'This section number is already in use.',
        ];
    }

    public function catalog(): string
    {
        return $this->routeIs('dashboard.violations.sections.*') ? 'sections' : 'categories';
    }

    public function creating(): bool
    {
        return $this->routeIs('dashboard.violations.categories.store', 'dashboard.violations.sections.store');
    }

    public function returnQuery(): array
    {
        return ViolationCatalogContext::query($this, $this->catalog());
    }

    protected function failedValidation(Validator $validator): void
    {
        $entry = $this->route('section') ?? $this->route('category');
        // Explicitly flash route-derived identity: Laravel's default handler flashes
        // the original request rather than the prepared FormRequest instance.
        $response = $this->expectsJson() ? null : redirect()->to($this->getRedirectUrl())
            ->withErrors($validator, $this->errorBag)
            ->withInput($this->only(['label', 'description', 'fines', 'section_id', 'violation_issued_id']) + [
                'catalog_kind' => $this->catalog(),
                'catalog_action' => $this->creating() ? 'create' : 'edit',
                'catalog_id' => $entry ? (string) $entry->getKey() : null,
            ]);

        throw (new ValidationException($validator, $response))
            ->errorBag($this->errorBag)
            ->redirectTo($this->getRedirectUrl());
    }

    protected function getRedirectUrl(): string
    {
        return route('dashboard.violations.index', $this->returnQuery());
    }
}

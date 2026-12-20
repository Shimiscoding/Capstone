<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationIssued;
use App\Models\ViolationType;
use App\Services\ViolationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ViolationCatalogCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_add_a_category_and_section_and_the_api_exposes_them(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin);
        $this->post(route('dashboard.violations.categories.store'), [
            'label' => 'New category', 'fines' => '650.25', 'form_key' => 'Spoofed', 'sort_order' => 0, 'id' => 999,
        ])->assertRedirect(route('dashboard.violations.index', ['catalog' => 'categories']))
            ->assertSessionHasNoErrors()->assertSessionHas('violation_catalog_success');
        $category = ViolationIssued::where('label', 'New category')->firstOrFail();
        $this->assertSame('650.25', $category->fines);
        $this->assertSame('New category', $category->form_key);
        $this->assertSame(13, $category->sort_order);
        $this->assertSame(14, $category->id);
        $this->assertDatabaseCount('violation_issued', 14);

        $this->post(route('dashboard.violations.sections.store'), [
            'section_id' => 74, 'violation_issued_id' => $category->id,
            'description' => 'New section description', 'fines' => '850.50',
        ])->assertRedirect(route('dashboard.violations.index', ['catalog' => 'sections']))
            ->assertSessionHasNoErrors()->assertSessionHas('violation_catalog_success');
        $section = ViolationType::findOrFail(74);
        $this->assertSame($category->id, $section->violation_issued_id);
        $this->assertSame('850.50', $section->fines);
        $this->assertDatabaseCount('violations_type', 74);
        $this->getJson('/api/violation-types?form_group=New%20category')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.section_id', 74)
            ->assertJsonPath('data.0.violation_issued_id', $category->id)
            ->assertJsonPath('data.0.description', 'New section description')->assertJsonPath('data.0.fines', '850.50');
        $this->getJson('/api/violation-form-options')->assertOk()
            ->assertJsonPath('data.13.id', $category->id)->assertJsonPath('data.13.label', 'New category');
        foreach ([[$category, ViolationIssued::class], [$section, ViolationType::class]] as [$entry, $type]) {
            $audit = AuditLog::where('auditable_type', $type)->where('auditable_id', $entry->getKey())
                ->where('event', 'created')->latest('id')->firstOrFail();
            $this->assertSame($admin->id, $audit->user_id);
        }

        $this->put(route('dashboard.violations.categories.update', $category), ['label' => 'Renamed custom category', 'fines' => null])->assertSessionHasNoErrors();
        $this->assertSame($category->id, ViolationCatalog::formOptionFor('New category')->id);
    }

    public function test_only_admins_can_add_categories_and_sections(): void
    {
        $routes = ['dashboard.violations.categories.store', 'dashboard.violations.sections.store'];
        foreach ($routes as $route) {
            $this->post(route($route), [])->assertRedirect(route('login'));
        }
        foreach ([User::ROLE_SUPERVISOR, User::ROLE_OFFICER, User::ROLE_CASHIER] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            foreach ($routes as $route) {
                $this->postJson(route($route), [])->assertForbidden();
            }
        }
        $this->assertDatabaseCount('violation_issued', 13);
        $this->assertDatabaseCount('violations_type', 73);
    }

    public function test_new_category_names_and_fines_are_validated(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $url = route('dashboard.violations.categories.store');
        foreach (['', str_repeat('x', 256), ['bad'], 'Illegal parking', 'no helmet', 'Road obstruction'] as $label) {
            $this->postJson($url, ['label' => $label, 'fines' => null])->assertUnprocessable()->assertJsonValidationErrors('label');
        }
        foreach (['-0.01', 'bad', '10.123', '100000000', ['bad']] as $fine) {
            $this->postJson($url, ['label' => 'Valid new name', 'fines' => $fine])->assertUnprocessable()->assertJsonValidationErrors('fines');
        }
        $this->postJson($url, ['label' => 'Valid new name'])->assertUnprocessable()->assertJsonValidationErrors('fines');
        $this->assertDatabaseCount('violation_issued', 13);
        $this->post($url, ['label' => 'Zero fine category', 'fines' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', ViolationIssued::where('label', 'Zero fine category')->firstOrFail()->fines);
        $this->post($url, ['label' => 'Unset fine category', 'fines' => ''])->assertSessionHasNoErrors();
        $this->assertNull(ViolationIssued::where('label', 'Unset fine category')->firstOrFail()->fines);
    }

    public function test_new_sections_require_a_unique_valid_number_description_and_available_category(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $url = route('dashboard.violations.sections.store');
        $valid = ['section_id' => 74, 'violation_issued_id' => 13, 'description' => 'New section', 'fines' => null];
        foreach ([1, 0, -1, '74.5', 2147483648, 'bad', ['bad'], null] as $number) {
            $this->postJson($url, array_replace($valid, ['section_id' => $number]))
                ->assertUnprocessable()->assertJsonValidationErrors('section_id');
        }
        foreach ([null, 99999, 'bad', ['bad']] as $category) {
            $this->postJson($url, array_replace($valid, ['violation_issued_id' => $category]))
                ->assertUnprocessable()->assertJsonValidationErrors('violation_issued_id');
        }
        foreach (['', str_repeat('x', 5001), ['bad']] as $description) {
            $this->postJson($url, array_replace($valid, ['description' => $description]))
                ->assertUnprocessable()->assertJsonValidationErrors('description');
        }
        foreach (['-1', 'bad', '10.001', ['bad']] as $fine) {
            $this->postJson($url, array_replace($valid, ['fines' => $fine]))
                ->assertUnprocessable()->assertJsonValidationErrors('fines');
        }
        $this->assertDatabaseCount('violations_type', 73);
        $this->post($url, array_replace($valid, ['fines' => '0.00']))->assertSessionHasNoErrors();
        $this->assertSame('0.00', ViolationType::findOrFail(74)->fines);
        $this->post($url, array_replace($valid, ['section_id' => 2147483647]))->assertSessionHasNoErrors();
        $this->assertNull(ViolationType::findOrFail(2147483647)->fines);
    }

    public function test_create_validation_reopens_the_right_dialog_and_preserves_inputs(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->post(route('dashboard.violations.sections.store'), [
            'section_id' => 74, 'violation_issued_id' => 3, 'description' => 'Retained new section', 'fines' => '-1.50',
            'catalog_kind' => 'categories', 'catalog_id' => '1', 'catalog_action' => 'edit',
        ])->assertRedirect(route('dashboard.violations.index', ['catalog' => 'sections']))
            ->assertSessionHasErrors('fines')->assertSessionHasInput('section_id', 74)
            ->assertSessionHasInput('violation_issued_id', 3)->assertSessionHasInput('description', 'Retained new section')
            ->assertSessionHasInput('catalog_kind', 'sections')->assertSessionHasInput('catalog_action', 'create');
        $this->assertNull(session()->getOldInput('catalog_id'));
        $this->get(route('dashboard.violations.index', ['catalog' => 'sections']))->assertOk()
            ->assertViewHas('retryCreate', true)->assertViewHas('retryEntry', null);

        $this->post(route('dashboard.violations.categories.store'), ['label' => 'Retained category', 'fines' => '-1.00'])
            ->assertSessionHasErrors('fines')->assertSessionHasInput('label', 'Retained category')
            ->assertSessionHasInput('catalog_kind', 'categories')->assertSessionHasInput('catalog_action', 'create');
        $this->get(route('dashboard.violations.index', ['catalog' => 'categories']))->assertOk()
            ->assertViewHas('retryCreate', true)->assertViewHas('retryEntry', null);
    }

    public function test_section_category_changes_validate_and_future_tickets_use_the_new_pair(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $section = ViolationType::findOrFail(7);
        $url = route('dashboard.violations.sections.update', $section);
        $payload = ['description' => $section->description, 'fines' => null];
        foreach ([null, 99999, 'bad', ['bad']] as $category) {
            $this->putJson($url, $payload + ['violation_issued_id' => $category])
                ->assertUnprocessable()->assertJsonValidationErrors('violation_issued_id');
            $this->assertSame(3, $section->fresh()->violation_issued_id);
        }
        $this->put($url, $payload + ['violation_issued_id' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $section->fresh()->violation_issued_id);
        $this->getJson('/api/violation-types?form_group=Obstruction')->assertOk()
            ->assertJsonFragment(['section_id' => 7, 'violation_issued_id' => 5]);

        $officer = User::factory()->create(['role' => User::ROLE_OFFICER]);
        Sanctum::actingAs($officer);
        $this->postJson('/api/violations', $this->ticketPayload([
            ['violation_issued_id' => 3, 'violations_type_id' => 7],
        ]))->assertUnprocessable()->assertJsonValidationErrors('violations.0');
        $this->postJson('/api/violations', $this->ticketPayload([
            ['violation_issued_id' => 5, 'violations_type_id' => 7],
        ]))->assertCreated()->assertJsonPath('data.issued_violations.0.violation_issued_id', 5);
    }

    public function test_renamed_others_category_still_requires_and_records_custom_details(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $others = ViolationIssued::findOrFail(13);
        $this->put(route('dashboard.violations.categories.update', $others), ['label' => 'Other traffic offenses', 'fines' => null])->assertSessionHasNoErrors();
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_OFFICER]));
        $this->postJson('/api/violations', $this->ticketPayload([['violation_issued_id' => 13]]))
            ->assertUnprocessable()->assertJsonValidationErrors('violations.0.remarks');
        $this->postJson('/api/violations', $this->ticketPayload([
            ['violation_issued_id' => 13, 'remarks' => 'Custom traffic offense details'],
        ]))->assertCreated()->assertJsonPath('data.issued_violations.0.description_snapshot', 'Custom traffic offense details');
        $this->assertDatabaseCount('Ticket_issued', 1);
        $this->assertSame(500.0, Violation::firstOrFail()->fine_amount);
    }

    private function ticketPayload(array $offenses): array
    {
        return [
            'first_name' => 'Sample', 'last_name' => 'Driver', 'vehicle_type' => 'Car', 'fine_amount' => 500,
            'evidence_image' => 'data:image/jpeg;base64,ZXZpZGVuY2U=', 'violations' => $offenses,
        ];
    }
}

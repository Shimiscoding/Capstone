<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\TicketViolationItem;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationIssued;
use App\Models\ViolationType;
use App\Services\ViolationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ViolationCatalogAdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_browse_search_filter_and_page_both_catalogs(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->get(route('dashboard.violations.index'))->assertOk()
            ->assertSeeText('Violation catalog')->assertSeeText('Not set')
            ->assertSee('href="'.route('dashboard.violations.index').'"', false)
            ->assertViewHas('counts', ['categories' => 13, 'sections' => 73])
            ->assertViewHas('entries', fn ($entries) => $entries->count() === 15 && $entries->total() === 73);

        $this->get(route('dashboard.violations.index', ['catalog' => 'sections', 'page' => 2]))
            ->assertOk()->assertViewHas('entries', fn ($entries) => $entries->first()->section_id === 16);

        $category = ViolationIssued::query()->where('label', 'Obstruction')->firstOrFail();
        $this->get(route('dashboard.violations.index', ['search' => 'Obstruction', 'category' => $category->id]))
            ->assertOk()->assertViewHas('entries', fn ($entries) => $entries->isNotEmpty()
                && $entries->every(fn ($entry) => $entry->violation_issued_id === $category->id));

        $this->get(route('dashboard.violations.index', ['catalog' => 'categories', 'search' => 'Illegal parking']))
            ->assertOk()->assertViewHas('entries', fn ($entries) => $entries->count() === 1
                && $entries->first()->label === 'Illegal parking');

        $this->get(route('dashboard.violations.index', ['catalog' => 'categories', 'search' => 'nonexistent category']))
            ->assertOk()->assertViewHas('entries', fn ($entries) => $entries->isEmpty());

        $this->get(route('dashboard.violations.index', ['catalog' => ['categories'], 'search' => ['bad'], 'category' => ['bad'], 'page' => ['bad']]))
            ->assertOk()->assertViewHas('catalog', 'sections')->assertViewHas('search', '')
            ->assertViewHas('categoryFilter', null);
    }

    public function test_guest_and_non_admin_roles_cannot_view_or_edit_the_catalog(): void
    {
        $category = ViolationIssued::query()->firstOrFail();
        $section = ViolationType::query()->firstOrFail();
        $this->get(route('dashboard.violations.index'))->assertRedirect(route('login'));
        $this->put(route('dashboard.violations.categories.update', $category), ['fines' => 100])->assertRedirect(route('login'));

        foreach ([User::ROLE_SUPERVISOR, User::ROLE_OFFICER, User::ROLE_CASHIER] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get(route('dashboard.violations.index'))->assertForbidden();
            $this->put(route('dashboard.violations.categories.update', $category), ['fines' => 100])->assertForbidden();
            $this->put(route('dashboard.violations.sections.update', $section), ['description' => 'Changed', 'fines' => 100])->assertForbidden();
        }

        $this->assertNull($category->fresh()->fines);
        $this->assertNull($section->fresh()->fines);
    }

    public function test_admin_can_edit_category_names_and_fines_without_changing_catalog_identity(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $category = ViolationIssued::query()->firstOrFail();
        $label = $category->label;
        $order = $category->sort_order;
        $formKey = $category->form_key;
        $newLabel = 'Driver license violation';
        $url = route('dashboard.violations.categories.update', ['category' => $category, 'search' => $label]);

        $this->put($url, ['fines' => '1250.50', 'label' => $newLabel, 'sort_order' => 999, 'id' => 999, 'form_key' => 'Tampered'])
            ->assertRedirect(route('dashboard.violations.index', ['catalog' => 'categories', 'search' => $label]))
            ->assertSessionHas('violation_catalog_success');
        $this->assertSame('1250.50', $category->fresh()->fines);
        $this->assertSame($newLabel, $category->fresh()->label);
        $this->assertSame($order, $category->fresh()->sort_order);
        $this->assertSame($formKey, $category->fresh()->form_key);

        $this->put($url, ['label' => $newLabel, 'fines' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $category->fresh()->fines);
        $this->get(route('dashboard.violations.index', ['catalog' => 'categories']))->assertSeeText('₱0.00');
        $this->put($url, ['label' => $newLabel, 'fines' => ''])->assertSessionHasNoErrors();
        $this->assertNull($category->fresh()->fines);
        $this->assertDatabaseCount('violation_issued', 13);
    }

    public function test_section_edits_are_audited_and_existing_ticket_values_are_preserved(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $section = ViolationType::query()->firstOrFail();
        $originalDescription = $section->description;
        $categoryId = $section->violation_issued_id;
        $newCategoryId = ViolationIssued::where('label', 'Obstruction')->firstOrFail()->id;
        $ticket = Violation::create([
            'first_name' => 'Sample', 'last_name' => 'Driver', 'plate_number' => 'TEST 001',
            'vehicle_type' => 'Car', 'fine_amount' => 500, 'status' => 'unpaid',
        ]);
        $item = TicketViolationItem::create([
            'ticket_issued_id' => $ticket->id, 'violation_issued_id' => $categoryId,
            'violations_type_id' => $section->section_id, 'description_snapshot' => $originalDescription,
        ]);
        $ticketBefore = $ticket->fresh()->getRawOriginal();
        $itemBefore = $item->fresh()->getRawOriginal();

        $this->actingAs($admin)->put(route('dashboard.violations.sections.update', $section), [
            'description' => 'Updated section description', 'fines' => '550.25',
            'section_id' => 999, 'violation_issued_id' => $newCategoryId,
        ])->assertRedirect(route('dashboard.violations.index', ['catalog' => 'sections']));

        $this->assertSame('Updated section description', $section->fresh()->description);
        $this->assertSame('550.25', $section->fresh()->fines);
        $this->assertSame($newCategoryId, $section->fresh()->violation_issued_id);
        $this->assertSame($ticketBefore, $ticket->fresh()->getRawOriginal());
        $this->assertSame($itemBefore, $item->fresh()->getRawOriginal());
        $this->assertDatabaseCount('violations_type', 73);

        $audit = AuditLog::query()->where('auditable_type', ViolationType::class)->where('event', 'updated')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame((string) $section->section_id, $audit->auditable_id);
        $this->assertSame(['old' => null, 'new' => '550.25'], $audit->changes['fines']);
        $this->assertSame(['old' => $originalDescription, 'new' => 'Updated section description'], $audit->changes['description']);
        $this->assertSame(['old' => $categoryId, 'new' => $newCategoryId], $audit->changes['violation_issued_id']);

        $this->getJson('/api/violation-types?search=Updated%20section%20description')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.fines', '550.25')->assertJsonPath('data.0.description', 'Updated section description');
    }

    public function test_invalid_fines_are_rejected_for_both_catalogs(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        foreach ([
            [ViolationIssued::query()->firstOrFail(), 'dashboard.violations.categories.update', ['label' => 'Valid category name']],
            [ViolationType::query()->firstOrFail(), 'dashboard.violations.sections.update', ['description' => 'Unchanged on error', 'violation_issued_id' => 13]],
        ] as [$entry, $route, $payload]) {
            $before = $entry->getRawOriginal();
            foreach (['-0.01', 'not a number', '12.345', '100000000', ['bad']] as $fine) {
                $this->putJson(route($route, $entry), $payload + ['fines' => $fine])
                    ->assertUnprocessable()->assertJsonValidationErrors('fines');
                $this->assertSame($before, $entry->fresh()->getRawOriginal());
            }
            $this->putJson(route($route, $entry), $payload)->assertUnprocessable()->assertJsonValidationErrors('fines');
        }
    }

    public function test_failed_edit_keeps_values_and_server_derived_retry_identity_even_off_the_current_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $section = ViolationType::query()->orderByDesc('section_id')->firstOrFail();
        $category = $section->violation_issued_id;
        $query = ['search' => 'no matching rows', 'category' => $category, 'page' => 2];
        $target = route('dashboard.violations.index', ['catalog' => 'sections'] + $query);

        $this->put(route('dashboard.violations.sections.update', ['section' => $section] + $query), [
            'description' => 'Keep this correction', 'fines' => '-20.25',
            'violation_issued_id' => $category,
            'catalog_kind' => 'categories', 'catalog_id' => '999', 'return_url' => 'https://example.com',
        ])->assertRedirect($target)->assertSessionHasErrors('fines')
            ->assertSessionHasInput('description', 'Keep this correction')->assertSessionHasInput('fines', '-20.25')
            ->assertSessionHasInput('catalog_kind', 'sections')->assertSessionHasInput('catalog_id', (string) $section->section_id);

        $this->get($target)->assertOk()->assertViewHas('entries', fn ($entries) => $entries->isEmpty())
            ->assertViewHas('retryEntry', fn ($entry) => $entry?->section_id === $section->section_id);
    }

    public function test_section_description_is_required_and_fine_upper_bound_can_be_saved(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $section = ViolationType::query()->firstOrFail();
        $url = route('dashboard.violations.sections.update', $section);
        foreach (['', str_repeat('x', 5001), ['bad']] as $description) {
            $this->putJson($url, ['description' => $description, 'violation_issued_id' => $section->violation_issued_id, 'fines' => null])
                ->assertUnprocessable()->assertJsonValidationErrors('description');
        }

        $this->put($url, ['description' => $section->description, 'violation_issued_id' => $section->violation_issued_id, 'fines' => '99999999.99'])->assertSessionHasNoErrors();
        $this->assertSame('99999999.99', $section->fresh()->fines);
        $this->put($url, ['description' => $section->description, 'violation_issued_id' => $section->violation_issued_id, 'fines' => '0.00'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $section->fresh()->fines);
        $this->put($url, ['description' => $section->description, 'violation_issued_id' => $section->violation_issued_id, 'fines' => null])->assertSessionHasNoErrors();
        $this->assertNull($section->fresh()->fines);
    }

    public function test_category_rename_preserves_legacy_names_and_current_api_choices(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $category = ViolationIssued::where('label', 'Illegal parking')->firstOrFail();
        $this->put(route('dashboard.violations.categories.update', $category), ['label' => 'Parking violations', 'fines' => '500.00'])
            ->assertSessionHasNoErrors();

        $this->assertSame($category->id, ViolationCatalog::formOptionFor('Illegal parking')->id);
        $this->assertSame($category->id, ViolationCatalog::formOptionFor('Parking violations')->id);
        $this->assertSame(['Parking violations', 'No helmet'], ViolationCatalog::legacyLabels('Parking violations, No helmet'));
        foreach (['Illegal parking', 'Parking violations'] as $name) {
            $this->getJson('/api/violation-types?'.http_build_query(['form_group' => $name]))
                ->assertOk()->assertJsonCount(2, 'data');
        }
        $this->getJson('/api/violation-types')->assertOk()
            ->assertJsonPath('form_options.2', 'Parking violations')
            ->assertJsonPath('form_option_records.2.id', $category->id);

        $ticket = Violation::create([
            'first_name' => 'Sample', 'last_name' => 'Driver', 'plate_number' => 'TEST 001',
            'vehicle_type' => 'Car', 'violation_type' => 'Illegal parking, No helmet', 'fine_amount' => 700, 'status' => 'unpaid',
        ]);
        $this->assertSame([3, 8], $ticket->issuedViolations->pluck('violation_issued_id')->all());
        $this->assertSame(['Illegal parking', 'No helmet'], $ticket->issuedViolations->pluck('description_snapshot')->all());

        $others = ViolationIssued::where('label', 'Others')->firstOrFail();
        $this->put(route('dashboard.violations.categories.update', $others), ['label' => 'Other traffic offenses', 'fines' => null])
            ->assertSessionHasNoErrors();
        $this->assertSame($others->id, ViolationCatalog::formOptionFor('Custom violation prose')->id);
        $unknownTicket = Violation::create([
            'first_name' => 'Another', 'last_name' => 'Driver', 'plate_number' => 'TEST 002',
            'vehicle_type' => 'Car', 'violation_type' => 'Custom violation prose', 'fine_amount' => 500, 'status' => 'unpaid',
        ]);
        $this->assertSame($others->id, $unknownTicket->issuedViolations->first()->violation_issued_id);
        $this->get(route('dashboard.analytics', ['range' => 'all']))->assertOk()
            ->assertViewHas('violationTrends', fn ($rows) => $rows->contains('violation_type', 'Custom violation prose'));
    }

    public function test_category_name_validation_and_retry_keep_the_existing_category(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $category = ViolationIssued::where('label', 'Illegal parking')->firstOrFail();
        $url = route('dashboard.violations.categories.update', $category);
        $before = $category->getRawOriginal();
        foreach (['', str_repeat('x', 256), ['bad'], 'No helmet', 'no helmet', "No driver's license"] as $label) {
            $this->putJson($url, ['label' => $label, 'fines' => '500.00'])
                ->assertUnprocessable()->assertJsonValidationErrors('label');
            $this->assertSame($before, $category->fresh()->getRawOriginal());
        }
        $this->put($url, ['label' => 'Retained category name', 'fines' => '-1.00'])
            ->assertSessionHasErrors('fines')->assertSessionHasInput('label', 'Retained category name')
            ->assertSessionHasInput('catalog_kind', 'categories')->assertSessionHasInput('catalog_id', (string) $category->id);
        $this->get(route('dashboard.violations.index', ['catalog' => 'categories']))->assertOk()
            ->assertViewHas('retryEntry', fn ($entry) => $entry?->id === $category->id);

        $this->put($url, ['label' => 'Parking, stopping and standing', 'fines' => '500.00'])->assertSessionHasNoErrors();
        $this->assertSame(['Parking, stopping and standing'], ViolationCatalog::legacyLabels('Parking, stopping and standing'));
        $this->assertSame($category->id, ViolationCatalog::formOptionFor('Parking, stopping and standing')->id);
        $this->putJson(route('dashboard.violations.categories.update', ViolationIssued::where('label', 'No helmet')->firstOrFail()), [
            'label' => 'Illegal parking', 'fines' => '100.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('label');
    }
}

<?php

namespace Tests\Feature;

use App\Models\OperationalArea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AreaAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('operational_areas')->insertOrIgnore(['name' => 'Abucay', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_user_forms_cannot_assign_or_change_areas(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('dashboard.users.enforcers.create'))->assertOk()->assertDontSee('name="area"', false);
        $attributes = ['firstName' => 'New', 'lastName' => 'Enforcer', 'username' => 'new.enforcer',
            'address' => 'Test address', 'phoneNumber' => '09123456789', 'email' => 'new.enforcer@example.com',
            'role' => User::ROLE_OFFICER, 'password' => 'password123', 'password_confirmation' => 'password123', 'area' => 'Abucay'];
        $this->post(route('dashboard.users.store'), $attributes)->assertSessionHasNoErrors()->assertRedirect();
        $officer = User::where('email', $attributes['email'])->firstOrFail();
        $this->assertNull($officer->area);
        $this->put(route('area-assignments.update', $officer), ['area' => 'Abucay'])->assertSessionHasNoErrors();
        unset($attributes['password'], $attributes['password_confirmation']);
        $attributes['area'] = 'Unauthorized change';
        $this->put(route('dashboard.users.update', $officer), $attributes)->assertSessionHasNoErrors();
        $this->assertSame('Abucay', $officer->fresh()->area);
    }

    public function test_profile_updates_cannot_change_operational_area(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'username' => 'profile.supervisor']);
        $this->actingAs($supervisor)->get(route('profile.edit'))->assertOk()->assertDontSee('name="area"', false);
        $this->put(route('profile.update'), ['firstName' => 'Updated', 'lastName' => 'Supervisor',
            'username' => $supervisor->username, 'address' => 'Test address', 'phoneNumber' => $supervisor->phoneNumber,
            'email' => $supervisor->email, 'area' => 'Abucay'])->assertSessionHasNoErrors();
        $this->assertNull($supervisor->fresh()->area);
    }

    public function test_admin_can_view_and_assign_areas_to_all_officers(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER]);

        $this->actingAs($admin)->get(route('area-assignments.index'))
            ->assertOk()->assertSee($officer->fullName)->assertSee('Area Assignments');

        $this->actingAs($admin)->put(route('area-assignments.update', $officer), ['area' => 'Abucay'])
            ->assertRedirect()->assertSessionHas('area_assignment_success');

        $this->assertSame('Abucay', $officer->fresh()->area);
    }

    public function test_area_filter_only_returns_matching_assignments(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $paloOfficer = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Palo', 'firstName' => 'Palo', 'lastName' => 'Officer']);
        $borgosOfficer = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Borgos', 'firstName' => 'Borgos', 'lastName' => 'Officer']);

        $this->actingAs($admin)->get(route('area-assignments.index', ['type' => 'officer', 'area' => 'Palo']))
            ->assertOk()->assertSee($paloOfficer->fullName)->assertDontSee($borgosOfficer->fullName);
    }

    public function test_create_mapped_area_and_edit_coverage_for_an_existing_assignment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay']);
        $circle = ['type' => 'circle', 'center' => ['lat' => 11.24, 'lng' => 125.0], 'radius' => 90];
        $polygon = ['type' => 'polygon', 'vertices' => [
            ['lat' => 11.24, 'lng' => 125.0], ['lat' => 11.241, 'lng' => 125.01], ['lat' => 11.242, 'lng' => 125.0],
        ]];

        $this->actingAs($admin)->get(route('area-assignments.index'))
            ->assertOk()->assertSee('Search map')->assertSee('Area list')->assertSee('Coverage needed')
            ->assertSee('Edit Abucay')->assertSee('Delete Abucay');
        $this->post(route('area-assignments.areas.store'), ['name' => 'New post', 'coverage' => json_encode($circle)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($circle, OperationalArea::where('name', 'New post')->firstOrFail()->coverage);

        $legacy = OperationalArea::where('name', 'Abucay')->firstOrFail();
        $this->put(route('area-assignments.areas.coverage', $legacy), ['coverage' => json_encode($polygon)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($polygon, $legacy->fresh()->coverage);
        $this->assertSame(['Abucay'], $officer->fresh()->assignedAreas());

        $this->actingAs($officer)->put(route('area-assignments.areas.coverage', $legacy), ['coverage' => json_encode($circle)])->assertForbidden();
    }

    public function test_renaming_an_area_updates_current_primary_and_secondary_assignments(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $area = OperationalArea::where('name', 'Abucay')->firstOrFail();
        $primary = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay']);
        $secondary = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Palo', 'additional_areas' => ['ABUCAY', 'Tacloban']]);

        $this->actingAs($admin)->put(route('area-assignments.areas.coverage', $area), ['name' => 'Abucay Road'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('show_operational_areas', true);

        $this->assertSame('Abucay Road', $area->fresh()->name);
        $this->assertSame(['Abucay Road'], $primary->fresh()->assignedAreas());
        $this->assertSame(['Palo', 'Abucay Road', 'Tacloban'], $secondary->fresh()->assignedAreas());
    }

    public function test_deleting_an_area_removes_it_from_assignments_and_promotes_the_next_area(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $area = OperationalArea::where('name', 'Abucay')->firstOrFail();
        $primary = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay', 'additional_areas' => ['Palo', 'Tacloban']]);
        $secondary = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Palo', 'additional_areas' => ['Abucay']]);
        $only = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay']);

        $this->actingAs($admin)->delete(route('area-assignments.areas.destroy', $area))
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('show_operational_areas', true);

        $this->assertModelMissing($area);
        $this->assertSame(['Palo', 'Tacloban'], $primary->fresh()->assignedAreas());
        $this->assertSame(['Palo'], $secondary->fresh()->assignedAreas());
        $this->assertSame([], $only->fresh()->assignedAreas());
        $this->putJson(route('area-assignments.update', $primary), ['areas' => ['Abucay']])
            ->assertUnprocessable()->assertJsonValidationErrors('areas.0');
    }

    public function test_supervisor_cannot_rename_or_delete_an_area_used_by_another_team(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $otherSupervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay', 'supervisor_id' => $otherSupervisor->id]);
        $area = OperationalArea::where('name', 'Abucay')->firstOrFail();
        $update = route('area-assignments.areas.coverage', $area);
        $delete = route('area-assignments.areas.destroy', $area);

        $this->actingAs($supervisor)->get(route('area-assignments.index'))
            ->assertOk()->assertSee('Edit coverage for Abucay')->assertDontSee('Delete Abucay');
        $this->putJson($update, ['name' => 'Renamed'])->assertUnprocessable()->assertJsonValidationErrors('catalog');
        $this->deleteJson($delete)->assertUnprocessable()->assertJsonValidationErrors('catalog');
        $this->assertSame('Abucay', $officer->fresh()->area);

        $this->actingAs($officer)->deleteJson($delete)->assertForbidden();
        $this->actingAs($otherSupervisor)->delete($delete)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], $officer->fresh()->assignedAreas());
    }

    public function test_new_areas_require_valid_coverage(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->postJson(route('area-assignments.areas.store'), ['name' => 'Unmapped'])
            ->assertUnprocessable()->assertJsonValidationErrors('coverage');

        $crossing = ['type' => 'polygon', 'vertices' => [
            ['lat' => 11.24, 'lng' => 125.0], ['lat' => 11.25, 'lng' => 125.01],
            ['lat' => 11.24, 'lng' => 125.01], ['lat' => 11.25, 'lng' => 125.0],
        ]];
        $this->postJson(route('area-assignments.areas.store'), ['name' => 'Crossing', 'coverage' => json_encode($crossing)])
            ->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $this->assertDatabaseMissing('operational_areas', ['name' => 'Crossing']);
    }

    public function test_enforcer_can_have_five_distinct_areas_and_be_filtered_by_any_of_them(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER, 'area' => 'Abucay']);
        $areas = ['Abucay', 'Anibong', 'Bagacay', 'Calanipawan', 'San Jose', 'Sagkahan'];
        foreach (array_slice($areas, 1) as $area) {
            DB::table('operational_areas')->insert(['name' => $area, 'created_at' => now(), 'updated_at' => now()]);
        }
        $index = route('area-assignments.index');
        $update = route('area-assignments.update', $officer);
        $assigned = array_slice($areas, 0, 5);

        $this->actingAs($admin)->from($index)->put($update, ['areas' => $assigned])
            ->assertRedirect($index)->assertSessionHasNoErrors();
        $this->assertSame($assigned, $officer->fresh()->assignedAreas());
        $this->assertSame('Abucay', $officer->fresh()->area);
        $this->get(route('area-assignments.index', ['area' => 'San Jose']))
            ->assertOk()->assertViewHas('officers', fn ($rows) => $rows->contains('id', $officer->id));

        $this->put($update, ['areas' => $areas])->assertSessionHasErrors('areas');
        $this->followingRedirects()->put($update, [
            'assignment_user_id' => $officer->id,
            'areas' => ['Abucay', 'Abucay'],
        ])->assertOk()->assertSee('Select each duty area only once.')->assertSee('aria-invalid="true"', false);
        $this->assertSame($assigned, $officer->fresh()->assignedAreas());

        $this->put($update, ['areas' => [null, 'San Jose', null, null, null]])->assertSessionHasNoErrors();
        $this->assertSame(['San Jose'], $officer->fresh()->assignedAreas());
        $this->put($update, ['areas' => [null, null, null, null, null]])->assertSessionHasNoErrors();
        $this->assertSame([], $officer->fresh()->assignedAreas());
    }

    public function test_supervisors_cannot_receive_areas_even_through_a_direct_request(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'firstName' => 'Hidden', 'lastName' => 'Supervisor']);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER]);
        $this->actingAs($admin)->get(route('area-assignments.index', ['type' => 'supervisor']))
            ->assertOk()->assertSeeText('Enforcer Area Assignments')->assertSeeText($officer->fullName)
            ->assertViewHas('officers', fn ($rows) => $rows->every(fn ($user) => $user->isOfficer()));
        $this->actingAs($admin)->put(route('area-assignments.update', $supervisor), ['area' => 'Abucay'])->assertForbidden();
        $this->assertNull($supervisor->fresh()->area);
    }

    public function test_supervisor_can_only_view_and_assign_their_own_officers(): void
    {
        $supervisorA = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $supervisorB = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $officerA = User::factory()->create(['role' => User::ROLE_OFFICER, 'supervisor_id' => $supervisorA->id]);
        $officerB = User::factory()->create(['role' => User::ROLE_OFFICER, 'supervisor_id' => $supervisorB->id]);

        $this->actingAs($supervisorA)->get(route('area-assignments.index'))
            ->assertOk()->assertSee($officerA->fullName)->assertDontSee($officerB->fullName);

        $this->actingAs($supervisorA)->put(route('area-assignments.update', $officerA), ['area' => 'Abucay'])
            ->assertRedirect();
        $this->actingAs($supervisorA)->put(route('area-assignments.update', $officerB), ['area' => 'Abucay'])
            ->assertForbidden();
    }

    public function test_officer_cannot_access_area_assignments_on_the_website(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER, 'supervisor_id' => $supervisor->id, 'area' => 'Downtown']);
        $this->actingAs($officer)->get(route('area-assignments.index'))
            ->assertForbidden();
        $this->actingAs($officer)->put(route('area-assignments.update', $officer), ['area' => 'Abucay'])->assertForbidden();
        $this->assertSame('Downtown', $officer->fresh()->area);
    }
}

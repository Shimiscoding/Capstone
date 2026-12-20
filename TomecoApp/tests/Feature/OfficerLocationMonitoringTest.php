<?php

namespace Tests\Feature;

use App\Events\OfficerLocationUpdated;
use App\Models\EnforcerAttendance;
use App\Models\OfficerLocation;
use App\Models\OperationalArea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class OfficerLocationMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_page_renders_for_both_viewer_roles_with_built_assets(): void
    {
        app(Vite::class)->useHotFile(storage_path('framework/testing-location-monitoring.hot'));

        foreach ([User::ROLE_ADMIN, User::ROLE_SUPERVISOR] as $role) {
            $viewer = User::factory()->create(['role' => $role]);

            $this->actingAs($viewer)->get(route('location-monitoring.index'))
                ->assertOk()
                ->assertSee('Location Monitoring')
                ->assertSee('/build/assets/location-monitoring-', false)
                ->assertDontSee('@vite/client', false);
        }
    }

    public function test_timed_in_officer_can_update_one_current_location_and_throttled_history(): void
    {
        Event::fake([OfficerLocationUpdated::class]);
        [$supervisor, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);

        $this->postJson('/api/officer/location', ['latitude' => 11.2445, 'longitude' => 125.0031, 'accuracy' => 7.5, 'speed' => 3.2, 'heading' => 110])->assertOk();
        $this->postJson('/api/officer/location', ['latitude' => 11.24451, 'longitude' => 125.00311])->assertOk();

        $this->assertDatabaseCount('officer_locations', 1);
        $this->assertDatabaseCount('officer_location_histories', 1);
        $this->assertDatabaseHas('officer_locations', ['user_id' => $officer->id, 'team_id' => $supervisor->id, 'is_sharing' => true]);
        Event::assertDispatchedTimes(OfficerLocationUpdated::class, 2);
    }

    public function test_off_duty_officer_and_non_officer_cannot_submit_location(): void
    {
        $officer = User::factory()->create(['role' => User::ROLE_OFFICER]);
        Sanctum::actingAs($officer);
        $this->postJson('/api/officer/location', ['latitude' => 11.24, 'longitude' => 125.00])->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/officer/location', ['latitude' => 11.24, 'longitude' => 125.00])->assertForbidden();
        $this->assertDatabaseCount('officer_locations', 0);
    }

    public function test_invalid_coordinates_are_rejected(): void
    {
        [, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);
        $this->postJson('/api/officer/location', ['latitude' => 91, 'longitude' => -181, 'accuracy' => -1])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude', 'accuracy']);
    }

    public function test_supervisor_only_receives_their_teams_locations_while_admin_receives_all(): void
    {
        [$supervisorA, $officerA] = $this->onDutyOfficer();
        [$supervisorB, $officerB] = $this->onDutyOfficer();
        $officerA->forceFill(['profile_photo_path' => 'profile-photos/test.png'])->save();
        $this->locationFor($officerA, $supervisorA);
        $this->locationFor($officerB, $supervisorB);

        $this->actingAs($supervisorA)->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(1, 'officers')
            ->assertJsonPath('officers.0.id', $officerA->id)
            ->assertJsonPath('officers.0.profile_photo_url', $officerA->profile_photo_url)
            ->assertJsonCount(1, 'teams')
            ->assertJsonPath('teams.0.id', $supervisorA->id);
        $this->actingAs($supervisorB)->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(1, 'officers')
            ->assertJsonPath('officers.0.id', $officerB->id)
            ->assertJsonCount(1, 'teams')
            ->assertJsonPath('teams.0.id', $supervisorB->id);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(2, 'officers')
            ->assertJsonCount(2, 'teams');
    }

    public function test_location_responses_and_broadcasts_include_all_assigned_areas(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $location = $this->locationFor($officer, $supervisor);

        foreach ([['Burgos St.', 'Avenida Veteranos', 'Justice Romualdez St.'], ['Burgos St.'], []] as $areas) {
            $officer->update([
                'area' => $areas[0] ?? null,
                'additional_areas' => count($areas) > 1 ? array_slice($areas, 1) : null,
            ]);

            foreach ([$supervisor, $admin] as $viewer) {
                $this->actingAs($viewer)->getJson(route('location-monitoring.officers'))
                    ->assertOk()
                    ->assertJsonPath('officers.0.area', $areas[0] ?? null)
                    ->assertJsonPath('officers.0.assigned_areas', $areas);
            }

            $event = new OfficerLocationUpdated($location->fresh(['officer.supervisor', 'officer.enforcerAttendances']));
            $this->assertSame($areas, $event->broadcastWith()['officer']['assigned_areas']);
        }
    }

    public function test_location_response_includes_saved_coverage_for_visible_officers_assignments(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        [$otherSupervisor, $otherOfficer] = $this->onDutyOfficer();
        $circle = ['type' => 'circle', 'center' => ['lat' => 11.2445, 'lng' => 125.0031], 'radius' => 125];
        $polygon = ['type' => 'polygon', 'vertices' => [
            ['lat' => 11.2441, 'lng' => 125.0031],
            ['lat' => 11.2442, 'lng' => 125.0036],
            ['lat' => 11.2446, 'lng' => 125.0032],
        ]];
        OperationalArea::create(['name' => 'Burgos St.', 'coverage' => $circle]);
        OperationalArea::create(['name' => 'Avenida Veteranos', 'coverage' => $polygon]);
        OperationalArea::create(['name' => 'Justice Romualdez St.']);
        OperationalArea::create(['name' => 'Rizal Ave.', 'coverage' => $circle]);
        OperationalArea::create(['name' => 'Zamora St.', 'coverage' => $circle]);

        $officer->update(['area' => 'Burgos St.', 'additional_areas' => ['Avenida Veteranos', 'Justice Romualdez St.']]);
        $otherOfficer->update(['area' => 'Rizal Ave.']);
        $this->locationFor($officer, $supervisor);
        $this->locationFor($otherOfficer, $otherSupervisor);

        $this->actingAs($supervisor)->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(2, 'area_coverage')
            ->assertJsonFragment(['name' => 'Burgos St.', 'coverage' => $circle])
            ->assertJsonFragment(['name' => 'Avenida Veteranos', 'coverage' => $polygon])
            ->assertJsonMissing(['name' => 'Rizal Ave.']);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(3, 'area_coverage')
            ->assertJsonFragment(['name' => 'Rizal Ave.', 'coverage' => $circle])
            ->assertJsonMissing(['name' => 'Zamora St.']);
    }

    public function test_time_out_stops_location_sharing(): void
    {
        Event::fake([OfficerLocationUpdated::class]);
        [$supervisor, $officer] = $this->onDutyOfficer();
        $this->locationFor($officer, $supervisor);

        $this->actingAs($supervisor)->post(route('supervisor.enforcers.time-out', $officer))->assertRedirect();
        $this->assertFalse(OfficerLocation::where('user_id', $officer->id)->firstOrFail()->is_sharing);
        Event::assertDispatched(OfficerLocationUpdated::class);
    }

    public function test_time_out_location_appears_without_a_live_tracking_record(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);

        $this->postJson('/api/officer/attendance/time-out', ['latitude' => 11.25, 'longitude' => 125.01])->assertOk();

        $this->assertDatabaseCount('officer_locations', 0);
        $this->actingAs($supervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonCount(1, 'officers')
            ->assertJsonPath('officers.0.id', $officer->id)
            ->assertJsonPath('officers.0.status', 'off_duty')
            ->assertJsonPath('officers.0.latitude', null)
            ->assertJsonPath('officers.0.time_out_location', ['latitude' => 11.25, 'longitude' => 125.01]);

        $otherSupervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $this->actingAs($otherSupervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()->assertJsonCount(0, 'officers');
    }

    public function test_time_out_without_gps_does_not_use_the_last_live_point_for_verification(): void
    {
        Event::fake([OfficerLocationUpdated::class]);
        [$supervisor, $officer] = $this->onDutyOfficer();
        $location = $this->locationFor($officer, $supervisor);
        Sanctum::actingAs($officer);

        $this->postJson('/api/officer/attendance/time-out')->assertOk()
            ->assertJsonPath('attendance.time_out_location', null);

        $this->actingAs($supervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonPath('officers.0.status', 'off_duty')
            ->assertJsonPath('officers.0.latitude', $location->latitude)
            ->assertJsonPath('officers.0.time_out_location', null);
    }

    public function test_time_out_checks_every_mapped_area_and_saves_accuracy_and_result(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        $officer->update(['area' => 'Other post', 'additional_areas' => ['Assigned post']]);
        OperationalArea::create(['name' => 'Other post', 'coverage' => ['type' => 'circle', 'center' => ['lat' => 11.23, 'lng' => 125.0], 'radius' => 100]]);
        $assigned = OperationalArea::create(['name' => 'Assigned post', 'coverage' => ['type' => 'circle', 'center' => ['lat' => 11.25, 'lng' => 125.0], 'radius' => 100]]);
        Sanctum::actingAs($officer);

        $this->postJson('/api/officer/attendance/time-out', ['latitude' => 11.25, 'longitude' => 125, 'accuracy' => 12.5])
            ->assertOk()->assertJsonPath('attendance.time_out_accuracy', 12.5);

        $assigned->update(['coverage' => ['type' => 'circle', 'center' => ['lat' => 11.26, 'lng' => 125.0], 'radius' => 100]]);
        $this->actingAs($supervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()->assertJsonPath('officers.0.time_out_accuracy', 12.5)
            ->assertJsonPath('officers.0.time_out_area_check', ['status' => 'inside', 'area' => 'Assigned post']);
    }

    public function test_polygon_checks_clear_outside_borderline_and_missing_accuracy_fixes(): void
    {
        OperationalArea::create(['name' => 'Patrol zone', 'coverage' => ['type' => 'polygon', 'vertices' => [
            ['lat' => 11.24, 'lng' => 125.0], ['lat' => 11.24, 'lng' => 125.01],
            ['lat' => 11.25, 'lng' => 125.01], ['lat' => 11.25, 'lng' => 125.0],
        ]]]);

        $cases = [
            [['latitude' => 11.245, 'longitude' => 125.005, 'accuracy' => 15], ['status' => 'inside', 'area' => 'Patrol zone']],
            [['latitude' => 11.24995, 'longitude' => 125.005, 'accuracy' => 15], ['status' => 'unverified', 'reason' => 'near_boundary']],
            [['latitude' => 11.25005, 'longitude' => 125.005, 'accuracy' => 15], ['status' => 'unverified', 'reason' => 'near_boundary']],
            [['latitude' => 11.251, 'longitude' => 125.005, 'accuracy' => 15], ['status' => 'outside']],
            [['latitude' => 11.251, 'longitude' => 125.005], ['status' => 'unverified', 'reason' => 'missing_accuracy', 'point_check' => ['status' => 'outside']]],
            [['latitude' => 11.245, 'longitude' => 125.005], ['status' => 'unverified', 'reason' => 'missing_accuracy', 'point_check' => ['status' => 'inside', 'area' => 'Patrol zone']]],
            [['latitude' => 11.251, 'longitude' => 125.005, 'accuracy' => 15], ['status' => 'unverified', 'reason' => 'unmapped_assignment'], ['Legacy post']],
        ];

        foreach ($cases as $case) {
            [$coordinates, $result] = $case;
            [, $officer] = $this->onDutyOfficer();
            $officer->update(['area' => 'Patrol zone', 'additional_areas' => $case[2] ?? null]);
            Sanctum::actingAs($officer);

            $this->postJson('/api/officer/attendance/time-out', $coordinates)->assertOk();
            $this->assertSame($result, $officer->enforcerAttendances()->firstOrFail()->time_out_area_check);
        }
    }

    public function test_older_time_out_with_missing_accuracy_gets_a_point_preview_without_using_live_accuracy(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        $officer->update(['area' => 'Assigned post']);
        OperationalArea::create(['name' => 'Assigned post', 'coverage' => [
            'type' => 'circle', 'center' => ['lat' => 11.25, 'lng' => 125.0], 'radius' => 100,
        ]]);
        $this->locationFor($officer, $supervisor);
        $savedCheck = ['status' => 'unverified', 'reason' => 'missing_accuracy'];
        $attendance = $officer->enforcerAttendances()->firstOrFail();
        $attendance->update([
            'time_out' => now(), 'time_out_latitude' => 11.25, 'time_out_longitude' => 125.0, 'time_out_area_check' => $savedCheck,
        ]);

        $this->actingAs($supervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()
            ->assertJsonPath('officers.0.time_out_accuracy', null)
            ->assertJsonPath('officers.0.time_out_area_check', $savedCheck + [
                'point_check' => ['status' => 'inside', 'area' => 'Assigned post', 'current_coverage' => true],
            ]);

        $this->assertSame($savedCheck, $attendance->fresh()->time_out_area_check);
    }

    public function test_officer_details_link_routes_each_viewer_to_a_page_they_can_open(): void
    {
        [$supervisor, $officer] = $this->onDutyOfficer();
        $this->locationFor($officer, $supervisor);
        $details = $this->actingAs($supervisor)->getJson(route('location-monitoring.officers'))
            ->assertOk()->json('officers.0.details_url');
        $this->get($details)->assertRedirect(route('supervisor.enforcers.attendance', $officer));
        $this->get(route('supervisor.enforcers.attendance', $officer))->assertOk();

        $otherSupervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $this->actingAs($otherSupervisor)->get($details)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get($details)->assertRedirect(route('dashboard.users.enforcers.show', $officer));
    }

    public function test_open_yesterday_record_does_not_authorize_location_sharing_today(): void
    {
        $this->travelTo(Carbon::parse('2026-10-08T23:50:00+08:00'));
        [$supervisor, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);
        $this->postJson('/api/officer/location', ['latitude' => 11.2, 'longitude' => 125])->assertOk();

        $this->travelTo(Carbon::parse('2026-10-09T00:05:00+08:00'));
        $this->getJson('/api/officer/attendance/status')->assertJsonPath('status', 'not_timed_in');
        $this->postJson('/api/officer/location', ['latitude' => 11.3, 'longitude' => 125])
            ->assertForbidden()->assertHeader('X-Tomeco-Location-Status', 'off_duty');
        $this->postJson('/api/officer/attendance/time-in')->assertUnprocessable()
            ->assertJsonPath('message', 'Ask an administrator to correct your missed Time Out before timing in.');
        $this->assertDatabaseHas('officer_locations', ['user_id' => $officer->id, 'latitude' => 11.2]);
        $this->assertDatabaseCount('officer_location_histories', 1);

        $this->actingAs($supervisor, 'web')->getJson(route('location-monitoring.officers'))
            ->assertOk()->assertJsonPath('officers.0.status', 'off_duty')
            ->assertJsonPath('officers.0.is_sharing', false);
    }

    public function test_an_older_location_cannot_replace_a_newer_point_sent_with_a_timezone_offset(): void
    {
        $this->travelTo(Carbon::parse('2026-10-08T10:30:00Z'));
        [, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);
        Event::fake([OfficerLocationUpdated::class]);
        $this->postJson('/api/officer/location', [
            'latitude' => 11.2, 'longitude' => 125, 'recorded_at' => '2026-10-08T18:29:00+08:00',
        ])->assertOk();
        $this->postJson('/api/officer/location', [
            'latitude' => 11.3, 'longitude' => 125, 'recorded_at' => '2026-10-08T10:28:59Z',
        ])->assertOk();

        $location = $officer->currentLocation()->firstOrFail();
        $this->assertSame(11.2, $location->latitude);
        $this->assertSame(Carbon::parse('2026-10-08T10:29:00Z')->getTimestamp(), $location->recorded_at->getTimestamp());
        $this->assertDatabaseCount('officer_location_histories', 1);
        Event::assertDispatchedTimes(OfficerLocationUpdated::class, 1);
    }

    public function test_broadcast_failure_does_not_turn_confirmed_location_or_time_out_into_an_error(): void
    {
        $this->travelTo(Carbon::parse('2026-10-08T18:00:00+08:00'));
        [, $officer] = $this->onDutyOfficer();
        Sanctum::actingAs($officer);
        Event::listen(OfficerLocationUpdated::class, fn () => throw new RuntimeException('Broadcast unavailable.'));

        $this->postJson('/api/officer/location', ['latitude' => 11.2, 'longitude' => 125])->assertOk();
        $this->postJson('/api/officer/attendance/time-out')->assertOk();

        $this->assertFalse($officer->currentLocation()->firstOrFail()->is_sharing);
        $this->assertNotNull($officer->enforcerAttendances()->firstOrFail()->time_out);
    }

    private function onDutyOfficer(): array
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $officer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $supervisor->id,
            'account_status' => User::STATUS_ACTIVE,
            'attendance_restrictions_enabled' => true,
            'attendance_time_in_start' => '00:00',
            'attendance_time_in_end' => '23:59',
            'attendance_time_out_start' => '00:00',
            'attendance_time_out_end' => '23:59',
            'attendance_working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);
        EnforcerAttendance::create(['user_id' => $officer->id, 'supervisor_id' => $supervisor->id, 'attendance_date' => today('Asia/Manila')->toDateString(), 'time_in' => now()]);

        return [$supervisor, $officer];
    }

    private function locationFor(User $officer, User $supervisor): OfficerLocation
    {
        return OfficerLocation::create(['user_id' => $officer->id, 'team_id' => $supervisor->id, 'latitude' => 11.2445, 'longitude' => 125.0031, 'accuracy' => 7, 'is_sharing' => true, 'recorded_at' => now()]);
    }
}

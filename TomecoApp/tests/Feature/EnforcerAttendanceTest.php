<?php

namespace Tests\Feature;

use App\Models\EnforcerAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EnforcerAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_can_manage_attendance_for_an_assigned_enforcer(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $supervisor->id,
            'attendance_restrictions_enabled' => true,
            'attendance_time_in_start' => '00:00',
            'attendance_time_in_end' => '23:59',
            'attendance_time_out_start' => '00:00',
            'attendance_time_out_end' => '23:59',
            'attendance_working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);

        $this->actingAs($supervisor)->post(route('supervisor.enforcers.time-in', $enforcer))->assertRedirect();
        $attendance = EnforcerAttendance::where('user_id', $enforcer->id)->firstOrFail();
        $this->assertNotNull($attendance->time_in);
        $this->assertSame($supervisor->id, $attendance->supervisor_id);

        $this->actingAs($supervisor)->post(route('supervisor.enforcers.time-out', $enforcer))->assertRedirect();
        $this->assertNotNull($attendance->fresh()->time_out);
        $this->assertSame(1, EnforcerAttendance::where('user_id', $enforcer->id)->count());
    }

    public function test_supervisor_cannot_manage_another_supervisors_enforcer(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $otherSupervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $otherSupervisor->id,
        ]);

        $this->actingAs($supervisor)->post(route('supervisor.enforcers.time-in', $enforcer))->assertNotFound();
        $this->assertDatabaseCount('enforcer_attendances', 0);
    }

    public function test_enforcer_name_opens_attendance_details_only_for_their_supervisor(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $otherSupervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $supervisor->id,
            'fullName' => 'Clickable Enforcer',
        ]);

        $this->actingAs($supervisor)
            ->get(route('supervisor.enforcers.attendance', $enforcer))
            ->assertOk()
            ->assertSee('Clickable Enforcer')
            ->assertSee('Complete Time In and Time Out timestamp history');

        $this->actingAs($otherSupervisor)
            ->get(route('supervisor.enforcers.attendance', $enforcer))
            ->assertNotFound();
    }

    public function test_attendance_sidebar_page_is_separate_from_supervisor_home(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $supervisor->id,
            'fullName' => 'Attendance List Enforcer',
        ]);

        $this->actingAs($supervisor)
            ->get(route('supervisor.enforcers.attendance.index'))
            ->assertOk()
            ->assertSee('Enforcer Attendance')
            ->assertSee('Attendance List Enforcer');

        $this->actingAs($supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Assigned enforcers')
            ->assertDontSee('Attendance Records');
    }

    public function test_admin_can_select_enforcers_and_view_their_attendance_details(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create(['role' => User::ROLE_OFFICER, 'supervisor_id' => $supervisor->id, 'fullName' => 'Admin Visible Enforcer']);
        EnforcerAttendance::create(['user_id' => $enforcer->id, 'supervisor_id' => $supervisor->id, 'attendance_date' => today(), 'time_in' => now()]);

        $this->actingAs($admin)->get(route('dashboard.attendance', ['type' => 'enforcer']))
            ->assertOk()
            ->assertSee('Enforcer Attendance')
            ->assertSee('Admin Visible Enforcer');

        $this->actingAs($admin)->get(route('supervisor.enforcers.attendance', $enforcer))
            ->assertOk()
            ->assertSee('Attendance history');
    }

    public function test_mobile_time_in_is_shown_in_the_attendance_timezone_on_the_website(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18T13:49:36Z'));
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR]);
        $enforcer = User::factory()->create([
            'role' => User::ROLE_OFFICER,
            'supervisor_id' => $supervisor->id,
            'attendance_restrictions_enabled' => true,
            'attendance_time_in_start' => '21:00',
            'attendance_time_in_end' => '22:00',
            'attendance_working_days' => ['friday'],
        ]);
        Sanctum::actingAs($enforcer);

        $this->postJson('/api/officer/attendance/time-in', ['latitude' => 11.2445, 'longitude' => 125.0031])
            ->assertCreated()
            ->assertJsonPath('attendance.time_in', '2026-12-18T13:49:36+00:00');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin, 'web')->get(route('dashboard.attendance.enforcers.show', $enforcer))
            ->assertOk()
            ->assertSee('09:49:36 PM')
            ->assertDontSee('01:49:36 PM')
            ->assertSee('data-time-in="21:49"', false);

        $this->actingAs($supervisor, 'web')->get(route('supervisor.enforcers.attendance', $enforcer))
            ->assertOk()->assertSee('09:49:36 PM');
        $this->get(route('supervisor.enforcers.attendance.index'))
            ->assertOk()->assertSee('Dec 18, 2026 09:49 PM');
    }
}

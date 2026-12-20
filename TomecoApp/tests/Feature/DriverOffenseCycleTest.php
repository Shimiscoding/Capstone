<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationIssued;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DriverOffenseCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_offense_labels_cycle_after_every_third_ticket_without_resetting_history(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $expected = ['1st offense', '2nd offense', '3rd offense', '1st offense', '2nd offense', '3rd offense', '1st offense'];
        $tickets = collect();
        foreach ($expected as $index => $label) {
            $tickets->push($this->ticket('2026-10-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT).' 08:00:00'));
        }

        $response = $this->get(route('dashboard.violation-records', ['period' => 'all', 'sort' => 'oldest']))->assertOk();
        $records = $response->viewData('violations')->getCollection()->values();
        $this->assertSame($tickets->pluck('id')->all(), $records->pluck('id')->all());
        $this->assertSame($expected, $records->pluck('driver_offense_label')->all());
        $this->assertSame([1, 2, 3, 1, 2, 3, 1], $records->pluck('driver_offense_number')->all());
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $records->map(fn ($ticket) => (int) $ticket->driver_ticket_number)->all());
        $response->assertSeeText('1st offense')->assertSeeText('2nd offense')->assertSeeText('3rd offense')->assertDontSeeText('4th offense');
        $this->assertDatabaseCount('Ticket_issued', 7);
        $this->assertSame(3500.0, (float) Violation::sum('fine_amount'));
        $this->get(route('dashboard.violation-records.motorist', $tickets->first()))
            ->assertOk()->assertSeeText('7 violations');
    }

    public function test_full_history_sequence_is_preserved_across_filters_sorting_and_pagination(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09T12:00:00+08:00'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        for ($index = 1; $index <= 15; $index++) {
            $this->ticket('2026-09-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT).' 08:00:00');
        }
        $sixteenth = $this->ticket('2026-12-09 01:00:00', ['status' => 'paid']);
        $seventeenth = $this->ticket('2026-12-09 02:00:00', ['violation_type' => 'Obstruction', 'fine_amount' => 1700]);
        foreach ([
            ['period' => 'today', 'status' => 'paid'],
            ['period' => 'today', 'status' => 'unpaid'],
            ['period' => 'all', 'violation_type' => 'Obstruction'],
            ['period' => 'all', 'search' => $seventeenth->display_ticket_number],
            ['period' => 'all', 'sort' => 'fine'],
            ['period' => 'all', 'sort' => 'oldest', 'page' => 2],
            ['period' => 'custom', 'date_from' => '2026-12-09', 'date_to' => '2026-12-09'],
        ] as $filters) {
            $response = $this->get(route('dashboard.violation-records', $filters))->assertOk();
            $expectedTicket = ($filters['status'] ?? '') === 'paid' ? $sixteenth : $seventeenth;
            $this->assertContains($expectedTicket->id, $response->viewData('violations')->getCollection()->pluck('id')->all());
            foreach ($response->viewData('violations') as $record) {
                if ($record->id === $sixteenth->id) {
                    $this->assertSame(16, (int) $record->driver_ticket_number);
                    $this->assertSame('1st offense', $record->driver_offense_label);
                }
                if ($record->id === $seventeenth->id) {
                    $this->assertSame(17, (int) $record->driver_ticket_number);
                    $this->assertSame('2nd offense', $record->driver_offense_label);
                }
            }
        }
        $this->assertDatabaseCount('Ticket_issued', 17);
        $this->travelBack();
    }

    public function test_issue_time_orders_offenses_and_ids_break_equal_time_ties(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $last = $this->ticket('2026-10-03 08:00:00');
        $first = $this->ticket('2026-10-01 08:00:00');
        $second = $this->ticket('2026-10-02 08:00:00');
        $fourth = $this->ticket('2026-10-03 08:00:00');
        $records = $this->get(route('dashboard.violation-records', ['period' => 'all', 'sort' => 'oldest']))
            ->assertOk()->viewData('violations')->getCollection();
        $this->assertSame([$first->id, $second->id, $last->id, $fourth->id], $records->pluck('id')->all());
        $this->assertSame(['1st offense', '2nd offense', '3rd offense', '1st offense'], $records->pluck('driver_offense_label')->all());
    }

    public function test_undated_legacy_tickets_are_ordered_before_dated_tickets_with_id_ties(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $dated = $this->ticket('2026-10-01 08:00:00');
        $firstUndated = $this->ticket('2026-10-02 08:00:00');
        $secondUndated = $this->ticket('2026-10-03 08:00:00');
        DB::table('Ticket_issued')->whereIn('id', [$firstUndated->id, $secondUndated->id])->update(['created_at' => null]);
        $records = $this->get(route('dashboard.violation-records', ['period' => 'all', 'sort' => 'oldest']))
            ->assertOk()->viewData('violations')->getCollection();
        $this->assertSame([$firstUndated->id, $secondUndated->id, $dated->id], $records->pluck('id')->all());
        $this->assertSame(['1st offense', '2nd offense', '3rd offense'], $records->pluck('driver_offense_label')->all());
    }

    public function test_driver_identity_uses_normalized_license_and_keeps_other_drivers_separate(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $first = $this->ticket('2026-10-01 08:00:00', ['license_number' => 'N01-23-456789']);
        $other = $this->ticket('2026-10-02 08:00:00', ['license_number' => 'DIFFERENT-123']);
        $second = $this->ticket('2026-10-03 08:00:00', ['license_number' => 'n0123456789', 'first_name' => 'Updated name']);
        $records = $this->get(route('dashboard.violation-records', ['period' => 'all']))->assertOk()
            ->viewData('violations')->getCollection()->keyBy('id');
        $this->assertSame('1st offense', $records[$first->id]->driver_offense_label);
        $this->assertSame('1st offense', $records[$other->id]->driver_offense_label);
        $this->assertSame('2nd offense', $records[$second->id]->driver_offense_label);
    }

    public function test_name_fallback_groups_known_drivers_but_does_not_group_anonymous_or_unkeyed_rows(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $first = $this->ticket('2026-10-01 08:00:00', ['license_number' => null]);
        $second = $this->ticket('2026-10-02 08:00:00', ['license_number' => null]);
        $independent = [];
        foreach (range(1, 4) as $index) {
            $ticket = $this->ticket('2026-10-03 08:00:00', ['license_number' => null, 'first_name' => null, 'last_name' => null]);
            if ($index > 2) {
                DB::table('Ticket_issued')->where('id', $ticket->id)->update(['motorist_key' => $index === 3 ? null : '']);
            }
            $independent[] = $ticket->id;
        }
        $records = $this->get(route('dashboard.violation-records', ['period' => 'all']))->assertOk()
            ->viewData('violations')->getCollection()->keyBy('id');
        $this->assertSame('1st offense', $records[$first->id]->driver_offense_label);
        $this->assertSame('2nd offense', $records[$second->id]->driver_offense_label);
        foreach ($independent as $id) {
            $this->assertSame('1st offense', $records[$id]->driver_offense_label);
        }
    }

    public function test_multiple_cited_offenses_on_one_ticket_count_as_one_driver_citation(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $first = $this->ticket('2026-10-01 08:00:00');
        $first->issuedViolations()->create([
            'violation_issued_id' => ViolationIssued::where('label', 'No helmet')->firstOrFail()->id,
            'description_snapshot' => 'No helmet',
        ]);
        $second = $this->ticket('2026-10-02 08:00:00');
        $records = $this->get(route('dashboard.violation-records', ['period' => 'all']))->assertOk()
            ->viewData('violations')->getCollection()->keyBy('id');
        $this->assertCount(2, $records[$first->id]->issuedViolations);
        $this->assertSame('1st offense', $records[$first->id]->driver_offense_label);
        $this->assertSame('2nd offense', $records[$second->id]->driver_offense_label);
    }

    public function test_driver_history_labels_match_the_records_list_across_history_pages(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $tickets = collect();
        foreach (range(1, 13) as $index) {
            // Equal timestamps exercise the same stable ID order on both pages.
            $tickets->push($this->ticket('2026-10-01 08:00:00'));
        }
        $this->ticket('2026-10-02 08:00:00', ['license_number' => 'OTHER-123']);
        $list = $this->get(route('dashboard.violation-records', ['period' => 'all']))->assertOk()
            ->viewData('violations')->getCollection()->keyBy('id');
        $firstPage = $this->get(route('dashboard.violation-records.motorist', $tickets->first()))
            ->assertOk()->assertSeeText('13 violations')->assertSeeText('1st offense')->assertSeeText('2nd offense')->assertSeeText('3rd offense');
        $rows = $firstPage->viewData('motoristViolations');
        $this->assertSame(array_reverse($tickets->slice(3)->pluck('id')->all()), $rows->getCollection()->pluck('id')->all());
        foreach ($rows as $record) {
            $this->assertSame($list[$record->id]->driver_offense_label, $record->driver_offense_label);
        }
        $secondPage = $this->get(route('dashboard.violation-records.motorist', [$tickets->first(), 'page' => 2]))->assertOk();
        $rows = $secondPage->viewData('motoristViolations');
        $this->assertSame(['3rd offense', '2nd offense', '1st offense'], $rows->getCollection()->pluck('driver_offense_label')->all());
        $this->assertSame(13, $rows->total());
        $this->assertSame(6500.0, (float) $secondPage->viewData('totalAssessedFines'));
        $this->assertDatabaseCount('Ticket_issued', 14);
    }

    public function test_driver_history_uses_the_same_null_date_order_as_the_records_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $dated = $this->ticket('2026-10-01 08:00:00');
        $firstUndated = $this->ticket('2026-10-02 08:00:00');
        $secondUndated = $this->ticket('2026-10-03 08:00:00');
        DB::table('Ticket_issued')->whereIn('id', [$firstUndated->id, $secondUndated->id])->update(['created_at' => null]);
        $rows = $this->get(route('dashboard.violation-records.motorist', $dated))->assertOk()->viewData('motoristViolations');
        $this->assertSame([$dated->id, $secondUndated->id, $firstUndated->id], $rows->getCollection()->pluck('id')->all());
        $this->assertSame(['3rd offense', '2nd offense', '1st offense'], $rows->getCollection()->pluck('driver_offense_label')->all());
    }

    private function ticket(string $createdAt, array $attributes = []): Violation
    {
        $ticket = Violation::create(array_merge([
            'first_name' => 'Sample', 'last_name' => 'Driver', 'license_number' => 'N01-23-456789',
            'plate_number' => 'TEST 001', 'vehicle_type' => 'Car', 'violation_type' => 'Illegal parking',
            'fine_amount' => 500, 'status' => 'unpaid',
        ], $attributes));
        $ticket->forceFill(['created_at' => $createdAt])->save();

        return $ticket;
    }
}

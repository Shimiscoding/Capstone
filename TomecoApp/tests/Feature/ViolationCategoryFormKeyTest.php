<?php

namespace Tests\Feature;

use App\Models\ViolationIssued;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ViolationCategoryFormKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_keys_are_backfilled_without_changing_existing_records(): void
    {
        $migration = require database_path('migrations/2026_12_09_000100_preserve_violation_category_form_keys.php');
        $migration->down();
        $before = DB::table('violation_issued')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration->up();

        foreach (DB::table('violation_issued')->orderBy('id')->get() as $index => $row) {
            $this->assertSame($row->label, $row->form_key);
            $this->assertSame($before[$index], array_diff_key((array) $row, ['form_key' => true]));
        }
        $category = ViolationIssued::query()->firstOrFail();
        $category->update(['label' => 'New display name', 'form_key' => 'Not mass assignable']);
        $this->assertSame($before[0]['label'], $category->fresh()->form_key);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('violation_issued', 'form_key'));
        $this->assertSame('New display name', $category->fresh()->label);
        $this->assertDatabaseCount('violation_issued', 13);
        $migration->up();
    }
}

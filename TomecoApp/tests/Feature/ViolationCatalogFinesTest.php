<?php

namespace Tests\Feature;

use App\Models\ViolationIssued;
use App\Models\ViolationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ViolationCatalogFinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_and_rolling_back_fines_preserves_existing_catalog_records(): void
    {
        $migration = require database_path('migrations/2026_12_09_000000_add_fines_to_violation_catalog_tables.php');
        $migration->down();
        $before = [];
        foreach (['violation_issued' => 'id', 'violations_type' => 'section_id'] as $table => $key) {
            $before[$table] = DB::table($table)->orderBy($key)->get()->map(fn ($row) => (array) $row)->all();
            $this->assertNotEmpty($before[$table]);
        }

        $migration->up();

        foreach (['violation_issued' => 'id', 'violations_type' => 'section_id'] as $table => $key) {
            $this->assertTrue(Schema::hasColumn($table, 'fines'));
            $rows = DB::table($table)->orderBy($key)->get()->map(fn ($row) => (array) $row);
            $this->assertTrue($rows->every(fn ($row) => $row['fines'] === null));
            $this->assertSame($before[$table], $rows->map(fn ($row) => array_diff_key($row, ['fines' => true]))->all());
        }

        $migration->down();

        foreach (['violation_issued' => 'id', 'violations_type' => 'section_id'] as $table => $key) {
            $this->assertFalse(Schema::hasColumn($table, 'fines'));
            $this->assertSame($before[$table], DB::table($table)->orderBy($key)->get()->map(fn ($row) => (array) $row)->all());
        }
        $migration->up();
    }

    public function test_catalog_models_store_precise_fines_and_allow_zero_or_unset_amounts(): void
    {
        $option = ViolationIssued::query()->firstOrFail();
        $section = ViolationType::query()->firstOrFail();
        $this->assertNull($option->fines);
        $this->assertNull($section->fines);

        $option->update(['fines' => '1234.50']);
        $section->update(['fines' => '750.25']);
        $this->assertSame('1234.50', $option->fresh()->fines);
        $this->assertSame('750.25', $section->fresh()->fines);

        $option->update(['fines' => '0.00']);
        $section->update(['fines' => null]);
        $this->assertSame('0.00', $option->fresh()->fines);
        $this->assertNull($section->fresh()->fines);
    }
}

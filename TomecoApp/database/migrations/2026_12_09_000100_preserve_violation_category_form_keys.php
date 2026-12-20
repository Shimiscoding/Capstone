<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('violation_issued', function (Blueprint $table): void {
            $table->string('form_key')->nullable()->unique();
        });

        // Keep the original printed-form name as an immutable compatibility key.
        // Display labels may change while existing clients continue sending it.
        DB::table('violation_issued')->update(['form_key' => DB::raw('label')]);
    }

    public function down(): void
    {
        Schema::table('violation_issued', function (Blueprint $table): void {
            $table->dropUnique(['form_key']);
            $table->dropColumn('form_key');
        });
    }
};

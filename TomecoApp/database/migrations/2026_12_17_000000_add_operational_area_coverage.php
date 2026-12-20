<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_areas', function (Blueprint $table): void {
            $table->json('coverage')->nullable();
        });
        Schema::table('enforcer_attendances', function (Blueprint $table): void {
            $table->double('time_out_accuracy')->nullable();
            $table->json('time_out_area_check')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('enforcer_attendances', function (Blueprint $table): void {
            $table->dropColumn(['time_out_accuracy', 'time_out_area_check']);
        });
        Schema::table('operational_areas', function (Blueprint $table): void {
            $table->dropColumn('coverage');
        });
    }
};

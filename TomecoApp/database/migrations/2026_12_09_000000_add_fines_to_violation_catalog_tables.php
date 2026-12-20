<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('violation_issued', function (Blueprint $table): void {
            $table->decimal('fines', 10, 2)->nullable();
        });

        Schema::table('violations_type', function (Blueprint $table): void {
            $table->decimal('fines', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('violations_type', function (Blueprint $table): void {
            $table->dropColumn('fines');
        });

        Schema::table('violation_issued', function (Blueprint $table): void {
            $table->dropColumn('fines');
        });
    }
};

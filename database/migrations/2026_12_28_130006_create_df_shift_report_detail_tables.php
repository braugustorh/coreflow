<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_shift_drilling_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->foreignId('df_drill_hole_id')->constrained('df_drill_holes')->restrictOnDelete();
            $table->string('run_type', 20)->default('diamante'); // diamante | casing | tricono | otro
            $table->string('diameter', 20);
            $table->decimal('from_depth', 8, 2);
            $table->decimal('to_depth', 8, 2);
            $table->decimal('advance', 8, 2);
            $table->string('hole_condition', 255)->nullable();
            $table->string('water_return_pct', 60)->nullable();
            $table->string('barrel_type', 80)->nullable();
            $table->boolean('is_diameter_change')->default(false);
            $table->timestamps();

            $table->index(['df_drill_hole_id', 'run_type']);
        });

        Schema::create('df_shift_casings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->foreignId('df_drill_hole_id')->nullable()->constrained('df_drill_holes')->nullOnDelete();
            $table->string('diameter', 20);
            $table->decimal('from_depth', 8, 2)->default(0);
            $table->decimal('to_depth', 8, 2)->default(0);
            $table->decimal('total_length', 8, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('df_shift_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained('df_activities')->restrictOnDelete();
            $table->decimal('hours', 5, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('df_shift_consumables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->foreignId('consumable_id')->constrained('df_consumables')->restrictOnDelete();
            $table->decimal('quantity', 10, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('df_shift_bit_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->foreignId('consumable_id')->nullable()->constrained('df_consumables')->nullOnDelete();
            $table->string('serial_number', 100)->nullable();
            $table->string('diameter', 20)->nullable();
            $table->decimal('from_depth', 8, 2)->nullable();
            $table->decimal('to_depth', 8, 2)->nullable();
            $table->decimal('total_meters', 8, 2)->nullable();
            $table->string('status', 30)->nullable();
            $table->string('other_tools', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('df_shift_crew', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_report_id')->constrained('df_shift_reports')->cascadeOnDelete();
            $table->string('role', 30); // supervisor | perforista | ayudante
            $table->string('full_name', 150);
            $table->decimal('hours', 5, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_shift_crew');
        Schema::dropIfExists('df_shift_bit_usages');
        Schema::dropIfExists('df_shift_consumables');
        Schema::dropIfExists('df_shift_activities');
        Schema::dropIfExists('df_shift_casings');
        Schema::dropIfExists('df_shift_drilling_runs');
    }
};

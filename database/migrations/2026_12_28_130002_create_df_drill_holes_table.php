<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_drill_holes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->nullable()->constrained('df_contractors')->nullOnDelete();
            $table->foreignId('sede_id')->constrained('sedes')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->nullOnDelete();
            $table->foreignId('coreflow_drill_hole_id')->nullable()->constrained('drill_holes')->nullOnDelete();
            $table->string('nombre_barreno', 100)->unique();
            $table->string('drilling_type', 20)->nullable()->default('Con');
            $table->string('status', 20)->default('Prc')->index();
            $table->decimal('start_depth', 8, 2)->default(0);
            $table->decimal('current_depth', 8, 2)->default(0);
            $table->decimal('planned_depth', 8, 2)->nullable();
            $table->decimal('dip', 5, 2)->nullable();
            $table->decimal('azimuth', 5, 2)->nullable();
            $table->string('planilla', 100)->nullable();
            $table->boolean('is_child')->default(false);
            $table->foreignId('parent_id')->nullable()->constrained('df_drill_holes')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_drill_holes');
    }
};

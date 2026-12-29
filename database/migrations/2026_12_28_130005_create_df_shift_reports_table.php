<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_shift_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained('df_contractors')->restrictOnDelete();
            $table->foreignId('sede_id')->constrained('sedes')->restrictOnDelete();
            $table->foreignId('proyecto_id')->nullable()->constrained('proyectos')->nullOnDelete();
            $table->foreignId('machine_id')->constrained('df_machines')->restrictOnDelete();
            $table->date('report_date')->index();
            $table->string('shift', 10); // DIA | NOCHE
            $table->string('planilla', 100)->nullable();
            $table->decimal('dip', 5, 2)->nullable();
            $table->decimal('azimuth', 5, 2)->nullable();

            // Medidor de flujo de agua (Galones y m3)
            $table->decimal('flowmeter_start_gal', 12, 2)->nullable();
            $table->decimal('flowmeter_end_gal', 12, 2)->nullable();
            $table->decimal('flowmeter_total_gal', 12, 2)->nullable();
            $table->decimal('flowmeter_start_m3', 12, 3)->nullable();
            $table->decimal('flowmeter_end_m3', 12, 3)->nullable();
            $table->decimal('flowmeter_total_m3', 12, 3)->nullable();

            // Combustible y notas operativas
            $table->decimal('diesel_liters', 10, 2)->default(0);
            $table->text('shift_comments')->nullable();
            $table->text('lost_equipment_notes')->nullable();
            $table->text('gyro_surveys')->nullable();
            $table->text('gyro_spt')->nullable();
            $table->string('driller_name', 150)->nullable();
            $table->string('supervisor_name', 150)->nullable();

            // Flujo de estados y validación
            $table->string('status', 20)->default('draft')->index();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->text('validation_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['machine_id', 'report_date', 'shift'], 'df_shift_reports_machine_date_shift_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_shift_reports');
    }
};

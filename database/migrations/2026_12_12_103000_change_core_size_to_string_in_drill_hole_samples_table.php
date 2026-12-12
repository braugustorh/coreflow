<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cambia core_size de ENUM('PQ', 'HQ', 'NQ', 'BQ') a VARCHAR(20) NULL
     * para soportar diámetros adicionales como HQ3, NQ2 y N/A.
     */
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE drill_hole_samples MODIFY COLUMN core_size VARCHAR(20) NULL');
        } else {
            Schema::table('drill_hole_samples', function (Blueprint $table) {
                $table->string('core_size', 20)->nullable()->change();
            });
        }
    }

    /**
     * Revierte core_size al ENUM original normalizando valores no soportados.
     */
    public function down(): void
    {
        DB::table('drill_hole_samples')->where('core_size', 'HQ3')->update(['core_size' => 'HQ']);
        DB::table('drill_hole_samples')->where('core_size', 'NQ2')->update(['core_size' => 'NQ']);
        DB::table('drill_hole_samples')
            ->whereNotNull('core_size')
            ->whereNotIn('core_size', ['PQ', 'HQ', 'NQ', 'BQ'])
            ->update(['core_size' => null]);

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE drill_hole_samples MODIFY COLUMN core_size ENUM('PQ', 'HQ', 'NQ', 'BQ') NULL");
        } else {
            Schema::table('drill_hole_samples', function (Blueprint $table) {
                $table->enum('core_size', ['PQ', 'HQ', 'NQ', 'BQ'])->nullable()->change();
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('df_contractors', function (Blueprint $table) {
            $table->string('shift_hours_scheme', 20)
                ->default('flexible_12_14')
                ->after('contact_email');
        });
    }

    public function down(): void
    {
        Schema::table('df_contractors', function (Blueprint $table) {
            $table->dropColumn('shift_hours_scheme');
        });
    }
};

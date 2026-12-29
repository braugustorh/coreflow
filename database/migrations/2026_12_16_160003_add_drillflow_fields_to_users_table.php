<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('contractor_id')
                ->nullable()
                ->after('sede_id')
                ->constrained('df_contractors')
                ->nullOnDelete();
            $table->boolean('can_access_coreflow')->default(true)->after('is_active');
            $table->boolean('can_access_drillflow')->default(false)->after('can_access_coreflow');
            $table->boolean('df_all_projects')->default(false)->after('can_access_drillflow');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contractor_id');
            $table->dropColumn([
                'can_access_coreflow',
                'can_access_drillflow',
                'df_all_projects',
            ]);
        });
    }
};

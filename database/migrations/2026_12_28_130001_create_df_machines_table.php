<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_machines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained('df_contractors')->cascadeOnDelete();
            $table->string('identifier', 60);
            $table->string('model', 100)->nullable();
            $table->string('drilling_type', 20)->nullable()->default('DD');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['contractor_id', 'identifier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_machines');
    }
};

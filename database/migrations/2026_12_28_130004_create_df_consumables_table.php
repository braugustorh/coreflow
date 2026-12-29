<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_consumables', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('brand', 80)->nullable();
            $table->string('category', 30)->default('additive')->index();
            $table->string('subcategory', 80)->nullable();
            $table->string('presentation', 50)->nullable();
            $table->decimal('reference_cost_usd', 10, 4)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_consumables');
    }
};

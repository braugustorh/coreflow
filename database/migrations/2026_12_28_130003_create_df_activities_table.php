<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('df_activities', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->index();
            $table->string('name', 120);
            $table->string('category', 30)->index();
            $table->boolean('counts_toward_shift_hours')->default(true);
            $table->boolean('is_productive')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['name', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_activities');
    }
};

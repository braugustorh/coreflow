<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_sack_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->cascadeOnDelete();
            $table->foreignId('drill_hole_sample_id')->constrained('drill_hole_samples')->cascadeOnDelete();
            $table->unsignedInteger('sack_number');
            $table->unsignedSmallInteger('position');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['work_order_id', 'drill_hole_sample_id'], 'wo_sack_items_wo_sample_unique');
            $table->index(['work_order_id', 'sack_number', 'position'], 'wo_sack_items_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_sack_items');
    }
};

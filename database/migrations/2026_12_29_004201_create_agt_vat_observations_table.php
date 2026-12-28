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
        Schema::create('agt_vat_observations', function (Blueprint $table) {
            $table->foreignId('legal_entity_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('binding', 64);
            $table->string('regime', 24);
            $table->date('checked_on');
            $table->unsignedBigInteger('revision');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agt_vat_observations');
    }
};

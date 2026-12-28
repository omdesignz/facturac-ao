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
        Schema::table('legal_entities', function (Blueprint $table) {
            $table->text('agt_taxpayer_public_key')->nullable();
            $table->timestamp('agt_key_proved_at')->nullable();
            $table->timestamp('agt_key_confirmed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('legal_entities', function (Blueprint $table) {
            $table->dropColumn(['agt_taxpayer_public_key', 'agt_key_proved_at', 'agt_key_confirmed_at']);
        });
    }
};

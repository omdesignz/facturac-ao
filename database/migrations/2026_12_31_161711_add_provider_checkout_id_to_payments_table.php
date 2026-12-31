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
        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('provider_checkout_id')->nullable();
            $table->unique(['provider', 'environment', 'client_fingerprint', 'provider_checkout_id'], 'payments_provider_checkout_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique('payments_provider_checkout_id_unique');
            $table->dropColumn('provider_checkout_id');
        });
    }
};

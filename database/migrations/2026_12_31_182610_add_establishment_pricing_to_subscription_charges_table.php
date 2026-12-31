<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->unsignedInteger('establishment_count')->nullable();
            $table->unsignedBigInteger('unit_amount_minor')->nullable();
            $table->ulid('establishment_public_id')->nullable();
            $table->json('establishment_proration')->nullable();
            $table->index(['workspace_subscription_id', 'status', 'period_ends_at'], 'subscription_coverage');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->dropIndex('subscription_coverage');
            $table->dropColumn(['establishment_count', 'unit_amount_minor', 'establishment_public_id', 'establishment_proration']);
        });
    }
};

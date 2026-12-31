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
        Schema::table('payment_events', function (Blueprint $table): void {
            $table->string('ekwanza_order', 20)->nullable()->unique();
            $table->uuid('reconciled_transaction_id')->nullable()->unique();
            $table->index(['event_type', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_events', function (Blueprint $table): void {
            $table->dropUnique(['ekwanza_order']);
            $table->dropUnique(['reconciled_transaction_id']);
            $table->dropIndex(['event_type', 'id']);
            $table->dropColumn(['ekwanza_order', 'reconciled_transaction_id']);
        });
    }
};

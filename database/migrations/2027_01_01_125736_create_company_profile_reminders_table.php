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
        Schema::create('company_profile_reminders', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('email_fingerprint', 64);
            $table->timestamp('requested_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['queued_at', 'cancelled_at', 'due_at'], 'profile_reminders_due');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_profile_reminders');
    }
};

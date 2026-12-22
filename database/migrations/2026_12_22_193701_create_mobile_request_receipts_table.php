<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_request_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('legal_entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('operation', 40);
            $table->uuid('client_key');
            $table->char('input_version', 64);
            $table->ulid('record_public_id')->nullable();
            $table->boolean('successful')->nullable();
            $table->timestamps();

            $table->unique(['legal_entity_id', 'created_by_user_id', 'operation', 'client_key'], 'mobile_receipt_owner_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_request_receipts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_grants', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->unsignedBigInteger('customer_id');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('code_hash');
            $table->char('identity_hash', 64);
            $table->boolean('allow_quotes')->default(false);
            $table->boolean('show_bank')->default(false);
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();

            $table->foreign(['customer_id', 'workspace_id', 'legal_entity_id'], 'portal_grants_client')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('customers')->cascadeOnDelete();
            $table->index(['customer_id', 'revoked_at', 'expires_at']);
            $table->unique(['id', 'customer_id'], 'portal_grant_customer');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_grants');
    }
};

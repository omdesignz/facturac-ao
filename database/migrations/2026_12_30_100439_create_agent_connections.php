<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_clients', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name');
            $table->string('metadata_url')->nullable()->unique();
            $table->json('redirect_uris');
            $table->string('auth_method', 32);
            $table->char('secret_hash', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('agent_connections', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('agent_client_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id');
            $table->foreignId('legal_entity_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_membership_id')->constrained()->cascadeOnDelete();
            $table->char('identity_hash', 64);
            $table->string('resource', 512);
            $table->json('abilities');
            $table->timestamp('expires_at');
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign(['legal_entity_id', 'workspace_id'], 'agent_connection_company')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
            $table->index(['workspace_id', 'legal_entity_id', 'revoked_at']);
        });

        Schema::create('agent_credentials', function (Blueprint $table): void {
            $table->char('digest', 64)->primary();
            $table->foreignId('agent_connection_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->index(['agent_connection_id', 'kind']);
        });

        Schema::create('agent_tasks', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('agent_connection_id')->constrained()->cascadeOnDelete();
            $table->char('request_hash', 64);
            $table->string('ability', 64);
            $table->text('payload')->nullable();
            $table->char('snapshot', 64);
            $table->string('state', 16)->default('pending');
            $table->ulid('result_id')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['agent_connection_id', 'request_hash']);
            $table->index(['agent_connection_id', 'state', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_tasks');
        Schema::dropIfExists('agent_credentials');
        Schema::dropIfExists('agent_connections');
        Schema::dropIfExists('agent_clients');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_submissions', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('portal_grant_id');
            $table->uuid('request_id');
            $table->string('kind', 24);
            $table->ulid('target');
            $table->text('reference');
            $table->text('message')->nullable();
            $table->string('path')->nullable();
            $table->string('extension', 4)->nullable();
            $table->unsignedInteger('bytes')->nullable();
            $table->char('digest', 64)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->foreign(['customer_id', 'workspace_id', 'legal_entity_id'], 'portal_submissions_client')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('customers')->cascadeOnDelete();
            $table->foreign(['portal_grant_id', 'customer_id'], 'portal_submission_grant')
                ->references(['id', 'customer_id'])->on('portal_grants')->cascadeOnDelete();
            $table->unique(['customer_id', 'request_id']);
            $table->unique(['customer_id', 'target', 'digest'], 'portal_submission_file');
            $table->index(['legal_entity_id', 'workspace_id', 'reviewed_at', 'id'], 'portal_feedback');
            $table->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_submissions');
    }
};

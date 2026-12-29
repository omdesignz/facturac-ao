<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agt_inbox_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 10);
            $table->string('issuer', 15);
            $table->string('document_key', 64);
            $table->date('document_date');
            $table->unsignedInteger('revision');
            $table->text('snapshot');
            $table->timestamp('checked_at');
            $table->timestamp('created_at');

            $table->foreign(['legal_entity_id', 'workspace_id'], 'inbox_company_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
            $table->unique(['legal_entity_id', 'direction', 'issuer', 'document_key', 'revision'], 'inbox_revision');
            $table->index(['workspace_id', 'legal_entity_id', 'document_date', 'id'], 'inbox_company_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agt_inbox_records');
    }
};

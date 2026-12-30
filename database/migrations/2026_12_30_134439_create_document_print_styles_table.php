<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_print_styles', function (Blueprint $table): void {
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->string('kind', 16);
            $table->unsignedBigInteger('document_id');
            $table->string('layout_version', 20);
            $table->string('logo_path')->nullable();
            $table->timestamp('created_at');

            $table->primary(['legal_entity_id', 'kind', 'document_id']);
            $table->index(['legal_entity_id', 'logo_path']);
            $table->foreign(['legal_entity_id', 'workspace_id'], 'document_print_styles_tenant_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_print_styles');
    }
};

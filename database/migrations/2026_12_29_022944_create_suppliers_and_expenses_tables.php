<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->string('tax_identification_number', 15);
            $table->string('name')->nullable();
            $table->timestamps();

            $table->foreign(['legal_entity_id', 'workspace_id'], 'suppliers_company_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
            $table->unique(['legal_entity_id', 'tax_identification_number'], 'supplier_company_nif');
            $table->unique(['id', 'workspace_id', 'legal_entity_id'], 'supplier_scope');
            $table->index(['workspace_id', 'legal_entity_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->unsignedBigInteger('supplier_id');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('document_no', 64);
            $table->string('document_key', 128);
            $table->char('document_type', 2);
            $table->date('document_date');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('net_total_minor');
            $table->unsignedBigInteger('tax_payable_minor');
            $table->unsignedBigInteger('gross_total_minor');
            $table->string('category', 30);
            $table->text('note')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->foreign(['supplier_id', 'workspace_id', 'legal_entity_id'], 'expenses_supplier_scope_fk')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('suppliers')->cascadeOnDelete();
            $table->unique(['supplier_id', 'document_key']);
            $table->index(['workspace_id', 'legal_entity_id', 'document_date', 'id'], 'expenses_company_date');
            $table->index(['supplier_id', 'document_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('suppliers');
    }
};

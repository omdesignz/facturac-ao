<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->unsignedInteger('items_revision')->default(1);
            $table->text('item_suggestions')->nullable();
            $table->unique(['id', 'workspace_id', 'legal_entity_id'], 'expense_item_scope');
        });

        Schema::create('supply_items', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->foreignId('catalogue_item_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('name', 255);
            $table->string('unit', 20);
            $table->string('type', 12);
            $table->char('identity', 64);
            $table->timestamps();
            $table->foreign(['legal_entity_id', 'workspace_id'], 'supply_company_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
            $table->unique(['id', 'workspace_id', 'legal_entity_id'], 'supply_item_scope');
            $table->unique(['legal_entity_id', 'identity']);
            $table->index(['legal_entity_id', 'name']);
        });

        Schema::create('expense_items', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->unsignedBigInteger('expense_id');
            $table->unsignedBigInteger('supply_item_id');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('position');
            $table->char('suggestion_key', 64)->nullable();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('pack_milli');
            $table->unsignedBigInteger('base_milli');
            $table->unsignedBigInteger('net_minor');
            $table->foreignId('stock_movement_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->foreign(['expense_id', 'workspace_id', 'legal_entity_id'], 'item_expense_fk')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('expenses')->cascadeOnDelete();
            $table->foreign(['supply_item_id', 'workspace_id', 'legal_entity_id'], 'item_supply_fk')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('supply_items')->cascadeOnDelete();
            $table->unique(['expense_id', 'position']);
            $table->index(['supply_item_id', 'expense_id']);
            $table->index(['legal_entity_id', 'suggestion_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_items');
        Schema::dropIfExists('supply_items');
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropUnique('expense_item_scope');
            $table->dropColumn(['items_revision', 'item_suggestions']);
        });
    }
};

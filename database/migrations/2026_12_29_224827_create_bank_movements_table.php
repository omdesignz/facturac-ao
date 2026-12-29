<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_movements', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->ulid('batch_id');
            $table->char('account_key', 64);
            $table->text('account');
            $table->char('currency_code', 3);
            $table->date('booked_on');
            $table->bigInteger('amount_minor');
            $table->text('description');
            $table->text('reference')->nullable();
            $table->char('fingerprint', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->string('classification', 24)->nullable();
            $table->ulid('target')->nullable();
            $table->text('label')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->foreign(['legal_entity_id', 'workspace_id'], 'bank_entity_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
            $table->unique(['legal_entity_id', 'fingerprint']);
            $table->unique(['legal_entity_id', 'classification', 'target'], 'bank_single_match');
            $table->index(['workspace_id', 'legal_entity_id', 'booked_on', 'id'], 'bank_period');
            $table->index(['legal_entity_id', 'account_key', 'booked_on'], 'bank_account_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_movements');
    }
};

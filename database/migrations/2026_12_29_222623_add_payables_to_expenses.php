<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->date('due_on')->nullable();
            $table->unsignedSmallInteger('reminder_days')->nullable();
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->unsignedInteger('payable_revision')->default(1);
            $table->index(['workspace_id', 'legal_entity_id', 'due_on'], 'expenses_due');
        });

        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('expense_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_id');
            $table->date('paid_on');
            $table->unsignedBigInteger('amount_minor');
            $table->text('reference')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['expense_id', 'request_id']);
            $table->unique(['id', 'expense_id']);
            $table->index(['expense_id', 'paid_on']);
        });

        Schema::create('expense_attachments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('expense_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('expense_payment_id')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('path');
            $table->string('extension', 4);
            $table->unsignedInteger('bytes');
            $table->char('digest', 64);
            $table->timestamps();
            $table->foreign(['expense_payment_id', 'expense_id'], 'attachment_payment_scope_fk')
                ->references(['id', 'expense_id'])->on('expense_payments')->cascadeOnDelete();
            $table->unique(['expense_id', 'digest']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_attachments');
        Schema::dropIfExists('expense_payments');
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropIndex('expenses_due');
            $table->dropColumn(['due_on', 'reminder_days', 'paid_minor', 'payable_revision']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('legal_entity_id');
            $table->char('month', 7);
            $table->char('fingerprint', 64);
            $table->json('checks');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['legal_entity_id', 'month']);
            $table->foreign(['legal_entity_id', 'workspace_id'], 'review_entity_fk')
                ->references(['id', 'workspace_id'])->on('legal_entities')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_reviews');
    }
};

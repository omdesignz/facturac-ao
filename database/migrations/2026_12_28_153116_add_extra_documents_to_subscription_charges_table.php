<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->unsignedInteger('extra_documents')->nullable();
            $table->unsignedInteger('documents_already_issued')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->dropColumn(['extra_documents', 'documents_already_issued']);
        });
    }
};

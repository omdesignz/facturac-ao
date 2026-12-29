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
        Schema::table('subscription_charges', function (Blueprint $table) {
            $table->unsignedInteger('monthly_document_limit')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table) {
            $table->dropColumn('monthly_document_limit');
        });
    }
};

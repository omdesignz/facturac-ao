<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('is_test_account')->nullable();
        });
        Schema::table('legal_entities', function (Blueprint $table): void {
            $table->string('contact_phone', 16)->nullable();
            $table->string('nif_lookup_status', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('legal_entities', function (Blueprint $table): void {
            $table->dropColumn(['contact_phone', 'nif_lookup_status']);
        });
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('is_test_account');
        });
    }
};

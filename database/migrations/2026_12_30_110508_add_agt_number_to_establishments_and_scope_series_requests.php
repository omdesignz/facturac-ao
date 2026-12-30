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
        Schema::table('establishments', function (Blueprint $table) {
            $table->string('agt_number', 200)->nullable();
            $table->unique(['legal_entity_id', 'agt_number'], 'establishments_agt_number_unique');
        });
        Schema::table('agt_device_series_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('establishment_id')->nullable();
            $table->foreign(['establishment_id', 'workspace_id', 'legal_entity_id'], 'device_request_office_fk')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('establishments')->restrictOnDelete();
            $table->index(['establishment_id', 'activated_at'], 'device_request_office_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agt_device_series_requests', function (Blueprint $table) {
            $table->dropForeign('device_request_office_fk')->columns(['establishment_id', 'workspace_id', 'legal_entity_id']);
            $table->dropIndex('device_request_office_idx');
            $table->dropColumn('establishment_id');
        });
        Schema::table('establishments', function (Blueprint $table) {
            $table->dropUnique('establishments_agt_number_unique');
            $table->dropColumn('agt_number');
        });
    }
};

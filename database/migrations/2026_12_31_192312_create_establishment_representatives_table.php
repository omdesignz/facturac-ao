<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('establishments', function (Blueprint $table): void {
            // Keep the restriction even if every selected member leaves.
            $table->boolean('representatives_restricted')->default(false);
            $table->unsignedInteger('representatives_version')->default(0);
        });

        Schema::table('workspace_memberships', function (Blueprint $table): void {
            $table->unsignedInteger('access_version')->default(0);
            $table->unique(['id', 'workspace_id'], 'memberships_tenant_unique');
        });

        Schema::create('establishment_representatives', function (Blueprint $table): void {
            $table->foreignId('establishment_id');
            $table->foreignId('workspace_membership_id');
            $table->foreignId('workspace_id');
            $table->foreignId('legal_entity_id');
            $table->primary(['establishment_id', 'workspace_membership_id'], 'office_representatives_primary');
            $table->index(['workspace_membership_id', 'workspace_id'], 'office_representatives_member');
            $table->foreign(['establishment_id', 'workspace_id', 'legal_entity_id'], 'office_representatives_site_fk')
                ->references(['id', 'workspace_id', 'legal_entity_id'])->on('establishments')->cascadeOnDelete();
            $table->foreign(['workspace_membership_id', 'workspace_id'], 'office_representatives_member_fk')
                ->references(['id', 'workspace_id'])->on('workspace_memberships')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishment_representatives');
        Schema::table('workspace_memberships', function (Blueprint $table): void {
            $table->dropUnique('memberships_tenant_unique');
            $table->dropColumn('access_version');
        });
        Schema::table('establishments', function (Blueprint $table): void {
            $table->dropColumn(['representatives_restricted', 'representatives_version']);
        });
    }
};

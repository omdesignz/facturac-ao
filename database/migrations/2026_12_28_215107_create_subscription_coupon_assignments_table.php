<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('subscription_coupons')->where('code', 'FREE-PASS')->exists()) {
            throw new RuntimeException('FREE-PASS already exists. Review its terms before proceeding.');
        }
        Schema::create('subscription_coupon_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('legal_entity_id')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('identity_hash', 64);
            $table->timestamps();
            $table->unique(['subscription_coupon_id', 'workspace_id'], 'assigned_coupon_workspace');
            $table->unique(['subscription_coupon_id', 'identity_hash'], 'assigned_coupon_identity');
        });
        DB::table('subscription_coupons')->insert([
            'public_id' => (string) Str::ulid(), 'code' => 'FREE-PASS', 'discount_type' => 'assigned_days',
            'free_days' => 90, 'currency_code' => 'AOA', 'is_active' => true,
            'description' => 'Lançamento · 90 dias grátis para empresas seleccionadas',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $passes = DB::table('subscription_coupons')->where('discount_type', 'assigned_days');
        if (DB::table('subscription_coupon_assignments')->exists() || (clone $passes)->where('code', '<>', 'FREE-PASS')->exists()) {
            throw new RuntimeException('Preserve assigned coupons and redemption history.');
        }
        $passes->where('code', 'FREE-PASS')->delete();
        Schema::dropIfExists('subscription_coupon_assignments');
    }
};

<?php

use Database\Seeders\DocumentPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_packs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('amount_minor');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->foreignId('document_pack_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('document_pack_id');
        });

        (new DocumentPackSeeder)->run();
        $original = DB::table('document_packs')->sole();
        DB::table('subscription_charges')->where('extra_documents', $original->quantity)
            ->where('amount_minor', $original->amount_minor)->where('currency_code', 'AOA')
            ->update(['document_pack_id' => $original->id]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_charges', function (Blueprint $table): void {
            $table->dropIndex(['document_pack_id']);
            $table->dropConstrainedForeignId('document_pack_id');
        });
        Schema::dropIfExists('document_packs');
    }
};

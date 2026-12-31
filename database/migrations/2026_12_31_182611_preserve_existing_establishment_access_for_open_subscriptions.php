<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Only record the capacity already in use. A null unit price keeps the original company's allowance intact.
        $now = now('Africa/Luanda');
        DB::table('establishments')->where('is_active', true)
            ->selectRaw('workspace_id, COUNT(*) AS places')->groupBy('workspace_id')->havingRaw('COUNT(*) > 1')
            ->chunkById(250, function (Collection $workspaces) use ($now): void {
                foreach ($workspaces as $workspace) {
                    DB::table('subscription_charges')->where('workspace_id', $workspace->workspace_id)
                        ->whereNull('extra_documents')->whereNull('establishment_count')->whereNull('unit_amount_minor')
                        ->where(function (Builder $terms) use ($now): void {
                            $terms->whereNotNull('active_checkout_key')
                                ->orWhere(fn (Builder $paid): Builder => $paid->where('status', 'paid')->where('period_ends_at', '>', $now));
                        })->update(['establishment_count' => $workspace->places]);
                }
            }, 'workspace_id');
    }

    public function down(): void
    {
        DB::table('subscription_charges')->whereNull('unit_amount_minor')
            ->whereNotNull('establishment_count')->update(['establishment_count' => null]);
    }
};

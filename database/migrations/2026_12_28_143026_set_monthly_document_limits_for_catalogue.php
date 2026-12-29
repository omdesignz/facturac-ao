<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Existing charges retain their unlimited allowance, including advance renewals. */
    public function up(): void
    {
        foreach (['essencial' => 100, 'negocio' => 500, 'avancado' => null] as $code => $limit) {
            $package = DB::table('subscription_packages')->where('code', $code)->first();
            if ($package === null || ! $this->applyLimit('subscription_packages', $package, $limit)) {
                continue;
            }

            foreach (DB::table('subscription_plans')->where('subscription_package_id', $package->id)->get() as $plan) {
                $this->applyLimit('subscription_plans', $plan, $limit);
            }
        }
    }

    private function applyLimit(string $table, stdClass $offer, ?int $limit): bool
    {
        $limits = json_decode((string) $offer->limits, true);
        if (($limits['entitlement_version'] ?? null) !== 1 || array_key_exists('monthly_document_limit', $limits)) {
            return false;
        }

        $limits['monthly_document_limit'] = $limit;
        $changes = ['limits' => json_encode($limits, JSON_THROW_ON_ERROR)];
        $features = json_decode((string) $offer->features, true);
        if (is_array($features) && in_array('Documentos sem limite de quantidade', $features, true)) {
            $changes['features'] = json_encode(array_values(array_diff($features, ['Documentos sem limite de quantidade'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        DB::table($table)->where('id', $offer->id)->update($changes);

        return true;
    }

    public function down(): void
    {
        // Published terms may already have been edited or sold. Revisions go through the package editor.
    }
};

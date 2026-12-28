<?php

namespace App\Console\Commands;

use App\Jobs\CheckCompanyVatRegime;
use Illuminate\Console\Command;

final class MonitorVatRegimes extends Command
{
    protected $signature = 'agt:monitor-vat';

    protected $description = 'Consultar na AGT os regimes de IVA das empresas configuradas';

    public function handle(): void
    {
        if (! config('agt.nif_lookup_enabled')) {
            return;
        }

        foreach (CheckCompanyVatRegime::eligible()->select('id')->lazyById(200) as $company) {
            CheckCompanyVatRegime::dispatch($company->id);
        }
    }
}

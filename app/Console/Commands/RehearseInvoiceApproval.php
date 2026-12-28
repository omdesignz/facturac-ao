<?php

namespace App\Console\Commands;

use App\AgtEnvironment;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\InvoiceRehearsal;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Models\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('agt:rehearse-ft {workspace} {series} {--nonce=} {--proof=}')]
#[Description('Verify an inert, time-limited simulation proof without creating a draft, queue entry or invoice signature')]
class RehearseInvoiceApproval extends Command
{
    public function handle(InvoiceRehearsal $simulation, CanonicalJson $json, DeviceSignature $device): int
    {
        try {
            if (! app()->environment(['production', 'testing']) || config('app.debug')) {
                return self::FAILURE;
            }
            $company = Workspace::where('public_id', $this->argument('workspace'))->sole()->legalEntities()->sole();
            $series = $company->fiscalSeries()->where('series_code', $this->argument('series'))->where('environment', AgtEnvironment::Production)->sole();
            $connection = $series->agtConnection;
            $review = $simulation->review($series);
            $nonce = $this->option('nonce') ?? (time().bin2hex(random_bytes(27)));
            if (! preg_match('/\A[0-9]{10}[a-f0-9]{54}\z/', $nonce) || time() < (int) substr($nonce, 0, 10) || time() - (int) substr($nonce, 0, 10) > 900
                || $review['purpose'] !== 'simulation' || $review['signing_input'] !== null) {
                return self::FAILURE;
            }
            $input = 'facturac.ao/agt/simulation/v1:'.$nonce.':'.hash('sha256', $json->encode($review));
            $proof = $this->option('proof');
            if ($proof !== null) {
                $device->verify($input, base64_decode($proof, true) ?: '', $connection->device_signing['taxpayer_public']);
            } else {
                $this->line('input='.$input);
            }
            $this->line(json_encode(['simulation' => $proof !== null ? 'verified' : 'prepared', 'nif' => $review['nif'], 'number' => $review['number'],
                'date' => $review['date'], 'gross_minor' => $review['gross'], 'next' => $series->fresh()->next_number, 'issued' => $series->fresh()->last_issued_number,
                'documents' => $company->fiscalDocuments()->where('environment', 'production')->count(), 'submissions' => $connection->submissions()->count(),
                'invoice_signed' => false], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            if (app()->environment('testing')) {
                throw $e;
            }
            $this->error('Simulação recusada. Confirme a empresa, a série e a assinatura.');

            return self::FAILURE;
        }
    }
}

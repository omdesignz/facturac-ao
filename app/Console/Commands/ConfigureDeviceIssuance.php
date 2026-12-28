<?php

namespace App\Console\Commands;

use App\AgtEnvironment;
use App\Fiscal\Agt\DeviceProducer;
use App\Models\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('agt:device-rollout {workspace} {binding} {--enable} {--pause}')]
#[Description('Enable or pause representative-approved FT issuance with a verified software producer')]
class ConfigureDeviceIssuance extends Command
{
    public function handle(DeviceProducer $producer): int
    {
        try {
            if (! app()->environment(['production', 'testing']) || config('app.debug') || ($this->option('enable') && $this->option('pause'))) {
                return self::FAILURE;
            }
            $company = Workspace::where('public_id', $this->argument('workspace'))->sole()->legalEntities()->sole();
            $connection = $company->agtConnections()->where('environment', AgtEnvironment::Production)->sole();
            $signed = $connection->device_signing;
            if (! $signed || ! hash_equals($signed['binding'], (string) $this->argument('binding'))) {
                return self::FAILURE;
            }
            if ($this->option('pause')) {
                DB::table('agt_device_producers')->where('id', 1)->update(['enabled_at' => null, 'updated_at' => now()]);
            } elseif ($this->option('enable')) {
                if (! DeviceProducer::permitted() || AgtEnvironment::Production->isEnabled()
                    || config('agt.default_environment') !== 'homologation' || ! $connection->checks()->where('http_status', 200)->where('endpoint_path', '/listarSeries')->exists()) {
                    return self::FAILURE;
                }
                $producer->assertBound($connection, $company);
                $profile = ['username' => $connection->basic_auth_username, 'password' => $connection->basic_auth_password,
                    'software_public' => $signed['software_public'], 'software' => $producer->software($connection)];
                DB::transaction(function () use ($profile, $producer): void {
                    $rows = DB::table('agt_device_producers')->where('id', 1);
                    $current = $rows->lockForUpdate()->first();
                    if ($current && json_decode(Crypt::decryptString($current->profile), true, 8, JSON_THROW_ON_ERROR) !== $profile) {
                        throw new \DomainException;
                    }
                    if (! $current) {
                        DB::table('agt_device_producers')->insert(['id' => 1, 'profile' => Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $rows->update(['enabled_at' => now(), 'updated_at' => now()]);
                    if ($producer->profile() !== $profile || ! activity('agt-connection')->event('device-ft-enabled')->log('Produção FT com aprovação individual activada.')) {
                        throw new \DomainException;
                    }
                });
            }
            $this->line(json_encode(['device_ft' => DeviceProducer::enabled(), 'producer_ready' => $producer->profile() !== null, 'general_issuance' => AgtEnvironment::Production->isEnabled(),
                'next' => $connection->fiscalSeries()->where('series_code', $signed['series'])->sole()->next_number, 'documents' => $company->fiscalDocuments()->where('environment', 'production')->count(), 'submissions' => $connection->submissions()->count()], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Configuração indisponível. Confirme o estado antes de continuar.');

            return self::FAILURE;
        }
    }
}

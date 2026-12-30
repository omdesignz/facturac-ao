<?php

use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function enableTestTaxpayerDirectory(): void
{
    config(['app.debug' => false, 'agt.nif_lookup_enabled' => true, 'agt.pause_device_issuance' => false, 'agt.environments.production.enabled' => false]);
    Http::preventStrayRequests();
    static $key;
    $key ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $detail = ['productId' => 'facturac.ao', 'productVersion' => '1.1.0', 'softwareValidationNumber' => 'FE/TEST', 'signatureVersion' => 1];
    $signer = app(OpenSslJwsSigner::class);
    $input = $signer->signingInput($detail);
    openssl_sign($input, $bytes, $key, OPENSSL_ALGO_SHA256);
    $profile = ['username' => 'example-producer', 'password' => 'example-password',
        'software_public' => openssl_pkey_get_details($key)['key'],
        'software' => ['softwareInfoDetail' => $detail, 'jwsSoftwareSignature' => $input.'.'.$signer->base64Url($bytes)]];
    DB::table('agt_device_producers')->insert(['id' => 1, 'enabled_at' => now(), 'profile' => Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR))]);
}

function fakeActiveTaxpayer(string $regime = 'general'): void
{
    enableTestTaxpayerDirectory();
    $code = match ($regime) {
        'general' => 'GNAD',
        'simplified' => 'SIMP',
        'exclusion' => 'EXCL',
    };
    Http::fake([
        'https://sifp.minfin.gov.ao/sigt/contribuinte/consultarNIF/v5/obter?*' => static fn (Request $request) => Http::response([
            'ObterContribuinte' => [
                'mensagem' => 'Consulta realizada com sucesso.',
                'contribuinte' => [
                    'nome' => 'Oficina de teste',
                    'numeroNIF' => $request->uri()->query()->get('numeroDocumento'),
                    'estadoContribuinte' => 'A',
                    'regimeIva' => $code,
                ],
            ],
        ]),
    ]);
}

function directoryProfile(string $nif): array
{
    return [
        'legal_name' => 'Oficina de teste', 'tax_identification_number' => $nif,
        'tax_regime' => 'simplified', 'tax_regime_confirmed' => true,
        'establishment_code' => 'SEDE', 'establishment_name' => 'Sede', 'address_line' => 'Rua de teste',
        'municipality' => 'Luanda', 'province_code' => 'LUA',
    ];
}

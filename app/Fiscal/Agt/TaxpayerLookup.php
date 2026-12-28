<?php

namespace App\Fiscal\Agt;

use App\TaxRegime;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final readonly class TaxpayerLookup
{
    public const string FORMAT = '/\A(?:[0-9]{10}|[0-9]{9}[A-Z]{2}[0-9]{3})\z/';

    private const string ENDPOINT = 'https://sifp.minfin.gov.ao/sigt/contribuinte/consultarNIF/v5/obter';

    public function __construct(private DeviceProducer $producer) {}

    /**
     * Cache only the issuer's result, encrypted and scoped to the current workspace.
     * An unavailable directory is never proof of a VAT regime or of signing authority.
     *
     * @return array{name: string, status: string, regime: ?string}|null
     */
    public function find(string $nif, ?int $issuerWorkspace = null): ?array
    {
        if (! config('agt.nif_lookup_enabled') || ! preg_match(self::FORMAT, $nif) || $nif === '9999999999') {
            return null;
        }

        try {
            $profile = $this->producer->profile();
            if (blank($profile['username'] ?? null) || blank($profile['password'] ?? null)) {
                return null;
            }

            if ($issuerWorkspace !== null) {
                $key = 'agt:nif:v5:'.$issuerWorkspace.':'.hash_hmac('sha256', $nif, config('app.key'));
                $cached = Cache::get($key);
                if (is_string($cached)) {
                    $record = json_decode(Crypt::decryptString($cached), true, 6, JSON_THROW_ON_ERROR);
                    if ($record['binding'] === $key) {
                        return $record['result'];
                    }
                }
            }

            $response = Http::acceptJson()->withBasicAuth($profile['username'], $profile['password'])
                ->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->get(self::ENDPOINT, ['tipoDocumento' => 'NIF', 'numeroDocumento' => $nif]);

            if (! $response->ok()) {
                return null;
            }

            $root = $response->json('ObterContribuinte');
            $row = $root['contribuinte'] ?? null;
            if (($root['mensagem'] ?? null) !== 'Consulta realizada com sucesso.'
                || ! is_array($row) || ($row['numeroNIF'] ?? null) !== $nif
                || ! is_string($row['nome'] ?? null) || blank($row['nome']) || mb_strlen($row['nome']) > 255
                || ! in_array($row['estadoContribuinte'] ?? null, ['A', 'C', 'D', 'E', 'F', 'G'], true)) {
                return null;
            }

            $result = [
                'name' => trim($row['nome']),
                'status' => $row['estadoContribuinte'],
                'regime' => match ($row['regimeIva'] ?? null) {
                    'GNAD' => TaxRegime::General->value,
                    'SIMP' => TaxRegime::Simplified->value,
                    'EXCL' => TaxRegime::Exclusion->value,
                    default => null,
                },
            ];

            if (isset($key)) {
                Cache::put($key, Crypt::encryptString(json_encode(['binding' => $key, 'result' => $result], JSON_THROW_ON_ERROR)), now()->addMinutes(5));
            }

            return $result;
        } catch (ConnectionException|DecryptException|Exceptions\SigningKeyUnavailable|\JsonException|\DomainException) {
            return null;
        }
    }

    public function checkIssuer(int $workspace, string $nif, ?string $regime, bool $issuing = false): void
    {
        $result = $this->find($nif, $workspace);
        if ($result === null) {
            return;
        }

        if ($result['status'] !== 'A') {
            throw ValidationException::withMessages([$issuing ? 'approval' : 'tax_identification_number' => 'A AGT não indica um NIF activo. Confira o cadastro no Portal do Contribuinte antes de continuar.']);
        }

        if ($result['regime'] !== null && $regime !== $result['regime']) {
            throw ValidationException::withMessages([$issuing ? 'approval' : 'tax_regime' => 'O regime de IVA difere do cadastro da AGT. Confira o regime da empresa antes de continuar.']);
        }
    }
}

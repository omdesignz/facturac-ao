<?php

namespace App\Fiscal\Agt;

use App\CompanyNifStatus;
use App\Fiscal\Pos\FinalConsumer;
use App\TaxRegime;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final readonly class TaxpayerLookup
{
    public const string PATTERN = '[0-9]{10}|[0-9]{9}[A-Z]{2}[0-9]{3}';

    public const string FORMAT = '/\A(?:'.self::PATTERN.')\z/';

    public const array PLACEHOLDERS = [FinalConsumer::TAX_IDENTIFICATION_NUMBER, '0000000000', '9999999999'];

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
        if (! config('agt.nif_lookup_enabled') || ! self::eligible($nif)) {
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

            $response = $this->directory(Http::acceptJson(), $profile)->get(self::ENDPOINT, $this->query($nif));
            $result = $this->record($response, $nif);
            if ($result === null) {
                return null;
            }

            if (isset($key)) {
                Cache::put($key, Crypt::encryptString(json_encode(['binding' => $key, 'result' => $result], JSON_THROW_ON_ERROR)), now()->addMinutes(5));
            }

            return $result;
        } catch (ConnectionException|DecryptException|Exceptions\SigningKeyUnavailable|\JsonException|\DomainException) {
            return null;
        }
    }

    /**
     * Resolve only the suppliers on an approved inbox page. No supplier profiles
     * are cached or stored, and a failed lookup must not hide an invoice.
     *
     * @param  list<string>  $nifs
     * @return array<array-key,string>
     */
    public function supplierNames(array $nifs): array
    {
        if (! config('agt.nif_lookup_enabled')) {
            return [];
        }
        $suppliers = array_values(array_unique(array_filter($nifs, self::eligible(...))));
        if ($suppliers === []) {
            return [];
        }

        try {
            $profile = $this->producer->profile();
            if (blank($profile['username'] ?? null) || blank($profile['password'] ?? null)) {
                return [];
            }

            $responses = Http::pool(function (Pool $pool) use ($profile, $suppliers): void {
                foreach ($suppliers as $nif) {
                    /** @var PendingRequest $request */
                    $request = $pool->newRequest();
                    $this->directory($request->acceptJson(), $profile)->timeout(3)
                        ->get(self::ENDPOINT, $this->query($nif));
                }
            }, concurrency: 5);
        } catch (ConnectionException|DecryptException|Exceptions\SigningKeyUnavailable|\JsonException|\DomainException) {
            return [];
        }

        $names = [];
        foreach ($suppliers as $index => $nif) {
            $response = $responses[$index] ?? null;
            if ($response instanceof Response && ($record = $this->record($response, $nif)) !== null) {
                $names[$nif] = $record['name'];
            }
        }

        return $names;
    }

    public static function eligible(?string $nif): bool
    {
        return $nif !== null && ! in_array($nif, self::PLACEHOLDERS, true) && preg_match(self::FORMAT, $nif) === 1;
    }

    /** @param  array<string,mixed>  $profile */
    private function directory(PendingRequest $request, #[\SensitiveParameter] array $profile): PendingRequest
    {
        return $request->withBasicAuth($profile['username'], $profile['password'])
            ->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    /** @return array{tipoDocumento:string,numeroDocumento:string} */
    private function query(string $nif): array
    {
        return ['tipoDocumento' => 'NIF', 'numeroDocumento' => $nif];
    }

    /** @return array{name: string, status: string, regime: ?string}|null */
    private function record(Response $response, string $nif): ?array
    {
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

        return [
            'name' => trim($row['nome']),
            'status' => $row['estadoContribuinte'],
            'regime' => match ($row['regimeIva'] ?? null) {
                'GNAD' => TaxRegime::General->value,
                'SIMP' => TaxRegime::Simplified->value,
                'EXCL' => TaxRegime::Exclusion->value,
                default => null,
            },
        ];
    }

    public function checkIssuer(int $workspace, string $nif, ?string $regime, bool $issuing = false): CompanyNifStatus
    {
        if (! self::eligible($nif)) {
            throw ValidationException::withMessages([$issuing ? 'approval' : 'tax_identification_number' => 'Use o NIF próprio da empresa ou o número do BI do titular. O NIF de consumidor final não é válido para o emitente.']);
        }

        $status = CompanyNifStatus::fromLookup($this->find($nif, $workspace), $regime);
        if ($status === CompanyNifStatus::Inactive) {
            throw ValidationException::withMessages([$issuing ? 'approval' : 'tax_identification_number' => 'A AGT não indica um NIF activo. Confira o cadastro no Portal do Contribuinte antes de continuar.']);
        }

        if ($status === CompanyNifStatus::RegimeMismatch) {
            throw ValidationException::withMessages([$issuing ? 'approval' : 'tax_regime' => 'O regime de IVA difere do cadastro da AGT. Confira o regime da empresa antes de continuar.']);
        }

        return $status;
    }
}

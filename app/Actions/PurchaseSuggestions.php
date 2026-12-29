<?php

namespace App\Actions;

use App\Fiscal\Agt\InboxDocument;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Calculation\FiscalCalculator;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final readonly class PurchaseSuggestions
{
    public function __construct(private FiscalCalculator $numbers) {}

    /** Only eligible received rows from the approved result. No storage on consultation.
     * @param  array<string,mixed>  $row
     * @return array{token:string,count:int}|null
     */
    public function issue(LegalEntity $company, User $actor, array $row): ?array
    {
        $lines = $row['lines'] ?? [];
        if ($lines === [] || count($lines) > 250 || ! array_is_list($lines)) {
            return null;
        }
        $total = 0;
        $hints = [];
        foreach ($lines as $index => $line) {
            $amount = $line['net'] ?? null;
            if (! is_int($amount) || $amount < 0 || $amount > $row['net'] - $total) {
                return null;
            }
            $total += $amount;
            $description = trim((string) ($line['description'] ?? ''));
            $code = trim((string) ($line['code'] ?? ''));
            if ($amount === 0 || ($description === '' && $code === '')) {
                continue;
            }

            $quantity = (string) ($line['quantity'] ?? '');
            if (str_contains($quantity, '.')) {
                $quantity = rtrim(rtrim($quantity, '0'), '.');
            }
            try {
                $milli = $this->numbers->parseDecimal($quantity, 3);
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($milli < 1 || $milli > 100_000_000_000) {
                continue;
            }
            $hints[] = [
                'position' => $index + 1, 'description' => $description, 'code' => $code, 'unit' => trim((string) ($line['unit'] ?? '')),
                'quantity' => $milli, 'net' => $amount,
            ];
        }
        if ($total !== $row['net'] || $hints === []) {
            return null;
        }

        $data = [
            'scope' => $this->scope($company, $actor), 'expires' => now()->addMinutes(20)->timestamp,
            'issuer' => $row['supplier'], 'key' => InboxDocument::key($row['number'], $row['type']),
            'date' => $row['date'], 'currency' => $row['currency'], 'amounts' => [$row['net'], $row['tax'], $row['gross']], 'items' => $hints,
        ];
        $token = Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return strlen($token) > 48000 ? null : ['token' => $token, 'count' => count($hints)];
    }

    /** @param array<string,mixed> $line */
    public static function key(array $line): string
    {
        return hash('sha256', json_encode([$line['code'], $line['description'], $line['unit']], JSON_THROW_ON_ERROR));
    }

    public function attach(LegalEntity $company, User $actor, string $expense, #[\SensitiveParameter] string $token): void
    {
        DeviceChallenge::authorizeAccount($actor, $company);
        try {
            $data = json_decode(Crypt::decryptString($token), true, 6, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        if (($data['scope'] ?? null) !== $this->scope($company, $actor) || $data['expires'] <= now()->timestamp) {
            throw ValidationException::withMessages(['items' => 'A consulta das linhas expirou. Consulte novamente a Caixa AGT.']);
        }

        DB::transaction(function () use ($company, $actor, $expense, $data): void {
            $record = $company->expenses()->where('workspace_id', $company->workspace_id)
                ->where('public_id', $expense)->lockForUpdate()->firstOrFail();
            if ($record->supplier->tax_identification_number !== $data['issuer'] || $record->document_key !== $data['key']
                || $record->document_date->toDateString() !== $data['date'] || $record->currency_code !== $data['currency']
                || [$record->net_total_minor, $record->tax_payable_minor, $record->gross_total_minor] !== $data['amounts']
                || ($record->item_suggestions !== null && $record->item_suggestions !== $data['items'])) {
                throw ValidationException::withMessages(['items' => 'Os dados recebidos não coincidem com a despesa. Não foi feita nenhuma alteração.']);
            }
            if ($record->item_suggestions === null) {
                $record->item_suggestions = $data['items'];
                $record->items_revision++;
                $record->save();
                activity()->performedOn($record)->causedBy($actor)->event('expense.suggestions')
                    ->withProperties(['workspace_id' => $company->workspace_id, 'count' => count($data['items'])])->log('Linhas guardadas para revisão');
            }
        });
    }

    /** @return array<string,mixed> */
    private function scope(LegalEntity $company, User $actor): array
    {
        return ['purpose' => 'expense-items-v1', 'workspace' => $company->workspace_id, 'company' => $company->public_id,
            'nif' => $company->tax_identification_number, 'actor' => $actor->id, 'session' => hash('sha256', session()->getId())];
    }
}

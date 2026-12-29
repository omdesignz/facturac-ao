<?php

namespace App\Fiscal\Agt;

use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Models\LegalEntity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

final class InboxHistory
{
    public function __construct(private readonly InvoiceListingProof $listingProof) {}

    private const FIELDS = [
        'supplier', 'supplierName', 'number', 'type', 'date', 'currency', 'net', 'tax', 'gross',
        'status', 'acceptance', 'validation', 'corrects', 'references', 'payments', 'summary',
    ];

    /** Only an explicit save persists a summary. No raw AGT response, customer details, lines or signing data.
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    public function prepare(LegalEntity $company, User $actor, array $result): array
    {
        foreach ($result['lists'] as $direction => $list) {
            $rows = $list['rows'] ?? [];
            if ($rows === []) {
                continue;
            }
            $keys = array_map(fn (array $row): string => InboxDocument::key($row['number'], $row['type']), $rows);
            $occurrences = array_count_values($keys);
            $counts = array_count_values(array_map(fn (array $row, string $key): string => $row['supplier'].'|'.$key, $rows, $keys));
            $saved = $this->latest($company)->where('direction', $direction)->whereIn('document_key', $keys)
                ->whereIn('issuer', array_column($rows, 'supplier'))->get()->keyBy(fn (stdClass $record): string => $record->issuer.'|'.$record->document_key);
            foreach ($rows as $index => $row) {
                $issuer = $row['supplier'];
                $key = $keys[$index];
                $identity = $issuer.'|'.$key;
                if (strlen($key) > 64 || $key === '' || ! preg_match(TaxpayerLookup::FORMAT, $issuer) || in_array($issuer, ['9999999999', '0000000000'], true)
                    || ($direction === 'EMITIDAS') !== ($issuer === $company->tax_identification_number) || $counts[$identity] !== 1) {
                    continue;
                }
                if (isset($result['page']) && $direction === 'RECEBIDAS' && ! $row['summary'] && $occurrences[$key] === 1) {
                    $result['lists'][$direction]['rows'][$index]['listingToken'] = $this->listingProof->issue($company, $actor, $row);
                }
                $stored = $saved->get($identity);
                $previous = $stored ? $this->read($stored) : null;
                $snapshot = Arr::only($row, self::FIELDS);
                $changes = $previous ? $this->changes($previous, $snapshot) : [];
                $history = ['revision' => (int) ($stored->revision ?? 0), 'changes' => $changes, 'checked' => $previous['checked'] ?? null];
                if ((! $stored || $changes !== []) && ! ($row['summary'] && $stored && ! $previous['summary'])
                    && count($row['references'] ?? []) <= 32 && count($row['payments'] ?? []) <= 32) {
                    $token = Crypt::encryptString(json_encode([
                        'scope' => $this->scope($company, $actor), 'checked' => now()->getTimestamp(), 'direction' => $direction, 'snapshot' => $snapshot,
                        'revision' => $history['revision'], 'key' => $key,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                    if (strlen($token) <= 30000) {
                        $history['token'] = $token;
                    }
                }
                $result['lists'][$direction]['rows'][$index]['history'] = $history;
            }
        }

        return $result;
    }

    /** @param array<string,mixed> $before
     * @param  array<string,mixed>  $now
     * @return list<string>
     */
    private function changes(array $before, array $now): array
    {
        $changes = [];
        foreach (['date' => 'Data', 'currency' => 'Moeda', 'net' => 'Líquido', 'tax' => 'Impostos', 'gross' => 'Total',
            'status' => 'Estado', 'validation' => 'Validação AGT', 'acceptance' => 'Confirmação', 'corrects' => 'Documento corrigido', 'references' => 'Notas associadas', 'payments' => 'Recibos associados'] as $field => $label) {
            $old = $before[$field] ?? null;
            $new = $now[$field] ?? null;
            if ($new === null) {
                continue;
            }
            if ($field === 'references' || $field === 'payments') {
                $old ??= [];
                sort($old);
                sort($new);
            }
            if ($old !== $new) {
                $changes[] = $label;
            }
        }
        if (($before['summary'] ?? false) && ! $now['summary']) {
            $changes[] = 'Dados completos';
        }

        return $changes;
    }

    /** @return array<string,mixed> */
    private function scope(LegalEntity $company, User $actor): array
    {
        return ['purpose' => 'agt-inbox-history-v1', 'workspace' => $company->workspace_id, 'company' => $company->public_id,
            'nif' => $company->tax_identification_number, 'actor' => $actor->id, 'session' => hash('sha256', session()->getId())];
    }

    /** @return array{revision:int,checked:string,changes:list<string>} */
    public function save(LegalEntity $company, User $actor, #[\SensitiveParameter] string $token): array
    {
        try {
            $data = base64_encode(base64_decode($token, true) ?: '') === $token
                ? json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        if (($data['scope'] ?? null) !== $this->scope($company, $actor) || now()->getTimestamp() >= $data['checked'] + 1200) {
            throw ValidationException::withMessages(['token' => 'A consulta expirou ou mudou de empresa. Consulte novamente a AGT.']);
        }

        return DB::transaction(function () use ($company, $actor, $data): array {
            $locked = LegalEntity::where('workspace_id', $company->workspace_id)->lockForUpdate()->findOrFail($company->id);
            DeviceChallenge::authorizeAccount($actor, $locked);
            if ($data['scope'] !== $this->scope($locked, $actor)) {
                throw ValidationException::withMessages(['token' => 'A empresa mudou. Consulte novamente a AGT.']);
            }
            $snapshot = $data['snapshot'];
            $current = $this->latest($locked)->where('direction', $data['direction'])->where('issuer', $snapshot['supplier'])
                ->where('document_key', $data['key'])->first();
            $changes = $current ? $this->changes($this->read($current), $snapshot) : [];
            if ($current && $changes === []) {
                return ['revision' => (int) $current->revision, 'checked' => $this->checked($current), 'changes' => []];
            }
            if ($data['revision'] !== (int) ($current->revision ?? 0)) {
                throw ValidationException::withMessages(['token' => 'O histórico foi actualizado. Volte a consultar a AGT.']);
            }
            $revision = $data['revision'] + 1;
            $checked = CarbonImmutable::createFromTimestampUTC($data['checked']);
            DB::table('agt_inbox_records')->insert([
                'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id, 'saved_by' => $actor->id,
                'direction' => $data['direction'], 'issuer' => $snapshot['supplier'], 'document_key' => $data['key'],
                'document_date' => $snapshot['date'], 'revision' => $revision, 'checked_at' => $checked, 'created_at' => now(),
                'snapshot' => Crypt::encryptString(json_encode([...$snapshot, 'changes' => $changes], JSON_THROW_ON_ERROR)),
            ]);

            return ['revision' => $revision, 'checked' => $checked->setTimezone('Africa/Luanda')->format('d/m/Y H:i'), 'changes' => $changes];
        });
    }

    private function records(LegalEntity $company): Builder
    {
        return DB::table('agt_inbox_records as h')->where('h.workspace_id', $company->workspace_id)
            ->where('h.legal_entity_id', $company->id);
    }

    private function latest(LegalEntity $company): Builder
    {
        return $this->records($company)->whereNotExists(function (Builder $next): void {
            $next->selectRaw('1')->from('agt_inbox_records as newer')
                ->whereColumn('newer.legal_entity_id', 'h.legal_entity_id')->whereColumn('newer.workspace_id', 'h.workspace_id')
                ->whereColumn('newer.direction', 'h.direction')->whereColumn('newer.issuer', 'h.issuer')
                ->whereColumn('newer.document_key', 'h.document_key')->whereColumn('newer.revision', '>', 'h.revision');
        });
    }

    /** Only explicit saves are evidence of review. Never infer that a full AGT list was consulted.
     * @return array{issued:int,received:int,pending:int,unreadable:int,version:int}
     */
    public function monthlyEvidence(LegalEntity $company, string $from, string $to): array
    {
        $summary = ['issued' => 0, 'received' => 0, 'pending' => 0, 'unreadable' => 0, 'version' => 0];
        $records = $this->latest($company)->whereBetween('h.document_date', [$from, $to])->orderBy('h.id');
        foreach ($records->cursor() as $record) {
            $summary['version'] = (int) $record->id;
            $received = $record->direction === 'RECEBIDAS';
            $summary[$received ? 'received' : 'issued']++;
            if ($received) {
                try {
                    $row = $this->read($record);
                    if (! in_array($row['acceptance'] ?? null, ['V', 'R'], true) && ($row['status'] ?? null) !== 'A') {
                        $summary['pending']++;
                    }
                } catch (DecryptException|JsonException) {
                    $summary['unreadable']++;
                }
            }
        }

        return $summary;
    }

    private function checked(stdClass $record): string
    {
        return CarbonImmutable::parse($record->checked_at, 'UTC')->setTimezone('Africa/Luanda')->format('d/m/Y H:i');
    }

    /** @return array<string,mixed> */
    private function read(stdClass $record): array
    {
        return [
            ...json_decode(Crypt::decryptString($record->snapshot), true, 8, JSON_THROW_ON_ERROR),
            'checked' => $this->checked($record), 'revision' => (int) $record->revision, 'direction' => $record->direction,
        ];
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function search(LegalEntity $company, array $filters): array
    {
        $versions = isset($filters['number'],$filters['issuer']);
        $query = $versions
            ? $this->records($company)->where('issuer', $filters['issuer'])->where('document_key', InboxDocument::key($filters['number'], substr($filters['number'], 0, 2)))->orderByDesc('revision')
            : $this->latest($company);
        if ($filters['direction'] !== 'BOTH') {
            $query->where('direction', $filters['direction']);
        }
        if (! empty($filters['month'])) {
            $month = CarbonImmutable::parse($filters['month'].'-01');
            $query->whereBetween('document_date', [$month->toDateString(), $month->endOfMonth()->toDateString()]);
        }
        $term = strtoupper(trim($filters['search'] ?? ''));
        if ($term !== '') {
            $term = preg_replace('~/0+(?=[1-9])~', '/', $term);
            $query->where(function (Builder $query) use ($term): void {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                $query->whereRaw("document_key LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("issuer LIKE ? ESCAPE '!'", [$pattern]);
            });
        }
        $page = $query->orderByDesc('document_date')->orderByDesc('id')->simplePaginate(15, ['*'], 'page', (int) $filters['page']);

        return ['rows' => array_map(fn (stdClass $row): array => $this->read($row), $page->items()), 'more' => $page->hasMorePages(), 'page' => $page->currentPage()];
    }
}

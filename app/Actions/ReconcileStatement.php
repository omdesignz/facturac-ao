<?php

namespace App\Actions;

use App\Analytics\BankMatching;
use App\Http\Requests\DecideMovementRequest;
use App\Http\Requests\PreviewStatementRequest;
use App\Imports\BankStatementReader;
use App\Models\BankMovement;
use App\Models\ExpensePayment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ReconcileStatement
{
    public function __construct(private BankStatementReader $reader, private BankMatching $bank) {}

    /** @return array<string,mixed> */
    public function preview(LegalEntity $company, PreviewStatementRequest $request): array
    {
        Gate::forUser($request->user())->authorize('viewPurchases', $company);
        $data = $this->parse($company, $request);
        $rows = $this->flagDuplicates($company, $data['rows']);
        $token = Crypt::encryptString(now()->addMinutes(15)->timestamp.'|'.$this->seal($data, $rows));
        $incoming = $outgoing = 0;
        $new = 0;
        foreach ($rows as $item) {
            if (! $item['duplicate']) {
                $new++;
                $incoming += max(0, $item['amount']);
                $outgoing += max(0, -$item['amount']);
            }
        }

        return [
            'account' => $data['account'], 'currency' => $data['currency'], 'token' => $token,
            'rows' => array_map(fn (array $row): array => Arr::except($row, 'fingerprint'), $rows),
            'newCount' => $new, 'incoming' => (string) $incoming, 'outgoing' => (string) $outgoing,
        ];
    }

    /** @return array{batch:string,count:int} */
    public function save(LegalEntity $company, PreviewStatementRequest $request): array
    {
        Gate::forUser($request->user())->authorize('viewPurchases', $company);
        try {
            [$expires,$seal] = array_pad(explode('|', Crypt::decryptString($request->validated('preview')), 2), 2, '');
        } catch (DecryptException) {
            throw ValidationException::withMessages(['preview' => 'Volte a conferir o extracto.']);
        }
        $data = $this->parse($company, $request);

        return DB::transaction(function () use ($company, $request, $data, $expires, $seal): array {
            $this->lock($company, $request->user());
            $rows = $this->flagDuplicates($company, $data['rows']);
            if ((int) $expires <= now()->timestamp || ! hash_equals($seal, $this->seal($data, $rows))) {
                throw ValidationException::withMessages(['preview' => 'A pré-visualização expirou ou os dados mudaram. Confira de novo o extracto.']);
            }
            $batch = (string) Str::ulid();
            $count = 0;
            foreach (array_chunk($rows, 50) as $group) {
                $inserts = [];
                foreach ($group as $row) {
                    if ($row['duplicate']) {
                        continue;
                    }
                    $item = new BankMovement([
                        'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id, 'imported_by' => $request->user()->id,
                        'batch_id' => $batch, 'account' => $data['account'], 'account_key' => $data['key'], 'currency_code' => $data['currency'],
                        'booked_on' => $row['date'], 'amount_minor' => $row['amount'], 'description' => $row['description'],
                        'reference' => $row['reference'], 'fingerprint' => $row['fingerprint'],
                    ]);
                    $item->public_id = (string) Str::ulid();
                    $item->updateTimestamps();
                    $inserts[] = $item->getAttributes();
                }
                if ($inserts) {
                    BankMovement::query()->insert($inserts);
                    $count += count($inserts);
                }
            }
            if (! $count) {
                throw ValidationException::withMessages(['preview' => 'Os movimentos deste ficheiro já foram importados.']);
            }
            activity()->performedOn($company)->causedBy($request->user())->event('bank.imported')
                ->withProperties(['workspace_id' => $company->workspace_id, 'batch' => $batch, 'count' => $count])->log('Extracto bancário importado');

            return compact('batch', 'count');
        });
    }

    public function decide(LegalEntity $company, string $movement, DecideMovementRequest $request): void
    {
        DB::transaction(function () use ($company, $movement, $request): void {
            $this->lock($company, $request->user());
            $row = $this->bank->movements($company)->where('public_id', $movement)->lockForUpdate()->firstOrFail();
            $kind = $request->validated('classification');
            $reopen = $kind === 'reopen';
            if ($row->revision !== $request->integer('revision') || $reopen !== ($row->classification !== null)) {
                throw ValidationException::withMessages(['revision' => 'Este movimento mudou. Actualize a página antes de o rever.']);
            }
            $target = $request->validated('target');
            $label = BankMatching::MANUAL[$kind] ?? null;
            if ($reopen || $label !== null) {
                if ($target !== null || ($kind === 'fee' && $row->amount_minor > 0)) {
                    throw ValidationException::withMessages(['classification' => 'Esta classificação não se aplica ao movimento.']);
                }
            } else {
                $this->lockTarget($company, $kind, $target);
                $matches = $this->bank->suggestions($company, [$row])[$row->public_id] ?? [];
                $match = Arr::first($matches, fn (array $candidate): bool => $candidate['classification'] === $kind && $candidate['target'] === $target);
                if (! $match) {
                    throw ValidationException::withMessages(['target' => 'A correspondência deixou de estar disponível. Actualize e reveja as sugestões.']);
                }
                $label = $match['label'];
            }
            $row->revision++;
            $row->classification = $reopen ? null : $kind;
            $row->target = $target;
            $row->label = $label;
            $row->note = $reopen ? null : $request->validated('note');
            $row->reviewed_at = $reopen ? null : now()->toImmutable();
            $row->reviewed_by = $reopen ? null : $request->user()->id;
            $row->save();
            activity()->performedOn($row)->causedBy($request->user())->event($reopen ? 'bank.reopened' : 'bank.reviewed')
                ->withProperties(['workspace_id' => $company->workspace_id, 'revision' => $row->revision, 'classification' => $kind])
                ->log('Revisão do movimento bancário actualizada');
        });
    }

    private function lock(LegalEntity $company, User $actor): void
    {
        $locked = $company->newQuery()->where('workspace_id', $company->workspace_id)->whereKey($company->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('viewPurchases', $locked);
    }

    private function lockTarget(LegalEntity $company, string $kind, string $target): void
    {
        if ($kind === 'document') {
            FiscalDocument::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->where('public_id', $target)->lockForUpdate()->firstOrFail();

            return;
        }
        $query = $company->expenses()->where('workspace_id', $company->workspace_id);
        if ($kind === 'expense') {
            $query->where('public_id', $target)->lockForUpdate()->firstOrFail();

            return;
        }
        $expense = $query->whereIn('id', ExpensePayment::query()->where('public_id', $target)->select('expense_id'))->lockForUpdate()->firstOrFail();
        $expense->payments()->where('public_id', $target)->lockForUpdate()->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function parse(LegalEntity $company, PreviewStatementRequest $request): array
    {
        $account = Str::squish($request->validated('account'));
        $currency = $request->validated('currency');
        $key = hash('sha256', $company->public_id.'|'.$currency.'|'.Str::lower($account));
        $file = $request->file('file');
        $rows = $this->reader->read($file, $currency);
        $occurrences = [];
        foreach ($rows as $i => $item) {
            $identity = json_encode([$key, $item['date'], $item['amount'], Str::lower($item['description']), Str::lower($item['reference'] ?? '')], JSON_THROW_ON_ERROR);
            $occurrences[$identity] = ($occurrences[$identity] ?? 0) + 1;
            $rows[$i]['fingerprint'] = hash('sha256', $identity.'|'.$occurrences[$identity]);
        }

        return [
            'workspace' => $company->workspace_id, 'company' => $company->public_id, 'actor' => $request->user()->id,
            'session' => hash('sha256', $request->session()->getId()), 'file' => hash_file('sha256', $file->getPathname()),
            'account' => $account, 'currency' => $currency, 'key' => $key, 'rows' => $rows,
        ];
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function flagDuplicates(LegalEntity $company, array $rows): array
    {
        $seen = [];
        foreach (array_chunk(array_column($rows, 'fingerprint'), 500) as $group) {
            $found = $this->bank->movements($company)->whereIn('fingerprint', $group)->pluck('fingerprint');
            foreach ($found as $id) {
                $seen[$id] = true;
            }
        }
        foreach ($rows as $i => $item) {
            $rows[$i]['duplicate'] = isset($seen[$item['fingerprint']]);
        }

        return $rows;
    }

    /** @param array<string,mixed> $data
     * @param  list<array<string,mixed>>  $rows
     */
    private function seal(array $data, array $rows): string
    {
        $data['rows'] = $rows;

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}

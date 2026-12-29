<?php

namespace App\Actions;

use App\Models\BankMovement;
use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\PrivateEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class ManagePayable
{
    public function __construct(private PrivateEvidence $evidence) {}

    /** @param array{revision:int,due_on:?string,reminder_days:?int} $data */
    public function schedule(LegalEntity $company, User $actor, string $id, array $data): void
    {
        DB::transaction(function () use ($company, $actor, $id, $data): void {
            $expense = $this->lock($company, $actor, $id);
            $due = $data['due_on'];
            $days = $data['reminder_days'] !== null ? (int) $data['reminder_days'] : null;
            if ($expense->due_on?->toDateString() === $due && $expense->reminder_days === $days) {
                return;
            }
            $this->checkRevision($expense, (int) $data['revision']);
            if ($expense->outstandingMinor() === 0 || $expense->gross_total_minor <= 0) {
                throw ValidationException::withMessages(['due_on' => 'Esta despesa não tem saldo em aberto.']);
            }
            if ($due !== null && $due < $expense->document_date->toDateString()) {
                throw ValidationException::withMessages(['due_on' => 'O vencimento deve coincidir com a data da compra ou ser posterior.']);
            }
            if ($days !== null && ($due === null || $due <= now('Africa/Luanda')->toDateString())) {
                throw ValidationException::withMessages(['reminder_days' => 'Para receber um aviso escolha um vencimento futuro.']);
            }
            $expense->due_on = $due === null ? null : CarbonImmutable::parse($due);
            $expense->reminder_days = $days;
            $this->save($expense, $actor, 'expense.scheduled');
        });
    }

    /** @param array{revision:int,request_id:string,amount_minor:int,paid_on:string,reference?:?string} $data */
    public function pay(LegalEntity $company, User $actor, string $id, array $data): void
    {
        DB::transaction(function () use ($company, $actor, $id, $data): void {
            $expense = $this->lock($company, $actor, $id);
            $amount = (int) $data['amount_minor'];
            $previous = $expense->payments()->where('request_id', $data['request_id'])->first();
            if ($previous) {
                if ($previous->amount_minor !== $amount || $previous->paid_on->toDateString() !== $data['paid_on']
                    || $previous->reference !== ($data['reference'] ?? null) || $previous->recorded_by !== $actor->id || $previous->voided_at !== null) {
                    throw ValidationException::withMessages(['request_id' => 'Este pedido já foi utilizado. Actualize o saldo antes de continuar.']);
                }

                return;
            }
            $this->checkRevision($expense, (int) $data['revision']);
            if ($data['paid_on'] < $expense->document_date->toDateString() || $data['paid_on'] > now('Africa/Luanda')->toDateString()) {
                throw ValidationException::withMessages(['paid_on' => 'Indique uma data entre a compra e hoje.']);
            }
            if ($amount <= 0 || $amount > $expense->gross_total_minor - $expense->paid_minor) {
                throw ValidationException::withMessages(['amount_minor' => 'O valor deve ser positivo e não pode ultrapassar o saldo.']);
            }
            $payment = $expense->payments()->create([
                'recorded_by' => $actor->id, 'request_id' => $data['request_id'], 'paid_on' => $data['paid_on'],
                'amount_minor' => $amount, 'reference' => $data['reference'] ?? null,
            ]);
            $expense->paid_minor += $amount;
            $this->save($expense, $actor, 'expense.payment_recorded', $payment->public_id);
        });
    }

    public function void(LegalEntity $company, User $actor, string $id, string $paymentId, int $revision, string $reason): void
    {
        DB::transaction(function () use ($company, $actor, $id, $paymentId, $revision, $reason): void {
            $expense = $this->lock($company, $actor, $id);
            $payment = $expense->payments()->where('public_id', $paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->voided_at) {
                return;
            }
            $this->checkRevision($expense, $revision);
            if (BankMovement::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->where('classification', 'payment')->where('target', $payment->public_id)->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['reason' => 'Reabra a correspondência na reconciliação bancária antes de estornar este pagamento.']);
            }
            $payment->voided_at = now()->toImmutable();
            $payment->voided_by = $actor->id;
            $payment->void_reason = $reason;
            $payment->save();
            abort_if($expense->paid_minor < $payment->amount_minor, 409);
            $expense->paid_minor -= $payment->amount_minor;
            $this->save($expense, $actor, 'expense.payment_voided', $payment->public_id);
        });
    }

    public function attach(LegalEntity $company, User $actor, string $id, ?string $paymentId, UploadedFile $file): void
    {
        Gate::forUser($actor)->authorize('viewPurchases', $company);
        $company->expenses()->where('workspace_id', $company->workspace_id)->where('public_id', $id)->firstOrFail();
        $stored = $this->evidence->put($company->workspace_id, $company->id, $file);
        try {
            DB::transaction(function () use ($company, $actor, $id, $paymentId, $stored): void {
                $expense = $this->lock($company, $actor, $id);
                $payment = $paymentId === null ? null : $expense->payments()->where('public_id', $paymentId)->whereNull('voided_at')->firstOrFail();
                if ($expense->attachments()->where('digest', $stored['digest'])->exists()) {
                    throw ValidationException::withMessages(['file' => 'O mesmo ficheiro já está associado a esta despesa.']);
                }
                if ($expense->attachments()->count() >= 25) {
                    throw ValidationException::withMessages(['file' => 'Esta despesa já tem 25 anexos.']);
                }
                $attachment = $expense->attachments()->create([...$stored, 'uploaded_by' => $actor->id, 'expense_payment_id' => $payment?->id]);
                activity()->performedOn($expense)->causedBy($actor)->event('expense.attachment_added')
                    ->withProperties(['workspace_id' => $company->workspace_id, 'attachment' => $attachment->public_id])->log('Comprovativo da despesa adicionado');
            });
        } catch (Throwable $error) {
            $this->evidence->discard($stored['path']);
            throw $error;
        }
    }

    private function lock(LegalEntity $company, User $actor, string $id): Expense
    {
        Gate::forUser($actor)->authorize('viewPurchases', $company);

        return $company->expenses()->where('workspace_id', $company->workspace_id)->where('public_id', $id)->lockForUpdate()->firstOrFail();
    }

    private function checkRevision(Expense $expense, int $revision): void
    {
        if ($expense->payable_revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'O saldo ou o vencimento mudou. Actualize a página e confira os dados.']);
        }
    }

    private function save(Expense $expense, User $actor, string $event, ?string $payment = null): void
    {
        $expense->payable_revision++;
        $expense->save();
        activity()->performedOn($expense)->causedBy($actor)->event($event)
            ->withProperties(['workspace_id' => $expense->workspace_id, 'payment' => $payment])->log('Conta do fornecedor actualizada');
    }
}

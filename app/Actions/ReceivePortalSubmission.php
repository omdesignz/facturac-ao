<?php

namespace App\Actions;

use App\Analytics\CustomerPortalAccount;
use App\Analytics\ReceivablesQuery;
use App\Exceptions\BillingActionRefused;
use App\Http\Requests\PortalQuoteRequest;
use App\Http\Requests\SubmitPortalMessageRequest;
use App\Models\PortalGrant;
use App\Models\PortalSubmission;
use App\QuoteStatus;
use App\Support\CustomerPortalAccess;
use App\Support\PrivateEvidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReceivePortalSubmission
{
    public function __construct(
        private CustomerPortalAccess $access,
        private CustomerPortalAccount $account,
        private ReceivablesQuery $balances,
        private PrivateEvidence $files,
        private TransitionQuote $transition,
    ) {}

    public function message(SubmitPortalMessageRequest $request, string $id, string $document): void
    {
        $grant = $this->access->check($request, $id);
        $kind = $request->validated('kind');
        $message = $request->validated('message');
        $requestId = $request->validated('request_id');
        $doc = $this->account->visible($grant->customer)->where('public_id', $document)->firstOrFail();
        $proof = $kind === 'proof';
        $file = $proof ? $this->files->put($grant->workspace_id, $grant->legal_entity_id, $request->file('file')) : null;
        $retain = false;
        try {
            $retain = DB::transaction(function () use ($request, $requestId, $id, $kind, $document, $doc, $file, $message, $proof): bool {
                $grant = $this->access->check($request, $id, true);
                if ($this->repeated($grant, $requestId, $kind, $document, $message, $file['digest'] ?? null)) {
                    return false;
                }
                $current = $this->account->documents($grant->customer, $doc->currency_code)->where('public_id', $document)
                    ->lockForUpdate()->firstOrFail();
                if ($proof && $this->balances->outstandingMinor($current) <= 0) {
                    throw ValidationException::withMessages(['file' => 'O documento já não apresenta saldo em aberto.']);
                }
                $prior = $this->account->submissions($grant)->where('target', $document)->where('kind', $kind);
                if ($file && PortalSubmission::query()->where('customer_id', $grant->customer_id)->where('target', $document)
                    ->where('digest', $file['digest'])->exists()) {
                    throw ValidationException::withMessages(['file' => 'Este comprovativo já foi recebido.']);
                }
                if ($prior->whereNull('reviewed_at')->count() >= 10) {
                    throw ValidationException::withMessages(['message' => 'Aguarde a revisão dos pedidos pendentes para este documento.']);
                }
                $this->record($grant, $requestId, $kind, $document, $current->document_no, ['message' => $message, ...($file ?? [])]);

                return true;
            });
        } finally {
            if ($file && ! $retain) {
                $this->files->discard($file['path']);
            }
        }
    }

    public function answer(PortalQuoteRequest $request, string $id, string $quote): void
    {
        DB::transaction(function () use ($request, $id, $quote): void {
            $grant = $this->access->check($request, $id, true);
            abort_unless($grant->allow_quotes, 403);
            $requestId = $request->validated('request_id');
            $answer = $request->validated('response');
            if ($this->repeated($grant, $requestId, $answer, $quote)) {
                return;
            }
            $proposal = $this->account->quotes($grant->customer)->where('public_id', $quote)->with('lines')->lockForUpdate()->firstOrFail();
            if (! $this->account->answerable($proposal) || ! hash_equals($this->account->version($proposal), $request->validated('version'))) {
                throw ValidationException::withMessages(['response' => 'Este orçamento mudou, expirou ou já recebeu uma resposta. Actualize a página.']);
            }
            try {
                $this->transition->fromCustomer($proposal, $grant, QuoteStatus::from($answer));
            } catch (BillingActionRefused $refused) {
                throw ValidationException::withMessages(['response' => $refused->getMessage()]);
            }
            $this->record($grant, $requestId, $answer, $quote, $proposal->reference);
        });
    }

    private function repeated(PortalGrant $grant, string $requestId, string $kind, string $target, ?string $message = null, ?string $digest = null): bool
    {
        $previous = PortalSubmission::query()->where('customer_id', $grant->customer_id)->where('request_id', $requestId)->first();
        if (! $previous) {
            return false;
        }
        if ($grant->id !== $previous->portal_grant_id || $previous->kind !== $kind || $target !== $previous->target
            || $previous->message !== $message || $previous->digest !== $digest) {
            throw ValidationException::withMessages(['request_id' => 'Este pedido já foi utilizado. Consulte a actividade antes de repetir.']);
        }

        return true;
    }

    /** @param array<string,mixed> $values */
    private function record(PortalGrant $grant, string $requestId, string $kind, string $target, string $reference, array $values = []): void
    {
        $entry = PortalSubmission::query()->create([
            'workspace_id' => $grant->workspace_id, 'legal_entity_id' => $grant->legal_entity_id, 'customer_id' => $grant->customer_id,
            'portal_grant_id' => $grant->id, 'request_id' => $requestId, 'kind' => $kind, 'target' => $target, 'reference' => $reference, ...$values,
        ]);
        activity()->performedOn($entry)->causedByAnonymous()->event('portal.submitted')
            ->withProperties(['workspace_id' => $grant->workspace_id, 'kind' => $kind, 'grant' => $grant->public_id])
            ->log('Resposta recebida no Portal do Cliente');
    }
}

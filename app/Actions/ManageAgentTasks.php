<?php

namespace App\Actions;

use App\AgentAbility;
use App\Fiscal\Agents\AgentAccess;
use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\CustomerCommands;
use App\Fiscal\CustomerCreateInput;
use App\Fiscal\HumanCustomerCommandContext;
use App\Models\AgentConnection;
use App\Models\AgentTask;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class ManageAgentTasks
{
    public function __construct(private CreateMobileQuote $quotes, private CustomerCommands $customers) {}

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function submit(AgentAccess $access, AgentAbility $ability, #[SensitiveParameter] array $input): array
    {
        abort_unless($access->allows($ability) && $ability->mode() !== 'read', 403);
        $key = hash('sha256', $input['request_id']);
        unset($input['request_id']);
        $command = $ability === AgentAbility::CustomerProposal
            ? [$input['name'], $input['nif']]
            : [$input['customer_id'], $this->lines($input), $input['days'] ?? 15];
        $snapshot = hash_hmac('sha256', json_encode([$ability->value, $command], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return DB::transaction(function () use ($access, $ability, $key, $input, $snapshot): array {
            $locked = $this->lock($access->connection->id, $access->actor, $ability);
            $previous = $locked->connection->tasks()->where('request_hash', $key)->first();
            if ($previous) {
                if (! hash_equals($previous->snapshot, $snapshot)) {
                    throw ValidationException::withMessages(['request_id' => 'Pedido já utilizado.']);
                }

                return $this->receipt($previous);
            }
            if ($locked->connection->tasks()->where('created_at', '>=', now()->subHour())->count() >= 30) {
                throw ValidationException::withMessages(['request_id' => 'Limite de pedidos atingido.']);
            }
            $review = $this->preview($locked, $ability, $input);
            $task = $locked->connection->tasks()->create([
                'ability' => $ability, 'request_hash' => $key, 'snapshot' => $snapshot,
                'payload' => ['command' => $input, 'review' => $review],
                'expires_at' => min(now()->addDay(), $locked->connection->expires_at),
            ]);
            $task->refresh();
            if ($ability === AgentAbility::QuoteDraft) {
                $this->apply($locked, $task, $input, $review);
            } else {
                $this->log($locked, $task);
            }

            return $this->receipt($task);
        }, attempts: 3);
    }

    public function decide(AgentTask $pending, User $actor, bool $approve): void
    {
        DB::transaction(function () use ($pending, $actor, $approve): void {
            $locked = $this->lock($pending->agent_connection_id, $actor, $pending->ability);
            $task = $locked->connection->tasks()->lockForUpdate()->findOrFail($pending->id);
            if ($task->state !== 'pending' || $task->ability->mode() !== 'review' || ! $task->payload || ! $task->expires_at->isFuture()) {
                throw ValidationException::withMessages(['task' => 'A proposta expirou ou já foi decidida.']);
            }
            if (! $approve) {
                $task->state = 'rejected';
                $task->payload = null;
                $task->decided_at = now()->toImmutable();
                $task->save();
                $this->log($locked, $task);

                return;
            }

            $command = $task->payload['command'];
            $review = $this->preview($locked, $task->ability, $command);
            if ($review !== $task->payload['review']) {
                throw ValidationException::withMessages(['task' => 'Os dados ou preços mudaram. Recuse esta proposta e peça uma nova ao agente.']);
            }
            $this->apply($locked, $task, $command, $review);
        }, attempts: 3);
    }

    private function lock(int $id, User $actor, AgentAbility $ability): AgentAccess
    {
        $connection = AgentConnection::query()->where('user_id', $actor->id)->whereNotNull('connected_at')->lockForUpdate()->findOrFail($id);
        WorkspaceMembership::query()->whereKey($connection->workspace_membership_id)->sharedLock()->firstOrFail();
        User::query()->whereKey($actor->id)->sharedLock()->firstOrFail();
        LegalEntity::query()->whereKey($connection->legal_entity_id)->lockForUpdate()->firstOrFail();
        $context = AgentAccess::resolve($connection);
        abort_unless($context && $context->allows($ability), 403);

        return $context;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private function preview(AgentAccess $access, AgentAbility $ability, #[SensitiveParameter] array $input): array
    {
        if ($ability === AgentAbility::CustomerProposal) {
            $attributes = ['name' => Str::squish($input['name']), 'tax_identification_number' => $input['nif'], 'country_code' => 'AO'];
            CustomerCreateInput::coreValidator($attributes)->validate();

            return $attributes;
        }
        abort_unless(in_array($ability, [AgentAbility::QuoteProposal, AgentAbility::QuoteDraft], true)
            && $access->allows(AgentAbility::Customers) && $access->allows(AgentAbility::Catalogue), 403);

        $company = $access->company;
        $customer = $company->customers()->where('workspace_id', $company->workspace_id)->where('is_active', true)
            ->where('public_id', $input['customer_id'])->sharedLock()->firstOrFail();
        $items = $company->catalogueItems()->where('workspace_id', $company->workspace_id)->where('is_active', true)
            ->whereIn('public_id', array_column($input['lines'], 'item_id'))->orderBy('id')->sharedLock()->get();
        if ($items->count() !== count($input['lines'])) {
            throw ValidationException::withMessages(['lines' => 'Artigos indisponíveis.']);
        }
        $summary = $this->quotes->preview($company, $customer->public_id, $this->lines($input));

        return [
            ...Arr::only($summary, ['customer_name', 'customer_tax_identification_number', 'lines', 'net_total_minor', 'tax_total_minor', 'gross_total_minor', 'currency_code']),
            'days' => $input['days'] ?? 15,
        ];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return list<array{catalogue_item_public_id:string,quantity:string}>
     */
    private function lines(array $input): array
    {
        return array_values(array_map(fn (array $line): array => [
            'catalogue_item_public_id' => $line['item_id'], 'quantity' => $line['quantity'],
        ], $input['lines']));
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $review
     */
    private function apply(AgentAccess $access, AgentTask $task, #[SensitiveParameter] array $input, #[SensitiveParameter] array $review): void
    {
        if ($task->ability === AgentAbility::CustomerProposal) {
            Gate::forUser($access->actor)->authorize('create', Customer::class);
            if ($access->company->customers()->where('workspace_id', $access->company->workspace_id)
                ->where('tax_identification_number', $review['tax_identification_number'])->exists()) {
                throw ValidationException::withMessages(['task' => 'Já existe um cliente com este NIF. Nenhuma ficha foi alterada.']);
            }
            $result = $this->customers->create(HumanCustomerCommandContext::resolve($access->actor, $access->company),
                CustomerCreateInput::human([...$review, 'is_active' => true, 'payment_terms_days' => 0, 'auto_send_documents' => false]));
        } else {
            abort_unless(in_array($task->ability, [AgentAbility::QuoteProposal, AgentAbility::QuoteDraft], true), 403);
            $result = $this->quotes->execute($access->company, $access->actor, [
                'client_key' => (string) Str::uuid(), 'customer_public_id' => $input['customer_id'],
                'lines' => $this->lines($input), 'valid_for_days' => $review['days'], 'expected_total_minor' => $review['gross_total_minor'],
            ]);
        }
        $task->state = 'completed';
        $task->payload = null;
        $task->result_id = $result->public_id;
        $task->decided_at = now()->toImmutable();
        $task->save();
        $this->log($access, $task);
    }

    private function log(AgentAccess $access, AgentTask $task): void
    {
        activity('agents')->causedBy($access->actor)->performedOn($task)->event('agent.'.$task->state)
            ->withProperties(['workspace_id' => $access->company->workspace_id, 'ability' => $task->ability->value, 'connection' => $access->connection->public_id])
            ->log('Pedido de agente');
    }

    /** @return array<string,mixed> */
    private function receipt(AgentTask $task): array
    {
        $pending = $task->state === 'pending' && $task->expires_at->isFuture();
        $url = $pending ? route('agents.tasks.show', $task, false) : null;
        if ($task->state === 'completed' && $task->ability !== AgentAbility::CustomerProposal) {
            $url = route('quotes.edit', $task->result_id, false);
        }

        return [
            'task_id' => $task->public_id, 'state' => $task->state === 'pending' && ! $pending ? 'expired' : $task->state,
            'review_required' => $pending, 'url' => $url ? AgentAuthorization::issuer().$url : null,
            'document_issued' => false, 'sent' => false,
        ];
    }
}

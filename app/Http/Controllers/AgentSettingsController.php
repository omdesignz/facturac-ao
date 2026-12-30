<?php

namespace App\Http\Controllers;

use App\Actions\ManageAgentTasks;
use App\AgentAbility;
use App\Fiscal\Agents\AgentAccess;
use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\IntegrationManagementContext;
use App\Models\AgentConnection;
use App\Models\AgentTask;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

final class AgentSettingsController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $workspace = $request->attributes->get('currentWorkspace');
        if ($workspace instanceof Workspace && ! $workspace->legalEntities()->exists()) {
            return to_route('onboarding');
        }
        $company = $this->company($request);
        $abilities = AgentAccess::available($company);
        $connections = AgentConnection::query()->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->whereNotNull('connected_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->with('client')->latest('id')->get();
        $pending = AgentTask::query()->whereIn('agent_connection_id', $connections->where('user_id', $request->user()->id)->pluck('id'))
            ->where('state', 'pending')->where('expires_at', '>', now())
            ->with('connection.client')->oldest('id')->limit(50)->get();
        $events = Activity::query()->where('log_name', 'agents')->where('subject_type', (new AgentConnection)->getMorphClass())
            ->whereIn('subject_id', $connections->pluck('id'))->where('event', 'agent.tool')->latest('id')->limit(12)->get();
        $byId = $connections->keyBy('id');

        Inertia::encryptHistory();

        return Inertia::render('Settings/Agents', [
            'company' => ['name' => $company->legal_name, 'nif' => $company->tax_identification_number],
            'server' => AgentAuthorization::resource(),
            'enabled' => AgentAuthorization::ready($request) && $abilities !== [],
            'options' => array_map(fn (AgentAbility $item): array => $item->option(), $abilities),
            'connections' => $connections->map(fn (AgentConnection $connection): array => [
                'id' => $connection->public_id, 'application' => $connection->client->name,
                'mine' => $connection->user_id === $request->user()->id,
                'active' => AgentAccess::resolve($connection) !== null,
                'abilities' => array_map(fn (string $key): array => [
                    'value' => $key, 'label' => AgentAbility::from($key)->option()['label'],
                    'removes' => $connection->removedWith(AgentAbility::from($key)),
                ], $connection->abilities),
                'expires' => $connection->expires_at->toIso8601String(), 'used' => $connection->last_used_at?->toIso8601String(),
            ]),
            'pending' => $pending->map(fn (AgentTask $task): array => [
                'id' => $task->public_id, 'title' => $task->ability === AgentAbility::CustomerProposal ? 'Novo cliente' : 'Novo orçamento', 'application' => $task->connection->client->name,
                'expires' => $task->expires_at->toIso8601String(),
            ]),
            'activity' => $events->map(fn (Activity $event): array => [
                'application' => $byId->get($event->subject_id)?->client->name,
                'tool' => AgentAbility::tryFrom((string) $event->getProperty('ability'))?->option()['label'] ?? 'Operação',
                'at' => $event->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function removePermission(Request $request, string $connection, AgentAbility $ability): RedirectResponse
    {
        $company = $this->company($request);
        DB::transaction(function () use ($request, $company, $connection, $ability): void {
            $grant = AgentConnection::query()->where('workspace_id', $company->workspace_id)
                ->where('legal_entity_id', $company->id)->whereNotNull('connected_at')->whereNull('revoked_at')
                ->where('expires_at', '>', now())->where('public_id', $connection)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($ability->value, $grant->abilities, true), 404);
            $removed = $grant->removedWith($ability);
            $remaining = array_values(array_diff($grant->abilities, $removed));
            abort_if($remaining === [], 409);
            $grant->update(['abilities' => $remaining]);
            $grant->tasks()->where('state', 'pending')->whereIn('ability', $removed)
                ->update(['state' => 'cancelled', 'payload' => null, 'decided_at' => now()]);
            activity('agents')->causedBy($request->user())->performedOn($grant)->event('agent.restricted')
                ->withProperties(['workspace_id' => $company->workspace_id, 'removed' => $removed])->log('Permissões reduzidas');
        }, attempts: 3);

        return to_route('agents.index')->with('success', 'Acesso actualizado. Os pedidos associados às permissões retiradas foram cancelados.');
    }

    public function destroy(Request $request, string $connection): RedirectResponse
    {
        $company = $this->company($request);
        DB::transaction(function () use ($company, $connection, $request): void {
            $grant = AgentConnection::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->where('public_id', $connection)->lockForUpdate()->firstOrFail();
            $grant->revoke();
            activity('agents')->causedBy($request->user())->performedOn($grant)->event('agent.revoked')
                ->withProperties(['workspace_id' => $company->workspace_id])->log('Ligação revogada');
        }, attempts: 3);

        return to_route('agents.index')->with('success', 'Ligação revogada. Os pedidos pendentes desta ligação foram cancelados.');
    }

    public function show(Request $request, string $task): Response
    {
        $pending = $this->pending($request, $task);
        Inertia::encryptHistory();

        return Inertia::render('Settings/AgentTask', [
            'task' => [
                'id' => $pending->public_id, 'application' => $pending->connection->client->name,
                'ability' => $pending->ability->value, 'expires' => $pending->expires_at->toIso8601String(),
                'review' => $pending->payload['review'],
            ],
        ]);
    }

    public function decide(Request $request, string $task, ManageAgentTasks $tasks): RedirectResponse
    {
        $input = $request->validate(['decision' => ['required', 'in:approve,reject'], 'confirmed' => ['required', 'accepted']]);
        $approve = $input['decision'] === 'approve';
        $tasks->decide($this->pending($request, $task), $request->user(), $approve);

        return to_route('agents.index')->with('success', $approve ? 'Proposta guardada. Nada foi enviado.' : 'Proposta recusada.');
    }

    private function pending(Request $request, string $task): AgentTask
    {
        $company = $this->company($request, recent: true);
        $pending = AgentTask::query()->where('public_id', $task)->whereHas('connection', fn ($query) => $query
            ->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)->where('user_id', $request->user()->id))
            ->with('connection.client')->firstOrFail();
        abort_unless($pending->state === 'pending' && $pending->expires_at->isFuture()
            && $pending->ability->mode() === 'review' && AgentAccess::resolve($pending->connection)?->allows($pending->ability), 410);

        return $pending;
    }

    private function company(Request $request, bool $recent = false): LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace && ($request->isSecure() || app()->environment('local', 'testing')), 403);
        IntegrationManagementContext::resolve($request, $workspace->id)->authorize(reveal: $recent);

        return $workspace->legalEntities()->oldest('id')->firstOrFail();
    }
}

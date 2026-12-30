<?php

namespace App\Http\Controllers;

use App\LegalEntityStatus;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SupportCompanyController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->string('search')->trim()->limit(255, '')->toString();
        $status = $request->enum('status', LegalEntityStatus::class);
        $pending = $request->query('status') === 'pending';
        $filters = ['search' => $search, 'status' => $pending ? 'pending' : ($status->value ?? '')];

        // A registration has a workspace before the first fiscal profile is saved.
        $companies = Workspace::query()
            ->with('creator:id,name,email')
            ->leftJoin('legal_entities', 'legal_entities.workspace_id', '=', 'workspaces.id')
            ->select([
                'workspaces.public_id', 'workspaces.name', 'workspaces.created_at',
                'workspaces.created_by_user_id',
                'legal_entities.public_id as company_id', 'legal_entities.legal_name',
                'legal_entities.trade_name', 'legal_entities.tax_identification_number',
                'legal_entities.status',
            ])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $names) use ($search): void {
                    $names->whereSearchLike('workspaces.name', "%{$search}%")
                        ->orWhereSearchLike('legal_entities.legal_name', "%{$search}%")
                        ->orWhereSearchLike('legal_entities.trade_name', "%{$search}%")
                        ->orWhereSearchLike('legal_entities.tax_identification_number', "%{$search}%");
                });
            })
            ->when($pending, fn (Builder $query) => $query->whereNull('legal_entities.id'))
            ->when($status, fn (Builder $query) => $query->where('legal_entities.status', $status))
            ->latest('workspaces.created_at')
            ->orderByDesc('workspaces.id')
            ->orderByDesc('legal_entities.id')
            ->paginate(25)
            ->appends($filters)
            ->through(fn (Workspace $row): array => [
                'public_id' => $row->getAttribute('company_id') ?? $row->public_id,
                'name' => $row->getAttribute('legal_name') ?? $row->name,
                'trade_name' => $row->getAttribute('trade_name'),
                'workspace' => $row->name,
                'registrant' => $row->creator?->only(['name', 'email']),
                'nif' => $row->getAttribute('tax_identification_number'),
                'status' => $row->getAttribute('status') ?? 'pending',
                'registered_at' => $row->created_at?->toIso8601String(),
            ]);

        Inertia::encryptHistory();

        return Inertia::render('Support/Companies', [
            'companies' => $companies,
            'filters' => $filters,
            'statuses' => [
                ['value' => 'pending', 'label' => 'Perfil por preencher'],
                ...array_map(fn (LegalEntityStatus $state): array => [
                    'value' => $state->value, 'label' => $state->label(),
                ], LegalEntityStatus::cases()),
            ],
        ]);
    }
}

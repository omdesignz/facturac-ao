<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileRequests;
use App\Billing\EstablishmentBilling;
use App\Http\Requests\DeleteMobileEstablishmentRequest;
use App\Http\Requests\MobileListRequest;
use App\Http\Requests\StoreMobileEstablishmentRequest;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\WorkspaceMembership;
use App\Province;
use App\Support\MobileRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class MobileEstablishmentController
{
    private const string OPERATION = 'establishment';

    private const array FIELDS = ['code', 'name', 'address_line', 'municipality', 'province_code', 'is_head_office', 'is_active'];

    private const array REFERENCES = ['fiscalDocuments', 'transportDocuments', 'fiscalSeries', 'quotes', 'recurringInvoices', 'stockLevels'];

    public function __construct(private MobileRevision $revision, private MobileRequests $requests, private EstablishmentBilling $billing) {}

    private function entity(Request $request, bool $lock = false): LegalEntity
    {
        Gate::authorize('viewAny', Customer::class);
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);
        if (! $lock) {
            return $entity;
        }

        EstablishmentBilling::lock($entity->workspace_id);

        return LegalEntity::query()->lockForUpdate()->findOrFail($entity->id);
    }

    private function version(Establishment $place): string
    {
        return $this->revision->for('establishment', [$place->legal_entity_id, $place->public_id, $place->only(self::FIELDS)]);
    }

    /** @return array<string,mixed> */
    private function present(Establishment $place, bool $manager, Request $request): array
    {
        $member = $request->attributes->get('currentWorkspaceMembership');
        $referenced = $place->getAttribute('fiscal_documents_exists') === null
            ? $place->isReferenced()
            : collect(self::REFERENCES)->contains(fn (string $relation): bool => (bool) $place->getAttribute(str($relation)->snake()->append('_exists')->toString()));

        return [
            ...$place->only(self::FIELDS),
            'public_id' => $place->public_id,
            'province_label' => Province::tryFrom($place->province_code)?->label() ?? $place->province_code,
            'can_manage' => $manager,
            'can_manage_representatives' => $member instanceof WorkspaceMembership && $member->workspace_id === $place->workspace_id
                && $member->is_active && $member->role->canManageWorkspace(),
            'representatives_restricted' => $place->representatives_restricted,
            'can_delete' => $manager && ! $place->is_head_office && ! $referenced,
            'has_references' => $referenced,
            'version' => $this->version($place),
        ];
    }

    public function index(MobileListRequest $request): JsonResponse
    {
        $entity = $this->entity($request);
        $query = $entity->establishments()->withExists(self::REFERENCES);
        if ($request->search() !== '') {
            $like = '%'.$request->search().'%';
            $query->where(function ($matching) use ($like): void {
                $matching->whereSearchLike('name', $like)->orWhereSearchLike('code', $like)
                    ->orWhereSearchLike('address_line', $like)->orWhereSearchLike('municipality', $like);
            });
        }
        $page = $query->orderByDesc('is_head_office')->orderBy('name')->orderBy('id')->paginate(25);
        $manager = Gate::allows('create', Customer::class);

        return $request->pageOf($page, array_values($page->getCollection()
            ->map(fn (Establishment $place): array => $this->present($place, $manager, $request))->all()),
            ['site_billing' => $this->billing->overview($entity->workspace_id)]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $place = $this->entity($request)->establishments()->where('public_id', $id)->withExists(self::REFERENCES)->firstOrFail();

        return response()->json(['data' => $this->present($place, Gate::allows('create', Customer::class), $request)]);
    }

    public function recover(Request $request, string $key): JsonResponse
    {
        Gate::authorize('create', Customer::class);
        $entity = $this->entity($request);
        $receipt = $this->requests->find($entity, $request->user(), self::OPERATION, $key);
        if ($receipt === null) {
            return response()->json(['data' => ['state' => 'not_visible']]);
        }
        $place = $entity->establishments()->where('public_id', $receipt->record_public_id)->first();

        return response()->json(['data' => $place === null ? ['state' => 'deleted'] : [
            'state' => 'found', 'establishment' => $this->present($place, true, $request),
        ]]);
    }

    public function save(StoreMobileEstablishmentRequest $request, ?string $id = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $entity = $this->entity($request, true);
            $fields = $request->safe()->only(self::FIELDS);
            if ($id === null) {
                $created = $this->requests->create($entity, $request->user(), self::OPERATION, $request->validated('client_key'), $fields,
                    fn (): string => $this->write($entity, new Establishment, $fields)->public_id);
                $place = $entity->establishments()->where('public_id', $created)->first();
                if ($place === null) {
                    return response()->json(['error' => ['code' => 'ESTABLISHMENT_GONE', 'message' => 'Este pedido já foi concluído e o estabelecimento foi removido.']], 410);
                }
            } else {
                $place = $entity->establishments()->where('public_id', $id)->lockForUpdate()->firstOrFail();
                if (! hash_equals($this->version($place), $request->validated('expected_version'))) {
                    return $this->changed();
                }
                $this->write($entity, $place, $fields);
            }

            return response()->json(['data' => $this->present($place, true, $request)]);
        });
    }

    /** @param array<string,mixed> $fields */
    private function write(LegalEntity $entity, Establishment $place, array $fields): Establishment
    {
        if ($place->is_head_office && (! $fields['is_head_office'] || ! $fields['is_active'])) {
            throw ValidationException::withMessages(['is_head_office' => 'Designe outra sede antes de alterar a sede actual.']);
        }
        if ($fields['is_head_office'] && ! $fields['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'A sede tem de estar activa.']);
        }
        if ($entity->establishments()->where('code', $fields['code'])
            ->when($place->exists, fn ($query) => $query->whereKeyNot($place->id))->exists()) {
            throw ValidationException::withMessages(['code' => 'Já existe um estabelecimento com este código.']);
        }
        $promote = $fields['is_head_office'] && ! $place->is_head_office;
        $place->fill([...$fields,
            'municipality' => $fields['municipality'] ?? null,
            'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id,
            'timezone' => $place->timezone ?? 'Africa/Luanda', 'is_head_office' => $place->is_head_office ?? false,
        ]);
        $this->billing->guard($place);
        $place->save();
        if ($promote) {
            $place->makeHeadOffice();
        }

        return $place;
    }

    public function destroy(DeleteMobileEstablishmentRequest $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $place = $this->entity($request, true)->establishments()->where('public_id', $id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->version($place), $request->validated('expected_version'))) {
                return $this->changed();
            }
            if ($place->is_head_office) {
                throw ValidationException::withMessages(['is_head_office' => 'Designe outra sede antes de remover esta.']);
            }
            $this->billing->guard($place, remove: true);
            if ($place->isReferenced()) {
                $place->forceFill(['is_active' => false])->save();

                return response()->json(['data' => ['state' => 'deactivated', 'establishment' => $this->present($place, true, $request)]]);
            }
            $place->delete();

            return response()->json(['data' => ['state' => 'deleted']]);
        });
    }

    private function changed(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'ESTABLISHMENT_CHANGED', 'message' => 'O estabelecimento mudou. Actualize antes de continuar.']], 409);
    }
}

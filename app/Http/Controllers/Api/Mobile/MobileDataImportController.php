<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\CancelDataImport;
use App\Actions\CommitDataImport;
use App\Actions\MobileImports;
use App\Actions\MobileRequests;
use App\Actions\ValidateDataImport;
use App\DataImportRowStatus;
use App\DataImportSource;
use App\DataImportStatus;
use App\DataImportType;
use App\Http\Requests\MapMobileImportRequest;
use App\Http\Requests\MobileListRequest;
use App\Http\Requests\MobileVersionRequest;
use App\Http\Requests\StoreMobileImportRequest;
use App\Imports\ImportSchema;
use App\Models\DataImport;
use App\Models\DataImportRow;
use App\Models\LegalEntity;
use App\Support\MobileRevision;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class MobileDataImportController
{
    public function __construct(private MobileImports $imports) {}

    private function entity(Request $request): LegalEntity
    {
        Gate::authorize('viewAny', DataImport::class);
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);

        return $entity;
    }

    /** @return Builder<DataImport> */
    private function query(Request $request): Builder
    {
        $entity = $this->entity($request);

        return DataImport::query()->with('uploader:id,name')->where('workspace_id', $entity->workspace_id)->where('legal_entity_id', $entity->id);
    }

    public function setup(Request $request, ImportSchema $schema, MobileRevision $revision): JsonResponse
    {
        $entity = $this->entity($request);
        $user = $request->user();

        return response()->json(['data' => [
            'workspace_public_id' => $entity->workspace->public_id, 'company_name' => $entity->legal_name,
            'recovery_scope' => $revision->for('import-scope', [$entity->workspace_id, $entity->id, $user->id]),
            'can_create' => $user->can('create', DataImport::class), 'mfa_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'maximum_file_bytes' => 25 * 1024 * 1024, 'maximum_rows' => 10000, 'extensions' => ['csv', 'xlsx', 'xls'],
            'types' => array_map(fn (DataImportType $type): array => ['value' => $type->value, 'label' => $type->label(), 'fields' => $schema->fields($type), 'template' => $schema->template($type)], DataImportType::cases()),
            'sources' => array_map(fn (DataImportSource $source): array => ['value' => $source->value, 'label' => $source->label()], DataImportSource::cases()),
        ]]);
    }

    public function index(MobileListRequest $request): JsonResponse
    {
        $page = $this->query($request)->when($request->search() !== '', fn ($query) => $query->whereSearchLike('original_name', '%'.$request->search().'%'))->latest('id')->paginate(25);

        return $request->pageOf($page, array_values($page->getCollection()->map(fn (DataImport $batch): array => $this->imports->details($batch, $request->user(), false))->all()));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $batch = $this->query($request)->where('public_id', $id)->firstOrFail();
        Gate::authorize('view', $batch);

        return response()->json(['data' => $this->imports->details($batch, $request->user())]);
    }

    public function store(StoreMobileImportRequest $request): JsonResponse
    {
        $id = $this->imports->upload($this->entity($request), $request->user(), $request);

        return $this->show($request, $id);
    }

    public function recover(Request $request, string $key, MobileRequests $requests): JsonResponse
    {
        $record = $requests->find($this->entity($request), $request->user(), 'data-import', $key);
        $batch = $record === null ? null : $this->query($request)->where('public_id', $record->record_public_id)->first();

        return response()->json(['data' => ['state' => $record === null ? 'not_visible' : ($batch === null ? 'deleted' : 'found'), 'import' => $batch === null ? null : $this->imports->details($batch, $request->user())]]);
    }

    public function rows(MobileListRequest $request, string $id): JsonResponse
    {
        $batch = $this->query($request)->where('public_id', $id)->firstOrFail();
        Gate::authorize('view', $batch);
        $page = $batch->rows()->when($request->query('state') === 'invalid', fn ($query) => $query->where('status', DataImportRowStatus::Invalid))->orderBy('row_number')->paginate(25);
        $rows = $page->getCollection()->map(function (DataImportRow $row) use ($batch): array {
            $values = [];
            $source = $row->source_payload;
            foreach ($batch->headers ?? [] as $header) {
                $value = $source[$header] ?? null;
                $values[$header] = is_bool($value) ? ($value ? 'Sim' : 'Não') : Str::limit((string) ($value ?? ''), 160, '…');
            }

            return [
                'row_number' => $row->row_number, 'status' => $row->status->value, 'source_values' => (object) $values,
                'validation_errors' => (object) ($row->validation_errors ?? []),
            ];
        });

        return $request->pageOf($page, array_values($rows->all()));
    }

    public function mapping(MapMobileImportRequest $request, DataImport $dataImport, ValidateDataImport $validate): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $dataImport, $validate): void {
                $locked = $this->query($request)->whereKey($dataImport->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('update', $locked);
                $this->imports->check($locked, $request->validated('expected_version'));
                $validate->execute($locked, $request->mappingProfile());
            });
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['mapping' => $exception->getMessage()]);
        }

        return $this->show($request, $dataImport->public_id);
    }

    public function confirm(MobileVersionRequest $request, string $id, CommitDataImport $commit, CancelDataImport $cancel): JsonResponse
    {
        $batch = $this->query($request)->where('public_id', $id)->firstOrFail();
        Gate::authorize('create', DataImport::class);
        $committing = $request->routeIs('mobile.v1.company.imports.commit');
        $finished = $committing ? DataImportStatus::Completed : DataImportStatus::Cancelled;
        if ($batch->status === $finished) {
            return $this->show($request, $id);
        }
        $guard = function (DataImport $locked) use ($request, $committing): void {
            $this->imports->check($locked, $request->validated('expected_version'));
            Gate::authorize($committing ? 'commit' : 'delete', $locked);
        };
        try {
            if ($committing) {
                $commit->execute($batch, $request->user(), $guard);
            } else {
                $cancel->execute($batch, $request->user(), $guard);
            }
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['import' => $exception->getMessage()]);
        }

        return $this->show($request, $id);
    }
}

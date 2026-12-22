<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileAgtSettings;
use App\Actions\MobileRequests;
use App\Actions\RequestAgtSeries;
use App\Actions\RunAgtConnectionCheck;
use App\Actions\SyncAgtSeries;
use App\AgtConnectionCheckStatus;
use App\AgtEnvironment;
use App\Fiscal\Agt\PreparedTaxpayerAssociation;
use App\Http\Requests\MobileListRequest;
use App\Http\Requests\OperateMobileAgtRequest;
use App\Http\Requests\StoreMobileAgtSeriesRequest;
use App\Http\Requests\StoreMobileTaxpayerAssociationRequest;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\MobileRequestReceipt;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class MobileAgtController
{
    private const string SERIES = 'agt-series';

    public function __construct(private MobileAgtSettings $settings, private MobileRequests $requests) {}

    private function entity(Request $request): LegalEntity
    {
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);
        Gate::authorize('view', $entity);

        return $entity;
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settings->snapshot($this->entity($request), $request->user())]);
    }

    public function series(MobileListRequest $request): JsonResponse
    {
        $entity = $this->entity($request);
        $connection = $this->settings->connection($entity);
        $query = $entity->fiscalSeries()->where('workspace_id', $entity->workspace_id)
            ->where('environment', AgtEnvironment::Homologation)
            ->where('agt_connection_id', $connection->id ?? 0)->with('establishment');
        if ($request->search() !== '') {
            $like = '%'.$request->search().'%';
            $query->where(function ($matching) use ($like): void {
                $matching->whereSearchLike('series_code', $like)->orWhereSearchLike('document_type', $like);
                $matching->orWhereHas('establishment', fn ($place) => $place->whereSearchLike('name', $like));
            });
        }
        $page = $query->orderByDesc('series_year')->orderBy('series_code')->orderBy('id')->paginate(25);

        return $request->pageOf($page, array_values($page->getCollection()->map(fn (FiscalSeries $series): array => [
            'public_id' => $series->public_id,
            'code' => $series->series_code,
            'year' => $series->series_year,
            'document_type_label' => $series->document_type->label(),
            'status_label' => $series->status->label(),
            'establishment' => $series->establishment->name,
            'next_number' => $series->next_number,
            'last_authorized_number' => $series->last_authorized_number,
            'remaining_numbers' => $series->remainingNumbers(),
            'synchronized_at' => $series->synchronized_at->toIso8601String(),
        ])->all()));
    }

    public function associate(StoreMobileTaxpayerAssociationRequest $request, PreparedTaxpayerAssociation $association): JsonResponse
    {
        return DB::transaction(function () use ($request, $association): JsonResponse {
            $entity = LegalEntity::query()->lockForUpdate()->findOrFail($this->entity($request)->id);
            $connection = $this->settings->connection($entity);
            $this->settings->assertCurrent($entity, $request->validated('expected_version'), $connection, $this->settings->office($entity));
            if ($connection !== null || $entity->tax_identification_number !== $request->validated('tax_identification_number')) {
                throw ValidationException::withMessages(['association_confirmed' => 'Actualize a ligação e confirme o NIF antes de continuar.']);
            }
            $association->associate($entity, $request->user());

            return $this->completed(true, 'Acesso de testes associado. Pode verificar a ligação.');
        });
    }

    public function operate(OperateMobileAgtRequest $request, RunAgtConnectionCheck $verify, SyncAgtSeries $sync): JsonResponse
    {
        $entity = $this->entity($request);
        $connection = $this->settings->connection($entity);
        $office = $this->settings->office($entity);
        $syncing = $request->routeIs('mobile.v1.company.agt.sync');
        $this->settings->assertCurrent($entity, $request->validated('expected_version'), $connection, $office);
        $this->settings->requireReady($entity, $request->user(), $connection, $office, $syncing);

        try {
            if ($syncing) {
                $result = $sync->execute($connection, $entity, $office, $request->user());

                return $this->completed($result['successful'], $result['message']);
            }
            $result = $verify->execute($connection, $entity, $request->user());

            return $this->completed($result->status === AgtConnectionCheckStatus::Passed, $result->safe_message);
        } catch (LockTimeoutException) {
            return $this->completed(false, 'Já existe uma consulta em curso. Aguarde e actualize.');
        }
    }

    public function requestSeries(StoreMobileAgtSeriesRequest $request, RequestAgtSeries $action): JsonResponse
    {
        $entity = $this->entity($request);
        /** @var User $user */
        $user = $request->user();
        $connection = $this->settings->connection($entity);
        $office = $this->settings->office($entity);
        $this->settings->assertCurrent($entity, $request->validated('expected_version'), $connection, $office);
        $this->settings->requireReady($entity, $user, $connection, $office);
        $type = $request->documentType();
        $year = $request->seriesYear();
        $receipt = $this->requests->reserve($entity, $user, self::SERIES, $request->validated('client_key'), [$connection->public_id, $type->value, $year]);
        if (! $receipt->wasRecentlyCreated) {
            return $this->report($receipt);
        }

        try {
            $result = $action->execute($connection, $entity, $type, $year, $user);
        } catch (LockTimeoutException) {
            $receipt->update(['successful' => false]);

            return $this->completed(false, 'Já existe um pedido em curso. Consulte as séries antes de voltar a pedir.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->report($receipt);
        }
        // A transport failure may hide a completed request. Keep it uncertain.
        if (! $result->successful && ($result->httpStatus === null || $result->httpStatus >= 500 || $result->resultCode === null)) {
            return $this->report($receipt);
        }
        $receipt->update(['successful' => $result->successful]);

        return $this->completed($result->successful, $result->safeMessage);
    }

    public function recover(Request $request, string $key): JsonResponse
    {
        $entity = $this->entity($request);
        Gate::authorize('testAgtConnection', $entity);

        return $this->report($this->requests->find($entity, $request->user(), self::SERIES, $key));
    }

    private function report(?MobileRequestReceipt $receipt): JsonResponse
    {
        if ($receipt === null) {
            return response()->json(['data' => ['outcome' => 'not_visible']]);
        }
        if ($receipt->successful === null) {
            return response()->json(['data' => [
                'outcome' => 'unknown',
                'message' => 'A resposta não foi confirmada. Sincronize as séries e confirme o resultado antes de fazer outro pedido.',
            ]]);
        }

        return $this->completed($receipt->successful, $receipt->successful
            ? 'Série de testes autorizada. Sincronize as séries para a consultar.'
            : 'A série não foi autorizada neste pedido. Consulte o histórico antes de continuar.');
    }

    private function completed(bool $successful, string $message): JsonResponse
    {
        return response()->json(['data' => ['outcome' => 'completed', 'successful' => $successful, 'message' => $message]]);
    }
}

<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\BillingActionRefused;
use App\Fiscal\Saft\SaftExporter;
use App\Fiscal\Saft\SaftExportSummary;
use App\Fiscal\Saft\SaftValidator;
use App\Http\Requests\ExportSaftRequest;
use App\Models\Establishment;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

final class MobileSaftController
{
    /** @return array{LegalEntity,CarbonImmutable,CarbonImmutable,Establishment|null} */
    private function scope(ExportSaftRequest $request): array
    {
        $entity = $request->attributes->get('currentLegalEntity');
        abort_unless($entity instanceof LegalEntity, 404);
        $place = $request->validated('establishment');

        return [
            $entity,
            CarbonImmutable::parse($request->validated('from'))->startOfDay(),
            CarbonImmutable::parse($request->validated('to'))->endOfDay(),
            $place === null ? null : $entity->establishments()->where('public_id', $place)->firstOrFail(),
        ];
    }

    public function show(ExportSaftRequest $request, SaftExportSummary $summary): JsonResponse
    {
        [$entity,$from,$to,$place] = $this->scope($request);
        $data = $summary->for($entity, $from, $to, $place, $request->fiscalEnvironment());
        $data['readiness'] = array_map(function (array $check): array {
            if (! $check['ready'] && $check['key'] === 'producer') {
                $check['detail'] = 'O apoio Facturac precisa de confirmar o NIF do produtor do software.';
            }

            return $check;
        }, $data['readiness']);

        return response()->json(['data' => [
            'workspace_public_id' => $entity->workspace->public_id,
            'company_name' => $entity->legal_name,
            'schema_version' => (string) config('fiscal.saft.version'),
            'scope' => 'Facturação',
            'as_of' => now('Africa/Luanda')->toIso8601String(),
            'summary' => $data,
        ]]);
    }

    public function file(ExportSaftRequest $request, SaftExporter $exporter, SaftValidator $validator): Response|JsonResponse
    {
        [$entity,$from,$to,$place] = $this->scope($request);
        try {
            $xml = $exporter->export($entity, $from, $to, $place, $request->fiscalEnvironment());
            if (strlen($xml) > 20 * 1024 * 1024) {
                return response()->json(['error' => ['code' => 'EXPORT_TOO_LARGE', 'message' => 'Reduza o período ou escolha um estabelecimento para descarregar o ficheiro.']], 413);
            }
            $validator->assertValid($xml);
        } catch (BillingActionRefused $refusal) {
            return response()->json(['error' => ['code' => 'SAFT_BLOCKED', 'message' => $refusal->getMessage()]], 409);
        } catch (RuntimeException $failure) {
            report($failure);

            return response()->json(['error' => ['code' => 'SAFT_VALIDATION', 'message' => 'O ficheiro não passou na validação. Reveja as verificações do período.']], 409);
        }
        activity('fiscal')->causedBy($request->user())->performedOn($entity)
            ->withProperties(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'environment' => $request->fiscalEnvironment()->value, 'establishment_public_id' => $place?->public_id, 'sha256' => hash('sha256', $xml)])
            ->log('saft exported');

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$exporter->filename($entity, $from, $to, $place, $request->fiscalEnvironment()).'"',
        ]);
    }
}

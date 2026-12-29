<?php

namespace App\Http\Controllers;

use App\Fiscal\Documents\AgtStatusPresentation;
use App\Fiscal\Documents\CurrentAgtState;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Search is restricted to the active company. Never expose private expense
 * notes or material used to approve the original AGT query.
 */
class GlobalSearchController extends Controller
{
    private const int DOCUMENT_LIMIT = 6;

    private const int CUSTOMER_LIMIT = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $legalEntity = $this->legalEntity($request);
        $user = $request->user();

        if (! $legalEntity instanceof LegalEntity || $user === null) {
            return response()->json(['documents' => [], 'customers' => [], 'suppliers' => [], 'expenses' => []]);
        }

        $purchases = $user->can('viewPurchases', $legalEntity);
        $pattern = '%'.addcslashes(trim($validated['q']), '%_\\').'%';

        return response()->json([
            'documents' => $user->can('viewAny', FiscalDocument::class)
                ? $this->documents($legalEntity, $pattern)
                : [],
            'customers' => $user->can('viewAny', Customer::class)
                ? $this->customers($legalEntity, $pattern)
                : [],
            'suppliers' => $purchases ? $this->suppliers($legalEntity, $pattern) : [],
            'expenses' => $purchases ? $this->expenses($legalEntity, $pattern) : [],
        ]);
    }

    /**
     * @return list<array{
     *     public_id: string,
     *     document_no: string|null,
     *     document_type_label: string,
     *     document_date: string,
     *     customer_name: string|null,
     *     gross_total_minor: int,
     *     currency_code: string,
     *     workflow_status: string,
     *     workflow_label: string
     * }>
     */
    private function documents(LegalEntity $legalEntity, string $pattern): array
    {
        return array_values(FiscalDocument::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where(function ($matching) use ($pattern): void {
                $matching
                    ->whereSearchLike('document_no', $pattern)
                    ->orWhereSearchLike('customer_name', $pattern)
                    ->orWhereSearchLike('customer_tax_identification_number', $pattern);
            })
            ->with(['submissions' => fn ($query) => $query->latest('id')->select(['id', 'fiscal_document_id', 'status', 'qualified_projection', 'reducer_version'])])
            ->latest('document_date')
            ->latest('id')
            ->limit(self::DOCUMENT_LIMIT)
            ->get()
            ->map(function (FiscalDocument $document): array {
                $submission = $document->submissions->first();

                return [
                    'public_id' => $document->public_id,
                    'document_no' => $document->document_no,
                    'document_type_label' => $document->document_type->label(),
                    'document_date' => $document->document_date->toDateString(),
                    'customer_name' => $document->customer_name,
                    'gross_total_minor' => $document->gross_total_minor,
                    'currency_code' => $document->currency_code,
                    'workflow_status' => CurrentAgtState::status($document)->value,
                    'workflow_label' => AgtStatusPresentation::label($document, CarbonImmutable::now()),
                ];
            })
            ->all());
    }

    /**
     * @return list<array{public_id: string, name: string, tax_identification_number: string|null, is_active: bool}>
     */
    private function customers(LegalEntity $legalEntity, string $pattern): array
    {
        return array_values($legalEntity->customers()
            ->where(function ($matching) use ($pattern): void {
                $matching
                    ->whereSearchLike('name', $pattern)
                    ->orWhereSearchLike('tax_identification_number', $pattern)
                    ->orWhereSearchLike('email', $pattern);
            })
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit(self::CUSTOMER_LIMIT)
            ->get(['id', 'public_id', 'name', 'tax_identification_number', 'is_active'])
            ->map(fn (Customer $customer): array => [
                'public_id' => $customer->public_id,
                'name' => $customer->name,
                'tax_identification_number' => $customer->tax_identification_number,
                'is_active' => $customer->is_active,
            ])
            ->all());
    }

    /** @return list<array{id: string, name: string|null, nif: string}> */
    private function suppliers(LegalEntity $company, string $pattern): array
    {
        return array_values($company->suppliers()->where('workspace_id', $company->workspace_id)
            ->where(function ($query) use ($pattern): void {
                $query->whereSearchLike('name', $pattern)->orWhereSearchLike('tax_identification_number', $pattern);
            })
            ->orderBy('name')->orderBy('id')->limit(self::CUSTOMER_LIMIT)
            ->get(['public_id', 'name', 'tax_identification_number'])
            ->map(fn (Supplier $supplier): array => [
                'id' => $supplier->public_id, 'name' => $supplier->name, 'nif' => $supplier->tax_identification_number,
            ])->all());
    }

    /** @return list<array{id:string, number:string, type:string, date:string, supplier:string, gross:int, currency:string}> */
    private function expenses(LegalEntity $company, string $pattern): array
    {
        return array_values($company->expenses()->where('workspace_id', $company->workspace_id)
            ->where(function ($query) use ($pattern): void {
                $query->whereSearchLike('document_no', $pattern)->orWhereSearchLike('document_key', $pattern);
            })
            ->with('supplier:id,name,tax_identification_number')
            ->latest('document_date')->latest('id')->limit(self::DOCUMENT_LIMIT)
            ->get(['public_id', 'document_no', 'document_type', 'document_date', 'supplier_id', 'gross_total_minor', 'currency_code'])
            ->map(fn (Expense $expense): array => [
                'id' => $expense->public_id, 'number' => $expense->document_no, 'type' => $expense->document_type,
                'date' => $expense->document_date->toDateString(),
                'supplier' => $expense->supplier->name ?? 'NIF '.$expense->supplier->tax_identification_number,
                'gross' => $expense->gross_total_minor, 'currency' => $expense->currency_code,
            ])->all());
    }

    private function legalEntity(Request $request): ?LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');

        if (! $workspace instanceof Workspace) {
            return null;
        }

        return $workspace->legalEntities()->oldest('id')->first();
    }
}

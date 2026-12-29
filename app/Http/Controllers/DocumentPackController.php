<?php

namespace App\Http\Controllers;

use App\Billing\DocumentPackSalesWorkbook;
use App\Billing\SalesComparison;
use App\Http\Controllers\Concerns\DownloadsBillingWorkbooks;
use App\Http\Requests\FilterBillingSalesRequest;
use App\Http\Requests\StoreDocumentPackRequest;
use App\Models\DocumentPack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DocumentPackController extends Controller
{
    use DownloadsBillingWorkbooks;

    public function index(FilterBillingSalesRequest $request): Response
    {
        $sales = $request->packSales();
        $packs = DocumentPack::query()->withExists('charges')->orderBy('quantity')->orderBy('amount_minor')->get();
        $totals = $sales->totals($packs);

        return Inertia::render('Support/DocumentPacks', [
            'filters' => $sales->filters(),
            'recentPeriod' => SalesComparison::lastThirtyDays($sales->to),
            'comparison' => $sales->comparison($packs, $totals),
            'trend' => $sales->trend(array_keys($totals)),
            'maximumAmountMinor' => DocumentPack::maximumAmountMinor(),
            'packs' => $packs->map(fn (DocumentPack $pack): array => [
                ...$pack->offer(),
                ...$totals[$pack->id],
                'is_active' => $pack->is_active,
                'can_delete' => ! $pack->charges_exists,
            ]),
        ]);
    }

    public function sales(FilterBillingSalesRequest $request, DocumentPack $pack): Response
    {
        Inertia::encryptHistory();
        $sales = $request->packSales();
        $totals = $sales->totals([$pack]);

        return Inertia::render('Support/DocumentPackSales', [
            'filters' => $sales->filters(),
            'recentPeriod' => SalesComparison::lastThirtyDays($sales->to),
            'comparison' => fn () => $sales->comparison([$pack], $totals),
            'trend' => fn () => $sales->trend([$pack->id]),
            'pack' => [...$pack->offer(), ...$totals[$pack->id], 'is_active' => $pack->is_active],
            'companies' => fn () => $sales->companies($pack, $totals[$pack->id]['companies_count'], $request->buyer()),
        ]);
    }

    public function exportSales(FilterBillingSalesRequest $request, DocumentPackSalesWorkbook $workbook, ?DocumentPack $pack = null): BinaryFileResponse
    {
        $sales = $request->packSales();
        $packs = $pack ? [$pack] : DocumentPack::query()->orderBy('quantity')->orderBy('amount_minor')->get()->all();
        $filename = 'vendas-pacotes-'.($pack->public_id ?? 'todos').'-'.($sales->from ?? 'inicio').'-'.($sales->to ?? 'hoje').'.xlsx';

        return $this->downloadWorkbook(
            $request, $workbook->build($sales, $packs), $filename,
            'document pack sales exported to Excel', ['pack' => $pack?->public_id],
        );
    }

    public function store(StoreDocumentPackRequest $request): RedirectResponse
    {
        DocumentPack::query()->create($request->packData());

        return back()->with('success', 'Pacote de documentos criado.');
    }

    public function update(StoreDocumentPackRequest $request, DocumentPack $pack): RedirectResponse
    {
        DB::transaction(function () use ($request, $pack): void {
            $pack->refreshForUpdate();
            if ($pack->revision !== $request->integer('revision')) {
                throw ValidationException::withMessages([
                    'revision' => 'Este pacote foi alterado por outra pessoa. Actualize a página antes de editar.',
                ]);
            }

            $pack->update($request->packData());
        });

        return back()->with('success', 'Pacote de documentos actualizado.');
    }

    public function destroy(DocumentPack $pack): RedirectResponse
    {
        return DB::transaction(function () use ($pack): RedirectResponse {
            $pack->refreshForUpdate();
            if ($pack->charges()->exists()) {
                return back()->with('error', 'Este pacote já tem cobranças. Desactive-o para deixar de o vender.');
            }

            $pack->delete();

            return back()->with('success', 'Pacote de documentos apagado.');
        });
    }
}

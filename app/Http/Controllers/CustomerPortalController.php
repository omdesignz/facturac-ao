<?php

namespace App\Http\Controllers;

use App\Actions\ReceivePortalSubmission;
use App\Analytics\CustomerPortalAccount;
use App\Fiscal\Documents\CustomerStatementPdf;
use App\Fiscal\Documents\FiscalDocumentPdf;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Fiscal\Documents\QuotePdf;
use App\Http\Requests\EnterPortalRequest;
use App\Http\Requests\PortalAccountRequest;
use App\Http\Requests\PortalQuoteRequest;
use App\Http\Requests\SubmitPortalMessageRequest;
use App\Support\CustomerPortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use Inertia\Inertia;
use Inertia\Response;

class CustomerPortalController extends Controller
{
    public function __construct(private readonly CustomerPortalAccess $access, private readonly CustomerPortalAccount $account) {}

    public function show(?string $grant = null): Response
    {
        return Inertia::render('Customers/Portal', ['grant' => $grant]);
    }

    public function enter(EnterPortalRequest $request): JsonResponse
    {
        $grant = $this->access->enter($request);

        return response()->json(['id' => $grant->public_id]);
    }

    public function account(PortalAccountRequest $request, string $grant): JsonResponse
    {
        $access = $this->access->check($request, $grant);

        return response()->json([...$this->account->page($access, $request), 'seconds' => $this->access->remaining($request)]);
    }

    public function logout(Request $request, string $grant): JsonResponse
    {
        $this->access->leave($request, $grant);

        return response()->json(['closed' => true]);
    }

    public function document(Request $request, string $grant, string $document, FiscalDocumentPrints $prints, FiscalDocumentPdf $pdf): FileResponse
    {
        $customer = $this->access->check($request, $grant)->customer;
        $doc = $this->account->visible($customer)->where('public_id', $document)->firstOrFail();

        return $this->download($prints->pdf($doc), $pdf->filename($doc));
    }

    public function statement(Request $request, string $grant, string $currency, CustomerStatementPdf $pdf): FileResponse
    {
        $customer = $this->access->check($request, $grant)->customer;
        $bytes = $this->account->statement($customer, $currency, $pdf);

        return $this->download($bytes, 'Extracto-'.$currency.'-'.now('Africa/Luanda')->toDateString().'.pdf');
    }

    public function quote(Request $request, string $grant, string $quote, QuotePdf $pdf): FileResponse
    {
        $customer = $this->access->check($request, $grant)->customer;
        $proposal = $this->account->quotes($customer)->where('public_id', $quote)->firstOrFail();

        return $this->download($pdf->render($proposal), $pdf->filename($proposal));
    }

    public function submit(SubmitPortalMessageRequest $request, string $grant, string $document, ReceivePortalSubmission $receive): JsonResponse
    {
        $receive->message($request, $grant, $document);

        return response()->json(['received' => true]);
    }

    public function answer(PortalQuoteRequest $request, string $grant, string $quote, ReceivePortalSubmission $receive): JsonResponse
    {
        $receive->answer($request, $grant, $quote);

        return response()->json(['received' => true]);
    }

    private function download(string $bytes, string $name): FileResponse
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^a-zA-Z0-9._-]/', '-', $name).'"',
        ]);
    }
}

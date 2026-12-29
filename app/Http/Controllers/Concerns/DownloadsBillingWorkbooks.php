<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Requests\FilterBillingSalesRequest;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

trait DownloadsBillingWorkbooks
{
    /** @param array{pack?: ?string} $properties */
    private function downloadWorkbook(
        FilterBillingSalesRequest $request,
        Spreadsheet $book,
        string $filename,
        string $description,
        array $properties = [],
    ): BinaryFileResponse {
        $path = tempnam(sys_get_temp_dir(), 'facturac-billing-');
        abort_if($path === false, 500);

        try {
            (new Xlsx($book))->setIncludeCharts(true)->save($path);
            activity('report')->causedBy($request->user())
                ->withProperties([
                    'from' => $request->validated('from'), 'to' => $request->validated('to'),
                    ...$properties, 'sha256' => hash_file('sha256', $path),
                ])->log($description);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        } finally {
            $book->disconnectWorksheets();
        }
    }
}

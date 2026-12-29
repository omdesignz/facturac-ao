<?php

namespace App\Http\Controllers;

use App\Analytics\MonthEndPackage;
use App\Analytics\MonthEndReport;
use App\Http\Requests\MonthEndRequest;
use App\Http\Requests\ReviewMonthRequest;
use App\Models\MonthlyReview;
use App\Support\FinanceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as FileResponse;

class MonthEndController extends Controller
{
    public function __construct(private readonly MonthEndReport $report) {}

    public function index(MonthEndRequest $request): Response
    {
        $company = FinanceAccess::company($request);
        $month = $request->validated('month') ?? now('Africa/Luanda')->format('Y-m');
        $summary = $this->report->snapshot($company, $month)['summary'];
        Inertia::encryptHistory();

        return Inertia::render('Analytics/MonthEnd', ['report' => $summary, 'canConsult' => $request->user()->can('manageAgtConnection', $company)]);
    }

    public function review(ReviewMonthRequest $request): RedirectResponse
    {
        $company = FinanceAccess::company($request);
        $month = $request->validated('month');
        $complete = $request->boolean('complete');
        DB::transaction(function () use ($request, $company, $month, $complete): void {
            $locked = $company->newQuery()->where('workspace_id', $company->workspace_id)->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $summary = $this->report->snapshot($locked, $month)['summary'];
            if ($summary['fingerprint'] !== $request->validated('fingerprint') || $summary['revision'] !== $request->integer('revision')) {
                throw ValidationException::withMessages(['revision' => 'Os registos ou a revisão mudaram. Actualize o mês e volte a conferir.']);
            }
            $checks = $request->validated('checks');
            if ($complete) {
                foreach ($summary['checks'] as $step) {
                    if ($step['manual'] ? ! in_array($step['key'], $checks, true) : ! $step['done']) {
                        throw ValidationException::withMessages(['checks' => 'Resolva todos os passos antes de concluir a revisão.']);
                    }
                }
            }
            $record = MonthlyReview::query()->updateOrCreate([
                'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id, 'month' => $month,
            ], ['fingerprint' => $summary['fingerprint'], 'revision' => $summary['revision'] + 1, 'checks' => $checks,
                'reviewed_by' => $request->user()->id, 'completed_at' => $complete ? now() : null]);
            activity()->performedOn($record)->causedBy($request->user())->event($complete ? 'month.completed' : 'month.reviewed')
                ->withProperties(['workspace_id' => $company->workspace_id, 'month' => $month, 'revision' => $record->revision])
                ->log('Revisão mensal actualizada');
        });

        return back()->with('success', $complete ? 'Revisão concluída.' : 'Progresso guardado.');
    }

    public function download(MonthEndRequest $request, string $format, MonthEndPackage $package): FileResponse
    {
        $company = FinanceAccess::company($request);
        $month = $request->validated('month') ?? now('Africa/Luanda')->format('Y-m');
        $snapshot = $this->report->snapshot($company, $month);
        if ($request->has('fingerprint') && $snapshot['summary']['fingerprint'] !== $request->validated('fingerprint')) {
            throw ValidationException::withMessages(['export' => 'Os valores mudaram. Actualize o relatório antes de exportar.']);
        }
        $file = $format === 'xlsx' ? $package->excel($company, $snapshot) :
            $package->archive($company, $snapshot, $request->boolean('proofs'), $request->boolean('saft'));
        activity()->performedOn($company)->causedBy($request->user())->event('month.exported')
            ->withProperties(['workspace_id' => $company->workspace_id, 'month' => $month, 'format' => $format,
                'proofs' => $format === 'zip' && $request->boolean('proofs'), 'saft' => $format === 'zip' && $request->boolean('saft')])
            ->log('Relatório mensal preparado');

        return $file;
    }
}

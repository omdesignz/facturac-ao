<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompanyDirectoryRequest;
use App\Http\Requests\ReviewTestAccountRequest;
use App\LegalEntityStatus;
use App\Models\Workspace;
use App\Support\CompanyDirectory;
use App\Support\CompanyDirectoryWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportCompanyController extends Controller
{
    public function index(CompanyDirectoryRequest $request, CompanyDirectory $directory): Response
    {
        $summaryOnly = $request->boolean('resumo');
        $filters = $request->filters();
        Inertia::encryptHistory();

        return Inertia::render('Support/Companies', [
            'counts' => $directory->counts(),
            'companies' => $summaryOnly ? null : $directory->results($filters)
                ->paginate(25)->appends($filters)->through($directory->present(...)),
            'filters' => $summaryOnly ? [] : $filters,
            'statuses' => [
                ['value' => 'pending', 'label' => 'Perfil por preencher'],
                ...array_map(fn (LegalEntityStatus $state): array => [
                    'value' => $state->value, 'label' => $state->label(),
                ], LegalEntityStatus::cases()),
            ],
        ]);
    }

    public function exportExcel(CompanyDirectoryRequest $request, CompanyDirectory $directory, CompanyDirectoryWorkbook $workbook): StreamedResponse
    {
        $filters = $request->filters();

        return $workbook->download(
            $directory->results($filters)->cursor()->map($directory->present(...)),
            count(array_filter($filters, fn (string $value): bool => $value !== '')) > 0,
        );
    }

    public function review(ReviewTestAccountRequest $request, Workspace $workspace): RedirectResponse
    {
        $decision = $request->validated('decision');

        DB::transaction(function () use ($request, $workspace, $decision): void {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $previous = match ($locked->is_test_account) {
                true => 'test',
                false => 'regular',
                null => 'unreviewed',
            };
            if ($previous === $decision) {
                return;
            }
            if ($previous !== $request->validated('expected')) {
                throw ValidationException::withMessages(['review' => 'Outra pessoa já reviu esta conta. Confira a classificação actual.']);
            }

            DB::table('workspaces')->where('id', $locked->id)->update([
                'is_test_account' => $decision === 'unreviewed' ? null : $decision === 'test',
            ]);
            activity('support')->performedOn($locked)->causedBy($request->user())
                ->withProperties(['from' => $previous, 'to' => $decision])->log('support.companies.reviewed');
        });

        return back()->with('success', match ($decision) {
            'test' => 'Conta marcada como teste.',
            'regular' => 'Conta identificada como real.',
            default => 'Classificação removida. A conta volta à análise automática.',
        });
    }
}

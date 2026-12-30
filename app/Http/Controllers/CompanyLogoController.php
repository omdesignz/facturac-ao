<?php

namespace App\Http\Controllers;

use App\Fiscal\Documents\CompanyLogoPreview;
use App\Fiscal\Documents\DocumentPrintStyles;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Http\Requests\CompanyLogoRequest;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CompanyLogoController extends Controller
{
    public const DIRECTORY = 'logos';

    public function __construct(private FiscalDocumentPrints $prints, private DocumentPrintStyles $styles) {}

    public function store(CompanyLogoRequest $request): RedirectResponse
    {
        $company = $this->legalEntity($request);
        Gate::authorize('updateLogo', $company);

        $path = $request->file('logo')->store(self::DIRECTORY, (string) config('filesystems.private_disk', 'local'));
        if (! is_string($path)) {
            return back()->withErrors(['logo' => 'Não foi possível guardar o logótipo. Tente novamente.']);
        }

        try {
            $this->replace($request, $company, $path);
        } catch (Throwable $error) {
            $this->discard($path);
            throw $error;
        }

        return back()->with('success', 'Logótipo actualizado para os próximos documentos.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->replace($request, $this->legalEntity($request), null);

        return back()->with('success', 'Os próximos documentos vão mostrar apenas o nome da empresa.');
    }

    public function show(Request $request): StreamedResponse
    {
        $company = $this->legalEntity($request);
        Gate::authorize('view', $company);

        $disk = Storage::disk((string) config('filesystems.private_disk', 'local'));
        abort_if($company->logo_path === null || ! $disk->exists($company->logo_path), 404);

        return $disk->response($company->logo_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The selected image stays in the browser until the user chooses to save it. */
    public function preview(Request $request, string $kind, CompanyLogoPreview $preview): Response
    {
        $company = $this->legalEntity($request);
        Gate::authorize('updateLogo', $company);

        return response($preview->render($company, $kind), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="amostra-'.$kind.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function replace(Request $request, LegalEntity $company, ?string $path): void
    {
        DB::transaction(function () use ($company, $request, $path): void {
            $locked = LegalEntity::query()->where('workspace_id', $company->workspace_id)
                ->whereKey($company->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('updateLogo', $locked);

            $previous = $locked->logo_path;
            if ($previous === $path) {
                return;
            }

            $this->styles->preserveExisting($locked);
            $locked->forceFill(['logo_path' => $path])->save();

            activity('legal-entity')
                ->causedBy($request->user())
                ->performedOn($locked)
                ->log($path ? 'company logo updated' : 'company logo removed');

            if ($previous && ! $this->prints->logoInUse($locked, $previous) && ! $this->styles->usesLogo($locked, $previous)) {
                DB::afterCommit(fn () => $this->discard($previous));
            }
        }, 3);
    }

    private function discard(string $path): void
    {
        rescue(fn () => Storage::disk((string) config('filesystems.private_disk', 'local'))->delete($path));
    }

    private function legalEntity(Request $request): LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');
        abort_unless($workspace instanceof Workspace, 404);

        return $workspace->legalEntities()->oldest('id')->firstOrFail();
    }
}

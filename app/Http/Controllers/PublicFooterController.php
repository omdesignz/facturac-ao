<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePublicFooterRequest;
use App\Support\PublicFooter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PublicFooterController extends Controller
{
    public function __construct(private PublicFooter $footer) {}

    public function share(): InertiaResponse
    {
        return Inertia::render('ShareStudio', [
            'payments' => $this->footer->published()['payments'],
        ]);
    }

    public function update(UpdatePublicFooterRequest $request): RedirectResponse
    {
        $this->footer->save($request->validated(), $request->user());

        return back()->with('success', 'Rodapé actualizado.');
    }

    public function show(string $image): Response
    {
        return $this->png($this->footer->image($image));
    }

    public function preview(string $image): Response
    {
        return $this->png($this->footer->image($image, includeHidden: true));
    }

    private function png(string $bytes): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

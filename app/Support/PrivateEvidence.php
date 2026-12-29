<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class PrivateEvidence
{
    /** @return list<string> */
    public static function rules(): array
    {
        return ['bail', 'required', 'file', 'max:5120', 'extensions:pdf,png,jpg,jpeg', 'mimetypes:application/pdf,image/jpeg,image/png'];
    }

    /** @return array{path:string,extension:string,bytes:int,digest:string} */
    public function put(int $workspace, int $company, UploadedFile $file): array
    {
        $contents = $file->get();
        if (! is_string($contents)) {
            throw ValidationException::withMessages(['file' => 'Não foi possível ler o ficheiro.']);
        }
        $extension = match (true) {
            str_starts_with($contents, '%PDF-') && str_contains(substr($contents, -2048), '%%EOF') => 'pdf',
            str_starts_with($contents, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($contents, "\x89PNG\r\n\x1A\n") => 'png',
            default => '',
        };
        $declared = strtolower($file->getClientOriginalExtension());
        if ($extension === '' || $extension !== ($declared === 'jpeg' ? 'jpg' : $declared)
            || strlen($contents) > 5242880 || ($extension !== 'pdf' && ! @getimagesizefromstring($contents))) {
            throw ValidationException::withMessages(['file' => 'Escolha um PDF, JPG ou PNG válido até 5 MB.']);
        }

        $path = "evidence/{$workspace}/{$company}/".Str::ulid();
        $bytes = Crypt::encryptString($path."\n".$contents);
        if (! Storage::disk((string) config('filesystems.private_disk'))->put($path, $bytes, 'private')) {
            throw ValidationException::withMessages(['file' => 'O ficheiro não ficou guardado. Volte a tentar.']);
        }

        return ['path' => $path, 'extension' => $extension, 'bytes' => strlen($contents), 'digest' => hash('sha256', $contents)];
    }

    public function discard(string $path): void
    {
        Storage::disk((string) config('filesystems.private_disk'))->delete($path);
    }

    public function read(int $workspace, int $company, string $path): string
    {
        abort_unless(preg_match("~\\Aevidence/{$workspace}/{$company}/[0-9A-HJKMNP-TV-Z]{26}\\z~i", $path) === 1, 404);
        $bytes = Storage::disk((string) config('filesystems.private_disk'))->get($path);
        abort_unless(is_string($bytes), 404);
        $value = Crypt::decryptString($bytes);
        abort_unless(str_starts_with($value, $path."\n"), 404);

        return substr($value, strlen($path) + 1);
    }

    public function download(int $workspace, int $company, string $path, string $id, string $extension): Response
    {
        abort_unless(Str::isUlid($id) && in_array($extension, ['pdf', 'jpg', 'png'], true), 404);

        return response($this->read($workspace, $company, $path), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="comprovativo-'.$id.'.'.$extension.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}

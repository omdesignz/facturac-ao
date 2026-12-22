<?php

namespace App\Actions;

use App\DataImportStatus;
use App\Http\Requests\StoreMobileImportRequest;
use App\Imports\ImportSchema;
use App\Models\DataImport;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\MobileRevision;
use DomainException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class MobileImports
{
    public function __construct(private MobileRevision $revision, private MobileRequests $requests, private StageDataImport $stage, private ImportSchema $schema) {}

    public function upload(LegalEntity $entity, User $user, StoreMobileImportRequest $request): string
    {
        $file = $request->importFile();
        $real = $file->getRealPath();
        $hash = is_string($real) ? hash_file('sha256', $real) : false;
        if (! is_string($hash) || ! hash_equals($hash, $request->validated('file_sha256'))) {
            throw ValidationException::withMessages(['file' => 'O ficheiro mudou. Seleccione de novo o documento que pretende importar.']);
        }
        $type = $request->importType();
        $source = $request->importSource();
        $disk = (string) config('filesystems.private_disk', 'local');
        $stored = null;
        try {
            return $this->requests->create($entity, $user, 'data-import', $request->validated('client_key'), [$hash, $type->value, $source->value], function () use ($file, $entity, $hash, $type, $source, $user, $disk, &$stored): string {
                $stored = $file->store('imports/'.$entity->workspace->public_id.'/'.$entity->public_id, $disk);
                if (! is_string($stored)) {
                    throw new DomainException('Não foi possível guardar o ficheiro em armazenamento privado.');
                }
                $name = preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'importacao';
                $batch = DataImport::query()->create([
                    'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'uploaded_by_user_id' => $user->id,
                    'type' => $type, 'source' => $source, 'status' => DataImportStatus::AwaitingMapping,
                    'original_name' => Str::limit($name, 255, ''), 'storage_disk' => $disk, 'storage_path' => $stored,
                    'file_extension' => mb_strtolower($file->getClientOriginalExtension()), 'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'file_size' => max(0, (int) $file->getSize()), 'sha256' => $hash,
                ]);
                $this->stage->execute($batch);

                return $batch->public_id;
            });
        } catch (Throwable $exception) {
            if (is_string($stored)) {
                Storage::disk($disk)->delete($stored);
            }
            if ($exception instanceof DomainException) {
                throw ValidationException::withMessages(['file' => $exception->getMessage()]);
            }
            throw $exception;
        }
    }

    private function version(DataImport $batch): string
    {
        return $this->revision->for('import', [$batch->public_id, $batch->sha256, $batch->status->value, $batch->column_mapping, $batch->total_rows, $batch->valid_rows, $batch->invalid_rows, $batch->imported_rows, $batch->validated_at?->toIso8601String()]);
    }

    public function check(DataImport $batch, string $expected): void
    {
        if (! hash_equals($this->version($batch), $expected)) {
            throw new HttpResponseException(response()->json(['error' => ['code' => 'IMPORT_CHANGED', 'message' => 'A importação mudou. Confirme as colunas e as linhas da versão actual.']], 409));
        }
    }

    /** @return array<string,mixed> */
    public function details(DataImport $batch, User $user, bool $detail = true): array
    {
        $processing = $batch->status === DataImportStatus::Importing;
        $summary = [
            ...$batch->only(['public_id', 'original_name', 'file_size', 'total_rows', 'valid_rows', 'invalid_rows', 'imported_rows', 'created_rows', 'updated_rows']),
            'type' => $batch->type->value, 'type_label' => $batch->type->label(),
            'source' => $batch->source->value, 'source_label' => $batch->source->label(),
            'status' => $batch->status->value, 'status_label' => $batch->status->label(),
            'processing' => $processing, 'uploaded_by' => $batch->uploader?->name, 'created_at' => $batch->created_at?->toIso8601String(),
        ];
        if (! $detail) {
            return $summary;
        }
        $manager = $user->can('create', DataImport::class);
        $mfa = $user->hasEnabledTwoFactorAuthentication();

        return $summary + [
            'headers' => $batch->headers ?? [], 'mapping' => (object) array_map(fn ($v): string => (string) $v, $batch->column_mapping ?? []),
            'fields' => $this->schema->fields($batch->type),
            'file_sha256' => $batch->sha256,
            'version' => $this->version($batch), 'failure_message' => $batch->failure_message,
            'mfa_enabled' => $mfa, 'can_manage' => $manager,
            'permissions' => [
                'mapping' => $manager && $user->can('update', $batch),
                'commit' => $manager && $mfa && $batch->status === DataImportStatus::Ready && $batch->valid_rows > 0 && $batch->invalid_rows === 0 && $user->can('commit', $batch),
                'cancel' => $manager && $mfa && $user->can('delete', $batch),
            ],
        ];
    }
}

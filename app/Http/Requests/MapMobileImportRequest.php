<?php

namespace App\Http\Requests;

use App\Models\DataImport;
use App\Models\LegalEntity;
use Illuminate\Contracts\Validation\ValidationRule;

final class MapMobileImportRequest extends UpdateDataImportMappingRequest
{
    public function authorize(): bool
    {
        $entity = $this->attributes->get('currentLegalEntity');
        $import = $this->route('dataImport');
        abort_unless($entity instanceof LegalEntity && $import instanceof DataImport && $import->legal_entity_id === $entity->id, 404);

        return parent::authorize();
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [...parent::rules(), 'expected_version' => ['required', 'string', 'size:64']];
    }
}

<?php

namespace App\Models;

use Database\Factories\MobileRequestReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An opaque request fingerprint, a reference and an outcome. No payloads or credentials.
 *
 * @property int $id
 * @property string $input_version
 * @property string|null $record_public_id
 * @property bool|null $successful
 */
#[Fillable(['workspace_id', 'legal_entity_id', 'created_by_user_id', 'operation', 'client_key', 'input_version', 'record_public_id', 'successful'])]
final class MobileRequestReceipt extends Model
{
    /** @use HasFactory<MobileRequestReceiptFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['successful' => 'boolean'];
    }
}

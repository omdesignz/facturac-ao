<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PortalSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by
 * @property-read Customer $customer
 */
#[Fillable(['workspace_id', 'legal_entity_id', 'customer_id', 'portal_grant_id', 'request_id', 'kind', 'target', 'reference', 'message', 'path', 'extension', 'bytes', 'digest'])]
#[Hidden(['reference', 'message', 'path', 'digest', 'request_id'])]
class PortalSubmission extends Model
{
    public const array LABELS = [
        'proof' => 'Comprovativo de pagamento', 'correction' => 'Pedido de correcção',
        'accepted' => 'Orçamento aceite', 'rejected' => 'Orçamento recusado',
    ];

    /** @use HasFactory<PortalSubmissionFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<Customer,$this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['reference' => 'encrypted', 'message' => 'encrypted', 'reviewed_at' => 'immutable_datetime', 'bytes' => 'integer'];
    }
}

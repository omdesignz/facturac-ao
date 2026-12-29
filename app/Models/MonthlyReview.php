<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MonthlyReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable|null $completed_at
 * @property list<string> $checks
 */
#[Fillable(['workspace_id', 'legal_entity_id', 'month', 'fingerprint', 'checks', 'revision', 'reviewed_by', 'completed_at'])]
class MonthlyReview extends Model
{
    /** @use HasFactory<MonthlyReviewFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['checks' => 'array', 'revision' => 'integer', 'completed_at' => 'immutable_datetime'];
    }
}

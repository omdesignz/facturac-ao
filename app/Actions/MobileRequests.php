<?php

namespace App\Actions;

use App\Models\LegalEntity;
use App\Models\MobileRequestReceipt;
use App\Models\User;
use App\Support\MobileRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class MobileRequests
{
    public function __construct(private MobileRevision $revision) {}

    /** @return array<string,int|string> */
    private function scope(LegalEntity $entity, User $user, string $operation, string $key): array
    {
        return [
            'workspace_id' => $entity->workspace_id,
            'legal_entity_id' => $entity->id,
            'created_by_user_id' => $user->id,
            'operation' => $operation,
            'client_key' => strtolower($key),
        ];
    }

    public function find(LegalEntity $entity, User $user, string $operation, string $key): ?MobileRequestReceipt
    {
        return MobileRequestReceipt::query()->where($this->scope($entity, $user, $operation, $key))->first();
    }

    /**
     * Reserve before an external call. A missing outcome after a crash must never dispatch it again.
     *
     * @param  array<mixed>  $input
     */
    public function reserve(LegalEntity $entity, User $user, string $operation, string $key, array $input): MobileRequestReceipt
    {
        $scope = $this->scope($entity, $user, $operation, $key);
        $version = $this->revision->for('request', [$scope, $input]);
        $receipt = MobileRequestReceipt::query()->firstOrCreate($scope, ['input_version' => $version]);
        if (! hash_equals($receipt->input_version, $version)) {
            throw ValidationException::withMessages(['client_key' => 'Este pedido já foi usado com outros dados. Confirme o resultado anterior.']);
        }

        return $receipt;
    }

    /**
     * For local writes, commit the record and its reference together. A deleted record stays deleted.
     *
     * @param  array<mixed>  $input
     * @param  callable(): string  $create
     */
    public function create(LegalEntity $entity, User $user, string $operation, string $key, array $input, callable $create): string
    {
        return DB::transaction(function () use ($entity, $user, $operation, $key, $input, $create): string {
            $receipt = $this->reserve($entity, $user, $operation, $key, $input);
            if ($receipt->wasRecentlyCreated) {
                $receipt->update(['record_public_id' => $create(), 'successful' => true]);
            }

            return $receipt->record_public_id ?? abort(409);
        });
    }
}

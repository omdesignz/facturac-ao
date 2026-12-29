<?php

namespace App\Http\Requests;

use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\StrictCommandJson;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class InboxReviewRequest extends FormRequest
{
    private LegalEntity $company;

    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        $user = $this->user();
        if (! $workspace instanceof Workspace || ! $user instanceof User || ! $this->isJson() || ! $this->expectsJson()
            || ($this->query->count() > 0) || strlen($this->getContent()) > 32768 || (! $this->isSecure() && ! app()->environment('testing'))) {
            return false;
        }
        $this->company = $workspace->legalEntities()->oldest('id')->firstOrFail();
        DeviceChallenge::authorizeAccount($user, $this->company);

        return true;
    }

    public function company(): LegalEntity
    {
        return $this->company;
    }

    /** @return array<string,mixed> */
    final public function rules(): array
    {
        $input = StrictCommandJson::object($this->getContent(), 5);
        $rules = ['company' => ['required', 'string', Rule::in([$this->company->public_id])]] + $this->commandRules($input);
        $expected = array_filter(array_keys($rules), fn (string $key): bool => ! str_contains($key, '.'));
        abort_if(array_diff(array_keys($input), $expected) !== [], 422);

        return $rules;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    abstract protected function commandRules(array $input): array;
}

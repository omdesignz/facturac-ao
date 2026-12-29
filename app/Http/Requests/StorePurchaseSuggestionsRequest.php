<?php

namespace App\Http\Requests;

use App\Fiscal\StrictCommandJson;
use Illuminate\Foundation\Http\FormRequest;

class StorePurchaseSuggestionsRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        $body = StrictCommandJson::object($this->getContent());
        abort_if(array_diff(array_keys($body), ['company', 'token', 'confirmed']) !== [], 422);

        return [
            'company' => ['required', 'ulid'],
            'token' => ['required', 'string', 'max:48000'],
            'confirmed' => ['accepted'],
        ];
    }

    public function authorize(): bool
    {
        return $this->isJson() && $this->expectsJson() && ! $this->query->count() && strlen($this->getContent()) <= 55000
            && ($this->isSecure() || app()->environment('testing', 'local'));
    }
}

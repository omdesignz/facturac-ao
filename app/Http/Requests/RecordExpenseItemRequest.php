<?php

namespace App\Http\Requests;

use App\CatalogueItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordExpenseItemRequest extends FormRequest
{
    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'ulid'],
            'revision' => ['required', 'integer', 'min:1'],
            'confirmed' => ['accepted'],
            'position' => ['required', 'integer', 'between:1,9999'],
            'source' => ['required', 'string', 'in:manual,invoice'],
            'target' => ['required', 'string', 'in:supply,catalogue,new'],
            'item' => ['required_unless:target,new', 'prohibited_if:target,new', 'nullable', 'ulid'],
            'name' => ['required_if:target,new', 'prohibited_unless:target,new', 'nullable', 'string', 'max:255', 'not_regex:/[\p{C}]/u'],
            'unit' => ['required_if:target,new', 'prohibited_unless:target,new', 'nullable', 'string', 'max:20', 'regex:/\A[\p{L}\p{N}][\p{L}\p{N} .\/_-]*\z/u'],
            'type' => ['required_if:target,new', 'prohibited_unless:target,new', 'nullable', 'string', Rule::enum(CatalogueItemType::class)],
            'quantity' => ['required_if:source,manual', 'prohibited_unless:source,manual', 'nullable', 'string', 'regex:/\A(?:0|[1-9]\d{0,8})(?:\.\d{1,3})?\z/'],
            'pack' => ['required', 'string', 'regex:/\A(?:0|[1-9]\d{0,8})(?:\.\d{1,3})?\z/'],
            'net_minor' => ['required_if:source,manual', 'prohibited_unless:source,manual', 'nullable', 'integer', 'min:1', 'max:9007199254740991'],
            'establishment' => ['missing'], 'stock' => ['missing'], 'movement_id' => ['missing'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'quantity.regex' => 'Indique a quantidade com até três casas decimais.',
            'pack.regex' => 'Indique as unidades com até três casas decimais.',
            'net_minor.min' => 'Indique o valor da linha sem impostos, após os descontos.',
            'unit.regex' => 'Indique uma unidade, por exemplo UN, KG, M² ou H.',
        ];
    }
}

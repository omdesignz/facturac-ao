<?php

namespace App\Http\Requests;

use App\CatalogueItemType;
use App\ExpenseCategory;
use App\Fiscal\StrictCommandJson;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportExpensesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isJson() && $this->expectsJson() && ! $this->query->count() && strlen($this->getContent()) <= 65536
            && ($this->isSecure() || app()->environment('testing', 'local'));
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        $body = StrictCommandJson::object($this->getContent(), 8);
        abort_if(array_diff(array_keys($body), ['items', 'confirmed']) !== [], 422);

        $count = 0;
        foreach (is_array($body['items'] ?? null) ? $body['items'] : [] as $item) {
            if (isset($item->capture)) {
                abort_unless(is_object($item->capture) && is_array($item->capture->lines ?? null), 422);
                $count += count($item->capture->lines);
            }
        }
        abort_if($count > 100, 422);

        return [
            'confirmed' => ['required', 'accepted'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'items.*' => ['required', 'array:token,category,lines,capture'],
            'items.*.token' => ['required', 'string', 'distinct:strict', 'max:6000'],
            'items.*.lines' => ['sometimes', 'required', 'string', 'distinct:strict', 'max:48000'],
            'items.*.capture' => ['sometimes', 'required', 'array:confirmed,source,lines', 'prohibits:items.*.lines'],
            'items.*.capture.confirmed' => ['required_with:items.*.capture', 'boolean:strict', 'in:1'],
            'items.*.capture.source' => ['required_with:items.*.capture', 'string', 'in:pdf,photo'],
            'items.*.capture.lines' => ['required_with:items.*.capture', 'list', 'min:1', 'max:100'],
            'items.*.capture.lines.*' => ['required', 'array:name,type,unit,quantity,net_minor'],
            'items.*.capture.lines.*.name' => ['required', 'string', 'max:255', 'not_regex:/[\p{C}]/u'],
            'items.*.capture.lines.*.type' => ['required', 'string', Rule::enum(CatalogueItemType::class)],
            'items.*.capture.lines.*.unit' => ['required', 'string', 'max:20', 'regex:/\A[\p{L}\p{N}][\p{L}\p{N} .\/_-]*\z/u'],
            'items.*.capture.lines.*.quantity' => ['required', 'string', 'regex:/\A(?:0|[1-9]\d{0,8})(?:\.\d{1,3})?\z/'],
            'items.*.capture.lines.*.net_minor' => ['required', 'integer:strict', 'between:1,9007199254740991'],
            'items.*.category' => ['required', 'string', Rule::enum(ExpenseCategory::class)],
        ];
    }
}

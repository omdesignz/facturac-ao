<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompanyLogoRequest extends FormRequest
{
    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'logo' => ['bail', 'required', 'file', 'max:2048', 'mimetypes:image/png,image/jpeg', 'dimensions:max_width=2000,max_height=2000'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'logo.required' => 'Escolha o logótipo da sua empresa.',
            'logo.mimetypes' => 'Use um ficheiro PNG ou JPEG.',
            'logo.max' => 'O logótipo não pode passar de 2 MB.',
            'logo.dimensions' => 'A imagem não pode passar de 2000 × 2000 píxeis.',
        ];
    }
}

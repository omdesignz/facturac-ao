<?php

namespace App\Http\Requests;

use App\Support\PublicFooter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePublicFooterRequest extends FormRequest
{
    /** Keep empty lists explicit even when the form includes image uploads. */
    public function validationData(): array
    {
        $json = $this->input('configuration');
        $data = is_string($json) && strlen($json) <= 20000 ? json_decode($json, true, 8) : null;

        if (! is_array($data)) {
            return [];
        }

        if (is_array($data['payments'] ?? null)) {
            foreach ($data['payments'] as $index => $payment) {
                if (! is_array($payment) || ! is_int($index)) {
                    continue;
                }

                $data['payments'][$index]['upload'] = $this->file("images.{$index}");
                foreach (['name', 'description'] as $field) {
                    if (is_string($payment[$field] ?? null)) {
                        $data['payments'][$index][$field] = trim($payment[$field]);
                    }
                }
            }
        }

        return $data;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'string', 'max:36'],
            'show_whatsapp' => ['required', 'boolean:strict'],
            'networks' => ['present', 'array', 'list', 'max:'.count(PublicFooter::NETWORKS)],
            'networks.*' => ['array:network,handle,visible'],
            'networks.*.network' => ['required', 'string', 'distinct', Rule::in(array_keys(PublicFooter::NETWORKS))],
            'networks.*.handle' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,79}\z/'],
            'networks.*.visible' => ['required', 'boolean:strict'],
            'payments' => ['present', 'array', 'list', 'max:'.PublicFooter::MAX_PAYMENTS],
            'payments.*' => ['array:name,description,image,visible,upload'],
            'payments.*.name' => ['required', 'string', 'max:48', 'distinct:ignore_case'],
            'payments.*.description' => ['required', 'string', 'max:128'],
            'payments.*.visible' => ['required', 'boolean:strict'],
            'payments.*.image' => ['present', 'nullable', 'string', 'max:36', 'distinct'],
            'payments.*.upload' => ['bail', 'required_without:payments.*.image', 'nullable', 'file', 'max:1024', 'mimetypes:image/png,image/jpeg,image/webp', 'dimensions:max_width=2048,max_height=2048'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'revision.required' => 'Não foi possível ler o rodapé. Actualize a página e tente novamente.',
            'networks.*.network.distinct' => 'Escolha uma rede que ainda não esteja na lista.',
            'networks.*.handle.regex' => 'Escreva apenas o nome do perfil, sem espaços nem ligações.',
            'networks.*.handle.required' => 'Indique o nome do perfil.',
            'payments.*.name.required' => 'Indique o nome do meio de pagamento.',
            'payments.*.name.distinct' => 'Já existe um meio de pagamento com este nome.',
            'payments.*.description.required' => 'Descreva como funciona este meio de pagamento.',
            'payments.*.upload.required_without' => 'Adicione uma imagem para este meio de pagamento.',
            'payments.*.upload.max' => 'Escolha uma imagem até 1 MB.',
            'payments.*.upload.mimetypes' => 'Escolha uma imagem PNG, JPG ou WebP.',
            'payments.*.upload.dimensions' => 'Use uma imagem até 2048 × 2048 píxeis.',
        ];
    }
}

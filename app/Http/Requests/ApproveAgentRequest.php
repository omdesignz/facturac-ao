<?php

namespace App\Http\Requests;

use App\AgentAbility;
use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\IntegrationManagementContext;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApproveAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->attributes->get('currentWorkspace');
        if (! $workspace instanceof Workspace || ! AgentAuthorization::ready($this) || $this->query->count()) {
            return false;
        }
        IntegrationManagementContext::resolve($this, $workspace->id)->authorize();

        return true;
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'challenge' => ['required', 'string', 'size:48', 'alpha_num:ascii'],
            'decision' => ['required', 'in:allow,deny'],
            'abilities' => ['required_if:decision,allow', 'list', 'array', 'max:'.count(AgentAbility::cases())],
            'abilities.*' => ['string', 'distinct:strict', Rule::enum(AgentAbility::class)],
            'days' => ['required_if:decision,allow', 'integer', 'in:7,30,90'],
            'allow_drafts' => ['sometimes', 'boolean'],
            'trust_callback' => ['sometimes', 'boolean'],
        ];
    }
}

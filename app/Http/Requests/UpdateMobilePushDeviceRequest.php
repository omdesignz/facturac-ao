<?php

namespace App\Http\Requests;

use App\Models\PushDevice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMobilePushDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Legacy Apple clients omit provider; Firebase tokens retain their exact case.
     *
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        $firebase = $this->input('provider') === 'fcm';

        return [
            'provider' => ['required', 'string', Rule::in(['apns', 'fcm'])],
            'token' => ['required', 'string', $firebase
                ? 'regex:/\A[A-Za-z0-9_:.-]{20,4096}\z/'
                : 'regex:/\A[0-9a-f]{64,200}\z/'],
            'binding' => [Rule::requiredIf($firebase), 'nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'bundle_id' => [Rule::requiredIf($firebase), 'nullable', 'string', Rule::in(config(
                $firebase ? 'services.fcm.allowed_package_ids' : 'services.apns.allowed_bundle_ids',
            ))],
            'environment' => ['required', 'string', Rule::in($firebase ? ['production'] : PushDevice::ENVIRONMENTS)],
        ];
    }

    protected function prepareForValidation(): void
    {
        $provider = $this->input('provider', 'apns');
        $token = $this->input('token');
        $this->merge([
            'provider' => $provider,
            'token' => is_string($token) && $provider === 'apns' ? strtolower(trim($token)) : $token,
        ]);
    }
}

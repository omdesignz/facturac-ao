<?php

namespace App\Actions\Fortify;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use stdClass;
use Webauthn\AuthenticationExtensions\AuthenticationExtension;
use Webauthn\PublicKeyCredentialCreationOptions;

final class GenerateWebPasskeyOptions extends GenerateRegistrationOptions
{
    public function __invoke(Authenticatable $user): PublicKeyCredentialCreationOptions
    {
        $options = parent::__invoke($user);
        if (request()->routeIs('passkey.registration-options')) {
            // Some authenticators require opt-in at creation. Never request PRF output during registration.
            $options->extensions['prf'] = AuthenticationExtension::create('prf', new stdClass);
        }

        return $options;
    }
}

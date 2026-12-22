<?php

use App\Actions\SignInMobileDevice;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\TextStringObject;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationObject;
use Webauthn\AttestationStatement\AttestationStatement;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorData;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CollectedClientData;
use Webauthn\CredentialRecord;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

function configureAndroidPasskeyAssociation(mixed $package, mixed $fingerprints): void
{
    config([
        'services.android.passkey_package' => $package,
        'services.android.passkey_sha256_cert_fingerprints' => $fingerprints,
    ]);
    app()->call([app()->getProvider(FortifyServiceProvider::class), 'boot']);
}

function androidTestFingerprint(string $byte = 'AB'): string
{
    return implode(':', array_fill(0, 32, $byte));
}

/** @return array{OpenSSLAsymmetricKey, string} */
function mobileTestPasskey(): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $coordinates = openssl_pkey_get_details($key)['ec'];
    // COSE EC2 / ES256 / P-256 with the generated public x and y coordinates.
    $publicKey = hex2bin('a5010203262001215820').str_pad($coordinates['x'], 32, "\0", STR_PAD_LEFT)
        .hex2bin('225820').str_pad($coordinates['y'], 32, "\0", STR_PAD_LEFT);

    return [$key, $publicKey];
}

/** @return array{CredentialRecord, AuthenticatorAssertionResponse, PublicKeyCredentialRequestOptions} */
function signedAndroidPasskeyAssertion(string $origin, string $defect = ''): array
{
    [$key, $publicKey] = mobileTestPasskey();
    $source = new CredentialRecord(
        'android-credential', 'public-key', ['internal'], 'none',
        new EmptyTrustPath, Uuid::fromString('00000000-0000-0000-0000-000000000000'),
        $publicKey, 'test-user', 0,
    );
    $options = new PublicKeyCredentialRequestOptions(
        random_bytes(32), rpId: Passkeys::relyingPartyId(),
        allowCredentials: [$source->getPublicKeyCredentialDescriptor()], userVerification: 'required',
    );
    $clientData = [
        'type' => 'webauthn.get',
        'challenge' => Base64UrlSafe::encodeUnpadded($defect === 'challenge' ? random_bytes(32) : $options->challenge),
        'origin' => $origin,
        'crossOrigin' => false,
    ];
    $client = new CollectedClientData(json_encode($clientData, JSON_THROW_ON_ERROR), $clientData);
    $rpHash = hash('sha256', $defect === 'rp' ? 'attacker.test' : $options->rpId, true);
    $flags = chr($defect === 'verification' ? 1 : 5);
    $authData = $rpHash.$flags.pack('N', 1);
    openssl_sign($authData.hash('sha256', $client->rawData, true), $signature, $key, OPENSSL_ALGO_SHA256);
    if ($defect === 'signature') {
        $signature[10] = $signature[10] ^ chr(1);
    }
    $response = new AuthenticatorAssertionResponse(
        $client, new AuthenticatorData($authData, $rpHash, $flags, 1, null, null),
        $signature, $source->userHandle,
    );

    return [$source, $response, $options];
}

beforeEach(function () {
    configureAndroidPasskeyAssociation(null, []);
});

test('a device can register then sign in through the mobile API with real WebAuthn verification', function (bool $android) {
    configureAndroidPasskeyAssociation('ao.facturac.app.beta', [androidTestFingerprint()]);
    $origin = $android
        ? 'android:apk-key-hash:'.Base64UrlSafe::encodeUnpadded(str_repeat("\xab", 32))
        : config('app.url');
    $user = User::factory()->withWorkspace()->create();
    $token = $user->createToken('Setup', [SignInMobileDevice::TOKEN_ABILITY])->plainTextToken;
    $registration = $this->withToken($token)->postJson(route('mobile.v1.passkeys.options'), ['password' => 'password'])
        ->assertOk()->json('data');
    $options = $registration['options'];
    $client = fn (string $type, string $challenge): string => json_encode([
        'type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false,
    ], JSON_THROW_ON_ERROR);

    // A platform authenticator with user verification and no identifying attestation.
    [$key, $publicKey] = mobileTestPasskey();
    $credentialId = random_bytes(32);
    $id = Base64UrlSafe::encodeUnpadded($credentialId);
    $rpHash = hash('sha256', $options['rp']['id'], true);
    $authData = $rpHash.chr(0x45).pack('N', 0).str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.$publicKey;
    $object = MapObject::create()
        ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
        ->add(TextStringObject::create('attStmt'), MapObject::create())
        ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));
    $credential = ['id' => $id, 'raw_id' => $id, 'type' => 'public-key'];
    $this->postJson(route('mobile.v1.passkeys.store'), [
        'challenge_id' => $registration['challenge_id'],
        'name' => 'Test phone',
        'credential' => [...$credential, 'response' => [
            'client_data_json' => Base64UrlSafe::encodeUnpadded($client('webauthn.create', $options['challenge'])),
            'attestation_object' => Base64UrlSafe::encodeUnpadded((string) $object),
        ]],
    ])->assertCreated();

    $this->flushHeaders();
    auth()->forgetGuards();
    $verification = $this->postJson(route('mobile.v1.sessions.passkey-options'))
        ->assertOk()->assertJsonPath('data.options.rpId', $options['rp']['id'])->json('data');
    $clientData = $client('webauthn.get', $verification['options']['challenge']);
    $authData = $rpHash.chr(0x05).pack('N', 1);
    openssl_sign($authData.hash('sha256', $clientData, true), $signature, $key, OPENSSL_ALGO_SHA256);
    $answer = [
        'device_name' => 'New session',
        'challenge_id' => $verification['challenge_id'],
        'credential' => [...$credential, 'response' => [
            'client_data_json' => Base64UrlSafe::encodeUnpadded($clientData),
            'authenticator_data' => Base64UrlSafe::encodeUnpadded($authData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'user_handle' => $options['user']['id'],
        ]],
    ];
    $session = $this->postJson(route('mobile.v1.sessions.passkey'), $answer)->assertCreated()->json('data.token');
    $this->postJson(route('mobile.v1.sessions.passkey'), $answer)->assertUnprocessable();
    expect($user->tokens()->count())->toBe(2);
    $this->withToken($session)->getJson(route('mobile.v1.me'))->assertOk()->assertJsonPath('data.has_passkey', true);
})->with(['Android app' => true, 'iOS web credentials' => false]);

test('android association is disabled until an app and certificate are configured', function () {
    $this->get('/.well-known/assetlinks.json')->assertNotFound();
    expect(Passkeys::allowedOrigins())->toBe(config('fortify.passkeys.allowed_origins'));
});

test('android association publishes only credential sharing and normalizes rotating certificates', function () {
    configureAndroidPasskeyAssociation('ao.facturac.app', [
        ' '.androidTestFingerprint('ab').' ', androidTestFingerprint('CD'), androidTestFingerprint('AB'),
    ]);

    $this->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson([[
            'relation' => ['delegate_permission/common.get_login_creds'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => 'ao.facturac.app',
                'sha256_cert_fingerprints' => [androidTestFingerprint(), androidTestFingerprint('CD')],
            ],
        ]]);

    expect(Passkeys::allowedOrigins())->toBe([
        ...config('fortify.passkeys.allowed_origins'),
        'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s',
        'android:apk-key-hash:zc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc0',
    ]);
});

test('invalid android configuration grants no trust', function (mixed $package, mixed $fingerprints) {
    configureAndroidPasskeyAssociation($package, $fingerprints);
    $this->get('/.well-known/assetlinks.json')->assertNotFound();
    expect(Passkeys::allowedOrigins())->toBe(config('fortify.passkeys.allowed_origins'));
})->with([
    'missing package' => [null, [androidTestFingerprint()]],
    'empty package' => ['', [androidTestFingerprint()]],
    'wildcard package' => ['ao.facturac.*', [androidTestFingerprint()]],
    'invalid package' => ['ao..facturac', [androidTestFingerprint()]],
    'missing certificate' => ['ao.facturac.app', []],
    'null certificates' => ['ao.facturac.app', null],
    'wrong container' => ['ao.facturac.app', androidTestFingerprint()],
    'sha1 certificate' => ['ao.facturac.app', [implode(':', array_fill(0, 20, 'AB'))]],
    'bad hex' => ['ao.facturac.app', [androidTestFingerprint('ZZ')]],
    'wildcard certificate' => ['ao.facturac.app', ['*']],
    'malformed rotation entry' => ['ao.facturac.app', [androidTestFingerprint(), '']],
    'non-string certificate' => ['ao.facturac.app', [123]],
]);

test('removing certificate configuration revokes trust after provider boot', function () {
    configureAndroidPasskeyAssociation('ao.facturac.app', [androidTestFingerprint()]);
    configureAndroidPasskeyAssociation(null, []);

    expect(Passkeys::allowedOrigins())->toBe(config('fortify.passkeys.allowed_origins'));
    $this->get('/.well-known/assetlinks.json')->assertNotFound();
});

test('real assertion validation accepts configured android and existing web origins', function (string $origin) {
    configureAndroidPasskeyAssociation('ao.facturac.app', [androidTestFingerprint()]);
    [$source, $response, $options] = signedAndroidPasskeyAssertion($origin);

    $verified = WebAuthn::assertionValidator()->check($source, $response, $options, Passkeys::relyingPartyId(), $source->userHandle);

    expect($verified->counter)->toBe(1);
})->with([
    'android' => 'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s',
    'web and ios' => 'https://facturac.test',
]);

test('real assertion validation rejects unlisted and altered certificate origins', function (string $origin) {
    configureAndroidPasskeyAssociation('ao.facturac.app', [androidTestFingerprint()]);
    [$source, $response, $options] = signedAndroidPasskeyAssertion($origin);

    expect(fn () => WebAuthn::assertionValidator()->check($source, $response, $options, Passkeys::relyingPartyId(), $source->userHandle))
        ->toThrow(AuthenticatorResponseVerificationException::class);
})->with([
    'another certificate' => 'android:apk-key-hash:zc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc0',
    'padded certificate' => 'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s=',
    'origin suffix' => 'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s/evil',
    'unlisted web' => 'https://attacker.test',
]);

test('trusted android origins still require a valid signature challenge rp and user verification', function (string $defect) {
    configureAndroidPasskeyAssociation('ao.facturac.app', [androidTestFingerprint()]);
    [$source, $response, $options] = signedAndroidPasskeyAssertion(
        'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s', $defect,
    );

    expect(fn () => WebAuthn::assertionValidator()->check($source, $response, $options, Passkeys::relyingPartyId(), $source->userHandle))
        ->toThrow(AuthenticatorResponseVerificationException::class);
})->with(['signature', 'challenge', 'rp', 'verification']);

test('registration validates the configured android origin and rejects another certificate', function (bool $trusted) {
    configureAndroidPasskeyAssociation('ao.facturac.app', [androidTestFingerprint()]);
    $origin = $trusted
        ? 'android:apk-key-hash:q6urq6urq6urq6urq6urq6urq6urq6urq6urq6urq6s'
        : 'android:apk-key-hash:zc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc3Nzc0';
    [$source] = signedAndroidPasskeyAssertion($origin);
    $options = new PublicKeyCredentialCreationOptions(
        new PublicKeyCredentialRpEntity('facturac.ao', Passkeys::relyingPartyId()),
        new PublicKeyCredentialUserEntity('ana@example.test', $source->userHandle, 'Ana'),
        random_bytes(32), [PublicKeyCredentialParameters::createPk(-7)],
        new AuthenticatorSelectionCriteria(userVerification: 'required'),
    );
    $clientData = [
        'type' => 'webauthn.create',
        'challenge' => Base64UrlSafe::encodeUnpadded($options->challenge),
        'origin' => $origin,
        'crossOrigin' => false,
    ];
    $client = new CollectedClientData(json_encode($clientData, JSON_THROW_ON_ERROR), $clientData);
    $rpHash = hash('sha256', Passkeys::relyingPartyId(), true);
    $authData = new AuthenticatorData(
        '', $rpHash, chr(69), 0, $source->getAttestedCredentialData(), null,
    );
    $response = new AuthenticatorAttestationResponse($client, new AttestationObject(
        '', AttestationStatement::createNone('none', [], new EmptyTrustPath), $authData,
    ));
    $validate = fn () => WebAuthn::attestationValidator()->check($response, $options, Passkeys::relyingPartyId());

    if ($trusted) {
        expect($validate()->publicKeyCredentialId)->toBe($source->publicKeyCredentialId);
    } else {
        expect($validate)->toThrow(AuthenticatorResponseVerificationException::class);
    }
})->with([true, false]);

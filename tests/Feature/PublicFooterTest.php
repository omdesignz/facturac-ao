<?php

use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\PublicFooter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function footerPayload(array $changes = [], array $images = []): array
{
    return [
        'configuration' => json_encode([...app(PublicFooter::class)->configuration(), ...$changes], JSON_THROW_ON_ERROR),
        'images' => $images,
    ];
}

function footerPayment(string $name = 'Cartão de teste'): array
{
    return ['name' => $name, 'description' => 'Apenas para demonstração', 'visible' => true, 'image' => null];
}

beforeEach(function () {
    config(['impersonation.enabled' => true, 'filesystems.private_disk' => 'local']);
    Storage::fake('local');
    $this->staff = User::factory()->supportStaff()->withWorkspace()->create();
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

it('opens the studio with or without a workspace and without including document or customer lists', function () {
    foreach ([null, $this->staff] as $user) {
        if ($user) {
            $this->actingAs($user);
        }
        $this->get(route('share'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ShareStudio')->missing('documents')->missing('customers'));
    }
});

it('uses the verified contact and advertises only the six methods priced by WiPay for Angola', function () {
    PlatformSetting::put(['support_whatsapp' => '999 111 222']);
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('footer.whatsapp', 'https://wa.me/244999111222')
        ->where('footer.networks', [])
        ->has('footer.payments', 6));
    $methods = app(PublicFooter::class)->published()['payments'];
    expect(array_column($methods, 'name'))->toBe([
        'Multicaixa Express', 'Referência Multicaixa', 'é-Kwanza', 'PayPay', 'Unitel Money', 'Afrimoney',
    ]);
    foreach ($methods as $method) {
        expect($method['url'])->toStartWith('/brand/payments/')
            ->and(public_path($method['url']))->toBeFile()
            ->and($method['description'])->not->toBeEmpty();
    }
    $this->get(route('share'))->assertInertia(fn (Assert $page) => $page->where('payments', $methods));
    $this->actingAs($this->staff)->get(route('support.settings.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('footer.show_whatsapp', true)
        ->where('paymentCatalogue', PublicFooter::angolaMethods())
        ->where('networkBases.LinkedIn', 'https://www.linkedin.com/company/'));
    $this->put(route('support.settings.update'), [...PlatformSetting::values(), 'support_whatsapp' => 'https://evil.test/999111222'])
        ->assertSessionHasErrors('support_whatsapp');
    expect(PlatformSetting::get('support_whatsapp'))->toBe('999 111 222');
});

it('reflects staff edits in the footer and studio and never restores hidden or cleared methods automatically', function () {
    $this->actingAs($this->staff);
    $catalogue = PublicFooter::angolaMethods();
    $this->post(route('support.settings.footer'), footerPayload(['payments' => [
        $catalogue[2], [...$catalogue[1], 'visible' => false], $catalogue[0],
        [...$catalogue[5], 'description' => 'Imagem revista.'],
    ]], [3 => UploadedFile::fake()->image('nova.png')]))->assertSessionDoesntHaveErrors();
    $visible = app(PublicFooter::class)->published()['payments'];
    expect(array_column($visible, 'name'))->toBe(['é-Kwanza', 'Multicaixa Express', 'Afrimoney'])
        ->and($visible[2]['description'])->toBe('Imagem revista.')
        ->and($visible[2]['url'])->toContain('/pagamentos/imagem/');
    auth()->logout();
    foreach (['home' => 'footer.payments', 'share' => 'payments'] as $name => $prop) {
        $this->get(route($name))->assertInertia(fn (Assert $page) => $page->where($prop, $visible));
    }
    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post(route('support.settings.footer'), footerPayload(['payments' => []]))->assertSessionDoesntHaveErrors();
    $this->get(route('share'))->assertInertia(fn (Assert $page) => $page->where('payments', []));
    $this->post(route('support.settings.footer'), footerPayload(['payments' => $catalogue]))->assertSessionDoesntHaveErrors();
    expect(app(PublicFooter::class)->published()['payments'])->toHaveCount(6);
});

it('requires staff and recent password confirmation to change published entries', function () {
    $this->actingAs(User::factory()->withWorkspace()->create())
        ->post(route('support.settings.footer'), footerPayload())->assertNotFound();
    $this->get(route('support.settings.preview', (string) Str::uuid()))->assertNotFound();
    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => 0])
        ->post(route('support.settings.footer'), footerPayload())->assertRedirect(route('password.confirm'));
    expect(app(PublicFooter::class)->configuration()['revision'])->toBe('initial');
});

it('publishes ordered profiles and sanitised payment images and revokes their public URLs when hidden', function () {
    $this->actingAs($this->staff)->post(route('support.settings.footer'), footerPayload([
        'show_whatsapp' => false,
        'networks' => [
            ['network' => 'YouTube', 'handle' => 'exemplo', 'visible' => true],
            ['network' => 'Instagram', 'handle' => 'invisivel', 'visible' => false],
            ['network' => 'LinkedIn', 'handle' => 'exemplo-ao', 'visible' => true],
        ],
        'payments' => [footerPayment(), [...footerPayment('Privado'), 'visible' => false]],
    ], [UploadedFile::fake()->image('one.jpg', 1200, 360), UploadedFile::fake()->image('two.png')]))->assertSessionDoesntHaveErrors();
    $footer = app(PublicFooter::class);
    $saved = $footer->configuration();
    $visible = $saved['payments'][0]['image'];
    $hidden = $saved['payments'][1]['image'];
    expect(PlatformSetting::values())->not->toHaveKey('public_footer')
        ->and(PlatformSetting::query()->where('key', 'public_footer')->value('updated_by_user_id'))->toBe($this->staff->id);
    $this->get(route('support.settings.preview', $hidden))->assertOk();
    auth()->logout();
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('footer.whatsapp', null)
        ->where('footer.networks', [
            ['name' => 'YouTube', 'url' => 'https://www.youtube.com/@exemplo'],
            ['name' => 'LinkedIn', 'url' => 'https://www.linkedin.com/company/exemplo-ao'],
        ])
        ->has('footer.payments', 1)
        ->where('footer.payments.0.url', route('footer.payment', $visible))
        ->missing('footer.payments.0.image')
        ->missing('footer.revision'));
    $this->get(route('footer.payment', $hidden))->assertNotFound();
    $image = $this->get(route('footer.payment', $visible))->assertOk()
        ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(getimagesizefromstring($image->getContent())[0])->toBe(600)
        ->and($image->headers->get('Cache-Control'))->toContain('no-store');

    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('support.settings.footer'), footerPayload(['networks' => [], 'payments' => [
            [...$saved['payments'][0], 'visible' => false],
        ]]))->assertSessionDoesntHaveErrors();
    $this->get(route('footer.payment', $visible))->assertNotFound();
    $this->get(route('support.settings.preview', $hidden))->assertNotFound();
    expect($footer->published()['networks'])->toBeEmpty()
        ->and($footer->published()['payments'])->toBeEmpty()
        ->and(Storage::disk('local')->allFiles('footer'))->toHaveCount(1);
});

it('does not trust profile URLs, arbitrary image references, incomplete forms or non-image uploads', function () {
    $this->actingAs($this->staff);
    $url = ['network' => 'Instagram', 'handle' => 'https://example.test/redirect', 'visible' => true];
    $this->post(route('support.settings.footer'), footerPayload(['networks' => [$url]]))->assertSessionHasErrors('networks.0.handle');
    $this->post(route('support.settings.footer'), ['configuration' => '{"revision":"initial"}'])->assertSessionHasErrors(['networks', 'payments']);
    $this->post(route('support.settings.footer'), footerPayload(['payments' => [footerPayment()]]))->assertSessionHasErrors('payments.0.upload');
    $this->post(route('support.settings.footer'), footerPayload(['payments' => [footerPayment()]], [
        UploadedFile::fake()->createWithContent('icon.png', '<svg><script>alert()</script></svg>'),
    ]))->assertSessionHasErrors('payments.0.upload');
    $this->post(route('support.settings.footer'), footerPayload(['payments' => [
        [...footerPayment(), 'image' => (string) Str::uuid()],
    ]]))->assertSessionHasErrors('payments.0.image');
    $this->post(route('support.settings.footer'), footerPayload(['payments' => [
        [...footerPayment(), 'image' => '../private.svg'],
    ]]))->assertSessionHasErrors('payments.0.image');
    expect(Storage::disk('local')->allFiles('footer'))->toBeEmpty();
});

it('rejects concurrent edits and removes uncommitted uploads', function () {
    $this->actingAs($this->staff)->post(route('support.settings.footer'), footerPayload(['show_whatsapp' => false]))
        ->assertSessionDoesntHaveErrors();
    $this->post(route('support.settings.footer'), footerPayload(['revision' => 'initial', 'show_whatsapp' => true, 'payments' => [footerPayment()]], [
        UploadedFile::fake()->image('new.png'),
    ]))->assertSessionHasErrors('revision');
    expect(app(PublicFooter::class)->published()['whatsapp'])->toBeNull()
        ->and(Storage::disk('local')->allFiles('footer'))->toBeEmpty();
});

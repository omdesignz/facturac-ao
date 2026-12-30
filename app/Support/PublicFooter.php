<?php

namespace App\Support;

use App\Analytics\WhatsAppNumber;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * @phpstan-type Network array{network:string,handle:string,visible:bool}
 * @phpstan-type Payment array{name:string,description:string,image:string,visible:bool}
 * @phpstan-type Configuration array{revision:string,show_whatsapp:bool,networks:list<Network>,payments:list<Payment>}
 */
final class PublicFooter
{
    private const KEY = 'public_footer';

    public const MAX_PAYMENTS = 8;

    /**
     * WiPay's Angola tariff list at https://wipay.ao/#pricing.
     * The published catalogue is independent of payment permissions and fulfilment.
     *
     * @var array<string, array{string,string}>
     */
    private const WIPAY_ANGOLA = [
        'express.svg' => ['Multicaixa Express', 'Confirme o pedido de pagamento na aplicação Multicaixa Express.'],
        'multicaixa.svg' => ['Referência Multicaixa', 'Use a entidade, a referência e o valor indicados para pagar na rede Multicaixa.'],
        'ekwanza.png' => ['é-Kwanza', 'Pague com o saldo da sua carteira é-Kwanza.'],
        'paypay.png' => ['PayPay', 'Use a sua carteira digital PayPay.'],
        'unitelmoney.svg' => ['Unitel Money', 'Pague com a sua conta Unitel Money.'],
        'afrimoney.webp' => ['Afrimoney', 'Use o saldo da sua conta Afrimoney.'],
    ];

    /** @return list<Payment> */
    public static function angolaMethods(): array
    {
        $methods = [];
        foreach (self::WIPAY_ANGOLA as $image => [$name, $description]) {
            $methods[] = compact('name', 'description', 'image') + ['visible' => true];
        }

        return $methods;
    }

    public const NETWORKS = [
        'Instagram' => 'https://www.instagram.com/',
        'Facebook' => 'https://www.facebook.com/',
        'LinkedIn' => 'https://www.linkedin.com/company/',
        'YouTube' => 'https://www.youtube.com/@',
        'TikTok' => 'https://www.tiktok.com/@',
        'X' => 'https://x.com/',
        'Threads' => 'https://www.threads.com/@',
        'Bluesky' => 'https://bsky.app/profile/',
    ];

    public static function whatsappUrl(): ?string
    {
        $number = WhatsAppNumber::from(PlatformSetting::get('support_whatsapp'));

        return $number ? 'https://wa.me/'.$number : null;
    }

    /** @return array{whatsapp:?string,networks:list<array{name:string,url:string}>,payments:list<array{name:string,description:string,url:string}>} */
    public function published(): array
    {
        $settings = $this->configuration();
        $networks = [];
        $payments = [];

        foreach ($settings['networks'] as $profile) {
            if ($profile['visible']) {
                $networks[] = [
                    'name' => $profile['network'],
                    'url' => self::NETWORKS[$profile['network']].rawurlencode($profile['handle']),
                ];
            }
        }

        foreach ($settings['payments'] as $payment) {
            if ($payment['visible']) {
                $payments[] = [
                    'name' => $payment['name'],
                    'description' => $payment['description'],
                    'url' => isset(self::WIPAY_ANGOLA[$payment['image']])
                        ? '/brand/payments/'.$payment['image']
                        : route('footer.payment', $payment['image']),
                ];
            }
        }

        return [
            'whatsapp' => $settings['show_whatsapp'] ? self::whatsappUrl() : null,
            'networks' => $networks,
            'payments' => $payments,
        ];
    }

    /** @return Configuration */
    public function configuration(): array
    {
        return $this->decode(PlatformSetting::query()->where('key', self::KEY)->value('value'));
    }

    /** @return Configuration */
    private function decode(?string $json): array
    {
        return $json ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : [
            'revision' => 'initial',
            'show_whatsapp' => true,
            'networks' => [],
            'payments' => self::angolaMethods(),
        ];
    }

    /**
     * @param  array{revision:string,show_whatsapp:bool,networks:list<Network>,payments:list<array{name:string,description:string,image:?string,visible:bool,upload:?UploadedFile}>}  $data
     */
    public function save(array $data, User $editor): void
    {
        $created = [];

        try {
            foreach ($data['payments'] as $index => $payment) {
                if ($payment['upload'] instanceof UploadedFile) {
                    $created[$index] = $this->storeImage($payment['upload'], $index);
                }
                unset($data['payments'][$index]['upload']);
            }

            DB::transaction(function () use ($data, $editor, $created): void {
                PlatformSetting::query()->firstOrCreate(['key' => self::KEY], ['value' => '']);
                $row = PlatformSetting::query()->where('key', self::KEY)->lockForUpdate()->firstOrFail();
                $current = $this->decode($row->value);
                $previous = array_column($current['payments'], 'image');

                if ($data['revision'] !== $current['revision']) {
                    throw ValidationException::withMessages(['revision' => 'Outra pessoa actualizou o rodapé. Recarregue a página para ver as alterações.']);
                }
                foreach ($data['payments'] as $index => $payment) {
                    if ($payment['image'] !== null
                        && ! isset(self::WIPAY_ANGOLA[$payment['image']])
                        && ! in_array($payment['image'], $previous, true)) {
                        throw ValidationException::withMessages(["payments.{$index}.image" => 'Escolha novamente a imagem.']);
                    }
                    $data['payments'][$index]['image'] = $created[$index] ?? $payment['image'];
                }
                $data['revision'] = (string) Str::uuid();
                $row->update(['value' => json_encode($data, JSON_THROW_ON_ERROR), 'updated_by_user_id' => $editor->id]);
                $obsolete = array_diff($previous, array_column($data['payments'], 'image'), array_keys(self::WIPAY_ANGOLA));
                DB::afterCommit(fn () => $this->discard($obsolete));
            });
        } catch (Throwable $error) {
            $this->discard($created);
            throw $error;
        }
    }

    public function image(string $id, bool $includeHidden = false): string
    {
        foreach ($this->configuration()['payments'] as $payment) {
            if ($payment['image'] === $id && ($payment['visible'] || $includeHidden)) {
                $bytes = Storage::disk(config('filesystems.private_disk'))->get("footer/{$id}.png");
                abort_unless(is_string($bytes), 404);

                return $bytes;
            }
        }

        abort(404);
    }

    /** Decode and resample rather than publishing the original file or its metadata. */
    private function storeImage(UploadedFile $file, int $index): string
    {
        $source = @imagecreatefromstring($file->get());
        if (! $source) {
            throw ValidationException::withMessages(["payments.{$index}.upload" => 'Não foi possível ler a imagem. Escolha outro ficheiro.']);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 600 / $width, 360 / $height);
        $target = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);

        ob_start();
        try {
            imagepng($target);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $id = (string) Str::uuid();
        if (! $png || ! Storage::disk(config('filesystems.private_disk'))->put("footer/{$id}.png", $png, 'private')) {
            throw ValidationException::withMessages(["payments.{$index}.upload" => 'Não foi possível guardar a imagem. Volte a tentar.']);
        }

        return $id;
    }

    /** @param  array<int,string>  $images */
    private function discard(array $images): void
    {
        if ($images !== []) {
            rescue(fn () => Storage::disk(config('filesystems.private_disk'))->delete(
                array_map(fn (string $id): string => "footer/{$id}.png", $images),
            ));
        }
    }
}

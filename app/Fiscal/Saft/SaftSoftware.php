<?php

namespace App\Fiscal\Saft;

use App\AgtEnvironment;
use App\Fiscal\Agt\TaxpayerLookup;
use Illuminate\Support\Str;

/** Public producer identity in AGT's certified electronic software list, 28 October 2026. */
final readonly class SaftSoftware
{
    private const string PRODUCT = 'facturac.ao';

    private const string VERSION = '1.1.0';

    private const string PRODUCER_NIF = '5001050788';

    private const string CERTIFICATE = 'FE/419/AGT/2026';

    private function __construct(
        public string $product,
        public string $version,
        public string $producer,
        public ?string $producerNif,
        public ?string $legacyNumber,
        public ?string $electronicCertificate,
    ) {}

    public static function resolve(
        AgtEnvironment $environment,
        ?string $certificate,
        ?string $productId,
        ?string $productVersion,
    ): self {
        $product = trim((string) config('agt.software.product_name'));
        $producer = trim((string) config('agt.software.company_name'));
        $nif = trim((string) config('agt.software.company_tax_id'));
        $facturac = strtolower($product) === self::PRODUCT
            && rtrim(strtoupper(Str::ascii($producer)), '.') === 'VAP SOLUCOES, LDA';

        if ($facturac && $nif === '') {
            $nif = self::PRODUCER_NIF;
        }

        $number = trim((string) $certificate);
        $registered = $facturac && $nif === self::PRODUCER_NIF
            && $environment === AgtEnvironment::Production
            && $number === self::CERTIFICATE
            && strtolower(trim((string) $productId)) === self::PRODUCT
            && trim((string) $productVersion) === self::VERSION;

        return new self(
            product: $product !== '' ? $product : config()->string('app.name'),
            version: $facturac ? self::VERSION : config()->string('app.version', '1.0'),
            producer: $producer !== '' ? $producer : 'Desconhecido',
            producerNif: TaxpayerLookup::eligible($nif) ? $nif : null,
            legacyNumber: self::isLegacyNumber($number) ? $number : null,
            electronicCertificate: $registered ? self::CERTIFICATE : null,
        );
    }

    public static function isLegacyNumber(?string $number): bool
    {
        return preg_match('/^\d+\/AGT\/\d{4}$/D', trim((string) $number)) === 1;
    }
}

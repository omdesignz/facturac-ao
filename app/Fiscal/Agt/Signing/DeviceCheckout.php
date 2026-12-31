<?php

namespace App\Fiscal\Agt\Signing;

use App\Actions\CompletePosSale;
use App\Actions\CreateMobileInvoice;
use App\Billing\SubscriptionAccess;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Fiscal\Pos\PosSaleResult;
use App\FiscalDocumentType;
use App\Models\CatalogueItem;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\MobileInvoice;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\User;
use App\PaymentMethod;
use App\PosSalesTicketBasis;
use App\SubscriptionFeature;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * An opaque continuation, never an issuing credential. The browser independently
 * authenticates the same representative and signs a fresh review of the order.
 */
final readonly class DeviceCheckout
{
    private const int LIFETIME = 600;

    public function __construct(private SubscriptionAccess $access, private TaxpayerLookup $lookup) {}

    /** @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    public function start(LegalEntity $company, User $actor, Establishment $site, string $seriesId, array $order, bool $mobile, ?PosSession $session = null): array
    {
        $type = $session ? $order['document_type'] : FiscalDocumentType::Invoice;
        $series = $this->resolve($company, $actor, $site, $type, $seriesId, $session, $order);
        $existing = $session ? PosSale::query() : MobileInvoice::query();
        if ($existing->where('legal_entity_id', $company->id)->where('client_key', $order['client_key'])->exists()) {
            throw ValidationException::withMessages(['client_key' => 'Pedido já registado. Consulte o resultado original antes de continuar.']);
        }
        $id = (string) Str::ulid();
        $ticket = [
            'id' => $id, 'actor' => $actor->id, 'workspace' => $company->workspace_id, 'company' => $company->id,
            'authority' => EstablishmentRepresentatives::authority($actor, $company), 'site_version' => $site->representatives_version,
            'series' => $series->public_id, 'site' => $site->public_id, 'type' => $type->value, 'session' => $session?->id,
            'browser' => $mobile ? null : hash('sha256', session()->getId()),
            'date' => now('Africa/Luanda')->toDateString(), 'expires' => now()->getTimestamp() + self::LIFETIME, 'order' => $order,
        ];
        $cipher = Crypt::encryptString(json_encode($ticket, JSON_THROW_ON_ERROR));
        abort_unless(Cache::add('device-checkout:'.$id, $cipher, self::LIFETIME), 503);

        return ['checkout' => $id, 'company' => $company->public_id, 'series' => $series->public_id,
            'document_type' => $type->value, 'establishment' => $site->public_id, 'expected_total_minor' => $order['expected_total_minor'],
            'expires_at' => $ticket['expires'], 'approval_path' => $mobile ? route('device-checkout.show', $id, false) : null];
    }

    /** @return array<string,mixed> */
    public function page(LegalEntity $company, User $actor, string $id): array
    {
        [$ticket,$series,$session] = $this->open($company, $actor, $id);
        abort_if($ticket['browser'] !== null, 404);

        return [
            'company' => $company->public_id, 'name' => $company->legal_name, 'checkout' => $id, 'series' => $series->public_id,
            'code' => $series->series_code, 'type' => $series->document_type->value, 'label' => $series->document_type->label(),
            'year' => $series->series_year, 'establishment' => $series->establishment->public_id, 'site' => $series->establishment->name,
            'total' => $ticket['order']['expected_total_minor'], 'register' => $session?->register->name,
            'expires' => $ticket['expires'],
        ];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function run(LegalEntity $company, User $actor, #[\SensitiveParameter] array $data, bool $approved): array
    {
        $lock = Cache::lock('device-checkout-lock:'.$data['checkout'], 120);
        abort_unless($lock->get(), 409);
        try {
            return $this->process($company, $actor, $data, $approved);
        } finally {
            $lock->release();
        }
    }

    /** Invalidate an unissued browser handoff only. Any committed sale remains recoverable by its original key. */
    public function cancel(LegalEntity $company, User $actor, string $id, ?string $clientKey = null): void
    {
        $lock = Cache::lock('device-checkout-lock:'.$id, 120);
        abort_unless($lock->get(), 409);
        try {
            if (Cache::has('device-checkout:'.$id)) {
                $ticket = $this->ticket($company, $actor, $id);
                abort_unless($clientKey === null
                    ? $ticket['browser'] === null
                    : $ticket['browser'] !== null && $ticket['session'] !== null && $ticket['order']['client_key'] === $clientKey, 404);
                Cache::forget('device-checkout:'.$id);
                abort_if(Cache::has('device-checkout:'.$id), 503);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function process(LegalEntity $company, User $actor, #[\SensitiveParameter] array $data, bool $approved): array
    {
        [$ticket,$series,$session] = $this->open($company, $actor, $data['checkout']);
        abort_unless($data['series'] === $series->public_id, 404);
        $order = $ticket['order'];
        $this->lookup->checkIssuer($company->workspace_id, $company->tax_identification_number, $company->tax_regime?->value, true);
        $checkout = new CheckoutApproval($series, [
            'id' => $ticket['id'], 'total' => $order['expected_total_minor'], 'register' => $session?->register->name,
            'tendered' => $order['tendered_minor'] ?? null, 'basis' => ($order['tv_basis'] ?? null)?->label(),
        ], $approved ? $data : null);
        try {
            $result = $session
                ? app(CompletePosSale::class)->execute($session, $actor, $order, $checkout)
                : app(CreateMobileInvoice::class)->execute($company, $actor, $order, $checkout);
        } catch (PreparedCheckoutReview $preview) {
            abort_if($approved, 409);

            return $preview->review;
        }
        if (! $approved || $result->replayed) {
            throw FiscalFinalizationBlocked::because('Pedido já registado. Consulte o resultado original.');
        }
        Cache::forget('device-checkout:'.$ticket['id']);

        return ['issued' => true, 'checkout' => $ticket['id'],
            'number' => $result->fiscalDocument->document_no,
            'pos' => $ticket['browser'] !== null && $result instanceof PosSale
                ? app(PosSaleResult::class)->web($session, $result) : null];
    }

    /** @return array<string,mixed> */
    private function ticket(LegalEntity $company, User $actor, string $id): array
    {
        $encrypted = Cache::get('device-checkout:'.$id);
        abort_unless(is_string($encrypted), 410);
        try {
            $ticket = json_decode(Crypt::decryptString($encrypted), true, 12, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            abort(410);
        }
        abort_unless($ticket['id'] === $id && $ticket['actor'] === $actor->id && $ticket['workspace'] === $company->workspace_id
            && $ticket['company'] === $company->id && ($ticket['browser'] === null
                || hash_equals($ticket['browser'], hash('sha256', session()->getId()))), 404);

        return $ticket;
    }

    /** @return array{array<string,mixed>, FiscalSeries, ?PosSession} */
    private function open(LegalEntity $company, User $actor, string $id): array
    {
        $ticket = $this->ticket($company, $actor, $id);
        abort_if($ticket['expires'] <= now()->getTimestamp() || $ticket['date'] !== now('Africa/Luanda')->toDateString(), 410);
        $site = $company->establishments()->where('workspace_id', $company->workspace_id)
            ->where('public_id', $ticket['site'])->firstOrFail();
        $session = null;
        if ($ticket['session'] !== null) {
            $session = PosSession::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->where('establishment_id', $site->id)->with('register')->findOrFail((int) $ticket['session']);
            $ticket['order']['document_type'] = FiscalDocumentType::from($ticket['order']['document_type']);
            $ticket['order']['payment_method'] = PaymentMethod::from($ticket['order']['payment_method']);
            $ticket['order']['tv_basis'] = isset($ticket['order']['tv_basis']) ? PosSalesTicketBasis::from($ticket['order']['tv_basis']) : null;
        }
        $series = $this->resolve($company, $actor, $site, FiscalDocumentType::from($ticket['type']), $ticket['series'], $session, $ticket['order']);
        if (($ticket['site_version'] ?? null) !== $site->representatives_version
            || ($ticket['authority'] ?? null) !== EstablishmentRepresentatives::authority($actor, $company)) {
            throw ValidationException::withMessages(['approval' => 'As permissões foram alteradas. Feche este pedido e prepare uma nova aprovação.']);
        }

        return [$ticket, $series, $session];
    }

    /** @param array<string,mixed> $order */
    private function resolve(LegalEntity $company, User $actor, Establishment $site, FiscalDocumentType $type, string $seriesId, ?PosSession $session, array $order): FiscalSeries
    {
        DeviceChallenge::authorizeAccount($actor, $company);
        EstablishmentRepresentatives::authorize($actor, $company, $site);
        abort_unless($actor->can('create', FiscalDocument::class) && ProductionSeries::canApprove($actor, $company), 403);
        $this->access->require($company->workspace_id, SubscriptionFeature::Invoicing);
        if ($session) {
            $this->access->require($company->workspace_id, SubscriptionFeature::Pos);
            abort_unless($session->workspace_id === $company->workspace_id && $session->legal_entity_id === $company->id
                && $session->establishment_id === $site->id && $session->register->establishment_id === $site->id, 404);
            abort_unless($actor->can('sell', $session) && $session->opened_by_user_id === $actor->id, 403);
            abort_unless($session->isOpen() && $session->register->is_active, 409);
        } elseif (array_any($order['lines'], fn (array $line): bool => isset($line['description']))) {
            abort_unless($actor->can('create', CatalogueItem::class), 403);
        }
        $series = ProductionSeries::current($company, $site, $type);
        if (! $series || $series->public_id !== $seriesId) {
            throw ValidationException::withMessages(['approval' => 'A série não está disponível para este documento, estabelecimento e ano. Actualize a lista.']);
        }

        return $series;
    }
}

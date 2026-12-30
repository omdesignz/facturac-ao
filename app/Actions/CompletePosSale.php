<?php

namespace App\Actions;

use App\Billing\SubscriptionAccess;
use App\Exceptions\BillingActionRefused;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\Signing\CheckoutApproval;
use App\Fiscal\Documents\CatalogueDocumentLines;
use App\Fiscal\Pos\FinalConsumer;
use App\Fiscal\Pos\PosSeriesResolver;
use App\FiscalDocumentType;
use App\Models\Customer;
use App\Models\FiscalSeries;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\User;
use App\PaymentMethod;
use App\PosSalesTicketBasis;
use App\SubscriptionFeature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rings up one sale: a Factura/Recibo by default, or an explicitly qualified Talão de Venda.
 *
 * A point-of-sale sale is nothing new fiscally. It goes through the same draft
 * and issue pipeline as any other fiscal document, inside one transaction, so a sale either
 * exists completely (numbered, signed, queued for the AGT, stock moved) or not
 * at all. Prices, taxes and descriptions are read from the catalogue here, never
 * from the till.
 *
 * @phpstan-type SaleLine array{catalogue_item_public_id: string, quantity: string, discount_percentage: string}
 * @phpstan-type Sale array{
 *     client_key: string,
 *     document_type?: FiscalDocumentType,
 *     tv_basis?: PosSalesTicketBasis|null,
 *     tv_conditions_confirmed?: bool,
 *     customer_public_id: string|null,
 *     customer: array{name: string, tax_identification_number: string}|null,
 *     lines: list<SaleLine>,
 *     payment_method: PaymentMethod,
 *     tendered_minor: int|null,
 *     expected_total_minor: int
 * }
 */
final readonly class CompletePosSale
{
    /** The most change a sale may give back: 100 000,00 in the sale's currency. */
    public const int MAX_CHANGE_MINOR = 10_000_000;

    public function __construct(
        private SaveFiscalDocumentDraft $saveDraft,
        private IssueFiscalDocument $issue,
        private CatalogueDocumentLines $catalogueLines,
        private PosSeriesResolver $series,
    ) {}

    /**
     * @param  Sale  $sale
     *
     * @throws ValidationException
     * @throws FiscalFinalizationBlocked
     * @throws BillingActionRefused
     * @throws AuthorizationException
     */
    public function execute(PosSession $session, User $user, array $sale, ?CheckoutApproval $checkout = null): PosSale
    {
        app(SubscriptionAccess::class)->require($session->workspace_id, SubscriptionFeature::Pos);

        try {
            return DB::transaction(fn (): PosSale => $this->complete($session, $user, $sale, $checkout));
        } catch (UniqueConstraintViolationException $exception) {
            // Two identical requests raced past the lock: the loser finds the
            // winner's sale and answers with it. Anything else is not ours.
            $existing = $this->existing($session, $sale['client_key']);

            if ($existing instanceof PosSale) {
                return $existing;
            }

            throw $exception;
        }
    }

    /**
     * @param  Sale  $sale
     */
    private function complete(PosSession $session, User $user, array $sale, ?CheckoutApproval $checkout): PosSale
    {
        $locked = PosSession::query()
            ->with(['legalEntity', 'establishment'])
            ->whereKey($session->id)
            ->where('workspace_id', $session->workspace_id)
            ->where('legal_entity_id', $session->legal_entity_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->opened_by_user_id !== $user->id) {
            throw new AuthorizationException('Só quem abriu o turno pode vender nele.');
        }

        // A retried request must come back as the sale it already made, even if
        // the shift has been closed in the meantime.
        $existing = $this->existing($locked, $sale['client_key']);

        if ($existing instanceof PosSale) {
            return $existing;
        }

        if (! $locked->isOpen()) {
            throw BillingActionRefused::because('Este turno já foi fechado.');
        }

        $legalEntity = $locked->legalEntity;
        $customer = $this->savedCustomer($locked, $sale['customer_public_id']);
        $lines = $this->catalogueLines->for($legalEntity, $locked->currency_code, $customer, $sale['lines']);

        $type = $this->documentType($sale, $lines);

        $today = now('Africa/Luanda')->toDateString();
        $draft = $this->saveDraft->execute($legalEntity, $user, [
            'document_type' => $type->value,
            'document_date' => $today,
            'due_date' => null,
            'currency_code' => $locked->currency_code,
            'withholdings' => [],
            'establishment_public_id' => $locked->establishment->public_id,
            'customer_public_id' => $customer?->public_id,
            'customer' => $this->customerBlock($sale),
            'notes' => null,
            'references_document_public_id' => null,
            'adjustment_reason' => null,
            'payment_method' => $sale['payment_method']->value,
            'payment_amount_minor' => null,
            'payment_date' => $today,
            'settlements' => [],
            'lines' => $lines,
        ]);

        $total = $draft->gross_total_minor;

        // The customer is charged what the screen showed, or not at all.
        if ($total !== $sale['expected_total_minor']) {
            throw ValidationException::withMessages([
                'expected_total_minor' => 'O total mudou desde que a venda foi apresentada. Reveja o carrinho.',
            ]);
        }

        [$tendered, $change] = $this->tender($sale, $total);

        $series = $checkout ? $checkout->series : $this->series->forEstablishment($legalEntity, $locked->establishment, $type);

        if (! $series instanceof FiscalSeries) {
            throw FiscalFinalizationBlocked::because(
                'Não há série de '.$type->label().' disponível neste estabelecimento. Peça uma série à AGT antes de vender.',
            );
        }

        if ($checkout) {
            $checkout->finish($this->issue, $draft, $user);
        } else {
            $this->issue->execute($draft, $user, $series->public_id, $draft->revision);
        }

        $posSale = PosSale::query()->create([
            'workspace_id' => $locked->workspace_id,
            'legal_entity_id' => $locked->legal_entity_id,
            'pos_session_id' => $locked->id,
            'fiscal_document_id' => $draft->id,
            'client_key' => $sale['client_key'],
            'payment_method' => $sale['payment_method'],
            'total_minor' => $total,
            'tendered_minor' => $tendered,
            'change_minor' => $change,
            'created_by_user_id' => $user->id,
        ]);

        $basis = $sale['tv_basis'] ?? null;

        if ($type === FiscalDocumentType::SalesTicket && $basis instanceof PosSalesTicketBasis) {
            activity('pos-sale')
                ->causedBy($user)
                ->performedOn($posSale)
                ->event('pos-tv-eligibility-confirmed')
                ->withProperties([
                    'legal_basis' => 'Decreto Presidencial 71/25, artigo 5.º',
                    'basis' => $basis->value,
                    'personal_purchase_confirmed' => true,
                    'invoice_not_requested_confirmed' => true,
                ])
                ->log('Condições de emissão de Talão de Venda confirmadas pelo operador.');
        }

        return $posSale->load('fiscalDocument');
    }

    /**
     * @param  Sale  $sale
     * @param  list<array<string, mixed>>  $lines
     */
    private function documentType(array $sale, array $lines): FiscalDocumentType
    {
        $type = $sale['document_type'] ?? FiscalDocumentType::InvoiceReceipt;
        $basis = $sale['tv_basis'] ?? null;
        $confirmed = $sale['tv_conditions_confirmed'] ?? false;

        if ($type === FiscalDocumentType::InvoiceReceipt && $basis === null && ! $confirmed) {
            return $type;
        }

        if ($type !== FiscalDocumentType::SalesTicket) {
            throw ValidationException::withMessages(['document_type' => 'Escolha Factura/Recibo ou Talão de Venda. As condições de TV só se aplicam a um TV.']);
        }

        if (! $basis instanceof PosSalesTicketBasis || ! $confirmed) {
            throw ValidationException::withMessages(['tv_basis' => 'Para emitir TV, indique a operação abrangida pelo artigo 5.º e confirme a compra pessoal por pessoa singular, sem pedido de factura-recibo.']);
        }

        $operation = $basis === PosSalesTicketBasis::TicketedService ? 'SG' : 'TB';

        foreach ($lines as $line) {
            if ($line['operation_type'] !== $operation) {
                throw ValidationException::withMessages(['tv_basis' => 'Os artigos não correspondem à operação escolhida para TV. Emita uma factura-recibo ou reveja o carrinho.']);
            }
        }

        return $type;
    }

    private function existing(PosSession $session, string $clientKey): ?PosSale
    {
        $existing = PosSale::query()
            ->with('fiscalDocument')
            ->where('legal_entity_id', $session->legal_entity_id)
            ->where('client_key', $clientKey)
            ->first();

        if (! $existing instanceof PosSale) {
            return null;
        }

        if ($existing->pos_session_id !== $session->id) {
            throw BillingActionRefused::because('Esta venda já foi registada noutro turno.');
        }

        $existing->replayed = true;

        return $existing;
    }

    private function savedCustomer(PosSession $session, ?string $publicId): ?Customer
    {
        if ($publicId === null) {
            return null;
        }

        $customer = Customer::query()
            ->where('public_id', $publicId)
            ->where('workspace_id', $session->workspace_id)
            ->where('legal_entity_id', $session->legal_entity_id)
            ->where('is_active', true)
            ->first();

        if (! $customer instanceof Customer) {
            throw ValidationException::withMessages([
                'customer_public_id' => 'Este cliente já não está disponível.',
            ]);
        }

        return $customer;
    }

    /**
     * @param  Sale  $sale
     * @return array{name: string, tax_identification_number: string, country_code: string, address_line: string|null}
     */
    private function customerBlock(array $sale): array
    {
        // A saved customer's own details are read by the draft; this block
        // only matters when there is none.
        if ($sale['customer'] === null) {
            return FinalConsumer::profile();
        }

        return [
            'name' => $sale['customer']['name'],
            'tax_identification_number' => $sale['customer']['tax_identification_number'],
            'country_code' => FinalConsumer::COUNTRY_CODE,
            'address_line' => null,
        ];
    }

    /**
     * What was handed over and what goes back.
     *
     * Only cash has change: every other method settles exactly the total, so a
     * tendered figure sent with a card sale is ignored.
     *
     * @param  Sale  $sale
     * @return array{0: int, 1: int}
     */
    private function tender(array $sale, int $total): array
    {
        if ($sale['payment_method'] !== PaymentMethod::Cash) {
            return [$total, 0];
        }

        $tendered = $sale['tendered_minor'];

        if ($tendered === null) {
            throw ValidationException::withMessages([
                'tendered_minor' => 'Indique o valor entregue pelo cliente.',
            ]);
        }

        if ($tendered < $total) {
            throw ValidationException::withMessages([
                'tendered_minor' => 'O valor entregue é inferior ao total da venda.',
            ]);
        }

        // Nobody hands over this much more than they owe. A barcode read into
        // the amount field does, and would otherwise print as the change.
        if ($tendered - $total > self::MAX_CHANGE_MINOR) {
            throw ValidationException::withMessages([
                'tendered_minor' => 'O valor entregue está muito acima do total. Confirme-o antes de emitir.',
            ]);
        }

        return [$tendered, $tendered - $total];
    }
}

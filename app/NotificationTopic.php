<?php

namespace App;

/**
 * The things the app tells a user about.
 *
 * Every notification names its topic, and the topic is what a user switches on
 * or off. Keeping the list here rather than deriving it from class names means
 * a notification can be renamed or replaced without silently resetting the
 * choices people already made.
 */
enum NotificationTopic: string
{
    case DocumentAccepted = 'document_accepted';
    case DocumentRejected = 'document_rejected';
    case DocumentOpened = 'document_opened';
    case PaymentReceived = 'payment_received';
    case VatRegimeChanged = 'vat_regime_changed';
    case DailyClose = 'daily_close';
    case InvoiceOverdue = 'invoice_overdue';
    case SupplierPaymentDue = 'supplier_payment_due';
    case QuoteAccepted = 'quote_accepted';
    case QuoteExpiring = 'quote_expiring';
    case RecurringDue = 'recurring_due';
    case RecurringGenerated = 'recurring_generated';
    case StockLow = 'stock_low';
    case CreditLimitExceeded = 'credit_limit_exceeded';
    case ImportCompleted = 'import_completed';
    case BillingActivity = 'billing_activity';
    case MonthlyDocumentLimit = 'monthly_document_limit';
    case SupportAccess = 'support_access';

    public function label(): string
    {
        return match ($this) {
            self::DocumentAccepted => 'Documentos aceites pela AGT',
            self::DocumentRejected => 'Documentos recusados pela AGT',
            self::DocumentOpened => 'Documentos abertos pelo cliente',
            self::PaymentReceived => 'Pagamentos recebidos',
            self::VatRegimeChanged => 'Regime de IVA',
            self::DailyClose => 'Fecho do dia',
            self::InvoiceOverdue => 'Facturas vencidas',
            self::SupplierPaymentDue => 'Pagamentos a fornecedores',
            self::QuoteAccepted => 'Orçamentos aceites',
            self::QuoteExpiring => 'Orçamentos a expirar',
            self::RecurringDue => 'Avenças de amanhã',
            self::RecurringGenerated => 'Avenças geradas',
            self::StockLow => 'Inventário no mínimo',
            self::CreditLimitExceeded => 'Clientes acima do limite',
            self::ImportCompleted => 'Importações concluídas',
            self::BillingActivity => 'Plano e pagamentos',
            self::MonthlyDocumentLimit => 'Limite mensal de documentos',
            self::SupportAccess => 'Acessos do suporte',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::DocumentAccepted => 'Quando a AGT confirma um documento comunicado. Desligado de origem: é o que acontece a quase todos, e o estado do documento já o mostra.',
            self::DocumentRejected => 'Quando a AGT recusa um documento e é preciso corrigi-lo.',
            self::DocumentOpened => 'Na primeira vez que o cliente abre a ligação do documento que lhe enviou.',
            self::PaymentReceived => 'Quando um colega emite o recibo de um pagamento de cliente.',
            self::VatRegimeChanged => 'Quando a AGT indicar um regime diferente para a empresa.',
            self::DailyClose => 'Ao fim do dia: o que vendeu, o que recebeu e o que ainda lhe devem. Só para proprietários e administradores.',
            self::SupplierPaymentDue => 'Quando se aproxima o vencimento de uma despesa com aviso activo.',
            self::InvoiceOverdue => 'No dia seguinte ao vencimento de uma factura por pagar.',
            self::QuoteAccepted => 'Quando um orçamento passa a aceite e pode virar factura.',
            self::QuoteExpiring => 'Três dias antes de um orçamento perder a validade.',
            self::RecurringDue => 'Na véspera, o que uma avença vai gerar, para saltar desta vez ou gerar já.',
            self::RecurringGenerated => 'Quando uma avença cria o documento do período.',
            self::StockLow => 'Quando um artigo desce ao nível de reposição.',
            self::CreditLimitExceeded => 'Quando a dívida de um cliente passa o limite acordado.',
            self::ImportCompleted => 'Quando um ficheiro importado acaba de ser processado.',
            self::BillingActivity => 'Activação do plano, referências e pagamentos.',
            self::MonthlyDocumentLimit => 'Quando a empresa atinge 90% e 100% do limite mensal de documentos fiscais em produção. Só para proprietários e administradores.',
            self::SupportAccess => 'Sempre que o suporte entra na sua conta.',
        };
    }

    /**
     * Whether a user may switch this topic off.
     *
     * Support access cannot be silenced: knowing when someone else opened your
     * account is not a preference, it is the reason the record exists.
     */
    public function isMandatory(): bool
    {
        return $this === self::SupportAccess;
    }

    /**
     * Who may receive it. The day's figures are the whole company's money, so
     * the daily close goes only to those who run the company; an avença's eve
     * goes to those who may act on it.
     */
    public function isFor(WorkspaceRole $role): bool
    {
        return match ($this) {
            self::SupplierPaymentDue => $role->canManageWorkspace() || $role === WorkspaceRole::Accountant,
            self::DailyClose, self::VatRegimeChanged, self::MonthlyDocumentLimit => $role->canManageWorkspace(),
            // Only those who may run an avença can be asked to skip or run one.
            self::RecurringDue => $role !== WorkspaceRole::Viewer,
            default => true,
        };
    }

    /**
     * Where a topic goes when the user has not said otherwise.
     *
     * Everything lands in the app; only what needs acting on outside the app
     * also lands in an inbox, so email stays worth reading. The phone buzzes
     * only for news about customers and money that someone can act on from
     * the phone itself.
     *
     * An acceptance by the AGT is the one exception to landing in the app. It
     * is what happens to nearly every document, so a shop issuing a hundred a
     * day got a hundred identical lines and the refusal that needed reading
     * was buried under them. The document's own status already says it was
     * validated; anyone who wants the notice as well can switch it on.
     *
     * @return array{database: bool, mail: bool, push: bool}
     */
    public function defaults(): array
    {
        // The daily close is asked for, never assumed: nothing by default.
        if ($this === self::DailyClose) {
            return ['database' => false, 'mail' => false, 'push' => false];
        }

        return [
            'database' => $this !== self::DocumentAccepted,
            'mail' => match ($this) {
                self::DocumentRejected,
                self::InvoiceOverdue,
                self::SupplierPaymentDue,
                self::CreditLimitExceeded,
                self::ImportCompleted,
                self::BillingActivity,
                self::VatRegimeChanged,
                self::MonthlyDocumentLimit,
                self::SupportAccess => true,
                default => false,
            },
            'push' => match ($this) {
                self::DocumentRejected,
                self::DocumentOpened,
                self::PaymentReceived,
                self::InvoiceOverdue,
                self::SupplierPaymentDue,
                self::QuoteAccepted,
                self::RecurringDue,
                self::CreditLimitExceeded,
                self::VatRegimeChanged,
                self::MonthlyDocumentLimit,
                self::SupportAccess => true,
                default => false,
            },
        ];
    }

    /**
     * How urgent the topic reads in a list.
     *
     * @return 'critical'|'warning'|'success'|'neutral'
     */
    public function tone(): string
    {
        return match ($this) {
            self::DocumentRejected, self::CreditLimitExceeded => 'critical',
            self::InvoiceOverdue, self::SupplierPaymentDue, self::QuoteExpiring, self::StockLow, self::VatRegimeChanged, self::MonthlyDocumentLimit => 'warning',
            self::DocumentAccepted, self::QuoteAccepted, self::PaymentReceived => 'success',
            default => 'neutral',
        };
    }

    /**
     * The topics a user can configure, in the order the settings page shows
     * them: what needs acting on first.
     *
     * @return list<self>
     */
    public static function configurable(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $topic): bool => ! $topic->isMandatory(),
        ));
    }
}

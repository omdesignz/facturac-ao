<?php

namespace App\Actions;

use App\Billing\SubscriptionAccess;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\ProductionSetup;
use App\Fiscal\Documents\FiscalDocumentRegister;
use App\Fiscal\IssuingVerification;
use App\FiscalDocumentType;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\NotificationFeed;
use App\SubscriptionFeature;
use Illuminate\Support\Facades\Gate;

/**
 * Live setup and permissions for the phone, shared by Hoje and the individual
 * setup endpoints. An invoice submission still makes its own checks.
 */
final readonly class MobileHomeContext
{
    public function __construct(
        private ProductionSetup $progress,
        private SubscriptionAccess $subscription,
        private CreateMobileInvoice $invoices,
        private NotificationFeed $feed,
        private FiscalDocumentRegister $register,
    ) {}

    /**
     * Only the five records shown on the first screen. Keep permissions and
     * unread counts outside the data that may be kept on the phone offline.
     *
     * @return array{home: array<string, mixed>, recent: list<array<string, mixed>>}
     */
    public function overview(Workspace $workspace, LegalEntity $legalEntity, User $user): array
    {
        $canRead = Gate::forUser($user)->allows('viewAny', FiscalDocument::class);

        return [
            'home' => [
                'company' => $this->company($workspace, $user),
                'invoice' => $this->invoice($legalEntity, $user),
                'unread' => $this->feed->unreadCount($user, $workspace->id),
            ],
            'recent' => $canRead
                ? array_values($this->register->mobileRows($legalEntity)->limit(5)->get()->map($this->register->mobileRow(...))->all())
                : [],
        ];
    }

    /** @return array<string, mixed> */
    public function company(Workspace $workspace, User $user): array
    {
        $setup = $this->progress->forWorkspace($workspace, $user);
        $canContinue = $setup['next_step'] === 'security'
            || ($setup['next_step'] !== 'permission' && $user->can('update', $workspace));

        return [
            ...$setup,
            'workspace_public_id' => $workspace->public_id,
            'company_name' => $workspace->name,
            'continue_url' => $canContinue ? route('company-setup.show', $workspace) : null,
            'help' => $canContinue ? null : 'Peça ao administrador da empresa para concluir este passo.',
        ];
    }

    /** @return array<string,mixed> */
    public function invoice(LegalEntity $legalEntity, User $user, bool $includeSeries = false): array
    {
        $canCreate = Gate::forUser($user)->allows('create', FiscalDocument::class);
        $access = $canCreate ? $this->subscription->status($legalEntity->workspace_id) : null;
        $invoicing = $access['features'][SubscriptionFeature::Invoicing->value] ?? false;
        $today = now('Africa/Luanda');
        $available = $invoicing ? ProductionSeries::available($legalEntity, $today)
            ->filter(fn (FiscalSeries $series): bool => $series->document_type === FiscalDocumentType::Invoice) : collect();
        $blocked = $available->isNotEmpty() ? EstablishmentRepresentatives::blocked($user, $legalEntity) : [];
        $manager = $available->isNotEmpty() && ProductionSeries::canApprove($user, $legalEntity);
        $canApprove = $manager && $available->contains(fn (FiscalSeries $series): bool => ! isset($blocked[$series->establishment->public_id]));
        $limit = $canApprove ? $this->subscription->issuanceLimitReason('production', $access['document_usage']) : null;
        $reason = match (true) {
            ! $canCreate => 'A sua função nesta empresa não permite criar facturas.',
            ! $invoicing => 'O plano actual não inclui facturação. Veja a assinatura em facturac.ao.',
            ! IssuingVerification::satisfiedBy($user, $legalEntity->workspace_id) => 'Para emitir, active a autenticação em dois passos em facturac.ao. Pode guardar rascunhos.',
            $canApprove => $limit ?? 'A série exige aprovação do representante no dispositivo. Continue em facturac.ao.',
            $available->isNotEmpty() => 'Guarde um rascunho para o representante aprovar em facturac.ao.',
            ($environment = $this->invoices->issuingEnvironment($legalEntity)) === null => 'Não há série de Factura disponível. Pode guardar rascunhos.',
            default => $this->subscription->issuanceLimitReason($environment, $access['document_usage']),
        };

        return ['can_create' => $invoicing, 'can_issue' => $reason === null, 'reason' => $reason,
            ...($includeSeries ? ['company_public_id' => $legalEntity->public_id,
                'can_request_approval' => $canApprove && $limit === null && IssuingVerification::satisfiedBy($user, $legalEntity->workspace_id),
                'approval_series' => $available->map(fn (FiscalSeries $row): array => [
                    ...ProductionSeries::summary($row, $today),
                    'approval_allowed' => $manager && ! isset($blocked[$row->establishment->public_id]),
                ])->values()->all()] : [])];
    }
}

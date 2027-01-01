<?php

use App\FiscalDocumentType;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AgentConsentController;
use App\Http\Controllers\AgentSettingsController;
use App\Http\Controllers\AgtConnectionCheckController;
use App\Http\Controllers\AgtConnectionController;
use App\Http\Controllers\AgtInboxController;
use App\Http\Controllers\AgtSeriesRequestController;
use App\Http\Controllers\AgtSeriesSyncController;
use App\Http\Controllers\AgtSubmissionController;
use App\Http\Controllers\AgtSubmissionRefreshController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AndroidAssetLinksController;
use App\Http\Controllers\AppleAppSiteAssociationController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\BillingCheckoutController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BillingCouponPreviewController;
use App\Http\Controllers\BillingCouponRedemptionController;
use App\Http\Controllers\CatalogueItemController;
use App\Http\Controllers\CompanyBankDetailsController;
use App\Http\Controllers\CompanyDocumentSampleController;
use App\Http\Controllers\CompanyLogoController;
use App\Http\Controllers\CompanySetupHandoffController;
use App\Http\Controllers\CookieConsentController;
use App\Http\Controllers\CurrentWorkspaceController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerFollowUpController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\CustomerPriceController;
use App\Http\Controllers\CustomerProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataImportCancellationController;
use App\Http\Controllers\DataImportCommitController;
use App\Http\Controllers\DataImportController;
use App\Http\Controllers\DataImportMappingController;
use App\Http\Controllers\DataImportTemplateController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\DeviceApprovalController;
use App\Http\Controllers\DeviceCheckoutController;
use App\Http\Controllers\DocumentPackController;
use App\Http\Controllers\EstablishmentController;
use App\Http\Controllers\EstablishmentRepresentativeController;
use App\Http\Controllers\FiscalDocumentBulkDownloadController;
use App\Http\Controllers\FiscalDocumentController;
use App\Http\Controllers\FiscalDocumentDeliveryController;
use App\Http\Controllers\FiscalDocumentIndexController;
use App\Http\Controllers\FiscalDocumentIssueController;
use App\Http\Controllers\FiscalDocumentPrintController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\GoogleSignInSettingController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\HostedPaymentResumeController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InboxDecisionSimulationController;
use App\Http\Controllers\InboxHistoryController;
use App\Http\Controllers\IntegrationContractController;
use App\Http\Controllers\IntegrationSettingsController;
use App\Http\Controllers\IssuingVerificationController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LegalDocumentController;
use App\Http\Controllers\MonthEndController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PayableController;
use App\Http\Controllers\PaymentReminderController;
use App\Http\Controllers\PlatformRevenueController;
use App\Http\Controllers\PlatformSettingController;
use App\Http\Controllers\PortalManagementController;
use App\Http\Controllers\PosCashMovementController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PosRegisterController;
use App\Http\Controllers\PosSaleController;
use App\Http\Controllers\PosSaleReceiptController;
use App\Http\Controllers\PosSessionCloseController;
use App\Http\Controllers\PosSessionController;
use App\Http\Controllers\PriceListController;
use App\Http\Controllers\PublicFooterController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\RenewWorkSessionController;
use App\Http\Controllers\SaftExportController;
use App\Http\Controllers\SaftIndexController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SocialAuthenticationController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SubscriptionCouponController;
use App\Http\Controllers\SubscriptionPackageController;
use App\Http\Controllers\SupplyController;
use App\Http\Controllers\SupportCompanyController;
use App\Http\Controllers\SupportComplaintController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\SupportSeriesController;
use App\Http\Controllers\TaxpayerAssociationController;
use App\Http\Controllers\TaxpayerKeyController;
use App\Http\Controllers\TaxpayerLookupController;
use App\Http\Controllers\TermsAcceptanceController;
use App\Http\Controllers\TransactionReportController;
use App\Http\Controllers\TransportDocumentCancellationController;
use App\Http\Controllers\TransportDocumentController;
use App\Http\Controllers\TransportDocumentIssueController;
use App\Http\Controllers\TransportDocumentPrintController;
use App\Http\Controllers\UserGuideController;
use App\Http\Controllers\WiPayReconciliationController;
use App\Http\Controllers\WiPaySettingController;
use App\Http\Controllers\WorkSessionPreferenceController;
use App\Http\Controllers\WorkspaceInvitationController;
use App\Http\Controllers\WorkspaceSetupController;
use App\Http\Middleware\KeepBillingCheckoutOpen;
use App\Http\Middleware\ProtectCustomerPortal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public: the first thing a visitor without an account can see.
Route::get('/', LandingController::class)->name('home');
Route::get('/partilhar', [PublicFooterController::class, 'share'])->name('share');
Route::get('/pagamentos/imagem/{image}', [PublicFooterController::class, 'show'])
    ->whereUuid('image')->name('footer.payment');

Route::get('/developers/contracts/{contract}', IntegrationContractController::class)
    ->middleware('throttle:60,1')->name('integrations.contract');

// Read by Apple, which needs it before the iPhone app may use passkeys here.
Route::get('/.well-known/apple-app-site-association', AppleAppSiteAssociationController::class)
    ->name('apple-app-site-association');

Route::get('/.well-known/assetlinks.json', AndroidAssetLinksController::class)
    ->name('android-asset-links');

// Public on purpose: someone deciding whether to sign up has to be able to read
// the terms before they have an account.
Route::get('/{slug}', [LegalDocumentController::class, 'show'])
    ->whereIn('slug', ['privacidade', 'termos', 'cookies'])
    ->name('legal.show');

Route::middleware([ProtectCustomerPortal::class, 'throttle:90,1,portal-requests'])->controller(CustomerPortalController::class)->name('customer-portal.')->prefix('portal')->group(function (): void {
    Route::get('/', 'show')->name('index');
    Route::post('/abrir', 'enter')->middleware('throttle:12,1,portal-login')->name('enter');
    Route::prefix('/{grant}')->whereUlid('grant')->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::get('/conta', 'account')->name('account');
        Route::delete('/sair', 'logout')->name('logout');
        Route::get('/documentos/{document}', 'document')->whereUlid('document')->name('document');
        Route::get('/extracto/{currency}', 'statement')->where('currency', '[A-Z]{3}')->name('statement');
        Route::get('/orcamentos/{quote}', 'quote')->whereUlid('quote')->name('quote');
        Route::post('/documentos/{document}/pedidos', 'submit')->whereUlid('document')->middleware('throttle:10,1,portal-submit')->name('submit');
        Route::post('/orcamentos/{quote}/resposta', 'answer')->whereUlid('quote')->middleware('throttle:20,1,portal-reply')->name('answer');
    });
});

// The customer who received the document has no account, so the signature on
// the link is what authorises it. Someone signed in reaches the same page
// through the workspace check inside the controller.
Route::get('/documentos/{fiscalDocument}', FiscalDocumentPrintController::class)
    ->middleware('throttle:60,1')
    ->name('documents.print');
Route::get('/documentos/{fiscalDocument}/pdf', [FiscalDocumentPrintController::class, 'pdf'])
    ->middleware('throttle:60,1')
    ->name('documents.pdf');

// Read at a checkpoint from the QR on the driver's phone: whoever stops the
// goods has no account, so the signature on the link is what authorises it.
Route::get('/guias/{transportDocument}/partilhada', [TransportDocumentPrintController::class, 'shared'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('transport-documents.shared');

// Answerable without an account: the banner is shown before sign-in too.
Route::post('/cookie-consent', [CookieConsentController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('cookie-consent.store');

Route::middleware('guest')->group(function (): void {
    Route::get('/auth/google/redirect', [SocialAuthenticationController::class, 'redirect'])
        ->middleware('throttle:30,1')
        ->name('social.google.redirect');
    Route::get('/auth/google/callback', [SocialAuthenticationController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('social.google.callback');
});

// Only "auth": during an impersonation this is called as the customer, and the
// way out must not depend on the state of their account.
Route::delete('/impersonation', [ImpersonationController::class, 'destroy'])
    ->middleware('auth')
    ->name('support.impersonation.destroy');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(['password.confirm:password.confirm,300', 'cache.headers:private;no_store', 'throttle:20,1,team-invitation'])
        ->whereUlid('invitation')->group(function (): void {
            Route::get('/convites/{invitation}', [WorkspaceInvitationController::class, 'show'])->name('team.invitation');
            Route::post('/convites/{invitation}/aceitar', [WorkspaceInvitationController::class, 'accept'])->name('team.accept');
        });

    Route::middleware(['workspace', 'mfa', 'password.confirm:password.confirm,300', 'cache.headers:private;no_store', 'throttle:30,1,team-settings'])
        ->group(function (): void {
            Route::get('/estabelecimentos/representantes', [EstablishmentRepresentativeController::class, 'index'])
                ->name('representatives.index');
            Route::put('/estabelecimentos/{establishment}/representantes', [EstablishmentRepresentativeController::class, 'update'])
                ->whereUlid('establishment')->name('representatives.update');
            Route::post('/equipa/convites', [WorkspaceInvitationController::class, 'store'])
                ->middleware('throttle:8,10,invite-administrator')->name('team.invite');
            Route::delete('/equipa/convites/{invitation}', [WorkspaceInvitationController::class, 'destroy'])
                ->whereUlid('invitation')->name('team.cancel');
            Route::delete('/equipa/administradores/{member}', [WorkspaceInvitationController::class, 'revoke'])
                ->where('member', '[a-f0-9]{64}')->name('team.revoke');
        });

    Route::get('/company-setup/{workspace}', [CompanySetupHandoffController::class, 'show'])
        ->middleware('cache.headers:private;no_store')->name('company-setup.show');
    Route::put('/company-setup/{workspace}', [CompanySetupHandoffController::class, 'update'])
        ->name('company-setup.update');

    Route::get('/workspace/setup', [WorkspaceSetupController::class, 'create'])
        ->middleware('cache.headers:private;no_store')->name('workspace.setup');
    Route::post('/workspace/setup', [WorkspaceSetupController::class, 'store'])
        ->name('workspace.store');

    // Outside the workspace scope on purpose: support staff troubleshoot
    // accounts in tenants they are not members of.
    Route::middleware('support')->prefix('support')->group(function (): void {
        Route::get('/', [SupportController::class, 'index'])->name('support.index');
        Route::post('/impersonation/{user}', [ImpersonationController::class, 'store'])
            ->middleware(['password.confirm', 'throttle:10,1'])
            ->name('support.impersonation.store');

        Route::get('/empresas', [SupportCompanyController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.companies.index');
        Route::get('/empresas/excel', [SupportCompanyController::class, 'exportExcel'])
            ->middleware(['throttle:6,1,company-directory-export', 'cache.headers:private;no_store'])
            ->name('support.companies.export-excel');
        Route::patch('/empresas/{workspace}/classificacao', [SupportCompanyController::class, 'review'])
            ->middleware('throttle:30,1,company-directory-review')
            ->name('support.companies.review');
        Route::middleware(['mfa', 'password.confirm:password.confirm,300', 'cache.headers:private;no_store'])->group(function (): void {
            Route::get('/empresas/{workspace}/{company}/series', [SupportSeriesController::class, 'show'])
                ->whereUlid(['workspace', 'company'])->name('support.companies.series');
            Route::patch('/empresas/{workspace}/{company}/series/{series}', [SupportSeriesController::class, 'repair'])
                ->whereUlid(['workspace', 'company', 'series'])->middleware('throttle:10,1,repair-series')
                ->name('support.companies.repair-series');
        });

        Route::get('/reclamacoes', [SupportComplaintController::class, 'index'])
            ->name('support.complaints.index');
        Route::put('/reclamacoes/{complaint}', [SupportComplaintController::class, 'update'])
            ->name('support.complaints.update');

        Route::get('/definicoes', [PlatformSettingController::class, 'edit'])
            ->name('support.settings.edit');
        Route::put('/definicoes', [PlatformSettingController::class, 'update'])
            ->middleware('password.confirm')
            ->name('support.settings.update');
        Route::post('/definicoes/rodape', [PublicFooterController::class, 'update'])
            ->middleware(['password.confirm', 'throttle:15,1'])
            ->name('support.settings.footer');
        Route::get('/definicoes/rodape/{image}', [PublicFooterController::class, 'preview'])
            ->whereUuid('image')->name('support.settings.preview');

        Route::middleware(['can:manage-google-sign-in', 'mfa', 'password.confirm:password.confirm,300', 'cache.headers:private;no_store'])->group(function (): void {
            Route::get('/google', [GoogleSignInSettingController::class, 'edit'])->name('support.google.edit');
            Route::put('/google', [GoogleSignInSettingController::class, 'update'])
                ->middleware('throttle:10,1,google-settings')->name('support.google.update');
        });

        Route::middleware(['can:manage-wipay', 'mfa', 'password.confirm:password.confirm,300', 'cache.headers:private;no_store'])->group(function (): void {
            Route::get('/wipay', [WiPaySettingController::class, 'edit'])->name('support.wipay.edit');
            Route::get('/wipay/reconciliacoes', [WiPayReconciliationController::class, 'index'])
                ->name('support.wipay.reconciliations.index');
            Route::post('/wipay/reconciliacoes/{payment}', [WiPayReconciliationController::class, 'store'])
                ->whereUlid('payment')->middleware('throttle:10,1,wipay-reconcile')
                ->name('support.wipay.reconciliations.store');
            Route::post('/wipay/verify', [WiPaySettingController::class, 'verify'])
                ->middleware('throttle:5,1,wipay-verify')->name('support.wipay.verify');
            Route::put('/wipay', [WiPaySettingController::class, 'update'])
                ->middleware('throttle:10,1,wipay-settings')->name('support.wipay.update');
        });

        Route::get('/receitas', [PlatformRevenueController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.revenue.index');
        Route::get('/receitas/excel', [PlatformRevenueController::class, 'exportExcel'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.revenue.export-excel');
        Route::get('/receitas/planos/{plan}/{period?}', [PlatformRevenueController::class, 'plan'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.revenue.plan');

        Route::get('/pacotes', [SubscriptionPackageController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.packages.index');
        Route::post('/pacotes', [SubscriptionPackageController::class, 'store'])
            ->middleware('password.confirm')
            ->name('support.packages.store');
        Route::put('/pacotes/{package}', [SubscriptionPackageController::class, 'update'])
            ->middleware('password.confirm')
            ->name('support.packages.update');
        Route::delete('/pacotes/{package}', [SubscriptionPackageController::class, 'destroy'])
            ->middleware('password.confirm')
            ->name('support.packages.destroy');

        Route::get('/documentos-extra', [DocumentPackController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.document-packs.index');
        Route::get('/documentos-extra/{pack}/vendas', [DocumentPackController::class, 'sales'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.document-packs.sales');
        Route::get('/documentos-extra/vendas/excel/{pack?}', [DocumentPackController::class, 'exportSales'])
            ->middleware('cache.headers:private;no_store')
            ->name('support.document-packs.export-sales');
        Route::post('/documentos-extra', [DocumentPackController::class, 'store'])
            ->middleware('password.confirm')
            ->name('support.document-packs.store');
        Route::put('/documentos-extra/{pack}', [DocumentPackController::class, 'update'])
            ->middleware('password.confirm')
            ->name('support.document-packs.update');
        Route::delete('/documentos-extra/{pack}', [DocumentPackController::class, 'destroy'])
            ->middleware('password.confirm')
            ->name('support.document-packs.destroy');

        Route::get('/cupoes', [SubscriptionCouponController::class, 'index'])
            ->middleware(['password.confirm', 'cache.headers:private;no_store'])
            ->name('support.coupons.index');
        Route::post('/cupoes', [SubscriptionCouponController::class, 'store'])
            ->middleware('password.confirm')
            ->name('support.coupons.store');
        Route::post('/cupoes/{coupon}/empresas', [SubscriptionCouponController::class, 'assignment'])
            ->middleware(['password.confirm', 'throttle:30,1'])
            ->name('support.coupons.assignment');
        Route::put('/cupoes/{coupon}', [SubscriptionCouponController::class, 'update'])
            ->middleware('password.confirm')
            ->name('support.coupons.update');
        Route::delete('/cupoes/{coupon}', [SubscriptionCouponController::class, 'destroy'])
            ->middleware('password.confirm')
            ->name('support.coupons.destroy');
    });

    Route::post('/termos/aceitar', [TermsAcceptanceController::class, 'store'])
        ->name('legal.terms.accept');

    // Outside the workspace scope: someone whose workspace setup is stuck is
    // exactly the person who most needs to reach support.
    Route::get('/ajuda/guia', [UserGuideController::class, 'index'])->name('help.guide.index');
    Route::get('/ajuda/guia/pdf', [UserGuideController::class, 'pdf'])
        ->middleware('throttle:10,1')->name('help.guide.pdf');

    Route::get('/ajuda', [HelpController::class, 'index'])->name('help.index');
    Route::post('/ajuda/reclamacoes', [HelpController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('help.complaints.store');

    Route::middleware(['workspace', 'mfa', 'cache.headers:private;no_store', 'throttle:40,1,agent-settings'])->name('agents.')->group(function (): void {
        Route::get('/settings/agents', [AgentSettingsController::class, 'index'])->name('index');
        Route::delete('/settings/agents/{connection}/permissions/{ability}', [AgentSettingsController::class, 'removePermission'])->whereUlid('connection')->name('removePermission');
        Route::delete('/settings/agents/{connection}', [AgentSettingsController::class, 'destroy'])->whereUlid('connection')->name('destroy');
        Route::middleware('password.confirm:password.confirm,300')->group(function (): void {
            Route::get('/oauth/authorize', [AgentConsentController::class, 'show'])->name('consent');
            Route::post('/oauth/authorize', [AgentConsentController::class, 'decide'])->name('decide');
            Route::get('/settings/agents/tasks/{task}', [AgentSettingsController::class, 'show'])->whereUlid('task')->name('tasks.show');
            Route::post('/settings/agents/tasks/{task}', [AgentSettingsController::class, 'decide'])->whereUlid('task')->name('tasks.decide');
        });
    });

    Route::middleware(['workspace', 'mfa', 'cache.headers:private;no_store', 'throttle:20,1'])->prefix('settings/integrations')->name('integrations.settings.')->group(function (): void {
        Route::get('/', [IntegrationSettingsController::class, 'index'])->name('index');
        Route::middleware('password.confirm:password.confirm,300')->group(function (): void {
            Route::get('/confirm', [IntegrationSettingsController::class, 'reauthenticate'])->name('reauthenticate');
            Route::post('/', [IntegrationSettingsController::class, 'store'])->name('store');
            Route::post('/{integrationPublicId}/credentials/{credentialPublicId}/rotate', [IntegrationSettingsController::class, 'rotate'])->name('rotate');
            Route::post('/{integrationPublicId}/credentials', [IntegrationSettingsController::class, 'replace'])->name('replace');
        });
        Route::delete('/{integrationPublicId}/credentials/{credentialPublicId}', [IntegrationSettingsController::class, 'destroy'])->name('revoke-credential');
        Route::delete('/{integrationPublicId}', [IntegrationSettingsController::class, 'destroy'])->name('destroy');
    });

    Route::middleware(['workspace', 'subscription'])->group(function (): void {
        Route::post('/session/renew', RenewWorkSessionController::class)
            ->name('session.renew');
        Route::put('/settings/work-session', WorkSessionPreferenceController::class)
            ->name('settings.work-session.update');
        Route::put('/settings/notifications', NotificationPreferenceController::class)
            ->name('settings.notifications.update');
        Route::get('/settings/conta', [AccountController::class, 'show'])
            ->middleware('password.confirm')
            ->name('settings.account');
        Route::post('/settings/conta/exportar', [AccountController::class, 'export'])
            ->middleware(['password.confirm', 'throttle:5,10'])
            ->name('settings.account.export');
        // Irreversible for the person doing it, so it asks for the password
        // again however recently they signed in.
        Route::delete('/settings/conta', [AccountController::class, 'destroy'])
            ->middleware(['password.confirm', 'throttle:5,60'])
            ->name('settings.account.destroy');

        Route::delete('/settings/sessions/others', [SessionController::class, 'destroyOthers'])
            ->middleware('password.confirm')
            ->name('settings.sessions.destroy-others');
        Route::delete('/settings/sessions/{session}', [SessionController::class, 'destroy'])
            ->middleware('password.confirm')
            ->name('settings.sessions.destroy');

        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/pesquisa', GlobalSearchController::class)
            ->middleware(['throttle:90,1', 'cache.headers:private;no_store'])
            ->name('search');
        Route::get('/analises', AnalyticsController::class)->name('analytics.index');
        Route::get('/relatorios/exportar', [TransactionReportController::class, 'index'])->middleware('cache.headers:private;no_store')->name('transaction-reports.index');
        Route::get('/relatorios/exportar/previa', [TransactionReportController::class, 'preview'])->middleware(['cache.headers:private;no_store', 'throttle:60,1'])->name('transaction-reports.preview');
        Route::get('/relatorios/exportar/historico', [TransactionReportController::class, 'history'])->middleware('throttle:60,1')->name('transaction-reports.history');
        Route::get('/relatorios/exportar/ficheiros/{transactionExport}', [TransactionReportController::class, 'file'])->middleware('throttle:30,1')->name('transaction-reports.file');
        Route::post('/relatorios/exportar/excel', [TransactionReportController::class, 'download'])->middleware('throttle:6,1')->name('transaction-reports.download');
        Route::put('/customers/{customer}/follow-up', [CustomerFollowUpController::class, 'update'])->name('customers.follow-up.update');
        Route::post('/agt/consultar-nif', TaxpayerLookupController::class)
            ->middleware(['throttle:10,1,agt-nif-minute', 'throttle:120,1440,agt-nif-day'])->name('agt.nif');
        Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding');
        Route::delete('/onboarding/lembrete', [OnboardingController::class, 'cancelReminder'])
            ->middleware('throttle:10,1,profile-reminder')->name('onboarding.reminder.destroy');
        Route::put('/onboarding', [OnboardingController::class, 'update'])->middleware('throttle:10,1,company-profile')->name('onboarding.update');
        Route::put('/onboarding/contacto', [OnboardingController::class, 'updateContact'])
            ->middleware('throttle:10,1,company-contact')->name('onboarding.contact');
        Route::put('/current-workspace/{workspace}', [CurrentWorkspaceController::class, 'update'])
            ->name('workspace.current.update');
        Route::get('/settings/security', SecurityController::class)
            ->middleware('password.confirm')
            ->name('settings.security');
        Route::put('/settings/security/emissao', IssuingVerificationController::class)
            ->middleware(['password.confirm', 'throttle:6,1'])
            ->name('settings.issuing-verification.update');
        Route::get('/settings/billing', BillingController::class)
            ->middleware('cache.headers:private;no_store')
            ->name('billing.show');
        Route::post('/settings/billing/checkout', BillingCheckoutController::class)
            ->middleware(['mfa', KeepBillingCheckoutOpen::class, 'password.confirm', 'throttle:6,1'])
            ->name('billing.checkout');
        Route::post('/settings/billing/documents', BillingCheckoutController::class)
            ->middleware(['mfa', KeepBillingCheckoutOpen::class, 'password.confirm', 'throttle:6,1'])
            ->name('billing.documents');
        Route::post('/settings/billing/establishments', BillingCheckoutController::class)
            ->middleware(['mfa', KeepBillingCheckoutOpen::class, 'password.confirm', 'throttle:6,1'])
            ->name('billing.establishments');
        Route::post('/settings/billing/coupon', BillingCouponPreviewController::class)
            ->middleware('throttle:10,1')
            ->name('billing.coupon.preview');
        Route::post('/settings/billing/coupon/redeem', BillingCouponRedemptionController::class)
            ->middleware(['mfa', KeepBillingCheckoutOpen::class, 'password.confirm', 'throttle:6,1'])
            ->name('billing.coupon.redeem');
        Route::post('/settings/billing/payments/{payment}/resume', HostedPaymentResumeController::class)
            ->middleware(['mfa', KeepBillingCheckoutOpen::class, 'password.confirm', 'throttle:6,1'])
            ->name('billing.payments.resume');

        Route::get('/customers', [CustomerController::class, 'index'])
            ->name('customers.index');
        Route::post('/customers', [CustomerController::class, 'store'])
            ->name('customers.store');
        Route::get('/customers/{customer}', [CustomerProfileController::class, 'show'])
            ->name('customers.show');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])
            ->name('customers.update');
        Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])
            ->name('customers.destroy');
        Route::post('/customers/{customer}/precos', [CustomerPriceController::class, 'store'])
            ->name('customers.prices.store');
        Route::delete('/customers/{customer}/precos/{price}', [CustomerPriceController::class, 'destroy'])
            ->name('customers.prices.destroy');

        Route::get('/notificacoes', [NotificationController::class, 'index'])
            ->name('notifications.index');
        Route::get('/notificacoes/recentes', [NotificationController::class, 'recent'])
            ->middleware(['cache.headers:private;no_store', 'throttle:20,1,notification-feed'])
            ->name('notifications.recent');
        Route::post('/notificacoes/lidas', [NotificationController::class, 'readAll'])
            ->name('notifications.read-all');
        Route::delete('/notificacoes/lidas', [NotificationController::class, 'destroyRead'])
            ->name('notifications.clear-read');
        Route::post('/notificacoes/{notification}', [NotificationController::class, 'read'])
            ->name('notifications.read');

        Route::get('/saft', SaftIndexController::class)
            ->middleware('cache.headers:private;no_store')
            ->name('saft.index');
        Route::get('/saft/exportar', SaftExportController::class)
            ->middleware('throttle:10,5')
            ->name('saft.export');

        Route::put('/empresa/dados-bancarios', [CompanyBankDetailsController::class, 'update'])
            ->name('company.bank-details.update');

        Route::get('/empresa/{workspacePublicId}/amostras/{type}.pdf', CompanyDocumentSampleController::class)
            ->whereUlid('workspacePublicId')
            ->whereIn('type', array_column(FiscalDocumentType::issuable(), 'value'))
            ->middleware('throttle:36,1,document-samples')->name('company.sample');
        Route::get('/empresa/logotipo', [CompanyLogoController::class, 'show'])
            ->name('company.logo.show');
        Route::get('/empresa/logotipo/amostra/{kind}', [CompanyLogoController::class, 'preview'])
            ->whereIn('kind', ['factura', 'recibo'])
            ->middleware('throttle:24,1')->name('company.logo.preview');
        Route::post('/empresa/logotipo', [CompanyLogoController::class, 'store'])
            ->name('company.logo.store');
        Route::delete('/empresa/logotipo', [CompanyLogoController::class, 'destroy'])
            ->name('company.logo.destroy');

        Route::get('/estabelecimentos', [EstablishmentController::class, 'index'])
            ->name('establishments.index');
        Route::post('/estabelecimentos', [EstablishmentController::class, 'store'])
            ->name('establishments.store');
        Route::put('/estabelecimentos/{establishment}', [EstablishmentController::class, 'update'])
            ->name('establishments.update');
        Route::delete('/estabelecimentos/{establishment}', [EstablishmentController::class, 'destroy'])
            ->name('establishments.destroy');

        Route::get('/tabelas-de-precos', [PriceListController::class, 'index'])
            ->name('price-lists.index');
        Route::post('/tabelas-de-precos', [PriceListController::class, 'store'])
            ->name('price-lists.store');
        Route::put('/tabelas-de-precos/{priceList}', [PriceListController::class, 'update'])
            ->name('price-lists.update');
        Route::delete('/tabelas-de-precos/{priceList}', [PriceListController::class, 'destroy'])
            ->name('price-lists.destroy');
        Route::post('/tabelas-de-precos/{priceList}/precos', [PriceListController::class, 'storePrices'])
            ->name('price-lists.prices.store');

        Route::get('/catalogue', [CatalogueItemController::class, 'index'])
            ->name('catalogue.index');
        Route::post('/catalogue', [CatalogueItemController::class, 'store'])
            ->name('catalogue.store');
        Route::put('/catalogue/{catalogueItem}', [CatalogueItemController::class, 'update'])
            ->name('catalogue.update');
        Route::delete('/catalogue/{catalogueItem}', [CatalogueItemController::class, 'destroy'])
            ->name('catalogue.destroy');

        Route::get('/inventario', [StockController::class, 'index'])
            ->name('stock.index');
        Route::post('/inventario/movimentos', [StockController::class, 'store'])
            ->name('stock.movements.store');
        // The page was called Existências; links already sent in notifications
        // (with their ?search=) and bookmarks keep working.
        Route::get('/existencias', fn (Request $request): RedirectResponse => redirect()
            ->route('stock.index', $request->query(), 301));

        Route::get('/dividas', DebtController::class)->name('debts.index');
        Route::get('/dividas/{customer}/lembrete', [PaymentReminderController::class, 'show'])
            ->name('debts.reminder.show');
        Route::post('/dividas/{customer}/lembrete', [PaymentReminderController::class, 'store'])
            ->middleware('throttle:60,1')
            ->name('debts.reminder.store');
        Route::post('/dividas/{customer}/lembrete/whatsapp', [PaymentReminderController::class, 'whatsapp'])
            ->middleware('throttle:60,1')
            ->name('debts.reminder.whatsapp');

        Route::get('/avencas', [RecurringInvoiceController::class, 'index'])
            ->name('recurring.index');
        Route::post('/avencas', [RecurringInvoiceController::class, 'store'])
            ->name('recurring.store');
        Route::put('/avencas/{recurringInvoice}', [RecurringInvoiceController::class, 'update'])
            ->name('recurring.update');
        Route::delete('/avencas/{recurringInvoice}', [RecurringInvoiceController::class, 'destroy'])
            ->name('recurring.destroy');
        Route::post('/avencas/gerar', [RecurringInvoiceController::class, 'run'])
            ->middleware('throttle:6,1')
            ->name('recurring.run');

        Route::get('/orcamentos', [QuoteController::class, 'index'])
            ->name('quotes.index');
        Route::get('/orcamentos/novo', [QuoteController::class, 'create'])
            ->name('quotes.create');
        Route::post('/orcamentos', [QuoteController::class, 'store'])
            ->name('quotes.store');
        Route::get('/orcamentos/{quote}', [QuoteController::class, 'edit'])
            ->name('quotes.edit');
        Route::put('/orcamentos/{quote}', [QuoteController::class, 'update'])
            ->name('quotes.update');
        Route::put('/orcamentos/{quote}/estado', [QuoteController::class, 'transition'])
            ->name('quotes.transition');
        Route::post('/orcamentos/{quote}/facturar', [QuoteController::class, 'convert'])
            ->name('quotes.convert');

        Route::get('/guias', [TransportDocumentController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('transport-documents.index');
        Route::get('/guias/nova', [TransportDocumentController::class, 'create'])
            ->name('transport-documents.create');
        Route::post('/guias', [TransportDocumentController::class, 'store'])
            ->name('transport-documents.store');
        Route::get('/guias/{transportDocument}/editar', [TransportDocumentController::class, 'edit'])
            ->name('transport-documents.edit');
        Route::put('/guias/{transportDocument}', [TransportDocumentController::class, 'update'])
            ->name('transport-documents.update');
        Route::post('/guias/{transportDocument}/emitir', TransportDocumentIssueController::class)
            ->middleware(['mfa:issuing', 'password.confirm', 'throttle:10,1'])
            ->name('transport-documents.issue');
        Route::post('/guias/{transportDocument}/anular', TransportDocumentCancellationController::class)
            ->middleware(['mfa', 'password.confirm', 'throttle:10,1'])
            ->name('transport-documents.cancel');
        Route::get('/guias/{transportDocument}/imprimir', [TransportDocumentPrintController::class, 'show'])
            ->name('transport-documents.print');
        Route::get('/guias/{transportDocument}/pdf', [TransportDocumentPrintController::class, 'pdf'])
            ->name('transport-documents.pdf');

        Route::get('/documentos', FiscalDocumentIndexController::class)
            ->middleware('cache.headers:private;no_store')
            ->name('documents.index');
        Route::get('/documentos-em-lote/pdf', FiscalDocumentBulkDownloadController::class)
            ->middleware('throttle:10,1')
            ->name('documents.bulk-pdf');
        Route::get('/documents/invoices/create', [FiscalDocumentController::class, 'create'])
            ->name('invoices.create');
        Route::post('/documents/invoices', [FiscalDocumentController::class, 'store'])
            ->name('invoices.store');
        Route::get('/documents/invoices/{fiscalDocument}/edit', [FiscalDocumentController::class, 'edit'])
            ->name('invoices.edit');
        Route::put('/documents/invoices/{fiscalDocument}', [FiscalDocumentController::class, 'update'])
            ->name('invoices.update');
        Route::post(
            '/documents/invoices/{fiscalDocument}/enviar',
            FiscalDocumentDeliveryController::class,
        )->middleware('throttle:20,1')->name('invoices.send');
        // The password is asked inside the issue dialog (IssueFiscalDocumentRequest)
        // rather than on a separate page, so issuing never loses its place.
        Route::post('/documents/invoices/{fiscalDocument}/issue', FiscalDocumentIssueController::class)
            ->middleware(['mfa:issuing', 'throttle:10,1'])
            ->name('invoices.issue');
        // Ponto de venda. Opening a shift is the moment of password
        // confirmation; an open shift is then the standing authority to sell,
        // so a sale asks for MFA but not the password again.
        Route::get('/ponto-de-venda', [PosController::class, 'show'])
            ->middleware('cache.headers:private;no_store')
            ->name('pos.show');
        Route::post('/ponto-de-venda/turnos', [PosSessionController::class, 'store'])
            ->middleware(['mfa:issuing', 'password.confirm'])
            ->name('pos.sessions.store');
        Route::get('/ponto-de-venda/turnos', [PosSessionController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('pos.sessions.index');
        Route::get('/ponto-de-venda/turnos/{posSession}', [PosSessionController::class, 'show'])
            ->middleware('cache.headers:private;no_store')
            ->name('pos.sessions.show');
        Route::post('/ponto-de-venda/turnos/{posSession}/fecho', PosSessionCloseController::class)
            ->middleware('mfa:issuing')
            ->name('pos.sessions.close');
        Route::post('/ponto-de-venda/turnos/{posSession}/movimentos', [PosCashMovementController::class, 'store'])
            ->middleware('mfa:issuing')
            ->name('pos.cash-movements.store');
        Route::post('/ponto-de-venda/turnos/{posSession}/vendas', [PosSaleController::class, 'store'])
            ->middleware(['mfa:issuing', 'throttle:120,1'])
            ->name('pos.sales.store');
        Route::middleware(['mfa', 'cache.headers:private;no_store', 'throttle:60,1,device-checkout'])->group(function (): void {
            Route::post('/ponto-de-venda/turnos/{posSession}/aprovar', [DeviceCheckoutController::class, 'sale'])->name('pos.sales.approval');
            Route::delete('/ponto-de-venda/aprovacoes/{id}/{clientKey}', [DeviceCheckoutController::class, 'cancel'])
                ->whereUlid('id')->where('clientKey', '[A-Za-z0-9_-]{16,64}')->name('pos.sales.cancel');
            Route::get('/ponto-de-venda/turnos/{posSession}/vendas/{clientKey}', [DeviceCheckoutController::class, 'recover'])
                ->where('clientKey', '[A-Za-z0-9_-]{16,64}')->name('pos.sales.recover');
            Route::get('/aprovar/{id}', [DeviceCheckoutController::class, 'show'])->whereUlid('id')->name('device-checkout.show');
        });
        Route::get('/ponto-de-venda/vendas/{posSale}/talao', PosSaleReceiptController::class)
            ->middleware('cache.headers:private;no_store')
            ->name('pos.sales.receipt');
        Route::get('/ponto-de-venda/caixas', [PosRegisterController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('pos.registers.index');
        Route::post('/ponto-de-venda/caixas', [PosRegisterController::class, 'store'])
            ->name('pos.registers.store');
        Route::put('/ponto-de-venda/caixas/{posRegister}', [PosRegisterController::class, 'update'])
            ->name('pos.registers.update');
        Route::delete('/ponto-de-venda/caixas/{posRegister}', [PosRegisterController::class, 'destroy'])
            ->name('pos.registers.destroy');
        Route::middleware(['cache.headers:private;no_store', 'mfa', 'password.confirm:password.confirm,600'])
            ->prefix('agt/taxpayer-keys')->name('agt.taxpayer-keys.')->group(function (): void {
                Route::get('/', [TaxpayerKeyController::class, 'show'])->name('show');
                Route::post('/challenge', [TaxpayerKeyController::class, 'challenge'])->middleware('throttle:10,1,agt-key-challenge')->name('challenge');
                Route::post('/', [TaxpayerKeyController::class, 'store'])->middleware('throttle:5,1,agt-key-proof')->name('store');
            });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->prefix('agt/device')->name('agt.device.')->group(function (): void {
            Route::post('/{purpose}/challenge', DeviceApprovalController::class)->whereIn('purpose', ['issue', 'simulation', 'series', 'status', 'inbox', 'detail'])->middleware('throttle:15,1,device-challenge')->name('challenge');
            Route::post('/{purpose}/approve', DeviceApprovalController::class)->whereIn('purpose', ['issue', 'simulation', 'series', 'status', 'inbox', 'detail'])->middleware('throttle:10,1,device-approval')->name('approve');
        });
        Route::get('/agt/connection', [AgtConnectionController::class, 'show'])
            ->middleware('cache.headers:private;no_store')
            ->name('agt.connection.show');
        Route::middleware(['support', 'cache.headers:private;no_store'])->prefix('support')->group(function (): void {
            Route::get('/agt', [AgtConnectionController::class, 'homologation'])->name('support.agt.show');
            Route::put('/agt/connection', [AgtConnectionController::class, 'update'])
                ->middleware(['mfa', 'password.confirm', 'throttle:10,1'])
                ->name('agt.connection.update');
            Route::post('/agt/connection/associate', TaxpayerAssociationController::class)
                ->middleware(['mfa', 'password.confirm', 'throttle:3,1'])
                ->name('agt.connection.associate');
            Route::post('/agt/connection/checks', [AgtConnectionCheckController::class, 'store'])
                ->middleware(['mfa', 'password.confirm', 'throttle:3,1'])
                ->name('agt.connection-checks.store');
            Route::post('/agt/series/sync', AgtSeriesSyncController::class)
                ->middleware(['mfa', 'password.confirm', 'throttle:3,1'])
                ->name('agt.series.sync');
            Route::post('/agt/series', AgtSeriesRequestController::class)
                ->middleware(['mfa', 'password.confirm', 'throttle:1,1'])
                ->name('agt.series.store');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->controller(PayableController::class)->name('payables.')->group(function (): void {
            Route::get('/fornecedores/{supplier}/extracto', 'statement')->whereUlid('supplier')->middleware('throttle:10,1,statements')->name('statement');
            Route::prefix('despesas/{expense}/conta')->whereUlid('expense')->group(function (): void {
                Route::get('/', 'show')->name('show');
                Route::put('/vencimento', 'schedule')->middleware('throttle:60,1,payable')->name('schedule');
                Route::post('/pagamentos', 'pay')->middleware('throttle:30,1,pay')->name('pay');
                Route::post('/pagamentos/{payment}/estornar', 'reverse')->whereUlid('payment')->middleware('throttle:30,1,void')->name('reverse');
                Route::post('/anexos', 'attach')->middleware('throttle:15,1,evidence')->name('attach');
                Route::get('/anexos/{attachment}', 'download')->whereUlid('attachment')->middleware('throttle:60,1,proofs')->name('download');
            });
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->controller(MonthEndController::class)->name('month-end.')->prefix('fecho-mensal')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::put('/revisao', 'review')->middleware('throttle:30,1,month-end-review')->name('review');
            Route::get('/exportar/{format}', 'download')->whereIn('format', ['xlsx', 'zip'])->middleware('throttle:8,1,month-end-export')->name('download');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->controller(ReconciliationController::class)->name('bank.')->prefix('reconciliacao')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/conferir', 'preview')->middleware('throttle:10,1,statement-preview')->name('preview');
            Route::post('/importar', 'store')->middleware('throttle:10,1,statement-import')->name('store');
            Route::put('/movimentos/{movement}', 'decide')->whereUlid('movement')->middleware('throttle:90,1,bank-review')->name('decide');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->controller(PortalManagementController::class)->name('portal-management.')->group(function (): void {
            Route::get('/clientes/portal', 'index')->name('index');
            Route::get('/customers/{customer}/portal', 'index')->whereUlid('customer')->name('show');
            Route::post('/customers/{customer}/portal', 'issue')->whereUlid('customer')->middleware('throttle:10,1,portal-create')->name('issue');
            Route::delete('/customers/{customer}/portal/{grant}', 'revoke')->whereUlid(['customer', 'grant'])->middleware('throttle:20,1,portal-revoke')->name('revoke');
            Route::put('/clientes/portal/{submission}/conferir', 'review')->whereUlid('submission')->middleware('throttle:60,1,portal-review')->name('review');
            Route::get('/clientes/portal/{submission}/comprovativo', 'download')->whereUlid('submission')->middleware('throttle:30,1,portal-proof')->name('download');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->controller(SupplyController::class)->name('supply.')->group(function (): void {
            Route::get('/compras/precos', 'index')->name('index');
            Route::get('/compras/precos/opcoes', 'options')->middleware('throttle:120,1,supply-options')->name('options');
            Route::get('/compras/precos/{supply}', 'show')->whereUlid('supply')->name('show');
            Route::put('/compras/precos/{supply}/catalogo', 'link')->whereUlid('supply')->middleware('throttle:30,1,supply')->name('link');
            Route::prefix('despesas/{expense}/artigos')->whereUlid('expense')->group(function (): void {
                Route::get('/', 'items')->name('items');
                Route::post('/sugestoes', 'suggest')->middleware('throttle:30,1,supply')->name('suggest');
                Route::post('/', 'record')->middleware('throttle:60,1,supply')->name('record');
                Route::post('/{line}/entrada', 'receive')->whereUlid('line')->middleware('throttle:30,1,stock-entry')->name('receive');
                Route::delete('/{line}', 'remove')->whereUlid('line')->middleware('throttle:60,1,supply')->name('remove');
            });
        });
        Route::middleware('cache.headers:private;no_store')->controller(PurchaseController::class)->group(function (): void {
            Route::get('/despesas', 'expenses')->name('expenses.index');
            Route::post('/despesas/importar', 'store')->middleware(['mfa', 'throttle:30,1'])->name('expenses.store');
            Route::put('/despesas/{expense}', 'update')->whereUlid('expense')->middleware('throttle:60,1')->name('expenses.update');
            Route::get('/fornecedores', 'suppliers')->name('suppliers.index');
            Route::post('/fornecedores', 'storeSupplier')->middleware('throttle:30,1,suppliers')->name('suppliers.store');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store', 'throttle:30,1,agt-decision-simulation'])->prefix('agt/inbox/simulacao')->name('agt.simulation.')->group(function (): void {
            Route::post('/rever', [InboxDecisionSimulationController::class, 'review'])->name('review');
            Route::post('/concluir', [InboxDecisionSimulationController::class, 'finish'])->name('finish');
        });
        Route::middleware(['mfa', 'cache.headers:private;no_store'])->prefix('agt/inbox/history')->name('agt.history.')->group(function (): void {
            Route::post('/search', [InboxHistoryController::class, 'search'])->middleware('throttle:60,1,agt-history-search')->name('search');
            Route::post('/', [InboxHistoryController::class, 'store'])->middleware('throttle:30,1,agt-history-save')->name('store');
        });
        Route::get('/agt/inbox', AgtInboxController::class)->middleware(['mfa', 'cache.headers:private;no_store'])->name('agt.inbox');
        Route::get('/agt/submissions', [AgtSubmissionController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('agt.submissions.index');
        Route::post('/agt/submissions/refresh', AgtSubmissionRefreshController::class)
            ->middleware(['mfa', 'password.confirm', 'throttle:6,1'])
            ->name('agt.submissions.refresh');
        Route::get('/imports', [DataImportController::class, 'index'])
            ->middleware('cache.headers:private;no_store')
            ->name('imports.index');
        Route::post('/imports', [DataImportController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('imports.store');
        Route::get('/imports/templates/{type}', DataImportTemplateController::class)
            ->name('imports.templates.show');
        Route::put('/imports/{dataImport}/mapping', DataImportMappingController::class)
            ->middleware('throttle:20,1')
            ->name('imports.mapping.update');
        Route::post('/imports/{dataImport}/commit', DataImportCommitController::class)
            ->middleware(['mfa', 'password.confirm', 'throttle:6,1'])
            ->name('imports.commit');
        Route::delete('/imports/{dataImport}', DataImportCancellationController::class)
            ->middleware(['mfa', 'password.confirm', 'throttle:6,1'])
            ->name('imports.destroy');
    });
});

Route::middleware(['auth', 'verified'])
    ->prefix('assistant/workspaces/{workspacePublicId}/legal-entities/{entityPublicId}/environments/{environment}')
    ->name('assistant.')
    ->group(function (): void {
        Route::get('/', [AssistantController::class, 'show'])->name('show');
        Route::post('interactions', [AssistantController::class, 'store'])->name('store');
        Route::post('acknowledgement', [AssistantController::class, 'acknowledgement'])->name('acknowledgement');
    });

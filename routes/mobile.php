<?php

use App\Http\Controllers\Api\Mobile\MobileAccountController;
use App\Http\Controllers\Api\Mobile\MobileAccountSessionController;
use App\Http\Controllers\Api\Mobile\MobileAgtController;
use App\Http\Controllers\Api\Mobile\MobileAnalyticsController;
use App\Http\Controllers\Api\Mobile\MobileBusinessPdfController;
use App\Http\Controllers\Api\Mobile\MobileCollectionsController;
use App\Http\Controllers\Api\Mobile\MobileCompanySettingsController;
use App\Http\Controllers\Api\Mobile\MobileCompanySetupController;
use App\Http\Controllers\Api\Mobile\MobileCreditNoteController;
use App\Http\Controllers\Api\Mobile\MobileCurrentCompanyController;
use App\Http\Controllers\Api\Mobile\MobileCustomerController;
use App\Http\Controllers\Api\Mobile\MobileCustomerCreateController;
use App\Http\Controllers\Api\Mobile\MobileCustomerFollowUpController;
use App\Http\Controllers\Api\Mobile\MobileCustomerProfileController;
use App\Http\Controllers\Api\Mobile\MobileCustomerTaxIdentificationController;
use App\Http\Controllers\Api\Mobile\MobileCustomerUpdateController;
use App\Http\Controllers\Api\Mobile\MobileDataImportController;
use App\Http\Controllers\Api\Mobile\MobileDocumentController;
use App\Http\Controllers\Api\Mobile\MobileEstablishmentController;
use App\Http\Controllers\Api\Mobile\MobileInvoiceController;
use App\Http\Controllers\Api\Mobile\MobileItemController;
use App\Http\Controllers\Api\Mobile\MobileItemCreateController;
use App\Http\Controllers\Api\Mobile\MobileItemDetailController;
use App\Http\Controllers\Api\Mobile\MobileItemLookupController;
use App\Http\Controllers\Api\Mobile\MobileLiveActivityController;
use App\Http\Controllers\Api\Mobile\MobileNotificationController;
use App\Http\Controllers\Api\Mobile\MobileNotificationPreferenceController;
use App\Http\Controllers\Api\Mobile\MobilePasskeyController;
use App\Http\Controllers\Api\Mobile\MobilePaymentController;
use App\Http\Controllers\Api\Mobile\MobilePriceListController;
use App\Http\Controllers\Api\Mobile\MobileProfileController;
use App\Http\Controllers\Api\Mobile\MobilePushDeviceController;
use App\Http\Controllers\Api\Mobile\MobileQuoteController;
use App\Http\Controllers\Api\Mobile\MobileReceiptController;
use App\Http\Controllers\Api\Mobile\MobileRecurringController;
use App\Http\Controllers\Api\Mobile\MobileRegistrationController;
use App\Http\Controllers\Api\Mobile\MobileReminderController;
use App\Http\Controllers\Api\Mobile\MobileSaftController;
use App\Http\Controllers\Api\Mobile\MobileSessionController;
use App\Http\Controllers\Api\Mobile\MobileStockController;
use App\Http\Controllers\Api\Mobile\MobileStockCountController;
use App\Http\Controllers\Api\Mobile\MobileSubscriptionController;
use App\Http\Controllers\Api\Mobile\MobileSupplierController;
use App\Http\Controllers\Api\Mobile\MobileTillController;
use App\Http\Controllers\Api\Mobile\MobileTodayController;
use App\Http\Controllers\Api\Mobile\MobileTransportDocumentController;
use App\Http\Controllers\DeviceCheckoutController;
use App\Http\Controllers\TaxpayerLookupController;
use App\Http\Controllers\TransactionReportController;
use App\Http\Middleware\ConfirmMobileAction;
use App\Http\Middleware\EnsureMobileCompany;
use App\Http\Middleware\RequireMobileTwoFactor;
use App\Http\Middleware\RequireMobileWorkspace;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

Route::name('mobile.v1.')->group(function (): void {
    Route::post('registrations/email', [MobileRegistrationController::class, 'start'])
        ->middleware('throttle:mobile-registration-mail')
        ->name('registrations.start');
    Route::post('registrations/verify', [MobileRegistrationController::class, 'verify'])
        ->middleware('throttle:30,1,mobile-registration-verify')
        ->name('registrations.verify');
    Route::post('registrations', [MobileRegistrationController::class, 'store'])
        ->middleware('throttle:12,1,mobile-registration-store')
        ->name('registrations.store');
    Route::post('sessions', [MobileSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('sessions.store');
    Route::post('sessions/passkey/options', [MobilePasskeyController::class, 'signInOptions'])
        ->middleware('throttle:20,1,mobile-passkey-options')
        ->name('sessions.passkey-options');
    Route::post('sessions/passkey', [MobilePasskeyController::class, 'signIn'])
        ->middleware('throttle:10,1,mobile-passkey-sign-in')
        ->name('sessions.passkey');

    Route::middleware(['auth:sanctum', 'abilities:mobile', 'verified', 'throttle:120,1'])->group(function (): void {
        Route::prefix('account')->name('account.')->group(function (): void {
            Route::get('/', [MobileAccountController::class, 'show'])->name('show');
            Route::post('two-factor/confirm', [MobileAccountController::class, 'twoFactor'])
                ->middleware('throttle:5,1,mobile-factor-confirm')->name('two-factor.confirm');
            Route::middleware(['throttle:8,1,mobile-verify-action', ConfirmMobileAction::class])->group(function (): void {
                Route::put('profile', [MobileAccountController::class, 'profile'])->name('profile');
                Route::put('password', [MobileAccountController::class, 'password'])->name('password');
                Route::post('two-factor/setup', [MobileAccountController::class, 'twoFactor'])->name('two-factor.setup');
                Route::delete('two-factor', [MobileAccountController::class, 'twoFactor'])->name('two-factor.disable');
                Route::post('two-factor/recovery-codes', [MobileAccountController::class, 'twoFactor'])->name('two-factor.codes');
                Route::post('two-factor/recovery-codes/regenerate', [MobileAccountController::class, 'twoFactor'])->name('two-factor.regenerate');
                Route::post('sessions/read', [MobileAccountSessionController::class, 'index'])->name('sessions.index');
                Route::delete('sessions/others', [MobileAccountSessionController::class, 'others'])->name('sessions.others');
                Route::delete('sessions/{kind}/{id}', [MobileAccountSessionController::class, 'destroy'])
                    ->whereIn('kind', ['web', 'mobile'])->where('id', '[0-9a-f]{1,64}')->name('sessions.destroy');
            });
        });

        Route::get('me', MobileProfileController::class)->name('me');
        Route::put('current-company', MobileCurrentCompanyController::class)
            ->middleware('throttle:20,1,mobile-company')
            ->name('current-company.update');
        Route::get('sessions', [MobileSessionController::class, 'index'])->name('sessions.index');
        Route::delete('sessions/current', [MobileSessionController::class, 'destroyCurrent'])->name('sessions.destroy-current');
        Route::delete('sessions/{tokenId}', [MobileSessionController::class, 'destroy'])->whereNumber('tokenId')->name('sessions.destroy');
        Route::put('push-device', [MobilePushDeviceController::class, 'update'])->name('push-device.update');
        Route::post('push-device/test', [MobilePushDeviceController::class, 'sendTest'])
            ->middleware('throttle:2,1,mobile-push-test')
            ->name('push-device.test');
        Route::get('notification-preferences', [MobileNotificationPreferenceController::class, 'show'])->name('notification-preferences.show');
        Route::put('notification-preferences', [MobileNotificationPreferenceController::class, 'update'])->name('notification-preferences.update');
        Route::get('passkeys', [MobilePasskeyController::class, 'index'])->name('passkeys.index');
        Route::post('passkeys/options', [MobilePasskeyController::class, 'registrationOptions'])
            ->middleware('throttle:6,1,mobile-passkey-register')
            ->name('passkeys.options');
        Route::post('passkeys', [MobilePasskeyController::class, 'store'])
            ->middleware('throttle:6,1,mobile-passkey-store')
            ->name('passkeys.store');
        Route::post('passkeys/confirmation', [MobilePasskeyController::class, 'confirmationOptions'])
            ->middleware('throttle:30,1,mobile-passkey-confirm')
            ->name('passkeys.confirmation');

        Route::middleware(['workspace', RequireMobileWorkspace::class])->group(function (): void {
            Route::post('agt/consultar-nif', TaxpayerLookupController::class)
                ->middleware(['throttle:10,1,agt-nif-minute', 'throttle:120,1440,agt-nif-day'])->name('agt.nif');
            Route::get('company/settings', [MobileCompanySettingsController::class, 'show'])->name('company.settings');
            Route::middleware(['throttle:8,1,mobile-verify-action', ConfirmMobileAction::class])->group(function (): void {
                Route::put('company/profile', [MobileCompanySettingsController::class, 'profile'])->name('company.profile');
                Route::put('company/bank', [MobileCompanySettingsController::class, 'bank'])->name('company.bank');
            });
        });

        Route::middleware(['workspace', RequireMobileWorkspace::class, EnsureMobileCompany::class, 'support'])
            ->prefix('company/agt')->name('company.agt.')->group(function (): void {
                Route::get('/', [MobileAgtController::class, 'show'])->name('show');
                Route::get('series', [MobileAgtController::class, 'series'])->name('series');
                Route::get('series/recovery/{key}', [MobileAgtController::class, 'recover'])->whereUuid('key')
                    ->middleware(RequireMobileTwoFactor::class)->name('recover');
                Route::middleware([RequireMobileTwoFactor::class, 'throttle:8,1,mobile-verify-action', ConfirmMobileAction::class])->group(function (): void {
                    Route::post('association', [MobileAgtController::class, 'associate'])->middleware('throttle:3,1,mobile-agt-associate')->name('associate');
                    Route::post('verify', [MobileAgtController::class, 'operate'])->middleware('throttle:3,1,mobile-agt-verify')->name('verify');
                    Route::post('sync', [MobileAgtController::class, 'operate'])->middleware('throttle:3,1,mobile-agt-sync')->name('sync');
                    Route::post('series', [MobileAgtController::class, 'requestSeries'])->middleware('throttle:1,1,mobile-agt-series')->name('request');
                });
            });

        Route::middleware(['workspace', RequireMobileWorkspace::class, EnsureMobileCompany::class])
            ->prefix('company/establishments')->name('company.establishments.')->group(function (): void {
                Route::get('/', [MobileEstablishmentController::class, 'index'])->name('index');
                Route::get('recovery/{key}', [MobileEstablishmentController::class, 'recover'])->whereUuid('key')->name('recover');
                Route::get('{id}', [MobileEstablishmentController::class, 'show'])->whereUlid('id')->name('show');
                Route::middleware(['throttle:8,1,mobile-verify-action', ConfirmMobileAction::class])->group(function (): void {
                    Route::post('/', [MobileEstablishmentController::class, 'save'])->name('store');
                    Route::put('{id}', [MobileEstablishmentController::class, 'save'])->whereUlid('id')->name('update');
                    Route::delete('{id}', [MobileEstablishmentController::class, 'destroy'])->whereUlid('id')->name('destroy');
                });
            });

        Route::middleware(['workspace', RequireMobileWorkspace::class])->group(function (): void {
            Route::get('company/subscription', [MobileSubscriptionController::class, 'show'])->name('company.subscription');
            Route::get('company/subscription/charges', [MobileSubscriptionController::class, 'charges'])->name('company.subscription.charges');
            Route::middleware(EnsureMobileCompany::class)->group(function (): void {
                Route::get('company/saft', [MobileSaftController::class, 'show'])->name('company.saft');
                Route::get('company/saft/file', [MobileSaftController::class, 'file'])->middleware('throttle:10,5,mobile-saft')->name('company.saft.file');
            });
        });

        Route::get('company/setup', MobileCompanySetupController::class)
            ->middleware('workspace')->name('company.setup');

        Route::middleware(['workspace', EnsureMobileCompany::class])->group(function (): void {
            Route::get('today', MobileTodayController::class)->name('today');
            Route::get('collections', MobileCollectionsController::class)->name('collections');
            Route::get('documents', [MobileDocumentController::class, 'index'])->name('documents.index');
            Route::get('documents/{documentPublicId}', [MobileDocumentController::class, 'show'])->name('documents.show');
            Route::get('documents/{documentPublicId}/receipt', MobileReceiptController::class)->name('documents.receipt');
            Route::get('documents/{documentPublicId}/pdf', [MobileBusinessPdfController::class, 'document'])
                ->whereUlid('documentPublicId')
                ->middleware('throttle:20,1,mobile-pdf')
                ->name('documents.pdf');
            Route::put('documents/{documentPublicId}/live-activity', [MobileLiveActivityController::class, 'update'])
                ->middleware('throttle:30,1,mobile-live-activity')
                ->name('documents.live-activity');
            Route::get('documents/{documentPublicId}/credit-note', [MobileCreditNoteController::class, 'show'])->name('credit-notes.show');
            Route::post('documents/{documentPublicId}/credit-note/preview', [MobileCreditNoteController::class, 'preview'])->name('credit-notes.preview');
            Route::post('documents/{documentPublicId}/credit-note', [MobileCreditNoteController::class, 'store'])
                ->middleware('throttle:10,1,mobile-credit-note')
                ->name('credit-notes.store');
            Route::get('documents/{documentPublicId}/repeat-invoice', [MobileInvoiceController::class, 'repeat'])->name('invoices.repeat');
            Route::get('invoices/setup', [MobileInvoiceController::class, 'setup'])->name('invoices.setup');
            Route::middleware([RequireMobileWorkspace::class, 'throttle:30,1,mobile-checkout'])->group(function (): void {
                Route::get('company/production-series', [DeviceCheckoutController::class, 'series'])->name('company.production-series');
                Route::post('invoices/approval', [DeviceCheckoutController::class, 'invoice'])->name('invoices.approval');
                Route::delete('approvals/{id}', [DeviceCheckoutController::class, 'cancel'])->whereUlid('id')->name('approvals.cancel');
                Route::post('till/sessions/{posSession}/approval', [DeviceCheckoutController::class, 'sale'])
                    ->middleware(SubstituteBindings::class)->name('till.sales.approval');
                Route::get('till/sessions/{posSession}/sales/{clientKey}', [DeviceCheckoutController::class, 'recover'])
                    ->where('clientKey', '[A-Za-z0-9_-]{16,64}')->middleware(SubstituteBindings::class)->name('till.sales.recover');
            });
            Route::get('invoices/requests/{clientKey}', [MobileInvoiceController::class, 'recover'])
                ->whereUuid('clientKey')->name('invoices.recover');
            Route::post('invoices/preview', [MobileInvoiceController::class, 'preview'])->name('invoices.preview');
            Route::post('invoices', [MobileInvoiceController::class, 'store'])
                ->middleware('throttle:10,1,mobile-invoice')
                ->name('invoices.store');
            Route::put('customers/{customerPublicId}/follow-up', [MobileCustomerFollowUpController::class, 'update'])
                ->middleware('throttle:30,1,mobile-follow-up')->name('customers.follow-up.update');
            Route::middleware(RequireMobileWorkspace::class)->group(function (): void {
                Route::get('suppliers', [MobileSupplierController::class, 'index'])->name('suppliers.index');
                Route::post('suppliers', [MobileSupplierController::class, 'store'])
                    ->middleware('throttle:30,1,mobile-suppliers')->name('suppliers.store');
            });
            Route::get('customers', MobileCustomerController::class)->name('customers.index');
            Route::post('customers', MobileCustomerCreateController::class)
                ->middleware('throttle:20,1,mobile-customer')
                ->name('customers.store');
            Route::get('customers/{customerPublicId}', MobileCustomerProfileController::class)->name('customers.show');
            Route::get('customers/{customerPublicId}/statement.pdf', [MobileBusinessPdfController::class, 'statement'])
                ->middleware('throttle:20,1,mobile-pdf')
                ->name('customers.statement');
            Route::patch('customers/{customerPublicId}', MobileCustomerUpdateController::class)
                ->middleware('throttle:30,1,mobile-customer-update')
                ->name('customers.update');
            Route::get('items', MobileItemController::class)->name('items.index');
            Route::get('items/lookup', MobileItemLookupController::class)->name('items.lookup');
            Route::get('items/{itemPublicId}', [MobileItemDetailController::class, 'show'])->name('items.show');
            Route::patch('items/{itemPublicId}', [MobileItemDetailController::class, 'update'])
                ->middleware('throttle:30,1,mobile-item-update')
                ->name('items.update');
            Route::post('items', MobileItemCreateController::class)
                ->middleware('throttle:20,1,mobile-item')
                ->name('items.store');
            Route::get('stock', MobileStockController::class)->name('stock.index');
            Route::get('stock/counts/setup', [MobileStockCountController::class, 'setup'])->name('stock.counts.setup');
            Route::post('stock/counts/preview', [MobileStockCountController::class, 'preview'])
                ->middleware('throttle:60,1,mobile-stock-count-preview')
                ->name('stock.counts.preview');
            Route::post('stock/counts', [MobileStockCountController::class, 'store'])
                ->middleware('throttle:10,1,mobile-stock-count')
                ->name('stock.counts.store');
            Route::get('notifications', [MobileNotificationController::class, 'index'])->name('notifications.index');
            Route::get('notifications/unread', [MobileNotificationController::class, 'unread'])->name('notifications.unread');
            Route::post('notifications/read-all', [MobileNotificationController::class, 'readAll'])->name('notifications.read-all');
            Route::post('notifications/{notificationId}/read', [MobileNotificationController::class, 'read'])->name('notifications.read');
            Route::get('quotes', [MobileQuoteController::class, 'index'])->name('quotes.index');
            Route::post('quotes/preview', [MobileQuoteController::class, 'preview'])->name('quotes.preview');
            Route::post('quotes', [MobileQuoteController::class, 'store'])
                ->middleware('throttle:20,1,mobile-quote')
                ->name('quotes.store');
            Route::get('quotes/{quotePublicId}', [MobileQuoteController::class, 'show'])->name('quotes.show');
            Route::get('quotes/{quotePublicId}/pdf', [MobileBusinessPdfController::class, 'quote'])
                ->middleware('throttle:20,1,mobile-pdf')
                ->name('quotes.pdf');
            Route::put('quotes/{quotePublicId}/status', [MobileQuoteController::class, 'status'])
                ->middleware('throttle:20,1,mobile-quote-status')
                ->name('quotes.status');
            Route::post('quotes/{quotePublicId}/invoice', [MobileQuoteController::class, 'convert'])
                ->middleware('throttle:10,1,mobile-quote-convert')
                ->name('quotes.convert');
            Route::post('quotes/{quotePublicId}/invoice/issue', [MobileQuoteController::class, 'issue'])
                ->middleware('throttle:10,1,mobile-quote-issue')
                ->name('quotes.issue');
            Route::prefix('company/imports')->name('company.imports.')->controller(MobileDataImportController::class)->middleware(RequireMobileWorkspace::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('setup', 'setup')->name('setup');
                Route::get('recovery/{key}', 'recover')->whereUuid('key')->name('recover');
                Route::get('{id}', 'show')->whereUlid('id')->name('show');
                Route::get('{id}/rows', 'rows')->whereUlid('id')->name('rows');
                Route::post('/', 'store')->middleware('throttle:10,1,mobile-import')->name('store');
                Route::put('{dataImport}/mapping', 'mapping')->whereUlid('dataImport')->middleware([SubstituteBindings::class, 'throttle:20,1,mobile-map'])->name('mapping');
                Route::middleware([RequireMobileTwoFactor::class, 'throttle:6,1,mobile-import-confirm', ConfirmMobileAction::class])->group(function (): void {
                    Route::post('{id}/commit', 'confirm')->whereUlid('id')->name('commit');
                    Route::post('{id}/cancel', 'confirm')->whereUlid('id')->name('cancel');
                });
            });

            Route::prefix('analytics')->name('analytics.')->middleware([RequireMobileWorkspace::class, 'subscription'])->group(function (): void {
                Route::get('/', [MobileAnalyticsController::class, 'show'])->middleware('throttle:30,1,mobile-analytics')->name('show');
                Route::get('exports/setup', [MobileAnalyticsController::class, 'setup'])->name('setup');
                Route::post('exports/preview', [MobileAnalyticsController::class, 'preview'])->middleware('throttle:60,1,mobile-preview')->name('preview');
                Route::get('exports', [TransactionReportController::class, 'history'])->middleware('throttle:60,1,mobile-reports')->name('history');
                Route::post('exports', [TransactionReportController::class, 'download'])->middleware('throttle:6,1,mobile-workbook')->name('download');
                Route::get('exports/{transactionExport}/file', [TransactionReportController::class, 'file'])->middleware([SubstituteBindings::class, 'throttle:30,1,mobile-workbooks'])->name('file');
            });

            Route::prefix('price-lists')->name('price-lists.')->controller(MobilePriceListController::class)->middleware(RequireMobileWorkspace::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('setup', 'setup')->name('setup');
                Route::get('recovery/{key}', 'recover')->whereUuid('key')->name('recover');
                Route::get('{id}', 'show')->whereUlid('id')->name('show');
                Route::get('{id}/items', 'items')->whereUlid('id')->name('items');
                Route::get('{id}/customers', 'customers')->whereUlid('id')->name('customers');
                Route::middleware('throttle:30,1,mobile-price-lists')->group(function (): void {
                    Route::post('/', 'save')->name('store');
                    Route::put('{id}', 'save')->whereUlid('id')->name('update');
                    Route::put('{id}/prices', 'prices')->whereUlid('id')->name('prices');
                    Route::put('{id}/customers/{customer}', 'assign')->whereUlid(['id', 'customer'])->name('assign');
                    Route::delete('{id}', 'destroy')->whereUlid('id')->name('destroy');
                });
            });

            Route::get('recurring', [MobileRecurringController::class, 'index'])->name('recurring.index');
            Route::get('recurring/setup', [MobileRecurringController::class, 'setup'])->middleware(RequireMobileWorkspace::class)->name('recurring.setup');
            Route::post('recurring', [MobileRecurringController::class, 'save'])->middleware([RequireMobileWorkspace::class, 'throttle:8,1,mobile-verify-action'])->name('recurring.store');
            Route::put('recurring/{profilePublicId}', [MobileRecurringController::class, 'save'])->whereUlid('profilePublicId')->middleware([RequireMobileWorkspace::class, 'throttle:8,1,mobile-verify-action'])->name('recurring.update');
            Route::get('recurring/{profilePublicId}', [MobileRecurringController::class, 'show'])->name('recurring.show');
            Route::post('recurring/{profilePublicId}/skip', [MobileRecurringController::class, 'skip'])
                ->middleware('throttle:20,1,mobile-recurring-skip')
                ->name('recurring.skip');
            Route::post('recurring/{profilePublicId}/run', [MobileRecurringController::class, 'run'])
                ->middleware('throttle:10,1,mobile-recurring-run')
                ->name('recurring.run');
            Route::get('transport-documents/setup', [MobileTransportDocumentController::class, 'setup'])->name('transport-documents.setup');
            Route::get('transport-documents', [MobileTransportDocumentController::class, 'index'])->name('transport-documents.index');
            Route::post('transport-documents/preview', [MobileTransportDocumentController::class, 'preview'])
                ->middleware('throttle:60,1,mobile-transport-preview')
                ->name('transport-documents.preview');
            Route::post('transport-documents', [MobileTransportDocumentController::class, 'store'])
                ->middleware('throttle:10,1,mobile-transport-issue')
                ->name('transport-documents.store');
            Route::get('transport-documents/{transportDocumentPublicId}', [MobileTransportDocumentController::class, 'show'])
                ->name('transport-documents.show');
            Route::get('till', [MobileTillController::class, 'show'])->name('till.show');
            Route::post('till/sessions', [MobileTillController::class, 'open'])
                ->middleware('throttle:10,1,mobile-till-open')
                ->name('till.sessions.store');
            Route::middleware(SubstituteBindings::class)->group(function (): void {
                Route::post('till/sessions/{posSession}/preview', [MobileTillController::class, 'preview'])->name('till.sales.preview');
                Route::post('till/sessions/{posSession}/sales', [MobileTillController::class, 'sell'])
                    ->middleware('throttle:120,1,mobile-till-sale')
                    ->name('till.sales.store');
                Route::post('till/sessions/{posSession}/movements', [MobileTillController::class, 'movement'])
                    ->middleware('throttle:20,1,mobile-till-movement')
                    ->name('till.movements.store');
                Route::post('till/sessions/{posSession}/close', [MobileTillController::class, 'close'])
                    ->middleware('throttle:10,1,mobile-till-close')
                    ->name('till.sessions.close');
            });
            Route::patch('customers/{customerPublicId}/tax-identification', MobileCustomerTaxIdentificationController::class)
                ->middleware('throttle:20,1,mobile-tax-identification')
                ->name('customers.tax-identification');
            Route::get('customers/{customerPublicId}/payment', [MobilePaymentController::class, 'show'])->name('payments.show');
            Route::post('customers/{customerPublicId}/payment', [MobilePaymentController::class, 'store'])
                ->middleware('throttle:10,1,mobile-payment')
                ->name('payments.store');
            Route::get('customers/{customerPublicId}/reminder', [MobileReminderController::class, 'show'])->name('reminders.show');
            Route::post('customers/{customerPublicId}/reminder', [MobileReminderController::class, 'store'])
                ->middleware('throttle:6,1,mobile-reminder')
                ->name('reminders.store');
            Route::post('customers/{customerPublicId}/reminder/whatsapp', [MobileReminderController::class, 'whatsapp'])
                ->middleware('throttle:6,1,mobile-reminder-whatsapp')
                ->name('reminders.whatsapp');
        });
    });
});

<?php

/**
 * Every page the old sidebar linked to, by its route helper. Grouping the
 * navigation into five words must never make one of them unreachable.
 */
dataset('navigable pages', [
    'dashboard' => 'dashboard.url()',
    'point of sale' => 'posShow.url()',
    'documents' => 'documentsIndex.url()',
    'quotes' => 'quotesIndex.url()',
    'transport documents' => 'transportDocumentsIndex.url()',
    'recurring invoices' => 'recurringIndex.url()',
    'customers' => 'customersIndex.url()',
    'debts' => 'debtsIndex.url()',
    'catalogue' => 'billingCatalogue.url()',
    'price lists' => 'priceListsIndex.url()',
    'stock' => 'stockIndex.url()',
    'AGT monitor' => 'agtSubmissions.url()',
    'AGT connection' => 'agtConnection.url()',
    'SAF-T' => 'saftIndex.url()',
    'analytics' => 'analyticsIndex.url()',
    'transaction reports' => 'transactionReports.url()',
    'onboarding' => 'onboarding.url()',
    'establishments' => 'establishmentsIndex.url()',
    'imports' => 'importIndex.url()',
    'security' => 'security.url()',
    'account' => 'accountSettings.url()',
    'billing' => 'billingShow.url()',
    'help' => 'helpIndex.url()',
    'user guide' => 'userGuideIndex.url()',
    'support console' => 'supportIndex.url()',
    'support complaints' => 'supportComplaints.url()',
    'support packages' => 'supportPackages.url()',
    'support settings' => 'supportSettings.url()',
]);

test('every page stays reachable from the navigation', function (string $href) {
    $navigation = (string) file_get_contents(resource_path('js/lib/navigation.ts'));

    expect($navigation)->toContain("href: {$href}");
})->with('navigable pages');

test('the desktop sidebar and the mobile menu read the same navigation', function () {
    foreach (['AppSidebar.vue', 'SidebarNavigation.vue'] as $component) {
        expect((string) file_get_contents(resource_path("js/components/{$component}")))
            ->toMatch("/import \\{[^}]*\\buseNavigation\\b[^}]*\\} from '@\\/lib\\/navigation';/");
    }
});

test('the support console is only listed for platform staff', function () {
    $navigation = (string) file_get_contents(resource_path('js/lib/navigation.ts'));

    expect($navigation)
        ->toMatch('/if \(!page\.props\.auth\.user\?\.is_support_staff\)\s*\{\s*return allowed;\s*\}/')
        ->toContain('!page.props.auth.user.can_manage_wipay')
        ->toContain('if (page.props.auth.user.can_manage_google_sign_in)', 'href: googleSettings.url()')
        ->toMatch("/href: googleSettings\.url\(\),\s*staffSection: 'Plataforma',\s*prefetch: false/");
});

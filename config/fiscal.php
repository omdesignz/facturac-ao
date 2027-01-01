<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Record retention
    |--------------------------------------------------------------------------
    |
    | How long issued fiscal documents must be kept. Angola's Código Geral
    | Tributário puts the general obligation at five years counted from the end
    | of the year the document belongs to, and the application refuses to
    | destroy anything still inside that window — including on the owner's own
    | request, because the obligation is not theirs to waive.
    |
    */

    'retention_years' => (int) env('FISCAL_RETENTION_YEARS', 5),

    /*
    |--------------------------------------------------------------------------
    | SAF-T (AO)
    |--------------------------------------------------------------------------
    |
    | The audit file the AGT asks for. The version is the schema the export is
    | written against; the country region is fixed for Angola and lives here so
    | it is stated once rather than repeated through the builder.
    |
    */

    'saft' => [
        'version' => env('SAFT_VERSION', '1.01_01'),
        'tax_country_region' => 'AO',
        'currency_code' => 'AOA',
        'namespace' => 'urn:OECD:StandardAuditFile-Tax:AO_1.01_01',
        'schema_path' => resource_path('saft/SAFTAO1.01_01.xsd.gz.b64'),
        'schema_sha256' => 'e9a938e1f47ac3d84ffbb26d0d95b827fc769a065c9d20533d0262c12f8c2631',
    ],

    /*
    |--------------------------------------------------------------------------
    | Currencies a document may be written in
    |--------------------------------------------------------------------------
    |
    | The kwanza first, because almost every document is in it and it is the
    | only one that needs no exchange rate. The rest are the currencies Angolan
    | companies actually invoice in; anything outside this list is refused
    | rather than accepted and filed as an unrecognised code.
    |
    */

    'currencies' => ['AOA', 'USD', 'EUR', 'ZAR', 'GBP', 'BRL', 'CNY', 'NAD'],

    /*
    |--------------------------------------------------------------------------
    | Printed documents
    |--------------------------------------------------------------------------
    |
    | The AGT expects a printed document to carry the validated-program notice
    | and enough of the signature to be checked against the record. The logo box
    | is the space a company's mark is fitted into without pushing the fiscal
    | fields out of the header.
    |
    */

    'print' => [
        /*
         * PDFs are rendered on demand, never stored. Each document is drawn
         * with the layout version it was issued under, and a layout version
         * is frozen once used: a redesign is a new version for new documents,
         * never an edit to one that documents already depend on.
         */
        // Historical documents which predate print records keep their original backfill.
        'layout' => 'v7',
        'issue_layout' => 'v11',
        'layouts' => [
            'v1' => ['margin_top' => 34, 'font' => 'dejavusans'],
            // Lighter type, hairline rules and one clear total, in the
            // manner of enterprise ERP documents.
            'v2' => [
                'margin_top' => 31,
                'margin_bottom' => 20,
                'margin_header' => 9,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v4' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v5' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v6' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v7' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v8' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v9' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v10' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v11' => [
                'margin_top' => 42,
                'margin_bottom' => 35,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
            'v3' => [
                'margin_top' => 35,
                'margin_bottom' => 20,
                'margin_header' => 10,
                'margin_footer' => 9,
                'font' => 'hankengrotesk',
                'substitutions' => true,
            ],
        ],
        // Repeat requests for the same document share one render for this long.
        'cache_seconds' => (int) env('FISCAL_PDF_CACHE_SECONDS', 600),
        'cache_store' => env('FISCAL_PDF_CACHE_STORE'),
        'paper' => 'A4',
        'logo_max_width_mm' => 45,
        'logo_max_height_mm' => 18,
        'digest_characters' => 8,
    ],

];

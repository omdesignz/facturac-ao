---
paths:
  - 'app/Billing/**'
---

# Billing

## Subscription access and retained fiscal records
SubscriptionAccess is the shared entitlement authority: a new workspace receives one 14-day trial anchored to created_at; pending checkout never restarts it. Active paid periods use plan limits with entitlement_version=1 and explicit feature booleans; legacy paid plans retain access for their paid period. Enforce premium mutations in web middleware and domain actions, scheduled recurring conversion, and external API boundaries. Keep historical document reads/prints, SAF-T, existing report downloads, AGT processing of issued documents and POS shift closure available after expiry. Accepted queued Excel exports may finish after expiry. Catalogue installation is idempotent and must never overwrite staff prices or sold plans. Plans only advertise implemented features: Essencial core invoicing; Negócio adds POS/TV, stock management and guides; Avançado adds recurring invoices, Excel reports and external integrations.

## WiPay is the only subscription payment gateway
Pay4All checkout, simulation, refresh routes and expiry scheduling are retired. Keep historical EMIS models, enums, migrations and audit evidence readable. StartWiPaySubscriptionCheckout may cancel only unpaid legacy simulation attempts and release their checkout lock with an append-only cancellation event; unresolved real or paid legacy charges must remain for reconciliation. Old BILLING_GATEWAY and PAY4ALL settings must never re-enable payment creation or subscription activation.

## Monthly production document allowances
Essencial includes 100 fiscal documents per calendar month, Negócio 500, and Avançado has no cap. Count production issued_at in Africa/Luanda per workspace across all series and billing intervals. Exclude drafts, AGT tests, retries and transport guides. Check under the subscription lock before numbering. Freeze the allowance on each charge at checkout or coupon redemption. A null allowance on an existing charge stays unlimited through that paid period, even after an early renewal or staff edit.

## Monthly allowance alerts must survive concurrent sales
Notify active company owners and administrators by email and push when issuance reaches 90% or 100% of the monthly production allowance. Detect the crossing under the subscription lock because a later recount can miss a threshold. Dispatch only after the outer sale commits and check active management access and channel preferences again at delivery.

## One-time document packs do not renew plans
Only active company managers may start a pack checkout after a capped production allowance is exhausted. Extra documents remain valid through the end of the Luanda month of signed WiPay payment confirmation. Reuse the workspace checkout lock, snapshot the quantity and price, and credit once on fulfilment without mutating the plan or dates. Exclude charges with extra_documents from the purchased plan lookup. Include paid packs when checking issuance, dashboard usage and alert thresholds.

## Staff manage the extra document catalogue
Install the original offer of 50 documents for 1,500 Kz once. Staff set the active quantities and prices in document_packs. Checkout checks the chosen public ID and revision under a shared lock before creating the charge. Reject stale offers and keep existing charges resumable at the original price and quantity. Staff can deactivate a referenced pack and may delete only packs with no charges.

## Staff pack sales use the original confirmed payment
Count a document pack sale once per paid charge matched to a fulfilled production WiPay payment. Sum the original AOA amount and extra documents across all months, including expired and inactive packs. Group buyers by workspace ID. Keep sales figures and buyer details out of customer offers.

## Document pack filters and XLSX use payment dates in Luanda
Use inclusive Luanda calendar dates on subscription_charges.paid_at for the staff catalogue, pack totals, company list and Excel download. Omitted bounds stay open. Build all three worksheets from the same unpaginated production purchases. Bind company names and public IDs as explicit text, and keep dates and amounts numeric. Reject oversized selections before generating a workbook.

## Staff pack trends follow the applied filters
Use the same confirmed charges and original paid values as the sales report across all buyer pages. Group in Luanda time, keep quiet intervals at zero and clip calendar weeks, months and years to the selected dates. An explicit single day shows all 24 hours. An open range starts at the first qualifying sale and ends today unless a bound is supplied.

## Staff revenue and document pack comparisons
Use fulfilled, matching production WiPay charges to count gross AOA payments once, at the confirmed price before fees. Split subscriptions (extra_documents is null) from extra document packs. Compare an inclusive range to the same number of Luanda calendar days immediately before it. With only a start, compare through today. All history and end-only filters have no previous period. Sum counts and amounts before calculating changes. A positive value after zero is new activity with no percentage. Equal totals are unchanged.

## Overall revenue Excel follows the staff report
Use PlatformRevenue summary and trend for the staff-only XLSX. Keep the two sources and the combined total on Resumo. Leave the total outside the sortable rows. Preserve numeric Kz, percentage fractions and Luanda timestamps. Include the previous range and changes only when comparable, use Novo for a positive value after zero and mark undefined revenue shares with a dash. Evolução contains the selected trend intervals. Keep billing downloads private and log the staff member, filters and file checksum.

## Staff plan sales group billing periods and count distinct buyers
Group paid subscription charges by package, retaining standalone plans under their own public ID. Count renewals and the original paid amounts. Exclude document packs even when they reference the plan. Count each workspace once per package across all billing periods. Keep company names on the staff buyer page and in the private Excel download. Planos, Períodos and Empresas must reconcile to subscription totals, including inactive plans. Group the export by billing period and workspace across all pages, use explicit string cells for names and public IDs, and reject oversized downloads before writing a partial file.

## New subscriptions and renewals use company payment history
For staff revenue, rank confirmed production subscription payments by paid_at and then charge ID within each workspace before applying the reporting start date or grouping plans. Only the first payment is new. Subsequent payments count as renewals on the purchased plan even after a plan or interval change. Ignore document packs, free grants and nonqualifying charges. Sum the same count and revenue figures for the dashboard and the Resumo, Planos and Períodos worksheets.

## Compare new and renewal revenue after summing each period
Rank subscription payments across the full company history once for both periods, then split at the Luanda start date. Compute each percentage from summed amounts for each type at the billing interval, plan and platform levels. Include previous-only purchases and omit comparisons when no previous period exists. Keep the same previous amounts and numeric percentage fractions in Resumo, Planos and Períodos.

## Align new subscription and renewal charts across plans and Excel
Use the same ranked company payments as the subscription totals. Only selected payments contribute to trends. Use common Luanda intervals for every plan and billing period, retaining empty intervals as zero. The Subscrições worksheet links editable charts for all plans together and each plan to the matching numeric Kz cells. Save the workbook with charts enabled.

## Separate WiPay verification from merchant activation
Use the existing server configuration until a verified staff member with explicit WiPay access, MFA and recent password confirmation activates an encrypted pair. Obtain both token scopes without checkout or token caching on verification, activation and resume. WiPay shares the endpoint across environments, so require explicit production confirmation. Preserve the payment fingerprint and callback key for each attempt, and prevent rotation while a request is being prepared. Keep all credentials out of page props, old input, logs and activity records.

## WiPay checks without credential storage
Use the dedicated POST verification route for a one-off WiPay check. Never stage credentials, save results, cache a token or initiate checkout on that path. Submitting the form with Enter must only test. Saving requires an explicit, separate confirmation.

## Keep WiPay checkout and transaction IDs separate
Store the hosted redirect UUID in provider_checkout_id. Bind provider_payment_id only to a signed transaction matching the original reference, merchant, amount and currency. For an unfinished older payment, move its placeholder only when the encrypted redirect and checkout-created event prove it. Never rebind a final transaction or infer payment from a browser return.

## One purchase across manual review and delayed WiPay callbacks
A processed é-Kwanza credit and a later signed WiPay callback represent one purchase. Reserve each order and transaction once on the immutable manual event, keeping provider_payment_id for signed evidence. Serialise both paths under the merchant lock and preserve the original credit time, pack month and fulfilment. Flag discrepancies for staff without granting or reversing access again.

## Bill active establishments together and preserve existing terms
Include one active location in trials and free-days grants. Freeze the active count, unit price and per-location allowance under the workspace lock at purchase. Preserve existing terms and pool one monthly allowance per paid place, adding document packs once. Charge only uncovered time through every prepaid period before activating another location. Use one fulfilment path for staff and signed confirmations. Keep activation revenue separate from new subscriptions and renewals.

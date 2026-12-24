---
paths:
  - 'app/Fiscal/Documents/**'
---

# Documents

## Printed signature characters require the SAF-T signature
AGT Decreto Executivo 74/19 annex 6(b) specifies characters 1, 11, 21 and 31 of the SAF-T Hash signature. document_payload_sha256 is a checksum and document_jws is the separate electronic API signature; do not silently treat either as the required legacy signature. The current footer deliberately omits the prefix until the signing/SAF-T integration is resolved. Operation availability must come from recorded goods_available_at/location, never an assumed issue timestamp. Source: https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otq5/~edisp/minfin4949834.pdf

## Transport signatures and print provenance versioning
TransportDocumentPresenter now derives positions 1/11/21/31 only from a verified SAF-T RSA signature; the older invoice-footer caveat still applies to FiscalDocument signatures. Layout v6 adds transport-origin references. Do not edit frozen earlier PDF layouts. FiscalDocumentPrintSource must exclude origin_transport_line_id and order_references from pre-v6 child-row fingerprints so additive columns do not invalidate historical printed documents.

## Homologation requires adjustment source-line references
AGT schema-2 homologation on 2026-10-13 rejected the app-generated NC payload without lines[].referenceInfo.referenceItemLineNo. NC and ND portal fixtures passed after setting 1 for their known single-line original FT. Carry the actual original line number for adjustments; never default every line to 1 or infer from its new position. Portal fixture passes are not proof that the app builder emits this field. Evidence: output/agt-certification-1.1.0/results.json.

## Receipt JSON and SAF-T element casing differ
AGT homologation rejected schema-2 receipt sourceDocumentID.OriginatingON with E01 on 2026-12-24; the JSON key must be originatingON (lowercase initial o). SAF-T XML still uses OriginatingON. Change newly built JSON requests only; never rewrite frozen request bytes or reuse a submissionUUID with a changed body. Evidence: output/agt-sandbox-2026-12-24/register-RG-response.txt and register-RG-corrected-response.txt.

## AGT literal empty error placeholders
AGT homologation returns [""] for empty requestErrorList and document errorList. Treat only literal empty-string entries as empty placeholders after the existing list-container, hash, binding and duplicate-member checks. Keep every nonempty or malformed entry effective and preserve raw response bytes. Evidence: output/agt-sandbox-2026-12-24/vap-invoice-final-verification.json; AgtProjectionReviewTest covers placeholder acceptance and poison entries.

## Discount settlement totals are not cash payments on printed invoices
settlement_total_minor is the AGT discount total, not money received. New print layout v7 derives paid-on-issue only for FR/TV from their gross total; FT/GF/ND/NC show no payment merely because they have discounts. Preserve v1–v6 presenter values and frozen templates for already issued records. V7 reuses the separately pinned v6 sheets and retains v6 goods/transport provenance in its fingerprint. Evidence: the live discounted FT /32 exposed the old false Pago 10.18; regression tests cover the correction and historical print stability.

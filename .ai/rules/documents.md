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

## Freeze v8 only when issuing an RG with withholding or captive VAT
At issue, use v8 for RG receipts with a positive stored withholding or captive amount. Display the amounts attributed to the actual settlement and retain the gross total. Multiple rates can contribute to one amount. Historical print records keep their frozen versions, and missing historical prints follow the original v7 backfill path.

## New prints use v9 and company logo changes preserve previous artwork
New fiscal documents, including RG with settlement withholding and captive VAT, now use fiscal.print.issue_layout v9. Keep v1–v8 immutable and retain the v7 fallback for older fiscal documents without print records. Use document_print_styles when sending a quote or issuing a guide to freeze v2 and the company logo, including its absence. Before replacing a logo, preserve legacy styles while holding the company lock. Preview only an unnumbered sample and keep the selected logo local until an explicit save.

## Freeze v10 proof on new electronic prints and keep previous layouts intact
v10 supersedes v9 for new issues. Keep v1 through v9 immutable, including v9 partials used by v10, and retain v7 for historical backfill. During a production issue only, verify the company JWS and both canonical digests. The FE reference identifies the verified JWS in Facturac. Show it separately from the full document SHA-256 and the programme notice. Never use either as the four legacy SAF-T characters or evidence of acceptance by AGT. Reprints use the original frozen record.

## Preserve the complete AGT kiosk link on paper and mobile
DE 683/25 annex III pp. 19194–19195 lists version 4, while its printed example decodes as version 8. The current AGT partner portal URL exceeds version 4-M byte capacity. Freeze the full encoded URL and QR version at issue, using version 8 on overflow and a larger symbol if necessary. This compatibility choice has no express AGT waiver. Keep level M, UTF-8 bytes, quiet zone, logo and 350 px PNG. Mobile receipts reuse the PDF image. Verify real decodes whenever changing this.

## Keep the seven PDF samples outside fiscal issuance
Use FiscalDocumentSample with the current layout and saved company profile after a workspace match and logo management authorisation. Render a watermark, fictional lines, an FE-DEMO reference and a text-only demonstration QR. Never reserve a number, sign, contact AGT, include a real verification link or write fiscal records. Leave the header blank when previewing an unsaved logo overlay.

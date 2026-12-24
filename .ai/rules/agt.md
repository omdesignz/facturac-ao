---
paths:
  - 'app/Fiscal/Agt/**'
---

# Agt

## Customer association is not producer homologation
AGT contract 2 api.html assigns Basic Auth to the software producer; gestao.html distinguishes producer-owned software keys from AGT-issued taxpayer keys. Guided association consumes only a server-prepared binding for exact workspace/entity/NIF/homologation plus pinned fingerprints, never browser-selected key references. Manual setup is deployment-gated off by default. Test verification and usable FT series do not establish production readiness; real provisioning and activation need separate authorization. See docs/solo-onboarding-acceptance-contract.md.

## Setup continuity keeps company and environment boundaries
Mobile company/setup reads the shared CompanySetupProgress even before a legal entity exists, checks X-Company, and must not cache readiness. Browser continuation carries only the workspace public id, requires authenticated membership, recomputes the next step on arrival, and changes company only through a CSRF-protected explicit PUT. The checklist describes homologation readiness, never permission to issue in production.

## Series summaries are not issuance authorizations
AGT homologation listarSeries can omit seriesInfo when seriesResultCount is zero, or return abbreviated SOFTWARE rows with timestamp creation dates and no approved range or contingency flag. Accept these as listings and retain missing authorization values as null. Never derive limits or contingency from series codes, firstDocumentNumber, or generic SOFTWARE. SyncAgtSeries must refuse importing incomplete authorization data; requesting a series is a separate operation. Live VAP evidence: output/agt-sandbox-2026-12-24/list-series-VAP-adapter-result.json.

## VAP sandbox receipt-backed import completed
Abbreviated listings remain read-only by themselves. A separately captured successful solicitarSerie response and its matching original signed request may supply exact bounds/regime through ImportAgtSeriesAuthorization after scoped checks; this does not relax SyncAgtSeries. Live VAP sandbox series FT8826S14539N was imported and invoice FT FT8826S14539N/1 validated under request 202600004168429. Evidence: output/agt-sandbox-2026-12-24/vap-invoice-final-verification.json. Production remains separately gated.

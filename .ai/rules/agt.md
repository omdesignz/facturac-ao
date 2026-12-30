---
paths:
  - 'app/Fiscal/Agt/**'
---

# Agt

## Customer association is not producer homologation
AGT contract 2 api.html assigns Basic Auth to the software producer; gestao.html distinguishes producer-owned software keys from AGT-issued taxpayer keys. Guided association consumes only a server-prepared binding for exact workspace/entity/NIF/homologation plus pinned fingerprints, never browser-selected key references. Manual setup is deployment-gated off by default. Test verification and usable FT series do not establish production readiness; real provisioning and activation need separate authorization. See docs/solo-onboarding-acceptance-contract.md.

## Setup continuity keeps company and environment boundaries
Mobile company/setup reads the shared CompanySetupProgress even before a legal entity exists, checks X-Company, and must not cache readiness. Browser continuation carries only the workspace public id, requires authenticated membership, recomputes the next step on arrival, and changes company only through a CSRF-protected explicit PUT. The checklist describes homologation readiness, never permission to issue in production.

## Read the supplier from the invoice, never the query envelope
In listarFacturas the envelope taxRegistrationNumber is the querying company. For flat documentEntryResult rows only use taxRegistrationNumber as the received issuer when customerTaxId / customerTaxID matches the workspace company. Reject conflicting identities before any name lookup. Resolve names only from approved received rows with an exact directory NIF match, never from pasted purchases.

## Separate Caixa AGT consultations from writes
A single-document read needs a fresh detail approval bound to the exact company, issuer and document number. Verify the AGT response against both parties before returning any lines or looking up the supplier. QR images and pasted ledgers never authorize writes. Only an explicit save may retain an encrypted, versioned summary. Keep history separate from issuance, purchase imports and fiscal totals.

## Keep received invoice decisions inside the simulator
InboxDecisionSimulation may use the fictional example or a short-lived proof from an approved received listing with explicit pending and validated states. Keep simulated reviews isolated from device approval, producer credentials, transmission, history, purchases and tax records. Only the numbered example supports per-line VAT practice. A live decision needs separate authorization and verified fiscal and API rules.

## Keep each production series bound to its registered establishment
Use SeriesOffices for the AGT agency number. Companies with several sites choose an active establishment explicitly and register its agency with AGT. Preserve leading zeroes, verify every returned agency and keep SEDE grants attached to their original site. Scope device approval, duplicate checks and numbering to the site, type and year. The production integration polls obterEstado for submission status and has no AGT callback URL.

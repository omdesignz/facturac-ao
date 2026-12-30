---
paths:
  - 'app/Fiscal/Agents/**'
---

# Agents

## Bind agent tools to one consent and fiscal identity
Resolve the active manager, company, entitlement and individual permissions on every call. Accept only the dedicated opaque bearer at /mcp. An agent may submit review proposals or, with explicit separate consent, an unsent quote draft. Never expose signing, issuance, AGT decisions, movements, payments, invitations or raw files. Metadata fetches are limited to pinned provider addresses.

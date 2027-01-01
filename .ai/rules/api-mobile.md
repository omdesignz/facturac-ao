---
paths:
  - 'app/Http/Controllers/Api/Mobile/**'
---

# Api Mobile

## Keep mobile PDF reprints separate from customer opens
Fetch an existing fiscal print through the authenticated company-scoped documents/{documentPublicId}/pdf route. The signed share page records a customer view. Check permission and refusal state on each request, use FiscalDocumentPrints::pdf on the frozen record and never rebuild the signature or QR on the device.

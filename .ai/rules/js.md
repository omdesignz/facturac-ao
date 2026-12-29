---
paths:
  - resources/js/app.ts
---

# Js

## Consume customer access fragments before Inertia starts
Inertia records the initial hash and can restore it after Vue mounts. Remove the Portal do Cliente credential before createInertiaApp, hand it to the entry component once in memory and leave other anchors intact. Never put the credential or code in a route query, Inertia props or browser storage.

---
paths:
  - app/Jobs/GenerateTransactionExport.php
  - app/Jobs/SubmitAgtDocument.php
  - app/Jobs/FulfillPayment.php
---

# Jobs

## Background Excel exports preserve access and a captured document selection
Capture company-scoped document IDs when the export is requested; queued generation must not recalculate the selection. Use a durable queue (never sync), private local storage shared by web and worker, and requester plus current-company checks on downloads. Recheck active membership before generating and publishing. Publish only completed files, expose safe failure messages, and expire downloads after 24 hours. The worker timeout is 60 seconds; queue retry_after/visibility must exceed it (database default is 90). The default queue worker and scheduled reports:prune-exports command must run in deployment.

## Private exports support object storage
The earlier local-storage requirement is superseded: uploads, logos, workspace archives and report exports use filesystems.private_disk (PRIVATE_FILESYSTEM_DISK), with a private bucket shared by web and workers in production. Never call path() on that disk; generate ZIP/XLSX files in temporary local files, stream completed files to the disk, and clean temporary files in finally blocks. Preserve requester/company access checks and expiry. AGT signing-key custody is separate and must not be moved into this bucket.

## Duplicate registration IDs require bound status reconciliation
AGT homologation can return HTTP 200 with E99 and the original requestID on byte-identical UUID replay after a lost acknowledgement. E99 is generic and is never proof of acceptance or validity. Preserve frozen bytes/UUID and raw error evidence, schedule a status query only for an unambiguous original ID, and require the bound document/NIF/schema/hash checks before granting validity. Missing IDs, mixed errors, conflicting evidence and mismatched documents fail closed.

## Keep staging WiPay fulfilment on its own queue
The Laravel Cloud staging app has separate database workers for agt and wipay-sandbox. Preserve the same wipay-sandbox queue for signed callbacks and payments:recover. A successful return and a paid Payment can still leave a charge pending if the worker is missing. Verify fulfilled_at and one subscription-activated or documents-credited event. Keep unrelated default jobs out of sandbox recovery.

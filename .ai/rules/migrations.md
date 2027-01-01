---
paths:
  - 'database/migrations/**'
---

# Migrations

## Keep live register and queue indexes safe to resume
Build and drop PostgreSQL indexes on these populated tables concurrently outside a migration transaction. A failed build can leave an invalid index with the expected name. Check the definition and readiness on the write connection before retrying, preserve working indexes and stop on conflicts. Keep both workspace_id and legal_entity_id ahead of document_date and id for the unfiltered document register. The environment-specific analytics index serves a different query.

---
paths:
  - tests/Unit/PostgresAgtWorkerTest.php
---

# Unit

## Disconnect resolved queue and cache PDOs before forking
DB::purge alone does not close PDOs retained by already-resolved DatabaseQueue/DatabaseStore instances. Disconnect the queue DB, cache DB and cache lock connections before pcntl_fork, then purge the DB manager. Assert a distinct pg_backend_pid for every child. Shared inherited PDOs caused intermittent missed polls and mixed SQL results on PostgreSQL 18.7.

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->applyIndexes(true);
    }

    public function down(): void
    {
        $this->applyIndexes(false);
    }

    private function applyIndexes(bool $create): void
    {
        $postgres = match (DB::getDriverName()) {
            'pgsql' => true,
            'sqlite' => false,
            default => throw new RuntimeException('Register indexes require PostgreSQL or SQLite.'),
        };
        $definitions = [
            'fiscal_documents_register_order_idx' => 'fiscal_documents (workspace_id, legal_entity_id, document_date, id)',
            'notifications_feed_order_idx' => 'notifications (notifiable_type, notifiable_id, created_at, id)',
            'notifications_unread_owner_idx' => 'notifications (notifiable_type, notifiable_id) WHERE (read_at IS NULL)',
            'payments_unfulfilled_status_idx' => 'payments (status, id) WHERE (fulfilled_at IS NULL)',
            'customers_entity_name_order_idx' => 'customers (legal_entity_id, name, id)',
            'catalogue_items_entity_name_order_idx' => $postgres
                ? 'catalogue_items (legal_entity_id, name, id) INCLUDE (type)'
                : 'catalogue_items (legal_entity_id, name, id, type)',
            'recurring_invoices_due_order_idx' => 'recurring_invoices (is_active, next_run_on, id)',
            'subscription_charges_paid_window_idx' => 'subscription_charges (status, paid_at) WHERE (paid_at IS NOT NULL)',
            'agt_submissions_dispatch_status_idx' => 'agt_submissions (status)',
            'agt_submissions_returned_document_idx' => $postgres
                ? "agt_submissions (fiscal_document_id) WHERE ((qualified_projection ->> 'operational_status'::text) = 'invalid'::text)"
                : "agt_submissions (fiscal_document_id) WHERE json_extract(qualified_projection, '$.\"operational_status\"') = 'invalid'",
        ];

        $online = $postgres ? ' CONCURRENTLY' : '';
        $preview = DB::connection()->pretending();
        $existing = $preview ? [] : $this->indexStates($definitions, $postgres);
        foreach ($create ? $definitions : array_reverse($definitions) as $name => $definition) {
            if ($create && ($existing[$name] ?? false)) {
                continue;
            }
            if (isset($existing[$name]) || ($preview && ! $create)) {
                DB::statement("DROP INDEX{$online} {$name}");
            }
            if ($create) {
                DB::statement("CREATE INDEX{$online} {$name} ON {$definition}");
            }
        }

        if (! $preview) {
            $states = $this->indexStates($definitions, $postgres);
            if (count($states) !== ($create ? count($definitions) : 0) || in_array(false, $states, true)) {
                throw new RuntimeException('Register index verification failed.');
            }
        }
    }

    /**
     * A failed concurrent build can leave an invalid index. Only retry our exact definition.
     *
     * @param  array<string, string>  $definitions
     * @return array<string, bool> Index name to readiness
     */
    private function indexStates(array $definitions, bool $postgres): array
    {
        $names = implode(', ', array_fill(0, count($definitions), '?'));
        $query = $postgres ? <<<SQL
            SELECT c.relname AS name,
                   replace(replace(pg_get_indexdef(c.oid), ' ON ' || quote_ident(n.nspname) || '.', ' ON '), ' USING btree ', ' ') AS definition,
                   i.indisvalid AND i.indisready AND i.indislive AS ready,
                   NOT i.indislive OR EXISTS (
                       SELECT 1 FROM pg_stat_progress_create_index p
                       WHERE p.datname = current_database() AND p.index_relid = c.oid
                   ) AS busy
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_index i ON i.indexrelid = c.oid
            WHERE n.nspname = current_schema() AND c.relname IN ({$names})
            SQL : "SELECT name, sql AS definition, 1 AS ready, 0 AS busy FROM sqlite_master WHERE name IN ({$names})";

        $states = [];
        foreach (DB::connection()->selectFromWriteConnection($query, array_keys($definitions)) as $row) {
            $name = $row->name;
            if ($row->busy || $row->definition !== "CREATE INDEX {$name} ON {$definitions[$name]}") {
                throw new RuntimeException("Unexpected or busy index: {$name}.");
            }
            $states[$name] = (bool) $row->ready;
        }

        return $states;
    }
};

<?php

use App\Models\FiscalDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function registerQueryIndexes(): Migration
{
    return require database_path('migrations/2027_01_01_154719_add_register_and_queue_query_indexes.php');
}

test('register and queue indexes are usable non-unique access paths in the expected order', function () {
    $indexes = [
        'fiscal_documents_register_order_idx' => ['fiscal_documents', ['workspace_id', 'legal_entity_id', 'document_date', 'id']],
        'notifications_feed_order_idx' => ['notifications', ['notifiable_type', 'notifiable_id', 'created_at', 'id']],
        'notifications_unread_owner_idx' => ['notifications', ['notifiable_type', 'notifiable_id']],
        'payments_unfulfilled_status_idx' => ['payments', ['status', 'id']],
        'customers_entity_name_order_idx' => ['customers', ['legal_entity_id', 'name', 'id']],
        'catalogue_items_entity_name_order_idx' => ['catalogue_items', ['legal_entity_id', 'name', 'id', 'type']],
        'recurring_invoices_due_order_idx' => ['recurring_invoices', ['is_active', 'next_run_on', 'id']],
        'subscription_charges_paid_window_idx' => ['subscription_charges', ['status', 'paid_at']],
        'agt_submissions_dispatch_status_idx' => ['agt_submissions', ['status']],
        'agt_submissions_returned_document_idx' => ['agt_submissions', ['fiscal_document_id']],
    ];

    foreach ($indexes as $name => [$table, $columns]) {
        $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);
        expect($index)->not->toBeNull($name)
            ->and($index['columns'])->toBe($columns)
            ->and($index['unique'])->toBeFalse();
    }

    $definitions = DB::getDriverName() === 'pgsql'
        ? DB::table('pg_indexes')->whereRaw('schemaname = current_schema()')->whereIn('indexname', array_keys($indexes))->pluck('indexdef', 'indexname')
        : DB::table('sqlite_master')->whereIn('name', array_keys($indexes))->pluck('sql', 'name');

    expect($definitions['notifications_unread_owner_idx'])->toContain('WHERE', 'read_at IS NULL')
        ->and($definitions['payments_unfulfilled_status_idx'])->toContain('WHERE', 'fulfilled_at IS NULL')
        ->and($definitions['subscription_charges_paid_window_idx'])->toContain('WHERE', 'paid_at IS NOT NULL')
        ->and($definitions['agt_submissions_returned_document_idx'])->toContain('WHERE', 'operational_status', "'invalid'");

    if (DB::getDriverName() === 'pgsql') {
        expect($definitions['catalogue_items_entity_name_order_idx'])->toContain('INCLUDE (type)');
    }

    registerQueryIndexes()->up();
});

test('the migration plans concurrent PostgreSQL builds and independent concurrent drops outside transactions', function () {
    $migration = registerQueryIndexes();
    expect($migration->withinTransaction)->toBeFalse();
    $online = DB::getDriverName() === 'pgsql' ? ' CONCURRENTLY' : '';

    foreach (['up' => 'CREATE', 'down' => 'DROP'] as $method => $verb) {
        $statements = DB::pretend(fn () => $migration->{$method}());
        expect($statements)->toHaveCount(10);
        foreach ($statements as $statement) {
            expect($statement['query'])->toStartWith("{$verb} INDEX{$online} ")->not->toContain('CASCADE');
        }
    }
});

test('a partial index deployment can resume and roll back without changing data or previous indexes', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('PostgreSQL concurrent DDL requires the standalone migration runner.');
    }

    $document = FiscalDocument::factory()->create();
    $before = $document->fresh()->getRawOriginal();
    $migration = registerQueryIndexes();
    DB::statement('DROP INDEX notifications_feed_order_idx');
    $migration->up();
    expect(Schema::hasIndex('notifications', 'notifications_feed_order_idx'))->toBeTrue();
    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('notifications', 'notifications_feed_order_idx'))->toBeFalse()
        ->and(Schema::hasIndex('fiscal_documents', 'fiscal_documents_register_order_idx'))->toBeFalse()
        ->and(Schema::hasIndex('fiscal_documents', 'fiscal_documents_analytics_month_idx'))->toBeTrue();
    $migration->up();
    expect($document->fresh()->getRawOriginal())->toBe($before);
});

test('a conflicting index definition stops both directions before any changes', function () {
    DB::statement('DROP INDEX fiscal_documents_register_order_idx');
    DB::statement('DROP INDEX notifications_unread_owner_idx');
    DB::statement('CREATE INDEX notifications_unread_owner_idx ON notifications (notifiable_type, notifiable_id)');
    $migration = registerQueryIndexes();
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'notifications_unread_owner_idx')
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'notifications_unread_owner_idx');
    expect(Schema::hasIndex('fiscal_documents', 'fiscal_documents_register_order_idx'))->toBeFalse()
        ->and(Schema::hasIndex('notifications', 'notifications_unread_owner_idx'))->toBeTrue()
        ->and(Schema::hasIndex('agt_submissions', 'agt_submissions_returned_document_idx'))->toBeTrue();
});

<?php

use App\Actions\IssueFiscalDocument;
use App\Actions\SaveFiscalDocumentDraft;
use App\AgtConnectionStatus;
use App\AgtSubmissionAttemptOperation;
use App\AgtSubmissionStatus;
use App\Fiscal\Agt\Contracts\JwsSigner;
use App\Fiscal\Documents\AgtSubmissionExecution;
use App\Fiscal\Documents\CurrentAgtState;
use App\Jobs\SubmitAgtDocument;
use App\Models\AgtConnection;
use App\Models\AgtSubmission;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class)->group('postgresql');

beforeEach(function () {
    if (getenv('FISCAL_PG_GATE') !== '1') {
        $this->markTestSkipped('Isolated PostgreSQL queue worker gate.');
    }
    expect(app()->environment())->toBe('testing');
    expect(DB::getDriverName())->toBe('pgsql');
    expect(str_starts_with(DB::connection()->getDatabaseName(), 'facturac_test_verification_cr1_'))->toBeTrue();
    expect(function_exists('pcntl_fork'))->toBeTrue();
    $this->artisan('migrate:fresh', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.connection', 'pgsql');
    config()->set('queue.failed.database', 'pgsql');
    config()->set('cache.default', 'database');
    config()->set('cache.stores.database.connection', 'pgsql');
    config()->set('cache.stores.database.lock_connection', 'pgsql');
    config()->set('agt.environments.production.enabled', false);
    Cache::forgetDriver('database');
    app()->forgetInstance('cache.store');
    $limiterCallback = app(RateLimiter::class)->limiter('agt');
    expect($limiterCallback)->toBeInstanceOf(Closure::class);
    app()->instance(RateLimiter::class, (new RateLimiter(Cache::store('database')))->for('agt', $limiterCallback));
    expect(app(CacheRepository::class)->getStore())->toBeInstanceOf(DatabaseStore::class);
    Notification::fake();
    Mail::fake();
    Http::preventStrayRequests();
    app()->instance(JwsSigner::class, new class implements JwsSigner
    {
        public function sign(array $payload, string $keyReference): string
        {
            return 'test.signature.bytes';
        }

        public function fingerprint(string $keyReference): string
        {
            return hash('sha256', $keyReference);
        }
    });
    expect(config('queue.connections.database.retry_after'))->toBeGreaterThan(25);
});

/** @return array{submission: AgtSubmission, series: FiscalSeries} */
function agtWorkerIssue(): array
{
    $user = User::factory()->withWorkspace()->create();
    $entity = LegalEntity::factory()->configured()->create(['workspace_id' => $user->current_workspace_id]);
    $establishment = Establishment::factory()->headOffice()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id]);
    $connection = AgtConnection::factory()->create([
        'workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'status' => AgtConnectionStatus::Verified,
        'software_key_reference' => 'software/test', 'taxpayer_key_reference' => 'taxpayer/test',
        'software_key_fingerprint' => hash('sha256', 'software/test'), 'taxpayer_key_fingerprint' => hash('sha256', 'taxpayer/test'),
    ]);
    $series = FiscalSeries::factory()->create(['workspace_id' => $entity->workspace_id, 'legal_entity_id' => $entity->id, 'establishment_id' => $establishment->id, 'agt_connection_id' => $connection->id]);
    $draft = app(SaveFiscalDocumentDraft::class)->execute($entity, $user, [
        'document_type' => 'FT', 'document_date' => now()->toDateString(), 'due_date' => null, 'currency_code' => 'AOA',
        'establishment_public_id' => $establishment->public_id, 'customer_public_id' => null,
        'customer' => ['name' => 'Worker test', 'tax_identification_number' => '999999999', 'country_code' => 'AO', 'address_line' => null],
        'notes' => null, 'references_document_public_id' => null, 'adjustment_reason' => null,
        'lines' => [['operation_type' => 'SG', 'operation_date' => null, 'product_code' => 'TEST', 'product_description' => 'Worker test', 'quantity' => '1', 'unit_of_measure' => 'UN', 'unit_price' => '100', 'discount_percentage' => '0', 'tax_type' => 'IVA', 'tax_code' => 'NOR', 'tax_percentage' => '14', 'tax_exemption_code' => null]],
    ]);
    $submission = DB::transaction(function () use ($draft, $user, $series): AgtSubmission {
        $submission = app(IssueFiscalDocument::class)->execute($draft, $user, $series->public_id, $draft->revision);
        expect(DB::table('jobs')->count())->toBe(0);

        return $submission;
    });
    expect(DB::table('jobs')->count())->toBe(1);

    return compact('submission', 'series');
}

/** Disconnect PDO handles retained by resolved stores before forking workers. */
function disconnectAgtWorkerStores(): void
{
    $queue = app('queue')->connection('database');
    $store = Cache::store('database')->getStore();
    if (! $queue instanceof DatabaseQueue || ! $store instanceof DatabaseStore) {
        throw new RuntimeException('The worker gate requires database-backed stores.');
    }
    $queue->getDatabase()->disconnect();
    $store->getConnection()->disconnect();
    $store->getLockConnection()->disconnect();
    DB::purge('pgsql');
}

/** @return list<array{exit: int, output: string, backend_pid: int}> */
function agtDatabaseWorkers(int $workers = 1): array
{
    $directory = sys_get_temp_dir().'/agt-worker-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $pids = [];
    disconnectAgtWorkerStores();
    try {
        for ($index = 0; $index < $workers; $index++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork a queue worker');
            }
            if ($pid === 0) {
                DB::purge('pgsql');
                file_put_contents($directory.'/ready-'.$index, 'ready');
                $deadline = microtime(true) + 10;
                while (! file_exists($directory.'/start')) {
                    if (microtime(true) > $deadline) {
                        exit(2);
                    }
                    usleep(1000);
                }
                try {
                    $backendPid = (int) app('queue')->connection('database')->getDatabase()
                        ->selectOne('SELECT pg_backend_pid() AS pid')->pid;
                    $exit = Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'agt', '--once' => true, '--sleep' => 0, '--timeout' => 25, '--tries' => 5, '--memory' => 512, '--no-interaction' => true]);
                    file_put_contents($directory.'/result-'.$index, json_encode(['exit' => $exit, 'output' => Artisan::output(), 'backend_pid' => $backendPid], JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (Throwable $exception) {
                    file_put_contents($directory.'/result-'.$index, json_encode(['exit' => 1, 'output' => $exception->getMessage()], JSON_THROW_ON_ERROR));
                    exit(1);
                }
            }
            $pids[] = $pid;
        }
        $deadline = microtime(true) + 35;
        while (count(glob($directory.'/ready-*')) !== $workers) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Workers did not reach the barrier');
            }
            usleep(1000);
        }
        file_put_contents($directory.'/start', 'start');
        foreach ($pids as $pid) {
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Queue worker timed out');
                }
                usleep(1000);
            }
            $workerIndex = array_search($pid, $pids, true);
            $resultFile = $directory.'/result-'.$workerIndex;
            expect(pcntl_wexitstatus($status))->toBe(0, is_file($resultFile) ? file_get_contents($resultFile) : 'Worker result missing');
        }
        $results = array_map(fn (int $index): array => json_decode(file_get_contents($directory.'/result-'.$index), true, flags: JSON_THROW_ON_ERROR), range(0, $workers - 1));
        expect(array_column($results, 'exit'))->toBe(array_fill(0, $workers, 0));
        expect(count(array_unique(array_column($results, 'backend_pid'))))->toBe($workers);

        return $results;
    } finally {
        foreach ($pids as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGTERM);
                pcntl_waitpid($pid, $status);
            }
        }
        foreach (glob($directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
        DB::purge('pgsql');
    }
}

function agtWorkerAdvanceDue(AgtSubmission $submission): void
{
    $submission->refresh()->update(['next_attempt_at' => now()->subSecond()]);
    DB::table('jobs')->where('queue', 'agt')->update(['available_at' => now()->subSecond()->getTimestamp()]);
}

/** @return array<string, mixed> */
function agtWorkerValidResponse(AgtSubmission $submission): array
{
    return ['resultCode' => '0', 'requestErrorList' => [''], 'documentStatusList' => [[
        'documentNo' => $submission->fiscalDocument->document_no, 'documentStatus' => 'V', 'errorList' => [''],
    ]]];
}

test('PostgreSQL workers consume committed unique issuance and delayed polls through the durable queue', function () {
    ['submission' => $submission, 'series' => $series] = agtWorkerIssue();
    Http::fake(function (Request $request) use ($submission) {
        if (str_ends_with($request->url(), '/registarFactura')) {
            return Http::response(['requestID' => '123456789012345']);
        }

        return Http::response($submission->attempts()->where('operation', AgtSubmissionAttemptOperation::QueryStatus)->exists()
            ? agtWorkerValidResponse($submission) : ['resultCode' => '8', 'requestErrorList' => ['']]);
    });
    SubmitAgtDocument::dispatch($submission->id);
    expect(DB::table('jobs')->count())->toBe(1);
    agtDatabaseWorkers(2);
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and($submission->attempts()->count())->toBe(1);
    agtDatabaseWorkers();
    expect($submission->attempts()->count())->toBe(1);
    $this->artisan('agt:dispatch-due-submissions')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1);
    agtWorkerAdvanceDue($submission);
    $this->artisan('agt:dispatch-due-submissions')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1);
    $pollWorkers = agtDatabaseWorkers(2);
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Processing, json_encode([
        'workers' => $pollWorkers,
        'jobs' => DB::table('jobs')->get(['attempts', 'reserved_at', 'available_at'])->all(),
        'next_attempt_at' => $submission->fresh()->next_attempt_at?->toIso8601String(),
        'lease' => $submission->fresh()->operation_lease_expires_at?->toIso8601String(),
        'database_now' => AgtSubmissionExecution::databaseNow()->toIso8601String(),
        'php_now' => now()->toIso8601String(),
        'rate_limit' => config('agt.transport.rate_limit_per_minute'),
    ], JSON_THROW_ON_ERROR))
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1);
    agtWorkerAdvanceDue($submission);
    agtDatabaseWorkers();
    expect(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBeTrue()
        ->and($series->fresh()->next_number)->toBe(2)
        ->and($submission->attempts()->count())->toBe(3)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('PostgreSQL worker releases a transient delivery and reconciles a duplicate original ID before validity', function () {
    ['submission' => $submission, 'series' => $series] = agtWorkerIssue();
    $body = $submission->request_body;
    Http::fake(function (Request $request) use ($submission) {
        if (str_ends_with($request->url(), '/obterEstado')) {
            return Http::response(agtWorkerValidResponse($submission));
        }

        return $submission->attempts()->exists()
            ? Http::response(['requestID' => '123456789012345', 'errorList' => [['idError' => 'E99']]])
            : Http::response([], 503);
    });
    agtDatabaseWorkers();
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Retrying)
        ->and(DB::table('jobs')->value('attempts'))->toBe(1)
        ->and(DB::table('jobs')->value('reserved_at'))->toBeNull()
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThan(now()->getTimestamp());
    agtDatabaseWorkers();
    expect($submission->attempts()->count())->toBe(1);
    agtWorkerAdvanceDue($submission);
    $this->artisan('agt:dispatch-due-submissions')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1);
    agtDatabaseWorkers();
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and($submission->fresh()->last_error_codes)->toBe(['E99'])
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse();
    agtWorkerAdvanceDue($submission);
    agtDatabaseWorkers();
    expect(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBeTrue()
        ->and($submission->attempts()->where('operation', AgtSubmissionAttemptOperation::RegisterInvoice)->pluck('request_body')->unique()->all())->toBe([$body])
        ->and($series->fresh()->next_number)->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('PostgreSQL worker exhaustion drains the queue and scheduler does not restart a terminal delivery', function () {
    ['submission' => $submission, 'series' => $series] = agtWorkerIssue();
    $body = $submission->request_body;
    Http::fake(['*' => Http::response([], 503)]);
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        agtDatabaseWorkers();
        expect($submission->fresh()->attempt_count)->toBe($attempt);
        if ($attempt < 5) {
            expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Retrying)
                ->and(DB::table('jobs')->value('attempts'))->toBe($attempt);
            agtWorkerAdvanceDue($submission);
        }
    }
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Failed)
        ->and($submission->fresh()->next_attempt_at)->toBeNull()
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse()
        ->and($submission->attempts()->pluck('request_body')->unique()->all())->toBe([$body])
        ->and($series->fresh()->next_number)->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0);
    $this->artisan('agt:dispatch-due-submissions')->assertSuccessful();
    agtDatabaseWorkers();
    expect($submission->attempts()->count())->toBe(5)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('PostgreSQL workers share AGT rate limits and release delayed polls without touching fiscal evidence', function () {
    config()->set('agt.transport.rate_limit_per_minute', 1);
    ['submission' => $submission, 'series' => $series] = agtWorkerIssue();
    Http::fake(fn (Request $request) => Http::response(str_ends_with($request->url(), '/registarFactura')
        ? ['requestID' => '123456789012345'] : agtWorkerValidResponse($submission)));
    agtDatabaseWorkers();
    expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received);
    agtWorkerAdvanceDue($submission);
    agtDatabaseWorkers();
    expect($submission->attempts()->count())->toBe(1)
        ->and($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
        ->and(DB::table('jobs')->value('attempts'))->toBe(1)
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThan(now()->getTimestamp())
        ->and(CurrentAgtState::validated($submission->fiscalDocument))->toBeFalse();
    app(RateLimiter::class)->clear(md5('agtconnection:'.$submission->agt_connection_id));
    agtWorkerAdvanceDue($submission);
    agtDatabaseWorkers();
    expect(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBeTrue()
        ->and($series->fresh()->next_number)->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('PostgreSQL reserved queue work survives a killed worker and recovers after the queue and outbox leases expire', function () {
    ['submission' => $submission, 'series' => $series] = agtWorkerIssue();
    $body = $submission->request_body;
    $uuid = $submission->submission_uuid;
    $marker = sys_get_temp_dir().'/agt-claimed-worker-'.bin2hex(random_bytes(8));
    Http::fake(function () use ($marker): never {
        file_put_contents($marker, 'claimed');
        while (true) {
            usleep(10000);
        }
    });
    DB::purge('pgsql');
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to fork a killable worker');
    }
    if ($pid === 0) {
        DB::purge('pgsql');
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'agt', '--once' => true, '--sleep' => 0, '--timeout' => 25, '--tries' => 5, '--memory' => 512, '--no-interaction' => true]);
        exit(0);
    }
    try {
        $deadline = microtime(true) + 10;
        while (! file_exists($marker)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Queue worker did not claim the document');
            }
            usleep(1000);
        }
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        expect(pcntl_wifsignaled($status))->toBeTrue()
            ->and(pcntl_wtermsig($status))->toBe(SIGKILL);
        DB::purge('pgsql');
        expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Sending)
            ->and($submission->attempts()->count())->toBe(0)
            ->and(DB::table('jobs')->value('reserved_at'))->not->toBeNull();
        $submission->refresh()->update(['operation_lease_expires_at' => now('UTC')->subSecond(), 'next_attempt_at' => now()->subSecond()]);
        DB::table('jobs')->update(['reserved_at' => now()->subSeconds(config('queue.connections.database.retry_after') + 1)->getTimestamp()]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response(str_ends_with($request->url(), '/registarFactura')
            ? ['requestID' => '123456789012345'] : agtWorkerValidResponse($submission)));
        agtDatabaseWorkers();
        expect($submission->fresh()->status)->toBe(AgtSubmissionStatus::Received)
            ->and($submission->fresh()->operation_sequence)->toBe(2)
            ->and($submission->fresh()->submission_uuid)->toBe($uuid)
            ->and($submission->attempts()->firstOrFail()->request_body)->toBe($body);
        agtWorkerAdvanceDue($submission);
        agtDatabaseWorkers();
        expect(CurrentAgtState::acceptanceEvidenceSatisfied($submission->fiscalDocument))->toBeTrue()
            ->and($series->fresh()->next_number)->toBe(2)
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    } finally {
        if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        if (is_file($marker)) {
            unlink($marker);
        }
        DB::purge('pgsql');
    }
});

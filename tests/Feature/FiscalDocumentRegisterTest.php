<?php

use App\AgtSubmissionStatus;
use App\FiscalDocumentEventType;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\AgtConnection;
use App\Models\AgtSubmission;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentEvent;
use App\Models\FiscalDocumentSettlement;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{
 *     user: User,
 *     workspace: Workspace,
 *     legal_entity: LegalEntity,
 *     establishment: Establishment,
 *     customer: Customer
 * }
 */
function fiscalRegisterCompany(WorkspaceRole $role = WorkspaceRole::Owner): array
{
    $owner = User::factory()->withWorkspace('Livro fiscal')->create();
    $workspace = $owner->currentWorkspace()->firstOrFail();
    $legalEntity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $workspace->id,
        'legal_name' => 'Livro Fiscal, Lda.',
        'tax_identification_number' => '5000000033',
    ]);
    $establishment = Establishment::factory()->headOffice()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'name' => 'Sede do livro',
        'code' => 'SEDE',
    ]);
    $customer = Customer::factory()->create([
        'workspace_id' => $workspace->id,
        'legal_entity_id' => $legalEntity->id,
        'name' => 'Cliente Alvo, Lda.',
        'tax_identification_number' => '5411111133',
        'email' => 'financeiro@cliente-alvo.test',
    ]);

    if ($role === WorkspaceRole::Owner) {
        $user = $owner;
    } else {
        $user = User::factory()->create(['current_workspace_id' => $workspace->id]);
        WorkspaceMembership::factory()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);
    }

    return compact('user', 'workspace', 'establishment', 'customer') + [
        'legal_entity' => $legalEntity,
    ];
}

/** @param array<string, mixed> $overrides */
function fiscalRegisterDocument(array $company, array $overrides = []): FiscalDocument
{
    return FiscalDocument::factory()->create([
        'workspace_id' => $company['workspace']->id,
        'legal_entity_id' => $company['legal_entity']->id,
        'establishment_id' => $company['establishment']->id,
        'customer_id' => $company['customer']->id,
        'created_by_user_id' => $company['user']->id,
        'updated_by_user_id' => $company['user']->id,
        'customer_name' => $company['customer']->name,
        'customer_tax_identification_number' => $company['customer']->tax_identification_number,
        'gross_total_minor' => 114_000,
        ...$overrides,
    ]);
}

test('the fiscal register unifies drafts and AGT workflow outcomes', function () {
    $company = fiscalRegisterCompany();
    $draft = fiscalRegisterDocument($company, [
        'document_type' => FiscalDocumentType::CreditNote,
        'status' => FiscalDocumentStatus::Draft,
        'document_no' => null,
    ]);
    $issued = fiscalRegisterDocument($company, [
        'document_type' => FiscalDocumentType::Invoice,
        'status' => FiscalDocumentStatus::Issued,
        'document_no' => 'FT 2026SEDE/1',
        'issued_at' => now(),
        'frozen_at' => now(),
        'system_entry_at' => now(),
    ]);
    $connection = AgtConnection::factory()->create([
        'workspace_id' => $company['workspace']->id,
        'legal_entity_id' => $company['legal_entity']->id,
    ]);
    $submission = AgtSubmission::factory()->create([
        'workspace_id' => $company['workspace']->id,
        'legal_entity_id' => $company['legal_entity']->id,
        'fiscal_document_id' => $issued->id,
        'agt_connection_id' => $connection->id,
        'status' => AgtSubmissionStatus::Valid,
        'request_id' => '202600000000033',
        'safe_message' => 'Documento validado pela AGT.',
        'completed_at' => now(),
    ]);
    recordAuthoritativeAgtAcceptance($issued);

    $this->actingAs($company['user'])
        ->get(route('documents.index'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('summary.total', 2)
            ->where('summary.draft', 1)
            ->where('summary.active', 0)
            ->where('summary.valid', 1)
            ->where('summary.attention', 0)
            ->where('permissions.create', true)
            ->has('documents.data', 2)
            ->where('documents.data.0.public_id', $issued->public_id)
            ->where('documents.data.0.workflow_status', 'valid')
            ->where('documents.data.0.submission.public_id', $submission->public_id)
            ->where('documents.data.0.can_print', true)
            ->where('documents.data.0.can_send', true)
            ->where('documents.data.1.public_id', $draft->public_id)
            ->where('documents.data.1.workflow_status', 'draft')
            ->where('documents.data.1.can_edit', true)
            ->where('documents.data.1.can_print', false));
});

test('the register distinguishes current collection balances from fiscal workflow', function () {
    $company = fiscalRegisterCompany();
    $issued = ['status' => FiscalDocumentStatus::Issued, 'document_type' => FiscalDocumentType::Invoice];
    $current = fiscalRegisterDocument($company, $issued + ['document_no' => 'FT BAL/1', 'due_date' => now()->addDay()]);
    $overdue = fiscalRegisterDocument($company, $issued + ['document_no' => 'FT BAL/2', 'due_date' => now()->subDay()]);
    $credited = fiscalRegisterDocument($company, $issued + ['document_no' => 'FT BAL/3']);
    $credit = fiscalRegisterDocument($company, [
        'status' => FiscalDocumentStatus::Issued,
        'document_type' => FiscalDocumentType::CreditNote,
        'document_no' => 'NC BAL/1',
        'references_document_id' => $credited->id,
    ]);
    $paidOnIssue = fiscalRegisterDocument($company, [
        'status' => FiscalDocumentStatus::Issued,
        'document_type' => FiscalDocumentType::InvoiceReceipt,
        'document_no' => 'FR BAL/1',
    ]);
    $receipt = fiscalRegisterDocument($company, [
        'status' => FiscalDocumentStatus::Issued,
        'document_type' => FiscalDocumentType::Receipt,
        'document_no' => 'RG BAL/1',
    ]);
    FiscalDocumentSettlement::query()->create([
        'workspace_id' => $company['workspace']->id,
        'legal_entity_id' => $company['legal_entity']->id,
        'fiscal_document_id' => $receipt->id,
        'settled_document_id' => $overdue->id,
        'settled_document_no' => $overdue->document_no,
        'amount_minor' => 50_000,
    ]);
    $draft = fiscalRegisterDocument($company);

    $this->actingAs($company['user'])->get(route('documents.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('documents.data', function ($rows) use ($current, $overdue, $credited, $paidOnIssue, $credit, $receipt, $draft): bool {
                $byId = collect($rows)->keyBy('public_id');

                expect($byId[$current->public_id]['balance'])->toBe([
                    'outstanding_minor' => 114_000, 'label' => 'Por receber', 'tone' => 'neutral',
                ])->and($byId[$overdue->public_id]['balance'])->toBe([
                    'outstanding_minor' => 64_000, 'label' => 'Em atraso', 'tone' => 'danger',
                ])->and($byId[$credited->public_id]['balance']['label'])->toBe('Sem saldo')
                    ->and($byId[$paidOnIssue->public_id]['balance']['outstanding_minor'])->toBe(0)
                    ->and($byId[$credit->public_id]['balance'])->toBeNull()
                    ->and($byId[$receipt->public_id]['balance'])->toBeNull()
                    ->and($byId[$draft->public_id]['balance'])->toBeNull();

                return true;
            })
        );

    $this->get(route('documents.index', ['documento' => $overdue->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected.balance.outstanding_minor', 64_000)
            ->where('selected.snapshot.outstanding_minor', 64_000)
        );
});

test('search and fiscal filters are scoped to the current legal entity', function () {
    $company = fiscalRegisterCompany();
    $matching = fiscalRegisterDocument($company, [
        'document_type' => FiscalDocumentType::IssuedReceipt,
        'document_date' => '2026-07-04',
        'customer_name' => 'Cliente Alvo, Lda.',
    ]);
    fiscalRegisterDocument($company, [
        'document_type' => FiscalDocumentType::Invoice,
        'document_date' => '2026-06-01',
        'customer_name' => 'Outro cliente',
    ]);
    $otherCompany = fiscalRegisterCompany();
    fiscalRegisterDocument($otherCompany, [
        'document_type' => FiscalDocumentType::IssuedReceipt,
        'document_date' => '2026-07-04',
        'customer_name' => 'Cliente Alvo, Lda.',
    ]);

    $this->actingAs($company['user'])
        ->get(route('documents.index', [
            'q' => 'Cliente Alvo',
            'family' => 'invoice',
            'type' => FiscalDocumentType::IssuedReceipt->value,
            'establishment' => $company['establishment']->public_id,
            'from' => '2026-07-01',
            'to' => '2026-07-31',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('filters.q', 'Cliente Alvo')
            ->where('filters.family', 'receipt')
            ->where('filters.type', FiscalDocumentType::IssuedReceipt->value)
            ->where('documents.total', 1)
            ->where('documents.data.0.public_id', $matching->public_id));
});

test('viewers can inspect the register but cannot prepare or send documents', function () {
    $company = fiscalRegisterCompany(WorkspaceRole::Viewer);
    $draft = fiscalRegisterDocument($company);

    $this->actingAs($company['user'])
        ->get(route('documents.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('permissions.create', false)
            ->where('documents.data.0.public_id', $draft->public_id)
            ->where('documents.data.0.can_edit', false)
            ->where('documents.data.0.can_send', false));
});

test('invalid and cross-tenant register filters are rejected', function () {
    $company = fiscalRegisterCompany();
    $otherCompany = fiscalRegisterCompany();

    $this->actingAs($company['user'])
        ->from(route('documents.index'))
        ->get(route('documents.index', [
            'status' => 'pretend-valid',
            'establishment' => $otherCompany['establishment']->public_id,
            'from' => '2026-08-10',
            'to' => '2026-08-01',
        ]))
        ->assertRedirect(route('documents.index'))
        ->assertSessionHasErrors(['status', 'establishment', 'to']);
});

test('opening a document loads its detail panel with history, without re-running the list', function () {
    $company = fiscalRegisterCompany();
    $document = fiscalRegisterDocument($company, [
        'document_type' => FiscalDocumentType::Invoice,
        'status' => FiscalDocumentStatus::Valid,
        'document_no' => 'FT 2026SEDE/7',
        'issued_at' => now()->subHour(),
        'frozen_at' => now()->subHour(),
        'system_entry_at' => now()->subHour(),
    ]);

    foreach ([
        [FiscalDocumentEventType::Issued, now()->subHour(), $company['user']->id, ['document_no' => 'FT 2026SEDE/7']],
        [FiscalDocumentEventType::Validated, now()->subMinutes(50), null, []],
    ] as [$type, $at, $actor, $context]) {
        FiscalDocumentEvent::query()->create([
            'workspace_id' => $company['workspace']->id,
            'legal_entity_id' => $company['legal_entity']->id,
            'fiscal_document_id' => $document->id,
            'actor_user_id' => $actor,
            'event_type' => $type,
            'safe_context' => $context,
            'occurred_at' => $at,
        ]);
    }

    $this->actingAs($company['user'])
        ->get(route('documents.index', ['documento' => $document->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('selected.public_id', $document->public_id)
            ->where('selected.document_no', 'FT 2026SEDE/7')
            ->where('selected.snapshot.steps.3.state', 'error')
            ->where('selected.snapshot.status', 'unknown')
            ->where('selected.history.0.type', 'validated')
            ->where('selected.history.0.tone', 'done')
            ->where('selected.history.1.label', 'Documento emitido')
            ->where('selected.history.1.actor_name', $company['user']->name)
        );
});

test('a document from another company cannot be opened by its public id', function () {
    $company = fiscalRegisterCompany();
    $stranger = fiscalRegisterCompany();
    $theirs = fiscalRegisterDocument($stranger, ['document_no' => 'FT ALHEIA/1']);

    $this->actingAs($company['user'])
        ->get(route('documents.index', ['documento' => $theirs->public_id]))
        ->assertInertia(fn (Assert $page) => $page->where('selected', null));
});

test('the register opens with no document selected', function () {
    $company = fiscalRegisterCompany();
    fiscalRegisterDocument($company);

    $this->actingAs($company['user'])
        ->get(route('documents.index'))
        ->assertInertia(fn (Assert $page) => $page->where('selected', null));
});

test('the AGT monitor searches the full company history, scopes deep links and exposes only safe page data', function () {
    $company = fiscalRegisterCompany();
    $connection = AgtConnection::factory()->create([
        'workspace_id' => $company['workspace']->id,
        'legal_entity_id' => $company['legal_entity']->id,
    ]);
    $other = AgtSubmission::factory()->create();

    foreach (range(1, 26) as $number) {
        $issued = fiscalRegisterDocument($company, [
            'document_type' => FiscalDocumentType::Invoice,
            'status' => FiscalDocumentStatus::Issued,
            'document_no' => "FT S/{$number}",
            'issued_at' => now(),
            'frozen_at' => now(),
            'system_entry_at' => now(),
            'customer_name' => $number === 1 ? 'Oficina Central' : 'Cliente Geral',
        ]);
        $submission = AgtSubmission::factory()->create([
            'fiscal_document_id' => $issued->id,
            'agt_connection_id' => $connection->id,
            'status' => AgtSubmissionStatus::Valid,
            'request_id' => (string) (202600000000100 + $number),
        ]);
        if ($number === 1) {
            $first = $submission;
            recordAuthoritativeAgtAcceptance($issued);
        }
    }

    $this->actingAs($company['user'])
        ->get(route('agt.submissions.index', ['submission' => $first->public_id]))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.total', 26)
            ->where('summary.valid', 1)
            ->where('summary.attention', 25)
            ->has('submissions.data', 25)
            ->where('submissions.last_page', 2)
            ->where('submissions.data.0.document_no', 'FT S/26')
            ->missing('submissions.data.0.request_body')
            ->missing('submissions.data.0.qualified_projection')
            ->where('selected.public_id', $first->public_id)
            ->missing('selected.fiscal_document'));

    $this->get(route('agt.submissions.index', ['status' => 'valid', 'search' => 'oficina']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('submissions.total', 1)
            ->where('submissions.data.0.document_no', 'FT S/1')
            ->where('selected.public_id', $first->public_id));

    $this->get(route('agt.submissions.index', ['status' => 'attention', 'search' => 'Oficina']))
        ->assertInertia(fn (Assert $page) => $page->where('submissions.total', 0)->where('selected', null));

    $this->get(route('agt.submissions.index', ['page' => 2, 'search' => '5411111133']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('submissions.data', 1)
            ->where('submissions.data.0.public_id', $first->public_id));

    $this->get(route('agt.submissions.index', ['submission' => $other->public_id, 'search' => 'S/26']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('submissions.total', 1)->where('selected', null)->where('deviceStatus', null));
});

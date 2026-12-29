<?php

namespace App\Support;

use App\Http\Requests\EnterPortalRequest;
use App\Http\Requests\GrantPortalRequest;
use App\LegalEntityStatus;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\PortalGrant;
use App\Models\WorkspaceMembership;
use App\WorkspaceRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class CustomerPortalAccess
{
    private const string SESSION = 'facturac.customer_portal';

    public static function identity(Customer $customer): string
    {
        return hash('sha256', json_encode([
            $customer->workspace_id, $customer->legal_entity_id, $customer->public_id, $customer->name,
            $customer->country_code, $customer->tax_identification_number, $customer->email, $customer->phone,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return Builder<PortalGrant> */
    public function current(Customer $customer): Builder
    {
        return PortalGrant::query()->where('workspace_id', $customer->workspace_id)
            ->where('legal_entity_id', $customer->legal_entity_id)->where('customer_id', $customer->id)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->latest('id');
    }

    public function valid(PortalGrant $grant): bool
    {
        $customer = $grant->customer;

        return ! $grant->revoked_at && $grant->expires_at->isFuture() && $customer->is_active
            && $grant->customer_id === $customer->id && $grant->workspace_id === $customer->workspace_id
            && $grant->legal_entity_id === $customer->legal_entity_id
            && $this->enabled($customer->legalEntity)
            && hash_equals($grant->identity_hash, self::identity($customer))
            && WorkspaceMembership::query()->where('workspace_id', $customer->workspace_id)->where('user_id', $grant->issued_by)
                ->where('is_active', true)->whereIn('role', [WorkspaceRole::Owner, WorkspaceRole::Administrator])->exists();
    }

    public function enabled(LegalEntity $company): bool
    {
        return in_array($company->status, [LegalEntityStatus::Configured, LegalEntityStatus::Active, LegalEntityStatus::Homologation], true);
    }

    /** @return array{id:string,token:string,code:string,expires:string} */
    public function issue(LegalEntity $company, Customer $customer, GrantPortalRequest $request): array
    {
        Gate::authorize('manageCustomerPortal', $company);
        abort_unless($request->expectsJson(), 406);

        return DB::transaction(function () use ($company, $customer, $request): array {
            $locked = $this->lockCustomer($company, $customer);
            if (! $locked->is_active || ! $this->enabled($company) || ! filled($locked->tax_identification_number)) {
                throw ValidationException::withMessages(['company' => 'Confirme a empresa e o registo fiscal do cliente antes de dar acesso.']);
            }
            $current = $this->current($locked)->lockForUpdate()->first();
            if ($current?->public_id !== $request->validated('replace')) {
                throw ValidationException::withMessages(['replace' => 'O acesso mudou. Actualize a página antes de o substituir.']);
            }
            $bank = $request->boolean('show_bank');
            if ($bank && ! filled($company->bank_iban) && ! filled($company->bank_account_number)) {
                throw ValidationException::withMessages(['show_bank' => 'Preencha os dados bancários da empresa antes de os partilhar.']);
            }
            $this->current($locked)->reorder()->update(['revoked_at' => now()]);
            $token = bin2hex(random_bytes(32));
            $code = (string) random_int(100000, 999999);
            $grant = PortalGrant::query()->create([
                'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id, 'customer_id' => $locked->id,
                'issued_by' => $request->user()->id, 'identity_hash' => self::identity($locked),
                'token_hash' => hash('sha256', $token), 'code_hash' => Hash::make($code),
                'expires_at' => now()->addDays($request->integer('days')),
                'allow_quotes' => $request->boolean('allow_quotes'), 'show_bank' => $bank,
            ]);
            activity()->performedOn($locked)->causedBy($request->user())->event('portal.granted')
                ->withProperties(['workspace_id' => $company->workspace_id, 'grant' => $grant->public_id,
                    'quotes' => $grant->allow_quotes, 'bank' => $grant->show_bank, 'expires' => $grant->expires_at->toIso8601String()])
                ->log('Acesso ao Portal do Cliente criado');

            return ['id' => $grant->public_id, 'token' => $token, 'code' => $code, 'expires' => $grant->expires_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i')];
        });
    }

    public function revoke(LegalEntity $company, Customer $customer, string $id): void
    {
        Gate::authorize('manageCustomerPortal', $company);
        DB::transaction(function () use ($company, $customer, $id): void {
            $locked = $this->lockCustomer($company, $customer);
            $grant = $this->current($locked)->where('public_id', $id)->lockForUpdate()->firstOrFail();
            $grant->revoked_at = now()->toImmutable();
            $grant->save();
            activity()->performedOn($locked)->event('portal.revoked')
                ->withProperties(['workspace_id' => $company->workspace_id, 'grant' => $id])->log('Acesso ao Portal do Cliente revogado');
        });
    }

    public function enter(EnterPortalRequest $request): PortalGrant
    {
        $grant = DB::transaction(function () use ($request): ?PortalGrant {
            $candidate = PortalGrant::query()->where('token_hash', hash('sha256', $request->validated('portal_token')))
                ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $candidate || ! $this->valid($candidate)) {
                return null;
            }
            if (! Hash::check($request->validated('portal_code'), $candidate->code_hash)) {
                $candidate->failed_attempts++;
                if ($candidate->failed_attempts >= 5) {
                    $candidate->revoked_at = now()->toImmutable();
                }
                $candidate->save();

                return null;
            }
            $candidate->failed_attempts = 0;
            $candidate->opened_at = now()->toImmutable();
            $candidate->save();

            return $candidate;
        });
        if (! $grant) {
            throw ValidationException::withMessages(['portal_code' => 'Não foi possível abrir o portal. Confirme o link e o código com a empresa.']);
        }

        $request->session()->regenerate(true);
        $request->session()->put(self::SESSION, [
            'grant' => $grant->public_id, 'session' => hash('sha256', $request->session()->getId()), 'expires' => min(now()->addMinutes(30)->timestamp, $grant->expires_at->timestamp),
        ]);
        activity()->performedOn($grant->customer)->causedByAnonymous()->event('portal.opened')
            ->withProperties(['workspace_id' => $grant->workspace_id, 'grant' => $grant->public_id])->log('Acesso ao Portal do Cliente');

        return $grant;
    }

    public function check(Request $request, string $id, bool $lock = false): PortalGrant
    {
        $session = $request->session()->get(self::SESSION);
        abort_unless(is_array($session) && ($session['grant'] ?? null) === $id
            && hash_equals($session['session'] ?? '', hash('sha256', $request->session()->getId())) && ($session['expires'] ?? 0) > now()->timestamp, 403);
        $query = PortalGrant::query()->where('public_id', $id);
        $grant = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($grant && $this->valid($grant), 403);

        return $grant;
    }

    public function remaining(Request $request): int
    {
        return max(0, (int) $request->session()->get(self::SESSION.'.expires') - now()->getTimestamp());
    }

    public function leave(Request $request, string $id): void
    {
        if ($request->session()->get(self::SESSION.'.grant') === $id) {
            $request->session()->forget(self::SESSION);
        }
    }

    private function lockCustomer(LegalEntity $company, Customer $customer): Customer
    {
        return Customer::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
            ->whereKey($customer->id)->lockForUpdate()->firstOrFail();
    }
}

<?php

namespace App\Support;

use App\CompanyNifStatus;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Fiscal\Pos\FinalConsumer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class CompanyDirectory
{
    /** @param array{search:string,status:string,review:string,nif:string} $filters */
    public function results(array $filters): Builder
    {
        $rows = $this->registrations();
        if ($filters['search'] !== '') {
            $search = '%'.$filters['search'].'%';
            $rows->where(function (Builder $query) use ($search): void {
                $query->whereSearchLike('workspace', $search)
                    ->orWhereSearchLike('legal_name', $search)
                    ->orWhereSearchLike('trade_name', $search)
                    ->orWhereSearchLike('nif', $search)
                    ->orWhereSearchLike('registrant_name', $search)
                    ->orWhereSearchLike('registrant_email', $search)
                    ->orWhereSearchLike('contact_phone', $search);
            });
        }
        if ($filters['status'] !== '') {
            $rows->where('status', $filters['status']);
        }

        match ($filters['review']) {
            'possible' => $rows->whereNull('is_test_account')->where('signal', '>', 0),
            'test' => $rows->where('is_test_account', true),
            'regular' => $rows->where('is_test_account', false),
            'customers' => $rows->where(fn (Builder $query) => $query->where('is_test_account', false)
                ->orWhere(fn (Builder $q) => $q->whereNull('is_test_account')->where('signal', 0))),
            default => null,
        };
        match ($filters['nif']) {
            'invalid' => $rows->where('invalid_nif', 1),
            'generic' => $rows->where('nif', FinalConsumer::TAX_IDENTIFICATION_NUMBER),
            'pending' => $rows->where('nif_lookup_status', CompanyNifStatus::Pending),
            'attention' => $rows->whereIn('nif_lookup_status', [CompanyNifStatus::Inactive, CompanyNifStatus::RegimeMismatch]),
            default => null,
        };

        return $rows->orderByDesc('created_at')->orderByDesc('workspace_order')->orderByDesc('profile_order');
    }

    /** @return array{registrations:int,accounts:int,possible:int,test:int,invalid:int,generic:int,pending:int,attention:int} */
    public function counts(): array
    {
        $counts = $this->registrations()
            ->selectRaw('count(*) as registrations, count(distinct workspace_order) as accounts')
            ->selectRaw('count(distinct case when is_test_account is null and signal > 0 then workspace_order end) as possible')
            ->selectRaw('count(distinct case when is_test_account then workspace_order end) as test')
            ->selectRaw('count(case when invalid_nif = 1 then 1 end) as invalid')
            ->selectRaw('count(case when nif = ? then 1 end) as generic', [FinalConsumer::TAX_IDENTIFICATION_NUMBER])
            ->selectRaw('count(case when nif_lookup_status = ? then 1 end) as pending', [CompanyNifStatus::Pending->value])
            ->selectRaw('count(case when nif_lookup_status in (?, ?) then 1 end) as attention', [
                CompanyNifStatus::Inactive->value, CompanyNifStatus::RegimeMismatch->value,
            ])->firstOrFail();

        return [
            'registrations' => (int) $counts->registrations,
            'accounts' => (int) $counts->accounts,
            'possible' => (int) $counts->possible,
            'test' => (int) $counts->test,
            'invalid' => (int) $counts->invalid,
            'generic' => (int) $counts->generic,
            'pending' => (int) $counts->pending,
            'attention' => (int) $counts->attention,
        ];
    }

    /**
     * Pending workspaces have no fiscal profile. Review belongs to the account,
     * so a signal on one profile must reach its siblings before filtering.
     */
    private function registrations(): Builder
    {
        $names = "lower(concat(' ', w.name, ' ', e.legal_name, ' ', e.trade_name, ' ', u.name, ' '))";
        foreach (['.', ',', '-', '_', '/', '(', ')'] as $separator) {
            $names = "replace({$names}, '{$separator}', ' ')";
        }
        $rows = DB::table('workspaces as w')
            ->leftJoin('legal_entities as e', 'e.workspace_id', '=', 'w.id')
            ->leftJoin('users as u', 'u.id', '=', 'w.created_by_user_id')
            ->select([
                'w.id as workspace_order', 'w.public_id as workspace_id', 'w.name as workspace', 'w.created_at', 'w.is_test_account',
                'e.id as profile_order', 'e.public_id as company_id', 'e.legal_name', 'e.trade_name',
                'e.tax_identification_number as nif', 'e.nif_lookup_status', 'e.contact_phone',
                'u.name as registrant_name', 'u.email as registrant_email', 'u.email_verified_at',
            ])
            ->selectRaw("coalesce(e.status, 'pending') as status, {$names} as account_names");

        $samples = array_column(config('agt.homologation_test_identities', []), 'tax_identification_number');
        $sampleSql = $samples === [] ? '1 = 0' : 'nif in ('.implode(',', array_fill(0, count($samples), '?')).')';
        $signal = "case
            when {$sampleSql} then 3
            when lower(registrant_email) like '%.test' or lower(registrant_email) like '%.invalid'
                or lower(registrant_email) like '%@example.com' or lower(registrant_email) like '%@example.net'
                or lower(registrant_email) like '%@example.org' then 2
            when account_names like '% teste %' or account_names like '% testes %'
                or account_names like '% test %' or account_names like '% demo %' or account_names like '% sandbox %'
                or account_names like '% testing %' then 1
            else 0 end";

        $normal = match (DB::getDriverName()) {
            'sqlite' => '(nif glob ? or nif glob ?)',
            'pgsql' => 'nif ~ ?',
            default => 'nif regexp ?',
        };
        $patterns = DB::getDriverName() === 'sqlite'
            ? [str_repeat('[0-9]', 10), str_repeat('[0-9]', 9).'[A-Z][A-Z]'.str_repeat('[0-9]', 3)]
            : ['^('.TaxpayerLookup::PATTERN.')$'];
        $placeholders = implode(',', array_fill(0, count(TaxpayerLookup::PLACEHOLDERS), '?'));
        $classified = DB::query()->fromSub($rows, 'registrations')->select('registrations.*')
            ->selectRaw("max({$signal}) over (partition by workspace_order) as signal", $samples)
            ->selectRaw("case when profile_order is not null and (nif is null or nif in ({$placeholders}) or not ({$normal})) then 1 else 0 end as invalid_nif",
                [...TaxpayerLookup::PLACEHOLDERS, ...$patterns]);

        return DB::query()->fromSub($classified, 'directory');
    }

    /** @return array<string,mixed> */
    public function present(stdClass $row): array
    {
        $review = $row->is_test_account === null ? 'unreviewed' : ($row->is_test_account ? 'test' : 'regular');
        $possible = $review === 'unreviewed' && $row->signal > 0;
        $lookup = CompanyNifStatus::tryFrom($row->nif_lookup_status ?? '');

        return [
            'public_id' => $row->company_id ?? $row->workspace_id,
            'workspace_public_id' => $row->workspace_id,
            'name' => $row->legal_name ?? $row->workspace,
            'trade_name' => $row->trade_name,
            'workspace' => $row->workspace,
            'registrant' => $row->registrant_name === null ? null : ['name' => $row->registrant_name, 'email' => $row->registrant_email],
            'email_verified' => $row->email_verified_at !== null,
            'phone' => $row->contact_phone,
            'nif' => $row->nif,
            'invalid_nif' => (bool) $row->invalid_nif,
            'nif_label' => $row->invalid_nif ? 'NIF a corrigir' : $lookup?->label(),
            'review' => $review,
            'review_label' => match ($review) {
                'test' => 'Conta de teste',
                'regular' => 'Conta real',
                default => $possible ? 'Possível teste' : 'Sem classificação',
            },
            'signal' => ! $possible ? null : match ((int) $row->signal) {
                3 => 'NIF de homologação da AGT',
                2 => 'Domínio de email de exemplo',
                default => 'Nome de registo sugere um teste',
            },
            'status' => $row->status,
            'registered_at' => $row->created_at ? CarbonImmutable::parse($row->created_at)->setTimezone('Africa/Luanda')->toIso8601String() : null,
        ];
    }
}

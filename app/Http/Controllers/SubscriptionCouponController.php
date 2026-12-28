<?php

namespace App\Http\Controllers;

use App\Http\Requests\ManageCouponAssignmentRequest;
use App\Http\Requests\StoreSubscriptionCouponRequest;
use App\Models\LegalEntity;
use App\Models\SubscriptionCoupon;
use App\Models\SubscriptionCouponRedemption;
use App\SubscriptionCouponDiscountType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lets support staff hand out discount codes for the subscription plans.
 * A code that was ever applied to a charge is only switched off, never deleted.
 */
class SubscriptionCouponController extends Controller
{
    public function index(): Response
    {
        $coupons = SubscriptionCoupon::query()
            ->withCount([
                'redemptions',
                'redemptions as used_count' => fn (Builder $redemptions) => $redemptions->whereHas(
                    'charge',
                    fn (Builder $charges) => $charges->whereIn('status', SubscriptionCouponRedemption::HOLDING_STATUSES),
                ),
            ])
            ->latest('id')
            ->get();

        $assignments = DB::table('subscription_coupon_assignments as a')
            ->join('legal_entities as e', 'e.id', '=', 'a.legal_entity_id')
            ->whereColumn('a.workspace_id', 'e.workspace_id')
            ->leftJoin('subscription_coupon_redemptions as r', function ($join): void {
                $join->on('r.workspace_id', '=', 'a.workspace_id')->on('r.subscription_coupon_id', '=', 'a.subscription_coupon_id');
            })->orderBy('e.legal_name')
            ->get(['a.subscription_coupon_id', 'e.public_id', 'e.legal_name', 'e.tax_identification_number', 'r.id as redemption'])
            ->groupBy('subscription_coupon_id');

        return Inertia::render('Support/Coupons', [
            'maxAssignedDays' => SubscriptionCoupon::MAX_ASSIGNED_DAYS,
            'coupons' => $coupons->map(fn (SubscriptionCoupon $coupon): array => [...$this->present($coupon),
                'companies' => $assignments->get($coupon->id, collect())->map(fn (object $row): array => [
                    'id' => $row->public_id, 'name' => $row->legal_name, 'suffix' => substr($row->tax_identification_number, -4), 'used' => $row->redemption !== null,
                ])->values(),
            ])->values()->all(),
            'discountTypes' => array_map(fn (SubscriptionCouponDiscountType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ], SubscriptionCouponDiscountType::cases()),
            'currencies' => array_values((array) config('fiscal.currencies', ['AOA'])),
            'maxFreeDays' => SubscriptionCoupon::maximumFreeDays(),
        ]);
    }

    public function store(StoreSubscriptionCouponRequest $request): RedirectResponse
    {
        SubscriptionCoupon::query()->create([
            ...$request->couponData(),
            'created_by_user_id' => $request->user()?->id,
        ]);

        return back()->with('success', 'Código de desconto criado.');
    }

    public function update(StoreSubscriptionCouponRequest $request, SubscriptionCoupon $coupon): RedirectResponse
    {
        $coupon->update($request->couponData());

        return back()->with('success', 'Código de desconto actualizado.');
    }

    public function assignment(ManageCouponAssignmentRequest $request, SubscriptionCoupon $coupon): JsonResponse|RedirectResponse
    {
        abort_unless($coupon->requiresAssignment(), 404);
        $data = $request->validated();
        if ($data['action'] === 'lookup') {
            $matches = LegalEntity::query()->where('tax_identification_number', strtoupper($data['nif']))->limit(2)->get(['public_id', 'legal_name']);
            if ($matches->count() !== 1) {
                throw ValidationException::withMessages(['nif' => 'Não foi possível identificar uma única empresa com este NIF. Confira o cadastro.']);
            }

            return response()->json(['id' => $matches->first()->public_id, 'name' => $matches->first()->legal_name])->header('Cache-Control', 'private, no-store');
        }

        DB::transaction(function () use ($coupon, $data): void {
            $coupon = SubscriptionCoupon::whereKey($coupon->id)->lockForUpdate()->firstOrFail();
            $company = LegalEntity::where('public_id', $data['company'])->lockForUpdate()->firstOrFail();
            $assignments = DB::table('subscription_coupon_assignments')->where('subscription_coupon_id', $coupon->id);
            if ($coupon->redemptions()->where('workspace_id', $company->workspace_id)->exists()) {
                throw ValidationException::withMessages(['company' => 'A empresa já utilizou este código. O período concedido mantém-se.']);
            }

            if ($data['action'] === 'revoke') {
                if ($assignments->where('legal_entity_id', $company->id)->where('workspace_id', $company->workspace_id)->delete() !== 1) {
                    throw ValidationException::withMessages(['company' => 'A atribuição já não existe.']);
                }
            } else {
                $nif = strtoupper($data['nif']);
                $hash = hash('sha256', $nif);
                if (! $coupon->is_active || $coupon->hasExpired() || $company->tax_identification_number !== $nif
                    || LegalEntity::where('tax_identification_number', $nif)->count() !== 1
                    || $assignments->where(fn ($q) => $q->where('workspace_id', $company->workspace_id)->orWhere('identity_hash', $hash))->exists()) {
                    throw ValidationException::withMessages(['company' => 'Confirme a validade do código, o NIF e se a empresa já foi adicionada.']);
                }
                DB::table('subscription_coupon_assignments')->insert([
                    'subscription_coupon_id' => $coupon->id, 'workspace_id' => $company->workspace_id, 'legal_entity_id' => $company->id,
                    'identity_hash' => $hash, 'assigned_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            activity('subscription-coupon')->performedOn($coupon)->event($data['action'])
                ->withProperties(['legal_entity_id' => $company->id, 'workspace_id' => $company->workspace_id])->log('Atribuição de cupão actualizada.');
        }, 3);

        return back()->with('success', $data['action'] === 'assign' ? 'Cupão atribuído à empresa.' : 'Atribuição removida.');
    }

    public function destroy(SubscriptionCoupon $coupon): RedirectResponse
    {
        if ($coupon->requiresAssignment()) {
            return back()->with('error', 'Desactive o código para preservar o histórico das atribuições.');
        }
        if ($coupon->redemptions()->exists()) {
            return back()->with('error', 'Este código já foi usado num pagamento. Desactive-o em vez de o apagar.');
        }

        $coupon->delete();

        return back()->with('success', 'Código de desconto apagado.');
    }

    /** @return array<string, mixed> */
    private function present(SubscriptionCoupon $coupon): array
    {
        return [
            'public_id' => $coupon->public_id,
            'code' => $coupon->code,
            'description' => $coupon->description,
            'discount_type' => $coupon->discount_type->value,
            'percent_off' => $coupon->percent_off,
            'amount_off_minor' => $coupon->amount_off_minor,
            'free_days' => $coupon->free_days,
            'currency_code' => $coupon->currency_code,
            'max_redemptions' => $coupon->max_redemptions,
            'used_count' => (int) $coupon->getAttribute('used_count'),
            'expires_on' => $coupon->expires_at?->setTimezone('Africa/Luanda')->toDateString(),
            'is_active' => $coupon->is_active,
            'is_expired' => $coupon->hasExpired(),
            'can_delete' => ! $coupon->requiresAssignment() && (int) $coupon->getAttribute('redemptions_count') === 0,
            'created_at' => $coupon->created_at?->toIso8601String(),
        ];
    }
}

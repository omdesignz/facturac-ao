import type { Gateway, StatusTone, SubscriptionPlan } from '@/types/billing';

export function daysLabel(days: number): string {
    return days === 1 ? '1 dia' : `${days} dias`;
}

export function billingDate(value: string | null, includeTime = false): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('pt-AO', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        ...(includeTime
            ? { hour: '2-digit' as const, minute: '2-digit' as const }
            : {}),
        timeZone: 'Africa/Luanda',
    }).format(new Date(value));
}

export function billingTone(status: string): StatusTone {
    if (['active', 'paid'].includes(status)) {
        return 'success';
    }

    if (
        ['created', 'creating', 'pending', 'past_due', 'review'].includes(
            status,
        )
    ) {
        return 'warning';
    }

    if (['failed', 'cancelled', 'rejected'].includes(status)) {
        return 'danger';
    }

    if (status === 'trialing') {
        return 'info';
    }

    return 'neutral';
}

/** Both payment forms send the same Angolan mobile number without a prefix. */
export function paymentPhone(input: string): string | null {
    const phone = input.replace(/\s/g, '').replace(/^\+244/, '');

    return /^9\d{8}$/.test(phone) ? phone : null;
}

export function canPayOnline(
    gateway: Gateway,
    plan: SubscriptionPlan,
): boolean {
    return (
        gateway.available &&
        plan.currency_code === 'AOA' &&
        plan.amount_minor > 0 &&
        plan.amount_minor <= gateway.maximum_amount_minor
    );
}

/** Group shared features only when the package really includes every one. */
export function planHighlights(features: string[], previous: string[] = []) {
    const inherits =
        previous.length > 0 &&
        previous.every((feature) => features.includes(feature));

    return {
        inherited: inherits ? previous : [],
        highlights: inherits
            ? features.filter((feature) => !previous.includes(feature))
            : features,
    };
}

export type StatusTone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';

export interface SiteBilling {
    active: number;
    covered: number;
    can_activate: boolean;
    can_purchase: boolean;
    pending: boolean;
    ends_at: string | null;
}

export interface SiteActivation {
    establishment_public_id: string;
    code: string;
    name: string;
    plan: string;
    interval: string;
    establishment_count: number;
    monthly_document_limit: number | null;
    amount_minor: number;
    unit_amount_minor: number;
    renewal_amount_minor: number;
    renewal_unit_amount_minor: number;
    starts_at: string;
    ends_at: string;
    expires_at: string;
    revision: string;
    breakdown: {
        starts_at: string;
        ends_at: string;
        amount_minor: number;
        unit_amount_minor: number;
    }[];
}

export interface SubscriptionPlan {
    public_id: string;
    code: string;
    name: string;
    summary: string | null;
    amount_minor: number;
    unit_amount_minor: number;
    establishment_count: number;
    price_revision: string;
    currency_code: string;
    interval: string;
    interval_label: string;
    monthly_document_limit: number | null;
    trial_days: number;
    features: string[];
    limits: Record<string, unknown>;
}

/** A plan row as a package offers it: one price for one payment period. */
export interface PackagePlan extends SubscriptionPlan {
    months: number;
    period_label: string;
    monthly_equivalent_minor: number;
    saving_percentage: number | null;
}

export interface BillingPackage {
    public_id: string;
    name: string;
    summary: string | null;
    features: string[];
    monthly_document_limit: number | null;
    trial_days: number;
    is_featured: boolean;
    plans: PackagePlan[];
}

interface PaymentReference {
    public_id: string;
    entity: string;
    reference: string;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    expires_at: string;
    paid_at: string | null;
    last_checked_at: string | null;
    environment: string;
}

export interface Subscription {
    public_id: string;
    status: string;
    status_label: string;
    period_started_at: string | null;
    period_ends_at: string | null;
    cancel_at_period_end: boolean;
    plan: SubscriptionPlan;
}

export interface SubscriptionCharge {
    public_id: string;
    is_establishment: boolean;
    establishment_count: number | null;
    unit_amount_minor: number | null;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    created_at: string | null;
    paid_at: string | null;
    plan_name: string;
    extra_documents: number | null;
    coupon: {
        code: string;
        list_amount_minor: number;
        discount_minor: number;
    } | null;
    reference: PaymentReference | null;
    payment: HostedPayment | null;
}

export interface HostedPayment {
    public_id: string;
    establishment_name: string | null;
    extra_documents: number | null;
    provider_id: string | null;
    amount_minor: number;
    currency_code: string;
    status: string;
    status_label: string;
    environment: string;
    retry_after_at: string | null;
    can_resume: boolean;
}

export interface Gateway {
    provider: string;
    method: string;
    environment: string;
    environment_label: string;
    available: boolean;
    production_enabled: boolean;
    maximum_amount_minor: number;
}

export interface AssignedCoupon {
    code: string;
    days: number;
}

export interface CouponQuote {
    code: string;
    description: string | null;
    list_amount_minor: number;
    discount_minor: number;
    amount_minor: number;
    /** Days of the plan for free, with no payment; 0 for money off. */
    free_days: number;
}

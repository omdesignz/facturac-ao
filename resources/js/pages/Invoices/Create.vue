<script setup lang="ts">
import {
    Dialog,
    DialogPanel,
    DialogTitle,
    TransitionChild,
    TransitionRoot,
} from '@headlessui/vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import {
    Files,
    Percent,
    Check,
    CircleAlert,
    PackageOpen,
    ChevronDown,
    ListChecks,
    LoaderCircle,
    LockKeyhole,
    Plus,
    ReceiptText,
    Save,
    Send,
    ShieldCheck,
    Trash2,
    UserRound,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import AppButton from '@/components/AppButton.vue';
import DateInput from '@/components/DateInput.vue';
import DecimalInput from '@/components/DecimalInput.vue';
import DeviceApproval from '@/components/DeviceApproval.vue';
import DraftRecoveryNotice from '@/components/DraftRecoveryNotice.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormError from '@/components/FormError.vue';
import FormField from '@/components/FormField.vue';
import InvoiceLineCard from '@/components/InvoiceLineCard.vue';
import type { InvoiceLineSummary } from '@/components/InvoiceLineCard.vue';
import InvoiceLineUndo from '@/components/InvoiceLineUndo.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import SelectInput from '@/components/SelectInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { addDaysToIsoDate } from '@/lib/dates';
import { canonicalDecimal, displayDecimal, parseScaled } from '@/lib/decimal';
import { invoiceRecoveryDocument } from '@/lib/draft-recovery';
import { roundFiscalLineAmount } from '@/lib/fiscal-rounding';
import { useSeriesRefresh } from '@/lib/production-series';
import type { ProductionSeries } from '@/lib/production-series';

import { parseTypedLines } from '@/lib/typed-lines';
import { useDraftRecovery } from '@/lib/use-draft-recovery';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { selectedVat } from '@/lib/vat';
import type { VatTreatment } from '@/lib/vat';
import { show as agtConnection } from '@/routes/agt/connection';
import { create, issue, store, update } from '@/routes/invoices';
import { security } from '@/routes/settings';
import type { SelectOption as ListboxOption } from '@/types/select';

interface Company {
    legal_name: string;
    trade_name: string | null;
    tax_identification_number: string | null;
    currency_code: string;
}

interface Establishment {
    public_id: string;
    name: string;
    code: string;
    address_line: string;
    is_head_office: boolean;
}

interface DocumentTypeOption {
    value: string;
    label: string;
    is_adjustment: boolean;
    is_feminine: boolean;
    is_receipt: boolean;
    settles_other_documents: boolean;
    requires_lines: boolean;
    requires_line_operation_date: boolean;
}

interface SettlementRow {
    document_public_id: string;
    document_no: string;
    amount: string;
}

interface AdjustableDocument {
    lines: { line_number: number; product_description: string }[];
    public_id: string;
    document_no: string;
    document_date: string;
    customer_name: string;
    customer_public_id: string | null;
    currency_code: string;
    settleable: boolean;
    gross_total_minor: number;
    outstanding_minor: number;
}

interface CatalogueItem {
    type: string;
    public_id: string;
    code: string;
    name: string;
    description: string | null;
    unit_of_measure: string;
    unit_price: string;
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
}

interface Customer {
    public_id: string;
    name: string;
    tax_identification_number: string;
    country_code: string;
    address_line: string | null;
    payment_terms_days: number;
    agreed_prices: Record<string, string>;
    withholding: WithholdingRow | null;
}

interface WithholdingRow {
    type: string;
    rate_percentage: string;
}

interface WithholdingTypeOption {
    value: string;
    label: string;
    tax: string;
    suggested_rate: string;
}

interface SelectOption {
    value: string;
    label: string;
}

interface DocumentLine {
    reference_line_number?: string;
    origin_transport_line_public_id?: string;
    operation_type: string;
    operation_date: string;
    product_code: string;
    product_description: string;
    quantity: string;
    unit_of_measure: string;
    unit_price: string;
    discount_percentage: string;
    tax_treatment: string;
}

interface EditableLine extends DocumentLine {
    reference_line_number: string;
    origin_transport_line_public_id: string;
    key: string;
    catalogue_public_id: string;
}

interface DraftDocument {
    public_id: string | null;
    revision: number;
    status: string;
    document_no: string | null;
    document_type: string;
    document_date: string;
    due_date: string | null;
    goods_available_at: string;
    goods_available_location: string;
    currency_code: string;
    exchange_rate: string;
    withholdings: WithholdingRow[];
    withholding_total: string;
    establishment_public_id: string | null;
    customer_public_id: string | null;
    customer: {
        name: string;
        tax_identification_number: string;
        country_code: string;
        address_line: string;
    };
    notes: string;
    references_document_public_id: string | null;
    references_document_no: string | null;
    adjustment_reason: string;
    payment_method: string;
    payment_date: string;
    settlements: SettlementRow[];
    lines: DocumentLine[];
    totals: {
        settlement: string;
        net: string;
        tax: string;
        gross: string;
    };
}

/** A line of the corrected document, on the terms it was charged at. */
interface CreditGuideLine {
    line_number: number;
    operation_type: string;
    operation_date: string;
    product_code: string;
    product_description: string;
    unit_of_measure: string;
    unit_price: string;
    discount_percentage: string;
    tax_treatment: string;
    quantity: string;
    credited_quantity: string;
    creditable_quantity: string;
}

/**
 * A credit note drafted from the document it corrects. Its lines carry the
 * original's terms; the person only lowers quantities or leaves lines out.
 */
interface CreditGuide {
    source: {
        public_id: string;
        document_no: string;
        document_type_label: string;
        document_date: string;
    };
    lines: CreditGuideLine[];
}

interface FiscalSeries {
    environment: string;
    device: boolean;
    public_id: string;
    series_code: string;
    series_year: number;
    document_type: string;
    document_type_label: string;
    establishment_public_id: string;
    next_number: number;
    remaining_numbers: number;
}

const props = defineProps<{
    recoveryScope: string;
    initialCustomerId?: string;
    repeatSource?: { public_id: string; document_no: string };
    creditGuide?: CreditGuide | null;
    company: Company;
    establishments: Establishment[];
    customers: Customer[];
    catalogueItems: CatalogueItem[];
    transportLines: { value: string; label: string; tax_id: string }[];
    documentTypes: DocumentTypeOption[];
    adjustableDocuments: AdjustableDocument[];
    paymentMethods: { value: string; label: string }[];
    currencies: string[];
    withholdingTypes: WithholdingTypeOption[];
    operationTypes: SelectOption[];
    taxTreatments: VatTreatment[];
    eligibleSeries: FiscalSeries[];
    representativeSeries?: ProductionSeries[];
    document: DraftDocument;
    permissions: { issue: boolean };
    guardrails: {
        draft_only: boolean;
        schema_version: string;
        number_assigned: boolean;
        mfa_enabled: boolean;
        /** Two-step verification is on, or the owner waived it for issuing. */
        issuing_verified: boolean;
        /** The owner may waive two-step verification for issuing, in Segurança. */
        can_waive_mfa: boolean;
        /** Whether the password was confirmed recently; if not, the issue dialog asks for it. */
        password_confirmed: boolean;
    };
}>();

const today = new Date().toLocaleDateString('sv-SE');
useSeriesRefresh(props.recoveryScope, [
    'establishments',
    'eligibleSeries',
    'representativeSeries',
    'guardrails',
    'permissions',
]);

function representativeSeriesAt(site: string) {
    return props.representativeSeries?.find(
        (row) =>
            row.establishment === site &&
            row.type === form.document_type &&
            row.year === Number(form.document_date.slice(0, 4)),
    );
}

const establishmentOptions = computed<ListboxOption[]>(() =>
    props.establishments.map((establishment) => ({
        value: establishment.public_id,
        label: establishment.name,
        hint:
            props.eligibleSeries.find(
                (series) =>
                    series.environment === 'production' &&
                    series.establishment_public_id ===
                        establishment.public_id &&
                    series.document_type === form.document_type &&
                    series.series_year ===
                        Number(form.document_date.slice(0, 4)),
            )?.series_code ??
            representativeSeriesAt(establishment.public_id)?.code ??
            establishment.code,
    })),
);

const customerOptions = computed<ListboxOption[]>(() => [
    { value: '', label: 'Novo cliente / consumidor' },
    ...props.customers.map((customer) => ({
        value: customer.public_id,
        label: customer.name,
        hint: `NIF ${customer.tax_identification_number}`,
    })),
]);

const documentTypeOptions = computed<ListboxOption[]>(() =>
    props.documentTypes.map((type) => ({
        value: type.value,
        label: `${type.value} · ${type.label}`,
    })),
);

const isAdjustment = computed(
    () =>
        props.documentTypes.find((type) => type.value === form.document_type)
            ?.is_adjustment ?? false,
);

const documentTypeLabel = computed(
    () =>
        props.documentTypes.find((type) => type.value === form.document_type)
            ?.label ?? 'Factura',
);

const currentType = computed(() =>
    props.documentTypes.find((type) => type.value === form.document_type),
);

const isReceipt = computed(() => currentType.value?.is_receipt ?? false);
const settlesOtherDocuments = computed(
    () => currentType.value?.settles_other_documents ?? false,
);
const requiresLines = computed(() => currentType.value?.requires_lines ?? true);
const requiresLineOperationDate = computed(
    () => currentType.value?.requires_line_operation_date ?? false,
);

const paymentMethodOptions = computed<ListboxOption[]>(() =>
    props.paymentMethods.map((method) => ({
        value: method.value,
        label: method.label,
    })),
);

/** Invoices still owing money, excluding any this receipt already lists. */
const settleableOptions = computed<ListboxOption[]>(() => {
    const taken = new Set(
        form.settlements.map((row) => row.document_public_id).filter(Boolean),
    );

    return props.adjustableDocuments
        .filter(
            (issued) =>
                issued.settleable &&
                issued.currency_code === form.currency_code &&
                issued.outstanding_minor > 0 &&
                !taken.has(issued.public_id) &&
                (form.customer_public_id === '' ||
                    issued.customer_public_id === form.customer_public_id),
        )
        .map((issued) => ({
            value: issued.public_id,
            label: issued.document_no,
            hint: `${issued.customer_name} · falta ${formatMoney(BigInt(issued.outstanding_minor))}`,
        }));
});

const settlementTotal = computed(() =>
    form.settlements.reduce(
        (total, row) => total + (parseScaled(row.amount, 2) ?? 0n),
        0n,
    ),
);

async function addSettlement(): Promise<void> {
    form.settlements.push({
        document_public_id: '',
        document_no: '',
        amount: '0.00',
    });

    const position = form.settlements.length;

    announce(`Factura ${position} adicionada.`);
    await nextTick();
    focusFirst(`settlement-doc-${position - 1}`);
}

async function removeSettlement(index: number): Promise<void> {
    form.settlements.splice(index, 1);
    announce(`Factura ${index + 1} removida.`);
    await nextTick();
    focusFirst(`remove-settlement-${index}`, 'add-settlement');
}

/** Every invoice this customer still owes on, allocated at its full balance. */
const outstandingForCustomer = computed(() =>
    props.adjustableDocuments.filter(
        (issued) =>
            issued.settleable &&
            issued.currency_code === form.currency_code &&
            issued.outstanding_minor > 0 &&
            form.customer_public_id !== '' &&
            issued.customer_public_id === form.customer_public_id,
    ),
);

/**
 * Fills the receipt with everything this customer owes.
 *
 * The common case for a standalone receipt is a customer paying off several
 * invoices at once; doing that a row at a time is the kind of manual work that
 * produces allocation mistakes.
 */
function settleEverythingOutstanding(): void {
    form.settlements = outstandingForCustomer.value.map((issued) => ({
        document_public_id: issued.public_id,
        document_no: issued.document_no,
        amount: (issued.outstanding_minor / 100).toFixed(2),
    }));
}

/** Default the amount to whatever the chosen invoice still owes. */
function applySettlementDocument(index: number, publicId: string): void {
    const issued = props.adjustableDocuments.find(
        (candidate) => candidate.public_id === publicId,
    );
    const row = form.settlements[index];

    if (issued === undefined || row === undefined) {
        return;
    }

    row.document_no = issued.document_no;
    row.amount = (issued.outstanding_minor / 100).toFixed(2);

    if (issued.customer_public_id !== null) {
        form.customer_public_id = issued.customer_public_id;
        selectCustomer();
    }
}

/** «Nova factura» / «Nova nota de crédito», but «Novo recibo». */
const editorTitle = computed(() => {
    const title = documentTypeLabel.value.toLowerCase();

    if (props.document.public_id !== null) {
        return 'Editar ' + title;
    }

    return (
        (currentType.value?.is_feminine === false ? 'Novo ' : 'Nova ') + title
    );
});

const adjustableOptions = computed<ListboxOption[]>(() =>
    props.adjustableDocuments.map((issued) => ({
        value: issued.public_id,
        label: issued.document_no,
        hint: `${issued.customer_name} · ${formatMoney(BigInt(issued.gross_total_minor))}`,
    })),
);

/**
 * Correcting a document means invoicing the same client, so adopt its customer
 * snapshot when one is chosen.
 */
function applyReferencedDocument(publicId: string): void {
    const issued = props.adjustableDocuments.find(
        (candidate) => candidate.public_id === publicId,
    );

    if (issued === undefined || issued.customer_public_id === null) {
        return;
    }

    form.customer_public_id = issued.customer_public_id;
    selectCustomer();
}

/**
 * The hint quotes the price the line will actually take, which for a customer
 * with an agreed price is not the one on the tabela.
 */
const catalogueOptions = computed<ListboxOption[]>(() => [
    { value: '', label: 'Escrever manualmente', compactLabel: 'Manual' },
    ...props.catalogueItems.map((item) => {
        const agreed = selectedCustomer.value?.agreed_prices[item.public_id];

        return {
            value: item.public_id,
            label: item.name,
            hint: `${item.code} · ${formatMoney(parseScaled(agreed ?? item.unit_price, 2) ?? 0n, props.company.currency_code)}${agreed ? ' (acordado)' : ''}`,
        };
    }),
]);

/**
 * Picking a cataloged article fills the line from the register, so the price
 * and the IVA come from one place instead of being retyped per invoice.
 */
function applyCatalogueItem(line: EditableLine, publicId: string): void {
    const item = props.catalogueItems.find(
        (candidate) => candidate.public_id === publicId,
    );

    if (item === undefined) {
        return;
    }

    line.product_code = item.code;
    line.product_description = item.description ?? item.name;
    line.unit_of_measure = item.unit_of_measure;
    // What was agreed with this customer wins over the catalogue's list price.
    line.unit_price =
        selectedCustomer.value?.agreed_prices[item.public_id] ??
        item.unit_price;
    const tax = selectedVat(props.taxTreatments, item);
    line.operation_type =
        tax?.operation ?? (item.type === 'service' ? 'SG' : 'TB');
    line.tax_treatment = tax?.value ?? '';

    const index = form.lines.indexOf(line);

    if (index !== -1) {
        form.clearErrors(
            `lines.${index}.product_code`,
            `lines.${index}.product_description`,
            `lines.${index}.unit_of_measure`,
            `lines.${index}.unit_price`,
        );
    }
}

const operationTypeOptions = computed<ListboxOption[]>(() =>
    props.operationTypes.map((option) => ({
        value: option.value,
        compactLabel:
            option.value === 'TB'
                ? 'TB · Bens'
                : option.value === 'SG'
                  ? 'SG · Serviço'
                  : option.value + ' · ' + option.label,
        label: `${option.value} · ${option.label}`,
    })),
);

const lineTaxes = computed(() =>
    props.taxTreatments.map((tax) => ({
        ...tax,
        compactLabel: tax.exemption_code
            ? tax.exemption_code +
              (tax.type === 'NS' ? ' · Não sujeito' : ' · Isento')
            : tax.type + ' ' + displayDecimal(tax.percentage, 2) + '%',
    })),
);

function taxTreatmentOptions(line: EditableLine): ListboxOption[] {
    return lineTaxes.value.filter((tax) =>
        tax.operations.includes(line.operation_type),
    );
}

function changeOperation(line: EditableLine, value: string) {
    line.operation_type = value;

    if (
        !taxTreatmentOptions(line).some(
            (tax) => tax.value === line.tax_treatment,
        )
    ) {
        line.tax_treatment = props.taxTreatments[0].value;
    }
}

const page = usePage();
const nextLineKey = ref(0);
const flashSuccess = computed(() => page.props.flash.success);
const flashError = computed(() => page.props.flash.error);

function editableLine(
    line?: DocumentLine,
    defaultOperationDate: string = today,
): EditableLine {
    nextLineKey.value += 1;

    return {
        key: `line-${nextLineKey.value}`,
        reference_line_number: line?.reference_line_number ?? '',
        origin_transport_line_public_id:
            line?.origin_transport_line_public_id ?? '',
        catalogue_public_id:
            props.catalogueItems.find(
                (item) => item.code === line?.product_code,
            )?.public_id ?? '',
        operation_type: line?.operation_type ?? 'TB',
        operation_date: line?.operation_date ?? defaultOperationDate,
        product_code: line?.product_code ?? '',
        product_description: line?.product_description ?? '',
        quantity: line?.quantity ?? '1',
        unit_of_measure: line?.unit_of_measure ?? 'un',
        unit_price: line?.unit_price ?? '0',
        discount_percentage: line?.discount_percentage ?? '0',
        tax_treatment: line?.tax_treatment ?? props.taxTreatments[0].value,
    };
}

const form = useForm({
    revision: props.document.revision,
    document_type: props.document.document_type,
    document_date: props.document.document_date,
    due_date: props.document.due_date ?? '',
    goods_available_at: props.document.goods_available_at ?? '',
    goods_available_location: props.document.goods_available_location ?? '',
    currency_code: props.document.currency_code,
    exchange_rate: props.document.exchange_rate,
    withholdings: props.document.withholdings.map((row) => ({ ...row })),
    establishment_public_id:
        props.document.establishment_public_id ??
        props.establishments[0]?.public_id ??
        '',
    customer_public_id: props.document.customer_public_id ?? '',
    customer: { ...props.document.customer },
    notes: props.document.notes,
    references_document_public_id:
        props.document.references_document_public_id ?? '',
    adjustment_reason: props.document.adjustment_reason ?? '',
    payment_method: props.document.payment_method,
    payment_date: props.document.payment_date,
    settlements: props.document.settlements.map((row) => ({ ...row })),
    lines: props.document.lines.map((line) => editableLine(line)),
});
const customerDetailsOpen = ref(false);
const selectedCustomer = computed(() =>
    props.customers.find(
        (customer) => customer.public_id === form.customer_public_id,
    ),
);

if (props.initialCustomerId && props.document.public_id === null) {
    form.customer_public_id = props.initialCustomerId;
    selectCustomer();
    form.defaults();
}

const recovery = useDraftRecovery({
    scope: () => [
        page.props.auth.user?.id ?? '',
        page.props.currentWorkspace?.public_id ?? '',
        props.recoveryScope,
    ],
    document: () =>
        invoiceRecoveryDocument(
            props.document.public_id,
            props.document.document_type,
            props.repeatSource?.public_id,
            props.creditGuide?.source.public_id,
            props.initialCustomerId,
        ),
    version: () => String(props.document.revision),
    data: () => {
        return Object.fromEntries(
            Object.entries(form.data()).filter(([key]) => key !== 'revision'),
        );
    },
    restore: (data) => {
        for (const key of Object.keys(form.data())) {
            if (key !== 'revision' && Object.hasOwn(data, key)) {
                Object.assign(form, { [key]: data[key as keyof typeof data] });
            }
        }

        nextLineKey.value += form.lines.length;
        form.lines.forEach((line) => {
            line.key = `line-${++nextLineKey.value}`;
        });
    },
});

const issueDialogOpen = ref(false);
const approvalDialog = ref<InstanceType<typeof DeviceApproval> | null>(null);

/* ------------------------------------------------- guided credit note */

const isGuidedCreditNote = computed(() => Boolean(props.creditGuide));

/** The customer is the original's on a guided note, as on a saved customer. */
const customerLocked = computed(
    () => Boolean(selectedCustomer.value) || isGuidedCreditNote.value,
);

const lineDetailsOpen = ref<Record<string, boolean>>({});

/**
 * The line grid on paper wide enough for it: number, description, quantity,
 * price, discount, total and remove on one row, with the line's fiscal detail
 * on a quieter row beneath. One template, so the heading, every line and the
 * total share their columns.
 */
const lineGrid =
    'grid grid-cols-[1.25rem_minmax(0,1fr)_3.25rem_7.25rem_3.5rem_6.75rem_2rem] gap-x-2 @min-[46rem]/invoice-lines:grid-cols-[1.25rem_minmax(0,1fr)_4.5rem_7.5rem_4.25rem_7.25rem_2rem]';

/**
 * The fiscal row under a line's figures: catalogue, code, unit, operation and
 * tax always on one row, the selects sharing what is left.
 */
const lineDetailGrid = computed(() => {
    const catalogue = props.catalogueItems.length > 0;
    const dated = requiresLineOperationDate.value;

    return {
        grid: true,
        'grid-cols-[minmax(0,1.1fr)_5.5rem_3.25rem_minmax(0,1.2fr)_minmax(0,1.3fr)]':
            catalogue && !dated,
        'grid-cols-[minmax(0,1.1fr)_5.5rem_3.25rem_minmax(0,1.2fr)_minmax(0,1.3fr)] @min-[46rem]/invoice-lines:grid-cols-[minmax(0,1.1fr)_5.5rem_3.25rem_minmax(0,1.2fr)_minmax(0,1.3fr)_8.5rem]':
            catalogue && dated,
        'grid-cols-[5.5rem_3.25rem_minmax(0,1.2fr)_minmax(0,1.3fr)]':
            !catalogue && !dated,
        'grid-cols-[5.5rem_3.25rem_minmax(0,1.2fr)_minmax(0,1.3fr)_8.5rem]':
            !catalogue && dated,
    };
});

/** Every field of a line that the server can reject, in reading order. */
const LINE_ERROR_PATHS = [
    '',
    'product_description',
    'quantity',
    'unit_price',
    'discount_percentage',
    'product_code',
    'unit_of_measure',
    'operation_type',
    'tax',
    'tax.percentage',
    'tax.exemption_code',
    'operation_date',
] as const;

function linePath(index: number, field: string): string {
    return field === '' ? `lines.${index}` : `lines.${index}.${field}`;
}

function lineHasError(index: number): boolean {
    return LINE_ERROR_PATHS.some(
        (field) => errorFor(linePath(index, field)) !== undefined,
    );
}
const withholdingsOpen = ref(form.withholdings.length > 0);
const notesOpen = ref(form.notes.trim() !== '');

watch(
    () => form.withholdings.length,
    (count) => {
        if (count > 0) {
            withholdingsOpen.value = true;
        }
    },
);

watch(
    () => form.notes,
    (notes) => {
        if (notes.trim() !== '') {
            notesOpen.value = true;
        }
    },
);

/** Reveal optional fields before moving focus to their validation errors. */
function revealFormProblems(): void {
    const paths = Object.keys(form.errors);

    if (paths.some((path) => path.startsWith('customer.'))) {
        customerDetailsOpen.value = true;
    }

    if (
        paths.some(
            (path) =>
                path === 'withholdings' || path.startsWith('withholdings.'),
        )
    ) {
        withholdingsOpen.value = true;
    }

    if (paths.includes('notes')) {
        notesOpen.value = true;
    }

    form.lines.forEach((line, index) => {
        if (
            paths.some(
                (path) =>
                    path === `lines.${index}` ||
                    path.startsWith(`lines.${index}.`),
            )
        ) {
            foldedLines.value[line.key] = false;
            lineDetailsOpen.value[line.key] = true;
        }
    });
}

type CreditRowState = 'included' | 'left_out' | 'credited';

const creditRows = computed(() =>
    (props.creditGuide?.lines ?? []).map((guide) => {
        const index = form.lines.findIndex(
            (line) => line.reference_line_number === String(guide.line_number),
        );
        const creditable = parseScaled(guide.creditable_quantity, 4) ?? 0n;
        const line = index === -1 ? undefined : form.lines[index];
        const requested =
            line === undefined ? null : parseScaled(line.quantity, 4);
        const state: CreditRowState =
            index !== -1
                ? 'included'
                : creditable > 0n
                  ? 'left_out'
                  : 'credited';

        return {
            guide,
            index,
            line,
            state,
            treatment:
                props.taxTreatments.find(
                    (option) => option.value === guide.tax_treatment,
                )?.label ?? guide.tax_treatment,
            tooMuch: requested !== null && requested > creditable,
            gross: line === undefined ? 0n : calculateLine(line).gross,
        };
    }),
);

const creditedInFullCount = computed(
    () => creditRows.value.filter((row) => row.state === 'credited').length,
);

function guideLine(guide: CreditGuideLine): EditableLine {
    return editableLine(
        {
            reference_line_number: String(guide.line_number),
            origin_transport_line_public_id: '',
            operation_type: guide.operation_type,
            operation_date: guide.operation_date,
            product_code: guide.product_code,
            product_description: guide.product_description,
            quantity: guide.creditable_quantity,
            unit_of_measure: guide.unit_of_measure,
            unit_price: guide.unit_price,
            discount_percentage: guide.discount_percentage,
            tax_treatment: guide.tax_treatment,
        },
        form.document_date,
    );
}

async function leaveOutCreditLine(index: number): Promise<void> {
    if (form.lines.length === 1) {
        return;
    }

    const [removed] = form.lines.splice(index, 1);

    announce(
        `${removed?.product_description ?? 'A linha'} fica fora da nota. ${lineCountLabel(form.lines.length)}.`,
    );
    await nextTick();
    focusFirst(`restore-credit-line-${removed?.reference_line_number}`);
}

async function restoreCreditLine(guide: CreditGuideLine): Promise<void> {
    const position = form.lines.filter(
        (line) => Number(line.reference_line_number) < guide.line_number,
    ).length;

    form.lines.splice(position, 0, guideLine(guide));
    announce(
        `${guide.product_description} volta à nota. ${lineCountLabel(form.lines.length)}.`,
    );
    await nextTick();
    focusFirst(`credit-quantity-${guide.line_number}`);
}

/** «1 000,00 Kz» from a canonical «1000». */
function formatPrice(value: string): string {
    return formatMoney(parseScaled(value, 2) ?? 0n);
}

/**
 * Most documents go out with the defaults, so these fields wait behind a line
 * saying what they hold. They stay in the page, and open by themselves when the
 * document type needs more or the server has something to say about one.
 */
const documentDetailsOpen = ref(false);

const DOCUMENT_DETAIL_FIELDS = [
    'document_type',
    'references_document_public_id',
    'adjustment_reason',
    'payment_method',
    'payment_date',
    'establishment_public_id',
    'currency_code',
    'exchange_rate',
    'document_date',
    'due_date',
    'goods_available_at',
    'goods_available_location',
] as const;

const hasIssuableCurrency = computed(
    () =>
        form.currency_code === 'AOA' &&
        parseScaled(form.exchange_rate, 6) === 1_000_000n &&
        props.document.currency_code === 'AOA' &&
        parseScaled(props.document.exchange_rate, 6) === 1_000_000n,
);
const documentDetailsRequired = computed(
    () =>
        isAdjustment.value ||
        isReceipt.value ||
        !hasIssuableCurrency.value ||
        DOCUMENT_DETAIL_FIELDS.some((field) => Boolean(form.errors[field])),
);

const showDocumentDetails = computed(
    () => documentDetailsOpen.value || documentDetailsRequired.value,
);

function shortIsoDate(isoDate: string): string {
    return isoDate.slice(0, 10).split('-').reverse().join('/');
}

const documentDetailsSummary = computed(() =>
    [
        `${form.document_type} · ${documentTypeLabel.value}`,
        establishmentOptions.value.find(
            (option) => option.value === form.establishment_public_id,
        )?.label,
        form.document_date ? shortIsoDate(form.document_date) : null,
        form.due_date ? `vence ${shortIsoDate(form.due_date)}` : null,
    ]
        .filter(Boolean)
        .join(' · '),
);

/** Mod+S keeps the draft, wherever the cursor is; the browser's save has no use here. */
function saveOnShortcut(event: KeyboardEvent): void {
    if ((event.metaKey || event.ctrlKey) && event.key === 's') {
        if (
            window.document.querySelector('[role="dialog"]') ||
            form.processing ||
            issueForm.processing
        ) {
            event.preventDefault();

            return;
        }

        event.preventDefault();
        submit();
    }
}

onMounted(() => window.addEventListener('keydown', saveOnShortcut));
onBeforeUnmount(() => window.removeEventListener('keydown', saveOnShortcut));
const issueForm = useForm({
    revision: props.document.revision,
    series_public_id: '',
    password: '',
});

/** Set when Emitir had to save first; the confirmation opens once the save lands. */
const issueAfterSave = ref(false);

const hasErrors = computed(() => Object.keys(form.errors).length > 0);
const compatibleSeries = computed(() => {
    const year = Number(form.document_date.slice(0, 4));

    return props.eligibleSeries.filter(
        (series) =>
            series.establishment_public_id === form.establishment_public_id &&
            series.document_type === form.document_type &&
            series.series_year === year,
    );
});
const referenceLineOptions = computed<ListboxOption[]>(() =>
    (
        props.adjustableDocuments.find(
            (document) =>
                document.public_id === form.references_document_public_id,
        )?.lines ?? []
    ).map((line) => ({
        value: String(line.line_number),
        label: `${line.line_number} · ${line.product_description}`,
    })),
);

watch(
    () => form.references_document_public_id,
    () => {
        if (recovery.restoring.value) {
            return;
        }

        form.lines.forEach((line) => {
            line.reference_line_number = '';
        });
    },
);

const seriesOptions = computed<ListboxOption[]>(() =>
    compatibleSeries.value.map((series) => ({
        value: series.public_id,
        label:
            (series.environment === 'production' ? 'Produção · ' : 'Teste · ') +
            series.series_code,
        hint: `Próximo ${series.next_number} · ${series.remaining_numbers} disponíveis`,
    })),
);

const selectedFiscalSeries = computed(() =>
    compatibleSeries.value.find(
        (series) => series.public_id === issueForm.series_public_id,
    ),
);
/** "este recibo", "esta factura": the document types are not all feminine. */
const issueDemonstrative = computed(() =>
    /^recibo/i.test(documentTypeLabel.value) ? 'este' : 'esta',
);

/** "Factura para X." without doubling the stop when X ends in "Lda." */
const issueAddressee = computed(() =>
    `${documentTypeLabel.value} para ${form.customer.name.trim() || 'o cliente'}`.replace(
        /\.?$/,
        '.',
    ),
);

/** The number the series will assign, spelled as the server composes it. */
const nextDocumentNumber = computed(() => {
    const series = selectedFiscalSeries.value;

    return series === undefined
        ? null
        : `${form.document_type} ${series.series_code.trim().toUpperCase()}/${series.next_number}`;
});

/** What becomes permanent the moment the document is issued. */
const issueFacts = computed(() => {
    const establishment = props.establishments.find(
        (candidate) => candidate.public_id === form.establishment_public_id,
    );
    const customer = [
        form.customer.name,
        form.customer.tax_identification_number
            ? `NIF ${form.customer.tax_identification_number}`
            : null,
    ]
        .filter(Boolean)
        .join(' · ');

    return [
        {
            label: 'Série',
            value: [
                selectedFiscalSeries.value?.series_code,
                establishment?.name,
            ]
                .filter(Boolean)
                .join(' · '),
            numeric: false,
        },
        { label: 'Cliente', value: customer || '—', numeric: false },
        { label: 'IVA', value: formatMoney(totals.value.tax), numeric: true },
        {
            label: 'Total',
            value: formatMoney(totals.value.gross),
            numeric: true,
        },
    ];
});

const productionLimitReached = computed(
    () =>
        selectedFiscalSeries.value?.environment === 'production' &&
        page.props.subscriptionAccess?.document_usage?.remaining === 0,
);
const canReviewSavedDraft = computed(
    () =>
        hasIssuableCurrency.value &&
        props.document.public_id !== null &&
        props.permissions.issue &&
        props.guardrails.issuing_verified &&
        compatibleSeries.value.length > 0 &&
        issueForm.series_public_id !== '' &&
        !form.isDirty &&
        !form.processing,
);
const canOpenIssue = computed(
    () => canReviewSavedDraft.value && !productionLimitReached.value,
);
/**
 * Emitir is available before the draft is saved: pressing it saves first and
 * then asks to confirm, so issuing is never a two-trip errand.
 */
const canStartIssue = computed(
    () =>
        hasIssuableCurrency.value &&
        !productionLimitReached.value &&
        props.permissions.issue &&
        props.guardrails.issuing_verified &&
        compatibleSeries.value.length > 0 &&
        issueForm.series_public_id !== '' &&
        props.establishments.length > 0 &&
        !form.processing &&
        !issueForm.processing,
);
const issueBlockReason = computed(() => {
    if (!hasIssuableCurrency.value) {
        return 'A emissão requer AOA (Kz) com câmbio de 1 para 1.';
    }

    if (!props.permissions.issue) {
        return 'O seu papel não permite emitir este documento.';
    }

    if (!props.guardrails.issuing_verified) {
        return props.guardrails.can_waive_mfa
            ? 'Active a verificação em dois passos para emitir, ou dispense-a para a empresa em Segurança.'
            : 'Active a verificação em dois passos para emitir.';
    }

    if (compatibleSeries.value.length === 0) {
        const assisted = representativeSeriesAt(form.establishment_public_id);

        if (assisted) {
            return (
                'A série ' +
                assisted.code +
                ' requer aprovação no dispositivo do representante. Guarde o rascunho para que o representante o possa rever e assinar.'
            );
        }

        const otherSites = props.establishments.filter(
            (site) =>
                representativeSeriesAt(site.public_id) ||
                props.eligibleSeries.some(
                    (series) =>
                        series.environment === 'production' &&
                        series.establishment_public_id === site.public_id &&
                        series.document_type === form.document_type &&
                        series.series_year ===
                            Number(form.document_date.slice(0, 4)),
                ),
        );

        if (otherSites.length) {
            return (
                'Sem série para este local. ' +
                form.document_type +
                ' disponível em ' +
                otherSites.map((site) => site.name).join(', ') +
                '. Seleccione o local apenas se a operação lhe corresponder.'
            );
        }

        return 'Não existe uma série AGT compatível com o local, tipo e ano.';
    }

    if (productionLimitReached.value) {
        return 'Atingiu o limite mensal de emissão em produção. Pode guardar este documento como rascunho.';
    }

    return null;
});

watch(
    compatibleSeries,
    (series) => {
        if (
            !series.some(
                (candidate) =>
                    candidate.public_id === issueForm.series_public_id,
            )
        ) {
            issueForm.series_public_id = series[0]?.public_id ?? '';
        }
    },
    { immediate: true },
);

watch(
    () => props.document.revision,
    (revision) => {
        issueForm.revision = revision;
    },
);

watch(
    requiresLineOperationDate,
    (isRequired) => {
        if (!isRequired) {
            return;
        }

        form.lines.forEach((line) => {
            if (line.operation_date === '') {
                line.operation_date = form.document_date;
            }
        });
    },
    { immediate: true },
);

interface LineCalculation {
    base: bigint;
    settlement: bigint;
    net: bigint;
    tax: bigint;
    gross: bigint;
}

function roundHalfUp(numerator: bigint, denominator: bigint): bigint {
    return (numerator + denominator / 2n) / denominator;
}

function roundUp(numerator: bigint, denominator: bigint): bigint {
    return numerator === 0n ? 0n : (numerator + denominator - 1n) / denominator;
}

function calculateLine(line: EditableLine): LineCalculation {
    const quantity = parseScaled(line.quantity, 4) ?? 0n;
    const unitPrice = parseScaled(line.unit_price, 2) ?? 0n;
    const discount = parseScaled(line.discount_percentage, 2) ?? 0n;
    const treatment = props.taxTreatments.find(
        (option) => option.value === line.tax_treatment,
    );
    const taxRate = parseScaled(treatment?.percentage ?? '0', 2) ?? 0n;
    const boundedDiscount = discount > 10_000n ? 10_000n : discount;
    const base = roundFiscalLineAmount(
        unitPrice * quantity,
        10_000n,
        form.document_type,
    );
    const net = roundFiscalLineAmount(
        unitPrice * (10_000n - boundedDiscount) * quantity,
        100_000_000n,
        form.document_type,
    );
    const settlement = base - net;
    const unitPriceMicros = unitPrice * (10_000n - boundedDiscount);
    const tax = roundUp(
        unitPriceMicros * quantity * taxRate,
        1_000_000_000_000n,
    );

    return {
        base,
        settlement,
        net,
        tax,
        gross: net + tax,
    };
}

const lineCalculations = computed(() => form.lines.map(calculateLine));
const hasSavedReceiptTotals = computed(
    () => props.document.public_id !== null && !form.isDirty,
);
const totals = computed(() => {
    if (settlesOtherDocuments.value) {
        return {
            settlement: 0n,
            net: hasSavedReceiptTotals.value
                ? (parseScaled(props.document.totals.net, 2) ?? 0n)
                : 0n,
            tax: hasSavedReceiptTotals.value
                ? (parseScaled(props.document.totals.tax, 2) ?? 0n)
                : 0n,
            gross: settlementTotal.value,
        };
    }

    return lineCalculations.value.reduce(
        (total, line) => ({
            settlement: total.settlement + line.settlement,
            net: total.net + line.net,
            tax: total.tax + line.tax,
            gross: total.gross + line.gross,
        }),
        { settlement: 0n, net: 0n, tax: 0n, gross: 0n },
    );
});

const withholdingTypeOptions = computed<ListboxOption[]>(() =>
    props.withholdingTypes.map((option) => ({
        value: option.value,
        label: option.label,
    })),
);
const isForeignCurrency = computed(() => form.currency_code !== 'AOA');

/**
 * What each withholding comes to, shown as the rate is typed.
 *
 * Mirrors the server's rule rather than guessing at it: captive VAT is charged
 * on the tax, retention on the value of the supply. The server still works out
 * the figure that is stored — this only saves the issuer from finding out what
 * the buyer will keep back after the document is saved.
 */
const withholdingPreview = computed(() =>
    form.withholdings.map((row) => {
        const rate = parseScaled(row.rate_percentage, 2) ?? 0n;
        const base =
            row.type === 'IVA-CATIVO' ? totals.value.tax : totals.value.net;

        return {
            base,
            amount: roundHalfUp(base * rate, 10_000n),
        };
    }),
);
const withholdingTotal = computed(() =>
    settlesOtherDocuments.value
        ? hasSavedReceiptTotals.value
            ? (parseScaled(props.document.withholding_total, 2) ?? 0n)
            : 0n
        : withholdingPreview.value.reduce(
              (total, row) => total + row.amount,
              0n,
          ),
);
const grossInKwanzas = computed(() =>
    roundHalfUp(
        totals.value.gross * (parseScaled(form.exchange_rate, 6) ?? 0n),
        1_000_000n,
    ),
);

const integerFormatter = new Intl.NumberFormat('pt-AO', {
    maximumFractionDigits: 0,
});
const decimalSeparator =
    new Intl.NumberFormat('pt-AO')
        .formatToParts(1.1)
        .find((part) => part.type === 'decimal')?.value ?? ',';

function formatMoney(
    minorUnits: bigint,
    currencyCode = form.currency_code,
): string {
    const whole = minorUnits / 100n;
    const fraction = (minorUnits % 100n).toString().padStart(2, '0');

    // A non-breaking space keeps «Kz» on the same line as its figure.
    const currency = currencyCode === 'AOA' ? 'Kz' : currencyCode;

    return `${integerFormatter.format(whole)}${decimalSeparator}${fraction}\u00A0${currency}`;
}

/** The fold is a local reading preference. It never becomes part of a draft. */
const foldedLines = ref<Record<string, boolean>>({});
const mobileSummaries = computed(() =>
    form.lines.map((line, index): InvoiceLineSummary | null => {
        if (
            requiresLineOperationDate.value ||
            isAdjustment.value ||
            !requiresLines.value ||
            !line.product_description.trim() ||
            !line.unit_of_measure.trim() ||
            !line.product_code.trim() ||
            lineHasError(index)
        ) {
            return null;
        }

        const tax = lineTaxes.value.find(
            (item) =>
                item.value === line.tax_treatment &&
                item.operations.includes(line.operation_type),
        );
        const discount = parseScaled(line.discount_percentage, 2);
        const unitPrice = parseScaled(line.unit_price, 2);
        const quantity = parseScaled(line.quantity, 4);

        if (
            !tax ||
            discount === null ||
            discount > 10000n ||
            unitPrice === null ||
            quantity === null ||
            quantity === 0n
        ) {
            return null;
        }

        return {
            title: line.product_description,
            quantity:
                displayDecimal(line.quantity, 4) + ' ' + line.unit_of_measure,
            unitPrice: formatMoney(unitPrice),
            discount: discount
                ? displayDecimal(line.discount_percentage, 2)
                : null,
            treatment: tax.compactLabel,
            total: formatMoney(lineCalculations.value[index].gross),
        };
    }),
);

/** Never fold a field while someone is typing, or before they can correct an error. */
function foldCompletedLines(): void {
    if (form.lines.length > 1) {
        form.lines.forEach((line, index) => {
            if (mobileSummaries.value[index]) {
                foldedLines.value[line.key] = true;
            }
        });
    }
}
foldCompletedLines();

function errorFor(path: string): string | undefined {
    return (form.errors as Record<string, string>)[path];
}

function selectCustomer(): void {
    const customer = selectedCustomer.value;
    customerDetailsOpen.value = false;

    form.clearErrors(
        'customer_public_id',
        'customer.name',
        'customer.tax_identification_number',
        'customer.country_code',
        'customer.address_line',
    );

    if (customer === undefined) {
        form.customer = {
            name: '',
            tax_identification_number: '',
            country_code: 'AO',
            address_line: '',
        };

        return;
    }

    form.customer = {
        name: customer.name,
        tax_identification_number: customer.tax_identification_number,
        country_code: customer.country_code,
        address_line: customer.address_line ?? '',
    };

    applyPaymentTerms(customer.payment_terms_days);
    applyWithholding(customer.withholding);
}

/**
 * Offers this buyer's usual withholding, without overruling the document.
 *
 * Only fills an empty list. Once someone has set the retention on this document
 * by hand, changing the customer must not quietly undo it — the figure on a
 * fiscal document is the issuer's statement, not a lookup.
 */
function applyWithholding(withholding: WithholdingRow | null): void {
    if (withholding === null || form.withholdings.length > 0) {
        return;
    }

    form.withholdings = [{ ...withholding }];
}

async function addWithholding(): Promise<void> {
    const used = new Set(form.withholdings.map((row) => row.type));
    const next = props.withholdingTypes.find(
        (option) => !used.has(option.value),
    );

    if (next === undefined) {
        return;
    }

    form.withholdings.push({
        type: next.value,
        rate_percentage: next.suggested_rate,
    });

    const position = form.withholdings.length;

    announce(`Retenção ${position} adicionada.`);
    await nextTick();
    focusFirst(`withholding-type-${position - 1}`);
}

async function removeWithholding(index: number): Promise<void> {
    form.withholdings.splice(index, 1);
    announce(`Retenção ${index + 1} removida.`);
    await nextTick();
    focusFirst(`remove-withholding-${index}`, 'add-withholding');
}

/**
 * Moves the rate to the one customary for the tax just chosen.
 *
 * Only when the row still holds the previous tax's suggestion: a rate someone
 * typed is theirs to keep.
 */
function changeWithholdingType(index: number, value: string): void {
    const row = form.withholdings[index];

    if (row === undefined) {
        return;
    }

    const previous = props.withholdingTypes.find(
        (option) => option.value === row.type,
    );
    const next = props.withholdingTypes.find(
        (option) => option.value === value,
    );

    if (
        next !== undefined &&
        row.rate_percentage === previous?.suggested_rate
    ) {
        row.rate_percentage = next.suggested_rate;
    }

    row.type = value;
}

/**
 * Sets the due date from what was agreed with this customer.
 *
 * Terms of zero mean payment on delivery, which is a due date of the issue day
 * itself — leaving it blank would make the document permanently un-overdue.
 */
function applyPaymentTerms(days: number): void {
    const due = addDaysToIsoDate(form.document_date, days);

    if (due === null) {
        return;
    }

    form.due_date = due;
}

function useManualCustomer(): void {
    form.customer_public_id = '';
    selectCustomer();
}

/**
 * The card and table layouts each render their own copy. The available line
 * editor width decides which one is on screen.
 */
function firstFieldIds(key: string): string[] {
    return [
        `mobile-catalogue-${key}`,
        `mobile-code-${key}`,
        `catalogue-${key}`,
        `code-${key}`,
    ];
}

/* ------------------------------------------------------ typing a sale */

/**
 * "2 óleo, 1 arroz, 20 cesto a 950": the lines of a sale typed as a sentence,
 * matched against the catalogue. Only a line that matched one article is added;
 * the rest are shown back, for a person to type again or pick by hand.
 */
const typedSale = ref('');
const typedLines = computed(() =>
    parseTypedLines(typedSale.value, props.catalogueItems),
);
const typedSaleReady = computed(
    () =>
        typedLines.value.length > 0 &&
        typedLines.value.every((line) => line.item !== null),
);

function addTypedSale(): void {
    if (!typedSaleReady.value) {
        return;
    }

    // The form opens on one empty line; typing a sale replaces it.
    const [first] = form.lines;

    if (
        form.lines.length === 1 &&
        first !== undefined &&
        first.catalogue_public_id === '' &&
        first.product_description === '' &&
        first.product_code === '' &&
        first.origin_transport_line_public_id === '' &&
        first.reference_line_number === '' &&
        first.operation_type === 'TB' &&
        (!requiresLineOperationDate.value ||
            !first.operation_date ||
            first.operation_date === form.document_date) &&
        first.tax_treatment === props.taxTreatments[0].value &&
        first.unit_of_measure.toLowerCase() === 'un' &&
        parseScaled(first.quantity, 4) === 10000n &&
        parseScaled(first.discount_percentage, 2) === 0n &&
        parseScaled(first.unit_price, 2) === 0n
    ) {
        form.lines.splice(0, 1);
        moveLineErrors(0, -1);
    }

    for (const typed of typedLines.value) {
        if (typed.item === null) {
            continue;
        }

        const line = editableLine(undefined, form.document_date);

        line.catalogue_public_id = typed.item.public_id;
        applyCatalogueItem(line, typed.item.public_id);
        line.quantity = typed.quantity;

        if (typed.unitPrice !== null) {
            line.unit_price = typed.unitPrice;
        }

        form.lines.push(line);
    }

    foldCompletedLines();
    announce(
        `${lineCountLabel(typedLines.value.length)} a partir do que escreveu. ${lineCountLabel(form.lines.length)}.`,
    );
    typedSale.value = '';
}

async function addLine(): Promise<void> {
    const line = editableLine(undefined, form.document_date);

    form.lines.push(line);
    foldCompletedLines();
    announce(
        `Linha ${form.lines.length} adicionada. ${lineCountLabel(form.lines.length)}.`,
    );
    await nextTick();
    focusFirst(...firstFieldIds(line.key));
}

type LineErrors = typeof form.errors;
const removedLine = ref<{
    line: EditableLine;
    index: number;
    errors: LineErrors;
} | null>(null);

/** Server errors follow the original row, even when its position changes. */
function moveLineErrors(
    start: number,
    offset: -1 | 1,
    restore: LineErrors = {},
): LineErrors {
    const affected: (keyof LineErrors)[] = [];
    const removed: LineErrors = {};
    const shifted = { ...restore };

    for (const field of Object.keys(form.errors) as (keyof LineErrors)[]) {
        const match = /^lines\.(\d+)(\.|$)/.exec(field);

        if (!match || Number(match[1]) < start) {
            continue;
        }

        const message = form.errors[field];

        if (message === undefined) {
            continue;
        }

        const position = Number(match[1]);
        affected.push(field);

        if (offset === -1 && position === start) {
            removed[field] = message;
        } else {
            const next = field.replace(
                /^lines\.\d+/,
                'lines.' + (position + offset),
            ) as keyof LineErrors;
            shifted[next] = message;
        }
    }

    if (affected.length > 0) {
        form.clearErrors(...affected);
    }

    if (Object.keys(shifted).length > 0) {
        form.setError(shifted);
    }

    return removed;
}

async function removeLine(index: number): Promise<void> {
    if (form.processing || form.lines.length === 1 || !form.lines[index]) {
        return;
    }

    const [line] = form.lines.splice(index, 1);
    removedLine.value = { index, line, errors: moveLineErrors(index, -1) };
    announce(
        `Linha ${index + 1} removida. ${lineCountLabel(form.lines.length)}. Pode desfazer.`,
    );
    await nextTick();
    focusFirst(
        'undo-mobile-line',
        'undo-table-line',
        'undo-last-line',
        'add-line-end',
    );
}

async function restoreLine(): Promise<void> {
    if (!removedLine.value || form.processing) {
        return;
    }

    const { index, line, errors } = removedLine.value;
    removedLine.value = null;
    form.lines.splice(index, 0, line);
    moveLineErrors(index, 1, errors);
    foldedLines.value[line.key] = false;
    announce(
        `Linha ${index + 1} reposta. ${lineCountLabel(form.lines.length)}.`,
    );
    await nextTick();
    focusFirst(...firstFieldIds(line.key));
}

watch(
    () => form.document_type,
    () => {
        removedLine.value = null;
    },
);

function lineCountLabel(count: number): string {
    return count === 1
        ? '1 linha no documento'
        : `${count} linhas no documento`;
}

/* ------------------------------------------------- focus and announcements */

/** Spoken politely by the status region at the top of the form. */
const announcement = ref('');

function announce(message: string): void {
    announcement.value = message;
}

function isOnScreen(element: HTMLElement): boolean {
    return element.getClientRects().length > 0;
}

/** The control inside an id: Headless UI may put the id on a wrapper. */
function focusTarget(element: HTMLElement | null): HTMLElement | null {
    if (element === null) {
        return null;
    }

    const target = element.matches('input, select, textarea, button')
        ? element
        : element.querySelector<HTMLElement>('input, select, textarea, button');

    if (
        target === null ||
        !isOnScreen(target) ||
        (target as HTMLButtonElement).disabled
    ) {
        return null;
    }

    return target;
}

/** Focuses the first of these ids that is on screen and enabled. */
function focusFirst(...ids: string[]): boolean {
    for (const id of ids) {
        const target = focusTarget(document.getElementById(id));

        if (target !== null) {
            target.focus();

            return true;
        }
    }

    return false;
}

const errorBanner = ref<HTMLElement | null>(null);

/**
 * After a failed save, puts the user in front of the problem: the first
 * invalid control that is actually on screen (the card layout and the table
 * both exist in the DOM, one of them hidden), else the error banner.
 */
async function showFirstProblem(): Promise<void> {
    revealFormProblems();
    await nextTick();

    const invalid = Array.from(
        document.querySelectorAll<HTMLElement>('[aria-invalid="true"]'),
    )
        .map((element) => focusTarget(element))
        .find((element) => element !== null);

    const target = invalid ?? errorBanner.value;

    if (target === null || target === undefined) {
        return;
    }

    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: 'center', behavior: 'auto' });
}

/** `invalid` for a field: true only while the server has an error for it. */
function invalid(...paths: string[]): true | undefined {
    return paths.some((path) => errorFor(path) !== undefined)
        ? true
        : undefined;
}

/** The id of the message that explains a field's error. */
function errorId(path: string, scope = ''): string {
    return `${scope}error-${path.replace(/[^a-z0-9]+/gi, '-')}`;
}

/** The ids of whichever of these errors are showing, for `aria-describedby`. */
function describedBy(scope: string, ...paths: string[]): string | undefined {
    const ids = paths
        .filter((path) => errorFor(path) !== undefined)
        .map((path) => errorId(path, scope));

    return ids.length > 0 ? ids.join(' ') : undefined;
}

/* ------------------------------------------------------- unsaved changes */

const markOwnVisit = useUnsavedChanges(
    () => form.isDirty,
    () => form.processing || issueForm.processing,
);

function submit(): void {
    if (!hasIssuableCurrency.value || recovery.pending.value !== null) {
        return;
    }

    const submitted = JSON.parse(JSON.stringify(form.data()));
    let saved = false;
    recovery.beforeSave();
    form.transform((data) => ({
        ...data,
        due_date: data.due_date || null,
        goods_available_at: data.goods_available_at || null,
        goods_available_location: data.goods_available_location || null,
        customer_public_id: data.customer_public_id || null,
        withholdings: requiresLines.value ? data.withholdings : [],
        lines: requiresLines.value
            ? data.lines.map((line) => {
                  const treatment = props.taxTreatments.find(
                      (option) => option.value === line.tax_treatment,
                  );

                  return {
                      reference_line_number: isAdjustment.value
                          ? line.reference_line_number || null
                          : null,
                      origin_transport_line_public_id:
                          line.origin_transport_line_public_id || null,
                      operation_type: line.operation_type,
                      operation_date: requiresLineOperationDate.value
                          ? line.operation_date
                          : null,
                      product_code: line.product_code,
                      product_description: line.product_description,
                      quantity: canonicalDecimal(line.quantity),
                      unit_of_measure: line.unit_of_measure,
                      unit_price: canonicalDecimal(line.unit_price),
                      discount_percentage: canonicalDecimal(
                          line.discount_percentage,
                      ),
                      tax: {
                          type: treatment?.type ?? '',
                          code: treatment?.code ?? null,
                          percentage: treatment?.percentage ?? '',
                          exemption_code: treatment?.exemption_code ?? null,
                      },
                  };
              })
            : [],
    })).submit(
        props.document.public_id === null
            ? store()
            : update(props.document.public_id),
        {
            preserveScroll: true,
            onBefore: markOwnVisit,
            onSuccess: () => {
                if (page.props.flash.error) {
                    return;
                }

                form.revision = props.document.revision;
                form.defaults({
                    ...submitted,
                    revision: props.document.revision,
                });
                removedLine.value = null;
                recovery.saved();
                saved = true;
            },
            onError: () => {
                void showFirstProblem();
            },
            onFinish: () => {
                recovery.finished();

                // Only now is the form no longer processing, so the
                // confirmation can open.
                if (issueAfterSave.value && saved) {
                    void nextTick(openIssueDialog);
                }

                issueAfterSave.value = false;
            },
        },
    );
}

function openIssueDialog(): void {
    if (!canOpenIssue.value) {
        return;
    }

    if (selectedFiscalSeries.value?.device) {
        void approvalDialog.value?.start();

        return;
    }

    issueForm.clearErrors();
    issueForm.password = '';
    issueDialogOpen.value = true;
}

/** Saves anything unsaved, then opens the confirmation. */
function startIssue(): void {
    if (!canStartIssue.value) {
        return;
    }

    if (props.document.public_id === null || form.isDirty) {
        issueAfterSave.value = true;
        submit();

        return;
    }

    openIssueDialog();
}

function closeIssueDialog(): void {
    if (!issueForm.processing) {
        issueDialogOpen.value = false;
    }
}

function confirmIssue(): void {
    if (
        !hasIssuableCurrency.value ||
        props.document.public_id === null ||
        selectedFiscalSeries.value?.device ||
        productionLimitReached.value
    ) {
        return;
    }

    issueForm.revision = props.document.revision;
    issueForm.submit(issue(props.document.public_id), {
        preserveScroll: true,
        onBefore: markOwnVisit,
        onSuccess: () => {
            issueDialogOpen.value = false;
            recovery.discard();
        },
        onFinish: () => issueForm.reset('password'),
    });
}
</script>

<template>
    <AppLayout :location-label="editorTitle">
        <Head :title="editorTitle" />

        <div
            v-if="recovery.pending.value || recovery.message.value"
            class="px-4 pt-4 sm:px-6"
        >
            <DraftRecoveryNotice
                :available="recovery.pending.value !== null"
                :conflict="recovery.hasConflict.value"
                :message="recovery.message.value"
                @restore="recovery.restore"
                @discard="recovery.discard"
            />
        </div>

        <div v-if="repeatSource" class="px-4 pt-4 sm:px-6">
            <p
                class="rounded-xl border border-zinc-200 p-4 text-sm text-zinc-600 dark:border-zinc-800 dark:text-zinc-300"
                role="status"
            >
                Nova factura a partir de {{ repeatSource.document_no }}. Os
                artigos foram identificados pelo código. Reveja o cliente, as
                quantidades e os preços e impostos actuais. Descontos, retenções
                e pagamentos anteriores não foram copiados.
            </p>
        </div>

        <form
            :inert="recovery.pending.value !== null"
            class="page-shell flex w-full flex-col px-4 pb-8 sm:px-6 lg:px-8"
            @submit.prevent="submit"
        >
            <p
                class="sr-only"
                role="status"
                aria-live="polite"
                aria-atomic="true"
            >
                {{ announcement }}
            </p>

            <!-- ------------------------------------------------ title bar -->
            <header
                class="sticky inset-bs-[calc(var(--app-bar-height)+var(--impersonation-bar,0px))] z-20 -mx-4 mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] bg-[var(--surface-page)] px-4 py-3 sm:-mx-6 sm:mb-5 sm:flex-nowrap sm:px-6 sm:py-4 lg:-mx-8 lg:px-8 lg:pt-5"
            >
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h1 class="text-[var(--ui-ink)]">{{ editorTitle }}</h1>
                        <StatusBadge label="Rascunho" tone="draft" />
                        <StatusBadge
                            v-if="
                                isAdjustment && document.references_document_no
                            "
                            :label="`Corrige ${document.references_document_no}`"
                            tone="warning"
                        />
                        <span
                            v-if="document.revision > 0"
                            class="text-xs text-[var(--ui-ink-3)]"
                            >Revisão {{ document.revision }}</span
                        >
                    </div>
                    <p
                        class="mt-1 truncate text-[0.8125rem] text-[var(--ui-ink-3)] max-sm:hidden"
                    >
                        {{ company.trade_name ?? company.legal_name
                        }}<span v-if="company.tax_identification_number">
                            · NIF {{ company.tax_identification_number }}</span
                        >
                    </p>
                </div>
                <div
                    class="flex w-full shrink-0 items-center justify-between gap-4 sm:w-auto"
                >
                    <span
                        class="min-w-0 numeric text-sm font-semibold wrap-anywhere text-[var(--ui-ink)] xl:hidden"
                        aria-label="Total do rascunho"
                        >{{ formatMoney(totals.gross) }}</span
                    >
                    <span
                        class="hidden text-[0.8125rem] text-[var(--ui-ink-3)] xl:block"
                        >Guardar não atribui número nem envia à AGT.</span
                    >
                    <AppButton
                        variant="outline"
                        type="submit"
                        :aria-busy="form.processing"
                        :disabled="
                            !hasIssuableCurrency ||
                            form.processing ||
                            issueForm.processing ||
                            establishments.length === 0
                        "
                        aria-keyshortcuts="Control+S Meta+S"
                    >
                        <LoaderCircle
                            v-if="form.processing"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <Save v-else class="size-4" aria-hidden="true" />
                        Guardar rascunho
                    </AppButton>
                </div>
            </header>
            <div
                v-if="!hasIssuableCurrency"
                role="status"
                class="mb-5 rounded-xl bg-[var(--ui-gold-wash)] px-4 py-3 text-sm/5 text-[var(--ui-gold-ink)]"
            >
                <p class="font-semibold">Rascunho apenas para consulta</p>
                <p class="mt-1">
                    A emissão requer AOA (Kz) com câmbio de 1 para 1. Mantivemos
                    a moeda e os valores originais. Reveja os preços num novo
                    rascunho.
                </p>
                <Link
                    :href="create.url({ query: { type: form.document_type } })"
                    class="mt-2 inline-flex items-center rounded font-semibold underline underline-offset-4 focus-ring pointer-coarse:min-h-11"
                    >Novo rascunho em AOA</Link
                >
            </div>
            <div
                class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1fr)_20rem] 2xl:grid-cols-[minmax(0,1fr)_21rem]"
            >
                <fieldset class="min-w-0" :disabled="!hasIssuableCurrency">
                    <div class="flex min-w-0 flex-col gap-5">
                        <div
                            v-if="flashSuccess"
                            class="flex items-start gap-3 rounded-lg bg-[var(--ui-positive-wash)] p-3.5 text-[0.8125rem] text-[var(--ui-positive)]"
                            role="status"
                        >
                            <Check
                                class="mt-0.5 size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <div>
                                <p class="font-semibold">Rascunho seguro</p>
                                <p class="mt-0.5 opacity-80">
                                    {{ flashSuccess }}
                                </p>
                            </div>
                        </div>

                        <div
                            v-if="flashError || hasErrors"
                            ref="errorBanner"
                            tabindex="-1"
                            class="scroll-mt-48 rounded-lg bg-[var(--ui-critical-wash)] p-3.5 text-[0.8125rem] text-[var(--ui-critical)] focus-ring"
                            role="alert"
                        >
                            <div class="flex gap-3">
                                <CircleAlert
                                    class="mt-0.5 size-5 shrink-0"
                                    aria-hidden="true"
                                />
                                <div>
                                    <p class="font-semibold">
                                        Revise os campos assinalados
                                    </p>
                                    <p class="mt-0.5 opacity-80">
                                        {{
                                            flashError ??
                                            form.errors.revision ??
                                            'O rascunho não foi guardado porque há dados incompletos ou incompatíveis.'
                                        }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="grid min-w-0 gap-5">
                            <section class="paper-block">
                                <div
                                    class="flex items-center justify-between gap-3 px-4 sm:px-5"
                                    :class="
                                        showDocumentDetails
                                            ? 'border-b border-[var(--ui-line)] py-5'
                                            : 'py-4'
                                    "
                                >
                                    <SectionHeading :icon="ReceiptText">
                                        Dados do documento
                                        <template #description>
                                            {{ documentDetailsSummary }}
                                        </template></SectionHeading
                                    >
                                    <AppButton
                                        variant="outline"
                                        size="sm"
                                        v-if="!documentDetailsRequired"
                                        :aria-expanded="showDocumentDetails"
                                        aria-controls="document-details"
                                        @click="
                                            documentDetailsOpen =
                                                !documentDetailsOpen
                                        "
                                        class="shrink-0"
                                    >
                                        {{
                                            documentDetailsOpen
                                                ? 'Esconder'
                                                : 'Alterar'
                                        }}
                                    </AppButton>
                                </div>

                                <div
                                    v-show="showDocumentDetails"
                                    id="document-details"
                                    class="grid grid-cols-1 gap-4 p-4 sm:grid-cols-6 sm:p-5"
                                >
                                    <FormField
                                        class="sm:col-span-3"
                                        for="document-type"
                                        label="Tipo de documento"
                                        :error="form.errors.document_type"
                                        :error-id="errorId('document_type')"
                                        ><SelectInput
                                            id="document-type"
                                            :invalid="invalid('document_type')"
                                            :describedby="
                                                describedBy('', 'document_type')
                                            "
                                            v-model="form.document_type"
                                            :options="documentTypeOptions"
                                            :disabled="isGuidedCreditNote"
                                    /></FormField>

                                    <FormField
                                        v-if="isAdjustment"
                                        class="sm:col-span-3"
                                        for="references-document"
                                        label="Documento corrigido"
                                        :error="
                                            form.errors
                                                .references_document_public_id
                                        "
                                        :error-id="
                                            errorId(
                                                'references_document_public_id',
                                            )
                                        "
                                        ><p
                                            v-if="creditGuide"
                                            class="mt-2 flex h-9 items-center rounded-md bg-[var(--ui-well)] px-3 text-[0.8125rem] font-medium text-[var(--ui-ink)]"
                                        >
                                            {{ creditGuide.source.document_no }}
                                            <span
                                                class="ms-2 text-[var(--ui-ink-3)]"
                                                >{{
                                                    creditGuide.source
                                                        .document_type_label
                                                }}
                                                de
                                                {{
                                                    shortIsoDate(
                                                        creditGuide.source
                                                            .document_date,
                                                    )
                                                }}</span
                                            >
                                        </p>
                                        <p
                                            v-else-if="
                                                adjustableDocuments.length === 0
                                            "
                                            class="rounded-xl bg-amber-50 p-3 text-xs/5 text-amber-900 ring-1 ring-amber-200 dark:bg-amber-400/10 dark:text-amber-200 dark:ring-amber-400/20"
                                        >
                                            Ainda não há facturas emitidas para
                                            corrigir. Só é possível emitir uma
                                            nota depois de a factura original
                                            ter seguido para a AGT.
                                        </p>
                                        <SelectInput
                                            v-else
                                            id="references-document"
                                            :invalid="
                                                invalid(
                                                    'references_document_public_id',
                                                )
                                            "
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    'references_document_public_id',
                                                )
                                            "
                                            v-model="
                                                form.references_document_public_id
                                            "
                                            class="mt-2"
                                            placeholder="Escolher a factura…"
                                            :options="adjustableOptions"
                                            @change="
                                                applyReferencedDocument($event)
                                            "
                                    /></FormField>

                                    <div
                                        v-if="isAdjustment"
                                        class="sm:col-span-6"
                                    >
                                        <label
                                            for="adjustment-reason"
                                            class="field-label"
                                        >
                                            Motivo da
                                            {{
                                                form.document_type === 'NC'
                                                    ? 'nota de crédito'
                                                    : 'nota de débito'
                                            }}
                                        </label>
                                        <input
                                            id="adjustment-reason"
                                            :aria-invalid="
                                                invalid('adjustment_reason')
                                            "
                                            :aria-describedby="
                                                describedBy(
                                                    '',
                                                    'adjustment_reason',
                                                )
                                            "
                                            v-model="form.adjustment_reason"
                                            type="text"
                                            maxlength="200"
                                            placeholder="Ex.: devolução parcial da mercadoria"
                                            class="mt-2 block form-input"
                                        />
                                        <p class="field-hint">
                                            A AGT exige um motivo em cada
                                            documento de correcção.
                                        </p>
                                        <FormError
                                            :id="errorId('adjustment_reason')"
                                            :message="
                                                form.errors.adjustment_reason
                                            "
                                        />
                                    </div>

                                    <FormField
                                        v-if="isReceipt"
                                        class="sm:col-span-3"
                                        for="payment-method"
                                        label="Meio de pagamento"
                                        :error="form.errors.payment_method"
                                        :error-id="errorId('payment_method')"
                                        ><SelectInput
                                            id="payment-method"
                                            :invalid="invalid('payment_method')"
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    'payment_method',
                                                )
                                            "
                                            v-model="form.payment_method"
                                            :options="paymentMethodOptions"
                                    /></FormField>

                                    <FormField
                                        v-if="isReceipt"
                                        class="sm:col-span-3"
                                        for="payment-date"
                                        label="Data do pagamento"
                                        :error="form.errors.payment_date"
                                        :error-id="errorId('payment_date')"
                                        ><DateInput
                                            id="payment-date"
                                            :invalid="invalid('payment_date')"
                                            :describedby="
                                                describedBy('', 'payment_date')
                                            "
                                            v-model="form.payment_date"
                                            :clearable="false"
                                            :max-date="today"
                                            aria-label="Data do pagamento"
                                    /></FormField>

                                    <FormField
                                        class="sm:col-span-3"
                                        for="establishment"
                                        label="Local de emissão"
                                        :error="
                                            form.errors.establishment_public_id
                                        "
                                        :error-id="
                                            errorId('establishment_public_id')
                                        "
                                        ><SelectInput
                                            id="establishment"
                                            :invalid="
                                                invalid(
                                                    'establishment_public_id',
                                                )
                                            "
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    'establishment_public_id',
                                                )
                                            "
                                            v-model="
                                                form.establishment_public_id
                                            "
                                            placeholder="Seleccione um local"
                                            :options="establishmentOptions"
                                    /></FormField>

                                    <FormField
                                        class="sm:col-span-3"
                                        for="currency"
                                        label="Moeda"
                                        :error="form.errors.currency_code"
                                        :error-id="errorId('currency_code')"
                                        ><output
                                            id="currency"
                                            class="block form-input"
                                            >{{
                                                isForeignCurrency
                                                    ? form.currency_code
                                                    : 'AOA (Kz)'
                                            }}</output
                                        >
                                    </FormField>

                                    <FormField
                                        v-if="!hasIssuableCurrency"
                                        class="sm:col-span-3"
                                        for="exchange-rate"
                                        label="Câmbio"
                                        :error="form.errors.exchange_rate"
                                        :error-id="errorId('exchange_rate')"
                                        ><output
                                            id="exchange-rate"
                                            class="block form-input numeric"
                                            >{{ form.exchange_rate }}</output
                                        >
                                        <p class="field-hint">
                                            Câmbio guardado no rascunho.
                                        </p></FormField
                                    >

                                    <FormField
                                        class="sm:col-span-3"
                                        for="document-date"
                                        label="Data do documento"
                                        :error="form.errors.document_date"
                                        :error-id="errorId('document_date')"
                                        ><DateInput
                                            id="document-date"
                                            :invalid="invalid('document_date')"
                                            :describedby="
                                                describedBy('', 'document_date')
                                            "
                                            v-model="form.document_date"
                                            :clearable="false"
                                            :max-date="today"
                                            aria-label="Data do documento"
                                    /></FormField>

                                    <FormField
                                        class="sm:col-span-3"
                                        for="due-date"
                                        label="Data de vencimento"
                                        optional
                                        :error="form.errors.due_date"
                                        :error-id="errorId('due_date')"
                                        ><DateInput
                                            id="due-date"
                                            :invalid="invalid('due_date')"
                                            :describedby="
                                                describedBy('', 'due_date')
                                            "
                                            v-model="form.due_date"
                                            :min-date="form.document_date"
                                            aria-label="Data de vencimento"
                                    /></FormField>
                                    <FormField
                                        v-if="
                                            !['RG', 'NC'].includes(
                                                form.document_type,
                                            )
                                        "
                                        class="sm:col-span-3"
                                        for="goods-available-at"
                                        label="Disponibilização dos bens / serviços"
                                        :error="form.errors.goods_available_at"
                                        ><DateInput
                                            id="goods-available-at"
                                            v-model="form.goods_available_at"
                                            mode="datetime"
                                            describedby="availability-help"
                                        />
                                        <p
                                            id="availability-help"
                                            class="mt-1 text-xs text-zinc-500"
                                        >
                                            Data e hora da operação, em Angola.
                                            Pode diferir da emissão.
                                        </p></FormField
                                    >
                                    <FormField
                                        v-if="
                                            !['RG', 'NC'].includes(
                                                form.document_type,
                                            )
                                        "
                                        class="sm:col-span-3"
                                        for="goods-available-location"
                                        label="Local de disponibilização"
                                        :error="
                                            form.errors.goods_available_location
                                        "
                                        ><input
                                            id="goods-available-location"
                                            v-model="
                                                form.goods_available_location
                                            "
                                            type="text"
                                            maxlength="255"
                                            class="block form-input"
                                    /></FormField>
                                </div>
                            </section>

                            <section class="@container/customer paper-block">
                                <div
                                    class="flex flex-wrap items-center justify-between gap-3 px-4 pt-4 sm:px-5 sm:pt-5"
                                >
                                    <SectionHeading :icon="UserRound"
                                        >Cliente</SectionHeading
                                    >
                                    <button
                                        v-if="
                                            selectedCustomer &&
                                            !isGuidedCreditNote
                                        "
                                        type="button"
                                        class="text-sm font-semibold text-brand-700 hover:text-brand-600 dark:text-brand-300 dark:hover:text-brand-200"
                                        @click="useManualCustomer"
                                    >
                                        Inserir outro cliente
                                    </button>
                                </div>

                                <div
                                    class="grid grid-cols-6 gap-x-4 gap-y-4 p-4 sm:p-5 @min-[37rem]/customer:grid-cols-12"
                                >
                                    <FormField
                                        class="col-span-6 @min-[37rem]/customer:col-span-5"
                                        for="saved-customer"
                                        label="Clientes guardados"
                                        :error="form.errors.customer_public_id"
                                        :error-id="
                                            errorId('customer_public_id')
                                        "
                                        ><SelectInput
                                            id="saved-customer"
                                            :invalid="
                                                invalid('customer_public_id')
                                            "
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    'customer_public_id',
                                                )
                                            "
                                            v-model="form.customer_public_id"
                                            :options="customerOptions"
                                            :disabled="isGuidedCreditNote"
                                            @change="selectCustomer"
                                    /></FormField>

                                    <div
                                        v-if="customerLocked"
                                        class="col-span-6 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-[var(--ui-wash)] px-4 py-3 @min-[37rem]/customer:col-span-7"
                                    >
                                        <div class="min-w-0 text-sm">
                                            <p
                                                class="font-semibold text-[var(--ui-ink)]"
                                            >
                                                {{ form.customer.name }}
                                            </p>
                                            <p
                                                class="mt-1 text-xs text-[var(--ui-ink-2)]"
                                            >
                                                NIF
                                                {{
                                                    form.customer
                                                        .tax_identification_number
                                                }}
                                                ·
                                                {{ form.customer.country_code }}
                                            </p>
                                            <p
                                                v-if="
                                                    form.customer.address_line
                                                "
                                                class="mt-1 text-xs break-words text-[var(--ui-ink-2)]"
                                            >
                                                {{ form.customer.address_line }}
                                            </p>
                                        </div>
                                        <AppButton
                                            variant="quiet"
                                            size="sm"
                                            :aria-expanded="customerDetailsOpen"
                                            aria-controls="customer-snapshot-fields"
                                            @click="
                                                customerDetailsOpen =
                                                    !customerDetailsOpen
                                            "
                                            >{{
                                                customerDetailsOpen
                                                    ? 'Ocultar dados'
                                                    : 'Ver dados do cliente'
                                            }}</AppButton
                                        >
                                    </div>

                                    <div
                                        id="customer-snapshot-fields"
                                        v-show="
                                            !customerLocked ||
                                            customerDetailsOpen
                                        "
                                        class="contents"
                                    >
                                        <FormField
                                            class="col-span-6 @min-[37rem]/customer:col-span-7"
                                            for="customer-name"
                                            label="Nome ou denominação"
                                            :error="errorFor('customer.name')"
                                            :error-id="errorId('customer.name')"
                                            ><input
                                                id="customer-name"
                                                placeholder="Nome do cliente"
                                                :aria-invalid="
                                                    invalid('customer.name')
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        'customer.name',
                                                    )
                                                "
                                                v-model="form.customer.name"
                                                :readonly="customerLocked"
                                                autocomplete="off"
                                                class="block form-input"
                                        /></FormField>

                                        <FormField
                                            class="col-span-4"
                                            for="customer-nif"
                                            label="NIF"
                                            :error="
                                                errorFor(
                                                    'customer.tax_identification_number',
                                                )
                                            "
                                            :error-id="
                                                errorId(
                                                    'customer.tax_identification_number',
                                                )
                                            "
                                            ><input
                                                id="customer-nif"
                                                placeholder="NIF do cliente"
                                                autocomplete="off"
                                                autocapitalize="characters"
                                                spellcheck="false"
                                                :aria-invalid="
                                                    invalid(
                                                        'customer.tax_identification_number',
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        'customer.tax_identification_number',
                                                    )
                                                "
                                                v-model="
                                                    form.customer
                                                        .tax_identification_number
                                                "
                                                :readonly="customerLocked"
                                                class="block form-input uppercase placeholder:normal-case"
                                        /></FormField>

                                        <FormField
                                            class="col-span-2"
                                            for="customer-country"
                                            label="País"
                                            :error="
                                                errorFor(
                                                    'customer.country_code',
                                                )
                                            "
                                            :error-id="
                                                errorId('customer.country_code')
                                            "
                                            ><input
                                                id="customer-country"
                                                autocomplete="off"
                                                autocapitalize="characters"
                                                :aria-invalid="
                                                    invalid(
                                                        'customer.country_code',
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        'customer.country_code',
                                                    )
                                                "
                                                v-model="
                                                    form.customer.country_code
                                                "
                                                :readonly="customerLocked"
                                                maxlength="2"
                                                class="block form-input uppercase placeholder:normal-case"
                                        /></FormField>

                                        <FormField
                                            class="col-span-6"
                                            for="customer-address"
                                            label="Morada"
                                            :error="
                                                errorFor(
                                                    'customer.address_line',
                                                )
                                            "
                                            :error-id="
                                                errorId('customer.address_line')
                                            "
                                            ><input
                                                id="customer-address"
                                                placeholder="Rua, número e localidade"
                                                :aria-invalid="
                                                    invalid(
                                                        'customer.address_line',
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        'customer.address_line',
                                                    )
                                                "
                                                v-model="
                                                    form.customer.address_line
                                                "
                                                :readonly="customerLocked"
                                                autocomplete="off"
                                                class="block form-input"
                                        /></FormField>
                                    </div>
                                </div>
                            </section>
                        </div>

                        <!-- A standalone receipt carries no goods: it pays off invoices. -->
                        <section
                            v-if="settlesOtherDocuments"
                            class="paper-block"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-4 border-b border-[var(--ui-line)] px-5 py-5 sm:px-6"
                            >
                                <div>
                                    <h2
                                        class="text-sm font-semibold text-[var(--ui-ink)]"
                                    >
                                        Facturas liquidadas
                                    </h2>
                                    <p
                                        class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400"
                                    >
                                        Escolha o que este recibo paga. O valor
                                        não pode exceder o que ainda falta em
                                        cada factura.
                                    </p>
                                </div>
                                <div
                                    class="flex shrink-0 flex-wrap items-center gap-2"
                                >
                                    <AppButton
                                        variant="outline"
                                        v-if="outstandingForCustomer.length > 1"
                                        @click="settleEverythingOutstanding"
                                    >
                                        <ListChecks
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Liquidar tudo ({{
                                            outstandingForCustomer.length
                                        }})
                                    </AppButton>
                                    <AppButton
                                        variant="outline"
                                        id="add-settlement"
                                        :disabled="
                                            settleableOptions.length === 0
                                        "
                                        @click="addSettlement"
                                    >
                                        <Plus
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Adicionar factura
                                    </AppButton>
                                </div>
                            </div>

                            <EmptyState
                                v-if="form.settlements.length === 0"
                                :icon="Files"
                                :title="
                                    adjustableDocuments.length === 0
                                        ? 'Ainda não há facturas emitidas para liquidar.'
                                        : 'Nenhuma factura escolhida. Adicione a primeira para começar.'
                                "
                            />

                            <ul
                                v-else
                                role="list"
                                class="divide-y divide-zinc-100 dark:divide-white/10"
                            >
                                <li
                                    v-for="(row, index) in form.settlements"
                                    :key="index"
                                    class="grid gap-4 p-5 sm:grid-cols-[minmax(0,1fr)_12rem_auto] sm:items-end sm:px-6"
                                >
                                    <FormField
                                        :for="`settlement-doc-${index}`"
                                        label="Factura"
                                        :error="
                                            errorFor(
                                                `settlements.${index}.document_public_id`,
                                            )
                                        "
                                        :error-id="
                                            errorId(
                                                `settlements.${index}.document_public_id`,
                                            )
                                        "
                                        ><SelectInput
                                            :id="`settlement-doc-${index}`"
                                            :invalid="
                                                invalid(
                                                    `settlements.${index}.document_public_id`,
                                                )
                                            "
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    `settlements.${index}.document_public_id`,
                                                )
                                            "
                                            v-model="row.document_public_id"
                                            placeholder="Escolher a factura…"
                                            :options="settleableOptions"
                                            @change="
                                                applySettlementDocument(
                                                    index,
                                                    $event,
                                                )
                                            "
                                    /></FormField>

                                    <FormField
                                        :for="`settlement-amount-${index}`"
                                        label="Valor liquidado"
                                        :error="
                                            errorFor(
                                                `settlements.${index}.amount`,
                                            )
                                        "
                                        :error-id="
                                            errorId(
                                                `settlements.${index}.amount`,
                                            )
                                        "
                                        ><input
                                            :id="`settlement-amount-${index}`"
                                            :aria-invalid="
                                                invalid(
                                                    `settlements.${index}.amount`,
                                                )
                                            "
                                            :aria-describedby="
                                                describedBy(
                                                    '',
                                                    `settlements.${index}.amount`,
                                                )
                                            "
                                            v-model="row.amount"
                                            type="text"
                                            inputmode="decimal"
                                            class="block form-input text-right numeric"
                                    /></FormField>

                                    <button
                                        :id="`remove-settlement-${index}`"
                                        type="button"
                                        class="icon-button justify-self-start text-zinc-500 focus-ring hover:bg-rose-50 hover:text-rose-700 sm:justify-self-auto dark:hover:bg-rose-400/10 dark:hover:text-rose-400"
                                        @click="removeSettlement(index)"
                                    >
                                        <span class="sr-only"
                                            >Remover factura
                                            {{ index + 1 }}</span
                                        >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </li>
                            </ul>

                            <div
                                v-if="form.settlements.length > 0"
                                class="flex items-center justify-between border-t border-[var(--ui-line)] px-4 py-4 sm:px-5"
                            >
                                <span
                                    class="text-sm font-medium text-zinc-600 dark:text-zinc-300"
                                    >Total do recibo</span
                                >
                                <span
                                    class="numeric text-lg font-semibold text-zinc-950 dark:text-white"
                                    >{{
                                        formatMoney(BigInt(settlementTotal))
                                    }}</span
                                >
                            </div>
                            <FormError
                                :id="errorId('settlements')"
                                :message="form.errors.settlements"
                            />
                        </section>

                        <FormError
                            id="error-lines"
                            :message="form.errors.lines"
                        />

                        <!--
                    A note drafted from the document it corrects: the terms are
                    the original's, so only the quantities are the person's.
                -->
                        <section
                            v-if="creditGuide"
                            class="paper-block"
                            aria-labelledby="credit-lines-heading"
                        >
                            <div
                                class="border-b border-[var(--ui-line)] px-5 py-5 sm:px-6"
                            >
                                <h2
                                    id="credit-lines-heading"
                                    class="text-sm font-semibold text-[var(--ui-ink)]"
                                >
                                    Linhas a creditar
                                </h2>
                                <p
                                    class="mt-0.5 text-xs text-[var(--ui-ink-3)]"
                                >
                                    Cada linha vem de
                                    {{ creditGuide.source.document_no }} com a
                                    unidade, o preço, o desconto e o imposto
                                    cobrados, e com o que falta creditar. Baixe
                                    a quantidade ou retire a linha que não
                                    devolve.
                                    <template v-if="creditedInFullCount > 0">
                                        {{
                                            creditedInFullCount === 1
                                                ? 'Uma linha já foi creditada por inteiro.'
                                                : `${creditedInFullCount} linhas já foram creditadas por inteiro.`
                                        }}
                                    </template>
                                </p>
                            </div>

                            <ul
                                class="divide-y divide-[var(--ui-line)]"
                                aria-label="Linhas do documento corrigido"
                            >
                                <li
                                    v-for="row in creditRows"
                                    :key="row.guide.line_number"
                                    class="flex flex-wrap items-start gap-x-4 gap-y-3 px-4 py-4 sm:px-5"
                                    :class="
                                        row.state === 'included'
                                            ? ''
                                            : 'bg-[var(--ui-well)]/40'
                                    "
                                >
                                    <div class="min-w-0 flex-1 basis-56">
                                        <p
                                            class="text-[0.8125rem] font-medium"
                                            :class="
                                                row.state === 'included'
                                                    ? 'text-[var(--ui-ink)]'
                                                    : 'text-[var(--ui-ink-3)]'
                                            "
                                        >
                                            <span
                                                class="me-1.5 numeric text-[var(--ui-ink-3)]"
                                                >{{
                                                    row.guide.line_number
                                                }}</span
                                            >{{ row.guide.product_description }}
                                        </p>
                                        <p
                                            class="mt-0.5 text-xs text-[var(--ui-ink-3)]"
                                        >
                                            <span class="numeric">{{
                                                formatPrice(
                                                    row.guide.unit_price,
                                                )
                                            }}</span>
                                            / {{ row.guide.unit_of_measure }}
                                            <template
                                                v-if="
                                                    row.guide
                                                        .discount_percentage !==
                                                    '0'
                                                "
                                            >
                                                · desconto
                                                {{
                                                    row.guide
                                                        .discount_percentage
                                                }}%
                                            </template>
                                            · {{ row.treatment }}
                                        </p>
                                        <p
                                            class="mt-0.5 text-xs text-[var(--ui-ink-3)]"
                                        >
                                            Facturado
                                            <span class="numeric">{{
                                                row.guide.quantity
                                            }}</span>
                                            {{ row.guide.unit_of_measure }}
                                            <template
                                                v-if="
                                                    row.guide
                                                        .credited_quantity !==
                                                    '0'
                                                "
                                            >
                                                · já creditado
                                                <span class="numeric">{{
                                                    row.guide.credited_quantity
                                                }}</span>
                                            </template>
                                        </p>
                                    </div>

                                    <template
                                        v-if="
                                            row.state === 'included' && row.line
                                        "
                                    >
                                        <div class="w-32">
                                            <label
                                                :for="`credit-quantity-${row.guide.line_number}`"
                                                class="sr-only"
                                                >Quantidade a creditar de
                                                {{
                                                    row.guide
                                                        .product_description
                                                }}</label
                                            >
                                            <div class="relative">
                                                <input
                                                    :id="`credit-quantity-${row.guide.line_number}`"
                                                    v-model="row.line.quantity"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                    class="block form-input pe-10 text-right numeric"
                                                    :aria-invalid="
                                                        row.tooMuch ||
                                                        invalid(
                                                            `lines.${row.index}`,
                                                            `lines.${row.index}.quantity`,
                                                        )
                                                    "
                                                    :aria-describedby="`credit-left-${row.guide.line_number}`"
                                                />
                                                <span
                                                    class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-xs text-[var(--ui-ink-3)]"
                                                    aria-hidden="true"
                                                    >{{
                                                        row.guide
                                                            .unit_of_measure
                                                    }}</span
                                                >
                                            </div>
                                            <p
                                                :id="`credit-left-${row.guide.line_number}`"
                                                class="mt-1 text-right text-xs"
                                                :class="
                                                    row.tooMuch
                                                        ? 'font-medium text-[var(--ui-critical)]'
                                                        : 'text-[var(--ui-ink-3)]'
                                                "
                                            >
                                                {{
                                                    row.tooMuch
                                                        ? `Só pode creditar até ${row.guide.creditable_quantity}`
                                                        : `Até ${row.guide.creditable_quantity}`
                                                }}
                                            </p>
                                        </div>
                                        <p
                                            class="w-28 pt-2 text-right numeric text-[0.8125rem] font-medium text-[var(--ui-ink)]"
                                        >
                                            {{ formatMoney(row.gross) }}
                                        </p>
                                        <button
                                            :id="`leave-out-credit-line-${row.guide.line_number}`"
                                            type="button"
                                            :disabled="form.lines.length === 1"
                                            class="icon-button text-[var(--ui-ink-3)] focus-ring transition hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-25 dark:hover:bg-rose-400/10 dark:hover:text-rose-300"
                                            :title="
                                                form.lines.length === 1
                                                    ? 'A nota precisa de pelo menos uma linha.'
                                                    : undefined
                                            "
                                            @click="
                                                leaveOutCreditLine(row.index)
                                            "
                                        >
                                            <span class="sr-only"
                                                >Retirar
                                                {{
                                                    row.guide
                                                        .product_description
                                                }}
                                                da nota</span
                                            >
                                            <Trash2
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </button>
                                        <FormError
                                            class="basis-full"
                                            :message="
                                                errorFor(
                                                    `lines.${row.index}.quantity`,
                                                ) ??
                                                errorFor(`lines.${row.index}`)
                                            "
                                        />
                                    </template>

                                    <template
                                        v-else-if="row.state === 'left_out'"
                                    >
                                        <span
                                            class="pt-2 text-xs text-[var(--ui-ink-3)]"
                                            >Fica fora desta nota</span
                                        >
                                        <AppButton
                                            :id="`restore-credit-line-${row.guide.line_number}`"
                                            variant="outline"
                                            size="sm"
                                            @click="
                                                restoreCreditLine(row.guide)
                                            "
                                        >
                                            <Plus
                                                class="size-3.5"
                                                aria-hidden="true"
                                            />
                                            Repor
                                        </AppButton>
                                    </template>

                                    <StatusBadge
                                        v-else
                                        class="mt-1.5"
                                        label="Creditada por inteiro"
                                        tone="neutral"
                                    />
                                </li>
                            </ul>
                        </section>

                        <section
                            v-if="requiresLines && !creditGuide"
                            class="@container/invoice-lines paper-block"
                        >
                            <div class="px-4 pt-4 sm:px-5 sm:pt-5">
                                <div
                                    class="flex flex-wrap items-center justify-between gap-3"
                                >
                                    <SectionHeading :icon="PackageOpen"
                                        >Bens e serviços</SectionHeading
                                    >
                                    <AppButton
                                        size="sm"
                                        id="add-line"
                                        @click="addLine"
                                        class="shrink-0"
                                    >
                                        <Plus
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        <span class="hidden sm:inline"
                                            >Adicionar linha</span
                                        >
                                        <span class="sm:hidden">Adicionar</span>
                                    </AppButton>
                                </div>
                                <p
                                    class="mt-3 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    <template
                                        v-if="
                                            taxTreatments[0]?.value ===
                                            'IVA_ISE_M00'
                                        "
                                        >IVA - Regime Simplificado. Os 7%
                                        estimados em Hoje não acrescem ao
                                        preço.</template
                                    >
                                    <template
                                        v-else-if="
                                            taxTreatments[0]?.value ===
                                            'IVA_ISE_M04'
                                        "
                                        >IVA - Regime de Exclusão. Não se soma
                                        IVA ao preço.</template
                                    >
                                    <template v-else
                                        >Regime Geral. Escolha o tipo de
                                        operação e confira o IVA de cada linha.
                                        Use taxas reduzidas e isenções apenas
                                        quando cumprir os requisitos
                                        legais.</template
                                    >
                                </p>
                                <p
                                    v-if="requiresLineOperationDate"
                                    class="mt-1 text-xs font-medium text-amber-700 dark:text-amber-300"
                                >
                                    A AGT exige a data da operação em cada linha
                                    de uma factura genérica.
                                </p>
                            </div>
                            <FormField
                                v-if="catalogueItems.length > 0"
                                class="border-b border-[var(--ui-line)] px-4 py-4 sm:px-5"
                                for="typed-sale"
                                label="Escreva o que vendeu"
                                ><div class="flex gap-2">
                                    <input
                                        id="typed-sale"
                                        v-model="typedSale"
                                        type="text"
                                        autocomplete="off"
                                        spellcheck="false"
                                        placeholder="2 óleo, 1 arroz"
                                        class="form-input"
                                        @keydown.enter.prevent="addTypedSale"
                                    />
                                    <AppButton
                                        variant="outline"
                                        :disabled="!typedSaleReady"
                                        @click="addTypedSale"
                                    >
                                        Adicionar
                                    </AppButton>
                                </div>
                                <ul
                                    v-if="typedLines.length > 0"
                                    class="mt-3 flex flex-wrap gap-2"
                                    aria-label="O que percebemos"
                                >
                                    <li
                                        v-for="(typed, index) in typedLines"
                                        :key="index"
                                        :class="[
                                            'inline-flex min-h-7 items-center rounded-full px-3 py-1 text-xs font-medium',
                                            typed.item
                                                ? 'bg-[var(--ui-positive-wash)] text-[var(--ui-positive)]'
                                                : 'bg-[#fde7ea] text-[#9a1b30]',
                                        ]"
                                    >
                                        <template v-if="typed.item">
                                            {{ typed.quantity }} ×
                                            {{ typed.item.name }}
                                            <span
                                                v-if="typed.unitPrice"
                                                class="ms-1"
                                                >a {{ typed.unitPrice }}</span
                                            >
                                        </template>
                                        <template v-else>
                                            «{{ typed.text }}»: não encontrado,
                                            ou há mais de um artigo assim
                                        </template>
                                    </li>
                                </ul></FormField
                            >

                            <div
                                class="divide-y divide-[var(--ui-line)] @min-[36rem]/invoice-lines:hidden"
                            >
                                <template
                                    v-for="(line, index) in form.lines"
                                    :key="`mobile-${line.key}`"
                                    ><InvoiceLineUndo
                                        v-if="removedLine?.index === index"
                                        button-id="undo-mobile-line"
                                        :item="removedLine"
                                        :disabled="form.processing"
                                        @restore="restoreLine"
                                    />
                                    <InvoiceLineCard
                                        v-model:folded="foldedLines[line.key]"
                                        :line-key="line.key"
                                        :position="index + 1"
                                        :removable="
                                            form.lines.length > 1 &&
                                            !form.processing
                                        "
                                        :summary="mobileSummaries[index]"
                                        @remove="removeLine(index)"
                                    >
                                        <FormError
                                            :id="
                                                errorId(`lines.${index}`, 'm-')
                                            "
                                            :message="
                                                errorFor(`lines.${index}`)
                                            "
                                        />

                                        <FormField
                                            v-if="catalogueItems.length > 0"
                                            :for="`mobile-catalogue-${line.key}`"
                                            label="Do catálogo"
                                            ><SelectInput
                                                :id="`mobile-catalogue-${line.key}`"
                                                v-model="
                                                    line.catalogue_public_id
                                                "
                                                placeholder="Escolher do catálogo…"
                                                :options="catalogueOptions"
                                                @change="
                                                    applyCatalogueItem(
                                                        line,
                                                        $event,
                                                    )
                                                "
                                        /></FormField>

                                        <AppButton
                                            v-if="
                                                line.catalogue_public_id &&
                                                !requiresLineOperationDate
                                            "
                                            variant="quiet"
                                            size="sm"
                                            :aria-expanded="
                                                Boolean(
                                                    lineDetailsOpen[line.key],
                                                )
                                            "
                                            :aria-controls="`mobile-line-details-${line.key}`"
                                            @click="
                                                lineDetailsOpen[line.key] =
                                                    !lineDetailsOpen[line.key]
                                            "
                                            >{{
                                                lineDetailsOpen[line.key]
                                                    ? 'Ocultar descrição e operação'
                                                    : 'Ver descrição e operação'
                                            }}</AppButton
                                        >

                                        <div
                                            :id="`mobile-line-details-${line.key}`"
                                            v-show="
                                                !line.catalogue_public_id ||
                                                requiresLineOperationDate ||
                                                lineDetailsOpen[line.key]
                                            "
                                            class="space-y-5"
                                        >
                                            <div
                                                class="grid grid-cols-1 gap-4 sm:grid-cols-3"
                                            >
                                                <FormField
                                                    class="sm:col-span-1"
                                                    :for="`mobile-code-${line.key}`"
                                                    label="Código"
                                                    :error="
                                                        errorFor(
                                                            `lines.${index}.product_code`,
                                                        )
                                                    "
                                                    :error-id="
                                                        errorId(
                                                            `lines.${index}.product_code`,
                                                            'm-',
                                                        )
                                                    "
                                                    ><input
                                                        :id="`mobile-code-${line.key}`"
                                                        :aria-invalid="
                                                            invalid(
                                                                `lines.${index}.product_code`,
                                                            )
                                                        "
                                                        :aria-describedby="
                                                            describedBy(
                                                                'm-',
                                                                `lines.${index}.product_code`,
                                                            )
                                                        "
                                                        v-model="
                                                            line.product_code
                                                        "
                                                        class="block form-input font-mono"
                                                /></FormField>
                                                <FormField
                                                    class="sm:col-span-2"
                                                    :for="`mobile-description-${line.key}`"
                                                    label="Descrição"
                                                    :error="
                                                        errorFor(
                                                            `lines.${index}.product_description`,
                                                        )
                                                    "
                                                    :error-id="
                                                        errorId(
                                                            `lines.${index}.product_description`,
                                                            'm-',
                                                        )
                                                    "
                                                    ><input
                                                        :id="`mobile-description-${line.key}`"
                                                        :aria-invalid="
                                                            invalid(
                                                                `lines.${index}.product_description`,
                                                            )
                                                        "
                                                        :aria-describedby="
                                                            describedBy(
                                                                'm-',
                                                                `lines.${index}.product_description`,
                                                            )
                                                        "
                                                        v-model="
                                                            line.product_description
                                                        "
                                                        class="block form-input"
                                                /></FormField>
                                            </div>

                                            <FormField
                                                :for="`mobile-operation-${line.key}`"
                                                label="Tipo de operação"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.operation_type`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.operation_type`,
                                                        'm-',
                                                    )
                                                "
                                                ><SelectInput
                                                    :id="`mobile-operation-${line.key}`"
                                                    :invalid="
                                                        invalid(
                                                            `lines.${index}.operation_type`,
                                                        )
                                                    "
                                                    :describedby="
                                                        describedBy(
                                                            'm-',
                                                            `lines.${index}.operation_type`,
                                                        )
                                                    "
                                                    :model-value="
                                                        line.operation_type
                                                    "
                                                    @update:model-value="
                                                        (value) =>
                                                            changeOperation(
                                                                line,
                                                                String(value),
                                                            )
                                                    "
                                                    :options="
                                                        operationTypeOptions
                                                    "
                                            /></FormField>

                                            <FormField
                                                v-if="requiresLineOperationDate"
                                                :for="`mobile-operation-date-${line.key}`"
                                                label="Data da operação"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.operation_date`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.operation_date`,
                                                        'm-',
                                                    )
                                                "
                                                ><DateInput
                                                    :id="`mobile-operation-date-${line.key}`"
                                                    :invalid="
                                                        invalid(
                                                            `lines.${index}.operation_date`,
                                                        )
                                                    "
                                                    :describedby="
                                                        describedBy(
                                                            'm-',
                                                            `lines.${index}.operation_date`,
                                                        )
                                                    "
                                                    v-model="
                                                        line.operation_date
                                                    "
                                                    :clearable="false"
                                                    :max-date="
                                                        form.document_date
                                                    "
                                                    :aria-label="`Data da operação da linha ${index + 1}`"
                                            /></FormField>
                                        </div>

                                        <div class="grid grid-cols-2 gap-4">
                                            <FormField
                                                :for="`mobile-quantity-${line.key}`"
                                                label="Quantidade"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.quantity`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.quantity`,
                                                        'm-',
                                                    )
                                                "
                                                ><DecimalInput
                                                    :scale="4"
                                                    :id="`mobile-quantity-${line.key}`"
                                                    :aria-invalid="
                                                        invalid(
                                                            `lines.${index}.quantity`,
                                                        )
                                                    "
                                                    :aria-describedby="
                                                        describedBy(
                                                            'm-',
                                                            `lines.${index}.quantity`,
                                                        )
                                                    "
                                                    v-model="line.quantity"
                                                    class="block text-right"
                                            /></FormField>
                                            <FormField
                                                :for="`mobile-unit-${line.key}`"
                                                label="Unidade"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.unit_of_measure`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.unit_of_measure`,
                                                        'm-',
                                                    )
                                                "
                                                ><input
                                                    :id="`mobile-unit-${line.key}`"
                                                    :aria-invalid="
                                                        invalid(
                                                            `lines.${index}.unit_of_measure`,
                                                        )
                                                    "
                                                    :aria-describedby="
                                                        describedBy(
                                                            'm-',
                                                            `lines.${index}.unit_of_measure`,
                                                        )
                                                    "
                                                    v-model="
                                                        line.unit_of_measure
                                                    "
                                                    class="block form-input"
                                            /></FormField>
                                            <FormField
                                                :for="`mobile-price-${line.key}`"
                                                label="Preço unitário"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.unit_price`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.unit_price`,
                                                        'm-',
                                                    )
                                                "
                                                ><div
                                                    class="field-adorned [--field-adorn-end:2.25rem]"
                                                >
                                                    <DecimalInput
                                                        :scale="2"
                                                        fixed
                                                        :id="`mobile-price-${line.key}`"
                                                        :aria-invalid="
                                                            invalid(
                                                                `lines.${index}.unit_price`,
                                                            )
                                                        "
                                                        :aria-describedby="
                                                            describedBy(
                                                                'm-',
                                                                `lines.${index}.unit_price`,
                                                            )
                                                        "
                                                        v-model="
                                                            line.unit_price
                                                        "
                                                        class="block form-input-sm text-right text-sm"
                                                    />
                                                    <span
                                                        class="field-adornment-end"
                                                        >{{
                                                            form.currency_code ===
                                                            'AOA'
                                                                ? 'Kz'
                                                                : form.currency_code
                                                        }}</span
                                                    >
                                                </div></FormField
                                            >
                                            <FormField
                                                :for="`mobile-discount-${line.key}`"
                                                label="Desconto"
                                                :error="
                                                    errorFor(
                                                        `lines.${index}.discount_percentage`,
                                                    )
                                                "
                                                :error-id="
                                                    errorId(
                                                        `lines.${index}.discount_percentage`,
                                                        'm-',
                                                    )
                                                "
                                                ><div
                                                    class="field-adorned [--field-adorn-end:2rem]"
                                                >
                                                    <DecimalInput
                                                        :scale="2"
                                                        :id="`mobile-discount-${line.key}`"
                                                        :aria-invalid="
                                                            invalid(
                                                                `lines.${index}.discount_percentage`,
                                                            )
                                                        "
                                                        :aria-describedby="
                                                            describedBy(
                                                                'm-',
                                                                `lines.${index}.discount_percentage`,
                                                            )
                                                        "
                                                        v-model="
                                                            line.discount_percentage
                                                        "
                                                        class="block form-input-sm text-right text-sm"
                                                    />
                                                    <span
                                                        class="field-adornment-end"
                                                        >%</span
                                                    >
                                                </div></FormField
                                            >
                                        </div>

                                        <div>
                                            <label
                                                :for="`mobile-tax-${line.key}`"
                                                class="field-label"
                                            >
                                                Tratamento fiscal
                                            </label>
                                            <SelectInput
                                                :id="`mobile-tax-${line.key}`"
                                                :invalid="
                                                    invalid(
                                                        `lines.${index}.tax`,
                                                        `lines.${index}.tax.percentage`,
                                                        `lines.${index}.tax.exemption_code`,
                                                    )
                                                "
                                                :describedby="
                                                    describedBy(
                                                        'm-',
                                                        `lines.${index}.tax`,
                                                        `lines.${index}.tax.percentage`,
                                                        `lines.${index}.tax.exemption_code`,
                                                    )
                                                "
                                                v-model="line.tax_treatment"
                                                class="mt-2"
                                                :options="
                                                    taxTreatmentOptions(line)
                                                "
                                            />
                                            <FormError
                                                :id="
                                                    errorId(
                                                        `lines.${index}.tax`,
                                                        'm-',
                                                    )
                                                "
                                                :message="
                                                    errorFor(
                                                        `lines.${index}.tax`,
                                                    )
                                                "
                                            />
                                            <FormError
                                                :id="
                                                    errorId(
                                                        `lines.${index}.tax.percentage`,
                                                        'm-',
                                                    )
                                                "
                                                :message="
                                                    errorFor(
                                                        `lines.${index}.tax.percentage`,
                                                    )
                                                "
                                            />
                                            <FormError
                                                :id="
                                                    errorId(
                                                        `lines.${index}.tax.exemption_code`,
                                                        'm-',
                                                    )
                                                "
                                                :message="
                                                    errorFor(
                                                        `lines.${index}.tax.exemption_code`,
                                                    )
                                                "
                                            />
                                        </div>

                                        <dl
                                            class="grid grid-cols-2 gap-3 rounded-xl bg-[var(--ui-well)] p-3.5 text-xs sm:grid-cols-3"
                                        >
                                            <div>
                                                <dt
                                                    class="text-[var(--ui-ink-2)]"
                                                >
                                                    Líquido
                                                </dt>
                                                <dd
                                                    class="mt-1 numeric font-semibold wrap-anywhere text-zinc-950 dark:text-white"
                                                >
                                                    {{
                                                        formatMoney(
                                                            lineCalculations[
                                                                index
                                                            ]?.net ?? 0n,
                                                        )
                                                    }}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt
                                                    class="text-[var(--ui-ink-2)]"
                                                >
                                                    Imposto
                                                </dt>
                                                <dd
                                                    class="mt-1 numeric font-semibold wrap-anywhere text-zinc-950 dark:text-white"
                                                >
                                                    {{
                                                        formatMoney(
                                                            lineCalculations[
                                                                index
                                                            ]?.tax ?? 0n,
                                                        )
                                                    }}
                                                </dd>
                                            </div>
                                            <div
                                                class="col-span-2 sm:col-span-1 sm:text-right"
                                            >
                                                <dt
                                                    class="text-[var(--ui-ink-2)]"
                                                >
                                                    Total
                                                </dt>
                                                <dd
                                                    class="mt-1 numeric font-bold wrap-anywhere text-[var(--ui-ink)]"
                                                >
                                                    {{
                                                        formatMoney(
                                                            lineCalculations[
                                                                index
                                                            ]?.gross ?? 0n,
                                                        )
                                                    }}
                                                </dd>
                                            </div>
                                        </dl>
                                    </InvoiceLineCard></template
                                >
                            </div>

                            <div
                                class="hidden @min-[36rem]/invoice-lines:block"
                            >
                                <div
                                    :class="[
                                        lineGrid,
                                        'h-9 items-center border-b border-[var(--ui-line)] bg-[var(--ui-head)] ps-5 pe-4 text-xs font-medium text-[var(--ui-ink-3)] sm:ps-6',
                                    ]"
                                    aria-hidden="true"
                                >
                                    <span class="text-end">#</span>
                                    <span>Artigo ou serviço</span>
                                    <span class="text-end">Qtd.</span>
                                    <span class="text-end">Preço unitário</span>
                                    <span class="text-end">Desc.</span>
                                    <span class="text-end">Total</span>
                                    <span />
                                </div>

                                <template
                                    v-for="(line, index) in form.lines"
                                    :key="line.key"
                                    ><InvoiceLineUndo
                                        v-if="removedLine?.index === index"
                                        button-id="undo-table-line"
                                        :item="removedLine"
                                        :disabled="form.processing"
                                        @restore="restoreLine"
                                    />
                                    <div
                                        role="group"
                                        :aria-label="`Linha ${index + 1}`"
                                        :class="[
                                            lineGrid,
                                            'group/line border-b border-[var(--ui-line)] py-3 ps-5 pe-4 transition-colors focus-within:bg-[var(--ui-wash)] hover:bg-[var(--ui-wash)] sm:ps-6',
                                        ]"
                                    >
                                        <!-- The figures a reader checks: what, how many, at what price, for how much. -->
                                        <span
                                            class="flex h-8 items-center justify-end numeric text-xs text-[var(--ui-ink-3)]"
                                            aria-hidden="true"
                                            >{{ index + 1 }}</span
                                        >
                                        <div class="min-w-0">
                                            <label
                                                :for="`description-${line.key}`"
                                                class="sr-only"
                                                >Descrição da linha
                                                {{ index + 1 }}</label
                                            >
                                            <input
                                                :id="`description-${line.key}`"
                                                v-model="
                                                    line.product_description
                                                "
                                                :aria-invalid="
                                                    invalid(
                                                        `lines.${index}.product_description`,
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}`,
                                                        `lines.${index}.product_description`,
                                                    )
                                                "
                                                placeholder="Descrição"
                                                autocomplete="off"
                                                class="block form-input form-input-sm text-sm font-medium"
                                            />
                                        </div>
                                        <DecimalInput
                                            :scale="4"
                                            v-model="line.quantity"
                                            :aria-label="`Quantidade da linha ${index + 1}`"
                                            :aria-invalid="
                                                invalid(
                                                    `lines.${index}.quantity`,
                                                )
                                            "
                                            :aria-describedby="
                                                describedBy(
                                                    '',
                                                    `lines.${index}.quantity`,
                                                )
                                            "
                                            class="block form-input-sm text-right text-sm"
                                        />
                                        <div
                                            class="field-adorned [--field-adorn-end:2rem]"
                                        >
                                            <DecimalInput
                                                :scale="2"
                                                fixed
                                                v-model="line.unit_price"
                                                :aria-label="`Preço unitário da linha ${index + 1}`"
                                                :aria-invalid="
                                                    invalid(
                                                        `lines.${index}.unit_price`,
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.unit_price`,
                                                    )
                                                "
                                                class="block form-input-sm text-right text-sm"
                                            />
                                            <span class="field-adornment-end">{{
                                                form.currency_code === 'AOA'
                                                    ? 'Kz'
                                                    : form.currency_code
                                            }}</span>
                                        </div>
                                        <div
                                            class="field-adorned [--field-adorn-end:1.5rem]"
                                        >
                                            <DecimalInput
                                                :scale="2"
                                                v-model="
                                                    line.discount_percentage
                                                "
                                                :aria-label="`Desconto da linha ${index + 1}`"
                                                :aria-invalid="
                                                    invalid(
                                                        `lines.${index}.discount_percentage`,
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.discount_percentage`,
                                                    )
                                                "
                                                class="block form-input-sm text-right text-sm"
                                            />
                                            <span class="field-adornment-end"
                                                >%</span
                                            >
                                        </div>
                                        <div
                                            class="flex min-h-9 min-w-0 flex-col items-end justify-center text-end leading-tight"
                                        >
                                            <span
                                                class="numeric text-sm font-semibold wrap-anywhere text-[var(--ui-ink)]"
                                                >{{
                                                    formatMoney(
                                                        lineCalculations[index]
                                                            ?.gross ?? 0n,
                                                    )
                                                }}</span
                                            >
                                            <span
                                                class="numeric text-[0.6875rem] wrap-anywhere text-[var(--ui-ink-3)]"
                                                >IVA
                                                {{
                                                    formatMoney(
                                                        lineCalculations[index]
                                                            ?.tax ?? 0n,
                                                    )
                                                }}</span
                                            >
                                        </div>
                                        <button
                                            :id="`remove-line-${line.key}`"
                                            type="button"
                                            :disabled="
                                                form.lines.length === 1 ||
                                                form.processing
                                            "
                                            class="grid size-8 place-items-center rounded-md text-[var(--ui-ink-3)] opacity-0 focus-ring transition group-focus-within/line:opacity-100 group-hover/line:opacity-100 hover:bg-[var(--ui-critical-wash)] hover:text-[var(--ui-critical)] focus-visible:opacity-100 disabled:cursor-not-allowed disabled:opacity-0! pointer-coarse:opacity-100"
                                            @click="removeLine(index)"
                                        >
                                            <span class="sr-only"
                                                >Remover linha
                                                {{ index + 1 }}</span
                                            >
                                            <Trash2
                                                class="size-4"
                                                aria-hidden="true"
                                            />
                                        </button>

                                        <!-- What the AGT needs about the line, quieter, under the figures it governs. -->
                                        <div
                                            :class="[
                                                lineDetailGrid,
                                                'col-start-2 col-end-8 mt-2 items-center gap-2',
                                            ]"
                                        >
                                            <SelectInput
                                                v-if="catalogueItems.length > 0"
                                                :id="`catalogue-${line.key}`"
                                                v-model="
                                                    line.catalogue_public_id
                                                "
                                                class="min-w-0"
                                                size="sm"
                                                placeholder="Do catálogo…"
                                                :aria-label="`Artigo do catálogo para a linha ${index + 1}`"
                                                :options="catalogueOptions"
                                                @change="
                                                    applyCatalogueItem(
                                                        line,
                                                        $event,
                                                    )
                                                "
                                            />
                                            <input
                                                :id="`code-${line.key}`"
                                                v-model="line.product_code"
                                                :aria-label="`Código da linha ${index + 1}`"
                                                :aria-invalid="
                                                    invalid(
                                                        `lines.${index}.product_code`,
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.product_code`,
                                                    )
                                                "
                                                placeholder="Código"
                                                autocomplete="off"
                                                class="block form-input form-input-sm font-mono text-xs"
                                            />
                                            <input
                                                v-model="line.unit_of_measure"
                                                :aria-label="`Unidade da linha ${index + 1}`"
                                                :aria-invalid="
                                                    invalid(
                                                        `lines.${index}.unit_of_measure`,
                                                    )
                                                "
                                                :aria-describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.unit_of_measure`,
                                                    )
                                                "
                                                placeholder="un"
                                                class="block form-input form-input-sm text-xs"
                                            />
                                            <SelectInput
                                                :model-value="
                                                    line.operation_type
                                                "
                                                @update:model-value="
                                                    (value) =>
                                                        changeOperation(
                                                            line,
                                                            String(value),
                                                        )
                                                "
                                                class="min-w-0"
                                                size="sm"
                                                :aria-label="`Tipo de operação da linha ${index + 1}`"
                                                :invalid="
                                                    invalid(
                                                        `lines.${index}.operation_type`,
                                                    )
                                                "
                                                :describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.operation_type`,
                                                    )
                                                "
                                                :options="operationTypeOptions"
                                            />
                                            <SelectInput
                                                v-model="line.tax_treatment"
                                                class="min-w-0"
                                                size="sm"
                                                :aria-label="`Tratamento fiscal da linha ${index + 1}`"
                                                :invalid="
                                                    invalid(
                                                        `lines.${index}.tax`,
                                                        `lines.${index}.tax.percentage`,
                                                        `lines.${index}.tax.exemption_code`,
                                                    )
                                                "
                                                :describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.tax`,
                                                        `lines.${index}.tax.percentage`,
                                                        `lines.${index}.tax.exemption_code`,
                                                    )
                                                "
                                                :options="
                                                    taxTreatmentOptions(line)
                                                "
                                            />
                                            <DateInput
                                                v-if="requiresLineOperationDate"
                                                :id="`operation-date-${line.key}`"
                                                v-model="line.operation_date"
                                                :class="[
                                                    'min-w-0',
                                                    catalogueItems.length &&
                                                        '@max-[46rem]/invoice-lines:col-span-2 @max-[46rem]/invoice-lines:max-w-44',
                                                ]"
                                                :invalid="
                                                    invalid(
                                                        `lines.${index}.operation_date`,
                                                    )
                                                "
                                                :describedby="
                                                    describedBy(
                                                        '',
                                                        `lines.${index}.operation_date`,
                                                    )
                                                "
                                                :clearable="false"
                                                :max-date="form.document_date"
                                                :aria-label="`Data da operação da linha ${index + 1}`"
                                            />
                                        </div>

                                        <div
                                            v-if="lineHasError(index)"
                                            class="col-start-2 col-end-8 mt-1"
                                        >
                                            <FormError
                                                v-for="path in LINE_ERROR_PATHS"
                                                :key="path"
                                                :id="
                                                    errorId(
                                                        linePath(index, path),
                                                    )
                                                "
                                                :message="
                                                    errorFor(
                                                        linePath(index, path),
                                                    )
                                                "
                                            />
                                        </div>
                                    </div>
                                </template>
                                <div
                                    :class="[
                                        lineGrid,
                                        'items-center bg-[var(--ui-head)] py-3 ps-5 pe-4 sm:ps-6',
                                    ]"
                                >
                                    <span
                                        class="col-start-2 col-end-6 text-end text-sm font-semibold text-[var(--ui-ink-2)]"
                                        >Total do documento</span
                                    >
                                    <span
                                        class="text-end numeric text-sm font-bold wrap-anywhere text-[var(--ui-ink)]"
                                        >{{ formatMoney(totals.gross) }}</span
                                    >
                                </div>
                            </div>

                            <InvoiceLineUndo
                                v-if="removedLine?.index === form.lines.length"
                                button-id="undo-last-line"
                                :item="removedLine"
                                :disabled="form.processing"
                                @restore="restoreLine"
                            />
                            <div
                                v-if="isAdjustment"
                                class="space-y-4 border-t border-[var(--ui-line)] px-4 py-4 sm:px-5"
                            >
                                <h3 class="text-sm font-semibold">
                                    Linhas do documento original
                                </h3>
                                <p class="text-sm text-zinc-500">
                                    Indique que linha do documento original está
                                    a corrigir em cada linha desta nota.
                                </p>
                                <div
                                    v-for="(line, index) in form.lines"
                                    :key="line.key"
                                >
                                    <label
                                        :for="`reference-line-${line.key}`"
                                        class="text-sm font-medium"
                                        >Linha {{ index + 1 }} ·
                                        {{
                                            line.product_description ||
                                            'Artigo ou serviço'
                                        }}</label
                                    >
                                    <SelectInput
                                        :id="`reference-line-${line.key}`"
                                        v-model="line.reference_line_number"
                                        :options="referenceLineOptions"
                                        placeholder="Seleccione a linha original"
                                        class="mt-2"
                                        :aria-describedby="`reference-line-error-${line.key}`"
                                    />
                                    <FormError
                                        :id="`reference-line-error-${line.key}`"
                                        :message="
                                            form.errors[
                                                `lines.${index}.reference_line_number`
                                            ]
                                        "
                                    />
                                </div>
                            </div>

                            <div
                                class="border-t border-[var(--ui-line)] px-4 py-4 sm:px-5"
                            >
                                <AppButton
                                    variant="outline"
                                    id="add-line-end"
                                    @click="addLine"
                                >
                                    <Plus class="size-4" aria-hidden="true" />
                                    Adicionar linha
                                </AppButton>
                            </div>
                            <details
                                v-if="
                                    requiresLines &&
                                    [
                                        'FT',
                                        'FR',
                                        'FA',
                                        'FG',
                                        'GF',
                                        'TV',
                                    ].includes(form.document_type)
                                "
                                class="border-t border-[var(--ui-line)] px-4 py-4 sm:px-5"
                            >
                                <summary
                                    class="-my-1 flex min-h-7 cursor-pointer items-center gap-2 text-sm font-semibold pointer-coarse:min-h-11"
                                >
                                    <ChevronDown
                                        class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                        aria-hidden="true"
                                    />
                                    Guias de origem dos artigos
                                </summary>
                                <p class="mt-2 text-sm text-zinc-500">
                                    Associe os artigos às guias que está a
                                    facturar, mesmo que parcialmente.
                                </p>
                                <label
                                    v-for="(line, index) in form.lines"
                                    :key="line.key"
                                    class="mt-3 block"
                                >
                                    <span class="mb-1 block text-sm"
                                        >{{ index + 1 }} ·
                                        {{
                                            line.product_description || 'Artigo'
                                        }}</span
                                    >
                                    <SelectInput
                                        v-model="
                                            line.origin_transport_line_public_id
                                        "
                                        :options="[
                                            {
                                                value: '',
                                                label: 'Sem guia de origem',
                                            },
                                            ...transportLines.filter(
                                                (option) =>
                                                    option.tax_id ===
                                                        form.customer
                                                            .tax_identification_number ||
                                                    option.value ===
                                                        line.origin_transport_line_public_id,
                                            ),
                                        ]"
                                    />
                                    <FormError
                                        :message="
                                            errorFor(
                                                `lines.${index}.origin_transport_line_public_id`,
                                            )
                                        "
                                    />
                                </label>
                            </details>
                        </section>

                        <!--
                    Optional, and empty for almost every document: only some
                    buyers — the State, large taxpayers, banks — keep tax back
                    and pay it to the AGT themselves.
                -->
                        <details
                            v-if="requiresLines && !creditGuide"
                            aria-labelledby="withholding-title"
                            :open="withholdingsOpen"
                            @toggle="
                                withholdingsOpen = (
                                    $event.target as HTMLDetailsElement
                                ).open
                            "
                            class="paper-block"
                        >
                            <summary
                                class="cursor-pointer px-4 py-4 text-sm font-semibold text-[var(--ui-ink)] sm:px-5"
                            >
                                <ChevronDown
                                    class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />
                                <h2 id="withholding-title" class="inline">
                                    Retenção na fonte e cativação
                                </h2>
                                <span
                                    class="ms-auto text-end text-xs font-normal text-[var(--ui-ink-3)]"
                                    >{{
                                        form.withholdings.length === 0
                                            ? 'Não aplicada'
                                            : `${form.withholdings.length} aplicada${form.withholdings.length === 1 ? '' : 's'}`
                                    }}</span
                                >
                            </summary>
                            <div
                                class="flex flex-wrap items-center justify-between gap-4 border-t border-b border-[var(--ui-line)] px-4 py-4 sm:px-5"
                            >
                                <div>
                                    <p
                                        class="text-xs text-zinc-500 dark:text-zinc-400"
                                    >
                                        Imposto que o adquirente retém e entrega
                                        directamente à AGT. Informativo: não
                                        altera o total do documento.
                                    </p>
                                </div>
                                <AppButton
                                    variant="outline"
                                    id="add-withholding"
                                    :disabled="
                                        form.withholdings.length >=
                                        withholdingTypes.length
                                    "
                                    @click="addWithholding"
                                    class="shrink-0"
                                >
                                    <Plus class="size-4" aria-hidden="true" />
                                    Adicionar retenção
                                </AppButton>
                            </div>

                            <EmptyState
                                v-if="form.withholdings.length === 0"
                                :icon="Percent"
                                size="inline"
                                title="Nada retido."
                                description="Adicione uma retenção só quando o adquirente a praticar."
                            />

                            <ul
                                v-else
                                class="divide-y divide-zinc-100 dark:divide-white/10"
                            >
                                <li
                                    v-for="(row, index) in form.withholdings"
                                    :key="index"
                                    class="grid gap-4 px-5 py-4 sm:grid-cols-[minmax(0,1fr)_9rem_minmax(0,10rem)_auto] sm:items-end sm:px-6"
                                >
                                    <FormField
                                        :for="`withholding-type-${index}`"
                                        label="Imposto retido"
                                        :error="
                                            errorFor(
                                                `withholdings.${index}.type`,
                                            )
                                        "
                                        :error-id="
                                            errorId(
                                                `withholdings.${index}.type`,
                                            )
                                        "
                                        ><SelectInput
                                            :id="`withholding-type-${index}`"
                                            :invalid="
                                                invalid(
                                                    `withholdings.${index}.type`,
                                                )
                                            "
                                            :describedby="
                                                describedBy(
                                                    '',
                                                    `withholdings.${index}.type`,
                                                )
                                            "
                                            :model-value="row.type"
                                            :options="withholdingTypeOptions"
                                            @update:model-value="
                                                (value: string) =>
                                                    changeWithholdingType(
                                                        index,
                                                        value,
                                                    )
                                            "
                                    /></FormField>

                                    <FormField
                                        :for="`withholding-rate-${index}`"
                                        label="Taxa (%)"
                                        :error="
                                            errorFor(
                                                `withholdings.${index}.rate_percentage`,
                                            )
                                        "
                                        :error-id="
                                            errorId(
                                                `withholdings.${index}.rate_percentage`,
                                            )
                                        "
                                        ><input
                                            :id="`withholding-rate-${index}`"
                                            :aria-invalid="
                                                invalid(
                                                    `withholdings.${index}.rate_percentage`,
                                                )
                                            "
                                            :aria-describedby="
                                                describedBy(
                                                    '',
                                                    `withholdings.${index}.rate_percentage`,
                                                )
                                            "
                                            v-model="row.rate_percentage"
                                            type="text"
                                            inputmode="decimal"
                                            class="block form-input text-right numeric"
                                    /></FormField>

                                    <div class="sm:text-right">
                                        <span
                                            class="block text-sm font-medium text-zinc-900 dark:text-white"
                                        >
                                            Valor retido
                                        </span>
                                        <span
                                            class="mt-2 block py-2.5 numeric text-sm font-semibold text-zinc-950 dark:text-white"
                                        >
                                            {{
                                                formatMoney(
                                                    withholdingPreview[index]
                                                        ?.amount ?? 0n,
                                                )
                                            }}
                                        </span>
                                        <span
                                            class="block text-xs text-zinc-500 dark:text-zinc-400"
                                        >
                                            sobre
                                            {{
                                                formatMoney(
                                                    withholdingPreview[index]
                                                        ?.base ?? 0n,
                                                )
                                            }}
                                        </span>
                                    </div>

                                    <button
                                        :id="`remove-withholding-${index}`"
                                        type="button"
                                        class="icon-button justify-self-start text-zinc-500 focus-ring hover:bg-rose-50 hover:text-rose-700 sm:justify-self-auto dark:hover:bg-rose-400/10 dark:hover:text-rose-400"
                                        @click="removeWithholding(index)"
                                    >
                                        <span class="sr-only"
                                            >Remover retenção
                                            {{ index + 1 }}</span
                                        >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </li>
                            </ul>
                            <FormError
                                :id="errorId('withholdings')"
                                :message="form.errors.withholdings"
                            />
                        </details>

                        <details
                            class="paper-block"
                            aria-labelledby="notes-title"
                            :open="notesOpen"
                            @toggle="
                                notesOpen = (
                                    $event.target as HTMLDetailsElement
                                ).open
                            "
                        >
                            <summary
                                class="cursor-pointer px-4 py-4 text-sm font-semibold text-[var(--ui-ink)] sm:px-5"
                            >
                                <ChevronDown
                                    class="size-4 shrink-0 text-[var(--ui-ink-3)]"
                                    aria-hidden="true"
                                />
                                <h2 id="notes-title" class="inline">
                                    Observações
                                </h2>
                                <span
                                    class="ms-auto text-end text-xs font-normal text-[var(--ui-ink-3)]"
                                    >{{
                                        form.notes.trim()
                                            ? 'Adicionadas'
                                            : 'Opcional'
                                    }}</span
                                >
                            </summary>
                            <div class="px-5 pb-5 sm:px-6">
                                <label for="notes" class="sr-only">
                                    Observações
                                    <span
                                        class="font-normal text-zinc-500 dark:text-zinc-400"
                                        >(opcional)</span
                                    >
                                </label>
                                <textarea
                                    id="notes"
                                    :aria-invalid="invalid('notes')"
                                    :aria-describedby="describedBy('', 'notes')"
                                    v-model="form.notes"
                                    rows="3"
                                    placeholder="Instruções de entrega ou referência interna…"
                                    class="mt-2 block form-input [--form-resize:vertical]"
                                />
                                <FormError
                                    :id="errorId('notes')"
                                    :message="form.errors.notes"
                                />
                            </div>
                        </details>
                    </div>
                </fieldset>

                <aside
                    class="min-w-0 xl:sticky xl:inset-bs-[10.125rem] xl:-m-1 xl:max-h-[calc(100dvh-11.5rem)] xl:overflow-y-auto xl:p-1"
                    aria-label="Totais e emissão"
                >
                    <div
                        class="grid items-start gap-5 md:grid-cols-2 xl:grid-cols-1"
                    >
                        <section
                            class="paper-block flex flex-col gap-4 p-4 sm:p-5"
                            aria-labelledby="totals-title"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <h2
                                    id="totals-title"
                                    class="text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                                >
                                    Resumo
                                </h2>
                                <span
                                    class="rounded-md bg-[var(--ui-well)] px-2 py-1 text-[0.6875rem] font-semibold tracking-wide text-[var(--ui-ink-2)]"
                                    >{{ form.currency_code }}</span
                                >
                            </div>
                            <dl
                                class="flex flex-col gap-3 text-sm [&_dd]:min-w-0 [&_dd]:text-end [&_dd]:wrap-anywhere"
                            >
                                <div
                                    v-if="
                                        !settlesOtherDocuments ||
                                        hasSavedReceiptTotals
                                    "
                                    class="flex items-center justify-between gap-4"
                                >
                                    <dt class="text-[var(--ui-ink-2)]">
                                        Subtotal
                                    </dt>
                                    <dd class="numeric text-[var(--ui-ink)]">
                                        {{
                                            formatMoney(
                                                totals.net + totals.settlement,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div
                                    v-if="requiresLines"
                                    class="flex items-center justify-between gap-4"
                                >
                                    <dt class="text-[var(--ui-ink-2)]">
                                        Descontos
                                    </dt>
                                    <dd class="numeric text-[var(--ui-ink)]">
                                        {{ totals.settlement > 0n ? '− ' : ''
                                        }}{{ formatMoney(totals.settlement) }}
                                    </dd>
                                </div>
                                <div
                                    v-if="
                                        !settlesOtherDocuments ||
                                        hasSavedReceiptTotals
                                    "
                                    class="flex items-center justify-between gap-4"
                                >
                                    <dt class="text-[var(--ui-ink-2)]">
                                        Impostos
                                    </dt>
                                    <dd class="numeric text-[var(--ui-ink)]">
                                        {{ formatMoney(totals.tax) }}
                                    </dd>
                                </div>
                                <div
                                    class="mt-0.5 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-2 border-t border-[var(--ui-line)] pt-4"
                                >
                                    <dt
                                        class="font-semibold text-[var(--ui-ink)]"
                                    >
                                        {{
                                            settlesOtherDocuments
                                                ? 'Total do recibo'
                                                : 'Total a receber'
                                        }}
                                    </dt>
                                    <dd
                                        class="numeric text-[1.375rem]/none font-[650] tracking-[-0.035em] text-[var(--ui-ink)]"
                                    >
                                        {{ formatMoney(totals.gross) }}
                                    </dd>
                                </div>
                                <div
                                    v-if="isForeignCurrency"
                                    class="flex items-center justify-between gap-4"
                                >
                                    <dt class="text-[var(--ui-ink-2)]">
                                        Equivalente em AOA
                                    </dt>
                                    <dd class="numeric text-[var(--ui-ink)]">
                                        {{ formatMoney(grossInKwanzas, 'AOA') }}
                                    </dd>
                                </div>
                                <div
                                    v-if="withholdingTotal > 0n"
                                    class="flex items-center justify-between gap-4 border-t border-[var(--ui-line)] pt-2"
                                >
                                    <dt class="text-[var(--ui-ink-2)]">
                                        <span class="block"
                                            >Retido pelo adquirente</span
                                        >
                                        <span
                                            class="block text-xs text-[var(--ui-ink-3)]"
                                            >Entregue por ele à AGT</span
                                        >
                                    </dt>
                                    <dd class="numeric text-[var(--ui-ink)]">
                                        {{ formatMoney(withholdingTotal) }}
                                    </dd>
                                </div>
                            </dl>
                            <p
                                v-if="
                                    settlesOtherDocuments &&
                                    !hasSavedReceiptTotals
                                "
                                class="text-xs/5 text-[var(--ui-ink-3)]"
                            >
                                Guarde o recibo para calcular a repartição do
                                IVA e das retenções dos documentos de origem.
                            </p>
                            <p
                                class="text-[0.71875rem]/5 text-[var(--ui-ink-3)]"
                            >
                                Os valores são recalculados ao guardar.
                            </p>
                        </section>
                        <section
                            class="paper-block flex flex-col gap-4 p-4 sm:p-5"
                            aria-labelledby="issue-title"
                        >
                            <div>
                                <h2
                                    id="issue-title"
                                    class="flex items-center gap-2 text-[0.9375rem] font-semibold tracking-[-0.015em] text-[var(--ui-ink)]"
                                >
                                    <ShieldCheck
                                        class="size-[1.125rem] text-[var(--ui-ink-2)]"
                                        aria-hidden="true"
                                    />
                                    Emissão fiscal
                                </h2>
                                <p
                                    class="mt-2 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                                >
                                    Ao emitir, a Facturac atribui o número,
                                    assina o documento e agenda o envio à AGT.
                                </p>
                            </div>
                            <div v-if="compatibleSeries.length > 0">
                                <label
                                    for="fiscal-series"
                                    class="block text-xs font-medium text-[var(--ui-ink-2)]"
                                >
                                    Série autorizada
                                </label>
                                <SelectInput
                                    id="fiscal-series"
                                    v-model="issueForm.series_public_id"
                                    class="mt-1.5"
                                    :options="seriesOptions"
                                />
                                <FormError
                                    :message="
                                        issueForm.errors.series_public_id ??
                                        issueForm.errors.revision
                                    "
                                />
                            </div>

                            <p
                                v-if="issueBlockReason"
                                class="rounded-xl bg-[var(--ui-gold-wash)] px-3.5 py-3 text-[0.8125rem]/5 text-[var(--ui-gold-ink)]"
                            >
                                {{ issueBlockReason }}
                            </p>

                            <Link
                                v-if="!guardrails.issuing_verified"
                                :href="security.url()"
                                class="inline-flex w-fit items-center gap-1.5 rounded text-xs font-semibold text-[var(--ui-gold-ink)] focus-ring hover:underline pointer-coarse:min-h-11"
                            >
                                <LockKeyhole
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Configurar a verificação em dois passos
                            </Link>
                            <Link
                                v-else-if="compatibleSeries.length === 0"
                                :href="
                                    agtConnection.url({
                                        query: {
                                            estabelecimento:
                                                form.establishment_public_id ||
                                                undefined,
                                        },
                                    })
                                "
                                class="inline-flex min-h-7 w-fit items-center gap-1.5 rounded text-xs font-semibold text-[var(--ui-gold-ink)] focus-ring hover:underline pointer-coarse:min-h-11"
                            >
                                <ShieldCheck
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Ver ligação e séries da AGT
                            </Link>

                            <DeviceApproval
                                v-if="
                                    selectedFiscalSeries?.device &&
                                    canReviewSavedDraft
                                "
                                purpose="simulation"
                                :expected-type="form.document_type"
                                :context="{
                                    company: recoveryScope,
                                    draft: document.public_id ?? '',
                                    revision: document.revision,
                                    series: issueForm.series_public_id,
                                }"
                            />
                            <AppButton
                                variant="gold"
                                :disabled="!canStartIssue"
                                :aria-busy="issueAfterSave && form.processing"
                                class="w-full max-sm:h-auto max-sm:min-h-11 max-sm:whitespace-normal"
                                @click="startIssue"
                            >
                                <Send class="size-4" aria-hidden="true" />
                                {{
                                    selectedFiscalSeries?.device
                                        ? 'Rever e aprovar no dispositivo'
                                        : 'Emitir e enviar à AGT'
                                }}
                            </AppButton>
                            <p
                                class="flex items-center justify-center gap-1.5 text-center text-[0.71875rem] text-[var(--ui-ink-3)]"
                            >
                                <LockKeyhole
                                    class="size-3"
                                    aria-hidden="true"
                                />
                                Depois de emitido, o documento não se apaga.
                            </p>
                        </section>
                    </div>
                </aside>
            </div>
        </form>

        <DeviceApproval
            ref="approvalDialog"
            :expected-type="form.document_type"
            purpose="issue"
            embedded
            :context="{
                company: recoveryScope,
                draft: document.public_id ?? '',
                revision: document.revision,
                series: issueForm.series_public_id,
            }"
            @complete="recovery.discard()"
        />
        <Teleport to="body">
            <TransitionRoot as="template" :show="issueDialogOpen">
                <Dialog class="relative z-50" @close="closeIssueDialog">
                    <TransitionChild
                        as="template"
                        enter="ease-out duration-200"
                        enter-from="opacity-0"
                        enter-to="opacity-100"
                        leave="ease-out duration-150"
                        leave-from="opacity-100"
                        leave-to="opacity-0"
                    >
                        <div
                            class="fixed inset-0 dialog-scrim transition-opacity"
                        />
                    </TransitionChild>

                    <div
                        class="fixed inset-0 z-10 overflow-y-auto overscroll-contain"
                    >
                        <div
                            class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-0"
                        >
                            <TransitionChild
                                as="template"
                                enter="ease-out duration-200"
                                enter-from="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                                enter-to="opacity-100 translate-y-0 sm:scale-100"
                                leave="ease-out duration-150"
                                leave-from="opacity-100 translate-y-0 sm:scale-100"
                                leave-to="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                            >
                                <DialogPanel
                                    class="relative w-full max-w-[36.5rem] dialog-panel p-6 text-left transition-[opacity,translate,scale] sm:p-7"
                                >
                                    <!--
                                        The irreversible step, shown as a before
                                        and after: what the document is now,
                                        what it becomes, and the facts that are
                                        fixed from here on.
                                    -->
                                    <form @submit.prevent="confirmIssue">
                                        <span
                                            class="inline-flex h-[1.625rem] items-center gap-1.5 rounded-full bg-accent-50 pr-2.5 pl-1 text-[0.78rem] font-semibold text-accent-800 ring-1 ring-accent-200 ring-inset dark:bg-accent-400/10 dark:text-accent-300 dark:ring-accent-400/20"
                                        >
                                            <span
                                                class="grid size-[1.125rem] place-items-center rounded-full bg-brand-950 dark:bg-zinc-100"
                                                aria-hidden="true"
                                            >
                                                <span
                                                    class="size-1.5 rounded-full bg-accent-400"
                                                />
                                            </span>
                                            Verificado antes de emitir
                                        </span>
                                        <DialogTitle
                                            as="h2"
                                            class="mt-4 text-[1.6875rem] leading-[1.12] font-normal tracking-[-0.025em] text-zinc-950 dark:text-white"
                                        >
                                            Emitir {{ issueDemonstrative }}
                                            {{
                                                documentTypeLabel.toLowerCase()
                                            }}?
                                        </DialogTitle>
                                        <p
                                            class="mt-2.5 text-[0.9rem]/6 text-zinc-600 dark:text-zinc-400"
                                        >
                                            {{ issueAddressee }} Depois de
                                            emitido, o documento já não pode ser
                                            alterado: uma correcção faz-se com
                                            uma nota de crédito. O servidor
                                            recalcula todos os valores antes de
                                            atribuir o número.
                                        </p>

                                        <div
                                            class="mt-5 grid gap-3 sm:grid-cols-2"
                                        >
                                            <div
                                                class="rounded-lg bg-[var(--ui-wash)] px-4 py-4"
                                            >
                                                <p
                                                    class="text-[0.8rem] text-zinc-600 dark:text-zinc-400"
                                                >
                                                    Agora · Rascunho
                                                </p>
                                                <p
                                                    class="mt-2.5 numeric text-[1.5rem] leading-none tracking-[-0.025em] text-zinc-950 dark:text-white"
                                                >
                                                    {{
                                                        formatMoney(
                                                            totals.gross,
                                                        )
                                                    }}
                                                </p>
                                                <span
                                                    class="mt-3 inline-flex rounded-full bg-zinc-200/80 px-2 py-0.5 text-xs font-semibold text-zinc-700 dark:bg-white/10 dark:text-zinc-300"
                                                    >Pode alterar</span
                                                >
                                            </div>
                                            <div
                                                class="rounded-[1.125rem] bg-accent-50 px-4 py-4 ring-[1.5px] ring-accent-400 ring-inset dark:bg-accent-400/[0.07]"
                                            >
                                                <p
                                                    class="text-[0.8rem] text-zinc-600 dark:text-zinc-400"
                                                >
                                                    Depois · Emitido
                                                </p>
                                                <p
                                                    class="mt-2.5 truncate font-mono text-[1.3rem] leading-none tracking-[-0.01em] text-zinc-950 dark:text-white"
                                                >
                                                    {{
                                                        nextDocumentNumber ??
                                                        '—'
                                                    }}
                                                </p>
                                                <span
                                                    class="mt-3 inline-flex rounded-md bg-[var(--ui-positive-wash)] px-2 py-0.5 text-xs font-semibold text-[var(--ui-positive)]"
                                                    >Assinado e enviado à
                                                    AGT</span
                                                >
                                            </div>
                                        </div>

                                        <dl class="mt-3.5">
                                            <div
                                                v-for="fact in issueFacts"
                                                :key="fact.label"
                                                class="flex min-h-[2.875rem] items-center justify-between gap-5 border-b border-zinc-900/[0.07] py-2 text-[0.85rem]"
                                            >
                                                <dt
                                                    class="text-zinc-500 dark:text-zinc-400"
                                                >
                                                    {{ fact.label }}
                                                </dt>
                                                <dd
                                                    class="text-right font-medium text-zinc-950 dark:text-white"
                                                    :class="{
                                                        numeric: fact.numeric,
                                                    }"
                                                >
                                                    {{ fact.value }}
                                                </dd>
                                            </div>
                                        </dl>

                                        <p
                                            class="mt-4 flex items-center gap-2.5 rounded-lg bg-[var(--ui-wash)] px-3.5 py-2.5 text-[0.78rem] text-zinc-600 dark:text-zinc-400"
                                        >
                                            <ShieldCheck
                                                class="size-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                            Fica no histórico com o seu nome, a
                                            hora e a assinatura do documento.
                                        </p>

                                        <FormField
                                            v-if="
                                                !guardrails.password_confirmed
                                            "
                                            label="A sua palavra-passe"
                                            for="issue-password"
                                            error-id="issue-password-error"
                                            :error="issueForm.errors.password"
                                            class="mt-4"
                                            #default="{ validation }"
                                        >
                                            <input
                                                v-bind="validation"
                                                id="issue-password"
                                                v-model="issueForm.password"
                                                type="password"
                                                name="password"
                                                autocomplete="current-password"
                                                required
                                                autofocus
                                                class="block form-input"
                                            />
                                        </FormField>

                                        <div
                                            v-if="
                                                issueForm.errors
                                                    .series_public_id ||
                                                issueForm.errors.revision
                                            "
                                            class="mt-4 rounded-[0.875rem] bg-rose-50 p-3 text-sm text-rose-700 ring-1 ring-rose-200 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20"
                                            role="alert"
                                        >
                                            {{
                                                issueForm.errors
                                                    .series_public_id ??
                                                issueForm.errors.revision
                                            }}
                                        </div>

                                        <div
                                            class="mt-5 flex flex-col-reverse gap-2.5 sm:flex-row sm:items-center"
                                        >
                                            <AppButton
                                                variant="outline"
                                                :disabled="issueForm.processing"
                                                @click="closeIssueDialog"
                                            >
                                                Voltar e rever
                                            </AppButton>
                                            <span
                                                class="hidden flex-1 sm:block"
                                            />
                                            <AppButton
                                                variant="ink"
                                                type="submit"
                                                :aria-busy="
                                                    issueForm.processing
                                                "
                                                :disabled="issueForm.processing"
                                            >
                                                <LoaderCircle
                                                    v-if="issueForm.processing"
                                                    class="size-4 animate-spin"
                                                    aria-hidden="true"
                                                />
                                                <Check
                                                    v-else
                                                    class="size-4"
                                                    aria-hidden="true"
                                                />
                                                Confirmar emissão
                                            </AppButton>
                                        </div>
                                    </form>
                                </DialogPanel>
                            </TransitionChild>
                        </div>
                    </div>
                </Dialog>
            </TransitionRoot>
        </Teleport>
    </AppLayout>
</template>

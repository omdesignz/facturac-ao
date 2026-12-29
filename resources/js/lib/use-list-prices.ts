import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { confirmAction } from '@/lib/confirm';
import {
    parseScaled,
    validAgreedPrice,
    maximumAgreedPrice,
} from '@/lib/decimal';
import { normalise } from '@/lib/typed-lines';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';
import { store as storePrices } from '@/routes/price-lists/prices';

export interface PriceRow {
    catalogue_item: string;
    code: string;
    name: string;
    unit_of_measure: string;
    list_price_minor: number;
    unit_price: string;
    note: string | null;
}

export function useListPrices(props: {
    selected: { public_id: string; rows: PriceRow[] } | null;
    canManage: boolean;
}) {
    const deltaFormatter = new Intl.NumberFormat('pt-AO', {
        maximumFractionDigits: 2,
    });
    const maximumChanges = 500;
    const changed = computed(() =>
        rows.value.filter((row) => {
            const next = draft.value[row.catalogue_item];

            if (next === '' || row.unit_price === '') {
                return next !== row.unit_price;
            }

            return parseScaled(next, 2) !== parseScaled(row.unit_price, 2);
        }),
    );
    const hasChanges = computed(() => changed.value.length > 0);
    const rows = computed(() => props.selected?.rows ?? []);
    const query = ref('');
    const discountOpen = ref(false);
    const draft = ref<Record<string, string>>({});
    const bulkDiscount = ref('');
    const undo = ref<Record<string, string> | null>(null);
    const searchTerms = computed(() =>
        normalise(query.value).split(' ').filter(Boolean),
    );
    const pageSize = 50;
    const shown = ref(pageSize);
    const pricesTable = ref<HTMLTableElement | null>(null);
    watch(query, () => {
        shown.value = pageSize;
    });
    const matches = computed(() => {
        const terms = searchTerms.value;

        if (!terms.length) {
            return rows.value;
        }

        return rows.value.filter((row) => {
            const label = normalise(row.code + ' ' + row.name);

            return terms.every((term) => label.includes(term));
        });
    });
    const visible = computed(() => matches.value.slice(0, shown.value));
    const changedIds = computed(
        () => new Set(changed.value.map((row) => row.catalogue_item)),
    );

    async function showFirstInvalid(): Promise<void> {
        const first = invalidRows.value[0];

        if (!first) {
            return;
        }

        query.value = '';
        await nextTick();
        shown.value = Math.max(pageSize, rows.value.indexOf(first) + 1);
        await nextTick();
        const input = pricesTable.value?.querySelector<HTMLInputElement>(
            'input[aria-invalid="true"]',
        );
        input?.focus({ preventScroll: true });
        input?.scrollIntoView({ block: 'center' });
    }
    const pricedCount = computed(
        () =>
            rows.value.filter(
                (row) =>
                    draft.value[row.catalogue_item] !== '' &&
                    !invalidPrice(row),
            ).length,
    );

    function resetDraft(): void {
        draft.value = Object.fromEntries(
            rows.value.map((row) => [row.catalogue_item, row.unit_price]),
        );
        bulkDiscount.value = '';
        discountOpen.value = false;
        undo.value = null;
        pricesForm.clearErrors();
    }

    function invalidPrice(row: PriceRow): boolean {
        const value = draft.value[row.catalogue_item];

        return value !== '' && !validAgreedPrice(value);
    }

    function editPrice(id: string, value: string): void {
        draft.value[id] = value;

        if (undo.value && id in undo.value) {
            delete undo.value[id];

            if (!Object.keys(undo.value).length) {
                undo.value = null;
            }
        }

        if (pricesForm.hasErrors) {
            pricesForm.clearErrors();
        }
    }
    const invalidRows = computed(() => changed.value.filter(invalidPrice));
    const overLimit = computed(() => changed.value.length > maximumChanges);

    interface PricePayload {
        catalogue_item: string;
        unit_price: string;
        note: string | null;
    }

    const pricesForm = useForm({ prices: [] as PricePayload[] });
    watch(() => props.selected?.public_id, resetDraft, { immediate: true });
    const markOwnVisit = useUnsavedChanges(
        () => hasChanges.value,
        () => pricesForm.processing,
    );
    const canSave = computed(
        () =>
            props.canManage &&
            hasChanges.value &&
            !pricesForm.processing &&
            !invalidRows.value.length &&
            !overLimit.value,
    );

    function payload(): PricePayload[] {
        return changed.value.map((row) => ({
            catalogue_item: row.catalogue_item,
            unit_price: draft.value[row.catalogue_item],
            note: row.note,
        }));
    }

    function savePrices(): void {
        if (!props.selected || !canSave.value) {
            return;
        }

        pricesForm.prices = payload();
        pricesForm.post(
            storePrices.url({ priceList: props.selected.public_id }),
            {
                preserveScroll: true,
                onBefore: markOwnVisit,
                onSuccess: resetDraft,
            },
        );
    }

    function difference(row: PriceRow): string {
        const price = parseScaled(draft.value[row.catalogue_item], 2);

        if (
            price === null ||
            price > maximumAgreedPrice ||
            !row.list_price_minor
        ) {
            return '';
        }

        const delta = Number(price) - row.list_price_minor;

        if (delta === 0) {
            return 'Igual';
        }

        const percent = (Math.abs(delta) * 100) / row.list_price_minor;

        return (
            (delta > 0 ? '+' : '−') +
            (percent < 0.01 ? '<0,01' : deltaFormatter.format(percent)) +
            '%'
        );
    }
    const discount = computed(() => {
        const rate = parseScaled(bulkDiscount.value, 2);

        return rate !== null && rate > 0n && rate < 10000n ? rate : null;
    });
    const bulkCount = computed(
        () => new Set([...changed.value, ...visible.value]).size,
    );
    const canApply = computed(
        () =>
            props.canManage &&
            !pricesForm.processing &&
            discount.value !== null &&
            visible.value.length > 0 &&
            bulkCount.value <= maximumChanges,
    );

    function applyBulkDiscount(): void {
        const rate = discount.value;

        if (!canApply.value || rate === null) {
            return;
        }

        const before: Record<string, string> = {};

        for (const row of visible.value) {
            const id = row.catalogue_item;
            // Apply the discount to the catalogue and round half a cêntimo up once.
            const minor =
                (BigInt(row.list_price_minor) * (10000n - rate) + 5000n) /
                10000n;

            if (parseScaled(draft.value[id], 2) === minor) {
                continue;
            }

            before[id] = draft.value[id];
            draft.value[id] =
                String(minor / 100n) +
                '.' +
                String(minor % 100n).padStart(2, '0');
        }

        if (Object.keys(before).length) {
            undo.value = before;
            bulkDiscount.value = '';
            discountOpen.value = false;
        }

        pricesForm.clearErrors();
    }

    function undoDiscount(): void {
        if (!undo.value) {
            return;
        }

        Object.assign(draft.value, undo.value);
        undo.value = null;
        pricesForm.clearErrors();
    }

    async function confirmReset(): Promise<void> {
        if (
            await confirmAction({
                title: 'Repor os preços guardados?',
                message: 'As alterações nesta tabela serão descartadas.',
                confirmLabel: 'Repor preços',
                cancelLabel: 'Continuar a editar',
                tone: 'danger',
            })
        ) {
            resetDraft();
        }
    }

    return {
        pricesForm,
        changed,
        changedIds,
        hasChanges,
        draft,
        editPrice,
        matches,
        pageSize,
        shown,
        pricesTable,
        visible,
        pricedCount,
        query,
        bulkDiscount,
        discountOpen,
        discount,
        canApply,
        bulkCount,
        applyBulkDiscount,
        maximumChanges,
        undo,
        undoDiscount,
        invalidPrice,
        invalidRows,
        showFirstInvalid,
        difference,
        overLimit,
        canSave,
        savePrices,
        confirmReset,
    };
}

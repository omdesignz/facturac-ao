import type { InertiaForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { createConfirmScope } from '@/lib/confirm';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';

/**
 * Inertia makes a successful submission the next reset default. Each opening
 * here gets its own baseline so a new record can never inherit a saved one.
 */
export function useRecordDialog<T extends object>(
    form: InertiaForm<T>,
    fresh: () => T,
) {
    const dialogOpen = ref(false);
    const confirmation = createConfirmScope();
    const markSave = useUnsavedChanges(
        () => dialogOpen.value && form.isDirty,
        () => form.processing,
        confirmation.confirmAction,
    );

    function openRecord(values: T = fresh()): void {
        Object.assign(form, values);
        form.defaults();
        form.clearErrors();
        dialogOpen.value = true;
    }

    async function closeDialog(): Promise<void> {
        if (form.processing || confirmation.pending.value) {
            return;
        }

        if (
            form.isDirty &&
            !(await confirmation.confirmAction({
                title: 'Descartar alterações?',
                message:
                    'Se fechar agora, perde as alterações que ainda não guardou.',
                confirmLabel: 'Descartar alterações',
                cancelLabel: 'Continuar a editar',
                tone: 'danger',
            }))
        ) {
            return;
        }

        dialogOpen.value = false;
    }

    return { dialogOpen, confirmation, openRecord, closeDialog, markSave };
}

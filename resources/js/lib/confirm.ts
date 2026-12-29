import { readonly, ref } from 'vue';

export interface ConfirmRequest {
    title: string;
    message: string;
    /** Names the action rather than saying "OK" — the button says what it does. */
    confirmLabel: string;
    cancelLabel?: string;
    /** `danger` for anything that destroys or leaves the building. */
    tone?: 'danger' | 'neutral';
}

interface PendingConfirm extends ConfirmRequest {
    resolve: (confirmed: boolean) => void;
}

/**
 * A confirmation above an open dialog has to live in its focus stack.
 * Each host owns its own answer so a nested action cannot close its parent.
 */
export function createConfirmScope() {
    const pending = ref<PendingConfirm | null>(null);

    function answer(confirmed: boolean): void {
        const request = pending.value;
        pending.value = null;
        request?.resolve(confirmed);
    }

    function confirmAction(request: ConfirmRequest): Promise<boolean> {
        answer(false);

        return new Promise<boolean>((resolve) => {
            pending.value = { ...request, resolve };
        });
    }

    return { pending: readonly(pending), answer, confirmAction };
}

export type ConfirmScope = ReturnType<typeof createConfirmScope>;

const layoutScope = createConfirmScope();

export const confirmAction = layoutScope.confirmAction;

export function usePendingConfirm() {
    return layoutScope;
}

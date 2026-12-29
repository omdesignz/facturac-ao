import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import { confirmAction as confirmInLayout } from '@/lib/confirm';

/** A save, a same-page refresh and a speculative prefetch never abandon the draft. */
export function useUnsavedChanges(
    isDirty: () => boolean,
    isSaving: () => boolean,
    confirmAction = confirmInLayout,
) {
    const ownVisits = new WeakSet<object>();
    let removeGuard: (() => void) | undefined;

    function markOwnVisit(visit: object) {
        ownVisits.add(visit);
    }
    function warnBeforeUnload(event: BeforeUnloadEvent) {
        if (!isDirty() || isSaving()) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    }
    onMounted(() => {
        window.addEventListener('beforeunload', warnBeforeUnload);
        removeGuard = router.on('before', ({ detail: { visit } }) => {
            if (
                ownVisits.has(visit) ||
                visit.prefetch ||
                visit.async ||
                visit.preserveState === true ||
                !isDirty() ||
                isSaving()
            ) {
                return;
            }

            if (
                visit.url.pathname === window.location.pathname &&
                (visit.only.length > 0 || visit.except.length > 0)
            ) {
                return;
            }

            // Inertia needs a synchronous veto. Only resume a confirmed visit in this editor.
            void confirmAction({
                title: 'Sair sem guardar?',
                message:
                    'As alterações ainda não foram guardadas. Se sair, pode perder o que escreveu.',
                confirmLabel: 'Sair sem guardar',
                cancelLabel: 'Continuar a editar',
                tone: 'danger',
            }).then((leave) => {
                if (leave && removeGuard && !isSaving()) {
                    router.visit(visit.url, {
                        ...visit,
                        onBefore: markOwnVisit,
                    });
                }
            });

            return false;
        });
    });
    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', warnBeforeUnload);
        removeGuard?.();
        removeGuard = undefined;
    });

    return markOwnVisit;
}

import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, watch } from 'vue';
import type { Ref } from 'vue';

/** A pending search must not replace a newer filter or a visit to a different register. */
export function useRegisterSearch(term: Ref<string>, search: () => void) {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stop: (() => void) | undefined;
    const cancel = () => clearTimeout(timer);
    watch(term, () => {
        cancel();
        timer = setTimeout(search, 280);
    });
    onMounted(() => {
        stop = router.on('before', ({ detail }) => {
            if (!detail.visit.prefetch && !detail.visit.async) {
                cancel();
            }
        });
    });
    onBeforeUnmount(() => {
        cancel();
        stop?.();
    });

    return cancel;
}

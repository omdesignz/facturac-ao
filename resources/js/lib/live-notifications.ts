import { onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';
import { createArrivalDetector } from '@/lib/notification-arrivals';
import { recent } from '@/routes/notifications';
import type {
    NotificationEntry,
    NotificationState,
} from '@/types/notification';

// Only used after mounting. Nothing about a message goes into browser storage.
const arrivals = createArrivalDetector();
const interval = 15_000;

export function useLiveNotifications(
    context: () => string | null,
    shared: () => NotificationState | null,
    refreshList: () => void,
) {
    const notifications = shallowRef(shared());
    const pending = shallowRef<NotificationEntry[]>([]);
    let timer: number | undefined;
    let request: AbortController | null = null;
    let etag: string | null = null;
    let stopped = false;
    let delay = interval;

    function dismiss() {
        pending.value = pending.value.slice(1);
    }

    function accept(feed: NotificationState | null) {
        const entries = feed?.recent ?? [];
        const added = arrivals(context(), entries);
        notifications.value = feed;
        pending.value = [
            ...pending.value.filter((item) =>
                entries.some((entry) => entry.id === item.id && !entry.read),
            ),
            ...added,
        ];
    }

    function cancel() {
        window.clearTimeout(timer);
        request?.abort();
        request = null;
    }

    function active() {
        return !stopped && !document.hidden && navigator.onLine && !!context();
    }

    function schedule() {
        if (active()) {
            timer = window.setTimeout(check, delay);
        }
    }

    // A standalone read keeps form errors, drafts, scroll position and
    // sensitive approval screens intact. Only the notification list reloads.
    async function check() {
        const scope = context();

        if (!scope || !active() || request) {
            return;
        }

        const controller = new AbortController();
        request = controller;
        const timeout = window.setTimeout(() => controller.abort(), 10_000);

        try {
            const response = await fetch(recent.url(), {
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'manual',
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Facturac-Context': scope,
                    ...(etag ? { 'If-None-Match': etag } : {}),
                },
            });

            if (request !== controller || scope !== context()) {
                return;
            }

            if ([0, 401, 403, 409, 419].includes(response.status)) {
                stopped = true;
                pending.value = [];

                return;
            }

            if (response.status === 304) {
                delay = interval;

                return;
            }

            if (!response.ok) {
                throw new Error('Notification refresh failed');
            }

            const data: NotificationState = await response.json();

            if (request !== controller || scope !== context() || !active()) {
                return;
            }

            const previous = notifications.value;
            const changed =
                previous?.unread !== data.unread ||
                previous.recent.length !== data.recent.length ||
                data.recent.some(
                    (entry, index) =>
                        entry.id !== previous.recent[index]?.id ||
                        entry.read !== previous.recent[index]?.read,
                );
            etag = response.headers.get('ETag');
            delay = interval;
            accept(data);

            if (changed) {
                refreshList();
            }
        } catch {
            if (request === controller) {
                delay = Math.min(delay * 2, 120_000);
            }
        } finally {
            window.clearTimeout(timeout);

            if (request === controller) {
                request = null;
                schedule();
            }
        }
    }

    function visibilityChanged() {
        cancel();

        if (active()) {
            void check();
        } else {
            pending.value = [];
        }
    }

    onMounted(() => {
        watch(
            [context, shared],
            ([scope, feed], [previous]) => {
                cancel();

                if (scope !== previous) {
                    pending.value = [];
                    stopped = false;
                }

                etag = null;
                delay = interval;
                accept(feed);
                schedule();
            },
            { immediate: true },
        );

        document.addEventListener('visibilitychange', visibilityChanged);
        window.addEventListener('online', visibilityChanged);
        window.addEventListener('offline', visibilityChanged);
    });

    onBeforeUnmount(() => {
        cancel();
        document.removeEventListener('visibilitychange', visibilityChanged);
        window.removeEventListener('online', visibilityChanged);
        window.removeEventListener('offline', visibilityChanged);
    });

    return { notifications, pending, dismiss };
}

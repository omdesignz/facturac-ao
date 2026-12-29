import { index } from '@/routes/customer-portal';

let pending = '';

/** Consume the fragment before Inertia records the initial URL in history. */
export function capturePortalLink(
    location: Pick<Location, 'pathname' | 'hash'>,
    history: Pick<History, 'replaceState'>,
): void {
    if (location.pathname !== index.url() || !location.hash) {
        return;
    }

    const fragment = location.hash.slice(1);
    history.replaceState(null, '', location.pathname);
    pending = /^[a-f0-9]{64}$/.test(fragment) ? fragment : '';
}

export function takePortalLink(): string {
    const value = pending;
    pending = '';

    return value;
}

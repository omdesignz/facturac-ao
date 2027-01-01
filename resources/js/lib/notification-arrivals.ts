import type { NotificationEntry } from '@/types/notification';

/**
 * Keep only the IDs at the latest server timestamp. The bell may be remounted,
 * go back in history, or reveal older rows after someone clears read notices.
 */
export function createArrivalDetector() {
    let owner: string | null = null;
    let latest = 0;
    const seen = new Set<string>();

    return (scope: string | null, recent: NotificationEntry[]) => {
        const initial = scope !== owner;

        if (initial) {
            owner = scope;
            latest = 0;
            seen.clear();
        }

        const incoming: NotificationEntry[] = [];

        for (const entry of [...recent].reverse()) {
            const time = Date.parse(entry.created_at ?? '');

            if (!scope || !Number.isFinite(time) || time < latest) {
                continue;
            }

            if (time > latest) {
                latest = time;
                seen.clear();
            }

            if (!initial && !entry.read && !seen.has(entry.id)) {
                incoming.push(entry);
            }

            seen.add(entry.id);
        }

        return incoming;
    };
}

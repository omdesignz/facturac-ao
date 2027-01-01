/**
 * What the screen shows while the server confirms a low-risk action; Inertia
 * puts the old props back if it does not. Nothing fiscal belongs here: issuing,
 * cancelling or sending must only ever show what the server has confirmed.
 */

interface Listed<T> {
    data: T[];
}

/** The record shown as deactivated in a paginated list. */
export function withRecordInactive<
    T extends { public_id: string; is_active: boolean },
    L extends Listed<T>,
>(list: L, publicId: string): L {
    return {
        ...list,
        data: list.data.map((record) =>
            record.public_id === publicId
                ? { ...record, is_active: false }
                : record,
        ),
    };
}

interface NotificationLists {
    unread?: number;
    recent?: { read: boolean }[];
    data?: { read: boolean }[];
}

/** The bell and the centre can show different slices of the same feed. */
export function withEveryNotificationRead<L extends NotificationLists>(
    list: L,
): L {
    const read = (item: { read: boolean }) => ({ ...item, read: true });

    return {
        ...list,
        ...('unread' in list && { unread: 0 }),
        ...(list.recent && { recent: list.recent.map(read) }),
        ...(list.data && { data: list.data.map(read) }),
    };
}

/** The read notifications taken off the list. */
export function withoutReadNotifications<L extends NotificationLists>(
    list: L,
): L {
    const unread = (item: { read: boolean }) => !item.read;

    return {
        ...list,
        ...(list.recent && { recent: list.recent.filter(unread) }),
        ...(list.data && { data: list.data.filter(unread) }),
    };
}

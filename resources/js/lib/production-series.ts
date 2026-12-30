import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

export interface ProductionSeries {
    public_id: string;
    code: string;
    type: string;
    year: number;
    establishment: string;
    site: string;
    status:
        | 'available'
        | 'past'
        | 'future'
        | 'inactive'
        | 'closed'
        | 'exhausted'
        | 'unconfirmed';
    label: string;
}

// Other tabs only learn that their list is stale. Each page rechecks its own permissions.
function companyChannel(company: string) {
    try {
        return company && typeof BroadcastChannel !== 'undefined'
            ? new BroadcastChannel('facturac:series:' + company)
            : null;
    } catch {
        return null;
    }
}

export function announceSeries(company: string) {
    const channel = companyChannel(company);
    channel?.postMessage('refresh');
    channel?.close();
}

export function useSeriesRefresh(company: string, only: string[]) {
    let channel: BroadcastChannel | null = null;
    onMounted(() => {
        channel = companyChannel(company);

        if (channel) {
            channel.onmessage = ({ data }) => {
                if (data === 'refresh') {
                    router.flushAll();
                    router.reload({ only });
                }
            };
        }
    });
    onBeforeUnmount(() => channel?.close());
}

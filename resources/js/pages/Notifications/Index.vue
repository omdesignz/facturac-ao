<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Bell,
    BellOff,
    CircleAlert,
    CircleCheck,
    Info,
    TriangleAlert,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import type { Component } from 'vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import FlashBanner from '@/components/FlashBanner.vue';
import PageHeader from '@/components/PageHeader.vue';
import SelectInput from '@/components/SelectInput.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { confirmAction } from '@/lib/confirm';
import { addDaysToIsoDate, localIsoDate } from '@/lib/dates';
import {
    withEveryNotificationRead,
    withoutReadNotifications,
} from '@/lib/optimistic';
import {
    clearRead,
    index as notificationsIndex,
    read as markRead,
    readAll,
} from '@/routes/notifications';
import { security as editSecurity } from '@/routes/settings';
import type { NotificationEntry } from '@/types/notification';
import type { SelectOption } from '@/types/select';

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface NotificationsPageProps {
    notifications: {
        data: NotificationEntry[];
        links: PaginationLink[];
        total: number;
        from: number | null;
        to: number | null;
    };
    filters: { estado: string; tema: string };
    topics: { value: string; label: string }[];
    unread: number;
}

const props = defineProps<NotificationsPageProps>();

const topicFilter = ref(props.filters.tema);

const topicOptions = computed<SelectOption[]>(() => [
    { value: '', label: 'Todos os temas' },
    ...props.topics,
]);

watch(topicFilter, (value) => {
    router.get(
        notificationsIndex.url(),
        {
            tema: value || undefined,
            estado:
                props.filters.estado === 'nao-lidas' ? 'nao-lidas' : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
});

function showState(estado: 'todas' | 'nao-lidas'): void {
    router.get(
        notificationsIndex.url(),
        {
            estado: estado === 'nao-lidas' ? 'nao-lidas' : undefined,
            tema: topicFilter.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function open(entry: NotificationEntry): void {
    router.post(markRead.url({ notification: entry.id }));
}

function markAll(): void {
    router
        .optimistic<NotificationsPageProps>((pageProps) => ({
            notifications: withEveryNotificationRead(pageProps.notifications),
            unread: 0,
        }))
        .post(readAll.url(), {}, { preserveScroll: true });
}

async function clear(): Promise<void> {
    const confirmed = await confirmAction({
        title: 'Remover as notificações já lidas?',
        message: 'As que ainda não leu ficam onde estão.',
        confirmLabel: 'Limpar lidas',
    });

    if (!confirmed) {
        return;
    }

    router
        .optimistic<NotificationsPageProps>((pageProps) => ({
            notifications: withoutReadNotifications(pageProps.notifications),
        }))
        .delete(clearRead.url(), { preserveScroll: true });
}

/** Only a problem or good news carries a colour; the rest is ink. */
const toneInk: Record<string, string> = {
    critical: 'text-[var(--ui-critical)]',
    warning: 'text-[var(--ui-warning)]',
    success: 'text-[var(--ui-positive)]',
    neutral: 'text-[var(--ui-ink-3)]',
};

const toneIcon: Record<string, Component> = {
    critical: CircleAlert,
    warning: TriangleAlert,
    success: CircleCheck,
    neutral: Info,
};

const timeFormatter = new Intl.DateTimeFormat('pt-PT', { timeStyle: 'short' });
const dayFormatter = new Intl.DateTimeFormat('pt-PT', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
});

function formatTime(value: string | null): string {
    return value ? timeFormatter.format(new Date(value)) : '';
}

function dayLabel(key: string): string {
    const today = localIsoDate();

    if (key === today) {
        return 'Hoje';
    }

    if (key === addDaysToIsoDate(today, -1)) {
        return 'Ontem';
    }

    const label = dayFormatter.format(new Date(`${key}T12:00:00`));

    return label.charAt(0).toUpperCase() + label.slice(1);
}

/** The page of notifications, one group for each day, newest first. */
const days = computed(() => {
    const groups = new Map<string, NotificationEntry[]>();

    for (const entry of props.notifications.data) {
        const key = entry.created_at
            ? localIsoDate(new Date(entry.created_at))
            : 'sem-data';
        groups.set(key, [...(groups.get(key) ?? []), entry]);
    }

    return [...groups].map(([key, entries]) => ({
        key,
        label: key === 'sem-data' ? 'Sem data' : dayLabel(key),
        entries,
    }));
});

/** Laravel emits &laquo;/&raquo; entities for the previous and next links. */
function decodeEntities(label: string): string {
    return label
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&nbsp;/g, ' ')
        .trim();
}
</script>

<template>
    <AppLayout>
        <Head title="Notificações" />

        <div class="px-4 pt-6 pb-10 sm:px-6">
            <div class="mx-auto max-w-3xl space-y-5">
                <FlashBanner />

                <PageHeader
                    eyebrow="O que aconteceu"
                    title="Notificações"
                    description="O que aconteceu nesta empresa e na sua conta."
                >
                    <template #actions>
                        <AppButton
                            v-if="unread > 0"
                            variant="outline"
                            size="sm"
                            @click="markAll"
                        >
                            Marcar todas como lidas
                        </AppButton>
                        <AppButton variant="quiet" size="sm" @click="clear">
                            Limpar lidas
                        </AppButton>
                    </template>
                </PageHeader>

                <div
                    class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-[var(--ui-line)] pb-2"
                >
                    <div
                        class="flex flex-1 items-center gap-0.5"
                        role="group"
                        aria-label="Filtrar por estado"
                    >
                        <button
                            v-for="option in [
                                { value: 'todas', label: 'Todas', count: 0 },
                                {
                                    value: 'nao-lidas',
                                    label: 'Por ler',
                                    count: unread,
                                },
                            ]"
                            :key="option.value"
                            type="button"
                            class="inline-flex h-[1.625rem] items-center gap-1.5 rounded-md px-2 text-[0.78125rem] focus-ring transition-colors pointer-coarse:h-9"
                            :class="
                                filters.estado === option.value
                                    ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                                    : 'font-medium text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)] hover:text-[var(--ui-ink)]'
                            "
                            :aria-pressed="filters.estado === option.value"
                            @click="
                                showState(option.value as 'todas' | 'nao-lidas')
                            "
                        >
                            {{ option.label }}
                            <span
                                v-if="option.count > 0"
                                class="numeric font-normal text-[var(--ui-ink-3)]"
                                >{{ option.count }}</span
                            >
                        </button>
                    </div>

                    <SelectInput
                        v-model="topicFilter"
                        :options="topicOptions"
                        placeholder="Todos os temas"
                        aria-label="Tema"
                        class="w-44 sm:w-56"
                    />
                </div>

                <EmptyState
                    v-if="notifications.data.length === 0"
                    :icon="BellOff"
                    :title="
                        filters.estado === 'nao-lidas'
                            ? 'Nada por ler'
                            : 'Ainda não há notificações'
                    "
                    description="Avisamos quando a AGT responder a um documento, quando uma factura vencer, quando um orçamento for aceite e quando uma avença gerar o documento do período."
                />

                <div v-else class="space-y-6">
                    <section
                        v-for="day in days"
                        :key="day.key"
                        :aria-labelledby="`day-${day.key}`"
                    >
                        <h2
                            :id="`day-${day.key}`"
                            class="px-1 pb-2 text-xs font-medium text-[var(--ui-ink-3)]"
                        >
                            {{ day.label }}
                        </h2>
                        <ul
                            class="divide-y divide-[var(--ui-line)] overflow-hidden rounded-xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)]"
                        >
                            <li v-for="entry in day.entries" :key="entry.id">
                                <button
                                    type="button"
                                    class="flex w-full gap-3 px-4 py-3 text-left focus-ring transition-colors hover:bg-[var(--ui-wash)] sm:px-5"
                                    @click="open(entry)"
                                >
                                    <component
                                        :is="toneIcon[entry.tone] ?? Bell"
                                        class="mt-0.5 size-4 shrink-0"
                                        :class="
                                            toneInk[entry.tone] ??
                                            toneInk.neutral
                                        "
                                        aria-hidden="true"
                                    />

                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-baseline gap-3">
                                            <span
                                                class="min-w-0 flex-1 text-[0.8125rem] text-[var(--ui-ink)]"
                                                :class="
                                                    entry.read
                                                        ? 'font-medium'
                                                        : 'font-semibold'
                                                "
                                                ><span
                                                    v-if="!entry.read"
                                                    class="sr-only"
                                                    >Por ler. </span
                                                >{{ entry.title }}</span
                                            >
                                            <span
                                                class="shrink-0 numeric text-xs text-[var(--ui-ink-3)]"
                                                >{{
                                                    formatTime(entry.created_at)
                                                }}</span
                                            >
                                        </span>
                                        <span
                                            class="mt-0.5 block text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                                            >{{ entry.body }}</span
                                        >
                                    </span>
                                    <span
                                        class="mt-1.5 size-1.5 shrink-0 rounded-full"
                                        :class="
                                            entry.read ? '' : 'bg-accent-400'
                                        "
                                        aria-hidden="true"
                                    />
                                </button>
                            </li>
                        </ul>
                    </section>

                    <p class="px-1 text-xs text-[var(--ui-ink-3)]">
                        Escolha o que quer receber em
                        <Link
                            :href="`${editSecurity.url()}#notificacoes`"
                            class="font-medium text-[var(--ui-ink-2)] underline decoration-[var(--ui-line-strong)] underline-offset-2 focus-ring hover:text-[var(--ui-ink)]"
                            >Conta e segurança</Link
                        >.
                    </p>
                </div>

                <div
                    v-if="notifications.links.length > 3"
                    class="flex flex-wrap items-center justify-between gap-3"
                >
                    <p class="text-xs text-[var(--ui-ink-3)]">
                        {{ notifications.from }}–{{ notifications.to }} de
                        {{ notifications.total }}
                    </p>
                    <div class="flex flex-wrap gap-1">
                        <Link
                            v-for="link in notifications.links"
                            :key="link.label"
                            :href="link.url ?? '#'"
                            :class="[
                                'rounded-lg px-3 py-1.5 text-sm focus-ring transition',
                                link.active
                                    ? 'bg-[var(--ui-well)] font-semibold text-[var(--ui-ink)]'
                                    : 'text-[var(--ui-ink-2)] hover:bg-[var(--ui-wash)]',
                                link.url === null
                                    ? 'pointer-events-none opacity-40'
                                    : '',
                            ]"
                            preserve-scroll
                            >{{ decodeEntities(link.label) }}</Link
                        >
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

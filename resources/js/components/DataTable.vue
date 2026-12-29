<script setup lang="ts">
defineProps<{
    /** Named for a screen reader only. */
    caption?: string;
    /** A minimum width, for a table that scrolls rather than squeezes. */
    tableClass?: string;
    /** Lets `InfiniteScroll` find the rows it appends to. */
    bodyId?: string;
    /** The register's inset surface, sharing the heading's outer gutters. */
    edge?: boolean;
    /** A row's primary action doubles as its keyboard target. */
    interactive?: boolean;
}>();

/** Safari does not reliably contain absolute pseudo-elements on table rows. */
function activateRow(event: MouseEvent) {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        !(event.target instanceof Element) ||
        event.target.closest(
            'button, a, input, label, textarea, select, [role=button], [role=menuitem], [data-row-actions]',
        ) ||
        !window.getSelection()?.isCollapsed
    ) {
        return;
    }

    const target = event.target
        .closest('tr')
        ?.querySelector<HTMLElement>('[data-nav-row]');

    if (!target) {
        return;
    }

    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        if (target instanceof HTMLAnchorElement) {
            target.dispatchEvent(
                new MouseEvent('click', {
                    bubbles: true,
                    cancelable: true,
                    view: window,
                    ctrlKey: event.ctrlKey,
                    metaKey: event.metaKey,
                    shiftKey: event.shiftKey,
                    altKey: event.altKey,
                }),
            );
        }

        return;
    }

    target.click();
}
</script>

<template>
    <div
        class="overflow-x-auto overscroll-x-contain"
        :class="
            edge
                ? 'mx-4 mt-5 mb-4 rounded-2xl bg-[var(--surface-raised)] shadow-[var(--ui-card-shadow)] sm:mx-6 lg:mx-8'
                : ''
        "
    >
        <table
            class="data-table w-full text-left text-sm"
            :class="[tableClass, edge ? 'data-table-edge' : '']"
        >
            <caption v-if="caption" class="sr-only">
                {{
                    caption
                }}
            </caption>
            <thead>
                <tr
                    class="border-b border-zinc-900/[0.07] dark:border-white/10"
                >
                    <slot name="head" />
                </tr>
            </thead>
            <tbody
                :id="bodyId"
                :class="
                    interactive
                        ? '[&>tr]:cursor-pointer [&>tr:hover]:bg-[var(--ui-wash)]'
                        : ''
                "
                @click="interactive && activateRow($event)"
                class="divide-y divide-zinc-900/[0.06] dark:divide-white/10"
            >
                <slot />
            </tbody>
        </table>
    </div>
</template>

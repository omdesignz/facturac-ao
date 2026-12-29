<script setup lang="ts">
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue';
import { Archive, Ellipsis, Pencil, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useFloatingPanel } from '@/lib/floating-panel';

defineProps<{ name: string; active: boolean; remove?: boolean }>();
defineEmits<{ edit: []; deactivate: [] }>();

const anchor = ref<HTMLElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const { style } = useFloatingPanel({
    anchor,
    panel,
    open: computed(() => panel.value !== null),
    minWidth: 188,
    estimatedHeight: 105,
});
</script>

<template>
    <Menu v-slot="{ open }" as="div" class="flex justify-end" data-row-actions>
        <span ref="anchor" class="inline-flex">
            <MenuButton
                type="button"
                :aria-label="'Acções de ' + name"
                :class="[
                    'grid size-9 place-items-center rounded-[9px] text-[var(--ui-ink-2)] focus-ring transition-colors hover:bg-[var(--ui-well)] pointer-coarse:size-11',
                    open ? 'bg-[var(--ui-well)]' : '',
                ]"
            >
                <Ellipsis class="size-5" aria-hidden="true" />
            </MenuButton>
        </span>
        <Teleport v-if="open" to="body">
            <div ref="panel" :style="style" class="z-50">
                <MenuItems
                    static
                    class="space-y-0.5 menu-panel p-1.5 focus:outline-none"
                >
                    <MenuItem v-slot="{ active: focused }">
                        <button
                            type="button"
                            class="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-3 text-sm font-medium text-[var(--ui-ink)] pointer-coarse:min-h-11"
                            :class="{ 'bg-[var(--ui-wash)]': focused }"
                            @click="$emit('edit')"
                        >
                            <Pencil class="size-4" aria-hidden="true" />Editar
                        </button>
                    </MenuItem>
                    <MenuItem v-if="active" v-slot="{ active: focused }">
                        <button
                            type="button"
                            class="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-3 text-sm font-medium text-[var(--ui-critical)] pointer-coarse:min-h-11"
                            :class="{ 'bg-[var(--ui-critical-wash)]': focused }"
                            @click="$emit('deactivate')"
                        >
                            <component
                                :is="remove ? Trash2 : Archive"
                                class="size-4"
                                aria-hidden="true"
                            />{{ remove ? 'Remover' : 'Desactivar' }}
                        </button>
                    </MenuItem>
                </MenuItems>
            </div>
        </Teleport>
    </Menu>
</template>

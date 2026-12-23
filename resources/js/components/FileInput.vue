<script setup lang="ts">
import { FileUp } from '@lucide/vue';
import { computed, ref } from 'vue';

/**
 * The one file field: a real `<input type="file">` (so the keyboard, screen
 * readers and the form post all work as the browser built them) laid invisibly
 * over an outline button «Escolher ficheiro», with the chosen name beside it.
 * Name it with a `<label for>` on the page, or with `ariaLabel`.
 */
const props = withDefaults(
    defineProps<{
        id?: string;
        name?: string;
        accept?: string;
        multiple?: boolean;
        disabled?: boolean;
        required?: boolean;
        /** A large target a file can also be dropped on, with a hint in the slot. */
        zone?: boolean;
        /** Marks the field as failing validation. */
        invalid?: boolean;
        /** The id of the error or hint element that describes this field. */
        describedby?: string;
        ariaLabel?: string;
        label?: string;
        emptyLabel?: string;
    }>(),
    {
        id: undefined,
        name: undefined,
        accept: undefined,
        multiple: false,
        disabled: false,
        required: false,
        invalid: false,
        describedby: undefined,
        ariaLabel: undefined,
        label: 'Escolher ficheiro',
        emptyLabel: 'Nenhum ficheiro escolhido',
    },
);

const emit = defineEmits<{
    change: [event: Event];
}>();

const input = ref<HTMLInputElement | null>(null);
const names = ref<string[]>([]);

const summary = computed(() => {
    if (names.value.length === 0) {
        return props.emptyLabel;
    }

    return names.value.length === 1
        ? names.value[0]
        : `${names.value.length} ficheiros`;
});

function onChange(event: Event): void {
    const files = (event.target as HTMLInputElement).files;

    names.value = files ? Array.from(files, (file) => file.name) : [];
    emit('change', event);
}

/** Forget the chosen file, for a page that uploads at once and starts over. */
function reset(): void {
    if (input.value) {
        input.value.value = '';
    }

    names.value = [];
}

defineExpose({ input, reset });

const dragging = ref(false);
</script>

<template>
    <div
        :class="
            zone
                ? [
                      'relative grid min-h-40 place-items-center rounded-xl px-6 py-7 text-center transition-[background-color,box-shadow] duration-150 has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-accent-500',
                      dragging
                          ? 'bg-[var(--ui-gold-wash)] shadow-[inset_0_0_0_1.5px_var(--color-accent-400)]'
                          : 'bg-[var(--ui-head)] shadow-[inset_0_0_0_1px_var(--ui-line-strong)] hover:bg-[var(--ui-wash)]',
                  ]
                : 'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2'
        "
        @dragenter="dragging = true"
        @dragover="dragging = true"
        @dragleave="dragging = false"
        @drop="dragging = false"
    >
        <span
            :class="
                zone
                    ? 'flex max-w-full min-w-0 flex-col items-center gap-1.5'
                    : 'relative inline-flex'
            "
        >
            <input
                :id="id"
                ref="input"
                type="file"
                :name="name"
                :accept="accept"
                :multiple="multiple"
                :disabled="disabled"
                :required="required || undefined"
                :aria-label="ariaLabel"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedby"
                class="peer absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                @change="onChange"
            />
            <template v-if="zone">
                <FileUp
                    class="mb-1 size-5 text-[var(--ui-ink-3)]"
                    aria-hidden="true"
                />
                <span
                    class="max-w-full truncate text-sm font-medium text-[var(--ui-ink)]"
                    >{{
                        names.length > 0
                            ? summary
                            : dragging
                              ? 'Largue o ficheiro aqui'
                              : 'Arraste o ficheiro para aqui'
                    }}</span
                >
                <span class="text-[0.8125rem] text-[var(--ui-ink-2)]">{{
                    names.length > 0
                        ? 'Clique para escolher outro'
                        : 'ou clique para o escolher'
                }}</span>
                <span class="mt-1 text-xs text-[var(--ui-ink-3)]"
                    ><slot
                /></span>
            </template>
            <span
                v-else
                class="inline-flex h-9 items-center justify-center rounded-lg bg-white px-3.5 text-[0.8125rem] font-medium whitespace-nowrap text-zinc-900 shadow-[var(--ui-control-shadow)] transition peer-hover:bg-[var(--ui-wash)] peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-brand-600 peer-disabled:opacity-50 peer-aria-invalid:ring-2 peer-aria-invalid:ring-rose-500 dark:bg-transparent dark:text-zinc-200 dark:peer-hover:bg-white/5 dark:peer-focus-visible:outline-brand-300 dark:peer-aria-invalid:ring-rose-400 forced-colors:border forced-colors:border-[ButtonText] pointer-coarse:h-11"
                >{{ label }}</span
            >
        </span>
        <span
            v-if="!zone"
            class="min-w-0 truncate text-[0.8125rem] text-zinc-600 dark:text-zinc-400"
            :title="names.length === 1 ? summary : undefined"
            >{{ summary }}</span
        >
    </div>
</template>

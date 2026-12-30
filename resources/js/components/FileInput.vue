<script setup lang="ts">
import { FileCheck2, Upload } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { buttonClass } from '@/lib/button';

/** Preserve a file input for forms and assistive technology while sharing
 * the same selection and reset behaviour for a drop or a click. */
const props = withDefaults(
    defineProps<{
        id?: string;
        name?: string;
        accept?: string;
        capture?: 'user' | 'environment';
        pickerOnly?: boolean;
        multiple?: boolean;
        disabled?: boolean;
        required?: boolean;
        invalid?: boolean;
        describedby?: string;
        ariaLabel?: string;
        label?: string;
        emptyLabel?: string;
        dropzone?: boolean;
    }>(),
    {
        id: undefined,
        name: undefined,
        accept: undefined,
        capture: undefined,
        pickerOnly: false,
        multiple: false,
        disabled: false,
        required: false,
        invalid: false,
        describedby: undefined,
        ariaLabel: undefined,
        label: 'Escolher ficheiro',
        emptyLabel: 'Nenhum ficheiro escolhido',
        dropzone: false,
    },
);

const emit = defineEmits<{ change: [event: Event] }>();
const input = ref<HTMLInputElement | null>(null);
const names = ref<string[]>([]);
const hovering = ref(false);
const dropError = ref('');
const errorId = useId();
const summary = computed(() => {
    if (names.value.length === 0) {
        return props.emptyLabel;
    }

    return names.value.length === 1
        ? names.value[0]
        : names.value.length + ' ficheiros';
});

function onChange(event: Event): void {
    const files = (event.target as HTMLInputElement).files;
    dropError.value = '';
    names.value = files ? Array.from(files, (file) => file.name) : [];
    emit('change', event);
}

function reset(): void {
    if (input.value) {
        input.value.value = '';
    }

    names.value = [];
    dropError.value = '';
}

function receive(event: DragEvent) {
    hovering.value = false;
    const field = input.value;

    if (props.disabled || !field) {
        return;
    }

    const files = event.dataTransfer?.files;

    if (!files?.length || (!props.multiple && files.length !== 1)) {
        reset();
        field.dispatchEvent(new Event('change', { bubbles: true }));
        dropError.value = 'Arraste um ficheiro de cada vez.';

        return;
    }

    try {
        field.files = files;
    } catch {
        dropError.value = 'Use o botão para escolher o ficheiro.';

        return;
    }

    field.dispatchEvent(new Event('change', { bubbles: true }));
}

/** For scanners that already have separate image and camera buttons. */
function choose(): void {
    if (!props.disabled) {
        input.value?.click();
    }
}

defineExpose({ input, reset, choose });
</script>
<template>
    <div
        :class="
            pickerOnly
                ? 'hidden'
                : 'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2'
        "
    >
        <div
            :class="[
                'relative flex min-w-0 items-center',
                dropzone ? 'w-full' : '',
            ]"
        >
            <input
                :id="id"
                ref="input"
                type="file"
                :name="name"
                :accept="accept"
                :capture="capture"
                :hidden="pickerOnly"
                :multiple="multiple"
                :disabled="disabled"
                :required="required || undefined"
                :aria-label="ariaLabel"
                :aria-invalid="invalid || !!dropError ? 'true' : undefined"
                :aria-describedby="dropError ? errorId : describedby"
                class="peer absolute inset-0 z-10 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                @change="onChange"
                @dragover.prevent="hovering = dropzone && !disabled"
                @dragleave="hovering = false"
                @drop.prevent="receive"
            />
            <div
                v-if="dropzone"
                :class="[
                    'pointer-events-none flex w-full min-w-0 flex-col items-center rounded-xl border border-dashed px-4 py-6 text-center transition-colors peer-hover:border-amber-500 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-amber-500 peer-disabled:opacity-60 peer-aria-invalid:border-rose-500',
                    hovering
                        ? 'border-amber-500 bg-accent-400/10'
                        : 'border-[var(--ui-line-strong)] bg-[var(--ui-wash)]/60',
                ]"
            >
                <span
                    :class="[
                        'file-symbol grid size-10 place-items-center rounded-full',
                        hovering && 'over-dropzone',
                        names.length
                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                            : 'bg-accent-400/15 text-amber-800 dark:text-amber-200',
                    ]"
                >
                    <Transition name="file-chosen">
                        <component
                            :is="names.length ? FileCheck2 : Upload"
                            class="col-start-1 row-start-1 size-5"
                            aria-hidden="true"
                        />
                    </Transition>
                </span>
                <span
                    v-if="names.length"
                    class="mt-3 max-w-full text-sm font-semibold wrap-anywhere"
                    role="status"
                    >{{ summary }}</span
                >
                <span
                    v-else
                    class="mt-3 text-sm font-[550] text-[var(--ui-ink-2)]"
                    ><span class="pointer-coarse:hidden"
                        >Arraste o ficheiro ou clique em </span
                    ><span
                        class="font-semibold text-[var(--ui-ink)] underline decoration-amber-500 underline-offset-4"
                        >{{ label }}</span
                    ></span
                >
                <span class="mt-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-3)]"
                    ><slot name="hint"
                /></span>
            </div>
            <span
                v-else-if="!pickerOnly"
                :class="[
                    buttonClass('outline'),
                    'pointer-events-none peer-hover:bg-[var(--ui-wash)] peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-amber-500 peer-disabled:opacity-60 peer-aria-invalid:ring-2 peer-aria-invalid:ring-rose-500 forced-colors:border forced-colors:border-[ButtonText]',
                ]"
                ><Upload class="size-4" aria-hidden="true" />{{ label }}</span
            >
        </div>
        <span
            v-if="!dropzone && !pickerOnly"
            class="min-w-0 truncate text-sm text-[var(--ui-ink-3)]"
            :title="names.length === 1 ? summary : undefined"
            >{{ summary }}</span
        >
        <p
            v-if="dropError"
            :id="errorId"
            class="w-full text-sm text-rose-700 dark:text-rose-300"
            role="alert"
        >
            {{ dropError }}
        </p>
    </div>
</template>
<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .file-symbol {
        transition: transform 185ms cubic-bezier(0.17, 0.8, 0.27, 1);
    }
    .over-dropzone {
        transform: translateY(-3px) scale(1.055);
    }
    .file-chosen-enter-active {
        transition:
            transform 190ms cubic-bezier(0.2, 0.85, 0.29, 1.2),
            opacity 110ms ease-out;
    }
    .file-chosen-leave-active {
        transition: opacity 85ms ease-out;
    }
    .file-chosen-enter-from {
        opacity: 0;
        transform: translateY(2px) scale(0.8);
    }
    .file-chosen-leave-to {
        opacity: 0;
    }
}
</style>

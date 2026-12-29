<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import FormError from '@/components/FormError.vue';

const props = defineProps<{
    label: string;
    /** The id of the control the label names. */
    for?: string;
    optional?: boolean;
    error?: string;
    errorId?: string;
    hintId?: string;
    /** Also clear feedback when a lookup fills the field without an input event. */
    filled?: boolean;
}>();

const localError = ref('');
const message = computed(() => localError.value || props.error);
const messageId = computed(
    () => props.errorId ?? (props.for ? props.for + '-error' : undefined),
);

function clearFeedback(): void {
    localError.value = '';
}

watch([() => props.error, () => props.filled], clearFeedback);

/**
 * Keep browser constraint checks, including keyboard submission. Only replace
 * the popup. Each invalid control gets this event, in document order.
 */
async function showFeedback(event: Event): Promise<void> {
    const control = event.currentTarget as
        HTMLInputElement | HTMLTextAreaElement;
    event.preventDefault();

    if (
        control.form &&
        control.form.querySelector('input:invalid, textarea:invalid') !==
            control
    ) {
        return;
    }

    const { validity } = control;

    if (!validity.customError) {
        if (validity.valueMissing) {
            localError.value = 'Preencha este campo.';
        } else if (validity.typeMismatch && control.type === 'email') {
            localError.value = 'Use o formato nome@empresa.ao.';
        } else if (validity.tooShort) {
            localError.value =
                'Escreva pelo menos ' + control.minLength + ' caracteres.';
        } else {
            localError.value = 'Reveja o formato deste campo.';
        }
    }

    await nextTick();

    if (control.isConnected) {
        control.focus({ preventScroll: true });
        control.scrollIntoView({ block: 'center', inline: 'nearest' });
    }
}

/** Text controls opt in via v-bind. Composite controls keep their own validation. */
const validation = computed(() => ({
    'aria-invalid': message.value ? ('true' as const) : undefined,
    'aria-describedby':
        [message.value && messageId.value, props.hintId]
            .filter(Boolean)
            .join(' ') || undefined,
    onInvalid: showFeedback,
    onInput: clearFeedback,
    onChange: clearFeedback,
}));
</script>

<template>
    <div>
        <div
            :class="{
                'flex items-baseline justify-between gap-2': $slots.action,
            }"
        >
            <label :for="props.for" class="field-label"
                >{{ label }}
                <span
                    v-if="optional"
                    class="font-normal text-zinc-500 dark:text-zinc-400"
                    >(opcional)</span
                ></label
            >
            <slot name="action" />
        </div>
        <div class="mt-2">
            <slot :validation="validation" />
        </div>
        <FormError :id="messageId" :message="message" />
    </div>
</template>

<script setup lang="ts">
import { ArrowUpRight, ChevronDown } from '@lucide/vue';
import { ref, useId } from 'vue';
import PaymentMark from '@/components/PaymentMark.vue';

export type FooterChannels = {
    networks: { name: string; url: string }[];
    payments: { name: string; description: string; url: string }[];
};
defineProps<FooterChannels>();
const expanded = ref(false);
const detailsId = useId();
</script>
<template>
    <div v-if="networks.length || payments.length" class="channels">
        <nav v-if="networks.length" aria-label="Redes sociais">
            <a
                v-for="profile in networks"
                :key="profile.name"
                :href="profile.url"
                class="focus-ring"
                target="_blank"
                rel="noopener noreferrer"
            >
                {{ profile.name }}
                <ArrowUpRight aria-hidden="true" class="size-3.5" />
            </a>
        </nav>
        <section v-if="payments.length" aria-label="Meios de pagamento">
            <button
                type="button"
                class="summary focus-ring"
                :aria-expanded="expanded"
                :aria-controls="detailsId"
                @click="expanded = !expanded"
            >
                <span class="intro">
                    <span class="font-semibold text-[var(--ui-ink)]"
                        >Meios de pagamento</span
                    >
                    <span class="action"
                        >{{ expanded ? 'Ocultar detalhes' : 'Ver detalhes' }}
                        <ChevronDown class="size-3.5" aria-hidden="true"
                    /></span>
                </span>
                <span class="marks">
                    <PaymentMark
                        v-for="payment in payments"
                        :key="payment.url"
                        class="mark"
                        :name="payment.name"
                        :url="payment.url"
                    />
                </span>
            </button>
            <div v-show="expanded" :id="detailsId" class="details">
                <img
                    v-if="expanded"
                    class="photo"
                    src="/brand/studio-pagamentos.webp"
                    width="1536"
                    height="1024"
                    loading="lazy"
                    alt=""
                />
                <div>
                    <p class="mb-5 text-pretty text-[var(--ui-ink-2)]">
                        Ao escolher um plano ou um pacote de documentos,
                        consulte na WiPay as opções disponíveis para o seu
                        pagamento.
                    </p>
                    <dl>
                        <div v-for="payment in payments" :key="payment.url">
                            <dt class="font-semibold text-[var(--ui-ink)]">
                                {{ payment.name }}
                            </dt>
                            <dd class="mt-1 text-[var(--ui-ink-2)]">
                                {{ payment.description }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>
    </div>
</template>
<style scoped>
.channels {
    grid-column: 1/-1;
    display: grid;
    min-width: 0;
    container-type: inline-size;
    gap: 1.25rem;
    border-block-start: 1px solid var(--ui-hairline);
    padding-block-start: 1.5rem;
    font-size: 0.875rem;
    overflow-wrap: anywhere;
}
nav {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem 1.5rem;
}
a {
    display: inline-flex;
    gap: 0.25rem;
    align-items: center;
    min-height: 2rem;
    color: var(--ui-ink-2);
}
a:hover {
    color: var(--ui-ink);
    text-decoration: underline;
    text-underline-offset: 0.25em;
}
.summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    text-align: left;
    width: 100%;
    gap: 1.75rem;
    border-radius: 0.5rem;
}
.intro {
    display: flex;
    flex-direction: column;
    gap: 0.3rem;
    flex: none;
}
.action {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;
    color: var(--ui-ink-2);
    font-size: 0.8125rem;
}
.summary[aria-expanded='true'] .action svg {
    transform: rotate(180deg);
}
.marks {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 0.625rem;
}
.mark {
    width: clamp(5rem, 10cqw, 7.5rem);
    height: 2.875rem;
}
.details {
    display: grid;
    grid-template-columns: minmax(0, 0.72fr) minmax(0, 2fr);
    gap: clamp(1.5rem, 4cqw, 4rem);
    padding-top: 2rem;
    line-height: 1.55;
}
.photo {
    width: 100%;
    height: 100%;
    min-height: 0;
    object-fit: cover;
    border-radius: 0.75rem;
}
dl {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1.25rem 2rem;
    font-size: 0.8125rem;
}
dl div {
    border-top: 1px solid var(--ui-hairline);
    padding-top: 0.875rem;
}
@container (max-width:49rem) {
    .summary,
    .details {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 1rem;
    }
    .intro {
        flex-direction: row;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
    }
    .marks {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0.5rem;
    }
    .mark {
        width: auto;
    }
    .photo {
        height: auto;
        aspect-ratio: 1.75/1;
    }
}
@container (max-width:31rem) {
    dl {
        grid-template-columns: minmax(0, 1fr);
        gap: 1rem;
    }
}
@media (hover: hover) {
    .summary:hover .action {
        color: var(--ui-ink);
        text-decoration: underline;
        text-underline-offset: 0.25em;
    }
}
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    a svg,
    .mark {
        transition: transform 150ms ease-out;
    }
    a:hover svg {
        transform: translate(1px, -1px);
    }
    .mark:hover {
        transform: translateY(-2px);
    }
}
@keyframes reveal {
    from {
        opacity: 0;
        transform: translateY(-4px);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .action svg {
        transition: transform 180ms ease-out;
    }
    .details {
        animation: reveal 200ms ease-out;
    }
}
@media (pointer: coarse) {
    a {
        min-height: 2.75rem;
    }
}
</style>

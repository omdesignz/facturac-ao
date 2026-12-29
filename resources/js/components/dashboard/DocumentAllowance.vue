<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    ChevronDown,
    ChevronRight,
    CircleAlert,
    Files,
    TriangleAlert,
} from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { plural } from '@/lib/plural';
import { show as showBilling } from '@/routes/billing';

const props = defineProps<{ billing?: boolean; compact?: boolean }>();
const page = usePage();
const usage = computed(() => page.props.subscriptionAccess?.document_usage);
const reached = computed(() => usage.value?.remaining === 0);
const canBuy = computed(
    () =>
        reached.value &&
        usage.value?.packs_available &&
        page.props.subscriptionAccess?.features.invoicing &&
        ['owner', 'administrator'].includes(
            page.props.currentWorkspace?.role ?? '',
        ),
);
const resetDate = computed(() =>
    usage.value
        ? new Intl.DateTimeFormat('pt-AO', {
              day: 'numeric',
              month: 'long',
              timeZone: 'Africa/Luanda',
          }).format(new Date(usage.value.resets_at))
        : '',
);
const summaryOnly = computed(
    () => props.compact && !reached.value && !usage.value?.near_limit,
);
const detailsId = useId();
const expanded = ref(false);
</script>
<template>
    <aside v-if="usage" aria-label="Emissão mensal de documentos fiscais">
        <button
            v-if="summaryOnly"
            type="button"
            class="inline-flex min-h-7 items-center gap-1.5 rounded text-[0.8125rem] font-medium text-[var(--ui-ink-2)] tabular-nums focus-ring hover:text-[var(--ui-ink)] pointer-coarse:min-h-11"
            :aria-expanded="expanded"
            :aria-controls="detailsId"
            @click="expanded = !expanded"
        >
            {{
                usage.remaining === null
                    ? 'Emissão ilimitada'
                    : plural(
                          usage.remaining,
                          'documento disponível',
                          'documentos disponíveis',
                      )
            }}
            <ChevronDown
                class="size-3.5 motion-safe:transition-transform"
                :class="{ 'rotate-180': expanded }"
                aria-hidden="true"
            />
        </button>
        <div
            :id="detailsId"
            v-show="!summaryOnly || expanded"
            :class="[
                summaryOnly
                    ? 'flex flex-col items-start gap-2 pt-1.5'
                    : billing
                      ? 'flex flex-col items-start gap-2'
                      : 'flex flex-wrap items-center gap-x-5 gap-y-2 rounded-lg px-4 py-3 sm:px-5',
                billing
                    ? reached
                        ? 'text-[var(--ui-critical)]'
                        : usage.near_limit
                          ? 'text-[var(--ui-gold-ink)]'
                          : 'text-[var(--ui-ink)]'
                    : reached
                      ? 'bg-[var(--ui-critical-wash)] text-[var(--ui-critical)]'
                      : usage.near_limit
                        ? 'bg-[var(--ui-gold-wash)] text-[var(--ui-gold-ink)]'
                        : summaryOnly
                          ? 'text-[var(--ui-ink)]'
                          : 'bg-[var(--surface-raised)] text-[var(--ui-ink)] shadow-[var(--ui-card-shadow)]',
            ]"
        >
            <div
                class="flex min-w-0 flex-1 items-start gap-3 max-sm:basis-full"
            >
                <component
                    v-if="
                        !summaryOnly &&
                        (!billing || reached || usage.near_limit)
                    "
                    :is="
                        reached
                            ? CircleAlert
                            : usage.near_limit
                              ? TriangleAlert
                              : Files
                    "
                    aria-hidden="true"
                    class="mt-0.5 size-[1.125rem] shrink-0"
                />
                <div class="min-w-0" role="status">
                    <p
                        v-if="billing"
                        class="mb-1.5 text-[0.8125rem]/5 text-[var(--ui-ink-2)]"
                    >
                        Documentos fiscais
                    </p>
                    <p
                        v-if="!summaryOnly"
                        :class="
                            billing
                                ? 'numeric text-[.9375rem]/6 font-[550]'
                                : 'numeric text-sm font-semibold'
                        "
                    >
                        <template v-if="usage.remaining === null"
                            >Emissão ilimitada</template
                        >
                        <template v-else-if="reached">{{
                            billing
                                ? 'Limite atingido'
                                : 'Limite mensal atingido'
                        }}</template>
                        <template v-else>
                            <span v-if="usage.near_limit" class="max-sm:block">
                                Perto do limite mensal<span
                                    class="max-sm:hidden"
                                >
                                    ·
                                </span>
                            </span>
                            <span class="inline-block">
                                {{
                                    plural(
                                        usage.remaining,
                                        billing
                                            ? 'disponível'
                                            : 'documento disponível',
                                        billing
                                            ? 'disponíveis'
                                            : 'documentos disponíveis',
                                    )
                                }}
                            </span>
                        </template>
                    </p>
                    <p
                        :class="[
                            'mt-0.5 numeric text-[var(--ui-ink-2)]',
                            billing ? 'text-[.8125rem]/5' : 'text-xs/5',
                        ]"
                    >
                        <template v-if="usage.limit === null">
                            {{
                                plural(
                                    usage.used,
                                    'documento fiscal emitido',
                                    'documentos fiscais emitidos',
                                )
                            }}
                            em produção este mês.
                        </template>
                        <template v-else>
                            A empresa emitiu
                            {{ usage.used.toLocaleString('pt-AO') }} de
                            {{ usage.limit.toLocaleString('pt-AO') }} em
                            produção.
                            <template v-if="usage.extra_documents">
                                Inclui
                                {{
                                    plural(
                                        usage.extra_documents,
                                        'documento extra',
                                        'documentos extra',
                                    )
                                }}.
                            </template>
                            O limite renova-se em
                            <time
                                :datetime="usage.resets_at"
                                class="whitespace-nowrap"
                                >{{ resetDate }}</time
                            >.
                            <template v-if="reached"
                                >Pode guardar rascunhos.</template
                            >
                        </template>
                    </p>
                </div>
            </div>
            <div
                v-if="usage.limit"
                role="meter"
                aria-label="Documentos fiscais emitidos em produção este mês"
                :aria-valuemin="0"
                :aria-valuemax="usage.limit"
                :aria-valuenow="Math.min(usage.used, usage.limit)"
                :aria-valuetext="`${usage.used} de ${usage.limit}`"
                class="h-1.5 overflow-clip rounded-full bg-black/10 dark:bg-white/15"
                :class="
                    billing
                        ? 'w-full max-w-64'
                        : summaryOnly
                          ? 'w-full max-w-48'
                          : 'max-sm:ms-[1.875rem] max-sm:flex-1 sm:w-32 xl:w-44'
                "
            >
                <div
                    class="h-full rounded-full bg-current"
                    :class="{
                        'text-accent-400': !reached && !usage.near_limit,
                    }"
                    :style="{
                        width: `${Math.min(100, (usage.used / usage.limit) * 100)}%`,
                    }"
                />
            </div>
            <Link
                v-if="!billing"
                :href="
                    canBuy
                        ? showBilling.url() + '#documentos-extra'
                        : showBilling.url()
                "
                class="inline-flex min-h-8 items-center gap-1 rounded-md text-[0.8125rem] font-semibold focus-ring hover:underline max-sm:ms-auto"
            >
                {{
                    canBuy
                        ? 'Comprar documentos'
                        : reached || usage.near_limit
                          ? 'Ver planos'
                          : 'Ver assinatura'
                }}
                <ChevronRight class="size-4" aria-hidden="true" />
            </Link>
        </div>
    </aside>
</template>

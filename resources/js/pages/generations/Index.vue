<script setup lang="ts">
import type { CancelToken, ReloadOptions } from '@inertiajs/core';
import { Head, router, usePoll } from '@inertiajs/vue3';
import { ImageIcon } from '@lucide/vue';
import {
    useDocumentVisibility,
    useEventListener,
    usePreferredReducedMotion,
} from '@vueuse/core';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import BalanceBar from '@/components/credits/BalanceBar.vue';
import BuyCreditsDialog from '@/components/credits/BuyCreditsDialog.vue';
import GenerationCard from '@/components/generations/GenerationCard.vue';
import GenerationForm from '@/components/generations/GenerationForm.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { TooltipProvider } from '@/components/ui/tooltip';
import { index } from '@/routes/generations';
import type { Balance, CreditPack } from '@/types/credits';
import { FINAL_STATUSES } from '@/types/generation';
import type { Generation } from '@/types/generation';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generations', href: index() }],
    },
});

const props = defineProps<{
    generations: Generation[];
    historySize: number;
    balance: Balance;
    creditPacks: CreditPack[];
}>();

const form = useTemplateRef<InstanceType<typeof GenerationForm>>('form');
const formSection = useTemplateRef<HTMLElement>('formSection');
const history = useTemplateRef<HTMLElement>('history');
const reducedMotion = usePreferredReducedMotion();
const scrollBehavior = computed<ScrollBehavior>(() =>
    reducedMotion.value === 'reduce' ? 'auto' : 'smooth',
);

const saving = ref(false);
const buyingCredits = ref(false);
/** A Refresh balance read, or the read it joined, is in flight. */
const refreshing = ref(false);
let buyTrigger: HTMLElement | null = null;
const shouldPoll = computed(
    () =>
        !saving.value &&
        (props.balance.reserved !== null ||
            props.generations.some((g) => !FINAL_STATUSES.includes(g.status))),
);

const visibility = useDocumentVisibility();
type BalanceRead = { cancel?: CancelToken['cancel']; refreshQuote: boolean };
/**
 * At most one read of the balance at a time, from the poll or a manual refresh: two overlapping reads could finish
 * out of order and let the older props win. A write cancels it.
 */
let balanceRead: BalanceRead | undefined;

function readBalance(refreshQuote: boolean): ReloadOptions {
    const read: BalanceRead = { refreshQuote };
    balanceRead = read;
    // Both run once the new props are on the page. A poll keeps the page's validation errors, which routes its
    // response through onError, so a Refresh balance that joined it must re-quote from there too.
    const requote = (): void => {
        if (read.refreshQuote) {
            form.value?.recheck();
        }
    };

    return {
        only: ['generations', 'balance'],
        onCancelToken: (token) => (read.cancel = token.cancel),
        onSuccess: requote,
        onError: requote,
        onFinish: () => {
            if (balanceRead === read) {
                balanceRead = undefined;
            }

            if (read.refreshQuote) {
                refreshing.value = false;
            }

            resumePoll();
        },
    };
}

// Polls only while something can still change, and pauses in background tabs.
const poll = usePoll(2500, () => readBalance(false), {
    autoStart: false,
    background: 'pause',
    mode: 'rest',
});

/** (Re)starts the timer once no read is in flight; the read that finishes calls this again. */
function resumePoll(): void {
    if (shouldPoll.value && balanceRead === undefined) {
        poll.start();
    }
}

watch(shouldPoll, (active) => (active ? resumePoll() : poll.stop()), {
    immediate: true,
});

function refreshBalance(): void {
    if (saving.value) {
        return;
    }

    refreshing.value = true;

    if (balanceRead !== undefined) {
        balanceRead.refreshQuote = true;

        return;
    }

    poll.stop();
    router.reload(readBalance(true));
}

function refreshOnAttention(): void {
    if (visibility.value === 'visible' && !shouldPoll.value) {
        refreshBalance();
    }
}

// An idle tab has no poll to notice a purchase from another tab.
watch(visibility, refreshOnAttention);
useEventListener('focus', refreshOnAttention);

const announcement = ref('');
const statuses = new Map(
    props.generations.map((generation) => [generation.id, generation.status]),
);

/** "2 images ready." for every card that turned final in one update; failures say they cost nothing. */
function outcomes(finished: Generation[]): string {
    const ready = finished.filter((g) => g.status === 'succeeded').length;
    const failed = finished.length - ready;

    return [
        ready === 1
            ? 'Image ready.'
            : ready > 1
              ? `${ready} images ready.`
              : '',
        failed === 1
            ? 'Generation failed. You were not charged.'
            : failed > 1
              ? `${failed} generations failed. You were not charged.`
              : '',
    ]
        .filter(Boolean)
        .join(' ');
}

watch(
    () => props.generations,
    async (generations) => {
        const finished = generations.filter((generation) => {
            const before = statuses.get(generation.id);

            return (
                before !== undefined &&
                before !== generation.status &&
                FINAL_STATUSES.includes(generation.status)
            );
        });
        statuses.clear();
        generations.forEach((generation) =>
            statuses.set(generation.id, generation.status),
        );

        if (finished.length > 0) {
            // Clear first, so the same words twice in a row are still a change the screen reader announces.
            announcement.value = '';
            await nextTick();
            announcement.value = outcomes(finished);
        }
    },
);

function pauseForWrite(): void {
    saving.value = true;
    poll.stop();
    // Stopping the timer does not abort a request that could replace the redirect's fresh props.
    balanceRead?.cancel?.();
}

function openCheckout(event: MouseEvent): void {
    if (!saving.value && event.currentTarget instanceof HTMLElement) {
        buyTrigger = event.currentTarget;
        buyingCredits.value = true;
    }
}

function restoreBuyFocus(event: Event): void {
    event.preventDefault();
    // The Buy credits action under the form disappears once the new balance covers the quote: Generate is next.
    const target = buyTrigger?.isConnected
        ? buyTrigger
        : (formSection.value?.querySelector<HTMLElement>(
              'button[type="submit"]:not(:disabled)',
          ) ?? formSection.value?.querySelector<HTMLElement>('#buy-credits'));
    target?.focus();
    buyTrigger = null;
}

async function showGeneration(id?: string): Promise<void> {
    await nextTick();
    const card = id
        ? history.value?.querySelector(
              `[data-generation-id="${CSS.escape(id)}"]`,
          )
        : history.value?.firstElementChild;
    card?.scrollIntoView({
        behavior: scrollBehavior.value,
        block: 'center',
    });
}

/** On a phone the form fills the screen, so the new card would appear out of sight. */
function submitted(id: string): void {
    if (window.matchMedia('(max-width: 767.98px)').matches) {
        void showGeneration(id);
    }
}

const STARTERS = [
    'A lighthouse on a cliff at dawn, oil painting',
    'A red fox curled up in fresh snow, watercolor',
    'A tiny robot watering houseplants, isometric 3D',
];

function start(prompt: string): void {
    void form.value?.start(prompt);
    formSection.value?.scrollIntoView({
        behavior: scrollBehavior.value,
        block: 'start',
    });
}

/** Both actions prefill the form for a fresh quote (A5). */
function prefill(
    generation: Generation,
    field?: 'prompt' | 'references',
): void {
    void form.value?.prefill(generation, field);
    formSection.value?.scrollIntoView({
        behavior: scrollBehavior.value,
        block: 'start',
    });
}
</script>

<template>
    <Head title="Generations" />

    <TooltipProvider :delay-duration="150">
        <div
            class="grid gap-8 p-4 max-md:pb-56 lg:grid-cols-[minmax(0,26rem)_minmax(0,1fr)] lg:items-start"
        >
            <section
                ref="formSection"
                aria-labelledby="new-generation"
                class="scroll-mt-4 rounded-xl border p-4 lg:sticky lg:top-4"
            >
                <h2 id="new-generation" class="mb-4 text-lg font-semibold">
                    New image
                </h2>
                <BalanceBar
                    :balance="balance"
                    :disabled="saving"
                    @buy="openCheckout"
                />
                <GenerationForm
                    ref="form"
                    :available-exact="balance.available.exact"
                    :reserved="balance.reserved"
                    :refreshing="refreshing"
                    @buy="openCheckout"
                    @refresh-balance="refreshBalance"
                    @submit-start="pauseForWrite"
                    @submit-finish="saving = false"
                    @submitted="submitted"
                    @view="showGeneration"
                />
            </section>

            <section aria-labelledby="history">
                <Heading
                    title="History"
                    description="Live status, price and image of everything you generated."
                />
                <h2 id="history" class="sr-only">History</h2>
                <p role="status" class="sr-only">{{ announcement }}</p>

                <div
                    v-if="generations.length === 0"
                    class="flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
                >
                    <ImageIcon class="size-8" />
                    <p>Nothing here yet.</p>
                    <p>
                        Describe an image, check the price, and press Generate.
                        It shows up here while it is made. Or start from one of
                        these:
                    </p>
                    <ul class="mt-2 flex flex-wrap justify-center gap-2">
                        <li v-for="starter in STARTERS" :key="starter">
                            <Button
                                variant="outline"
                                size="sm"
                                class="h-auto py-1.5 whitespace-normal"
                                @click="start(starter)"
                            >
                                {{ starter }}
                            </Button>
                        </li>
                    </ul>
                </div>

                <ul
                    v-else
                    ref="history"
                    class="grid items-start gap-4 sm:grid-cols-2 2xl:grid-cols-3"
                >
                    <GenerationCard
                        v-for="generation in generations"
                        :key="generation.id"
                        :generation="generation"
                        :data-generation-id="generation.id"
                        @retry="prefill($event)"
                        @edit="prefill"
                    />
                </ul>

                <p
                    v-if="generations.length === historySize"
                    class="mt-4 text-center text-xs text-muted-foreground"
                >
                    Showing your {{ historySize }} most recent generations.
                </p>
            </section>
        </div>
        <BuyCreditsDialog
            v-model:open="buyingCredits"
            :packs="creditPacks"
            :balance="balance"
            @purchase-start="pauseForWrite"
            @purchase-finish="saving = false"
            @restore-focus="restoreBuyFocus"
        />
    </TooltipProvider>
</template>

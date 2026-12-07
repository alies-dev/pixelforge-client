<script setup lang="ts">
import type { CancelToken } from '@inertiajs/core';
import { Head, usePoll } from '@inertiajs/vue3';
import { ImageIcon } from '@lucide/vue';
import { usePreferredReducedMotion } from '@vueuse/core';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import GenerationCard from '@/components/generations/GenerationCard.vue';
import GenerationForm from '@/components/generations/GenerationForm.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { TooltipProvider } from '@/components/ui/tooltip';
import { index } from '@/routes/generations';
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
}>();

const form = useTemplateRef<InstanceType<typeof GenerationForm>>('form');
const formSection = useTemplateRef<HTMLElement>('formSection');
const history = useTemplateRef<HTMLElement>('history');
const reducedMotion = usePreferredReducedMotion();
const scrollBehavior = computed<ScrollBehavior>(() =>
    reducedMotion.value === 'reduce' ? 'auto' : 'smooth',
);

const submitting = ref(false);
const shouldPoll = computed(
    () =>
        !submitting.value &&
        props.generations.some((g) => !FINAL_STATUSES.includes(g.status)),
);

let cancelPoll: CancelToken['cancel'] | undefined;

// Polls only while something can still change, and pauses in background tabs.
const poll = usePoll(
    2500,
    {
        only: ['generations'],
        onCancelToken: (token) => (cancelPoll = token.cancel),
        onFinish: () => (cancelPoll = undefined),
    },
    { autoStart: false, background: 'pause', mode: 'rest' },
);

watch(shouldPoll, (active) => (active ? poll.start() : poll.stop()), {
    immediate: true,
});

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

function pauseForSubmit(): void {
    submitting.value = true;
    poll.stop();
    // Stopping the timer does not abort a request that could replace the submit redirect's props.
    cancelPoll?.();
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
            class="grid gap-8 p-4 max-md:pb-36 lg:grid-cols-[minmax(0,26rem)_minmax(0,1fr)] lg:items-start"
        >
            <section
                ref="formSection"
                aria-labelledby="new-generation"
                class="scroll-mt-4 rounded-xl border p-4 lg:sticky lg:top-4"
            >
                <h2 id="new-generation" class="mb-4 text-lg font-semibold">
                    New image
                </h2>
                <GenerationForm
                    ref="form"
                    @submit-start="pauseForSubmit"
                    @submit-finish="submitting = false"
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
    </TooltipProvider>
</template>

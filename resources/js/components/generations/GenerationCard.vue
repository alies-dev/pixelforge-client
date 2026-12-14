<script setup lang="ts">
import { Check, CircleAlert, Clock, PencilLine, RotateCcw } from '@lucide/vue';
import { useIntervalFn, useNow, useTimeAgo } from '@vueuse/core';
import { computed } from 'vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { QUALITIES, SIZES } from '@/types/generation';
import type { Generation, GenerationStatus } from '@/types/generation';

const props = defineProps<{ generation: Generation }>();

defineEmits<{
    retry: [generation: Generation];
    edit: [generation: Generation, field: 'prompt' | 'references'];
}>();

const STATUS: Record<
    GenerationStatus,
    { badge: string; detail: string; tone: string }
> = {
    waiting: {
        badge: 'Queued',
        detail: '',
        tone: 'bg-secondary text-secondary-foreground',
    },
    submitting: {
        badge: 'Queued',
        detail: 'Sending to Pixelforge',
        tone: 'bg-secondary text-secondary-foreground',
    },
    queued: {
        badge: 'Queued',
        detail: 'Queued at Pixelforge',
        tone: 'bg-secondary text-secondary-foreground',
    },
    processing: {
        badge: 'Processing',
        detail: 'Usually takes 5 to 30 seconds',
        tone: 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200',
    },
    succeeded: {
        badge: 'Succeeded',
        detail: '',
        tone: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    },
    failed: {
        badge: 'Failed',
        detail: '',
        tone: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200',
    },
};

const status = computed(() => STATUS[props.generation.status]);
const size = computed(
    () => SIZES.find((s) => s.value === props.generation.size) ?? SIZES[0],
);
const quality = computed(
    () => QUALITIES.find((q) => q.value === props.generation.quality)?.label,
);
const inFlight = computed(
    () => !['succeeded', 'failed'].includes(props.generation.status),
);
const createdAgo = useTimeAgo(() => props.generation.created_at);
// Ticks every second while the card can still change, every minute after (the daily reset countdown).
const now = useNow({
    scheduler: (tick) =>
        useIntervalFn(tick, () => (inFlight.value ? 1000 : 60_000)),
});

const SLOW_AFTER_SECONDS = 45;

const steps = ['Waiting for a slot', 'Generating', 'Done'];
const step = computed(() => (props.generation.status === 'waiting' ? 0 : 1));

function secondsSince(iso: string): number {
    return Math.max(
        0,
        Math.floor((now.value.getTime() - Date.parse(iso)) / 1000),
    );
}

/** "12 s", "1 min 05 s", "1 h 3 min" since the user pressed Generate. */
const elapsed = computed(() => {
    const seconds = secondsSince(props.generation.created_at);

    if (seconds < 60) {
        return `${seconds} s`;
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)} min ${String(seconds % 60).padStart(2, '0')} s`;
    }

    return `${Math.floor(seconds / 3600)} h ${Math.floor((seconds % 3600) / 60)} min`;
});

/** Waiting for a slot can take long when others are generating; once Pixelforge has it, 45 s is unusual. */
const slow = computed(
    () =>
        props.generation.claimed_at !== null &&
        secondsSince(props.generation.claimed_at) > SLOW_AFTER_SECONDS,
);

/** "3 h 12 min" until Pixelforge's daily quota resets; null once it has. */
const resetsIn = computed(() => {
    const resetsAt = props.generation.failure?.resets_at;

    if (!resetsAt) {
        return null;
    }

    const minutes = Math.ceil(
        (Date.parse(resetsAt) - now.value.getTime()) / 60_000,
    );

    if (minutes <= 0) {
        return null;
    }

    return minutes >= 60
        ? `${Math.floor(minutes / 60)} h ${minutes % 60} min`
        : `${minutes} min`;
});

/** The server sends "retry" once the reset has passed; this covers a page left open across midnight UTC. */
const action = computed(() => {
    const failure = props.generation.failure;

    return failure?.action === 'wait' && resetsIn.value === null
        ? 'retry'
        : failure?.action;
});
</script>

<template>
    <li class="flex flex-col overflow-hidden rounded-xl border bg-card">
        <!-- A failed card has no picture to show: it stays a compact text card. -->
        <div
            v-if="generation.status !== 'failed'"
            class="relative flex w-full items-center justify-center bg-muted"
            :class="size.aspect"
        >
            <a
                v-if="generation.image_url"
                :href="generation.image_url"
                target="_blank"
                rel="noopener"
                class="size-full"
            >
                <img
                    :src="generation.image_url"
                    :alt="generation.prompt"
                    loading="lazy"
                    class="size-full object-cover"
                />
            </a>
            <div
                v-else-if="inFlight"
                class="flex size-full items-center justify-center bg-gradient-to-br from-muted via-muted-foreground/10 to-muted text-muted-foreground motion-safe:animate-pulse"
            >
                <Spinner class="size-6 motion-reduce:animate-none" />
            </div>
            <p v-else class="p-4 text-center text-sm text-muted-foreground">
                The image link has expired.
            </p>
        </div>

        <div class="flex flex-col gap-3 p-4 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <Badge :class="status.tone">
                    <CircleAlert v-if="generation.status === 'failed'" />
                    {{ status.badge }}
                </Badge>
                <span
                    v-if="status.detail && !slow"
                    class="text-xs text-muted-foreground"
                >
                    {{ status.detail }}
                </span>
                <span
                    class="ml-auto text-xs text-muted-foreground"
                    aria-hidden="true"
                >
                    {{ createdAgo }}
                </span>
            </div>

            <div v-if="inFlight" class="grid gap-1.5">
                <ol
                    class="flex items-center gap-1.5 text-xs"
                    aria-label="Progress"
                >
                    <li
                        v-for="(label, index) in steps"
                        :key="label"
                        class="flex items-center gap-1.5"
                        :class="
                            index === step
                                ? 'font-medium text-foreground'
                                : 'text-muted-foreground'
                        "
                        :aria-current="index === step ? 'step' : undefined"
                    >
                        <span
                            class="size-2 rounded-full"
                            :class="
                                index < step
                                    ? 'bg-emerald-500'
                                    : index === step
                                      ? 'bg-sky-500 motion-safe:animate-pulse'
                                      : 'bg-muted-foreground/30'
                            "
                            aria-hidden="true"
                        />
                        {{ label }}
                        <span
                            v-if="index < steps.length - 1"
                            class="text-muted-foreground/50"
                            aria-hidden="true"
                            >→</span
                        >
                    </li>
                </ol>
                <p
                    class="text-xs text-muted-foreground tabular-nums"
                    aria-hidden="true"
                >
                    {{ elapsed }} so far
                </p>
                <p
                    v-if="slow"
                    class="text-xs text-amber-700 dark:text-amber-400"
                >
                    Taking longer than usual. Still free if it fails.
                </p>
            </div>

            <p class="line-clamp-3 break-words" :title="generation.prompt">
                {{ generation.prompt }}
            </p>

            <p class="text-xs text-muted-foreground">
                {{ size.label }} · {{ quality }} quality
                <template v-if="generation.reference_images.length">
                    · {{ generation.reference_images.length }} reference{{
                        generation.reference_images.length === 1 ? '' : 's'
                    }}
                </template>
            </p>

            <p
                v-if="
                    generation.status === 'failed' && generation.error_message
                "
                class="text-destructive"
            >
                {{ generation.error_message }}
            </p>

            <dl class="grid grid-cols-2 gap-2 border-t pt-3 text-xs">
                <div>
                    <dt class="text-muted-foreground">Estimate</dt>
                    <dd>
                        <PriceWithExact :price="generation.estimate" />
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{
                            inFlight
                                ? 'Reserved'
                                : generation.status === 'failed'
                                  ? 'Price'
                                  : 'Charged'
                        }}
                    </dt>
                    <dd v-if="generation.charge" class="font-medium">
                        <PriceWithExact :price="generation.charge" />
                        <span class="block font-normal text-muted-foreground">
                            {{
                                generation.charge.capped
                                    ? `Capped at your ${generation.estimate.max} max`
                                    : `Within your ${generation.estimate.max} max`
                            }}
                        </span>
                    </dd>
                    <dd v-else-if="generation.status === 'failed'">
                        <Badge
                            class="bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200"
                        >
                            <Check /> Not charged
                        </Badge>
                    </dd>
                    <dd v-else class="font-medium">
                        <PriceWithExact
                            :price="{
                                amount: generation.estimate.max,
                                exact: generation.estimate.max_exact,
                            }"
                        />
                        <span class="block font-normal text-muted-foreground">
                            Not charged yet
                        </span>
                    </dd>
                </div>
            </dl>

            <template v-if="generation.failure">
                <Button
                    v-if="action === 'edit_prompt' || action === 'edit_request'"
                    variant="outline"
                    size="sm"
                    @click="
                        $emit(
                            'edit',
                            generation,
                            action === 'edit_prompt' ? 'prompt' : 'references',
                        )
                    "
                >
                    <PencilLine />
                    {{
                        action === 'edit_prompt'
                            ? 'Edit prompt'
                            : 'Edit request'
                    }}
                </Button>
                <p
                    v-else-if="action === 'unavailable'"
                    class="text-xs font-medium text-muted-foreground"
                >
                    Temporarily unavailable
                </p>
                <p
                    v-else-if="action === 'wait'"
                    class="flex items-center gap-1.5 text-xs text-muted-foreground"
                >
                    <Clock class="size-3.5" />
                    Resets at 00:00 UTC (in {{ resetsIn }})
                </p>
                <Button
                    v-else
                    variant="outline"
                    size="sm"
                    @click="$emit('retry', generation)"
                >
                    <RotateCcw /> Try again
                </Button>
            </template>
        </div>
    </li>
</template>

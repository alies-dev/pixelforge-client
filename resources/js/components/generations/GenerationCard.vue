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
    edit: [generation: Generation];
}>();

const STATUS: Record<
    GenerationStatus,
    { badge: string; detail: string; tone: string }
> = {
    waiting: {
        badge: 'Queued',
        detail: 'Waiting for a free slot',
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
const now = useNow({ scheduler: (tick) => useIntervalFn(tick, 60_000) });

/** "3 h 12 min" until Pixelforge's daily quota resets. */
const resetsIn = computed(() => {
    const resetsAt = props.generation.failure?.resets_at;

    if (!resetsAt) {
        return null;
    }

    const minutes = Math.max(
        1,
        Math.ceil((Date.parse(resetsAt) - now.value.getTime()) / 60_000),
    );

    return minutes >= 60
        ? `${Math.floor(minutes / 60)} h ${minutes % 60} min`
        : `${minutes} min`;
});
</script>

<template>
    <li class="flex flex-col overflow-hidden rounded-xl border bg-card">
        <div
            class="relative flex w-full items-center justify-center bg-muted"
            :class="generation.status === 'failed' ? 'h-28' : size.aspect"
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
                class="flex flex-col items-center gap-2 text-sm text-muted-foreground"
            >
                <Spinner class="size-6" />
            </div>
            <div
                v-else-if="generation.status === 'failed'"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <CircleAlert class="size-6" />
                No image
            </div>
            <p v-else class="p-4 text-center text-sm text-muted-foreground">
                The image link has expired.
            </p>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <Badge :class="status.tone">{{ status.badge }}</Badge>
                <span
                    v-if="status.detail"
                    class="text-xs text-muted-foreground"
                >
                    {{ status.detail }}
                </span>
                <span class="ml-auto text-xs text-muted-foreground">
                    {{ createdAgo }}
                </span>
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

            <dl class="mt-auto grid grid-cols-2 gap-2 border-t pt-3 text-xs">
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
                                ? 'Not charged yet'
                                : generation.status === 'failed'
                                  ? 'Price'
                                  : 'Charged'
                        }}
                    </dt>
                    <dd v-if="generation.charge" class="font-medium">
                        <PriceWithExact :price="generation.charge" />
                        <span
                            v-if="generation.charge.capped"
                            class="block font-normal text-muted-foreground"
                            >Capped at your quote</span
                        >
                    </dd>
                    <dd v-else-if="generation.status === 'failed'">
                        <Badge
                            class="bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200"
                        >
                            <Check /> Not charged
                        </Badge>
                    </dd>
                    <dd v-else class="text-muted-foreground">
                        At most {{ generation.estimate.max }}
                    </dd>
                </div>
            </dl>

            <template v-if="generation.failure">
                <Button
                    v-if="generation.failure.action === 'edit'"
                    variant="outline"
                    size="sm"
                    @click="$emit('edit', generation)"
                >
                    <PencilLine /> Edit prompt
                </Button>
                <p
                    v-else-if="generation.failure.action === 'wait'"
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

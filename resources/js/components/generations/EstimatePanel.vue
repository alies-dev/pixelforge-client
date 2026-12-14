<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { QUALITIES, SIZES } from '@/types/generation';
import type { Estimate, EstimateState } from '@/types/generation';

defineProps<{
    state: EstimateState;
    estimate: Estimate | null;
}>();

type Line = Estimate['lines'][number];

/** Plain words for what each part of the price pays for, from the options the quote was computed for. */
function label(line: Line, quoted: Estimate['quoted_for']): string {
    switch (line.type) {
        case 'input_text_tokens':
            return 'Your prompt';
        case 'input_image_tokens':
            return quoted.reference_images === 1
                ? 'Reference image'
                : `${quoted.reference_images} reference images`;
        case 'output_tokens':
            return `Image (${SIZES.find((s) => s.value === quoted.size)?.label.toLowerCase()}, ${QUALITIES.find((q) => q.value === quoted.quality)?.label.toLowerCase()} quality)`;
        case 'reasoning_tokens':
            return 'Model thinking';
    }
}

const count = (n: number) => n.toLocaleString('en-US');

function tokens(line: Line): string {
    return line.tokens_min === line.tokens_max
        ? `${count(line.tokens_min)} tokens`
        : `${count(line.tokens_min)}–${count(line.tokens_max)} tokens`;
}
</script>

<template>
    <section
        aria-live="polite"
        aria-label="Price estimate"
        tabindex="-1"
        class="rounded-lg border bg-muted/30 p-4 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
    >
        <p v-if="state === 'idle'" class="text-muted-foreground">
            Describe your image to see what it will cost.
        </p>

        <p v-else-if="state === 'invalid'" class="text-muted-foreground">
            Fix the highlighted fields to see the price.
        </p>

        <p v-else-if="state === 'unavailable'" class="text-destructive">
            Pricing is unavailable right now, so we can't quote this generation.
            Try again in a moment.
        </p>

        <div v-else-if="!estimate" class="space-y-2">
            <Skeleton class="h-7 w-40" />
            <Skeleton class="h-4 w-56" />
        </div>

        <div
            v-else
            class="space-y-3 transition-opacity"
            :class="{ 'opacity-60': state === 'loading' }"
            :aria-busy="state === 'loading'"
        >
            <p
                v-if="state === 'loading'"
                class="flex items-center gap-1.5 text-xs font-medium text-muted-foreground"
            >
                <Spinner class="size-3 motion-reduce:animate-none" />
                Updating the price for your changes…
            </p>
            <div>
                <p class="text-2xl font-semibold tracking-tight">
                    <PriceWithExact :price="estimate" />
                </p>
                <p>
                    You pay at most
                    <strong class="font-semibold">{{ estimate.max }}</strong>.
                    <span class="text-muted-foreground">
                        The final price depends on the tokens Pixelforge uses,
                        and failed generations are free.
                    </span>
                </p>
                <p class="mt-1 text-muted-foreground">
                    We reserve up to {{ estimate.max }} until the image
                    finishes. Only the final charge is deducted; the rest
                    becomes available again.
                </p>
            </div>

            <Collapsible v-slot="{ open }">
                <CollapsibleTrigger
                    class="flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground"
                >
                    <ChevronDown
                        class="size-3.5 transition-transform"
                        :class="{ 'rotate-180': open }"
                    />
                    How this is calculated
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <table class="mt-2 w-full text-xs">
                        <tbody>
                            <tr
                                v-for="line in estimate.lines"
                                :key="line.type"
                                class="border-t first:border-t-0"
                            >
                                <th class="py-1.5 pr-2 text-left font-medium">
                                    {{ label(line, estimate.quoted_for) }}
                                </th>
                                <td class="py-1.5 text-right">
                                    <PriceWithExact
                                        :price="{
                                            amount: line.shown,
                                            exact: line.exact,
                                        }"
                                        :detail="tokens(line)"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-muted-foreground">
                        Billed prompt usage and model thinking vary, so those
                        lines are ranges. Each line is rounded on its own and
                        the total is rounded once, so lines need not add up to
                        it. You pay the actual amount, never more than the
                        maximum above.
                    </p>
                </CollapsibleContent>
            </Collapsible>
        </div>
    </section>
</template>

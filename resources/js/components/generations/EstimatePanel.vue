<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Skeleton } from '@/components/ui/skeleton';
import type { Estimate, TokenType } from '@/types/generation';

export type EstimateState =
    | 'idle'
    | 'loading'
    | 'ready'
    | 'invalid'
    | 'unavailable';

defineProps<{
    state: EstimateState;
    estimate: Estimate | null;
}>();

const LABELS: Record<TokenType, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Model reasoning',
};

const count = (n: number) => n.toLocaleString('en-US');

function tokens(min: number, max: number): string {
    return min === max
        ? `${count(min)} tokens`
        : `${count(min)}–${count(max)} tokens`;
}
</script>

<template>
    <section
        aria-live="polite"
        aria-label="Price estimate"
        class="rounded-lg border bg-muted/30 p-4 text-sm"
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
        >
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
                                    {{ LABELS[line.type] }}
                                </th>
                                <td class="py-1.5 pr-2 text-muted-foreground">
                                    {{
                                        tokens(line.tokens_min, line.tokens_max)
                                    }}
                                </td>
                                <td class="py-1.5 text-right">
                                    <PriceWithExact :price="line" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-muted-foreground">
                        Prompt text and reasoning are only counted once the
                        image is done, so they are ranges. You are charged the
                        actual amount, never more than the maximum above.
                    </p>
                </CollapsibleContent>
            </Collapsible>
        </div>
    </section>
</template>

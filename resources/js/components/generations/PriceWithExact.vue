<script setup lang="ts">
import { computed } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { PriceRange } from '@/types/generation';

/** A price in cents, with the exact nanodollar amount in a tooltip. Ranges collapse when both ends are equal. */
const props = defineProps<{
    price: PriceRange | { amount: string; exact: string };
    /** Shown in the tooltip before the exact amount, e.g. token counts. */
    detail?: string;
}>();

const isAmount = (
    price: typeof props.price,
): price is { amount: string; exact: string } => 'amount' in price;

const fixed = computed(
    () =>
        !isAmount(props.price) &&
        props.price.min_exact === props.price.max_exact,
);

const shown = computed(() => {
    const price = props.price;

    if (isAmount(price)) {
        return price.amount;
    }

    return fixed.value ? price.max : `${price.min} – ${price.max}`;
});

const exact = computed(() => {
    const price = props.price;

    if (isAmount(price)) {
        return price.exact;
    }

    return fixed.value
        ? price.max_exact
        : `${price.min_exact} – ${price.max_exact}`;
});
</script>

<template>
    <Tooltip>
        <TooltipTrigger as-child>
            <span
                tabindex="0"
                class="cursor-help tabular-nums underline decoration-muted-foreground/40 decoration-dotted underline-offset-4"
                >{{ shown }}</span
            >
        </TooltipTrigger>
        <TooltipContent class="tabular-nums"
            >{{ detail ? `${detail} · exactly` : 'Exactly' }}
            {{ exact }}</TooltipContent
        >
    </Tooltip>
</template>

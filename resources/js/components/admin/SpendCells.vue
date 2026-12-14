<script setup lang="ts">
import { TrendingDown } from '@lucide/vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { SPEND_COLUMNS } from '@/types/report';
import type { SpendTotals } from '@/types/report';

/**
 * The cells of one report row, in the order of SPEND_COLUMNS: images, then cents with the exact amount on hover. A loss
 * is red, carries the server's minus sign, and has an icon and words, so it never depends on colour alone.
 */
defineProps<{ totals: SpendTotals }>();
</script>

<template>
    <td class="px-4 py-2 text-right tabular-nums">
        {{ totals.generations }}
    </td>
    <td
        v-for="column in SPEND_COLUMNS"
        :key="column.key"
        class="px-4 py-2 text-right"
        :class="{
            'text-destructive dark:text-red-400':
                column.key === 'profit' && totals.loss,
        }"
    >
        <span
            v-if="column.key === 'profit' && totals.loss"
            class="mr-1 inline-flex items-center"
        >
            <TrendingDown class="size-3.5" aria-hidden="true" />
            <span class="sr-only">Loss:</span>
        </span>
        <PriceWithExact :price="totals[column.key]" />
    </td>
</template>

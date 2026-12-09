<script setup lang="ts">
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { SPEND_COLUMNS } from '@/types/report';
import type { SpendTotals } from '@/types/report';

/** The cells of one report row, in the order of SPEND_COLUMNS: images, then cents with the exact amount on hover. */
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
            'text-destructive': column.key === 'profit' && totals.loss,
        }"
    >
        <PriceWithExact :price="totals[column.key]" />
    </td>
</template>

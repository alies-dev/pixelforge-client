<script setup lang="ts">
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { Button } from '@/components/ui/button';
import type { Balance } from '@/types/credits';

const props = defineProps<{ balance: Balance; disabled: boolean }>();
const emit = defineEmits<{ buy: [event: MouseEvent] }>();
</script>

<template>
    <div
        class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 p-3"
    >
        <div class="text-sm" aria-live="polite" aria-atomic="true">
            <p>
                <strong class="font-semibold">
                    <PriceWithExact :price="props.balance.available" />
                </strong>
                available
            </p>
            <p
                v-if="props.balance.reserved"
                class="text-xs text-muted-foreground"
            >
                <PriceWithExact :price="props.balance.reserved" /> reserved for
                images in progress
            </p>
        </div>
        <Button
            id="buy-credits"
            type="button"
            variant="outline"
            size="sm"
            aria-haspopup="dialog"
            :disabled="disabled"
            @click="emit('buy', $event)"
        >
            Buy credits
        </Button>
    </div>
</template>

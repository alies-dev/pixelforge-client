<script setup lang="ts">
import { ChevronDown, Plus } from '@lucide/vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import type { Balance } from '@/types/credits';

const props = defineProps<{ balance: Balance; disabled: boolean }>();
const emit = defineEmits<{ buy: [event: MouseEvent] }>();
</script>

<template>
    <section
        aria-label="Credit balance"
        class="mb-4 rounded-lg border bg-muted/30 p-3"
    >
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0" aria-live="polite" aria-atomic="true">
                <p class="flex flex-wrap items-baseline gap-x-1.5">
                    <strong
                        class="text-xl font-semibold tracking-tight tabular-nums"
                    >
                        <PriceWithExact :price="props.balance.available" />
                    </strong>
                    <span class="text-sm whitespace-nowrap"
                        >available to spend</span
                    >
                </p>
                <p class="text-xs text-muted-foreground">
                    <template v-if="props.balance.reserved">
                        <PriceWithExact :price="props.balance.reserved" />
                        reserved for images in progress
                    </template>
                    <template v-else>Nothing reserved right now</template>
                </p>
            </div>
            <Button
                id="buy-credits"
                type="button"
                variant="outline"
                size="sm"
                class="shrink-0"
                aria-haspopup="dialog"
                :disabled="disabled"
                @click="emit('buy', $event)"
            >
                <Plus /> Buy credits
            </Button>
        </div>

        <Collapsible v-slot="{ open }" class="mt-2">
            <CollapsibleTrigger
                class="flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground"
            >
                <ChevronDown
                    class="size-3.5 transition-transform"
                    :class="{ 'rotate-180': open }"
                />
                How your balance works
            </CollapsibleTrigger>
            <CollapsibleContent class="space-y-2 pt-2 text-xs">
                <dl
                    v-if="props.balance.reserved"
                    class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 tabular-nums"
                >
                    <dt class="text-muted-foreground">Your credit</dt>
                    <dd class="text-right">
                        {{ props.balance.credit.exact }}
                    </dd>
                    <dt class="text-muted-foreground">
                        Reserved for images in progress
                    </dt>
                    <dd class="text-right">
                        − {{ props.balance.reserved.exact }}
                    </dd>
                    <dt class="border-t pt-1 font-medium">
                        Available to spend
                    </dt>
                    <dd class="border-t pt-1 text-right font-medium">
                        {{ props.balance.available.exact }}
                    </dd>
                </dl>
                <ul class="list-disc space-y-1 pl-4 text-muted-foreground">
                    <li>
                        Available is your credit minus what is reserved. A new
                        image can use only what is available.
                    </li>
                    <li>
                        Each image in progress reserves the most it can cost.
                        When it finishes, you pay its actual price, never more,
                        and the rest is available again. A failed image costs
                        nothing.
                    </li>
                    <li>
                        Buy credits adds a demo pack to your credit. No payment
                        is taken.
                    </li>
                </ul>
            </CollapsibleContent>
        </Collapsible>
    </section>
</template>

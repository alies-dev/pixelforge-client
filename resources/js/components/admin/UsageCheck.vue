<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, CircleX, RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { Reconciliation } from '@/types/report';

/**
 * Our provider cost per UTC day next to GET /v1/usage. Amounts are exact nine-decimal strings, inline: these are the
 * numbers an operator holds against Pixelforge's records.
 */
const props = defineProps<{
    reconciliation: Reconciliation;
    /** A full report visit is pending: a check started now would compare the snapshot it replaces. */
    blocked?: boolean;
}>();

const checking = ref(false);

/** Free while our records are unchanged: the server reuses Pixelforge's answer for a minute. */
function checkAgain(): void {
    router.reload({
        only: ['reconciliation'],
        onStart: () => (checking.value = true),
        onFinish: () => (checking.value = false),
    });
}

const unlisted = computed(() =>
    props.reconciliation.status === 'checked'
        ? props.reconciliation.compared - props.reconciliation.days.length
        : 0,
);

function days(count: number): string {
    return count === 1 ? '1 day' : `${count} days`;
}
</script>

<template>
    <section aria-labelledby="usage-check" class="rounded-xl border p-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 id="usage-check" class="font-semibold">
                    Provider cost vs Pixelforge
                </h2>
                <p class="text-sm text-muted-foreground">
                    Our recorded cost per UTC day next to what Pixelforge billed
                    (GET /v1/usage), in USD to the nanodollar.
                </p>
            </div>
            <Button
                variant="outline"
                size="sm"
                :disabled="checking || blocked"
                @click="checkAgain"
            >
                <RefreshCw :class="{ 'animate-spin': checking }" />
                Check again
            </Button>
        </div>

        <template v-if="reconciliation.status === 'checked'">
            <p
                role="status"
                class="mt-3 flex flex-wrap items-center gap-x-2 text-sm font-medium"
            >
                <template v-if="reconciliation.differing === 0">
                    <CircleCheck
                        class="size-4 text-green-600 dark:text-green-500"
                        aria-hidden="true"
                    />
                    All {{ days(reconciliation.compared) }} match to the
                    nanodollar
                </template>
                <template v-else>
                    <CircleX
                        class="size-4 text-destructive"
                        aria-hidden="true"
                    />
                    {{ reconciliation.differing }} of
                    {{ days(reconciliation.compared) }} differ
                </template>
                <span class="font-normal text-muted-foreground"
                    >· checked {{ reconciliation.checked_at }}</span
                >
            </p>

            <p
                v-if="
                    reconciliation.differing > 0 && reconciliation.in_flight > 0
                "
                class="mt-2 text-sm text-muted-foreground"
            >
                {{
                    reconciliation.in_flight === 1
                        ? '1 generation is'
                        : `${reconciliation.in_flight} generations are`
                }}
                still in flight. Pixelforge bills a generation the moment it
                completes, shortly before we record it, so this can be
                temporary.
            </p>

            <div
                v-if="reconciliation.days.length > 0"
                class="mt-3 overflow-x-auto"
            >
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b text-left text-muted-foreground">
                            <th scope="col" class="py-2 pr-4 font-medium">
                                UTC day
                            </th>
                            <th
                                scope="col"
                                class="py-2 pr-4 text-right font-medium"
                            >
                                Pixelforge
                            </th>
                            <th
                                scope="col"
                                class="py-2 pr-4 text-right font-medium"
                            >
                                Our records
                            </th>
                            <th scope="col" class="py-2 font-medium">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="day in reconciliation.days"
                            :key="day.date"
                            class="border-b last:border-0"
                        >
                            <th
                                scope="row"
                                class="py-2 pr-4 text-left font-normal tabular-nums"
                            >
                                {{ day.date }}
                            </th>
                            <td class="py-2 pr-4 text-right tabular-nums">
                                {{ day.pixelforge ?? 'not reported' }}
                            </td>
                            <td class="py-2 pr-4 text-right tabular-nums">
                                {{ day.ours }}
                            </td>
                            <td class="py-2">
                                <span
                                    v-if="day.matches"
                                    class="inline-flex items-center gap-1"
                                >
                                    <CircleCheck
                                        class="size-4 text-green-600 dark:text-green-500"
                                        aria-hidden="true"
                                    />
                                    Match
                                </span>
                                <span
                                    v-else
                                    class="inline-flex flex-wrap items-center gap-1 text-destructive"
                                >
                                    <CircleX
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    Differs by
                                    <span class="tabular-nums">{{
                                        day.difference
                                    }}</span>
                                    ({{
                                        day.difference?.startsWith('+')
                                            ? 'our records are higher'
                                            : 'Pixelforge is higher'
                                    }})
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="mt-2 text-xs text-muted-foreground">
                <template v-if="reconciliation.days.length === 0">
                    No usage on either side in this range.
                </template>
                <template v-else-if="unlisted > 0">
                    {{ days(unlisted) }} without usage on either side
                    {{ unlisted === 1 ? 'is' : 'are' }} not listed.
                </template>
            </p>
        </template>

        <p
            v-else
            role="status"
            class="mt-3 flex items-center gap-2 text-sm text-muted-foreground"
        >
            <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
            <template v-if="reconciliation.status === 'too_often'">
                Too many usage checks right now, so these numbers are unchecked.
                Try again in {{ reconciliation.retry_in }} s.
            </template>
            <template v-else-if="reconciliation.status === 'incomplete'">
                Pixelforge's answer
                {{
                    [
                        reconciliation.missing > 0
                            ? `left out ${days(reconciliation.missing)}`
                            : '',
                        reconciliation.repeated > 0
                            ? `listed ${days(reconciliation.repeated)} more than once`
                            : '',
                    ]
                        .filter(Boolean)
                        .join(' and ')
                }}
                of this range, so these numbers are unchecked.
            </template>
            <template v-else>
                Pixelforge did not answer, so these numbers are unchecked. Try
                again in a moment.
            </template>
        </p>
    </section>
</template>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, CircleX, RefreshCw } from '@lucide/vue';
import { useIntervalFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { days, usageCheckSummary } from '@/lib/usageCheck';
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

/** The page announces the verdict in its own live region, which outlives this component; it says "checking" too. */
const emit = defineEmits<{ checking: [active: boolean] }>();

const checking = ref(false);

/** Free while our records are unchanged: the server reuses Pixelforge's answer for a minute. */
function checkAgain(): void {
    router.reload({
        only: ['reconciliation'],
        onStart: () => {
            checking.value = true;
            emit('checking', true);
        },
        onFinish: () => {
            checking.value = false;
            emit('checking', false);
        },
    });
}

const verdict = computed(() => {
    if (props.reconciliation.status !== 'checked') {
        return 'unchecked';
    }

    return props.reconciliation.differing === 0 ? 'match' : 'differs';
});

const tone = {
    match: 'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-100',
    differs: 'border-destructive/40 bg-destructive/5',
    unchecked:
        'border-amber-200 bg-amber-50 text-amber-950 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100',
} as const;

const unlisted = computed(() =>
    props.reconciliation.status === 'checked'
        ? props.reconciliation.compared - props.reconciliation.days.length
        : 0,
);

/** Which way the differing days lean, from the sign the server put on each difference: ours minus Pixelforge's. */
const leans = computed(() => {
    const differences =
        props.reconciliation.status === 'checked'
            ? props.reconciliation.days.map((day) => day.difference ?? '')
            : [];

    return {
        oursHigher: differences.some((difference) =>
            difference.startsWith('+'),
        ),
        theirsHigher: differences.some((difference) =>
            difference.startsWith('−'),
        ),
    };
});

// "Try again in 42 s" counts down to the moment the server said a check is allowed again. Display only: the server
// still decides, and "Check again" stays available.
const retryAt = ref(0);
const now = ref(Date.now());
const clock = useIntervalFn(
    () => {
        now.value = Date.now();

        if (now.value >= retryAt.value) {
            clock.pause();
        }
    },
    1000,
    { immediate: false },
);
watch(
    () => props.reconciliation,
    (reconciliation) => {
        if (reconciliation.status === 'too_often') {
            now.value = Date.now();
            retryAt.value = now.value + reconciliation.retry_in * 1000;
            clock.resume();
        }
    },
    { immediate: true },
);
const retryIn = computed(() =>
    Math.max(0, Math.ceil((retryAt.value - now.value) / 1000)),
);
</script>

<template>
    <section
        aria-labelledby="usage-check"
        :aria-busy="checking || undefined"
        class="rounded-xl border p-4"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-3xl space-y-1">
                <h2 id="usage-check" class="font-semibold">
                    Check against Pixelforge
                </h2>
                <p class="text-sm text-muted-foreground">
                    Pixelforge's own record of what it billed this app's API key
                    (<code class="text-xs">GET /v1/usage</code>), next to the
                    provider cost we recorded, for each UTC day. The two should
                    be exactly equal, to the nanodollar ($0.000000001).
                </p>
            </div>
            <Button
                variant="outline"
                size="sm"
                :disabled="checking || blocked"
                @click="checkAgain"
            >
                <RefreshCw
                    :class="{ 'motion-safe:animate-spin': checking }"
                    aria-hidden="true"
                />
                {{ checking ? 'Checking…' : 'Check again' }}
            </Button>
        </div>

        <div
            class="mt-4 flex gap-3 rounded-lg border px-4 py-3 text-sm"
            :class="tone[verdict]"
        >
            <CircleCheck
                v-if="verdict === 'match'"
                class="mt-0.5 size-4 shrink-0 text-emerald-700 dark:text-emerald-400"
                aria-hidden="true"
            />
            <CircleX
                v-else-if="verdict === 'differs'"
                class="mt-0.5 size-4 shrink-0 text-destructive dark:text-red-400"
                aria-hidden="true"
            />
            <CircleAlert
                v-else
                class="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400"
                aria-hidden="true"
            />
            <div class="min-w-0 space-y-1.5">
                <p
                    class="font-medium"
                    :class="{
                        'text-destructive dark:text-red-400':
                            verdict === 'differs',
                    }"
                >
                    {{ usageCheckSummary(reconciliation) }}
                </p>

                <template v-if="reconciliation.status === 'checked'">
                    <p>
                        Pixelforge answered at
                        <span class="tabular-nums">{{
                            reconciliation.checked_at
                        }}</span
                        >.
                    </p>
                    <template v-if="reconciliation.differing > 0">
                        <p v-if="reconciliation.in_flight > 0">
                            {{
                                reconciliation.in_flight === 1
                                    ? '1 generation is'
                                    : `${reconciliation.in_flight} generations are`
                            }}
                            in flight right now, across all dates, including any
                            still being sent to Pixelforge. Pixelforge can bill
                            a successful generation before it shows up in our
                            records, so a difference on a recent day may clear
                            when you check again later.
                        </p>
                        <p>
                            If a day still differs, compare that UTC day for
                            this app's API key in the Pixelforge dashboard with
                            our records. A day's total alone cannot say which
                            generation is off. Possible causes:
                        </p>
                        <ul class="list-disc space-y-1 pl-5">
                            <li v-if="leans.theirsHigher">
                                <span class="font-medium"
                                    >Pixelforge billed more:</span
                                >
                                a generation we have not recorded as succeeded
                                yet, a different cost for one we did record, or
                                another app using the same API key.
                            </li>
                            <li v-if="leans.oursHigher">
                                <span class="font-medium"
                                    >We recorded more:</span
                                >
                                a cost Pixelforge did not bill, or a different
                                cost for the same generation.
                            </li>
                        </ul>
                    </template>
                </template>

                <template v-else>
                    <p v-if="reconciliation.status === 'too_often'">
                        Usage requests share Pixelforge's request limit with
                        image generation, so this page paces them. Nothing
                        retries on its own.
                        <span class="font-medium tabular-nums">{{
                            retryIn > 0
                                ? `You can press Check again in ${retryIn}\u00a0s.`
                                : 'You can press Check again now.'
                        }}</span>
                    </p>
                    <p v-else-if="reconciliation.status === 'incomplete'">
                        Its answer
                        {{
                            [
                                reconciliation.missing > 0
                                    ? `left out ${days(reconciliation.missing)} of this range`
                                    : '',
                                reconciliation.repeated > 0
                                    ? `contained ${reconciliation.repeated} duplicate day ${reconciliation.repeated === 1 ? 'entry' : 'entries'}`
                                    : '',
                            ]
                                .filter(Boolean)
                                .join(' and ')
                        }}, so there is nothing reliable to compare. Press Check
                        again; if it keeps happening, compare with the
                        Pixelforge dashboard.
                    </p>
                    <p v-else>
                        Press Check again to retry. If it keeps failing, the
                        server log has the error.
                    </p>
                    <p>
                        Our own numbers on this page are still shown; only the
                        comparison is missing.
                    </p>
                </template>
            </div>
        </div>

        <p class="mt-2 text-xs text-muted-foreground">
            Check again compares our current records again. While they are
            unchanged, it may reuse Pixelforge's answer from the last minute
            instead of asking again.
        </p>

        <template v-if="reconciliation.status === 'checked'">
            <!-- On a phone each day stacks its two amounts, so the digits line up for comparison without scrolling. -->
            <ul
                v-if="reconciliation.days.length > 0"
                class="mt-4 divide-y text-sm sm:hidden"
                aria-label="Comparison by UTC day"
            >
                <li
                    v-for="day in reconciliation.days"
                    :key="day.date"
                    class="py-3"
                >
                    <p
                        class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                    >
                        <span class="font-medium tabular-nums">{{
                            day.date
                        }}</span>
                        <span
                            v-if="day.matches"
                            class="inline-flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400"
                        >
                            <CircleCheck class="size-4" aria-hidden="true" />
                            Match
                        </span>
                        <span
                            v-else
                            class="inline-flex items-center gap-1.5 font-medium text-destructive dark:text-red-400"
                        >
                            <CircleX class="size-4" aria-hidden="true" />
                            Off by
                            <span class="tabular-nums">{{
                                day.difference
                            }}</span>
                        </span>
                    </p>
                    <dl
                        class="mt-1 grid grid-cols-[1fr_auto] gap-x-4 text-muted-foreground"
                    >
                        <dt>Pixelforge billed (USD)</dt>
                        <dd class="text-right text-foreground tabular-nums">
                            {{ day.pixelforge ?? 'Not reported' }}
                        </dd>
                        <dt>We recorded (USD)</dt>
                        <dd class="text-right text-foreground tabular-nums">
                            {{ day.ours }}
                        </dd>
                    </dl>
                    <p
                        v-if="!day.matches"
                        class="mt-1 text-xs text-muted-foreground"
                    >
                        {{
                            day.difference?.startsWith('+')
                                ? 'We recorded more'
                                : 'Pixelforge billed more'
                        }}
                    </p>
                </li>
            </ul>

            <div
                v-if="reconciliation.days.length > 0"
                class="mt-4 hidden overflow-x-auto rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-foreground sm:block"
                tabindex="0"
                role="region"
                aria-label="Comparison by UTC day"
            >
                <table class="w-full text-sm whitespace-nowrap">
                    <caption class="sr-only">
                        Provider cost per UTC day: what Pixelforge billed, what
                        we recorded, and whether they match. Amounts in USD.
                    </caption>
                    <thead>
                        <tr class="border-b text-left text-muted-foreground">
                            <th scope="col" class="py-2 pr-6 font-medium">
                                UTC day
                            </th>
                            <th
                                scope="col"
                                class="py-2 pr-6 text-right font-medium"
                            >
                                Pixelforge billed (USD)
                            </th>
                            <th
                                scope="col"
                                class="py-2 pr-6 text-right font-medium"
                            >
                                We recorded (USD)
                            </th>
                            <th scope="col" class="w-full py-2 font-medium">
                                Result
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="day in reconciliation.days"
                            :key="day.date"
                            class="border-b last:border-0"
                            :class="{ 'bg-destructive/5': !day.matches }"
                        >
                            <th
                                scope="row"
                                class="py-2 pr-6 text-left font-normal tabular-nums"
                            >
                                {{ day.date }}
                            </th>
                            <td class="py-2 pr-6 text-right tabular-nums">
                                {{ day.pixelforge ?? 'Not reported' }}
                            </td>
                            <td class="py-2 pr-6 text-right tabular-nums">
                                {{ day.ours }}
                            </td>
                            <td class="py-2">
                                <span
                                    v-if="day.matches"
                                    class="inline-flex items-center gap-1.5 text-emerald-700 dark:text-emerald-400"
                                >
                                    <CircleCheck
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    Match
                                </span>
                                <template v-else>
                                    <span
                                        class="inline-flex items-center gap-1.5 font-medium text-destructive dark:text-red-400"
                                    >
                                        <CircleX
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        Off by
                                        <span class="tabular-nums">{{
                                            day.difference
                                        }}</span>
                                    </span>
                                    <span
                                        class="block pl-5.5 text-xs text-muted-foreground"
                                        >{{
                                            day.difference?.startsWith('+')
                                                ? 'We recorded more'
                                                : 'Pixelforge billed more'
                                        }}</span
                                    >
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="mt-2 text-xs text-muted-foreground">
                <template v-if="reconciliation.days.length === 0">
                    No usage on either side in this range, so there is nothing
                    to list.
                </template>
                <template v-else-if="unlisted > 0">
                    {{ days(unlisted) }} without usage on either side
                    {{ unlisted === 1 ? 'is' : 'are' }} not listed.
                </template>
            </p>
        </template>
    </section>
</template>

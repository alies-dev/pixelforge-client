<script setup lang="ts">
import { Deferred, Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { ChartColumn, TrendingDown } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import SpendCells from '@/components/admin/SpendCells.vue';
import UsageCheck from '@/components/admin/UsageCheck.vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { TooltipProvider } from '@/components/ui/tooltip';
import { usageCheckSummary } from '@/lib/usageCheck';
import { report as adminReport } from '@/routes/admin';
import { SPEND_COLUMNS } from '@/types/report';
import type {
    Reconciliation,
    Report,
    ReportRange,
    ReportUser,
} from '@/types/report';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: adminReport() }],
    },
});

/** Every amount, total and loss flag comes from the server: the browser does no money math. */
const props = defineProps<{
    range: ReportRange;
    report: Report;
    /** Loaded by a second request, the only one that asks Pixelforge. */
    reconciliation?: Reconciliation;
}>();

const page = usePage();

function userLabel(user: ReportUser): string {
    return user === null ? 'Deleted users' : `${user.name} #${user.id}`;
}

const rangeLabel = computed(() =>
    props.range.from === props.range.to
        ? props.range.from
        : `${props.range.from} to ${props.range.to}`,
);

/** The widest preset, offered from the empty state unless it is the range on screen. */
const widest = computed(() => {
    const preset = props.range.presets.at(-1);

    return preset &&
        (preset.from !== props.range.from || preset.to !== props.range.to)
        ? preset
        : undefined;
});

const hasDeletedUsers = computed(() =>
    props.report.users.some((row) => row.user === null),
);

/** Any red row, read from the server's loss flags: a user can lose on one day and still profit over the range. */
const hasLoss = computed(() =>
    props.report.days.some(
        (day) => day.total.loss || day.users.some((row) => row.loss),
    ),
);

// One live region for the check, outside <Deferred>, so it exists before the first verdict arrives and screen readers
// hear it; a region created together with its text is often skipped.
const checkingAgain = ref(false);
const checkAnnouncement = computed(() => {
    if (checkingAgain.value) {
        return 'Checking with Pixelforge.';
    }

    return props.reconciliation ? usageCheckSummary(props.reconciliation) : '';
});

// A full visit to the report (Show, a preset, even the same URL again) supersedes the snapshot on screen. Comparisons
// loading for that snapshot are cancelled when it starts; none can start while it is pending ("Check again" is
// disabled); and any still in flight are cancelled again right before its response is applied. So a late answer can
// never put an older table and verdict back.
const fullVisitPending = ref(false);
const stopListening: VoidFunction[] = [];

function cancelComparisons(): void {
    router.cancelAll({ async: true, prefetch: false, sync: false });
}

onMounted(() => {
    stopListening.push(
        router.on('before', (event) => {
            if (!event.detail.visit.async) {
                cancelComparisons();
            }
        }),
        router.on('start', (event) => {
            if (!event.detail.visit.async) {
                fullVisitPending.value = true;
            }
        }),
        router.on('beforeUpdate', () => {
            if (fullVisitPending.value) {
                cancelComparisons();
            }
        }),
        router.on('finish', (event) => {
            if (!event.detail.visit.async) {
                fullVisitPending.value = false;
            }
        }),
    );
});

onUnmounted(() => stopListening.forEach((stop) => stop()));

/** The theme's focus ring is too faint on white; this outline contrasts with the page in both themes. */
const focusOutline =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-foreground';

/** Wide tables scroll sideways inside their frame; the frame takes focus so a keyboard can scroll it too. */
const scrollFrame = `overflow-x-auto rounded-xl border ${focusOutline}`;

/** Bounds a user label, so even an unbroken 255-character name wraps instead of pushing the amounts away. */
const userCell =
    'block max-w-48 min-w-32 whitespace-normal [overflow-wrap:anywhere] sm:max-w-80';
</script>

<template>
    <Head title="Admin report" />

    <TooltipProvider :delay-duration="150">
        <div class="flex flex-col gap-8 p-4">
            <header class="max-w-3xl space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">
                    Admin report
                </h1>
                <p class="text-sm text-muted-foreground">
                    For operators: what users paid us, the provider cost we
                    recorded for their images, and the profit in between, for
                    each UTC day and each user. The check below holds that
                    recorded cost against what Pixelforge says it billed.
                </p>
            </header>

            <!-- On a refused range the form keeps what was typed and shows why; a refused URL opened directly lands on
                 a valid report with the same message from the shared page errors. -->
            <Form
                v-bind="adminReport.form()"
                :options="{ preserveState: 'errors' }"
                class="flex flex-col gap-2"
                v-slot="{ errors, processing }"
            >
                <div class="flex flex-wrap items-start gap-3">
                    <div class="grid gap-1.5">
                        <Label for="from">From (UTC day)</Label>
                        <Input
                            id="from"
                            name="from"
                            type="date"
                            :default-value="range.from"
                            required
                            aria-describedby="range-errors range-help"
                            :aria-invalid="
                                (errors.from ?? page.props.errors.from)
                                    ? true
                                    : undefined
                            "
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="to">To (UTC day)</Label>
                        <Input
                            id="to"
                            name="to"
                            type="date"
                            :default-value="range.to"
                            required
                            aria-describedby="range-errors range-help"
                            :aria-invalid="
                                (errors.to ?? page.props.errors.to)
                                    ? true
                                    : undefined
                            "
                        />
                    </div>
                    <Button type="submit" class="mt-6" :disabled="processing"
                        >Show</Button
                    >
                    <nav
                        aria-label="Preset ranges"
                        class="mt-6 flex h-9 flex-wrap items-center gap-x-4 text-sm"
                    >
                        <Link
                            v-for="preset in range.presets"
                            :key="preset.label"
                            :href="
                                adminReport({
                                    query: { from: preset.from, to: preset.to },
                                })
                            "
                            :aria-current="
                                preset.from === range.from &&
                                preset.to === range.to
                                    ? 'true'
                                    : undefined
                            "
                            :class="focusOutline"
                            class="rounded-sm underline-offset-4 hover:underline aria-[current]:font-semibold"
                        >
                            {{ preset.label }}
                        </Link>
                    </nav>
                </div>
                <!-- Below the whole row, so a long reason never stretches one date field; announced when it appears. -->
                <div id="range-errors" aria-live="polite">
                    <InputError
                        :message="errors.from ?? page.props.errors.from"
                    />
                    <InputError :message="errors.to ?? page.props.errors.to" />
                </div>
                <p id="range-help" class="text-xs text-muted-foreground">
                    Both days are included. Up to {{ range.max_days }} days, the
                    most Pixelforge reports at a time.
                </p>
            </Form>

            <section aria-labelledby="totals" class="flex flex-col gap-3">
                <div
                    class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
                >
                    <h2 id="totals" class="font-semibold">
                        Totals for
                        <span class="tabular-nums">{{ rangeLabel }}</span>
                    </h2>
                    <p class="text-xs text-muted-foreground">
                        From our records as of
                        <span class="tabular-nums">{{ report.as_of }}</span>
                    </p>
                </div>
                <dl class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <div
                        v-for="column in SPEND_COLUMNS"
                        :key="column.key"
                        class="flex flex-col rounded-xl border p-4"
                    >
                        <dt class="text-sm font-medium">
                            {{ column.label }}
                        </dt>
                        <dd
                            class="mt-1 text-2xl font-semibold"
                            :class="{
                                'text-destructive dark:text-red-400':
                                    column.key === 'profit' &&
                                    report.total.loss,
                            }"
                        >
                            <TrendingDown
                                v-if="
                                    column.key === 'profit' && report.total.loss
                                "
                                class="mr-1 inline size-5 align-baseline"
                                aria-hidden="true"
                            />
                            <PriceWithExact :price="report.total[column.key]" />
                        </dd>
                        <dd class="mt-1 text-xs text-muted-foreground">
                            {{
                                column.key === 'profit' && report.total.loss
                                    ? 'A loss: one or more charges were capped at the quoted maximum, below our recorded provider cost.'
                                    : column.description
                            }}
                        </dd>
                    </div>
                    <div class="flex flex-col rounded-xl border p-4">
                        <dt class="text-sm font-medium">Images</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">
                            {{ report.total.generations }}
                        </dd>
                        <dd class="mt-1 text-xs text-muted-foreground">
                            Succeeded only. Failed ones are free and not
                            counted.
                        </dd>
                    </div>
                </dl>
            </section>

            <p role="status" class="sr-only">{{ checkAnnouncement }}</p>

            <Deferred data="reconciliation">
                <template #fallback>
                    <section
                        aria-busy="true"
                        aria-labelledby="usage-check-loading"
                        class="rounded-xl border p-4"
                    >
                        <h2 id="usage-check-loading" class="font-semibold">
                            Check against Pixelforge
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Asking Pixelforge what it billed for these days. Our
                            numbers above are already shown; they may update
                            when the check arrives, so the verdict always
                            describes the numbers on screen.
                        </p>
                        <Skeleton
                            v-for="row in 3"
                            :key="row"
                            class="mt-3 h-5 w-full"
                        />
                    </section>
                </template>
                <UsageCheck
                    v-if="reconciliation"
                    :reconciliation="reconciliation"
                    :blocked="fullVisitPending"
                    @checking="(active) => (checkingAgain = active)"
                />
            </Deferred>

            <div
                v-if="report.days.length === 0"
                class="flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                <ChartColumn class="size-8" aria-hidden="true" />
                <p class="font-medium text-foreground">
                    No succeeded images in our records for these days.
                </p>
                <p class="max-w-md">
                    Only succeeded images count, on the UTC day Pixelforge
                    finished them.
                    <template v-if="widest">
                        Try another range, such as
                        <Link
                            :href="
                                adminReport({
                                    query: { from: widest.from, to: widest.to },
                                })
                            "
                            :class="focusOutline"
                            class="rounded-sm text-foreground underline underline-offset-4"
                            >{{ widest.label.toLowerCase() }}</Link
                        >.
                    </template>
                </p>
            </div>

            <template v-else>
                <section aria-labelledby="by-day" class="flex flex-col gap-2">
                    <div>
                        <h2 id="by-day" class="font-semibold">
                            By day and user
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Each UTC day's total, newest first, then each user's
                            share of it.
                            <span class="sm:hidden"
                                >Swipe the table sideways for every
                                column.</span
                            >
                        </p>
                    </div>
                    <div
                        :class="scrollFrame"
                        tabindex="0"
                        role="region"
                        aria-labelledby="by-day"
                    >
                        <table
                            class="w-full text-sm whitespace-nowrap"
                            aria-labelledby="by-day"
                        >
                            <thead>
                                <tr class="border-b text-muted-foreground">
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-left font-medium"
                                    >
                                        UTC day and user
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-right font-medium"
                                    >
                                        Images
                                    </th>
                                    <th
                                        v-for="column in SPEND_COLUMNS"
                                        :key="column.key"
                                        scope="col"
                                        class="px-4 py-2 text-right font-medium"
                                    >
                                        {{ column.label }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                v-for="day in report.days"
                                :key="day.date"
                                class="border-b"
                            >
                                <tr class="bg-muted/50 font-medium">
                                    <th
                                        scope="row"
                                        class="px-4 py-2 text-left font-medium tabular-nums"
                                    >
                                        {{ day.date }}
                                        <span
                                            class="font-normal text-muted-foreground"
                                            >day total</span
                                        >
                                    </th>
                                    <SpendCells :totals="day.total" />
                                </tr>
                                <tr
                                    v-for="row in day.users"
                                    :key="row.user?.id ?? 'deleted'"
                                >
                                    <th
                                        scope="row"
                                        class="py-2 pr-4 pl-8 text-left font-normal"
                                    >
                                        <span :class="userCell">{{
                                            userLabel(row.user)
                                        }}</span>
                                    </th>
                                    <SpendCells :totals="row" />
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="font-semibold">
                                    <th scope="row" class="px-4 py-2 text-left">
                                        Total
                                    </th>
                                    <SpendCells :totals="report.total" />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>

                <section aria-labelledby="by-user" class="flex flex-col gap-2">
                    <div>
                        <h2 id="by-user" class="font-semibold">By user</h2>
                        <p class="text-sm text-muted-foreground">
                            Each user's total for the whole range.
                            <span class="sm:hidden"
                                >Swipe the table sideways for every
                                column.</span
                            >
                        </p>
                    </div>
                    <div
                        :class="scrollFrame"
                        tabindex="0"
                        role="region"
                        aria-labelledby="by-user"
                    >
                        <table
                            class="w-full text-sm whitespace-nowrap"
                            aria-labelledby="by-user"
                        >
                            <thead>
                                <tr class="border-b text-muted-foreground">
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-left font-medium"
                                    >
                                        User
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-right font-medium"
                                    >
                                        Images
                                    </th>
                                    <th
                                        v-for="column in SPEND_COLUMNS"
                                        :key="column.key"
                                        scope="col"
                                        class="px-4 py-2 text-right font-medium"
                                    >
                                        {{ column.label }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in report.users"
                                    :key="row.user?.id ?? 'deleted'"
                                    class="border-b last:border-0"
                                >
                                    <th
                                        scope="row"
                                        class="px-4 py-2 text-left font-normal"
                                    >
                                        <span :class="userCell">{{
                                            userLabel(row.user)
                                        }}</span>
                                    </th>
                                    <SpendCells :totals="row" />
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <ul
                    aria-label="How to read these tables"
                    class="-mt-4 list-disc space-y-1 pl-5 text-xs text-muted-foreground"
                >
                    <li>
                        Amounts are rounded to the cent. Hover over or focus an
                        amount to see it exactly, to the nanodollar.
                    </li>
                    <li>
                        Totals add up the exact amounts, so rounded rows need
                        not add up to their rounded total.
                    </li>
                    <li v-if="hasLoss">
                        A red amount with a downward arrow is a loss: one or
                        more charges were capped at the quoted maximum, below
                        our recorded provider cost.
                    </li>
                    <li>
                        Users are named by name and account number, never by
                        email.
                        <template v-if="hasDeletedUsers">
                            "Deleted users" combines the accounts deleted since;
                            their images and money stay in every total.
                        </template>
                    </li>
                </ul>
            </template>
        </div>
    </TooltipProvider>
</template>

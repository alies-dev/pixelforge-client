<script setup lang="ts">
import { Deferred, Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import SpendCells from '@/components/admin/SpendCells.vue';
import UsageCheck from '@/components/admin/UsageCheck.vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { TooltipProvider } from '@/components/ui/tooltip';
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
defineProps<{
    range: ReportRange;
    report: Report;
    /** Loaded by a second request, the only one that asks Pixelforge. */
    reconciliation?: Reconciliation;
}>();

const page = usePage();

function userLabel(user: ReportUser): string {
    return user === null ? 'Deleted users' : `${user.name} #${user.id}`;
}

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
</script>

<template>
    <Head title="Admin report" />

    <TooltipProvider :delay-duration="150">
        <div class="flex flex-col gap-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-x-6">
                <Heading
                    title="Admin report"
                    description="What users were charged, what Pixelforge charged us, and what is left."
                />
                <p class="text-sm text-muted-foreground">
                    Days are UTC, like Pixelforge's billing days. Our records as
                    of
                    <span class="tabular-nums">{{ report.as_of }}</span>.
                </p>
            </div>

            <!-- On a refused range the form keeps what was typed and shows why; a refused URL opened directly lands on
                 a valid report with the same message from the shared page errors. -->
            <Form
                v-bind="adminReport.form()"
                :options="{ preserveState: 'errors' }"
                class="flex flex-wrap items-start gap-3"
                v-slot="{ errors, processing }"
            >
                <div class="grid gap-1.5">
                    <Label for="from">From</Label>
                    <Input
                        id="from"
                        name="from"
                        type="date"
                        :default-value="range.from"
                        required
                        :aria-invalid="
                            (errors.from ?? page.props.errors.from)
                                ? true
                                : undefined
                        "
                    />
                    <InputError
                        :message="errors.from ?? page.props.errors.from"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="to">To</Label>
                    <Input
                        id="to"
                        name="to"
                        type="date"
                        :default-value="range.to"
                        required
                        :aria-invalid="
                            (errors.to ?? page.props.errors.to)
                                ? true
                                : undefined
                        "
                    />
                    <InputError
                        class="max-w-xs"
                        :message="errors.to ?? page.props.errors.to"
                    />
                </div>
                <Button type="submit" class="mt-6" :disabled="processing"
                    >Show</Button
                >
                <nav
                    aria-label="Preset ranges"
                    class="mt-6 flex h-9 items-center gap-4 text-sm"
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
                            preset.from === range.from && preset.to === range.to
                                ? 'true'
                                : undefined
                        "
                        class="underline-offset-4 hover:underline aria-[current]:font-semibold"
                    >
                        {{ preset.label }}
                    </Link>
                </nav>
            </Form>

            <dl class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <div
                    v-for="column in SPEND_COLUMNS"
                    :key="column.key"
                    class="rounded-xl border p-4"
                >
                    <dt class="text-sm text-muted-foreground">
                        {{ column.label }}
                    </dt>
                    <dd
                        class="mt-1 text-2xl font-semibold"
                        :class="{
                            'text-destructive':
                                column.key === 'profit' && report.total.loss,
                        }"
                    >
                        <PriceWithExact :price="report.total[column.key]" />
                    </dd>
                </div>
                <div class="rounded-xl border p-4">
                    <dt class="text-sm text-muted-foreground">Images</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums">
                        {{ report.total.generations }}
                    </dd>
                </div>
            </dl>

            <Deferred data="reconciliation">
                <template #fallback>
                    <section
                        aria-busy="true"
                        aria-label="Provider cost vs Pixelforge"
                        class="rounded-xl border p-4"
                    >
                        <p class="font-semibold">Provider cost vs Pixelforge</p>
                        <p class="text-sm text-muted-foreground">
                            Asking Pixelforge…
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
                />
            </Deferred>

            <p
                v-if="report.days.length === 0"
                class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                No images were generated in this range.
            </p>

            <template v-else>
                <section aria-labelledby="by-day">
                    <h2 id="by-day" class="mb-2 font-semibold">
                        By day and user
                    </h2>
                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm">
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
                                            >(day total)</span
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
                                        {{ userLabel(row.user) }}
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
                    <p class="mt-2 text-xs text-muted-foreground">
                        Totals add up exact amounts, so rounded cells need not
                        add up to their rounded total. Hover an amount for its
                        exact value.
                    </p>
                </section>

                <section aria-labelledby="by-user">
                    <h2 id="by-user" class="mb-2 font-semibold">By user</h2>
                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm">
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
                                        {{ userLabel(row.user) }}
                                    </th>
                                    <SpendCells :totals="row" />
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>
        </div>
    </TooltipProvider>
</template>

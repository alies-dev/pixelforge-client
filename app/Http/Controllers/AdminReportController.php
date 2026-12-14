<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminReportRequest;
use App\Pixelforge\PixelforgeError;
use App\Reports\SpendReport;
use App\Reports\UsageReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The operators' page: charged, provider cost and profit per UTC day and user, checked against GET /v1/usage. */
final class AdminReportController
{
    public function __invoke(AdminReportRequest $request, UsageReconciliation $reconciliation): Response|RedirectResponse
    {
        [$from, $to] = $request->range();

        if (! $request->filled('from')) {
            // The default range is resolved once and kept in the URL, so every later check covers the days shown,
            // even after midnight UTC.
            return to_route('admin.report', ['from' => $from->toDateString(), 'to' => $to->toDateString()]);
        }

        $spend = null;
        // One aggregate per request: the deferred comparison re-sends the report it compared, so the verdict on screen
        // always certifies the numbers next to it.
        $snapshot = function () use (&$spend, $from, $to): SpendReport {
            return $spend ??= SpendReport::between($from, $to);
        };

        return Inertia::render('admin/Report', [
            'range' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'max_days' => AdminReportRequest::MAX_DAYS,
                'presets' => AdminReportRequest::presets(),
            ],
            'report' => Inertia::always(fn (): array => [
                ...$snapshot()->toArray(),
                'as_of' => now()->utc()->format('Y-m-d H:i:s').' UTC',
            ]),
            // Loaded by a second request once the page shows: the only place the page calls Pixelforge, so a slow or
            // failing Pixelforge never holds back our own numbers.
            'reconciliation' => Inertia::defer(fn (): array => $this->reconcile($reconciliation, $snapshot(), $from, $to)),
        ]);
    }

    /** @return array<string, mixed> */
    private function reconcile(UsageReconciliation $reconciliation, SpendReport $report, CarbonImmutable $from, CarbonImmutable $to): array
    {
        try {
            return $reconciliation->forPage($report->providerCostByDay(), $from, $to);
        } catch (ConnectionException|PixelforgeError $exception) {
            // Not Inertia's rescue: that would show our own bugs as "Pixelforge did not answer" too.
            report($exception);

            return ['status' => 'unavailable'];
        }
    }
}

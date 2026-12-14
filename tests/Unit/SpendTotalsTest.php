<?php

use App\Reports\SpendTotals;

it('takes profit as the recorded charge minus the provider cost', function (int $charged, int $cost, array $profit, bool $loss) {
    $shown = (new SpendTotals(1, $charged, $cost))->toArray();

    expect($shown['profit'])->toBe($profit)->and($shown['loss'])->toBe($loss);
})->with([
    'the worked example, 25% rounded up' => [457_781_250, 366_225_000, ['amount' => '≈ $0.09', 'exact' => '$0.091556250'], false],
    'capped at the quote, still profitable' => [400_000_000, 366_225_000, ['amount' => '≈ $0.03', 'exact' => '$0.033775000'], false],
    'capped below the cost' => [300_000_000, 366_225_000, ['amount' => '≈ −$0.07', 'exact' => '−$0.066225000'], true],
    'nothing' => [0, 0, ['amount' => '$0.00', 'exact' => '$0.000000000'], false],
]);

it('adds every field, and adding nothing changes nothing', function () {
    $totals = new SpendTotals(2, 457_781_250, 366_225_000);

    expect($totals->plus(new SpendTotals(3, 5, 4)))->toEqual(new SpendTotals(5, 457_781_255, 366_225_004))
        ->and($totals->plus(new SpendTotals))->toEqual($totals);
});

it('formats totals from summed nanodollars, never from rounded cells', function () {
    $cell = new SpendTotals(1, 4_999_999, 0);
    $total = $cell->plus($cell)->plus($cell);

    expect($cell->toArray()['charged'])->toBe(['amount' => '< $0.01', 'exact' => '$0.004999999'])
        ->and($total->toArray()['charged'])->toBe(['amount' => '≈ $0.01', 'exact' => '$0.014999997']);
});

it('shows a profit that is not the difference of the rounded cells', function () {
    $twoWorkedExamples = (new SpendTotals(1, 457_781_250, 366_225_000))->plus(new SpendTotals(1, 457_781_250, 366_225_000));

    expect($twoWorkedExamples->toArray())->toBe([
        'generations' => 2,
        'charged' => ['amount' => '≈ $0.92', 'exact' => '$0.915562500'],
        'provider_cost' => ['amount' => '≈ $0.73', 'exact' => '$0.732450000'],
        // $0.92 − $0.73 would say $0.19.
        'profit' => ['amount' => '≈ $0.18', 'exact' => '$0.183112500'],
        'loss' => false,
    ]);
});

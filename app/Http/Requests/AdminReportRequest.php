<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The admin report's range: two whole UTC days, both given or both absent (the last 30 days). */
final class AdminReportRequest extends FormRequest
{
    /** GET /v1/usage answers at most 92 days per request, and the page sends one. */
    public const int MAX_DAYS = 92;

    private const int DEFAULT_DAYS = 30;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'to.after_or_equal' => 'The end date must not be before the start date.',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->filled('from') && self::tooLong($this->string('from')->value(), $this->string('to')->value())) {
                    $validator->errors()->add('to', 'Choose at most '.self::MAX_DAYS.' days: Pixelforge reports usage for at most '.self::MAX_DAYS.' days at a time.');
                }
            },
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} Inclusive UTC dates. */
    public function range(): array
    {
        if ($this->filled('from')) {
            return [self::day($this->string('from')->value()), self::day($this->string('to')->value())];
        }

        return self::defaultRange();
    }

    /** @return array{CarbonImmutable, CarbonImmutable} The last 30 UTC days, today included. */
    private static function defaultRange(): array
    {
        $today = now()->utc()->startOfDay();

        return [$today->subDays(self::DEFAULT_DAYS - 1), $today];
    }

    /**
     * Where a refused range goes: back to the report the operator was looking at when that was a valid dated report,
     * else to the default dated report. Never off the page, and never back to the refused URL itself, which would loop.
     */
    protected function getRedirectUrl(): string
    {
        $previous = url()->previous();
        $page = route('admin.report');
        parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
        $from = $query['from'] ?? null;
        $to = $query['to'] ?? null;

        $valid = str_starts_with($previous, "{$page}?")
            && is_string($from) && is_string($to)
            && validator(['from' => $from, 'to' => $to], $this->rules())->passes()
            && ! self::tooLong($from, $to);

        if ($valid) {
            return $previous;
        }

        [$from, $to] = self::defaultRange();

        return route('admin.report', ['from' => $from->toDateString(), 'to' => $to->toDateString()]);
    }

    private static function tooLong(string $from, string $to): bool
    {
        return self::day($to)->gt(self::day($from)->addDays(self::MAX_DAYS - 1));
    }

    /** @return list<array{label: string, from: string, to: string}> */
    public static function presets(): array
    {
        $today = now()->utc()->startOfDay();

        return array_map(fn (int $days): array => [
            'label' => "Last {$days} days",
            'from' => $today->subDays($days - 1)->toDateString(),
            'to' => $today->toDateString(),
        ], [7, self::DEFAULT_DAYS, self::MAX_DAYS]);
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC')->startOfDay();
    }
}

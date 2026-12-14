/** An amount formatted by the server: cents to show, the exact nanodollar amount for the tooltip. */
export type Money = {
    amount: string;
    exact: string;
};

export type SpendTotals = {
    generations: number;
    charged: Money;
    provider_cost: Money;
    profit: Money;
    /** Set by the server, so the page colours a loss without parsing a string. */
    loss: boolean;
};

/** The money columns of every report table, in order, with the plain-words meaning the totals show under each. */
export const SPEND_COLUMNS = [
    {
        key: 'charged',
        label: 'Charged',
        description: 'What users paid for their images, markup included.',
    },
    {
        key: 'provider_cost',
        label: 'Provider cost',
        description:
            "The provider cost we recorded for them, from Pixelforge's token counts and rates.",
    },
    {
        key: 'profit',
        label: 'Profit',
        description: 'Charged minus recorded provider cost.',
    },
] as const;

/** Null for the one row that merges every deleted account. */
export type ReportUser = { id: number; name: string } | null;

export type UserSpend = SpendTotals & { user: ReportUser };

export type DaySpend = {
    date: string;
    total: SpendTotals;
    users: UserSpend[];
};

/** One snapshot of our records; the comparison loaded later re-sends the one it compared. */
export type Report = {
    /** Newest first. */
    days: DaySpend[];
    users: UserSpend[];
    total: SpendTotals;
    /** When our records were read, "2026-12-07 23:37:54 UTC". */
    as_of: string;
};

export type ReportRange = {
    from: string;
    to: string;
    /** The longest range one GET /v1/usage request covers, so the longest the page accepts. */
    max_days: number;
    presets: { label: string; from: string; to: string }[];
};

/** One UTC day of the comparison, in exact nine-decimal USD. */
export type UsageDay = {
    date: string;
    /** Null when Pixelforge did not report the day. */
    pixelforge: string | null;
    ours: string;
    /** Ours minus Pixelforge's, signed; null when they match. */
    difference: string | null;
    matches: boolean;
};

export type Reconciliation =
    | {
          status: 'checked';
          checked_at: string;
          compared: number;
          differing: number;
          in_flight: number;
          days: UsageDay[];
      }
    | { status: 'too_often'; retry_in: number }
    /** Pixelforge's answer must have exactly one row for each day of the range. */
    | { status: 'incomplete'; missing: number; repeated: number }
    | { status: 'unavailable' };

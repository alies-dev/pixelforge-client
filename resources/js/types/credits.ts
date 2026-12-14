/** A server-formatted amount: cents to show, the exact nanodollar amount for the tooltip. */
export type Money = { amount: string; exact: string };

export type Balance = {
    /** Everything granted and bought, minus everything charged. */
    credit: Money;
    /** Credit minus reserved: what a new image can use. */
    available: Money;
    /** The most the unfinished images can still cost; null when none are in progress. */
    reserved: Money | null;
};

export type CreditPack = { amount_n: string; label: string };

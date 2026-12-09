export type Balance = {
    available: { amount: string; exact: string };
    reserved: { amount: string; exact: string } | null;
};

export type CreditPack = { amount_n: string; label: string };

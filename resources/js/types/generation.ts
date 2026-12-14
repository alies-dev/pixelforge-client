import type { Money } from '@/types/credits';

export type GenerationStatus =
    | 'waiting'
    | 'submitting'
    | 'queued'
    | 'processing'
    | 'succeeded'
    | 'failed';

export type Size = '1024x1024' | '1536x1024' | '1024x1536';

export type Quality = 'low' | 'medium' | 'high';

export type TokenType =
    | 'input_text_tokens'
    | 'input_image_tokens'
    | 'output_tokens'
    | 'reasoning_tokens';

/** Money arrives formatted by the server: cents to show, exact nanodollar amounts for tooltips. */
export type PriceRange = {
    min: string;
    max: string;
    min_exact: string;
    max_exact: string;
};

export type Estimate = PriceRange & {
    /** The maximum in nanodollars, echoed back on submit so the server can detect a price change. */
    max_n: string;
    affordable: boolean;
    available: Money;
    /** How much more credit the maximum needs; null when it is affordable. */
    needed: Money | null;
    /** Only token types that cost something; each rounded outward like the headline. */
    lines: {
        type: TokenType;
        tokens_min: number;
        tokens_max: number;
        shown: string;
        exact: string;
    }[];
    /** The options these amounts were computed for, as the server validated them. */
    quoted_for: { size: Size; quality: Quality; reference_images: number };
};

export type EstimateState =
    | 'idle'
    | 'loading'
    | 'ready'
    | 'invalid'
    | 'unavailable';

export type GenerationParams = {
    prompt: string;
    size: Size;
    quality: Quality;
    reference_images: string[];
};

/** What a failed generation lets the user do: fix the request, wait for the daily reset, or try again. */
export type Failure = {
    action: 'edit_prompt' | 'edit_request' | 'wait' | 'retry' | 'unavailable';
    resets_at: string | null;
};

export type Generation = GenerationParams & {
    id: string;
    status: GenerationStatus;
    error_message: string | null;
    failure: Failure | null;
    estimate: PriceRange;
    charge: { amount: string; exact: string; capped: boolean } | null;
    image_url: string | null;
    created_at: string;
    /** When it got one of Pixelforge's slots; null while waiting for one. */
    claimed_at: string | null;
};

export const FINAL_STATUSES: GenerationStatus[] = ['succeeded', 'failed'];

export const SIZES: { value: Size; label: string; aspect: string }[] = [
    { value: '1024x1024', label: 'Square', aspect: 'aspect-square' },
    { value: '1536x1024', label: 'Landscape', aspect: 'aspect-[3/2]' },
    { value: '1024x1536', label: 'Portrait', aspect: 'aspect-[2/3]' },
];

export const QUALITIES: { value: Quality; label: string }[] = [
    { value: 'low', label: 'Low' },
    { value: 'medium', label: 'Medium' },
    { value: 'high', label: 'High' },
];

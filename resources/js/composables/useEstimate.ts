import { HttpCancelledError } from '@inertiajs/core';
import { useDebounceFn } from '@vueuse/core';
import { computed, onScopeDispose, ref } from 'vue';
import type {
    Estimate,
    EstimateState,
    GenerationParams,
} from '@/types/generation';

/** The part of Inertia's useHttp the quote needs; a 422 resolves undefined with the errors on the client. */
export type EstimateClient = {
    post(params: GenerationParams): Promise<Estimate | undefined>;
    cancel(): void;
    clearErrors(): void;
};

/**
 * The live quote for the form. Only the response to the current parameters may change what the page shows: a reply
 * to parameters the user has since changed is dropped, so an old price never reads as ready for new options.
 */
export function useEstimate(
    data: () => GenerationParams,
    client: EstimateClient,
) {
    const params = computed(() => JSON.stringify(data()));
    const estimate = ref<Estimate | null>(null);
    const state = ref<EstimateState>('idle');
    /** The parameters the estimate was quoted for: Generate stays off until they match the form. */
    const quotedFor = ref('');

    async function refresh(): Promise<void> {
        client.cancel();

        if (data().prompt.trim() === '') {
            estimate.value = null;
            state.value = 'idle';
            client.clearErrors();

            return;
        }

        const quoting = params.value;
        state.value = 'loading';

        try {
            const result = await client.post(data());

            if (quoting !== params.value) {
                if (result === undefined) {
                    client.clearErrors();
                }

                return;
            }

            if (result === undefined) {
                // 422: the field errors are on the client and shown inline.
                estimate.value = null;
                state.value = 'invalid';

                return;
            }

            client.clearErrors();
            estimate.value = result;
            quotedFor.value = quoting;
            state.value = 'ready';
        } catch (exception) {
            if (
                exception instanceof HttpCancelledError ||
                quoting !== params.value
            ) {
                return;
            }

            estimate.value = null;
            state.value = 'unavailable';
        }
    }

    const schedule = useDebounceFn(refresh, 300);

    /** The form changed: drop the request in flight, mark the shown price as updating now, quote after a pause. */
    function invalidate(): void {
        client.cancel();

        if (state.value === 'ready') {
            state.value = 'loading';
        }

        void schedule();
    }

    /** Quote right away, e.g. after a prefill or a price change on submit. */
    function refreshNow(): Promise<void> {
        schedule.cancel();
        quotedFor.value = '';

        return refresh();
    }

    onScopeDispose(() => {
        schedule.cancel();
        client.cancel();
    });

    return { params, estimate, state, quotedFor, invalidate, refreshNow };
}

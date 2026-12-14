<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import { Check, Plus, RefreshCw, Wallet, X } from '@lucide/vue';
import { useIntervalFn } from '@vueuse/core';
import {
    computed,
    nextTick,
    onScopeDispose,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import EstimatePanel from '@/components/generations/EstimatePanel.vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useEstimate } from '@/composables/useEstimate';
import { estimate as estimateRoute, store } from '@/routes/generations';
import type { Money } from '@/types/credits';
import { QUALITIES, SIZES } from '@/types/generation';
import type { Estimate, GenerationParams } from '@/types/generation';

const props = defineProps<{
    availableExact: string;
    /** What images in progress hold back, to explain a shortfall they cause. */
    reserved: Money | null;
    /** A Refresh balance read is in flight. */
    refreshing: boolean;
}>();

const emit = defineEmits<{
    buy: [event: MouseEvent];
    refreshBalance: [];
    submitStart: [];
    submitFinish: [];
    submitted: [id: string];
    view: [id: string];
}>();

const MAX_PROMPT = 4000;
const MAX_REFERENCES = 4;
// A literal "//" in a component prop breaks vue-tsc's generated code, so the URL lives here.
const REFERENCE_PLACEHOLDER = 'https://example.com/style.png';

// The server can return a balance error, but balance is never part of the submitted data.
const form = useForm<GenerationParams & { balance?: never }>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});
const estimator = useHttp<GenerationParams, Estimate>({ ...form.data() });
const {
    params,
    estimate,
    state: estimateState,
    quotedFor,
    invalidate,
    refreshNow,
} = useEstimate(() => form.data(), {
    post: (values) => {
        Object.assign(estimator, values);

        return estimator.post(estimateRoute.url());
    },
    cancel: () => estimator.cancel(),
    clearErrors: () => estimator.clearErrors(),
});

const submitMessage = ref('');
/** Parameters and price of the last accepted submit; repeat generation needs a deliberate separate action. */
const submittedFor = ref('');
const acknowledged = ref('');
const acknowledgedGeneration = ref('');
const allowRepeat = ref(false);
const promptInput = useTemplateRef<HTMLTextAreaElement>('promptInput');
const references = useTemplateRef<HTMLFieldSetElement>('references');
const estimatePanel =
    useTemplateRef<InstanceType<typeof EstimatePanel>>('estimatePanel');

/** Pixelforge counts Unicode code points; String.length and maxlength count UTF-16 units, so emoji would count twice. */
const promptLength = computed(() => Array.from(form.prompt.trim()).length);
const isRepeat = computed(() => submittedFor.value === params.value);
/** After a 429, Generate stays off until the server's Retry-After has passed. */
const throttledUntil = ref(0);
const now = ref(new Date());
const throttleClock = useIntervalFn(
    () => {
        now.value = new Date();

        if (throttledUntil.value <= now.value.getTime()) {
            throttleClock.pause();
        }
    },
    1000,
    { immediate: false },
);
watch(throttledUntil, (until) => {
    if (until > Date.now()) {
        now.value = new Date();
        throttleClock.resume();
    }
});
const throttledFor = computed(() =>
    Math.max(0, Math.ceil((throttledUntil.value - now.value.getTime()) / 1000)),
);
const currentQuote = computed(() =>
    estimateState.value === 'ready' && quotedFor.value === params.value
        ? estimate.value
        : null,
);
const canGenerate = computed(
    () =>
        throttledFor.value === 0 &&
        currentQuote.value?.affordable === true &&
        !form.processing &&
        (!isRepeat.value || allowRepeat.value),
);
/**
 * The quote for these options when the balance cannot cover it. It stays while a quote after a balance change loads,
 * so Buy credits does not flicker away and back while the page checks the new balance.
 */
const shortfall = computed(() => {
    const quote = quotedFor.value === params.value ? estimate.value : null;

    return quote?.needed ? { quote, needed: quote.needed } : null;
});
/** Refresh balance reads the balance, then re-quotes: both count as checking. */
const checking = computed(
    () => props.refreshing || estimateState.value === 'loading',
);
const actions = useTemplateRef<HTMLElement>('actions');
const generateButton =
    useTemplateRef<InstanceType<typeof Button>>('generateButton');
const repeatButton =
    useTemplateRef<InstanceType<typeof Button>>('repeatButton');
const buyButton = useTemplateRef<InstanceType<typeof Button>>('buyButton');

/** The next thing to do, if any is enabled; otherwise the price panel, which says why nothing is. */
function nextFocus(): HTMLElement | undefined {
    const next = [generateButton, repeatButton, buyButton]
        .map((button) => button.value?.$el as HTMLButtonElement | undefined)
        .find((button) => button?.isConnected && !button.disabled);

    return next ?? (estimatePanel.value?.$el as HTMLElement | undefined);
}

// Generate and the Buy credits and Refresh balance pair replace each other. When that removes the focused control
// (a quote after Refresh balance, or one that fails), focus moves on instead of falling back to the page.
watch(
    () => shortfall.value !== null,
    async () => {
        const focused = document.activeElement;

        if (
            !(focused instanceof HTMLElement) ||
            !actions.value?.contains(focused)
        ) {
            return;
        }

        await nextTick();

        if (!focused.isConnected) {
            nextFocus()?.focus();
        }
    },
    { flush: 'pre' },
);

function error(field: string): string | undefined {
    const errors: Record<string, string | undefined> = {
        ...estimator.errors,
        ...form.errors,
    };

    return errors[field];
}

watch(params, () => {
    form.clearErrors();
    submitMessage.value = '';
    acknowledged.value = '';
    allowRepeat.value = false;
    invalidate();
});

watch(
    () => props.availableExact,
    () => {
        form.clearErrors('balance');
        invalidate();
    },
);

onScopeDispose(() => throttleClock.pause());

function submit(): void {
    if (!canGenerate.value || estimate.value === null) {
        return;
    }

    const quotedMax = estimate.value.max_n;
    const submitted = params.value;
    const atMost = estimate.value.max;

    form.transform((data) => ({ ...data, quoted_max_n: quotedMax })).post(
        store.url(),
        {
            onStart: () => {
                submitMessage.value = '';
                emit('submitStart');
            },
            onFinish: () => emit('submitFinish'),
            onSuccess: (page) => {
                submittedFor.value = submitted;
                acknowledgedGeneration.value =
                    typeof page.flash.generation_id === 'string'
                        ? page.flash.generation_id
                        : '';
                allowRepeat.value = false;
                acknowledged.value = `Queued · at most ${atMost}`;
                emit('submitted', acknowledgedGeneration.value);
            },
            onHttpException: (response) => {
                if (response.status === 429) {
                    const seconds = Number.parseInt(
                        response.headers['retry-after'] ?? '',
                        10,
                    );
                    throttledUntil.value =
                        Date.now() +
                        (Number.isFinite(seconds) ? seconds : 60) * 1000;

                    submitMessage.value = 'Too many submissions in a minute.';
                    return false;
                }
            },
            preserveScroll: true,
            onError: (errors) => {
                if ('quoted_max_n' in errors || 'balance' in errors) {
                    void refreshNow();
                }
            },
        },
    );
}

function showEstimate(): void {
    (estimatePanel.value?.$el as HTMLElement | undefined)?.scrollIntoView({
        block: 'start',
    });
}

function addReference(): void {
    form.reference_images.push('');
}

function removeReference(index: number): void {
    form.reference_images.splice(index, 1);
    form.clearErrors();
    estimator.clearErrors();
}

/** Retry: the same parameters with a fresh quote; the user reviews the price and presses Generate. */
async function prefill(
    values: GenerationParams,
    field?: 'prompt' | 'references',
): Promise<void> {
    form.clearErrors();
    submitMessage.value = '';
    form.prompt = values.prompt;
    form.size = values.size;
    form.quality = values.quality;
    form.reference_images = [...values.reference_images];
    await nextTick();
    allowRepeat.value = isRepeat.value;
    void refreshNow();
    if (field === 'references') {
        const target =
            references.value?.querySelector('input') ??
            references.value?.querySelector('button');
        target?.focus({ preventScroll: true });

        return;
    }

    promptInput.value?.focus({ preventScroll: true });

    if (field === 'prompt') {
        promptInput.value?.select();
    }
}

/** A starter prompt from the empty history: keep the chosen settings and quote it right away. */
async function start(prompt: string): Promise<void> {
    await prefill({ ...form.data(), prompt });
}

/** Refresh balance: the new balance answers instead of a balance error from an earlier submit. */
function recheck(): void {
    form.clearErrors('balance');
    invalidate();
}

defineExpose({ prefill, start, recheck });
</script>

<template>
    <form class="space-y-5" novalidate @submit.prevent="submit">
        <div class="grid gap-2">
            <div class="flex items-baseline justify-between">
                <Label for="prompt">Prompt</Label>
                <span
                    class="text-xs tabular-nums"
                    :class="
                        promptLength > MAX_PROMPT
                            ? 'font-medium text-destructive'
                            : 'text-muted-foreground'
                    "
                    aria-live="polite"
                >
                    {{ promptLength.toLocaleString('en-US') }} /
                    {{ MAX_PROMPT.toLocaleString('en-US') }}
                </span>
            </div>
            <textarea
                id="prompt"
                ref="promptInput"
                v-model="form.prompt"
                rows="5"
                placeholder="A lighthouse on a cliff at dawn, oil painting"
                :aria-invalid="error('prompt') ? true : undefined"
                class="w-full min-w-0 resize-y rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 md:text-sm dark:bg-input/30"
            />
            <InputError :message="error('prompt')" />
        </div>

        <fieldset class="grid gap-2">
            <legend class="mb-2 text-sm font-medium">Size</legend>
            <div class="grid grid-cols-3 gap-2">
                <label
                    v-for="size in SIZES"
                    :key="size.value"
                    class="flex cursor-pointer flex-col items-center gap-1 rounded-md border p-2 text-xs has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                >
                    <input
                        v-model="form.size"
                        type="radio"
                        name="size"
                        :value="size.value"
                        class="sr-only"
                    />
                    <span
                        class="w-6 rounded-[3px] border-2 border-current opacity-60"
                        :class="size.aspect"
                        aria-hidden="true"
                    />
                    <span class="font-medium">{{ size.label }}</span>
                    <span class="text-muted-foreground">{{
                        size.value.replace('x', '×')
                    }}</span>
                </label>
            </div>
            <InputError :message="error('size')" />
        </fieldset>

        <fieldset class="grid gap-2">
            <legend class="mb-2 text-sm font-medium">Quality</legend>
            <div class="grid grid-cols-3 gap-2">
                <label
                    v-for="quality in QUALITIES"
                    :key="quality.value"
                    class="cursor-pointer rounded-md border px-2 py-1.5 text-center text-sm has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                >
                    <input
                        v-model="form.quality"
                        type="radio"
                        name="quality"
                        :value="quality.value"
                        class="sr-only"
                    />
                    {{ quality.label }}
                </label>
            </div>
            <InputError :message="error('quality')" />
        </fieldset>

        <fieldset ref="references" class="grid gap-2">
            <legend class="text-sm font-medium">
                Reference images
                <span class="font-normal text-muted-foreground">
                    (optional, up to {{ MAX_REFERENCES }})
                </span>
            </legend>
            <p class="text-xs text-muted-foreground">
                Public image URLs that guide the style. Each one adds 765 image
                tokens to the price.
            </p>
            <div
                v-for="(reference, index) in form.reference_images"
                :key="index"
                class="grid gap-1"
            >
                <div class="flex gap-2">
                    <Input
                        v-model="form.reference_images[index]"
                        type="url"
                        inputmode="url"
                        :placeholder="REFERENCE_PLACEHOLDER"
                        :aria-label="`Reference image ${index + 1}`"
                        :aria-invalid="
                            error(`reference_images.${index}`)
                                ? true
                                : undefined
                        "
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="`Remove reference image ${index + 1}`"
                        @click="removeReference(index)"
                    >
                        <X />
                    </Button>
                </div>
                <InputError :message="error(`reference_images.${index}`)" />
            </div>
            <Button
                v-if="form.reference_images.length < MAX_REFERENCES"
                type="button"
                variant="outline"
                size="sm"
                class="justify-self-start"
                @click="addReference"
            >
                <Plus /> Add reference image
            </Button>
            <InputError :message="error('reference_images')" />
        </fieldset>

        <EstimatePanel
            ref="estimatePanel"
            class="scroll-mt-4"
            :state="estimateState"
            :estimate="estimate"
        />

        <!-- On phones the price and the button stay pinned together at the bottom of the screen. -->
        <div
            ref="actions"
            class="grid gap-2 max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:z-30 max-md:border-t max-md:bg-background/95 max-md:px-4 max-md:pt-3 max-md:pb-[calc(0.75rem+env(safe-area-inset-bottom))] max-md:shadow-lg max-md:backdrop-blur"
        >
            <button
                v-if="
                    estimate &&
                    estimateState === 'ready' &&
                    quotedFor === params
                "
                type="button"
                class="text-left text-xs text-muted-foreground underline underline-offset-4 md:hidden"
                @click="showEstimate"
            >
                {{ estimate.min }} – {{ estimate.max }} · price details
            </button>
            <p
                v-else-if="estimateState === 'loading'"
                class="text-xs text-muted-foreground md:hidden"
            >
                Updating the price…
            </p>
            <template v-if="shortfall">
                <Alert
                    class="border-amber-200 bg-amber-50 text-amber-950 transition-opacity max-md:py-2 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
                    :class="{ 'opacity-60': estimateState === 'loading' }"
                    :aria-busy="estimateState === 'loading'"
                >
                    <Wallet aria-hidden="true" />
                    <AlertTitle>
                        Add
                        <PriceWithExact
                            :price="shortfall.needed"
                            detail="Short by"
                        />
                        more credit to generate this image
                    </AlertTitle>
                    <AlertDescription class="text-xs text-current/80">
                        <p>
                            It can cost up to {{ shortfall.quote.max }} and you
                            have
                            <PriceWithExact
                                :price="shortfall.quote.available"
                            />
                            available.
                            <template v-if="reserved">
                                Images in progress hold
                                <PriceWithExact :price="reserved" /> until they
                                finish.
                            </template>
                        </p>
                    </AlertDescription>
                </Alert>
                <div class="grid grid-cols-[1fr_auto] gap-2">
                    <Button
                        ref="buyButton"
                        type="button"
                        size="lg"
                        aria-haspopup="dialog"
                        :disabled="form.processing"
                        @click="emit('buy', $event)"
                    >
                        <Plus /> Buy credits
                    </Button>
                    <Button
                        type="button"
                        size="lg"
                        variant="outline"
                        :aria-busy="checking"
                        :disabled="form.processing"
                        @click="emit('refreshBalance')"
                    >
                        <Spinner v-if="checking" />
                        <RefreshCw v-else />
                        {{ checking ? 'Checking…' : 'Refresh balance' }}
                    </Button>
                </div>
            </template>
            <Button
                v-else
                ref="generateButton"
                type="submit"
                size="lg"
                :variant="isRepeat ? 'secondary' : 'default'"
                :disabled="!canGenerate"
            >
                <Spinner v-if="form.processing" />
                <template v-if="throttledFor > 0">
                    Try again in {{ throttledFor }} s
                </template>
                <template v-else>
                    {{
                        isRepeat && !allowRepeat
                            ? 'Already submitted'
                            : isRepeat
                              ? 'Generate another'
                              : 'Generate'
                    }}
                    <template v-if="canGenerate && estimate">
                        · at most {{ estimate.max }}</template
                    >
                </template>
            </Button>
            <Button
                v-if="isRepeat && !shortfall"
                ref="repeatButton"
                type="button"
                variant="ghost"
                size="sm"
                :aria-pressed="allowRepeat"
                :disabled="form.processing"
                @click="allowRepeat = !allowRepeat"
            >
                Use the same settings again
            </Button>
            <p
                v-if="acknowledged"
                role="status"
                class="flex items-center justify-center gap-1.5 text-sm text-emerald-700 dark:text-emerald-400"
            >
                <Check class="size-4" />
                {{ acknowledged }} ·
                <button
                    type="button"
                    class="underline underline-offset-4"
                    @click="emit('view', acknowledgedGeneration)"
                >
                    View
                </button>
            </p>
            <InputError :message="error('quoted_max_n')" />
            <InputError v-if="!shortfall" :message="error('balance')" />
            <InputError v-if="throttledFor > 0" :message="submitMessage" />
        </div>
    </form>
</template>

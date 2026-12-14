<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CircleCheck } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import PriceWithExact from '@/components/generations/PriceWithExact.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { purchase } from '@/routes/credits';
import type { Balance, CreditPack } from '@/types/credits';

const open = defineModel<boolean>('open', { required: true });
const props = defineProps<{ packs: CreditPack[]; balance: Balance }>();
const emit = defineEmits<{
    purchaseStart: [];
    purchaseFinish: [];
    restoreFocus: [event: Event];
}>();

const form = useForm({ amount_n: '', purchase_id: '' });
const selected = ref(props.packs[0]?.amount_n ?? '');
const selectedPack = computed(() =>
    props.packs.find((pack) => pack.amount_n === selected.value),
);
/** The pack just added; the dialog then confirms it with the new available balance. */
const added = ref<CreditPack | null>(null);
const message = ref('');
const done = useTemplateRef<InstanceType<typeof Button>>('done');
const unconfirmed =
    "We couldn't confirm the purchase. Try the same pack again: it is never added twice.";
// Keep each unconfirmed ID even if the dialog closes. Retrying after a lost response must replay the same pack.
const attempts = new Map<string, string>();

watch(open, (isOpen) => {
    if (isOpen) {
        added.value = null;
        message.value = '';
    }
});

function setOpen(value: boolean): void {
    if (!form.processing) {
        open.value = value;
    }
}

function buy(): void {
    const pack = selectedPack.value;

    if (form.processing || pack === undefined) {
        return;
    }

    const id = attempts.get(pack.amount_n) ?? crypto.randomUUID();
    attempts.set(pack.amount_n, id);
    form.amount_n = pack.amount_n;
    form.purchase_id = id;
    message.value = '';

    form.post(purchase.url(), {
        preserveScroll: true,
        onStart: () => emit('purchaseStart'),
        onFinish: () => emit('purchaseFinish'),
        onSuccess: async () => {
            attempts.delete(pack.amount_n);
            added.value = pack;
            // The pressed button is gone; focus the way out so the confirmation is read next to it.
            await nextTick();
            (done.value?.$el as HTMLElement | undefined)?.focus();
        },
        onError: (errors) => {
            if (errors.purchase_id) {
                // The server explicitly rejected this key, not an uncertain payment.
                attempts.delete(pack.amount_n);
            }

            message.value =
                errors.purchase_id ??
                errors.amount_n ??
                'That pack could not be added. Choose a pack and try again.';
        },
        onHttpException: (response) => {
            message.value =
                response.status === 429
                    ? 'Too many purchases in a minute. Wait a moment and try again.'
                    : unconfirmed;

            return false;
        },
        onNetworkError: () => {
            message.value = unconfirmed;

            return false;
        },
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="setOpen">
        <DialogContent
            :show-close-button="!form.processing"
            :aria-busy="form.processing"
            @close-auto-focus="emit('restoreFocus', $event)"
        >
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    Buy credits
                    <Badge variant="secondary">Demo</Badge>
                </DialogTitle>
                <DialogDescription>
                    This is a demo checkout. No card is needed and no money is
                    taken. The credit is added to your balance right away.
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="added"
                id="purchase-confirmation"
                role="status"
                class="flex flex-col items-center gap-2 py-2 text-center"
            >
                <CircleCheck
                    class="size-8 text-emerald-600 dark:text-emerald-400"
                    aria-hidden="true"
                />
                <p class="text-base font-semibold">
                    Added {{ added.label }} to your credit
                </p>
                <p class="text-sm text-muted-foreground">
                    You now have
                    <strong class="font-semibold text-foreground">
                        <PriceWithExact :price="props.balance.available" />
                    </strong>
                    available to spend.
                </p>
            </div>

            <form v-else class="grid gap-4" @submit.prevent="buy">
                <fieldset class="grid gap-2" :disabled="form.processing">
                    <legend class="mb-2 text-sm font-medium">
                        Choose a pack
                    </legend>
                    <div class="grid grid-cols-3 gap-2">
                        <label
                            v-for="pack in packs"
                            :key="pack.amount_n"
                            class="flex cursor-pointer flex-col items-center gap-0.5 rounded-md border p-3 has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50 has-disabled:cursor-not-allowed has-disabled:opacity-60"
                        >
                            <input
                                v-model="selected"
                                type="radio"
                                name="pack"
                                :value="pack.amount_n"
                                class="sr-only"
                            />
                            <span class="text-lg font-semibold tabular-nums">{{
                                pack.label
                            }}</span>
                            <span class="text-xs text-muted-foreground"
                                >of credit</span
                            >
                        </label>
                    </div>
                </fieldset>
                <p class="text-sm text-muted-foreground">
                    You have
                    <PriceWithExact :price="props.balance.available" />
                    available now.
                </p>
                <p v-if="message" role="alert" class="text-sm text-destructive">
                    {{ message }}
                </p>
                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing || !selectedPack"
                    >
                        <Spinner v-if="form.processing" />
                        {{
                            form.processing
                                ? 'Adding credit…'
                                : `Add ${selectedPack?.label ?? 'credit'}`
                        }}
                    </Button>
                </DialogFooter>
            </form>

            <DialogFooter v-if="added">
                <Button
                    ref="done"
                    type="button"
                    aria-describedby="purchase-confirmation"
                    @click="open = false"
                >
                    Done
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

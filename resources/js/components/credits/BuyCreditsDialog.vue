<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { purchase } from '@/routes/credits';
import type { CreditPack } from '@/types/credits';

const open = defineModel<boolean>('open', { required: true });
defineProps<{ packs: CreditPack[] }>();
const emit = defineEmits<{
    purchaseStart: [];
    purchaseFinish: [];
    restoreFocus: [event: Event];
}>();

const form = useForm({ amount_n: '', purchase_id: '' });
const message = ref('');
// Keep each unconfirmed ID even if the dialog closes. Retrying after a lost response must replay the same pack.
const attempts = new Map<string, string>();

function setOpen(value: boolean): void {
    if (!form.processing) {
        open.value = value;
    }
}

function buy(pack: CreditPack): void {
    if (form.processing) {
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
        onSuccess: () => {
            attempts.delete(pack.amount_n);
            open.value = false;
        },
        onError: (errors) => {
            if (errors.purchase_id) {
                // The server explicitly rejected this key, not an uncertain payment.
                attempts.delete(pack.amount_n);
            }

            message.value =
                errors.purchase_id ?? errors.amount_n ?? 'Purchase refused.';
        },
        onHttpException: (response) => {
            message.value =
                response.status === 429
                    ? 'Too many purchases. Wait a minute and try again.'
                    : 'Could not confirm the purchase. Choose the same pack to retry.';

            return false;
        },
        onNetworkError: () => {
            message.value =
                'Could not confirm the purchase. Choose the same pack to retry.';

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
                <DialogTitle>Buy credits</DialogTitle>
                <DialogDescription>
                    Demo checkout: no card and no payment. Choose a pack to add
                    it to your balance.
                </DialogDescription>
            </DialogHeader>
            <div class="grid grid-cols-3 gap-2">
                <Button
                    v-for="pack in packs"
                    :key="pack.amount_n"
                    type="button"
                    variant="outline"
                    :disabled="form.processing"
                    @click="buy(pack)"
                >
                    <Spinner
                        v-if="
                            form.processing && form.amount_n === pack.amount_n
                        "
                    />
                    {{ pack.label }}
                </Button>
            </div>
            <p v-if="message" role="alert" class="text-sm text-destructive">
                {{ message }}
            </p>
        </DialogContent>
    </Dialog>
</template>

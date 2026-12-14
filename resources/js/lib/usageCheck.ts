import type { Reconciliation } from '@/types/report';

export function days(count: number): string {
    return count === 1 ? '1 day' : `${count} days`;
}

/** The verdict in one sentence: the heading of the check and what a screen reader hears when it arrives. */
export function usageCheckSummary(reconciliation: Reconciliation): string {
    switch (reconciliation.status) {
        case 'checked': {
            const { compared, differing } = reconciliation;

            if (differing === 0) {
                return compared === 1
                    ? 'Matches Pixelforge: the day agrees to the nanodollar.'
                    : `Matches Pixelforge: all ${compared} days agree to the nanodollar.`;
            }

            return `${differing} of ${days(compared)} ${differing === 1 ? 'differs' : 'differ'} from Pixelforge.`;
        }
        case 'incomplete':
            return "Not checked: Pixelforge's answer did not list each day exactly once.";
        // No cause in these two: a wait can follow our own pacing, a 429 from shared traffic, or a busy lock, and a
        // failure can be a timeout or an error response.
        case 'too_often':
            return 'Not checked yet. You can try again after a short wait.';
        case 'unavailable':
            return 'Not checked. You can try again.';
    }
}

import { nextTick, ref } from 'vue';

export function useCheckoutIdentity() {
    const required = ref(false);
    const verified = ref(false);
    const review = ref<HTMLElement | null>(null);

    function finish(confirmed: boolean): void {
        required.value = false;
        verified.value = confirmed;
        void nextTick(() => review.value?.focus());
    }

    const options = {
        headers: { 'X-Billing-Confirmation': 'inline' },
        onHttpException({ status, data }: { status: number; data: unknown }) {
            if (
                status === 423 &&
                typeof data === 'object' &&
                data !== null &&
                'code' in data &&
                data.code === 'confirm_password'
            ) {
                verified.value = false;
                required.value = true;

                return false;
            }
        },
    };

    return { required, verified, finish, options, review };
}

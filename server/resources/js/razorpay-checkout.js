// Online payment on the order page: Razorpay Checkout, loaded only when the customer pays.
// The server makes the Razorpay order and checks the payment signature; this only shows the window.
let checkoutScript = null;

function loadCheckout() {
    checkoutScript ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://checkout.razorpay.com/v1/checkout.js';
        script.onload = resolve;
        script.onerror = () => {
            checkoutScript = null;
            reject(new Error('Razorpay Checkout did not load'));
        };
        document.head.append(script);
    });

    return checkoutScript;
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('razorpayCheckout', (autoOpen = false) => ({
        busy: false,
        error: null,

        init() {
            if (autoOpen) {
                this.pay();
            }
        },

        async pay() {
            this.error = null;
            this.busy = true;

            try {
                const options = await this.$wire.startPayment();
                if (!options.order_id) {
                    this.busy = false; // the server shows why
                    return;
                }

                await loadCheckout();
                const checkout = new window.Razorpay({
                    ...options,
                    handler: async (result) => {
                        await this.$wire.confirmPayment(result.razorpay_payment_id, result.razorpay_order_id, result.razorpay_signature);
                        this.busy = false;
                    },
                    modal: { ondismiss: () => { this.busy = false; } },
                });
                checkout.on('payment.failed', (result) => {
                    this.error = result.error?.description || 'The payment did not go through. Please try again.';
                });
                checkout.open();
            } catch {
                this.error = 'Could not open the payment window. Check your connection and try again.';
                this.busy = false;
            }
        },
    }));
});

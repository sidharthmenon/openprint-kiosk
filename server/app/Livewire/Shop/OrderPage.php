<?php

declare(strict_types=1);

namespace App\Livewire\Shop;

use App\Actions\RecordOnlinePayment;
use App\Actions\StartOnlinePayment;
use App\Models\Order;
use App\Services\Razorpay;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Live order tracking. Only the browser session that placed the order can open it. */
class OrderPage extends Component
{
    #[Locked]
    public Order $order;

    /** Open Razorpay Checkout by itself on the first visit right after placing an online order. */
    #[Locked]
    public bool $openCheckout = false;

    public ?string $paymentError = null;

    public function mount(Order $order): void
    {
        abort_unless(in_array($order->id, session('print.orders', []), true), 404);
        $this->openCheckout = (bool) session()->pull("print.checkout.{$order->id}", false);
    }

    /** @return array<string, mixed> Checkout options, or [] when Razorpay cannot be reached */
    public function startPayment(StartOnlinePayment $start): array
    {
        $this->openCheckout = false;
        $this->paymentError = null;

        try {
            return $start($this->order);
        } catch (ConnectionException|RequestException) {
            $this->paymentError = 'Online payment is unavailable right now. Please try again.';

            return [];
        }
    }

    // Checkout's success handler. The signature proves Razorpay took this payment for our Razorpay order.
    public function confirmPayment(string $paymentId, string $razorpayOrderId, string $signature): void
    {
        $order = $this->order->fresh();
        $valid = $order->razorpay_order_id !== null
            && hash_equals($order->razorpay_order_id, $razorpayOrderId)
            && app(Razorpay::class)->paymentSignatureValid($order->razorpay_order_id, $paymentId, $signature);

        if (! $valid) {
            $this->paymentError = 'We could not verify this payment. If money was taken, show your pickup code at the counter.';

            return;
        }

        app(RecordOnlinePayment::class)($order, $paymentId);
        $this->paymentError = null;
    }

    /** @return array<string, string> */
    public function getListeners(): array
    {
        return ["echo:order.{$this->order->channel_key},.DocumentUpdated" => '$refresh'];
    }

    #[Layout('components.layouts.blank')]
    public function render(): View
    {
        return view('livewire.shop.order-page', ['order' => $this->order->fresh(['documents', 'machine'])]);
    }
}

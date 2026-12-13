<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * A verified Razorpay payment, from Checkout or the webhook (either may come first, or both).
 * Refunds are manual, so a payment that can no longer release the order is logged for the admin.
 */
final class RecordOnlinePayment
{
    public function __construct(private readonly MarkOrderPaid $markPaid) {}

    public function __invoke(Order $order, string $paymentId): void
    {
        $order = $order->fresh();

        if ($order->razorpay_payment_id === $paymentId) {
            return;
        }

        $order->forceFill(['razorpay_payment_id' => $paymentId])->save();

        if ($order->status !== OrderStatus::AwaitingPayment) {
            Log::warning('Razorpay payment for an order that was not waiting for payment; it may need a refund', [
                'order' => $order->id, 'status' => $order->status->value, 'payment' => $paymentId,
            ]);

            return;
        }

        ($this->markPaid)($order);
    }
}

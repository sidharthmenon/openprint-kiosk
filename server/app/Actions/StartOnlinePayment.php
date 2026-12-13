<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Services\Razorpay;

/**
 * Gives the order page what Razorpay Checkout needs. The Razorpay order is made on first use and kept,
 * so paying again after a failed or closed attempt reuses it.
 */
final class StartOnlinePayment
{
    public function __construct(private readonly Razorpay $razorpay) {}

    /** @return array<string, mixed> Checkout options */
    public function __invoke(Order $order): array
    {
        $order = $order->fresh('machine');
        abort_unless($order->payment_method === PaymentMethod::Online && $order->status === OrderStatus::AwaitingPayment, 409);

        if ($order->razorpay_order_id === null) {
            // A second tab racing this one may win; its Razorpay order is the one kept.
            Order::query()->whereKey($order->id)->whereNull('razorpay_order_id')
                ->update(['razorpay_order_id' => $this->razorpay->createOrder($order)]);
            $order->refresh();
        }

        return [
            'key' => $this->razorpay->keyId(),
            'amount' => $order->total_paise,
            'currency' => 'INR',
            'order_id' => $order->razorpay_order_id,
            'name' => $order->machine->business_name,
            'description' => "Print order {$order->pickup_code}",
            'prefill' => array_filter(['name' => $order->customer_name, 'contact' => $order->customer_phone]),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Events\DocumentUpdated;
use App\Events\ShopChanged;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * The payment seam. Called for auto-paid shops on submit and by the operator's "Mark paid";
 * a payment gateway webhook should call this same action later.
 */
final class MarkOrderPaid
{
    public function __invoke(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status !== OrderStatus::AwaitingPayment) {
                return;
            }

            $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);

            $order->documents()->where('state', DocumentState::AwaitingPayment)->update(['state' => DocumentState::Ready]);

            DocumentUpdated::dispatch($order->channel_key);
            ShopChanged::dispatch($order->machine_id);
        });
    }
}

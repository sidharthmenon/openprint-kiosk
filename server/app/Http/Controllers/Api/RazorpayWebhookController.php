<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\RecordOnlinePayment;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Razorpay;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Razorpay's order.paid webhook: releases orders whose customer closed the page before Checkout reported back.
 * Razorpay retries and repeats deliveries, so everything here is safe to run twice; every 2xx stops the retries.
 */
class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, Razorpay $razorpay, RecordOnlinePayment $record): Response
    {
        abort_unless($razorpay->webhookSignatureValid($request->getContent(), (string) $request->header('X-Razorpay-Signature')), 400);

        if ($request->input('event') !== 'order.paid') {
            return response()->noContent();
        }

        $order = Order::query()->where('razorpay_order_id', (string) $request->input('payload.order.entity.id'))->first();
        $amountPaid = (int) $request->input('payload.order.entity.amount_paid');

        if ($order === null || $amountPaid !== $order->total_paise) {
            Log::warning('Razorpay order.paid that matches no order or amount', ['payload' => $request->input('payload.order.entity')]);

            return response()->noContent();
        }

        $record($order, (string) $request->input('payload.payment.entity.id'));

        return response()->noContent();
    }
}

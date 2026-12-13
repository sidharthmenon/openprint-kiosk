<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * The few Razorpay calls the app needs, over plain HTTP (no SDK): create an order for Checkout,
 * and check the signatures on a Checkout result and on webhooks.
 */
final class Razorpay
{
    private const API = 'https://api.razorpay.com/v1';

    public static function configured(): bool
    {
        return filled(config('services.razorpay.key_id'))
            && filled(config('services.razorpay.key_secret'))
            && filled(config('services.razorpay.webhook_secret'));
    }

    public function keyId(): string
    {
        return (string) config('services.razorpay.key_id');
    }

    /** @return string the Razorpay order id (order_…) */
    public function createOrder(Order $order): string
    {
        return Http::withBasicAuth($this->keyId(), (string) config('services.razorpay.key_secret'))
            ->timeout(15)
            ->post(self::API.'/orders', [
                'amount' => $order->total_paise,
                'currency' => 'INR',
                'receipt' => $order->id,
                'notes' => ['shop' => $order->machine->business_name, 'pickup_code' => $order->pickup_code],
                // Capture right away, whatever the account default, so a verified payment is final.
                'payment' => ['capture' => 'automatic', 'capture_options' => ['automatic_expiry_period' => 12]],
            ])
            ->throw()
            ->json('id');
    }

    public function paymentSignatureValid(string $razorpayOrderId, string $paymentId, string $signature): bool
    {
        $expected = hash_hmac('sha256', "{$razorpayOrderId}|{$paymentId}", (string) config('services.razorpay.key_secret'));

        return hash_equals($expected, $signature);
    }

    public function webhookSignatureValid(string $body, string $signature): bool
    {
        $expected = hash_hmac('sha256', $body, (string) config('services.razorpay.webhook_secret'));

        return hash_equals($expected, $signature);
    }
}

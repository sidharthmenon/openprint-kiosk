<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'orderId' => $this->id,
            'status' => $this->status->value,
            'pickupCode' => $this->pickup_code,
            'customerName' => $this->customer_name,
            'customerPhone' => $this->customer_phone,
            'totalPaise' => $this->total_paise,
            'paymentMethod' => $this->payment_method?->value,
            'razorpayPaymentId' => $this->razorpay_payment_id,
            'paidAt' => $this->paid_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'documents' => DocumentResource::collection($this->whenLoaded('documents')),
        ];
    }
}

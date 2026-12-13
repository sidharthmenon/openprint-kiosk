<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CancelOrder;
use App\Actions\MarkOrderPaid;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    // Today's orders plus anything still open, newest first, with today's totals for the dashboard.
    public function index(Request $request): JsonResponse
    {
        $orders = $request->user('machine')->orders()
            ->where(fn (Builder $query) => $query
                ->where('created_at', '>=', today())
                ->orWhereIn('status', [OrderStatus::AwaitingPayment, OrderStatus::Paid]))
            ->with('documents')
            ->latest()
            ->limit(200)
            ->get();

        $paidToday = $orders->filter(fn (Order $order): bool => (bool) $order->paid_at?->isToday());

        return response()->json([
            'orders' => OrderResource::collection($orders),
            'totals' => [
                'orders' => $paidToday->count(),
                'amountPaise' => $paidToday->sum('total_paise'),
                'pages' => $paidToday->flatMap->documents
                    ->sum(fn (Document $document): int => ($document->printed_pages ?? 0) * $document->copies),
            ],
        ]);
    }

    public function show(Order $agentOrder): JsonResponse
    {
        return response()->json(['orderId' => $agentOrder->id, 'status' => $agentOrder->status->value]);
    }

    public function paid(Order $agentOrder, MarkOrderPaid $markPaid): OrderResource
    {
        $markPaid($agentOrder);

        return OrderResource::make($agentOrder->refresh()->load('documents'));
    }

    public function cancel(Order $agentOrder, CancelOrder $cancel): OrderResource
    {
        $cancel($agentOrder);

        return OrderResource::make($agentOrder->refresh()->load('documents'));
    }
}

@php($rupees = fn (int $paise) => '₹'.number_format($paise / 100, 2))
<div class="w-full max-w-xl space-y-4" wire:poll.30s>
    <header class="text-center">
        <p class="text-sm text-muted-foreground">{{ $order->machine->business_name }}</p>
        <p class="mt-1 text-sm">Pickup code</p>
        <p class="text-5xl font-bold tracking-widest">{{ $order->pickup_code }}</p>
        @if ($order->total_paise > 0)
            <p class="mt-2 text-lg font-semibold">{{ $rupees($order->total_paise) }}</p>
        @endif
        @if ($order->status === \App\Enums\OrderStatus::AwaitingPayment && $order->payment_method === \App\Enums\PaymentMethod::Online)
            <div x-data="razorpayCheckout(@js($openCheckout))" class="mt-3 space-y-2">
                <button type="button" x-on:click="pay" x-bind:disabled="busy"
                        class="rounded bg-foreground px-5 py-2 text-background disabled:opacity-50">Pay {{ $rupees($order->total_paise) }}</button>
                <p class="text-sm text-muted-foreground">Waiting for payment. Printing starts as soon as it goes through.</p>
                <p x-show="error" x-text="error" class="text-sm text-red-600"></p>
                @if ($paymentError)
                    <p class="text-sm text-red-600">{{ $paymentError }}</p>
                @endif
            </div>
        @elseif ($order->status === \App\Enums\OrderStatus::AwaitingPayment)
            <p class="mt-2 rounded bg-amber-100 px-3 py-2 text-sm text-amber-900">Show this code at the counter and pay. Printing starts once the shop confirms.</p>
        @elseif ($order->status === \App\Enums\OrderStatus::Completed)
            <p class="mt-2 rounded bg-emerald-100 px-3 py-2 text-sm text-emerald-900">All done. Collect your prints with this code.</p>
        @elseif ($order->status === \App\Enums\OrderStatus::Cancelled)
            <p class="mt-2 rounded bg-red-100 px-3 py-2 text-sm text-red-900">This order was cancelled.</p>
        @endif
    </header>

    <ul class="space-y-2">
        @foreach ($order->documents as $document)
            <li wire:key="{{ $document->id }}" class="rounded-lg border border-border bg-background p-3">
                <div class="flex items-center justify-between gap-2">
                    <span class="break-all">{{ $document->name }}</span>
                    <span class="shrink-0 text-sm font-medium">{{ $document->state->label() }}</span>
                </div>
                @if ($document->state === \App\Enums\DocumentState::Printing && $document->total_pages > 0)
                    <p class="text-xs text-muted-foreground">{{ $document->pages_printed }} of {{ $document->total_pages }} pages</p>
                @endif
                @if ($document->reason)
                    <p class="text-xs text-red-600">{{ $document->reason }}</p>
                @endif
            </li>
        @endforeach
    </ul>
</div>

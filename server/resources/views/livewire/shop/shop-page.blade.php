@php($rupees = fn (int $paise) => '₹'.number_format($paise / 100, 2))
<div class="w-full max-w-xl space-y-4" x-data="shopUploader">
    <header class="text-center">
        <h1 class="text-2xl font-semibold">{{ $machine->business_name }}</h1>
        <p class="text-sm text-muted-foreground">{{ $machine->address }}</p>
        <p class="mt-2 text-sm">
            @if (! $machine->open)
                <span class="rounded bg-red-100 px-2 py-0.5 text-red-800">Closed: not taking orders right now</span>
            @elseif (! $machine->isOnline())
                <span class="rounded bg-amber-100 px-2 py-0.5 text-amber-800">Open · printer PC offline, prints when it reconnects</span>
            @else
                <span class="rounded bg-emerald-100 px-2 py-0.5 text-emerald-800">Open</span>
            @endif
        </p>
    </header>

    @if ($machine->open)
        <section class="rounded-lg border border-border bg-background p-4 space-y-3">
            <label class="block">
                <span class="text-sm font-medium">Add PDF, JPEG or PNG files (up to {{ config('print.max_file_mb') }} MB each)</span>
                <input type="file" multiple accept="application/pdf,image/jpeg,image/png" x-on:change="pick($event)"
                       class="mt-2 block w-full text-sm file:mr-3 file:rounded file:border-0 file:bg-foreground file:px-3 file:py-2 file:text-background">
            </label>
            <p x-show="error" x-text="error" class="text-sm text-red-600"></p>
            @error('items') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            @error('items.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        </section>

        @foreach ($items as $index => $item)
            <section wire:key="item-{{ $index }}" class="rounded-lg border border-border bg-background p-4 space-y-3">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p class="font-medium break-all">{{ $item['name'] }}</p>
                        <p class="text-xs text-muted-foreground">{{ $item['pages'] }} {{ Str::plural('page', $item['pages']) }}</p>
                    </div>
                    <button type="button" wire:click="removeItem({{ $index }})" class="text-sm text-red-600">Remove</button>
                </div>
                <template x-if="progress[{{ $index }}] !== undefined">
                    <div class="h-1.5 rounded bg-muted"><div class="h-1.5 rounded bg-foreground" :style="`width: ${progress[{{ $index }}]}%`"></div></div>
                </template>
                <div class="grid grid-cols-2 gap-3 text-sm">
                    <label>Colour
                        <select wire:model.live="items.{{ $index }}.color" class="mt-1 w-full rounded border border-input p-2">
                            <option value="bw">Black &amp; white</option>
                            <option value="color" @disabled(! $this->capabilities['color'])>Colour</option>
                        </select>
                    </label>
                    <label>Sides
                        <select wire:model.live="items.{{ $index }}.sides" class="mt-1 w-full rounded border border-input p-2">
                            <option value="single">Single-sided</option>
                            <option value="double" @disabled(! $this->capabilities['duplex'])>Double-sided</option>
                        </select>
                    </label>
                    <label>Copies
                        <input type="number" min="1" max="99" wire:model.live.debounce.400ms="items.{{ $index }}.copies" class="mt-1 w-full rounded border border-input p-2">
                    </label>
                    <label>Pages <span class="text-muted-foreground">(e.g. 1-3,5)</span>
                        <input type="text" placeholder="All" wire:model.live.debounce.400ms="items.{{ $index }}.pageRange" class="mt-1 w-full rounded border border-input p-2">
                    </label>
                </div>
                @error("items.$index.copies") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            </section>
        @endforeach

        @if ($items)
            <section class="rounded-lg border border-border bg-background p-4 space-y-3">
                <div class="grid grid-cols-2 gap-3 text-sm">
                    <label>Your name (optional)
                        <input type="text" wire:model="customerName" class="mt-1 w-full rounded border border-input p-2">
                    </label>
                    <label>Phone (optional)
                        <input type="tel" wire:model="customerPhone" class="mt-1 w-full rounded border border-input p-2">
                    </label>
                </div>
                @if ($machine->payment_mode === \App\Enums\PaymentMode::Choice && ! $machine->free_printing)
                    <fieldset class="flex gap-4 text-sm">
                        <legend class="sr-only">How will you pay?</legend>
                        <label class="flex items-center gap-2"><input type="radio" wire:model.live="paymentMethod" value="online"> Pay online</label>
                        <label class="flex items-center gap-2"><input type="radio" wire:model.live="paymentMethod" value="counter"> Pay at the counter</label>
                    </fieldset>
                @endif
                <div class="flex items-center justify-between">
                    @unless ($machine->free_printing)
                        <span class="text-lg font-semibold">Total {{ $rupees($this->total) }}</span>
                    @endunless
                    <button type="button" wire:click="submit" wire:loading.attr="disabled" x-bind:disabled="uploading"
                            class="ml-auto rounded bg-foreground px-4 py-2 text-background disabled:opacity-50">
                        <span x-show="uploading">Uploading…</span>
                        <span x-show="!uploading">{{ match (true) {
                            $this->method === \App\Enums\PaymentMethod::Online => 'Pay '.$rupees($this->total),
                            $machine->releasesOnSubmit($this->method) => 'Print',
                            default => 'Place order',
                        } }}</span>
                    </button>
                </div>
                @if ($this->method === \App\Enums\PaymentMethod::Online)
                    <p class="text-xs text-muted-foreground">You pay securely with Razorpay. Printing starts as soon as the payment goes through.</p>
                @elseif (! $machine->releasesOnSubmit($this->method))
                    <p class="text-xs text-muted-foreground">Pay at the counter. Printing starts once the shop confirms payment.</p>
                @endif
            </section>
        @endif
    @endif
</div>

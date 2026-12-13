<?php

declare(strict_types=1);

namespace App\Livewire\Shop;

use App\Actions\PlaceOrder;
use App\Enums\PaymentMethod;
use App\Models\Machine;
use App\Support\PageRange;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;
use Livewire\WithFileUploads;

/** Public shop page behind the QR code: pick files, choose settings, see the price, place the order. */
class ShopPage extends Component
{
    use WithFileUploads;

    #[Locked]
    public Machine $machine;

    /** @var array<int, mixed> index => temporary upload */
    public array $uploads = [];

    /** @var array<int, array{name: string, pages: int, color: string, copies: int, sides: string, pageRange: string}> */
    public array $items = [];

    public string $customerName = '';

    public string $customerPhone = '';

    /** Only used where the shop lets the customer choose; see Machine::paymentMethodFor(). */
    public string $paymentMethod = 'online';

    // Called from the browser after pdf.js counted the pages; the file itself uploads to uploads.{index}.
    public function addItem(string $name, int $pages): int
    {
        abort_if(count($this->items) >= config('print.max_files_per_order'), 422, 'Too many files');

        $this->items[] = ['name' => $name, 'pages' => max(1, $pages), 'color' => 'bw', 'copies' => 1, 'sides' => 'single', 'pageRange' => ''];

        return array_key_last($this->items);
    }

    public function removeItem(int $index): void
    {
        unset($this->items[$index], $this->uploads[$index]);
    }

    /** @return array{color: bool, duplex: bool} */
    #[Computed]
    public function capabilities(): array
    {
        $printers = $this->machine->printers()->where('enabled', true)->where('seen', true)->get();

        return ['color' => $printers->contains('color', true), 'duplex' => $printers->contains('duplex', true)];
    }

    #[Computed]
    public function method(): PaymentMethod
    {
        return $this->machine->paymentMethodFor($this->paymentMethod);
    }

    #[Computed]
    public function total(): int
    {
        return collect($this->items)->sum(fn (array $item): int => count(PageRange::select($item['pageRange'], $item['pages']) ?? [])
            * max(1, (int) $item['copies'])
            * $this->machine->priceFor($item['color'], $item['sides']));
    }

    public function submit(PlaceOrder $placeOrder): RedirectResponse|Redirector
    {
        $this->validate($this->rules());

        $items = collect($this->items)->map(fn (array $item, int $index): array => [
            ...$item,
            'file' => $this->uploads[$index] ?? abort(422, 'A file is still uploading'),
            'copies' => (int) $item['copies'],
        ])->values()->all();

        $order = $placeOrder($this->machine, $items, $this->customerName, $this->customerPhone, $this->paymentMethod);

        session()->push('print.orders', $order->id);

        if ($order->payment_method === PaymentMethod::Online) {
            session()->put("print.checkout.{$order->id}", true); // the order page opens Checkout once
        }

        return redirect()->route('order', $order);
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.config('print.max_files_per_order')],
            'items.*.color' => ['required', Rule::in(['bw', 'color'])],
            'items.*.copies' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.sides' => ['required', Rule::in(['single', 'double'])],
            'items.*.pageRange' => ['nullable', 'string', 'max:100'],
            'uploads.*' => ['required', 'file', 'max:'.(config('print.max_file_mb') * 1024)],
            'customerName' => ['nullable', 'string', 'max:80'],
            'customerPhone' => ['nullable', 'string', 'max:20'],
            'paymentMethod' => ['required', Rule::in([PaymentMethod::Online->value, PaymentMethod::Counter->value])],
        ];
    }

    #[Layout('components.layouts.blank')]
    public function render(): View
    {
        return view('livewire.shop.shop-page');
    }
}

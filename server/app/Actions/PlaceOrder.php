<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocumentState;
use App\Enums\PaymentMethod;
use App\Events\ShopChanged;
use App\Models\Machine;
use App\Models\Order;
use App\Models\Printer;
use App\Support\PageRange;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores a customer's files in MinIO and creates the order. Free orders and auto-paid counter orders
 * go straight to the printer; counter orders wait for "Mark paid", online ones for Razorpay.
 */
final class PlaceOrder
{
    private const MAGIC = ['%PDF', "\xFF\xD8\xFF", "\x89PNG"];

    private const PICKUP_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly MarkOrderPaid $markPaid) {}

    /** @param list<array{file: UploadedFile, name: string, pages: int, color: string, copies: int, sides: string, pageRange: ?string}> $items */
    public function __invoke(Machine $machine, array $items, ?string $customerName, ?string $customerPhone, ?string $paymentChoice = null): Order
    {
        if (! $machine->open) {
            throw ValidationException::withMessages(['items' => 'This shop is not taking orders right now.']);
        }

        $orderId = (string) Str::uuid7();
        $printers = $machine->printers()->where('enabled', true)->where('seen', true)->get();
        $documents = collect($items)->values()->map(fn (array $item, int $i): array => $this->document($item, $i + 1, $printers));

        $method = $machine->paymentMethodFor($paymentChoice);
        $paths = $this->storeFiles($orderId, $documents);

        try {
            $order = DB::transaction(fn (): Order => $this->create($machine, $orderId, $documents, $method, $customerName, $customerPhone));
        } catch (Throwable $e) {
            Storage::disk(config('print.disk'))->delete($paths);
            throw $e;
        }

        match (true) {
            $machine->releasesOnSubmit($method) => ($this->markPaid)($order),
            // The shop hears about an online order once it is paid.
            $method === PaymentMethod::Counter => ShopChanged::dispatch($machine->id),
            default => null,
        };

        return $order;
    }

    /** @return array<string, mixed> */
    private function document(array $item, int $position, Collection $printers): array
    {
        $file = $item['file'];
        $this->assertSupported($file, $item['name']);

        $selected = PageRange::select($item['pageRange'], $item['pages']);

        if ($selected === null) {
            throw ValidationException::withMessages(['items' => "The page range for {$item['name']} selects no pages."]);
        }

        return [
            'id' => (string) Str::uuid7(),
            'file' => $file,
            'position' => $position,
            'name' => Str::limit($item['name'], 250, ''),
            'size_bytes' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'color' => $item['color'],
            'copies' => $item['copies'],
            'sides' => $item['sides'],
            'page_range' => filled($item['pageRange']) ? $item['pageRange'] : null,
            'pages_declared' => $item['pages'],
            'selected' => count($selected),
            'printer_name' => $this->routePrinter($printers, $item),
        ];
    }

    private function assertSupported(UploadedFile $file, string $name): void
    {
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 4);

        if (! collect(self::MAGIC)->contains(fn (string $magic): bool => str_starts_with($head, $magic))) {
            throw ValidationException::withMessages(['items' => "{$name} is not a PDF, JPEG or PNG file."]);
        }
    }

    // JOB-05: name a printer only when the settings rule some enabled printers out.
    private function routePrinter(Collection $printers, array $item): ?string
    {
        $capable = $printers->filter(fn (Printer $printer): bool => ($item['color'] !== 'color' || $printer->color)
            && ($item['sides'] !== 'double' || $printer->duplex));

        if ($capable->isEmpty()) {
            throw ValidationException::withMessages(['items' => "This shop cannot print {$item['name']} with those settings right now."]);
        }

        return $capable->count() < $printers->count() ? $capable->first()->name : null;
    }

    /** @return list<string> */
    private function storeFiles(string $orderId, Collection $documents): array
    {
        $disk = Storage::disk(config('print.disk'));

        return $documents->map(fn (array $doc): string => $disk->putFileAs("documents/{$orderId}", $doc['file'], "{$doc['id']}.bin"))->all();
    }

    private function create(Machine $machine, string $orderId, Collection $documents, PaymentMethod $method, ?string $name, ?string $phone): Order
    {
        $order = new Order([
            'machine_id' => $machine->id,
            'pickup_code' => $this->pickupCode(),
            'channel_key' => Str::random(32),
            'customer_name' => $name ?: null,
            'customer_phone' => $phone ?: null,
            'total_paise' => $documents->sum(fn (array $doc): int => $doc['selected'] * $doc['copies'] * $machine->priceFor($doc['color'], $doc['sides'])),
            'payment_method' => $method,
        ]);
        $order->id = $orderId;
        $order->save();

        // Ids were chosen before the upload so the storage path matches the document id.
        $documents->each(fn (array $doc) => $order->documents()->make([
            ...collect($doc)->except(['id', 'file', 'selected'])->all(),
            'path' => "documents/{$orderId}/{$doc['id']}.bin",
            'state' => DocumentState::AwaitingPayment,
        ])->forceFill(['id' => $doc['id']])->save());

        return $order;
    }

    private function pickupCode(): string
    {
        return collect(range(1, 4))->map(fn (): string => self::PICKUP_ALPHABET[random_int(0, 31)])->implode('');
    }
}

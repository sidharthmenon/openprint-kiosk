<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CancelOrder;
use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Jobs\DeleteDocumentFile;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Console\Command;

/**
 * Safety net for retention: cancels orders nobody paid for, and deletes any upload whose document
 * is printed or cancelled but still has a file (normally removed straight after printing).
 * Paid documents waiting to print are never removed because time passed (JOB-04).
 */
class PruneOrders extends Command
{
    protected $signature = 'print:prune';

    protected $description = 'Cancel stale unpaid orders and delete files of finished documents';

    public function handle(CancelOrder $cancel): int
    {
        Order::query()
            ->where('status', OrderStatus::AwaitingPayment)
            ->where('created_at', '<', now()->subHours(config('print.unpaid_order_hours')))
            ->each(fn (Order $order) => $cancel($order));

        Document::query()
            ->whereIn('state', [DocumentState::Printed, DocumentState::Cancelled])
            ->whereNotNull('path')
            ->each(function (Document $document): void {
                DeleteDocumentFile::dispatch($document->path);
                $document->forceFill(['path' => null])->save();
            });

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Events\DocumentUpdated;
use App\Events\ShopChanged;
use App\Jobs\DeleteDocumentFile;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class CancelOrder
{
    public function __invoke(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->status->isOpen()) {
                return;
            }

            $order->update(['status' => OrderStatus::Cancelled]);
            $order->documents()->get()->each(fn (Document $document) => $this->cancelDocument($document));

            DocumentUpdated::dispatch($order->channel_key);
            ShopChanged::dispatch($order->machine_id);
        });
    }

    private function cancelDocument(Document $document): void
    {
        if ($document->path !== null) {
            DeleteDocumentFile::dispatch($document->path)->afterCommit();
        }

        if (! $document->state->isTerminal()) {
            $document->state = DocumentState::Cancelled;
        }

        $document->path = null;
        $document->save();
    }
}

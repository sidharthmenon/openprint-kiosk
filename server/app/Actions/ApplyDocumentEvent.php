<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocumentState as S;
use App\Enums\OrderStatus;
use App\Events\DocumentUpdated;
use App\Jobs\DeleteDocumentFile;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The cloud document state machine (SRS 4.2) for status calls from the agent.
 * A call that is not allowed from the current state is ignored without error (DM-01),
 * so late and duplicate calls are harmless and a repeated `printed` is a no-op (DM-02).
 */
final class ApplyDocumentEvent
{
    // `ready` is accepted for printed/failed because `started` is best effort and may never arrive.
    private const FROM = [
        'started' => [S::Ready, S::Failed],
        'progress' => [S::Started, S::Printing],
        'printed' => [S::Ready, S::Started, S::Printing, S::Failed],
        'failed' => [S::Ready, S::Started, S::Printing, S::Failed],
        'missing' => [S::Ready, S::Started, S::Failed],
    ];

    /** @param array<string, mixed> $data */
    public function __invoke(Document $document, string $event, array $data = []): void
    {
        DB::transaction(function () use ($document, $event, $data): void {
            $document = Document::query()->lockForUpdate()->findOrFail($document->id);

            if (! in_array($document->state, self::FROM[$event], true)) {
                return;
            }

            match ($event) {
                'started' => $this->started($document),
                'progress' => $this->progress($document, (int) $data['pagesPrinted'], (int) $data['totalPages']),
                'printed' => $this->printed($document, (int) $data['pages'], $data['printerName'] ?? null),
                'failed' => $this->problem($document, S::Failed, (string) $data['reason']),
                'missing' => $this->problem($document, S::Missing, (string) $data['reason']),
            };

            $document->save();
            DocumentUpdated::dispatch($document->order->channel_key);

            if ($document->state === S::Printed) {
                $this->completeOrderIfDone($document);
            }
        });
    }

    private function started(Document $document): void
    {
        $document->state = S::Started;
        $document->reason = null;
    }

    private function progress(Document $document, int $pagesPrinted, int $totalPages): void
    {
        $document->pages_printed = max($document->pages_printed, $pagesPrinted);
        $document->total_pages = max($document->total_pages, $totalPages);

        if ($document->pages_printed > 0) {
            $document->state = S::Printing;
        }
    }

    private function printed(Document $document, int $pages, ?string $printerName): void
    {
        $document->state = S::Printed;
        $document->printed_pages = $pages;
        $document->printer_name = $printerName ?? $document->printer_name;
        $document->reason = null;

        if ($document->path !== null) {
            DeleteDocumentFile::dispatch($document->path)->afterCommit();
            $document->path = null;
        }
    }

    private function problem(Document $document, S $state, string $reason): void
    {
        $document->state = $state;
        $document->reason = Str::limit($reason, 197);
    }

    private function completeOrderIfDone(Document $document): void
    {
        $order = $document->order;
        $done = $order->documents()->get()->every(fn (Document $d): bool => $d->state->isTerminal());

        if ($done && $order->status === OrderStatus::Paid) {
            $order->update(['status' => OrderStatus::Completed]);
        }
    }
}

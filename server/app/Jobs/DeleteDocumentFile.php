<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a customer upload once its document is printed or cancelled. Deleting a missing file is fine.
 */
class DeleteDocumentFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $path) {}

    public function handle(): void
    {
        Storage::disk(config('print.disk'))->delete($this->path);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300];
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DocumentState;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id', 'position', 'name', 'delivery', 'path', 'size_bytes', 'sha256',
        'color', 'copies', 'sides', 'page_range', 'pages_declared', 'printer_name', 'state',
    ];

    protected function casts(): array
    {
        return [
            'state' => DocumentState::class,
            'copies' => 'integer',
            'size_bytes' => 'integer',
            'pages_declared' => 'integer',
            'pages_printed' => 'integer',
            'total_pages' => 'integer',
            'printed_pages' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The job list for one machine (SRS 5.5, JOB-01..04): paid, printable states,
     * new work only while the shop is open, oldest payment first.
     */
    public function scopeJobsFor(Builder $query, Machine $machine): void
    {
        $states = [DocumentState::Started, DocumentState::Printing, DocumentState::Failed];

        if ($machine->open) {
            $states[] = DocumentState::Ready;
        }

        $query->select('documents.*')
            ->join('orders', 'orders.id', '=', 'documents.order_id')
            ->where('orders.machine_id', $machine->id)
            ->whereNotNull('orders.paid_at')
            ->whereIn('documents.state', $states)
            ->orderBy('orders.paid_at')
            ->orderBy('documents.position');
    }
}

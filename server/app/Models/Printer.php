<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PrinterFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Printer extends Model
{
    /** @use HasFactory<PrinterFactory> */
    use HasFactory, HasUuids;

    protected $fillable = ['machine_id', 'number', 'name', 'color', 'duplex', 'sizes', 'ppm', 'enabled', 'seen', 'last_seen_at'];

    protected function casts(): array
    {
        return [
            'color' => 'boolean',
            'duplex' => 'boolean',
            'sizes' => 'array',
            'enabled' => 'boolean',
            'seen' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}

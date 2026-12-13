<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentMode;
use App\Services\Razorpay;
use Database\Factories\MachineFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One shop counter. An admin creates it; a shop PC pairs to it and then authenticates with a Bearer token.
 */
class Machine extends Model implements AuthenticatableContract
{
    /** @use HasFactory<MachineFactory> */
    use Authenticatable, HasFactory, HasUuids;

    public const PRICE_KEYS = ['bw_single', 'bw_double', 'color_single', 'color_double'];

    protected $fillable = ['business_name', 'branch_tag', 'address', 'phone', 'pricing', 'auto_paid', 'free_printing', 'payment_mode', 'separators_before', 'separators_after'];

    protected $hidden = ['token_hash', 'pairing_code'];

    protected function casts(): array
    {
        return [
            'pricing' => 'array',
            'auto_paid' => 'boolean',
            'free_printing' => 'boolean',
            'payment_mode' => PaymentMode::class,
            'separators_before' => 'integer',
            'separators_after' => 'integer',
            'open' => 'boolean',
            'pairing_expires_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
        ];
    }

    public function printers(): HasMany
    {
        return $this->hasMany(Printer::class)->orderBy('number');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isOnline(): bool
    {
        return (bool) $this->last_heartbeat_at?->gt(now()->subSeconds(config('print.online_seconds')));
    }

    public function hasActiveCode(): bool
    {
        return $this->pairing_code !== null && (bool) $this->pairing_expires_at?->isFuture();
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->hasActiveCode() => "Code {$this->pairing_code} (waiting to pair)",
            $this->token_hash !== null => 'Signed in · last seen '.($this->last_heartbeat_at?->diffForHumans() ?? 'never'),
            default => 'Not signed in',
        };
    }

    /** @return list<string> what still blocks the shop from taking orders */
    public function readinessMissing(): array
    {
        $hasPrinter = $this->printers()->where('enabled', true)->where('seen', true)->exists();
        $hasPricing = $this->free_printing || collect(self::PRICE_KEYS)->every(fn (string $key): bool => is_numeric($this->pricing[$key] ?? null));

        $hasPayments = $this->free_printing || $this->payment_mode === PaymentMode::Counter || Razorpay::configured();

        return array_values(array_filter([
            $hasPrinter ? null : 'printer',
            $hasPricing ? null : 'pricing',
            $hasPayments ? null : 'payments',
        ]));
    }

    public function priceFor(string $color, string $sides): int
    {
        return $this->free_printing ? 0 : (int) ($this->pricing["{$color}_{$sides}"] ?? 0);
    }

    /** The shop's setting decides; the customer's pick only counts where the shop lets them choose. */
    public function paymentMethodFor(?string $choice): PaymentMethod
    {
        return match (true) {
            $this->free_printing => PaymentMethod::Free,
            $this->payment_mode === PaymentMode::Online => PaymentMethod::Online,
            $this->payment_mode === PaymentMode::Choice && $choice !== PaymentMethod::Counter->value => PaymentMethod::Online,
            default => PaymentMethod::Counter,
        };
    }

    /** Free orders, and counter orders at auto-paid shops, go to the printer as soon as they are placed. */
    public function releasesOnSubmit(PaymentMethod $method): bool
    {
        return $method === PaymentMethod::Free || ($method === PaymentMethod::Counter && $this->auto_paid);
    }
}

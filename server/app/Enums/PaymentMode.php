<?php

declare(strict_types=1);

namespace App\Enums;

/** How a shop takes payment (set by the admin; free printing overrides it). */
enum PaymentMode: string
{
    case Counter = 'counter';
    case Online = 'online';
    case Choice = 'choice';

    public function label(): string
    {
        return match ($this) {
            self::Counter => 'Pay at counter',
            self::Online => 'Pay online',
            self::Choice => 'Customer chooses',
        };
    }
}

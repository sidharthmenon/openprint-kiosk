<?php

declare(strict_types=1);

namespace App\Enums;

/** How one order is paid, fixed when it is placed. */
enum PaymentMethod: string
{
    case Counter = 'counter';
    case Online = 'online';
    case Free = 'free';

    public function label(): string
    {
        return match ($this) {
            self::Counter => 'Counter',
            self::Online => 'Online',
            self::Free => 'Free',
        };
    }
}

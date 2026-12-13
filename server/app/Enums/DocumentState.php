<?php

declare(strict_types=1);

namespace App\Enums;

enum DocumentState: string
{
    case AwaitingPayment = 'awaiting_payment';
    case Ready = 'ready';
    case Started = 'started';
    case Printing = 'printing';
    case Failed = 'failed';
    case Missing = 'missing';
    case Printed = 'printed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return $this === self::Printed || $this === self::Cancelled;
    }

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Waiting for payment',
            self::Ready => 'In queue',
            self::Started => 'Preparing',
            self::Printing => 'Printing',
            self::Failed => 'Problem',
            self::Missing => 'File missing',
            self::Printed => 'Printed',
            self::Cancelled => 'Cancelled',
        };
    }
}

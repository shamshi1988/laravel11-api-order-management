<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Shipped = 'shipped';

    /**
     * Statuses that count as a completed sale (used by reports).
     *
     * @return list<self>
     */
    public static function sold(): array
    {
        return [self::Paid, self::Shipped];
    }

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Paid, self::Cancelled], true),
            self::Paid => $next === self::Shipped,
            self::Cancelled, self::Shipped => false,
        };
    }
}

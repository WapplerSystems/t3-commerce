<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

/**
 * Allowed status changes of an order. Two independent axes:
 *
 *   status:          new → processing → shipped → completed
 *                    new / processing → canceled      (shipped goods: no cancel, that is a return – later)
 *   payment_status:  pending → paid | failed,  failed → paid,  paid → refunded
 *
 * Shipping before payment is allowed (invoice); for prepayment the module only warns.
 */
final class OrderStatus
{
    public const FIELD_STATUS = 'status';
    public const FIELD_PAYMENT = 'payment_status';

    public const STATUSES = ['new', 'processing', 'shipped', 'completed', 'canceled'];
    public const PAYMENT_STATUSES = ['pending', 'paid', 'failed', 'refunded'];

    private const TRANSITIONS = [
        self::FIELD_STATUS => [
            'new' => ['processing', 'shipped', 'canceled'],
            'processing' => ['shipped', 'canceled'],
            'shipped' => ['completed'],
            'completed' => [],
            'canceled' => [],
        ],
        self::FIELD_PAYMENT => [
            'pending' => ['paid', 'failed'],
            'failed' => ['paid'],
            'paid' => ['refunded'],
            'refunded' => [],
        ],
    ];

    /** @return list<string> */
    public static function next(string $field, string $current): array
    {
        return self::TRANSITIONS[$field][$current] ?? [];
    }

    public static function isAllowed(string $field, string $from, string $to): bool
    {
        return in_array($to, self::next($field, $from), true);
    }
}

<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

/**
 * Allowed status changes of an order. Two independent axes:
 *
 *   status:          new → processing → shipped → completed
 *                    new / processing → canceled      (shipped goods: no cancel, that is a return – later)
 *                    new / processing / own → on_hold → processing | canceled   (Magento "Hold": nothing ships)
 *                    own statuses (records, Magento "Order Status"): steps of the processing phase – reachable
 *                    from new, processing and each other, leading on like processing
 *   payment_status:  pending → paid | failed,  failed → paid,  paid → refunded
 *
 * Shipping before payment is allowed (invoice); for prepayment the module only warns.
 */
final class OrderStatus
{
    public const FIELD_STATUS = 'status';
    public const FIELD_PAYMENT = 'payment_status';

    public const STATUSES = ['new', 'processing', 'on_hold', 'shipped', 'completed', 'canceled'];
    /** statuses in which nothing may be shipped */
    public const NOT_SHIPPABLE = ['on_hold', 'canceled', 'completed'];
    public const PAYMENT_STATUSES = ['pending', 'paid', 'failed', 'refunded'];

    private const TRANSITIONS = [
        self::FIELD_STATUS => [
            'new' => ['processing', 'on_hold', 'shipped', 'canceled'],
            'processing' => ['on_hold', 'shipped', 'canceled'],
            'on_hold' => ['processing', 'canceled'],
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

    /** @var list<string>|null keys of the own statuses (records), loaded once */
    private static ?array $custom = null;

    /** @return list<string> */
    public static function next(string $field, string $current): array
    {
        if ($field !== self::FIELD_STATUS) {
            return self::TRANSITIONS[$field][$current] ?? [];
        }
        $custom = self::custom();
        if (in_array($current, $custom, true)) {
            // an own status is a step of processing: on like processing, or to another own status
            return [...array_values(array_diff($custom, [$current])), 'processing', 'on_hold', 'shipped', 'canceled'];
        }
        $next = self::TRANSITIONS[$field][$current] ?? [];
        return in_array($current, ['new', 'processing', 'on_hold'], true) ? [...$next, ...$custom] : $next;
    }

    /** Every order status: built in and own ones (filters, reports). @return list<string> */
    public static function all(): array
    {
        return [...self::STATUSES, ...self::custom()];
    }

    /** @return list<string> */
    public static function custom(): array
    {
        if (self::$custom === null) {
            try {
                self::$custom = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(OrderStatusRepository::class)->keys();
            } catch (\Throwable) {
                self::$custom = [];
            }
        }
        return self::$custom;
    }

    /** After records were changed (tests, DataHandler hook). */
    public static function reset(): void
    {
        self::$custom = null;
    }

    public static function isAllowed(string $field, string $from, string $to): bool
    {
        return in_array($to, self::next($field, $from), true);
    }
}

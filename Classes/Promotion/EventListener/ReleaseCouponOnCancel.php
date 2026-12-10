<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Promotion\CouponUsageService;

/** A canceled order gives its coupon use back. */
#[AsEventListener(identifier: 'ws-commerce/release-coupon-on-cancel')]
final readonly class ReleaseCouponOnCancel
{
    public function __construct(private CouponUsageService $usages) {}

    public function __invoke(OrderStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'canceled') {
            $this->usages->release((int)$event->order['uid']);
        }
    }
}

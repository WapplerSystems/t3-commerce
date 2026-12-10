<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Download\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;

/** paid → release and mail the download links; refunded / order canceled → the links stop working. */
final readonly class ReleaseDownloadsOnPayment
{
    public function __construct(private DownloadService $downloads) {}

    #[AsEventListener('ws-commerce/release-downloads')]
    public function onPayment(PaymentStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'paid' && $event->order['status'] !== 'canceled') {
            $this->downloads->release($event->order);
        } elseif ($event->newStatus === 'refunded') {
            $this->downloads->revoke($event->order);
        }
    }

    #[AsEventListener('ws-commerce/revoke-downloads')]
    public function onStatus(OrderStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'canceled') {
            $this->downloads->revoke($event->order);
        }
    }
}

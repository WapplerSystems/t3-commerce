<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Invoice\InvoiceMailer;
use WapplerSystems\Commerce\Invoice\InvoiceSettings;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;

/**
 * commerce.invoice.send = paid: the invoice mail when the payment arrives; = shipped: when the order is shipped (or
 * completed without a shipped step). Once per order (InvoiceMailer). Canceled orders get none.
 */
final readonly class SendInvoiceOnStatus
{
    public function __construct(private InvoiceMailer $invoices, private SiteFinder $siteFinder) {}

    #[AsEventListener(identifier: 'ws-commerce/send-invoice-on-payment')]
    public function onPayment(PaymentStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'paid' && (string)($event->order['status'] ?? '') !== 'canceled') {
            $this->send($event->order, InvoiceSettings::SEND_PAID);
        }
    }

    #[AsEventListener(identifier: 'ws-commerce/send-invoice-on-shipping')]
    public function onStatus(OrderStatusChangedEvent $event): void
    {
        if (in_array($event->newStatus, ['shipped', 'completed'], true)) {
            $this->send($event->order, InvoiceSettings::SEND_SHIPPED);
        }
    }

    private function send(array $order, string $moment): void
    {
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)($order['site'] ?? ''));
        } catch (\Throwable) {
            return;
        }
        if (InvoiceMailer::sendsAt($site, $moment) && (int)($order['invoice_sent_at'] ?? 0) === 0) {
            $this->invoices->send((int)$order['uid'], $site);
        }
    }
}

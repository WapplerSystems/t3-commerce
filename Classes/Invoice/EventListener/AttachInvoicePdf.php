<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Invoice\EInvoiceBuilder;
use WapplerSystems\Commerce\Invoice\InvoiceSettings;
use WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator;
use WapplerSystems\Commerce\Order\Event\BeforeOrderMailSentEvent;

/**
 * commerce.invoice.send = confirmation: the invoice PDF (ZUGFeRD with e-invoice) goes with the order confirmation to the customer (not with the
 * shop copy). If the PDF cannot be built, the mail is sent without it and the error is logged.
 */
#[AsEventListener(identifier: 'ws-commerce/attach-invoice-pdf')]
final readonly class AttachInvoicePdf
{
    public function __construct(
        private ZugferdPdfGenerator $generator,
        private \WapplerSystems\Commerce\Order\OrderRepository $orders,
        private SiteFinder $siteFinder,
        private LoggerInterface $logger,
        private \WapplerSystems\Commerce\Invoice\InvoiceMailer $invoices,
    ) {}

    public function __invoke(BeforeOrderMailSentEvent $event): void
    {
        if ($event->template !== 'OrderConfirmation' || $event->forShop || !isset($event->order['uid'], $event->order['site'])) {
            return;
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$event->order['site']);
            // with the confirmation (commerce.invoice.send = confirmation; the old switch attachToConfirmation counts too)
            if (!\WapplerSystems\Commerce\Invoice\InvoiceMailer::sendsAt($site, InvoiceSettings::SEND_CONFIRMATION) || !$this->invoices->claim((int)$event->order['uid'], time())) {
                return;
            }
            // the stored row (the mail gets the inserted values only, without column defaults)
            $order = $this->orders->findByUid((int)$event->order['uid']) ?? throw new \RuntimeException('Order not found');
            $event->email->attach($this->generator->pdf($order, $site), ZugferdPdfGenerator::fileName($order, 'pdf'), 'application/pdf');
        } catch (\Throwable $e) {
            // not attached: the claim goes back (a later send may try again)
            if (isset($event->order['uid'])) {
                $this->invoices->release((int)$event->order['uid']);
            }
            $this->logger->error('Order {number}: invoice PDF not attached: {message}', ['number' => $event->order['order_number'] ?? '', 'message' => $e->getMessage()]);
        }
    }
}

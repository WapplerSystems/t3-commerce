<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * Sends the invoice PDF once per order (commerce.invoice.send). The order's invoice_sent_at is claimed first with a
 * conditional update – two events at the same time (payment webhook and backend) cannot both send it; a failed
 * mail gives the claim back, so the next event tries again.
 */
final readonly class InvoiceMailer
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private OrderRepository $orders,
        private ZugferdPdfGenerator $pdfs,
        private OrderMailer $mailer,
        private LoggerInterface $logger,
    ) {}

    /** True if the shop sends the invoice at this moment ("paid" / "shipped" / "confirmation") for the site. */
    public static function sendsAt(Site $site, string $moment): bool
    {
        $settings = InvoiceSettings::fromSite($site);
        return $settings->enabled && $settings->send === $moment;
    }

    /**
     * Claims the order for its invoice mail. false = already sent (or claimed by someone else just now).
     */
    public function claim(int $orderUid, int $now): bool
    {
        return $this->connectionPool->getConnectionForTable(OrderRepository::TABLE)->executeStatement(
            'UPDATE ' . OrderRepository::TABLE . ' SET invoice_sent_at = ? WHERE uid = ? AND invoice_sent_at = 0',
            [$now, $orderUid],
            [Connection::PARAM_INT, Connection::PARAM_INT]
        ) === 1;
    }

    public function release(int $orderUid): void
    {
        $this->connectionPool->getConnectionForTable(OrderRepository::TABLE)->update(OrderRepository::TABLE, ['invoice_sent_at' => 0], ['uid' => $orderUid]);
    }

    /** The invoice mail with PDF, if the order has not had its invoice yet. @return bool sent */
    public function send(int $orderUid, Site $site): bool
    {
        if (!$this->claim($orderUid, time())) {
            return false;
        }
        try {
            $order = $this->orders->findByUid($orderUid) ?? throw new \RuntimeException('Order not found');
            $url = (int)$order['fe_user'] > 0 ? InvoiceMiddleware::url($site, InvoiceMiddleware::ACCOUNT . (int)$order['uid']) : '';
            $this->mailer->sendInvoice($order, $this->orders->findItems($orderUid), CheckoutSettings::fromSite($site), $site, $url, [
                'body' => $this->pdfs->pdf($order, $site),
                'name' => ZugferdPdfGenerator::fileName($order, 'pdf'),
            ]);
            return true;
        } catch (\Throwable $e) {
            $this->release($orderUid);
            $this->logger->error('Order {uid}: invoice mail failed: {message}', ['uid' => $orderUid, 'message' => $e->getMessage()]);
            return false;
        }
    }
}

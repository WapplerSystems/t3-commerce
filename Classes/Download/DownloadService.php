<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Download;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Product\DownloadableLinkRepository;

/**
 * Downloads of an order: released when the order is paid, revoked when it is canceled or the payment refunded,
 * new links on request. One purchase row per bought link (order item × link). The link in the mail carries a random
 * token; only its sha256 is stored, so a new link means a new token (the old one stops working).
 */
final class DownloadService
{
    public const TABLE = 'tx_wscommerce_downloadable_purchase';
    public const PATH = '_commerce/download/';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly OrderRepository $orders,
        private readonly DownloadableLinkRepository $links,
        private readonly OrderMailer $mailer,
        private readonly SiteFinder $siteFinder,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Creates the purchases of all downloadable lines (idempotent: existing rows are kept) and mails the links.
     *
     * @return int number of new purchases
     */
    public function release(array $order): int
    {
        $now = $this->now();
        $tokens = [];
        $fromFirstDownload = $this->expiryFromFirstDownload((string)$order['site']);
        foreach ($this->orders->findItems((int)$order['uid']) as $item) {
            foreach (array_filter(array_map('intval', explode(',', (string)$item['downloadable_links']))) as $linkUid) {
                if ($this->findPurchase((int)$item['uid'], $linkUid) !== null) {
                    continue;
                }
                $link = $this->links->findByUid($linkUid);
                if ($link === null) {
                    $this->logger->error('Order {number}: download link {link} does not exist', ['number' => $order['order_number'], 'link' => $linkUid]);
                    continue;
                }
                $token = bin2hex(random_bytes(32));
                $this->connection()->insert(self::TABLE, [
                    'crdate' => $now,
                    'tstamp' => $now,
                    'order_uid' => (int)$order['uid'],
                    'order_item' => (int)$item['uid'],
                    'link' => $linkUid,
                    'product' => (int)$item['product'],
                    'customer' => (int)$order['fe_user'],
                    'title' => mb_substr($item['title'] . ' – ' . $link['title'], 0, 255),
                    'token' => hash('sha256', $token),
                    'status' => 'active',
                    'max_downloads' => (int)$link['max_downloads'],
                    // from the release, or – with expiryStart = firstDownload – set by consume() on the first download
                    'expires_at' => (int)$link['expiry_days'] > 0 && !$fromFirstDownload ? $now + (int)$link['expiry_days'] * 86400 : 0,
                    'valid_days' => $fromFirstDownload ? max(0, (int)$link['expiry_days']) : 0,
                ]);
                $tokens[(int)$this->connection()->lastInsertId()] = $token;
            }
        }
        if ($tokens !== []) {
            $this->eventDispatcher->dispatch(new Event\DownloadsReleasedEvent(
                $order,
                array_values(array_filter($this->findForOrder((int)$order['uid']), static fn(array $p) => isset($tokens[(int)$p['uid']])))
            ));
            $this->mail($order, $tokens);
        }
        return count($tokens);
    }

    /** Order canceled or payment refunded: the links stop working. */
    public function revoke(array $order): int
    {
        return $this->connection()->update(self::TABLE, ['status' => 'revoked', 'tstamp' => $this->now()], ['order_uid' => (int)$order['uid'], 'status' => 'active']);
    }

    /** One order item fully refunded (credit memo): its links stop working. */
    public function revokeItem(int $orderItem): int
    {
        return $this->connection()->update(self::TABLE, ['status' => 'revoked', 'tstamp' => $this->now()], ['order_item' => $orderItem, 'status' => 'active']);
    }

    /** New tokens for all active purchases (lost mail, forwarded link) and a new mail; the old links stop working. */
    public function renew(array $order): int
    {
        $tokens = [];
        foreach ($this->findForOrder((int)$order['uid']) as $purchase) {
            if ($purchase['status'] !== 'active') {
                continue;
            }
            $token = bin2hex(random_bytes(32));
            $this->connection()->update(self::TABLE, ['token' => hash('sha256', $token), 'tstamp' => $this->now()], ['uid' => (int)$purchase['uid']]);
            $tokens[(int)$purchase['uid']] = $token;
        }
        if ($tokens !== []) {
            $this->mail($order, $tokens);
        }
        return count($tokens);
    }

    /** @return list<array<string, mixed>> */
    public function findForOrder(int $order): array
    {
        $qb = $this->connection()->createQueryBuilder();
        return $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function findByUid(int $uid): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : $row;
    }

    public function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $this->connection()->select(['*'], self::TABLE, ['token' => hash('sha256', $token)])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * Counts a download if the purchase is active, not expired and below its limit – in one UPDATE, so parallel
     * requests cannot exceed the limit. Returns why not otherwise.
     *
     * @return 'ok'|'revoked'|'expired'|'exhausted'
     */
    public function consume(array $purchase): string
    {
        if ($purchase['status'] !== 'active') {
            return 'revoked';
        }
        $now = $this->now();
        if ((int)$purchase['expires_at'] > 0 && (int)$purchase['expires_at'] < $now) {
            return 'expired';
        }
        // the first download starts the validity period of "valid_days" purchases
        $counted = $this->connection()->executeStatement(
            'UPDATE ' . self::TABLE . ' SET downloads_used = downloads_used + 1, last_download = ?,'
            . ' expires_at = CASE WHEN expires_at = 0 AND valid_days > 0 THEN ? + valid_days * 86400 ELSE expires_at END'
            . ' WHERE uid = ? AND status = ? AND (max_downloads = 0 OR downloads_used < max_downloads)',
            [$now, $now, (int)$purchase['uid'], 'active'],
            [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_STR]
        );
        return $counted === 1 ? 'ok' : 'exhausted';
    }

    private function expiryFromFirstDownload(string $site): bool
    {
        try {
            return $this->siteFinder->getSiteByIdentifier($site)->getSettings()->get('commerce.downloads.expiryStart', 'release') === 'firstDownload';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function url(Site $site, string $token): string
    {
        return rtrim((string)$site->getBase(), '/') . '/' . self::PATH . $token;
    }

    /** @param array<int, string> $tokens purchase uid => plain token */
    private function mail(array $order, array $tokens): void
    {
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
            $downloads = [];
            foreach ($this->findForOrder((int)$order['uid']) as $purchase) {
                if (isset($tokens[(int)$purchase['uid']])) {
                    $downloads[] = $purchase + ['url' => self::url($site, $tokens[(int)$purchase['uid']])];
                }
            }
            $this->mailer->sendDownloads($order, $downloads, CheckoutSettings::fromSite($site), $site);
        } catch (\Throwable $e) {
            // the purchases exist; the shop can send new links from the order module
            $this->logger->error('Order {number}: download mail failed: {message}', ['number' => $order['order_number'], 'message' => $e->getMessage()]);
        }
    }

    private function findPurchase(int $orderItem, int $link): ?array
    {
        $row = $this->connection()->select(['uid'], self::TABLE, ['order_item' => $orderItem, 'link' => $link])->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}

<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Quote;

use Doctrine\DBAL\ArrayParameterType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Numbering\NumberRange;
use WapplerSystems\Commerce\Numbering\NumberRangeService;
use WapplerSystems\Commerce\Order\OrderMailer;

/**
 * Quote requests (Magento B2B: "request a quote"): the cart is sent as a request instead of being ordered – always for
 * carts with "price on request" products, for every cart when commerce.quotes.enabled. The request is stored with a
 * number from the quote number range and a snapshot of the lines, mailed to the shop and as a confirmation to the
 * customer, and the cart is emptied. The offer itself is made outside the shop (ERP, mail): QuoteRequestedEvent.
 */
final class QuoteService
{
    public const TABLE = 'tx_wscommerce_quote';
    public const STATUSES = ['new', 'answered'];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly NumberRangeService $numbers,
        private readonly CartRepository $carts,
        private readonly CartSession $session,
        private readonly OrderMailer $mailer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
    ) {}

    /** May this cart be sent as a quote request? */
    public function allowed(CartView $cart, Site $site): bool
    {
        $settings = QuoteSettings::fromSite($site);
        return !$cart->isEmpty() && $settings->pid > 0 && ($settings->enabled || $cart->hasLinesOnRequest());
    }

    /**
     * @param array{company?: string, name?: string, email?: string, phone?: string, country?: string, comment?: string} $contact
     * @return array<string, mixed> the stored request with "items"
     * @throws \RuntimeException not allowed (empty cart, quotes off)
     */
    public function request(Site $site, int $language, CartView $cart, array $contact, string $currency, int $feUser = 0): array
    {
        if (!$this->allowed($cart, $site)) {
            throw new \RuntimeException('Quote request not allowed for this cart', 1766100001);
        }
        $items = [];
        foreach ($cart->lines as $line) {
            $items[] = [
                'sku' => $line->sku,
                'title' => $line->title,
                'quantity' => $line->quantity,
                'variant' => array_map(static fn($v) => ['label' => $v->label, 'value' => $v->text], $line->variant),
                'options' => $line->options,
                'onRequest' => $line->onRequest,
                'unitPrice' => $line->onRequest ? null : $line->unitPrice,
                'rowTotal' => $line->onRequest ? null : $line->rowTotal,
                'product' => $line->productUid,
            ];
        }
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->beginTransaction();
        try {
            $row = [
                'crdate' => $now,
                'tstamp' => $now,
                'number' => $this->numbers->next($connection, NumberRange::fromSite($site, 'quote'), $now),
                'site' => $site->getIdentifier(),
                'language' => $language,
                'fe_user' => $feUser,
                'status' => 'new',
                'company' => mb_substr(trim((string)($contact['company'] ?? '')), 0, 255),
                'name' => mb_substr(trim((string)($contact['name'] ?? '')), 0, 255),
                'email' => mb_substr(trim((string)($contact['email'] ?? '')), 0, 255),
                'phone' => mb_substr(trim((string)($contact['phone'] ?? '')), 0, 64),
                'country' => strtoupper(substr(trim((string)($contact['country'] ?? '')), 0, 2)),
                'comment' => mb_substr(trim((string)($contact['comment'] ?? '')), 0, 5000),
                'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
                'currency' => $currency,
                'subtotal' => $cart->subtotal,
            ];
            $connection->insert(self::TABLE, $row);
            $row['uid'] = (int)$connection->lastInsertId();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $row['items'] = $items;

        if (($cartRow = $this->session->getCart()) !== null) {
            $this->carts->delete((int)$cartRow['uid']);
            $this->session->forget();
        }
        $recipient = ['email' => $row['email'], 'billing_first_name' => $row['name'], 'billing_last_name' => '', 'order_language' => $language, 'order_number' => $row['number']];
        foreach ([false, true] as $forShop) {
            try {
                $this->mailer->sendQuote($recipient, $row, CheckoutSettings::fromSite($site, $language), $site, $forShop);
            } catch (\Throwable $e) {
                $this->logger->error('Quote {number}: mail failed: {message}', ['number' => $row['number'], 'message' => $e->getMessage(), 'forShop' => $forShop]);
            }
        }
        $this->eventDispatcher->dispatch(new Event\QuoteRequestedEvent($row));
        return $row;
    }

    /**
     * @param list<string> $sites
     * @return list<array<string, mixed>> newest first, with decoded "items"
     */
    public function find(array $sites, string $status = ''): array
    {
        if ($sites === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->in('site', $qb->createNamedParameter($sites, ArrayParameterType::STRING)))
            ->orderBy('crdate', 'DESC')->setMaxResults(200);
        if ($status !== '') {
            $qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
        }
        return array_map(self::decode(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /** @return array<string, mixed>|null */
    public function findByUid(int $uid): ?array
    {
        $row = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : self::decode($row);
    }

    public function markAnswered(int $uid, int $backendUser): bool
    {
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        return $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['status' => 'answered', 'answered_at' => $now, 'answered_by' => $backendUser, 'tstamp' => $now], ['uid' => $uid, 'status' => 'new']) > 0;
    }

    private static function decode(array $row): array
    {
        $row['items'] = json_decode((string)$row['items'], true) ?: [];
        return $row;
    }
}

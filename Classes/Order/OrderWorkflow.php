<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\SysLog\Type as SystemLogType;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * Status changes of orders with their consequences – the only way to change status and payment status.
 *
 * One transaction: the order row is locked, the transition checked against the current value (two people working
 * on the same order: the second gets "changed meanwhile"), the change and its timestamp written, on cancel the
 * stock of the lines given back, a history row written. After the commit: caches, sys_log, events, and – if asked
 * for – a mail to the customer. A failing mail does not undo the change; the caller gets the error to show it.
 *
 * Permission: modify access to the order table and "edit content" on the order folder (as for a DataHandler update),
 * live workspace only.
 */
final class OrderWorkflow
{
    private const HISTORY_TABLE = 'tx_wscommerce_order_history';
    private const TIMESTAMPS = [
        OrderStatus::FIELD_STATUS => ['shipped' => 'shipped_at', 'completed' => 'completed_at', 'canceled' => 'canceled_at'],
        OrderStatus::FIELD_PAYMENT => ['paid' => 'paid_at'],
    ];
    private const MAILS = [
        OrderStatus::FIELD_STATUS => ['shipped' => 'OrderShipped', 'canceled' => 'OrderCanceled'],
        OrderStatus::FIELD_PAYMENT => ['paid' => 'PaymentReceived'],
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly OrderRepository $orders,
        private readonly ProductTypeRegistry $types,
        private readonly OrderMailer $mailer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CacheManager $cacheManager,
        private readonly SiteFinder $siteFinder,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
        private readonly \WapplerSystems\Commerce\Inventory\StockRepository $stocks,
        private readonly \WapplerSystems\Commerce\Search\SearchIndexQueue $indexQueue,
    ) {}

    /** Is there a customer mail for this change? (the module offers the checkbox only then) */
    public static function hasMail(string $field, string $to): bool
    {
        return isset(self::MAILS[$field][$to]);
    }

    /**
     * @param 'status'|'payment_status' $field
     * @param string|null $expectedFrom the value the user saw; another current value = someone else was faster
     * @return array{order: array<string, mixed>, mailError: ?string}
     * @throws OrderTransitionException nothing was changed
     */
    public function change(int $orderUid, string $field, string $to, BackendUserAuthentication $user, string $comment = '', bool $notify = false, string $trackingNumber = '', ?string $expectedFrom = null): array
    {
        $order = $this->orders->findByUid($orderUid) ?? throw new OrderTransitionException('not_found');
        $this->assertAccess($order, $user);
        return $this->apply($order, $field, $to, $user, $comment, $notify, $trackingNumber, $expectedFrom);
    }

    /**
     * A change without backend user: payment provider (return, webhook), scheduler. Same rules, lock, history
     * (be_user 0, the source in the comment) and events; logged via the logger instead of sys_log.
     *
     * @return array{order: array<string, mixed>, mailError: ?string}
     * @throws OrderTransitionException
     */
    public function changeBySystem(int $orderUid, string $field, string $to, string $comment, bool $notify = false, ?string $expectedFrom = null): array
    {
        $order = $this->orders->findByUid($orderUid) ?? throw new OrderTransitionException('not_found');
        return $this->apply($order, $field, $to, null, $comment, $notify, '', $expectedFrom);
    }

    /** @return array{order: array<string, mixed>, mailError: ?string} */
    private function apply(array $order, string $field, string $to, ?BackendUserAuthentication $user, string $comment, bool $notify, string $trackingNumber, ?string $expectedFrom): array
    {
        if (!in_array($field, [OrderStatus::FIELD_STATUS, OrderStatus::FIELD_PAYMENT], true)) {
            throw new OrderTransitionException('not_allowed', sprintf('Unknown field "%s"', $field));
        }
        $orderUid = (int)$order['uid'];
        $comment = mb_substr(trim($comment), 0, 2000);
        $trackingNumber = mb_substr(trim($trackingNumber), 0, 255);
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(OrderRepository::TABLE);
        $restocked = [];

        $connection->beginTransaction();
        try {
            $from = $this->lockCurrent($connection, $orderUid, $field);
            if ($expectedFrom !== null && $expectedFrom !== $from) {
                throw new OrderTransitionException('changed_meanwhile');
            }
            if (!OrderStatus::isAllowed($field, $from, $to)) {
                throw new OrderTransitionException($from === (string)$order[$field] ? 'not_allowed' : 'changed_meanwhile');
            }
            $update = [$field => $to, 'tstamp' => $now];
            if (isset(self::TIMESTAMPS[$field][$to])) {
                $update[self::TIMESTAMPS[$field][$to]] = $now;
            }
            if ($field === OrderStatus::FIELD_STATUS && $to === 'shipped' && $trackingNumber !== '') {
                $update['tracking_number'] = $trackingNumber;
            }
            $connection->update(OrderRepository::TABLE, $update, ['uid' => $orderUid]);

            if ($field === OrderStatus::FIELD_STATUS && $to === 'canceled') {
                $restocked = $this->restock($connection, $orderUid);
            }
            $connection->insert(self::HISTORY_TABLE, [
                'crdate' => $now,
                'order_uid' => $orderUid,
                'be_user' => (int)($user?->user['uid'] ?? 0),
                'field' => $field,
                'old_value' => $from,
                'new_value' => $to,
                'comment' => $comment,
                'notified' => (int)($notify && self::hasMail($field, $to)),
            ]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $order = $this->orders->findByUid($orderUid) ?? $order;
        if ($restocked !== []) {
            // stock back above 0: detail pages and listings may show "in stock" again
            $tags = array_map(static fn(int $uid) => ProductRowRepository::TABLE . '_' . $uid, $restocked);
            $this->cacheManager->flushCachesInGroupByTags('pages', [...$tags, ProductRowRepository::TABLE]);
            // availability in the price and search index
            $this->indexQueue->products($restocked);
        }
        $user?->writelog(
            SystemLogType::DB,
            SystemLogDatabaseAction::UPDATE,
            SystemLogErrorClassification::MESSAGE,
            null,
            'Order {number}: {field} changed from "{from}" to "{to}"',
            ['number' => $order['order_number'], 'field' => $field, 'from' => $from, 'to' => $to],
            OrderRepository::TABLE,
            $orderUid,
            null,
            (int)$order['pid'],
        );
        if ($user === null) {
            $this->logger->info('Order {number}: {field} changed from "{from}" to "{to}" ({source})', ['number' => $order['order_number'], 'field' => $field, 'from' => $from, 'to' => $to, 'source' => $comment]);
        }
        $userUid = (int)($user?->user['uid'] ?? 0);
        $this->eventDispatcher->dispatch($field === OrderStatus::FIELD_STATUS
            ? new OrderStatusChangedEvent($order, $from, $to, $userUid)
            : new PaymentStatusChangedEvent($order, $from, $to, $userUid));

        $mailError = null;
        if ($notify && self::hasMail($field, $to)) {
            try {
                $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
                $this->mailer->sendStatusMail(self::MAILS[$field][$to], $order, $this->orders->findItems($orderUid), CheckoutSettings::fromSite($site), $site, $comment);
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
                $this->logger->error('Order {number}: status mail failed: {message}', ['number' => $order['order_number'], 'message' => $mailError]);
            }
        }
        return ['order' => $order, 'mailError' => $mailError];
    }

    /**
     * A note in the order history without a status change (field "note"), e.g. a refund the payment provider
     * reported. $user 0 = system.
     */
    public function note(int $orderUid, string $comment, int $user = 0): void
    {
        $this->connectionPool->getConnectionForTable(self::HISTORY_TABLE)->insert(self::HISTORY_TABLE, [
            'crdate' => (int)$this->context->getPropertyFromAspect('date', 'timestamp'),
            'order_uid' => $orderUid,
            'be_user' => $user,
            'field' => 'note',
            'old_value' => '',
            'new_value' => '',
            'comment' => mb_substr(trim($comment), 0, 2000),
            'notified' => 0,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function findHistory(int $orderUid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::HISTORY_TABLE);
        return $qb->select('*')->from(self::HISTORY_TABLE)
            ->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($orderUid, Connection::PARAM_INT)))
            ->orderBy('uid', 'DESC')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /** May this user change orders in this folder? (also used by the module to show or hide the actions) */
    public function canChange(array $order, BackendUserAuthentication $user): bool
    {
        try {
            $this->assertAccess($order, $user);
            return true;
        } catch (OrderTransitionException) {
            return false;
        }
    }

    private function assertAccess(array $order, BackendUserAuthentication $user): void
    {
        if ($user->workspace !== 0) {
            throw new OrderTransitionException('no_access', 'Orders can only be changed in the live workspace');
        }
        if (!$user->check('tables_modify', OrderRepository::TABLE)) {
            throw new OrderTransitionException('no_access', 'No modify access to the order table');
        }
        $pid = (int)$order['pid'];
        $page = $pid > 0 ? BackendUtility::getRecord('pages', $pid) : null;
        if ($page === null) {
            if (!$user->isAdmin()) {
                throw new OrderTransitionException('no_access', 'Order is not in a folder');
            }
            return;
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [], $user);
        if (!$dataHandler->hasPagePermission(Permission::CONTENT_EDIT, $page)) {
            throw new OrderTransitionException('no_access', sprintf('No content edit permission on page %d', $pid));
        }
    }

    private function lockCurrent(Connection $connection, int $orderUid, string $field): string
    {
        // SQLite has no row locks (and no FOR UPDATE); its write transactions are serialized anyway
        $lock = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform ? '' : ' FOR UPDATE';
        return (string)$connection->executeQuery(
            'SELECT ' . $connection->quoteIdentifier($field) . ' FROM ' . OrderRepository::TABLE . ' WHERE uid = ?' . $lock,
            [$orderUid],
            [Connection::PARAM_INT]
        )->fetchOne();
    }

    /**
     * Gives the stock of a canceled order back (lines of types with own stock).
     *
     * @return list<int> product uids
     */
    private function restock(Connection $connection, int $orderUid): array
    {
        $restocked = [];
        // back into the stock the order was booked against
        $inventoryStock = (int)$connection->executeQuery('SELECT inventory_stock FROM ' . OrderRepository::TABLE . ' WHERE uid = ?', [$orderUid], [Connection::PARAM_INT])->fetchOne();
        // pieces a credit memo already put back into stock are not booked twice
        $alreadyRestocked = [];
        foreach ($connection->executeQuery(
            'SELECT i.order_item, SUM(i.quantity) AS quantity FROM tx_wscommerce_creditmemo_item i JOIN tx_wscommerce_creditmemo m ON m.uid = i.memo_uid WHERE m.order_uid = ? AND i.restocked = 1 GROUP BY i.order_item',
            [$orderUid],
            [Connection::PARAM_INT]
        )->fetchAllAssociative() as $row) {
            $alreadyRestocked[(int)$row['order_item']] = (int)$row['quantity'];
        }
        $items = $this->orders->findItems($orderUid);
        $unmanaged = $this->stocks->unmanaged(array_map(static fn(array $item) => (int)$item['product'], $items));
        foreach ($items as $item) {
            $type = (string)$item['product_type'];
            $quantity = (int)$item['quantity'] - ($alreadyRestocked[(int)$item['uid']] ?? 0);
            if ($quantity <= 0 || !$this->types->has($type) || !$this->types->get($type)->hasOwnStock() || in_array((int)$item['product'], $unmanaged, true)) {
                continue;
            }
            $this->stocks->restock($connection, (int)$item['product'], $quantity, $inventoryStock);
            $restocked[] = (int)$item['product'];
            if ((int)$item['parent_product'] > 0) {
                $restocked[] = (int)$item['parent_product'];
            }
        }
        return array_values(array_unique($restocked));
    }
}

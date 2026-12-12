<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Returns;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Numbering\NumberRange;
use WapplerSystems\Commerce\Numbering\NumberRangeService;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Refund\CreditMemoRepository;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Refund\Exception\RefundException;
use WapplerSystems\Commerce\Returns\Event\ReturnStatusChangedEvent;
use WapplerSystems\Commerce\Returns\Exception\ReturnException;

/**
 * Return requests (Magento: RMA). The customer requests a return of physical pieces of a shipped order within
 * commerce.returns.days after shipping; the shop approves (with instructions) or rejects (with a reason) and, once the
 * goods are back, completes the return: a credit memo over the returned pieces, optionally back into stock.
 *
 * Pieces in an open return (requested, approved) or already refunded cannot be requested again. Every step mails the
 * customer (the request also the shop), dispatches ReturnStatusChangedEvent and puts a ReturnStatusChangedMessage on
 * the bus.
 */
final readonly class ReturnService
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private OrderRepository $orders,
        private ReturnRepository $returns,
        private CreditMemoRepository $memos,
        private CreditMemoService $creditMemos,
        private ProductTypeRegistry $types,
        private NumberRangeService $numbers,
        private OrderMailer $mailer,
        private SiteFinder $siteFinder,
        private EventDispatcherInterface $eventDispatcher,
        private Context $context,
        private LoggerInterface $logger,
    ) {}

    /**
     * Can the customer request a return, and which pieces?
     *
     * @return array{allowed: bool, reason: string, until: int, items: array<int, array{item: array<string, mixed>, quantity: int}>}
     */
    public function returnable(array $order, Site $site): array
    {
        $settings = ReturnSettings::fromSite($site);
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $until = $settings->days > 0 && (int)$order['shipped_at'] > 0 ? (int)$order['shipped_at'] + $settings->days * 86400 : 0;
        $result = ['allowed' => false, 'reason' => '', 'until' => $until, 'items' => []];
        if (!$settings->enabled) {
            $result['reason'] = 'disabled';
            return $result;
        }
        if (!in_array($order['status'], ['shipped', 'completed'], true) || (int)$order['shipped_at'] === 0) {
            $result['reason'] = 'not_shipped';
            return $result;
        }
        if ($until > 0 && $now > $until) {
            $result['reason'] = 'expired';
            return $result;
        }
        $refunded = $this->memos->refundedItems((int)$order['uid']);
        $open = $this->returns->openQuantities((int)$order['uid']);
        foreach ($this->orders->findItems((int)$order['uid']) as $item) {
            $type = (string)$item['product_type'];
            // shipped goods only: downloads, services and courses are not sent back
            if (!$this->types->has($type) || !$this->types->get($type)->isShippable()) {
                continue;
            }
            $left = (int)$item['quantity'] - ($refunded[(int)$item['uid']]['quantity'] ?? 0) - ($open[(int)$item['uid']] ?? 0);
            if ($left > 0) {
                $result['items'][(int)$item['uid']] = ['item' => $item, 'quantity' => $left];
            }
        }
        $result['allowed'] = $result['items'] !== [];
        $result['reason'] = $result['allowed'] ? '' : 'nothing_left';
        return $result;
    }

    /**
     * The customer's return request. $feUser must own the order.
     *
     * @param array<int, int> $quantities order item uid => pieces
     * @throws ReturnException nothing was written
     */
    public function request(int $orderUid, int $feUser, Site $site, array $quantities, string $reason, string $comment): array
    {
        $quantities = array_filter(array_map('intval', $quantities), static fn(int $q) => $q > 0);
        if ($quantities === []) {
            throw new ReturnException('empty');
        }
        $settings = ReturnSettings::fromSite($site);
        if (!in_array($reason, $settings->reasons, true)) {
            throw new ReturnException('reason');
        }
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            // row lock: two submits cannot request the same pieces twice
            $order = $connection->executeQuery('SELECT * FROM ' . OrderRepository::TABLE . ' WHERE uid = ? FOR UPDATE', [$orderUid], [Connection::PARAM_INT])->fetchAssociative();
            if ($order === false || $feUser <= 0 || (int)$order['fe_user'] !== $feUser || (string)$order['site'] !== $site->getIdentifier()) {
                throw new ReturnException('not_found');
            }
            $returnable = $this->returnable($order, $site);
            if (!$returnable['allowed']) {
                throw new ReturnException($returnable['reason']);
            }
            $lines = [];
            foreach ($quantities as $itemUid => $quantity) {
                $entry = $returnable['items'][$itemUid] ?? throw new ReturnException('unknown_item');
                if ($quantity > $entry['quantity']) {
                    throw new ReturnException('too_many', [(string)$entry['item']['title'], $entry['quantity']]);
                }
                $lines[] = ['order_item' => $itemUid, 'sku' => (string)$entry['item']['sku'], 'title' => (string)$entry['item']['title'], 'quantity' => $quantity];
            }
            $return = [
                'crdate' => $now,
                'tstamp' => $now,
                'order_uid' => $orderUid,
                'number' => $this->numbers->next($connection, NumberRange::fromSite($site, 'return'), $now),
                'status' => 'requested',
                'items' => json_encode($lines),
                'reason' => $reason,
                'comment' => mb_substr(trim($comment), 0, 2000),
                'answer' => '',
            ];
            $connection->insert(ReturnRepository::TABLE, $return);
            $return['uid'] = (int)$connection->lastInsertId();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $return = $this->returns->findByUid($return['uid']);
        $this->mail($order, $return, false);
        $this->mail($order, $return, true);
        $this->dispatch($order, $return, '');
        return $return;
    }

    /** Shop: the return is accepted; $answer tells the customer how to send the goods. */
    public function approve(int $returnUid, string $answer, int $backendUser, bool $notify): array
    {
        return $this->transition($returnUid, ['requested'], 'approved', $answer, $backendUser, $notify);
    }

    /** Shop: the return is refused; the reason is required and goes to the customer. */
    public function reject(int $returnUid, string $answer, int $backendUser, bool $notify): array
    {
        if (trim($answer) === '') {
            throw new ReturnException('answer_required');
        }
        return $this->transition($returnUid, ['requested', 'approved'], 'rejected', $answer, $backendUser, $notify);
    }

    /**
     * Shop: the goods are back – credit memo over the returned pieces (as far as they are still refundable) plus an
     * optional shipping refund; the return is completed. $online: the money goes back through the payment provider.
     *
     * @return array{return: array<string, mixed>, memo: array<string, mixed>, mailError: ?string}
     */
    public function complete(int $returnUid, bool $restock, string $shippingRefund, int $backendUser, bool $notify, bool $online = false): array
    {
        $return = $this->returns->findByUid($returnUid) ?? throw new ReturnException('not_found');
        if (!in_array($return['status'], ['requested', 'approved'], true)) {
            throw new ReturnException('changed_meanwhile');
        }
        $order = $this->orders->findByUid((int)$return['order_uid']) ?? throw new ReturnException('not_found');
        $refundable = $this->creditMemos->refundable($order)['items'];
        $quantities = [];
        foreach ($return['lines'] as $line) {
            $quantity = min((int)$line['quantity'], $refundable[(int)$line['order_item']]['quantity'] ?? 0);
            if ($quantity > 0) {
                $quantities[(int)$line['order_item']] = ($quantities[(int)$line['order_item']] ?? 0) + $quantity;
            }
        }
        $shippingRefund = str_replace(',', '.', trim($shippingRefund));
        $shippingRefund = is_numeric($shippingRefund) ? $shippingRefund : '0';
        if ($quantities === [] && bccomp($shippingRefund, '0', 2) <= 0) {
            throw new ReturnException('nothing_refundable');
        }
        // claim the return first: a second click does not create a second credit memo
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $claimed = $this->connection()->executeStatement(
            'UPDATE ' . ReturnRepository::TABLE . ' SET status = ?, tstamp = ?, be_user = ? WHERE uid = ? AND status IN (?, ?)',
            ['completed', $now, $backendUser, $returnUid, 'requested', 'approved']
        );
        if ($claimed === 0) {
            throw new ReturnException('changed_meanwhile');
        }
        try {
            $memo = $this->creditMemos->create((int)$order['uid'], $quantities, $shippingRefund, $restock, 'Return ' . $return['number'], $backendUser, $returnUid, '0', $online);
        } catch (RefundException $e) {
            $this->connection()->update(ReturnRepository::TABLE, ['status' => $return['status'], 'tstamp' => $now], ['uid' => $returnUid]);
            throw new ReturnException('refund.' . $e->reason, $e->arguments);
        }
        $this->connection()->update(ReturnRepository::TABLE, ['creditmemo_uid' => (int)$memo['uid']], ['uid' => $returnUid]);
        $completed = $this->returns->findByUid($returnUid);
        $order = $this->orders->findByUid((int)$order['uid']) ?? $order;
        $this->dispatch($order, $completed, (string)$return['status']);
        // the customer gets the credit memo mail (it names the refund); no separate return mail
        $mailError = $notify ? $this->creditMemos->sendMail($memo) : null;
        return ['return' => $completed, 'memo' => $memo, 'mailError' => $mailError];
    }

    /** @param list<string> $from */
    private function transition(int $returnUid, array $from, string $to, string $answer, int $backendUser, bool $notify): array
    {
        $return = $this->returns->findByUid($returnUid) ?? throw new ReturnException('not_found');
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $qb = $this->connection()->createQueryBuilder();
        $updated = $qb->update(ReturnRepository::TABLE)
            ->set('status', $to)
            ->set('answer', mb_substr(trim($answer), 0, 2000))
            ->set('be_user', $backendUser)
            ->set('tstamp', $now)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($returnUid, Connection::PARAM_INT)),
                $qb->expr()->in('status', $qb->createNamedParameter($from, Connection::PARAM_STR_ARRAY)),
            )
            ->executeStatement();
        if ($updated === 0) {
            throw new ReturnException('changed_meanwhile');
        }
        $changed = $this->returns->findByUid($returnUid);
        $order = $this->orders->findByUid((int)$changed['order_uid']) ?? throw new ReturnException('not_found');
        $mailError = $notify ? $this->mail($order, $changed, false) : null;
        $this->dispatch($order, $changed, (string)$return['status']);
        return ['return' => $changed, 'mailError' => $mailError];
    }

    private function mail(array $order, array $return, bool $forShop): ?string
    {
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
            $settings = CheckoutSettings::fromSite($site);
            if ($forShop && $settings->shopEmail === '') {
                return null;
            }
            $this->mailer->sendReturn($order, $return, $settings, $site, $forShop);
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('Return {number}: mail failed: {message}', ['number' => $return['number'], 'message' => $e->getMessage()]);
            return $e->getMessage();
        }
    }

    private function dispatch(array $order, array $return, string $from): void
    {
        $this->eventDispatcher->dispatch(new ReturnStatusChangedEvent($order, $return, $from, (string)$return['status']));
        $this->logger->info('Return {number} of order {order}: {from} → {to}', ['number' => $return['number'], 'order' => $order['order_number'], 'from' => $from ?: '-', 'to' => $return['status']]);
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(ReturnRepository::TABLE);
    }
}

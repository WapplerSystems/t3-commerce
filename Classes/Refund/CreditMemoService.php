<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Refund;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Refund\Event\CreditMemoCreatedEvent;
use WapplerSystems\Commerce\Refund\Exception\RefundException;

/**
 * Credit memos (Magento: credit memo): refund chosen quantities of order items and part of the shipping costs.
 *
 * Amounts: the refunded share of a line is its value after cart discounts (row total − discount share) and its tax
 * share, both in proportion to the quantity; refunding the last pieces of a line takes the exact remainder, so all
 * credit memos of a line add up to the line. Shipping the same way. Prices incl. tax: memo total = lines + shipping;
 * excl. tax: plus the tax.
 *
 * One transaction with a row lock on the order: two editors cannot refund the same pieces twice. Afterwards:
 * restocked products' caches, downloads of fully refunded lines revoked, payment status "refunded" once everything is
 * refunded, event + message (for the ERP), optional mail.
 *
 * Money: with $online the memo total is refunded through the payment provider of the order (OnlineRefundService) inside
 * the same transaction – a refusal of the provider leaves no credit memo. Without it the memo is "offline": the money
 * goes back by bank transfer or at the provider by hand.
 */
final readonly class CreditMemoService
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private OrderRepository $orders,
        private CreditMemoRepository $memos,
        private OrderWorkflow $workflow,
        private ProductTypeRegistry $types,
        private DownloadService $downloads,
        private CacheManager $cacheManager,
        private EventDispatcherInterface $eventDispatcher,
        private Context $context,
        private LoggerInterface $logger,
        private \WapplerSystems\Commerce\Numbering\NumberRangeService $numbers,
        private \TYPO3\CMS\Core\Site\SiteFinder $siteFinder,
        private \WapplerSystems\Commerce\Order\OrderMailer $mailer,
        private \WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator $pdfs,
        private \WapplerSystems\Commerce\Inventory\StockRepository $stocks,
        private \WapplerSystems\Commerce\Payment\OnlineRefundService $onlineRefunds,
        private readonly \WapplerSystems\Commerce\Search\SearchIndexQueue $indexQueue,
    ) {}

    /**
     * What can still be refunded: per order item the pieces, and the shipping amount.
     *
     * @return array{items: array<int, array{item: array<string, mixed>, quantity: int, restockable: bool}>, shipping: string, fee: string}
     */
    public function refundable(array $order): array
    {
        $refunded = $this->memos->refundedItems((int)$order['uid']);
        $items = [];
        $orderItems = $this->orders->findItems((int)$order['uid']);
        $unmanaged = $this->stocks->unmanaged(array_map(static fn(array $item) => (int)$item['product'], $orderItems));
        foreach ($orderItems as $item) {
            $left = (int)$item['quantity'] - ($refunded[(int)$item['uid']]['quantity'] ?? 0);
            $type = (string)$item['product_type'];
            $items[(int)$item['uid']] = [
                'item' => $item,
                'quantity' => max(0, $left),
                'restockable' => $this->types->has($type) && $this->types->get($type)->hasOwnStock() && !in_array((int)$item['product'], $unmanaged, true),
            ];
        }
        $refunded = $this->memos->refundedShipping((int)$order['uid']);
        return [
            'items' => $items,
            'shipping' => bcsub(bcadd((string)$order['shipping_total'], '0', 2), $refunded['amount'], 2),
            'fee' => bcsub(bcadd((string)$order['payment_fee'], '0', 2), $refunded['fee'], 2),
        ];
    }

    /**
     * @param array<int, int> $quantities order item uid => pieces to refund
     * @return array<string, mixed> the credit memo
     * @throws RefundException nothing was written
     */
    public function create(int $orderUid, array $quantities, string $shippingRefund, bool $restock, string $comment, int $backendUser, int $returnUid = 0, string $feeRefund = '0', bool $online = false): array
    {
        $quantities = array_filter(array_map('intval', $quantities), static fn(int $q) => $q > 0);
        $amount = static fn(string $v): string => is_numeric(str_replace(',', '.', trim($v))) ? bcadd(str_replace(',', '.', trim($v)), '0', 2) : '0.00';
        $shippingRefund = $amount($shippingRefund);
        $feeRefund = $amount($feeRefund);
        if (bccomp($shippingRefund, '0', 2) < 0 || bccomp($feeRefund, '0', 2) < 0) {
            throw new RefundException('negative');
        }
        if ($quantities === [] && bccomp($shippingRefund, '0', 2) === 0 && bccomp($feeRefund, '0', 2) === 0) {
            throw new RefundException('empty');
        }
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(OrderRepository::TABLE);
        $restocked = [];
        $refund = null;

        $connection->beginTransaction();
        try {
            $order = $connection->executeQuery('SELECT * FROM ' . OrderRepository::TABLE . ' WHERE uid = ? FOR UPDATE', [$orderUid], [Connection::PARAM_INT])->fetchAssociative()
                ?: throw new RefundException('not_found');
            if (bccomp((string)$order['refunded_total'], (string)$order['grand_total'], 2) >= 0) {
                throw new RefundException('already_refunded');
            }
            $inclTax = (bool)$order['prices_include_tax'];
            $refundable = $this->refundable($order);
            $refundedItems = $this->memos->refundedItems($orderUid);

            $lines = [];
            foreach ($quantities as $itemUid => $quantity) {
                $entry = $refundable['items'][$itemUid] ?? throw new RefundException('unknown_item');
                if ($quantity > $entry['quantity']) {
                    throw new RefundException('too_many', [(string)$entry['item']['title'], $entry['quantity']]);
                }
                $item = $entry['item'];
                $ordered = max(1, (int)$item['quantity']);
                $value = bcsub((string)$item['row_total'], (string)$item['discount_amount'], 2);
                $tax = bcadd((string)$item['tax_amount'], '0', 2);
                if ($quantity === $entry['quantity']) {
                    // the last pieces: the exact remainder
                    $rowTotal = bcsub($value, $refundedItems[$itemUid]['row_total'] ?? '0', 2);
                    $taxAmount = bcsub($tax, $refundedItems[$itemUid]['tax_amount'] ?? '0', 2);
                } else {
                    $rowTotal = self::round(bcdiv(bcmul($value, (string)$quantity, 8), (string)$ordered, 8));
                    $taxAmount = self::round(bcdiv(bcmul($tax, (string)$quantity, 8), (string)$ordered, 8));
                }
                $lines[] = [
                    'order_item' => $itemUid,
                    'product' => (int)$item['product'],
                    'parent_product' => (int)$item['parent_product'],
                    'sku' => (string)$item['sku'],
                    'title' => (string)$item['title'],
                    'details' => (string)$item['details'],
                    'quantity' => $quantity,
                    'row_total' => $rowTotal,
                    'tax_rate' => (string)$item['tax_rate'],
                    'tax_amount' => $taxAmount,
                    'restocked' => (int)($restock && $entry['restockable']),
                    'fully' => $quantity === $entry['quantity'],
                ];
            }

            if (bccomp($shippingRefund, $refundable['shipping'], 2) > 0) {
                throw new RefundException('shipping_too_high', [$refundable['shipping']]);
            }
            $shippingTax = '0.00';
            if (bccomp($shippingRefund, '0', 2) > 0) {
                $shippingTotalTax = bcadd((string)$order['shipping_tax'], '0', 2);
                $shippingTax = bccomp($shippingRefund, $refundable['shipping'], 2) === 0
                    ? bcsub($shippingTotalTax, $this->memos->refundedShipping($orderUid)['tax'], 2)
                    : self::round(bcdiv(bcmul($shippingTotalTax, $shippingRefund, 8), bcadd((string)$order['shipping_total'], '0', 2), 8));
            }

            if (bccomp($feeRefund, $refundable['fee'], 2) > 0) {
                throw new RefundException('fee_too_high', [$refundable['fee']]);
            }
            $feeTax = '0.00';
            if (bccomp($feeRefund, '0', 2) > 0) {
                $feeTotalTax = bcadd((string)$order['payment_fee_tax'], '0', 2);
                $feeTax = bccomp($feeRefund, $refundable['fee'], 2) === 0
                    ? bcsub($feeTotalTax, $this->memos->refundedShipping($orderUid)['feeTax'], 2)
                    : self::round(bcdiv(bcmul($feeTotalTax, $feeRefund, 8), bcadd((string)$order['payment_fee'], '0', 2), 8));
            }

            $subtotal = '0.00';
            $taxTotal = bcadd($shippingTax, $feeTax, 2);
            $perRate = [];
            foreach ($lines as $line) {
                $subtotal = bcadd($subtotal, $line['row_total'], 2);
                $taxTotal = bcadd($taxTotal, $line['tax_amount'], 2);
                $rate = self::rate($line['tax_rate']);
                $perRate[$rate] = bcadd($perRate[$rate] ?? '0.00', $line['tax_amount'], 2);
            }
            if (bccomp($shippingTax, '0', 2) !== 0) {
                $rate = self::rate((string)$order['shipping_tax_rate']);
                $perRate[$rate] = bcadd($perRate[$rate] ?? '0.00', $shippingTax, 2);
            }
            if (bccomp($feeTax, '0', 2) !== 0) {
                $rate = self::rate((string)$order['payment_fee_tax_rate']);
                $perRate[$rate] = bcadd($perRate[$rate] ?? '0.00', $feeTax, 2);
            }
            ksort($perRate, SORT_NUMERIC);
            $grand = bcadd(bcadd($subtotal, $shippingRefund, 2), $feeRefund, 2);
            if (!$inclTax) {
                $grand = bcadd($grand, $taxTotal, 2);
            }
            $alreadyRefunded = bcadd((string)$order['refunded_total'], '0', 2);
            if (bccomp(bcadd($alreadyRefunded, $grand, 2), bcadd((string)$order['grand_total'], '0', 2), 2) > 0) {
                throw new RefundException('exceeds_total');
            }

            $sequence = count($this->memos->findForOrder($orderUid)) + 1;
            $number = $this->numbers->next($connection, \WapplerSystems\Commerce\Numbering\NumberRange::fromSite($this->siteFinder->getSiteByIdentifier((string)$order['site']), 'creditmemo'), $now);
            if ($online) {
                // the request id repeats only for the same memo number and amount (a retry after a lost answer),
                // so the provider never pays the same credit memo twice
                $refund = $this->onlineRefunds->refund($order, $grand, 'wsc-refund-' . $orderUid . '-' . $number . '-' . $grand, 'Credit memo ' . $number, $now);
            }
            $memo = [
                'crdate' => $now,
                'order_uid' => $orderUid,
                'sequence' => $sequence,
                'number' => $number,
                'be_user' => $backendUser,
                'return_uid' => $returnUid,
                'subtotal' => $subtotal,
                'shipping_refund' => $shippingRefund,
                'shipping_tax' => $shippingTax,
                'shipping_tax_rate' => (string)$order['shipping_tax_rate'],
                'payment_fee_refund' => $feeRefund,
                'payment_fee_tax' => $feeTax,
                'payment_fee_tax_rate' => (string)$order['payment_fee_tax_rate'],
                'tax_total' => $taxTotal,
                'grand_total' => $grand,
                'tax_breakdown' => json_encode(array_map(static fn($rate, $amount) => ['rate' => (string)$rate, 'amount' => $amount], array_keys($perRate), $perRate)),
                'restocked' => (int)$restock,
                'comment' => mb_substr(trim($comment), 0, 2000),
                'refund_status' => $refund['status'] ?? '',
                'refund_reference' => mb_substr($refund['reference'] ?? '', 0, 255),
            ];
            $connection->insert(CreditMemoRepository::TABLE, $memo);
            $memo['uid'] = (int)$connection->lastInsertId();
            foreach ($lines as &$line) {
                $connection->insert(CreditMemoRepository::ITEM_TABLE, ['memo_uid' => $memo['uid']] + array_diff_key($line, ['parent_product' => 1, 'fully' => 1]));
                if ($line['restocked']) {
                    $this->stocks->restock($connection, (int)$line['product'], (int)$line['quantity'], (int)($order['inventory_stock'] ?? 0));
                    $restocked[] = $line['product'];
                    if ($line['parent_product'] > 0) {
                        $restocked[] = $line['parent_product'];
                    }
                }
            }
            unset($line);
            $connection->executeStatement(
                'UPDATE ' . OrderRepository::TABLE . ' SET refunded_total = refunded_total + ?, tstamp = ? WHERE uid = ?',
                [$grand, $now, $orderUid],
                [Connection::PARAM_STR, Connection::PARAM_INT, Connection::PARAM_INT]
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            if ($refund !== null) {
                // the provider paid, the credit memo is gone: someone has to book it by hand
                $this->logger->critical('Order {order}: refunded {amount} online ({reference}) but the credit memo could not be stored: {message}', ['order' => $orderUid, 'amount' => $grand ?? '', 'reference' => $refund['reference'], 'message' => $e->getMessage()]);
            }
            throw $e;
        }

        if ($restocked !== []) {
            $tags = array_map(static fn(int $uid) => ProductRowRepository::TABLE . '_' . $uid, array_unique($restocked));
            $this->cacheManager->flushCachesInGroupByTags('pages', [...$tags, ProductRowRepository::TABLE]);
            $this->indexQueue->products(array_values(array_unique($restocked)));
        }
        foreach ($lines as $line) {
            if ($line['fully']) {
                $this->downloads->revokeItem($line['order_item']);
            }
        }
        $order = $this->orders->findByUid($orderUid) ?? $order;
        if (bccomp((string)$order['refunded_total'], (string)$order['grand_total'], 2) >= 0 && $order['payment_status'] === 'paid') {
            try {
                $order = $this->workflow->changeBySystem($orderUid, 'payment_status', 'refunded', 'Fully refunded by credit memo ' . $memo['number'])['order'];
            } catch (OrderTransitionException $e) {
                $this->logger->info('Order {number}: payment status not set to refunded ({reason})', ['number' => $order['order_number'], 'reason' => $e->reason]);
            }
        }
        $items = $this->memos->findItems((int)$memo['uid']);
        $this->eventDispatcher->dispatch(new CreditMemoCreatedEvent($order, $memo, $items));
        $this->logger->info('Order {number}: credit memo {memo} over {amount} created', ['number' => $order['order_number'], 'memo' => $memo['number'], 'amount' => $memo['grand_total']]);
        return $memo;
    }

    /**
     * Everything that is not refunded yet, in one credit memo (cancellation of a paid order, payment refunded).
     * null if nothing is left.
     */
    public function createFull(int $orderUid, bool $restock, string $comment, bool $online = false): ?array
    {
        $order = $this->orders->findByUid($orderUid);
        if ($order === null) {
            return null;
        }
        $refundable = $this->refundable($order);
        $quantities = array_filter(array_map(static fn(array $entry) => $entry['quantity'], $refundable['items']));
        if ($quantities === [] && bccomp($refundable['shipping'], '0', 2) <= 0 && bccomp($refundable['fee'], '0', 2) <= 0) {
            return null;
        }
        return $this->create($orderUid, $quantities, $refundable['shipping'], $restock, $comment, 0, 0, $refundable['fee'], $online);
    }

    /**
     * The credit memo to the customer (with the credit note PDF when the shop issues invoices). Returns the error message or null.
     *
     * @param array<string, mixed> $memo
     */
    public function sendMail(array $memo): ?string
    {
        $order = $this->orders->findByUid((int)$memo['order_uid']);
        if ($order === null) {
            return 'Order not found';
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
            $pdf = null;
            $invoices = \WapplerSystems\Commerce\Invoice\InvoiceSettings::isEnabledFor($site);
            // the credit note as PDF (ZUGFeRD 381 with e-invoice) – not when credit notes come from an ERP
            if ($invoices) {
                $pdf = ['body' => $this->pdfs->pdf($order, $site, $memo), 'name' => \WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator::fileName($order, 'pdf', $memo)];
            }
            // the order token exists as hash only: a link for customers with an account, guests get the PDF
            $url = $invoices && (int)$order['fe_user'] > 0
                ? \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($site, \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::ACCOUNT . (int)$order['uid'] . '/' . \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::CREDIT_NOTE . '/' . (int)$memo['sequence'])
                : '';
            $this->mailer->sendCreditMemo($order, $memo, $this->memos->findItems((int)$memo['uid']), \WapplerSystems\Commerce\Checkout\CheckoutSettings::fromSite($site), $site, $url, $pdf);
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('Credit memo {number}: mail failed: {message}', ['number' => $memo['number'], 'message' => $e->getMessage()]);
            return $e->getMessage();
        }
    }

    private static function round(string $value): string
    {
        return bcadd($value, bccomp($value, '0', 8) >= 0 ? '0.005' : '-0.005', 2);
    }

    private static function rate(string $rate): string
    {
        $rate = rtrim(rtrim(bcadd($rate, '0', 4), '0'), '.');
        return $rate === '' ? '0' : $rate;
    }
}

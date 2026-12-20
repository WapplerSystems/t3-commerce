<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Refund;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** Credit memos of orders and what is already refunded per order item. */
final readonly class CreditMemoRepository
{
    public const TABLE = 'tx_wscommerce_creditmemo';
    public const ITEM_TABLE = 'tx_wscommerce_creditmemo_item';

    public function __construct(private ConnectionPool $connectionPool) {}

    /** @return list<array<string, mixed>> */
    public function findForOrder(int $order): array
    {
        return $this->connection()->select(['*'], self::TABLE, ['order_uid' => $order], [], ['sequence' => 'ASC'])->fetchAllAssociative();
    }

    public function findBySequence(int $order, int $sequence): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['order_uid' => $order, 'sequence' => $sequence])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * The final result of an online refund that the provider first reported as pending.
     *
     * @return int number of credit memos changed (0: no pending memo with this refund)
     */
    public function finishPendingRefund(string $refundReference, string $status): int
    {
        if ($refundReference === '') {
            return 0;
        }
        return $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['refund_status' => $status], ['refund_reference' => $refundReference, 'refund_status' => 'pending']);
    }

    public function findByUid(int $uid): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function findItems(int $memo): array
    {
        return $this->connection()->select(['*'], self::ITEM_TABLE, ['memo_uid' => $memo], [], ['uid' => 'ASC'])->fetchAllAssociative();
    }

    /**
     * Refunded so far per order item.
     *
     * @return array<int, array{quantity: int, row_total: string, tax_amount: string, restocked: int}>
     */
    public function refundedItems(int $order): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $rows = $qb->select('i.order_item', 'i.quantity', 'i.row_total', 'i.tax_amount', 'i.restocked')
            ->from(self::ITEM_TABLE, 'i')
            ->join('i', self::TABLE, 'm', $qb->expr()->eq('m.uid', $qb->quoteIdentifier('i.memo_uid')))
            ->where($qb->expr()->eq('m.order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)))
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $item = (int)$row['order_item'];
            $current = $result[$item] ?? ['quantity' => 0, 'row_total' => '0.00', 'tax_amount' => '0.00', 'restocked' => 0];
            $result[$item] = [
                'quantity' => $current['quantity'] + (int)$row['quantity'],
                'row_total' => bcadd($current['row_total'], (string)$row['row_total'], 2),
                'tax_amount' => bcadd($current['tax_amount'], (string)$row['tax_amount'], 2),
                'restocked' => $current['restocked'] + ((int)$row['restocked'] ? (int)$row['quantity'] : 0),
            ];
        }
        return $result;
    }

    /** @return array{amount: string, tax: string, fee: string, feeTax: string} shipping and payment fee refunded so far */
    public function refundedShipping(int $order): array
    {
        $result = ['amount' => '0.00', 'tax' => '0.00', 'fee' => '0.00', 'feeTax' => '0.00'];
        foreach ($this->findForOrder($order) as $memo) {
            $result['amount'] = bcadd($result['amount'], (string)$memo['shipping_refund'], 2);
            $result['tax'] = bcadd($result['tax'], (string)$memo['shipping_tax'], 2);
            $result['fee'] = bcadd($result['fee'], (string)$memo['payment_fee_refund'], 2);
            $result['feeTax'] = bcadd($result['feeTax'], (string)$memo['payment_fee_tax'], 2);
        }
        return $result;
    }

    /**
     * The credit memo as order-like data for the invoice template and the e-invoice: totals of the memo, its lines as
     * items (unit price = row total / quantity).
     *
     * @return array{order: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function asDocument(array $order, array $memo): array
    {
        $items = array_map(static fn(array $item) => $item + [
            'unit_price' => bcdiv((string)$item['row_total'], (string)max(1, (int)$item['quantity']), 2),
            'discount_amount' => '0',
            'product_type' => '',
        ], $this->findItems((int)$memo['uid']));
        $document = array_replace($order, [
            'subtotal' => $memo['subtotal'],
            'discount_total' => '0',
            'discounts' => '[]',
            'shipping_total' => $memo['shipping_refund'],
            'shipping_tax' => $memo['shipping_tax'],
            'shipping_tax_rate' => $memo['shipping_tax_rate'],
            'shipping_title' => bccomp((string)$memo['shipping_refund'], '0', 2) > 0 ? $order['shipping_title'] : '',
            'payment_fee' => $memo['payment_fee_refund'],
            'payment_fee_tax' => $memo['payment_fee_tax'],
            'payment_fee_tax_rate' => $memo['payment_fee_tax_rate'],
            'tax_total' => $memo['tax_total'],
            'grand_total' => $memo['grand_total'],
            'tax_breakdown' => $memo['tax_breakdown'],
        ]);
        return ['order' => $document, 'items' => $items];
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}

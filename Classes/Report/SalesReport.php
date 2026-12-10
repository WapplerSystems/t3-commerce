<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Report;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * Sales figures of one order folder for a period [from, to): canceled orders are left out (shown as a count only).
 * Amounts are summed with bcmath per currency – a shop with CHF and EUR gets two columns, never a mixed sum.
 * Totals are gross as stored (grand_total incl. tax for B2C shops).
 */
final readonly class SalesReport
{
    public function __construct(private ConnectionPool $connectionPool) {}

    /**
     * @return array{
     *   orders: int, canceled: int,
     *   currencies: array<string, array{orders: int, revenue: string, average: string, discounts: string, shipping: string, fees: string, tax: string, taxRates: array<string, string>}>,
     *   periods: list<array{label: string, orders: int, revenue: array<string, string>}>,
     *   payment: list<array{title: string, orders: int, revenue: array<string, string>}>,
     *   status: array<string, int>
     * }
     */
    public function summary(int $folder, int $from, int $to, bool $byMonth): array
    {
        $qb = $this->orders($folder, $from, $to);
        $rows = $qb->select('crdate', 'status', 'currency', 'grand_total', 'discount_total', 'shipping_total', 'payment_fee', 'tax_total', 'tax_breakdown', 'payment_title')
            ->orderBy('crdate')
            ->executeQuery()
            ->fetchAllAssociative();

        $result = ['orders' => 0, 'canceled' => 0, 'currencies' => [], 'periods' => [], 'payment' => [], 'status' => []];
        $periods = [];
        $payment = [];
        foreach ($rows as $row) {
            $status = (string)$row['status'];
            $result['status'][$status] = ($result['status'][$status] ?? 0) + 1;
            if ($status === 'canceled') {
                $result['canceled']++;
                continue;
            }
            $result['orders']++;
            $currency = (string)$row['currency'];
            $c = $result['currencies'][$currency] ?? ['orders' => 0, 'revenue' => '0.00', 'average' => '0.00', 'discounts' => '0.00', 'shipping' => '0.00', 'fees' => '0.00', 'tax' => '0.00', 'taxRates' => []];
            $c['orders']++;
            $c['revenue'] = bcadd($c['revenue'], (string)$row['grand_total'], 2);
            $c['discounts'] = bcadd($c['discounts'], (string)$row['discount_total'], 2);
            $c['shipping'] = bcadd($c['shipping'], (string)$row['shipping_total'], 2);
            $c['fees'] = bcadd($c['fees'], (string)$row['payment_fee'], 2);
            $c['tax'] = bcadd($c['tax'], (string)$row['tax_total'], 2);
            foreach (json_decode((string)$row['tax_breakdown'], true) ?: [] as $line) {
                $rate = (string)($line['rate'] ?? '0');
                $c['taxRates'][$rate] = bcadd($c['taxRates'][$rate] ?? '0.00', (string)($line['amount'] ?? '0'), 2);
            }
            $result['currencies'][$currency] = $c;

            $key = date($byMonth ? 'Y-m' : 'Y-m-d', (int)$row['crdate']);
            $periods[$key]['orders'] = ($periods[$key]['orders'] ?? 0) + 1;
            $periods[$key]['revenue'][$currency] = bcadd($periods[$key]['revenue'][$currency] ?? '0.00', (string)$row['grand_total'], 2);

            $title = (string)$row['payment_title'];
            $payment[$title]['orders'] = ($payment[$title]['orders'] ?? 0) + 1;
            $payment[$title]['revenue'][$currency] = bcadd($payment[$title]['revenue'][$currency] ?? '0.00', (string)$row['grand_total'], 2);
        }
        foreach ($result['currencies'] as &$c) {
            $c['average'] = bcdiv($c['revenue'], (string)max(1, $c['orders']), 2);
            uksort($c['taxRates'], static fn($a, $b) => bccomp((string)$a, (string)$b, 4));
        }
        unset($c);
        foreach ($periods as $label => $period) {
            $result['periods'][] = ['label' => (string)$label, 'orders' => $period['orders'], 'revenue' => $period['revenue']];
        }
        uasort($payment, static fn($a, $b) => $b['orders'] <=> $a['orders']);
        foreach ($payment as $title => $p) {
            $result['payment'][] = ['title' => (string)$title, 'orders' => $p['orders'], 'revenue' => $p['revenue']];
        }
        return $result;
    }

    /**
     * Best-selling products by pieces (net of cart discounts per line), canceled orders excluded.
     *
     * @return list<array{product: int, sku: string, title: string, quantity: int, revenue: string, currency: string, orders: int}>
     */
    public function bestsellers(int $folder, int $from, int $to, int $limit = 20): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::ITEM_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return array_map(static fn(array $row) => [
            'product' => (int)$row['product'],
            'sku' => (string)$row['sku'],
            'title' => (string)$row['title'],
            'quantity' => (int)$row['quantity'],
            'revenue' => bcadd((string)$row['revenue'], '0', 2),
            'currency' => (string)$row['currency'],
            'orders' => (int)$row['orders'],
        ], $qb->select('i.product', 'o.currency')
            ->addSelectLiteral(
                'MAX(' . $qb->quoteIdentifier('i.sku') . ') AS ' . $qb->quoteIdentifier('sku'),
                'MAX(' . $qb->quoteIdentifier('i.title') . ') AS ' . $qb->quoteIdentifier('title'),
                'SUM(' . $qb->quoteIdentifier('i.quantity') . ') AS ' . $qb->quoteIdentifier('quantity'),
                'SUM(' . $qb->quoteIdentifier('i.row_total') . ' - ' . $qb->quoteIdentifier('i.discount_amount') . ') AS ' . $qb->quoteIdentifier('revenue'),
                'COUNT(DISTINCT ' . $qb->quoteIdentifier('o.uid') . ') AS ' . $qb->quoteIdentifier('orders'),
            )
            ->from(OrderRepository::ITEM_TABLE, 'i')
            ->join('i', OrderRepository::TABLE, 'o', $qb->expr()->eq('o.uid', $qb->quoteIdentifier('i.order_uid')))
            ->where(
                $qb->expr()->eq('o.pid', $qb->createNamedParameter($folder, Connection::PARAM_INT)),
                $qb->expr()->gte('o.crdate', $qb->createNamedParameter($from, Connection::PARAM_INT)),
                $qb->expr()->lt('o.crdate', $qb->createNamedParameter($to, Connection::PARAM_INT)),
                $qb->expr()->neq('o.status', $qb->createNamedParameter('canceled')),
                $qb->expr()->eq('o.deleted', 0),
            )
            ->groupBy('i.product', 'o.currency')
            ->orderBy('quantity', 'DESC')
            ->addOrderBy('revenue', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative());
    }

    private function orders(int $folder, int $from, int $to): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->from(OrderRepository::TABLE)->where(
            $qb->expr()->eq('pid', $qb->createNamedParameter($folder, Connection::PARAM_INT)),
            $qb->expr()->gte('crdate', $qb->createNamedParameter($from, Connection::PARAM_INT)),
            $qb->expr()->lt('crdate', $qb->createNamedParameter($to, Connection::PARAM_INT)),
        );
    }
}

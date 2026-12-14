<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Endpoint;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use WapplerSystems\Commerce\Api\ApiException;
use WapplerSystems\Commerce\Api\ApiRequest;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderStatus;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Shipping\Exception\ShipmentException;
use WapplerSystems\Commerce\Shipping\ShipmentRepository;
use WapplerSystems\Commerce\Shipping\ShipmentService;

/**
 * Orders for an ERP: list (export, polling with updated_since + cursor), one order with everything an ERP books,
 * status / payment changes and shipments. Writes go through the same services as the backend (OrderWorkflow,
 * ShipmentService): same transitions, locks, history, events and customer mails; the history names the API key.
 *
 * Amounts are decimal strings with two places ("49.00"), times ISO 8601, the order number is the identifier.
 */
final readonly class OrderEndpoint
{
    private const ADDRESS = ['company', 'first_name', 'last_name', 'street', 'zip', 'city', 'region', 'country'];

    public function __construct(
        private ConnectionPool $connectionPool,
        private OrderRepository $orders,
        private OrderWorkflow $workflow,
        private ShipmentService $shipmentService,
        private ShipmentRepository $shipments,
    ) {}

    /**
     * GET /v1/orders – filters: status, payment_status, created_since, updated_since; limit (1–200, default 50),
     * cursor (from next_cursor). Ordered by uid, so a cursor never skips or repeats an order.
     */
    public function list(ApiRequest $request): ResponseInterface
    {
        $stores = $request->stores();
        if ($stores === []) {
            return new JsonResponse(['data' => [], 'next_cursor' => null]);
        }
        $limit = $request->int('limit', 50, 1, 200);
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->select('*')->from(OrderRepository::TABLE)
            ->where($qb->expr()->in('site', $qb->createNamedParameter($stores, \Doctrine\DBAL\ArrayParameterType::STRING)))
            ->orderBy('uid')
            ->setMaxResults($limit + 1);
        foreach (['status' => OrderStatus::STATUSES, 'payment_status' => OrderStatus::PAYMENT_STATUSES] as $field => $allowed) {
            $value = (string)($request->query[$field] ?? '');
            if ($value !== '') {
                $values = array_values(array_intersect(explode(',', $value), $allowed));
                if ($values === []) {
                    throw new ApiException(400, 'Bad request', '', [$field => 'one or more of: ' . implode(', ', $allowed)]);
                }
                $qb->andWhere($qb->expr()->in($field, $qb->createNamedParameter($values, \Doctrine\DBAL\ArrayParameterType::STRING)));
            }
        }
        foreach (['created_since' => 'crdate', 'updated_since' => 'tstamp'] as $param => $column) {
            $time = $request->time($param);
            if ($time !== null) {
                $qb->andWhere($qb->expr()->gte($column, $qb->createNamedParameter($time, Connection::PARAM_INT)));
            }
        }
        $cursor = (string)($request->query['cursor'] ?? '');
        if ($cursor !== '') {
            $after = base64_decode($cursor, true);
            if ($after === false || !ctype_digit($after)) {
                throw new ApiException(400, 'Bad request', '', ['cursor' => 'invalid']);
            }
            $qb->andWhere($qb->expr()->gt('uid', $qb->createNamedParameter((int)$after, Connection::PARAM_INT)));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return new JsonResponse([
            'data' => array_map(fn(array $row) => $this->present($row, false), $rows),
            'next_cursor' => $more ? base64_encode((string)$rows[count($rows) - 1]['uid']) : null,
        ]);
    }

    /** GET /v1/orders/{number} – with items, discounts, taxes, addresses and shipments. */
    public function show(ApiRequest $request): ResponseInterface
    {
        return new JsonResponse($this->present($this->find($request), true));
    }

    /**
     * POST /v1/orders/{number}/status – {"field": "status"|"payment_status", "value": "shipped", "comment": "…",
     * "notify": true, "expected": "processing"} (expected: refused with 409 if the order moved on meanwhile).
     */
    public function status(ApiRequest $request): ResponseInterface
    {
        $order = $this->find($request);
        $field = (string)($request->body['field'] ?? 'status');
        $value = (string)($request->body['value'] ?? '');
        if (!in_array($field, [OrderStatus::FIELD_STATUS, OrderStatus::FIELD_PAYMENT], true)) {
            throw new ApiException(422, 'Unprocessable', '', ['field' => 'status or payment_status']);
        }
        if ($value === '') {
            throw new ApiException(422, 'Unprocessable', '', ['value' => 'required']);
        }
        try {
            $result = $this->workflow->changeBySystem(
                (int)$order['uid'],
                $field,
                $value,
                trim('API: ' . $request->key->title . ' ' . (string)($request->body['comment'] ?? '')),
                (bool)($request->body['notify'] ?? false),
                isset($request->body['expected']) ? (string)$request->body['expected'] : null,
            );
        } catch (OrderTransitionException $e) {
            throw new ApiException($e->reason === 'changed_meanwhile' ? 409 : 422, 'Transition refused', $e->getMessage(), [$field => $e->reason]);
        }
        $response = $this->present($this->orders->findByUid((int)$order['uid']) ?? $result['order'], true);
        if ($result['mailError'] !== null) {
            $response['warnings'] = ['mail' => 'The customer mail could not be sent.'];
        }
        return new JsonResponse($response);
    }

    /**
     * POST /v1/orders/{number}/shipments – {"items": [{"id": <order item id> | "sku": "…", "quantity": 1}],
     * "carrier": "Post", "tracking": "99…", "comment": "…", "notify": true}. Without items: everything still open.
     */
    public function shipment(ApiRequest $request): ResponseInterface
    {
        $order = $this->find($request);
        $open = $this->shipmentService->shippable($order);
        $quantities = [];
        $items = $request->body['items'] ?? null;
        if ($items === null) {
            foreach ($open as $uid => $line) {
                if ($line['remaining'] > 0) {
                    $quantities[$uid] = $line['remaining'];
                }
            }
        } else {
            foreach ((array)$items as $index => $item) {
                $uid = (int)($item['id'] ?? 0);
                if ($uid === 0 && isset($item['sku'])) {
                    foreach ($open as $candidate => $line) {
                        if ((string)$line['item']['sku'] === (string)$item['sku'] && $line['remaining'] > 0) {
                            $uid = $candidate;
                            break;
                        }
                    }
                }
                if (!isset($open[$uid])) {
                    throw new ApiException(422, 'Unprocessable', '', ['items.' . $index => 'not a shippable item of this order']);
                }
                $quantities[$uid] = ($quantities[$uid] ?? 0) + max(0, (int)($item['quantity'] ?? 0));
            }
        }
        try {
            $result = $this->shipmentService->create(
                (int)$order['uid'],
                $quantities,
                (string)($request->body['carrier'] ?? ''),
                (string)($request->body['tracking'] ?? ''),
                trim((string)($request->body['comment'] ?? '')),
                (bool)($request->body['notify'] ?? true),
                null,
            );
        } catch (ShipmentException $e) {
            throw new ApiException($e->reason === 'not_found' ? 404 : 422, 'Shipment refused', $e->reason, ['items' => $e->reason]);
        }
        $response = ['shipment' => $this->presentShipment($result['shipment'] + ['items' => $this->shipments->findItems((int)$result['shipment']['uid'])]), 'complete' => $result['complete'], 'order' => $this->present($result['order'], false)];
        if ($result['mailError'] !== null) {
            $response['warnings'] = ['mail' => 'The customer mail could not be sent.'];
        }
        return new JsonResponse($response, 201);
    }

    /** @throws ApiException 404 – also for an order of a store the key may not see (no hint that it exists) */
    private function find(ApiRequest $request): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $row = $qb->select('*')->from(OrderRepository::TABLE)
            ->where($qb->expr()->eq('order_number', $qb->createNamedParameter($request->params['number'] ?? '')))
            ->executeQuery()->fetchAssociative();
        if ($row === false || !in_array((string)$row['site'], $request->stores(), true)) {
            throw new ApiException(404, 'Not found', 'No such order.');
        }
        return $row;
    }

    /** An order as the API shows it (also the payload of webhooks). @return array<string, mixed> */
    public function present(array $row, bool $details = true): array
    {
        $money = static fn($value): string => bcadd(is_numeric($value) ? (string)$value : '0', '0', 2);
        $time = static fn($value): ?string => (int)$value > 0 ? date('c', (int)$value) : null;
        $address = static function (string $prefix) use ($row): array {
            $result = [];
            foreach (self::ADDRESS as $field) {
                $result[$field] = (string)($row[$prefix . '_' . $field] ?? '');
            }
            return $result;
        };
        $data = [
            'number' => (string)$row['order_number'],
            'invoice_number' => (string)($row['invoice_number'] ?? '') ?: null,
            'store' => (string)$row['site'],
            'created_at' => $time($row['crdate']),
            'updated_at' => $time($row['tstamp']),
            'status' => (string)$row['status'],
            'payment_status' => (string)$row['payment_status'],
            'currency' => (string)$row['currency'],
            'prices_include_tax' => (bool)$row['prices_include_tax'],
            'email' => (string)$row['email'],
            'customer_id' => (int)$row['fe_user'] ?: null,
            'totals' => [
                'subtotal' => $money($row['subtotal']),
                'discount' => $money($row['discount_total']),
                'shipping' => $money($row['shipping_total']),
                'payment_fee' => $money($row['payment_fee']),
                'tax' => $money($row['tax_total']),
                'grand_total' => $money($row['grand_total']),
                'refunded' => $money($row['refunded_total']),
            ],
        ];
        if (!$details) {
            return $data;
        }
        $data += [
            'phone' => (string)$row['phone'],
            'billing_address' => $address('billing'),
            'shipping_address' => (bool)$row['shipping_same'] ? $address('billing') : $address('shipping'),
            'shipping_method' => ['id' => (int)$row['shipping_method'], 'title' => (string)$row['shipping_title']],
            'payment_method' => ['id' => (int)$row['payment_method'], 'title' => (string)$row['payment_title'], 'provider' => (string)$row['payment_provider']],
            'coupon_code' => (string)$row['coupon_code'] ?: null,
            'discounts' => json_decode((string)$row['discounts'], true) ?: [],
            'taxes' => json_decode((string)$row['tax_breakdown'], true) ?: [],
            'shipping_tax' => ['rate' => (string)$row['shipping_tax_rate'], 'amount' => $money($row['shipping_tax'])],
            'buyer_reference' => (string)$row['buyer_reference'] ?: null,
            'buyer_vat_id' => (string)$row['buyer_vat_id'] ?: null,
            'reverse_charge' => (bool)$row['reverse_charge'],
            'comment' => (string)$row['comment'] ?: null,
            'paid_at' => $time($row['paid_at']),
            'shipped_at' => $time($row['shipped_at']),
            'canceled_at' => $time($row['canceled_at']),
            'items' => array_map(static function (array $item) use ($money): array {
                $bundle = json_decode((string)($item['bundle'] ?? ''), true);
                return [
                    'id' => (int)$item['uid'],
                    'sku' => (string)$item['sku'],
                    'title' => (string)$item['title'],
                    'details' => (string)$item['details'] !== '' ? explode("\n", (string)$item['details']) : [],
                    'product_id' => (int)$item['product'],
                    'product_type' => (string)$item['product_type'],
                    'quantity' => (int)$item['quantity'],
                    'unit_price' => $money($item['unit_price']),
                    'row_total' => $money($item['row_total']),
                    'discount' => $money($item['discount_amount']),
                    'tax_rate' => (string)$item['tax_rate'],
                    'tax' => $money($item['tax_amount']),
                    'gift' => (bool)($item['gift'] ?? false),
                    'bundle' => is_array($bundle) ? ['product_id' => (int)$bundle['product'], 'quantity' => (int)$bundle['qty'], 'group' => (int)$bundle['key'], 'role' => (string)$bundle['role']] : null,
                ];
            }, $this->orders->findItems((int)$row['uid'])),
            'shipments' => array_map($this->presentShipment(...), $this->shipments->findForOrder((int)$row['uid'])),
        ];
        return $data;
    }

    /** @return array<string, mixed> */
    public function presentShipment(array $shipment): array
    {
        return [
            'number' => (string)$shipment['number'],
            'created_at' => date('c', (int)$shipment['crdate']),
            'carrier' => (string)$shipment['carrier'],
            'tracking' => (string)$shipment['tracking_number'],
            'items' => array_map(static fn(array $i) => ['order_item_id' => (int)$i['order_item'], 'sku' => (string)$i['sku'], 'quantity' => (int)$i['quantity']], (array)($shipment['items'] ?? [])),
        ];
    }
}

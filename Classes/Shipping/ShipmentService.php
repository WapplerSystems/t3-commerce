<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Refund\CreditMemoRepository;
use WapplerSystems\Commerce\Shipping\Event\ShipmentCreatedEvent;
use WapplerSystems\Commerce\Shipping\Exception\ShipmentException;

/**
 * Shipments (Magento: Ship): chosen pieces of an order leave the warehouse, with carrier and tracking number.
 *
 * What can still be shipped: ordered − shipped − refunded before shipping, for shippable product types only.
 * One transaction with a row lock on the order, so two editors cannot ship the same pieces. The order becomes
 * "shipped" (workflow, history, events) once nothing is left; before that a new order moves to "processing".
 * The customer gets a shipment mail with the shipped pieces and the tracking link (not the status mail as well).
 */
final readonly class ShipmentService
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private OrderRepository $orders,
        private ShipmentRepository $shipments,
        private CreditMemoRepository $memos,
        private ProductTypeRegistry $types,
        private OrderWorkflow $workflow,
        private OrderMailer $mailer,
        private SiteFinder $siteFinder,
        private Context $context,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
    ) {}

    /**
     * Shippable order items with what is left to ship.
     *
     * @return array<int, array{item: array<string, mixed>, ordered: int, shipped: int, refunded: int, remaining: int}>
     */
    public function shippable(array $order): array
    {
        $shipped = $this->shipments->shippedItems((int)$order['uid']);
        $refunded = $this->memos->refundedItems((int)$order['uid']);
        $result = [];
        foreach ($this->orders->findItems((int)$order['uid']) as $item) {
            $type = (string)$item['product_type'];
            if ($type !== '' && $this->types->has($type) && !$this->types->get($type)->isShippable()) {
                continue;
            }
            $uid = (int)$item['uid'];
            $ordered = (int)$item['quantity'];
            $done = $shipped[$uid] ?? 0;
            $back = $refunded[$uid]['quantity'] ?? 0;
            $result[$uid] = ['item' => $item, 'ordered' => $ordered, 'shipped' => $done, 'refunded' => $back, 'remaining' => max(0, $ordered - $done - $back)];
        }
        return $result;
    }

    /** Pieces still to ship in total. */
    public function remaining(array $order): int
    {
        return array_sum(array_column($this->shippable($order), 'remaining'));
    }

    /**
     * @param array<int, int> $quantities order item uid => pieces
     * @return array{shipment: array<string, mixed>, order: array<string, mixed>, complete: bool, mailError: ?string}
     * @throws ShipmentException nothing was written
     */
    public function create(int $orderUid, array $quantities, string $carrier, string $trackingNumber, string $comment, bool $notify, ?BackendUserAuthentication $user): array
    {
        $quantities = array_filter(array_map('intval', $quantities), static fn(int $q) => $q > 0);
        if ($quantities === []) {
            throw new ShipmentException('empty');
        }
        $carrier = mb_substr(trim($carrier), 0, 64);
        $trackingNumber = mb_substr(trim($trackingNumber), 0, 255);
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $connection = $this->connectionPool->getConnectionForTable(OrderRepository::TABLE);

        $connection->beginTransaction();
        try {
            $order = $connection->executeQuery('SELECT * FROM ' . OrderRepository::TABLE . ' WHERE uid = ? FOR UPDATE', [$orderUid], [Connection::PARAM_INT])->fetchAssociative()
                ?: throw new ShipmentException('not_found');
            if (in_array($order['status'], \WapplerSystems\Commerce\Order\OrderStatus::NOT_SHIPPABLE, true)) {
                throw new ShipmentException('status', [(string)$order['status']]);
            }
            $shippable = $this->shippable($order);
            foreach ($quantities as $item => $quantity) {
                $entry = $shippable[$item] ?? throw new ShipmentException('unknown_item');
                if ($quantity > $entry['remaining']) {
                    throw new ShipmentException('too_many', [(string)$entry['item']['title'], $entry['remaining']]);
                }
            }
            $sequence = (int)$connection->executeQuery('SELECT COALESCE(MAX(sequence), 0) FROM ' . ShipmentRepository::TABLE . ' WHERE order_uid = ?', [$orderUid], [Connection::PARAM_INT])->fetchOne() + 1;
            $shipment = [
                'crdate' => $now,
                'order_uid' => $orderUid,
                'sequence' => $sequence,
                'number' => $order['order_number'] . '-' . $sequence,
                'be_user' => (int)($user?->user['uid'] ?? 0),
                'carrier' => $carrier,
                'tracking_number' => $trackingNumber,
                'comment' => mb_substr(trim($comment), 0, 2000),
                'notified' => (int)$notify,
            ];
            $connection->insert(ShipmentRepository::TABLE, $shipment);
            $shipment['uid'] = (int)$connection->lastInsertId();
            foreach ($quantities as $item => $quantity) {
                $row = $shippable[$item]['item'];
                $connection->insert(ShipmentRepository::ITEM_TABLE, [
                    'shipment_uid' => $shipment['uid'],
                    'order_item' => $item,
                    'sku' => (string)$row['sku'],
                    'title' => (string)$row['title'],
                    'details' => (string)$row['details'],
                    'quantity' => $quantity,
                ]);
            }
            if ($trackingNumber !== '') {
                // the order keeps all tracking numbers (export, older templates)
                $numbers = array_filter(array_map('trim', explode(',', (string)$order['tracking_number'])));
                $numbers[] = $trackingNumber;
                $connection->update(OrderRepository::TABLE, ['tracking_number' => mb_substr(implode(', ', array_unique($numbers)), 0, 255), 'tstamp' => $now], ['uid' => $orderUid]);
            }
            $complete = array_sum(array_column($shippable, 'remaining')) - array_sum($quantities) <= 0;
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $order = $this->status($orderUid, $complete, $user, $shipment);
        $shipment['items'] = $this->shipments->findItems((int)$shipment['uid']);
        $this->eventDispatcher->dispatch(new ShipmentCreatedEvent($order, $shipment, $complete));
        $this->logger->info('Order {number}: shipment {shipment} ({pieces} pieces){complete}', ['number' => $order['order_number'], 'shipment' => $shipment['number'], 'pieces' => array_sum($quantities), 'complete' => $complete ? ', complete' : '']);

        $mailError = null;
        if ($notify) {
            try {
                $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
                $this->mailer->sendShipment($order, $shipment + ['trackingUrl' => self::trackingUrl($site, $carrier, $trackingNumber)], $complete, CheckoutSettings::fromSite($site), $site);
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
                $this->logger->error('Order {number}: shipment mail failed: {message}', ['number' => $order['order_number'], 'message' => $mailError]);
            }
        }
        return ['shipment' => $shipment, 'order' => $order, 'complete' => $complete, 'mailError' => $mailError];
    }

    /** Link to the carrier's tracking page (site setting commerce.shipping.carriers), '' if unknown. */
    public static function trackingUrl(Site $site, string $carrier, string $trackingNumber): string
    {
        if ($carrier === '' || $trackingNumber === '') {
            return '';
        }
        foreach (self::carriers($site) as $name => $url) {
            if (strcasecmp($name, $carrier) === 0) {
                return str_replace('{number}', rawurlencode($trackingNumber), $url);
            }
        }
        return '';
    }

    /**
     * Carriers for the shipment form: "Name|https://…{number}" separated by ";" or new lines.
     *
     * @return array<string, string> name => tracking URL ('' = none)
     */
    public static function carriers(Site $site): array
    {
        $result = [];
        foreach (preg_split('/[;\n]+/', (string)$site->getSettings()->get('commerce.shipping.carriers', '')) ?: [] as $entry) {
            [$name, $url] = array_map('trim', explode('|', $entry, 2) + [1 => '']);
            if ($name !== '') {
                $result[$name] = str_starts_with($url, 'https://') || str_starts_with($url, 'http://') ? $url : '';
            }
        }
        return $result;
    }

    /** Status after the shipment: shipped when complete, processing when a new order is shipped in parts. */
    private function status(int $orderUid, bool $complete, ?BackendUserAuthentication $user, array $shipment): array
    {
        $order = $this->orders->findByUid($orderUid) ?? [];
        $to = $complete ? 'shipped' : ($order['status'] === 'new' ? 'processing' : null);
        if ($to === null || $order['status'] === $to) {
            return $order;
        }
        $comment = 'Shipment ' . $shipment['number'];
        try {
            // no status mail: the shipment mail already tells the customer
            return ($user !== null
                ? $this->workflow->change($orderUid, 'status', $to, $user, $comment, false, '')
                : $this->workflow->changeBySystem($orderUid, 'status', $to, $comment))['order'];
        } catch (OrderTransitionException $e) {
            $this->logger->info('Order {number}: status not changed to {to} after shipment ({reason})', ['number' => $order['order_number'], 'to' => $to, 'reason' => $e->reason]);
            return $this->orders->findByUid($orderUid) ?? $order;
        }
    }
}

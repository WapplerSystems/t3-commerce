<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Webhook;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Queues an event for every active webhook that subscribed to it (and to the store). Only an insert per webhook, so
 * the checkout or the backend action that caused the event is not slowed down; WebhookSender delivers.
 *
 * Payload (the body that is signed): {"id", "type", "created_at", "store", "data"}.
 */
final readonly class WebhookRecorder
{
    public const WEBHOOK_TABLE = 'tx_wscommerce_webhook';
    public const DELIVERY_TABLE = 'tx_wscommerce_webhook_delivery';

    /** Events a webhook can subscribe to. "ping" is the test event of a single webhook. */
    public const EVENTS = [
        'order.placed',
        'order.status_changed',
        'order.payment_status_changed',
        'shipment.created',
        'credit_memo.created',
        'return.status_changed',
        'product.stock_low',
    ];

    public function __construct(
        private ConnectionPool $connectionPool,
        private LoggerInterface $logger,
    ) {}

    /** @return int number of queued deliveries */
    public function record(string $event, string $store, string $reference, array $data): int
    {
        try {
            $queued = 0;
            foreach ($this->subscribers($event, $store) as $webhook) {
                $this->queue((int)$webhook['uid'], $event, $store, $reference, $data);
                $queued++;
            }
            return $queued;
        } catch (\Throwable $e) {
            // a webhook must never break the shop action that caused the event
            $this->logger->error('Webhook event {event} not queued: {error}', ['event' => $event, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /** Queues one delivery (also the test event of a webhook). */
    public function queue(int $webhook, string $event, string $store, string $reference, array $data): void
    {
        $id = 'evt_' . bin2hex(random_bytes(12));
        $connection = $this->connectionPool->getConnectionForTable(self::DELIVERY_TABLE);
        $connection->insert(self::DELIVERY_TABLE, [
            'pid' => 0,
            'tstamp' => time(),
            'crdate' => time(),
            'webhook' => $webhook,
            'event_id' => $id,
            'event' => $event,
            'reference' => mb_substr($reference, 0, 255),
            'payload' => json_encode(
                ['id' => $id, 'type' => $event, 'created_at' => date('c'), 'store' => $store, 'data' => $data],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            ),
            'status' => 'pending',
            'next_attempt' => 0,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function subscribers(string $event, string $store): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::WEBHOOK_TABLE);
        $rows = $qb->select('uid', 'events', 'stores')->from(self::WEBHOOK_TABLE)->executeQuery()->fetchAllAssociative();
        return array_values(array_filter($rows, static function (array $row) use ($event, $store): bool {
            $stores = GeneralUtility::trimExplode(',', (string)$row['stores'], true);
            return in_array($event, GeneralUtility::trimExplode(',', (string)$row['events'], true), true)
                && ($stores === [] || in_array($store, $stores, true));
        }));
    }
}

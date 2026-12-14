<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Webhook\WebhookRecorder;
use WapplerSystems\Commerce\Webhook\WebhookSender;

/**
 * Webhooks in the backend: a new webhook (or "generate a new secret") gets a signing secret; "send test event" queues
 * a ping; "send again" on a delivery puts it back into the queue with a fresh set of attempts.
 */
final readonly class WebhookDataHandlerHook
{
    public function __construct(
        private WebhookRecorder $recorder,
        private ConnectionPool $connectionPool,
    ) {}

    public function processDatamap_postProcessFieldArray(string $status, string $table, $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table === WebhookRecorder::WEBHOOK_TABLE && ($status === 'new' || !empty($fieldArray['regenerate']))) {
            $fieldArray['secret'] = WebhookSender::newSecret();
            $fieldArray['regenerate'] = 0;
        }
        if ($table === WebhookRecorder::WEBHOOK_TABLE && isset($fieldArray['url'])) {
            $scheme = strtolower((string)parse_url(trim((string)$fieldArray['url']), PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                // only web addresses: no file://, gopher:// … through the HTTP client
                unset($fieldArray['url']);
                $dataHandler->log($table, (int)$id, 2, null, 1, 'Webhook URL must start with https:// (or http://)');
            }
        }
        if ($table === WebhookRecorder::DELIVERY_TABLE && !empty($fieldArray['send_again'])) {
            $fieldArray['status'] = 'pending';
            $fieldArray['attempts'] = 0;
            $fieldArray['next_attempt'] = 0;
            $fieldArray['send_again'] = 0;
        }
    }

    public function processDatamap_afterDatabaseOperations(string $status, string $table, $id, array $fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== WebhookRecorder::WEBHOOK_TABLE || empty($fieldArray['send_test'])) {
            return;
        }
        $uid = (int)($status === 'new' ? ($dataHandler->substNEWwithIDs[$id] ?? 0) : $id);
        if ($uid > 0) {
            $this->recorder->queue($uid, 'ping', '', 'test', ['message' => 'Test event from the shop']);
            $this->connectionPool->getConnectionForTable($table)->update($table, ['send_test' => 0], ['uid' => $uid]);
        }
    }
}
